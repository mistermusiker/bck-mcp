<?php
/**
 * Step engine.
 *
 * Every piece of work (backup, upload, test decryption, restore) runs as a job in short steps: at most
 * BUDGET seconds wall time and CPU_BUDGET seconds CPU time, well below the limit of about 60 s
 * CPU at which many hosts end a request. After each step the job state is saved. A lock
 * prevents two steps from running at the same time; a step that was killed releases the lock
 * after LOCK_TTL.
 *
 * Who drives the steps:
 * - the site calls itself after every step (loopback, 10 of 10 measured on the test site),
 * - WP-Cron every 5 minutes, and the external cron job when one is set up, pick up a job that
 *   has been quiet for more than a minute,
 * - the admin page, while open, pushes a step when nothing happened for 20 seconds.
 *
 * Before a step runs, the job is marked "in_step". A step that the server cuts off never clears
 * the mark, so the next step counts it in "interruptions" and simply does the work again from
 * the last saved state. "sources" counts who drove the steps. When a job ends (done, failed,
 * cancelled) the schedule hears about it and starts the follow-up work, e.g. the upload after a
 * backup.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job runner.
 */
class Engine {

	const OPTION_JOB    = 'bck_mcp_job';
	const OPTION_LOCK   = 'bck_mcp_lock';
	const OPTION_TOKEN  = 'bck_mcp_engine_token';
	const OPTION_KILL   = 'bck_mcp_test_kill';
	const OPTION_CANCEL = 'bck_mcp_cancel';
	const BUDGET        = 12.0;
	const CPU_BUDGET    = 10.0;
	const LOCK_TTL      = 180;

	/**
	 * Start of the current step (wall clock and CPU).
	 *
	 * @var float
	 */
	private static $t0 = 0.0;

	/**
	 * CPU seconds at the start of the current step.
	 *
	 * @var float
	 */
	private static $c0 = 0.0;

	/**
	 * Lock value held by this request.
	 *
	 * @var string
	 */
	private static $lock = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_nopriv_bck_mcp_run', array( __CLASS__, 'ajax_run' ) );
		add_action( 'wp_ajax_bck_mcp_run', array( __CLASS__, 'ajax_run' ) );
		add_action( CRON_HOOK, array( __CLASS__, 'watchdog' ) );
	}

	/**
	 * Handler class for a job type.
	 *
	 * @param string $type Job type.
	 * @return string
	 * @throws \RuntimeException For an unknown type.
	 */
	private static function handler( $type ) {
		if ( 'backup' === $type ) {
			return Backup_Job::class;
		}
		if ( 'verify' === $type ) {
			return Verify_Job::class;
		}
		if ( 'upload' === $type ) {
			return Upload_Job::class;
		}
		if ( 'restore' === $type ) {
			return Restore_Job::class;
		}
		throw new \RuntimeException( __( 'Unknown job type.', 'bck-mcp' ) );
	}

	/**
	 * Current job (fresh from the database).
	 *
	 * @return array|null
	 */
	public static function job() {
		wp_cache_delete( self::OPTION_JOB, 'options' );
		$job = get_option( self::OPTION_JOB, null );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Save the job.
	 *
	 * @param array $job Job.
	 */
	private static function save( $job ) {
		update_option( self::OPTION_JOB, $job, false );
	}

	/**
	 * A job is running.
	 *
	 * @return bool
	 */
	public static function running() {
		$job = self::job();
		return $job && 'running' === $job['status'];
	}

	/**
	 * Start a job and kick off the first step.
	 *
	 * @param array $job Job with type and handler state.
	 * @throws \RuntimeException If another job is running.
	 */
	public static function start( $job ) {
		if ( self::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running. Please wait until it has finished.', 'bck-mcp' ) );
		}
		if ( Restore_Switch::busy() ) {
			// A backup is being put in or taken out: files and tables are changing places.
			throw new \RuntimeException( __( 'A backup is being put in or taken out right now. Please wait a moment and load the page again.', 'bck-mcp' ) );
		}
		$job = array_merge(
			$job,
			array(
				'status'        => 'running',
				'started'       => time(),
				'updated'       => time(),
				'steps'         => 0,
				'error'         => '',
				'in_step'       => 0,
				'interruptions' => 0,
				'sources'       => array(),
			)
		);
		delete_option( self::OPTION_KILL );
		self::save( $job );
		self::kick();
	}

	/**
	 * Cancel the running job; the handler removes what it left behind.
	 */
	public static function cancel() {
		delete_option( self::OPTION_KILL );
		if ( ! self::lock( 30 ) ) {
			// A step is running; mark the job, the step will see it when it saves.
			$job = self::job();
			if ( $job && 'running' === $job['status'] ) {
				update_option( self::OPTION_CANCEL, 1, false );
			}
			return;
		}
		$ended = null;
		try {
			$job = self::job();
			if ( $job && 'running' === $job['status'] ) {
				$class = self::handler( $job['type'] );
				$job   = $class::cleanup( $job );
				$job['status']  = 'cancelled';
				$job['updated'] = time();
				self::save( $job );
				$ended = $job;
			}
		} finally {
			self::unlock();
		}
		if ( $ended ) {
			self::ended( $ended );
		}
	}

	/**
	 * Run one step under the lock.
	 *
	 * @param string $source Who drives (loopback, wp-cron, cron, page).
	 * @return bool A step ran.
	 */
	public static function tick( $source ) {
		if ( ! self::lock( self::LOCK_TTL ) ) {
			return false;
		}
		$again = false;
		$ended = null;
		try {
			$job = self::job();
			if ( ! $job || 'running' !== $job['status'] ) {
				return false;
			}
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$class  = self::handler( $job['type'] );
			$in_row = isset( $job['interruptions_in_row'] ) ? (int) $job['interruptions_in_row'] : 0;
			if ( ! empty( $job['in_step'] ) ) {
				// The previous step never finished: cut off by the server. Its work is redone.
				$job['interruptions'] = ( isset( $job['interruptions'] ) ? (int) $job['interruptions'] : 0 ) + 1;
				++$in_row;
			}
			$job['interruptions_in_row'] = $in_row;
			$job['in_step']              = time();
			self::save( $job );

			self::$t0 = microtime( true );
			self::$c0 = self::cpu();
			try {
				if ( $in_row >= 4 ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: 1: number of steps, 2: progress text of the job at that moment */
							_n( 'The server cut off %1$s step in a row, the last one at "%2$s". Under Diagnostics, the test “CPU time limit” shows where the limit of this server lies.', 'The server cut off %1$s steps in a row, the last one at "%2$s". Under Diagnostics, the test “CPU time limit” shows where the limit of this server lies.', $in_row, 'bck-mcp' ),
							number_format_i18n( $in_row ),
							$class::describe( $job )
						)
					);
				}
				$job                         = $class::step( $job );
				$job['interruptions_in_row'] = 0;
			} catch ( \Throwable $e ) {
				$job['status'] = 'failed';
				$job['error']  = $e->getMessage();
				$job           = $class::cleanup( $job );
			}
			wp_cache_delete( self::OPTION_KILL, 'options' );
			if ( get_option( self::OPTION_KILL ) ) {
				// Test switch: end like a process killed by the host, without saving and without
				// releasing the lock. The watchdog or the admin page picks the job up again.
				delete_option( self::OPTION_KILL );
				exit;
			}
			wp_cache_delete( self::OPTION_CANCEL, 'options' );
			if ( 'running' === $job['status'] && get_option( self::OPTION_CANCEL ) ) {
				$job           = $class::cleanup( $job );
				$job['status'] = 'cancelled';
			}
			delete_option( self::OPTION_CANCEL );
			++$job['steps'];
			$q              = isset( $job['sources'] ) && is_array( $job['sources'] ) ? $job['sources'] : array();
			$q[ $source ]   = ( isset( $q[ $source ] ) ? (int) $q[ $source ] : 0 ) + 1;
			$job['sources'] = $q;
			$job['in_step'] = 0;
			$job['updated'] = time();
			$job['source']  = $source;
			self::save( $job );
			$again = 'running' === $job['status'];
			$ended = $again ? null : $job;
		} finally {
			self::unlock();
		}
		if ( $again ) {
			self::kick();
		}
		if ( $ended ) {
			self::ended( $ended );
		}
		return true;
	}

	/**
	 * A job has ended: the schedule logs it and starts follow-up work.
	 *
	 * @param array $job Job.
	 */
	private static function ended( $job ) {
		try {
			Schedule::job_ended( $job );
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			Runs::note_error( sprintf( __( 'After the job ended: %s', 'bck-mcp' ), $e->getMessage() ) );
		}
		// Mark the follow-up as done, unless it already started the next job.
		$cur = self::job();
		if ( $cur && (int) $cur['started'] === (int) $job['started'] && (string) $cur['type'] === (string) $job['type'] ) {
			$cur['followup_done'] = 1;
			self::save( $cur );
		}
	}

	/**
	 * Follow-up of a job that ended while its request was cut off before the schedule heard of
	 * it (the gap between saving "done" and the follow-up). Called by the schedule's tick.
	 */
	public static function catch_up() {
		$job = self::job();
		if ( ! $job || 'running' === $job['status'] || ! empty( $job['followup_done'] ) || ! isset( $job['run'] ) || time() - (int) $job['updated'] < 120 ) {
			return;
		}
		self::ended( $job );
	}

	/**
	 * Test switch: the next step ends like a process killed by the server.
	 */
	public static function arm_kill() {
		update_option( self::OPTION_KILL, 1, false );
	}

	/**
	 * The current step should stop and save.
	 *
	 * @return bool
	 */
	public static function stop() {
		return microtime( true ) - self::$t0 > self::BUDGET || self::cpu() - self::$c0 > self::CPU_BUDGET;
	}

	/**
	 * CPU seconds used by this process.
	 *
	 * @return float
	 */
	public static function cpu() {
		if ( ! function_exists( 'getrusage' ) ) {
			return 0.0;
		}
		$u = getrusage();
		return $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6;
	}

	/**
	 * Secret token for the self-calls.
	 *
	 * @return string
	 */
	private static function token() {
		$t = get_option( self::OPTION_TOKEN );
		if ( ! is_string( $t ) || 32 !== strlen( $t ) ) {
			$t = bin2hex( random_bytes( 16 ) );
			update_option( self::OPTION_TOKEN, $t, false );
		}
		return $t;
	}

	/**
	 * Call the site itself without waiting; the call runs the next step.
	 */
	public static function kick() {
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'blocking'  => false,
				'timeout'   => 1,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => array(
					'action' => 'bck_mcp_run',
					'token'  => self::token(),
				),
			)
		);
	}

	/**
	 * Target of the self-call.
	 */
	public static function ajax_run() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $token || ! hash_equals( self::token(), $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		self::tick( 'loopback' );
		wp_die( 'ok' );
	}

	/**
	 * WP-Cron or the external cron job: pick up a job that went quiet (loopback broken, step killed).
	 *
	 * @param string $source Who drives (wp-cron, cron).
	 */
	public static function watchdog( $source = 'wp-cron' ) {
		$job = self::job();
		if ( $job && 'running' === $job['status'] && time() - (int) $job['updated'] > 60 ) {
			self::tick( 'cron' === $source ? 'cron' : 'wp-cron' );
		}
	}

	/**
	 * Admin page poll: push a step if nothing happened for 20 seconds.
	 */
	public static function nudge() {
		$job = self::job();
		if ( $job && 'running' === $job['status'] && time() - (int) $job['updated'] > 20 ) {
			self::tick( 'page' );
		}
	}

	/**
	 * Take the lock. Direct SQL, so no object cache can fool it.
	 *
	 * @param int $ttl Seconds until the lock expires.
	 * @return bool
	 */
	private static function lock( $ttl ) {
		global $wpdb;
		$now   = time();
		$value = ( $now + $ttl ) . '|' . bin2hex( random_bytes( 8 ) );
		$ok    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::OPTION_LOCK, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $ok ) {
			$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d", $value, self::OPTION_LOCK, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( 1 === (int) $ok ) {
			self::$lock = $value;
			return true;
		}
		return false;
	}

	/**
	 * Release the lock held by this request.
	 */
	private static function unlock() {
		global $wpdb;
		if ( '' !== self::$lock ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION_LOCK, self::$lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$lock = '';
		}
	}

	/**
	 * Status for the admin page.
	 *
	 * @return array status, type, text, steps, error, updated, started.
	 */
	public static function status() {
		$job = self::job();
		if ( ! $job ) {
			return array( 'status' => 'none' );
		}
		$text = '';
		try {
			$class  = self::handler( $job['type'] );
			$text  = $class::describe( $job );
		} catch ( \Throwable $e ) {
			$text = '';
		}
		return array(
			'status'  => (string) $job['status'],
			'type'    => (string) $job['type'],
			'text'    => $text,
			'steps'   => (int) $job['steps'],
			'error'   => (string) $job['error'],
			'updated' => (int) $job['updated'],
			'started' => (int) $job['started'],
		);
	}
}

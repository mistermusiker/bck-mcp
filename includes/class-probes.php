<?php
/**
 * Probes that need more than one request: time limit, self-call chain, cron ticks.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Time-limit test, self-call chain and the cron endpoint.
 */
class Probes {

	const CHAIN_LINKS   = 10;
	const LIMIT_SECONDS = 95;
	const MAX_TICKS     = 1000; // Three sources every 5 minutes fit 24 hours.

	/**
	 * Hooks that must be present on every request.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( CRON_HOOK, array( __CLASS__, 'on_wp_cron' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest_routes' ) );
		add_action( 'wp_ajax_nopriv_bck_mcp_ping', array( __CLASS__, 'ajax_ping' ) );
		add_action( 'wp_ajax_bck_mcp_ping', array( __CLASS__, 'ajax_ping' ) );
		add_action( 'wp_ajax_nopriv_bck_mcp_chain_link', array( __CLASS__, 'ajax_chain_link' ) );
		add_action( 'wp_ajax_bck_mcp_chain_link', array( __CLASS__, 'ajax_chain_link' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Cron ticks                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Five-minute interval for the WP-Cron probe.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['bck_mcp_five_minutes'] = array(
			'interval' => 300,
			'display'  => __( 'Every 5 minutes (bck-mcp)', 'bck-mcp' ),
		);
		return $schedules;
	}

	/**
	 * Schedule the WP-Cron probe if missing.
	 */
	public static function schedule_wp_cron() {
		if ( ! wp_next_scheduled( CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'bck_mcp_five_minutes', CRON_HOOK );
		}
	}

	/**
	 * Remove the WP-Cron probe.
	 */
	public static function unschedule_wp_cron() {
		wp_clear_scheduled_hook( CRON_HOOK );
	}

	/**
	 * WP-Cron probe fired.
	 */
	public static function on_wp_cron() {
		self::record_tick( 'wp-cron' );
	}

	/**
	 * REST route for the external cron job. Public on purpose: a call records a timestamp and
	 * nudges only work that is due anyway (tonight's run, a retry, a stalled job). It cannot
	 * start anything else, and calls closer than 20 s to the last one are ignored.
	 */
	public static function rest_routes() {
		register_rest_route(
			'bck-mcp/v1',
			'/tick',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'rest_tick' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Cron job endpoint. Does the same as the five-minute WP-Cron event of the plugin, but on a
	 * clock: picks up a job that went quiet, then lets the schedule start what is due. So the
	 * nightly run starts on time even when nobody visits the site at night. The hub adds
	 * "via=hub" when it wakes this site.
	 *
	 * @param \WP_REST_Request|null $request Request.
	 * @return array
	 */
	public static function rest_tick( $request = null ) {
		$via = ( $request instanceof \WP_REST_Request ) ? (string) $request->get_param( 'via' ) : '';
		if ( self::record_tick( 'hub' === $via ? 'hub' : 'cron' ) ) {
			ignore_user_abort( true );
			try {
				Engine::watchdog( 'cron' );
				Updater::run_wanted();
				Schedule::tick();
				Hub::tick();
				Hub::wake();
				Address::check();
			} catch ( \Throwable $e ) {
				/* translators: %s: error message */
				Runs::note_error( sprintf( __( 'Cron job: %s', 'bck-mcp' ), $e->getMessage() ) );
			}
		}
		return array(
			'ok'   => true,
			'time' => time(),
		);
	}

	/**
	 * URL for the external cron job.
	 *
	 * @return string
	 */
	public static function tick_url() {
		return rest_url( 'bck-mcp/v1/tick' );
	}

	/**
	 * Time of the last tick of a source, 0 for none.
	 *
	 * @param string $source cron | wp-cron | hub.
	 * @return int
	 */
	public static function last_tick( $source ) {
		$last = 0;
		foreach ( (array) get_option( OPTION_TICKS, array() ) as $t ) {
			if ( is_array( $t ) && isset( $t['s'], $t['t'] ) && $t['s'] === $source ) {
				$last = max( $last, (int) $t['t'] );
			}
		}
		return $last;
	}

	/**
	 * Does the hub wake this site (a call from it in the last 15 minutes)?
	 *
	 * @return bool
	 */
	public static function woken_by_hub() {
		return self::last_tick( 'hub' ) > time() - 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Record a tick from 'cron' (external), 'hub' (the hub wakes this site) or 'wp-cron'.
	 * Entries: t (unix time), s (source).
	 *
	 * @param string $source Source.
	 * @return bool False when the last tick of this source is less than 20 s old.
	 */
	public static function record_tick( $source ) {
		$ticks = get_option( OPTION_TICKS, array() );
		$ticks = is_array( $ticks ) ? array_values( $ticks ) : array();
		$now   = time();
		for ( $i = count( $ticks ) - 1; $i >= 0; $i-- ) {
			if ( isset( $ticks[ $i ]['s'], $ticks[ $i ]['t'] ) && $ticks[ $i ]['s'] === $source ) {
				if ( $now - (int) $ticks[ $i ]['t'] < 20 ) {
					return false;
				}
				break;
			}
		}
		$ticks[] = array(
			't' => $now,
			's' => $source,
		);
		if ( count( $ticks ) > self::MAX_TICKS ) {
			$ticks = array_slice( $ticks, -self::MAX_TICKS );
		}
		update_option( OPTION_TICKS, $ticks, false );
		return true;
	}

	/**
	 * Tick statistics of the last 24 hours as result rows. Each row also carries the machine
	 * fields source (cron | hub | wp-cron) and count (calls in 24 hours).
	 *
	 * @return array Rows.
	 */
	public static function tick_rows() {
		$ticks   = get_option( OPTION_TICKS, array() );
		$rows    = array();
		$sources = array(
			'cron'    => __( 'Cron job on the server', 'bck-mcp' ),
			'hub'     => __( 'Wake call from the hub', 'bck-mcp' ),
			'wp-cron' => 'WP-Cron',
		);
		$hub     = self::woken_by_hub();
		foreach ( $sources as $src => $label ) {
			$times = array();
			foreach ( (array) $ticks as $t ) {
				if ( is_array( $t ) && isset( $t['s'], $t['t'] ) && $t['s'] === $src && (int) $t['t'] > time() - DAY_IN_SECONDS ) {
					$times[] = (int) $t['t'];
				}
			}
			if ( ! $times ) {
				if ( 'hub' === $src ) {
					continue; // Only for sites that a hub wakes.
				}
				if ( 'cron' === $src ) {
					$note = $hub ? __( 'Not needed: the hub wakes this site every 5 minutes.', 'bck-mcp' ) : __( 'No cron job set up yet.', 'bck-mcp' );
				} else {
					$note = __( 'WP-Cron runs only on page views, or it is switched off.', 'bck-mcp' );
				}
				$rows[] = self::tick_row( $src, 0, Selftest::row( $label, __( 'no call in the last 24 hours', 'bck-mcp' ), 'cron' === $src ? 'info' : 'warn', $note ) );
				continue;
			}
			sort( $times );
			$gaps = array();
			$n    = count( $times );
			for ( $i = 1; $i < $n; $i++ ) {
				$gaps[] = $times[ $i ] - $times[ $i - 1 ];
			}
			$last = $times[ $n - 1 ];
			$ago  = human_time_diff( $last, time() );
			$max  = 0;
			if ( $gaps ) {
				sort( $gaps );
				$median = $gaps[ intdiv( count( $gaps ), 2 ) ];
				$max    = $gaps[ count( $gaps ) - 1 ];
				$value  = sprintf(
					/* translators: 1: number of calls, 2: time since the last call, e.g. 3 mins, 3: usual gap, e.g. 5 min, 4: largest gap, e.g. 12 min */
					_n( '%1$s call in 24 hours, last %2$s ago, usually %3$s apart, at most %4$s', '%1$s calls in 24 hours, last %2$s ago, usually %3$s apart, at most %4$s', $n, 'bck-mcp' ),
					number_format_i18n( $n ),
					$ago,
					self::minutes( $median ),
					self::minutes( $max )
				);
			} else {
				/* translators: 1: number of calls, 2: time since the last call, e.g. 3 mins */
				$value = sprintf( _n( '%1$s call in 24 hours, last %2$s ago', '%1$s calls in 24 hours, last %2$s ago', $n, 'bck-mcp' ), number_format_i18n( $n ), $ago );
			}
			$fresh  = ( time() - $last ) <= 900 && $max <= 900;
			$rows[] = self::tick_row( $src, $n, Selftest::row( $label, $value, $fresh ? 'ok' : 'warn', $fresh ? '' : __( 'Gaps of more than 15 minutes.', 'bck-mcp' ) ) );
		}
		return $rows;
	}

	/**
	 * Add the machine fields to a tick row.
	 *
	 * @param string $source cron | hub | wp-cron.
	 * @param int    $count  Calls in the last 24 hours.
	 * @param array  $row    Row from Selftest::row().
	 * @return array
	 */
	private static function tick_row( $source, $count, $row ) {
		$row['source'] = $source;
		$row['count']  = (int) $count;
		return $row;
	}

	/**
	 * Seconds as minutes for display.
	 *
	 * @param int $s Seconds.
	 * @return string
	 */
	private static function minutes( $s ) {
		if ( $s < 60 ) {
			return __( 'under 1 min', 'bck-mcp' );
		}
		return number_format_i18n( round( $s / 60 ) ) . ' min';
	}

	/* ------------------------------------------------------------------ */
	/* Self-call chain                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Loopback target for the blocking test call.
	 */
	public static function ajax_ping() {
		wp_send_json_success(
			array(
				'pong' => true,
				'time' => microtime( true ),
			)
		);
	}

	/**
	 * Arguments for a request of the site to itself.
	 *
	 * @param array $body     POST body.
	 * @param bool  $blocking Wait for the answer.
	 * @return array
	 */
	private static function loopback_args( $body, $blocking ) {
		return array(
			'blocking'  => $blocking,
			'timeout'   => $blocking ? 15 : 1,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'body'      => $body,
		);
	}

	/**
	 * Start the chain: one blocking test call, then link 1 without waiting.
	 *
	 * @return array Test call result.
	 * @throws \RuntimeException If the working folder is missing.
	 */
	public static function chain_start() {
		$dir = Workdir::sub( 'diagnostics' );
		if ( '' === $dir ) {
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
		@unlink( $dir . '/chain.log' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$t0  = microtime( true );
		$res = wp_remote_post( admin_url( 'admin-ajax.php' ), self::loopback_args( array( 'action' => 'bck_mcp_ping' ), true ) );
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( is_wp_error( $res ) ) {
			$ping = array(
				'ok'   => false,
				/* translators: 1: milliseconds, 2: error message */
				'text' => sprintf( __( 'Error after %1$s ms: %2$s', 'bck-mcp' ), number_format_i18n( $ms ), $res->get_error_message() ),
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $res );
			$ok   = 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $res ), 'pong' );
			/* translators: 1: HTTP status code, 2: milliseconds */
			$text = $ok ? __( 'HTTP %1$s in %2$s ms', 'bck-mcp' ) : __( 'HTTP %1$s in %2$s ms, unexpected answer', 'bck-mcp' );
			$ping = array(
				'ok'   => $ok,
				'text' => sprintf( $text, $code, number_format_i18n( $ms ) ),
			);
		}

		$run = array(
			'token'   => bin2hex( random_bytes( 16 ) ),
			'started' => microtime( true ),
			'ping'    => $ping,
			'saved'   => false,
		);
		set_transient( 'bck_mcp_chain', $run, 15 * MINUTE_IN_SECONDS );
		self::chain_fire( $run['token'], 1 );
		return $ping;
	}

	/**
	 * Fire one chain link without waiting for it.
	 *
	 * @param string $token Run token.
	 * @param int    $n     Link number.
	 */
	private static function chain_fire( $token, $n ) {
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			self::loopback_args(
				array(
					'action' => 'bck_mcp_chain_link',
					'token'  => $token,
					'n'      => $n,
				),
				false
			)
		);
	}

	/**
	 * One chain link: record arrival, fire the next link.
	 */
	public static function ajax_chain_link() {
		ignore_user_abort( true );
		$run   = get_transient( 'bck_mcp_chain' );
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$n     = isset( $_POST['n'] ) ? (int) $_POST['n'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! is_array( $run ) || '' === $token || ! hash_equals( (string) $run['token'], $token ) || $n < 1 || $n > self::CHAIN_LINKS ) {
			wp_send_json_error( null, 403 );
		}
		$dir = Workdir::sub( 'diagnostics' );
		file_put_contents( $dir . '/chain.log', $n . ' ' . microtime( true ) . "\n", FILE_APPEND | LOCK_EX );
		if ( $n < self::CHAIN_LINKS ) {
			self::chain_fire( $token, $n + 1 );
		}
		wp_send_json_success();
	}

	/**
	 * Progress of the chain; stores the result when finished.
	 *
	 * @return array
	 * @throws \RuntimeException If no run exists.
	 */
	public static function chain_status() {
		$run = get_transient( 'bck_mcp_chain' );
		if ( ! is_array( $run ) ) {
			throw new \RuntimeException( __( 'No test started, or the test has expired.', 'bck-mcp' ) );
		}
		$lines = @file( Workdir::sub( 'diagnostics' ) . '/chain.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$lines = is_array( $lines ) ? $lines : array();
		$times = array();
		foreach ( $lines as $line ) {
			$p = explode( ' ', $line );
			if ( 2 === count( $p ) ) {
				$times[ (int) $p[0] ] = (float) $p[1];
			}
		}
		ksort( $times );
		$elapsed  = microtime( true ) - (float) $run['started'];
		$count    = count( $times );
		$finished = $count >= self::CHAIN_LINKS || $elapsed > 60;
		$out      = array(
			'count'    => $count,
			'total'    => self::CHAIN_LINKS,
			'elapsed'  => (int) round( $elapsed ),
			'ping'     => $run['ping']['text'],
			'finished' => $finished,
		);
		if ( $finished ) {
			$rows = self::chain_rows( $run, $times );
			if ( empty( $run['saved'] ) ) {
				Selftest::save( 'chain', $rows );
				$run['saved'] = true;
				set_transient( 'bck_mcp_chain', $run, 15 * MINUTE_IN_SECONDS );
			}
			$out['rows'] = $rows;
		}
		return $out;
	}

	/**
	 * Result rows of the chain.
	 *
	 * @param array $run   Run data.
	 * @param array $times Arrival times by link number.
	 * @return array Rows.
	 */
	private static function chain_rows( $run, $times ) {
		$rows   = array();
		$ping   = $run['ping'];
		$rows[] = Selftest::row( __( 'Test call', 'bck-mcp' ), $ping['text'], $ping['ok'] ? 'ok' : 'bad', $ping['ok'] ? __( 'The site can reach itself.', 'bck-mcp' ) : __( 'The site cannot reach itself. Then only the cron job is left.', 'bck-mcp' ) );
		$count  = count( $times );
		$total  = self::CHAIN_LINKS;
		$rows[] = Selftest::row(
			/* translators: %s: number of calls */
			sprintf( _n( 'Chain of %s call', 'Chain of %s calls', $total, 'bck-mcp' ), number_format_i18n( $total ) ),
			/* translators: 1: calls that arrived, 2: calls sent */
			sprintf( __( '%1$s of %2$s arrived', 'bck-mcp' ), number_format_i18n( $count ), number_format_i18n( $total ) ),
			$count >= $total ? 'ok' : ( $count > 0 ? 'warn' : 'bad' ),
			$count >= $total ? __( 'Each step can start the next one.', 'bck-mcp' ) : __( 'The chain breaks off. The cron job has to continue it.', 'bck-mcp' )
		);
		if ( $count ) {
			$prev = (float) $run['started'];
			$gaps = array();
			foreach ( $times as $t ) {
				$gaps[] = $t - $prev;
				$prev   = $t;
			}
			$avg    = array_sum( $gaps ) / count( $gaps );
			$max    = max( $gaps );
			$rows[] = Selftest::row(
				__( 'Time to the next step', 'bck-mcp' ),
				/* translators: 1: average milliseconds, 2: largest milliseconds */
				sprintf( __( 'on average %1$s ms, at most %2$s ms', 'bck-mcp' ), number_format_i18n( $avg * 1000 ), number_format_i18n( $max * 1000 ) ),
				$max < 5 ? 'ok' : 'warn',
				__( 'The first value includes the test call before it.', 'bck-mcp' )
			);
		}
		return $rows;
	}

	/* ------------------------------------------------------------------ */
	/* Time limit                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Start a time-limit run; the browser then calls the two workers.
	 *
	 * @return string Run id.
	 * @throws \RuntimeException If the working folder is missing.
	 */
	public static function limit_start() {
		$dir = Workdir::sub( 'diagnostics' );
		if ( '' === $dir ) {
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
		foreach ( array( 'cpu', 'idle' ) as $m ) {
			@unlink( $dir . '/limit-' . $m . '.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$run = array(
			'id'      => bin2hex( random_bytes( 8 ) ),
			'started' => time(),
			'saved'   => false,
		);
		set_transient( 'bck_mcp_limit', $run, 30 * MINUTE_IN_SECONDS );
		return $run['id'];
	}

	/**
	 * Worker: runs up to LIMIT_SECONDS, either computing ('cpu') or waiting ('idle'), and
	 * writes a heartbeat every second. If the server kills the process, the heartbeat stops.
	 *
	 * @param string $mode cpu | idle.
	 * @param string $id   Run id.
	 * @throws \RuntimeException On an unknown run.
	 */
	public static function limit_worker( $mode, $id ) {
		$run = get_transient( 'bck_mcp_limit' );
		if ( ! is_array( $run ) || ! hash_equals( (string) $run['id'], (string) $id ) || ! in_array( $mode, array( 'cpu', 'idle' ), true ) ) {
			throw new \RuntimeException( __( 'Unknown test run.', 'bck-mcp' ) );
		}
		ignore_user_abort( true );
		$extended = function_exists( 'set_time_limit' ) ? @set_time_limit( 0 ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$file     = Workdir::sub( 'diagnostics' ) . '/limit-' . $mode . '.json';
		$t0       = microtime( true );
		$c0       = Selftest::cpu();
		$state    = array(
			'mode'               => $mode,
			'wall'               => 0,
			'cpu'                => null === $c0 ? null : 0,
			'updated'            => time(),
			'done'               => false,
			'error'              => '',
			'set_time_limit'     => (bool) $extended,
			'max_execution_time' => (string) ini_get( 'max_execution_time' ),
		);
		self::write_json( $file, $state );

		register_shutdown_function(
			function () use ( $file, &$state ) {
				if ( $state['done'] ) {
					return;
				}
				$e                = error_get_last();
				$state['error']   = $e ? $e['message'] : __( 'Process ended without a message', 'bck-mcp' );
				$state['updated'] = time();
				self::write_json( $file, $state );
			}
		);

		$last = -1.0;
		while ( true ) {
			$wall = microtime( true ) - $t0;
			if ( $wall >= self::LIMIT_SECONDS ) {
				break;
			}
			if ( 'cpu' === $mode ) {
				$x = '';
				for ( $i = 0; $i < 20000; $i++ ) {
					$x = md5( $x . $i );
				}
			} else {
				usleep( 200000 );
			}
			if ( $wall - $last >= 1.0 ) {
				$c                = Selftest::cpu();
				$state['wall']    = round( $wall, 1 );
				$state['cpu']     = ( null === $c || null === $c0 ) ? null : round( $c - $c0, 1 );
				$state['updated'] = time();
				self::write_json( $file, $state );
				$last = $wall;
			}
		}
		$c                = Selftest::cpu();
		$state['wall']    = round( microtime( true ) - $t0, 1 );
		$state['cpu']     = ( null === $c || null === $c0 ) ? null : round( $c - $c0, 1 );
		$state['done']    = true;
		$state['updated'] = time();
		self::write_json( $file, $state );
	}

	/**
	 * Progress of the time-limit run; stores the result when both workers have ended.
	 *
	 * @return array
	 * @throws \RuntimeException If no run exists.
	 */
	public static function limit_status() {
		$run = get_transient( 'bck_mcp_limit' );
		if ( ! is_array( $run ) ) {
			throw new \RuntimeException( __( 'No test started, or the test has expired.', 'bck-mcp' ) );
		}
		$dir = Workdir::sub( 'diagnostics' );
		$out = array(
			'workers'  => array(),
			'finished' => true,
		);
		foreach ( array( 'cpu', 'idle' ) as $m ) {
			$s = self::read_json( $dir . '/limit-' . $m . '.json' );
			if ( ! $s ) {
				$state = ( time() - (int) $run['started'] ) > 20 ? 'missing' : 'starting';
				if ( 'starting' === $state ) {
					$out['finished'] = false;
				}
				$out['workers'][ $m ] = array( 'state' => $state );
				continue;
			}
			$age = time() - (int) $s['updated'];
			if ( ! empty( $s['done'] ) ) {
				$s['state'] = 'done';
			} elseif ( '' !== (string) $s['error'] || $age > 6 ) {
				$s['state'] = 'stopped';
			} else {
				$s['state']      = 'running';
				$out['finished'] = false;
			}
			$out['workers'][ $m ] = $s;
		}
		if ( $out['finished'] ) {
			$rows = self::limit_rows( $out['workers'] );
			if ( empty( $run['saved'] ) ) {
				Selftest::save( 'limit', $rows );
				$run['saved'] = true;
				set_transient( 'bck_mcp_limit', $run, 30 * MINUTE_IN_SECONDS );
			}
			$out['rows'] = $rows;
		}
		return $out;
	}

	/**
	 * Result rows of the time-limit run.
	 *
	 * @param array $w Worker states keyed by mode.
	 * @return array Rows.
	 */
	private static function limit_rows( $w ) {
		$rows   = array();
		$labels = array(
			'cpu'  => __( 'Run with CPU load', 'bck-mcp' ),
			'idle' => __( 'Run without CPU load', 'bck-mcp' ),
		);
		$cs = $w['cpu']['state'];
		$is = $w['idle']['state'];
		// A run the server stops is the measurement itself, not a fault: it shows where the
		// limit lies. Only the result row below judges, so a stopped run carries no state.
		$expected = 'done' !== $cs && 'missing' !== $cs && 'missing' !== $is;
		foreach ( $labels as $m => $label ) {
			$s = $w[ $m ];
			if ( 'missing' === $s['state'] ) {
				$rows[] = Selftest::row( $label, __( 'not started', 'bck-mcp' ), 'bad', __( 'The call did not reach the server.', 'bck-mcp' ) );
				continue;
			}
			/* translators: %s: seconds, e.g. 12.3 s */
			$cpu = null === $s['cpu'] ? __( 'CPU time unknown', 'bck-mcp' ) : sprintf( __( '%s CPU time', 'bck-mcp' ), Selftest::secs( (float) $s['cpu'] ) );
			if ( 'done' === $s['state'] ) {
				/* translators: 1: seconds of the test, 2: CPU time used, e.g. 12.3 s CPU time */
				$rows[] = Selftest::row( $label, sprintf( __( 'full %1$s s without being stopped (%2$s)', 'bck-mcp' ), number_format_i18n( self::LIMIT_SECONDS ), $cpu ), 'ok' );
				continue;
			}
			$note = $expected ? __( 'Stopped by the server. This is intended: this is where the measured limit lies.', 'bck-mcp' ) : __( 'Ended without a message, probably by the server.', 'bck-mcp' );
			if ( '' !== (string) $s['error'] ) {
				/* translators: %s: message of PHP or the server */
				$note = sprintf( __( 'Message: %s', 'bck-mcp' ), $s['error'] );
			}
			/* translators: 1: seconds of clock time, e.g. 31.2 s, 2: CPU time used, e.g. 12.3 s CPU time */
			$rows[] = Selftest::row( $label, sprintf( __( 'stopped after %1$s clock time (%2$s)', 'bck-mcp' ), Selftest::secs( (float) $s['wall'] ), $cpu ), 'info', $note );
		}

		if ( 'missing' === $cs || 'missing' === $is ) {
			$c = array( __( 'Test incomplete', 'bck-mcp' ), 'bad', __( 'At least one run did not arrive. Repeat the test.', 'bck-mcp' ) );
		} elseif ( 'done' === $cs && 'done' === $is ) {
			/* translators: %s: seconds of the test */
			$c = array( sprintf( __( 'No limit up to %s s', 'bck-mcp' ), number_format_i18n( self::LIMIT_SECONDS ) ), 'ok', __( 'Steps of 20 s have plenty of room.', 'bck-mcp' ) );
		} elseif ( 'done' !== $cs && 'done' === $is ) {
			$lim = null === $w['cpu']['cpu'] ? (float) $w['cpu']['wall'] : (float) $w['cpu']['cpu'];
			/* translators: %s: seconds, e.g. 31.2 s */
			$c = array( sprintf( __( 'CPU time limit at about %s', 'bck-mcp' ), Selftest::secs( $lim ) ), $lim >= 30 ? 'ok' : 'warn', __( 'Waiting does not count. Steps with at most 15 s of CPU time are safe.', 'bck-mcp' ) );
		} elseif ( 'done' !== $cs && 'done' !== $is ) {
			$lim = min( (float) $w['cpu']['wall'], (float) $w['idle']['wall'] );
			/* translators: %s: seconds, e.g. 31.2 s */
			$c = array( sprintf( __( 'Clock time limit at about %s', 'bck-mcp' ), Selftest::secs( $lim ) ), $lim >= 30 ? 'ok' : 'warn', __( 'Waiting counts too. Steps with at most 20 s of clock time are safe.', 'bck-mcp' ) );
		} else {
			$c = array( __( 'Result unclear', 'bck-mcp' ), 'warn', __( 'Only the run without CPU load was stopped. Repeat the test.', 'bck-mcp' ) );
		}
		$rows[] = Selftest::row( __( 'Result', 'bck-mcp' ), $c[0], $c[1], $c[2] );

		$ref = 'missing' !== $cs ? $w['cpu'] : $w['idle'];
		if ( isset( $ref['max_execution_time'] ) ) {
			/* translators: %s: value of max_execution_time in seconds */
			$value  = ! empty( $ref['set_time_limit'] ) ? __( 'max_execution_time %s s, extending it worked', 'bck-mcp' ) : __( 'max_execution_time %s s, extending it is not possible', 'bck-mcp' );
			$rows[] = Selftest::row( __( 'PHP setting', 'bck-mcp' ), sprintf( $value, $ref['max_execution_time'] ), 'info' );
		}
		return $rows;
	}

	/**
	 * Write JSON atomically (temp file, then rename).
	 *
	 * @param string $file File.
	 * @param array  $data Data.
	 */
	private static function write_json( $file, $data ) {
		$tmp = $file . '.tmp';
		if ( false !== file_put_contents( $tmp, wp_json_encode( $data ) ) ) {
			@rename( $tmp, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Read JSON written by write_json().
	 *
	 * @param string $file File.
	 * @return array|null
	 */
	private static function read_json( $file ) {
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$d = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $d ) ? $d : null;
	}
}

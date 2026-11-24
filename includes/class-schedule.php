<?php
/**
 * Schedule: the nightly run, retries, error mails and tidying the server.
 *
 * - Every night at the set time (default 01:00): Sunday a full backup, the other days a daily
 *   backup against the full backup of the same week. Without a full backup since Sunday the run
 *   makes a full backup.
 * - The start comes from WP-Cron (every 5 minutes, only on page views; at night the start can be
 *   late) or, when set up, from the external cron job in the hosting account (on time). After the
 *   start the run drives itself by calling the site.
 * - A failed backup is tried again after 30 minutes, at most three times a night. A failed upload
 *   is tried again every 30 minutes, at most six times a day.
 * - Mail when the third attempt of a night fails, when the upload keeps failing, and when no
 *   backup has reached Google Drive for 26 hours. Each problem mails at most once a day. Mails go
 *   out in the language of the site.
 * - After a successful upload only the current week stays on the server: the newest full backup
 *   and its daily backups. Older ones are deleted on the server once they are checked in Drive.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nightly schedule.
 */
class Schedule {

	const OPTION              = 'bck_mcp_schedule';
	const STATE               = 'bck_mcp_schedule_state';
	const MAX_ATTEMPTS        = 3;
	const PAUSE               = 1800;
	const MAX_UPLOAD_ATTEMPTS = 6;
	const STALE               = 93600; // 26 hours.

	/**
	 * Hooks: the five-minute WP-Cron event of the plugin, after the engine's watchdog.
	 */
	public static function init() {
		add_action( CRON_HOOK, array( __CLASS__, 'tick' ), 20 );
	}

	/* ------------------------------------------------------------------ */
	/* Settings and state                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Settings.
	 *
	 * @return array enabled, time (HH:MM), mail ('' = admin address), since (switched on),
	 *               set_by (set by the hub: label, time, change (enabled | time), previous_time).
	 */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'enabled' => 0,
				'time'    => '01:00',
				'mail'    => '',
				'since'   => 0,
				'set_by'  => array(),
			),
			is_array( $s ) ? $s : array()
		);
	}

	/**
	 * Who set the schedule as it is now, as a sentence for the settings page; '' when it was set
	 * on this site.
	 *
	 * @return string
	 */
	public static function set_by_text() {
		$s  = self::settings();
		$by = (array) $s['set_by'];
		if ( empty( $s['enabled'] ) || empty( $by['time'] ) ) {
			return '';
		}
		$label    = isset( $by['label'] ) ? (string) $by['label'] : '';
		$previous = isset( $by['previous_time'] ) ? (string) $by['previous_time'] : '';
		$date     = wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $by['time'] );
		$clock    = wp_date( 'H:i', (int) $by['time'] );
		if ( isset( $by['change'] ) && 'time' === $by['change'] ) {
			if ( '' !== $label && '' !== $previous ) {
				/* translators: 1: new time, e.g. 02:00, 2: name of the hub site, 3: date, 4: time of the change, e.g. 14:05, 5: previous time, e.g. 01:00 */
				return sprintf( __( 'Time set to %1$s by the hub %2$s on %3$s at %4$s (previously %5$s).', 'bck-mcp' ), $s['time'], $label, $date, $clock, $previous );
			}
			if ( '' !== $label ) {
				/* translators: 1: new time, e.g. 02:00, 2: name of the hub site, 3: date, 4: time of the change, e.g. 14:05 */
				return sprintf( __( 'Time set to %1$s by the hub %2$s on %3$s at %4$s.', 'bck-mcp' ), $s['time'], $label, $date, $clock );
			}
			if ( '' !== $previous ) {
				/* translators: 1: new time, e.g. 02:00, 2: date, 3: time of the change, e.g. 14:05, 4: previous time, e.g. 01:00 */
				return sprintf( __( 'Time set to %1$s by the hub on %2$s at %3$s (previously %4$s).', 'bck-mcp' ), $s['time'], $date, $clock, $previous );
			}
			/* translators: 1: new time, e.g. 02:00, 2: date, 3: time of the change, e.g. 14:05 */
			return sprintf( __( 'Time set to %1$s by the hub on %2$s at %3$s.', 'bck-mcp' ), $s['time'], $date, $clock );
		}
		if ( '' !== $label ) {
			/* translators: 1: name of the hub site, 2: date, 3: time, e.g. 14:05 */
			return sprintf( __( 'Switched on by the hub %1$s on %2$s at %3$s.', 'bck-mcp' ), $label, $date, $clock );
		}
		/* translators: 1: date, 2: time, e.g. 14:05 */
		return sprintf( __( 'Switched on by the hub on %1$s at %2$s.', 'bck-mcp' ), $date, $clock );
	}

	/**
	 * Save the settings.
	 *
	 * @param bool   $enabled Schedule on.
	 * @param string $time    Time HH:MM.
	 * @param string $mail    Mail address for problems ('' = admin address).
	 * @param string $hub     Label of the hub when it sets the schedule, null on this site.
	 * @return array Settings.
	 * @throws \RuntimeException On invalid input.
	 */
	public static function save_settings( $enabled, $time, $mail, $hub = null ) {
		$time = trim( (string) $time );
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			throw new \RuntimeException( __( 'Please enter the time as HH:MM, for example 01:00.', 'bck-mcp' ) );
		}
		$mail = trim( (string) $mail );
		if ( '' !== $mail && ! is_email( $mail ) ) {
			throw new \RuntimeException( __( 'The email address is not valid.', 'bck-mcp' ) );
		}
		$old = self::settings();
		$new = array(
			'enabled' => $enabled ? 1 : 0,
			'time'    => $time,
			'mail'    => sanitize_email( $mail ),
			'since'   => (int) $old['since'],
			'set_by'  => (array) $old['set_by'],
		);
		if ( $new['enabled'] !== (int) $old['enabled'] || $new['time'] !== (string) $old['time'] ) {
			// The note says who set the schedule as it is now; a change here removes it.
			$new['set_by'] = null === $hub ? array() : array(
				'label'         => (string) $hub,
				'time'          => time(),
				'change'        => $old['enabled'] ? 'time' : 'enabled',
				'previous_time' => $old['enabled'] ? (string) $old['time'] : '',
			);
		}
		if ( $new['enabled'] && ! Keys::active() ) {
			throw new \RuntimeException( __( 'No backup runs without a verified key. Please create and verify a key first.', 'bck-mcp' ) );
		}
		if ( $new['enabled'] && ! $old['enabled'] ) {
			$new['since'] = time();
		}
		update_option( self::OPTION, $new, false );
		Probes::schedule_wp_cron();
		if ( $new['enabled'] && ( ! $old['enabled'] || $old['time'] !== $new['time'] ) ) {
			// When switched on or moved, a time that has already passed today counts from
			// tomorrow: switching on in the afternoon must not start a backup at once. Saving
			// anything else leaves a run that is due today alone.
			$st   = self::state();
			$slot = self::slot( time() );
			if ( time() >= $slot && wp_date( 'Y-m-d', $slot ) !== $st['slot'] ) {
				$st['slot'] = wp_date( 'Y-m-d', $slot );
				$st['done'] = true;
				self::save_state( $st );
			}
		}
		return $new;
	}

	/**
	 * Address for mails.
	 *
	 * @return string
	 */
	public static function recipient() {
		$s = self::settings();
		return '' !== $s['mail'] ? $s['mail'] : (string) get_option( 'admin_email' );
	}

	/**
	 * State of the schedule.
	 *
	 * @return array
	 */
	public static function state() {
		wp_cache_delete( self::STATE, 'options' );
		$s = get_option( self::STATE, array() );
		return array_merge(
			array(
				'slot'            => '',
				'attempt'         => 0,
				'last_attempt'    => 0,
				'done'            => true,
				'run'             => 0,
				'upload_attempts' => 0,
				'last_upload'     => 0,
				'last_success'    => 0,
				'mails'           => array(),
				'last_mail'       => array(),
			),
			is_array( $s ) ? $s : array()
		);
	}

	/**
	 * Save the state.
	 *
	 * @param array $st State.
	 */
	private static function save_state( $st ) {
		update_option( self::STATE, $st, false );
	}

	/**
	 * Merge changes into the state (fresh read, so nothing written meanwhile is lost).
	 *
	 * @param array $changes Changes.
	 * @return array State.
	 */
	private static function change( $changes ) {
		$st = array_merge( self::state(), $changes );
		self::save_state( $st );
		return $st;
	}

	/* ------------------------------------------------------------------ */
	/* Times                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Local date and time of a timestamp.
	 *
	 * @param int $ts Timestamp.
	 * @return \DateTime
	 */
	private static function local( $ts ) {
		$dt = new \DateTime( '@' . (int) $ts );
		$dt->setTimezone( wp_timezone() );
		return $dt;
	}

	/**
	 * The scheduled time on the day of $ts.
	 *
	 * @param int $ts Timestamp.
	 * @return int Timestamp.
	 */
	public static function slot( $ts ) {
		$s  = self::settings();
		$dt = self::local( $ts );
		list( $h, $m ) = array_map( 'intval', explode( ':', $s['time'] ) );
		$dt->setTime( $h, $m, 0 );
		return $dt->getTimestamp();
	}

	/**
	 * Kind of the run at $ts: Sunday full, otherwise daily if a full backup exists since Sunday.
	 *
	 * @param int $ts Timestamp.
	 * @return string full | daily.
	 */
	public static function kind_for( $ts ) {
		$dt  = self::local( $ts );
		$dow = (int) $dt->format( 'w' );
		if ( 0 === $dow ) {
			return 'full';
		}
		$full = Backup_Job::latest_full();
		if ( ! $full ) {
			return 'full';
		}
		$sunday = clone $dt;
		$sunday->setTime( 0, 0, 0 );
		$sunday->modify( '-' . $dow . ' days' );
		return Backup_Job::id_time( $full['id'] ) >= $sunday->getTimestamp() ? 'daily' : 'full';
	}

	/**
	 * Next run.
	 *
	 * @return array|null time (unix), kind, due (time has passed, waiting for WP-Cron); null when
	 *                    the schedule is off.
	 */
	public static function next_run() {
		$s = self::settings();
		if ( ! $s['enabled'] ) {
			return null;
		}
		$st   = self::state();
		$now  = time();
		$slot = self::slot( $now );
		if ( wp_date( 'Y-m-d', $slot ) === $st['slot'] ) {
			$slot = self::slot( $slot + DAY_IN_SECONDS );
		}
		$kind = 'full';
		try {
			$kind = self::kind_for( $slot );
		} catch ( \Throwable $e ) {
			$kind = 'full';
		}
		return array(
			'time' => $slot,
			'kind' => $kind,
			'due'  => $slot <= $now,
		);
	}

	/* ------------------------------------------------------------------ */
	/* WP-Cron                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Every five minutes (WP-Cron, external cron job): start tonight's run, retry, upload what
	 * is missing, watch the age.
	 */
	public static function tick() {
		if ( ! self::claim() ) {
			return; // Another WP-Cron request is in here right now.
		}
		try {
			Engine::catch_up();
			$s = self::settings();
			if ( ! $s['enabled'] || Engine::running() ) {
				return;
			}
			$now  = time();
			$st   = self::state();
			$slot = self::slot( $now );
			$day  = wp_date( 'Y-m-d', $slot );
			if ( $now >= $slot && $st['slot'] !== $day ) {
				self::change(
					array(
						'slot'            => $day,
						'attempt'         => 0,
						'done'            => false,
						'upload_attempts' => 0,
					)
				);
				self::start_backup();
				return;
			}
			if ( $st['slot'] === $day && ! $st['done'] && (int) $st['attempt'] < self::MAX_ATTEMPTS && $now - (int) $st['last_attempt'] >= self::PAUSE ) {
				self::start_backup();
				return;
			}
			if ( Google::is_connected() && (int) $st['upload_attempts'] < self::MAX_UPLOAD_ATTEMPTS && $now - (int) $st['last_upload'] >= self::PAUSE && Upload_Job::pending() ) {
				$number = Runs::open( 'schedule', 'upload' );
				self::start_upload( 'schedule', $number );
				return;
			}
			self::check_stale();
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			Runs::note_error( sprintf( __( 'Schedule: %s', 'bck-mcp' ), $e->getMessage() ) );
		} finally {
			self::release();
		}
	}

	/**
	 * Value of the tick claim held by this request.
	 *
	 * @var string
	 */
	private static $claim = '';

	/**
	 * Only one tick at a time: two overlapping WP-Cron requests must not both start tonight's
	 * run. Direct SQL like the engine lock, expires after 4 minutes.
	 *
	 * @return bool
	 */
	private static function claim() {
		global $wpdb;
		$now   = time();
		$value = ( $now + 240 ) . '|' . bin2hex( random_bytes( 8 ) );
		$ok    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('bck_mcp_tick_claim', %s, 'off')", $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $ok ) {
			$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'bck_mcp_tick_claim' AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d", $value, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( 1 === (int) $ok ) {
			self::$claim = $value;
			return true;
		}
		return false;
	}

	/**
	 * Release the tick claim.
	 */
	private static function release() {
		global $wpdb;
		if ( '' !== self::$claim ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'bck_mcp_tick_claim' AND option_value = %s", self::$claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$claim = '';
		}
	}

	/**
	 * Start the backup of tonight (next attempt).
	 */
	private static function start_backup() {
		$now     = time();
		$st      = self::state();
		$attempt = (int) $st['attempt'] + 1;
		$kind    = 'full';
		try {
			$kind = self::kind_for( $now );
		} catch ( \Throwable $e ) {
			$kind = 'full';
		}
		$number = Runs::open( 'schedule', $kind, $attempt );
		self::change(
			array(
				'attempt'      => $attempt,
				'last_attempt' => $now,
				'run'          => $number,
			)
		);
		try {
			if ( ! Keys::active() ) {
				$link = Hub_Link::get();
				if ( $link && is_array( $link['offer'] ) ) {
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					throw new \RuntimeException( sprintf( __( 'No verified key. The key %s of the hub is waiting to be accepted under bck-mcp, Settings, Key.', 'bck-mcp' ), $link['offer']['fp'] ) );
				}
				throw new \RuntimeException( __( 'No verified key. No backup runs without it.', 'bck-mcp' ) );
			}
			Backup_Job::start( $kind, 'schedule', $number );
		} catch ( \Throwable $e ) {
			Runs::update(
				$number,
				array(
					'backup' => array(
						'status' => 'failed',
						'error'  => $e->getMessage(),
					),
				)
			);
			/* translators: %s: error message */
			Runs::finish( $number, 'failed', sprintf( __( 'Backup: %s', 'bck-mcp' ), $e->getMessage() ) );
			self::backup_failed( $e->getMessage() );
		}
	}

	/**
	 * A scheduled backup failed: mail after the last attempt of the night.
	 *
	 * @param string $error Error text.
	 */
	private static function backup_failed( $error ) {
		$st = self::state();
		if ( (int) $st['attempt'] < self::MAX_ATTEMPTS ) {
			return;
		}
		$switched = switch_to_locale( get_locale() );
		$text     = sprintf(
			/* translators: 1: number of attempts, 2: time of the last attempt, e.g. 02:00 */
			_n( 'The nightly backup failed %1$s time, last at %2$s.', 'The nightly backup failed %1$s times, last at %2$s.', self::MAX_ATTEMPTS, 'bck-mcp' ),
			number_format_i18n( self::MAX_ATTEMPTS ),
			wp_date( 'H:i', (int) $st['last_attempt'] )
		);
		/* translators: %s: error message */
		$text .= "\n\n" . sprintf( __( 'Last error: %s', 'bck-mcp' ), $error );
		$text .= "\n\n" . __( 'There will be no further attempt tonight. Please look at the Backups page.', 'bck-mcp' );
		self::mail( 'night-' . $st['slot'], __( 'Nightly backup failed', 'bck-mcp' ), $text );
		if ( $switched ) {
			restore_previous_locale();
		}
	}

	/**
	 * Start the upload of all pending backups as part of run $number.
	 *
	 * @param string $trigger schedule | manual.
	 * @param int    $number  Run number.
	 */
	private static function start_upload( $trigger, $number ) {
		self::change( array( 'last_upload' => time() ) );
		try {
			Upload_Job::start( $trigger, $number );
		} catch ( \Throwable $e ) {
			Runs::update(
				$number,
				array(
					'upload' => array(
						'status' => 'failed',
						'error'  => $e->getMessage(),
					),
				)
			);
			/* translators: %s: error message */
			Runs::finish( $number, 'failed', sprintf( __( 'Upload: %s', 'bck-mcp' ), $e->getMessage() ) );
			self::upload_failed( $e->getMessage() );
		}
	}

	/**
	 * Count a failed upload; mail when it keeps failing.
	 *
	 * @param string $error Error text.
	 */
	private static function upload_failed( $error ) {
		$st = self::change( array( 'upload_attempts' => (int) self::state()['upload_attempts'] + 1 ) );
		$s  = self::settings();
		if ( ! $s['enabled'] || (int) $st['upload_attempts'] < 3 ) {
			return;
		}
		$switched = switch_to_locale( get_locale() );
		$failed   = (int) $st['upload_attempts'];
		$left     = self::MAX_UPLOAD_ATTEMPTS - $failed;
		$text     = sprintf(
			/* translators: %s: number of failed uploads in a row */
			_n( 'The upload to Google Drive failed %s time in a row. The backups are stored encrypted on the server.', 'The upload to Google Drive failed %s times in a row. The backups are stored encrypted on the server.', $failed, 'bck-mcp' ),
			number_format_i18n( $failed )
		);
		/* translators: %s: error message */
		$text .= "\n\n" . sprintf( __( 'Last error: %s', 'bck-mcp' ), $error );
		if ( $left > 0 ) {
			/* translators: %s: number of attempts left today */
			$text .= "\n\n" . sprintf( _n( 'The plugin keeps trying every 30 minutes, %s more time today.', 'The plugin keeps trying every 30 minutes, %s more times today.', $left, 'bck-mcp' ), number_format_i18n( $left ) );
		} else {
			$text .= "\n\n" . __( 'There will be no further attempt today, the next one is tomorrow night.', 'bck-mcp' );
		}
		self::mail( 'upload-' . wp_date( 'Y-m-d' ), __( 'Upload to Google Drive failed', 'bck-mcp' ), $text );
		if ( $switched ) {
			restore_previous_locale();
		}
	}

	/**
	 * Mail when nothing reached Google Drive for 26 hours (schedule on).
	 */
	private static function check_stale() {
		$s     = self::settings();
		$st    = self::state();
		$since = max( (int) $s['since'], (int) $st['last_success'] );
		if ( ! $s['enabled'] || time() - $since < self::STALE ) {
			return;
		}
		$switched = switch_to_locale( get_locale() );
		/* translators: %s: date and time */
		$text = sprintf( __( 'No backup has fully reached Google Drive since %s.', 'bck-mcp' ), wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), $since ) );
		$last = Runs::latest( 1 );
		if ( $last && '' !== (string) $last[0]['error'] ) {
			/* translators: %s: error message of the last run */
			$text .= "\n\n" . sprintf( __( 'Last run: %s', 'bck-mcp' ), $last[0]['error'] );
		}
		if ( ! Google::is_connected() ) {
			$text .= "\n\n" . __( 'The site is not connected to Google Drive.', 'bck-mcp' );
		}
		self::mail( 'stale', __( 'No backup in Google Drive for more than 26 hours', 'bck-mcp' ), $text );
		if ( $switched ) {
			restore_previous_locale();
		}
	}

	/* ------------------------------------------------------------------ */
	/* End of a job                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Log an ended job and start the follow-up: after a backup the upload, after the upload
	 * the tidying of the server.
	 *
	 * @param array $job Job.
	 */
	public static function job_ended( $job ) {
		$type = (string) $job['type'];
		if ( ! in_array( $type, array( 'backup', 'upload' ), true ) ) {
			return;
		}
		$number    = isset( $job['run'] ) ? (int) $job['run'] : 0;
		$scheduled = isset( $job['trigger'] ) && 'schedule' === $job['trigger'];
		$info      = Runs::job_info( $job );

		if ( 'backup' === $type ) {
			if ( 'done' === $job['status'] ) {
				$stats = Backup_Job::run_stats( (string) $job['id'] );
				$info  = array_merge(
					$info,
					array(
						'files'         => isset( $stats['files'] ) ? (int) $stats['files'] : 0,
						'bytes'         => isset( $stats['bytes'] ) ? (int) $stats['bytes'] : 0,
						'size'          => isset( $stats['size'] ) ? (int) $stats['size'] : 0,
						'deleted'       => isset( $stats['deleted'] ) ? (int) $stats['deleted'] : 0,
						'warning_count' => isset( $stats['warning_count'] ) ? (int) $stats['warning_count'] : 0,
					)
				);
			}
			Runs::update(
				$number,
				array(
					'id'     => (string) $job['id'],
					'backup' => $info,
				)
			);
			if ( $scheduled && (int) self::state()['run'] === $number && 'failed' !== $job['status'] ) {
				self::change( array( 'done' => true ) );
			}
			if ( 'done' === $job['status'] ) {
				if ( Google::is_connected() ) {
					self::start_upload( $scheduled ? 'schedule' : 'manual', $number );
				} else {
					Runs::update( $number, array( 'note' => __( 'Only on the server: the site is not connected to Google Drive.', 'bck-mcp' ) ) );
					Runs::finish( $number, 'ok' );
				}
			} elseif ( 'failed' === $job['status'] ) {
				/* translators: %s: error message */
				Runs::finish( $number, 'failed', sprintf( __( 'Backup: %s', 'bck-mcp' ), $job['error'] ) );
				if ( $scheduled ) {
					self::backup_failed( (string) $job['error'] );
				}
			} else {
				Runs::finish( $number, 'cancelled' );
			}
			return;
		}

		Runs::update(
			$number,
			array(
				'upload' => array_merge(
					$info,
					array(
						'backups'         => count( (array) $job['ok'] ),
						'bytes'           => (int) $job['bytes'],
						'part_count'      => (int) $job['part_count'],
						'network_seconds' => round( (float) $job['network_seconds'], 1 ),
						'network_errors'  => (int) $job['network_errors'],
					)
				),
			)
		);
		if ( 'done' === $job['status'] ) {
			Runs::finish( $number, 'ok' );
			self::change(
				array(
					'upload_attempts' => 0,
					'last_success'    => time(),
				)
			);
			$n = self::tidy();
			if ( $n ) {
				/* translators: %s: number of deleted backups */
				Runs::update( $number, array( 'note' => sprintf( _n( '%s older backup deleted on the server, it is checked and stored in Google Drive.', '%s older backups deleted on the server, they are checked and stored in Google Drive.', $n, 'bck-mcp' ), number_format_i18n( $n ) ) ) );
			}
		} elseif ( 'failed' === $job['status'] ) {
			/* translators: %s: error message */
			Runs::finish( $number, 'failed', sprintf( __( 'Upload: %s', 'bck-mcp' ), $job['error'] ) );
			self::upload_failed( (string) $job['error'] );
		} else {
			Runs::finish( $number, 'cancelled' );
		}
	}

	/**
	 * Keep only the current week on the server: delete older backups that are checked in Drive.
	 *
	 * @return int Number of deleted backups.
	 */
	public static function tidy() {
		$dl = get_option( Download::OPTION );
		if ( is_array( $dl ) && isset( $dl['state'], $dl['beat'] ) && 'running' === $dl['state'] && time() - (int) $dl['beat'] < 120 ) {
			return 0; // A download is streaming a backup right now.
		}
		$full = Backup_Job::latest_full();
		if ( ! $full ) {
			return 0;
		}
		$idx = Upload_Job::index();
		$n   = 0;
		foreach ( Backup_Job::local() as $b ) {
			if ( ! $b['header'] || 'ok' !== $b['drive']['status'] || $b['id'] === $full['id'] || Backup_Job::id_time( $b['id'] ) >= Backup_Job::id_time( $full['id'] ) ) {
				continue;
			}
			$check = isset( $idx[ $b['id'] ]['check']['status'] ) ? (string) $idx[ $b['id'] ]['check']['status'] : 'ok';
			if ( ! isset( $idx[ $b['id'] ] ) || 'ok' !== $check ) {
				continue; // Not (or no longer) complete in Drive: keep the copy on the server.
			}
			Backup_Job::delete_local( $b['id'] );
			++$n;
		}
		return $n;
	}

	/* ------------------------------------------------------------------ */
	/* Manual starts                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Backup started on the page.
	 *
	 * @param string $kind full | daily.
	 */
	public static function manual_backup( $kind ) {
		$number = Runs::open( 'manual', $kind );
		try {
			Backup_Job::start( $kind, 'manual', $number );
		} catch ( \Throwable $e ) {
			Runs::drop( $number );
			throw $e;
		}
	}

	/**
	 * Upload started on the page.
	 *
	 * @throws \RuntimeException When the site is not connected to Google Drive.
	 */
	public static function manual_upload() {
		if ( ! Google::is_connected() ) {
			throw new \RuntimeException( __( 'Not connected to Google Drive.', 'bck-mcp' ) );
		}
		$number = Runs::open( 'manual', 'upload' );
		try {
			Upload_Job::start( 'manual', $number );
		} catch ( \Throwable $e ) {
			Runs::drop( $number );
			throw $e;
		}
		self::change( array( 'last_upload' => time() ) );
	}

	/* ------------------------------------------------------------------ */
	/* Mail and status                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Send a problem mail, at most once a day per key. The footer is written in the language of
	 * the site; callers build subject and text in it too (switch_to_locale( get_locale() )).
	 *
	 * @param string $key     Problem key (night-<Y-m-d>, upload-<Y-m-d>, stale, test).
	 * @param string $subject Subject (without prefix).
	 * @param string $text    Text.
	 * @param bool   $force   Send even if sent recently (test mail).
	 * @return bool Sent.
	 */
	public static function mail( $key, $subject, $text, $force = false ) {
		$st   = self::state();
		$last = isset( $st['mails'][ $key ] ) ? (int) $st['mails'][ $key ] : 0;
		if ( ! $force && time() - $last < DAY_IN_SECONDS - 600 ) {
			return false;
		}
		$switched = switch_to_locale( get_locale() );
		$to       = self::recipient();
		/* translators: %s: link to the Backups page in WordPress */
		$body  = $text . "\n\n" . sprintf( __( 'Status and log: %s', 'bck-mcp' ), admin_url( 'admin.php?page=' . Admin_Backup::SLUG ) ) . "\n";
		/* translators: %s: address of the site */
		$body .= sprintf( __( 'Site: %s', 'bck-mcp' ), home_url() ) . "\n";
		$body .= 'bck-mcp ' . VERSION . "\n\n";
		$body .= __( 'You get this mail at most once a day for each problem.', 'bck-mcp' );
		if ( $switched ) {
			restore_previous_locale();
		}
		$ok    = wp_mail( $to, '[bck-mcp] ' . Google::site_label() . ': ' . $subject, $body );
		$mails = (array) $st['mails'];

		$mails[ $key ] = time();
		foreach ( $mails as $k => $t ) {
			if ( time() - (int) $t > 8 * DAY_IN_SECONDS ) {
				unset( $mails[ $k ] );
			}
		}
		self::change(
			array(
				'mails'     => $mails,
				'last_mail' => array(
					'time'    => time(),
					'subject' => $subject,
					'to'      => $to,
					'ok'      => (bool) $ok,
				),
			)
		);
		return (bool) $ok;
	}

	/**
	 * Open problems, for the status page, the hub and the MCP server.
	 *
	 * @return array List of array( 'code' => string, 'text' => string ). Codes: schedule_off,
	 *               no_key, no_drive, stale, run_failed, pending_uploads, pending_error,
	 *               drive_check.
	 */
	public static function problems() {
		$out = array();
		$s   = self::settings();
		$st  = self::state();
		if ( ! $s['enabled'] ) {
			$out[] = self::problem( 'schedule_off', __( 'The schedule is switched off.', 'bck-mcp' ) );
		}
		if ( ! Keys::active() ) {
			$out[] = self::problem( 'no_key', __( 'No verified key.', 'bck-mcp' ) );
		}
		if ( ! Google::is_connected() ) {
			$out[] = self::problem( 'no_drive', __( 'Not connected to Google Drive.', 'bck-mcp' ) );
		}
		if ( $s['enabled'] ) {
			$since = max( (int) $s['since'], (int) $st['last_success'] );
			if ( time() - $since >= self::STALE ) {
				/* translators: %s: date and time */
				$out[] = self::problem( 'stale', sprintf( __( 'No complete backup in Google Drive since %s.', 'bck-mcp' ), wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), $since ) ) );
			}
		}
		$last = Runs::latest( 1 );
		if ( $last && 'failed' === $last[0]['status'] ) {
			/* translators: %s: error message of the last run */
			$out[] = self::problem( 'run_failed', sprintf( __( 'The last run failed: %s', 'bck-mcp' ), $last[0]['error'] ) );
		}
		if ( ! Engine::running() ) {
			try {
				$pending = Upload_Job::pending();
				if ( $pending && Google::is_connected() ) {
					$n = count( $pending );
					/* translators: %s: number of backups */
					$out[] = self::problem( 'pending_uploads', sprintf( _n( '%s backup on the server is not in Google Drive yet.', '%s backups on the server are not in Google Drive yet.', $n, 'bck-mcp' ), number_format_i18n( $n ) ) );
				}
			} catch ( \Throwable $e ) {
				$out[] = self::problem( 'pending_error', $e->getMessage() );
			}
		}
		foreach ( Upload_Job::summary()['problems'] as $p ) {
			/* translators: %s: problem found in the last check of Google Drive */
			$out[] = self::problem( 'drive_check', sprintf( __( 'Google Drive: %s', 'bck-mcp' ), $p ) );
		}
		return $out;
	}

	/**
	 * One entry of the problems list.
	 *
	 * @param string $code Code.
	 * @param string $text Text.
	 * @return array
	 */
	private static function problem( $code, $text ) {
		return array(
			'code' => $code,
			'text' => (string) $text,
		);
	}
}

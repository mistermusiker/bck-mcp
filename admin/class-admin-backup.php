<?php
/**
 * Page "Backups": the state of this site at a glance, its backups (on the server and in
 * Google Drive) grouped by full backup, starting a backup by hand, and the recent runs. It is
 * the first page of the menu, except on the hub, where All sites comes first.
 * The key and the schedule are set on the page Settings, the tests live on the page
 * Diagnostics, opening a backup as a test and the check in Google Drive on the page Restore;
 * their AJAX handlers stay here.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page "Backups".
 */
class Admin_Backup {

	const SLUG  = 'bck-mcp';
	const NONCE = 'bck_mcp_backup';

	/**
	 * Hooks (the page itself is registered by Admin::menu).
	 */
	public static function init() {
		foreach ( array( 'key_generate', 'key_discard', 'key_verify', 'backup_start', 'job_status', 'job_cancel', 'backup_delete', 'verify_start', 'download_prepare', 'download_status', 'schedule_save', 'updates_save', 'mail_test', 'upload_start', 'drive_check', 'test_kill' ) as $a ) {
			add_action( 'wp_ajax_bck_mcp_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_post_bck_mcp_download', array( __CLASS__, 'download' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Status chip.
	 *
	 * @param string $status ok | warn | bad | info.
	 * @param string $label  Text.
	 * @return string
	 */
	private static function chip( $status, $label ) {
		return Ui::chip( $status, $label );
	}

	/**
	 * Date and time.
	 *
	 * @param int $t Timestamp.
	 * @return string
	 */
	private static function when( $t ) {
		return $t ? Ui::date_time( (int) $t ) : '-';
	}

	/**
	 * Weekday, date and time, e.g. "Sat 2026-11-21, 01:42".
	 *
	 * @param int $t Timestamp.
	 * @return string
	 */
	private static function day_time( $t ) {
		return $t ? Ui::day_date_time( (int) $t ) : '-';
	}

	/**
	 * Name of a run kind or backup kind.
	 *
	 * @param string $kind full | daily | upload | schedule_change.
	 * @return string
	 */
	private static function kind_label( $kind ) {
		switch ( $kind ) {
			case 'full':
				return __( 'Full backup', 'bck-mcp' );
			case 'daily':
				return __( 'Daily backup', 'bck-mcp' );
			case 'upload':
				return __( 'Upload only', 'bck-mcp' );
			case 'schedule_change':
				return __( 'Schedule changed', 'bck-mcp' );
		}
		return (string) $kind;
	}

	/**
	 * Result of a run or a run part as a word inside a sentence.
	 *
	 * @param string $status ok | failed | cancelled | running.
	 * @return string
	 */
	private static function result_word( $status ) {
		switch ( $status ) {
			case 'ok':
				return _x( 'OK', 'run result in text', 'bck-mcp' );
			case 'failed':
				return _x( 'failed', 'run result in text', 'bck-mcp' );
			case 'cancelled':
				return _x( 'cancelled', 'run result in text', 'bck-mcp' );
			case 'running':
				return _x( 'running', 'run result in text', 'bck-mcp' );
		}
		return (string) $status;
	}

	/**
	 * How much later than planned a scheduled run started, in seconds (0 for other runs).
	 *
	 * @param array $run Run.
	 * @return int
	 */
	public static function plan_delay( $run ) {
		if ( 'schedule' !== $run['trigger'] || (int) $run['attempt'] > 1 || ! in_array( $run['kind'], array( 'full', 'daily' ), true ) ) {
			return 0;
		}
		$start = (int) $run['start'];
		$slot  = Schedule::slot( $start );
		if ( $slot > $start ) {
			$slot -= DAY_IN_SECONDS;
		}
		return max( 0, $start - $slot );
	}

	/**
	 * Delay as text, '' below ten minutes.
	 *
	 * @param int $secs Seconds.
	 * @return string
	 */
	private static function delay_text( $secs ) {
		if ( $secs < 600 ) {
			return '';
		}
		if ( $secs < 2 * HOUR_IN_SECONDS ) {
			/* translators: %s: number of minutes */
			return sprintf( __( '%s min late', 'bck-mcp' ), number_format_i18n( round( $secs / 60 ) ) );
		}
		/* translators: %s: number of hours */
		return sprintf( __( '%s h late', 'bck-mcp' ), number_format_i18n( round( $secs / HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Notice about the last job when it failed or was cancelled, '' otherwise.
	 *
	 * @param array $job Engine status.
	 * @return string HTML.
	 */
	private static function job_notice( $job ) {
		if ( ! in_array( $job['status'], array( 'failed', 'cancelled' ), true ) ) {
			return '';
		}
		$when  = self::when( $job['updated'] );
		$error = (string) $job['error'];
		if ( 'failed' === $job['status'] ) {
			if ( '' !== $error ) {
				/* translators: 1: date and time, 2: error message */
				$text = sprintf( __( 'The last job failed (%1$s): %2$s', 'bck-mcp' ), $when, $error );
			} else {
				/* translators: %s: date and time */
				$text = sprintf( __( 'The last job failed (%s).', 'bck-mcp' ), $when );
			}
		} elseif ( '' !== $error ) {
			/* translators: 1: date and time, 2: error message */
			$text = sprintf( __( 'The last job was cancelled (%1$s): %2$s', 'bck-mcp' ), $when, $error );
		} else {
			/* translators: %s: date and time */
			$text = sprintf( __( 'The last job was cancelled (%s).', 'bck-mcp' ), $when );
		}
		return '<div class="notice notice-' . ( 'failed' === $job['status'] ? 'error' : 'warning' ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		$active  = Keys::active();
		$job     = Engine::status();
		$problem = '';
		$local   = array();
		$full    = null;
		$waiting = array();
		try {
			$local   = Backup_Job::local();
			$full    = Backup_Job::latest_full();
			$waiting = Upload_Job::pending();
		} catch ( \Throwable $e ) {
			$problem = $e->getMessage();
		}
		$running   = 'running' === $job['status'];
		$connected = Google::is_connected();
		$upload    = '';
		if ( $waiting && $connected ) {
			/* translators: %s: number of backups waiting for the upload */
			$upload = '<button type="button" class="button" id="bck-upload-start"' . disabled( $running, true, false ) . '>' . esc_html( sprintf( __( 'Upload (%s)', 'bck-mcp' ), number_format_i18n( count( $waiting ) ) ) ) . '</button>';
		}
		$actions = $upload
			. '<button type="button" class="button" data-backup="daily"' . disabled( ! $active || ! $full || $running, true, false ) . '>' . esc_html__( 'Daily backup now', 'bck-mcp' ) . '</button>'
			. '<button type="button" class="button button-primary" data-backup="full"' . disabled( ! $active || $running, true, false ) . '>' . esc_html__( 'Full backup now', 'bck-mcp' ) . '</button>'
			. '<button type="button" class="button" id="bck-job-cancel"' . ( $running ? '' : ' hidden' ) . '>' . esc_html__( 'Cancel', 'bck-mcp' ) . '</button>';
		?>
		<div class="wrap bck-wrap bck-wrap--wide">
			<?php
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo Ui::title( __( 'Backups', 'bck-mcp' ), __( 'Every night bck-mcp backs up this site to Google Drive, encrypted. Here you see all backups and can start one by hand when needed. Google only sees encrypted files; a backup can only be opened with your key line.', 'bck-mcp' ) );
			echo Admin::notices();
			echo self::job_notice( $job );
			if ( '' !== $problem ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $problem ) . '</p></div>';
			}
			echo Ui::stats( self::stat_cards( $active, Keys::pending(), $job ) );
			echo self::hints_section();
			echo Ui::open( 'bck-backups-card', __( 'Backups of this site', 'bck-mcp' ), $actions )
				. Ui::lead( __( 'A full backup on Sundays, on the other days a daily backup with everything that is new or changed since the full backup. Every backup goes to Google Drive right after it is made and is checked there. Only the current week stays on the server; older backups are only in Google Drive.', 'bck-mcp' ) );
			?>
			<p class="bck-progress" id="bck-job-progress" <?php echo $running ? '' : 'hidden'; ?>><?php echo esc_html( $running ? $job['text'] : '' ); ?></p>
			<p class="bck-progress" id="bck-download-status" hidden></p>
			<div class="bck-result"><?php echo self::backups_html( $local, $active ); ?></div>
			<?php
			echo Ui::close();
			echo '<p class="bck-next-page">' . esc_html__( 'Website down or data lost?', 'bck-mcp' ) . ' <a href="' . esc_url( Admin::url( Admin_Restore::SLUG ) ) . '">' . esc_html__( 'Go to the page Restore', 'bck-mcp' ) . '</a></p>';
			echo Ui::open( 'bck-runs-card', __( 'Recent runs', 'bck-mcp' ) ) . self::runs_html() . Ui::close();
			// phpcs:enable
			?>
		</div>
		<?php
	}

	/**
	 * Section "Notes": problems of the schedule and week folders due for cleanup. Empty when
	 * there is nothing to say.
	 *
	 * @return string HTML.
	 */
	private static function hints_section() {
		$items = '';
		foreach ( Schedule::problems() as $p ) {
			if ( in_array( $p['code'], array( 'schedule_off', 'no_drive', 'no_key' ), true ) ) {
				continue; // The status cards say this.
			}
			$items .= Ui::status_item( self::chip( 'bad', _x( 'Problem', 'status chip', 'bck-mcp' ) ), esc_html( $p['text'] ) );
		}
		$sum = Upload_Job::summary();
		foreach ( $sum['cleanup'] as $w ) {
			/* translators: %s: name of a week folder in Google Drive, e.g. week-2026-08-02 */
			$text   = sprintf( __( 'The week folder %s in Google Drive is older than 3 months and can be deleted by hand.', 'bck-mcp' ), $w );
			$items .= Ui::status_item( self::chip( 'info', _x( 'Cleanup', 'status chip', 'bck-mcp' ) ), esc_html( $text ) );
		}
		if ( '' === $items ) {
			return '';
		}
		return Ui::open( 'bck-hints', __( 'Notes', 'bck-mcp' ) ) . '<ul class="bck-status">' . $items . '</ul>' . Ui::close();
	}

	/**
	 * The four status cards at the top: last backup, Google Drive, next backup, setup.
	 *
	 * @param array|null $active  Active key.
	 * @param string     $pending Fingerprint of a key waiting for its check, or ''.
	 * @param array      $job     Engine status.
	 * @return array Cards for Ui::stats().
	 */
	private static function stat_cards( $active, $pending, $job ) {
		$cards = array();

		// Last run: the newest run that made or uploaded a backup.
		$run = null;
		foreach ( Runs::latest( 10 ) as $r ) {
			if ( 'schedule_change' !== $r['kind'] ) {
				$run = $r;
				break;
			}
		}
		if ( 'running' === $job['status'] ) {
			$cards[] = array(
				'icon'  => 'update',
				'label' => __( 'Last backup', 'bck-mcp' ),
				'value' => __( 'Running now', 'bck-mcp' ),
				'text'  => __( 'A job is in progress', 'bck-mcp' ),
			);
		} elseif ( ! $run ) {
			$cards[] = array(
				'icon'  => 'backup',
				'label' => __( 'Last backup', 'bck-mcp' ),
				'value' => _x( 'None yet', 'last run', 'bck-mcp' ),
			);
		} else {
			$map     = array(
				'ok'        => array( 'ok', 'yes' ),
				'failed'    => array( 'bad', 'no' ),
				'cancelled' => array( 'warn', 'warning' ),
				'running'   => array( '', 'update' ),
			);
			$m       = isset( $map[ $run['status'] ] ) ? $map[ $run['status'] ] : array( '', 'backup' );
			$late    = self::delay_text( self::plan_delay( $run ) );
			$cards[] = array(
				'state' => $m[0],
				'icon'  => $m[1],
				'label' => __( 'Last backup', 'bck-mcp' ),
				'value' => Ui::short_date_time( (int) $run['start'] ),
				'text'  => self::kind_label( $run['kind'] ) . ', ' . self::result_word( (string) $run['status'] ) . ( '' !== $late ? ', ' . $late : '' ),
			);
		}

		// Google Drive.
		$sum = Upload_Job::summary();
		$chk = Upload_Job::last_check();
		$n   = (int) $sum['backups'];
		if ( ! Google::is_connected() ) {
			$cards[] = array(
				'state' => 'bad',
				'icon'  => 'cloud',
				'label' => 'Google Drive',
				'value' => __( 'Not connected', 'bck-mcp' ),
				'text'  => __( 'Backups stay on the server', 'bck-mcp' ),
			);
		} elseif ( $sum['problems'] ) {
			$bad = count( (array) $sum['problems'] );
			/* translators: %s: number of backups */
			$value = sprintf( _n( '%s backup with a problem', '%s backups with a problem', $bad, 'bck-mcp' ), number_format_i18n( $bad ) );
			/* translators: %s: number of backups */
			$text    = sprintf( _n( '%s backup in total', '%s backups in total', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			$cards[] = array(
				'state' => 'bad',
				'icon'  => 'cloud',
				'label' => 'Google Drive',
				'value' => $value,
				'text'  => $text,
			);
		} elseif ( $n ) {
			if ( $chk ) {
				/* translators: 1: number of backups, 2: date and time of the last check */
				$text = sprintf( _n( '%1$s backup, checked %2$s', '%1$s backups, checked %2$s', $n, 'bck-mcp' ), number_format_i18n( $n ), Ui::short_date_time( (int) $chk['time'] ) );
			} else {
				/* translators: %s: number of backups */
				$text = sprintf( _n( '%s backup', '%s backups', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			}
			$cards[] = array(
				'state' => 'ok',
				'icon'  => 'cloud',
				'label' => 'Google Drive',
				'value' => Selftest::size( (int) $sum['bytes'] ),
				'text'  => $text,
			);
		} else {
			$cards[] = array(
				'icon'  => 'cloud',
				'label' => 'Google Drive',
				'value' => __( 'Connected', 'bck-mcp' ),
				'text'  => __( 'No backup uploaded yet', 'bck-mcp' ),
			);
		}

		// Schedule.
		$s    = Schedule::settings();
		$next = Schedule::next_run();
		if ( $s['enabled'] && $next ) {
			$day  = wp_date( 'Y-m-d', $next['time'] );
			$time = wp_date( 'H:i', $next['time'] );
			if ( wp_date( 'Y-m-d' ) === $day ) {
				/* translators: %s: time, e.g. 01:00 */
				$label = sprintf( __( 'Today %s', 'bck-mcp' ), $time );
			} elseif ( wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) === $day ) {
				/* translators: %s: time, e.g. 01:00 */
				$label = sprintf( __( 'Tomorrow %s', 'bck-mcp' ), $time );
			} else {
				$label = wp_date( 'D H:i', $next['time'] );
			}
			$cards[] = array(
				'icon'  => 'calendar-alt',
				'label' => __( 'Next backup', 'bck-mcp' ),
				'value' => $next['due'] ? __( 'Due', 'bck-mcp' ) : $label,
				'text'  => $next['due'] ? __( 'Starts with the next trigger', 'bck-mcp' ) : ( 'full' === $next['kind'] ? __( 'Full backup', 'bck-mcp' ) : __( 'Daily backup', 'bck-mcp' ) ),
			);
		} else {
			$cards[] = array(
				'state' => 'warn',
				'icon'  => 'calendar-alt',
				'label' => __( 'Next backup', 'bck-mcp' ),
				'value' => __( 'Schedule off', 'bck-mcp' ),
				'text'  => __( 'Backups are only made by hand', 'bck-mcp' ),
			);
		}

		// Setup: key, Google Drive and schedule together.
		$open = array();
		$bad  = false;
		if ( ! $active ) {
			$open[] = '' !== $pending ? __( 'Check key', 'bck-mcp' ) : __( 'Key', 'bck-mcp' );
			$bad    = true;
		}
		if ( ! Google::is_connected() ) {
			$open[] = 'Google Drive';
			$bad    = true;
		}
		if ( ! $s['enabled'] ) {
			$open[] = __( 'Schedule', 'bck-mcp' );
		}
		if ( $open ) {
			/* translators: %s: number of open setup steps */
			$value = sprintf( __( '%s open', 'bck-mcp' ), number_format_i18n( count( $open ) ) );
			/* translators: %s: list of open setup steps, e.g. "Key, Google Drive" */
			$text = sprintf( __( '%s, under Setup', 'bck-mcp' ), implode( ', ', $open ) );
		} else {
			$value = __( 'Complete', 'bck-mcp' );
			$text  = __( 'Key, Google Drive, schedule', 'bck-mcp' );
		}
		$cards[] = array(
			'state' => $open ? ( $bad ? 'bad' : 'warn' ) : 'ok',
			'icon'  => 'admin-settings',
			'label' => __( 'Setup', 'bck-mcp' ),
			'value' => $value,
			'text'  => $text,
		);
		return $cards;
	}

	/**
	 * Table of all keys.
	 *
	 * @param array $keys Keys.
	 * @return string
	 */
	public static function keys_html( $keys ) {
		$states = array(
			'active'  => _x( 'active', 'key state', 'bck-mcp' ),
			'pending' => _x( 'waiting for its check', 'key state', 'bck-mcp' ),
			'old'     => _x( 'old, keep it for older backups', 'key state', 'bck-mcp' ),
		);
		$h      = '<thead><tr><th>' . esc_html_x( 'Key ID', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Created', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Checked', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'State', 'column', 'bck-mcp' ) . '</th></tr></thead><tbody>';
		foreach ( $keys as $k ) {
			$h .= '<tr><td><code>' . esc_html( $k['fp'] ) . '</code></td>'
				. '<td class="bck-nowrap">' . esc_html( self::when( $k['created'] ) ) . '</td>'
				. '<td class="bck-nowrap">' . esc_html( self::when( $k['verified'] ) ) . '</td>'
				. '<td>' . esc_html( isset( $states[ $k['state'] ] ) ? $states[ $k['state'] ] : (string) $k['state'] ) . '</td></tr>';
		}
		return Ui::table( $h . '</tbody>', 'bck-keys' );
	}


	/**
	 * All backups, on the server and in Google Drive, grouped by full backup. The newest week
	 * and every week with a backup on the server are open; older weeks fold into one row.
	 *
	 * @param array      $local  Local backups.
	 * @param array|null $active Active key.
	 * @return string
	 */
	private static function backups_html( $local, $active ) {
		$idx  = Upload_Job::index();
		$runs = array();
		foreach ( Runs::latest( 200 ) as $r ) {
			if ( '' !== (string) $r['id'] ) {
				$runs[ (string) $r['id'] ] = $r;
			}
		}
		$items = array();
		foreach ( $local as $b ) {
			$items[ $b['id'] ] = array(
				'id'    => $b['id'],
				'local' => $b,
				'rec'   => isset( $idx[ $b['id'] ] ) ? $idx[ $b['id'] ] : null,
			);
		}
		foreach ( $idx as $id => $rec ) {
			if ( isset( $items[ $id ] ) || ( isset( $rec['check']['status'] ) && 'removed' === $rec['check']['status'] ) ) {
				continue;
			}
			$items[ $id ] = array(
				'id'    => (string) $id,
				'local' => null,
				'rec'   => $rec,
			);
		}
		if ( ! $items ) {
			return '<p class="bck-empty">' . esc_html__( 'No backup yet. "Full backup now" makes the first one.', 'bck-mcp' ) . '</p>';
		}
		$groups = array();
		foreach ( $items as $id => $it ) {
			$k             = $it['local'] && $it['local']['header'] ? $it['local']['header'] : null;
			$it['kind']    = $k ? (string) $k['kind'] : ( $it['rec'] ? (string) $it['rec']['kind'] : Backup_Job::kind_of( (string) $id ) );
			$it['base_id'] = $k ? (string) $k['base_id'] : ( $it['rec'] ? (string) $it['rec']['base_id'] : '' );
			$it['time']    = Backup_Job::id_time( (string) $id );
			$gid           = 'full' === $it['kind'] || '' === $it['base_id'] ? (string) $id : $it['base_id'];

			$groups[ $gid ][] = $it;
		}
		uksort(
			$groups,
			function ( $a, $b ) {
				return Backup_Job::id_time( $b ) - Backup_Job::id_time( $a );
			}
		);
		$h      = '<thead><tr><th>' . esc_html_x( 'Backup', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Content', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Encrypted', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Duration', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Location', 'column', 'bck-mcp' ) . '</th><th><span class="screen-reader-text">' . esc_html_x( 'Actions', 'column', 'bck-mcp' ) . '</span></th></tr></thead>';
		$first  = true;
		$n      = 0;
		$tot    = array(
			'drive_n' => 0,
			'drive_b' => 0,
			'local_n' => 0,
			'local_b' => 0,
		);
		$active_fp = $active ? (string) $active['fp'] : '';
		foreach ( $groups as $gid => $list ) {
			usort(
				$list,
				function ( $a, $b ) {
					return $b['time'] - $a['time'] ?: strcmp( $b['id'], $a['id'] );
				}
			);
			$bytes      = 0;
			$drive_only = true;
			$has_full   = false;
			$days       = 0;
			foreach ( $list as $it ) {
				$bytes     += $it['local'] ? (int) $it['local']['bytes'] : (int) $it['rec']['bytes'];
				$drive_only = $drive_only && ! $it['local'];
				if ( 'full' === $it['kind'] ) {
					$has_full = true;
				} else {
					++$days;
				}
				if ( $it['rec'] ) {
					++$tot['drive_n'];
					$tot['drive_b'] += (int) $it['rec']['bytes'];
				}
				if ( $it['local'] ) {
					++$tot['local_n'];
					$tot['local_b'] += (int) $it['local']['bytes'];
				}
			}
			$open = $first || ! $drive_only;
			$date = Ui::short_date( Backup_Job::id_time( (string) $gid ) );
			if ( ! $has_full ) {
				/* translators: %s: date of the full backup */
				$label = sprintf( __( 'Daily backups for the full backup of %s', 'bck-mcp' ), $date );
			} elseif ( $days ) {
				/* translators: 1: date of the full backup, 2: number of daily backups */
				$label = sprintf( _n( 'Full backup of %1$s with %2$s daily backup', 'Full backup of %1$s with %2$s daily backups', $days, 'bck-mcp' ), $date, number_format_i18n( $days ) );
			} else {
				/* translators: %s: date of the full backup */
				$label = sprintf( __( 'Full backup of %s', 'bck-mcp' ), $date );
			}
			if ( $drive_only ) {
				/* translators: %s: size, e.g. 1.2 GB */
				$sub = sprintf( __( '%s in total, only in Google Drive', 'bck-mcp' ), Selftest::size( $bytes ) );
			} else {
				/* translators: %s: size, e.g. 1.2 GB */
				$sub = sprintf( __( '%s in total', 'bck-mcp' ), Selftest::size( $bytes ) );
			}
			$h .= '<tbody class="bck-group"' . ( $open ? '' : ' data-closed="1"' ) . '>'
				. '<tr class="bck-group-head"><td colspan="6"><button type="button" class="bck-group-toggle" aria-expanded="' . ( $open ? 'true' : 'false' ) . '">'
				. '<span class="dashicons dashicons-arrow-' . ( $open ? 'down' : 'right' ) . '-alt2" aria-hidden="true"></span>' . esc_html( $label ) . '</button>'
				. '<span class="bck-group-sub">' . esc_html( $sub ) . '</span></td></tr>';
			foreach ( $list as $it ) {
				$h .= self::backup_row( $it, isset( $runs[ $it['id'] ] ) ? $runs[ $it['id'] ] : null, $active_fp );
			}
			$h    .= '</tbody>';
			$first = false;
			++$n;
		}
		/* translators: 1: number of backups, 2: size, e.g. 1.2 GB */
		$foot = sprintf( _n( 'In Google Drive: %1$s backup, %2$s.', 'In Google Drive: %1$s backups, %2$s.', $tot['drive_n'], 'bck-mcp' ), number_format_i18n( $tot['drive_n'] ), Selftest::size( $tot['drive_b'] ) );
		/* translators: 1: number of backups, 2: size, e.g. 1.2 GB, 3: name of the working folder */
		$foot .= ' ' . sprintf( _n( 'On the server: %1$s backup, %2$s, in the working folder %3$s/backups, locked from outside.', 'On the server: %1$s backups, %2$s, in the working folder %3$s/backups, locked from outside.', $tot['local_n'], 'bck-mcp' ), number_format_i18n( $tot['local_n'] ), Selftest::size( $tot['local_b'] ), Workdir::label() );
		return Ui::table( $h, 'bck-backups' ) . '<p class="bck-time">' . esc_html( $foot ) . '</p>';
	}

	/**
	 * One row of the backup table.
	 *
	 * @param array      $it        Item: id, kind, base_id, time, local, rec.
	 * @param array|null $run       Run of this backup from the run log.
	 * @param string     $active_fp Fingerprint of the active key.
	 * @return string
	 */
	private static function backup_row( $it, $run, $active_fp ) {
		$id   = (string) $it['id'];
		$b    = $it['local'];
		$rec  = $it['rec'];
		$k    = $b ? $b['header'] : null;
		$l    = $b ? (array) $b['run_stats'] : array();
		$part = $run && is_array( $run['backup'] ) ? $run['backup'] : array();
		if ( $b && ! $k ) {
			return '<tr><td><code class="bck-sub">' . esc_html( $id ) . '</code></td><td colspan="4">' . self::chip( 'bad', _x( 'Incomplete', 'status chip', 'bck-mcp' ) ) . ' ' . esc_html__( 'no header.json, interrupted', 'bck-mcp' ) . '</td>'
				. '<td class="bck-row-actions"><div class="bck-row-buttons">' . self::delete_button( $id, false ) . '</div></td></tr>';
		}

		// Backup: time, folder name, notes, an older key.
		$fp   = $k ? (string) $k['fingerprint'] : ( $rec ? (string) $rec['fingerprint'] : '' );
		$cell = '<span class="bck-when">' . esc_html( self::day_time( $it['time'] ) ) . '</span>'
			. ( 'full' === $it['kind'] ? ' <span class="bck-tag bck-tag-full">' . esc_html__( 'Full backup', 'bck-mcp' ) . '</span>' : '' )
			. '<code class="bck-sub">' . esc_html( $id ) . '</code>';
		if ( '' !== $fp && '' !== $active_fp && $fp !== $active_fp ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$cell .= '<span class="bck-sub">' . self::chip( 'info', sprintf( __( 'Key %s', 'bck-mcp' ), $fp ) ) . '</span>';
		}
		if ( ! empty( $l['warning_count'] ) ) {
			$wn = (int) $l['warning_count'];
			/* translators: %s: number of warnings */
			$cell .= '<details class="bck-warn"><summary>' . esc_html( sprintf( _n( '%s warning', '%s warnings', $wn, 'bck-mcp' ), number_format_i18n( $wn ) ) ) . '</summary><ul><li>' . implode( '</li><li>', array_map( 'esc_html', (array) $l['warnings'] ) ) . '</li></ul></details>';
		}

		// Content.
		$files = isset( $l['files'] ) ? (int) $l['files'] : ( isset( $part['files'] ) ? (int) $part['files'] : null );
		$fsize = isset( $l['bytes'] ) ? (int) $l['bytes'] : ( isset( $part['bytes'] ) ? (int) $part['bytes'] : 0 );
		$gone  = isset( $l['deleted'] ) ? (int) $l['deleted'] : ( isset( $part['deleted'] ) ? (int) $part['deleted'] : 0 );
		$main  = '-';
		if ( null !== $files ) {
			/* translators: 1: number of files, 2: size, e.g. 1.2 GB */
			$main = sprintf( esc_html( _n( '%1$s file, %2$s', '%1$s files, %2$s', $files, 'bck-mcp' ) ), esc_html( number_format_i18n( $files ) ), '<span class="bck-nobreak">' . esc_html( Selftest::size( $fsize ) ) . '</span>' );
		}
		$subs = array();
		if ( 'daily' === $it['kind'] && $gone ) {
			/* translators: %s: number of deleted files */
			$subs[] = sprintf( __( '%s deleted', 'bck-mcp' ), number_format_i18n( $gone ) );
		}
		if ( isset( $l['tables'] ) ) {
			$tables = (int) $l['tables'];
			/* translators: 1: number of database tables, 2: size of the SQL dump, e.g. 12 MB */
			$subs[] = sprintf( _n( '%1$s table, %2$s SQL', '%1$s tables, %2$s SQL', $tables, 'bck-mcp' ), number_format_i18n( $tables ), Selftest::size( (int) $l['sql_bytes'] ) );
		}
		$content = $main . ( $subs ? '<span class="bck-sub">' . esc_html( implode( ' · ', $subs ) ) . '</span>' : '' );

		// Encrypted.
		$count = $b ? count( (array) $k['parts'] ) : max( 0, count( (array) $rec['parts'] ) - 1 );
		/* translators: %s: number of files */
		$enc = esc_html( Selftest::size( (int) ( $b ? $b['bytes'] : $rec['bytes'] ) ) ) . '<span class="bck-sub">' . esc_html( sprintf( _n( '%s file', '%s files', $count, 'bck-mcp' ), number_format_i18n( $count ) ) ) . '</span>';

		// Duration.
		$duration = isset( $l['duration'] ) ? (float) $l['duration'] : ( isset( $part['duration'] ) ? (float) $part['duration'] : null );
		$steps    = isset( $l['steps'] ) ? (int) $l['steps'] : ( isset( $part['steps'] ) ? (int) $part['steps'] : 0 );
		$dur      = '-';
		if ( null !== $duration && $steps ) {
			/* translators: 1: duration, e.g. 4 min 12 s, 2: number of steps */
			$dur = esc_html( sprintf( _n( '%1$s, %2$s step', '%1$s, %2$s steps', $steps, 'bck-mcp' ), Selftest::secs( $duration ), number_format_i18n( $steps ) ) );
		} elseif ( null !== $duration ) {
			$dur = esc_html( Selftest::secs( $duration ) );
		}
		if ( $rec && isset( $rec['duration'] ) ) {
			/* translators: %s: duration of the upload, e.g. 2 min 5 s */
			$dur .= '<span class="bck-sub">' . esc_html( sprintf( __( 'Upload %s', 'bck-mcp' ), Selftest::secs( (float) $rec['duration'] ) ) ) . '</span>';
		}

		// Download in front, delete as a small icon with space on the far right, so no click
		// misses. Backups only in Google Drive have nothing here: their link is under Location.
		$act = '';
		if ( $b ) {
			$act = '<div class="bck-row-buttons">'
				. '<button type="button" class="button" data-download="' . esc_attr( $id ) . '" data-name="' . esc_attr( $id ) . '" data-kind="' . esc_attr( $it['kind'] ) . '" data-base-id="' . esc_attr( $it['base_id'] ) . '"><span class="dashicons dashicons-download" aria-hidden="true"></span>' . esc_html__( 'Download', 'bck-mcp' ) . '</button>'
				. self::delete_button( $id, (bool) $rec )
				. '</div>';
		}

		return '<tr>'
			. '<td>' . $cell . '</td>'
			. '<td>' . $content . '</td>'
			. '<td class="bck-nowrap">' . $enc . '</td>'
			. '<td class="bck-nowrap">' . $dur . '</td>'
			. '<td class="bck-places-cell">' . self::places_cell( $b, $rec ) . '</td>'
			. '<td class="bck-row-actions">' . $act . '</td>'
			. '</tr>';
	}

	/**
	 * Column "Location": one line per place. The name of the place is the link: Google Drive
	 * opens the folder in a new tab, Server opens a window with the path and the files.
	 *
	 * @param array|null $b   Local backup.
	 * @param array|null $rec Entry in the Drive index.
	 * @return string
	 */
	private static function places_cell( $b, $rec ) {
		$h = '<ul class="bck-places"><li>' . self::drive_place( $b, $rec ) . '</li>';
		if ( $b ) {
			$h .= '<li>' . self::server_place( $b ) . '</li>';
		}
		return $h . '</ul>';
	}

	/**
	 * Google Drive: link to the folder, the check in Drive, or the upload state on the server.
	 *
	 * @param array|null $b   Local backup.
	 * @param array|null $rec Entry in the Drive index.
	 * @return string
	 */
	private static function drive_place( $b, $rec ) {
		if ( $rec ) {
			$c    = isset( $rec['check'] ) ? (array) $rec['check'] : array();
			$bad  = isset( $c['status'] ) && 'ok' !== $c['status'];
			$chip = $bad ? self::chip( 'bad', _x( 'Problem', 'status chip', 'bck-mcp' ) ) : self::chip( 'ok', _x( 'Checked', 'status chip', 'bck-mcp' ) );
			$at   = ! $bad && ! empty( $c['time'] ) ? Ui::short_date_time( (int) $c['time'] ) : '';
			// Checked by the upload itself: say so in short.
			$upload = ! isset( $c['text'] ) || ( isset( $c['source'] ) && 'upload' === $c['source'] );
			if ( $upload && '' !== $at ) {
				/* translators: %s: date and time of the check */
				$text = sprintf( __( 'during upload, %s', 'bck-mcp' ), $at );
			} elseif ( $upload ) {
				$text = __( 'during upload', 'bck-mcp' );
			} else {
				$text = (string) $c['text'] . ( '' !== $at ? ', ' . $at : '' );
			}
			$name = '' !== (string) $rec['folder_id']
				? '<a class="bck-place" href="' . esc_url( Google::folder_url( (string) $rec['folder_id'] ) ) . '" target="_blank" rel="noopener noreferrer">Google Drive<span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'bck-mcp' ) . '</span></a>'
				: '<span class="bck-place">Google Drive</span>';
			return $name . ' ' . $chip . '<span class="bck-sub">' . esc_html( $text ) . '</span>';
		}
		$d = $b ? $b['drive'] : array( 'status' => '' );
		if ( 'partial' === $d['status'] ) {
			$n   = count( (array) $d['files'] );
			$all = $b['header'] ? count( (array) $b['header']['parts'] ) + 1 : 0;
			/* translators: 1: number of uploaded files, 2: number of all files */
			$text = sprintf( _n( '%1$s of %2$s file', '%1$s of %2$s files', $all, 'bck-mcp' ), number_format_i18n( $n ), number_format_i18n( $all ) ) . ( '' !== (string) $d['error'] ? ', ' . $d['error'] : '' );
			return '<span class="bck-place">Google Drive</span> ' . self::chip( 'warn', _x( 'Incomplete', 'status chip', 'bck-mcp' ) ) . '<span class="bck-sub">' . esc_html( $text ) . '</span>';
		}
		return '<span class="bck-place">Google Drive</span> ' . self::chip( 'info', _x( 'Not yet', 'status chip', 'bck-mcp' ) );
	}

	/**
	 * Server: a link-styled button that opens the folder path and the file list. A folder on
	 * the server has no address in the browser (it is locked from outside), so this is the
	 * closest thing to a link.
	 *
	 * @param array $b Local backup.
	 * @return string
	 */
	private static function server_place( $b ) {
		$files = array();
		$names = scandir( $b['dir'] );
		foreach ( is_array( $names ) ? $names : array() as $f ) {
			if ( is_string( $f ) && '' !== $f && '.' !== $f[0] && is_file( $b['dir'] . '/' . $f ) ) {
				$files[] = array( $f, Selftest::size( (int) filesize( $b['dir'] . '/' . $f ) ) );
			}
		}
		usort(
			$files,
			function ( $x, $y ) {
				return strnatcasecmp( $x[0], $y[0] );
			}
		);
		$path = Workdir::label() . '/backups/' . basename( $b['dir'] );
		return '<button type="button" class="bck-place bck-link-button" data-files="' . esc_attr( (string) wp_json_encode( $files ) ) . '" data-path="' . esc_attr( $path ) . '">' . esc_html__( 'Server', 'bck-mcp' ) . '</button>';
	}

	/**
	 * Small red trash icon for deleting a backup on the server. Deleting always goes through the
	 * red confirmation dialog.
	 *
	 * @param string $id    Backup id (also the folder name).
	 * @param bool   $drive The backup is also in Google Drive.
	 * @return string
	 */
	private static function delete_button( $id, $drive ) {
		/* translators: %s: backup id, e.g. 2026-11-22-01-00-full-backup */
		$label = sprintf( __( 'Delete backup %s on the server', 'bck-mcp' ), $id );
		return '<button type="button" class="bck-icon-button bck-icon-danger" data-delete="' . esc_attr( $id ) . '" data-name="' . esc_attr( $id ) . '" data-drive="' . ( $drive ? '1' : '0' ) . '"'
			. ' title="' . esc_attr__( 'Delete on the server', 'bck-mcp' ) . '" aria-label="' . esc_attr( $label ) . '">'
			. '<span class="dashicons dashicons-trash" aria-hidden="true"></span></button>';
	}

	/**
	 * The newest runs. A scheduled run that started late says when it was planned.
	 *
	 * @return string
	 */
	private static function runs_html() {
		$runs = Runs::latest( 10 );
		if ( ! $runs ) {
			return '<p class="bck-empty">' . esc_html__( 'No run logged yet.', 'bck-mcp' ) . '</p>';
		}
		$state = array(
			'ok'        => array( 'ok', _x( 'OK', 'status chip', 'bck-mcp' ) ),
			'failed'    => array( 'bad', _x( 'Failed', 'status chip', 'bck-mcp' ) ),
			'cancelled' => array( 'warn', _x( 'Cancelled', 'status chip', 'bck-mcp' ) ),
			'running'   => array( 'info', _x( 'Running', 'status chip', 'bck-mcp' ) ),
		);
		$h     = '<thead><tr><th>' . esc_html_x( 'Start', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Started by', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Type', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Backup', 'part of a run', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Upload', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Result', 'column', 'bck-mcp' ) . '</th></tr></thead><tbody>';
		foreach ( $runs as $r ) {
			if ( 'schedule' === $r['trigger'] && (int) $r['attempt'] > 1 ) {
				/* translators: %s: number of the attempt, e.g. 2 */
				$trigger = sprintf( __( 'Schedule, attempt %s', 'bck-mcp' ), number_format_i18n( (int) $r['attempt'] ) );
			} elseif ( 'schedule' === $r['trigger'] ) {
				$trigger = __( 'Schedule', 'bck-mcp' );
			} elseif ( 'hub' === $r['trigger'] ) {
				$trigger = __( 'Hub', 'bck-mcp' );
			} else {
				$trigger = __( 'By hand', 'bck-mcp' );
			}
			$st   = isset( $state[ $r['status'] ] ) ? $state[ $r['status'] ] : array( 'info', (string) $r['status'] );
			$note = '' !== (string) $r['error'] ? $r['error'] : ( isset( $r['note'] ) ? (string) $r['note'] : '' );
			$late = self::plan_delay( $r );
			$plan = '';
			if ( $late >= 600 ) {
				/* translators: %s: planned time, e.g. 01:00 */
				$plan = '<span class="bck-sub">' . esc_html( sprintf( __( 'planned %s', 'bck-mcp' ), wp_date( 'H:i', (int) $r['start'] - $late ) ) ) . '</span>';
			}
			$h .= '<tr><td class="bck-nowrap">' . esc_html( Ui::short_date_time( (int) $r['start'] ) ) . $plan . '</td>'
				. '<td>' . esc_html( $trigger ) . '</td>'
				. '<td>' . esc_html( self::kind_label( $r['kind'] ) ) . '</td>'
				. '<td>' . esc_html( self::part_text( $r['backup'], 'size' ) ) . '</td>'
				. '<td>' . esc_html( self::part_text( $r['upload'], 'bytes' ) ) . '</td>'
				. '<td>' . self::chip( $st[0], $st[1] ) . ( '' !== $note ? '<span class="bck-hint">' . esc_html( $note ) . '</span>' : '' ) . '</td></tr>';
		}
		return Ui::table( $h . '</tbody>', 'bck-runs' );
	}

	/**
	 * Short text for the backup or upload part of a run.
	 *
	 * @param array|null $p    Part.
	 * @param string     $size Key of the size.
	 * @return string
	 */
	private static function part_text( $p, $size ) {
		if ( ! is_array( $p ) ) {
			return '-';
		}
		if ( isset( $p['status'] ) && 'ok' !== $p['status'] ) {
			return self::result_word( (string) $p['status'] );
		}
		$t = array();
		if ( isset( $p['duration'] ) ) {
			$t[] = Selftest::secs( (float) $p['duration'] );
		}
		if ( isset( $p['steps'] ) ) {
			$steps = (int) $p['steps'];
			/* translators: %s: number of steps */
			$t[] = sprintf( _n( '%s step', '%s steps', $steps, 'bck-mcp' ), number_format_i18n( $steps ) );
		}
		if ( ! empty( $p[ $size ] ) ) {
			$t[] = Selftest::size( (int) $p[ $size ] );
		}
		if ( ! empty( $p['interruptions'] ) ) {
			/* translators: %s: number of steps the server cut off */
			$t[] = sprintf( __( '%s interrupted and resumed', 'bck-mcp' ), number_format_i18n( (int) $p['interruptions'] ) );
		}
		if ( ! empty( $p['network_errors'] ) ) {
			$errors = (int) $p['network_errors'];
			/* translators: %s: number of network errors */
			$t[] = sprintf( _n( '%s network error retried', '%s network errors retried', $errors, 'bck-mcp' ), number_format_i18n( $errors ) );
		}
		return implode( ', ', $t );
	}


	/**
	 * Send a backup decrypted as TAR (form post from the download dialog, after download_prepare).
	 */
	public static function download() {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bck-mcp' ), 'bck-mcp', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bck_mcp_download' );
		Download::stream( self::post( 'id' ), self::post( 'line' ), self::post( 'ticket' ) );
	}


	/**
	 * Form for opening a backup as a test, as a template; the dialog on the page Restore shows a
	 * copy of it. Only backups on the server can be opened.
	 *
	 * @param array $local Backups.
	 * @return string
	 */
	public static function verify_template( $local ) {
		$full = array();
		$day  = array();
		foreach ( $local as $b ) {
			if ( ! $b['header'] ) {
				continue;
			}
			if ( 'full' === $b['header']['kind'] ) {
				$full[] = $b['id'];
			} else {
				$day[] = array( $b['id'], (string) $b['header']['base_id'] );
			}
		}
		if ( ! $full ) {
			return '';
		}
		$h = '<template id="bck-verify-template"><p>' . esc_html__( 'Choose a full backup and, if you like, one of its daily backups. The key line only opens the data keys of these backups and is not stored.', 'bck-mcp' ) . '</p>'
			. '<table class="bck-fields bck-dialog-fields"><tr><th><label for="bck-verify-full">' . esc_html__( 'Full backup', 'bck-mcp' ) . '</label></th><td><select id="bck-verify-full">';
		foreach ( $full as $id ) {
			$h .= '<option value="' . esc_attr( $id ) . '">' . esc_html( $id ) . '</option>';
		}
		$h .= '</select></td></tr><tr><th><label for="bck-verify-daily">' . esc_html__( 'Daily backup', 'bck-mcp' ) . '</label></th><td><select id="bck-verify-daily"><option value="">' . esc_html_x( 'none', 'daily backup', 'bck-mcp' ) . '</option>';
		foreach ( $day as $d ) {
			$h .= '<option value="' . esc_attr( $d[0] ) . '" data-base-id="' . esc_attr( $d[1] ) . '">' . esc_html( $d[0] ) . '</option>';
		}
		$h .= '</select></td></tr><tr><th><label for="bck-verify-line">' . esc_html__( 'Key line', 'bck-mcp' ) . '</label></th><td><input type="password" id="bck-verify-line" class="bck-dialog-input bck-mono" autocomplete="off" spellcheck="false" placeholder="bck_priv_…"></td></tr></table>'
			. '<div class="bck-dialog-error" id="bck-verify-error"></div></template>';
		return $h;
	}

	/**
	 * Last result of the test decryption.
	 *
	 * @return string
	 */
	public static function verify_html() {
		$r = get_option( Verify_Job::OPTION_RESULT );
		if ( ! is_array( $r ) || empty( $r['items'] ) ) {
			return '<p class="bck-empty">' . esc_html__( 'No backup opened as a test yet.', 'bck-mcp' ) . '</p>';
		}
		$h = '<thead><tr><th>' . esc_html_x( 'Backup', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Encrypted files', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Database', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Files in the backup', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Result', 'column', 'bck-mcp' ) . '</th></tr></thead><tbody>';
		foreach ( $r['items'] as $it ) {
			if ( $it['bad_parts'] ) {
				/* translators: %s: list of file names */
				$parts = sprintf( __( 'mismatch: %s', 'bck-mcp' ), implode( ', ', $it['bad_parts'] ) );
			} else {
				/* translators: 1: number of files with a matching checksum, 2: number of all files */
				$parts = sprintf( __( '%1$s of %2$s with a matching checksum', 'bck-mcp' ), number_format_i18n( (int) $it['part_count'] ), number_format_i18n( (int) $it['part_count'] ) );
			}
			$db = '' !== $it['db_text'] ? $it['db_text'] . ', ' . Selftest::size( (int) $it['db_sql_bytes'] ) . ' SQL' : '-';
			/* translators: 1: number of files found in the backup, 2: number of files in its list, 3: number of identical files */
			$files = sprintf( __( '%1$s of %2$s: %3$s identical byte for byte', 'bck-mcp' ), number_format_i18n( (int) $it['files'] ), number_format_i18n( (int) $it['manifest_files'] ), number_format_i18n( (int) $it['identical'] ) );
			if ( $it['changed'] ) {
				/* translators: %s: number of files */
				$files .= ', ' . sprintf( __( '%s changed since the backup (not compared)', 'bck-mcp' ), number_format_i18n( (int) $it['changed'] ) );
			}
			if ( $it['missing'] ) {
				/* translators: %s: number of files */
				$files .= ', ' . sprintf( __( '%s deleted since then', 'bck-mcp' ), number_format_i18n( (int) $it['missing'] ) );
			}
			if ( $it['mismatched'] ) {
				/* translators: 1: number of files, 2: list of file paths */
				$files .= ', ' . sprintf( __( '%1$s DIFFERENT: %2$s', 'bck-mcp' ), number_format_i18n( (int) $it['mismatched'] ), implode( ', ', (array) $it['mismatched_paths'] ) );
			}
			if ( ! $it['tar_end'] ) {
				$files .= ', ' . __( 'end of the TAR stream missing', 'bck-mcp' );
			}
			if ( 'daily' === $it['kind'] ) {
				/* translators: %s: number of files */
				$marked = sprintf( __( '%s marked as deleted', 'bck-mcp' ), number_format_i18n( (int) $it['deleted'] ) );
				$files .= '; ' . $marked;
			}
			$state = $it['ok'] ? 'ok' : 'bad';
			$h    .= '<tr><td><code>' . esc_html( $it['id'] ) . '</code></td><td>' . esc_html( $parts ) . '</td><td>' . esc_html( $db ) . '</td><td>' . esc_html( $files ) . '</td><td>' . self::chip( $state, Ui::state_label( $state ) ) . '</td></tr>';
		}
		/* translators: 1: date and time of the test, 2: duration */
		$foot = sprintf( __( 'Test run on %1$s, took %2$s.', 'bck-mcp' ), self::when( $r['time'] ), Selftest::secs( (float) $r['duration'] ) );
		return Ui::table( $h . '</tbody>' ) . '<p class="bck-time">' . esc_html( $foot ) . '</p>';
	}


	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Nonce and capability.
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'bck-mcp' ) ), 403 );
		}
	}

	/**
	 * Text field from the request.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Run a callback and answer as JSON.
	 *
	 * @param callable $fn Callback returning data.
	 */
	private static function answer( $fn ) {
		self::guard();
		try {
			wp_send_json_success( $fn() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}
	}

	/**
	 * Create a key pair; the line goes to the dialog only.
	 */
	public static function ajax_key_generate() {
		self::answer(
			function () {
				$k = Keys::generate();
				return array(
					'line'        => $k['line'],
					'fingerprint' => $k['fingerprint'],
					'created'     => Ui::date( $k['created'] ),
				);
			}
		);
	}

	/**
	 * Drop the new key when its dialog is cancelled.
	 */
	public static function ajax_key_discard() {
		self::answer(
			function () {
				return array( 'discarded' => Keys::discard( self::post( 'fp' ) ) );
			}
		);
	}

	/**
	 * Check a pasted line.
	 */
	public static function ajax_key_verify() {
		self::answer(
			function () {
				$r = Keys::verify( self::post( 'line' ) );
				if ( $r['activated'] ) {
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					$message = sprintf( __( 'The line matches key %s. It is now active, new backups are locked with it.', 'bck-mcp' ), $r['fingerprint'] );
				} else {
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					$message = sprintf( __( 'The line matches key %s.', 'bck-mcp' ), $r['fingerprint'] );
				}
				return array( 'message' => $message );
			}
		);
	}

	/**
	 * Start a backup.
	 */
	public static function ajax_backup_start() {
		self::answer(
			function () {
				Schedule::manual_backup( self::post( 'kind' ) );
				return Engine::status();
			}
		);
	}

	/**
	 * Progress; pushes a step if the job went quiet.
	 */
	public static function ajax_job_status() {
		self::answer(
			function () {
				Engine::nudge();
				return Engine::status();
			}
		);
	}

	/**
	 * Cancel the running job.
	 */
	public static function ajax_job_cancel() {
		self::answer(
			function () {
				Engine::cancel();
				return Engine::status();
			}
		);
	}

	/**
	 * Delete a local backup.
	 */
	public static function ajax_backup_delete() {
		self::answer(
			function () {
				Backup_Job::delete_local( self::post( 'id' ) );
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Start the test decryption.
	 */
	public static function ajax_verify_start() {
		self::answer(
			function () {
				Verify_Job::start( self::post( 'full_id' ), self::post( 'daily_id' ), self::post( 'line' ) );
				return Engine::status();
			}
		);
	}

	/**
	 * Check the line for a download and hand out its ticket.
	 */
	public static function ajax_download_prepare() {
		self::answer(
			function () {
				return Download::prepare( self::post( 'id' ), self::post( 'line' ) );
			}
		);
	}

	/**
	 * Progress of the running download.
	 */
	public static function ajax_download_status() {
		self::answer(
			function () {
				return Download::status( self::post( 'ticket' ) );
			}
		);
	}

	/**
	 * Save the schedule (on/off, time, mail address).
	 */
	public static function ajax_schedule_save() {
		self::answer(
			function () {
				$s = Schedule::save_settings( '1' === self::post( 'enabled' ), self::post( 'time' ), self::post( 'mail' ) );
				return array( 'enabled' => (int) $s['enabled'] );
			}
		);
	}

	/**
	 * Save how many days automatic updates wait.
	 */
	public static function ajax_updates_save() {
		self::answer(
			function () {
				$s = Updater::save_delay( self::post( 'delay' ) );
				return array( 'delay' => $s['delay'] );
			}
		);
	}

	/**
	 * Send a test mail to the address for problems.
	 */
	public static function ajax_mail_test() {
		self::answer(
			function () {
				$to = Schedule::recipient();
				if ( ! Schedule::mail( 'test', __( 'Test mail', 'bck-mcp' ), __( 'This is a test mail from bck-mcp. If you can read it, notifications about problems will reach you too.', 'bck-mcp' ), true ) ) {
					/* translators: %s: mail address */
					throw new \RuntimeException( esc_html( sprintf( __( 'WordPress could not send the mail to %s.', 'bck-mcp' ), $to ) ) );
				}
				/* translators: %s: mail address */
				return array( 'message' => sprintf( __( 'The test mail to %s is on its way. If it does not arrive, please also look in the spam folder.', 'bck-mcp' ), $to ) );
			}
		);
	}

	/**
	 * Upload pending backups now.
	 */
	public static function ajax_upload_start() {
		self::answer(
			function () {
				Schedule::manual_upload();
				return Engine::status();
			}
		);
	}

	/**
	 * Ask Google whether the backups of the last 14 days are complete.
	 */
	public static function ajax_drive_check() {
		self::answer(
			function () {
				$r = Upload_Job::check( 14 );
				if ( ! $r['checked'] ) {
					return array( 'message' => __( 'In the last 14 days the plugin has not uploaded any backup to Google Drive. There was nothing to check.', 'bck-mcp' ) );
				}
				$checked = (int) $r['checked'];
				/* translators: 1: number of checked backups, 2: number of complete backups */
				$msg = sprintf( _n( 'Checked: %1$s backup of the last 14 days. %2$s complete and unchanged.', 'Checked: %1$s backups of the last 14 days. %2$s complete and unchanged.', $checked, 'bck-mcp' ), number_format_i18n( $checked ), number_format_i18n( (int) $r['ok'] ) );
				foreach ( $r['backups'] as $b ) {
					if ( 'ok' !== $b['status'] ) {
						$msg .= "\n" . $b['id'] . ': ' . $b['text'];
					}
				}
				return array(
					'message' => $msg,
					'ok'      => 0 === (int) $r['problem_count'],
				);
			}
		);
	}

	/**
	 * Test: the next step ends like a process killed by the server.
	 */
	public static function ajax_test_kill() {
		self::answer(
			function () {
				if ( ! Engine::running() ) {
					throw new \RuntimeException( esc_html__( 'No job is running right now. Start the test during a backup or an upload.', 'bck-mcp' ) );
				}
				Engine::arm_kill();
				return array( 'message' => __( 'The next step ends without saving. The job should then continue on its own. With the page open this takes about three minutes.', 'bck-mcp' ) );
			}
		);
	}
}

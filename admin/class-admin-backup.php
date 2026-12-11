<?php
/**
 * Page "Backups": the state of this site at a glance, its backups (on the server and in
 * Google Drive) grouped by full backup, starting a backup by hand, and the recent runs. It is
 * the first page of the menu, except on the hub, where All sites comes first.
 * The key and the schedule are set on the page Settings, the tests live on the page
 * Diagnostics, opening a backup as a test and the check in Google Drive on the page Emergency;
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
		// Name what ran instead of "job": backup, upload, test or preparing a backup.
		if ( 'failed' === $job['status'] ) {
			$texts = array(
				/* translators: %s: date and time */
				'backup'  => __( 'The last backup failed (%s).', 'bck-mcp' ),
				/* translators: %s: date and time */
				'upload'  => __( 'The last upload failed (%s).', 'bck-mcp' ),
				/* translators: %s: date and time */
				'verify'  => __( 'The last test failed (%s).', 'bck-mcp' ),
				/* translators: %s: date and time */
				'restore' => __( 'Preparing a backup failed (%s).', 'bck-mcp' ),
			);
		} else {
			$texts = array(
				/* translators: %s: date and time */
				'backup'  => __( 'The last backup was cancelled (%s).', 'bck-mcp' ),
				/* translators: %s: date and time */
				'upload'  => __( 'The last upload was cancelled (%s).', 'bck-mcp' ),
				/* translators: %s: date and time */
				'verify'  => __( 'The last test was cancelled (%s).', 'bck-mcp' ),
				/* translators: %s: date and time */
				'restore' => __( 'Preparing a backup was cancelled (%s).', 'bck-mcp' ),
			);
		}
		$kind = isset( $texts[ (string) $job['type'] ] ) ? (string) $job['type'] : 'backup';
		$text = sprintf( $texts[ $kind ], $when ) . ( '' !== $error ? ' ' . $error : '' );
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
			. '<button type="button" class="button button-primary" id="bck-backup-now" data-label="' . esc_attr( Hub_Link::plain( home_url() ) ) . '" data-full="' . ( $full ? '1' : '0' ) . '"' . disabled( ! $active || $running, true, false ) . '>' . esc_html__( 'Back up now', 'bck-mcp' ) . '</button>'
			. '<button type="button" class="button" id="bck-job-cancel" data-type="' . esc_attr( $running ? (string) $job['type'] : '' ) . '"' . ( $running ? '' : ' hidden' ) . '>' . esc_html__( 'Cancel', 'bck-mcp' ) . '</button>';
		$problems = Schedule::problems();
		?>
		<div class="wrap bck-wrap bck-wrap--wide">
			<?php
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo Ui::title( __( 'Backups', 'bck-mcp' ), __( 'Every night bck-mcp backs up this site to Google Drive, encrypted. Here you see all backups and can start one by hand when needed. Google only sees encrypted files; a backup can only be opened with your key line.', 'bck-mcp' ) );
			echo Admin::notices();
			if ( 'failed' !== $job['status'] || ! in_array( 'run_failed', wp_list_pluck( $problems, 'code' ), true ) ) {
				echo self::job_notice( $job ); // A failed run is named below the sentence already.
			}
			if ( '' !== $problem ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $problem ) . '</p></div>';
			}
			echo '<div class="bck-state-box">' . self::summary_html( $job, $local, $problems ) . self::link_line() . '</div>';
			echo self::hints_section();
			echo Ui::open( 'bck-backups-card', __( 'Backups of this site', 'bck-mcp' ), $actions )
				. Ui::lead( __( 'A full backup on Sundays, on the other days a daily backup with everything that is new or changed since the full backup. Every backup goes to Google Drive right after it is made and is checked there. Only the current week stays on the server; older backups are only in Google Drive.', 'bck-mcp' ) );
			?>
			<p class="bck-progress" id="bck-job-progress" <?php echo $running ? '' : 'hidden'; ?>><?php echo esc_html( $running ? $job['text'] : '' ); ?></p>
			<p class="bck-progress" id="bck-download-status" hidden></p>
			<div class="bck-result"><?php echo self::backups_html( $local, $active ); ?></div>
			<?php
			echo Ui::close();
			echo '<p class="bck-next-page">' . esc_html__( 'Data lost or something broken?', 'bck-mcp' ) . ' <a href="' . esc_url( Admin::url( Admin_Restore::SLUG ) ) . '">' . esc_html__( 'Go to the page Restore', 'bck-mcp' ) . '</a>'
				. ' · ' . esc_html__( 'What you need if the website fails completely:', 'bck-mcp' ) . ' <a href="' . esc_url( Admin::url( Admin_Emergency::SLUG ) ) . '">' . esc_html__( 'page Emergency', 'bck-mcp' ) . '</a></p>';
			// phpcs:enable
			?>
		</div>
		<?php
	}

	/**
	 * A time that lies ahead, e.g. "tomorrow at 01:00".
	 *
	 * @param int $t Timestamp.
	 * @return string
	 */
	private static function soon( $t ) {
		if ( wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) === wp_date( 'Y-m-d', (int) $t ) ) {
			/* translators: %s: time, e.g. 01:00 */
			return sprintf( __( 'tomorrow at %s', 'bck-mcp' ), wp_date( 'H:i', (int) $t ) );
		}
		return Hub::when( (int) $t );
	}

	/**
	 * What to do about the problems of this site, one step per kind of problem.
	 *
	 * @param array $codes Codes from Schedule::problems().
	 * @return array Sentences.
	 */
	private static function todo( $codes ) {
		$todo = array();
		if ( in_array( 'no_key', $codes, true ) ) {
			$todo[] = __( 'Set up the key under Settings, Key.', 'bck-mcp' );
		}
		if ( in_array( 'no_drive', $codes, true ) ) {
			$todo[] = __( 'Connect Google Drive under Settings, Google Drive.', 'bck-mcp' );
		}
		if ( in_array( 'schedule_off', $codes, true ) ) {
			$todo[] = __( 'Switch the schedule on under Settings, Schedule.', 'bck-mcp' );
		}
		if ( in_array( 'pending_uploads', $codes, true ) ) {
			$todo[] = __( 'Upload them with “Upload” above the list.', 'bck-mcp' );
		}
		if ( in_array( 'stale', $codes, true ) || in_array( 'run_failed', $codes, true ) ) {
			$todo[] = __( 'Start a backup with “Back up now”. If that fails as well, run the tests under Diagnostics.', 'bck-mcp' );
		} elseif ( in_array( 'pending_error', $codes, true ) ) {
			$todo[] = __( 'Run the tests under Diagnostics.', 'bck-mcp' );
		}
		if ( in_array( 'drive_check', $codes, true ) ) {
			$todo[] = __( 'Check again on the page Restore with “Check backups in Google Drive”. If the problem stays, start a full backup.', 'bck-mcp' );
		}
		return $todo;
	}

	/**
	 * The sentence on top of the page: is this site backed up, when was the last backup, when is
	 * the next one. With a problem, what is going on and what to do stand below it, as on the
	 * page "All sites".
	 *
	 * @param array $job      Engine status.
	 * @param array $local    Backups on the server.
	 * @param array $problems Problems from Schedule::problems().
	 * @return string HTML.
	 */
	private static function summary_html( $job, $local, $problems ) {
		$label    = Hub_Link::plain( home_url() );
		$codes    = wp_list_pluck( $problems, 'code' );
		$running  = 'running' === $job['status'] && in_array( $job['type'], array( 'backup', 'upload' ), true );
		$newest   = 0;
		$in_drive = 0;
		foreach ( $local as $b ) {
			if ( $b['header'] ) {
				$newest = max( $newest, Backup_Job::id_time( (string) $b['id'] ) );
			}
		}
		foreach ( Upload_Job::index() as $id => $rec ) {
			$c = isset( $rec['check'] ) ? (array) $rec['check'] : array();
			if ( isset( $c['status'] ) && 'ok' !== $c['status'] ) {
				continue; // Removed from Google Drive, or the check found a problem.
			}
			$in_drive = max( $in_drive, Backup_Job::id_time( (string) $id ) );
		}
		$newest = max( $newest, $in_drive );
		$fresh  = $in_drive && time() - $in_drive < Schedule::STALE;
		$hard   = (bool) array_intersect( $codes, array( 'no_key', 'no_drive', 'stale' ) );

		if ( $running ) {
			$level = 'busy';
			/* translators: %s: site address, e.g. my-site.com */
			$title = sprintf( __( '%s is being backed up right now.', 'bck-mcp' ), $label );
		} elseif ( ! $newest ) {
			$level = $problems ? 'bad' : 'warn';
			/* translators: %s: site address, e.g. my-site.com */
			$title = sprintf( __( 'There is no backup of %s yet.', 'bck-mcp' ), $label );
		} elseif ( $fresh && ! $problems ) {
			$level = 'ok';
			/* translators: %s: site address, e.g. my-site.com */
			$title = sprintf( __( '%s is backed up.', 'bck-mcp' ), $label );
		} elseif ( $fresh ) {
			$level = $hard ? 'bad' : 'warn';
			/* translators: %s: site address, e.g. my-site.com */
			$title = sprintf( __( '%s is backed up. There is something to check, though, see below.', 'bck-mcp' ), $label );
		} elseif ( $in_drive ) {
			$level = $problems ? 'bad' : 'warn';
			/* translators: 1: site address, e.g. my-site.com, 2: day and time, e.g. yesterday at 01:00 */
			$title = sprintf( __( 'The last backup of %1$s in Google Drive is from %2$s.', 'bck-mcp' ), $label, Hub::when( $in_drive ) );
		} else {
			$level = 'bad';
			/* translators: %s: site address, e.g. my-site.com */
			$title = sprintf( __( 'No backup of %s is in Google Drive.', 'bck-mcp' ), $label );
		}

		$text = array();
		if ( $running ) {
			$text[] = __( 'The progress is shown below, above the list.', 'bck-mcp' );
		} else {
			if ( $newest > $in_drive ) {
				/* translators: %s: day and time, e.g. today at 01:00 */
				$text[] = sprintf( __( 'Last backup %s, not in Google Drive yet.', 'bck-mcp' ), Hub::when( $newest ) );
			} elseif ( $fresh ) {
				/* translators: %s: day and time, e.g. today at 01:00 */
				$text[] = sprintf( __( 'Last backup %s, confirmed in Google Drive.', 'bck-mcp' ), Hub::when( $in_drive ) );
			}
			$s    = Schedule::settings();
			$next = Schedule::next_run();
			if ( $s['enabled'] && $next && $next['due'] ) {
				$text[] = __( 'The next backup is due. It starts as soon as the website is called next: by a visitor, by the cron job or by the hub.', 'bck-mcp' );
			} elseif ( $s['enabled'] && $next ) {
				/* translators: %s: day and time, e.g. tomorrow at 01:00 */
				$text[] = sprintf( __( 'Next backup %s.', 'bck-mcp' ), self::soon( (int) $next['time'] ) );
			}
		}

		$h = '<div class="bck-hub-summary bck-hub-summary--' . $level . '" role="status">'
			. '<span class="bck-hub-summary-icon" aria-hidden="true">' . Admin_Hub::SYMBOLS[ $level ] . '</span>'
			. '<div class="bck-hub-summary-body"><p class="bck-hub-summary-title">' . esc_html( $title ) . '</p>'
			. ( $text ? '<p class="bck-hub-summary-text">' . esc_html( implode( ' ', $text ) ) . '</p>' : '' )
			. '</div></div>';
		if ( ! $problems ) {
			return $h;
		}
		$what = '';
		foreach ( $problems as $p ) {
			$what .= '<li>' . esc_html( $p['text'] ) . '</li>';
		}
		$todo = '';
		foreach ( self::todo( $codes ) as $t ) {
			$todo .= '<li>' . esc_html( $t ) . '</li>';
		}
		return $h . '<div class="bck-status-panel"><div class="bck-hub-panel">'
			. '<div class="bck-hub-panel-col"><h3>' . esc_html__( 'What is going on?', 'bck-mcp' ) . '</h3><ul>' . $what . '</ul></div>'
			. '<div class="bck-hub-panel-col"><h3>' . esc_html__( 'What you can do', 'bck-mcp' ) . '</h3>' . ( '' !== $todo ? '<ol>' . $todo . '</ol>' : '<p>' . esc_html__( 'Nothing.', 'bck-mcp' ) . '</p>' ) . '</div>'
			. '</div></div>';
	}

	/**
	 * Lines below the state sentence: after a move, what changed (14 days); on a site that
	 * belongs to a hub, the hub, or that it has been quiet for more than 26 hours.
	 *
	 * @return string HTML, '' when there is nothing to say.
	 */
	private static function link_line() {
		$move = Address::move_text();
		$h    = '' !== $move ? '<p class="bck-linked">' . esc_html( $move ) . '</p>' : '';
		$link = Hub_Link::get();
		if ( ! $link ) {
			return $h;
		}
		$quiet = Address::quiet_text( $link );
		$more  = ' <a href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-hub' ) ) . '">' . esc_html__( 'Hub connection', 'bck-mcp' ) . '</a></p>';
		if ( '' !== $quiet ) {
			return $h . '<p class="bck-linked is-warn">' . esc_html( $quiet ) . $more;
		}
		/* translators: %s: address of the hub, e.g. my-site.com */
		return $h . '<p class="bck-linked">' . sprintf( esc_html__( 'Connected to the hub %s.', 'bck-mcp' ), '<strong>' . esc_html( $link['hub_label'] ) . '</strong>' ) . $more;
	}

	/**
	 * Section "Notes": week folders in Google Drive that are due for cleanup. Empty when there
	 * is nothing to say.
	 *
	 * @return string HTML.
	 */
	private static function hints_section() {
		$items = '';
		$sum   = Upload_Job::summary();
		foreach ( $sum['cleanup'] as $w ) {
			/* translators: %s: name of a week folder in Google Drive, e.g. week-2026-08-02 */
			$text   = sprintf( __( 'The week folder %s in Google Drive is older than 3 months. bck-mcp deletes nothing in Google Drive. If you need the space, delete the folder there yourself.', 'bck-mcp' ), $w );
			$items .= Ui::status_item( self::chip( 'info', _x( 'Cleanup', 'status chip', 'bck-mcp' ) ), esc_html( $text ) );
		}
		if ( '' === $items ) {
			return '';
		}
		return Ui::open( 'bck-hints', __( 'Notes', 'bck-mcp' ) ) . '<ul class="bck-status">' . $items . '</ul>' . Ui::close();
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
	 * and every week with a backup on the server are open; older weeks fold into one row. A row
	 * says when, what kind, how big and whether it is safe in Google Drive; everything else is
	 * under "Details".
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
			return '<p class="bck-empty">' . esc_html__( 'No backup yet. “Back up now” makes the first one.', 'bck-mcp' )
				. ( Google::is_connected() ? ' ' . esc_html__( 'Older backups of this site that are still in Google Drive are added to the list by “Check backups in Google Drive” on the page Restore.', 'bck-mcp' ) : '' ) . '</p>';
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
		$h      = '<thead><tr><th>' . esc_html_x( 'Backup', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Type', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Size', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'State', 'column', 'bck-mcp' ) . '</th><th><span class="screen-reader-text">' . esc_html_x( 'Actions', 'column', 'bck-mcp' ) . '</span></th></tr></thead>';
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
			foreach ( $list as $it ) {
				$bytes     += $it['local'] ? (int) $it['local']['bytes'] : (int) $it['rec']['bytes'];
				$drive_only = $drive_only && ! $it['local'];
				if ( 'full' === $it['kind'] ) {
					$has_full = true;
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
			$open  = $first || ! $drive_only;
			$start = Backup_Job::id_time( (string) $gid );
			$count = count( $list );
			if ( $has_full ) {
				/* translators: %s: weekday and date of the full backup, e.g. Sun 11/22 */
				$label = sprintf( __( 'Week from %s', 'bck-mcp' ), wp_date( 'D', $start ) . ' ' . Ui::short_date( $start ) );
			} else {
				/* translators: %s: date of the full backup */
				$label = sprintf( __( 'Daily backups for the full backup of %s', 'bck-mcp' ), Ui::short_date( $start ) );
			}
			if ( $drive_only ) {
				/* translators: 1: number of backups, 2: size, e.g. 1.2 GB */
				$sub = sprintf( _n( '%1$s backup · %2$s in total · only in Google Drive', '%1$s backups · %2$s in total · only in Google Drive', $count, 'bck-mcp' ), number_format_i18n( $count ), Selftest::size( $bytes ) );
			} else {
				/* translators: 1: number of backups, 2: size, e.g. 1.2 GB */
				$sub = sprintf( _n( '%1$s backup · %2$s in total', '%1$s backups · %2$s in total', $count, 'bck-mcp' ), number_format_i18n( $count ), Selftest::size( $bytes ) );
			}
			$h .= '<tbody class="bck-group"' . ( $open ? '' : ' data-closed="1"' ) . '>'
				. '<tr class="bck-group-head"><td colspan="5"><button type="button" class="bck-group-toggle" aria-expanded="' . ( $open ? 'true' : 'false' ) . '">'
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
	 * One backup in the table: a short row (when, kind, size, state, download) and below it a
	 * folded row with everything else: content, duration, name, where it is, delete.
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
		$when = '<span class="bck-when">' . esc_html( Ui::day_short_date_time( (int) $it['time'] ) ) . '</span>';
		if ( $b && ! $k ) {
			return '<tr><td>' . $when . '<code class="bck-sub">' . esc_html( $id ) . '</code></td><td colspan="3">' . self::chip( 'bad', _x( 'Incomplete', 'status chip', 'bck-mcp' ) ) . ' ' . esc_html__( 'no header.json, interrupted', 'bck-mcp' ) . '</td>'
				. '<td class="bck-row-actions"><div class="bck-row-buttons">' . self::delete_button( $id, false ) . '</div></td></tr>';
		}

		// The short row.
		$bytes = (int) ( $b ? $b['bytes'] : $rec['bytes'] );
		$box   = 'bck-bd-' . sanitize_html_class( $id );
		$act   = '<button type="button" class="bck-link-button bck-detail-toggle" aria-expanded="false" aria-controls="' . esc_attr( $box ) . '">' . esc_html_x( 'Details', 'backup row', 'bck-mcp' ) . '</button>';
		if ( $b ) {
			$act .= '<button type="button" class="button" data-download="' . esc_attr( $id ) . '" data-name="' . esc_attr( $id ) . '" data-kind="' . esc_attr( $it['kind'] ) . '" data-base-id="' . esc_attr( $it['base_id'] ) . '"><span class="dashicons dashicons-download" aria-hidden="true"></span>' . esc_html__( 'Download', 'bck-mcp' ) . '</button>';
		}
		$row = '<tr class="bck-backup-row">'
			. '<td>' . $when . '</td>'
			. '<td>' . esc_html( self::kind_label( $it['kind'] ) ) . '</td>'
			. '<td class="bck-nowrap">' . esc_html( Selftest::size( $bytes ) ) . '</td>'
			. '<td>' . self::state_cell( $b, $rec ) . '</td>'
			. '<td class="bck-row-actions"><div class="bck-row-buttons">' . $act . '</div></td>'
			. '</tr>';

		// Details: content.
		$facts = array();
		$files = isset( $l['files'] ) ? (int) $l['files'] : ( isset( $part['files'] ) ? (int) $part['files'] : null );
		$fsize = isset( $l['bytes'] ) ? (int) $l['bytes'] : ( isset( $part['bytes'] ) ? (int) $part['bytes'] : 0 );
		$gone  = isset( $l['deleted'] ) ? (int) $l['deleted'] : ( isset( $part['deleted'] ) ? (int) $part['deleted'] : 0 );
		$subs  = array();
		if ( null !== $files ) {
			/* translators: 1: number of files, 2: size, e.g. 1.2 GB */
			$subs[] = sprintf( _n( '%1$s file, %2$s', '%1$s files, %2$s', $files, 'bck-mcp' ), number_format_i18n( $files ), Selftest::size( $fsize ) );
		}
		if ( 'daily' === $it['kind'] && $gone ) {
			/* translators: %s: number of deleted files */
			$subs[] = sprintf( __( '%s deleted', 'bck-mcp' ), number_format_i18n( $gone ) );
		}
		if ( isset( $l['tables'] ) ) {
			$tables = (int) $l['tables'];
			/* translators: 1: number of database tables, 2: size of the SQL dump, e.g. 12 MB */
			$subs[] = sprintf( _n( '%1$s table, %2$s SQL', '%1$s tables, %2$s SQL', $tables, 'bck-mcp' ), number_format_i18n( $tables ), Selftest::size( (int) $l['sql_bytes'] ) );
		}
		if ( $subs ) {
			$facts[] = array( _x( 'Content', 'column', 'bck-mcp' ), esc_html( implode( ' · ', $subs ) ) );
		}

		// Details: encrypted size and number of files.
		$count = $b ? count( (array) $k['parts'] ) : max( 0, count( (array) $rec['parts'] ) - 1 );
		/* translators: %s: number of files */
		$facts[] = array( _x( 'Encrypted', 'column', 'bck-mcp' ), esc_html( Selftest::size( $bytes ) . ' · ' . sprintf( _n( '%s file', '%s files', $count, 'bck-mcp' ), number_format_i18n( $count ) ) ) );

		// Details: duration of the backup and of the upload.
		$duration = isset( $l['duration'] ) ? (float) $l['duration'] : ( isset( $part['duration'] ) ? (float) $part['duration'] : null );
		$steps    = isset( $l['steps'] ) ? (int) $l['steps'] : ( isset( $part['steps'] ) ? (int) $part['steps'] : 0 );
		$dur      = array();
		if ( null !== $duration && $steps ) {
			/* translators: 1: duration, e.g. 4 min 12 s, 2: number of steps */
			$dur[] = sprintf( _n( '%1$s, %2$s step', '%1$s, %2$s steps', $steps, 'bck-mcp' ), Selftest::secs( $duration ), number_format_i18n( $steps ) );
		} elseif ( null !== $duration ) {
			$dur[] = Selftest::secs( $duration );
		}
		if ( $rec && isset( $rec['duration'] ) ) {
			/* translators: %s: duration of the upload, e.g. 2 min 5 s */
			$dur[] = sprintf( __( 'Upload %s', 'bck-mcp' ), Selftest::secs( (float) $rec['duration'] ) );
		}
		if ( $dur ) {
			$facts[] = array( _x( 'Duration', 'column', 'bck-mcp' ), esc_html( implode( ' · ', $dur ) ) );
		}

		// Details: the name, an older key, where the backup is.
		$facts[] = array( _x( 'Name', 'backup detail', 'bck-mcp' ), '<code>' . esc_html( $id ) . '</code>' );
		$fp      = $k ? (string) $k['fingerprint'] : ( $rec ? (string) $rec['fingerprint'] : '' );
		if ( '' !== $fp && '' !== $active_fp && $fp !== $active_fp ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$facts[] = array( _x( 'Key', 'backup detail', 'bck-mcp' ), esc_html( sprintf( __( '%s, an older key. Its key line opens this backup.', 'bck-mcp' ), $fp ) ) );
		}
		$facts[] = array( _x( 'Location', 'column', 'bck-mcp' ), self::places_cell( $b, $rec ) );

		$dl = '';
		foreach ( $facts as $f ) {
			$dl .= '<div><dt>' . esc_html( $f[0] ) . '</dt><dd>' . $f[1] . '</dd></div>';
		}
		$more = '';
		if ( ! empty( $l['warning_count'] ) ) {
			$wn = (int) $l['warning_count'];
			/* translators: %s: number of warnings */
			$more .= '<details class="bck-warn"><summary>' . esc_html( sprintf( _n( '%s warning', '%s warnings', $wn, 'bck-mcp' ), number_format_i18n( $wn ) ) ) . '</summary><ul><li>' . implode( '</li><li>', array_map( 'esc_html', (array) $l['warnings'] ) ) . '</li></ul></details>';
		}
		if ( $b ) {
			$more .= '<div class="bck-actions"><button type="button" class="button bck-button-danger" data-delete="' . esc_attr( $id ) . '" data-name="' . esc_attr( $id ) . '" data-drive="' . ( $rec ? '1' : '0' ) . '">' . esc_html__( 'Delete on the server', 'bck-mcp' ) . '</button></div>';
		}
		return $row . '<tr class="bck-backup-detail" id="' . esc_attr( $box ) . '" hidden><td colspan="5"><dl class="bck-hub-facts">' . $dl . '</dl>' . $more . '</td></tr>';
	}

	/**
	 * Column "State": is the backup safe in Google Drive.
	 *
	 * @param array|null $b   Local backup.
	 * @param array|null $rec Entry in the Drive index.
	 * @return string HTML.
	 */
	private static function state_cell( $b, $rec ) {
		if ( $rec ) {
			$c = isset( $rec['check'] ) ? (array) $rec['check'] : array();
			if ( isset( $c['status'] ) && 'ok' !== $c['status'] ) {
				return self::chip( 'bad', __( 'problem in Google Drive', 'bck-mcp' ) ) . ( isset( $c['text'] ) && '' !== (string) $c['text'] ? '<span class="bck-sub">' . esc_html( (string) $c['text'] ) . '</span>' : '' );
			}
			return self::chip( 'ok', __( 'checked in Google Drive', 'bck-mcp' ) );
		}
		$d = $b ? $b['drive'] : array( 'status' => '' );
		if ( 'partial' === $d['status'] ) {
			return self::chip( 'warn', __( 'upload incomplete', 'bck-mcp' ) );
		}
		return self::chip( 'info', __( 'only on the server', 'bck-mcp' ) );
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
	 * Server: a link-styled button that opens the folder path and one sentence on what is in it.
	 * A folder on the server has no address in the browser (it is locked from outside), so this
	 * is the closest thing to a link.
	 *
	 * @param array $b Local backup.
	 * @return string
	 */
	private static function server_place( $b ) {
		$path = Workdir::label() . '/backups/' . basename( $b['dir'] );
		return '<button type="button" class="bck-place bck-link-button" data-server="' . esc_attr( $path ) . '" data-summary="' . esc_attr( self::server_summary( $b['dir'] ) ) . '">' . esc_html__( 'Server', 'bck-mcp' ) . '</button>';
	}

	/**
	 * What lies in the folder of a backup: the encrypted files with their size together and what
	 * they are, then the files bck-mcp keeps beside them to manage the backup.
	 *
	 * @param string $dir Folder of the backup.
	 * @return string
	 */
	private static function server_summary( $dir ) {
		$count = array(
			'database' => 0,
			'manifest' => 0,
			'parts'    => 0,
			'other'    => 0,
		);
		$bytes = 0;
		$names = scandir( $dir );
		foreach ( is_array( $names ) ? $names : array() as $f ) {
			if ( ! is_string( $f ) || '' === $f || '.' === $f[0] || ! is_file( $dir . '/' . $f ) ) {
				continue;
			}
			if ( '.bck' !== substr( $f, -4 ) ) {
				++$count['other'];
				continue;
			}
			$bytes += (int) filesize( $dir . '/' . $f );
			if ( Backup_Job::FILES['database'] === $f ) {
				++$count['database'];
			} elseif ( Backup_Job::FILES['manifest'] === $f ) {
				++$count['manifest'];
			} else {
				++$count['parts'];
			}
		}
		$n = $count['database'] + $count['manifest'] + $count['parts'];
		if ( 0 === $n ) {
			return __( 'There are no encrypted files in it yet.', 'bck-mcp' );
		}
		$items = array();
		if ( $count['database'] ) {
			$items[] = __( 'the database', 'bck-mcp' );
		}
		if ( $count['manifest'] ) {
			$items[] = __( 'a table of contents', 'bck-mcp' );
		}
		if ( $count['parts'] ) {
			/* translators: %s: number of parts */
			$items[] = sprintf( _n( '%s part with the files of the website', '%s parts with the files of the website', $count['parts'], 'bck-mcp' ), number_format_i18n( $count['parts'] ) );
		}
		/* translators: 1: number of encrypted files, 2: their size together, e.g. "2.11 GB", 3: what they are, as a list */
		$text = sprintf( _n( 'It consists of %1$s encrypted file, together %2$s: %3$s.', 'It consists of %1$s encrypted files, together %2$s: %3$s.', $n, 'bck-mcp' ), number_format_i18n( $n ), Selftest::size( $bytes ), wp_sprintf( '%l', $items ) );
		if ( $count['other'] ) {
			/* translators: %s: number of files */
			$text .= ' ' . sprintf( _n( 'Next to them is %s file that bck-mcp uses to manage the backup.', 'Next to them are %s files that bck-mcp uses to manage the backup.', $count['other'], 'bck-mcp' ), number_format_i18n( $count['other'] ) );
		}
		return $text;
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
	 * The newest runs, shown on the page "Diagnostics". A scheduled run that started late says
	 * when it was planned.
	 *
	 * @return string
	 */
	public static function runs_html() {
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
	 * Form for opening a backup as a test, as a template; the dialog on the page Emergency shows a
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
		$h = '<template id="bck-verify-template"><p>' . esc_html__( 'Choose a full backup and, if you like, one of its daily backups. bck-mcp needs the key line only to open these backups and does not store it. Next time you paste it again; it stays valid.', 'bck-mcp' ) . '</p>'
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
		// Per backup a head row and one row per fact: the result sits in the narrow value column
		// of a row, where a table with five columns would run out of the box.
		$h = '';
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
			$h    .= '<tbody>'
				. '<tr><th colspan="2" scope="rowgroup" class="bck-verify-head"><span><code>' . esc_html( $it['id'] ) . '</code>' . self::chip( $state, Ui::state_label( $state ) ) . '</span></th></tr>'
				. '<tr><th scope="row">' . esc_html_x( 'Encrypted files', 'column', 'bck-mcp' ) . '</th><td>' . esc_html( $parts ) . '</td></tr>'
				. '<tr><th scope="row">' . esc_html_x( 'Database', 'column', 'bck-mcp' ) . '</th><td>' . esc_html( $db ) . '</td></tr>'
				. '<tr><th scope="row">' . esc_html_x( 'Files in the backup', 'column', 'bck-mcp' ) . '</th><td>' . esc_html( $files ) . '</td></tr>'
				. '</tbody>';
		}
		/* translators: 1: date and time of the test, 2: duration */
		$foot = sprintf( __( 'Test run on %1$s, took %2$s.', 'bck-mcp' ), self::when( $r['time'] ), Selftest::secs( (float) $r['duration'] ) );
		return Ui::table( $h, 'bck-verify' ) . '<p class="bck-time">' . esc_html( $foot ) . '</p>';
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
	 * Save when this site installs a new version of bck-mcp (Settings, Updates).
	 */
	public static function ajax_updates_save() {
		self::answer(
			function () {
				return array( 'mode' => Updater::save_mode( self::post( 'mode' ) ) );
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
					return array( 'message' => __( 'No backup of the last 14 days is in the list. There was nothing to check.', 'bck-mcp' ) );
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

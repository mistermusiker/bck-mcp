<?php
/**
 * Page "Restore": the backups of this website, and putting one of them in. On top the card of
 * the backup that is being prepared, is prepared or is in (only while there is one); below it
 * the list of all backups, newest week first, each with the button "Put in".
 *
 * Restore_Job fetches a backup, checks it and puts its files and its database next to the
 * website; Restore_Switch then makes the two change places, undoes that, or deletes the state
 * from before. The buttons are served by assets/backup.js.
 *
 * What is needed when the website no longer runs at all (Google account, key line, rescue
 * page) and the checks of the backups stand on the page Emergency (class-admin-emergency.php)
 * since 0.9.11.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page "Restore".
 */
class Admin_Restore {

	const SLUG = 'bck-mcp-restore';

	/**
	 * Hooks (the page itself is registered by Admin::menu).
	 */
	public static function init() {
		foreach ( array( 'restore_start', 'restore_discard', 'restore_apply', 'restore_undo', 'restore_old_delete', 'drive_import' ) as $a ) {
			add_action( 'wp_ajax_bck_mcp_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	/**
	 * Answer an AJAX call of the page: nonce, capability, then the callback as JSON.
	 *
	 * @param callable $fn Callback returning data.
	 */
	private static function answer( $fn ) {
		check_ajax_referer( Admin_Backup::NONCE );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'bck-mcp' ) ), 403 );
		}
		try {
			wp_send_json_success( $fn() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}
	}

	/**
	 * First part of "Check backups in Google Drive": read the backups that are in Google Drive but
	 * not in the list. The first call finds the week folders, the next ones ("more") read them,
	 * each for a few seconds, until "done"; then the page calls drive_check.
	 */
	public static function ajax_drive_import() {
		self::answer(
			function () {
				return empty( $_POST['more'] ) ? Drive_Import::start() : Drive_Import::step(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in answer().
			}
		);
	}

	/**
	 * Start preparing a backup. The key line is used once and not stored.
	 */
	public static function ajax_restore_start() {
		self::answer(
			function () {
				// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in answer().
				$id    = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
				$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
				$line  = isset( $_POST['line'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['line'] ) ) ) : '';
				// phpcs:enable
				Restore_Job::start( $id, $scope, $line );
				return Engine::status();
			}
		);
	}

	/**
	 * Discard what is prepared.
	 */
	public static function ajax_restore_discard() {
		self::answer(
			function () {
				Restore_Job::discard();
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Put the prepared backup in. The two choices of the dialog come along.
	 */
	public static function ajax_restore_apply() {
		self::answer(
			function () {
				// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in answer().
				$settings = isset( $_POST['settings'] ) ? sanitize_key( wp_unslash( $_POST['settings'] ) ) : 'current';
				$config   = isset( $_POST['config'] ) ? sanitize_key( wp_unslash( $_POST['config'] ) ) : 'current';
				// phpcs:enable
				Restore_Switch::apply( 'backup' !== $settings, 'backup' !== $config );
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Undo putting the backup in.
	 */
	public static function ajax_restore_undo() {
		self::answer(
			function () {
				Restore_Switch::undo();
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Delete the state from before the backup was put in.
	 */
	public static function ajax_restore_old_delete() {
		self::answer(
			function () {
				Restore_Switch::delete_old();
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Names of the three scopes.
	 *
	 * @return array scope => name.
	 */
	private static function scopes() {
		return array(
			'all'   => _x( 'Everything', 'restore scope', 'bck-mcp' ),
			'db'    => _x( 'Database only', 'restore scope', 'bck-mcp' ),
			'files' => _x( 'Files only', 'restore scope', 'bck-mcp' ),
		);
	}

	/**
	 * Day, time and kind of a backup, e.g. "Thu 26.11. 18:40, daily backup".
	 *
	 * @param string $id Backup id.
	 * @return string
	 */
	private static function backup_name( $id ) {
		$kind = 'full' === Backup_Job::kind_of( $id ) ? __( 'Full backup', 'bck-mcp' ) : __( 'Daily backup', 'bck-mcp' );
		return Ui::day_short_date_time( Backup_Job::id_time( $id ) ) . ', ' . $kind;
	}

	/**
	 * Card on top of the page, only while there is something to say: a backup is being prepared,
	 * is prepared, is in (with the way back and the old state), or preparing failed.
	 *
	 * @param array $job Engine status.
	 * @return array HTML ('' when nothing is prepared), and why no other backup can be chosen
	 *               right now ('' when one can).
	 */
	private static function state_section( $job ) {
		$mine    = isset( $job['type'] ) && 'restore' === $job['type'];
		$running = 'running' === $job['status'];
		$wait    = __( 'No other backup can be chosen until the step above is finished.', 'bck-mcp' );
		$in      = __( 'A backup is in. Delete the old state or undo putting it in before you choose another one.', 'bck-mcp' );
		if ( Restore_Switch::busy() ) {
			return array(
				Ui::open( 'bck-restore-run', __( 'Put a backup in', 'bck-mcp' ) ) . Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), '<p class="bck-progress">' . esc_html__( 'A backup is being put in or taken out right now. Please wait a moment and load the page again.', 'bck-mcp' ) . '</p>' ) ) . Ui::close(),
				$wait,
			);
		}
		if ( ! Restore_Switch::settle() ) {
			return array(
				Ui::open( 'bck-restore-run', __( 'Put a backup in', 'bck-mcp' ) ) . Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), '<p class="bck-alert">' . esc_html__( 'Putting a backup in, or undoing that, was cut off and could not be taken back completely. Nothing more is changed here. Load the page again. If this notice stays, do not change anything on the website. Copy the report under Diagnostics (“Copy report”) and give it to whoever looks after bck-mcp for you.', 'bck-mcp' ) . '</p>' ) ) . Ui::close(),
				$wait,
			);
		}
		$state = Restore_Job::state();
		if ( $state && 'deleting' === $state['state'] ) {
			return array(
				Ui::open( 'bck-restore-run', __( 'Backup that is in', 'bck-mcp' ) ) . Ui::rows(
					Ui::row(
						__( 'Old state', 'bck-mcp' ),
						esc_html__( 'The old state from before the backup was put in is partly deleted. Please finish deleting it.', 'bck-mcp' ),
						'<button type="button" class="button bck-button-danger" id="bck-restore-old-delete" data-confirm="' . esc_attr__( 'Delete the old state from before the backup was put in? After that, putting the backup in can no longer be undone.', 'bck-mcp' ) . '"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( 'Delete', 'bck-mcp' ) . '</button>'
					)
				) . Ui::close(),
				$in,
			);
		}
		if ( Restore_Switch::old_exists() ) {
			return array( Ui::open( 'bck-restore-run', __( 'Backup that is in', 'bck-mcp' ) ) . Ui::rows( self::switched_rows( $state, $running ) ) . Ui::close(), $in );
		}
		if ( $state && 'ready' !== $state['state'] ) {
			// The note says "put in", but no old state is there: it was undone and the request
			// ended before the note was corrected.
			$state['state'] = 'ready';
			update_option( Restore_Job::OPTION, $state, false );
		}

		if ( $running && $mine ) {
			$html = '<p class="bck-progress" id="bck-job-progress">' . esc_html( (string) $job['text'] ) . '</p>'
				. '<span class="bck-sub">' . esc_html__( 'You can leave this page; the job goes on. Nothing is changed on the website.', 'bck-mcp' ) . '</span>';
			return array(
				Ui::open( 'bck-restore-run', __( 'A backup is being prepared', 'bck-mcp' ) )
					. Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), $html, '<button type="button" class="button" id="bck-restore-cancel">' . esc_html__( 'Cancel', 'bck-mcp' ) . '</button>' ) )
					. Ui::close(),
				__( 'A backup is being prepared. Wait until it is ready, or cancel it.', 'bck-mcp' ),
			);
		}
		if ( $state ) {
			$scopes = self::scopes();
			$scope  = isset( $scopes[ $state['scope'] ] ) ? $scopes[ $state['scope'] ] : (string) $state['scope'];
			$html   = Ui::chip( 'ok', _x( 'ready', 'prepared restore', 'bck-mcp' ) ) . ' '
				/* translators: 1: day, time and kind of the backup, 2: scope, e.g. Everything */
				. '<strong>' . esc_html( sprintf( __( '%1$s, scope: %2$s', 'bck-mcp' ), self::backup_name( (string) $state['target'] ), $scope ) ) . '</strong>';
			if ( 'db' !== $state['scope'] ) {
				$html .= '<span class="bck-sub">' . sprintf(
					/* translators: 1: number of files, 2: size, e.g. 2.1 GB, 3: folder */
					esc_html( _n( '%1$s file, %2$s, lies unpacked in the working folder under %3$s.', '%1$s files, %2$s, lie unpacked in the working folder under %3$s.', (int) $state['files'], 'bck-mcp' ) ),
					esc_html( number_format_i18n( (int) $state['files'] ) ),
					esc_html( Selftest::size( (int) $state['bytes'] ) ),
					'<code>restore/files</code>'
				) . '</span>';
			}
			if ( 'files' !== $state['scope'] ) {
				$html .= '<span class="bck-sub">' . sprintf(
					/* translators: 1: number of tables, 2: size of the SQL, e.g. 115 MB, 3: table prefix */
					esc_html( _n( '%1$s table, %2$s SQL, lies in the database under the prefix %3$s.', '%1$s tables, %2$s SQL, lie in the database under the prefix %3$s.', (int) $state['tables'], 'bck-mcp' ) ),
					esc_html( number_format_i18n( (int) $state['tables'] ) ),
					esc_html( Selftest::size( (int) $state['sql_bytes'] ) ),
					'<code>' . esc_html( (string) $state['prefix'] ) . '</code>'
				) . '</span>';
			}
			if ( ! empty( $state['skipped'] ) ) {
				$html .= '<span class="bck-sub">' . esc_html(
					sprintf(
						/* translators: %s: number of files */
						_n( '%s file is missing from the prepared backup and so also after putting it in: its name cannot be created safely on this server.', '%s files are missing from the prepared backup and so also after putting it in: their names cannot be created safely on this server.', (int) $state['skipped'], 'bck-mcp' ),
						number_format_i18n( (int) $state['skipped'] )
					)
				) . '</span>';
			}
			if ( (int) $state['fetched'] > 0 ) {
				/* translators: %s: size, e.g. 2.1 GB */
				$html .= '<span class="bck-sub">' . esc_html( sprintf( __( '%s came from Google Drive.', 'bck-mcp' ), Selftest::size( (int) $state['fetched'] ) ) ) . '</span>';
			}
			$html .= '<span class="bck-sub">' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: duration, e.g. 4 min */
					__( 'Nothing was changed on the website. Prepared on %1$s, took %2$s.', 'bck-mcp' ),
					Ui::date_time( (int) $state['time'] ),
					human_time_diff( 0, max( 1, (int) $state['duration'] ) )
				)
			) . '</span>';
			$actions = '<button type="button" class="button bck-button-danger" id="bck-restore-discard"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( 'Discard', 'bck-mcp' ) . '</button>'
				. '<button type="button" class="button button-primary" id="bck-restore-apply"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( 'Put the backup in', 'bck-mcp' ) . '</button>';
			$html   .= self::apply_template( $state, $scope );
			return array(
				Ui::open( 'bck-restore-run', __( 'Prepared backup', 'bck-mcp' ) ) . Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), $html, $actions ) ) . Ui::close(),
				__( 'A backup is prepared. Put it in or discard it before you choose another one.', 'bck-mcp' ),
			);
		}

		// Nothing is prepared: the card only shows up to report a failure or what was left behind.
		$html = '';
		$left = ! $running && Restore_Job::leftovers();
		if ( $mine && 'failed' === $job['status'] ) {
			$html .= '<p class="bck-alert">' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: error message */
					__( 'Preparing failed (%1$s): %2$s', 'bck-mcp' ),
					Ui::date_time( (int) $job['updated'] ),
					(string) $job['error']
				)
			) . ' ' . esc_html( $left ? __( 'The website is unchanged.', 'bck-mcp' ) : __( 'What was fetched and unpacked has been removed. The website is unchanged.', 'bck-mcp' ) ) . '</p>';
		}
		if ( $left ) {
			$html .= '<p class="bck-alert">' . esc_html__( 'Files or tables of an earlier run are still there. “Discard” removes them.', 'bck-mcp' ) . '</p>';
		}
		if ( '' === $html ) {
			return array( '', '' );
		}
		$html .= esc_html__( 'Nothing is prepared.', 'bck-mcp' );
		return array(
			Ui::open( 'bck-restore-run', __( 'Prepared backup', 'bck-mcp' ) )
				. Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), $html, $left ? '<button type="button" class="button bck-button-danger" id="bck-restore-discard">' . esc_html__( 'Discard', 'bck-mcp' ) . '</button>' : '' ) )
				. Ui::close(),
			'',
		);
	}

	/**
	 * Section "Backups of this site": every backup that can be put in, newest week first; the
	 * newest week is open, older ones fold open. Each row has the button "Put in", which opens
	 * the dialog for this backup.
	 *
	 * @param array  $job     Engine status.
	 * @param string $blocked Why no backup can be chosen right now, '' when one can.
	 * @return string HTML.
	 */
	private static function list_section( $job, $blocked ) {
		$running   = 'running' === $job['status'];
		$mine      = $running && isset( $job['type'] ) && 'restore' === $job['type'];
		$connected = Google::is_connected();
		if ( '' === $blocked && $running ) {
			$blocked = __( 'A backup, an upload or a test is running right now. Please wait until it is done.', 'bck-mcp' );
		}
		$choices = Restore_Job::choices();

		// Sizes: from the server where the backup is there, else from the list of Google Drive.
		$bytes = array();
		foreach ( Upload_Job::index() as $id => $rec ) {
			$bytes[ (string) $id ] = isset( $rec['bytes'] ) ? (int) $rec['bytes'] : 0;
		}
		try {
			foreach ( Backup_Job::local() as $b ) {
				if ( $b['header'] ) {
					$bytes[ (string) $b['id'] ] = (int) $b['bytes'];
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // The list then shows the sizes Google Drive knows.
		}

		$drive = '<button type="button" class="button' . ( $choices ? '' : ' button-primary' ) . '" id="bck-drive-check"' . ( $connected && ! $running ? '' : ' disabled' ) . '>' . esc_html__( 'Check backups in Google Drive', 'bck-mcp' ) . '</button>';
		$html  = Ui::open( 'bck-restore-list', __( 'Backups of this site', 'bck-mcp' ), $connected ? $drive : '' );
		// Progress of a backup, an upload or a test started elsewhere; the page loads again when it ends.
		if ( ! $mine ) {
			$html .= '<p class="bck-progress" id="bck-job-progress"' . ( $running ? '' : ' hidden' ) . '>' . esc_html( $running ? (string) $job['text'] : '' ) . '</p>';
		}
		$html .= '<p class="bck-progress" id="bck-import-progress" hidden></p>';
		if ( ! $choices ) {
			$html .= '<p class="bck-empty">' . esc_html__( 'There is no backup of this site in the list yet.', 'bck-mcp' ) . '</p>'
				. Ui::lead(
					$connected
						? __( 'Are its backups already in Google Drive, for example because the plugin was installed again? “Check backups in Google Drive” looks there and adds every complete backup here.', 'bck-mcp' )
						: __( 'The first backup is made on the page Backups, with “Back up now”.', 'bck-mcp' )
				);
			return $html . Ui::close();
		}
		if ( '' !== $blocked ) {
			$html .= Ui::lead( $blocked );
		} elseif ( ! $connected ) {
			$html .= Ui::lead( __( 'Google Drive is not connected. Only backups that are on the server can be put in.', 'bck-mcp' ) );
		} else {
			$html .= Ui::lead( __( 'The current week is on the server, older weeks bck-mcp fetches from Google Drive. A daily backup is put in together with its full backup.', 'bck-mcp' ) );
		}

		// One group per week: the full backup and its daily backups.
		$local  = array();
		$groups = array();
		foreach ( $choices as $c ) {
			$local[ $c['id'] ] = ! empty( $c['local'] );
			$gid               = 'full' === $c['kind'] || '' === $c['base_id'] ? $c['id'] : $c['base_id'];
			$groups[ $gid ][]  = $c;
		}
		uksort(
			$groups,
			function ( $a, $b ) {
				return Backup_Job::id_time( (string) $b ) - Backup_Job::id_time( (string) $a );
			}
		);
		$off   = '' !== $blocked ? ' disabled' : '';
		$table = '<thead><tr><th>' . esc_html_x( 'Backup', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Type', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Size', 'column', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'Where', 'column', 'bck-mcp' ) . '</th><th><span class="screen-reader-text">' . esc_html_x( 'Actions', 'column', 'bck-mcp' ) . '</span></th></tr></thead>';
		$first = true;
		foreach ( $groups as $gid => $list ) {
			$start      = Backup_Job::id_time( (string) $gid );
			$day        = wp_date( 'D', $start ) . ' ' . Ui::short_date( $start );
			$sum        = 0;
			$drive_only = true;
			foreach ( $list as $c ) {
				$sum       += isset( $bytes[ $c['id'] ] ) ? $bytes[ $c['id'] ] : 0;
				$drive_only = $drive_only && empty( $c['local'] );
			}
			$count = count( $list );
			if ( $drive_only ) {
				/* translators: 1: number of backups, 2: size, e.g. 1.2 GB */
				$sub = sprintf( _n( '%1$s backup · %2$s in total · only in Google Drive', '%1$s backups · %2$s in total · only in Google Drive', $count, 'bck-mcp' ), number_format_i18n( $count ), Selftest::size( $sum ) );
			} else {
				/* translators: 1: number of backups, 2: size, e.g. 1.2 GB */
				$sub = sprintf( _n( '%1$s backup · %2$s in total', '%1$s backups · %2$s in total', $count, 'bck-mcp' ), number_format_i18n( $count ), Selftest::size( $sum ) );
			}
			/* translators: %s: weekday and date of the full backup, e.g. Sun 11/22 */
			$label  = sprintf( __( 'Week from %s', 'bck-mcp' ), $day );
			$table .= '<tbody class="bck-group"' . ( $first ? '' : ' data-closed="1"' ) . '>'
				. '<tr class="bck-group-head"><td colspan="5"><button type="button" class="bck-group-toggle" aria-expanded="' . ( $first ? 'true' : 'false' ) . '">'
				. '<span class="dashicons dashicons-arrow-' . ( $first ? 'down' : 'right' ) . '-alt2" aria-hidden="true"></span>' . esc_html( $label ) . '</button>'
				. '<span class="bck-group-sub">' . esc_html( $sub ) . '</span></td></tr>';
			foreach ( $list as $c ) {
				$here = ! empty( $c['local'] );
				// Without Google Drive, a backup that is not (completely) on the server cannot be fetched.
				$gone = ! $connected && ( ! $here || ( 'full' !== $c['kind'] && empty( $local[ $gid ] ) ) );
				if ( 'full' === $c['kind'] ) {
					$note = $here ? __( 'It is on the server.', 'bck-mcp' ) : __( 'It is fetched from Google Drive.', 'bck-mcp' );
				} else {
					/* translators: %s: weekday and date of the full backup, e.g. Sun 11/22 */
					$note = sprintf( __( 'It is prepared together with its full backup of %s.', 'bck-mcp' ), $day ) . ' '
						. ( $here && ! empty( $local[ $gid ] ) ? __( 'Both are on the server.', 'bck-mcp' ) : __( 'What is no longer on the server is fetched from Google Drive.', 'bck-mcp' ) );
				}
				$table .= '<tr class="bck-backup-row"><td><span class="bck-when">' . esc_html( Ui::day_short_date_time( (int) $c['time'] ) ) . '</span></td>'
					. '<td>' . esc_html( 'full' === $c['kind'] ? __( 'Full backup', 'bck-mcp' ) : __( 'Daily backup', 'bck-mcp' ) ) . '</td>'
					. '<td class="bck-nowrap">' . esc_html( isset( $bytes[ $c['id'] ] ) && $bytes[ $c['id'] ] ? Selftest::size( $bytes[ $c['id'] ] ) : '' ) . '</td>'
					. '<td>' . esc_html( $here ? __( 'on the server', 'bck-mcp' ) : __( 'in Google Drive', 'bck-mcp' ) ) . '</td>'
					. '<td class="bck-row-actions"><div class="bck-row-buttons"><button type="button" class="button" data-restore="' . esc_attr( $c['id'] ) . '" data-name="' . esc_attr( self::backup_name( (string) $c['id'] ) ) . '" data-note="' . esc_attr( $note ) . '"' . ( $gone ? ' disabled' : $off ) . '>' . esc_html_x( 'Put in', 'button', 'bck-mcp' ) . '</button></div></td></tr>';
			}
			$table .= '</tbody>';
			$first  = false;
		}
		$html .= Ui::table( $table, 'bck-backups bck-restore-list' );
		if ( $connected ) {
			$html .= '<p class="bck-next-page">' . esc_html__( 'Is a backup missing? “Check backups in Google Drive” looks in Google Drive and adds what is there.', 'bck-mcp' ) . '</p>';
		}
		return $html . Ui::close() . ( '' === $blocked ? self::run_template() : '' );
	}

	/**
	 * Rows while a backup is in and the state from before still lies there: what is in, the
	 * way back, and the old state with the space it takes.
	 *
	 * @param array|null $state   State of the restore (may be missing after a request that ended early).
	 * @param bool       $running A job is running.
	 * @return string HTML.
	 */
	private static function switched_rows( $state, $running ) {
		$off  = $running ? ' disabled' : '';
		$what = Ui::chip( 'ok', _x( 'put in', 'restore', 'bck-mcp' ) );
		if ( $state && isset( $state['target'], $state['scope'] ) ) {
			$scopes = self::scopes();
			$scope  = isset( $scopes[ $state['scope'] ] ) ? $scopes[ $state['scope'] ] : (string) $state['scope'];
			/* translators: 1: day, time and kind of the backup, 2: scope, e.g. Everything */
			$what .= ' <strong>' . esc_html( sprintf( __( '%1$s, scope: %2$s', 'bck-mcp' ), self::backup_name( (string) $state['target'] ), $scope ) ) . '</strong>';
			if ( ! empty( $state['switched'] ) ) {
				/* translators: %s: date and time */
				$what .= '<span class="bck-sub">' . esc_html( sprintf( __( 'Put in on %s.', 'bck-mcp' ), Ui::date_time( (int) $state['switched'] ) ) ) . '</span>';
			}
		}
		$bytes = Restore_Switch::old_bytes( $state );
		$old   = $bytes > 0
			/* translators: %s: size, e.g. 2.2 GB */
			? sprintf( __( 'The old state from before the backup was put in takes %s of space.', 'bck-mcp' ), Selftest::size( $bytes ) )
			: __( 'The old state from before the backup was put in still takes space.', 'bck-mcp' );
		$ask   = $bytes > 0
			/* translators: %s: size, e.g. 2.2 GB */
			? sprintf( __( 'The old state from before the backup was put in takes %s of space. Delete it? After that, putting the backup in can no longer be undone.', 'bck-mcp' ), Selftest::size( $bytes ) )
			: __( 'Delete the old state from before the backup was put in? After that, putting the backup in can no longer be undone.', 'bck-mcp' );
		return Ui::row( __( 'Backup', 'bck-mcp' ), $what )
			. Ui::row(
				__( 'Undo putting the backup in', 'bck-mcp' ),
				esc_html__( 'Back to the state before: the website becomes what it was right before the backup was put in. What has been added since then is lost.', 'bck-mcp' ),
				'<button type="button" class="button" id="bck-restore-undo"' . $off . '>' . esc_html__( 'Undo', 'bck-mcp' ) . '</button>'
			)
			. Ui::row(
				__( 'Old state', 'bck-mcp' ),
				esc_html( $old ),
				'<button type="button" class="button bck-button-danger" id="bck-restore-old-delete" data-confirm="' . esc_attr( $ask ) . '"' . $off . '>' . esc_html__( 'Delete', 'bck-mcp' ) . '</button>'
			);
	}

	/**
	 * One choice of the dialog "Put the backup in".
	 *
	 * @param string $name    Name of the radio group.
	 * @param string $value   Value.
	 * @param bool   $checked Chosen at first.
	 * @param string $label   Label.
	 * @param string $text    Line below the label.
	 * @param bool   $off     Cannot be chosen.
	 * @return string HTML.
	 */
	private static function choice( $name, $value, $checked, $label, $text, $off = false ) {
		return '<label class="bck-hub-opt"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( $checked ? ' checked' : '' ) . ( $off ? ' disabled' : '' ) . '>'
			. '<span class="bck-hub-opt-text"><span><strong>' . esc_html( $label ) . '</strong>' . ( $checked ? ' ' . esc_html__( '(recommended)', 'bck-mcp' ) : '' ) . '</span><small>' . esc_html( $text ) . '</small></span></label>';
	}

	/**
	 * Form of the dialog "Put the backup in": what happens, and the two questions that are asked
	 * every time (the settings of bck-mcp, wp-config.php).
	 *
	 * @param array  $state State of the restore.
	 * @param string $scope Name of the scope.
	 * @return string HTML.
	 */
	private static function apply_template( $state, $scope ) {
		// Say what is lost: everything added since the backup, for the parts that are put in.
		if ( 'db' === $state['scope'] ) {
			/* translators: 1: day, time and kind of the backup, 2: scope, e.g. Database only */
			$says = __( 'The database of the backup of %1$s is put in (scope: %2$s). Posts, pages, orders and comments are then as they were on that day. What was added since is then no longer on the website. The files stay as they are today. For a few seconds, visitors see a maintenance notice.', 'bck-mcp' );
		} elseif ( 'files' === $state['scope'] ) {
			/* translators: 1: day, time and kind of the backup, 2: scope, e.g. Files only */
			$says = __( 'The files of the backup of %1$s are put in (scope: %2$s). The files of the website are then as they were on that day. What was uploaded since is then no longer on the website. The database stays as it is today. For a few seconds, visitors see a maintenance notice.', 'bck-mcp' );
		} else {
			/* translators: 1: day, time and kind of the backup, 2: scope, e.g. Everything */
			$says = __( 'The backup of %1$s is put in (scope: %2$s). The website is then as it was on that day. What was added since, for example posts, orders or uploaded files, is then no longer on the website. For a few seconds, visitors see a maintenance notice.', 'bck-mcp' );
		}
		$h = '<template id="bck-apply-template"><p>' . esc_html( sprintf( $says, self::backup_name( (string) $state['target'] ), $scope ) ) . '</p><p>' . esc_html__( 'The state from before stays next to the website until you delete it. Until then you can undo putting the backup in.', 'bck-mcp' ) . '</p>';
		if ( 'files' !== $state['scope'] ) {
			$h .= '<p class="bck-dialog-row">' . esc_html__( 'Settings of bck-mcp (key, Google connection, hub, schedule)', 'bck-mcp' ) . '</p>'
				. self::choice( 'bck-apply-settings', 'current', true, __( 'Keep those of today', 'bck-mcp' ), __( 'bck-mcp goes on backing up without a new setup.', 'bck-mcp' ) )
				. ( isset( $state['carried'] ) && 'current' === $state['carried']
					? self::choice( 'bck-apply-settings', 'backup', false, __( 'Take those of the backup', 'bck-mcp' ), __( 'No longer possible for this prepared backup: an earlier try already replaced them. Discard it and prepare it again.', 'bck-mcp' ), true )
					: self::choice( 'bck-apply-settings', 'backup', false, __( 'Take those of the backup', 'bck-mcp' ), __( 'As on the day of the backup. A key changed since then or a new Google connection would be lost.', 'bck-mcp' ) ) );
		}
		if ( 'db' !== $state['scope'] ) {
			$h .= '<p class="bck-dialog-row">' . esc_html__( 'wp-config.php (access data of the database)', 'bck-mcp' ) . '</p>'
				. self::choice( 'bck-apply-config', 'current', true, __( 'Keep the one of today', 'bck-mcp' ), __( 'The website stays connected to its database. The file of the backup stays in the working folder.', 'bck-mcp' ) )
				. self::choice( 'bck-apply-config', 'backup', false, __( 'Take the one of the backup', 'bck-mcp' ), __( 'If the access data changed since the backup, the website no longer reaches its database.', 'bck-mcp' ) );
		}
		return $h . '<div class="bck-dialog-error" id="bck-apply-error"></div></template>';
	}

	/**
	 * Form of the dialog "Put a backup in" (first step, preparing): the backup chosen in the
	 * list (filled in by backup.js), the scope and the key line.
	 *
	 * @return string HTML.
	 */
	private static function run_template() {
		$texts = array(
			'all'   => __( 'Files and database. The website is then as it was on that day.', 'bck-mcp' ),
			'db'    => __( 'Posts, pages, orders, comments and settings. The files stay as they are today.', 'bck-mcp' ),
			'files' => __( 'Themes, plugins and uploaded files. The database stays as it is today.', 'bck-mcp' ),
		);
		$h     = '<template id="bck-restore-template"><p>' . esc_html__( 'The backup is only prepared now: checked and unpacked next to the website. The website stays as it is. It is put in only when you confirm that afterwards.', 'bck-mcp' ) . '</p>'
			. '<p class="bck-hub-keybox"><strong id="bck-restore-name"></strong><br><span id="bck-restore-note"></span></p>'
			. '<span class="bck-hub-dlabel">' . esc_html__( 'Scope', 'bck-mcp' ) . '</span>';
		foreach ( self::scopes() as $key => $label ) {
			$h .= '<label class="bck-hub-opt"><input type="radio" name="bck-restore-scope" value="' . esc_attr( $key ) . '"' . ( 'all' === $key ? ' checked' : '' ) . '><span class="bck-hub-opt-text"><strong>' . esc_html( $label ) . '</strong><small>' . esc_html( $texts[ $key ] ) . '</small></span></label>';
		}
		return $h . '<label class="bck-hub-dlabel bck-hub-gap" for="bck-restore-line">' . esc_html__( 'Key line', 'bck-mcp' ) . '</label>'
			. '<input type="password" id="bck-restore-line" class="bck-dialog-input bck-mono" autocomplete="off" spellcheck="false" placeholder="bck_priv_…">'
			. '<p class="bck-dialog-note bck-hub-gap">' . esc_html__( 'bck-mcp needs the key line only to open this backup and does not store it. Preparing needs free space on the server and in the database, about as much as the website itself.', 'bck-mcp' ) . '</p>'
			. '<div class="bck-dialog-error" id="bck-restore-error"></div></template>';
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		$job = Engine::status();
		echo '<div class="wrap bck-wrap">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo Ui::title( __( 'Restore', 'bck-mcp' ), __( 'Choose below the backup you want to put in. It is first prepared next to the website, which stays as it is. Then you put it in. The state from before stays until you delete it.', 'bck-mcp' ) );
		echo Admin::notices();
		list( $card, $blocked ) = self::state_section( $job );
		echo $card;
		echo self::list_section( $job, $blocked );
		// phpcs:enable
		echo '</div>';
	}
}

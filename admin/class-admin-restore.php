<?php
/**
 * Page "Restore": everything for the day the website fails, in one place. What is needed then
 * (the Google account with the backups, the key line, the rescue page, the emergency sheet) and
 * what can be checked beforehand (does a backup open with the key line, is everything still in
 * Google Drive).
 *
 * The buttons are served by assets/backup.js, as on the pages they came from: the key line is
 * checked by Admin_Backup::ajax_key_verify, a backup is opened as a test by Verify_Job, Google
 * Drive is asked by Upload_Job::check. The rescue page and the emergency sheet are handed out
 * by Admin_Rescue.
 *
 * Section "Put a backup in" is the restore: Restore_Job fetches a backup, checks it and puts
 * its files and its database next to the website; Restore_Switch then makes the two change
 * places, undoes that, or deletes the state from before.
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
	 * Read backups from Google Drive into the list: the first call finds the week folders, the
	 * next ones ("more") read them, each for a few seconds, until "done".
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
	 * Section "Put a backup back": what is prepared next to the website, and the button that
	 * prepares a backup. One row, in one of four states: nothing, running, ready, failed.
	 *
	 * @param array $job Engine status.
	 * @return string HTML.
	 */
	private static function run_section( $job ) {
		$mine    = isset( $job['type'] ) && 'restore' === $job['type'];
		$running = 'running' === $job['status'];
		$state   = Restore_Job::state();
		$title   = __( 'Put a backup in', 'bck-mcp' );
		$lead    = __( 'A backup is put in in two steps. First it is fetched, checked and unpacked next to the website, which stays as it is. Then you put it in. The state from before stays until you delete it.', 'bck-mcp' );
		$box     = Ui::open( 'bck-restore-run', $title ) . Ui::lead( $lead );
		if ( Restore_Switch::busy() ) {
			return $box . Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), '<p class="bck-progress">' . esc_html__( 'A backup is being put in or taken out right now. Please wait a moment and load the page again.', 'bck-mcp' ) . '</p>' ) ) . Ui::close();
		}
		if ( ! Restore_Switch::settle() ) {
			return $box . Ui::rows( Ui::row( __( 'Backup', 'bck-mcp' ), '<p class="bck-alert">' . esc_html__( 'Putting a backup in, or undoing that, was cut off and could not be taken back completely. Nothing more is changed here. Load the page again. If this notice stays, do not change anything on the website. Copy the report under Diagnostics (“Copy report”) and give it to whoever looks after bck-mcp for you.', 'bck-mcp' ) . '</p>' ) ) . Ui::close();
		}
		$state = Restore_Job::state();
		if ( $state && 'deleting' === $state['state'] ) {
			return $box . Ui::rows(
				Ui::row(
					__( 'Old state', 'bck-mcp' ),
					esc_html__( 'The old state from before the backup was put in is partly deleted. Please finish deleting it.', 'bck-mcp' ),
					'<button type="button" class="button bck-button-danger" id="bck-restore-old-delete" data-confirm="' . esc_attr__( 'Delete the old state from before the backup was put in? After that, putting the backup in can no longer be undone.', 'bck-mcp' ) . '"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( 'Delete', 'bck-mcp' ) . '</button>'
				)
			) . Ui::close();
		}
		if ( Restore_Switch::old_exists() ) {
			return $box . Ui::rows( self::switched_rows( $state, $running ) ) . Ui::close();
		}
		if ( $state && 'ready' !== $state['state'] ) {
			// The note says "put in", but no old state is there: it was undone and the request
			// ended before the note was corrected.
			$state['state'] = 'ready';
			update_option( Restore_Job::OPTION, $state, false );
		}
		$choices = Restore_Job::choices();
		$actions = '';

		if ( $running && $mine ) {
			$html    = '<p class="bck-progress" id="bck-job-progress">' . esc_html( (string) $job['text'] ) . '</p>'
				. '<span class="bck-sub">' . esc_html__( 'You can leave this page; the job goes on. Nothing is changed on the website.', 'bck-mcp' ) . '</span>';
			$actions = '<button type="button" class="button" id="bck-restore-cancel">' . esc_html__( 'Cancel', 'bck-mcp' ) . '</button>';
		} elseif ( $state ) {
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
		} else {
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
			$connected = Google::is_connected();
			$html     .= esc_html__( 'Nothing is prepared.', 'bck-mcp' )
				. '<span class="bck-sub">' . esc_html(
					$choices
						? __( 'Choose a backup and what to put back: everything, only the database or only the files.', 'bck-mcp' )
						: __( 'There is no complete backup yet.', 'bck-mcp' )
				) . '</span>';
			if ( $connected ) {
				// After the plugin was installed again, or on a fresh WordPress, the list is empty
				// although the backups are still in Google Drive.
				$html .= '<span class="bck-sub">' . esc_html__( 'A backup is missing from the list although it is in Google Drive, for example after the plugin was installed again? “Read backups from Google Drive” adds every complete backup of this site from there.', 'bck-mcp' ) . '</span>'
					. '<p class="bck-progress" id="bck-import-progress" hidden></p>';
			}
			$actions = ( $left ? '<button type="button" class="button bck-button-danger" id="bck-restore-discard">' . esc_html__( 'Discard', 'bck-mcp' ) . '</button>' : '' )
				. ( $connected ? '<button type="button" class="button" id="bck-drive-import"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( 'Read backups from Google Drive', 'bck-mcp' ) . '</button>' : '' )
				. '<button type="button" class="button button-primary" id="bck-restore-open"' . ( $choices && ! $running ? '' : ' disabled' ) . '>' . esc_html__( 'Prepare a backup', 'bck-mcp' ) . '</button>';
		}

		return $box
			. Ui::rows( Ui::row( __( 'Prepared backup', 'bck-mcp' ), $html, $actions ) )
			. Ui::close()
			. self::run_template( $choices );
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
		return Ui::row( __( 'Backup that is in', 'bck-mcp' ), $what )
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
	 * Form of the dialog "Prepare a backup": the backup, the scope and the key line.
	 *
	 * @param array $choices Backups that can be put back.
	 * @return string HTML.
	 */
	private static function run_template( $choices ) {
		if ( ! $choices ) {
			return '';
		}
		$h = '<template id="bck-restore-template"><p>' . esc_html__( 'The backup is fetched from Google Drive where it is no longer on the server, checked and unpacked next to the website. The website is not changed. bck-mcp needs the key line only to open the backups needed and does not store it. Next time you paste it again; it stays valid.', 'bck-mcp' ) . '</p>'
			. '<table class="bck-fields bck-dialog-fields"><tr><th><label for="bck-restore-id">' . esc_html__( 'Backup', 'bck-mcp' ) . '</label></th><td><select id="bck-restore-id" class="bck-dialog-select">';
		foreach ( $choices as $c ) {
			$h .= '<option value="' . esc_attr( $c['id'] ) . '">' . esc_html( self::backup_name( $c['id'] ) . ', ' . ( $c['local'] ? __( 'on the server', 'bck-mcp' ) : __( 'from Google Drive', 'bck-mcp' ) ) ) . '</option>';
		}
		$h .= '</select><span class="bck-hint">' . esc_html__( 'A daily backup is prepared together with its full backup.', 'bck-mcp' ) . '</span></td></tr>'
			. '<tr><th><label for="bck-restore-scope">' . esc_html__( 'Scope', 'bck-mcp' ) . '</label></th><td><select id="bck-restore-scope" class="bck-dialog-select">';
		foreach ( self::scopes() as $key => $label ) {
			$h .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		$h .= '</select><span class="bck-hint">' . esc_html__( 'This needs free space on the server and in the database, about as much as the website itself.', 'bck-mcp' ) . '</span></td></tr>'
			. '<tr><th><label for="bck-restore-line">' . esc_html__( 'Key line', 'bck-mcp' ) . '</label></th><td><input type="password" id="bck-restore-line" class="bck-dialog-input bck-mono" autocomplete="off" spellcheck="false" placeholder="bck_priv_…"></td></tr></table>'
			. '<div class="bck-dialog-error" id="bck-restore-error"></div></template>';
		return $h;
	}

	/**
	 * Section "What you need when the website fails": one row per thing, in the order in which
	 * they are needed.
	 *
	 * @return string HTML.
	 */
	private static function need_section() {
		$lang  = Admin_Rescue::lang();
		$other = 'de' === $lang ? 'en' : 'de';
		$i     = Admin_Rescue::info( '' );
		$key   = Keys::active();

		// 1. The Google account with the backups.
		$account = ( '' !== $i['email'] ? esc_html( $i['email'] ) : esc_html__( 'not connected', 'bck-mcp' ) )
			/* translators: %s: folder path in Google Drive, e.g. bck-mcp/example.com */
			. '<span class="bck-sub">' . sprintf( esc_html__( 'Folder %s in Google Drive', 'bck-mcp' ), '<code>bck-mcp/' . esc_html( $i['folder'] ) . '</code>' ) . '</span>';

		// 2. The key line.
		if ( '' !== $i['fp'] ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$line = sprintf( esc_html__( 'Key %s. Only the key line of this key opens the backups.', 'bck-mcp' ), '<strong>' . esc_html( $i['fp'] ) . '</strong>' );
			if ( '' !== $i['keeper'] ) {
				/* translators: %s: address of the hub */
				$sub = sprintf( __( 'The key line is kept by whoever runs the hub %s.', 'bck-mcp' ), $i['keeper'] );
			} elseif ( $key && $key['verified'] ) {
				/* translators: %s: date of the last check */
				$sub = sprintf( __( 'Last verified on %s.', 'bck-mcp' ), Ui::date( (int) $key['verified'] ) );
			} else {
				$sub = __( 'Not verified yet.', 'bck-mcp' );
			}
			$line  .= '<span class="bck-sub">' . esc_html( $sub ) . '</span>';
			$verify = '<button type="button" class="button" id="bck-key-verify">' . esc_html__( 'Verify key line', 'bck-mcp' ) . '</button>';
		} else {
			$line   = esc_html__( 'No key yet.', 'bck-mcp' );
			$verify = '<a class="button" href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-key-card' ) ) . '">' . esc_html__( 'Go to key', 'bck-mcp' ) . '</a>';
		}

		// 3. The rescue page.
		$page = esc_html__( 'Opens the backups on your own computer, without internet and without this website.', 'bck-mcp' )
			. '<span class="bck-sub">' . esc_html__( 'Save it now and keep it with the key line.', 'bck-mcp' ) . ' '
			. sprintf(
				/* translators: 1: file name of the rescue page, 2: link to the rescue page in the other language */
				esc_html__( '%1$s works on any computer with a current Chrome, Edge, Firefox or Safari. Other language: %2$s', 'bck-mcp' ),
				'<code>' . esc_html( Admin_Rescue::FILES[ $lang ] ) . '</code>',
				'<a href="' . esc_url( Admin_Rescue::page_url( $other ) ) . '">' . esc_html( Admin_Rescue::FILES[ $other ] ) . '</a>'
			) . '</span>';

		// The emergency sheet; on the hub one for every linked site as well.
		$sheet = esc_html__( 'Where these three things are, on one sheet to print.', 'bck-mcp' );
		if ( Hub::enabled() ) {
			$links = array();
			foreach ( Hub::ids() as $id ) {
				if ( Hub::SELF === $id ) {
					continue;
				}
				$s = Hub::site( $id );
				if ( $s ) {
					$links[] = '<a href="' . esc_url( Admin_Rescue::sheet_url( $id ) ) . '" target="_blank" rel="noopener">' . esc_html( Hub_Link::plain( (string) $s['home'] ) ) . '</a>';
				}
			}
			if ( $links ) {
				$sheet .= '<span class="bck-sub">' . esc_html__( 'Emergency sheet for each site:', 'bck-mcp' ) . ' ' . implode( ', ', $links ) . '</span>';
			}
		}

		$rows = Ui::row( __( '1. Google account', 'bck-mcp' ), $account )
			. Ui::row( __( '2. Key line', 'bck-mcp' ), $line, $verify )
			. Ui::row(
				__( '3. Rescue page', 'bck-mcp' ),
				$page,
				'<a class="button button-primary" href="' . esc_url( Admin_Rescue::page_url( $lang ) ) . '">' . esc_html__( 'Save rescue page', 'bck-mcp' ) . '</a>'
			)
			. Ui::row(
				__( 'Emergency sheet', 'bck-mcp' ),
				$sheet,
				'<a class="button" href="' . esc_url( Admin_Rescue::sheet_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Emergency sheet', 'bck-mcp' ) . '</a>'
			);
		return Ui::open( 'bck-rescue-card', __( 'What you need when the website fails', 'bck-mcp' ) )
			. Ui::lead( __( 'The rescue page gives you the files and the database of a backup on your own computer. It is for the day this website no longer runs at all. As long as it runs, you put a backup in further down.', 'bck-mcp' ) )
			. Ui::rows( $rows )
			. Ui::close();
	}

	/**
	 * Section "Check beforehand": open a backup as a test, and ask Google whether everything is
	 * still there. Each row says when it was last checked and what came out.
	 *
	 * @param array $local Backups on the server.
	 * @param array $job   Engine status.
	 * @return string HTML.
	 */
	private static function check_section( $local, $job ) {
		$running = 'running' === $job['status'];
		$other   = $running && isset( $job['type'] ) && 'restore' === $job['type']; // Shown in its own section.

		// Does a backup open with the key line?
		$vr   = get_option( Verify_Job::OPTION_RESULT );
		$done = is_array( $vr ) && ! empty( $vr['items'] );
		$good = true;
		if ( $done ) {
			$files = 0;
			foreach ( $vr['items'] as $it ) {
				$good   = $good && ! empty( $it['ok'] );
				$files += (int) $it['identical'];
			}
			if ( $good ) {
				/* translators: %s: short date of the check */
				$chip = Ui::chip( 'ok', sprintf( __( 'checked %s', 'bck-mcp' ), Ui::short_date( (int) $vr['time'] ) ) );
				/* translators: %s: number of files */
				$text = sprintf( _n( '%s file is identical with the original, byte for byte.', '%s files are identical with the original, byte for byte.', $files, 'bck-mcp' ), number_format_i18n( $files ) );
			} else {
				$chip = Ui::chip( 'bad', _x( 'Problem', 'status chip', 'bck-mcp' ) );
				$text = __( 'The last test found differences. The details are below.', 'bck-mcp' );
			}
		} else {
			$chip = Ui::chip( 'warn', __( 'never checked', 'bck-mcp' ) );
			$text = __( 'Opens a full backup and a daily backup with your key line, decrypts everything and compares every file byte for byte with the original. The line is not stored.', 'bck-mcp' );
		}
		$has_full = false;
		foreach ( $local as $b ) {
			$has_full = $has_full || ( $b['header'] && 'full' === $b['header']['kind'] );
		}
		$open = $chip . '<span class="bck-sub">' . esc_html( $text ) . '</span>';
		if ( ! $has_full ) {
			$open .= '<span class="bck-sub">' . esc_html__( 'The test needs a full backup on the server.', 'bck-mcp' ) . '</span>';
		}
		if ( $done ) {
			$open .= '<details class="bck-more"' . ( $good ? '' : ' open' ) . '><summary>' . esc_html_x( 'Details', 'test result', 'bck-mcp' ) . '</summary><div class="bck-result">' . Admin_Backup::verify_html() . '</div></details>';
		}
		$open_button = '<button type="button" class="button" id="bck-verify-open"' . ( $has_full && ! $running ? '' : ' disabled' ) . '>' . esc_html__( 'Open a backup as a test', 'bck-mcp' ) . '</button>';

		// Is everything still in Google Drive?
		$connected = Google::is_connected();
		$chk       = Upload_Job::last_check();
		if ( ! $connected ) {
			$drive = Ui::chip( 'bad', __( 'not connected', 'bck-mcp' ) ) . '<span class="bck-sub">' . esc_html__( 'Backups are only on the server', 'bck-mcp' ) . '</span>';
		} elseif ( $chk && ! empty( $chk['checked'] ) ) {
			$n   = (int) $chk['checked'];
			$bad = (int) $chk['problem_count'];
			if ( $bad ) {
				$chip = Ui::chip( 'bad', _x( 'Problem', 'status chip', 'bck-mcp' ) );
				/* translators: 1: number of backups with a problem, 2: number of checked backups, 3: date and time of the check */
				$text = sprintf( _n( '%1$s of %2$s backup has a problem, checked on %3$s. The page Backups shows which one.', '%1$s of %2$s backups have a problem, checked on %3$s. The page Backups shows which ones.', $n, 'bck-mcp' ), number_format_i18n( $bad ), number_format_i18n( $n ), Ui::date_time( (int) $chk['time'] ) );
			} else {
				/* translators: %s: short date of the check */
				$chip = Ui::chip( 'ok', sprintf( __( 'checked %s', 'bck-mcp' ), Ui::short_date( (int) $chk['time'] ) ) );
				/* translators: %s: number of backups */
				$text = sprintf( _n( '%s backup of the last 14 days is complete and unchanged.', 'All %s backups of the last 14 days are complete and unchanged.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			}
			$drive = $chip . '<span class="bck-sub">' . esc_html( $text ) . '</span>';
		} else {
			$drive = esc_html__( 'Every backup is checked when it is uploaded. This check asks Google again whether every file of the last 14 days is still there, with the same size and checksum.', 'bck-mcp' );
		}
		$drive_button = '<button type="button" class="button" id="bck-drive-check"' . ( $connected ? '' : ' disabled' ) . '>' . esc_html__( 'Check backups in Google Drive', 'bck-mcp' ) . '</button>';

		$rows = Ui::row( __( 'Can a backup be opened?', 'bck-mcp' ), $open, $open_button )
			. Ui::row( __( 'Is everything in Google Drive?', 'bck-mcp' ), $drive, $drive_button );
		return Ui::open( 'bck-restore-checks', __( 'Check beforehand', 'bck-mcp' ) )
			. ( $other ? '' : '<p class="bck-progress" id="bck-job-progress"' . ( $running ? '' : ' hidden' ) . '>' . esc_html( $running ? (string) $job['text'] : '' ) . '</p>' )
			. Ui::rows( $rows )
			. Ui::close();
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		$job   = Engine::status();
		$local = array();
		try {
			$local = Backup_Job::local();
		} catch ( \Throwable $e ) {
			$local = array();
		}
		echo '<div class="wrap bck-wrap">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo Ui::title( __( 'Restore', 'bck-mcp' ), __( 'If this website stops working, you get its data back with three things: the Google account with the backups, the key line and the rescue page. Have them ready now, while everything works.', 'bck-mcp' ) );
		echo Admin::notices();
		echo self::need_section();
		echo self::check_section( $local, $job );
		echo Admin_Backup::verify_template( $local );
		echo self::run_section( $job );
		// phpcs:enable
		echo '</div>';
	}
}

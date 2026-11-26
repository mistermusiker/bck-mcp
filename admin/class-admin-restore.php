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
			. Ui::lead( __( 'The rescue page gives you the files and the database of a backup. Putting them back into a running website is still done by hand.', 'bck-mcp' ) )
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
			$drive = Ui::chip( 'bad', __( 'not connected', 'bck-mcp' ) ) . '<span class="bck-sub">' . esc_html__( 'Backups stay on the server', 'bck-mcp' ) . '</span>';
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
			. '<p class="bck-progress" id="bck-job-progress"' . ( $running ? '' : ' hidden' ) . '>' . esc_html( $running ? (string) $job['text'] : '' ) . '</p>'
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
		// phpcs:enable
		echo '</div>';
	}
}

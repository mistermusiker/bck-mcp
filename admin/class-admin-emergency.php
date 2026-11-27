<?php
/**
 * Page "Emergency": what is needed when this website fails completely, and whether it is at
 * hand. On top one sentence about the state; below it the three things (Google account, key
 * line, rescue page) with the emergency sheet, the two checks of the backups, and the two ways
 * to the data: the page Restore while the website still runs, the rescue page when it does not.
 *
 * Until 0.9.10 the three things and the checks stood on top of the page Restore.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page Emergency.
 */
class Admin_Emergency {

	const SLUG         = 'bck-mcp-emergency';
	const OPTION_SAVED = 'bck_mcp_rescue_saved'; // When the rescue page was last saved: time, version, lang.

	/**
	 * Note that the rescue page was saved (called when it is sent to the browser).
	 *
	 * @param string $lang Language of the saved page.
	 */
	public static function note_saved( $lang ) {
		update_option(
			self::OPTION_SAVED,
			array(
				'time'    => time(),
				'version' => VERSION,
				'lang'    => (string) $lang,
			),
			false
		);
	}

	/**
	 * State of everything the page shows, gathered once.
	 *
	 * @param array $local Backups on the server.
	 * @param array $job   Engine status.
	 * @return array
	 */
	private static function facts( $local, $job ) {
		$key      = Keys::active();
		$saved    = get_option( self::OPTION_SAVED );
		$vr       = get_option( Verify_Job::OPTION_RESULT );
		$done     = is_array( $vr ) && ! empty( $vr['items'] );
		$good     = true;
		$files    = 0;
		$has_full = false;
		if ( $done ) {
			foreach ( $vr['items'] as $it ) {
				$good   = $good && ! empty( $it['ok'] );
				$files += (int) $it['identical'];
			}
		}
		foreach ( $local as $b ) {
			$has_full = $has_full || ( $b['header'] && 'full' === $b['header']['kind'] );
		}
		$chk = Upload_Job::last_check();
		return array(
			'info'      => Admin_Rescue::info( '' ),
			'connected' => Google::is_connected(),
			'key'       => $key,
			'saved'     => is_array( $saved ) && ! empty( $saved['time'] ) ? (int) $saved['time'] : 0,
			'verify'    => $done ? $vr : null,
			'good'      => $good,
			'files'     => $files,
			'has_full'  => $has_full,
			'check'     => $chk && ! empty( $chk['checked'] ) ? $chk : null,
			'running'   => 'running' === $job['status'],
		);
	}

	/**
	 * The sentence on top: is everything at hand, and if not, what is missing.
	 *
	 * @param array $f Facts.
	 * @return string HTML.
	 */
	private static function summary_html( $f ) {
		$i      = $f['info'];
		$bad    = array();
		$open   = array();
		$ready  = array();
		$checks = 0; // Open things that are a check.
		$button = '';

		if ( $f['connected'] ) {
			$ready[] = __( 'Google account', 'bck-mcp' );
		} else {
			$bad[] = __( 'Google Drive is not connected. Backups are only on this server. If the server fails, they are gone with it.', 'bck-mcp' );
		}
		if ( '' === $i['fp'] ) {
			$bad[] = __( 'There is no key yet. Without it no backup runs.', 'bck-mcp' );
		} elseif ( '' !== $i['keeper'] || ( $f['key'] && $f['key']['verified'] ) ) {
			$ready[] = __( 'Key line', 'bck-mcp' );
		} else {
			$open[] = __( 'Not verified yet: your key line.', 'bck-mcp' );
			++$checks;
			$button = '<button type="button" class="button button-primary" data-press="bck-key-verify">' . esc_html__( 'Verify key line', 'bck-mcp' ) . '</button>';
		}
		if ( $f['saved'] ) {
			$ready[] = __( 'Rescue page', 'bck-mcp' );
		} else {
			$open[] = __( 'Save the rescue page with the button below.', 'bck-mcp' );
			if ( '' === $button ) {
				$button = '<a class="button button-primary" data-reload="1" href="' . esc_url( Admin_Rescue::page_url() ) . '">' . esc_html__( 'Save rescue page', 'bck-mcp' ) . '</a>';
			}
		}
		if ( $f['verify'] && ! $f['good'] ) {
			$bad[] = __( 'The last test of opening a backup found differences.', 'bck-mcp' );
		} elseif ( ! $f['verify'] ) {
			$open[] = '' !== $i['keeper']
				? __( 'Never checked: whether a backup opens with the key line of the hub.', 'bck-mcp' )
				: __( 'Never checked: whether a backup opens with your key line.', 'bck-mcp' );
			++$checks;
			if ( '' === $button && $f['has_full'] && ! $f['running'] ) {
				$button = '<button type="button" class="button button-primary" data-press="bck-verify-open">' . esc_html__( 'Open a backup as a test', 'bck-mcp' ) . '</button>';
			}
		}
		if ( $f['connected'] && $f['check'] && (int) $f['check']['problem_count'] ) {
			$n = (int) $f['check']['problem_count'];
			/* translators: %s: number of backups */
			$bad[] = sprintf( _n( '%s backup in Google Drive has a problem. The page Backups shows which one.', '%s backups in Google Drive have a problem. The page Backups shows which ones.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
		}

		$text = array_merge( $bad, $open );
		if ( $bad ) {
			$level  = 'bad';
			$title  = __( 'Something important is missing for an emergency.', 'bck-mcp' );
			$button = '';
		} elseif ( $open ) {
			$level = 'warn';
			$n     = count( $open );
			if ( $checks === $n ) {
				/* translators: %s: number of checks */
				$title = sprintf( _n( '%s check is still missing for an emergency.', '%s checks are still missing for an emergency.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			} else {
				/* translators: %s: number of open things */
				$title = sprintf( _n( '%s thing is still open for an emergency.', '%s things are still open for an emergency.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			}
		} else {
			$level = 'ok';
			$title = __( 'Everything is ready for an emergency.', 'bck-mcp' );
		}
		if ( $ready && ( $bad || $open ) ) {
			/* translators: %s: list of things, e.g. Google account, key line and rescue page */
			$text[] = sprintf( _n( '%s is ready.', '%s are ready.', count( $ready ), 'bck-mcp' ), wp_sprintf( '%l', $ready ) );
		} elseif ( $ready ) {
			$text[] = __( 'Google account, key line and rescue page are at hand, and a backup opened as a test.', 'bck-mcp' );
		}
		return '<div class="bck-state-box"><div class="bck-hub-summary bck-hub-summary--' . $level . '" role="status">'
			. '<span class="bck-hub-summary-icon" aria-hidden="true">' . Admin_Hub::SYMBOLS[ $level ] . '</span>'
			. '<div class="bck-hub-summary-body"><p class="bck-hub-summary-title">' . esc_html( $title ) . '</p>'
			. '<p class="bck-hub-summary-text">' . esc_html( implode( ' ', $text ) ) . '</p></div>'
			. $button . '</div></div>';
	}

	/**
	 * Section "These three things you need": Google account, key line, rescue page, each with
	 * its state; the emergency sheet in the header.
	 *
	 * @param array $f Facts.
	 * @return string HTML.
	 */
	private static function things_section( $f ) {
		$i     = $f['info'];
		$lang  = Admin_Rescue::lang();
		$other = 'de' === $lang ? 'en' : 'de';
		$g     = Google::settings();

		// 1. The Google account with the backups.
		if ( $f['connected'] ) {
			$account = Ui::chip( 'ok', __( 'connected', 'bck-mcp' ) ) . ' ' . esc_html( $i['email'] )
				/* translators: %s: folder path in Google Drive, e.g. bck-mcp/example.com */
				. '<span class="bck-sub">' . sprintf( esc_html__( 'Folder %s in Google Drive', 'bck-mcp' ), '<code>bck-mcp/' . esc_html( $i['folder'] ) . '</code>' ) . '</span>';
			$folder  = '' !== (string) $g['folder_id']
				? '<a class="button" href="' . esc_url( Google::folder_url( (string) $g['folder_id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open folder', 'bck-mcp' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'bck-mcp' ) . '</span></a>'
				: '';
		} else {
			$account = Ui::chip( 'bad', __( 'not connected', 'bck-mcp' ) )
				. '<span class="bck-sub">' . esc_html__( 'Backups are only on this server. If the server fails, they are gone with it.', 'bck-mcp' ) . '</span>';
			$folder  = '<a class="button" href="' . esc_url( Admin::url( Admin_Settings::SLUG ) ) . '">' . esc_html__( 'Go to settings', 'bck-mcp' ) . '</a>';
		}

		// 2. The key line.
		if ( '' !== $i['fp'] ) {
			if ( '' !== $i['keeper'] ) {
				$chip = Ui::chip( 'info', __( 'key of the hub', 'bck-mcp' ) );
				/* translators: %s: address of the hub */
				$sub = sprintf( __( 'Only the key line of this key opens the backups. It is kept by whoever runs the hub %s.', 'bck-mcp' ), $i['keeper'] );
			} else {
				$chip = $f['key'] && $f['key']['verified']
					/* translators: %s: short date of the check */
					? Ui::chip( 'ok', sprintf( __( 'checked %s', 'bck-mcp' ), Ui::short_date( (int) $f['key']['verified'] ) ) )
					: Ui::chip( 'warn', __( 'not verified yet', 'bck-mcp' ) );
				$sub  = __( 'Only the key line of this key opens the backups. Keep it in two safe places, never in the same Google Drive as the backups.', 'bck-mcp' );
			}
			/* translators: %s: name of the key, e.g. UBCK-WMHD */
			$line   = $chip . ' ' . sprintf( esc_html__( 'Key %s', 'bck-mcp' ), '<strong>' . esc_html( $i['fp'] ) . '</strong>' ) . '<span class="bck-sub">' . esc_html( $sub ) . '</span>';
			$verify = '<button type="button" class="button" id="bck-key-verify">' . esc_html__( 'Verify key line', 'bck-mcp' ) . '</button>';
		} else {
			$line   = Ui::chip( 'bad', __( 'no key', 'bck-mcp' ) ) . '<span class="bck-sub">' . esc_html__( 'There is no key yet. Without it no backup runs.', 'bck-mcp' ) . '</span>';
			$verify = '<a class="button" href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-key-card' ) ) . '">' . esc_html__( 'Go to key', 'bck-mcp' ) . '</a>';
		}

		// 3. The rescue page.
		$chip = $f['saved']
			/* translators: %s: short date, e.g. 11/20 */
			? Ui::chip( 'ok', sprintf( __( 'saved %s', 'bck-mcp' ), Ui::short_date( $f['saved'] ) ) )
			: Ui::chip( 'warn', __( 'please save', 'bck-mcp' ) );
		$page = $chip . ' <code>' . esc_html( Admin_Rescue::FILES[ $lang ] ) . '</code><span class="bck-sub">'
			. sprintf(
				/* translators: %s: link to the rescue page in the other language */
				esc_html__( 'Opens the backups on your own computer, without internet and without this website. Save it where your key line is, too. Other language: %s', 'bck-mcp' ),
				'<a data-reload="1" href="' . esc_url( Admin_Rescue::page_url( $other ) ) . '">' . esc_html( Admin_Rescue::FILES[ $other ] ) . '</a>'
			) . '</span>';

		$rows = Ui::row( __( '1. Google account', 'bck-mcp' ), $account, $folder )
			. Ui::row( __( '2. Key line', 'bck-mcp' ), $line, $verify )
			. Ui::row(
				__( '3. Rescue page', 'bck-mcp' ),
				$page,
				'<a class="button" data-reload="1" href="' . esc_url( Admin_Rescue::page_url( $lang ) ) . '">' . esc_html__( 'Save rescue page', 'bck-mcp' ) . '</a>'
			);

		// On the hub: the emergency sheet of every linked site as well.
		$more = '';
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
				$more = '<p class="bck-next-page">' . esc_html__( 'Emergency sheet for each site:', 'bck-mcp' ) . ' ' . implode( ', ', $links ) . '</p>';
			}
		}
		$sheet = '<a class="button" href="' . esc_url( Admin_Rescue::sheet_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Print emergency sheet', 'bck-mcp' ) . '</a>';
		return Ui::open( 'bck-rescue-card', __( 'These three things you need', 'bck-mcp' ), $sheet )
			. Ui::lead( __( 'With them you get to your data, even if this website and its server are gone. The emergency sheet sums up for printing where the three things are.', 'bck-mcp' ) )
			. Ui::rows( $rows )
			. $more
			. Ui::close();
	}

	/**
	 * Section "Check the backups": open a backup as a test, and ask Google whether everything is
	 * still there.
	 *
	 * @param array $f   Facts.
	 * @param array $job Engine status.
	 * @return string HTML.
	 */
	private static function checks_section( $f, $job ) {
		$running = $f['running'];

		// Does a backup open with the key line?
		if ( $f['verify'] && $f['good'] ) {
			/* translators: %s: short date of the check */
			$chip = Ui::chip( 'ok', sprintf( __( 'checked %s', 'bck-mcp' ), Ui::short_date( (int) $f['verify']['time'] ) ) );
			/* translators: %s: number of files */
			$text = sprintf( _n( '%s file is identical with the original, byte for byte.', '%s files are identical with the original, byte for byte.', $f['files'], 'bck-mcp' ), number_format_i18n( $f['files'] ) );
		} elseif ( $f['verify'] ) {
			$chip = Ui::chip( 'bad', _x( 'Problem', 'status chip', 'bck-mcp' ) );
			$text = __( 'The last test found differences. The details are below.', 'bck-mcp' );
		} else {
			$chip = Ui::chip( 'warn', __( 'never checked', 'bck-mcp' ) );
			$text = __( 'Opens a full backup and a daily backup with your key line, decrypts everything and compares every file byte for byte with the original. The line is not stored.', 'bck-mcp' );
		}
		$open = $chip . '<span class="bck-sub">' . esc_html( $text ) . '</span>';
		if ( ! $f['has_full'] ) {
			$open .= '<span class="bck-sub">' . esc_html__( 'The test needs a full backup on the server.', 'bck-mcp' ) . '</span>';
		}
		if ( $f['verify'] ) {
			$open .= '<details class="bck-more"' . ( $f['good'] ? '' : ' open' ) . '><summary>' . esc_html_x( 'Details', 'test result', 'bck-mcp' ) . '</summary><div class="bck-result">' . Admin_Backup::verify_html() . '</div></details>';
		}
		$open_button = '<button type="button" class="button" id="bck-verify-open"' . ( $f['has_full'] && ! $running ? '' : ' disabled' ) . '>' . esc_html__( 'Open a backup as a test', 'bck-mcp' ) . '</button>';

		// Is everything still in Google Drive?
		$chk = $f['check'];
		if ( ! $f['connected'] ) {
			$drive = Ui::chip( 'bad', __( 'not connected', 'bck-mcp' ) ) . '<span class="bck-sub">' . esc_html__( 'Backups are only on the server', 'bck-mcp' ) . '</span>';
		} elseif ( $chk ) {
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
			$drive = esc_html__( 'Every backup is checked when it is uploaded. This check first adds every backup of this site that is in Google Drive but missing from the list, then asks Google again whether every file of the last 14 days is still there, with the same size and checksum.', 'bck-mcp' );
		}
		$drive       .= '<p class="bck-progress" id="bck-import-progress" hidden></p>';
		$drive_button = '<button type="button" class="button" id="bck-drive-check"' . ( $f['connected'] && ! $running ? '' : ' disabled' ) . '>' . esc_html__( 'Check backups in Google Drive', 'bck-mcp' ) . '</button>';

		$rows = Ui::row( __( 'Can a backup be opened?', 'bck-mcp' ), $open, $open_button )
			. Ui::row( __( 'Is everything in Google Drive?', 'bck-mcp' ), $drive, $drive_button );
		return Ui::open( 'bck-restore-checks', __( 'Check the backups', 'bck-mcp' ) )
			. Ui::lead( __( 'A backup only helps if it can be opened and is complete in Google Drive.', 'bck-mcp' ) )
			. '<p class="bck-progress" id="bck-job-progress"' . ( $running ? '' : ' hidden' ) . '>' . esc_html( $running ? (string) $job['text'] : '' ) . '</p>'
			. Ui::rows( $rows )
			. Ui::close();
	}

	/**
	 * Section "How you get to your data": the page Restore while the website still runs, the
	 * rescue page when it does not.
	 *
	 * @return string HTML.
	 */
	private static function ways_section() {
		$runs = esc_html__( 'Content is missing or something is broken, but you still get into the WordPress admin.', 'bck-mcp' )
			. '<span class="bck-sub">' . esc_html__( 'Put a backup in on the page Restore. The state from before stays until you delete it.', 'bck-mcp' ) . '</span>';
		$down = esc_html__( 'With the three things you get the data onto your own computer.', 'bck-mcp' )
			. '<ol class="bck-way-steps"><li>'
			/* translators: %s: name of the folder, bck-mcp */
			. sprintf( esc_html__( 'In Google Drive, download the week folder with the day you want. It is in the folder %s, there in the folder of the website.', 'bck-mcp' ), '<code class="bck-nobreak">' . esc_html( Google::ROOT_NAME ) . '</code>' )
			. '</li><li>' . esc_html__( 'Open the rescue page on your computer and drag the downloaded files into it.', 'bck-mcp' )
			. '</li><li>' . esc_html__( 'Paste the key line and save the day you chose. You get an archive file with the database and all files of the website.', 'bck-mcp' )
			. '</li><li>' . esc_html__( 'Someone with access to the hosting puts the files and the database on a server again.', 'bck-mcp' )
			. '</li></ol>';
		$rows = Ui::row(
			__( 'The website still runs', 'bck-mcp' ),
			$runs,
			'<a class="button" href="' . esc_url( Admin::url( Admin_Restore::SLUG ) ) . '">' . esc_html_x( 'Go to the page Restore', 'button', 'bck-mcp' ) . '</a>'
		) . Ui::row( __( 'The website no longer runs', 'bck-mcp' ), $down );
		return Ui::open( 'bck-emergency-ways', __( 'How you get to your data', 'bck-mcp' ) ) . Ui::rows( $rows ) . Ui::close();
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
		$f = self::facts( $local, $job );
		echo '<div class="wrap bck-wrap">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo Ui::title( __( 'Emergency', 'bck-mcp' ), __( 'If this website fails completely, you get its data back with three things: the Google account with the backups, the key line and the rescue page. Here you see whether everything is at hand.', 'bck-mcp' ) );
		echo Admin::notices();
		echo self::summary_html( $f );
		echo self::things_section( $f );
		echo self::checks_section( $f, $job );
		echo Admin_Backup::verify_template( $local );
		echo self::ways_section();
		// phpcs:enable
		echo '</div>';
	}
}

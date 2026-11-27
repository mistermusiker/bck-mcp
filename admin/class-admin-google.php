<?php
/**
 * Google Drive: the connection (shown on the Settings page), the test uploads (shown on the
 * Diagnostics page) and their form and AJAX handlers. Connecting takes one click with the shared
 * Google app; the plugin may only touch files it created itself.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Drive parts of the admin pages.
 */
class Admin_Google {

	const NONCE = 'bck_mcp_google';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_bck_mcp_google_connect', array( __CLASS__, 'post_connect' ) );
		add_action( 'admin_post_bck_mcp_google_disconnect', array( __CLASS__, 'post_disconnect' ) );
		foreach ( array( 'google_check', 'probe_start', 'probe_step', 'big_start', 'big_step' ) as $a ) {
			add_action( 'wp_ajax_bck_mcp_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Status chip.
	 *
	 * @param string $status ok | warn | bad | info.
	 * @param string $label  Text.
	 * @return string HTML.
	 */
	private static function chip( $status, $label ) {
		return Ui::chip( $status, $label );
	}

	/**
	 * Date in the format of the site language, e.g. 2026-11-22.
	 *
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function day( $t ) {
		return wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $t );
	}

	/**
	 * Status card of the test upload or the large upload test.
	 *
	 * @param string $which probe | big.
	 * @param array  $s     Settings.
	 * @return string HTML.
	 */
	public static function probe_stat( $which, $s ) {
		$big = 'big' === $which;
		$p   = $big ? $s['big_probe'] : $s['probe'];
		$p   = is_array( $p ) ? $p : array();
		$c   = array(
			'id'    => 'bck-stat-' . $which,
			'icon'  => $big ? 'media-archive' : 'upload',
			'label' => $big ? __( 'Large upload test', 'bck-mcp' ) : __( 'Test upload', 'bck-mcp' ),
			'value' => _x( 'None yet', 'upload test result', 'bck-mcp' ),
			'text'  => $big ? __( 'about 1.5 GB', 'bck-mcp' ) : '32 MB',
		);
		if ( $p ) {
			$bytes      = (int) ( $big ? $p['bytes'] : $p['size'] );
			$day        = wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), (int) $p['time'] );
			$time       = wp_date( 'H:i', (int) $p['time'] );
			$c['state'] = $p['ok'] ? 'ok' : 'bad';
			$c['value'] = Selftest::rate( $bytes, max( 0.1, (float) $p['seconds'] ) );
			if ( $p['ok'] ) {
				/* translators: 1: short date, e.g. 11/22, 2: time, e.g. 01:30 */
				$c['text'] = sprintf( __( '%1$s %2$s, checksums match', 'bck-mcp' ), $day, $time );
			} else {
				/* translators: 1: short date, e.g. 11/22, 2: time, e.g. 01:30 */
				$c['text'] = sprintf( __( '%1$s %2$s, checksum differs', 'bck-mcp' ), $day, $time );
			}
		}
		return Ui::stat( $c );
	}

	/**
	 * Chip of a test upload in the test list.
	 *
	 * @param array $p Stored result of the test.
	 * @return string HTML.
	 */
	public static function probe_chip( $p ) {
		if ( ! $p ) {
			return self::chip( 'info', __( 'not checked', 'bck-mcp' ) );
		}
		return ! empty( $p['ok'] ) ? self::chip( 'ok', _x( 'OK', 'status chip', 'bck-mcp' ) ) : self::chip( 'bad', _x( 'Problem', 'status chip', 'bck-mcp' ) );
	}

	/**
	 * Result of the test upload.
	 *
	 * @param array $s Settings.
	 * @return string HTML.
	 */
	public static function probe_html( $s ) {
		$p = is_array( $s['probe'] ) ? $s['probe'] : array();
		if ( ! $p ) {
			return '<p class="bck-empty">' . esc_html__( 'No test upload yet.', 'bck-mcp' ) . '</p>';
		}
		$secs   = max( 0.1, (float) $p['seconds'] );
		$chunks = (int) $p['chunks'];
		/* translators: 1: size, e.g. 32.0 MB, 2: seconds, e.g. 4.2 s, 3: speed, e.g. 7.6 MB/s, 4: number of chunks */
		$text  = sprintf( _n( '%1$s uploaded in %2$s (%3$s), %4$s chunk.', '%1$s uploaded in %2$s (%3$s), %4$s chunks.', $chunks, 'bck-mcp' ), Selftest::size( (int) $p['size'] ), Selftest::secs( $secs ), Selftest::rate( (int) $p['size'], $secs ), number_format_i18n( $chunks ) );
		$text .= ' ' . ( $p['ok'] ? __( 'The checksum at Google matches the original.', 'bck-mcp' ) : __( 'The checksum at Google differs!', 'bck-mcp' ) );
		$h     = '<ul class="bck-status">' . Ui::status_item( self::chip( $p['ok'] ? 'ok' : 'bad', $p['ok'] ? _x( 'OK', 'status chip', 'bck-mcp' ) : _x( 'Problem', 'status chip', 'bck-mcp' ) ), esc_html( $text ) ) . '</ul>';
		/* translators: 1: date, e.g. 2026-11-22, 2: time, e.g. 01:30, 3: file name in Google Drive */
		$h .= '<p class="bck-time">' . esc_html( sprintf( __( 'Test upload on %1$s at %2$s, file "%3$s". The test file is no longer needed. You can delete it in Google Drive.', 'bck-mcp' ), self::day( $p['time'] ), wp_date( 'H:i', (int) $p['time'] ), $p['name'] ) ) . '</p>';
		if ( '' !== $s['folder_id'] ) {
			$h .= '<p><a class="button" href="' . esc_url( Google::folder_url( $s['folder_id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open folder in Google Drive', 'bck-mcp' ) . ' ↗</a></p>';
		}
		return $h;
	}

	/**
	 * Result of the large upload test.
	 *
	 * @param array $s Settings.
	 * @return string HTML.
	 */
	public static function big_html( $s ) {
		$p = is_array( $s['big_probe'] ) ? $s['big_probe'] : array();
		if ( ! $p ) {
			return '<p class="bck-empty">' . esc_html__( 'No large upload test yet.', 'bck-mcp' ) . '</p>';
		}
		$secs  = max( 0.1, (float) $p['seconds'] );
		$parts = (int) $p['parts'];
		/* translators: 1: parts with a matching checksum, 2: number of parts, 3: total size, e.g. 1.5 GB */
		$text = sprintf( _n( '%1$s of %2$s part with a matching checksum, %3$s in total.', '%1$s of %2$s parts with a matching checksum, %3$s in total.', $parts, 'bck-mcp' ), number_format_i18n( (int) $p['ok_parts'] ), number_format_i18n( $parts ), Selftest::size( (int) $p['bytes'] ) );
		/* translators: 1: upload time, e.g. 200.5 s, 2: speed, e.g. 7.6 MB/s, 3: total time, e.g. 260.1 s */
		$text .= ' ' . sprintf( __( 'Net upload time %1$s (%2$s), %3$s in total.', 'bck-mcp' ), Selftest::secs( $secs ), Selftest::rate( (int) $p['bytes'], $secs ), Selftest::secs( (float) $p['total'] ) );
		$text .= ' ' . ( $p['list_ok'] ? __( 'The checksum list is included.', 'bck-mcp' ) : __( 'The checksum list is missing!', 'bck-mcp' ) );
		$h     = '<ul class="bck-status">' . Ui::status_item( self::chip( $p['ok'] ? 'ok' : 'bad', $p['ok'] ? _x( 'OK', 'status chip', 'bck-mcp' ) : _x( 'Problem', 'status chip', 'bck-mcp' ) ), esc_html( $text ) ) . '</ul>';
		/* translators: 1: date, e.g. 2026-11-22, 2: time, e.g. 01:30, 3: folder name in Google Drive */
		$h .= '<p class="bck-time">' . esc_html( sprintf( __( 'Large upload test on %1$s at %2$s, folder "%3$s". You may delete it in Google Drive.', 'bck-mcp' ), self::day( $p['time'] ), wp_date( 'H:i', (int) $p['time'] ), $p['folder_name'] ) ) . '</p>';
		$h .= '<p><a class="button" href="' . esc_url( Google::folder_url( $p['folder_id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open large upload test in Google Drive', 'bck-mcp' ) . ' ↗</a></p>';
		return $h;
	}

	/**
	 * Notice after the return from Google or after disconnecting.
	 *
	 * @param array $s Settings.
	 * @return string HTML.
	 */
	public static function notice( $s ) {
		$result = isset( $_GET['bck_mcp_google'] ) ? sanitize_key( wp_unslash( $_GET['bck_mcp_google'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $result ) {
			return '';
		}
		$texts = array(
			/* translators: %s: e-mail address of the Google account, or "Google" */
			'connected'       => array( 'success', sprintf( __( 'Connected to %s.', 'bck-mcp' ), '' !== $s['email'] ? $s['email'] : 'Google' ) ),
			/* translators: %s: error message */
			'connected_error' => array( 'warning', sprintf( __( 'Connected, but: %s', 'bck-mcp' ), $s['last_error'] ) ),
			/* translators: %s: error message */
			'exchange'        => array( 'error', sprintf( __( 'The connection was not made: %s', 'bck-mcp' ), $s['last_error'] ) ),
			'denied'          => array( 'warning', __( 'You declined the access at Google. Nothing was connected.', 'bck-mcp' ) ),
			'google'          => array( 'error', __( 'Google cancelled the sign-in. Please connect again.', 'bck-mcp' ) ),
			'state'           => array( 'error', __( 'The sign-in has expired or did not start on this page. Please click "Connect to Google" again.', 'bck-mcp' ) ),
			'disconnected'    => array( 'info', __( 'The connection to Google is closed. The backups in Google Drive are kept.', 'bck-mcp' ) ),
			'missing'         => array( 'error', __( 'The details of the Google app are missing in the plugin (includes/google-app.php).', 'bck-mcp' ) ),
		);
		if ( ! isset( $texts[ $result ] ) ) {
			return '';
		}
		return '<div class="notice notice-' . esc_attr( $texts[ $result ][0] ) . '"><p>' . esc_html( $texts[ $result ][1] ) . '</p></div>';
	}

	/**
	 * Row "Google Drive" of the page Settings: which account the backups go to and into which
	 * folder, with the buttons to test and to close the connection, or the button that connects.
	 *
	 * @return string HTML.
	 */
	public static function settings_row() {
		$s       = Google::settings();
		$actions = '';
		if ( ! Google::has_credentials() ) {
			$html = self::chip( 'bad', __( 'not possible', 'bck-mcp' ) )
				. '<span class="bck-sub">' . esc_html__( 'The details of the Google app are missing in the plugin (includes/google-app.php). Without them no connection is possible.', 'bck-mcp' ) . '</span>';
		} elseif ( ! Google::is_connected() ) {
			$html = self::chip( 'bad', __( 'not connected', 'bck-mcp' ) )
				. '<span class="bck-sub">' . esc_html__( 'Backups are only on this server. If the server fails, they are gone with it. One click connects: Google asks for your account and shows that bck-mcp may only access files it creates itself. The account you sign in with decides which Drive the backups go to.', 'bck-mcp' ) . '</span>';
			$actions = '<a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bck_mcp_google_connect' ), 'bck_mcp_google_connect' ) ) . '">' . esc_html__( 'Connect to Google', 'bck-mcp' ) . '</a>';
		} else {
			$since = esc_html( self::day( $s['connected'] ) );
			if ( '' !== $s['email'] ) {
				/* translators: 1: e-mail address of the Google account, 2: date, e.g. 2026-11-22 */
				$html = sprintf( esc_html__( 'Connected to %1$s since %2$s.', 'bck-mcp' ), '<strong>' . esc_html( $s['email'] ) . '</strong>', $since );
			} else {
				/* translators: %s: date, e.g. 2026-11-22 */
				$html = sprintf( esc_html__( 'Connected since %s.', 'bck-mcp' ), $since );
			}
			if ( '' !== $s['folder_id'] ) {
				$link = '<a href="' . esc_url( Google::folder_url( $s['folder_id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( Google::ROOT_NAME . '/' . $s['folder_name'] ) . '</a>';
				/* translators: %s: folder path in Google Drive, e.g. bck-mcp/example.com */
				$html .= '<span class="bck-sub">' . sprintf( esc_html__( 'Folder %s in Google Drive', 'bck-mcp' ), $link ) . '</span>';
			} else {
				/* translators: %s: folder path in Google Drive, e.g. bck-mcp/example.com */
				$html .= '<span class="bck-sub">' . esc_html( sprintf( __( 'Created on the first upload: %s.', 'bck-mcp' ), Google::ROOT_NAME . '/' . Google::default_folder_name() ) ) . '</span>';
			}
			if ( '' !== $s['last_error'] ) {
				$html .= '<p class="bck-alert">' . esc_html( $s['last_error'] ) . '</p>';
			}
			$actions = '<button type="button" class="button" id="bck-google-check">' . esc_html__( 'Test connection', 'bck-mcp' ) . '</button>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="bck-disconnect">'
				. '<input type="hidden" name="action" value="bck_mcp_google_disconnect">' . wp_nonce_field( 'bck_mcp_google_disconnect', '_wpnonce', true, false )
				. '<button type="submit" class="button">' . esc_html__( 'Disconnect', 'bck-mcp' ) . '</button></form>';
		}
		return Ui::row( 'Google Drive', $html, $actions, 'bck-google' );
	}

	/**
	 * Section "Technical details" of the page Diagnostics: the Google app, its access, the
	 * sign-in service, the return address of this site and the ID of the folder.
	 *
	 * @return string HTML.
	 */
	public static function tech_section() {
		$s   = Google::settings();
		$app = Google::app();
		if ( '' !== $app['project'] ) {
			/* translators: %s: id of the Google Cloud project, e.g. bck-mcp */
			$app_text = sprintf( __( 'Project %s, one app for all your sites; at Google it is called bck-mcp', 'bck-mcp' ), $app['project'] );
		} else {
			$app_text = __( 'Shared app, one app for all your sites; at Google it is called bck-mcp', 'bck-mcp' );
		}
		/* translators: %s: Google access scope, e.g. https://www.googleapis.com/auth/drive.file */
		$scope_text = sprintf( esc_html__( '%s, only files it created itself', 'bck-mcp' ), '<code>' . esc_html( Google::SCOPE ) . '</code>' );
		$folder     = '' !== $s['folder_id'] ? '<code>' . esc_html( $s['folder_id'] ) . '</code>' : esc_html__( 'no folder yet', 'bck-mcp' );
		return Ui::open( 'bck-tech', __( 'Technical details', 'bck-mcp' ) )
			. '<table class="bck-fields">'
			. '<tr><th>' . esc_html__( 'Google app', 'bck-mcp' ) . '</th><td>' . esc_html( $app_text ) . '</td></tr>'
			. '<tr><th>' . esc_html__( 'Access', 'bck-mcp' ) . '</th><td>' . $scope_text . '</td></tr>'
			. '<tr><th>' . esc_html__( 'Sign-in service', 'bck-mcp' ) . '</th><td>' . self::gateways_html() . '<span class="bck-hint">' . esc_html__( 'The bck-mcp Gateway holds the secret of the Google app, so the plugin does not have to ship it. The plugin asks there when it connects and when it renews the access: first one gateway and, if it does not answer, the other. The gateway stores nothing.', 'bck-mcp' ) . '</span></td></tr>'
			. '<tr><th>' . esc_html__( 'Return address of this site', 'bck-mcp' ) . '</th><td><code>' . esc_html( Google::callback_url() ) . '</code></td></tr>'
			. '<tr><th>' . esc_html__( 'Folder ID', 'bck-mcp' ) . '</th><td>' . $folder . '<span class="bck-hint">' . esc_html__( 'You may move or rename the folder in Google Drive; the plugin finds it by this ID. In it there is one folder per week, named after the site and the day of its full backup.', 'bck-mcp' ) . '</span></td></tr>'
			. '</table>'
			. Ui::close();
	}

	/* ------------------------------------------------------------------ */
	/* Form handlers                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Nonce and capability for a form action.
	 *
	 * @param string $action Nonce action.
	 */
	private static function check( $action ) {
		check_admin_referer( $action );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bck-mcp' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Back to the page with a notice.
	 *
	 * @param string $result Result code.
	 */
	private static function go( $result ) {
		Google::back( $result );
	}

	/**
	 * Off to Google. From the Setup page ("from=setup") the way back leads there.
	 */
	public static function post_connect() {
		self::check( 'bck_mcp_google_connect' );
		$from = isset( $_GET['from'] ) && 'setup' === $_GET['from'] ? 'setup' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in check().
		if ( ! Google::has_credentials() ) {
			Google::back( 'missing', $from );
		}
		try {
			$url = Google::auth_url( $from );
		} catch ( \Throwable $e ) {
			Google::save( array( 'last_error' => $e->getMessage() ) );
			Google::back( 'exchange', $from );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Google sign-in.
		exit;
	}

	/**
	 * The gateways with their relay address, as a list for the technical details.
	 *
	 * @return string HTML.
	 */
	private static function gateways_html() {
		$app   = Google::app();
		$items = '';
		foreach ( (array) $app['gateways'] as $g ) {
			$items .= '<li>' . esc_html( Google::gateway_host( $g ) ) . ': <code>' . esc_html( Google::relay_url( $g ) ) . '</code></li>';
		}
		return '' !== $items ? '<ul class="bck-plain-list">' . $items . '</ul>' : esc_html__( 'none configured', 'bck-mcp' );
	}

	/**
	 * Disconnect.
	 */
	public static function post_disconnect() {
		self::check( 'bck_mcp_google_disconnect' );
		Google::disconnect();
		self::go( 'disconnected' );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Nonce and capability for AJAX.
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'bck-mcp' ) ), 403 );
		}
	}

	/**
	 * Check the connection: token, account, folder.
	 */
	public static function ajax_google_check() {
		self::guard();
		try {
			$email = Google::check_account();
			$s     = Google::settings();
			/* translators: %s: e-mail address of the Google account */
			$text = sprintf( __( 'The connection works. Google account: %s.', 'bck-mcp' ), $email );
			if ( '' !== $s['folder_id'] ) {
				Google::ensure_folder();
				$s = Google::settings();
				/* translators: %s: folder name in Google Drive, e.g. example.com */
				$text .= ' ' . sprintf( __( 'Folder "%s" is reachable.', 'bck-mcp' ), $s['folder_name'] );
			}
			wp_send_json_success( array( 'message' => $text ) );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}

	/**
	 * Start the test upload.
	 */
	public static function ajax_probe_start() {
		self::guard();
		try {
			wp_send_json_success( Upload_Probe::start() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}

	/**
	 * Next chunk of the test upload.
	 */
	public static function ajax_probe_step() {
		self::guard();
		try {
			$out = Upload_Probe::step();
			if ( $out['done'] ) {
				$g           = Google::settings();
				$out['html'] = self::probe_html( $g );
				$out['stat'] = self::probe_stat( 'probe', $g );
				$out['chip'] = self::probe_chip( is_array( $g['probe'] ) ? $g['probe'] : array() );
				$out['time'] = Admin::short_time( time() );
			}
			wp_send_json_success( $out );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}

	/**
	 * Start the large upload test.
	 */
	public static function ajax_big_start() {
		self::guard();
		try {
			wp_send_json_success( Big_Probe::start() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}

	/**
	 * Next steps of the large upload test.
	 */
	public static function ajax_big_step() {
		self::guard();
		try {
			$out = Big_Probe::step();
			if ( $out['done'] ) {
				$g           = Google::settings();
				$out['html'] = self::big_html( $g );
				$out['stat'] = self::probe_stat( 'big', $g );
				$out['chip'] = self::probe_chip( is_array( $g['big_probe'] ) ? $g['big_probe'] : array() );
				$out['time'] = Admin::short_time( time() );
			}
			wp_send_json_success( $out );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}
}

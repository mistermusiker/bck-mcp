<?php
/**
 * Page "Setup": the four steps from installing to nightly backups, in one place. It opens by
 * itself after activation and stays in the menu afterwards, with every step ticked off. The server check runs
 * by itself on the first visit. Key and Google use the same actions as the Settings page (key
 * dialogs in backup.js, Google sign-in), so there is one way to do each thing.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page "Setup".
 */
class Admin_Setup {

	const SLUG     = 'bck-mcp-setup';
	const NONCE    = 'bck_mcp_setup';
	const REDIRECT = 'bck_mcp_setup_redirect';

	/**
	 * Hooks (the page itself is registered by Admin::menu).
	 */
	public static function init() {
		foreach ( array( 'setup_check', 'setup_schedule', 'setup_first', 'cron_install', 'cron_remove' ) as $a ) {
			add_action( 'wp_ajax_bck_mcp_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
	}

	/**
	 * Names of the steps, and what to do next while a step is open.
	 *
	 * @return array Step key => array( name, next action ).
	 */
	private static function names() {
		return array(
			'server'   => array( __( 'Check server', 'bck-mcp' ), __( 'Check server (runs by itself)', 'bck-mcp' ) ),
			'google'   => array( __( 'Connect Google Drive', 'bck-mcp' ), __( 'Connect Google Drive', 'bck-mcp' ) ),
			'key'      => array( __( 'Key', 'bck-mcp' ), __( 'Create and check key', 'bck-mcp' ) ),
			'schedule' => array( __( 'Turn schedule on', 'bck-mcp' ), __( 'Turn schedule on', 'bck-mcp' ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* State                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * State of the four steps: done, bad (server check found a problem) or open.
	 *
	 * @return array
	 */
	public static function steps() {
		$env  = Selftest::load( 'environment' );
		$rows = $env ? (array) $env['rows'] : array();
		return array(
			'server'   => ! $rows ? 'open' : ( 'bad' === Admin::worst( $rows ) ? 'bad' : 'done' ),
			'google'   => Google::is_connected() ? 'done' : 'open',
			'key'      => Keys::active() ? 'done' : 'open',
			'schedule' => Schedule::settings()['enabled'] ? 'done' : 'open',
		);
	}

	/**
	 * Number of steps not done.
	 *
	 * @param array|null $steps Steps, null for the current ones.
	 * @return int
	 */
	public static function open_count( $steps = null ) {
		$steps = null === $steps ? self::steps() : $steps;
		$n     = 0;
		foreach ( $steps as $s ) {
			$n += 'done' === $s ? 0 : 1;
		}
		return $n;
	}

	/**
	 * Done: Google Drive, key and schedule are set up, and the server check found no problem.
	 * A server check that never ran does not hold anything up; it runs on the first visit.
	 *
	 * @return bool
	 */
	public static function complete() {
		$s = self::steps();
		return 'done' === $s['google'] && 'done' === $s['key'] && 'done' === $s['schedule'] && 'bad' !== $s['server'];
	}

	/**
	 * After activation: open the Setup page once, unless everything is set up already (for
	 * example after an update) or several plugins were activated together.
	 */
	public static function maybe_redirect() {
		if ( ! get_transient( self::REDIRECT ) || wp_doing_ajax() || ! current_user_can( Admin::CAP ) ) {
			return;
		}
		delete_transient( self::REDIRECT );
		if ( isset( $_GET['activate-multi'] ) || is_network_admin() || self::complete() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		wp_safe_redirect( Admin::url( self::SLUG ) );
		exit;
	}

	/**
	 * Notice on the other plugin pages while the setup is not done.
	 *
	 * @return string HTML.
	 */
	public static function notice() {
		if ( self::complete() ) {
			return '';
		}
		$n = self::open_count();
		return '<div class="notice notice-info bck-notice-action"><p><strong>' . esc_html__( 'bck-mcp is not fully set up yet.', 'bck-mcp' ) . '</strong> '
			/* translators: %s: number of open setup steps */
			. esc_html( sprintf( _n( '%s step is open.', '%s steps are open.', $n, 'bck-mcp' ), number_format_i18n( $n ) ) . ' ' . __( 'Only then do encrypted backups go to Google Drive every night.', 'bck-mcp' ) ) . '</p>'
			. '<a class="button button-primary" href="' . esc_url( Admin::url( self::SLUG ) ) . '">' . esc_html__( 'Continue setup', 'bck-mcp' ) . '</a></div>';
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Date and time as two parts for the sentences "on %1$s at %2$s".
	 *
	 * @param int $t Timestamp.
	 * @return array Date, time.
	 */
	private static function date_time( $t ) {
		return array( wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $t ), wp_date( 'H:i', (int) $t ) );
	}

	/**
	 * Start of a step card: mark (number, check or warning), name, state.
	 *
	 * @param string $key     Step key.
	 * @param int    $n       Number.
	 * @param string $state   done | bad | open.
	 * @param bool   $current The step to do now.
	 * @return string HTML.
	 */
	private static function step_open( $key, $n, $state, $current ) {
		$class = 'bck-section bck-step bck-step--' . $state . ( $current ? ' bck-step--current' : '' );
		$num   = number_format_i18n( $n );
		if ( 'done' === $state ) {
			$mark = '<span class="dashicons dashicons-yes"></span>';
			$chip = Ui::chip( 'ok', _x( 'done', 'setup step state', 'bck-mcp' ) );
			/* translators: %s: step number */
			$sr = sprintf( __( 'Step %s, done:', 'bck-mcp' ), $num );
		} elseif ( 'bad' === $state ) {
			$mark = '<span class="dashicons dashicons-warning"></span>';
			$chip = Ui::chip( 'bad', __( 'Problem', 'bck-mcp' ) );
			/* translators: %s: step number */
			$sr = sprintf( __( 'Step %s, problem:', 'bck-mcp' ), $num );
		} else {
			$mark = (string) $n;
			$chip = Ui::chip( 'info', $current ? __( 'now', 'bck-mcp' ) : __( 'open', 'bck-mcp' ) );
			/* translators: %s: step number */
			$sr = sprintf( __( 'Step %s, open:', 'bck-mcp' ), $num );
		}
		$names = self::names();
		return '<section class="' . esc_attr( $class ) . '" id="bck-setup-' . esc_attr( $key ) . '">'
			. '<div class="bck-section-head"><div class="bck-step-name"><span class="bck-step-mark" aria-hidden="true">' . $mark . '</span>'
			. '<h2><span class="screen-reader-text">' . esc_html( $sr . ' ' ) . '</span>' . esc_html( $names[ $key ][0] ) . '</h2></div>'
			. $chip . '</div><div class="bck-section-body">';
	}

	/**
	 * Step 1: server check. Runs by itself when it never ran.
	 *
	 * @param string $state   State.
	 * @param bool   $current Current step.
	 * @return string HTML.
	 */
	private static function step_server( $state, $current ) {
		$h   = self::step_open( 'server', 1, $state, $current );
		$env = Selftest::load( 'environment' );
		if ( 'open' === $state ) {
			$h .= Ui::lead( __( 'bck-mcp checks whether this server has everything it needs to pack, encrypt and upload. This takes a few seconds and changes nothing.', 'bck-mcp' ) )
				. '<p class="bck-progress" id="bck-setup-check-progress">' . esc_html__( 'Checking PHP, encryption, the working folder and the connection to Google…', 'bck-mcp' ) . '</p>'
				. '<div class="bck-actions" id="bck-setup-check-retry" hidden><button type="button" class="button button-primary" id="bck-setup-check">' . esc_html__( 'Check server', 'bck-mcp' ) . '</button></div>';
			return $h . Ui::close();
		}
		$bad  = array();
		$warn = array();
		foreach ( (array) $env['rows'] as $r ) {
			if ( 'bad' === $r['status'] ) {
				$bad[] = $r;
			} elseif ( 'warn' === $r['status'] ) {
				$warn[] = $r;
			}
		}
		$items = '';
		if ( $bad ) {
			$h .= Ui::lead( __( 'bck-mcp cannot make backups on this server as it is. What is missing is listed here. Usually the hosting provider can turn it on; then check again here.', 'bck-mcp' ) );
			foreach ( $bad as $r ) {
				$items .= Ui::status_item( Ui::chip( 'bad', __( 'Problem', 'bck-mcp' ) ), '<strong>' . esc_html( $r['label'] ) . ':</strong> ' . esc_html( trim( $r['value'] . '. ' . $r['note'] ) ) );
			}
		} else {
			list( $day, $time ) = self::date_time( (int) $env['time'] );
			$items             .= Ui::status_item(
				Ui::chip( 'ok', __( 'suitable', 'bck-mcp' ) ),
				esc_html(
					__( 'PHP, encryption, working folder and the connection to Google are fine.', 'bck-mcp' ) . ' '
					/* translators: 1: date, 2: time, e.g. 01:30 */
					. sprintf( __( 'Checked on %1$s at %2$s.', 'bck-mcp' ), $day, $time )
				)
			);
		}
		foreach ( $warn as $r ) {
			$items .= Ui::status_item( Ui::chip( 'warn', __( 'Note', 'bck-mcp' ) ), '<strong>' . esc_html( $r['label'] ) . ':</strong> ' . esc_html( trim( $r['value'] . ( '' !== $r['note'] ? '. ' . $r['note'] : '' ) ) ) );
		}
		$h .= '<ul class="bck-status">' . $items . '</ul>'
			. '<div class="bck-actions"><button type="button" class="button" id="bck-setup-check">' . esc_html__( 'Check again', 'bck-mcp' ) . '</button>'
			. '<a href="' . esc_url( Admin::url( Admin::SLUG ) ) . '">' . esc_html__( 'All tests under Diagnostics', 'bck-mcp' ) . '</a></div>';
		return $h . Ui::close();
	}

	/**
	 * Step 2: Google Drive.
	 *
	 * @param string $state   State.
	 * @param bool   $current Current step.
	 * @return string HTML.
	 */
	private static function step_google( $state, $current ) {
		$h = self::step_open( 'google', 2, $state, $current );
		$s = Google::settings();
		if ( 'done' === $state ) {
			$folder = Google::ROOT_NAME . '/' . ( '' !== $s['folder_name'] ? $s['folder_name'] : Google::default_folder_name() );
			$text   = '' !== $s['email']
				/* translators: %s: Google account e-mail address */
				? sprintf( esc_html__( 'Connected with %s.', 'bck-mcp' ), '<strong>' . esc_html( $s['email'] ) . '</strong>' )
				: esc_html__( 'Connected.', 'bck-mcp' );
			/* translators: %s: folder path in Google Drive */
			$text .= ' ' . esc_html( sprintf( __( 'The backups go to the folder %s in Google Drive.', 'bck-mcp' ), $folder ) );
			$h    .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', __( 'connected', 'bck-mcp' ) ), $text ) . '</ul>';
			return $h . Ui::close();
		}
		$h .= Ui::lead( __( 'The backups go encrypted to your Google Drive. After the click, Google asks for your account and shows that bck-mcp may only access files it creates itself. Then you come back here.', 'bck-mcp' ) );
		if ( ! Google::has_credentials() ) {
			/* translators: %s: file path in the plugin */
			return $h . '<p class="bck-alert">' . esc_html( sprintf( __( 'The details of the Google app are missing in the plugin (%s). Without them no connection is possible.', 'bck-mcp' ), 'includes/google-app.php' ) ) . '</p>' . Ui::close();
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=bck_mcp_google_connect&from=setup' ), 'bck_mcp_google_connect' );
		$h  .= '<div class="bck-actions"><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Connect to Google', 'bck-mcp' ) . '</a></div>'
			. '<p class="bck-hint">' . esc_html__( 'The account you sign in with decides which Drive the backups go to. If several sites belong to one hub, sign in with the same account everywhere.', 'bck-mcp' ) . '</p>';
		return $h . Ui::close();
	}

	/**
	 * Step 3: key. Created here, or taken over from a hub when the site joins one.
	 *
	 * @param string $state   State.
	 * @param bool   $current Current step.
	 * @return string HTML.
	 */
	private static function step_key( $state, $current ) {
		$h = self::step_open( 'key', 3, $state, $current );
		if ( 'done' === $state ) {
			$k    = Keys::active();
			$link = Hub_Link::get();
			$fp   = '<strong>' . esc_html( $k['fp'] ) . '</strong>';
			$text = $k['verified']
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: date */
				? sprintf( esc_html__( 'Key %1$s, checked on %2$s.', 'bck-mcp' ), $fp, esc_html( wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $k['verified'] ) ) )
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				: sprintf( esc_html__( 'Key %s.', 'bck-mcp' ), $fp );
			if ( $link && '' !== $k['from'] ) {
				/* translators: %s: name of the hub site */
				$text .= ' ' . esc_html( sprintf( __( 'This site belongs to the hub %s and uses its key.', 'bck-mcp' ), (string) $link['hub_label'] ) );
			}
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', __( 'active', 'bck-mcp' ) ), $text ) . Admin_Rescue::setup_line() . '</ul>';
			return $h . Ui::close();
		}
		$pending = Keys::pending();
		$h      .= Ui::lead( __( 'Every backup is encrypted before it leaves the server. To open it you need the key line, which you see only once. Keep the key line in two safe places, for example in the password manager and on a USB stick. Never in the same Google Drive as the backups.', 'bck-mcp' ) );
		if ( '' !== $pending ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$h .= '<p class="bck-alert">' . sprintf( esc_html__( 'Key %s is waiting to be checked. Paste the line you saved. If you did not save the line, create a new key.', 'bck-mcp' ), '<strong>' . esc_html( $pending ) . '</strong>' ) . '</p>'
				. '<div class="bck-actions"><button type="button" class="button" id="bck-key-generate" data-has-active="0">' . esc_html__( 'Create new key', 'bck-mcp' ) . '</button>'
				. '<button type="button" class="button button-primary" id="bck-key-verify">' . esc_html__( 'Check key', 'bck-mcp' ) . '</button></div>';
			return $h . Ui::close();
		}
		$link = Hub_Link::get();
		if ( $link ) {
			// The site already belongs to a hub: its key comes from there, never from here.
			$box = Admin_Hub::offer_box();
			if ( '' === $box ) {
				/* translators: %s: name of the hub site */
				$box = '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'bad', __( 'no key', 'bck-mcp' ) ), esc_html( sprintf( __( 'This site belongs to the hub %s and gets its key from there. As soon as the hub sends it, you accept it here.', 'bck-mcp' ), (string) $link['hub_label'] ) ) ) . '</ul>';
			}
			return $h . $box . Ui::close();
		}
		$own = '<button type="button" class="button button-primary" id="bck-key-generate" data-has-active="0">' . esc_html__( 'Create key', 'bck-mcp' ) . '</button>';
		if ( Hub::enabled() ) {
			return $h . '<div class="bck-actions">' . $own . '</div>' . Ui::close();
		}
		// Two cases, side by side: the first or only site creates the key (a hub passes it on to
		// every site it adds); a site that joins an existing hub gets it there.
		$steps = '';
		if ( ! Google::is_connected() ) {
			$steps .= '<li>' . esc_html__( 'First connect Google Drive here (step 2).', 'bck-mcp' ) . '</li>';
		}
		$steps .= '<li>' . esc_html__( 'Open the WordPress admin of the hub, there bck-mcp, All sites.', 'bck-mcp' ) . '</li>'
			/* translators: %s: address of this site */
			. '<li>' . sprintf( esc_html__( 'Click “Add site” and enter this address: %s', 'bck-mcp' ), self::copy_address( Hub_Link::label() ) ) . '</li>'
			. '<li>' . esc_html__( 'The hub opens this site in a new tab. Confirm the link there. For that, stay signed in here in this browser.', 'bck-mcp' ) . '</li>';
		$h     .= '<div class="bck-setup-ways">'
			. '<div class="bck-setup"><h3>' . esc_html__( 'First or only site', 'bck-mcp' ) . '</h3>'
			. '<p>' . esc_html__( 'Create the key here and check it right after with the line you saved. If this site becomes the hub later, every site you link to it gets the same key.', 'bck-mcp' ) . '</p>'
			. '<div class="bck-actions">' . $own . '</div></div>'
			. '<div class="bck-setup"><h3>' . esc_html__( 'There is already a hub', 'bck-mcp' ) . '</h3>'
			. '<p>' . esc_html__( 'Then this site gets the key from the hub. Do not create one here. This is how:', 'bck-mcp' ) . '</p>'
			. '<ol class="bck-setup-list">' . $steps . '</ol>'
			. '<p>' . esc_html__( 'After that, this step is ticked off here by itself.', 'bck-mcp' ) . '</p></div>'
			. '</div>';
		return $h . Ui::close();
	}

	/**
	 * An address in bold with a small button that copies it to the clipboard (setup.js). The
	 * word "Copied" appears next to it for a moment.
	 *
	 * @param string $address Address, e.g. my-site.com.
	 * @return string HTML.
	 */
	private static function copy_address( $address ) {
		$label = __( 'Copy the address to the clipboard', 'bck-mcp' );
		return '<strong id="bck-setup-address">' . esc_html( $address ) . '</strong>&nbsp;'
			. '<button type="button" class="bck-icon-button bck-icon-inline" data-copy-text="' . esc_attr( $address ) . '" data-copy-from="bck-setup-address"'
			. ' data-done="' . esc_attr__( 'Copied', 'bck-mcp' ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">'
			. '<span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>'
			. '<span class="bck-copy-done" role="status"></span>';
	}

	/**
	 * Step 4: schedule, with the cron job for an on-time start.
	 *
	 * @param string $state   State.
	 * @param bool   $current Current step.
	 * @param array  $cron    Result of Crontab::probe().
	 * @return string HTML.
	 */
	private static function step_schedule( $state, $current, $cron ) {
		$h = self::step_open( 'schedule', 4, $state, $current );
		$s = Schedule::settings();
		if ( 'done' === $state ) {
			$next = Schedule::next_run();
			/* translators: 1: time, e.g. 01:30, 2: e-mail address */
			$text = sprintf( __( 'Every night at %1$s, a full backup on Sundays. Notifications about problems go to %2$s.', 'bck-mcp' ), $s['time'], Schedule::recipient() );
			if ( $next && ! $next['due'] ) {
				list( $day, $time ) = self::date_time( (int) $next['time'] );
				/* translators: 1: date, 2: time, e.g. 01:30 */
				$text .= ' ' . sprintf( __( 'Next backup: %1$s at %2$s.', 'bck-mcp' ), $day, $time );
			}
			$items = Ui::status_item( Ui::chip( 'ok', __( 'on', 'bck-mcp' ) ), esc_html( $text ) );
			if ( $cron['present'] ) {
				$items .= Ui::status_item(
					Ui::chip( 'ok', __( 'on time', 'bck-mcp' ) ),
					/* translators: %s: number of minutes */
					esc_html( sprintf( _n( 'A cron job at the host calls the site every %s minute, so every run starts at the planned time.', 'A cron job at the host calls the site every %s minutes, so every run starts at the planned time.', Crontab::EVERY, 'bck-mcp' ), number_format_i18n( Crontab::EVERY ) ) )
				);
			} elseif ( Probes::woken_by_hub() ) {
				$items .= Ui::status_item( Ui::chip( 'ok', __( 'on time', 'bck-mcp' ) ), esc_html__( 'The hub wakes this site every 5 minutes, so every run starts at the planned time.', 'bck-mcp' ) );
			} elseif ( $cron['ok'] ) {
				$items .= Ui::status_item(
					Ui::chip( 'info', __( 'no cron job', 'bck-mcp' ) ),
					/* translators: %s: time, e.g. 01:30 */
					esc_html( sprintf( __( 'A run starts only with the first page view after %s. With a cron job it starts on time; the plugin can add the cron job itself.', 'bck-mcp' ), $s['time'] ) )
					. '<span class="bck-setup-inline"><button type="button" class="button" id="bck-cron-install">' . esc_html__( 'Set up cron job', 'bck-mcp' ) . '</button></span>'
				);
			} else {
				$items .= Ui::status_item(
					Ui::chip( 'info', __( 'no cron job', 'bck-mcp' ) ),
					/* translators: 1: time, e.g. 01:30, 2: reason */
					esc_html( sprintf( __( 'A run starts only with the first page view after %1$s. The plugin cannot add a cron job here itself: %2$s', 'bck-mcp' ), $s['time'], $cron['why'] ) )
					. ' <a href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-cron' ) ) . '">' . esc_html__( 'Other ways under Settings', 'bck-mcp' ) . '</a>'
				);
			}
			$h .= '<ul class="bck-status">' . $items . '</ul>';
			return $h . Ui::close();
		}
		$ready = (bool) Keys::active();
		$off   = $ready ? '' : ' disabled';
		$admin = (string) get_option( 'admin_email' );
		$h    .= Ui::lead( __( 'A backup every night: a full backup on Sundays, on the other days a daily backup with everything that is new since the full backup. Then bck-mcp uploads it to Google Drive and checks every file.', 'bck-mcp' ) );
		if ( ! $ready ) {
			$h .= '<p class="bck-hint">' . esc_html__( 'This is possible as soon as the key is checked (step 3).', 'bck-mcp' ) . '</p>';
		}
		$h .= '<div class="bck-form"><table class="bck-fields">'
			. '<tr><th><label for="bck-setup-time">' . esc_html__( 'Time', 'bck-mcp' ) . '</label></th><td><input type="time" id="bck-setup-time" class="bck-setup-time" value="' . esc_attr( $s['time'] ) . '" step="60"' . $off . '><span class="bck-hint">' . esc_html__( 'A time when little is going on.', 'bck-mcp' ) . '</span></td></tr>'
			. '<tr><th><label for="bck-setup-mail">' . esc_html__( 'Notifications about problems to', 'bck-mcp' ) . '</label></th><td><input type="email" id="bck-setup-mail" class="regular-text" value="' . esc_attr( $s['mail'] ) . '" placeholder="' . esc_attr( $admin ) . '"' . $off . '>'
			/* translators: %s: e-mail address of the site admin */
			. '<span class="bck-hint">' . esc_html( sprintf( __( 'Leave empty for %s. A mail comes only when something goes wrong.', 'bck-mcp' ), $admin ) ) . '</span></td></tr>';
		if ( $cron['present'] ) {
			$h .= '<tr><th>' . esc_html__( 'On-time start', 'bck-mcp' ) . '</th><td><span class="bck-setup-fact">' . Ui::chip( 'ok', __( 'set up', 'bck-mcp' ) ) . ' ' . esc_html__( 'A cron job for this site is already in the cron job list.', 'bck-mcp' ) . '</span></td></tr>';
		} elseif ( Probes::woken_by_hub() ) {
			$h .= '<tr><th>' . esc_html__( 'On-time start', 'bck-mcp' ) . '</th><td><span class="bck-setup-fact">' . Ui::chip( 'ok', __( 'by the hub', 'bck-mcp' ) ) . ' ' . esc_html__( 'The hub wakes this site every 5 minutes. A separate cron job is not needed.', 'bck-mcp' ) . '</span></td></tr>';
		} elseif ( $cron['ok'] ) {
			$h .= '<tr><th>' . esc_html__( 'On-time start', 'bck-mcp' ) . '</th><td><label class="bck-setup-check"><input type="checkbox" id="bck-setup-cron" checked' . $off . '><span><strong>' . esc_html__( 'Add a cron job at the host (recommended)', 'bck-mcp' ) . '</strong>'
				. '<span class="bck-hint">' . esc_html__( 'Without a cron job, a run starts only with the first page view after the set time. The plugin adds one line to the cron job list of this web space and takes it out again on deactivation. Other entries stay untouched.', 'bck-mcp' ) . '</span></span></label></td></tr>';
		} else {
			$h .= '<tr><th>' . esc_html__( 'On-time start', 'bck-mcp' ) . '</th><td><span class="bck-setup-fact">'
				/* translators: %s: reason */
				. esc_html( sprintf( __( 'The plugin cannot add a cron job here itself: %s', 'bck-mcp' ), $cron['why'] ) . ' ' . __( 'A run then starts with the first page view after the set time. Other ways are listed later under Settings, Schedule.', 'bck-mcp' ) )
				. '</span></td></tr>';
		}
		$h .= '</table></div>'
			. '<div class="bck-actions"><button type="button" class="button button-primary" id="bck-setup-schedule-on"' . $off . '>' . esc_html__( 'Turn schedule on', 'bck-mcp' ) . '</button></div>';
		return $h . Ui::close();
	}

	/**
	 * Sentence on top: how far the setup is, or that it is done and what comes next.
	 *
	 * @param array $steps Steps.
	 * @return string HTML.
	 */
	private static function summary( $steps ) {
		if ( self::complete() ) {
			$next = Schedule::next_run();
			$text = '';
			if ( $next && $next['due'] ) {
				$text = __( 'The next backup is due. It starts as soon as the website is called next: by a visitor, by the cron job or by the hub.', 'bck-mcp' ) . ' ';
			} elseif ( $next ) {
				list( $day, $time ) = self::date_time( (int) $next['time'] );
				/* translators: 1: date, 2: time, e.g. 01:30 */
				$text = sprintf( __( 'The next backup is made on %1$s at %2$s.', 'bck-mcp' ), $day, $time ) . ' ';
			}
			$any   = (int) Schedule::state()['last_success'] > 0;
			$text .= __( 'From now on you see the state on the Backups page.', 'bck-mcp' );
			$act   = '<a class="button' . ( $any ? ' button-primary' : '' ) . '" href="' . esc_url( Admin::url( Admin_Backup::SLUG ) ) . '">' . esc_html__( 'Go to the backups', 'bck-mcp' ) . '</a>';
			if ( ! $any ) {
				$text .= ' ' . __( 'If you do not want to wait until then, make the first full backup now; depending on the size of the site, this takes a few minutes.', 'bck-mcp' );
				$act  .= '<button type="button" class="button button-primary" id="bck-setup-first"' . ( Engine::running() ? ' disabled' : '' ) . '>' . esc_html__( 'Make the first backup now', 'bck-mcp' ) . '</button>';
			}
			return '<div class="bck-hub-summary bck-hub-summary--ok bck-setup-summary"><span class="bck-hub-summary-icon" aria-hidden="true">✓</span><div>'
				. '<p class="bck-hub-summary-title">' . esc_html__( 'bck-mcp is set up.', 'bck-mcp' ) . '</p><p class="bck-hub-summary-text">' . esc_html( $text ) . '</p>'
				. '<div class="bck-actions bck-setup-summary-actions">' . $act . '</div></div></div>';
		}
		if ( 'bad' === $steps['server'] ) {
			return '<div class="bck-hub-summary bck-hub-summary--bad bck-setup-summary"><span class="bck-hub-summary-icon" aria-hidden="true">×</span><div>'
				. '<p class="bck-hub-summary-title">' . esc_html__( 'The server has a problem.', 'bck-mcp' ) . '</p><p class="bck-hub-summary-text">' . esc_html__( 'Step 1 shows what is missing. You can still do the other steps already.', 'bck-mcp' ) . '</p></div></div>';
		}
		$total = count( $steps );
		$done  = $total - self::open_count( $steps );
		$names = self::names();
		$next  = '';
		foreach ( $steps as $key => $s ) {
			if ( 'done' !== $s ) {
				$next = $names[ $key ][1];
				break;
			}
		}
		return '<div class="bck-hub-summary bck-hub-summary--warn bck-setup-summary"><span class="bck-hub-summary-icon" aria-hidden="true">!</span><div>'
			/* translators: 1: number of steps done, 2: number of all steps */
			. '<p class="bck-hub-summary-title">' . esc_html( sprintf( _n( '%1$s of %2$s step done.', '%1$s of %2$s steps done.', $total, 'bck-mcp' ), number_format_i18n( $done ), number_format_i18n( $total ) ) ) . '</p>'
			/* translators: %s: the next thing to do, e.g. "Connect Google Drive" */
			. '<p class="bck-hub-summary-text">' . esc_html( sprintf( __( 'Next: %s.', 'bck-mcp' ), $next ) . ' ' . __( 'Only when everything is done do encrypted backups go to Google Drive every night. You can stop at any time and continue here later.', 'bck-mcp' ) ) . '</p></div></div>';
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		$steps   = self::steps();
		$current = '';
		foreach ( $steps as $key => $s ) {
			if ( 'done' !== $s ) {
				$current = $key;
				break;
			}
		}
		$cron = Crontab::probe();
		?>
		<div class="wrap bck-wrap bck-setup-page">
			<?php
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo Ui::title( __( 'Setup', 'bck-mcp' ), __( 'Four steps to nightly backups. What is done is ticked off.', 'bck-mcp' ) );
			echo Admin::notices( true );
			echo Admin_Google::notice( Google::settings() );
			echo self::summary( $steps );
			echo '<div class="bck-setup-steps">';
			echo self::step_server( $steps['server'], 'server' === $current );
			echo self::step_google( $steps['google'], 'google' === $current );
			echo self::step_key( $steps['key'], 'key' === $current );
			echo self::step_schedule( $steps['schedule'], 'schedule' === $current, $cron );
			echo '</div>';
			// phpcs:enable
			?>
			<p class="bck-foot">
				<?php
				printf(
					/* translators: %s: link to the Settings page */
					esc_html__( 'Everything you set up here can be found and changed later under %s.', 'bck-mcp' ),
					'<a href="' . esc_url( Admin::url( Admin_Settings::SLUG ) ) . '">' . esc_html__( 'Settings', 'bck-mcp' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Field from the request.
	 *
	 * @param string $key Name.
	 * @return string
	 */
	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in answer().
	}

	/**
	 * Nonce and capability, then run the callback and answer as JSON.
	 *
	 * @param callable $fn Callback returning data.
	 */
	private static function answer( $fn ) {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bck-mcp' ) ), 403 );
		}
		try {
			wp_send_json_success( $fn() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}
	}

	/**
	 * Step 1: environment test and cron job test, both stored like on the Diagnostics page.
	 */
	public static function ajax_setup_check() {
		self::answer(
			function () {
				$env = Selftest::environment();
				Selftest::save( 'environment', $env );
				Selftest::save( 'cronjob', Selftest::cronjob() );
				return array( 'worst' => Admin::worst( $env ) );
			}
		);
	}

	/**
	 * Step 4: switch the schedule on, then add the cron job if wanted. A cron job that cannot be
	 * added does not undo the schedule; the answer says why.
	 */
	public static function ajax_setup_schedule() {
		self::answer(
			function () {
				Schedule::save_settings( true, self::post( 'time' ), self::post( 'mail' ) );
				$out = array(
					'cron'         => 'skip',
					'cron_message' => '',
				);
				if ( '1' === self::post( 'cron' ) ) {
					try {
						$out['cron_message'] = Crontab::install();
						$out['cron']         = 'ok';
					} catch ( \Throwable $e ) {
						$out['cron'] = 'error';
						/* translators: %s: error message */
						$out['cron_message'] = sprintf( __( 'The schedule is on. But the plugin could not add the cron job: %s', 'bck-mcp' ), $e->getMessage() )
							. "\n\n" . __( 'Without a cron job, a run starts with the first page view after the set time. How to set up a cron job is described under Settings, Schedule.', 'bck-mcp' );
					}
				}
				return $out;
			}
		);
	}

	/**
	 * After the setup: the first full backup now. The Backups page shows the progress.
	 */
	public static function ajax_setup_first() {
		self::answer(
			function () {
				Schedule::manual_backup( 'full' );
				return array( 'url' => Admin::url( Admin_Backup::SLUG ) );
			}
		);
	}

	/**
	 * Add the cron job (Settings page or the finished step 4).
	 */
	public static function ajax_cron_install() {
		self::answer(
			function () {
				return array( 'message' => Crontab::install() );
			}
		);
	}

	/**
	 * Remove the cron job of this site.
	 */
	public static function ajax_cron_remove() {
		self::answer(
			function () {
				return array( 'message' => Crontab::remove() );
			}
		);
	}
}

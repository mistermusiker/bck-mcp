<?php
/**
 * Menu of bck-mcp, the assets of all pages, notices shared by all pages, and the page
 * "Diagnostics" with the server tests, the test uploads to Google Drive, the tests with real
 * backups and the calls that start a due backup.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu, shared parts and the page "Diagnostics".
 */
class Admin {

	const CAP   = 'manage_options';
	const SLUG  = 'bck-mcp-diagnostics';
	const NONCE = 'bck_mcp_admin';

	/**
	 * Page hooks by slug, filled when the menu is built.
	 *
	 * @var array
	 */
	private static $hooks = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_head', array( __CLASS__, 'hide_setup_item' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __NAMESPACE__ . '\\Probes', 'schedule_wp_cron' ) );
		$actions = array( 'environment', 'throughput', 'limit_start', 'limit_worker', 'limit_status', 'chain_start', 'chain_status', 'cronjob', 'report' );
		foreach ( $actions as $a ) {
			add_action( 'wp_ajax_bck_mcp_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	/**
	 * Server tests: name, explanation, button, label while running.
	 *
	 * @return array Test key => array( name, text, button, busy ).
	 */
	public static function tests() {
		return array(
			'environment' => array(
				__( 'Environment', 'bck-mcp' ),
				__( 'PHP, encryption, server limits, working folder and the connection to Google. Takes a few seconds.', 'bck-mcp' ),
				_x( 'Check', 'button', 'bck-mcp' ),
				__( 'Checking …', 'bck-mcp' ),
			),
			'throughput'  => array(
				__( 'Packing and encryption', 'bck-mcp' ),
				__( 'Packs up to 64 MB of program files, encrypts them with a throwaway key, decrypts them again as a check and reads the largest table. About 20 seconds.', 'bck-mcp' ),
				__( 'Measure', 'bck-mcp' ),
				__( 'Measuring, about 20 s …', 'bck-mcp' ),
			),
			'limit'       => array(
				__( 'CPU time limit', 'bck-mcp' ),
				__( 'Two test runs of up to 95 seconds: one computes, one waits. This shows whether the server stops a script by clock time or by CPU time.', 'bck-mcp' ),
				__( 'Measure', 'bck-mcp' ),
				__( 'Running …', 'bck-mcp' ),
			),
			'chain'       => array(
				__( 'Loopback', 'bck-mcp' ),
				__( 'The site calls itself 10 times in a row, the way the plugin moves on from step to step. A few seconds.', 'bck-mcp' ),
				_x( 'Check', 'button', 'bck-mcp' ),
				__( 'Running …', 'bck-mcp' ),
			),
			'cronjob'     => array(
				__( 'Plugin cron job', 'bck-mcp' ),
				__( 'Checks whether the plugin could add the cron job for the punctual start at your host itself: whether PHP may run commands, whether there is a cron job list and whether curl or wget is available. Only reads, changes nothing.', 'bck-mcp' ),
				_x( 'Check', 'button', 'bck-mcp' ),
				__( 'Checking …', 'bck-mcp' ),
			),
		);
	}

	/**
	 * Menu: Backups, Restore, Settings, Diagnostics; MCP Server adds itself. On the hub, All sites comes
	 * first: WordPress links the menu "bck-mcp" to its first item, so a click on it opens the
	 * overview of all sites there and the backups of this site everywhere else.
	 */
	public static function menu() {
		$main = Admin_Backup::SLUG;
		add_menu_page( 'bck-mcp', 'bck-mcp', self::CAP, $main, array( __NAMESPACE__ . '\\Admin_Backup', 'render' ), 'dashicons-shield', 81 );
		self::$hooks[ $main ] = (string) add_submenu_page( $main, __( 'bck-mcp Backups', 'bck-mcp' ), __( 'Backups', 'bck-mcp' ), self::CAP, $main, array( __NAMESPACE__ . '\\Admin_Backup', 'render' ) );
		// Setup: in the menu while steps are open, with their number. Once done, it stays
		// registered under bck-mcp, so WordPress keeps the menu open on that page (reload after the
		// last step, return from Google, links); only its menu item is hidden (hide_setup_item()).
		// A page without a parent left the menu closed, the filter parent_file did not help.
		$open = Admin_Setup::open_count();
		// The class of the Plugins counter: awaiting-mod takes the menu colour in some admin
		// colour schemes when its item is the current one, and the bubble disappears.
		$label = esc_html__( 'Setup', 'bck-mcp' );
		if ( $open && ! Admin_Setup::complete() ) {
			/* translators: %s: number of open setup steps */
			$title  = sprintf( _n( '%s step open', '%s steps open', $open, 'bck-mcp' ), number_format_i18n( $open ) );
			$label .= ' <span class="update-plugins count-' . (int) $open . '" title="' . esc_attr( $title ) . '"><span class="plugin-count">' . esc_html( number_format_i18n( $open ) ) . '</span></span>';
		}
		self::$hooks[ Admin_Setup::SLUG ] = (string) add_submenu_page( $main, __( 'bck-mcp Setup', 'bck-mcp' ), $label, self::CAP, Admin_Setup::SLUG, array( __NAMESPACE__ . '\\Admin_Setup', 'render' ) );
		if ( Hub::enabled() ) {
			// Position 0 puts the item in front of Backups.
			self::$hooks[ Admin_Hub::SLUG ] = (string) add_submenu_page( $main, __( 'bck-mcp All sites', 'bck-mcp' ), __( 'All sites', 'bck-mcp' ), self::CAP, Admin_Hub::SLUG, array( __NAMESPACE__ . '\\Admin_Hub', 'render' ), 0 );
		}
		self::$hooks[ Admin_Restore::SLUG ]  = (string) add_submenu_page( $main, __( 'bck-mcp Restore', 'bck-mcp' ), __( 'Restore', 'bck-mcp' ), self::CAP, Admin_Restore::SLUG, array( __NAMESPACE__ . '\\Admin_Restore', 'render' ) );
		self::$hooks[ Admin_Settings::SLUG ] = (string) add_submenu_page( $main, __( 'bck-mcp Settings', 'bck-mcp' ), __( 'Settings', 'bck-mcp' ), self::CAP, Admin_Settings::SLUG, array( __NAMESPACE__ . '\\Admin_Settings', 'render' ) );
		self::$hooks[ self::SLUG ]           = (string) add_submenu_page( $main, __( 'bck-mcp Diagnostics', 'bck-mcp' ), __( 'Diagnostics', 'bck-mcp' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Once the setup is done, its menu item is hidden on every admin page. The page itself stays
	 * in the menu of WordPress, so the bck-mcp menu stays open when it is shown.
	 */
	public static function hide_setup_item() {
		if ( ! current_user_can( self::CAP ) || ! Admin_Setup::complete() ) {
			return;
		}
		echo '<style>#adminmenu li:has(> a[href$="page=' . esc_attr( Admin_Setup::SLUG ) . '"]){display:none}</style>' . "\n";
	}

	/**
	 * Address of a page.
	 *
	 * @param string $slug Page slug.
	 * @param string $hash Anchor without #, or ''.
	 * @return string
	 */
	public static function url( $slug, $hash = '' ) {
		return admin_url( 'admin.php?page=' . $slug ) . ( '' !== $hash ? '#' . $hash : '' );
	}

	/**
	 * Styles and scripts of the plugin pages. Every page gets the dialogs and the data of all
	 * scripts it loads.
	 *
	 * @param string $hook Page hook.
	 */
	public static function assets( $hook ) {
		$slug = array_search( $hook, self::$hooks, true );
		if ( false === $slug ) {
			return;
		}
		$scripts = array(
			Admin_Backup::SLUG   => array( 'backup' ),
			Admin_Setup::SLUG    => array( 'backup', 'setup', 'hub' ),
			Admin_Hub::SLUG      => array( 'hub' ),
			Admin_Restore::SLUG  => array( 'backup' ),
			Admin_Settings::SLUG => array( 'backup', 'google', 'admin', 'hub', 'setup' ),
			self::SLUG           => array( 'admin', 'google', 'backup' ),
		);
		self::enqueue( $scripts[ $slug ] );
	}

	/**
	 * Enqueue one script of the plugin with the JavaScript translations of WordPress.
	 *
	 * @param string $handle Script handle.
	 * @param string $file   File name in assets/.
	 * @param array  $deps   Further dependencies.
	 */
	private static function script( $handle, $file, $deps ) {
		wp_enqueue_script( $handle, BCK_MCP_URL . 'assets/' . $file, array_merge( array( 'wp-i18n' ), $deps ), VERSION, true );
		wp_set_script_translations( $handle, 'bck-mcp', BCK_MCP_DIR . 'languages' );
	}

	/**
	 * Enqueue the stylesheet, the dialogs and the named scripts with their data.
	 *
	 * @param array $which admin | backup | google | hub | setup.
	 */
	public static function enqueue( $which ) {
		wp_enqueue_style( 'bck-admin', BCK_MCP_URL . 'assets/admin.css', array( 'dashicons' ), VERSION );
		self::script( 'bck-modal', 'modal.js', array() );
		$ajax = admin_url( 'admin-ajax.php' );
		if ( in_array( 'admin', $which, true ) ) {
			self::script( 'bck-admin', 'admin.js', array( 'bck-modal' ) );
			wp_localize_script(
				'bck-admin',
				'bckData',
				array(
					'ajaxUrl'      => $ajax,
					'nonce'        => wp_create_nonce( self::NONCE ),
					'limitSeconds' => Probes::LIMIT_SECONDS,
				)
			);
		}
		if ( in_array( 'backup', $which, true ) ) {
			self::script( 'bck-backup', 'backup.js', array( 'bck-modal' ) );
			wp_localize_script(
				'bck-backup',
				'bckBackup',
				array(
					'ajaxUrl' => $ajax,
					'nonce'   => wp_create_nonce( Admin_Backup::NONCE ),
					'site'    => Google::site_label(),
					'running' => Engine::running(),
					'postUrl' => admin_url( 'admin-post.php' ),
					'dlNonce' => wp_create_nonce( 'bck_mcp_download' ),
					'sheet'   => Admin_Rescue::sheet_url(),
				)
			);
		}
		if ( in_array( 'hub', $which, true ) ) {
			self::script( 'bck-hub', 'hub.js', array( 'bck-modal' ) );
			wp_localize_script(
				'bck-hub',
				'bckHub',
				array(
					'ajaxUrl' => $ajax,
					'nonce'   => wp_create_nonce( Admin_Hub::NONCE ),
					'minPeer' => Hub_Link::MIN_PEER,
				)
			);
		}
		if ( in_array( 'setup', $which, true ) ) {
			self::script( 'bck-setup', 'setup.js', array( 'bck-modal' ) );
			wp_localize_script(
				'bck-setup',
				'bckSetup',
				array(
					'ajaxUrl'   => $ajax,
					'nonce'     => wp_create_nonce( Admin_Setup::NONCE ),
					'autoCheck' => ! Selftest::load( 'environment' ),
				)
			);
		}
		if ( in_array( 'google', $which, true ) ) {
			self::script( 'bck-google', 'google.js', array( 'bck-modal' ) );
			wp_localize_script(
				'bck-google',
				'bckGoogle',
				array(
					'ajaxUrl' => $ajax,
					'nonce'   => wp_create_nonce( Admin_Google::NONCE ),
				)
			);
		}
	}

	/**
	 * Notices shared by all pages: first the hub that controls this site (or its new key that
	 * waits), then the setup while it is not done.
	 *
	 * @param bool $on_setup True on the page Setup itself (no hint to go there).
	 * @return string HTML.
	 */
	public static function notices( $on_setup = false ) {
		// A key of the hub that waits comes first: without it no backup runs.
		$h  = Admin_Hub::link_notice();
		$h .= Admin_Hub::left_notice();
		$h .= $on_setup ? '' : Admin_Setup::notice();
		return $h;
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Status chip of a result row.
	 *
	 * @param string $status ok | warn | bad | info.
	 * @return string HTML.
	 */
	public static function chip( $status ) {
		$status = in_array( $status, array( 'ok', 'warn', 'bad', 'info' ), true ) ? $status : 'info';
		return Ui::chip( $status, Ui::state_label( $status ) );
	}

	/**
	 * Result table.
	 *
	 * @param array $rows Rows.
	 * @return string HTML.
	 */
	public static function rows_html( $rows ) {
		if ( ! $rows ) {
			return '<p class="bck-empty">' . esc_html__( 'Not checked yet.', 'bck-mcp' ) . '</p>';
		}
		$h = '<tbody>';
		foreach ( $rows as $r ) {
			$h .= '<tr>'
				. '<th scope="row">' . esc_html( $r['label'] ) . '</th>'
				. '<td class="bck-val">' . esc_html( $r['value'] ) . '</td>'
				. '<td class="bck-state">' . self::chip( $r['status'] ) . '</td>'
				. '<td class="bck-note">' . esc_html( $r['note'] ) . '</td>'
				. '</tr>';
		}
		return Ui::table( $h . '</tbody>' );
	}

	/**
	 * Worst state of result rows: bad, warn, ok, or '' when rows only inform or are missing.
	 *
	 * @param array $rows Rows.
	 * @return string
	 */
	public static function worst( $rows ) {
		$worst = '';
		$rank  = array(
			''     => 0,
			'ok'   => 1,
			'warn' => 2,
			'bad'  => 3,
		);
		foreach ( (array) $rows as $r ) {
			$s = isset( $r['status'] ) ? (string) $r['status'] : '';
			if ( isset( $rank[ $s ] ) && $rank[ $s ] > $rank[ $worst ] ) {
				$worst = $s;
			}
		}
		return $worst;
	}

	/**
	 * Chip of a test in the list: its worst state, "Not checked" when it never ran. A row with
	 * its own chip (the verdict of the cron job test) decides instead.
	 *
	 * @param array $rows Rows.
	 * @return string HTML.
	 */
	public static function test_chip( $rows ) {
		if ( ! $rows ) {
			return Ui::chip( 'info', _x( 'Not checked', 'status chip', 'bck-mcp' ) );
		}
		foreach ( (array) $rows as $r ) {
			if ( isset( $r['chip'] ) && is_array( $r['chip'] ) && 2 === count( $r['chip'] ) ) {
				return Ui::chip( (string) $r['chip'][0], (string) $r['chip'][1] );
			}
		}
		$w = self::worst( $rows );
		return '' === $w ? Ui::chip( 'info', _x( 'Information only', 'status chip', 'bck-mcp' ) ) : self::chip( $w );
	}

	/**
	 * Short time of a result.
	 *
	 * @param int|null $time Timestamp.
	 * @return string
	 */
	public static function short_time( $time ) {
		return $time ? Ui::short_date_time( (int) $time ) : '-';
	}

	/**
	 * Status card "Server": the server tests together. Names the tests to look at.
	 *
	 * @return string HTML.
	 */
	public static function server_stat() {
		$ran   = 0;
		$last  = 0;
		$bad   = array();
		$warn  = array();
		$tests = self::tests();
		foreach ( $tests as $key => $t ) {
			$r = Selftest::load( $key );
			if ( ! $r || ! $r['rows'] ) {
				continue;
			}
			++$ran;
			$last = max( $last, (int) $r['time'] );
			$w    = self::worst( $r['rows'] );
			if ( 'bad' === $w ) {
				$bad[] = $t[0];
			} elseif ( 'warn' === $w ) {
				$warn[] = $t[0];
			}
		}
		$all = count( $tests );
		$c   = array(
			'id'    => 'bck-stat-server',
			'icon'  => 'admin-generic',
			'label' => __( 'Server', 'bck-mcp' ),
		);
		if ( $bad ) {
			$c['state'] = 'bad';
			/* translators: %s: number of tests with a problem */
			$c['value'] = sprintf( _n( '%s problem', '%s problems', count( $bad ), 'bck-mcp' ), number_format_i18n( count( $bad ) ) );
			$c['text']  = implode( ', ', $bad );
		} elseif ( $warn ) {
			$c['state'] = 'warn';
			/* translators: %s: number of tests to look at */
			$c['value'] = sprintf( __( '%s to check', 'bck-mcp' ), number_format_i18n( count( $warn ) ) );
			$c['text']  = implode( ', ', $warn );
		} elseif ( $ran === $all ) {
			$c['state'] = 'ok';
			$c['value'] = _x( 'OK', 'status card value', 'bck-mcp' );
			/* translators: 1: number of tests, 2: date of the last test */
			$c['text']  = sprintf( _n( '%1$s test, last on %2$s', '%1$s tests, last on %2$s', $all, 'bck-mcp' ), number_format_i18n( $all ), Ui::short_date( $last ) );
		} elseif ( 0 === $ran ) {
			$c['value'] = _x( 'Not checked', 'status card value', 'bck-mcp' );
			$c['text']  = __( 'Start the tests below', 'bck-mcp' );
		} else {
			$c['value'] = __( 'Partly checked', 'bck-mcp' );
			/* translators: 1: number of tests that ran, 2: number of all tests */
			$c['text']  = sprintf( _n( '%1$s of %2$s test ran', '%1$s of %2$s tests ran', $all, 'bck-mcp' ), number_format_i18n( $ran ), number_format_i18n( $all ) );
		}
		return Ui::stat( $c );
	}

	/**
	 * One row of the test list.
	 *
	 * @param string $key     Key used in the element ids.
	 * @param string $name    Name of the test.
	 * @param string $text    Explanation.
	 * @param string $chip    HTML of the chip.
	 * @param string $time    Last run.
	 * @param string $button  HTML of the button.
	 * @param string $details HTML of the result, '' for none.
	 * @param bool   $open    Show the result open (something to look at).
	 * @return string HTML.
	 */
	public static function test_row( $key, $name, $text, $chip, $time, $button, $details, $open ) {
		return '<tr id="bck-test-' . esc_attr( $key ) . '-row">'
			. '<td class="bck-test-name"><strong>' . esc_html( $name ) . '</strong><span class="bck-sub">' . esc_html( $text ) . '</span>'
			. '<p class="bck-progress" id="bck-progress-' . esc_attr( $key ) . '" hidden></p>'
			. ( '' !== $details ? '<details class="bck-more" id="bck-more-' . esc_attr( $key ) . '"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html_x( 'Details', 'test result', 'bck-mcp' ) . '</summary><div class="bck-result" id="bck-result-' . esc_attr( $key ) . '">' . $details . '</div></details>' : '' )
			. '</td>'
			. '<td class="bck-test-state" id="bck-chip-' . esc_attr( $key ) . '">' . $chip . '</td>'
			. '<td class="bck-nowrap" id="bck-time-' . esc_attr( $key ) . '">' . esc_html( $time ) . '</td>'
			. '<td class="bck-row-actions">' . $button . '</td>'
			. '</tr>';
	}

	/**
	 * Section "Calls for the schedule": who called the site in the last 24 hours (cron job on the
	 * server, hub, WP-Cron) and when the last nightly backups started.
	 *
	 * @return string HTML.
	 */
	private static function calls_section() {
		$h = Ui::open( 'bck-calls', __( 'Calls for the schedule', 'bck-mcp' ) )
			. Ui::lead( __( 'A backup that is due starts with the next call of the website. Here you see who called it in the last 24 hours: the cron job on the server, the hub, or WP-Cron on page views.', 'bck-mcp' ) )
			. '<div class="bck-result">' . self::rows_html( Probes::tick_rows() ) . '</div>';
		$starts = array();
		foreach ( Runs::latest( 20 ) as $r ) {
			if ( 'schedule' === $r['trigger'] && 1 === (int) $r['attempt'] && in_array( $r['kind'], array( 'full', 'daily' ), true ) ) {
				$starts[] = Ui::short_date_time( (int) $r['start'] );
			}
			if ( count( $starts ) >= 5 ) {
				break;
			}
		}
		if ( $starts ) {
			/* translators: 1: planned time, e.g. 01:00, 2: list of start times */
			$h .= '<p class="bck-hint">' . esc_html( sprintf( __( 'Start of the last nightly runs (planned %1$s): %2$s.', 'bck-mcp' ), Schedule::settings()['time'], implode( ', ', $starts ) ) ) . '</p>';
		}
		return $h . Ui::close();
	}

	/**
	 * Which tab of the page "Diagnostics" is shown: the tests (default) or the log.
	 *
	 * @return string tests | log.
	 */
	private static function tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which part of the page is shown.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return 'log' === $tab ? 'log' : 'tests';
	}

	/**
	 * Address of a tab of the page "Diagnostics".
	 *
	 * @param string $tab tests | log.
	 * @return string
	 */
	public static function tab_url( $tab ) {
		return 'log' === $tab ? add_query_arg( 'tab', 'log', self::url( self::SLUG ) ) : self::url( self::SLUG );
	}

	/**
	 * Head of the page "Diagnostics": title, notices and the two tabs. Each tab is a page of its
	 * own address, so a link or a reload lands on the same view.
	 *
	 * @param string $tab Tab shown.
	 * @return string HTML.
	 */
	private static function head( $tab ) {
		$tabs = array(
			'tests' => __( 'Tests', 'bck-mcp' ),
			'log'   => _x( 'Log', 'tab', 'bck-mcp' ),
		);
		$nav  = '<nav class="bck-tabs" aria-label="' . esc_attr__( 'Parts of this page', 'bck-mcp' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$nav .= '<a class="bck-tab' . ( $key === $tab ? ' is-active' : '' ) . '" href="' . esc_url( self::tab_url( $key ) ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		$nav .= '</nav>';
		return Ui::title( __( 'Diagnostics', 'bck-mcp' ), __( 'For checking and for support: the tests of the server and of the connection to Google Drive, and the log of what happened. You do not need this page day to day.', 'bck-mcp' ) )
			. self::notices()
			. $nav;
	}

	/**
	 * Tab "Log" of the page "Diagnostics": the recent runs, who called the site for the schedule
	 * and the technical details of the Google connection.
	 */
	private static function render_log() {
		echo '<div class="wrap bck-wrap">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo self::head( 'log' );
		echo Ui::open( 'bck-runs-card', __( 'Recent runs', 'bck-mcp' ) ) . Admin_Backup::runs_html() . Ui::close();
		echo self::calls_section();
		echo Admin_Google::tech_section();
		// phpcs:enable
		echo '</div>';
	}

	/**
	 * The page "Diagnostics" with its tabs "Tests" and "Log".
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( 'log' === self::tab() ) {
			self::render_log();
			return;
		}
		$g         = Google::settings();
		$connected = Google::is_connected();
		$job       = Engine::status();
		$stats     = self::server_stat() . Admin_Google::probe_stat( 'probe', $g ) . Admin_Google::probe_stat( 'big', $g );

		$rows = '<tr class="bck-area"><td colspan="4">' . esc_html__( 'Server', 'bck-mcp' ) . '</td></tr>';
		foreach ( self::tests() as $key => $t ) {
			$r     = Selftest::load( $key );
			$rr    = $r ? (array) $r['rows'] : array();
			$w     = self::worst( $rr );
			$rows .= self::test_row(
				$key,
				$t[0],
				$t[1],
				self::test_chip( $rr ),
				self::short_time( $r ? $r['time'] : null ),
				'<button type="button" class="button bck-run" data-test="' . esc_attr( $key ) . '" data-busy="' . esc_attr( $t[3] ) . '">' . esc_html( $t[2] ) . '</button>',
				self::rows_html( $rr ),
				in_array( $w, array( 'warn', 'bad' ), true )
			);
		}

		$rows .= '<tr class="bck-area"><td colspan="4">Google Drive</td></tr>';
		$probe = is_array( $g['probe'] ) ? $g['probe'] : array();
		$big   = is_array( $g['big_probe'] ) ? $g['big_probe'] : array();
		$off   = $connected ? '' : ' disabled';
		$rows .= self::test_row(
			'probe',
			__( 'Test upload', 'bck-mcp' ),
			__( 'Uploads 32 MB of encrypted random data, like every part of a backup, and compares the checksum at Google.', 'bck-mcp' ) . ( $connected ? '' : ' ' . __( 'Connect to Google Drive first.', 'bck-mcp' ) ),
			Admin_Google::probe_chip( $probe ),
			self::short_time( $probe ? $probe['time'] : null ),
			'<button type="button" class="button" id="bck-probe"' . $off . '>' . esc_html__( 'Start', 'bck-mcp' ) . '</button>',
			Admin_Google::probe_html( $g ),
			$probe && empty( $probe['ok'] )
		);
		$rows .= self::test_row(
			'big',
			__( 'Large upload test', 'bck-mcp' ),
			__( 'Uploads about 1.5 GB of random data in parts, for the later copy test. Takes a few minutes; please keep this page open.', 'bck-mcp' ),
			Admin_Google::probe_chip( $big ),
			self::short_time( $big ? $big['time'] : null ),
			'<button type="button" class="button" id="bck-big"' . $off . '>' . esc_html__( 'Start', 'bck-mcp' ) . '</button>',
			Admin_Google::big_html( $g ),
			$big && empty( $big['ok'] )
		);

		$rows .= '<tr class="bck-area"><td colspan="4">' . esc_html__( 'Backups', 'bck-mcp' ) . '</td></tr>';
		$rows .= self::test_row(
			'kill',
			__( 'Interrupted step', 'bck-mcp' ),
			__( 'Hard-stops the next step of a running backup or upload, the way a host ends a process without notice when its time limit is reached. The job must then continue on its own. Only possible while something is running.', 'bck-mcp' ),
			Ui::chip( 'info', _x( 'No result', 'status chip', 'bck-mcp' ) ),
			'-',
			'<button type="button" class="button" id="bck-test-kill"' . ( 'running' === $job['status'] ? '' : ' disabled' ) . '>' . esc_html__( 'Interrupt', 'bck-mcp' ) . '</button>',
			'',
			false
		);
		?>
		<div class="wrap bck-wrap">
			<?php
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo self::head( 'tests' );
			echo Ui::stats_row( $stats );
			echo Ui::open( 'bck-tests', __( 'Tests', 'bck-mcp' ), '<button type="button" class="button" id="bck-report">' . esc_html__( 'Copy report', 'bck-mcp' ) . '</button><button type="button" class="button button-primary" id="bck-run-all">' . esc_html__( 'Run all quick tests', 'bck-mcp' ) . '</button>' );
			echo Ui::lead( __( 'One row per test with the last result. The details open below the name; tests marked "Check" or "Problem" are shown open. "Run all quick tests" runs Environment, Packing and encryption, Loopback, Plugin cron job and the Test upload one after the other, about one minute in total. CPU time limit and Large upload test are started one by one: they take longer or load the server. "Copy report" sums up all results as text, for example for a bug report.', 'bck-mcp' ) );
			?>
			<p class="bck-progress" id="bck-job-progress" <?php echo 'running' === $job['status'] ? '' : 'hidden'; ?>><?php echo esc_html( 'running' === $job['status'] ? $job['text'] : '' ); ?></p>
			<div class="bck-table-wrap"><table class="bck-table bck-tests">
				<thead><tr><th><?php echo esc_html_x( 'Test', 'column', 'bck-mcp' ); ?></th><th><?php echo esc_html_x( 'Result', 'column', 'bck-mcp' ); ?></th><th><?php echo esc_html_x( 'Last run', 'column', 'bck-mcp' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Start', 'bck-mcp' ); ?></span></th></tr></thead>
				<tbody><?php echo $rows; ?></tbody>
			</table></div>
			<textarea id="bck-report-text" rows="12" readonly hidden></textarea>
			<?php
			echo Ui::close();
			// phpcs:enable
			?>
			<p class="bck-foot">
				<?php
				/* translators: %s: name of the working folder */
				echo esc_html( sprintf( __( 'Working folder: %s, locked from outside. Test files are kept there in diagnostics/ and deleted after each test.', 'bck-mcp' ), Workdir::label() ) );
				?>
			</p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Nonce and capability check for every AJAX call.
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'bck-mcp' ) ), 403 );
		}
	}

	/**
	 * Answer for a finished test: result table, chip, time and the card "Server".
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	private static function result( $rows ) {
		$w = self::worst( $rows );
		return array(
			'html' => self::rows_html( $rows ),
			'chip' => self::test_chip( $rows ),
			'time' => self::short_time( time() ),
			'stat' => self::server_stat(),
			'open' => in_array( $w, array( 'warn', 'bad' ), true ),
		);
	}

	/**
	 * Store and send the rows of a test.
	 *
	 * @param string $key  Test key.
	 * @param array  $rows Rows.
	 */
	private static function send_rows( $key, $rows ) {
		Selftest::save( $key, $rows );
		wp_send_json_success( self::result( $rows ) );
	}

	/**
	 * Send an error message.
	 *
	 * @param \Throwable $e Error.
	 */
	private static function fail( $e ) {
		wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
	}

	/**
	 * Test 1.
	 */
	public static function ajax_environment() {
		self::guard();
		try {
			self::send_rows( 'environment', Selftest::environment() );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 2.
	 */
	public static function ajax_throughput() {
		self::guard();
		try {
			self::send_rows( 'throughput', Selftest::throughput() );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 3: start.
	 */
	public static function ajax_limit_start() {
		self::guard();
		try {
			wp_send_json_success( array( 'run' => Probes::limit_start() ) );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 3: one worker (called twice by the browser, without waiting).
	 */
	public static function ajax_limit_worker() {
		self::guard();
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$run  = isset( $_POST['run'] ) ? sanitize_key( wp_unslash( $_POST['run'] ) ) : '';
		try {
			Probes::limit_worker( $mode, $run );
			wp_send_json_success();
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 3: progress.
	 */
	public static function ajax_limit_status() {
		self::guard();
		try {
			$out = Probes::limit_status();
			if ( isset( $out['rows'] ) ) {
				$out = array_merge( $out, self::result( $out['rows'] ) );
				unset( $out['rows'] );
			}
			wp_send_json_success( $out );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 4: start.
	 */
	public static function ajax_chain_start() {
		self::guard();
		try {
			wp_send_json_success( array( 'ping' => Probes::chain_start() ) );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 4: progress.
	 */
	public static function ajax_chain_status() {
		self::guard();
		try {
			$out = Probes::chain_status();
			if ( isset( $out['rows'] ) ) {
				$out = array_merge( $out, self::result( $out['rows'] ) );
				unset( $out['rows'] );
			}
			wp_send_json_success( $out );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Test 5: could the plugin add its cron job itself? Reads only.
	 */
	public static function ajax_cronjob() {
		self::guard();
		try {
			self::send_rows( 'cronjob', Selftest::cronjob() );
		} catch ( \Throwable $e ) {
			self::fail( $e );
		}
	}

	/**
	 * Report as plain text.
	 */
	public static function ajax_report() {
		self::guard();
		wp_send_json_success( array( 'text' => Selftest::report_text() ) );
	}
}

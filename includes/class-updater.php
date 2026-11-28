<?php
/**
 * bck-mcp - updates from the GitHub releases.
 *
 * The header "Update URI" tells WordPress that bck-mcp does not come from wordpress.org, so
 * WordPress asks the filter update_plugins_github.com instead (and never offers a plugin of
 * the same name from wordpress.org). The answer comes from update.json in the newest release,
 * fetched as a release file, so no GitHub API limit applies.
 *
 * An update is offered and installed only when it is signed: update.json carries an Ed25519
 * signature over "bck-mcp", the version and the SHA-256 of the ZIP, made with a key that only
 * the author holds and that is never part of the repository. The public half is PUBLIC_KEY.
 * Before the package is installed, its SHA-256 must match the signed one. While a backup, upload
 * or check is running, the update waits; WordPress tries again at its next check.
 *
 * One choice under Settings, Updates says when this site installs a new version (since 0.9.19):
 * - without a hub (the hub itself too): "days" = automatic, 3 days after the version came out
 *   (counted from when this site first saw it; each version counts from its own), "now" =
 *   automatic at the next check, "manual" = only by hand;
 * - on a site of a hub: "hub" = automatic once the version runs on the hub, "manual".
 * The WordPress switch for automatic updates on the Plugins page is the same choice seen from
 * there: save_mode() sets it, and switching it there changes the choice (off = manual). The days
 * are kept as delay 0 or 3 and only matter without a hub. A first activation on a fresh site
 * switches automatic updates on (first_activation()), connecting to a hub chooses "hub". Updates
 * by hand are never held back.
 *
 * The hub can order an update when the site allows it (right "update", Hub_Link): the site then
 * installs the newest signed release from GitHub itself, through the same checks (install()).
 * The hub never sends a package. While a job runs, the order waits (WANTED) and the five-minute
 * calls install it once the job is done (run_wanted()). The outcome is kept in RESULT for the
 * hub and the settings page. It is not written to the run log, whose newest entry decides
 * whether a failed backup is reported.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates.
 */
class Updater {

	const REPO       = 'https://github.com/mistermusiker/bck-mcp';
	const INFO       = self::REPO . '/releases/latest/download/update.json';
	const PACKAGES   = self::REPO . '/releases/download/';
	const PUBLIC_KEY = 'FgESHmH/Wsu/SUbTAYfdyteH2MCKNVaS9rTLttbwHHc=';
	const SLUG       = 'bck-mcp';
	const CACHE      = 'bck_mcp_update';
	const OPTION     = 'bck_mcp_updates';
	const DELAYS     = array( 0, 3 ); // 7 days were dropped in 0.9.19 and count as 3.
	const DELAY      = 3;
	const DEFAULTED  = 'bck_mcp_update_default'; // Time of the first activation that set the default.
	const WANTED     = 'bck_mcp_update_wanted'; // Update ordered by the hub, waiting for a job: version, time, by.
	const RESULT     = 'bck_mcp_update_result'; // Last update ordered by the hub: version, from, status, text, time, by.
	const WAIT_MAX   = DAY_IN_SECONDS; // An order that waited this long is dropped.

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), 10, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto' ), 10, 2 );
		add_filter( 'plugin_auto_update_setting_html', array( __CLASS__, 'auto_note' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'forget' ) );
		add_action( CRON_HOOK, array( __CLASS__, 'run_wanted' ), 25 );
	}

	/**
	 * Plugin file as WordPress names it.
	 *
	 * @return string
	 */
	public static function basename() {
		return plugin_basename( BCK_MCP_DIR . 'bck-mcp.php' );
	}

	/**
	 * The newest release, checked; null when there is none or it is not properly signed.
	 * Kept for six hours, a failed request for one.
	 *
	 * @param bool $fresh Ask GitHub even if a recent answer is kept.
	 * @return array|null
	 */
	public static function info( $fresh = false ) {
		$kept = get_site_transient( self::CACHE );
		if ( ! $fresh && is_array( $kept ) && array_key_exists( 'info', $kept ) ) {
			return $kept['info'];
		}
		$info = null;
		$res  = wp_remote_get(
			self::INFO,
			array(
				'timeout'     => 10,
				'redirection' => 5,
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);
		if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
			$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if ( self::valid( $j ) ) {
				$info = $j;
			}
		}
		set_site_transient( self::CACHE, array( 'info' => $info ), $info ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $info;
	}

	/**
	 * Is update.json complete and signed with the key of bck-mcp?
	 *
	 * @param mixed $j Decoded update.json.
	 * @return bool
	 */
	private static function valid( $j ) {
		if ( ! is_array( $j ) ) {
			return false;
		}
		foreach ( array( 'version', 'package', 'sha256', 'signature' ) as $k ) {
			if ( empty( $j[ $k ] ) || ! is_string( $j[ $k ] ) ) {
				return false;
			}
		}
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $j['version'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $j['sha256'] ) ) {
			return false;
		}
		if ( 0 !== strpos( $j['package'], self::PACKAGES . 'v' . $j['version'] . '/' ) ) {
			return false;
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}
		$sig = base64_decode( $j['signature'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$key = base64_decode( self::PUBLIC_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! is_string( $sig ) || 64 !== strlen( $sig ) || ! is_string( $key ) || 32 !== strlen( $key ) ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached( $sig, self::message( $j['version'], $j['sha256'] ), $key );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * What the signature covers.
	 *
	 * @param string $version Version.
	 * @param string $sha256  SHA-256 of the ZIP, hex.
	 * @return string
	 */
	private static function message( $version, $sha256 ) {
		return self::SLUG . "\n" . $version . "\n" . $sha256;
	}

	/**
	 * Answer to WordPress' update check (filter update_plugins_github.com). WordPress compares
	 * the version itself and lists the plugin under updates or as up to date; the latter shows
	 * the switch for automatic updates.
	 *
	 * @param array|false $update      Answer of other plugins on github.com, or false.
	 * @param array       $plugin_data Header of the plugin.
	 * @param string      $plugin_file Plugin file.
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}
		$info = self::info();
		if ( ! $info ) {
			return $update;
		}
		self::seen( $info['version'] );
		return array(
			'id'           => self::REPO,
			'slug'         => self::SLUG,
			'version'      => $info['version'],
			'url'          => self::REPO,
			'package'      => $info['package'],
			'requires'     => isset( $info['requires'] ) ? (string) $info['requires'] : '',
			'requires_php' => isset( $info['requires_php'] ) ? (string) $info['requires_php'] : '',
			'tested'       => isset( $info['tested'] ) ? (string) $info['tested'] : '',
		);
	}

	/**
	 * "View details" on the Plugins page. Always answers for bck-mcp, so WordPress never shows
	 * a plugin of the same name from wordpress.org.
	 *
	 * @param false|object|array $res    Answer so far.
	 * @param string             $action Kind of request.
	 * @param object             $args   Arguments, with slug.
	 * @return false|object|array
	 */
	public static function details( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $res;
		}
		$info = self::info();
		$text = '<p>' . esc_html__( 'Encrypted backups to Google Drive: every night on their own, with a check of every uploaded file, an error mail and a read-only MCP server. One installation can be the hub for several sites.', 'bck-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'Updates come from the releases on GitHub and are installed only when their signature is valid.', 'bck-mcp' ) . '</p>';
		return (object) array(
			'name'          => 'bck-mcp',
			'slug'          => self::SLUG,
			'version'       => $info ? $info['version'] : VERSION,
			'author'        => '<a href="https://grp.solutions">Roger Kirchhoff</a>',
			'homepage'      => self::REPO,
			'requires'      => $info && isset( $info['requires'] ) ? (string) $info['requires'] : '',
			'requires_php'  => $info && isset( $info['requires_php'] ) ? (string) $info['requires_php'] : '',
			'tested'        => $info && isset( $info['tested'] ) ? (string) $info['tested'] : '',
			'last_updated'  => $info && isset( $info['released'] ) ? (string) $info['released'] : '',
			'download_link' => $info ? $info['package'] : '',
			'sections'      => array(
				'description' => $text,
				'changelog'   => self::changelog( $info ),
			),
		);
	}

	/**
	 * The newest entries of CHANGELOG.md, as update.json carries them.
	 *
	 * @param array|null $info Release.
	 * @return string HTML.
	 */
	private static function changelog( $info ) {
		$out = '';
		foreach ( $info && ! empty( $info['changelog'] ) && is_array( $info['changelog'] ) ? $info['changelog'] : array() as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['version'] ) ) {
				continue;
			}
			$out .= '<h4>' . esc_html( $entry['version'] . ( ! empty( $entry['date'] ) ? ' (' . $entry['date'] . ')' : '' ) ) . '</h4><ul>';
			foreach ( isset( $entry['notes'] ) ? (array) $entry['notes'] : array() as $note ) {
				$out .= '<li>' . esc_html( (string) $note ) . '</li>';
			}
			$out .= '</ul>';
		}
		return '' !== $out ? $out : '<p><a href="' . esc_url( self::REPO . '/blob/main/CHANGELOG.md' ) . '">' . esc_html__( 'CHANGELOG.md on GitHub', 'bck-mcp' ) . '</a></p>';
	}

	/**
	 * Before WordPress installs a package of bck-mcp: not while a job runs, and only with the
	 * signed checksum. Downloads the package itself and hands WordPress the checked file.
	 *
	 * @param bool|string|\WP_Error $reply   Answer so far (false = WordPress downloads).
	 * @param string                $package Address of the package.
	 * @param object                $upgrader Upgrader.
	 * @return bool|string|\WP_Error
	 */
	public static function download( $reply, $package, $upgrader = null ) {
		unset( $upgrader );
		if ( false !== $reply || ! is_string( $package ) || 0 !== strpos( $package, self::PACKAGES ) ) {
			return $reply;
		}
		if ( Engine::running() ) {
			return new \WP_Error( 'bck_mcp_busy', __( 'bck-mcp is working on a backup, an upload or a check right now. Please start the update when the job is done.', 'bck-mcp' ) );
		}
		$info = self::info( true );
		if ( ! $info || $info['package'] !== $package ) {
			return new \WP_Error( 'bck_mcp_unsigned', __( 'There is no valid signature for this package. The update is not installed.', 'bck-mcp' ) );
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$hash = hash_file( 'sha256', $file );
		if ( ! is_string( $hash ) || ! hash_equals( $info['sha256'], $hash ) ) {
			wp_delete_file( $file );
			return new \WP_Error( 'bck_mcp_signature', __( 'The downloaded package does not match the signature. The update is not installed.', 'bck-mcp' ) );
		}
		return $file;
	}

	/**
	 * Settings of the automatic updates: the days to wait without a hub (0 or 3), and which
	 * newer version this site has seen since when.
	 *
	 * @return array delay (days), seen (version or ''), since (timestamp or 0).
	 */
	public static function settings() {
		$s     = get_option( self::OPTION, array() );
		$s     = is_array( $s ) ? $s : array();
		$delay = isset( $s['delay'] ) ? (int) $s['delay'] : self::DELAY;
		return array(
			'delay' => in_array( $delay, self::DELAYS, true ) ? $delay : self::DELAY,
			'seen'  => isset( $s['seen'] ) ? (string) $s['seen'] : '',
			'since' => isset( $s['since'] ) ? (int) $s['since'] : 0,
		);
	}

	/**
	 * May WordPress update plugins by itself on this site at all? A constant or a filter can
	 * forbid it for every plugin.
	 *
	 * @return bool
	 */
	public static function auto_possible() {
		return ! function_exists( 'wp_is_auto_update_enabled_for_type' ) || wp_is_auto_update_enabled_for_type( 'plugin' );
	}

	/**
	 * When this site installs a new version.
	 *
	 * @return string days | now | manual (without a hub), hub | manual (on a site of a hub).
	 */
	public static function mode() {
		if ( ! self::auto_enabled() ) {
			return 'manual';
		}
		if ( Hub_Link::get() ) {
			return 'hub';
		}
		return 0 === self::settings()['delay'] ? 'now' : 'days';
	}

	/**
	 * The choices for this site, for the dialog under Settings, Updates.
	 *
	 * @return array List of array( value, title, text, recommended ).
	 */
	public static function modes() {
		$manual = array(
			'value'       => 'manual',
			'title'       => __( 'By hand', 'bck-mcp' ),
			'text'        => __( 'Nothing happens by itself. You update on the Plugins page.', 'bck-mcp' ),
			'recommended' => false,
		);
		if ( ! self::auto_possible() ) {
			return array( $manual );
		}
		if ( Hub_Link::get() ) {
			$manual['text'] = __( 'Nothing happens by itself. You update on the Plugins page or with the button on the hub.', 'bck-mcp' );
			return array(
				array(
					'value'       => 'hub',
					'title'       => __( 'With the hub', 'bck-mcp' ),
					'text'        => __( 'When a new version runs on the hub, this site installs it too. So you decide on the hub when all sites update.', 'bck-mcp' ),
					'recommended' => true,
				),
				$manual,
			);
		}
		return array(
			array(
				'value'       => 'days',
				'title'       => __( 'Automatic, 3 days after release', 'bck-mcp' ),
				'text'        => __( 'So there is time to notice a fault in a new version before it reaches this site.', 'bck-mcp' ),
				'recommended' => true,
			),
			array(
				'value'       => 'now',
				'title'       => __( 'Automatic, at once', 'bck-mcp' ),
				'text'        => __( 'A new version is installed at the next check, within 12 hours.', 'bck-mcp' ),
				'recommended' => false,
			),
			$manual,
		);
	}

	/**
	 * Save the choice: switches the WordPress setting for automatic updates of bck-mcp on or off
	 * and keeps the days for "days" and "now".
	 *
	 * @param string $mode One of the values of modes().
	 * @return string The mode now in force.
	 * @throws \RuntimeException When the choice is not offered on this site.
	 */
	public static function save_mode( $mode ) {
		$mode    = (string) $mode;
		$allowed = wp_list_pluck( self::modes(), 'value' );
		if ( ! in_array( $mode, $allowed, true ) ) {
			throw new \RuntimeException( esc_html__( 'Please choose one of the offered options.', 'bck-mcp' ) );
		}
		if ( 'days' === $mode || 'now' === $mode ) {
			$s          = self::settings();
			$s['delay'] = 'now' === $mode ? 0 : self::DELAY;
			update_option( self::OPTION, $s, false );
		}
		self::set_auto( 'manual' !== $mode );
		return self::mode();
	}

	/**
	 * Switch the WordPress setting "automatic updates" for bck-mcp on or off.
	 *
	 * @param bool $on On.
	 */
	private static function set_auto( $on ) {
		$list = (array) get_site_option( 'auto_update_plugins', array() );
		$file = self::basename();
		$list = array_values( array_diff( $list, array( $file ) ) );
		if ( $on ) {
			$list[] = $file;
		}
		update_site_option( 'auto_update_plugins', $list );
	}

	/**
	 * First activation: on a fresh site (no key, no Google connection) automatic updates are
	 * switched on, so the recommended choice applies. A site that already had bck-mcp keeps
	 * what it had. Runs once; the time is kept in DEFAULTED.
	 */
	public static function first_activation() {
		if ( get_option( self::DEFAULTED ) ) {
			return;
		}
		update_option( self::DEFAULTED, time(), false );
		if ( Keys::active() || Google::is_connected() || ! self::auto_possible() ) {
			return;
		}
		self::set_auto( true );
	}

	/**
	 * The choice in force and what happens next, for the row Updates and the Plugins page.
	 *
	 * @return array title (the choice as a sentence), next (what happens next), manual_newer
	 *               (a newer version waits for an update by hand).
	 */
	public static function summary() {
		$mode = self::mode();
		$link = Hub_Link::get();
		$hubv = $link ? (string) $link['hub_version'] : '';
		switch ( $mode ) {
			case 'hub':
				/* translators: %s: address of the hub, e.g. my-site.com */
				$title = sprintf( __( 'With the hub %s.', 'bck-mcp' ), (string) $link['hub_label'] );
				break;
			case 'now':
				$title = __( 'Automatic, at once.', 'bck-mcp' );
				break;
			case 'days':
				$title = __( 'Automatic, 3 days after release.', 'bck-mcp' );
				break;
			default:
				$title = __( 'By hand.', 'bck-mcp' );
		}
		$info   = self::info();
		$waits  = false;
		$format = _x( 'Y-m-d', 'date format', 'bck-mcp' );
		if ( ! $info ) {
			$next = __( 'GitHub cannot be reached right now, or the newest version there has no valid signature. Which version is the newest is therefore unknown.', 'bck-mcp' );
		} elseif ( version_compare( $info['version'], VERSION, '<' ) ) {
			/* translators: 1: installed version, 2: newest version on GitHub */
			$next = sprintf( __( 'Installed is %1$s, newer than %2$s, the newest version published on GitHub.', 'bck-mcp' ), VERSION, $info['version'] );
		} elseif ( version_compare( $info['version'], VERSION, '=' ) ) {
			$next = 'hub' === $mode && VERSION === $hubv
				/* translators: %s: version, e.g. 0.9.19 */
				? sprintf( __( 'Installed is %s, as on the hub.', 'bck-mcp' ), VERSION )
				/* translators: %s: version, e.g. 0.9.19 */
				: sprintf( __( 'Installed is %s, the newest version.', 'bck-mcp' ), VERSION );
		} else {
			$new = $info['version'];
			$p   = self::pending();
			if ( 'manual' === $mode ) {
				$waits = true;
				/* translators: 1: newest version, 2: installed version */
				$next = sprintf( __( 'Version %1$s is available, installed is %2$s.', 'bck-mcp' ), $new, VERSION );
			} elseif ( 'hub' === $mode && $p && ! $p['hub_ok'] ) {
				/* translators: 1: newest version, 2: version on the hub */
				$next = sprintf( __( 'Version %1$s is out. This site installs it as soon as it runs on the hub (there now: %2$s).', 'bck-mcp' ), $new, '' !== $hubv ? $hubv : _x( 'unknown', 'version', 'bck-mcp' ) );
			} elseif ( 'hub' === $mode ) {
				/* translators: %s: version, e.g. 0.9.19 */
				$next = sprintf( __( 'The hub runs %s. This site installs it within a day.', 'bck-mcp' ), $new );
			} elseif ( 'days' === $mode && $p && time() < $p['from'] ) {
				/* translators: 1: version, 2: date it came out, 3: date it is installed */
				$next = sprintf( __( 'Version %1$s came out on %2$s and is installed on %3$s.', 'bck-mcp' ), $new, wp_date( $format, $p['since'] ), wp_date( $format, $p['from'] ) );
			} else {
				/* translators: %s: version, e.g. 0.9.19 */
				$next = sprintf( __( 'Version %s is installed at the next check, within 12 hours.', 'bck-mcp' ), $new );
			}
		}
		return array(
			'mode'         => $mode,
			'title'        => $title,
			'next'         => $next,
			'manual_newer' => $waits,
		);
	}

	/**
	 * Note when this site first sees a version newer than its own. The waiting time counts from
	 * then; an even newer version starts it again.
	 *
	 * @param string $version Newest version.
	 * @return int Timestamp of the first sight, 0 when the version is not newer.
	 */
	private static function seen( $version ) {
		if ( ! is_string( $version ) || ! version_compare( $version, VERSION, '>' ) ) {
			return 0;
		}
		$s = self::settings();
		if ( $s['seen'] !== $version || ! $s['since'] ) {
			$s['seen']  = $version;
			$s['since'] = time();
			update_option( self::OPTION, $s, false );
		}
		return $s['since'];
	}

	/**
	 * The newer version on GitHub and when WordPress may install it by itself: without a hub
	 * after the days to wait, on a site of a hub once the hub runs this version or a newer one.
	 *
	 * @return array|null version, since, from (timestamps), hub (version on the hub, '' when not
	 *                    known yet, null without a hub), hub_label, hub_ok (the hub releases it);
	 *                    null when there is nothing newer.
	 */
	public static function pending() {
		$info  = self::info();
		$since = $info ? self::seen( $info['version'] ) : 0;
		if ( ! $since ) {
			return null;
		}
		$link = Hub_Link::get();
		$hub  = $link ? (string) $link['hub_version'] : null;
		return array(
			'version'   => $info['version'],
			'since'     => $since,
			'from'      => $link ? $since : $since + self::settings()['delay'] * DAY_IN_SECONDS,
			'hub'       => $hub,
			'hub_label' => $link ? (string) $link['hub_label'] : '',
			'hub_ok'    => null === $hub || ( '' !== $hub && version_compare( $info['version'], $hub, '<=' ) ),
		);
	}

	/**
	 * Are automatic updates switched on for bck-mcp on the Plugins page?
	 *
	 * @return bool
	 */
	public static function auto_enabled() {
		if ( ! self::auto_possible() ) {
			return false;
		}
		return in_array( self::basename(), (array) get_site_option( 'auto_update_plugins', array() ), true );
	}

	/**
	 * Automatic updates of bck-mcp: not while a job runs; on a site of a hub only once the hub
	 * runs the version (no days), otherwise after the days of "days". When GitHub cannot be
	 * asked, the update waits too, except with "now". WordPress also asks with $update = null to draw the switch on the Plugins page;
	 * that question stays unanswered, so the switch stays.
	 *
	 * @param bool|null $update Update automatically.
	 * @param object    $item   Plugin, with the offered version in new_version.
	 * @return bool|null
	 */
	public static function auto( $update, $item ) {
		if ( ! $update || ! is_object( $item ) || ! isset( $item->plugin ) || self::basename() !== $item->plugin ) {
			return $update;
		}
		if ( Engine::running() ) {
			return false;
		}
		if ( 'now' === self::mode() ) {
			return $update;
		}
		$p = self::pending();
		if ( ! $p || ! isset( $item->new_version ) || (string) $item->new_version !== $p['version'] || ! $p['hub_ok'] || time() < $p['from'] ) {
			return false;
		}
		return $update;
	}

	/**
	 * Note below the switch for automatic updates on the Plugins page: the choice and what
	 * happens next, with a link to change it.
	 *
	 * @param string $html        HTML of the column.
	 * @param string $plugin_file Plugin file.
	 * @return string
	 */
	public static function auto_note( $html, $plugin_file ) {
		if ( self::basename() !== $plugin_file || ! self::auto_enabled() ) {
			return $html;
		}
		$sum = self::summary();
		return $html . '<p>' . esc_html( $sum['title'] . ' ' . $sum['next'] ) . ' <a href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-updates' ) ) . '">' . esc_html__( 'Change', 'bck-mcp' ) . '</a></p>';
	}

	/* ------------------------------------------------------------------ */
	/* Updates ordered by the hub                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Version of bck-mcp in the plugin file right now. After an update in the same request the
	 * constant VERSION still names the old one.
	 *
	 * @return string
	 */
	public static function installed_version() {
		$d = get_file_data( BCK_MCP_DIR . 'bck-mcp.php', array( 'Version' => 'Version' ) );
		return isset( $d['Version'] ) ? trim( (string) $d['Version'] ) : '';
	}

	/**
	 * An update the hub ordered: install $version now, or note it when a job is running. The
	 * version must be the newest signed release and newer than the installed one.
	 *
	 * @param string $version Version the hub asks for.
	 * @param string $by      Address of the hub, '' on the hub itself.
	 * @return array status (done | waiting | current), version, from.
	 * @throws \RuntimeException When it cannot be installed; the reason is kept in RESULT.
	 */
	public static function order( $version, $by ) {
		$version = (string) $version;
		$from    = self::installed_version();
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			throw new \RuntimeException( __( 'The hub did not name a valid version.', 'bck-mcp' ) );
		}
		if ( ! version_compare( $version, $from, '>' ) ) {
			return array(
				'status'  => 'current',
				'version' => $from,
				'from'    => $from,
			);
		}
		if ( Engine::running() ) {
			update_option(
				self::WANTED,
				array(
					'version' => $version,
					'time'    => time(),
					'by'      => (string) $by,
				),
				false
			);
			self::note( $version, $from, 'waiting', '', $by );
			return array(
				'status'  => 'waiting',
				'version' => $version,
				'from'    => $from,
			);
		}
		delete_option( self::WANTED );
		try {
			$now = self::install( $version );
		} catch ( \Throwable $e ) {
			self::note( $version, $from, 'failed', $e->getMessage(), $by );
			throw new \RuntimeException( $e->getMessage() );
		}
		self::note( $version, $from, 'done', '', $by );
		return array(
			'status'  => 'done',
			'version' => $now,
			'from'    => $from,
		);
	}

	/**
	 * Every five minutes (WP-Cron and the calls of the cron job or the hub): install an update
	 * the hub ordered while a job was running, once no job runs any more.
	 */
	public static function run_wanted() {
		wp_cache_delete( self::WANTED, 'options' );
		$w = get_option( self::WANTED );
		if ( ! is_array( $w ) || empty( $w['version'] ) ) {
			return;
		}
		$version = (string) $w['version'];
		$by      = isset( $w['by'] ) ? (string) $w['by'] : '';
		$from    = self::installed_version();
		if ( ! version_compare( $version, $from, '>' ) ) {
			delete_option( self::WANTED ); // Installed in the meantime, for example by hand.
			return;
		}
		if ( time() - (int) $w['time'] > self::WAIT_MAX ) {
			delete_option( self::WANTED );
			self::note( $version, $from, 'failed', __( 'A backup or check was still running after 24 hours. The update was not installed. Please start it again on the hub.', 'bck-mcp' ), $by );
			return;
		}
		if ( Engine::running() ) {
			return;
		}
		delete_option( self::WANTED );
		try {
			self::install( $version );
			self::note( $version, $from, 'done', '', $by );
		} catch ( \Throwable $e ) {
			self::note( $version, $from, 'failed', $e->getMessage(), $by );
		}
	}

	/**
	 * Keep the outcome of an update the hub ordered.
	 *
	 * @param string $version Version asked for.
	 * @param string $from    Version before.
	 * @param string $status  done | waiting | failed.
	 * @param string $text    Reason when it failed.
	 * @param string $by      Address of the hub, '' on the hub itself.
	 */
	private static function note( $version, $from, $status, $text, $by ) {
		update_option(
			self::RESULT,
			array(
				'version' => (string) $version,
				'from'    => (string) $from,
				'status'  => (string) $status,
				'text'    => (string) $text,
				'time'    => time(),
				'by'      => (string) $by,
			),
			false
		);
	}

	/**
	 * The last update the hub ordered.
	 *
	 * @return array|null version, from, status (done | waiting | failed), text, time, by.
	 */
	public static function result() {
		wp_cache_delete( self::RESULT, 'options' );
		$r = get_option( self::RESULT );
		if ( ! is_array( $r ) || empty( $r['version'] ) ) {
			return null;
		}
		return array(
			'version' => (string) $r['version'],
			'from'    => isset( $r['from'] ) ? (string) $r['from'] : '',
			'status'  => isset( $r['status'] ) ? (string) $r['status'] : '',
			'text'    => isset( $r['text'] ) ? (string) $r['text'] : '',
			'time'    => isset( $r['time'] ) ? (int) $r['time'] : 0,
			'by'      => isset( $r['by'] ) ? (string) $r['by'] : '',
		);
	}

	/**
	 * Update state for the hub: automatic updates on, days to wait, an order waiting for a job,
	 * the last order.
	 *
	 * @return array auto, mode (see mode()), delay, wanted (version or ''), last (see result()).
	 */
	public static function state() {
		wp_cache_delete( self::WANTED, 'options' );
		$w = get_option( self::WANTED );
		return array(
			'auto'   => self::auto_enabled(),
			'mode'   => self::mode(),
			'delay'  => (int) self::settings()['delay'],
			'wanted' => is_array( $w ) && ! empty( $w['version'] ) ? (string) $w['version'] : '',
			'last'   => self::result(),
		);
	}

	/**
	 * Install the newest signed release now, as the Plugins page does. The package goes through
	 * download() like every update: the signature is checked, the checksum must match. bck-mcp
	 * stays active.
	 *
	 * @param string $version Version that must be the newest release.
	 * @return string Version installed now.
	 * @throws \RuntimeException With the reason when nothing or the wrong version was installed.
	 */
	public static function install( $version ) {
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'bck-mcp is working on a backup, an upload or a check right now. Please start the update when the job is done.', 'bck-mcp' ) );
		}
		$info = self::info( true );
		if ( ! $info ) {
			throw new \RuntimeException( __( 'GitHub cannot be reached right now, or the newest version there has no valid signature. Nothing was installed.', 'bck-mcp' ) );
		}
		if ( $info['version'] !== $version ) {
			/* translators: 1: version on GitHub, e.g. 0.9.14, 2: version asked for */
			throw new \RuntimeException( sprintf( __( 'GitHub offers bck-mcp %1$s, not %2$s. Nothing was installed. Please reload the page of the hub.', 'bck-mcp' ), $info['version'], $version ) );
		}
		foreach ( array( 'file.php', 'plugin.php', 'misc.php', 'class-wp-upgrader.php' ) as $f ) {
			require_once ABSPATH . 'wp-admin/includes/' . $f;
		}
		if ( ! class_exists( '\WP_Ajax_Upgrader_Skin' ) && file_exists( ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
		}
		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'bck_mcp_update' ) ) {
			throw new \RuntimeException( __( 'WordPress may not install updates on this site (DISALLOW_FILE_MODS in wp-config.php). Please update bck-mcp there by hand.', 'bck-mcp' ) );
		}
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		ignore_user_abort( true );

		// The upgrader takes the package from the list of available updates. Put the signed
		// release there, so it does not depend on when WordPress last checked.
		$file    = self::basename();
		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) ) {
			$current = new \stdClass();
		}
		if ( ! isset( $current->response ) || ! is_array( $current->response ) ) {
			$current->response = array();
		}
		$current->response[ $file ] = (object) array(
			'id'           => self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => $file,
			'new_version'  => $info['version'],
			'url'          => self::REPO,
			'package'      => $info['package'],
			'requires'     => isset( $info['requires'] ) ? (string) $info['requires'] : '',
			'requires_php' => isset( $info['requires_php'] ) ? (string) $info['requires_php'] : '',
			'tested'       => isset( $info['tested'] ) ? (string) $info['tested'] : '',
		);
		set_site_transient( 'update_plugins', $current );

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( array( $file ) );

		$why = '';
		if ( is_wp_error( $skin->result ) ) {
			$why = $skin->result->get_error_message();
		} elseif ( $skin->get_errors()->has_errors() ) {
			$why = (string) $skin->get_error_messages();
		} elseif ( false === $result ) {
			global $wp_filesystem;
			$why = __( 'WordPress cannot write to the plugin folder.', 'bck-mcp' );
			if ( $wp_filesystem instanceof \WP_Filesystem_Base && is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() ) {
				$why = $wp_filesystem->errors->get_error_message();
			}
		}
		$now = self::installed_version();
		if ( $now !== $version ) {
			if ( '' === $why ) {
				/* translators: %s: version that runs, e.g. 0.9.13 */
				$why = sprintf( __( 'WordPress did not finish the update. bck-mcp %s is still installed.', 'bck-mcp' ), $now );
			}
			/* translators: %s: reason */
			throw new \RuntimeException( sprintf( __( 'Update not installed: %s', 'bck-mcp' ), rtrim( wp_strip_all_tags( $why ), '.' ) . '.' ) );
		}
		self::forget();
		return $now;
	}

	/**
	 * After an update the next check asks GitHub again.
	 */
	public static function forget() {
		delete_site_transient( self::CACHE );
	}
}

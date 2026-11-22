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

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), 10, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'forget' ) );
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
	 * Automatic updates skip bck-mcp while a job runs.
	 *
	 * @param bool|null $update Update automatically.
	 * @param object    $item   Plugin.
	 * @return bool|null
	 */
	public static function auto( $update, $item ) {
		if ( is_object( $item ) && isset( $item->plugin ) && self::basename() === $item->plugin && Engine::running() ) {
			return false;
		}
		return $update;
	}

	/**
	 * After an update the next check asks GitHub again.
	 */
	public static function forget() {
		delete_site_transient( self::CACHE );
	}
}

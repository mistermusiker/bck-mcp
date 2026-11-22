<?php
/**
 * bck-mcp - one-time conversion of stored data to the current schema.
 *
 * Updates arrive through the updater or a manual upload, neither of which fires the activation
 * hook, and cron and the /tick route run outside the admin. So the conversion runs as soon as
 * the plugin is loaded, once per step, guarded by the option bck_mcp_schema and a short lock.
 * Both steps arrived in the 0.7 series.
 *
 * Schema 2 renamed every stored key to English. Kept and converted: Google connection,
 * schedule, crontab state, hub settings, linked sites, the link to a hub and the MCP access
 * tokens. Reset: jobs, runs, caches, results and the backups in the working folder (backups
 * made before schema 2 are not read any more).
 *
 * Schema 3 gave the key formats new labels. Stored secrets (Google tokens, hub secrets) are
 * encrypted again with the new label. Keys made with the old labels are dropped, because their
 * key lines no longer match the checksum, so the site needs a new key. The Drive folder is
 * forgotten, so the next upload creates bck-mcp/<site>.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Conversion of stored data.
 */
class Upgrade {

	const SCHEMA = 3;
	const OPTION = 'bck_mcp_schema';
	const LOCK   = 'bck_mcp_schema_lock';

	/**
	 * Options that are emptied: state, caches, results and history.
	 */
	const RESET = array(
		'bck_mcp_job',
		'bck_mcp_lock',
		'bck_mcp_engine_token',
		'bck_mcp_test_kill',
		'bck_mcp_cancel',
		'bck_mcp_runs',
		'bck_mcp_verify_result',
		'bck_mcp_download',
		'bck_mcp_drive',
		'bck_mcp_drive_check',
		'bck_mcp_schedule_state',
		'bck_mcp_ticks',
		'bck_mcp_tick_claim',
		'bck_mcp_selftest_results',
		'bck_mcp_hub_pairs',
		'bck_mcp_hub_nonces',
		'bck_mcp_hub_lock',
		'bck_mcp_hub_wake',
		'bck_mcp_mcp_log',
		'bck_mcp_migrated',
		'bck_mcp_drive_move',
	);

	/**
	 * Label of the key of stored secrets before schema 3.
	 */
	const OLD_SECRETS_LABEL = 'sebk-secrets|';

	/**
	 * Transients that are dropped.
	 */
	const TRANSIENTS = array( 'bck_mcp_upload_probe', 'bck_mcp_big_probe', 'bck_mcp_chain', 'bck_mcp_limit', 'bck_mcp_setup_redirect' );

	/**
	 * Run the conversion if the stored data is older than the code.
	 */
	public static function maybe_run() {
		if ( (int) get_option( self::OPTION, 0 ) >= self::SCHEMA ) {
			return;
		}
		if ( ! self::has_data() ) {
			update_option( self::OPTION, self::SCHEMA, true );
			return;
		}
		// Only one request converts; a lock older than five minutes counts as left over.
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && time() - $lock < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		if ( $lock ) {
			delete_option( self::LOCK );
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return;
		}
		try {
			if ( (int) get_option( self::OPTION, 0 ) < 2 ) {
				self::to_schema_2();
				update_option( self::OPTION, 2, true );
			}
			self::to_schema_3();
			update_option( self::OPTION, 3, true );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Was bck-mcp used on this site before (any stored setting)?
	 *
	 * @return bool
	 */
	private static function has_data() {
		foreach ( array( 'bck_mcp_workdir', 'bck_mcp_keys', 'bck_mcp_google', 'bck_mcp_schedule', 'bck_mcp_hub_link', 'bck_mcp_hub' ) as $name ) {
			if ( false !== get_option( $name, false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Schema 2: English keys and values, clean start for backups.
	 */
	private static function to_schema_2() {
		$state = get_option( 'bck_mcp_schedule_state', array() );

		self::convert( 'bck_mcp_schedule', array( __CLASS__, 'schedule' ) );
		self::convert( 'bck_mcp_crontab', array( __CLASS__, 'crontab' ) );
		self::convert( 'bck_mcp_google', array( __CLASS__, 'google' ) );
		self::convert( 'bck_mcp_mcp', array( __CLASS__, 'mcp' ) );
		self::convert( 'bck_mcp_hub', array( __CLASS__, 'hub' ) );
		self::convert( 'bck_mcp_hub_link', array( __CLASS__, 'hub_link' ) );
		$ids = get_option( 'bck_mcp_hub_sites', array() );
		foreach ( array_merge( array( 'self' ), is_array( $ids ) ? $ids : array() ) as $id ) {
			if ( is_string( $id ) && preg_match( '/^[a-z0-9]{1,32}$/', $id ) ) {
				self::convert( 'bck_mcp_hub_site_' . $id, array( __CLASS__, 'hub_site' ) );
			}
		}

		foreach ( self::RESET as $name ) {
			delete_option( $name );
		}
		foreach ( self::TRANSIENTS as $name ) {
			delete_transient( $name );
		}
		delete_site_transient( 'bck_mcp_update' );

		// Keep the night that is already done, so the update does not start a backup by day, and
		// the time of the last complete upload, so the 26-hour warning does not fire at once.
		if ( is_array( $state ) && ( ! empty( $state['slot'] ) || ! empty( $state['letzter_erfolg'] ) ) ) {
			update_option(
				'bck_mcp_schedule_state',
				array(
					'slot'         => isset( $state['slot'] ) ? (string) $state['slot'] : '',
					'done'         => ! empty( $state['erledigt'] ),
					'last_success' => isset( $state['letzter_erfolg'] ) ? (int) $state['letzter_erfolg'] : 0,
				),
				false
			);
		}

		self::clear_workdir();
	}

	/**
	 * Schema 3: new labels of the key formats, new Drive folder.
	 */
	private static function to_schema_3() {
		self::convert( 'bck_mcp_google', array( __CLASS__, 'google_labels' ) );
		self::convert( 'bck_mcp_hub_link', array( __CLASS__, 'reseal_secret' ) );
		$ids = get_option( 'bck_mcp_hub_sites', array() );
		foreach ( array_merge( array( 'self' ), is_array( $ids ) ? $ids : array() ) as $id ) {
			if ( is_string( $id ) && preg_match( '/^[a-z0-9]{1,32}$/', $id ) ) {
				self::convert( 'bck_mcp_hub_site_' . $id, array( __CLASS__, 'reseal_secret' ) );
			}
		}
		self::convert( 'bck_mcp_keys', array( __CLASS__, 'keys_labels' ) );
	}

	/**
	 * Read an option, convert it, write it back (only if it exists).
	 *
	 * @param string   $name    Option.
	 * @param callable $convert Conversion of the stored array.
	 */
	private static function convert( $name, $convert ) {
		$old = get_option( $name, null );
		if ( ! is_array( $old ) ) {
			return;
		}
		update_option( $name, call_user_func( $convert, $old ), false );
	}

	/**
	 * Take the value of the first key that exists.
	 *
	 * @param array $a        Array.
	 * @param array $keys     Keys, new name first.
	 * @param mixed $fallback Value if none exists.
	 * @return mixed
	 */
	private static function pick( $a, $keys, $fallback ) {
		foreach ( $keys as $k ) {
			if ( array_key_exists( $k, $a ) ) {
				return $a[ $k ];
			}
		}
		return $fallback;
	}

	/**
	 * Schedule settings.
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function schedule( $o ) {
		$von    = self::pick( $o, array( 'set_by', 'von' ), array() );
		$set_by = array();
		if ( is_array( $von ) && ! empty( $von['wann'] ) ) {
			$set_by = array(
				'label'         => isset( $von['label'] ) ? (string) $von['label'] : '',
				'time'          => (int) $von['wann'],
				'change'        => isset( $von['was'] ) && 'zeit' === $von['was'] ? 'time' : 'enabled',
				'previous_time' => isset( $von['vorher'] ) ? (string) $von['vorher'] : '',
			);
		} elseif ( is_array( $von ) && ! empty( $von['time'] ) ) {
			$set_by = $von;
		}
		return array(
			'enabled' => (int) self::pick( $o, array( 'enabled', 'aktiv' ), 0 ) ? 1 : 0,
			'time'    => (string) self::pick( $o, array( 'time', 'zeit' ), '01:00' ),
			'mail'    => (string) self::pick( $o, array( 'mail' ), '' ),
			'since'   => (int) self::pick( $o, array( 'since', 'seit' ), 0 ),
			'set_by'  => $set_by,
		);
	}

	/**
	 * Crontab state ("on" becomes "enabled"; the old error text is German, so it goes).
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function crontab( $o ) {
		$o['enabled'] = (int) self::pick( $o, array( 'enabled', 'on' ), 0 ) ? 1 : 0;
		unset( $o['on'] );
		$o['error'] = '';
		return $o;
	}

	/**
	 * Encrypt a stored secret again with the current label.
	 *
	 * @param mixed $stored Stored form.
	 * @return string Stored form with the current label, '' if it cannot be read.
	 */
	private static function reseal( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		$plain = Secrets::decrypt( $stored ); // Already converted by an interrupted run.
		if ( '' === $plain ) {
			$plain = Secrets::decrypt( $stored, self::OLD_SECRETS_LABEL );
		}
		return '' === $plain ? '' : Secrets::encrypt( $plain );
	}

	/**
	 * Google connection (schema 3): tokens encrypted again, a new folder bck-mcp/<site> on the
	 * next upload (the old folder keeps only backups that are not read any more).
	 *
	 * @param array $o Settings.
	 * @return array
	 */
	public static function google_labels( $o ) {
		foreach ( array( 'refresh_token', 'access_token' ) as $k ) {
			if ( isset( $o[ $k ] ) ) {
				$o[ $k ] = self::reseal( $o[ $k ] );
			}
		}
		if ( '' === (string) ( isset( $o['refresh_token'] ) ? $o['refresh_token'] : '' ) ) {
			$o['access_token'] = '';
		}
		$o['folder_id']   = '';
		$o['folder_name'] = '';
		$o['root_id']     = '';
		$o['api_ok']      = null;
		$o['last_error']  = '';
		return $o;
	}

	/**
	 * Link to a hub or a linked site on the hub (schema 3): secret encrypted again.
	 *
	 * @param array $o Record.
	 * @return array
	 */
	public static function reseal_secret( $o ) {
		if ( isset( $o['secret'] ) ) {
			$o['secret'] = self::reseal( $o['secret'] );
		}
		return $o;
	}

	/**
	 * Keys (schema 3): keep only keys whose ID matches the current label, that is keys made
	 * with the new labels. Older key lines fail the new checksum and cannot be used any more.
	 *
	 * @param array $o Key data.
	 * @return array
	 */
	public static function keys_labels( $o ) {
		$list = isset( $o['list'] ) && is_array( $o['list'] ) ? $o['list'] : array();
		foreach ( $list as $fp => $k ) {
			$pk = is_array( $k ) && isset( $k['pk'] ) ? base64_decode( (string) $k['pk'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $pk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $pk ) || Keys::fingerprint( $pk ) !== (string) $fp ) {
				unset( $list[ $fp ] );
			}
		}
		$o['list'] = $list;
		foreach ( array( 'active', 'pending' ) as $k ) {
			if ( ! isset( $o[ $k ] ) || ! isset( $list[ (string) $o[ $k ] ] ) ) {
				$o[ $k ] = '';
			}
		}
		return $o;
	}

	/**
	 * Google connection (schema 2): keep the connection, drop the SE Backup layout and old
	 * results.
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function google( $o ) {
		unset( $o['layout'], $o['legacy_id'] );
		$o['probe']      = array();
		$o['big_probe']  = array();
		$o['api_ok']     = null;
		$o['last_error'] = '';
		return $o;
	}

	/**
	 * MCP server: "aktiv" becomes "enabled", "keys" becomes "tokens". The single-token shape of
	 * 0.2.1 means no access.
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function mcp( $o ) {
		if ( isset( $o['hash'] ) && ! isset( $o['keys'] ) && ! isset( $o['tokens'] ) ) {
			return array(
				'enabled' => true,
				'tokens'  => array(),
			);
		}
		$tokens = self::pick( $o, array( 'tokens', 'keys' ), array() );
		return array(
			'enabled' => (bool) self::pick( $o, array( 'enabled', 'aktiv' ), true ),
			'tokens'  => is_array( $tokens ) ? $tokens : array(),
		);
	}

	/**
	 * Hub settings: "on" becomes "enabled".
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function hub( $o ) {
		$o['enabled'] = (int) self::pick( $o, array( 'enabled', 'on' ), 0 ) ? 1 : 0;
		unset( $o['on'] );
		return $o;
	}

	/**
	 * Link of this site to a hub: the right "plan" becomes "schedule" (links from before 0.6.0
	 * had none and got it with "start").
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function hub_link( $o ) {
		$start         = (int) self::pick( $o, array( 'start' ), 1 ) ? 1 : 0;
		$o['schedule'] = (int) self::pick( $o, array( 'schedule', 'plan' ), $start ) ? 1 : 0;
		unset( $o['plan'] );
		return $o;
	}

	/**
	 * A linked site on the hub: right "plan" becomes "schedule", the address of its hub route
	 * ends in /hub, and everything it reported before is asked again.
	 *
	 * @param array $o Old.
	 * @return array
	 */
	public static function hub_site( $o ) {
		$start         = (int) self::pick( $o, array( 'start' ), 0 ) ? 1 : 0;
		$o['schedule'] = (int) self::pick( $o, array( 'schedule', 'plan' ), $start ) ? 1 : 0;
		unset( $o['plan'] );
		if ( ! empty( $o['endpoint'] ) && is_string( $o['endpoint'] ) ) {
			$o['endpoint'] = preg_replace( '#/bck-mcp/v1/zentrale(?=$|[?&])#', '/bck-mcp/v1/hub', $o['endpoint'] );
		}
		$o['status']   = null;
		$o['drive']    = array();
		$o['mails']    = array();
		$o['last_try'] = 0;
		return $o;
	}

	/**
	 * Empty the backups and the unfinished work in the working folder; its README is written
	 * again by Workdir (new README version).
	 */
	private static function clear_workdir() {
		$name = get_option( 'bck_mcp_workdir', '' );
		if ( ! is_string( $name ) || ! preg_match( '/^bck-mcp-[a-f0-9]{16}$/', $name ) ) {
			return;
		}
		$uploads = wp_upload_dir( null, false );
		foreach ( array( WP_CONTENT_DIR, $uploads['basedir'] ) as $parent ) {
			$base = untrailingslashit( (string) $parent ) . '/' . $name;
			if ( ! is_dir( $base ) ) {
				continue;
			}
			foreach ( array( 'backups', 'in-progress', 'diagnostics' ) as $sub ) {
				self::remove_tree( $base . '/' . $sub, $base );
			}
		}
	}

	/**
	 * Delete a folder with everything in it, but only inside $root.
	 *
	 * @param string $dir  Folder.
	 * @param string $root Folder it must lie in.
	 */
	private static function remove_tree( $dir, $root ) {
		$real = realpath( $dir );
		$top  = realpath( $root );
		if ( ! $real || ! $top || 0 !== strpos( $real, $top . DIRECTORY_SEPARATOR ) || ! is_dir( $real ) || is_link( $real ) ) {
			return;
		}
		$items = scandir( $real );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $real . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::remove_tree( $path, $root );
			} else {
				wp_delete_file( $path );
			}
		}
		@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

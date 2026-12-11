<?php
/**
 * Link to a hub, the site side.
 *
 * A hub is another bck-mcp installation that shows the backups of several sites on one page.
 * This site can belong to one hub at a time; the hub may look and, if allowed here, start a
 * backup, switch the schedule on and set its time, or update bck-mcp to the newest signed release
 * from GitHub. It can never delete, restore, change other settings, install other software or
 * see the key line.
 *
 * - GET /bck-mcp/v1/hub/hello (public): tells a hub that bck-mcp runs here, its version, whether
 *   Google Drive is connected and where the settings page is. Nothing secret.
 * - POST /bck-mcp/v1/hub (signed): requests of the linked hub. Actions: status, start,
 *   set_schedule, update (since UPDATE_SINCE), forget. Every request carries the protocol
 *   version, time, a one-time nonce and an HMAC-SHA256 over the body with the secret this site
 *   created when it was linked. Another protocol version, older than 5 minutes or seen before:
 *   refused. At most three starts a day.
 * - Linking happens on the settings page after the user confirms (Admin_Hub). The site creates
 *   the secret and hands it to the hub, which identified itself with a one-time code.
 * - Shared key: the hub passes its public key; this site adopts it when linking. A later key
 *   change of the hub arrives with the next request and waits here for confirmation, so a hub
 *   that was taken over cannot slip in a foreign key unnoticed.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Link of this site to a hub.
 */
class Hub_Link {

	const OPTION    = 'bck_mcp_hub_link';
	const NONCES    = 'bck_mcp_hub_nonces';
	const LEFT      = 'bck_mcp_hub_left'; // Note that the hub removed this site: hub_label, time.
	const NS        = 'bck-mcp/v1';
	const MAX_SKEW  = 300;
	const START_MAX = 3;
	const MIN_PEER  = '0.7.0';
	const PROTOCOL  = 2; // Version of the signed request envelope ("v").
	const UPDATE_SINCE = '0.9.13'; // First version that understands the action "update".
	const MOVED_SINCE  = '0.9.21'; // First hub that takes a new address of a site over.

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/hub/hello',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_hello' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/hub',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_request' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers shared with the hub                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Base64 without padding, URL-safe.
	 *
	 * @param string $bin Binary.
	 * @return string
	 */
	public static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Hash of a Google account, to tell whether two sites store in the same account without
	 * handing out the address.
	 *
	 * @param string $email Address.
	 * @return string
	 */
	public static function account_hash( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return '' === $email ? '' : hash( 'sha256', 'bck-hub|' . $email );
	}

	/**
	 * Address in a comparable form: host and path, lower case, without scheme and final slash.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function plain( $url ) {
		$url = strtolower( trim( (string) $url ) );
		$url = preg_replace( '#^https?://#', '', $url );
		$url = preg_replace( '#^www\.#', '', (string) $url );
		return rtrim( (string) $url, '/' );
	}

	/**
	 * Two addresses mean the same site.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 * @return bool
	 */
	public static function same( $a, $b ) {
		return '' !== self::plain( $a ) && self::plain( $a ) === self::plain( $b );
	}

	/**
	 * Address of a REST route on another site. Works with and without pretty permalinks.
	 *
	 * @param string $home  Home address of the site.
	 * @param string $route Route, e.g. /bck-mcp/v1/hub/pair.
	 * @return string
	 */
	public static function rest_at( $home, $route ) {
		return trailingslashit( (string) $home ) . '?rest_route=' . $route;
	}

	/**
	 * Address of this site as people read it: host and path, e.g. example.com/blog.
	 * (Google::site_label() is the folder name in Drive, example.com-blog.)
	 *
	 * @return string
	 */
	public static function label() {
		$p    = wp_parse_url( home_url() );
		$host = isset( $p['host'] ) ? strtolower( (string) $p['host'] ) : Google::site_label();
		$path = isset( $p['path'] ) ? rtrim( (string) $p['path'], '/' ) : '';
		return $host . $path;
	}

	/**
	 * Name of this site for the dialogs.
	 *
	 * @return string
	 */
	public static function site_name() {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Error answer.
	 *
	 * @param string $code   Short code.
	 * @param string $text   Message (translated, in the language of the answering site).
	 * @param int    $status HTTP status.
	 * @return \WP_REST_Response
	 */
	public static function deny( $code, $text, $status ) {
		return new \WP_REST_Response(
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => $text,
			),
			$status
		);
	}

	/* ------------------------------------------------------------------ */
	/* Stored link                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * The link of this site, null when it belongs to no hub.
	 *
	 * @return array|null hub_home, hub_label, hub_name, secret (encrypted), start (may start
	 *                    backups), schedule (may switch the schedule on and set its time, never
	 *                    off), update (may update bck-mcp; 0 for links made before 0.9.13), since,
	 *                    seen (last request), starts (times), offer (new key of the hub),
	 *                    hub_version (bck-mcp on the hub, as of its last request).
	 */
	public static function get() {
		$l = get_option( self::OPTION, array() );
		if ( ! is_array( $l ) || empty( $l['hub_home'] ) ) {
			return null;
		}
		return array_merge(
			array(
				'hub_home'    => '',
				'hub_label'   => '',
				'hub_name'    => '',
				'secret'      => '',
				'start'       => 1,
				'schedule'    => 1,
				'update'      => 0,
				'since'       => 0,
				'seen'        => 0,
				'starts'      => array(),
				'offer'       => null,
				'hub_version' => '',
			),
			$l
		);
	}

	/**
	 * Save the link.
	 *
	 * @param array $l Link.
	 */
	private static function put( $l ) {
		update_option( self::OPTION, $l, false );
	}

	/**
	 * Remove the link. The hub gets "not linked" on its next request.
	 */
	public static function unlink() {
		delete_option( self::OPTION );
		delete_option( self::NONCES );
	}

	/**
	 * The note that the hub removed this site. It stays until it is hidden on a page of the
	 * plugin or the site is connected again.
	 *
	 * @return array|null hub_label, time; null without a note or while the site belongs to a hub.
	 */
	public static function left() {
		$n = get_option( self::LEFT, array() );
		if ( ! is_array( $n ) || empty( $n['time'] ) || self::get() ) {
			return null;
		}
		return array(
			'hub_label' => isset( $n['hub_label'] ) ? (string) $n['hub_label'] : '',
			'time'      => (int) $n['time'],
		);
	}

	/**
	 * Drop the note that the hub removed this site.
	 */
	public static function forget_left() {
		delete_option( self::LEFT );
	}

	/**
	 * What the hub may do here besides looking.
	 *
	 * @param bool $start    Start backups.
	 * @param bool $schedule Switch the schedule on and set its time.
	 * @param bool $update   Update bck-mcp to the newest signed release.
	 * @throws \RuntimeException Without a link.
	 */
	public static function set_rights( $start, $schedule, $update = false ) {
		$l = self::get();
		if ( ! $l ) {
			throw new \RuntimeException( __( 'This site is not connected to a hub.', 'bck-mcp' ) );
		}
		$l['start']    = $start ? 1 : 0;
		$l['schedule'] = $schedule ? 1 : 0;
		$l['update']   = $update ? 1 : 0;
		self::put( $l );
	}

	/**
	 * Starts by the hub today.
	 *
	 * @return int
	 */
	public static function starts_today() {
		$l = self::get();
		if ( ! $l ) {
			return 0;
		}
		$today = wp_date( 'Y-m-d' );
		$n     = 0;
		foreach ( (array) $l['starts'] as $t ) {
			$n += wp_date( 'Y-m-d', (int) $t ) === $today ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Take over the new key the hub announced.
	 *
	 * @return array fp, changed.
	 * @throws \RuntimeException Without a waiting key.
	 */
	public static function adopt_offer() {
		$l = self::get();
		if ( ! $l || empty( $l['offer'] ) || ! is_array( $l['offer'] ) ) {
			throw new \RuntimeException( __( 'No new key from the hub is waiting.', 'bck-mcp' ) );
		}
		$o  = $l['offer'];
		$pk = base64_decode( (string) $o['pk'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $pk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $pk ) ) {
			throw new \RuntimeException( __( 'The announced key is damaged. In the hub, click “Ask again” for this site.', 'bck-mcp' ) );
		}
		$r          = Keys::adopt( $pk, (int) $o['created'], (int) $o['verified'], (string) $l['hub_label'] );
		$l['offer'] = null;
		self::put( $l );
		return $r;
	}

	/* ------------------------------------------------------------------ */
	/* Public hello                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * What a hub needs to know before it offers the link.
	 *
	 * @return array
	 */
	public static function rest_hello() {
		$g = Google::settings();
		return array(
			'plugin'   => 'bck-mcp',
			'version'  => VERSION,
			'home'     => home_url(),
			'label'    => self::label(),
			'name'     => self::site_name(),
			'endpoint' => rest_url( self::NS . '/hub' ),
			'admin'    => admin_url( 'admin.php?page=' . Admin_Settings::SLUG ),
			'google'   => Google::is_connected(),
			'account'  => self::account_hash( (string) $g['email'] ),
			'hub'      => Hub::enabled(),
			'linked'   => null !== self::get(),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Signed requests of the hub                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * A request of the linked hub.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_REST_Response
	 */
	public static function rest_request( $request ) {
		$link = self::get();
		if ( ! $link ) {
			return self::deny( 'not_linked', __( 'This site is not connected to a hub.', 'bck-mcp' ), 403 );
		}
		$secret = Secrets::decrypt( (string) $link['secret'] );
		$body   = (string) $request->get_body();
		$sig    = strtolower( trim( (string) $request->get_header( 'x_bck_signature' ) ) );
		if ( '' === $secret || '' === $sig || ! hash_equals( hash_hmac( 'sha256', $body, $secret ), $sig ) ) {
			return self::deny( 'bad_signature', __( 'The request is not signed by the connected hub.', 'bck-mcp' ), 403 );
		}
		$msg = json_decode( $body, true );
		if ( ! is_array( $msg ) || ! isset( $msg['action'], $msg['ts'], $msg['nonce'] ) ) {
			return self::deny( 'bad_request', __( 'The request is incomplete.', 'bck-mcp' ), 400 );
		}
		if ( ! isset( $msg['v'] ) || self::PROTOCOL !== (int) $msg['v'] ) {
			/* translators: %s: version number, e.g. 0.7.0 */
			return self::deny( 'bad_version', sprintf( __( 'Please update bck-mcp on the hub to %s or newer.', 'bck-mcp' ), self::MIN_PEER ), 400 );
		}
		if ( abs( time() - (int) $msg['ts'] ) > self::MAX_SKEW ) {
			return self::deny( 'stale', __( 'The request is older than 5 minutes. Are the clocks of both servers right?', 'bck-mcp' ), 403 );
		}
		if ( ! self::fresh_nonce( (string) $msg['nonce'] ) ) {
			return self::deny( 'replay', __( 'This request was already received once.', 'bck-mcp' ), 403 );
		}
		$args = isset( $msg['args'] ) && is_array( $msg['args'] ) ? $msg['args'] : array();
		$hub  = isset( $msg['hub'] ) && is_array( $msg['hub'] ) ? $msg['hub'] : array();

		$link['seen'] = time();
		self::note_hub( $link, $hub );
		self::put( $link );

		try {
			switch ( (string) $msg['action'] ) {
				case 'status':
					return array(
						'ok'     => true,
						'status' => self::payload(),
					);
				case 'start':
					return array(
						'ok'     => true,
						'result' => self::start( isset( $args['kind'] ) ? (string) $args['kind'] : 'daily', false ),
					);
				case 'set_schedule':
					return array(
						'ok'     => true,
						'result' => self::schedule_from_hub( isset( $args['time'] ) ? (string) $args['time'] : '' ),
					);
				case 'update':
					return array(
						'ok'     => true,
						'result' => self::update_from_hub( isset( $args['version'] ) ? (string) $args['version'] : '' ),
					);
				case 'forget':
					update_option(
						self::LEFT,
						array(
							'hub_label' => (string) $link['hub_label'],
							'time'      => time(),
						),
						false
					);
					self::unlink();
					return array( 'ok' => true );
			}
		} catch ( \Throwable $e ) {
			return self::deny( 'failed', $e->getMessage(), 409 );
		}
		return self::deny( 'unknown', __( 'The site does not know this request. Is bck-mcp up to date there?', 'bck-mcp' ), 400 );
	}

	/**
	 * A nonce not seen in the last 10 minutes.
	 *
	 * @param string $nonce Nonce.
	 * @return bool
	 */
	public static function fresh_nonce( $nonce ) {
		if ( ! preg_match( '/^[a-f0-9]{16,64}$/', $nonce ) ) {
			return false;
		}
		$seen = get_option( self::NONCES, array() );
		$seen = is_array( $seen ) ? $seen : array();
		$now  = time();
		foreach ( $seen as $n => $t ) {
			if ( $now - (int) $t > 2 * self::MAX_SKEW ) {
				unset( $seen[ $n ] );
			}
		}
		if ( isset( $seen[ $nonce ] ) ) {
			return false;
		}
		$seen[ $nonce ] = $now;
		update_option( self::NONCES, $seen, false );
		return true;
	}

	/**
	 * Take name, version and key of the hub from a request. A key other than the active one
	 * waits as an offer for the confirmation on this site. The version decides which updates
	 * this site may install by itself (Updater::pending()).
	 *
	 * @param array $link Link (changed in place).
	 * @param array $hub  Data of the hub.
	 */
	private static function note_hub( &$link, $hub ) {
		if ( isset( $hub['label'] ) && '' !== (string) $hub['label'] ) {
			$link['hub_label'] = sanitize_text_field( (string) $hub['label'] );
		}
		if ( isset( $hub['version'] ) && preg_match( '/^\d+\.\d+\.\d+$/', (string) $hub['version'] ) ) {
			$link['hub_version'] = (string) $hub['version'];
		}
		$k  = isset( $hub['key'] ) && is_array( $hub['key'] ) ? $hub['key'] : array();
		$pk = isset( $k['pk'] ) ? base64_decode( (string) $k['pk'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $pk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $pk ) ) {
			return;
		}
		$fp     = Keys::fingerprint( $pk );
		$active = Keys::active();
		if ( $active && $active['fp'] === $fp ) {
			$link['offer'] = null;
			return;
		}
		$link['offer'] = array(
			'fp'       => $fp,
			'pk'       => base64_encode( $pk ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'created'  => isset( $k['created'] ) ? (int) $k['created'] : 0,
			'verified' => isset( $k['verified'] ) ? (int) $k['verified'] : 0,
		);
	}

	/**
	 * Number of backups on the server that are not yet in Google Drive.
	 *
	 * @return int
	 */
	private static function pending_count() {
		try {
			return count( Upload_Job::pending() );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Status of this site for the hub: the same kind of facts the MCP server hands out (times,
	 * sizes, checksums, error texts), never content, file lists or access data.
	 *
	 * @return array
	 */
	public static function payload() {
		$s    = Schedule::settings();
		$st   = Schedule::state();
		$next = Schedule::next_run();
		$job  = Engine::status();
		$key  = Keys::active();
		$g    = Google::settings();
		$link = self::get();

		$runs = array();
		foreach ( Runs::latest( 10 ) as $r ) {
			$runs[] = array(
				'start'   => (int) $r['start'],
				'end'     => (int) $r['end'],
				'trigger' => (string) $r['trigger'],
				'kind'    => (string) $r['kind'],
				'attempt' => (int) $r['attempt'],
				'status'  => (string) $r['status'],
				'error'   => (string) $r['error'],
			);
		}

		$backups = array();
		$n       = 0;
		foreach ( array_reverse( Upload_Job::index(), true ) as $id => $rec ) {
			if ( $n >= 14 ) {
				break;
			}
			$b = array(
				'id'           => (string) $id,
				'kind'         => isset( $rec['kind'] ) ? (string) $rec['kind'] : '',
				'time'         => isset( $rec['time'] ) ? (int) $rec['time'] : 0,
				'bytes'        => isset( $rec['bytes'] ) ? (int) $rec['bytes'] : 0,
				'folder_id'    => isset( $rec['folder_id'] ) ? (string) $rec['folder_id'] : '',
				'check_status' => isset( $rec['check']['status'] ) ? (string) $rec['check']['status'] : 'ok',
			);
			if ( $n < 3 ) {
				$b['parts'] = array();
				foreach ( isset( $rec['parts'] ) ? (array) $rec['parts'] : array() as $t ) {
					$b['parts'][] = array(
						'name' => (string) $t['name'],
						'size' => (int) $t['size'],
						'md5'  => strtolower( (string) $t['md5'] ),
					);
				}
			}
			$backups[] = $b;
			++$n;
		}

		$problems = array();
		foreach ( Schedule::problems() as $p ) {
			$problems[] = is_array( $p ) ? (string) $p['text'] : (string) $p;
		}

		return array(
			'site'            => array(
				'label'       => self::label(),
				'home'        => home_url(),
				'name'        => self::site_name(),
				'version'     => VERSION,
				'time'        => time(),
				'backups_url' => admin_url( 'admin.php?page=' . Admin_Backup::SLUG ),
			),
			'schedule'        => array(
				'enabled'      => (bool) $s['enabled'],
				'time'         => (string) $s['time'],
				'since'        => (int) $s['since'],
				'next_run'     => $next ? (int) $next['time'] : 0,
				'next_kind'    => $next ? (string) $next['kind'] : '',
				'slot'         => (string) $st['slot'],
				'attempt'      => (int) $st['attempt'],
				'last_success' => (int) $st['last_success'],
			),
			'running_job'     => 'running' === $job['status'] ? array(
				'type'    => (string) $job['type'],
				'text'    => (string) $job['text'],
				'started' => (int) $job['started'],
			) : null,
			'runs'            => $runs,
			'key'             => $key ? array(
				'fp'       => $key['fp'],
				'verified' => (int) $key['verified'],
			) : null,
			'google'          => array(
				'connected'  => Google::is_connected(),
				'account'    => self::account_hash( (string) $g['email'] ),
				'folder_id'  => (string) $g['folder_id'],
				'last_error' => (string) $g['last_error'],
			),
			'backups'         => $backups,
			'pending_uploads' => self::pending_count(),
			'problems'        => $problems,
			'rights'          => array(
				'start'    => $link ? (bool) $link['start'] : true,
				'schedule' => $link ? (bool) $link['schedule'] : true,
				'update'   => $link ? (bool) $link['update'] : true,
				'today'    => self::starts_today(),
				'max'      => self::START_MAX,
			),
			'updates'         => Updater::state(),
			'offer'           => $link && is_array( $link['offer'] ) ? (string) $link['offer']['fp'] : '',
		);
	}

	/**
	 * Start a backup for the hub. A daily backup without a full backup to build on becomes a full
	 * backup. Runs and jobs carry the trigger "hub".
	 *
	 * @param string $kind full | daily.
	 * @param bool   $own  Started on the hub for itself (no limit, no right needed).
	 * @return array kind, id, note.
	 * @throws \RuntimeException If the backup cannot start.
	 */
	public static function start( $kind, $own ) {
		$kind = 'full' === $kind ? 'full' : 'daily';
		$link = self::get();
		if ( ! $own ) {
			if ( ! $link || empty( $link['start'] ) ) {
				throw new \RuntimeException( __( 'This site does not allow the hub to start backups. You can change this on the site under bck-mcp, Settings, Hub.', 'bck-mcp' ) );
			}
			if ( self::starts_today() >= self::START_MAX ) {
				/* translators: %s: number of backups, e.g. 3 */
				throw new \RuntimeException( sprintf( _n( 'The hub has already started %s backup on this site today. It works again tomorrow.', 'The hub has already started %s backups on this site today. It works again tomorrow.', self::START_MAX, 'bck-mcp' ), number_format_i18n( self::START_MAX ) ) );
			}
		}
		if ( ! Keys::active() ) {
			throw new \RuntimeException( __( 'The site has no verified key. Without it, no backup runs.', 'bck-mcp' ) );
		}
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running on the site. Please wait until it is finished.', 'bck-mcp' ) );
		}
		$note = '';
		if ( 'daily' === $kind && ! Backup_Job::latest_full() ) {
			$kind = 'full';
			$note = __( 'There is no full backup on the site yet that a daily backup can build on. So a full backup runs.', 'bck-mcp' );
		}
		$number = Runs::open( 'hub', $kind );
		try {
			$id = Backup_Job::start( $kind, 'hub', $number );
		} catch ( \Throwable $e ) {
			Runs::drop( $number );
			throw $e;
		}
		if ( ! $own && $link ) {
			$link = self::get();
			$keep = array();
			foreach ( (array) $link['starts'] as $t ) {
				if ( time() - (int) $t < 2 * DAY_IN_SECONDS ) {
					$keep[] = (int) $t;
				}
			}
			$keep[]         = time();
			$link['starts'] = $keep;
			self::put( $link );
		}
		return array(
			'kind' => $kind,
			'id'   => $id,
			'note' => $note,
		);
	}

	/**
	 * The hub switches the schedule on or moves its time. It can never switch it off: that would
	 * stop the backups, and the hub must not be able to stop anything. The change is noted in the
	 * run log with the trigger "hub".
	 *
	 * @param string $time Time HH:MM.
	 * @return array time, previous_time (old time, '' when it was off).
	 * @throws \RuntimeException Without the right, with a wrong time or without a key.
	 */
	public static function schedule_from_hub( $time ) {
		$link = self::get();
		if ( ! $link || empty( $link['schedule'] ) ) {
			throw new \RuntimeException( __( 'This site does not allow the hub to set the schedule. You can allow it on the site under bck-mcp, Settings, Hub, Change rights.', 'bck-mcp' ) );
		}
		$s        = Schedule::settings();
		$previous = $s['enabled'] ? (string) $s['time'] : '';
		Schedule::save_settings( true, $time, (string) $s['mail'], (string) $link['hub_label'] );
		if ( '' === $previous ) {
			/* translators: 1: address of the hub, e.g. my-site.com, 2: time, e.g. 02:00 */
			$note = sprintf( __( 'The hub %1$s turned the schedule on: every night at %2$s.', 'bck-mcp' ), $link['hub_label'], $time );
		} else {
			/* translators: 1: address of the hub, e.g. my-site.com, 2: old time, 3: new time */
			$note = sprintf( __( 'The hub %1$s changed the time of the schedule from %2$s to %3$s.', 'bck-mcp' ), $link['hub_label'], $previous, $time );
		}
		$number = Runs::open( 'hub', 'schedule_change' );
		Runs::update( $number, array( 'note' => $note ) );
		Runs::finish( $number, 'ok' );
		return array(
			'time'          => $time,
			'previous_time' => $previous,
		);
	}

	/**
	 * The hub orders an update of bck-mcp. Only with the right "update", only the newest signed
	 * release from GitHub and only a version that already runs on the hub (as it said in this
	 * request). While a job runs, the update waits until it is done (Updater::order()).
	 *
	 * @param string $version Version the hub asks for.
	 * @return array status (done | waiting | current), version, from.
	 * @throws \RuntimeException Without the right, for a version newer than the hub, or when the
	 *                           update failed.
	 */
	public static function update_from_hub( $version ) {
		$link = self::get();
		if ( ! $link || empty( $link['update'] ) ) {
			throw new \RuntimeException( __( 'This site does not allow the hub to update bck-mcp. You can allow it on the site under bck-mcp, Settings, Hub, Change rights.', 'bck-mcp' ) );
		}
		$hub = (string) $link['hub_version'];
		if ( '' === $hub || version_compare( (string) $version, $hub, '>' ) ) {
			/* translators: 1: version on the hub, e.g. 0.9.13, 2: version asked for */
			throw new \RuntimeException( sprintf( __( 'The hub runs bck-mcp %1$s. This site installs only versions that already run on the hub, not %2$s.', 'bck-mcp' ), '' !== $hub ? $hub : '?', (string) $version ) );
		}
		return Updater::order( $version, (string) $link['hub_label'] );
	}

	/* ------------------------------------------------------------------ */
	/* Linking, called from the settings page of this site                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Clean the address of a hub from the link.
	 *
	 * @param string $hub Address.
	 * @return string
	 * @throws \RuntimeException If it is no https address.
	 */
	private static function hub_url( $hub ) {
		$hub = esc_url_raw( trim( (string) $hub ) );
		if ( 0 !== stripos( $hub, 'https://' ) ) {
			throw new \RuntimeException( __( 'The address of the hub in the link is not valid. Please choose “Add site” in the hub again.', 'bck-mcp' ) );
		}
		return untrailingslashit( $hub );
	}

	/**
	 * Report the address of this site to the hub, for example after a move from a staging
	 * address to the live address. The hub may know this site only under the old address and
	 * cannot reach it there. The request is signed with the secret of the link, so the hub finds
	 * this site among its sites by the secret, whatever address it knows. Before it takes a new
	 * address over, the hub asks this site there.
	 *
	 * @return array old (address the hub knew), moved (the hub took a new address over).
	 * @throws \RuntimeException On failure, with a message that says why.
	 */
	public static function report_address() {
		$link = self::get();
		if ( ! $link ) {
			throw new \RuntimeException( __( 'This site is not connected to a hub.', 'bck-mcp' ) );
		}
		$secret = Secrets::decrypt( (string) $link['secret'] );
		if ( '' === $secret ) {
			throw new \RuntimeException( __( 'The stored access data for the hub can no longer be read, for example after new keys in wp-config.php. Please disconnect from the hub here and add the site in the hub again.', 'bck-mcp' ) );
		}
		$body = (string) wp_json_encode(
			array(
				'v'           => self::PROTOCOL,
				'ts'          => time(),
				'nonce'       => bin2hex( random_bytes( 12 ) ),
				'site'        => home_url(),
				'endpoint'    => rest_url( self::NS . '/hub' ),
				'backups_url' => admin_url( 'admin.php?page=' . Admin_Backup::SLUG ),
			)
		);
		$res  = wp_remote_post(
			self::rest_at( self::hub_url( $link['hub_home'] ), '/' . self::NS . '/hub/moved' ),
			array(
				'timeout'     => 45,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'X-BCK-Signature' => hash_hmac( 'sha256', $body, $secret ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the connection */
			throw new \RuntimeException( sprintf( __( 'The hub cannot be reached: %s', 'bck-mcp' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			/* translators: 1: HTTP status code, e.g. 404, 2: version number, e.g. 0.7.0 */
			throw new \RuntimeException( sprintf( __( 'The hub does not answer as expected (HTTP %1$s). Does it run bck-mcp %2$s or newer?', 'bck-mcp' ), $code, self::MOVED_SINCE ) );
		}
		if ( isset( $data['code'] ) && 'rest_no_route' === $data['code'] ) {
			/* translators: %s: version number, e.g. 0.9.21 */
			throw new \RuntimeException( sprintf( __( 'The hub runs an older bck-mcp. It takes the new address of a site over from version %s on.', 'bck-mcp' ), self::MOVED_SINCE ) );
		}
		if ( empty( $data['ok'] ) ) {
			if ( isset( $data['message'] ) ) {
				throw new \RuntimeException( (string) $data['message'] );
			}
			/* translators: %s: HTTP status code, e.g. 403 */
			throw new \RuntimeException( sprintf( __( 'The hub refused (HTTP %s).', 'bck-mcp' ), $code ) );
		}
		// The hub asked this site in between; read the link again to keep what that request noted.
		$fresh = self::get();
		if ( $fresh && isset( $data['hub'] ) && is_array( $data['hub'] ) ) {
			self::note_hub( $fresh, $data['hub'] );
			self::put( $fresh );
		}
		return array(
			'old'   => isset( $data['old'] ) ? esc_url_raw( (string) $data['old'] ) : '',
			'moved' => ! empty( $data['moved'] ),
		);
	}

	/**
	 * Ask the hub about a link code.
	 *
	 * @param string $hub    Address of the hub.
	 * @param array  $fields Request.
	 * @return array Answer.
	 * @throws \RuntimeException On failure, with the message of the hub.
	 */
	private static function ask_hub( $hub, $fields ) {
		$res = wp_remote_post(
			self::rest_at( $hub, '/' . self::NS . '/hub/pair' ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $fields ),
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the connection */
			throw new \RuntimeException( sprintf( __( 'The hub cannot be reached: %s', 'bck-mcp' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			/* translators: 1: HTTP status code, e.g. 404, 2: version number, e.g. 0.7.0 */
			throw new \RuntimeException( sprintf( __( 'The hub does not answer as expected (HTTP %1$s). Does it run bck-mcp %2$s or newer?', 'bck-mcp' ), $code, self::MIN_PEER ) );
		}
		if ( empty( $data['ok'] ) ) {
			if ( isset( $data['message'] ) ) {
				throw new \RuntimeException( (string) $data['message'] );
			}
			/* translators: %s: HTTP status code, e.g. 403 */
			throw new \RuntimeException( sprintf( __( 'The hub refused (HTTP %s).', 'bck-mcp' ), $code ) );
		}
		return $data;
	}

	/**
	 * Public key from an answer of the hub.
	 *
	 * @param array $data Answer.
	 * @return array pk (binary), fp, created, verified.
	 * @throws \RuntimeException If missing or broken.
	 */
	private static function hub_key( $data ) {
		$k  = isset( $data['key'] ) && is_array( $data['key'] ) ? $data['key'] : array();
		$pk = isset( $k['pk'] ) ? base64_decode( (string) $k['pk'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $pk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $pk ) ) {
			throw new \RuntimeException( __( 'The hub did not send a valid key.', 'bck-mcp' ) );
		}
		return array(
			'pk'       => $pk,
			'fp'       => Keys::fingerprint( $pk ),
			'created'  => isset( $k['created'] ) ? (int) $k['created'] : 0,
			'verified' => isset( $k['verified'] ) ? (int) $k['verified'] : 0,
		);
	}

	/**
	 * What the dialog "Connect to the hub?" shows.
	 *
	 * @param string $hub  Address of the hub from the link.
	 * @param string $code One-time code from the link.
	 * @return array hub_label, site, key_fp, key_state (same | new | none), own_fp, linked (label
	 *               of another hub or ''), schedule_on, schedule_time.
	 * @throws \RuntimeException If the link cannot be used.
	 */
	public static function pair_info( $hub, $code ) {
		if ( Hub::enabled() ) {
			throw new \RuntimeException( __( 'This site is a hub itself. A hub cannot be connected to another hub.', 'bck-mcp' ) );
		}
		$hub      = self::hub_url( $hub );
		$data     = self::ask_hub(
			$hub,
			array(
				'step' => 'info',
				'code' => (string) $code,
				'site' => home_url(),
			)
		);
		$key      = self::hub_key( $data );
		$info     = isset( $data['hub'] ) && is_array( $data['hub'] ) ? $data['hub'] : array();
		$own      = Keys::active();
		$link     = self::get();
		$home     = isset( $info['home'] ) ? (string) $info['home'] : $hub;
		$schedule = Schedule::settings();
		return array(
			'hub_label'     => isset( $info['label'] ) ? sanitize_text_field( (string) $info['label'] ) : self::plain( $hub ),
			'site'          => self::label(),
			'key_fp'        => $key['fp'],
			'key_state'     => $own ? ( $own['fp'] === $key['fp'] ? 'same' : 'new' ) : 'none',
			'own_fp'        => $own ? $own['fp'] : '',
			'linked'        => $link && ! self::same( $link['hub_home'], $home ) ? (string) $link['hub_label'] : '',
			'schedule_on'   => (bool) $schedule['enabled'],
			'schedule_time' => (string) $schedule['time'],
		);
	}

	/**
	 * Link this site after the user confirmed.
	 *
	 * @param string $hub      Address of the hub from the link.
	 * @param string $code     One-time code from the link.
	 * @param bool   $start    The hub may start backups.
	 * @param bool   $schedule The hub may switch the schedule on and set its time.
	 * @param string $time     Switch the schedule on at this time (HH:MM) if it is off; '' to leave it.
	 * @param bool   $update   The hub may update bck-mcp.
	 * @return array hub_label, key_changed, fp, schedule_note (text when the schedule was switched on),
	 *               update_note (connecting chose "with the hub" for updates).
	 * @throws \RuntimeException On failure.
	 */
	public static function pair_confirm( $hub, $code, $start, $schedule = false, $time = '', $update = false ) {
		if ( '' !== $time && ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			throw new \RuntimeException( __( 'Please enter the time as HH:MM, for example 02:00.', 'bck-mcp' ) );
		}
		if ( Hub::enabled() ) {
			throw new \RuntimeException( __( 'This site is a hub itself. A hub cannot be connected to another hub.', 'bck-mcp' ) );
		}
		$hub  = self::hub_url( $hub );
		$link = self::get();
		if ( $link && ! self::same( $link['hub_home'], $hub ) ) {
			/* translators: %s: address of the hub, e.g. my-site.com */
			throw new \RuntimeException( sprintf( __( 'This site already belongs to the hub %s. Please disconnect it here under Settings, Hub first.', 'bck-mcp' ), $link['hub_label'] ) );
		}
		$secret = self::b64url( random_bytes( 32 ) );
		$data   = self::ask_hub(
			$hub,
			array(
				'step'        => 'complete',
				'code'        => (string) $code,
				'site'        => home_url(),
				'secret'      => $secret,
				'start'       => $start ? 1 : 0,
				'schedule'    => $schedule ? 1 : 0,
				'update'      => $update ? 1 : 0,
				'endpoint'    => rest_url( self::NS . '/hub' ),
				'label'       => self::label(),
				'name'        => self::site_name(),
				'version'     => VERSION,
				'backups_url' => admin_url( 'admin.php?page=' . Admin_Backup::SLUG ),
			)
		);
		$key  = self::hub_key( $data );
		$info = isset( $data['hub'] ) && is_array( $data['hub'] ) ? $data['hub'] : array();
		$home = isset( $info['home'] ) ? (string) $info['home'] : $hub;
		if ( ! self::same( $home, $hub ) ) {
			throw new \RuntimeException( __( 'The hub reports a different address than the one in the link. For security reasons the site is not connected.', 'bck-mcp' ) );
		}
		$label = isset( $info['label'] ) ? sanitize_text_field( (string) $info['label'] ) : self::plain( $hub );
		$r     = Keys::adopt( $key['pk'], $key['created'], $key['verified'], $label );
		self::put(
			array(
				'hub_home'    => esc_url_raw( $home ),
				'hub_label'   => $label,
				'hub_name'    => isset( $info['name'] ) ? sanitize_text_field( (string) $info['name'] ) : '',
				'secret'      => Secrets::encrypt( $secret ),
				'start'       => $start ? 1 : 0,
				'schedule'    => $schedule ? 1 : 0,
				'update'      => $update ? 1 : 0,
				'since'       => time(),
				'seen'        => 0,
				'starts'      => array(),
				'offer'       => null,
				'hub_version' => isset( $info['version'] ) && preg_match( '/^\d+\.\d+\.\d+$/', (string) $info['version'] ) ? (string) $info['version'] : '',
			)
		);
		delete_option( self::NONCES );
		delete_option( self::LEFT );
		$update_note = '';
		if ( Updater::auto_possible() ) {
			Updater::save_mode( 'hub' );
			$update_note = __( 'New versions of bck-mcp: this site installs them once they run on the hub. You can change this under Settings, Updates.', 'bck-mcp' );
		}
		$schedule_note = '';
		$s             = Schedule::settings();
		if ( '' !== $time && ! $s['enabled'] ) {
			try {
				Schedule::save_settings( true, $time, (string) $s['mail'] );
				/* translators: %s: time, e.g. 02:00 */
				$schedule_note = sprintf( __( 'The schedule is on: every night at %s.', 'bck-mcp' ), $time );
			} catch ( \Throwable $e ) {
				/* translators: %s: error message */
				$schedule_note = sprintf( __( 'The site could not turn the schedule on: %s', 'bck-mcp' ), $e->getMessage() );
			}
		}
		return array(
			'hub_label'     => $label,
			'key_changed'   => (bool) $r['changed'],
			'fp'            => (string) $r['fp'],
			'schedule_note' => $schedule_note,
			'update_note'   => $update_note,
		);
	}
}

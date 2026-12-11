<?php
/**
 * Hub: one bck-mcp installation shows the backups of several sites on one page, checks every
 * morning at 07:00 and sends a mail when a site falls silent.
 *
 * - Every site keeps backing up on its own. The hub asks for the status (signed requests,
 *   Hub_Link) and may start a backup, set the schedule or update bck-mcp where the site allowed
 *   it. An update is only an order: the site fetches the newest signed release from GitHub and
 *   checks it itself; the hub never sends a package, and a site installs only versions that run
 *   on the hub. It can never delete, restore, change other settings, install other software or
 *   see the key line.
 * - Watchman from outside: besides asking the site, the hub looks into Google Drive with its own
 *   connection (read only) whether the newest backup is there and every file has the size and
 *   MD5 the site reported. A site that crashed cannot report its own silence.
 * - Mails only for what a site cannot report about itself: no new backup while the site does not
 *   answer, and Google Drive not matching what the site reported. Each problem at most once a
 *   day. Every Monday at 07:00 a weekly summary, which also shows that the hub itself still works.
 * - Linking: the hub creates a one-time code (10 minutes) and opens the settings page of the
 *   site, where the user confirms. The site then calls back with the code (route
 *   /bck-mcp/v1/hub/pair), hands over its secret and gets the public key.
 * - Each site is stored in its own option, so parallel requests of the page "All sites" do not
 *   overwrite each other. The hub itself is the entry "self" and is read locally.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Error of a request to a site, with a short kind (net, not_linked, failed ...).
 */
class Hub_Error extends \RuntimeException {

	/**
	 * Kind of the error.
	 *
	 * @var string
	 */
	public $kind = 'failed';

	/**
	 * Constructor.
	 *
	 * @param string $message Message.
	 * @param string $kind    Kind.
	 */
	public function __construct( $message, $kind = 'failed' ) {
		parent::__construct( $message );
		$this->kind = (string) $kind;
	}
}

/**
 * The hub.
 */
class Hub {

	const OPTION     = 'bck_mcp_hub';
	const SITES      = 'bck_mcp_hub_sites';
	const SITE       = 'bck_mcp_hub_site_';
	const PAIRS      = 'bck_mcp_hub_pairs';
	const LOCK       = 'bck_mcp_hub_lock';
	const WAKE       = 'bck_mcp_hub_wake';
	const WAKE_EVERY = 240; // Seconds between two wake-up rounds of the linked sites.
	const SELF       = 'self';
	const CHECK_AT   = '07:00';
	const STALE      = 93600; // 26 hours, as on every site.
	const PAIR_TTL   = 600;
	const CACHE      = 300;

	/**
	 * Hooks: pairing route, the morning check on the five-minute event after the schedule.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( CRON_HOOK, array( __CLASS__, 'tick' ), 30 );
		add_action( CRON_HOOK, array( __CLASS__, 'wake' ), 31 );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Settings and state of the morning check.
	 *
	 * @return array enabled, mail, since, check_day, check_done, check_finished, weekly.
	 */
	public static function settings() {
		wp_cache_delete( self::OPTION, 'options' );
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'enabled'        => 0,
				'mail'           => '',
				'since'          => 0,
				'check_day'      => '',
				'check_done'     => array(),
				'check_finished' => 0,
				'weekly'         => '',
			),
			is_array( $s ) ? $s : array()
		);
	}

	/**
	 * Merge changes into the settings.
	 *
	 * @param array $changes Changes.
	 */
	private static function save( $changes ) {
		update_option( self::OPTION, array_merge( self::settings(), $changes ), false );
	}

	/**
	 * This site is the hub.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) && ! empty( $s['enabled'] );
	}

	/**
	 * Address for the mails of the hub.
	 *
	 * @return string
	 */
	public static function recipient() {
		$s = self::settings();
		return '' !== (string) $s['mail'] ? (string) $s['mail'] : (string) get_option( 'admin_email' );
	}

	/**
	 * Check a mail address from the settings.
	 *
	 * @param string $mail Address ('' = admin address).
	 * @return string
	 * @throws \RuntimeException If invalid.
	 */
	private static function clean_mail( $mail ) {
		$mail = trim( (string) $mail );
		if ( '' !== $mail && ! is_email( $mail ) ) {
			throw new \RuntimeException( __( 'The mail address is not valid.', 'bck-mcp' ) );
		}
		return sanitize_email( $mail );
	}

	/**
	 * Switch the hub on.
	 *
	 * @param string $mail Address for the weekly summary and notifications.
	 * @throws \RuntimeException Without a verified key or without Google Drive.
	 */
	public static function enable( $mail ) {
		if ( ! Keys::active() ) {
			throw new \RuntimeException( __( 'The hub needs a verified key. Please first create and check one under Key.', 'bck-mcp' ) );
		}
		if ( ! Google::is_connected() ) {
			throw new \RuntimeException( __( 'The hub needs the connection to Google Drive to look there itself. Please connect it first under Google Drive.', 'bck-mcp' ) );
		}
		if ( Hub_Link::get() ) {
			throw new \RuntimeException( __( 'This site is connected to another hub. Please disconnect it first.', 'bck-mcp' ) );
		}
		$s = self::settings();
		self::save(
			array(
				'enabled' => 1,
				'mail'    => self::clean_mail( $mail ),
				'since'   => $s['since'] ? (int) $s['since'] : time(),
			)
		);
		self::ensure_self();
	}

	/**
	 * Switch the hub off. The sites and their secrets stay stored.
	 */
	public static function disable() {
		self::save( array( 'enabled' => 0 ) );
	}

	/**
	 * Save the address for the mails of the hub.
	 *
	 * @param string $mail Address.
	 */
	public static function save_mail( $mail ) {
		self::save( array( 'mail' => self::clean_mail( $mail ) ) );
	}

	/**
	 * Name, address and version of the hub, sent with every request.
	 *
	 * @return array
	 */
	public static function hub_public() {
		return array(
			'home'    => home_url(),
			'label'   => Hub_Link::label(),
			'name'    => Hub_Link::site_name(),
			'version' => VERSION,
		);
	}

	/**
	 * Public key of the hub (the shared key) or null.
	 *
	 * @return array|null fp, pk (base64), created, verified.
	 */
	public static function key_info() {
		$k = Keys::active();
		if ( ! $k ) {
			return null;
		}
		return array(
			'fp'       => $k['fp'],
			'pk'       => base64_encode( $k['pk'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'created'  => (int) $k['created'],
			'verified' => (int) $k['verified'],
		);
	}

	/* ------------------------------------------------------------------ */
	/* Stored sites                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Empty site entry.
	 *
	 * @return array
	 */
	private static function blank() {
		return array(
			'id'          => '',
			'home'        => '',
			'label'       => '',
			'name'        => '',
			'endpoint'    => '',
			'backups_url' => '',
			'secret'      => '',
			'start'       => 0,
			'schedule'    => 0,
			'update'      => 0,
			'since'       => 0,
			'version'     => '',
			'status'      => null,
			'last_ok'     => 0,
			'last_try'    => 0,
			'error'       => '',
			'error_code'  => '',
			'fail_since'  => 0,
			'drive'       => array(),
			'days'        => array(),
			'mails'       => array(),
			'moved_from'  => '',
			'moved_at'    => 0,
		);
	}

	/**
	 * Ids of the sites, the hub itself first.
	 *
	 * @return array
	 */
	public static function ids() {
		wp_cache_delete( self::SITES, 'options' );
		$ids = get_option( self::SITES, array() );
		$ids = is_array( $ids ) ? array_values( array_unique( array_map( 'strval', $ids ) ) ) : array();
		$ids = array_values( array_diff( $ids, array( self::SELF ) ) );
		array_unshift( $ids, self::SELF );
		return $ids;
	}

	/**
	 * Save the list of ids.
	 *
	 * @param array $ids Ids.
	 */
	private static function store_ids( $ids ) {
		update_option( self::SITES, array_values( array_unique( $ids ) ), false );
	}

	/**
	 * One site.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function site( $id ) {
		$id = (string) $id;
		if ( ! preg_match( '/^[a-z0-9]{1,32}$/', $id ) ) {
			return null;
		}
		wp_cache_delete( self::SITE . $id, 'options' );
		$s = get_option( self::SITE . $id, null );
		if ( ! is_array( $s ) ) {
			if ( self::SELF !== $id ) {
				return null;
			}
			$s = array();
		}
		$s = array_merge( self::blank(), $s );
		if ( self::SELF === $id ) {
			$s['id']          = self::SELF;
			$s['home']        = home_url();
			$s['label']       = Hub_Link::label();
			$s['name']        = Hub_Link::site_name();
			$s['backups_url'] = admin_url( 'admin.php?page=' . Admin_Backup::SLUG );
			$s['start']       = 1;
			$s['schedule']    = 1;
			$s['update']      = 1;
			$s['version']     = VERSION;
		}
		return $s;
	}

	/**
	 * Save one site.
	 *
	 * @param array $site Site.
	 */
	private static function save_site( $site ) {
		update_option( self::SITE . $site['id'], $site, false );
	}

	/**
	 * Make sure the hub itself has an entry.
	 */
	private static function ensure_self() {
		if ( ! is_array( get_option( self::SITE . self::SELF, null ) ) ) {
			self::save_site( self::site( self::SELF ) );
		}
		self::store_ids( self::ids() );
	}

	/**
	 * Id of a site from its address.
	 *
	 * @param string $home Home address.
	 * @return string
	 */
	public static function site_id( $home ) {
		return substr( md5( Hub_Link::plain( $home ) ), 0, 12 );
	}

	/**
	 * All sites, each with its evaluation.
	 *
	 * @return array List of array( site, ev ).
	 */
	public static function all() {
		$out = array();
		foreach ( self::ids() as $id ) {
			$site = self::site( $id );
			if ( $site ) {
				$out[] = array(
					'site' => $site,
					'ev'   => self::evaluate( $site ),
				);
			}
		}
		return $out;
	}

	/**
	 * Remove a site from the list. The site is told to forget the hub; if it does not answer, it
	 * learns it on its own the next time (its secret no longer works anywhere).
	 *
	 * @param string $id Id.
	 * @return bool Whether the site confirmed.
	 * @throws \RuntimeException For the hub itself or an unknown id.
	 */
	public static function remove( $id ) {
		if ( self::SELF === $id ) {
			throw new \RuntimeException( __( 'The hub itself cannot be removed. You can switch it off on this page, at the bottom in the section Hub.', 'bck-mcp' ) );
		}
		$site = self::site( $id );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'This site is not in the list.', 'bck-mcp' ) );
		}
		$told = false;
		try {
			self::call( $site, 'forget' );
			$told = true;
		} catch ( \Throwable $e ) {
			$told = false;
		}
		delete_option( self::SITE . $id );
		self::store_ids( array_diff( self::ids(), array( $id ) ) );
		return $told;
	}

	/* ------------------------------------------------------------------ */
	/* Linking                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Routes: pairing, and the new address of a site after a move.
	 */
	public static function routes() {
		register_rest_route(
			Hub_Link::NS,
			'/hub/pair',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_pair' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			Hub_Link::NS,
			'/hub/moved',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_moved' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Open link codes, without those older than an hour.
	 *
	 * @return array
	 */
	private static function pairs() {
		wp_cache_delete( self::PAIRS, 'options' );
		$p = get_option( self::PAIRS, array() );
		$p = is_array( $p ) ? $p : array();
		foreach ( $p as $c => $x ) {
			if ( ! is_array( $x ) || time() - (int) $x['created'] > HOUR_IN_SECONDS ) {
				unset( $p[ $c ] );
			}
		}
		return $p;
	}

	/**
	 * Save the link codes.
	 *
	 * @param array $p Codes.
	 */
	private static function store_pairs( $p ) {
		update_option( self::PAIRS, $p, false );
	}

	/**
	 * Clean an address typed by the user: https, host in lower case, without /wp-admin and
	 * final slash.
	 *
	 * @param string $input Typed address.
	 * @return string
	 * @throws \RuntimeException If empty or invalid.
	 */
	private static function clean_input( $input ) {
		$u = trim( (string) $input );
		if ( '' === $u ) {
			throw new \RuntimeException( __( 'Please enter the address of the site, for example my-site.com.', 'bck-mcp' ) );
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $u ) ) {
			$u = 'https://' . $u;
		}
		$p = wp_parse_url( $u );
		if ( ! is_array( $p ) || empty( $p['host'] ) || ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/i', (string) $p['host'] ) ) {
			throw new \RuntimeException( __( 'This is not a valid address. Please enter it like this: my-site.com or https://my-site.com/blog.', 'bck-mcp' ) );
		}
		$path = isset( $p['path'] ) ? (string) $p['path'] : '';
		$path = (string) preg_replace( '#/(wp-admin|wp-login\.php|wp-json)(/.*)?$#i', '', $path );
		$path = rtrim( $path, '/' );
		return 'https://' . strtolower( (string) $p['host'] ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' ) . $path;
	}

	/**
	 * Ask a site whether bck-mcp runs there.
	 *
	 * @param string $url Cleaned address.
	 * @return array Answer of the hello route.
	 * @throws \RuntimeException With a message that says what to do.
	 */
	private static function hello( $url ) {
		// First the pretty address /wp-json/...: plugins for a maintenance or coming soon mode
		// let it through more often. Then ?rest_route=, which also works without pretty permalinks.
		$route = '/' . Hub_Link::NS . '/hub/hello';
		$tries = array( untrailingslashit( $url ) . '/wp-json' . $route, Hub_Link::rest_at( $url, $route ) );
		$code  = 0;
		$data  = null;
		$page  = false;
		foreach ( $tries as $try ) {
			$res = wp_remote_get(
				$try,
				array(
					'timeout'     => 15,
					'redirection' => 3,
				)
			);
			if ( is_wp_error( $res ) ) {
				if ( null === $data && ! $page ) {
					/* translators: 1: site address, 2: error message of the connection */
					throw new \RuntimeException( sprintf( __( 'No site answers at %1$s (%2$s). Please check the address.', 'bck-mcp' ), $url, $res->get_error_message() ) );
				}
				break;
			}
			$c = (int) wp_remote_retrieve_response_code( $res );
			$d = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if ( is_array( $d ) ) {
				if ( ! is_array( $data ) || isset( $d['plugin'] ) ) {
					$code = $c;
					$data = $d;
				}
				if ( isset( $d['plugin'] ) ) {
					break;
				}
			} elseif ( 200 === $c ) {
				$page = true;
			}
		}
		if ( ! is_array( $data ) ) {
			if ( $page ) {
				/* translators: %s: site address */
				throw new \RuntimeException( sprintf( __( '%s shows visitors from outside a web page instead of the answer of bck-mcp, for example because a maintenance or coming soon mode is on. Please switch that mode off and try again.', 'bck-mcp' ), $url ) );
			}
			/* translators: %s: site address */
			throw new \RuntimeException( sprintf( __( 'No WordPress site answers at %s. Please check the address, for example for typos or a /wp-admin at the end.', 'bck-mcp' ), $url ) );
		}
		if ( isset( $data['code'] ) && 'rest_no_route' === $data['code'] ) {
			/* translators: 1: site address, 2: version number, e.g. 0.7.0 */
			throw new \RuntimeException( sprintf( __( 'bck-mcp is not installed on %1$s or is older than %2$s. Please install or update it there, then try again.', 'bck-mcp' ), $url, Hub_Link::MIN_PEER ) );
		}
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			/* translators: 1: site address, 2: HTTP status code, e.g. 403 */
			throw new \RuntimeException( sprintf( __( '%1$s does not allow requests from outside to the WordPress REST API (HTTP %2$s). This is often a setting of a security plugin. Please report this at github.com/mistermusiker/bck-mcp/issues.', 'bck-mcp' ), $url, $code ) );
		}
		if ( 200 !== $code || ! isset( $data['plugin'] ) || 'bck-mcp' !== $data['plugin'] ) {
			/* translators: 1: site address, 2: HTTP status code, e.g. 500 */
			throw new \RuntimeException( sprintf( __( 'The site at %1$s does not answer as expected (HTTP %2$s). Is bck-mcp active there?', 'bck-mcp' ), $url, $code ) );
		}
		$data = array_merge(
			array(
				'version'  => '',
				'home'     => '',
				'label'    => '',
				'name'     => '',
				'endpoint' => '',
				'admin'    => '',
				'google'   => false,
				'account'  => '',
				'hub'      => false,
				'linked'   => false,
			),
			$data
		);
		if ( version_compare( (string) $data['version'], Hub_Link::MIN_PEER, '<' ) ) {
			/* translators: 1: site address, 2: version on the site, 3: minimum version, e.g. 0.7.0 */
			throw new \RuntimeException( sprintf( __( '%1$s runs bck-mcp %2$s. The hub needs at least %3$s. Please update it there, then try again.', 'bck-mcp' ), $url, $data['version'], Hub_Link::MIN_PEER ) );
		}
		foreach ( array( 'home', 'endpoint' ) as $k ) {
			if ( 0 !== stripos( (string) $data[ $k ], 'https://' ) ) {
				/* translators: %s: site address */
				throw new \RuntimeException( sprintf( __( 'The site %s is not set up with https. The hub only connects over an encrypted connection.', 'bck-mcp' ), $url ) );
			}
		}
		return $data;
	}

	/**
	 * Start linking a site: check it, create the one-time code, return the address of its
	 * settings page with the code.
	 *
	 * @param string $input Typed address.
	 * @param string $time  Time for the schedule of the site (HH:MM), '' for none. The site shows
	 *                      it in its confirmation dialog and switches its schedule on at this time
	 *                      if it is off.
	 * @return array code, open, label, note.
	 * @throws \RuntimeException With a message that says what to do.
	 */
	public static function pair_start( $input, $time = '' ) {
		if ( ! self::enabled() ) {
			throw new \RuntimeException( __( 'This site is not a hub. Please switch the hub on under Settings first.', 'bck-mcp' ) );
		}
		$time = trim( (string) $time );
		if ( '' !== $time && ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			throw new \RuntimeException( __( 'Please enter the time as HH:MM, for example 02:00.', 'bck-mcp' ) );
		}
		$url   = self::clean_input( $input );
		$hello = self::hello( $url );
		$label = '' !== (string) $hello['label'] ? (string) $hello['label'] : Hub_Link::plain( $url );
		if ( Hub_Link::same( $hello['home'], home_url() ) ) {
			throw new \RuntimeException( __( 'This is this site itself. As the hub it is already at the top of the list.', 'bck-mcp' ) );
		}
		if ( ! empty( $hello['hub'] ) ) {
			/* translators: %s: site address, e.g. my-site.com */
			throw new \RuntimeException( sprintf( __( '%s is a hub itself. A hub cannot be connected to another hub.', 'bck-mcp' ), $label ) );
		}
		if ( empty( $hello['google'] ) ) {
			/* translators: %s: site address, e.g. my-site.com */
			throw new \RuntimeException( sprintf( __( '%s is not connected to Google Drive yet. Please click “Connect Google Drive” there under bck-mcp, Settings, then try again.', 'bck-mcp' ), $label ) );
		}
		$id   = self::site_id( $hello['home'] );
		$have = self::site( $id );
		if ( $have && 'not_linked' !== (string) $have['error_code'] ) {
			/* translators: %s: site address, e.g. my-site.com */
			throw new \RuntimeException( sprintf( __( '%s is already connected to this hub.', 'bck-mcp' ), $label ) );
		}
		$code           = Hub_Link::b64url( random_bytes( 24 ) );
		$pairs          = self::pairs();
		$pairs[ $code ] = array(
			'created' => time(),
			'home'    => (string) $hello['home'],
			'label'   => $label,
			'state'   => 'waiting',
			'site'    => '',
		);
		self::store_pairs( $pairs );

		$note = '';
		$g    = Google::settings();
		if ( '' !== (string) $hello['account'] && '' !== (string) $g['email'] && ! hash_equals( Hub_Link::account_hash( (string) $g['email'] ), (string) $hello['account'] ) ) {
			/* translators: %s: site address, e.g. my-site.com */
			$note = sprintf( __( '%s stores its backups in another Google account. You can still connect it, but the hub cannot check its backups in Google Drive itself, it can only ask the site.', 'bck-mcp' ), $label );
		}
		$admin = (string) $hello['admin'];
		if ( 0 !== stripos( $admin, 'https://' ) || ! Hub_Link::same( (string) wp_parse_url( $admin, PHP_URL_HOST ), (string) wp_parse_url( (string) $hello['home'], PHP_URL_HOST ) ) ) {
			$admin = trailingslashit( (string) $hello['home'] ) . 'wp-admin/admin.php?page=' . Admin_Settings::SLUG;
		}
		$query = array(
			'bck_hub'  => rawurlencode( home_url() ),
			'bck_code' => rawurlencode( $code ),
		);
		if ( '' !== $time ) {
			$query['bck_time'] = rawurlencode( $time );
		}
		$open = add_query_arg( $query, $admin ) . '#bck-hub';
		return array(
			'code'  => $code,
			'open'  => $open,
			'label' => $label,
			'note'  => $note,
		);
	}

	/**
	 * State of a link code for the waiting dialog.
	 *
	 * @param string $code Code.
	 * @return array state (waiting | done | expired), label.
	 */
	public static function pair_status( $code ) {
		$pairs = self::pairs();
		if ( ! isset( $pairs[ $code ] ) ) {
			return array(
				'state' => 'expired',
				'label' => '',
			);
		}
		$p     = $pairs[ $code ];
		$state = (string) $p['state'];
		if ( 'waiting' === $state && time() - (int) $p['created'] > self::PAIR_TTL ) {
			$state = 'expired';
		}
		return array(
			'state' => $state,
			'label' => (string) $p['label'],
		);
	}

	/**
	 * Throw away a link code (dialog cancelled).
	 *
	 * @param string $code Code.
	 */
	public static function pair_cancel( $code ) {
		$pairs = self::pairs();
		if ( isset( $pairs[ $code ] ) && 'waiting' === $pairs[ $code ]['state'] ) {
			unset( $pairs[ $code ] );
			self::store_pairs( $pairs );
		}
	}

	/**
	 * Pairing route: a site asks about its code (info) or completes the link (complete).
	 * The code is the proof; it is bound to the address of the site and valid 10 minutes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_REST_Response
	 */
	public static function rest_pair( $request ) {
		$p = json_decode( (string) $request->get_body(), true );
		$p = is_array( $p ) ? $p : array();
		if ( ! self::enabled() ) {
			return Hub_Link::deny( 'off', __( 'This site is not (or no longer) a hub.', 'bck-mcp' ), 403 );
		}
		$code  = isset( $p['code'] ) ? (string) $p['code'] : '';
		$pairs = self::pairs();
		if ( '' === $code || ! isset( $pairs[ $code ] ) ) {
			return Hub_Link::deny( 'unknown_code', __( 'The link is not valid or was already used. Please choose “Add site” in the hub again.', 'bck-mcp' ), 404 );
		}
		$pair = $pairs[ $code ];
		if ( 'waiting' !== $pair['state'] || time() - (int) $pair['created'] > self::PAIR_TTL ) {
			return Hub_Link::deny( 'expired', __( 'The link has expired, it is valid for 10 minutes. Please choose “Add site” in the hub again.', 'bck-mcp' ), 410 );
		}
		if ( ! Hub_Link::same( isset( $p['site'] ) ? (string) $p['site'] : '', (string) $pair['home'] ) ) {
			/* translators: %s: site address, e.g. my-site.com */
			return Hub_Link::deny( 'wrong_site', sprintf( __( 'This link belongs to %s, not to this site.', 'bck-mcp' ), $pair['label'] ), 403 );
		}
		$key = self::key_info();
		if ( ! $key ) {
			return Hub_Link::deny( 'no_key', __( 'The hub has no verified key. Please check one there first.', 'bck-mcp' ), 409 );
		}
		$step = isset( $p['step'] ) ? (string) $p['step'] : '';
		if ( 'info' === $step ) {
			return array(
				'ok'  => true,
				'hub' => self::hub_public(),
				'key' => $key,
			);
		}
		if ( 'complete' !== $step ) {
			return Hub_Link::deny( 'bad_request', __( 'Unknown step.', 'bck-mcp' ), 400 );
		}
		$secret   = isset( $p['secret'] ) ? (string) $p['secret'] : '';
		$endpoint = isset( $p['endpoint'] ) ? esc_url_raw( (string) $p['endpoint'] ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $secret ) ) {
			return Hub_Link::deny( 'bad_request', __( 'The access data of the site is incomplete.', 'bck-mcp' ), 400 );
		}
		$host = (string) wp_parse_url( (string) $pair['home'], PHP_URL_HOST );
		if ( 0 !== stripos( $endpoint, 'https://' ) || strtolower( (string) wp_parse_url( $endpoint, PHP_URL_HOST ) ) !== strtolower( $host ) ) {
			return Hub_Link::deny( 'bad_request', __( 'The site reports an address that does not belong to it.', 'bck-mcp' ), 400 );
		}
		$backups = isset( $p['backups_url'] ) ? esc_url_raw( (string) $p['backups_url'] ) : '';
		if ( strtolower( (string) wp_parse_url( $backups, PHP_URL_HOST ) ) !== strtolower( $host ) ) {
			$backups = trailingslashit( (string) $pair['home'] ) . 'wp-admin/admin.php?page=' . Admin_Backup::SLUG;
		}
		$id   = self::site_id( (string) $pair['home'] );
		$old  = self::site( $id );
		$site = array_merge(
			self::blank(),
			$old ? $old : array(),
			array(
				'id'          => $id,
				'home'        => (string) $pair['home'],
				'label'       => isset( $p['label'] ) && '' !== (string) $p['label'] ? sanitize_text_field( (string) $p['label'] ) : (string) $pair['label'],
				'name'        => isset( $p['name'] ) ? sanitize_text_field( (string) $p['name'] ) : '',
				'endpoint'    => $endpoint,
				'backups_url' => $backups,
				'secret'      => Secrets::encrypt( $secret ),
				'start'       => ! empty( $p['start'] ) ? 1 : 0,
				'schedule'    => ! empty( $p['schedule'] ) ? 1 : 0,
				'update'      => ! empty( $p['update'] ) ? 1 : 0,
				'since'       => time(),
				'version'     => isset( $p['version'] ) ? sanitize_text_field( (string) $p['version'] ) : '',
				'last_try'    => 0,
				'error'       => '',
				'error_code'  => '',
				'fail_since'  => 0,
			)
		);
		self::save_site( $site );
		$ids   = self::ids();
		$ids[] = $id;
		self::store_ids( $ids );
		$pairs[ $code ]['state'] = 'done';
		$pairs[ $code ]['site']  = $id;
		self::store_pairs( $pairs );
		return array(
			'ok'  => true,
			'hub' => self::hub_public(),
			'key' => $key,
		);
	}

	/**
	 * Route for a site that reports its address, for example after a move from a staging
	 * address to its live address. The hub knows the site only under the old address and can no
	 * longer reach it there. The request is signed with the secret of the link: the hub finds the
	 * site by the secret that fits, asks it at the new address and only then takes the new
	 * address over. The answer names the address the hub knew.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_REST_Response
	 */
	public static function rest_moved( $request ) {
		if ( ! self::enabled() ) {
			return Hub_Link::deny( 'off', __( 'This site is not (or no longer) a hub.', 'bck-mcp' ), 403 );
		}
		$body = (string) $request->get_body();
		$sig  = strtolower( trim( (string) $request->get_header( 'x_bck_signature' ) ) );
		$site = null;
		foreach ( '' !== $sig ? self::ids() : array() as $id ) {
			$s      = self::SELF !== $id ? self::site( $id ) : null;
			$secret = $s ? Secrets::decrypt( (string) $s['secret'] ) : '';
			if ( '' !== $secret && hash_equals( hash_hmac( 'sha256', $body, $secret ), $sig ) ) {
				$site = $s;
				break;
			}
		}
		if ( ! $site ) {
			return Hub_Link::deny( 'not_linked', __( 'This hub does not list the site (any more). To get it back into the overview, choose “Add site” in the hub.', 'bck-mcp' ), 403 );
		}
		$p = json_decode( $body, true );
		if ( ! is_array( $p ) || ! isset( $p['v'], $p['ts'], $p['nonce'], $p['site'], $p['endpoint'] ) || Hub_Link::PROTOCOL !== (int) $p['v'] ) {
			return Hub_Link::deny( 'bad_request', __( 'The request is incomplete.', 'bck-mcp' ), 400 );
		}
		if ( abs( time() - (int) $p['ts'] ) > Hub_Link::MAX_SKEW ) {
			return Hub_Link::deny( 'stale', __( 'The request is older than 5 minutes. Are the clocks of both servers right?', 'bck-mcp' ), 403 );
		}
		if ( ! Hub_Link::fresh_nonce( (string) $p['nonce'] ) ) {
			return Hub_Link::deny( 'replay', __( 'This request was already received once.', 'bck-mcp' ), 403 );
		}
		$home     = untrailingslashit( esc_url_raw( (string) $p['site'] ) );
		$endpoint = esc_url_raw( (string) $p['endpoint'] );
		$host     = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		if ( 0 !== stripos( $home, 'https://' ) || '' === $host || 0 !== stripos( $endpoint, 'https://' ) || strtolower( (string) wp_parse_url( $endpoint, PHP_URL_HOST ) ) !== $host ) {
			return Hub_Link::deny( 'bad_request', __( 'The site reports an address that does not belong to it.', 'bck-mcp' ), 400 );
		}
		$old    = (string) $site['home'];
		$answer = array(
			'ok'    => true,
			'moved' => false,
			'old'   => $old,
			'hub'   => self::hub_public(),
		);
		if ( Hub_Link::same( $old, $home ) && (string) $site['endpoint'] === $endpoint ) {
			return $answer;
		}
		$id = self::site_id( $home );
		if ( $id !== $site['id'] && self::site( $id ) ) {
			/* translators: 1: new address of the site, 2: old address of the site */
			return Hub_Link::deny( 'conflict', sprintf( __( 'The hub already lists %1$s. Remove one of the two entries %1$s and %2$s in the hub; the site reports its address again within 6 hours.', 'bck-mcp' ), Hub_Link::plain( $home ), $site['label'] ), 409 );
		}
		// Ask the site at the new address before taking it over. Only the site with the secret
		// can answer, so nobody can bend the entry to an address of their own.
		$probe             = $site;
		$probe['endpoint'] = $endpoint;
		try {
			$status = self::call( $probe, 'status', array(), 15 );
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			return Hub_Link::deny( 'unverified', sprintf( __( 'The hub could not reach the site at its new address: %s', 'bck-mcp' ), $e->getMessage() ), 409 );
		}
		$st = isset( $status['status'] ) && is_array( $status['status'] ) ? $status['status'] : null;
		if ( ! $st || ! isset( $st['site']['home'] ) || ! Hub_Link::same( (string) $st['site']['home'], $home ) ) {
			return Hub_Link::deny( 'unverified', __( 'The site at the new address answered with another address.', 'bck-mcp' ), 409 );
		}
		$backups = isset( $p['backups_url'] ) ? esc_url_raw( (string) $p['backups_url'] ) : '';
		if ( strtolower( (string) wp_parse_url( $backups, PHP_URL_HOST ) ) !== $host ) {
			$backups = trailingslashit( $home ) . 'wp-admin/admin.php?page=' . Admin_Backup::SLUG;
		}
		$w     = (array) $st['site'];
		$moved = ! Hub_Link::same( $old, $home );
		$new   = array_merge(
			$site,
			array(
				'id'          => $id,
				'home'        => $home,
				'endpoint'    => $endpoint,
				'backups_url' => $backups,
				'label'       => isset( $w['label'] ) && '' !== (string) $w['label'] ? sanitize_text_field( (string) $w['label'] ) : Hub_Link::plain( $home ),
				'name'        => isset( $w['name'] ) ? sanitize_text_field( (string) $w['name'] ) : (string) $site['name'],
				'version'     => isset( $w['version'] ) ? sanitize_text_field( (string) $w['version'] ) : (string) $site['version'],
				'start'       => ! empty( $st['rights']['start'] ) ? 1 : 0,
				'schedule'    => ! empty( $st['rights']['schedule'] ) ? 1 : 0,
				'update'      => ! empty( $st['rights']['update'] ) ? 1 : 0,
				'status'      => $st,
				'last_ok'     => time(),
				'last_try'    => time(),
				'error'       => '',
				'error_code'  => '',
				'fail_since'  => 0,
			)
		);
		if ( $moved ) {
			$new['moved_from'] = (string) $site['label'];
			$new['moved_at']   = time();
		}
		self::save_site( $new );
		if ( $id !== $site['id'] ) {
			delete_option( self::SITE . $site['id'] );
			$ids = self::ids();
			$at  = array_search( $site['id'], $ids, true );
			if ( false !== $at ) {
				$ids[ $at ] = $id;
			} else {
				$ids[] = $id;
			}
			self::store_ids( $ids );
		}
		$answer['moved'] = $moved;
		return $answer;
	}

	/* ------------------------------------------------------------------ */
	/* Asking the sites                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Signed request to a site.
	 *
	 * @param array  $site   Site.
	 * @param string $action  status | start | set_schedule | update | forget.
	 * @param array  $args    Arguments.
	 * @param int    $timeout Seconds to wait for the answer.
	 * @return array Answer.
	 * @throws Hub_Error On failure.
	 */
	private static function call( $site, $action, $args = array(), $timeout = 20 ) {
		$secret = Secrets::decrypt( (string) $site['secret'] );
		if ( '' === $secret ) {
			throw new Hub_Error( __( 'The stored access data for this site can no longer be read, for example after new keys in wp-config.php. Please remove the site and add it again.', 'bck-mcp' ), 'secret' );
		}
		$hub        = self::hub_public();
		$hub['key'] = self::key_info();
		$body       = wp_json_encode(
			array(
				'v'      => Hub_Link::PROTOCOL,
				'action' => $action,
				'ts'     => time(),
				'nonce'  => bin2hex( random_bytes( 12 ) ),
				'args'   => (object) $args,
				'hub'    => $hub,
			)
		);
		$res        = wp_remote_post(
			(string) $site['endpoint'],
			array(
				'timeout'     => (int) $timeout,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'X-BCK-Signature' => hash_hmac( 'sha256', (string) $body, $secret ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the connection */
			throw new Hub_Error( sprintf( __( 'The site does not answer: %s', 'bck-mcp' ), $res->get_error_message() ), 'net' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			/* translators: %s: HTTP status code, e.g. 500 */
			throw new Hub_Error( sprintf( __( 'The site does not answer as expected (HTTP %s).', 'bck-mcp' ), $code ), 'net' );
		}
		if ( empty( $data['ok'] ) ) {
			$kind = isset( $data['code'] ) ? (string) $data['code'] : 'failed';
			if ( 'rest_no_route' === $kind ) {
				throw new Hub_Error( __( 'bck-mcp no longer runs on the site, or runs in a version that is too old.', 'bck-mcp' ), 'net' );
			}
			if ( isset( $data['message'] ) ) {
				throw new Hub_Error( (string) $data['message'], $kind );
			}
			/* translators: %s: HTTP status code, e.g. 500 */
			throw new Hub_Error( sprintf( __( 'The site reports an error (HTTP %s).', 'bck-mcp' ), $code ), $kind );
		}
		return $data;
	}

	/**
	 * Ask a site for its status and look into Google Drive. Answers younger than five minutes
	 * are reused unless $force is set. With $light the hub asks the site in any case, but looks
	 * into Google Drive only when that is due (see drive_due()): the open page asks every
	 * minute, Google Drive does not need to be asked that often.
	 *
	 * @param string $id    Id.
	 * @param bool   $force Ask in any case.
	 * @param bool   $light Ask the site in any case, Google Drive only when due.
	 * @return array Site.
	 * @throws \RuntimeException For an unknown id.
	 */
	public static function refresh( $id, $force = false, $light = false ) {
		$site = self::site( $id );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'This site is no longer in the list. Please reload the page.', 'bck-mcp' ) );
		}
		if ( ! $force && ! $light && time() - (int) $site['last_try'] < self::CACHE ) {
			return $site;
		}
		$site['last_try'] = time();
		try {
			if ( self::SELF === $id ) {
				$status = Hub_Link::payload();
			} else {
				$answer = self::call( $site, 'status' );
				$status = isset( $answer['status'] ) ? $answer['status'] : null;
			}
			if ( ! is_array( $status ) || ! isset( $status['site'] ) ) {
				throw new Hub_Error( __( 'The site did not send its status.', 'bck-mcp' ), 'net' );
			}
			$site['status']     = $status;
			$site['last_ok']    = time();
			$site['error']      = '';
			$site['error_code'] = '';
			$site['fail_since'] = 0;
			if ( self::SELF !== $id ) {
				$w                = (array) $status['site'];
				$site['version']  = isset( $w['version'] ) ? sanitize_text_field( (string) $w['version'] ) : $site['version'];
				$site['label']    = isset( $w['label'] ) && '' !== (string) $w['label'] ? sanitize_text_field( (string) $w['label'] ) : $site['label'];
				$site['name']     = isset( $w['name'] ) ? sanitize_text_field( (string) $w['name'] ) : $site['name'];
				$site['start']    = ! empty( $status['rights']['start'] ) ? 1 : 0;
				$site['schedule'] = ! empty( $status['rights']['schedule'] ) ? 1 : 0;
				$site['update']   = ! empty( $status['rights']['update'] ) ? 1 : 0;
			}
		} catch ( Hub_Error $e ) {
			$site['error']      = $e->getMessage();
			$site['error_code'] = $e->kind;
			$site['fail_since'] = $site['fail_since'] ? (int) $site['fail_since'] : time();
		} catch ( \Throwable $e ) {
			$site['error']      = $e->getMessage();
			$site['error_code'] = 'failed';
			$site['fail_since'] = $site['fail_since'] ? (int) $site['fail_since'] : time();
		}
		try {
			if ( ! $light || self::drive_due( $site ) ) {
				$site['drive'] = self::drive_look( $site );
			}
		} catch ( \Throwable $e ) {
			$site['drive'] = array_merge(
				(array) $site['drive'],
				array(
					'checked' => time(),
					'error'   => $e->getMessage(),
				)
			);
		}
		self::save_site( $site );
		return $site;
	}

	/**
	 * Whether the hub should look into Google Drive again: after five minutes, or earlier when
	 * the site reports a backup newer than the last one the hub saw there.
	 *
	 * @param array $site Site with a fresh status.
	 * @return bool
	 */
	private static function drive_due( $site ) {
		$d = is_array( $site['drive'] ) ? $site['drive'] : array();
		if ( empty( $d['checked'] ) || time() - (int) $d['checked'] >= self::CACHE ) {
			return true;
		}
		if ( isset( $d['visible'] ) && false === $d['visible'] ) {
			return false; // The hub cannot see the folder; asking again changes nothing.
		}
		$st       = is_array( $site['status'] ) ? $site['status'] : array();
		$reported = ! empty( $st['backups'][0]['time'] ) ? (int) $st['backups'][0]['time'] : 0;
		$seen     = ! empty( $d['newest']['time'] ) ? (int) $d['newest']['time'] : 0;
		return $reported > $seen;
	}

	/**
	 * Start a backup on a site.
	 *
	 * @param string $id   Id.
	 * @param string $kind full | daily.
	 * @return array message, note, site.
	 * @throws \RuntimeException If it cannot start.
	 */
	public static function start( $id, $kind ) {
		$site = self::site( $id );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'This site is no longer in the list. Please reload the page.', 'bck-mcp' ) );
		}
		if ( self::SELF === $id ) {
			$r = Hub_Link::start( $kind, true );
		} else {
			if ( empty( $site['start'] ) ) {
				throw new \RuntimeException( self::start_denied( $site ) );
			}
			$answer = self::call( $site, 'start', array( 'kind' => 'full' === $kind ? 'full' : 'daily' ) );
			$r      = isset( $answer['result'] ) && is_array( $answer['result'] ) ? $answer['result'] : array();
		}
		if ( isset( $r['kind'] ) && 'full' === $r['kind'] ) {
			/* translators: %s: site address, e.g. my-site.com */
			$message = sprintf( __( 'Full backup for %s started. The site then uploads it to Google Drive.', 'bck-mcp' ), $site['label'] );
		} else {
			/* translators: %s: site address, e.g. my-site.com */
			$message = sprintf( __( 'Daily backup for %s started. The site then uploads it to Google Drive.', 'bck-mcp' ), $site['label'] );
		}
		return array(
			'message' => $message,
			'note'    => isset( $r['note'] ) ? (string) $r['note'] : '',
			'site'    => self::refresh( $id, true ),
		);
	}

	/**
	 * Why the hub may not start backups on a site (the site did not allow it).
	 *
	 * @param array $site Site.
	 * @return string
	 */
	private static function start_denied( $site ) {
		/* translators: %s: site address, e.g. my-site.com */
		return sprintf( __( '%s does not allow the hub to start backups. You can change this on the site under bck-mcp, Settings, Hub.', 'bck-mcp' ), $site['label'] );
	}

	/**
	 * A time for the schedule of a new site that no other site uses yet, so the backups of sites
	 * on the same hosting do not run at the same moment: 01:00, 01:30 ... 05:30.
	 *
	 * @return string HH:MM.
	 */
	public static function suggest_time() {
		$used = array();
		foreach ( self::ids() as $id ) {
			$site = self::site( $id );
			if ( ! $site ) {
				continue;
			}
			if ( self::SELF === $id ) {
				$own = Schedule::settings();
				if ( $own['enabled'] ) {
					$used[] = (string) $own['time'];
				}
				continue;
			}
			if ( is_array( $site['status'] ) && ! empty( $site['status']['schedule']['enabled'] ) ) {
				$used[] = (string) $site['status']['schedule']['time'];
			}
		}
		for ( $m = 60; $m <= 330; $m += 30 ) {
			$t = sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
			if ( ! in_array( $t, $used, true ) ) {
				return $t;
			}
		}
		return '02:00';
	}

	/**
	 * Switch the schedule of a site on or move its time. Never off: that is done on the site
	 * itself. The site must allow it (right "schedule").
	 *
	 * @param string $id   Id.
	 * @param string $time Time HH:MM.
	 * @return array message, site.
	 * @throws \RuntimeException If it is not possible.
	 */
	public static function set_schedule( $id, $time ) {
		$site = self::site( $id );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'This site is no longer in the list. Please reload the page.', 'bck-mcp' ) );
		}
		$time = trim( (string) $time );
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			throw new \RuntimeException( __( 'Please enter the time as HH:MM, for example 02:00.', 'bck-mcp' ) );
		}
		if ( self::SELF === $id ) {
			$own = Schedule::settings();
			Schedule::save_settings( true, $time, (string) $own['mail'] );
		} else {
			$why = self::schedule_why( $site );
			if ( '' !== $why ) {
				throw new \RuntimeException( $why );
			}
			self::call( $site, 'set_schedule', array( 'time' => $time ) );
		}
		return array(
			/* translators: 1: site address, e.g. my-site.com, 2: time, e.g. 02:00 */
			'message' => sprintf( __( 'The schedule of %1$s is on: every night at %2$s.', 'bck-mcp' ), $site['label'], $time ),
			'site'    => self::refresh( $id, true ),
		);
	}

	/**
	 * Why the hub cannot set the schedule of a site, '' when it can.
	 *
	 * @param array $site Site.
	 * @return string
	 */
	private static function schedule_why( $site ) {
		if ( self::SELF === $site['id'] ) {
			return '';
		}
		if ( empty( $site['schedule'] ) ) {
			/* translators: %s: site address, e.g. my-site.com */
			return sprintf( __( '%s does not allow the hub to set the schedule. You can allow it on the site under bck-mcp, Settings, Hub, Change rights.', 'bck-mcp' ), $site['label'] );
		}
		return '';
	}

	/**
	 * Whether the hub offers to update bck-mcp on a site, to the newest signed release on
	 * GitHub. A site installs only versions that already run on the hub, so the hub comes first.
	 *
	 * Every row shows the button; without a newer version it is greyed and says why.
	 *
	 * @param array $site Site.
	 * @return array version (newest release, '' when unknown), newer (the release is newer than
	 *               the site), can, why (when it cannot), title (heading for the reason),
	 *               hub_first (possible once the hub runs the version).
	 */
	public static function update_offer( $site ) {
		$info  = Updater::info();
		$new   = $info ? (string) $info['version'] : '';
		$have  = (string) $site['version'];
		$label = (string) $site['label'];
		$offer = array(
			'version'   => $new,
			'newer'     => false,
			'can'       => false,
			'why'       => '',
			'title'     => __( 'Updating is not possible right now', 'bck-mcp' ),
			'hub_first' => false,
		);
		if ( '' === $new ) {
			$offer['why'] = __( 'GitHub cannot be reached right now, or the newest version there has no valid signature. Which version is the newest is therefore unknown.', 'bck-mcp' );
			return $offer;
		}
		if ( '' === $have ) {
			/* translators: %s: site address, e.g. my-site.com */
			$offer['why'] = sprintf( __( 'Which version of bck-mcp runs on %s is not known yet; the site has not answered so far.', 'bck-mcp' ), $label );
			return $offer;
		}
		if ( ! version_compare( $new, $have, '>' ) ) {
			$offer['title'] = __( 'No newer version', 'bck-mcp' );
			$offer['why']   = version_compare( $new, $have, '=' )
				/* translators: 1: site address, e.g. my-site.com, 2: version, e.g. 0.9.14 */
				? sprintf( __( '%1$s runs bck-mcp %2$s, the newest published version. There is nothing to update.', 'bck-mcp' ), $label, $have )
				/* translators: 1: site address, e.g. my-site.com, 2: version there, 3: newest version on GitHub */
				: sprintf( __( '%1$s runs bck-mcp %2$s. That is newer than %3$s, the newest version published on GitHub. There is nothing to update.', 'bck-mcp' ), $label, $have, $new );
			return $offer;
		}
		$offer['newer'] = true;
		if ( self::SELF === $site['id'] ) {
			$offer['can'] = true;
			return $offer;
		}
		if ( version_compare( $have, Hub_Link::UPDATE_SINCE, '<' ) ) {
			/* translators: 1: site address, e.g. my-site.com, 2: version there, e.g. 0.9.12, 3: version, e.g. 0.9.13 */
			$offer['why'] = sprintf( __( '%1$s runs bck-mcp %2$s. The hub can update bck-mcp only from version %3$s on. Please update it once on the site itself, under Plugins.', 'bck-mcp' ), $label, $have, Hub_Link::UPDATE_SINCE );
		} elseif ( empty( $site['update'] ) ) {
			/* translators: %s: site address, e.g. my-site.com */
			$offer['why'] = sprintf( __( '%s does not allow the hub to update bck-mcp. You can allow it on the site under bck-mcp, Settings, Hub, Change rights.', 'bck-mcp' ), $label );
		} elseif ( '' !== (string) $site['error'] || ! is_array( $site['status'] ) ) {
			$offer['why'] = __( 'Updating works only once the site answers again.', 'bck-mcp' );
		} elseif ( version_compare( $new, VERSION, '>' ) ) {
			/* translators: %s: version, e.g. 0.9.14 */
			$offer['why']       = sprintf( __( 'Please first update the hub itself to %s. A site installs only versions that already run on the hub.', 'bck-mcp' ), $new );
			$offer['hub_first'] = true;
		} else {
			$offer['can'] = true;
		}
		return $offer;
	}

	/**
	 * Update bck-mcp on a site, or on the hub itself, to the newest signed release. The site
	 * fetches and checks the package itself; while a job runs there, the update waits until it
	 * is done.
	 *
	 * @param string $id Id.
	 * @return array status (done | waiting | current), version, message, reload (the hub itself
	 *               was updated: reload the page), site.
	 * @throws \RuntimeException If it is not possible or failed.
	 */
	public static function update( $id ) {
		$site = self::site( $id );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'This site is no longer in the list. Please reload the page.', 'bck-mcp' ) );
		}
		$own   = self::SELF === $id;
		$offer = self::update_offer( $site );
		if ( ! $offer['newer'] ) {
			if ( '' === $offer['version'] || '' === (string) $site['version'] ) {
				throw new \RuntimeException( $offer['why'] );
			}
			/* translators: 1: site address, e.g. my-site.com, 2: version, e.g. 0.9.14 */
			$message = sprintf( __( '%1$s already runs bck-mcp %2$s.', 'bck-mcp' ), $site['label'], $site['version'] );
			return array(
				'status'  => 'current',
				'version' => (string) $site['version'],
				'message' => $message,
				'reload'  => false,
				'site'    => $own ? $site : self::refresh( $id, true, true ),
			);
		}
		if ( ! $offer['can'] ) {
			throw new \RuntimeException( $offer['why'] );
		}
		$version = $offer['version'];
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $own ) {
			$r = Updater::order( $version, '' );
		} else {
			try {
				$answer = self::call( $site, 'update', array( 'version' => $version ), 150 );
				$r      = isset( $answer['result'] ) && is_array( $answer['result'] ) ? $answer['result'] : array();
			} catch ( Hub_Error $e ) {
				if ( 'net' !== $e->kind ) {
					throw $e;
				}
				// The answer can get lost while the site is still installing. Its version tells.
				$fresh = self::refresh( $id, true, true );
				if ( '' === (string) $fresh['error'] && version_compare( (string) $fresh['version'], $version, '>=' ) ) {
					$r = array(
						'status'  => 'done',
						'version' => (string) $fresh['version'],
					);
				} else {
					throw $e;
				}
			}
		}
		$status = isset( $r['status'] ) ? (string) $r['status'] : 'done';
		if ( 'waiting' === $status ) {
			/* translators: 1: site address, e.g. my-site.com, 2: version, e.g. 0.9.14 */
			$message = sprintf( __( 'A backup or check is running on %1$s right now. bck-mcp %2$s will be installed there as soon as it is finished.', 'bck-mcp' ), $site['label'], $version );
		} elseif ( 'current' === $status ) {
			/* translators: 1: site address, e.g. my-site.com, 2: version, e.g. 0.9.14 */
			$message = sprintf( __( '%1$s already runs bck-mcp %2$s.', 'bck-mcp' ), $site['label'], isset( $r['version'] ) ? (string) $r['version'] : $version );
		} else {
			/* translators: 1: site address, e.g. my-site.com, 2: version, e.g. 0.9.14 */
			$message = sprintf( __( '%1$s now runs bck-mcp %2$s.', 'bck-mcp' ), $site['label'], isset( $r['version'] ) ? (string) $r['version'] : $version );
		}
		return array(
			'status'  => $status,
			'version' => isset( $r['version'] ) ? (string) $r['version'] : $version,
			'message' => $message,
			'reload'  => $own && 'done' === $status,
			// The hub itself still runs the old code in this request; the page reloads instead.
			'site'    => $own ? self::site( $id ) : self::refresh( $id, true, true ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Looking into Google Drive                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * A Drive entry is a folder.
	 *
	 * @param array $f Entry.
	 * @return bool
	 */
	public static function is_folder( $f ) {
		return isset( $f['mimeType'] ) && 'application/vnd.google-apps.folder' === $f['mimeType'];
	}

	/**
	 * Sort Drive entries by name, newest (highest) first.
	 *
	 * @param array $list Entries.
	 * @return array
	 */
	private static function newest_first( $list ) {
		usort(
			$list,
			function ( $a, $b ) {
				return strnatcmp( (string) $b['name'], (string) $a['name'] );
			}
		);
		return $list;
	}

	/**
	 * Newest complete backup in the Drive folder of a site: week folders, then backup folders,
	 * newest first. Complete means header.json is there; it is uploaded last.
	 *
	 * @param string $folder Folder id of the site.
	 * @return array|null name, folder_id, time, files (name => array( size, md5 )).
	 */
	private static function newest_in_drive( $folder ) {
		$weeks = array();
		foreach ( Google::list_folder( $folder ) as $f ) {
			if ( self::is_folder( $f ) && '' !== Upload_Job::week_day( (string) $f['name'] ) ) {
				$weeks[] = $f;
			}
		}
		// Newest week first, by the day in the name (example.com-week-2026-11-22, before 0.8.2
		// week-2026-11-22), so old and new names sort together.
		usort(
			$weeks,
			function ( $a, $b ) {
				return strcmp( Upload_Job::week_day( (string) $b['name'] ), Upload_Job::week_day( (string) $a['name'] ) );
			}
		);
		$looked = 0;
		foreach ( array_slice( $weeks, 0, 2 ) as $w ) {
			$items = array_filter( Google::list_folder( (string) $w['id'] ), array( __CLASS__, 'is_folder' ) );
			foreach ( self::newest_first( $items ) as $b ) {
				if ( $looked >= 4 ) {
					return null;
				}
				++$looked;
				$files = array();
				foreach ( Google::list_folder( (string) $b['id'] ) as $x ) {
					if ( ! self::is_folder( $x ) ) {
						$files[ (string) $x['name'] ] = array(
							isset( $x['size'] ) ? (int) $x['size'] : -1,
							isset( $x['md5Checksum'] ) ? strtolower( (string) $x['md5Checksum'] ) : '',
						);
					}
				}
				if ( isset( $files['header.json'] ) ) {
					return array(
						'name'      => (string) $b['name'],
						'folder_id' => (string) $b['id'],
						'time'      => Backup_Job::id_time( (string) $b['name'] ),
						'files'     => $files,
					);
				}
			}
		}
		return null;
	}

	/**
	 * Compare the files of a backup as the site reported them with what lies in Drive.
	 *
	 * @param array $parts Files reported by the site (name, size, md5).
	 * @param array $files Files in Drive (name => array( size, md5 )).
	 * @return array missing, changed.
	 */
	private static function compare( $parts, $files ) {
		$missing = array();
		$changed = array();
		foreach ( (array) $parts as $t ) {
			$n = (string) $t['name'];
			if ( ! isset( $files[ $n ] ) ) {
				$missing[] = $n;
			} elseif ( (int) $files[ $n ][0] !== (int) $t['size'] || ( '' !== (string) $t['md5'] && $files[ $n ][1] !== strtolower( (string) $t['md5'] ) ) ) {
				$changed[] = $n;
			}
		}
		return array( $missing, $changed );
	}

	/**
	 * Look into Google Drive with the connection of the hub (read only).
	 *
	 * @param array $site Site.
	 * @return array checked, visible (true | false | null), note, newest (name, time), match
	 *               (ok | present | missing | mismatch | ''), text, folder_id, error.
	 * @throws \RuntimeException If Google is not reachable.
	 */
	private static function drive_look( $site ) {
		$st     = is_array( $site['status'] ) ? $site['status'] : array();
		$folder = isset( $st['google']['folder_id'] ) ? (string) $st['google']['folder_id'] : '';
		if ( '' === $folder && isset( $site['drive']['folder_id'] ) ) {
			$folder = (string) $site['drive']['folder_id'];
		}
		$out = array(
			'checked'   => time(),
			'visible'   => null,
			'note'      => '',
			'newest'    => null,
			'match'     => '',
			'text'      => '',
			'folder_id' => $folder,
			'error'     => '',
		);
		if ( ! Google::is_connected() ) {
			$out['note'] = __( 'The hub is not connected to Google Drive and cannot look there itself.', 'bck-mcp' );
			return $out;
		}
		if ( '' === $folder ) {
			$out['note'] = __( 'The site has not reported a folder in Google Drive yet.', 'bck-mcp' );
			return $out;
		}
		try {
			$meta = Google::api( 'GET', Google::API . '/files/' . rawurlencode( $folder ) . '?fields=id,trashed' );
		} catch ( \RuntimeException $e ) {
			if ( 404 === $e->getCode() ) {
				$out['visible'] = false;
				$out['note']    = __( 'The hub cannot see the folder of this site in Google Drive, for example because the site stores its backups in another Google account. Here it relies on what the site reports.', 'bck-mcp' );
				return $out;
			}
			throw $e;
		}
		if ( ! empty( $meta['data']['trashed'] ) ) {
			$out['visible'] = false;
			$out['note']    = __( 'The folder of this site is in the Google Drive trash.', 'bck-mcp' );
			return $out;
		}
		$out['visible'] = true;
		$newest         = self::newest_in_drive( $folder );
		$backups        = isset( $st['backups'] ) ? (array) $st['backups'] : array();
		if ( $newest ) {
			$out['newest'] = array(
				'name' => $newest['name'],
				'time' => (int) $newest['time'],
			);
			$rec           = null;
			foreach ( $backups as $b ) {
				if ( ( '' !== (string) $b['folder_id'] && (string) $b['folder_id'] === $newest['folder_id'] ) || (string) $b['id'] === $newest['name'] ) {
					$rec = $b;
					break;
				}
			}
			if ( $rec && ! empty( $rec['parts'] ) ) {
				list( $missing, $changed ) = self::compare( $rec['parts'], $newest['files'] );
				$total                     = count( $rec['parts'] );
				$out['match']              = $missing ? 'missing' : ( $changed ? 'mismatch' : 'ok' );
				$found                     = array();
				if ( $missing ) {
					/* translators: 1: number of missing files, 2: number of all files of the backup */
					$found[] = sprintf( _n( '%1$s of %2$s files is missing', '%1$s of %2$s files are missing', count( $missing ), 'bck-mcp' ), number_format_i18n( count( $missing ) ), number_format_i18n( $total ) );
				}
				if ( $changed ) {
					/* translators: %s: number of files whose size or checksum differs */
					$found[] = sprintf( _n( '%s file differs', '%s files differ', count( $changed ), 'bck-mcp' ), number_format_i18n( count( $changed ) ) );
				}
				/* translators: %s: number of files of the backup */
				$out['text'] = $found ? implode( ', ', $found ) : sprintf( _n( '%s file present, size and checksum match', 'all %s files present, size and checksum match', $total, 'bck-mcp' ), number_format_i18n( $total ) );
			} else {
				$out['match'] = 'present';
				/* translators: %s: number of files of the backup */
				$out['text'] = sprintf( _n( 'fully uploaded (%s file)', 'fully uploaded (%s files)', count( $newest['files'] ), 'bck-mcp' ), number_format_i18n( count( $newest['files'] ) ) );
			}
		}
		// The site reports a newer uploaded backup than the newest complete one in Drive.
		$first = $backups ? $backups[0] : null;
		if ( $first && (int) $first['time'] > ( $newest ? (int) $newest['time'] : 0 ) && 'removed' !== (string) $first['check_status'] ) {
			$out['match'] = 'missing';
			/* translators: %s: date and time of the backup, e.g. 11/20 01:04 */
			$out['text'] = sprintf( __( 'The site reports the backup from %s as uploaded, but it is not complete in Google Drive.', 'bck-mcp' ), wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ) . ' H:i', (int) $first['time'] ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Evaluation                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Date and time in words: "today at 01:04", "yesterday at 01:04", "Fri 11/20 at 01:04".
	 *
	 * @param int $t Timestamp.
	 * @return string
	 */
	public static function when( $t ) {
		$t = (int) $t;
		if ( ! $t ) {
			return '';
		}
		$day   = wp_date( 'Y-m-d', $t );
		$clock = wp_date( 'H:i', $t );
		if ( wp_date( 'Y-m-d' ) === $day ) {
			/* translators: %s: time, e.g. 01:04 */
			return sprintf( __( 'today at %s', 'bck-mcp' ), $clock );
		}
		if ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $day ) {
			/* translators: %s: time, e.g. 01:04 */
			return sprintf( __( 'yesterday at %s', 'bck-mcp' ), $clock );
		}
		/* translators: 1: short weekday, e.g. Fri, 2: short date, e.g. 11/20, 3: time, e.g. 01:04 */
		return sprintf( __( '%1$s %2$s at %3$s', 'bck-mcp' ), wp_date( 'D', $t ), wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), $t ), $clock );
	}

	/**
	 * Evaluate a site: state in three steps, one sentence, what is going on, what to do.
	 *
	 * @param array $site Site.
	 * @return array level (ok | busy | new | warn | bad), code, say, what, todo, hints, safe, reach, newest,
	 *               kind, bytes, confirmed, running, can_start, why, left, nights, facts, schedule.
	 */
	public static function evaluate( $site ) {
		$now     = time();
		$st      = is_array( $site['status'] ) ? $site['status'] : null;
		$drive   = is_array( $site['drive'] ) ? $site['drive'] : array();
		$label   = (string) $site['label'];
		$reach   = $st && '' === (string) $site['error'];
		$visible = isset( $drive['visible'] ) ? $drive['visible'] : null;
		$match   = isset( $drive['match'] ) ? (string) $drive['match'] : '';
		$backups = $st && isset( $st['backups'] ) ? (array) $st['backups'] : array();
		$first   = $backups ? $backups[0] : null;
		$d_time  = ! empty( $drive['newest']['time'] ) ? (int) $drive['newest']['time'] : 0;
		$s_time  = $first ? (int) $first['time'] : 0;
		$newest  = true === $visible ? $d_time : $s_time;
		$fresh   = $newest && $now - $newest < self::STALE;
		$confirm = true === $visible && $d_time && in_array( $match, array( 'ok', 'present' ), true );
		$enabled = $st ? ! empty( $st['schedule']['enabled'] ) : true;
		$job     = $st && ! empty( $st['running_job'] ) ? (array) $st['running_job'] : null;
		$rec     = null;
		foreach ( $backups as $b ) {
			if ( (int) $b['time'] === $newest ) {
				$rec = $b;
				break;
			}
		}
		$since_err = $site['fail_since'] ? (int) $site['fail_since'] : (int) $site['last_try'];
		$last_run  = null;
		foreach ( $st && ! empty( $st['runs'] ) ? (array) $st['runs'] : array() as $r ) {
			if ( in_array( (string) $r['kind'], array( 'full', 'daily', 'upload' ), true ) ) {
				$last_run = $r; // Newest backup run; schedule changes are no runs.
				break;
			}
		}
		$schedule_why = self::schedule_why( $site );
		// When the site was connected to this hub (not for the hub itself).
		$linked = self::SELF === (string) $site['id'] ? 0 : (int) $site['since'];

		$ev = array(
			'level'     => 'ok',
			'code'      => 'ok',
			'say'       => '',
			'what'      => '',
			'todo'      => array(),
			'hints'     => array(),
			'safe'      => (bool) $fresh,
			'reach'     => (bool) $reach,
			'newest'    => $newest,
			'kind'      => $rec ? (string) $rec['kind'] : '',
			'bytes'     => $rec ? (int) $rec['bytes'] : 0,
			'confirmed' => (bool) $confirm,
			'running'   => '',
			'can_start' => false,
			'why'       => '',
			'left'      => -1,
			'nights'    => array(),
			'facts'     => array(),
			'update'    => self::update_offer( $site ),
			'schedule'  => array(
				'can'  => '' === $schedule_why && $st && '' === (string) $site['error'],
				'on'   => (bool) $enabled,
				'time' => $st && ! empty( $st['schedule']['time'] ) ? (string) $st['schedule']['time'] : '',
				'why'  => $schedule_why,
			),
		);

		// Where the newest backup is: confirmed by the hub, reported by the site, or plainly there.
		$where    = $confirm ? 'confirmed' : ( false === $visible ? 'reported' : 'drive' );
		$when_new = self::when( $newest );
		/* translators: %s: site address, e.g. my-site.com */
		$open = sprintf( __( 'Open %s in the browser.', 'bck-mcp' ), $label );
		$host = __( 'If the page does not load, the site itself has a problem. That is a case for the hosting provider.', 'bck-mcp' );
		/* translators: %s: day and time, e.g. today at 01:04 */
		$dead = $reach ? '' : ' ' . sprintf( __( 'The site has not answered since %s.', 'bck-mcp' ), self::when( $since_err ) );

		if ( ! $st ) {
			$ev['level'] = 'warn';
			$ev['code']  = 'new';
			$ev['safe']  = false;
			if ( '' !== (string) $site['error'] ) {
				$ev['say'] = __( 'No answer from the site yet.', 'bck-mcp' );
				/* translators: 1: site address, e.g. my-site.com, 2: error message */
				$ev['what'] = sprintf( __( 'The hub has not received a status from %1$s yet: %2$s', 'bck-mcp' ), $label, $site['error'] );
			} else {
				$ev['say']  = __( 'The hub has not asked yet.', 'bck-mcp' );
				$ev['what'] = __( 'The first request is still pending.', 'bck-mcp' );
			}
			$ev['todo'] = array( __( 'Click “Ask again”.', 'bck-mcp' ), $open . ' ' . $host );
		} elseif ( 'not_linked' === (string) $site['error_code'] || 'bad_signature' === (string) $site['error_code'] ) {
			$ev['level'] = $fresh ? 'warn' : 'bad';
			$ev['code']  = 'unlinked';
			$ev['say']   = __( 'The site has disconnected from the hub.', 'bck-mcp' );
			/* translators: %s: site address, e.g. my-site.com */
			$ev['what'] = sprintf( __( '%s no longer accepts requests from this hub. The site keeps backing up on its own, without a hub.', 'bck-mcp' ), $label );
			$ev['todo'] = array( __( 'To get the site back into the overview: “Remove site” here, then “Add site” again.', 'bck-mcp' ), __( 'Otherwise just “Remove site”.', 'bck-mcp' ) );
		} elseif ( in_array( $match, array( 'missing', 'mismatch' ), true ) ) {
			$ev['level'] = 'bad';
			$ev['code']  = 'incomplete';
			$ev['say']   = __( 'The newest backup is incomplete in Google Drive.', 'bck-mcp' );
			/* translators: %s: what does not match, e.g. 2 of 5 files are missing */
			$ev['what'] = sprintf( __( 'The site reports a finished backup, but Google Drive does not match: %s.', 'bck-mcp' ), rtrim( (string) $drive['text'], '.' ) );
			$ev['todo'] = array( __( '“Back up now” for a fresh backup.', 'bck-mcp' ), __( 'If it happens again, look at Recent runs under Diagnostics, Log of that site.', 'bck-mcp' ) );
		} elseif ( $reach && ! $st['key'] ) {
			// A missing key or Drive connection is checked before a missing backup: it is the cause.
			$ev['level'] = 'bad';
			$ev['code']  = 'no_key';
			$ev['say']   = __( 'The site has no verified key.', 'bck-mcp' );
			$offer       = isset( $st['offer'] ) ? (string) $st['offer'] : '';
			if ( '' !== $offer ) {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: site address, e.g. my-site.com */
				$ev['what'] = sprintf( __( 'The key %1$s of the hub is waiting on %2$s to be accepted. Until then no backup runs there.', 'bck-mcp' ), $offer, $label );
			} else {
				/* translators: %s: site address, e.g. my-site.com */
				$ev['what'] = sprintf( __( 'Without a verified key, no backup runs on %s.', 'bck-mcp' ), $label );
			}
			$ev['todo'] = array( __( 'On the site, click “Accept key” under bck-mcp, Settings, Key.', 'bck-mcp' ) );
		} elseif ( $reach && empty( $st['google']['connected'] ) ) {
			$ev['level'] = 'bad';
			$ev['code']  = 'no_drive';
			$ev['say']   = __( 'The site is no longer connected to Google Drive.', 'bck-mcp' );
			/* translators: %s: site address, e.g. my-site.com */
			$ev['what'] = sprintf( __( '%s cannot upload its backups to Google Drive. They are only on the server.', 'bck-mcp' ), $label );
			$ev['todo'] = array( __( 'On the site, click “Connect Google Drive” under bck-mcp, Settings.', 'bck-mcp' ) );
		} elseif ( ! $fresh && $reach && $job && in_array( (string) $job['type'], array( 'backup', 'upload' ), true ) ) {
			// No fresh backup yet, but one is being made or uploaded right now: that is no problem,
			// the site is catching up. If it fails, the next answer shows "stale" again.
			$ev['level'] = 'busy';
			$ev['code']  = 'running';
			if ( $newest ) {
				/* translators: %s: day and time of the newest backup, e.g. yesterday at 01:04 */
				$ev['say'] = sprintf( __( 'A new backup is being made. The last one in Google Drive is from %s.', 'bck-mcp' ), $when_new );
			} else {
				$ev['say'] = __( 'The first backup is being made.', 'bck-mcp' );
			}
			$ev['what'] = __( 'As soon as it is confirmed in Google Drive, the hub shows the site as fine. This page follows the progress by itself.', 'bck-mcp' );
			$ev['todo'] = array( __( 'Nothing. Leave the page open or come back later.', 'bck-mcp' ) );
		} elseif ( ! $newest && $reach && $linked && $now - $linked < self::STALE && ! ( $last_run && 'failed' === $last_run['status'] ) ) {
			// Connected within the last 26 hours and not backed up yet: nothing is wrong, the first
			// backup is simply due. After a night without one, the site counts as "stale" below.
			$ev['level'] = 'new';
			$ev['code']  = 'first';
			$ev['say']   = __( 'Newly connected, no backup yet.', 'bck-mcp' );
			$at          = $enabled && ! empty( $st['schedule']['time'] ) ? (string) $st['schedule']['time'] : '';
			/* translators: 1: site address, e.g. my-site.com, 2: day and time, e.g. today at 10:12 */
			$ev['what'] = sprintf( __( '%1$s was connected %2$s and has not made a backup yet. That is normal for a new site.', 'bck-mcp' ), $label, self::when( $linked ) );
			$ev['todo'] = array(
				empty( $site['start'] )
					? __( 'On the site, click “Back up now” under bck-mcp, Backups.', 'bck-mcp' )
					: __( 'Click “Back up now” here. The first backup is a full backup of the whole site.', 'bck-mcp' ),
				'' !== $at
					/* translators: %s: time, e.g. 02:00 */
					? sprintf( __( 'Or wait: the schedule of the site makes the first backup in the night at %s.', 'bck-mcp' ), $at )
					: __( 'The schedule of the site is off. Turn it on, so the backups run every night by themselves.', 'bck-mcp' ),
			);
		} elseif ( ! $fresh && $enabled ) {
			$ev['level'] = 'bad';
			$ev['code']  = 'stale';
			$hours       = $newest ? (int) floor( ( $now - $newest ) / HOUR_IN_SECONDS ) : 0;
			if ( $newest ) {
				/* translators: %s: number of hours */
				$ev['say'] = sprintf( _n( 'No new backup in Google Drive for %s hour.', 'No new backup in Google Drive for %s hours.', $hours, 'bck-mcp' ), number_format_i18n( $hours ) );
				/* translators: %s: day and time, e.g. yesterday at 01:04 */
				$ev['what'] = sprintf( __( 'The last backup in Google Drive is from %s. Nothing new has arrived since then.', 'bck-mcp' ), $when_new );
			} else {
				$ev['say']  = __( 'No backup in Google Drive yet.', 'bck-mcp' );
				$ev['what'] = __( 'There is no backup of this site in Google Drive yet.', 'bck-mcp' );
			}
			if ( $reach && $last_run && 'failed' === $last_run['status'] ) {
				/* translators: %s: error message of the run */
				$ev['what'] .= ' ' . sprintf( __( 'The last run failed: %s', 'bck-mcp' ), $last_run['error'] );
			}
			$ev['what'] .= $dead;
			$ev['todo']  = $reach
				? array( __( 'On the site, check under bck-mcp, Backups what the last run reports.', 'bck-mcp' ), __( 'Then “Back up now”, here or there.', 'bck-mcp' ) )
				: array( $open . ' ' . $host, __( 'If it loads, click “Back up now” there under bck-mcp, Backups.', 'bck-mcp' ) );
		} elseif ( ! $enabled ) {
			$ev['level'] = 'warn';
			$ev['code']  = 'schedule_off';
			$ev['say']   = __( 'The schedule of the site is off.', 'bck-mcp' );
			/* translators: %s: site address, e.g. my-site.com */
			$ev['what'] = sprintf( __( 'No backups are made on %s by themselves, only by hand.', 'bck-mcp' ), $label );
			if ( $newest ) {
				/* translators: %s: day and time, e.g. yesterday at 01:04 */
				$ev['what'] .= ' ' . sprintf( __( 'The last one is from %s.', 'bck-mcp' ), $when_new );
			}
			$ev['todo'] = '' === $schedule_why && $reach
				? array( __( 'Click “Turn schedule on” here in the details and choose a time.', 'bck-mcp' ), __( 'Or, on the site, turn the schedule on under bck-mcp, Settings.', 'bck-mcp' ) )
				: array_values( array_filter( array( __( 'On the site, turn the schedule on under bck-mcp, Settings.', 'bck-mcp' ), $reach ? $schedule_why : '' ) ) );
		} elseif ( ! $reach ) {
			$ev['level'] = 'warn';
			$ev['code']  = 'silent';
			$since_text  = self::when( $since_err );
			$say         = array(
				/* translators: 1: day and time since when the site does not answer, 2: day and time of the newest backup */
				'confirmed' => __( 'Not answering since %1$s. The backup from %2$s is still confirmed in Google Drive.', 'bck-mcp' ),
				/* translators: 1: day and time since when the site does not answer, 2: day and time of the newest backup */
				'reported'  => __( 'Not answering since %1$s. The backup from %2$s is still in Google Drive according to the site.', 'bck-mcp' ),
				/* translators: 1: day and time since when the site does not answer, 2: day and time of the newest backup */
				'drive'     => __( 'Not answering since %1$s. The backup from %2$s is still in Google Drive.', 'bck-mcp' ),
			);
			$what        = array(
				/* translators: 1: site address, 2: day and time since when, 3: error message, 4: day and time of the newest backup */
				'confirmed' => __( 'The hub has not reached %1$s since %2$s (%3$s). The backup from %4$s is confirmed in Google Drive, so nothing is lost.', 'bck-mcp' ),
				/* translators: 1: site address, 2: day and time since when, 3: error message, 4: day and time of the newest backup */
				'reported'  => __( 'The hub has not reached %1$s since %2$s (%3$s). The backup from %4$s is in Google Drive according to the site, so nothing is lost.', 'bck-mcp' ),
				/* translators: 1: site address, 2: day and time since when, 3: error message, 4: day and time of the newest backup */
				'drive'     => __( 'The hub has not reached %1$s since %2$s (%3$s). The backup from %4$s is in Google Drive, so nothing is lost.', 'bck-mcp' ),
			);
			$ev['say']   = sprintf( $say[ $where ], $since_text, $when_new );
			$ev['what']  = sprintf( $what[ $where ], $label, $since_text, $site['error'], $when_new );
			$ev['todo']  = array( $open, $host, __( 'If it loads, it was usually a short disruption. Click “Ask again”.', 'bck-mcp' ), __( 'Has the site moved to another address? From bck-mcp 0.9.21 on it reports the new address to the hub itself within a day. With an older version: “Remove site” here, then “Add site” with the new address.', 'bck-mcp' ) );
		} else {
			$tries     = (int) $st['schedule']['attempt'];
			$today_run = (string) $st['schedule']['slot'] === wp_date( 'Y-m-d' );
			// "Only on attempt n" only when the newest backup came from tonight's schedule; a
			// backup started by hand after the failed night is no late attempt.
			if ( $today_run && $tries > 1 && 'schedule' === self::trigger_of( $st, $newest ) ) {
				$ev['level'] = 'warn';
				$ev['code']  = 'retrying';
				/* translators: %s: number of the attempt, e.g. 2 */
				$ev['say'] = sprintf( __( 'Backed up, but only on attempt %s.', 'bck-mcp' ), number_format_i18n( $tries ) );
				$what      = array(
					/* translators: %s: number of the attempt, e.g. 2 */
					'confirmed' => __( 'The nightly backup worked, but only on attempt %s. It is confirmed in Google Drive.', 'bck-mcp' ),
					/* translators: %s: number of the attempt, e.g. 2 */
					'reported'  => __( 'The nightly backup worked, but only on attempt %s. It is in Google Drive according to the site.', 'bck-mcp' ),
					/* translators: %s: number of the attempt, e.g. 2 */
					'drive'     => __( 'The nightly backup worked, but only on attempt %s. It is in Google Drive.', 'bck-mcp' ),
				);
				$ev['what']  = sprintf( $what[ $where ], number_format_i18n( $tries ) );
				$ev['todo']  = array( __( 'Nothing, as long as it happens rarely.', 'bck-mcp' ), __( 'If it happens several nights, look at Recent runs under Diagnostics, Log of that site.', 'bck-mcp' ) );
			} elseif ( $last_run && 'failed' === $last_run['status'] && (int) $last_run['start'] > $newest ) {
				$ev['level'] = 'warn';
				$ev['code']  = 'run_failed';
				$say         = array(
					/* translators: %s: day and time of the newest backup, e.g. yesterday at 01:04 */
					'confirmed' => __( 'The last run failed. But the backup from %s is confirmed in Google Drive.', 'bck-mcp' ),
					/* translators: %s: day and time of the newest backup, e.g. yesterday at 01:04 */
					'reported'  => __( 'The last run failed. But the backup from %s is in Google Drive according to the site.', 'bck-mcp' ),
					/* translators: %s: day and time of the newest backup, e.g. yesterday at 01:04 */
					'drive'     => __( 'The last run failed. But the backup from %s is in Google Drive.', 'bck-mcp' ),
				);
				$ev['say']   = sprintf( $say[ $where ], $when_new );
				/* translators: 1: day and time of the run, e.g. today at 01:00, 2: error message */
				$ev['what'] = sprintf( __( 'The run from %1$s failed: %2$s', 'bck-mcp' ), self::when( (int) $last_run['start'] ), $last_run['error'] );
				$ev['todo'] = array( __( 'Check on the site under bck-mcp, Backups.', 'bck-mcp' ), __( 'Then “Back up now”.', 'bck-mcp' ) );
			} else {
				$today = wp_date( 'Y-m-d', $newest ) === wp_date( 'Y-m-d' );
				$night = $today && (int) wp_date( 'G', $newest ) < 12 && 'schedule' === self::trigger_of( $st, $newest );
				if ( $night ) {
					$say       = array(
						'confirmed' => __( 'Backed up last night and confirmed in Google Drive.', 'bck-mcp' ),
						'reported'  => __( 'Backed up last night and in Google Drive according to the site.', 'bck-mcp' ),
						'drive'     => __( 'Backed up last night and in Google Drive.', 'bck-mcp' ),
					);
					$ev['say'] = $say[ $where ];
				} elseif ( $today ) {
					$say       = array(
						/* translators: %s: time, e.g. 06:10 */
						'confirmed' => __( 'Backed up today at %s and confirmed in Google Drive.', 'bck-mcp' ),
						/* translators: %s: time, e.g. 06:10 */
						'reported'  => __( 'Backed up today at %s and in Google Drive according to the site.', 'bck-mcp' ),
						/* translators: %s: time, e.g. 06:10 */
						'drive'     => __( 'Backed up today at %s and in Google Drive.', 'bck-mcp' ),
					);
					$ev['say'] = sprintf( $say[ $where ], wp_date( 'H:i', $newest ) );
				} else {
					$say       = array(
						/* translators: %s: day and time of the newest backup, e.g. Fri 11/20 at 01:04 */
						'confirmed' => __( 'Last backed up %s and confirmed in Google Drive.', 'bck-mcp' ),
						/* translators: %s: day and time of the newest backup, e.g. Fri 11/20 at 01:04 */
						'reported'  => __( 'Last backed up %s and in Google Drive according to the site.', 'bck-mcp' ),
						/* translators: %s: day and time of the newest backup, e.g. Fri 11/20 at 01:04 */
						'drive'     => __( 'Last backed up %s and in Google Drive.', 'bck-mcp' ),
					);
					$ev['say'] = sprintf( $say[ $where ], $when_new );
				}
				if ( $confirm && '' !== (string) $drive['text'] ) {
					/* translators: 1: day and time of the newest backup, 2: result of the check in Google Drive */
					$ev['what'] = sprintf( __( 'All is well. The newest backup is from %1$s: %2$s.', 'bck-mcp' ), $when_new, rtrim( (string) $drive['text'], '.' ) );
				} else {
					/* translators: %s: day and time of the newest backup, e.g. today at 01:04 */
					$ev['what'] = sprintf( __( 'All is well. The newest backup is from %s.', 'bck-mcp' ), $when_new );
				}
			}
		}

		// Hints that are no problem for the backups.
		if ( $job ) {
			$ev['running'] = self::running_text( $job );
		}
		$night = self::failed_night( $st, $newest );
		if ( $night && in_array( $ev['level'], array( 'ok', 'busy' ), true ) ) {
			/* translators: 1: time, e.g. 01:30, 2: error message */
			$ev['hints'][] = sprintf( __( 'The nightly run at %1$s failed: %2$s The newer backup covers it.', 'bck-mcp' ), '' !== (string) $st['schedule']['time'] ? (string) $st['schedule']['time'] : wp_date( 'H:i', (int) $night['start'] ), rtrim( (string) $night['error'], '.' ) . '.' );
		}
		$hub_key = Keys::active();
		if ( $st && ! empty( $st['key']['fp'] ) && $hub_key && $hub_key['fp'] !== $st['key']['fp'] && self::SELF !== $site['id'] ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$ev['hints'][] = sprintf( __( 'New key %s is waiting on the site for your confirmation.', 'bck-mcp' ), $hub_key['fp'] );
		}
		if ( false === $visible && 'unlinked' !== $ev['code'] ) {
			$ev['hints'][] = __( 'The hub cannot look into the Google Drive of this site itself.', 'bck-mcp' );
		}
		$upd = $st && isset( $st['updates'] ) && is_array( $st['updates'] ) ? $st['updates'] : array();
		if ( ! empty( $upd['wanted'] ) ) {
			/* translators: %s: version, e.g. 0.9.14 */
			$ev['hints'][] = sprintf( __( 'Update to bck-mcp %s is waiting until the running backup or check is finished.', 'bck-mcp' ), (string) $upd['wanted'] );
		} elseif ( ! empty( $upd['last'] ) && is_array( $upd['last'] ) && 'failed' === (string) $upd['last']['status']
			&& $now - (int) $upd['last']['time'] < WEEK_IN_SECONDS && version_compare( (string) $site['version'], (string) $upd['last']['version'], '<' ) ) {
			/* translators: 1: version, e.g. 0.9.14, 2: reason */
			$ev['hints'][] = sprintf( __( 'Update to bck-mcp %1$s did not work: %2$s', 'bck-mcp' ), (string) $upd['last']['version'], (string) $upd['last']['text'] );
		}

		// Start button.
		if ( $st ) {
			$ev['left'] = self::SELF === $site['id'] ? -1 : max( 0, (int) $st['rights']['max'] - (int) $st['rights']['today'] );
		}
		if ( empty( $site['start'] ) ) {
			$ev['why'] = self::start_denied( $site );
		} elseif ( ! $reach ) {
			$ev['why'] = __( '“Back up now” works only once the site answers again.', 'bck-mcp' );
		} elseif ( $job ) {
			$ev['why'] = __( 'A task is running on the site right now. Please wait until it is finished.', 'bck-mcp' );
		} elseif ( 0 === $ev['left'] ) {
			$ev['why'] = __( 'The hub has already started three backups on this site today. It works again tomorrow.', 'bck-mcp' );
		} elseif ( ! $st['key'] ) {
			$ev['why'] = __( 'The site has no verified key.', 'bck-mcp' );
		} else {
			$ev['can_start'] = true;
		}

		// The last seven nights from the backups the site reported. The day is a timestamp; the
		// page shows its short weekday.
		$dates = array();
		foreach ( $backups as $b ) {
			$dates[ wp_date( 'Y-m-d', (int) $b['time'] ) ] = true;
		}
		for ( $i = 6; $i >= 0; $i-- ) {
			$t              = $now - $i * DAY_IN_SECONDS;
			$ev['nights'][] = array(
				'day' => $t,
				'ok'  => isset( $dates[ wp_date( 'Y-m-d', $t ) ] ),
			);
		}

		$ev['facts'] = self::facts( $site, $st, $drive, $visible, $hub_key, $ev['left'], $schedule_why );
		return $ev;
	}

	/**
	 * What started the backup made at $time: schedule, manual, hub ... From the recent runs the
	 * site reported; '' when the run is no longer among them.
	 *
	 * @param array|null $st   Status of the site.
	 * @param int        $time Time of the backup.
	 * @return string
	 */
	private static function trigger_of( $st, $time ) {
		foreach ( $st && ! empty( $st['runs'] ) ? (array) $st['runs'] : array() as $r ) {
			if ( in_array( (string) $r['kind'], array( 'full', 'daily' ), true ) && (int) $r['start'] <= $time ) {
				return (string) $r['trigger']; // Runs are newest first: the first one that started before.
			}
		}
		return '';
	}

	/**
	 * Tonight's scheduled run when it failed on every attempt and the newest backup was made
	 * after it (by hand or by the hub).
	 *
	 * @param array|null $st     Status of the site.
	 * @param int        $newest Time of the newest backup.
	 * @return array|null Run (start, error).
	 */
	private static function failed_night( $st, $newest ) {
		if ( ! $st || ! $newest || (string) $st['schedule']['slot'] !== wp_date( 'Y-m-d' ) ) {
			return null;
		}
		foreach ( ! empty( $st['runs'] ) ? (array) $st['runs'] : array() as $r ) {
			if ( 'schedule' !== (string) $r['trigger'] || ! in_array( (string) $r['kind'], array( 'full', 'daily' ), true ) ) {
				continue;
			}
			if ( wp_date( 'Y-m-d', (int) $r['start'] ) !== wp_date( 'Y-m-d' ) ) {
				return null;
			}
			// Newest scheduled run of today: it counts only if it failed before the newest backup.
			return 'failed' === (string) $r['status'] && (int) $r['start'] < $newest ? $r : null;
		}
		return null;
	}

	/**
	 * Progress line of the job that runs on a site.
	 *
	 * @param array $job Running job of the status payload (type, text, started).
	 * @return string
	 */
	private static function running_text( $job ) {
		$since = wp_date( 'H:i', (int) $job['started'] );
		$text  = (string) $job['text'];
		if ( 'upload' === $job['type'] ) {
			if ( '' !== $text ) {
				/* translators: 1: time, e.g. 01:04, 2: progress text */
				return sprintf( __( 'Uploading since %1$s: %2$s', 'bck-mcp' ), $since, $text );
			}
			/* translators: %s: time, e.g. 01:04 */
			return sprintf( __( 'Uploading since %s', 'bck-mcp' ), $since );
		}
		if ( 'backup' === $job['type'] ) {
			if ( '' !== $text ) {
				/* translators: 1: time, e.g. 01:04, 2: progress text */
				return sprintf( __( 'Backup running since %1$s: %2$s', 'bck-mcp' ), $since, $text );
			}
			/* translators: %s: time, e.g. 01:04 */
			return sprintf( __( 'Backup running since %s', 'bck-mcp' ), $since );
		}
		if ( '' !== $text ) {
			/* translators: 1: time, e.g. 01:04, 2: progress text */
			return sprintf( __( 'Task running since %1$s: %2$s', 'bck-mcp' ), $since, $text );
		}
		/* translators: %s: time, e.g. 01:04 */
		return sprintf( __( 'Task running since %s', 'bck-mcp' ), $since );
	}

	/**
	 * When a site installs a new version of bck-mcp (its choice under Settings, Updates), as a
	 * few words; '' for a site older than 0.9.13, which does not report it. Sites from 0.9.13 to
	 * 0.9.18 report only whether automatic updates are on: on means "with the hub".
	 *
	 * @param array|null $st Status payload of the site.
	 * @return string
	 */
	public static function auto_text( $st ) {
		if ( ! $st || ! isset( $st['updates'] ) || ! is_array( $st['updates'] ) ) {
			return '';
		}
		$u    = $st['updates'];
		$mode = isset( $u['mode'] ) ? (string) $u['mode'] : ( ! empty( $u['auto'] ) ? 'hub' : 'manual' );
		switch ( $mode ) {
			case 'hub':
				return _x( 'with the hub', 'update choice in a list', 'bck-mcp' );
			case 'days':
				return _x( 'automatic, 3 days', 'update choice in a list', 'bck-mcp' );
			case 'now':
				return _x( 'automatic, at once', 'update choice in a list', 'bck-mcp' );
		}
		return _x( 'by hand', 'update choice in a list', 'bck-mcp' );
	}

	/**
	 * Facts for the details of a site: a list of label and text.
	 *
	 * @param array      $site         Site.
	 * @param array|null $st           Status payload of the site.
	 * @param array      $drive        Drive look result.
	 * @param bool|null  $visible      The hub sees the Drive folder of the site.
	 * @param array|null $hub_key      Active key of the hub.
	 * @param int        $left         Starts left today, -1 = no limit or unknown.
	 * @param string     $schedule_why Why the hub cannot set the schedule, '' when it can.
	 * @return array List of array( label, text ); the rights also as rights (list of on, text).
	 */
	private static function facts( $site, $st, $drive, $visible, $hub_key, $left, $schedule_why ) {
		$facts = array();
		if ( $st ) {
			$z = (array) $st['schedule'];
			if ( empty( $z['enabled'] ) ) {
				$text = __( 'switched off', 'bck-mcp' );
			} elseif ( empty( $z['next_run'] ) ) {
				/* translators: %s: time, e.g. 02:00 */
				$text = sprintf( __( 'every night at %s', 'bck-mcp' ), $z['time'] );
			} elseif ( 'full' === $z['next_kind'] ) {
				/* translators: 1: time, e.g. 02:00, 2: day and time of the next run, e.g. Sun 11/22 at 02:00 */
				$text = sprintf( __( 'every night at %1$s, next run %2$s (full backup)', 'bck-mcp' ), $z['time'], self::when( (int) $z['next_run'] ) );
			} else {
				/* translators: 1: time, e.g. 02:00, 2: day and time of the next run, e.g. Sun 11/22 at 02:00 */
				$text = sprintf( __( 'every night at %1$s, next run %2$s (daily backup)', 'bck-mcp' ), $z['time'], self::when( (int) $z['next_run'] ) );
			}
			$facts[] = array(
				'label' => __( 'Schedule', 'bck-mcp' ),
				'text'  => $text,
			);
		}
		$drive_text = '';
		if ( true === $visible ) {
			if ( '' !== (string) $drive['text'] ) {
				/* translators: 1: day and time of the check, e.g. today at 07:00, 2: result of the check */
				$drive_text = sprintf( __( 'checked by the hub itself %1$s: %2$s', 'bck-mcp' ), self::when( (int) $drive['checked'] ), $drive['text'] );
			} else {
				/* translators: %s: day and time of the check, e.g. today at 07:00 */
				$drive_text = sprintf( __( 'checked by the hub itself %s', 'bck-mcp' ), self::when( (int) $drive['checked'] ) );
			}
		} elseif ( isset( $drive['note'] ) && '' !== (string) $drive['note'] ) {
			$drive_text = (string) $drive['note'];
		}
		if ( ! empty( $drive['error'] ) ) {
			/* translators: %s: error message */
			$drive_text = sprintf( __( 'Checking failed: %s', 'bck-mcp' ), $drive['error'] );
		}
		if ( '' !== $drive_text ) {
			$facts[] = array(
				'label' => 'Google Drive',
				'text'  => $drive_text,
			);
		}
		if ( $st && ! empty( $st['key']['fp'] ) ) {
			$fp      = (string) $st['key']['fp'];
			$facts[] = array(
				'label' => __( 'Key', 'bck-mcp' ),
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				'text'  => $hub_key && $hub_key['fp'] === $fp ? sprintf( __( '%s, the shared key', 'bck-mcp' ), $fp ) : $fp,
			);
		}
		if ( self::SELF !== $site['id'] ) {
			$facts[] = array(
				'label' => __( 'Last answer', 'bck-mcp' ),
				'text'  => $site['last_ok'] ? self::when( (int) $site['last_ok'] ) : _x( 'none yet', 'last answer of a site', 'bck-mcp' ),
			);
			if ( '' !== (string) $site['moved_from'] ) {
				$facts[] = array(
					'label' => __( 'Earlier address', 'bck-mcp' ),
					/* translators: 1: old address of the site, e.g. staging.example.com, 2: date of the move */
					'text'  => sprintf( __( '%1$s, until %2$s', 'bck-mcp' ), $site['moved_from'], wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $site['moved_at'] ) ),
				);
			}
			// Every right with whether the site allows it; the page shows ✓ or ✗ before each.
			$start  = ! empty( $site['start'] );
			$old    = '' !== (string) $site['version'] && version_compare( (string) $site['version'], Hub_Link::UPDATE_SINCE, '<' );
			$rights = array(
				array(
					'on'   => true,
					'text' => __( 'view', 'bck-mcp' ),
				),
				array(
					'on'   => $start,
					/* translators: %s: number of backups the hub may still start today */
					'text' => $start && $left >= 0 ? sprintf( _n( 'start backups (%s left today)', 'start backups (%s left today)', $left, 'bck-mcp' ), number_format_i18n( $left ) ) : __( 'start backups', 'bck-mcp' ),
				),
				array(
					'on'   => ! empty( $site['schedule'] ) && '' === $schedule_why,
					'text' => __( 'turn the schedule on and change its time', 'bck-mcp' ),
				),
				array(
					'on'   => ! $old && ! empty( $site['update'] ),
					/* translators: %s: version, e.g. 0.9.13 */
					'text' => $old ? sprintf( __( 'update bck-mcp (from version %s on)', 'bck-mcp' ), Hub_Link::UPDATE_SINCE ) : __( 'update bck-mcp', 'bck-mcp' ),
				),
			);
			$facts[] = array(
				'label'  => __( 'Rights of the hub', 'bck-mcp' ),
				'text'   => implode( ', ', wp_list_pluck( wp_list_filter( $rights, array( 'on' => true ) ), 'text' ) ),
				'rights' => $rights,
			);
			$version = '' !== (string) $site['version'] ? (string) $site['version'] : _x( 'unknown', 'version', 'bck-mcp' );
			$auto    = self::auto_text( $st );
			$facts[] = array(
				'label' => __( 'Version', 'bck-mcp' ),
				'text'  => '' !== $auto ? $version . ', ' . $auto : $version,
			);
		}
		return $facts;
	}

	/**
	 * State of all sites for the MCP server of the hub.
	 *
	 * @return array
	 */
	public static function overview() {
		$out = array();
		foreach ( self::all() as $x ) {
			$s     = $x['site'];
			$ev    = $x['ev'];
			$out[] = array(
				'site'               => $s['label'],
				'home'               => $s['home'],
				'level'              => $ev['level'],
				'summary'            => $ev['say'],
				'notes'              => $ev['hints'],
				'newest_backup'      => $ev['newest'] ? wp_date( 'c', (int) $ev['newest'] ) : null,
				'confirmed_in_drive' => $ev['confirmed'],
				'reachable'          => $ev['reach'],
				'last_response'      => $s['last_ok'] ? wp_date( 'c', (int) $s['last_ok'] ) : null,
				'running'            => '' !== $ev['running'] ? $ev['running'] : null,
				'version'            => $s['version'],
				'hub_may_start'      => (bool) $s['start'],
				'hub_may_schedule'   => '' === self::schedule_why( $s ),
			);
		}
		$hs = self::settings();
		return array(
			'hub'                => Hub_Link::label(),
			'morning_check_at'   => self::CHECK_AT,
			'last_morning_check' => $hs['check_finished'] ? wp_date( 'c', (int) $hs['check_finished'] ) : null,
			'sites'              => $out,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Morning check, mails, weekly summary                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Timestamp of a local date and time.
	 *
	 * @param string $date Y-m-d.
	 * @param string $hm   H:i.
	 * @return int
	 */
	private static function local_ts( $date, $hm ) {
		$dt = \DateTime::createFromFormat( '!Y-m-d H:i', $date . ' ' . $hm, wp_timezone() );
		return $dt ? $dt->getTimestamp() : 0;
	}

	/**
	 * Only one morning check at a time.
	 *
	 * @return bool
	 */
	private static function lock() {
		$until = (int) get_option( self::LOCK, 0 );
		if ( $until > time() ) {
			return false;
		}
		update_option( self::LOCK, time() + 240, false );
		return true;
	}

	/**
	 * Release the lock.
	 */
	private static function unlock() {
		delete_option( self::LOCK );
	}

	/**
	 * Wake the linked sites: call their tick address, without waiting for the answer, at most
	 * every WAKE_EVERY seconds. A site then starts its nightly run on time even when its own
	 * hosting has no cron job; one cron job for the hub is enough. The tick address only nudges
	 * what is due anyway. "via=hub" only names the source in the site's list of calls.
	 */
	public static function wake() {
		if ( ! self::enabled() ) {
			return;
		}
		if ( time() - (int) get_option( self::WAKE, 0 ) < self::WAKE_EVERY ) {
			return;
		}
		update_option( self::WAKE, time(), false );
		foreach ( self::ids() as $id ) {
			if ( self::SELF === $id ) {
				continue;
			}
			$site = self::site( $id );
			if ( '' === (string) $site['home'] || 'not_linked' === (string) $site['error_code'] ) {
				continue;
			}
			// The tick route next to the endpoint the site reported (…/wp-json/bck-mcp/v1/tick or
			// ?rest_route=/bck-mcp/v1/tick), the address the hub already reaches.
			$tick = (string) $site['endpoint'];
			$tick = '/hub' === substr( $tick, -4 ) ? substr( $tick, 0, -4 ) . '/tick' : Hub_Link::rest_at( (string) $site['home'], '/bck-mcp/v1/tick' );
			wp_remote_get(
				add_query_arg( 'via', 'hub', $tick ),
				array(
					'timeout'     => 3,
					'blocking'    => false,
					'redirection' => 0,
				)
			);
		}
	}

	/**
	 * Every five minutes (WP-Cron, external cron job): after 07:00 ask every site once and look
	 * into Drive, a few sites per call; then mail problems and, on Monday, the weekly summary.
	 */
	public static function tick() {
		if ( ! self::enabled() || ! self::lock() ) {
			return;
		}
		try {
			$today = wp_date( 'Y-m-d' );
			if ( time() < self::local_ts( $today, self::CHECK_AT ) ) {
				return;
			}
			$hs = self::settings();
			if ( $hs['check_day'] !== $today ) {
				self::save(
					array(
						'check_day'      => $today,
						'check_done'     => array(),
						'check_finished' => 0,
					)
				);
				$hs = self::settings();
			}
			if ( ! $hs['check_finished'] ) {
				$begin = microtime( true );
				$done  = (array) $hs['check_done'];
				foreach ( self::ids() as $id ) {
					if ( in_array( $id, $done, true ) ) {
						continue;
					}
					if ( microtime( true ) - $begin > 20 ) {
						return; // The rest on the next call.
					}
					try {
						$site = self::refresh( $id, true );
						$site = self::note_day( $site );
						self::problem_mail( $site );
					} catch ( \Throwable $e ) {
						/* translators: %s: error message */
						Runs::note_error( sprintf( __( 'Hub, morning check: %s', 'bck-mcp' ), $e->getMessage() ) );
					}
					$done[] = $id;
					self::save( array( 'check_done' => $done ) );
				}
				self::save( array( 'check_finished' => time() ) );
			}
			self::weekly();
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			Runs::note_error( sprintf( __( 'Hub: %s', 'bck-mcp' ), $e->getMessage() ) );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Note the result of today's morning check (for the weekly summary).
	 *
	 * @param array $site Site.
	 * @return array Site.
	 */
	private static function note_day( $site ) {
		$ev                                 = self::evaluate( $site );
		$site['days'][ wp_date( 'Y-m-d' ) ] = array(
			'level' => $ev['level'],
			'reach' => $ev['reach'],
			'fresh' => $ev['safe'],
		);
		ksort( $site['days'] );
		$site['days'] = array_slice( $site['days'], -21, null, true );
		self::save_site( $site );
		return $site;
	}

	/**
	 * Last lines of every hub mail: link to the overview and the sender.
	 *
	 * @return string
	 */
	private static function mail_footer() {
		/* translators: %s: address of the page All sites */
		return sprintf( __( 'Overview: %s', 'bck-mcp' ), admin_url( 'admin.php?page=' . Admin_Hub::SLUG ) );
	}

	/**
	 * Signature line of every hub mail.
	 *
	 * @return string
	 */
	private static function mail_signature() {
		/* translators: 1: plugin version, 2: address of the hub, e.g. my-site.com */
		return sprintf( __( 'bck-mcp %1$s, hub %2$s', 'bck-mcp' ), VERSION, Hub_Link::label() );
	}

	/**
	 * Send a mail of the hub, at most once a day per site and problem.
	 *
	 * @param array  $site    Site.
	 * @param string $key     Problem key.
	 * @param string $subject Subject.
	 * @param string $text    Text.
	 * @return bool Sent.
	 */
	private static function mail( $site, $key, $subject, $text ) {
		$last = isset( $site['mails'][ $key ] ) ? (int) $site['mails'][ $key ] : 0;
		if ( time() - $last < DAY_IN_SECONDS - 600 ) {
			return false;
		}
		$ok = wp_mail(
			self::recipient(),
			/* translators: %s: subject of the mail */
			sprintf( __( '[bck-mcp Hub] %s', 'bck-mcp' ), $subject ),
			$text . "\n\n" . self::mail_footer() . "\n\n" . __( 'This mail comes at most once a day while the problem lasts.', 'bck-mcp' ) . "\n" . self::mail_signature()
		);
		$site['mails'][ $key ] = time();
		foreach ( $site['mails'] as $k => $t ) {
			if ( time() - (int) $t > 8 * DAY_IN_SECONDS ) {
				unset( $site['mails'][ $k ] );
			}
		}
		self::save_site( $site );
		return (bool) $ok;
	}

	/**
	 * Mail what a site cannot report about itself: no new backup while it does not answer, and
	 * Google Drive not matching what it reported.
	 *
	 * @param array $site Site.
	 */
	private static function problem_mail( $site ) {
		$ev    = self::evaluate( $site );
		$label = (string) $site['label'];
		if ( 'incomplete' === $ev['code'] ) {
			self::mail(
				$site,
				'incomplete',
				/* translators: %s: site address, e.g. my-site.com */
				sprintf( __( '%s: backup in Google Drive incomplete', 'bck-mcp' ), $label ),
				/* translators: 1: address of the hub, 2: time of the morning check, e.g. 07:00, 3: site address */
				sprintf( __( 'The hub (%1$s) looked into Google Drive today at %2$s. For the newest backup of %3$s, Google Drive does not match what the site reported:', 'bck-mcp' ), Hub_Link::label(), self::CHECK_AT, $label )
				. "\n" . rtrim( (string) $site['drive']['text'], '.' ) . ".\n\n"
				. __( 'What you can do:', 'bck-mcp' ) . "\n"
				/* translators: %s: site address, e.g. my-site.com */
				. sprintf( __( '1. In the overview, click “Back up now” for %s. This creates a fresh backup.', 'bck-mcp' ), $label ) . "\n"
				. __( '2. If it happens again, look at Recent runs under Diagnostics, Log of that site.', 'bck-mcp' )
			);
			return;
		}
		if ( 'stale' !== $ev['code'] || $ev['reach'] ) {
			return; // A site that answers mails its own problems.
		}
		$hours  = $ev['newest'] ? (int) floor( ( time() - (int) $ev['newest'] ) / HOUR_IN_SECONDS ) : 0;
		$since  = $site['fail_since'] ? (int) $site['fail_since'] : (int) $site['last_try'];
		$newest = (int) $ev['newest'];
		if ( $newest ) {
			$short = wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), $newest );
			/* translators: 1: address of the hub, 2: time of the morning check, e.g. 07:00, 3: site address, 4: weekday, e.g. Friday, 5: short date, e.g. 11/20, 6: time, e.g. 01:04 */
			$text = sprintf( __( 'The hub (%1$s) checked today at %2$s: no new backup of %3$s has arrived in Google Drive since %4$s, %5$s at %6$s.', 'bck-mcp' ), Hub_Link::label(), self::CHECK_AT, $label, wp_date( 'l', $newest ), $short, wp_date( 'H:i', $newest ) );
			/* translators: %s: short date of the newest backup, e.g. 11/20 */
			$lost = sprintf( __( 'No. The backup from %s is in Google Drive. Only the backups since then are missing.', 'bck-mcp' ), $short );
			/* translators: 1: site address, e.g. my-site.com, 2: number of hours */
			$subject = sprintf( _n( '%1$s: no new backup for %2$s hour', '%1$s: no new backup for %2$s hours', $hours, 'bck-mcp' ), $label, number_format_i18n( $hours ) );
		} else {
			/* translators: 1: address of the hub, 2: time of the morning check, e.g. 07:00, 3: site address */
			$text = sprintf( __( 'The hub (%1$s) checked today at %2$s: no backup of %3$s has arrived in Google Drive yet.', 'bck-mcp' ), Hub_Link::label(), self::CHECK_AT, $label );
			$lost = __( 'This site has no backup in Google Drive yet.', 'bck-mcp' );
			/* translators: %s: site address, e.g. my-site.com */
			$subject = sprintf( __( '%s: no backup yet', 'bck-mcp' ), $label );
		}
		/* translators: %s: day and time, e.g. today at 01:04 */
		$text .= ' ' . sprintf( __( 'The site has not answered since %s.', 'bck-mcp' ), self::when( $since ) ) . "\n\n"
			. __( 'Is anything lost?', 'bck-mcp' ) . ' ' . $lost . "\n\n"
			. __( 'What you can do:', 'bck-mcp' ) . "\n"
			/* translators: 1: site address, e.g. my-site.com, 2: full address of the site */
			. sprintf( __( '1. Open %1$s in the browser: %2$s', 'bck-mcp' ), $label, $site['home'] ) . "\n   "
			. __( 'If the page does not load, the site has a problem: contact the hosting provider.', 'bck-mcp' ) . "\n"
			. __( '2. If it loads, click “Back up now” there under bck-mcp, Backups.', 'bck-mcp' );
		self::mail( $site, 'stale', $subject, $text );
	}

	/**
	 * Weekly summary on Monday after the morning check.
	 */
	private static function weekly() {
		$hs    = self::settings();
		$today = wp_date( 'Y-m-d' );
		if ( '1' !== wp_date( 'N' ) || $hs['weekly'] === $today ) {
			return;
		}
		$from  = time() - 7 * DAY_IN_SECONDS;
		$dates = array();
		for ( $i = 7; $i >= 1; $i-- ) {
			$dates[] = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
		}
		$lines  = array();
		$good   = 0;
		$total  = 0;
		$nights = 0;
		$all    = 0;
		foreach ( self::all() as $x ) {
			$s    = $x['site'];
			$ev   = $x['ev'];
			$st   = is_array( $s['status'] ) ? $s['status'] : array();
			$have = array();
			$full = 0;
			foreach ( isset( $st['backups'] ) ? (array) $st['backups'] : array() as $b ) {
				$have[ wp_date( 'Y-m-d', (int) $b['time'] ) ] = true;
				if ( ! $full && 'full' === $b['kind'] ) {
					$full = (int) $b['bytes'];
				}
			}
			$n = 0;
			foreach ( $dates as $d ) {
				$n += isset( $have[ $d ] ) ? 1 : 0;
			}
			$away = 0;
			foreach ( (array) $s['days'] as $d => $day ) {
				if ( in_array( $d, $dates, true ) && empty( $day['reach'] ) ) {
					++$away;
				}
			}
			++$total;
			$nights += $n;
			$all    += 7;
			$good   += 'ok' === $ev['level'] && 7 === $n ? 1 : 0;
			$extra   = array();
			if ( $full ) {
				/* translators: %s: size, e.g. 1.2 GB */
				$extra[] = sprintf( __( 'full backup %s', 'bck-mcp' ), Selftest::size( $full ) );
			}
			if ( $away ) {
				/* translators: %s: how many times the site could not be reached */
				$extra[] = sprintf( _n( 'not reachable %s time', 'not reachable %s times', $away, 'bck-mcp' ), number_format_i18n( $away ) );
			}
			if ( 'ok' !== $ev['level'] ) {
				/* translators: %s: one sentence about the state of the site */
				$extra[] = sprintf( __( 'now: %s', 'bck-mcp' ), $ev['say'] );
			}
			if ( self::SELF !== $s['id'] && version_compare( (string) $s['version'], VERSION, '<' ) ) {
				/* translators: %s: version on the site, e.g. 0.7.3 */
				$extra[] = sprintf( __( 'bck-mcp %s, older than on the hub', 'bck-mcp' ), $s['version'] );
			}
			/* translators: 1: site address, e.g. my-site.com, 2: number of nights with a backup */
			$line    = sprintf( __( '%1$s: %2$s of 7 nights backed up', 'bck-mcp' ), $s['label'], number_format_i18n( $n ) );
			$lines[] = '- ' . $line . ( $extra ? ', ' . implode( ', ', $extra ) : '' );
		}
		$short = _x( 'm/d', 'short date format', 'bck-mcp' );
		/* translators: 1: first day, e.g. 11/16, 2: last day, e.g. 11/22 */
		$span = sprintf( __( '%1$s to %2$s', 'bck-mcp' ), wp_date( $short, $from ), wp_date( $short, time() - DAY_IN_SECONDS ) );
		$bad  = $total - $good;
		if ( 0 === $bad ) {
			/* translators: %s: period, e.g. 11/16 to 11/22 */
			$subject = sprintf( __( 'Weekly summary %s: all is well', 'bck-mcp' ), $span );
			/* translators: %s: number of sites */
			$text = sprintf( _n( '%s site backed up every night.', 'All %s sites backed up every night.', $total, 'bck-mcp' ), number_format_i18n( $total ) );
		} else {
			/* translators: 1: period, e.g. 11/16 to 11/22, 2: number of sites to check */
			$subject = sprintf( _n( 'Weekly summary %1$s: please check %2$s site', 'Weekly summary %1$s: please check %2$s sites', $bad, 'bck-mcp' ), $span, number_format_i18n( $bad ) );
			$text    = __( 'Not all sites backed up every night.', 'bck-mcp' );
		}
		/* translators: 1: nights with a backup, 2: all nights of all sites */
		$text .= ' ' . sprintf( __( '%1$s of %2$s nights are in Google Drive.', 'bck-mcp' ), number_format_i18n( $nights ), number_format_i18n( $all ) ) . "\n\n"
			. implode( "\n", $lines ) . "\n\n"
			/* translators: %s: address of the hub site */
			. sprintf( __( 'This mail comes every Monday. If it does not arrive, the hub is not working. Then open %s.', 'bck-mcp' ), home_url() );
		wp_mail(
			self::recipient(),
			/* translators: %s: subject of the mail */
			sprintf( __( '[bck-mcp Hub] %s', 'bck-mcp' ), $subject ),
			$text . "\n\n" . self::mail_footer() . "\n" . self::mail_signature()
		);
		self::save( array( 'weekly' => $today ) );
	}
}

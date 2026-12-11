<?php
/**
 * MCP server: Claude asks for the state of the backups without anyone opening the status page.
 *
 * Endpoint: POST /wp-json/bck-mcp/v1/mcp, JSON-RPC 2.0 (legacy clients with an initialize
 * handshake and modern stateless clients on the same address).
 * Access with named tokens "bck_mcp_…" in the Authorization header, one per program, each with
 * an optional expiry; the site keeps only their hashes. A main switch turns the server off.
 * The last calls are logged (time, access token, tool, result) for the page "MCP Server".
 * Outputs are English: the handler switches to en_US while it builds a response, so texts that
 * come from translatable code are English too.
 *
 * Tools: backup_status, list_backups, get_run_log, check_drive, and on the hub hub_overview
 * (state of all linked sites as of the last look). They hand out dates, sizes, checksums and
 * error texts. Never: content or file names from the backups, the Google access, settings, or
 * anything that starts, changes or deletes. check_drive only reads in Drive.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MCP server.
 */
class Mcp {

	const OPTION          = 'bck_mcp_mcp';     // enabled, tokens (hash => name, prefix, created, expires, last_used).
	const LOG_OPTION      = 'bck_mcp_mcp_log'; // The last calls, oldest first.
	const USED_OPTION     = 'bck_mcp_mcp_used'; // hash => last use; kept apart, so a request never writes back the tokens.
	const LOG_MAX         = 50;
	const NS              = 'bck-mcp/v1';
	const MODERN_VERSIONS = array( '2026-07-28' );
	const LEGACY_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26' );
	const RATE_PER_MINUTE = 60;

	/**
	 * Permission result per request (WordPress asks twice).
	 *
	 * @var array
	 */
	private static $checked = array();

	/**
	 * Access token of the current request (hash, name), for the log.
	 *
	 * @var array|null
	 */
	private static $current = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'bodyless' ), 10, 4 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'allow_header' ), 20, 3 );
	}

	/**
	 * Route.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/mcp',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				array(
					'methods'             => 'GET, DELETE',
					'callback'            => array( __CLASS__, 'not_allowed' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Address of the server.
	 *
	 * @return string
	 */
	public static function url() {
		return rest_url( self::NS . '/mcp' );
	}

	/**
	 * Our route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function ours( $request ) {
		return 0 === strpos( (string) $request->get_route(), '/' . self::NS . '/mcp' );
	}

	/**
	 * GET and DELETE: no event stream, no sessions.
	 *
	 * @return \WP_REST_Response
	 */
	public static function not_allowed() {
		$r = new \WP_REST_Response( null, 405 );
		$r->header( 'Allow', 'POST' );
		return $r;
	}

	/**
	 * 202 and 405 carry no body (WordPress would print "null").
	 *
	 * @param bool              $served  Served.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 * @param \WP_REST_Server   $server  Server.
	 * @return bool
	 */
	public static function bodyless( $served, $result, $request, $server ) {
		unset( $server );
		if ( $served || ! ( $result instanceof \WP_HTTP_Response ) || ! self::ours( $request ) ) {
			return $served;
		}
		return null === $result->get_data() && in_array( $result->get_status(), array( 202, 405 ), true ) ? true : $served;
	}

	/**
	 * Announce POST only.
	 *
	 * @param \WP_HTTP_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_HTTP_Response
	 */
	public static function allow_header( $response, $server, $request ) {
		unset( $server );
		if ( $response instanceof \WP_HTTP_Response && self::ours( $request ) ) {
			$response->header( 'Allow', 'POST' );
		}
		return $response;
	}

	/* ------------------------------------------------------------------ */
	/* Access tokens                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Stored state: main switch and the access tokens (hash => data). Only hashes are kept.
	 *
	 * @return array enabled, tokens.
	 */
	public static function store() {
		$s = get_option( self::OPTION, array() );
		$s = array_merge(
			array(
				'enabled' => true,
				'tokens'  => array(),
			),
			is_array( $s ) ? $s : array()
		);
		$s['enabled'] = (bool) $s['enabled'];
		$s['tokens']  = is_array( $s['tokens'] ) ? $s['tokens'] : array();
		return $s;
	}

	/**
	 * Save the state.
	 *
	 * @param array $s State.
	 */
	private static function save( $s ) {
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Main switch.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$s = self::store();
		return $s['enabled'];
	}

	/**
	 * Switch the server on or off. The access tokens stay.
	 *
	 * @param bool $on On.
	 */
	public static function set_enabled( $on ) {
		$s            = self::store();
		$s['enabled'] = (bool) $on;
		self::save( $s );
	}

	/**
	 * Access tokens, hash => name, prefix, created, expires (0 = never), last_used.
	 *
	 * @return array
	 */
	public static function tokens() {
		$s    = self::store();
		$used = get_option( self::USED_OPTION, array() );
		$used = is_array( $used ) ? $used : array();
		foreach ( $s['tokens'] as $hash => $t ) {
			if ( isset( $used[ $hash ] ) ) {
				$s['tokens'][ $hash ]['last_used'] = max( (int) $t['last_used'], (int) $used[ $hash ] );
			}
		}
		return $s['tokens'];
	}

	/**
	 * Create an access token. The token is returned once and never stored.
	 *
	 * @param string $name    Name, e.g. "Claude Code Mac".
	 * @param int    $expires End of the last valid day, 0 = never.
	 * @return string Token.
	 */
	public static function create_token( $name, $expires ) {
		$token = 'bck_mcp_' . bin2hex( random_bytes( 24 ) );
		$s     = self::store();

		$s['tokens'][ wp_hash( $token ) ] = array(
			'name'      => (string) $name,
			'prefix'    => substr( $token, 0, 13 ),
			'created'   => time(),
			'expires'   => (int) $expires,
			'last_used' => 0,
		);
		self::save( $s );
		return $token;
	}

	/**
	 * Delete an access token.
	 *
	 * @param string $hash Hash.
	 * @return bool
	 */
	public static function delete_token( $hash ) {
		$s = self::store();
		if ( '' === (string) $hash || ! isset( $s['tokens'][ $hash ] ) ) {
			return false;
		}
		unset( $s['tokens'][ $hash ] );
		self::save( $s );
		return true;
	}

	/**
	 * Expired access token.
	 *
	 * @param array $t Access token.
	 * @return bool
	 */
	public static function expired( $t ) {
		return ! empty( $t['expires'] ) && (int) $t['expires'] < time();
	}

	/**
	 * Name of the server in the client configuration, e.g. "example-com-blog-bck-mcp".
	 *
	 * @return string
	 */
	public static function server_name() {
		return sanitize_title( Google::site_label() ) . '-bck-mcp';
	}

	/**
	 * The last calls, oldest first: time, access, tool, ok, refused, text.
	 *
	 * @return array
	 */
	public static function log() {
		$l = get_option( self::LOG_OPTION, array() );
		return is_array( $l ) ? $l : array();
	}

	/**
	 * Add a call to the log.
	 *
	 * @param string $tool    Tool ('' = request refused before a tool was named).
	 * @param bool   $ok      Success.
	 * @param string $text    Error or reason.
	 * @param bool   $refused Refused by the permission check.
	 */
	private static function record( $tool, $ok, $text, $refused = false ) {
		$l   = self::log();
		$l[] = array(
			'time'    => time(),
			'access'  => self::$current ? self::$current['name'] : '',
			'tool'    => (string) $tool,
			'ok'      => (bool) $ok,
			'refused' => (bool) $refused,
			'text'    => mb_substr( (string) $text, 0, 300 ),
		);
		update_option( self::LOG_OPTION, array_slice( $l, -self::LOG_MAX ), false );
	}

	/**
	 * Check the request: origin, token, switch, expiry, rate.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$k = spl_object_hash( $request );
		if ( ! array_key_exists( $k, self::$checked ) ) {
			// MCP answers are English (they are read by an AI client), refusals included.
			$switched = switch_to_locale( 'en_US' );
			try {
				self::$checked[ $k ] = self::evaluate( $request );
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}
		return self::$checked[ $k ];
	}

	/**
	 * Permission check. Refusals of a known access token are logged.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	private static function evaluate( $request ) {
		$origin = (string) $request->get_header( 'origin' );
		if ( '' !== $origin ) {
			$oh = wp_parse_url( $origin, PHP_URL_HOST );
			$sh = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( ! $oh || ! $sh || strtolower( $oh ) !== strtolower( $sh ) ) {
				return new \WP_Error( 'invalid_origin', 'Origin not allowed.', array( 'status' => 403 ) );
			}
		}
		$auth  = trim( (string) $request->get_header( 'authorization' ) );
		$token = preg_match( '/^Bearer\s+(.+)$/i', $auth, $m ) ? trim( $m[1] ) : $auth;
		$s     = self::store();
		$hash  = '' !== $token && strlen( $token ) <= 200 ? wp_hash( $token ) : '';
		if ( '' === $hash || ! isset( $s['tokens'][ $hash ] ) || ! is_array( $s['tokens'][ $hash ] ) ) {
			return new \WP_Error( 'invalid_api_key', 'Invalid or missing token. Use Authorization: Bearer bck_mcp_…', array( 'status' => 401 ) );
		}
		$t             = $s['tokens'][ $hash ];
		self::$current = array(
			'hash' => $hash,
			'name' => isset( $t['name'] ) ? (string) $t['name'] : '',
		);
		// The limit comes first, so refused requests cannot flood the log either.
		$bucket = 'bck_mcp_mcp_rl_' . substr( $hash, 0, 12 ) . '_' . gmdate( 'YmdHi' );
		$count  = (int) get_transient( $bucket );
		if ( $count >= self::RATE_PER_MINUTE ) {
			if ( self::RATE_PER_MINUTE === $count ) {
				set_transient( $bucket, $count + 1, 120 );
				self::record(
					'',
					false,
					sprintf(
						/* translators: %s: number of requests allowed per minute */
						_n( 'more than %s request in one minute', 'more than %s requests in one minute', self::RATE_PER_MINUTE, 'bck-mcp' ),
						number_format_i18n( self::RATE_PER_MINUTE )
					),
					true
				);
			}
			return new \WP_Error( 'rate_limited', 'Too many requests for this token. Try again in a minute.', array( 'status' => 429 ) );
		}
		set_transient( $bucket, $count + 1, 120 );
		if ( ! $s['enabled'] ) {
			self::record( '', false, __( 'MCP server is switched off', 'bck-mcp' ), true );
			return new \WP_Error( 'mcp_disabled', 'The MCP server of this site is switched off.', array( 'status' => 403 ) );
		}
		if ( self::expired( $t ) ) {
			self::record( '', false, __( 'access token expired', 'bck-mcp' ), true );
			return new \WP_Error( 'api_key_expired', 'Token expired.', array( 'status' => 401 ) );
		}
		$used = get_option( self::USED_OPTION, array() );
		$used = is_array( $used ) ? $used : array();
		if ( time() - max( (int) $t['last_used'], isset( $used[ $hash ] ) ? (int) $used[ $hash ] : 0 ) > 300 ) {
			$used[ $hash ] = time();
			update_option( self::USED_OPTION, array_intersect_key( $used, $s['tokens'] ), false );
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* JSON-RPC                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * REST handler. MCP clients read English, so the response is built in en_US.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		$switched = switch_to_locale( 'en_US' );
		try {
			return self::dispatch( $request );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Router.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	private static function dispatch( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ! $body ) {
			return self::error( -32700, 'Parse error', null, 400 );
		}
		if ( array_keys( $body ) === range( 0, count( $body ) - 1 ) ) {
			return self::error( -32600, 'Invalid Request: batch requests are not supported', null, 400 );
		}
		$method = isset( $body['method'] ) ? $body['method'] : '';
		$params = isset( $body['params'] ) && is_array( $body['params'] ) ? $body['params'] : array();
		$has_id = array_key_exists( 'id', $body );
		$id     = $has_id ? $body['id'] : null;
		if ( ! isset( $body['jsonrpc'] ) || '2.0' !== $body['jsonrpc'] ) {
			return self::error( -32600, 'Invalid Request: jsonrpc must be "2.0"', $id, 400 );
		}
		if ( ! is_string( $method ) || '' === $method ) {
			return self::error( -32600, 'Invalid Request: method required', $id, 400 );
		}
		if ( ! $has_id ) {
			return new \WP_REST_Response( null, 202 ); // Notification, e.g. notifications/initialized.
		}
		$meta = isset( $params['_meta'] ) && is_array( $params['_meta'] ) ? $params['_meta'] : array();
		if ( isset( $meta['io.modelcontextprotocol/protocolVersion'] ) && 'initialize' !== $method ) {
			return self::modern( $request, $method, $params, $id, (string) $meta['io.modelcontextprotocol/protocolVersion'] );
		}
		return self::legacy( $request, $method, $params, $id );
	}

	/**
	 * Modern revisions: stateless, version and method also in headers.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $method  Method.
	 * @param array            $params  Params.
	 * @param mixed            $id      Id.
	 * @param string           $version Version.
	 * @return \WP_REST_Response
	 */
	private static function modern( $request, $method, $params, $id, $version ) {
		$hv = (string) $request->get_header( 'mcp_protocol_version' );
		if ( $hv !== $version ) {
			return self::error( -32020, 'Header mismatch: MCP-Protocol-Version header is missing or differs from the body', $id, 400 );
		}
		if ( ! in_array( $version, self::MODERN_VERSIONS, true ) ) {
			return self::error(
				-32022,
				'Unsupported protocol version',
				$id,
				400,
				array(
					'supported' => array_merge( self::MODERN_VERSIONS, self::LEGACY_VERSIONS ),
					'requested' => $version,
				)
			);
		}
		if ( (string) $request->get_header( 'mcp_method' ) !== $method ) {
			return self::error( -32020, 'Header mismatch: Mcp-Method header is missing or differs from the body', $id, 400 );
		}
		if ( 'tools/call' === $method ) {
			$hn = (string) $request->get_header( 'mcp_name' );
			if ( preg_match( '/^=\?base64\?(.*)\?=$/', $hn, $m ) ) {
				$hn = (string) base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			}
			if ( '' === $hn || ! isset( $params['name'] ) || $hn !== (string) $params['name'] ) {
				return self::error( -32020, 'Header mismatch: Mcp-Name header is missing or differs from the body', $id, 400 );
			}
		}
		switch ( $method ) {
			case 'server/discover':
				$r = self::success( self::discover(), $id );
				break;
			case 'tools/list':
				$r = self::success(
					array(
						'tools'      => self::tools(),
						'ttlMs'      => 300000,
						'cacheScope' => 'private',
					),
					$id
				);
				break;
			case 'tools/call':
				$r = self::call( $params, $id );
				break;
			default:
				return self::error( -32601, 'Method not found: ' . $method, $id, 404 );
		}
		$data = $r->get_data();
		if ( is_array( $data ) && isset( $data['result'] ) ) {
			$result               = (array) $data['result'];
			$result['resultType'] = 'complete';
			$mm                   = isset( $result['_meta'] ) && is_array( $result['_meta'] ) ? $result['_meta'] : array();

			$mm['io.modelcontextprotocol/serverInfo'] = self::server_info();

			$result['_meta'] = $mm;
			$data['result']  = $result;
			$r->set_data( $data );
		}
		return $r;
	}

	/**
	 * Legacy revisions: initialize handshake.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $method  Method.
	 * @param array            $params  Params.
	 * @param mixed            $id      Id.
	 * @return \WP_REST_Response
	 */
	private static function legacy( $request, $method, $params, $id ) {
		$hv = (string) $request->get_header( 'mcp_protocol_version' );
		if ( 'initialize' !== $method && '' !== $hv && ! in_array( $hv, array_merge( self::LEGACY_VERSIONS, self::MODERN_VERSIONS ), true ) ) {
			return self::error( -32600, 'Unsupported protocol version: ' . $hv, $id, 400 );
		}
		switch ( $method ) {
			case 'initialize':
				$req = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
				return self::success(
					array(
						'protocolVersion' => in_array( $req, self::LEGACY_VERSIONS, true ) ? $req : self::LEGACY_VERSIONS[0],
						'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
						'serverInfo'      => self::server_info(),
						'instructions'    => self::instructions(),
					),
					$id
				);
			case 'initialized':
			case 'ping':
				return self::success( new \stdClass(), $id );
			case 'server/discover':
				return self::success( self::discover(), $id );
			case 'tools/list':
				return self::success( array( 'tools' => self::tools() ), $id );
			case 'tools/call':
				return self::call( $params, $id );
			default:
				return self::error( -32601, 'Method not found: ' . $method, $id );
		}
	}

	/**
	 * Server identity.
	 *
	 * @return array
	 */
	private static function server_info() {
		return array(
			'name'    => 'bck-mcp Server',
			'title'   => 'bck-mcp ' . Google::site_label(),
			'version' => VERSION,
		);
	}

	/**
	 * Hints for the client.
	 *
	 * @return string
	 */
	private static function instructions() {
		return 'Encrypted WordPress backups of ' . Google::site_label() . '. Read-only: state of the nightly backups, '
			. 'the backups in Google Drive with sizes and checksums, the run log, and a check that all files are still in Drive. '
			. 'Nothing here can start, change or delete a backup. Dates are ISO 8601 in the site time zone.'
			. ( Hub::enabled() ? ' This site is the hub of several sites; hub_overview gives the state of all of them.' : '' );
	}

	/**
	 * Result of server/discover.
	 *
	 * @return array
	 */
	private static function discover() {
		return array(
			'supportedVersions' => array_merge( self::MODERN_VERSIONS, self::LEGACY_VERSIONS ),
			'capabilities'      => array( 'tools' => new \stdClass() ),
			'instructions'      => self::instructions(),
			'ttlMs'             => 3600000,
			'cacheScope'        => 'private',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Tools                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Tool list.
	 *
	 * @return array
	 */
	private static function tools() {
		$days = array(
			'type'                 => 'object',
			'properties'           => array(
				'days' => array(
					'type'        => 'integer',
					'description' => 'Backups of the last N days (default 14, max 200).',
					'minimum'     => 1,
					'maximum'     => 200,
				),
			),
			'additionalProperties' => false,
		);
		$defs = array(
			array( 'backup_status', 'Backup status', 'State of the backups: schedule and next run, running job, last run, Google connection, active key fingerprint, backups and space in Google Drive, week folders due for cleanup, last WP-Cron call, open problems.', array( 'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false ), true ),
			array( 'list_backups', 'List backups', 'Backups of a period with date, kind (full/daily), base backup, folder path in Drive, files with size, SHA-256 and MD5, upload state and last check. Also backups still waiting on the server.', $days, true ),
			array(
				'get_run_log',
				'Run log',
				'The newest runs (backup and upload): start, end, steps, who drove the steps, steps cut off by the server, durations, sizes, errors. No file names.',
				array(
					'type'                 => 'object',
					'properties'           => array(
						'count' => array(
							'type'        => 'integer',
							'description' => 'Number of runs, newest first (default 10, max 60).',
							'minimum'     => 1,
							'maximum'     => 60,
						),
					),
					'additionalProperties' => false,
				),
				true,
			),
			array( 'check_drive', 'Check Google Drive', 'Asks Google whether every file of the backups of the last N days is still in Drive with the same size and MD5. Reads only. Backups older than 3 months that are gone count as cleaned up.', $days, false ),
		);
		if ( Hub::enabled() ) {
			$defs[] = array( 'hub_overview', 'All sites (hub)', 'This site is the hub: state of every linked site as of the last look (morning check at 07:00 or the page "All sites"): state in five levels (ok, busy = a backup is being made, new = connected within the last day and no backup yet, warn, bad) with one sentence, newest backup, whether the hub confirmed it in Google Drive itself, whether the site answers, version. Reads only, asks no site.', array( 'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false ), true );
		}
		$out = array();
		foreach ( $defs as $d ) {
			$out[] = array(
				'name'        => $d[0],
				'title'       => $d[1],
				'description' => $d[2],
				'inputSchema' => $d[3],
				'annotations' => array(
					'title'           => $d[1],
					'readOnlyHint'    => true,
					'destructiveHint' => false,
					'idempotentHint'  => $d[4],
					'openWorldHint'   => ! $d[4],
				),
			);
		}
		return $out;
	}

	/**
	 * Call a tool.
	 *
	 * @param array $params Params.
	 * @param mixed $id     Id.
	 * @return \WP_REST_Response
	 */
	private static function call( $params, $id ) {
		$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		$args = isset( $params['arguments'] ) ? $params['arguments'] : array();
		if ( ! is_array( $args ) ) {
			return self::error( -32602, 'Invalid params: arguments must be an object', $id );
		}
		try {
			switch ( $name ) {
				case 'backup_status':
					$data = self::status();
					break;
				case 'list_backups':
					$data = self::list_backups( isset( $args['days'] ) ? (int) $args['days'] : 14 );
					break;
				case 'get_run_log':
					$data = self::run_log( isset( $args['count'] ) ? (int) $args['count'] : 10 );
					break;
				case 'hub_overview':
					if ( ! Hub::enabled() ) {
						self::record( $name, false, __( 'not a hub', 'bck-mcp' ) );
						return self::error( -32602, 'Unknown tool: ' . $name, $id );
					}
					$data = Hub::overview();
					break;
				case 'check_drive':
					$data = Upload_Job::check( isset( $args['days'] ) ? (int) $args['days'] : 14 );
					$data = self::times( $data );
					break;
				default:
					self::record( '' !== $name ? mb_substr( $name, 0, 60 ) : '(no name)', false, __( 'unknown tool', 'bck-mcp' ) );
					return self::error( -32602, 'Unknown tool: ' . $name, $id );
			}
		} catch ( \Throwable $e ) {
			self::record( $name, false, $e->getMessage() );
			return self::tool_result( array( 'error' => $e->getMessage() ), true, $id );
		}
		self::record( $name, true, '' );
		return self::tool_result( $data, false, $id );
	}

	/**
	 * The tools for the admin page: name => title, short text, asks Google.
	 *
	 * @return array
	 */
	public static function catalog() {
		return array(
			'backup_status' => array( __( 'Backup status', 'bck-mcp' ), __( 'Schedule and next run, running job, last run, connection to Google, active key, backups and space in Google Drive, last WP-Cron call, open problems.', 'bck-mcp' ), false ),
			'list_backups'  => array( __( 'List backups', 'bck-mcp' ), __( 'The backups of the last days with date, kind, folder in Google Drive, size and checksums of every file, state of the upload and of the last check.', 'bck-mcp' ), false ),
			'get_run_log'   => array( __( 'Run log', 'bck-mcp' ), __( 'The newest runs of backup and upload: start, end, steps, duration, size and errors.', 'bck-mcp' ), false ),
			'check_drive'   => array( __( 'Check Google Drive', 'bck-mcp' ), __( 'Asks Google whether every file of the backups of the last days is still in Drive with the same size and checksum. Changes nothing.', 'bck-mcp' ), true ),
			'hub_overview'  => array( __( 'All sites (hub only)', 'bck-mcp' ), __( 'Only when this site is the hub: the state of every linked site in one sentence, newest backup, whether it is confirmed in Google Drive, whether the site answers. Asks no site again.', 'bck-mcp' ), false ),
		);
	}

	/**
	 * ISO date or null.
	 *
	 * @param int $t Timestamp.
	 * @return string|null
	 */
	private static function iso( $t ) {
		return $t ? wp_date( 'c', (int) $t ) : null;
	}

	/**
	 * Turn the "time" timestamp of a result into an ISO date.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function times( $data ) {
		if ( isset( $data['time'] ) && is_int( $data['time'] ) ) {
			$data['time'] = self::iso( $data['time'] );
		}
		return $data;
	}

	/**
	 * Tool backup_status.
	 *
	 * @return array
	 */
	private static function status() {
		$s     = Schedule::settings();
		$st    = Schedule::state();
		$next  = Schedule::next_run();
		$job   = Engine::status();
		$runs  = Runs::latest( 1 );
		$sum   = Upload_Job::summary();
		$key   = Keys::active();
		$g     = Google::settings();
		$local = Backup_Job::local();
		$bytes = 0;
		$done  = 0;
		foreach ( $local as $b ) {
			$bytes += (int) $b['bytes'];
			$done  += $b['header'] ? 1 : 0;
		}
		$ticks = get_option( OPTION_TICKS, array() );
		$last  = 0;
		$n24   = 0;
		foreach ( is_array( $ticks ) ? $ticks : array() as $t ) {
			if ( isset( $t['s'], $t['t'] ) && 'wp-cron' === $t['s'] ) {
				$last = max( $last, (int) $t['t'] );
				$n24 += time() - (int) $t['t'] < DAY_IN_SECONDS ? 1 : 0;
			}
		}
		$check = Upload_Job::last_check();
		if ( $check ) {
			$check['time'] = self::iso( $check['time'] );
		}
		$mail = (array) $st['last_mail'];
		unset( $mail['to'] );
		if ( isset( $mail['time'] ) ) {
			$mail['time'] = self::iso( $mail['time'] );
		}
		return array(
			'site'        => Google::site_label(),
			'plugin'      => VERSION,
			'server_time' => wp_date( 'c' ),
			'schedule'    => array(
				'enabled'      => (bool) $s['enabled'],
				'time'         => $s['time'],
				'next_run'     => $next ? self::iso( $next['time'] ) : null,
				'next_kind'    => $next ? $next['kind'] : null,
				'due'          => $next ? (bool) $next['due'] : false,
				'attempt'      => (int) $st['attempt'],
				'last_success' => self::iso( (int) $st['last_success'] ),
			),
			'running_job' => 'running' === $job['status'] ? array(
				'type'    => $job['type'],
				'text'    => $job['text'],
				'started' => self::iso( $job['started'] ),
				'steps'   => $job['steps'],
			) : null,
			'last_run'    => $runs ? self::run_out( $runs[0] ) : null,
			'google'      => array(
				'connected'  => Google::is_connected(),
				'last_error' => (string) $g['last_error'],
			),
			'key'         => $key ? array(
				'fingerprint' => $key['fp'],
				'verified'    => self::iso( $key['verified'] ),
			) : null,
			'drive'       => array(
				'backups'    => $sum['backups'],
				'bytes'      => $sum['bytes'],
				'size_text'  => Selftest::size( $sum['bytes'] ),
				'oldest'     => self::iso( $sum['oldest'] ),
				'newest'     => self::iso( $sum['newest'] ),
				'cleanup'    => $sum['cleanup'],
				'last_check' => $check,
			),
			'server'      => array(
				'backups'         => $done,
				'bytes'           => $bytes,
				'pending_uploads' => count( Upload_Job::pending() ),
			),
			'wp_cron'     => array(
				'last_call' => self::iso( $last ),
				'calls_24h' => $n24,
			),
			'last_mail'   => $mail ? $mail : null,
			'problems'    => array_column( (array) Schedule::problems(), 'text' ),
		);
	}

	/**
	 * Tool list_backups.
	 *
	 * @param int $days Days.
	 * @return array
	 */
	private static function list_backups( $days ) {
		$days = max( 1, min( 200, $days ) );
		$from = time() - $days * DAY_IN_SECONDS;
		$out  = array();
		$idx  = Upload_Job::index();
		$g    = Google::settings();
		$dir  = Google::ROOT_NAME . '/' . ( '' !== (string) $g['folder_name'] ? (string) $g['folder_name'] : Google::default_folder_name() );
		foreach ( array_reverse( $idx, true ) as $id => $rec ) {
			if ( (int) $rec['time'] < $from ) {
				continue;
			}
			$parts = array();
			foreach ( (array) $rec['parts'] as $p ) {
				$parts[] = array(
					'name'   => $p['name'],
					'size'   => (int) $p['size'],
					'sha256' => (string) $p['sha256'],
					'md5'    => (string) $p['md5'],
				);
			}
			$c     = isset( $rec['check'] ) ? (array) $rec['check'] : array();
			$out[] = array(
				'id'          => $id,
				'kind'        => $rec['kind'],
				'base_id'     => $rec['base_id'],
				'created'     => $rec['created'],
				'in_drive'    => true,
				'path'        => $dir . '/' . $rec['path'],
				'uploaded'    => self::iso( $rec['uploaded'] ),
				'bytes'       => (int) $rec['bytes'],
				'fingerprint' => isset( $rec['fingerprint'] ) ? $rec['fingerprint'] : '',
				'check'       => array(
					'time'   => self::iso( isset( $c['time'] ) ? $c['time'] : 0 ),
					'status' => isset( $c['status'] ) ? $c['status'] : '',
					'text'   => isset( $c['text'] ) ? $c['text'] : '',
				),
				'parts'       => $parts,
			);
		}
		foreach ( Backup_Job::local() as $b ) {
			if ( ! $b['header'] || isset( $idx[ $b['id'] ] ) || Backup_Job::id_time( $b['id'] ) < $from ) {
				continue;
			}
			$out[] = array(
				'id'           => $b['id'],
				'kind'         => $b['header']['kind'],
				'base_id'      => $b['header']['base_id'],
				'created'      => $b['header']['created'],
				'in_drive'     => false,
				'drive_status' => $b['drive']['status'],
				'drive_error'  => (string) $b['drive']['error'],
				'bytes'        => (int) $b['bytes'],
			);
		}
		return array(
			'days'    => $days,
			'count'   => count( $out ),
			'backups' => $out,
		);
	}

	/**
	 * One run for the output.
	 *
	 * @param array $r Run.
	 * @return array
	 */
	private static function run_out( $r ) {
		foreach ( array( 'backup', 'upload' ) as $k ) {
			if ( is_array( $r[ $k ] ) ) {
				foreach ( array( 'start', 'end' ) as $tk ) {
					if ( isset( $r[ $k ][ $tk ] ) ) {
						$r[ $k ][ $tk ] = self::iso( $r[ $k ][ $tk ] );
					}
				}
			}
		}
		$r['start'] = self::iso( $r['start'] );
		$r['end']   = self::iso( $r['end'] );
		return $r;
	}

	/**
	 * Tool get_run_log.
	 *
	 * @param int $n Number of runs.
	 * @return array
	 */
	private static function run_log( $n ) {
		$n = max( 1, min( 60, $n ) );
		return array(
			'runs' => array_map( array( __CLASS__, 'run_out' ), Runs::latest( $n ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Responses                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Tool result as JSON text.
	 *
	 * @param array $data     Data.
	 * @param bool  $is_error Error.
	 * @param mixed $id       Id.
	 * @return \WP_REST_Response
	 */
	private static function tool_result( $data, $is_error, $id ) {
		return self::success(
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
					),
				),
				'isError' => (bool) $is_error,
			),
			$id
		);
	}

	/**
	 * JSON-RPC success.
	 *
	 * @param mixed $result Result.
	 * @param mixed $id     Id.
	 * @return \WP_REST_Response
	 */
	private static function success( $result, $id ) {
		$r = new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			200
		);
		$r->header( 'Content-Type', 'application/json' );
		return $r;
	}

	/**
	 * JSON-RPC error.
	 *
	 * @param int    $code    Code.
	 * @param string $message Message.
	 * @param mixed  $id      Id.
	 * @param int    $status  HTTP status.
	 * @param mixed  $data    Extra data.
	 * @return \WP_REST_Response
	 */
	private static function error( $code, $message, $id, $status = 200, $data = null ) {
		$e = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( null !== $data ) {
			$e['data'] = $data;
		}
		$r = new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => $e,
			),
			$status
		);
		$r->header( 'Content-Type', 'application/json' );
		return $r;
	}
}

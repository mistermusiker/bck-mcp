<?php
/**
 * Google Drive connection: OAuth with PKCE, token refresh, folder and resumable upload.
 *
 * The app secret is not in the plugin. The bck-mcp Gateway (folder bck-gateway on grp.solutions
 * and grpservice.de) holds it: Google sends the browser back to the gateway's relay.php, and the
 * plugin asks the gateway's token.php whenever Google needs the secret (first connection, token
 * refresh). The plugin tries the gateways in turn, the last one that worked first.
 *
 * Scope is drive.file only: the plugin sees nothing but the files it created itself. There is
 * deliberately no delete call anywhere in this plugin.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google OAuth and Drive API.
 */
class Google {

	const OPTION     = 'bck_mcp_google';
	const ROOT_NAME  = 'bck-mcp';
	const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	const API        = 'https://www.googleapis.com/drive/v3';
	const UPLOAD     = 'https://www.googleapis.com/upload/drive/v3/files';
	const SCOPE      = 'https://www.googleapis.com/auth/drive.file';
	const E_NET      = 599; // Exception code for "Google not reachable" (network, timeout).

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'rest_routes' ) );
	}

	/**
	 * Public route (the gateway sends the browser here after the Google sign-in, no login cookie
	 * check possible): the callback only acts on a valid one-time state created by an
	 * administrator of this site in the last 10 minutes.
	 */
	public static function rest_routes() {
		register_rest_route(
			'bck-mcp/v1',
			'/google/callback',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_callback' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Stored settings with defaults. Secret, refresh and access token are encrypted.
	 *
	 * @return array
	 */
	public static function settings() {
		$defaults = array(
			'refresh_token' => '',
			'access_token'  => '',
			'expires'       => 0,
			'email'         => '',
			'connected'     => 0,
			'api_ok'        => null,
			'folder_id'     => '',
			'folder_name'   => '',
			'root_id'       => '',
			'probe'         => array(),
			'big_probe'     => array(),
			'last_error'    => '',
			'gateway'       => '',
		);
		$stored   = get_option( self::OPTION, array() );
		return array_merge( $defaults, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Merge changes into the stored settings.
	 *
	 * @param array $changes Changes.
	 */
	public static function save( $changes ) {
		update_option( self::OPTION, array_merge( self::settings(), $changes ), false );
	}

	/**
	 * The gateways, in the order to try: the one that answered last first.
	 *
	 * @return string[] Base addresses without trailing slash.
	 */
	public static function gateways() {
		$app  = self::app();
		$list = array_values( array_filter( array_map( 'strval', (array) $app['gateways'] ) ) );
		$last = (string) self::settings()['gateway'];
		if ( '' !== $last && in_array( $last, $list, true ) ) {
			$list = array_values( array_unique( array_merge( array( $last ), $list ) ) );
		}
		return $list;
	}

	/**
	 * Relay address of a gateway; registered with Google as redirect URI.
	 *
	 * @param string $gateway Base address.
	 * @return string
	 */
	public static function relay_url( $gateway ) {
		return rtrim( $gateway, '/' ) . '/relay.php';
	}

	/**
	 * Host of a gateway for messages, e.g. grp.solutions.
	 *
	 * @param string $gateway Base address.
	 * @return string
	 */
	public static function gateway_host( $gateway ) {
		$host = wp_parse_url( $gateway, PHP_URL_HOST );
		return is_string( $host ) ? $host : $gateway;
	}

	/**
	 * Ask a gateway how it is (index.php): reachable, ready, same Google app.
	 *
	 * @param string $gateway Base address.
	 * @return array ok (bool), ready (bool), same (bool), ms (int), text (why not ok).
	 */
	public static function gateway_status( $gateway ) {
		$t0  = microtime( true );
		$res = wp_remote_get(
			rtrim( $gateway, '/' ) . '/index.php', // nginx does not serve index.php for a bare folder.
			array(
				'timeout'     => 8,
				'redirection' => 0,
			)
		);
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		$out = array(
			'ok'    => false,
			'ready' => false,
			'same'  => false,
			'ms'    => $ms,
			'text'  => '',
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the request */
			$out['text'] = sprintf( __( 'not reachable: %s', 'bck-mcp' ), $res->get_error_message() );
			return $out;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		// Gateways before 1.0.1 still answer with the name in capitals.
		if ( 200 !== $code || ! is_array( $data ) || ! isset( $data['service'] ) || 0 !== strcasecmp( 'bck-mcp Gateway', (string) $data['service'] ) ) {
			/* translators: %d: HTTP status code */
			$out['text'] = sprintf( __( 'does not answer as bck-mcp Gateway (HTTP %d)', 'bck-mcp' ), $code );
			return $out;
		}
		$out['ready'] = ! empty( $data['ready'] );
		$out['same']  = isset( $data['client_id'] ) && self::client_id() === (string) $data['client_id'];
		$out['ok']    = $out['ready'] && $out['same'];
		if ( ! $out['ready'] ) {
			$out['text'] = __( 'reachable, but not set up (config.php missing or incomplete)', 'bck-mcp' );
		} elseif ( ! $out['same'] ) {
			$out['text'] = __( 'belongs to a different Google app than this plugin', 'bck-mcp' );
		}
		return $out;
	}

	/**
	 * Where the gateway forwards the sign-in result for this site.
	 *
	 * @return string
	 */
	public static function callback_url() {
		return rest_url( 'bck-mcp/v1/google/callback' );
	}

	/**
	 * Short label of this site, e.g. example.com or example.com-blog.
	 *
	 * @return string
	 */
	public static function site_label() {
		return self::label_for( home_url() );
	}

	/**
	 * Short label of an address, as the folder of a site in Google Drive is named.
	 *
	 * @param string $url Home address, e.g. https://example.com/blog.
	 * @return string E.g. example.com-blog.
	 */
	public static function label_for( $url ) {
		$parts = wp_parse_url( (string) $url );
		$label = isset( $parts['host'] ) ? $parts['host'] : 'website';
		if ( ! empty( $parts['path'] ) && '/' !== $parts['path'] ) {
			$label .= '-' . str_replace( '/', '-', trim( $parts['path'], '/' ) );
		}
		return $label;
	}

	/**
	 * Name of the folder of this site inside the bck-mcp folder.
	 *
	 * @return string
	 */
	public static function default_folder_name() {
		return self::site_label();
	}

	/**
	 * Credentials of the shared Google app (includes/google-app.php; app "bck-mcp", project
	 * bck-mcp). One app for all sites; each site still connects on its own and gets its own
	 * access. bck-mcp only sees in Drive what this app created, so every site and the hub must
	 * use the same app.
	 *
	 * @return array array( client_id, project, gateways ).
	 */
	public static function app() {
		static $app = null;
		if ( null === $app ) {
			$file = BCK_MCP_DIR . 'includes/google-app.php';
			$data = is_readable( $file ) ? include $file : array();
			$app  = array_merge(
				array(
					'client_id' => '',
					'project'   => '',
					'gateways'  => array(),
				),
				is_array( $data ) ? $data : array()
			);
		}
		return $app;
	}

	/**
	 * The plugin knows the app and at least one gateway.
	 *
	 * @return bool
	 */
	public static function has_credentials() {
		$app = self::app();
		return '' !== $app['client_id'] && ! empty( $app['gateways'] );
	}

	/**
	 * Client ID of the shared app.
	 *
	 * @return string
	 */
	private static function client_id() {
		$app = self::app();
		return (string) $app['client_id'];
	}

	/**
	 * A refresh token is stored.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$s = self::settings();
		return '' !== $s['refresh_token'];
	}

	/**
	 * Link to a Drive folder.
	 *
	 * @param string $id Folder id.
	 * @return string
	 */
	public static function folder_url( $id ) {
		return 'https://drive.google.com/drive/folders/' . rawurlencode( $id );
	}

	/* ------------------------------------------------------------------ */
	/* OAuth                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Base64url without padding.
	 *
	 * @param string $bin Binary.
	 * @return string
	 */
	private static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decode base64url without padding.
	 *
	 * @param string $text Text.
	 * @return string Empty on invalid input.
	 */
	private static function b64url_decode( $text ) {
		$bin = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $bin ? '' : $bin;
	}

	/**
	 * Split a state "<nonce>.<target>". The gateway forwards to the target; this site only
	 * accepts a nonce it created itself (one-time transient), and Google hands out the access
	 * only with the PKCE verifier that never left this site.
	 *
	 * @param string $state State from Google.
	 * @return array|null array( nonce, target ) or null.
	 */
	private static function parse_state( $state ) {
		$parts = explode( '.', $state );
		if ( 2 !== count( $parts ) || ! preg_match( '/^[a-f0-9]{32}$/', $parts[0] ) ) {
			return null;
		}
		$target = self::b64url_decode( $parts[1] );
		if ( '' === $target ) {
			return null;
		}
		return array(
			'nonce'  => $parts[0],
			'target' => $target,
		);
	}

	/**
	 * Google sign-in URL with one-time state and PKCE. Uses the first gateway that is ready;
	 * the state carries the callback of this site so the gateway knows where to forward.
	 *
	 * @param string $back Page to come back to: 'setup' (Setup) or '' (Settings).
	 * @return string
	 * @throws \RuntimeException When no gateway is ready.
	 */
	public static function auth_url( $back = '' ) {
		$gateway = '';
		$why     = array();
		foreach ( self::gateways() as $g ) {
			$st = self::gateway_status( $g );
			if ( $st['ok'] ) {
				$gateway = $g;
				break;
			}
			$why[] = self::gateway_host( $g ) . ' ' . $st['text'];
		}
		if ( '' === $gateway ) {
			/* translators: %s: list of the sign-in services and why each is not ready */
			throw new \RuntimeException( sprintf( __( 'No sign-in service is ready (%s). Please connect again later.', 'bck-mcp' ), implode( '; ', $why ) ) );
		}
		$nonce    = bin2hex( random_bytes( 16 ) );
		$state    = $nonce . '.' . self::b64url( self::callback_url() );
		$verifier = self::b64url( random_bytes( 48 ) );
		set_transient(
			'bck_mcp_oauth_' . $nonce,
			array(
				'verifier' => $verifier,
				'user'     => get_current_user_id(),
				'back'     => 'setup' === $back ? 'setup' : '',
				'relay'    => self::relay_url( $gateway ),
			),
			10 * MINUTE_IN_SECONDS
		);
		$query = array(
			'client_id'              => self::client_id(),
			'redirect_uri'           => self::relay_url( $gateway ),
			'response_type'          => 'code',
			'scope'                  => self::SCOPE,
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'false',
			'state'                  => $state,
			'code_challenge'         => self::b64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method'  => 'S256',
		);
		return self::AUTH_URL . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Query parameter as the browser sent it. WordPress removes "error" from $_GET whenever a
	 * permalink rule matches, /wp-json/ included (WP::parse_request), so Google's
	 * "error=access_denied" would get lost; the raw query string still has it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $key     Parameter name.
	 * @return string
	 */
	private static function query_param( $request, $key ) {
		$value = $request->get_param( $key );
		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}
		$raw = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed below, values are only compared or forwarded encoded.
		$vars = array();
		parse_str( $raw, $vars );
		return ( isset( $vars[ $key ] ) && is_string( $vars[ $key ] ) ) ? $vars[ $key ] : '';
	}

	/**
	 * The gateway forwards the browser here after consent.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function rest_callback( $request ) {
		$parsed = self::parse_state( (string) $request->get_param( 'state' ) );
		$nonce  = $parsed ? $parsed['nonce'] : '';
		$data   = '' !== $nonce ? get_transient( 'bck_mcp_oauth_' . $nonce ) : false;
		if ( false !== $data ) {
			delete_transient( 'bck_mcp_oauth_' . $nonce );
		}
		$error = self::query_param( $request, 'error' );
		$code  = self::query_param( $request, 'code' );

		if ( ! is_array( $data ) ) {
			self::back( 'state' );
		}
		$page = isset( $data['back'] ) ? (string) $data['back'] : '';
		if ( '' !== $error || '' === $code ) {
			self::back( 'access_denied' === $error ? 'denied' : 'google', $page );
		}
		try {
			self::exchange_code( $code, $data['verifier'], isset( $data['relay'] ) ? (string) $data['relay'] : '' );
		} catch ( \Throwable $e ) {
			self::save( array( 'last_error' => $e->getMessage() ) );
			self::back( self::is_connected() ? 'connected_error' : 'exchange', $page );
		}
		self::back( 'connected', $page );
	}

	/**
	 * Back to the page the sign-in started from: Setup or Settings.
	 *
	 * @param string $result Result code for the notice.
	 * @param string $page   'setup' or ''.
	 */
	public static function back( $result, $page = '' ) {
		$slug = 'setup' === $page ? Admin_Setup::SLUG : Admin_Settings::SLUG;
		$hash = 'setup' === $page ? '#bck-setup-google' : '#bck-google';
		wp_safe_redirect( add_query_arg( 'bck_mcp_google', $result, admin_url( 'admin.php?page=' . $slug ) ) . $hash );
		exit;
	}

	/**
	 * Exchange the authorization code for tokens, then read the account.
	 *
	 * @param string $code     Authorization code.
	 * @param string $verifier PKCE verifier.
	 * @param string $relay    Redirect URI the sign-in used (relay.php of a gateway).
	 * @throws \RuntimeException On failure.
	 */
	private static function exchange_code( $code, $verifier, $relay ) {
		$data = self::token_request(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $verifier,
				'redirect_uri'  => $relay,
			)
		);
		if ( empty( $data['refresh_token'] ) ) {
			throw new \RuntimeException( __( 'Google did not grant lasting access. Please click "Disconnect" and connect again.', 'bck-mcp' ) );
		}
		self::save(
			array(
				'refresh_token' => Secrets::encrypt( $data['refresh_token'] ),
				'access_token'  => Secrets::encrypt( $data['access_token'] ),
				'expires'       => time() + (int) $data['expires_in'],
				'connected'     => time(),
				'last_error'    => '',
			)
		);
		self::check_account();
	}

	/**
	 * Ask a gateway for a token: the first gateway that answers for Google gets the job; a
	 * gateway that is unreachable, not ready, overloaded or cannot reach Google is skipped.
	 * Remembers the gateway that answered, so it is asked first next time.
	 *
	 * @param array $fields grant_type and its fields (never the app secret, the gateway adds it).
	 * @return array Token data.
	 * @throws \RuntimeException When no gateway answers, or with Google's answer.
	 */
	private static function token_request( $fields ) {
		$why = array();
		foreach ( self::gateways() as $g ) {
			$res = wp_remote_post(
				rtrim( $g, '/' ) . '/token.php',
				array(
					'timeout'     => 25,
					'redirection' => 0,
					'body'        => $fields,
				)
			);
			if ( is_wp_error( $res ) ) {
				/* translators: %s: host of the sign-in service, e.g. grp.solutions */
				$why[] = sprintf( __( '%s not reachable', 'bck-mcp' ), self::gateway_host( $g ) );
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$err  = ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) ? $data['error'] : '';
			if ( ! is_array( $data ) || $code >= 500 || 429 === $code || 405 === $code || in_array( $err, array( 'gateway_not_ready', 'too_many_requests', 'google_unreachable', 'google_bad_answer' ), true ) ) {
				if ( '' !== $err ) {
					/* translators: 1: host of the sign-in service, e.g. grp.solutions, 2: error code it sent, e.g. too_many_requests */
					$why[] = sprintf( __( '%1$s reports %2$s', 'bck-mcp' ), self::gateway_host( $g ), $err );
				} else {
					/* translators: 1: host of the sign-in service, e.g. grp.solutions, 2: HTTP status code */
					$why[] = sprintf( __( '%1$s answers with HTTP %2$d', 'bck-mcp' ), self::gateway_host( $g ), $code );
				}
				continue;
			}
			if ( self::settings()['gateway'] !== $g ) {
				self::save( array( 'gateway' => $g ) );
			}
			return self::token_response( $res );
		}
		/* translators: %s: list of the sign-in services and why each failed */
		$text = __( 'No sign-in service is reachable (%s). The backups wait on the server and are uploaded as soon as a sign-in service answers again.', 'bck-mcp' );
		throw new \RuntimeException( sprintf( $text, implode( '; ', $why ) ), self::E_NET );
	}

	/**
	 * Parse a token answer (Google's answer, passed on by the gateway).
	 *
	 * @param array|\WP_Error $res Response.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	private static function token_response( $res ) {
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the request */
			throw new \RuntimeException( sprintf( __( 'Google is not reachable: %s', 'bck-mcp' ), $res->get_error_message() ), self::E_NET );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 500 ) {
			/* translators: %d: HTTP status code */
			throw new \RuntimeException( sprintf( __( 'Google reports HTTP %d during sign-in.', 'bck-mcp' ), $code ), $code );
		}
		if ( 200 !== $code || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$err = ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) ? $data['error'] : 'HTTP ' . $code;
			$map = array(
				'invalid_client'        => __( 'The credentials of the Google app in the sign-in service are wrong (config.php of the gateway). Please report this at github.com/mistermusiker/bck-mcp/issues.', 'bck-mcp' ),
				'unauthorized_client'   => __( 'The Google app is set up wrongly (client type). Please report this at github.com/mistermusiker/bck-mcp/issues.', 'bck-mcp' ),
				'invalid_grant'         => __( 'Google no longer accepts the access. It was revoked or has expired, for example because the app was still set to "Testing". Please connect again.', 'bck-mcp' ),
				'redirect_uri_mismatch' => __( 'The return address of the sign-in service is not registered in the Google app. Please report this at github.com/mistermusiker/bck-mcp/issues.', 'bck-mcp' ),
				'invalid_request'       => __( 'The sign-in service refused the request. Please connect again.', 'bck-mcp' ),
			);
			/* translators: %s: error code from Google, e.g. invalid_scope */
			throw new \RuntimeException( isset( $map[ $err ] ) ? $map[ $err ] : sprintf( __( 'Google reports: %s', 'bck-mcp' ), $err ) );
		}
		return $data;
	}

	/**
	 * Valid access token, refreshed when needed.
	 *
	 * @return string
	 * @throws \RuntimeException When not connected or the refresh fails.
	 */
	public static function access_token() {
		$s = self::settings();
		if ( '' === $s['refresh_token'] ) {
			throw new \RuntimeException( __( 'Not connected to Google.', 'bck-mcp' ) );
		}
		if ( '' !== $s['access_token'] && (int) $s['expires'] > time() + 120 ) {
			$token = Secrets::decrypt( $s['access_token'] );
			if ( '' !== $token ) {
				return $token;
			}
		}
		$refresh = Secrets::decrypt( $s['refresh_token'] );
		if ( '' === $refresh ) {
			throw new \RuntimeException( __( 'The stored access cannot be decrypted; the keys in wp-config.php were probably changed. Please connect again.', 'bck-mcp' ) );
		}
		try {
			$data = self::token_request(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $refresh,
				)
			);
		} catch ( \RuntimeException $e ) {
			self::save( array( 'last_error' => $e->getMessage() ) );
			throw $e;
		}
		self::save(
			array(
				'access_token' => Secrets::encrypt( $data['access_token'] ),
				'expires'      => time() + (int) $data['expires_in'],
			)
		);
		return $data['access_token'];
	}

	/**
	 * Revoke the access at Google and forget the tokens. The folder id is kept.
	 */
	public static function disconnect() {
		$s       = self::settings();
		$refresh = Secrets::decrypt( $s['refresh_token'] );
		if ( '' !== $refresh ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout' => 15,
					'body'    => array( 'token' => $refresh ),
				)
			);
		}
		self::save(
			array(
				'refresh_token' => '',
				'access_token'  => '',
				'expires'       => 0,
				'email'         => '',
				'connected'     => 0,
				'api_ok'        => null,
				'last_error'    => '',
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Drive API                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * One API call. Throws a RuntimeException with a plain (translated) message and the HTTP code.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $url     URL.
	 * @param array|null  $json    JSON body.
	 * @param array       $headers Extra headers.
	 * @param string|null $raw     Raw body.
	 * @return array array( code, data, res ).
	 * @throws \RuntimeException On failure.
	 */
	public static function api( $method, $url, $json = null, $headers = array(), $raw = null ) {
		$args = array(
			'method'      => $method,
			'timeout'     => 60,
			'redirection' => 0,
			'headers'     => array_merge( array( 'Authorization' => 'Bearer ' . self::access_token() ), $headers ),
		);
		if ( null !== $json ) {
			$args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
			$args['body']                    = wp_json_encode( $json );
		} elseif ( null !== $raw ) {
			$args['body'] = $raw;
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the request */
			throw new \RuntimeException( sprintf( __( 'Google is not reachable: %s', 'bck-mcp' ), $res->get_error_message() ), self::E_NET );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$data = is_array( $data ) ? $data : array();
		if ( $code >= 400 ) {
			$reason = isset( $data['error']['errors'][0]['reason'] ) ? (string) $data['error']['errors'][0]['reason'] : '';
			if ( 403 === $code && in_array( $reason, array( 'rateLimitExceeded', 'userRateLimitExceeded' ), true ) ) {
				$code = 429; // Too many requests: worth a retry after a pause.
			}
			throw new \RuntimeException( self::api_error_text( $code, $data ), $code );
		}
		return array(
			'code' => $code,
			'data' => $data,
			'res'  => $res,
		);
	}

	/**
	 * Plain text for a Drive API error.
	 *
	 * @param int   $code HTTP code.
	 * @param array $data Decoded body.
	 * @return string
	 */
	private static function api_error_text( $code, $data ) {
		$reason  = isset( $data['error']['errors'][0]['reason'] ) ? (string) $data['error']['errors'][0]['reason'] : '';
		$message = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
		if ( 'accessNotConfigured' === $reason || false !== strpos( $message, 'has not been used in project' ) || false !== strpos( $message, 'it is disabled' ) ) {
			return __( 'The Google Drive API is not switched on in the project of the Google app. Please report this at github.com/mistermusiker/bck-mcp/issues.', 'bck-mcp' );
		}
		if ( 401 === $code ) {
			return __( 'Google did not accept the sign-in. Please connect again.', 'bck-mcp' );
		}
		if ( 404 === $code ) {
			return __( 'Google cannot find the file or folder.', 'bck-mcp' );
		}
		if ( in_array( $reason, array( 'storageQuotaExceeded', 'quotaExceeded' ), true ) ) {
			return __( 'The storage in Google Drive is full. Make room there. Then the plugin tries the upload again by itself, every 30 minutes, up to 6 times a day.', 'bck-mcp' );
		}
		if ( '' !== $message ) {
			/* translators: 1: HTTP status code, 2: error message from Google */
			return sprintf( __( 'Google reports HTTP %1$d: %2$s', 'bck-mcp' ), $code, $message );
		}
		/* translators: %d: HTTP status code */
		return sprintf( __( 'Google reports HTTP %d', 'bck-mcp' ), $code );
	}

	/**
	 * Read the connected account; proves that the Drive API is switched on.
	 *
	 * @return string E-mail address.
	 * @throws \RuntimeException On failure.
	 */
	public static function check_account() {
		try {
			$r     = self::api( 'GET', self::API . '/about?fields=' . rawurlencode( 'user(emailAddress,displayName)' ) );
			$email = isset( $r['data']['user']['emailAddress'] ) ? sanitize_email( $r['data']['user']['emailAddress'] ) : '';
			self::save(
				array(
					'email'      => $email,
					'api_ok'     => true,
					'last_error' => '',
				)
			);
			return $email;
		} catch ( \RuntimeException $e ) {
			self::save(
				array(
					'api_ok'     => false,
					'last_error' => $e->getMessage(),
				)
			);
			throw $e;
		}
	}

	/**
	 * Folder of this site: bck-mcp/<site label> at the top of My Drive. The stored folder is
	 * found by its id, so it may be moved or renamed in Drive. Several sites connected to the
	 * same Google account share the bck-mcp folder.
	 *
	 * @return string Folder id.
	 * @throws \RuntimeException On failure.
	 */
	public static function ensure_folder() {
		$s = self::settings();
		if ( '' !== $s['folder_id'] ) {
			try {
				$r = self::api( 'GET', self::API . '/files/' . rawurlencode( $s['folder_id'] ) . '?fields=id,name,trashed' );
				if ( empty( $r['data']['trashed'] ) ) {
					if ( isset( $r['data']['name'] ) && $r['data']['name'] !== $s['folder_name'] ) {
						self::save( array( 'folder_name' => (string) $r['data']['name'] ) );
					}
					return $s['folder_id'];
				}
			} catch ( \RuntimeException $e ) {
				if ( 404 !== $e->getCode() ) {
					throw $e;
				}
			}
		}
		$root = '' !== (string) $s['root_id'] && self::folder_alive( (string) $s['root_id'] ) ? (string) $s['root_id'] : '';
		if ( '' === $root ) {
			foreach ( self::list_folder( 'root', self::ROOT_NAME ) as $f ) {
				if ( isset( $f['mimeType'] ) && 'application/vnd.google-apps.folder' === $f['mimeType'] ) {
					$root = (string) $f['id'];
					break;
				}
			}
		}
		if ( '' === $root ) {
			$root = self::create_folder( self::ROOT_NAME, 'root' );
		}
		$site = self::ensure_child( $root, self::default_folder_name() );
		self::save(
			array(
				'root_id'     => $root,
				'folder_id'   => $site,
				'folder_name' => self::default_folder_name(),
			)
		);
		return $site;
	}

	/**
	 * After a move: give the folder of this site the name of the new address, so a fresh
	 * installation under that address finds its backups again. Only a folder that still bears
	 * the name of the old address is renamed; a name chosen by hand stays. The folder is found by
	 * its id, so renaming changes nothing else.
	 *
	 * @param string $from Old home address.
	 * @return string New name, '' when nothing was renamed.
	 * @throws \RuntimeException On failure.
	 */
	public static function rename_after_move( $from ) {
		$s   = self::settings();
		$old = self::label_for( $from );
		$new = self::site_label();
		if ( ! self::is_connected() || '' === (string) $s['folder_id'] || $old === $new || (string) $s['folder_name'] !== $old ) {
			return '';
		}
		self::api( 'PATCH', self::API . '/files/' . rawurlencode( (string) $s['folder_id'] ) . '?fields=id,name', array( 'name' => $new ) );
		self::save( array( 'folder_name' => $new ) );
		return $new;
	}

	/**
	 * A folder still exists and is not in the bin.
	 *
	 * @param string $id Folder id.
	 * @return bool
	 * @throws \RuntimeException On failures other than "not found".
	 */
	public static function folder_alive( $id ) {
		try {
			$r = self::api( 'GET', self::API . '/files/' . rawurlencode( $id ) . '?fields=id,trashed' );
			return empty( $r['data']['trashed'] );
		} catch ( \RuntimeException $e ) {
			if ( 404 === $e->getCode() ) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Create a folder inside another folder.
	 *
	 * @param string $name   Folder name.
	 * @param string $parent Parent folder id.
	 * @return string Folder id.
	 * @throws \RuntimeException On failure.
	 */
	public static function create_folder( $name, $parent ) {
		$r = self::api(
			'POST',
			self::API . '/files?fields=id,name',
			array(
				'name'     => $name,
				'mimeType' => 'application/vnd.google-apps.folder',
				'parents'  => array( $parent ),
			)
		);
		if ( empty( $r['data']['id'] ) ) {
			throw new \RuntimeException( __( 'Google did not create the folder.', 'bck-mcp' ) );
		}
		return (string) $r['data']['id'];
	}

	/**
	 * Start a resumable upload.
	 *
	 * @param string $name   File name in Drive.
	 * @param int    $size   Size in bytes.
	 * @param string $parent Folder id.
	 * @return string Session URI.
	 * @throws \RuntimeException On failure.
	 */
	public static function start_upload( $name, $size, $parent ) {
		$r        = self::api(
			'POST',
			self::UPLOAD . '?uploadType=resumable&fields=' . rawurlencode( 'id,name,size,md5Checksum' ),
			array(
				'name'    => $name,
				'parents' => array( $parent ),
			),
			array(
				'X-Upload-Content-Type'   => 'application/octet-stream',
				'X-Upload-Content-Length' => (string) $size,
			)
		);
		$location = wp_remote_retrieve_header( $r['res'], 'location' );
		$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
		if ( 0 !== strpos( $location, 'https://' ) ) {
			throw new \RuntimeException( __( 'Google did not return an upload address.', 'bck-mcp' ) );
		}
		return $location;
	}

	/**
	 * Upload one chunk. Chunks must be multiples of 256 KB except the last one.
	 *
	 * @param string $session Session URI.
	 * @param string $file    Local file.
	 * @param int    $offset  Start byte.
	 * @param int    $length  Bytes to send.
	 * @param int    $total   File size.
	 * @return array array( done, next, file ).
	 * @throws \RuntimeException On failure.
	 */
	public static function upload_chunk( $session, $file, $offset, $length, $total ) {
		$h = fopen( $file, 'rb' );
		if ( ! $h ) {
			throw new \RuntimeException( __( 'The file for the upload cannot be read.', 'bck-mcp' ) );
		}
		fseek( $h, $offset );
		$bytes = (string) fread( $h, $length );
		fclose( $h );
		$len = strlen( $bytes );
		$r   = self::api(
			'PUT',
			$session,
			null,
			array(
				'Content-Type'  => 'application/octet-stream',
				'Content-Range' => 'bytes ' . $offset . '-' . ( $offset + $len - 1 ) . '/' . $total,
			),
			$bytes
		);
		return self::upload_answer( $r, $total );
	}

	/**
	 * Ask Google how much of a resumable upload has arrived, e.g. after a step was cut off.
	 *
	 * @param string $session Session URI.
	 * @param int    $total   File size.
	 * @return array array( done, next, file ).
	 * @throws \RuntimeException On failure; code 404 or 410 when the session has expired.
	 */
	public static function upload_status( $session, $total ) {
		$r = self::api(
			'PUT',
			$session,
			null,
			array(
				'Content-Length' => '0',
				'Content-Range'  => 'bytes */' . $total,
			),
			''
		);
		return self::upload_answer( $r, $total );
	}

	/**
	 * Read the answer of a chunk or status request: 308 means "go on at next".
	 *
	 * @param array $r     Result of api().
	 * @param int   $total File size.
	 * @return array array( done, next, file ).
	 */
	private static function upload_answer( $r, $total ) {
		if ( 308 === $r['code'] ) {
			$range = wp_remote_retrieve_header( $r['res'], 'range' );
			$range = is_array( $range ) ? (string) reset( $range ) : (string) $range;
			$next  = preg_match( '/bytes=0-(\d+)/', $range, $m ) ? (int) $m[1] + 1 : 0;
			return array(
				'done' => false,
				'next' => $next,
				'file' => array(),
			);
		}
		return array(
			'done' => true,
			'next' => $total,
			'file' => $r['data'],
		);
	}

	/**
	 * Files and folders directly inside a folder (only those the plugin created, drive.file).
	 *
	 * @param string $folder Folder id.
	 * @param string $name   Only entries with this name ('' for all).
	 * @return array List of id, name, size, md5Checksum, mimeType.
	 * @throws \RuntimeException On failure.
	 */
	public static function list_folder( $folder, $name = '' ) {
		$q = "'" . self::q( $folder ) . "' in parents and trashed = false";
		if ( '' !== $name ) {
			$q .= " and name = '" . self::q( $name ) . "'";
		}
		return self::files_where( $q, $name );
	}

	/**
	 * Folders with this name anywhere in Drive (only those the plugin created, drive.file), for
	 * example the folder of this site after the plugin was installed again.
	 *
	 * @param string $name Folder name.
	 * @return array List of id, name, size, md5Checksum, mimeType.
	 * @throws \RuntimeException On failure.
	 */
	public static function find_folders( $name ) {
		return self::files_where( "name = '" . self::q( $name ) . "' and mimeType = 'application/vnd.google-apps.folder' and trashed = false", $name );
	}

	/**
	 * Files and folders matching a Drive query, all pages.
	 *
	 * @param string $q    Drive query.
	 * @param string $name Only entries with exactly this name ('' for all).
	 * @return array List of id, name, size, md5Checksum, mimeType.
	 * @throws \RuntimeException On failure.
	 */
	private static function files_where( $q, $name ) {
		$out   = array();
		$token = '';
		do {
			$url = self::API . '/files?pageSize=1000&fields=' . rawurlencode( 'nextPageToken,files(id,name,size,md5Checksum,mimeType)' )
				. '&q=' . rawurlencode( $q ) . ( '' !== $token ? '&pageToken=' . rawurlencode( $token ) : '' );
			$r   = self::api( 'GET', $url );
			foreach ( isset( $r['data']['files'] ) ? (array) $r['data']['files'] : array() as $f ) {
				// Drive may compare names without case; a folder "BCK-MCP" is not "bck-mcp".
				if ( is_array( $f ) && isset( $f['id'], $f['name'] ) && ( '' === $name || $name === (string) $f['name'] ) ) {
					$out[] = $f;
				}
			}
			$token = isset( $r['data']['nextPageToken'] ) ? (string) $r['data']['nextPageToken'] : '';
		} while ( '' !== $token );
		return $out;
	}

	/**
	 * Subfolder with this name, created when missing.
	 *
	 * @param string $parent Parent folder id.
	 * @param string $name   Folder name.
	 * @return string Folder id.
	 * @throws \RuntimeException On failure.
	 */
	public static function ensure_child( $parent, $name ) {
		foreach ( self::list_folder( $parent, $name ) as $f ) {
			if ( isset( $f['mimeType'] ) && 'application/vnd.google-apps.folder' === $f['mimeType'] ) {
				return (string) $f['id'];
			}
		}
		return self::create_folder( $name, $parent );
	}

	/**
	 * Download a piece of a file the plugin uploaded (the restore fetches backups this way).
	 *
	 * @param string $file_id File id in Google Drive.
	 * @param int    $offset  First byte.
	 * @param int    $length  Number of bytes.
	 * @return string The bytes; fewer than asked for at the end of the file.
	 * @throws \RuntimeException On failure; the code is E_NET when Google is not reachable, else the HTTP code.
	 */
	public static function download( $file_id, $offset, $length ) {
		$offset = max( 0, (int) $offset );
		$length = max( 1, (int) $length );
		$args   = array(
			'method'      => 'GET',
			'timeout'     => 60,
			'redirection' => 0,
			'decompress'  => false,
			'headers'     => array(
				'Authorization'   => 'Bearer ' . self::access_token(),
				'Range'           => 'bytes=' . $offset . '-' . ( $offset + $length - 1 ),
				'Accept-Encoding' => 'identity',
			),
		);
		$res    = wp_remote_request( self::API . '/files/' . rawurlencode( (string) $file_id ) . '?alt=media', $args );
		if ( ! is_wp_error( $res ) && in_array( (int) wp_remote_retrieve_response_code( $res ), array( 301, 302, 303, 307, 308 ), true ) ) {
			// Google may hand the content out from another host; that address needs no sign-in.
			$to = (string) wp_remote_retrieve_header( $res, 'location' );
			if ( 0 === strpos( $to, 'https://' ) ) {
				unset( $args['headers']['Authorization'] );
				$res = wp_remote_request( $to, $args );
			}
		}
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message of the request */
			throw new \RuntimeException( sprintf( __( 'Google is not reachable: %s', 'bck-mcp' ), $res->get_error_message() ), self::E_NET );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		if ( 200 !== $code && 206 !== $code ) {
			$data   = json_decode( $body, true );
			$data   = is_array( $data ) ? $data : array();
			$reason = isset( $data['error']['errors'][0]['reason'] ) ? (string) $data['error']['errors'][0]['reason'] : '';
			if ( 403 === $code && in_array( $reason, array( 'rateLimitExceeded', 'userRateLimitExceeded' ), true ) ) {
				$code = 429; // Too many requests: worth a retry after a pause.
			}
			throw new \RuntimeException( self::api_error_text( $code, $data ), $code );
		}
		// 200: the range was ignored and the whole file came.
		return 200 === $code ? (string) substr( $body, $offset, $length ) : $body;
	}

	/**
	 * Escape a value for a Drive query string literal.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function q( $value ) {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value );
	}
}

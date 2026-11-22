<?php
/**
 * Encryption of stored secrets (Google tokens, hub secrets, the data key of a running job).
 *
 * The key comes from the salts in wp-config.php, not from the database. A database export
 * alone therefore does not reveal the Google access. Someone with full server access can
 * still read it.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Secretbox encryption with a key derived from wp-config.php.
 */
class Secrets {

	const PREFIX = 'v1:';

	// Fixed label of the key format; changing it makes every stored secret unreadable.
	const KEY_LABEL = 'bck-mcp-secrets|';

	/**
	 * 32-byte key from the wp-config salts.
	 *
	 * @param string $label Label of the key format.
	 * @return string
	 */
	private static function key( $label = self::KEY_LABEL ) {
		$material = '';
		foreach ( array( 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'LOGGED_IN_KEY', 'LOGGED_IN_SALT' ) as $c ) {
			if ( defined( $c ) ) {
				$material .= (string) constant( $c );
			}
		}
		if ( '' === $material ) {
			$material = wp_salt( 'secure_auth' );
		}
		return hash( 'sha256', $label . $material, true );
	}

	/**
	 * Encrypt a string for storage.
	 *
	 * @param string $plain Plain text.
	 * @return string Stored form, '' for empty input.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored string.
	 *
	 * @param string $stored Stored form.
	 * @param string $label  Label of the key format (only the update passes an older one).
	 * @return string Plain text, '' if empty or not readable (for example after new salts).
	 */
	public static function decrypt( $stored, $label = self::KEY_LABEL ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key( $label )
			);
		} catch ( \Throwable $e ) {
			return '';
		}
		return false === $plain ? '' : $plain;
	}
}

<?php
/**
 * Backup key pair.
 *
 * The plugin creates a key pair, shows the private key once as a text line (the key line) and
 * keeps only the public key. Every backup has its own random data key, sealed with the public
 * key into header.json. The key line is never written anywhere: not into the database, not into
 * a log, not into an error message.
 *
 * Line format: "bck_priv_" + 52 characters base32 (the 32-byte secret key) + 4 characters
 * checksum, lower case a-z and 2-7 only.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Key management.
 */
class Keys {

	const OPTION = 'bck_mcp_keys';
	const PREFIX = 'bck_priv_';
	const ALPHA  = 'abcdefghijklmnopqrstuvwxyz234567';

	// Fixed label of the key line checksum; changing it makes every existing key line invalid.
	const CHECKSUM_LABEL = 'bck-mcp-priv|';

	// Fixed label of the key ID; changing it changes the key ID of every key.
	const FINGERPRINT_LABEL = 'bck-mcp-fp|';

	/**
	 * Stored keys: list (fingerprint => pk, created, verified), active, pending.
	 *
	 * @return array
	 */
	private static function data() {
		$d = get_option( self::OPTION, array() );
		$d = is_array( $d ) ? $d : array();
		return array_merge(
			array(
				'list'    => array(),
				'active'  => '',
				'pending' => '',
			),
			$d
		);
	}

	/**
	 * Save the key data.
	 *
	 * @param array $d Data.
	 */
	private static function store( $d ) {
		update_option( self::OPTION, $d, false );
	}

	/**
	 * Base32 (RFC 4648 alphabet, lower case, no padding).
	 *
	 * @param string $bin Binary.
	 * @return string
	 */
	public static function b32( $bin ) {
		$out  = '';
		$buf  = 0;
		$bits = 0;
		$n    = strlen( $bin );
		for ( $i = 0; $i < $n; $i++ ) {
			$buf   = ( $buf << 8 ) | ord( $bin[ $i ] );
			$bits += 8;
			while ( $bits >= 5 ) {
				$bits -= 5;
				$out  .= self::ALPHA[ ( $buf >> $bits ) & 31 ];
			}
			$buf &= ( 1 << $bits ) - 1;
		}
		if ( $bits > 0 ) {
			$out .= self::ALPHA[ ( $buf << ( 5 - $bits ) ) & 31 ];
		}
		return $out;
	}

	/**
	 * Decode base32; trailing bits must be zero.
	 *
	 * @param string $str Text.
	 * @return string|null Binary or null.
	 */
	private static function b32_decode( $str ) {
		$out  = '';
		$buf  = 0;
		$bits = 0;
		$n    = strlen( $str );
		for ( $i = 0; $i < $n; $i++ ) {
			$v = strpos( self::ALPHA, $str[ $i ] );
			if ( false === $v ) {
				return null;
			}
			$buf   = ( $buf << 5 ) | $v;
			$bits += 5;
			if ( $bits >= 8 ) {
				$bits -= 8;
				$out  .= chr( ( $buf >> $bits ) & 255 );
			}
			$buf &= ( 1 << $bits ) - 1;
		}
		return 0 === $buf ? $out : null;
	}

	/**
	 * Four-character checksum of a secret key.
	 *
	 * @param string $sk Secret key.
	 * @return string
	 */
	private static function checksum( $sk ) {
		return substr( self::b32( substr( hash( 'sha256', self::CHECKSUM_LABEL . $sk, true ), 0, 3 ) ), 0, 4 );
	}

	/**
	 * Fingerprint (key ID) of a public key, e.g. 7KQ2-M9XD.
	 *
	 * @param string $pk Public key.
	 * @return string
	 */
	public static function fingerprint( $pk ) {
		$f = strtoupper( self::b32( substr( hash( 'sha256', self::FINGERPRINT_LABEL . $pk, true ), 0, 5 ) ) );
		return substr( $f, 0, 4 ) . '-' . substr( $f, 4, 4 );
	}

	/**
	 * Secret key from a pasted line. Distinguishes "incomplete" from "wrong key".
	 *
	 * @param string $line Pasted text.
	 * @return string Secret key (32 bytes).
	 * @throws \RuntimeException On a malformed line.
	 */
	private static function parse( $line ) {
		$line = strtolower( preg_replace( '/\s+/', '', (string) $line ) );
		if ( 0 !== strpos( $line, self::PREFIX ) ) {
			throw new \RuntimeException( __( 'This is not a key line. A key line starts with bck_priv_.', 'bck-mcp' ) );
		}
		$body = substr( $line, strlen( self::PREFIX ) );
		if ( 56 !== strlen( $body ) || ! preg_match( '/^[a-z2-7]+$/', $body ) ) {
			$length = strlen( $body );
			/* translators: %s: number of characters after bck_priv_ in the pasted line */
			$text = _n( 'The key line is incomplete: bck_priv_ must be followed by exactly 56 characters (a to z, 2 to 7), but there is %s.', 'The key line is incomplete: bck_priv_ must be followed by exactly 56 characters (a to z, 2 to 7), but there are %s.', $length, 'bck-mcp' );
			throw new \RuntimeException( sprintf( $text, number_format_i18n( $length ) ) );
		}
		$sk = self::b32_decode( substr( $body, 0, 52 ) );
		if ( null === $sk || 32 !== strlen( $sk ) || ! hash_equals( self::checksum( $sk ), substr( $body, 52, 4 ) ) ) {
			throw new \RuntimeException( __( 'The key line is incomplete or changed: the checksum at the end does not match. Please copy the whole line again.', 'bck-mcp' ) );
		}
		return $sk;
	}

	/**
	 * Create a new key pair. The new key is pending until its line is checked; an active key
	 * stays active until then.
	 *
	 * @return array line, fingerprint, created (timestamp).
	 */
	public static function generate() {
		$kp   = sodium_crypto_box_keypair();
		$sk   = sodium_crypto_box_secretkey( $kp );
		$pk   = sodium_crypto_box_publickey( $kp );
		$fp   = self::fingerprint( $pk );
		$line = self::PREFIX . self::b32( $sk ) . self::checksum( $sk );
		sodium_memzero( $kp );
		sodium_memzero( $sk );

		$d = self::data();
		if ( '' !== $d['pending'] && $d['pending'] !== $d['active'] ) {
			unset( $d['list'][ $d['pending'] ] ); // An unchecked key was never used.
		}
		$d['list'][ $fp ] = array(
			'pk'       => base64_encode( $pk ),
			'created'  => time(),
			'verified' => 0,
		);
		$d['pending']     = $fp;
		self::store( $d );
		return array(
			'line'        => $line,
			'fingerprint' => $fp,
			'created'     => time(),
		);
	}

	/**
	 * Take over the shared key of a hub (public part only) as the active key. The key was
	 * checked on the hub; its line is the one the user already keeps there. The former active
	 * key stays in the list for the backups it sealed; a pending unchecked key is dropped.
	 *
	 * @param string $pk       Public key (binary).
	 * @param int    $created  Created on the hub.
	 * @param int    $verified Last checked on the hub.
	 * @param string $from     Name of the hub.
	 * @return array fp, changed (false if it already was the active key).
	 * @throws \RuntimeException For a broken key.
	 */
	public static function adopt( $pk, $created, $verified, $from ) {
		$pk = (string) $pk;
		if ( SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $pk ) ) {
			throw new \RuntimeException( __( 'The key from the hub is damaged.', 'bck-mcp' ) );
		}
		$fp = self::fingerprint( $pk );
		$d  = self::data();
		if ( $d['active'] === $fp ) {
			return array(
				'fp'      => $fp,
				'changed' => false,
			);
		}
		if ( '' !== $d['pending'] && $d['pending'] !== $d['active'] && $d['pending'] !== $fp ) {
			unset( $d['list'][ $d['pending'] ] ); // An unchecked key was never used.
		}
		$d['list'][ $fp ] = array(
			'pk'           => base64_encode( $pk ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'created'      => $created ? (int) $created : time(),
			'verified'     => $verified ? (int) $verified : time(),
			'adopted_from' => sanitize_text_field( (string) $from ),
			'adopted'      => time(),
		);
		$d['active']      = $fp;
		$d['pending']     = '';
		self::store( $d );
		return array(
			'fp'      => $fp,
			'changed' => true,
		);
	}

	/**
	 * Drop the pending key when its dialog is cancelled. A pending key never sealed anything;
	 * the active key is never touched.
	 *
	 * @param string $fp Fingerprint shown in the dialog.
	 * @return bool Whether a key was dropped.
	 */
	public static function discard( $fp ) {
		$d = self::data();
		if ( '' === $d['pending'] || $d['pending'] !== $fp || $d['pending'] === $d['active'] ) {
			return false;
		}
		unset( $d['list'][ $fp ] );
		$d['pending'] = '';
		self::store( $d );
		return true;
	}

	/**
	 * Check a pasted line against the stored public keys and forget it. A pending key becomes
	 * the active key.
	 *
	 * @param string $line Pasted text.
	 * @return array fingerprint, activated (bool).
	 * @throws \RuntimeException If the line is malformed or belongs to no key of this site.
	 */
	public static function verify( $line ) {
		$sk = self::parse( $line );
		$pk = sodium_crypto_box_publickey_from_secretkey( $sk );
		sodium_memzero( $sk );
		$fp = self::fingerprint( $pk );
		$d  = self::data();
		if ( ! isset( $d['list'][ $fp ] ) || ! hash_equals( (string) $d['list'][ $fp ]['pk'], base64_encode( $pk ) ) ) {
			/* translators: %s: key ID, e.g. 7KQ2-M9XD */
			throw new \RuntimeException( sprintf( __( 'The line is complete but belongs to no key of this site (key ID %s).', 'bck-mcp' ), $fp ) );
		}
		$activated                    = $d['pending'] === $fp;
		$d['list'][ $fp ]['verified'] = time();
		if ( $activated ) {
			$d['active']  = $fp;
			$d['pending'] = '';
		}
		self::store( $d );
		return array(
			'fingerprint' => $fp,
			'activated'   => $activated,
		);
	}

	/**
	 * The active (checked) key.
	 *
	 * @return array|null fp, pk (binary), created, verified, from (address of the hub it was
	 *                    taken over from, '' for a key made here), adopted (when it was taken
	 *                    over, 0 if unknown or made here).
	 */
	public static function active() {
		$d = self::data();
		if ( '' === $d['active'] || ! isset( $d['list'][ $d['active'] ] ) ) {
			return null;
		}
		$k = $d['list'][ $d['active'] ];
		return array(
			'fp'       => $d['active'],
			'pk'       => base64_decode( $k['pk'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			'created'  => (int) $k['created'],
			'verified' => (int) $k['verified'],
			'from'     => isset( $k['adopted_from'] ) ? (string) $k['adopted_from'] : '',
			'adopted'  => isset( $k['adopted'] ) ? (int) $k['adopted'] : 0,
		);
	}

	/**
	 * All keys for the status page, newest first.
	 *
	 * @return array List of fp, created, verified, state (active | pending | old).
	 */
	public static function all() {
		$d   = self::data();
		$out = array();
		foreach ( $d['list'] as $fp => $k ) {
			$state = 'old';
			if ( $fp === $d['active'] ) {
				$state = 'active';
			} elseif ( $fp === $d['pending'] ) {
				$state = 'pending';
			}
			$out[] = array(
				'fp'       => (string) $fp,
				'created'  => (int) $k['created'],
				'verified' => (int) $k['verified'],
				'state'    => $state,
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['created'] - $a['created'];
			}
		);
		return $out;
	}

	/**
	 * Fingerprint of the key that is pending its check.
	 *
	 * @return string
	 */
	public static function pending() {
		$d = self::data();
		return (string) $d['pending'];
	}

	/**
	 * Seal a data key with the active public key.
	 *
	 * @param string $data_key Data key.
	 * @return array fp, sealed (base64).
	 * @throws \RuntimeException Without an active key.
	 */
	public static function seal( $data_key ) {
		$k = self::active();
		if ( ! $k ) {
			throw new \RuntimeException( __( 'Create and check a key first. Without a checked key, no backups run.', 'bck-mcp' ) );
		}
		return array(
			'fp'     => $k['fp'],
			'sealed' => base64_encode( sodium_crypto_box_seal( $data_key, $k['pk'] ) ),
		);
	}

	/**
	 * Open the data key of one backup with a pasted line. The line is forgotten at once.
	 *
	 * @param string $line     Pasted text.
	 * @param string $sealed   Sealed data key (base64) from header.json.
	 * @param string $expected Fingerprint from header.json.
	 * @return string Data key.
	 * @throws \RuntimeException If the line does not open this backup.
	 */
	public static function open_data_key( $line, $sealed, $expected ) {
		$sk = self::parse( $line );
		$pk = sodium_crypto_box_publickey_from_secretkey( $sk );
		$fp = self::fingerprint( $pk );
		if ( $fp !== $expected ) {
			sodium_memzero( $sk );
			/* translators: 1: key ID of the pasted line, 2: key ID the backup was sealed with (both like 7KQ2-M9XD) */
			throw new \RuntimeException( sprintf( __( 'The line belongs to key %1$s; the backup was sealed with key %2$s. Use the key line of key %2$s.', 'bck-mcp' ), $fp, $expected ) );
		}
		$kp = sodium_crypto_box_keypair_from_secretkey_and_publickey( $sk, $pk );
		$dk = sodium_crypto_box_seal_open( (string) base64_decode( $sealed ), $kp ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		sodium_memzero( $sk );
		sodium_memzero( $kp );
		if ( false === $dk || 32 !== strlen( $dk ) ) {
			throw new \RuntimeException( __( 'This line cannot open the data key of the backup. header.json is damaged.', 'bck-mcp' ) );
		}
		return $dk;
	}
}

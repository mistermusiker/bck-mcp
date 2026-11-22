<?php
/**
 * Encrypted file format of bck-mcp. Files end in .bck and start with the magic "BCKM" 0x01.
 *
 * File   = "BCKM" 0x01 + secretstream header (24 bytes) + records.
 * Record = 4-byte length (big endian) + ciphertext of one message (xchacha20poly1305).
 * The last record carries the FINAL tag; a file without it is incomplete. Every message is
 * bound to "<backup id>/<file name>" as additional data, so parts cannot be swapped between
 * backups or renamed unnoticed.
 *
 * Writer and reader keep their state in plain arrays so that work can continue in the next
 * request. The writer state stores the file size; on resume the file is cut back to it, so a
 * step that was killed half way leaves no garbage.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encrypted file writer and reader.
 */
class Crypt_File {

	const MAGIC   = "BCKM\x01";
	const MAX_REC = 16777216; // Sanity limit for one record.

	/**
	 * Create a new encrypted file.
	 *
	 * @param string $path File.
	 * @param string $key  Data key.
	 * @param string $ad   Additional data (backup id / file name).
	 * @return array Writer state.
	 * @throws \RuntimeException On failure.
	 */
	public static function create( $path, $key, $ad ) {
		list( $state, $header ) = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
		$head                   = self::MAGIC . $header;
		if ( strlen( $head ) !== file_put_contents( $path, $head ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( 'The file %s cannot be created.', 'bck-mcp' ), basename( $path ) ) );
		}
		return array(
			'path'  => $path,
			'ad'    => $ad,
			'st'    => base64_encode( $state ),
			'size'  => strlen( $head ),
			'final' => false,
		);
	}

	/**
	 * Open a file for appending, cut back to the size of the last saved state.
	 *
	 * @param array $w Writer state.
	 * @return resource
	 * @throws \RuntimeException On failure.
	 */
	public static function open( $w ) {
		$h = fopen( $w['path'], 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $h ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( 'The file %s cannot be opened.', 'bck-mcp' ), basename( $w['path'] ) ) );
		}
		ftruncate( $h, (int) $w['size'] );
		fseek( $h, 0, SEEK_END );
		return $h;
	}

	/**
	 * Encrypt and append one message.
	 *
	 * @param array    $w     Writer state, updated.
	 * @param resource $h     Handle from open().
	 * @param string   $plain Plain text (may be empty).
	 * @param bool     $final Last message of the file.
	 * @throws \RuntimeException On a write error.
	 */
	public static function push( &$w, $h, $plain, $final = false ) {
		$state = base64_decode( $w['st'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$tag   = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
		$c     = sodium_crypto_secretstream_xchacha20poly1305_push( $state, $plain, $w['ad'], $tag );
		$rec   = pack( 'N', strlen( $c ) ) . $c;
		if ( fwrite( $h, $rec ) !== strlen( $rec ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( 'Writing to %s failed. Is the disk full?', 'bck-mcp' ), basename( $w['path'] ) ) );
		}
		$w['st']    = base64_encode( $state );
		$w['size'] += strlen( $rec );
		if ( $final ) {
			$w['final'] = true;
		}
	}

	/**
	 * Start reading an encrypted file.
	 *
	 * @param string $path File.
	 * @param string $key  Data key.
	 * @param string $ad   Additional data.
	 * @return array Reader state.
	 * @throws \RuntimeException On a damaged file.
	 */
	public static function reader( $path, $key, $ad ) {
		$h = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $h ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s is missing or not readable.', 'bck-mcp' ), basename( $path ) ) );
		}
		$len  = strlen( self::MAGIC ) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
		$head = (string) fread( $h, $len ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( strlen( $head ) !== $len || 0 !== strpos( $head, self::MAGIC ) ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s is not an encrypted backup file of bck-mcp, or it is damaged.', 'bck-mcp' ), basename( $path ) ) );
		}
		$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( substr( $head, strlen( self::MAGIC ) ), $key );
		clearstatcache( true, $path );
		return array(
			'path' => $path,
			'ad'   => $ad,
			'st'   => base64_encode( $state ),
			'pos'  => $len,
			'size' => (int) filesize( $path ),
			'done' => false,
		);
	}

	/**
	 * Read and decrypt the next message.
	 *
	 * @param array    $r Reader state, updated.
	 * @param resource $h Handle opened for reading.
	 * @return string Plain text.
	 * @throws \RuntimeException If the file is cut, changed or encrypted with another key.
	 */
	public static function pull( &$r, $h ) {
		$name = basename( $r['path'] );
		if ( $r['done'] ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s: read past the end.', 'bck-mcp' ), $name ) );
		}
		fseek( $h, (int) $r['pos'] );
		$len = (string) fread( $h, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( 4 !== strlen( $len ) ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s ends too early. The file is incomplete.', 'bck-mcp' ), $name ) );
		}
		$n = unpack( 'N', $len );
		$n = (int) $n[1];
		if ( $n < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $n > self::MAX_REC ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s is damaged (invalid record length).', 'bck-mcp' ), $name ) );
		}
		$c = '';
		while ( strlen( $c ) < $n && ! feof( $h ) ) {
			$c .= (string) fread( $h, $n - strlen( $c ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		}
		if ( strlen( $c ) !== $n ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s ends too early. The file is incomplete.', 'bck-mcp' ), $name ) );
		}
		$state = base64_decode( $r['st'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$res   = sodium_crypto_secretstream_xchacha20poly1305_pull( $state, $c, $r['ad'] );
		if ( false === $res ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s cannot be decrypted: the file was changed, swapped or belongs to another key.', 'bck-mcp' ), $name ) );
		}
		$r['st']   = base64_encode( $state );
		$r['pos'] += 4 + $n;
		if ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $res[1] ) {
			$r['done'] = true;
			if ( (int) $r['pos'] !== (int) $r['size'] ) {
				/* translators: %s: file name, e.g. files-0001.bck */
				throw new \RuntimeException( sprintf( __( '%s: more data follows after the end of the file.', 'bck-mcp' ), $name ) );
			}
		} elseif ( (int) $r['pos'] >= (int) $r['size'] ) {
			/* translators: %s: file name, e.g. files-0001.bck */
			throw new \RuntimeException( sprintf( __( '%s ends without an end mark. The file is incomplete.', 'bck-mcp' ), $name ) );
		}
		return (string) $res[0];
	}

	/**
	 * Decrypt a whole (small) file at once.
	 *
	 * @param string $path File.
	 * @param string $key  Data key.
	 * @param string $ad   Additional data.
	 * @return string Plain text.
	 * @throws \RuntimeException On any error.
	 */
	public static function read_all( $path, $key, $ad ) {
		$r   = self::reader( $path, $key, $ad );
		$h   = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = '';
		while ( ! $r['done'] ) {
			$out .= self::pull( $r, $h );
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}

	/**
	 * Encrypt a whole (small) text into a new file, in messages of 1 MB.
	 *
	 * @param string $path  File.
	 * @param string $key   Data key.
	 * @param string $ad    Additional data.
	 * @param string $plain Plain text.
	 * @throws \RuntimeException On failure.
	 */
	public static function write_all( $path, $key, $ad, $plain ) {
		$w     = self::create( $path, $key, $ad );
		$h     = self::open( $w );
		$parts = '' === $plain ? array( '' ) : str_split( $plain, 1048576 );
		$last  = count( $parts ) - 1;
		foreach ( $parts as $i => $chunk ) {
			self::push( $w, $h, $chunk, $i === $last );
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}

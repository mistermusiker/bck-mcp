<?php
/**
 * Test upload: one encrypted 32 MB part, uploaded in 8 MB chunks over several requests,
 * checksum compared with Google's.
 *
 * The content is random data encrypted with a throwaway key. No data of the site leaves
 * the server. The file stays in Drive (the plugin cannot delete) and is named accordingly.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Test upload.
 */
class Upload_Probe {

	const BLOCKS    = 32;      // 32 blocks of 1 MB plain text.
	const BLOCK     = 1048576;
	const CHUNK     = 8388608; // 8 MB, a multiple of 256 KB as Google requires.
	const TRANSIENT = 'bck_mcp_upload_probe';

	/**
	 * Write one encrypted part: 32 MB of random data, encrypted with a throwaway key exactly
	 * like a later backup part (secretstream in 1 MB blocks). Slightly larger than 32 MB
	 * because of the stream header and the tag of each block.
	 *
	 * @param string $file Target file.
	 * @return int Size in bytes.
	 * @throws \RuntimeException On failure.
	 */
	public static function write_part( $file ) {
		$key                    = sodium_crypto_secretstream_xchacha20poly1305_keygen();
		list( $state, $header ) = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
		$out                    = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			throw new \RuntimeException( __( 'The test file cannot be created.', 'bck-mcp' ) );
		}
		fwrite( $out, $header ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		for ( $i = 1; $i <= self::BLOCKS; $i++ ) {
			$tag = self::BLOCKS === $i ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
			fwrite( $out, sodium_crypto_secretstream_xchacha20poly1305_push( $state, random_bytes( self::BLOCK ), '', $tag ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		sodium_memzero( $key );
		clearstatcache( true, $file );
		return (int) filesize( $file );
	}

	/**
	 * Create the encrypted test part and open an upload session.
	 *
	 * @return array Progress.
	 * @throws \RuntimeException On failure.
	 */
	public static function start() {
		$folder = Google::ensure_folder();
		$dir    = Workdir::sub( 'diagnostics' );
		if ( '' === $dir ) {
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
		$file    = $dir . '/upload-probe.bck';
		$size    = self::write_part( $file );
		$name    = 'test-upload-probe-' . wp_date( 'Y-m-d-H-i' ) . '.bck';
		$session = Google::start_upload( $name, $size, $folder );
		$run     = array(
			'session' => $session,
			'file'    => $file,
			'size'    => $size,
			'offset'  => 0,
			'md5'     => md5_file( $file ),
			'name'    => $name,
			'seconds' => 0.0,
			'chunks'  => 0,
		);
		set_transient( self::TRANSIENT, $run, HOUR_IN_SECONDS );
		return array(
			'done'   => false,
			'offset' => 0,
			'size'   => $size,
		);
	}

	/**
	 * Upload the next chunk; on the last one compare the checksum and store the result.
	 *
	 * @return array Progress, or the result when done.
	 * @throws \RuntimeException On failure.
	 */
	public static function step() {
		$run = get_transient( self::TRANSIENT );
		if ( ! is_array( $run ) || ! is_file( $run['file'] ) ) {
			throw new \RuntimeException( __( 'No test upload was started, or it has expired. Please start it again.', 'bck-mcp' ) );
		}
		$length = (int) min( self::CHUNK, $run['size'] - $run['offset'] );
		$t0     = microtime( true );
		$r      = Google::upload_chunk( $run['session'], $run['file'], (int) $run['offset'], $length, (int) $run['size'] );
		$run['seconds'] += microtime( true ) - $t0;
		++$run['chunks'];
		$run['offset'] = (int) $r['next'];

		if ( ! $r['done'] ) {
			set_transient( self::TRANSIENT, $run, HOUR_IN_SECONDS );
			return array(
				'done'   => false,
				'offset' => $run['offset'],
				'size'   => $run['size'],
			);
		}

		$remote = isset( $r['file']['md5Checksum'] ) ? strtolower( (string) $r['file']['md5Checksum'] ) : '';
		$size   = isset( $r['file']['size'] ) ? (int) $r['file']['size'] : 0;
		$result = array(
			'time'    => time(),
			'size'    => (int) $run['size'],
			'seconds' => round( $run['seconds'], 1 ),
			'chunks'  => (int) $run['chunks'],
			'ok'      => '' !== $remote && hash_equals( (string) $run['md5'], $remote ) && $size === (int) $run['size'],
			'file_id' => isset( $r['file']['id'] ) ? (string) $r['file']['id'] : '',
			'name'    => (string) $run['name'],
		);
		@unlink( $run['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		delete_transient( self::TRANSIENT );
		Google::save( array( 'probe' => $result ) );
		return array(
			'done'   => true,
			'result' => $result,
		);
	}
}

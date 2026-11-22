<?php
/**
 * Large upload test: 48 encrypted parts of 32 MB, about 1.5 GB, plus checksums.json with the
 * size and SHA-256 of every part, in a subfolder of the site folder in Drive. Laid out like a
 * full backup, so copying backups from Drive to another computer can be tested on realistic
 * data.
 *
 * Random data encrypted with throwaway keys, nothing of the site. The folder stays in Drive
 * (the plugin cannot delete) and is named accordingly. Only one part at a time lies in the
 * working folder.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Large upload test.
 */
class Big_Probe {

	const PARTS     = 48;
	const BUDGET    = 8.0; // Seconds of work per request, well below common hosting limits.
	const TRANSIENT = 'bck_mcp_big_probe';
	const LIST_NAME = 'checksums.json';

	/**
	 * Create the subfolder, the first part and its upload session.
	 *
	 * @return array Progress.
	 * @throws \RuntimeException On failure.
	 */
	public static function start() {
		$parent = Google::ensure_folder();
		$dir    = Workdir::sub( 'diagnostics' );
		if ( '' === $dir ) {
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
		$name = 'test-big-probe-' . wp_date( 'Y-m-d-H-i' );
		$run  = array(
			'folder'      => Google::create_folder( $name, $parent ),
			'folder_name' => $name,
			'dir'         => $dir,
			'part'        => 0,
			'parts'       => array(),
			'bytes'       => 0,
			'seconds'     => 0.0,
			'started'     => time(),
			'cur'         => array(),
		);
		$run  = self::next_part( $run );
		self::store( $run );
		return self::progress( $run );
	}

	/**
	 * Upload chunks for up to BUDGET seconds, moving on from part to part.
	 *
	 * @return array Progress, or the result when done.
	 * @throws \RuntimeException On failure.
	 */
	public static function step() {
		$run = get_transient( self::TRANSIENT );
		if ( ! is_array( $run ) || empty( $run['cur'] ) || ! is_file( $run['cur']['file'] ) ) {
			throw new \RuntimeException( __( 'No large upload test was started, or it has expired. Please start it again.', 'bck-mcp' ) );
		}
		$t0 = microtime( true );
		while ( microtime( true ) - $t0 < self::BUDGET ) {
			$cur    = $run['cur'];
			$length = (int) min( Upload_Probe::CHUNK, $cur['size'] - $cur['offset'] );
			$t1     = microtime( true );
			$r      = Google::upload_chunk( $cur['session'], $cur['file'], (int) $cur['offset'], $length, (int) $cur['size'] );

			$run['seconds']      += microtime( true ) - $t1;
			$run['cur']['offset'] = (int) $r['next'];
			if ( ! $r['done'] ) {
				self::store( $run );
				continue;
			}

			$remote         = isset( $r['file']['md5Checksum'] ) ? strtolower( (string) $r['file']['md5Checksum'] ) : '';
			$size           = isset( $r['file']['size'] ) ? (int) $r['file']['size'] : 0;
			$run['parts'][] = array(
				'name'   => $cur['name'],
				'size'   => (int) $cur['size'],
				'sha256' => $cur['sha256'],
				'ok'     => '' !== $remote && hash_equals( $cur['md5'], $remote ) && $size === (int) $cur['size'],
			);
			$run['bytes']  += (int) $cur['size'];
			@unlink( $cur['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink

			if ( $run['part'] >= self::PARTS ) {
				return self::finish( $run );
			}
			$run = self::next_part( $run );
			self::store( $run );
		}
		return self::progress( $run );
	}

	/**
	 * Write the next part and open its upload session.
	 *
	 * @param array $run Run state.
	 * @return array Run state.
	 * @throws \RuntimeException On failure.
	 */
	private static function next_part( $run ) {
		++$run['part'];
		$file       = $run['dir'] . '/big-probe.bck';
		$size       = Upload_Probe::write_part( $file );
		$name       = sprintf( 'part-%04d.bck', $run['part'] );
		$run['cur'] = array(
			'name'    => $name,
			'file'    => $file,
			'size'    => $size,
			'offset'  => 0,
			'md5'     => (string) md5_file( $file ),
			'sha256'  => (string) hash_file( 'sha256', $file ),
			'session' => Google::start_upload( $name, $size, $run['folder'] ),
		);
		return $run;
	}

	/**
	 * Upload the checksum list and store the result.
	 *
	 * @param array $run Run state.
	 * @return array Result.
	 * @throws \RuntimeException On failure.
	 */
	private static function finish( $run ) {
		$list = array(
			'description' => 'bck-mcp large upload test: random data, encrypted, may be deleted',
			'created'     => wp_date( 'c', (int) $run['started'] ),
			'total'       => (int) $run['bytes'],
			'parts'       => array_map(
				function ( $p ) {
					return array(
						'name'   => $p['name'],
						'size'   => $p['size'],
						'sha256' => $p['sha256'],
					);
				},
				$run['parts']
			),
		);
		$file = $run['dir'] . '/' . self::LIST_NAME;
		file_put_contents( $file, wp_json_encode( $list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		clearstatcache( true, $file );
		$size    = (int) filesize( $file );
		$session = Google::start_upload( self::LIST_NAME, $size, $run['folder'] );
		$r       = Google::upload_chunk( $session, $file, 0, $size, $size );
		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink

		$ok_parts = count( array_filter( wp_list_pluck( $run['parts'], 'ok' ) ) );
		$result   = array(
			'time'        => time(),
			'parts'       => count( $run['parts'] ),
			'ok_parts'    => $ok_parts,
			'bytes'       => (int) $run['bytes'],
			'seconds'     => round( (float) $run['seconds'], 1 ),
			'total'       => time() - (int) $run['started'],
			'folder_id'   => (string) $run['folder'],
			'folder_name' => (string) $run['folder_name'],
			'list_ok'     => ! empty( $r['done'] ),
			'ok'          => self::PARTS === $ok_parts && ! empty( $r['done'] ),
		);
		delete_transient( self::TRANSIENT );
		Google::save( array( 'big_probe' => $result ) );
		return array(
			'done'   => true,
			'result' => $result,
		);
	}

	/**
	 * Keep the run state.
	 *
	 * @param array $run Run state.
	 */
	private static function store( $run ) {
		set_transient( self::TRANSIENT, $run, 2 * HOUR_IN_SECONDS );
	}

	/**
	 * Progress for the page.
	 *
	 * @param array $run Run state.
	 * @return array
	 */
	private static function progress( $run ) {
		return array(
			'done'  => false,
			'part'  => (int) $run['part'],
			'parts' => self::PARTS,
			'bytes' => (int) $run['bytes'] + (int) $run['cur']['offset'],
			'total' => self::PARTS * (int) $run['cur']['size'],
		);
	}
}

<?php
/**
 * Test decryption.
 *
 * Opens a full backup and optionally a daily backup with the pasted key line and checks:
 * - parts:    size and SHA-256 of every encrypted file against header.json,
 * - manifest: the content list decrypts and unpacks,
 * - db:       every message of database.bck decrypts and unpacks; the chained checksum over
 *             all messages equals the one recorded at export time,
 * - files:    all parts decrypt in order into one TAR stream; every file in it is compared
 *             byte for byte with the file on the server. Files changed since the backup
 *             (other size or mtime) are counted separately and not compared.
 *
 * The key line is used once at the start to open the data keys of the chosen backups and is
 * not stored. The data keys live encrypted in the job until the check ends.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verify job.
 */
class Verify_Job {

	const OPTION_RESULT = 'bck_mcp_verify_result';
	const MAX_LIST      = 10;

	/**
	 * Start the check.
	 *
	 * @param string $full_id  Id of the full backup.
	 * @param string $daily_id Id of the daily backup or ''.
	 * @param string $line     Key line.
	 * @throws \RuntimeException If the check cannot start.
	 */
	public static function start( $full_id, $daily_id, $line ) {
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running.', 'bck-mcp' ) );
		}
		$ids = array_values( array_filter( array( (string) $full_id, (string) $daily_id ) ) );
		if ( ! $ids ) {
			throw new \RuntimeException( __( 'Please choose a backup.', 'bck-mcp' ) );
		}
		$items = array();
		foreach ( $ids as $id ) {
			$header = Backup_Job::read_header_by_id( $id );
			if ( ! $header ) {
				/* translators: %s: backup ID */
				throw new \RuntimeException( sprintf( __( 'The backup %s is not complete (header.json is missing).', 'bck-mcp' ), $id ) );
			}
			if ( '' !== $daily_id && $id === $daily_id && (string) $header['base_id'] !== (string) $full_id ) {
				/* translators: 1: backup ID of the daily backup, 2: backup ID of its full backup, 3: backup ID of the chosen full backup */
				throw new \RuntimeException( sprintf( __( 'The daily backup %1$s belongs to the full backup %2$s, not to %3$s.', 'bck-mcp' ), $daily_id, $header['base_id'], $full_id ) );
			}
			$dk      = Keys::open_data_key( $line, (string) $header['sealed_data_key'], (string) $header['fingerprint'] );
			$items[] = array(
				'id'                 => $id,
				'kind'               => (string) $header['kind'],
				'key'                => Secrets::encrypt( base64_encode( $dk ) ),
				'phase'              => 'parts',
				'ti'                 => 0,
				'pi'                 => 0,
				'r'                  => null,
				'chain'              => str_repeat( '0', 64 ),
				't'                  => self::tar_state(),
				'res'                => array(
					'id'               => $id,
					'kind'             => (string) $header['kind'],
					'part_count'       => count( $header['parts'] ),
					'bad_parts'        => array(),
					'manifest_files'   => 0,
					'deleted'          => 0,
					'db_ok'            => false,
					'db_sql_bytes'     => 0,
					'db_text'          => '',
					'files'            => 0,
					'identical'        => 0,
					'changed'          => 0,
					'missing'          => 0,
					'mismatched'       => 0,
					'mismatched_paths' => array(),
					'tar_end'          => false,
					'bytes'            => 0,
					'ok'               => false,
				),
				'expected_chain'     => '',
				'expected_sql_bytes' => 0,
			);
			sodium_memzero( $dk );
		}
		Engine::start(
			array(
				'type'  => 'verify',
				'items' => $items,
				'i'     => 0,
			)
		);
	}

	/**
	 * Fresh state of the TAR reader.
	 *
	 * @return array
	 */
	private static function tar_state() {
		return array(
			'mode'  => 'header',
			'need'  => 0,
			'pad'   => 0,
			'hb'    => '',
			'pax'   => '',
			'path'  => '',
			'zeros' => 0,
			'e'     => null,
		);
	}

	/**
	 * Data key of an item.
	 *
	 * @param array $it Item.
	 * @return string
	 * @throws \RuntimeException If unreadable.
	 */
	private static function data_key( $it ) {
		$dk = base64_decode( Secrets::decrypt( (string) $it['key'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( 32 !== strlen( (string) $dk ) ) {
			throw new \RuntimeException( __( 'The data key of the check cannot be read.', 'bck-mcp' ) );
		}
		return $dk;
	}

	/**
	 * One step.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	public static function step( $job ) {
		while ( 'running' === $job['status'] && ! Engine::stop() ) {
			if ( $job['i'] >= count( $job['items'] ) ) {
				return self::finish( $job );
			}
			$it     = $job['items'][ $job['i'] ];
			$header = Backup_Job::read_header_by_id( $it['id'] );
			if ( ! $header ) {
				/* translators: %s: backup ID */
				throw new \RuntimeException( sprintf( __( 'The header of %s has disappeared.', 'bck-mcp' ), $it['id'] ) );
			}
			$dir = Backup_Job::dir( $it['id'] );
			switch ( $it['phase'] ) {
				case 'parts':
					$it = self::check_sums( $it, $header, $dir );
					break;
				case 'manifest':
					$it = self::check_manifest( $it, $dir );
					break;
				case 'db':
					$it = self::check_db( $it, $dir );
					break;
				case 'files':
					$it = self::check_files( $it, $header, $dir );
					break;
				default:
					$it['phase'] = 'done';
			}
			$idx = (int) $job['i'];
			if ( 'done' === $it['phase'] ) {
				$it['key'] = '';
				$r         = $it['res'];
				$r['ok']   = ! $r['bad_parts'] && $r['db_ok'] && 0 === $r['mismatched'] && $r['tar_end'] && $r['files'] === $r['manifest_files'];
				$it['res'] = $r;
				$job['i']  = $idx + 1;
			}
			$job['items'][ $idx ] = $it;
		}
		return $job;
	}

	/**
	 * Size and SHA-256 of every encrypted file.
	 *
	 * @param array  $it     Item.
	 * @param array  $header header.json.
	 * @param string $dir    Backup folder.
	 * @return array Item.
	 */
	private static function check_sums( $it, $header, $dir ) {
		while ( $it['ti'] < count( $header['parts'] ) && ! Engine::stop() ) {
			$t = $header['parts'][ $it['ti'] ];
			$f = $dir . '/' . basename( (string) $t['name'] );
			clearstatcache( true, $f );
			if ( ! is_file( $f ) || (int) filesize( $f ) !== (int) $t['size'] || ! hash_equals( (string) $t['sha256'], (string) hash_file( 'sha256', $f ) ) ) {
				$it['res']['bad_parts'][] = (string) $t['name'];
			}
			++$it['ti'];
		}
		if ( $it['ti'] >= count( $header['parts'] ) ) {
			$it['phase'] = $it['res']['bad_parts'] ? 'done' : 'manifest';
		}
		return $it;
	}

	/**
	 * Decrypt the content list.
	 *
	 * @param array  $it  Item.
	 * @param string $dir Backup folder.
	 * @return array Item.
	 * @throws \RuntimeException On failure.
	 */
	private static function check_manifest( $it, $dir ) {
		$dk   = self::data_key( $it );
		$name = Backup_Job::file( $dir, 'manifest' );
		$gz   = Crypt_File::read_all( $dir . '/' . $name, $dk, $it['id'] . '/' . $name );
		$json = gzdecode( $gz );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		sodium_memzero( $dk );
		if ( ! is_array( $data ) || ! isset( $data['files'], $data['database']['chain'] ) ) {
			/* translators: 1: file name, e.g. manifest.bck, 2: backup ID */
			throw new \RuntimeException( sprintf( __( '%1$s of %2$s is decrypted but not readable.', 'bck-mcp' ), $name, $it['id'] ) );
		}
		$it['res']['manifest_files'] = count( $data['files'] );
		$it['res']['deleted']        = isset( $data['deleted'] ) && is_array( $data['deleted'] ) ? count( $data['deleted'] ) : 0;
		$it['expected_chain']        = (string) $data['database']['chain'];
		$it['expected_sql_bytes']    = (int) $data['database']['sql_bytes'];
		$it['phase']                 = 'db';
		return $it;
	}

	/**
	 * Decrypt the database message by message and check the chained checksum.
	 *
	 * @param array  $it  Item.
	 * @param string $dir Backup folder.
	 * @return array Item.
	 * @throws \RuntimeException On failure.
	 */
	private static function check_db( $it, $dir ) {
		$dk   = self::data_key( $it );
		$name = Backup_Job::file( $dir, 'database' );
		$file = $dir . '/' . $name;
		if ( null === $it['r'] ) {
			$it['r'] = Crypt_File::reader( $file, $dk, $it['id'] . '/' . $name );
		}
		sodium_memzero( $dk );
		$r = $it['r'];
		$h = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		while ( ! $r['done'] && ! Engine::stop() ) {
			$gz          = Crypt_File::pull( $r, $h );
			$it['chain'] = hash( 'sha256', $it['chain'] . hash( 'sha256', $gz ) );
			$sql         = @gzdecode( $gz ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $sql ) {
				fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				/* translators: 1: file name, e.g. database.bck, 2: backup ID */
				throw new \RuntimeException( sprintf( __( '%1$s of %2$s: a section cannot be unpacked.', 'bck-mcp' ), $name, $it['id'] ) );
			}
			$it['res']['db_sql_bytes'] += strlen( $sql );
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$it['r'] = $r;
		if ( $r['done'] ) {
			$ok                   = hash_equals( $it['expected_chain'], $it['chain'] ) && $it['res']['db_sql_bytes'] === $it['expected_sql_bytes'];
			$it['res']['db_ok']   = $ok;
			$it['res']['db_text'] = $ok ? __( 'Checksum matches', 'bck-mcp' ) : __( 'Checksum differs', 'bck-mcp' );
			$it['r']              = null;
			$it['pi']             = 0;
			$it['phase']          = 'files';
		}
		return $it;
	}

	/**
	 * Decrypt the file parts in order and compare the TAR stream with the server.
	 *
	 * @param array  $it     Item.
	 * @param array  $header header.json.
	 * @param string $dir    Backup folder.
	 * @return array Item.
	 * @throws \RuntimeException On failure.
	 */
	private static function check_files( $it, $header, $dir ) {
		$parts       = Backup_Job::parts( $header );
		$dk          = self::data_key( $it );
		$t           = $it['t'];
		$t['hb']     = base64_decode( $t['hb'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$t['pax']    = base64_decode( $t['pax'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$res         = $it['res'];
		$root        = Backup_Job::root();

		while ( $it['pi'] < count( $parts ) && ! Engine::stop() ) {
			$name = $parts[ $it['pi'] ];
			$file = $dir . '/' . $name;
			if ( null === $it['r'] ) {
				$it['r'] = Crypt_File::reader( $file, $dk, $it['id'] . '/' . $name );
			}
			$r = $it['r'];
			$h = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			while ( ! $r['done'] && ! Engine::stop() ) {
				$data          = Crypt_File::pull( $r, $h );
				$res['bytes'] += strlen( $data );
				self::feed( $t, $res, $data, $root );
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$it['r'] = $r;
			if ( $r['done'] ) {
				$it['r'] = null;
				++$it['pi'];
			}
		}
		sodium_memzero( $dk );
		if ( $it['pi'] >= count( $parts ) ) {
			$res['tar_end'] = 'end' === $t['mode'];
			$it['phase']    = 'done';
		}
		$t['hb']   = base64_encode( (string) $t['hb'] );
		$t['pax']  = base64_encode( (string) $t['pax'] );
		$it['t']   = $t;
		$it['res'] = $res;
		return $it;
	}

	/**
	 * Feed decrypted bytes into the TAR reader and compare file contents.
	 *
	 * @param array  $t    TAR state (raw buffers).
	 * @param array  $res  Result counters.
	 * @param string $data Bytes.
	 * @param string $root WordPress folder.
	 * @throws \RuntimeException On a damaged stream.
	 */
	private static function feed( &$t, &$res, $data, $root ) {
		$pos = 0;
		$len = strlen( $data );
		while ( $pos < $len ) {
			if ( 'end' === $t['mode'] ) {
				return;
			}
			if ( 'header' === $t['mode'] ) {
				$take     = min( 512 - strlen( $t['hb'] ), $len - $pos );
				$t['hb'] .= substr( $data, $pos, $take );
				$pos     += $take;
				if ( strlen( $t['hb'] ) < 512 ) {
					continue;
				}
				$hdr     = Tar::parse_header( $t['hb'] );
				$t['hb'] = '';
				if ( $hdr['end'] ) {
					++$t['zeros'];
					if ( $t['zeros'] >= 2 ) {
						$t['mode'] = 'end';
					}
					continue;
				}
				$t['zeros'] = 0;
				$size       = (int) $hdr['size'];
				if ( 'x' === $hdr['type'] ) {
					$t['mode'] = 'pax';
					$t['need'] = $size;
					$t['pad']  = Tar::pad_len( $size );
					$t['pax']  = '';
					continue;
				}
				if ( '0' !== $hdr['type'] && "\0" !== $hdr['type'] ) {
					$t['mode'] = 'skip';
					$t['need'] = $size + Tar::pad_len( $size );
					continue;
				}
				$path      = '' !== $t['path'] ? $t['path'] : $hdr['path'];
				$t['path'] = '';
				$abs       = $root . '/' . $path;
				clearstatcache( true, $abs );
				if ( ! is_file( $abs ) ) {
					$st = 'missing';
				} elseif ( (int) filesize( $abs ) !== $size || (int) filemtime( $abs ) !== (int) $hdr['mtime'] ) {
					$st = 'changed';
				} else {
					$st = 'compare';
				}
				$t['e']    = array(
					'path' => $path,
					'st'   => $st,
					'off'  => 0,
				);
				$t['mode'] = 'data';
				$t['need'] = $size;
				$t['pad']  = Tar::pad_len( $size );
				++$res['files'];
				if ( 0 === $size ) {
					self::entry_done( $t, $res );
				}
				continue;
			}
			$take  = (int) min( $t['need'], $len - $pos );
			$chunk = substr( $data, $pos, $take );
			$pos  += $take;
			$t['need'] -= $take;
			if ( 'data' === $t['mode'] ) {
				if ( 'compare' === $t['e']['st'] && $take > 0 ) {
					$fh   = @fopen( $root . '/' . $t['e']['path'], 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					$disk = '';
					if ( $fh ) {
						fseek( $fh, (int) $t['e']['off'] );
						$disk = (string) fread( $fh, $take ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
						fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}
					if ( $disk !== $chunk ) {
						$t['e']['st'] = 'mismatch';
					}
				}
				$t['e']['off'] += $take;
				if ( 0 === $t['need'] ) {
					self::entry_done( $t, $res );
				}
			} elseif ( 'pax' === $t['mode'] ) {
				$t['pax'] .= $chunk;
				if ( 0 === $t['need'] ) {
					$rec       = Tar::parse_pax( $t['pax'] );
					$t['path'] = isset( $rec['path'] ) ? (string) $rec['path'] : '';
					$t['pax']  = '';
					$t['mode'] = $t['pad'] > 0 ? 'pad' : 'header';
					$t['need'] = $t['pad'];
				}
			} elseif ( 0 === $t['need'] ) {
				$t['mode'] = 'header';
			}
		}
	}

	/**
	 * A file of the TAR stream is complete: count it.
	 *
	 * @param array $t   TAR state.
	 * @param array $res Result counters.
	 */
	private static function entry_done( &$t, &$res ) {
		$st = $t['e']['st'];
		if ( 'compare' === $st ) {
			++$res['identical'];
		} elseif ( 'mismatch' === $st ) {
			++$res['mismatched'];
			if ( count( $res['mismatched_paths'] ) < self::MAX_LIST ) {
				$res['mismatched_paths'][] = $t['e']['path'];
			}
		} elseif ( 'changed' === $st ) {
			++$res['changed'];
		} else {
			++$res['missing'];
		}
		$t['e']    = null;
		$t['mode'] = $t['pad'] > 0 ? 'pad' : 'header';
		$t['need'] = $t['pad'];
	}

	/**
	 * Store the result and forget the data keys.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private static function finish( $job ) {
		$items = array();
		foreach ( $job['items'] as $i => $it ) {
			$items[]                     = $it['res'];
			$job['items'][ $i ]['key'] = '';
		}
		update_option(
			self::OPTION_RESULT,
			array(
				'time'     => time(),
				'duration' => time() - (int) $job['started'],
				'items'    => $items,
			),
			false
		);
		$job['status'] = 'done';
		return $job;
	}

	/**
	 * Forget the data keys when the check fails or is cancelled.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	public static function cleanup( $job ) {
		foreach ( $job['items'] as $i => $it ) {
			$job['items'][ $i ]['key'] = '';
		}
		return $job;
	}

	/**
	 * Progress text.
	 *
	 * @param array $job Job.
	 * @return string
	 */
	public static function describe( $job ) {
		if ( $job['i'] >= count( $job['items'] ) ) {
			return __( 'Test decryption: finishing …', 'bck-mcp' );
		}
		$it = $job['items'][ $job['i'] ];
		switch ( $it['phase'] ) {
			case 'parts':
				/* translators: %s: backup ID */
				return sprintf( __( 'Test decryption %s: checksums of the encrypted files …', 'bck-mcp' ), $it['id'] );
			case 'manifest':
				/* translators: %s: backup ID */
				return sprintf( __( 'Test decryption %s: decrypting the content list …', 'bck-mcp' ), $it['id'] );
			case 'db':
				/* translators: 1: backup ID, 2: size of the SQL so far, e.g. 12.5 MB */
				return sprintf( __( 'Test decryption %1$s: decrypting the database, %2$s SQL …', 'bck-mcp' ), $it['id'], Selftest::size( (int) $it['res']['db_sql_bytes'] ) );
			case 'files':
				$total = (int) $it['res']['manifest_files'];
				return sprintf(
					/* translators: 1: backup ID, 2: number of the part, 3: files checked so far, 4: number of files in the backup */
					_n( 'Test decryption %1$s: decrypting and comparing files, part %2$s, %3$s of %4$s file …', 'Test decryption %1$s: decrypting and comparing files, part %2$s, %3$s of %4$s files …', $total, 'bck-mcp' ),
					$it['id'],
					number_format_i18n( (int) $it['pi'] + 1 ),
					number_format_i18n( (int) $it['res']['files'] ),
					number_format_i18n( $total )
				);
		}
		/* translators: %s: backup ID */
		return sprintf( __( 'Test decryption %s: finishing …', 'bck-mcp' ), $it['id'] );
	}
}

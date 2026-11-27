<?php
/**
 * Download a backup decrypted, in one go.
 *
 * The browser receives one TAR file with database.sql and the folder files/ while the server
 * decrypts. Nothing decrypted is written to the disk of the server. A daily backup gives the
 * complete state of that day: the files of its full backup without those changed or deleted
 * since, then the files of the daily backup, and the database of that day.
 *
 * Every message is authenticated while decrypting and the database must match the checksum
 * written at export time. A fault stops the download; the browser reports it as failed and the
 * page shows the reason. The size of the TAR is computed in advance from the content lists and
 * sent as Content-Length, so a cut download never looks complete.
 *
 * Limit: many hosts end a PHP process after about 60 s of CPU time; waiting for the network does
 * not count. The download stops itself with a clear message at CPU_MAX.
 *
 * The key line opens the data keys at the start of each request and is never stored.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streaming download.
 */
class Download {

	const OPTION  = 'bck_mcp_download'; // Status of the last download (ticket, state, bytes, ...).
	const CPU_MAX = 50.0;            // Seconds; many hosts end a process at about 60.
	const ABORT   = 499;             // Exception code: the browser closed the connection.
	const STALE   = 30;              // Seconds a prepared download may wait for its request.
	const CHUNK   = 1048576;         // Output in pieces of 1 MB.

	/**
	 * Bytes handed to the output so far.
	 *
	 * @var int
	 */
	private static $sent = 0;

	/**
	 * Announced size.
	 *
	 * @var int
	 */
	private static $total = 0;

	/**
	 * Output buffer.
	 *
	 * @var string
	 */
	private static $buf = '';

	/**
	 * Status of the running download.
	 *
	 * @var array
	 */
	private static $st = array();

	/**
	 * Start: wall time, CPU time, last status write.
	 *
	 * @var float
	 */
	private static $t0   = 0.0;
	private static $c0   = 0.0;
	private static $beat = 0.0;

	/* ------------------------------------------------------------------ */
	/* Status                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Status of the last download, fresh from the database.
	 *
	 * @return array|null
	 */
	private static function state() {
		wp_cache_delete( self::OPTION, 'options' );
		$st = get_option( self::OPTION );
		return is_array( $st ) && isset( $st['ticket'], $st['state'] ) ? $st : null;
	}

	/**
	 * Save the status.
	 *
	 * @param array $st Status.
	 */
	private static function save( $st ) {
		update_option( self::OPTION, $st, false );
	}

	/**
	 * Status for the page.
	 *
	 * @param string $ticket Ticket of the download.
	 * @return array state (waiting | running | done | cancelled | failed | unknown), text.
	 */
	public static function status( $ticket ) {
		$st = self::state();
		if ( ! $st || '' === (string) $ticket || ! hash_equals( (string) $st['ticket'], (string) $ticket ) ) {
			return array(
				'state' => 'unknown',
				'text'  => __( 'Nothing is stored for this download any more. Please start it again on the page Backups.', 'bck-mcp' ),
			);
		}
		$size  = Selftest::size( (int) $st['total'] );
		$state = (string) $st['state'];
		if ( 'waiting' === $state ) {
			if ( time() - (int) $st['created'] > self::STALE ) {
				return array(
					'state' => 'failed',
					'text'  => __( 'The download did not start. Please reload the page and try again.', 'bck-mcp' ),
				);
			}
			/* translators: 1: file name of the download, 2: size, e.g. 1.2 GB */
			$text = sprintf( __( 'Download starting: %1$s (%2$s) …', 'bck-mcp' ), $st['name'], $size );
		} elseif ( 'running' === $state ) {
			/* translators: 1: bytes sent so far, e.g. 300 MB, 2: total size, e.g. 1.2 GB */
			$text  = sprintf( __( 'Download running: %1$s of %2$s decrypted and sent.', 'bck-mcp' ), Selftest::size( (int) $st['bytes'] ), $size );
			$quiet = time() - (int) $st['beat'];
			if ( $quiet > 60 ) {
				$text .= ' ' . sprintf(
					/* translators: %s: number of seconds */
					_n( 'No response from the server for %s second. Is the download still running in the browser?', 'No response from the server for %s seconds. Is the download still running in the browser?', $quiet, 'bck-mcp' ),
					number_format_i18n( $quiet )
				);
			}
		} elseif ( 'done' === $state ) {
			$files = (int) $st['files'];
			$text  = sprintf(
				/* translators: 1: file name of the download, 2: size, e.g. 1.2 GB, 3: number of files, 4: duration, e.g. 42.0 s, 5: CPU time, e.g. 12.3 s */
				_n( 'Download finished: %1$s, %2$s with %3$s file and the database, fully checked while decrypting. Duration %4$s, CPU time on the server %5$s.', 'Download finished: %1$s, %2$s with %3$s files and the database, fully checked while decrypting. Duration %4$s, CPU time on the server %5$s.', $files, 'bck-mcp' ),
				$st['name'],
				$size,
				number_format_i18n( $files ),
				Selftest::secs( (float) $st['duration'] ),
				Selftest::secs( (float) $st['cpu'] )
			);
		} elseif ( 'cancelled' === $state ) {
			/* translators: 1: bytes sent, e.g. 300 MB, 2: total size, e.g. 1.2 GB */
			$text = sprintf( __( 'The download was cancelled in the browser after %1$s of %2$s.', 'bck-mcp' ), Selftest::size( (int) $st['bytes'] ), $size );
		} else {
			/* translators: %s: error message */
			$text = sprintf( __( 'Download failed: %s', 'bck-mcp' ), $st['message'] );
		}
		return array(
			'state' => $state,
			'text'  => $text,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Prepare and stream                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Check the line and announce a download. The browser then sends the request that streams.
	 *
	 * @param string $id   Backup id (full or daily).
	 * @param string $line Key line.
	 * @return array ticket, name, size (text).
	 * @throws \RuntimeException If the line or the backup does not fit.
	 */
	public static function prepare( $id, $line ) {
		$cur = self::state();
		if ( $cur && 'running' === $cur['state'] && time() - (int) $cur['beat'] < 60 ) {
			/* translators: %s: file name of the running download */
			throw new \RuntimeException( sprintf( __( 'A download is already running (%s). Please wait until it has finished.', 'bck-mcp' ), $cur['name'] ) );
		}
		$plan = self::plan( $id, $line );
		self::forget( $plan );
		$ticket = wp_generate_password( 24, false );
		self::save(
			array(
				'ticket'   => $ticket,
				'state'    => 'waiting',
				'id'       => (string) $id,
				'name'     => $plan['name'],
				'total'    => $plan['total'],
				'files'    => $plan['files'],
				'bytes'    => 0,
				'created'  => time(),
				'beat'     => time(),
				'cpu'      => 0,
				'duration' => 0,
				'message'  => '',
			)
		);
		return array(
			'ticket' => $ticket,
			'name'   => $plan['name'],
			'size'   => Selftest::size( $plan['total'] ),
		);
	}

	/**
	 * Send the decrypted TAR. Ends the request.
	 *
	 * @param string $id     Backup id.
	 * @param string $line   Key line.
	 * @param string $ticket Ticket from prepare().
	 */
	public static function stream( $id, $line, $ticket ) {
		$st = self::state();
		if ( ! $st || '' === (string) $ticket || ! hash_equals( (string) $st['ticket'], (string) $ticket ) || 'waiting' !== $st['state'] || (string) $st['id'] !== (string) $id ) {
			wp_die( esc_html__( 'This download is no longer valid. Please start it again on the page.', 'bck-mcp' ), 'bck-mcp', array( 'response' => 410 ) );
		}
		self::$st   = $st;
		self::$t0   = microtime( true );
		self::$c0   = Engine::cpu();
		self::$beat = self::$t0;
		try {
			$plan = self::plan( $id, $line );
		} catch ( \Throwable $e ) {
			self::end( 'failed', $e->getMessage() );
			wp_die( esc_html( $e->getMessage() ), 'bck-mcp', array( 'response' => 400 ) );
		}
		self::$total            = (int) $plan['total'];
		self::$sent             = 0;
		self::$buf              = '';
		self::$st['state']      = 'running';
		self::$st['total']      = self::$total;
		self::$st['files']      = (int) $plan['files'];
		self::$st['beat']       = time();
		self::save( self::$st );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		ignore_user_abort( true );
		status_header( 200 );
		header( 'Content-Type: application/x-tar' );
		header( 'Content-Disposition: attachment; filename="' . $plan['name'] . '"' );
		header( 'Content-Length: ' . self::$total );
		header( 'Accept-Ranges: none' );
		header( 'Cache-Control: private, no-store, no-transform' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Accel-Buffering: no' );

		try {
			self::database( $plan['db'] );
			foreach ( $plan['src'] as $src ) {
				self::files( $src );
			}
			self::emit( Tar::end() );
			self::out();
			if ( self::$sent !== self::$total ) {
				/* translators: 1: bytes sent, 2: bytes announced */
				throw new \RuntimeException( sprintf( __( 'The backup holds less data than its content list says (%1$s instead of %2$s bytes).', 'bck-mcp' ), number_format_i18n( self::$sent ), number_format_i18n( self::$total ) ) );
			}
			self::end( 'done', '' );
		} catch ( \Throwable $e ) {
			self::end( self::ABORT === $e->getCode() ? 'cancelled' : 'failed', $e->getMessage() );
		}
		self::forget( $plan );
		exit;
	}

	/**
	 * Open the backup(s) with the line and work out what goes into the TAR and its exact size.
	 *
	 * @param string $id   Backup id.
	 * @param string $line Key line.
	 * @return array name, total, files, db, src (with data keys; call forget() afterwards).
	 * @throws \RuntimeException If the line or the backup does not fit.
	 */
	private static function plan( $id, $line ) {
		$header = Backup_Job::read_header_by_id( $id );
		if ( ! $header ) {
			/* translators: %s: backup ID */
			throw new \RuntimeException( sprintf( __( 'The backup %s is not complete (header.json is missing).', 'bck-mcp' ), $id ) );
		}
		$full    = null;
		$base_id = '';
		if ( 'daily' === (string) $header['kind'] ) {
			$base_id = (string) $header['base_id'];
			$full    = Backup_Job::read_header_by_id( $base_id );
			if ( ! $full ) {
				/* translators: 1: backup ID of the daily backup, 2: backup ID of the full backup */
				throw new \RuntimeException( sprintf( __( 'The daily backup %1$s belongs to the full backup %2$s, which is no longer on the server. It is still in Google Drive: “Prepare a backup” on the page Restore fetches it from there, and so does the rescue page.', 'bck-mcp' ), $id, $base_id ) );
			}
		}

		// A wrong line stops here.
		$dk       = Keys::open_data_key( $line, (string) $header['sealed_data_key'], (string) $header['fingerprint'] );
		$manifest = self::read_manifest( $id, $dk );
		$src      = array();
		if ( $full ) {
			$dk_full = Keys::open_data_key( $line, (string) $full['sealed_data_key'], (string) $full['fingerprint'] );
			$skip    = array();
			foreach ( (array) $manifest['files'] as $e ) {
				$skip[ (string) $e[0] ] = 1;
			}
			foreach ( (array) $manifest['deleted'] as $p ) {
				$skip[ (string) $p ] = 1;
			}
			$src[] = array(
				'id'    => $base_id,
				'dk'    => $dk_full,
				'parts' => Backup_Job::parts( $full ),
				'skip'  => $skip,
				'list'  => (array) self::read_manifest( $base_id, $dk_full )['files'],
			);
		}
		$src[] = array(
			'id'    => (string) $id,
			'dk'    => $dk,
			'parts' => Backup_Job::parts( $header ),
			'skip'  => array(),
			'list'  => (array) $manifest['files'],
		);

		// Exact size: the entries of the source TAR streams match the content lists one to one.
		$sql   = (int) $manifest['database']['sql_bytes'];
		$total = Tar::header_len( 'database.sql' ) + $sql + Tar::pad_len( $sql ) + strlen( Tar::end() );
		$files = 0;
		foreach ( $src as $i => $s ) {
			foreach ( $s['list'] as $e ) {
				$path = (string) $e[0];
				if ( self::safe( $path ) && ! isset( $s['skip'][ $path ] ) ) {
					$size   = (int) $e[1];
					$total += Tar::header_len( 'files/' . $path ) + $size + Tar::pad_len( $size );
					++$files;
				}
			}
			unset( $src[ $i ]['list'] );
		}

		$created = strtotime( (string) $header['created'] );
		return array(
			'name'  => sanitize_file_name( Google::site_label() . '-' . Backup_Job::folder( $id ) . '.tar' ),
			'total' => $total,
			'files' => $files,
			'db'    => array(
				'id'    => (string) $id,
				'dk'    => $dk,
				'chain' => (string) $manifest['database']['chain'],
				'sql'   => $sql,
				'mtime' => $created ? $created : time(),
			),
			'src'   => $src,
		);
	}

	/**
	 * Wipe the data keys of a plan.
	 *
	 * @param array $plan Plan.
	 */
	private static function forget( &$plan ) {
		foreach ( array_keys( (array) $plan['src'] ) as $i ) {
			sodium_memzero( $plan['src'][ $i ]['dk'] );
		}
		sodium_memzero( $plan['db']['dk'] );
	}

	/**
	 * Decrypt the content list (manifest.bck) of a backup.
	 *
	 * @param string $id Backup id.
	 * @param string $dk Data key.
	 * @return array
	 * @throws \RuntimeException If unreadable.
	 */
	private static function read_manifest( $id, $dk ) {
		$dir  = Backup_Job::dir( $id );
		$name = Backup_Job::file( $dir, 'manifest' );
		$gz   = Crypt_File::read_all( $dir . '/' . $name, $dk, $id . '/' . $name );
		$json = gzdecode( $gz );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['files'], $data['deleted'], $data['database']['chain'], $data['database']['sql_bytes'] ) || ! is_array( $data['deleted'] ) ) {
			/* translators: 1: file name, e.g. manifest.bck, 2: backup ID */
			throw new \RuntimeException( sprintf( __( '%1$s of %2$s is decrypted but not readable.', 'bck-mcp' ), $name, $id ) );
		}
		return $data;
	}

	/* ------------------------------------------------------------------ */
	/* Output                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Add bytes to the download; never more than announced.
	 *
	 * @param string $data Bytes.
	 * @throws \RuntimeException If the backup holds more than its content list says.
	 */
	private static function emit( $data ) {
		$len = strlen( $data );
		if ( 0 === $len ) {
			return;
		}
		if ( self::$sent + $len > self::$total ) {
			throw new \RuntimeException( __( 'The backup holds more data than its content list says. The download was stopped.', 'bck-mcp' ) );
		}
		self::$buf  .= $data;
		self::$sent += $len;
		if ( strlen( self::$buf ) >= self::CHUNK ) {
			self::out();
		}
	}

	/**
	 * Send the buffer, watch the connection and the CPU time, note the progress.
	 *
	 * @throws \RuntimeException If the browser left or the CPU limit comes close.
	 */
	private static function out() {
		if ( '' !== self::$buf ) {
			echo self::$buf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			self::$buf = '';
		}
		flush();
		if ( connection_aborted() ) {
			throw new \RuntimeException( __( 'The download was cancelled in the browser.', 'bck-mcp' ), self::ABORT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$cpu = Engine::cpu() - self::$c0;
		if ( $cpu > self::CPU_MAX ) {
			/* translators: %s: CPU seconds used */
			throw new \RuntimeException( sprintf( __( 'Stopped after %s s of CPU time, shortly before the limit at which many hosts end a request (about 60 s). The backup is too large for a download in one go. Use the rescue page instead (page Restore): it opens the week folder from Google Drive on your computer.', 'bck-mcp' ), number_format_i18n( round( $cpu ) ) ) );
		}
		if ( microtime( true ) - self::$beat >= 3 ) {
			self::$beat        = microtime( true );
			self::$st['bytes'] = self::$sent;
			self::$st['beat']  = time();
			self::$st['cpu']   = round( $cpu, 1 );
			self::save( self::$st );
		}
	}

	/**
	 * Note the outcome.
	 *
	 * @param string $state   done | cancelled | failed.
	 * @param string $message Reason.
	 */
	private static function end( $state, $message ) {
		self::$st['state']    = $state;
		self::$st['message']  = (string) $message;
		self::$st['bytes']    = self::$sent;
		self::$st['beat']     = time();
		self::$st['cpu']      = round( Engine::cpu() - self::$c0, 1 );
		self::$st['duration'] = round( microtime( true ) - self::$t0, 1 );
		self::save( self::$st );
	}

	/* ------------------------------------------------------------------ */
	/* Database and files                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Database: decrypt, unpack and send as database.sql.
	 *
	 * @param array $db id, dk, chain, sql, mtime.
	 * @throws \RuntimeException If the database does not match its checksum.
	 */
	private static function database( $db ) {
		$id   = (string) $db['id'];
		$dir  = Backup_Job::dir( $id );
		$name = Backup_Job::file( $dir, 'database' );
		$file = $dir . '/' . $name;
		$r    = Crypt_File::reader( $file, $db['dk'], $id . '/' . $name );
		$in   = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		self::emit( Tar::header( 'database.sql', (int) $db['sql'], (int) $db['mtime'], 0644 ) );
		$chain = str_repeat( '0', 64 );
		$n     = 0;
		try {
			while ( ! $r['done'] ) {
				$gz    = Crypt_File::pull( $r, $in );
				$chain = hash( 'sha256', $chain . hash( 'sha256', $gz ) );
				$sql   = @gzdecode( $gz ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $sql || $n + strlen( $sql ) > (int) $db['sql'] ) {
					/* translators: %s: backup ID */
					throw new \RuntimeException( sprintf( __( 'The database of %s cannot be fully unpacked.', 'bck-mcp' ), $id ) );
				}
				self::emit( $sql );
				$n += strlen( $sql );
			}
		} finally {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( ! hash_equals( (string) $db['chain'], $chain ) || $n !== (int) $db['sql'] ) {
			/* translators: %s: backup ID */
			throw new \RuntimeException( sprintf( __( 'The database in the backup %s does not match its checksum.', 'bck-mcp' ), $id ) );
		}
		self::emit( Tar::pad( (int) $db['sql'] ) );
	}

	/**
	 * Files of one source backup: decrypt its parts in order and copy the kept entries.
	 *
	 * @param array $src id, dk, parts, skip.
	 * @throws \RuntimeException On a damaged stream.
	 */
	private static function files( $src ) {
		$dir = Backup_Job::dir( $src['id'] );
		$t   = array(
			'mode'  => 'header',
			'need'  => 0,
			'pad'   => 0,
			'size'  => 0,
			'keep'  => false,
			'hb'    => '',
			'pax'   => '',
			'path'  => '',
			'zeros' => 0,
		);
		foreach ( (array) $src['parts'] as $name ) {
			$file = $dir . '/' . $name;
			$r    = Crypt_File::reader( $file, $src['dk'], $src['id'] . '/' . $name );
			$in   = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			try {
				while ( ! $r['done'] ) {
					self::feed( $t, Crypt_File::pull( $r, $in ), $src['skip'] );
				}
			} finally {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		if ( 'end' !== $t['mode'] ) {
			/* translators: %s: backup ID */
			throw new \RuntimeException( sprintf( __( 'The file stream of %s does not end cleanly. The backup is incomplete.', 'bck-mcp' ), $src['id'] ) );
		}
	}

	/**
	 * A path that unpacks inside the target folder.
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	private static function safe( $path ) {
		if ( '' === $path || '/' === $path[0] || false !== strpos( $path, "\0" ) || false !== strpos( $path, '\\' ) ) {
			return false;
		}
		return ! in_array( '..', explode( '/', $path ), true );
	}

	/**
	 * Feed decrypted bytes of a source TAR stream and copy the kept entries.
	 *
	 * @param array  $t    TAR state.
	 * @param string $data Bytes.
	 * @param array  $skip Paths to leave out.
	 * @throws \RuntimeException On a damaged stream.
	 */
	private static function feed( &$t, $data, $skip ) {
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
					$t['path'] = '';
					continue;
				}
				$path      = '' !== $t['path'] ? $t['path'] : $hdr['path'];
				$t['path'] = '';
				$t['keep'] = self::safe( $path ) && ! isset( $skip[ $path ] );
				if ( $t['keep'] ) {
					self::emit( Tar::header( 'files/' . $path, $size, (int) $hdr['mtime'], $hdr['mode'] ? (int) $hdr['mode'] : 0644 ) );
				}
				$t['size'] = $size;
				$t['mode'] = 'data';
				$t['need'] = $size;
				$t['pad']  = Tar::pad_len( $size );
				if ( 0 === $size ) {
					self::entry_done( $t );
				}
				continue;
			}
			$take       = (int) min( $t['need'], $len - $pos );
			$chunk      = substr( $data, $pos, $take );
			$pos       += $take;
			$t['need'] -= $take;
			if ( 'data' === $t['mode'] ) {
				if ( $t['keep'] ) {
					self::emit( $chunk );
				}
				if ( 0 === $t['need'] ) {
					self::entry_done( $t );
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
	 * Data of an entry is complete: pad it in the download, skip the padding of the source.
	 *
	 * @param array $t TAR state.
	 */
	private static function entry_done( &$t ) {
		if ( $t['keep'] ) {
			self::emit( Tar::pad( (int) $t['size'] ) );
		}
		$t['mode'] = $t['pad'] > 0 ? 'pad' : 'header';
		$t['need'] = $t['pad'];
	}
}

<?php
/**
 * Restore, first part: prepare.
 *
 * Puts a backup next to the website without changing the website: the encrypted files are
 * fetched from Google Drive where the backup is no longer on the server, checked against the
 * checksums of header.json, the files are unpacked into <workdir>/restore/files and the
 * database is put into tables of its own prefix (prefix()). Switching the website over to this
 * state is a later step and not part of this class yet.
 *
 * What is put back:
 * - scope "all":   database and files,
 * - scope "db":    the database only,
 * - scope "files": the files only.
 * A daily backup holds the whole database, but only the files changed since its full backup.
 * Its files are therefore unpacked over those of the full backup, and the files its content
 * list names as deleted are removed again.
 *
 * Phases:
 * - fetch:    download what is missing on the server from Google Drive, in pieces of CHUNK.
 * - sums:     size and SHA-256 of every file used against header.json.
 * - manifest: decrypt the content lists; note sizes, the checksum of the database and the list
 *             of deleted files; check the free space.
 * - db:       decrypt database.bck message by message and run its statements with the table
 *             prefix swapped for prefix().
 * - files:    decrypt the file parts in order and write the TAR stream to disk. Files named
 *             .htaccess are stored as .htaccess.bck-mcp-restore while they wait there.
 * - deleted:  remove the files the daily backup lists as deleted.
 * - finish:   forget the data keys, remove the fetched encrypted files, note the result.
 *
 * The key line is used once at the start to open the data keys of the backups needed and is
 * not stored. The data keys live encrypted in the job until it ends.
 *
 * A step the server cuts off is done again from the last saved state. Files are cut back to
 * the saved length before writing goes on. In the database, rows of the lost step may already
 * be there; the import therefore goes back to the last "DROP TABLE" of a saved step and fills
 * that table again from its start (at most MAX_REWINDS times per job).
 *
 * While the job runs, the file <root>/running exists. Whoever removes what the job put next
 * to the website removes this file first; a step that does not find it stops the job instead
 * of going on with half of its work gone.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restore job (prepare).
 */
class Restore_Job {

	const OPTION             = 'bck_mcp_restore'; // What is prepared: state, backup, scope, numbers.
	const PREFIX             = 'bckr_';           // Start of the table prefix of a prepared restore, see prefix().
	const CHUNK              = 8388608;           // 8 MB per request to Google Drive.
	const MAX_NETWORK_ERRORS = 8;                 // Network errors in a row before the job gives up.
	const MAX_REWINDS        = 5;                 // Times the database import may go back to a table start.
	const MARKER             = 'running';         // File in the restore folder while the job runs.
	const SCOPES             = array( 'all', 'db', 'files' );
	const HTACCESS           = '.bck-mcp-restore'; // Added to the name of an unpacked .htaccess.

	/**
	 * Output file of the current step (kept open while one file is written).
	 *
	 * @var resource|null
	 */
	private static $out = null;

	/**
	 * Path of the output file.
	 *
	 * @var string
	 */
	private static $out_path = '';

	/**
	 * Mark of the running job in the names of constraints (six hex characters).
	 *
	 * @var string
	 */
	private static $salt = '000000';

	/* ------------------------------------------------------------------ */
	/* State, folders, choices                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * What is prepared.
	 *
	 * @return array|null state (ready), target, base, scope, numbers; null if nothing.
	 */
	public static function state() {
		wp_cache_delete( self::OPTION, 'options' );
		$s = get_option( self::OPTION );
		return is_array( $s ) && isset( $s['state'] ) ? $s : null;
	}

	/**
	 * Table prefix of a prepared restore. It carries a mark of the site's own table prefix, so
	 * two websites that share one database never touch each other's tables.
	 *
	 * @return string e.g. bckr_3f9c_
	 */
	public static function prefix() {
		global $wpdb;
		return self::PREFIX . substr( md5( (string) $wpdb->prefix ), 0, 4 ) . '_';
	}

	/**
	 * Something of an earlier run is still there (files or tables), although nothing is noted
	 * as prepared: removing took too long, or a request ended early.
	 *
	 * @return bool
	 */
	public static function leftovers() {
		global $wpdb;
		$work = Workdir::path();
		if ( '' !== $work && is_dir( $work . '/restore' ) ) {
			$names = @scandir( $work . '/restore' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $names ) && count( $names ) > 2 ) {
				return true;
			}
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::prefix() ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Folder of the restore inside the working folder.
	 *
	 * @return string
	 * @throws \RuntimeException If it cannot be created.
	 */
	public static function base_dir() {
		$dir = Workdir::sub( 'restore' );
		if ( '' === $dir ) {
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
		return $dir;
	}

	/**
	 * Backups that can be put back: those on the server and those noted as uploaded to Google
	 * Drive, newest first. A daily backup is listed only together with its full backup.
	 *
	 * @return array List of id, kind, base_id, time, local.
	 */
	public static function choices() {
		$out = array();
		foreach ( Upload_Job::index() as $id => $rec ) {
			if ( ! preg_match( Backup_Job::ID_RE, (string) $id ) ) {
				continue;
			}
			$out[ (string) $id ] = array(
				'id'      => (string) $id,
				'kind'    => Backup_Job::kind_of( (string) $id ),
				'base_id' => isset( $rec['base_id'] ) ? (string) $rec['base_id'] : '',
				'time'    => Backup_Job::id_time( (string) $id ),
				'local'   => false,
			);
		}
		try {
			$local = Backup_Job::local();
		} catch ( \Throwable $e ) {
			$local = array();
		}
		foreach ( $local as $b ) {
			if ( ! $b['header'] ) {
				continue;
			}
			$id = (string) $b['id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'      => $id,
					'kind'    => Backup_Job::kind_of( $id ),
					'base_id' => isset( $b['header']['base_id'] ) ? (string) $b['header']['base_id'] : '',
					'time'    => Backup_Job::id_time( $id ),
					'local'   => true,
				);
			}
			$out[ $id ]['local'] = true;
		}
		$list = array();
		foreach ( $out as $id => $c ) {
			if ( 'daily' === $c['kind'] && ! isset( $out[ $c['base_id'] ] ) ) {
				continue;
			}
			$list[] = $c;
		}
		usort(
			$list,
			function ( $a, $b ) {
				return (int) $b['time'] - (int) $a['time'];
			}
		);
		return $list;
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
	 * Where a file of the backup lies while it waits next to the website. A file .htaccess gets
	 * another name there: inside the working folder it could lift the lock of that folder for
	 * everything below it.
	 *
	 * @param string $dest Target folder.
	 * @param string $path Path of the file in the backup.
	 * @return string
	 */
	private static function place( $dest, $path ) {
		return $dest . '/' . ( '.htaccess' === basename( $path ) ? $path . self::HTACCESS : $path );
	}

	/**
	 * Remove a folder of the restore with everything in it, for at most a number of seconds.
	 *
	 * @param string $dir     Folder below <workdir>/restore.
	 * @param float  $seconds Time limit.
	 * @return bool The folder is gone.
	 */
	public static function remove_tree( $dir, $seconds ) {
		$work = Workdir::path();
		if ( '' === $work || 0 !== strpos( (string) $dir, $work . '/restore' ) ) {
			return false;
		}
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return true;
		}
		$end   = microtime( true ) + (float) $seconds;
		$stack = array( $dir );
		while ( $stack ) {
			$cur   = (string) end( $stack );
			$names = @scandir( $cur ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$sub   = '';
			foreach ( is_array( $names ) ? $names : array() as $n ) {
				if ( '.' === $n || '..' === $n ) {
					continue;
				}
				$p = $cur . '/' . $n;
				if ( is_dir( $p ) && ! is_link( $p ) ) {
					$sub = $p;
					break;
				}
				@unlink( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			if ( '' !== $sub ) {
				$stack[] = $sub;
			} else {
				@rmdir( $cur ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				clearstatcache( true, $cur );
				if ( is_dir( $cur ) ) {
					return false; // Not removable; never loop on it.
				}
				array_pop( $stack );
			}
			if ( microtime( true ) > $end ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Drop the tables of a prepared restore.
	 *
	 * @return int Number of tables dropped.
	 */
	public static function drop_tables() {
		global $wpdb;
		$pre  = self::prefix();
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pre ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n    = 0;
		$wpdb->query( 'SET foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $t ) {
			if ( 0 === strpos( (string) $t, $pre ) ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Backup_Job::ident( (string) $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
				++$n;
			}
		}
		$wpdb->query( 'SET foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $n;
	}

	/**
	 * Discard what is prepared: the tables and the unpacked files.
	 *
	 * @throws \RuntimeException While a job runs, or when removing the files takes too long.
	 */
	public static function discard() {
		Restore_Switch::lock();
		try {
			if ( ! Restore_Switch::recover() ) {
				throw new \RuntimeException( __( 'An earlier try was cut off and could not be taken back completely. Nothing more is changed here.', 'bck-mcp' ) );
			}
			self::discard_locked();
		} finally {
			Restore_Switch::unlock();
		}
	}

	/**
	 * Discard what is prepared; the caller holds the lock of Restore_Switch, so no backup is
	 * being put in or taken out at the same moment.
	 *
	 * @throws \RuntimeException While a job runs, or when removing the files takes too long.
	 */
	private static function discard_locked() {
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running. Please wait until it has finished.', 'bck-mcp' ) );
		}
		$state = self::state();
		if ( Restore_Switch::old_exists() || ( $state && 'ready' !== $state['state'] ) ) {
			// The folder also holds the state from before a backup that was put in.
			throw new \RuntimeException( __( 'The state from before the last backup that was put in is still there. Delete it first, or undo putting that backup in.', 'bck-mcp' ) );
		}
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( self::base_dir() . '/' . self::MARKER ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		self::drop_tables();
		if ( ! self::remove_tree( self::base_dir(), 25 ) ) {
			throw new \RuntimeException( __( 'Removing the unpacked files takes longer. Please click “Discard” once more.', 'bck-mcp' ) );
		}
		delete_option( self::OPTION );
	}

	/* ------------------------------------------------------------------ */
	/* Start                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Entry of a file in the index of the backups in Google Drive.
	 *
	 * @param array  $rec  Index entry of the backup.
	 * @param string $name File name.
	 * @return array name, size, file_id.
	 * @throws \RuntimeException If the file is not listed.
	 */
	private static function drive_part( $rec, $name ) {
		foreach ( isset( $rec['parts'] ) ? (array) $rec['parts'] : array() as $p ) {
			if ( isset( $p['name'], $p['file_id'] ) && (string) $p['name'] === $name && '' !== (string) $p['file_id'] ) {
				return $p;
			}
		}
		/* translators: 1: file name, e.g. files-0001.bck, 2: backup ID */
		throw new \RuntimeException( sprintf( __( 'The file %1$s of %2$s is not noted as uploaded to Google Drive.', 'bck-mcp' ), $name, isset( $rec['id'] ) ? (string) $rec['id'] : '' ) );
	}

	/**
	 * Start preparing.
	 *
	 * @param string $id    Id of the backup to put back.
	 * @param string $scope all | db | files.
	 * @param string $line  Key line.
	 * @throws \RuntimeException If it cannot start.
	 */
	public static function start( $id, $scope, $line ) {
		Restore_Switch::lock();
		try {
			if ( ! Restore_Switch::recover() ) {
				throw new \RuntimeException( __( 'An earlier try was cut off and could not be taken back completely. Nothing more is changed here.', 'bck-mcp' ) );
			}
			self::start_locked( $id, $scope, $line );
		} finally {
			Restore_Switch::unlock();
		}
	}

	/**
	 * Start preparing; the caller holds the lock of Restore_Switch.
	 *
	 * @param string $id    Id of the backup to put back.
	 * @param string $scope all | db | files.
	 * @param string $line  Key line.
	 * @throws \RuntimeException If it cannot start.
	 */
	private static function start_locked( $id, $scope, $line ) {
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running.', 'bck-mcp' ) );
		}
		if ( Restore_Switch::old_exists() ) {
			throw new \RuntimeException( __( 'The state from before the last backup that was put in is still there. Delete it first, or undo putting that backup in.', 'bck-mcp' ) );
		}
		if ( self::state() ) {
			throw new \RuntimeException( __( 'A backup is already prepared. Discard it first.', 'bck-mcp' ) );
		}
		$id = (string) $id;
		if ( ! preg_match( Backup_Job::ID_RE, $id ) ) {
			throw new \RuntimeException( __( 'Please choose a backup.', 'bck-mcp' ) );
		}
		$scope = in_array( $scope, self::SCOPES, true ) ? (string) $scope : 'all';
		$idx   = Upload_Job::index();
		$base  = '';
		$ids   = array( $id );
		if ( 'daily' === Backup_Job::kind_of( $id ) && 'db' !== $scope ) {
			$h    = Backup_Job::read_header_by_id( $id );
			$base = $h ? (string) $h['base_id'] : ( isset( $idx[ $id ]['base_id'] ) ? (string) $idx[ $id ]['base_id'] : '' );
			if ( ! preg_match( Backup_Job::ID_RE, $base ) ) {
				/* translators: %s: backup ID */
				throw new \RuntimeException( sprintf( __( 'The full backup that %s belongs to is not known.', 'bck-mcp' ), $id ) );
			}
			$ids = array( $base, $id );
		}

		$root = self::base_dir();
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		self::drop_tables();
		if ( ! self::remove_tree( $root, 25 ) || '' === Workdir::sub( 'restore/fetch' ) ) {
			throw new \RuntimeException( __( 'The folder for the restore cannot be emptied. Please try again.', 'bck-mcp' ) );
		}

		$items = array();
		try {
			foreach ( $ids as $one ) {
				$header = Backup_Job::read_header_by_id( $one );
				if ( $header ) {
					$src = 'local';
					$dir = Backup_Job::dir( $one );
				} else {
					if ( ! isset( $idx[ $one ] ) || ! Google::is_connected() ) {
						/* translators: %s: backup ID */
						throw new \RuntimeException( sprintf( __( 'The backup %s is neither on the server nor reachable in Google Drive.', 'bck-mcp' ), $one ) );
					}
					$src = 'drive';
					$dir = Workdir::sub( 'restore/fetch/' . $one );
					if ( '' === $dir ) {
						throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
					}
					$head = Backup_Job::FILES['header'];
					$part = self::drive_part( $idx[ $one ], $head );
					file_put_contents( $dir . '/' . $head, Google::download( (string) $part['file_id'], 0, max( 1, (int) $part['size'] ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					$header = Backup_Job::read_header( $dir );
					if ( ! $header || ! isset( $header['id'], $header['parts'] ) || (string) $header['id'] !== $one ) {
						/* translators: %s: backup ID */
						throw new \RuntimeException( sprintf( __( 'header.json of %s from Google Drive is not readable.', 'bck-mcp' ), $one ) );
					}
				}
				$need = array( Backup_Job::FILES['manifest'] );
				if ( $one === $id && 'files' !== $scope ) {
					$need[] = Backup_Job::FILES['database'];
				}
				if ( 'db' !== $scope ) {
					$need = array_merge( $need, Backup_Job::parts( $header ) );
				}
				$dk      = Keys::open_data_key( $line, (string) $header['sealed_data_key'], (string) $header['fingerprint'] );
				$items[] = array(
					'id'    => $one,
					'kind'  => (string) $header['kind'],
					'src'   => $src,
					'dir'   => $dir,
					'key'   => Secrets::encrypt( base64_encode( $dk ) ),
					'need'  => $need,
					'files' => 0,
					'plain' => 0,
				);
				sodium_memzero( $dk );
			}
		} catch ( \Throwable $e ) {
			self::remove_tree( $root, 10 );
			throw new \RuntimeException( $e->getMessage() );
		}
		file_put_contents( $root . '/' . self::MARKER, (string) time() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		Engine::start(
			array(
				'type'       => 'restore',
				'scope'      => $scope,
				'target'     => $id,
				'base'       => $base,
				'root'       => $root,
				'items'      => $items,
				'phase'      => 'fetch',
				'i'          => 0,
				'n'          => 0,
				'net_errors' => 0,
				'rewinds'    => 0,
				'dbinfo'     => null,
				'db'         => null,
				'files'      => null,
				'res'        => array(
					'fetched'   => 0,
					'tables'    => 0,
					'sql_bytes' => 0,
					'files'     => 0,
					'bytes'     => 0,
					'deleted'   => 0,
					'skipped'   => 0,
				),
			)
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
			throw new \RuntimeException( __( 'The data key of the restore cannot be read.', 'bck-mcp' ) );
		}
		return $dk;
	}

	/**
	 * File parts an item needs, in order.
	 *
	 * @param array $it Item.
	 * @return array File names.
	 */
	private static function file_parts( $it ) {
		$parts = array();
		foreach ( (array) $it['need'] as $n ) {
			if ( preg_match( '/^files-\d{4,}\.bck$/', (string) $n ) ) {
				$parts[] = (string) $n;
			}
		}
		return $parts;
	}

	/* ------------------------------------------------------------------ */
	/* Steps                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * One step.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	public static function step( $job ) {
		if ( 'finish' !== $job['phase'] && ! is_file( $job['root'] . '/' . self::MARKER ) ) {
			// Cancelled, failed or discarded in another request: what this job put next to the
			// website is gone or going. Never go on with half of it.
			throw new \RuntimeException( __( 'Preparing was stopped: what it had fetched and unpacked was removed while it ran.', 'bck-mcp' ) );
		}
		while ( 'running' === $job['status'] && ! Engine::stop() ) {
			$before = $job['phase'];
			switch ( $job['phase'] ) {
				case 'fetch':
					$job = self::fetch( $job );
					break;
				case 'sums':
					$job = self::sums( $job );
					break;
				case 'manifest':
					$job = self::manifests( $job );
					break;
				case 'db':
					$job = self::db( $job );
					break;
				case 'files':
					$job = self::files( $job );
					break;
				case 'deleted':
					$job = self::deleted( $job );
					break;
				default:
					return self::finish( $job );
			}
			if ( $before === $job['phase'] || 'finish' === $job['phase'] ) {
				// The phase needs another step (time is up, or Google asked for a pause). The end
				// always gets a step of its own: it removes what the phases before it read, so it
				// must not run in a step whose state may be lost.
				break;
			}
		}
		return $job;
	}

	/**
	 * Download from Google Drive what is not on the server.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function fetch( $job ) {
		$idx = Upload_Job::index();
		while ( $job['i'] < count( $job['items'] ) && ! Engine::stop() ) {
			$it = $job['items'][ $job['i'] ];
			if ( 'drive' !== $it['src'] || $job['n'] >= count( $it['need'] ) ) {
				++$job['i'];
				$job['n'] = 0;
				continue;
			}
			$name = (string) $it['need'][ $job['n'] ];
			$part = self::drive_part( isset( $idx[ $it['id'] ] ) ? $idx[ $it['id'] ] : array( 'id' => $it['id'] ), $name );
			$file = $it['dir'] . '/' . $name;
			$size = (int) $part['size'];
			clearstatcache( true, $file );
			$have = is_file( $file ) ? (int) filesize( $file ) : 0;
			if ( $have > $size ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$have = 0;
			}
			if ( $have >= $size ) {
				++$job['n'];
				continue;
			}
			try {
				$data = Google::download( (string) $part['file_id'], $have, (int) min( self::CHUNK, $size - $have ) );
			} catch ( \RuntimeException $e ) {
				$code = (int) $e->getCode();
				if ( 429 !== $code && $code < 500 ) {
					throw $e;
				}
				++$job['net_errors'];
				if ( (int) $job['net_errors'] > self::MAX_NETWORK_ERRORS ) {
					throw $e;
				}
				sleep( 2 );
				break;
			}
			if ( '' === $data ) {
				/* translators: %s: file name, e.g. files-0001.bck */
				throw new \RuntimeException( sprintf( __( 'Google Drive sent no data for %s.', 'bck-mcp' ), $name ) );
			}
			$h = fopen( $file, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $h || strlen( $data ) !== fwrite( $h, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				/* translators: %s: file name */
				throw new \RuntimeException( sprintf( __( 'The file %s cannot be written. Is the disk full?', 'bck-mcp' ), $name ) );
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$job['res']['fetched'] += strlen( $data );
			$job['net_errors']      = 0;
			unset( $data );
		}
		if ( $job['i'] >= count( $job['items'] ) ) {
			$job['phase'] = 'sums';
			$job['i']     = 0;
			$job['n']     = 0;
		}
		return $job;
	}

	/**
	 * Size and SHA-256 of every file used, against header.json.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException If a file is missing, incomplete or changed.
	 */
	private static function sums( $job ) {
		$header = null;
		$of     = -1;
		while ( $job['i'] < count( $job['items'] ) && ! Engine::stop() ) {
			$it = $job['items'][ $job['i'] ];
			if ( $job['n'] >= count( $it['need'] ) ) {
				++$job['i'];
				$job['n'] = 0;
				continue;
			}
			if ( $of !== (int) $job['i'] ) {
				$header = Backup_Job::read_header( $it['dir'] );
				$of     = (int) $job['i'];
			}
			if ( ! $header ) {
				/* translators: %s: backup ID */
				throw new \RuntimeException( sprintf( __( 'The header of %s has disappeared.', 'bck-mcp' ), $it['id'] ) );
			}
			$name = (string) $it['need'][ $job['n'] ];
			$want = null;
			foreach ( (array) $header['parts'] as $p ) {
				if ( basename( (string) $p['name'] ) === $name ) {
					$want = $p;
					break;
				}
			}
			$file = $it['dir'] . '/' . $name;
			clearstatcache( true, $file );
			if ( ! $want || ! is_file( $file ) || (int) filesize( $file ) !== (int) $want['size'] || ! hash_equals( (string) $want['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
				/* translators: 1: file name, e.g. files-0001.bck, 2: backup ID */
				throw new \RuntimeException( sprintf( __( 'The file %1$s of %2$s is missing, incomplete or changed.', 'bck-mcp' ), $name, $it['id'] ) );
			}
			++$job['n'];
		}
		if ( $job['i'] >= count( $job['items'] ) ) {
			$job['phase'] = 'manifest';
			$job['i']     = 0;
			$job['n']     = 0;
		}
		return $job;
	}

	/**
	 * Decrypt the content lists: sizes, the checksum of the database, the deleted files.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function manifests( $job ) {
		global $wpdb;
		$name  = Backup_Job::FILES['manifest'];
		$plain = 0;
		foreach ( $job['items'] as $i => $it ) {
			$dk   = self::data_key( $it );
			$gz   = Crypt_File::read_all( $it['dir'] . '/' . $name, $dk, $it['id'] . '/' . $name );
			$json = gzdecode( $gz );
			$data = is_string( $json ) ? json_decode( $json, true ) : null;
			sodium_memzero( $dk );
			unset( $gz, $json );
			if ( ! is_array( $data ) || ! isset( $data['files'], $data['database']['chain'] ) ) {
				/* translators: 1: file name, e.g. manifest.bck, 2: backup ID */
				throw new \RuntimeException( sprintf( __( '%1$s of %2$s is decrypted but not readable.', 'bck-mcp' ), $name, $it['id'] ) );
			}
			$size = 0;
			foreach ( isset( $data['parts'] ) ? (array) $data['parts'] : array() as $p ) {
				$size += isset( $p['plain_size'] ) ? (int) $p['plain_size'] : 0;
			}
			$job['items'][ $i ]['files'] = count( $data['files'] );
			$job['items'][ $i ]['plain'] = $size;
			$plain                      += $size;
			if ( $it['id'] === $job['target'] ) {
				$job['dbinfo'] = array(
					'chain'     => (string) $data['database']['chain'],
					'sql_bytes' => (int) $data['database']['sql_bytes'],
					'prefix'    => isset( $data['database']['prefix'] ) && '' !== (string) $data['database']['prefix'] ? (string) $data['database']['prefix'] : (string) $wpdb->prefix,
				);
				$deleted       = isset( $data['deleted'] ) && is_array( $data['deleted'] ) ? array_values( $data['deleted'] ) : array();
				file_put_contents( $job['root'] . '/deleted.json', (string) wp_json_encode( $deleted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			unset( $data );
		}
		if ( 'db' !== $job['scope'] ) {
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $job['root'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$need = (int) ( $plain * 1.05 ) + 100 * 1048576;
			if ( false !== $free && $free < $need ) {
				/* translators: 1: space needed, e.g. 2.4 GB, 2: free space */
				throw new \RuntimeException( sprintf( __( 'Not enough free space on the server: about %1$s needed, %2$s free.', 'bck-mcp' ), Selftest::size( $need ), Selftest::size( (int) $free ) ) );
			}
		}
		$job['phase'] = 'files' === $job['scope'] ? 'files' : 'db';
		$job['i']     = 0;
		$job['n']     = 0;
		return $job;
	}

	/* ------------------------------------------------------------------ */
	/* Phase db                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Run one statement on the connection of WordPress, without the checks wpdb makes on the
	 * text of a query (they would cost time on statements of a megabyte and may refuse them).
	 *
	 * @param string $sql   Statement.
	 * @param string $table What the statement is about, for the error message.
	 * @throws \RuntimeException On a database error.
	 */
	private static function run( $sql, $table ) {
		global $wpdb;
		$dbh = $wpdb->dbh;
		$err = '';
		try {
			if ( $dbh instanceof \mysqli ) {
				$ok = mysqli_query( $dbh, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
				if ( false === $ok ) {
					$err = (string) mysqli_error( $dbh ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error
				} elseif ( $ok instanceof \mysqli_result ) {
					mysqli_free_result( $ok ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_free_result
				}
			} else {
				$ok = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				if ( false === $ok ) {
					$err = (string) $wpdb->last_error;
				}
			}
		} catch ( \Throwable $e ) {
			$ok  = false;
			$err = $e->getMessage();
		}
		if ( false === $ok ) {
			/* translators: 1: table name, 2: error message of the database */
			throw new \RuntimeException( sprintf( __( 'Database error in %1$s: %2$s', 'bck-mcp' ), $table, $err ) );
		}
	}

	/**
	 * Name of a table of the backup next to the website: its prefix swapped for prefix().
	 *
	 * @param string $name Table name in the backup.
	 * @param string $from Table prefix of the backup.
	 * @return string
	 * @throws \RuntimeException If the name does not fit.
	 */
	private static function rename( $name, $from ) {
		if ( '' === $from || 0 !== strpos( $name, $from ) ) {
			/* translators: 1: table name, 2: table prefix, e.g. wp_ */
			throw new \RuntimeException( sprintf( __( 'The table %1$s of the backup does not start with the table prefix %2$s.', 'bck-mcp' ), $name, $from ) );
		}
		$new = self::prefix() . substr( $name, strlen( $from ) );
		if ( strlen( $new ) > 64 ) {
			/* translators: %s: table name */
			throw new \RuntimeException( sprintf( __( 'The name of the table %s is too long to put it next to the website.', 'bck-mcp' ), $name ) );
		}
		return $new;
	}

	/**
	 * A statement of the backup, rewritten for the tables next to the website.
	 *
	 * @param string $st   Statement without the closing semicolon.
	 * @param string $from Table prefix of the backup.
	 * @return array|null kind (drop | create | insert), table, sql; null for a statement to skip.
	 * @throws \RuntimeException For a statement the backup never writes.
	 */
	private static function statement( $st, $from ) {
		if ( 0 === strncmp( $st, 'INSERT INTO `', 13 ) ) {
			$kind = 'insert';
			$head = 12;
		} elseif ( 0 === strncmp( $st, 'DROP TABLE IF EXISTS `', 22 ) ) {
			$kind = 'drop';
			$head = 21;
		} elseif ( 0 === strncmp( $st, 'CREATE TABLE `', 14 ) ) {
			$kind = 'create';
			$head = 13;
		} elseif ( 0 === strncmp( $st, 'SET ', 4 ) ) {
			return null; // The session is set up by this class for every step.
		} else {
			throw new \RuntimeException( __( 'The database of the backup contains a statement that cannot be put back.', 'bck-mcp' ) );
		}
		// $head is the position of the opening backtick; a backtick inside the name is doubled.
		$len = strlen( $st );
		$at  = $head + 1;
		while ( true ) {
			$p = strpos( $st, '`', $at );
			if ( false === $p ) {
				throw new \RuntimeException( __( 'The database of the backup contains a statement that cannot be put back.', 'bck-mcp' ) );
			}
			if ( $p + 1 < $len && '`' === $st[ $p + 1 ] ) {
				$at = $p + 2;
				continue;
			}
			break;
		}
		$name = str_replace( '``', '`', substr( $st, $head + 1, $p - $head - 1 ) );
		$new  = self::rename( $name, $from );
		$sql  = substr( $st, 0, $head ) . Backup_Job::ident( $new ) . substr( $st, $p + 1 );
		if ( 'create' === $kind ) {
			// A table that only passes rows on to other tables would write into the website.
			if ( preg_match( '/\)\s*ENGINE\s*=\s*(MRG_MYISAM|MERGE|FEDERATED|CONNECT|SPIDER)\b/i', $sql ) ) {
				throw new \RuntimeException( __( 'The database of the backup contains a statement that cannot be put back.', 'bck-mcp' ) );
			}
			// Foreign keys point to the tables next to the website; they and named checks need
			// names of their own, because such names count for the whole database.
			$sql = (string) preg_replace_callback(
				'/\bREFERENCES `((?:[^`]|``)+)`/',
				function ( $m ) use ( $from ) {
					return 'REFERENCES ' . Backup_Job::ident( self::rename( str_replace( '``', '`', $m[1] ), $from ) );
				},
				$sql
			);
			$sql = (string) preg_replace_callback(
				'/\bCONSTRAINT `((?:[^`]|``)+)` (FOREIGN KEY|CHECK)\b/',
				function ( $m ) {
					// The name without what an earlier restore put in front, then a mark of this
					// run: the tables of the website may already carry names of an earlier one.
					$c = (string) preg_replace( '/^' . self::PREFIX . '[0-9a-f]{4}_(?:[0-9a-f]{6}_)?/', '', str_replace( '``', '`', $m[1] ) );
					$c = self::prefix() . self::$salt . '_' . $c;
					if ( strlen( $c ) > 64 ) {
						$c = self::prefix() . self::$salt . '_' . md5( $c );
					}
					return 'CONSTRAINT ' . Backup_Job::ident( $c ) . ' ' . $m[2];
				},
				$sql
			);
		}
		return array( $kind, $new, $sql );
	}

	/**
	 * Fresh state of the database import.
	 *
	 * @param int $seen Interruptions of the job so far.
	 * @return array
	 */
	private static function db_fresh( $seen ) {
		return array(
			'r'      => null,
			'chain'  => str_repeat( '0', 64 ),
			'sql'    => 0,
			'tables' => 0,
			'stmts'  => 0,
			'skip'   => 0,
			'mark'   => null,
			'seen'   => (int) $seen,
		);
	}

	/**
	 * Decrypt the database message by message and run its statements under prefix().
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function db( $job ) {
		$it = null;
		foreach ( $job['items'] as $one ) {
			if ( $one['id'] === $job['target'] ) {
				$it = $one;
			}
		}
		if ( ! $it || ! is_array( $job['dbinfo'] ) ) {
			throw new \RuntimeException( __( 'The data key of the restore cannot be read.', 'bck-mcp' ) );
		}
		$seen = isset( $job['interruptions'] ) ? (int) $job['interruptions'] : 0;
		$d    = $job['db'];
		if ( ! is_array( $d ) ) {
			$d = self::db_fresh( $seen );
		} elseif ( $seen > (int) $d['seen'] ) {
			// A step was cut off: rows of it may be in the table. Back to the last DROP TABLE of a
			// saved step, which empties the table and fills it again.
			$job['rewinds'] = ( isset( $job['rewinds'] ) ? (int) $job['rewinds'] : 0 ) + 1;
			if ( (int) $job['rewinds'] > self::MAX_REWINDS ) {
				throw new \RuntimeException( __( 'The server cut off preparing the database too often.', 'bck-mcp' ) );
			}
			if ( is_array( $d['mark'] ) ) {
				$m           = $d['mark'];
				$d['r']      = $m['r'];
				$d['chain']  = $m['chain'];
				$d['sql']    = $m['sql'];
				$d['tables'] = $m['tables'];
				$d['stmts']  = $m['stmts'];
				$d['skip']   = $m['si'];
			} else {
				$d = self::db_fresh( $seen );
			}
			$d['seen'] = $seen;
		}

		$name       = Backup_Job::FILES['database'];
		$file       = $it['dir'] . '/' . $name;
		$from       = (string) $job['dbinfo']['prefix'];
		self::$salt = substr( md5( (string) $job['started'] . '|' . (string) $job['target'] ), 0, 6 );
		if ( null === $d['r'] ) {
			$dk     = self::data_key( $it );
			$d['r'] = Crypt_File::reader( $file, $dk, $it['id'] . '/' . $name );
			sodium_memzero( $dk );
		}

		self::run( 'SET @bck_mcp_mode = @@SESSION.sql_mode', 'SET' );
		self::run( 'SET foreign_key_checks = 0', 'SET' );
		self::run( 'SET unique_checks = 0', 'SET' );
		self::run( "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'", 'SET' );
		$h = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		try {
			while ( ! $d['r']['done'] && ! Engine::stop() ) {
				$before     = array(
					'r'     => $d['r'],
					'chain' => $d['chain'],
					'sql'   => $d['sql'],
				);
				$r          = $d['r'];
				$gz         = Crypt_File::pull( $r, $h );
				$d['r']     = $r;
				$d['chain'] = hash( 'sha256', $d['chain'] . hash( 'sha256', $gz ) );
				$sql        = @gzdecode( $gz ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				unset( $gz );
				if ( false === $sql ) {
					/* translators: 1: file name, e.g. database.bck, 2: backup ID */
					throw new \RuntimeException( sprintf( __( '%1$s of %2$s: a section cannot be unpacked.', 'bck-mcp' ), $name, $it['id'] ) );
				}
				$d['sql'] += strlen( $sql );
				// Every statement of the backup ends with a semicolon at the end of a line; line
				// breaks inside values are written as \n, so this cut never falls into a value.
				$list = explode( ";\n", $sql );
				unset( $sql );
				$skip      = (int) $d['skip'];
				$d['skip'] = 0;
				foreach ( $list as $si => $st ) {
					if ( $si < $skip ) {
						continue;
					}
					// Comment lines and empty lines in front of a statement.
					$st = ltrim( $st, "\n" );
					while ( 0 === strncmp( $st, '--', 2 ) ) {
						$nl = strpos( $st, "\n" );
						$st = false === $nl ? '' : ltrim( substr( $st, $nl + 1 ), "\n" );
					}
					if ( '' === $st ) {
						continue;
					}
					$s = self::statement( $st, $from );
					if ( null === $s ) {
						continue;
					}
					if ( 'drop' === $s[0] ) {
						$d['mark'] = array(
							'r'      => $before['r'],
							'chain'  => $before['chain'],
							'sql'    => $before['sql'],
							'si'     => $si,
							'tables' => $d['tables'],
							'stmts'  => $d['stmts'],
						);
					}
					self::run( $s[2], $s[1] );
					if ( 'create' === $s[0] ) {
						++$d['tables'];
					}
					++$d['stmts'];
				}
				unset( $list );
			}
		} finally {
			if ( $h ) {
				fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			try {
				self::run( 'SET foreign_key_checks = 1', 'SET' );
				self::run( 'SET unique_checks = 1', 'SET' );
				self::run( 'SET sql_mode = @bck_mcp_mode', 'SET' );
			} catch ( \Throwable $e ) {
				unset( $e ); // The connection is gone; the error that caused it is reported.
			}
		}

		if ( $d['r']['done'] ) {
			if ( ! hash_equals( (string) $job['dbinfo']['chain'], (string) $d['chain'] ) || (int) $d['sql'] !== (int) $job['dbinfo']['sql_bytes'] ) {
				throw new \RuntimeException( __( 'The database of the backup did not arrive complete: its checksum differs from the one noted at backup time.', 'bck-mcp' ) );
			}
			global $wpdb;
			$there = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::prefix() ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( count( (array) $there ) !== (int) $d['tables'] ) {
				/* translators: 1: number of tables found, 2: number of tables the backup holds */
				throw new \RuntimeException( sprintf( __( 'The database of the backup did not arrive complete: %1$s of %2$s tables are there.', 'bck-mcp' ), number_format_i18n( count( (array) $there ) ), number_format_i18n( (int) $d['tables'] ) ) );
			}
			$job['res']['tables']    = (int) $d['tables'];
			$job['res']['sql_bytes'] = (int) $d['sql'];
			$d['r']                  = null;
			$d['mark']               = null;
			$job['phase']            = 'db' === $job['scope'] ? 'finish' : 'files';
		}
		$job['db'] = $d;
		return $job;
	}

	/* ------------------------------------------------------------------ */
	/* Phase files                                                         */
	/* ------------------------------------------------------------------ */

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
	 * Close the output file of this step.
	 */
	private static function out_close() {
		if ( self::$out ) {
			fclose( self::$out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		self::$out      = null;
		self::$out_path = '';
	}

	/**
	 * Write bytes of a file at an offset. Whatever is in the file behind the offset is cut off
	 * first: it comes from a step that was cut off, or from the full backup below a daily one.
	 *
	 * @param string $abs   Path.
	 * @param int    $off   Offset.
	 * @param string $chunk Bytes.
	 * @throws \RuntimeException If the file cannot be written.
	 */
	private static function out_write( $abs, $off, $chunk ) {
		if ( ! self::$out || self::$out_path !== $abs ) {
			self::out_close();
			$dir = dirname( $abs );
			if ( ! is_dir( $dir ) ) {
				// A file of the full backup that is a folder in the daily backup makes way.
				$up = $dir;
				while ( strlen( $up ) > 1 && ! file_exists( $up ) ) {
					$up = dirname( $up );
				}
				if ( is_file( $up ) ) {
					@unlink( $up ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
				if ( ! wp_mkdir_p( $dir ) ) {
					/* translators: %s: folder path */
					throw new \RuntimeException( sprintf( __( 'The folder %s cannot be created.', 'bck-mcp' ), $dir ) );
				}
			}
			if ( is_dir( $abs ) ) {
				self::remove_tree( $abs, 5 ); // The other way round: a folder that is a file now.
			}
			$h = @fopen( $abs, 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $h ) {
				/* translators: %s: file name */
				throw new \RuntimeException( sprintf( __( 'The file %s cannot be written. Is the disk full?', 'bck-mcp' ), basename( $abs ) ) );
			}
			ftruncate( $h, (int) $off );
			fseek( $h, (int) $off );
			self::$out      = $h;
			self::$out_path = $abs;
		}
		if ( '' !== $chunk && strlen( $chunk ) !== fwrite( self::$out, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			/* translators: %s: file name */
			throw new \RuntimeException( sprintf( __( 'The file %s cannot be written. Is the disk full?', 'bck-mcp' ), basename( $abs ) ) );
		}
	}

	/**
	 * Decrypt the file parts in order and write the TAR stream to <root>/files.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function files( $job ) {
		$f = $job['files'];
		if ( ! is_array( $f ) ) {
			$f = array(
				'i'       => 0,
				'pi'      => 0,
				'r'       => null,
				't'       => self::tar_state(),
				'n'       => 0,
				'bytes'   => 0,
				'skipped' => 0,
			);
		}
		$dest = $job['root'] . '/files';
		while ( $f['i'] < count( $job['items'] ) && ! Engine::stop() ) {
			$it    = $job['items'][ $f['i'] ];
			$parts = self::file_parts( $it );
			if ( $f['pi'] >= count( $parts ) ) {
				if ( $parts && 'end' !== $f['t']['mode'] ) {
					/* translators: %s: backup ID */
					throw new \RuntimeException( sprintf( __( 'The files of %s end too early: the end mark of the stream is missing.', 'bck-mcp' ), $it['id'] ) );
				}
				++$f['i'];
				$f['pi'] = 0;
				$f['r']  = null;
				$f['t']  = self::tar_state();
				continue;
			}
			$name = $parts[ $f['pi'] ];
			$file = $it['dir'] . '/' . $name;
			if ( null === $f['r'] ) {
				$dk     = self::data_key( $it );
				$f['r'] = Crypt_File::reader( $file, $dk, $it['id'] . '/' . $name );
				sodium_memzero( $dk );
			}
			$t        = $f['t'];
			$t['hb']  = base64_decode( (string) $t['hb'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$t['pax'] = base64_decode( (string) $t['pax'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$r        = $f['r'];
			$h        = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			try {
				while ( ! $r['done'] && ! Engine::stop() ) {
					$data = Crypt_File::pull( $r, $h );
					self::feed( $t, $f, $data, $dest );
				}
			} finally {
				if ( $h ) {
					fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				self::out_close();
			}
			$t['hb']  = base64_encode( (string) $t['hb'] );
			$t['pax'] = base64_encode( (string) $t['pax'] );
			$f['t']   = $t;
			$f['r']   = $r;
			if ( $r['done'] ) {
				$f['r'] = null;
				++$f['pi'];
			}
		}
		$job['res']['files']   = (int) $f['n'];
		$job['res']['bytes']   = (int) $f['bytes'];
		$job['res']['skipped'] = (int) $f['skipped'];
		if ( $f['i'] >= count( $job['items'] ) ) {
			$job['phase'] = 'daily' === Backup_Job::kind_of( (string) $job['target'] ) ? 'deleted' : 'finish';
			$job['n']     = 0;
		}
		$job['files'] = $f;
		return $job;
	}

	/**
	 * Feed decrypted bytes into the TAR reader and write the files.
	 *
	 * @param array  $t    TAR state (raw buffers).
	 * @param array  $f    Counters of the phase.
	 * @param string $data Bytes.
	 * @param string $dest Target folder.
	 * @throws \RuntimeException On a damaged stream or when a file cannot be written.
	 */
	private static function feed( &$t, &$f, $data, $dest ) {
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
				$path      = '' !== $t['path'] ? $t['path'] : (string) $hdr['path'];
				$t['path'] = '';
				$ok        = self::safe( $path );
				$t['e']    = array(
					'path'  => $path,
					'off'   => 0,
					'mtime' => (int) $hdr['mtime'],
					'ok'    => $ok,
				);
				$t['mode'] = 'data';
				$t['need'] = $size;
				$t['pad']  = Tar::pad_len( $size );
				if ( $ok ) {
					self::out_write( self::place( $dest, $path ), 0, '' ); // Creates the file, or empties the one below.
				} else {
					++$f['skipped'];
				}
				if ( 0 === $size ) {
					self::entry_done( $t, $f, $dest );
				}
				continue;
			}
			$take       = (int) min( $t['need'], $len - $pos );
			$chunk      = substr( $data, $pos, $take );
			$pos       += $take;
			$t['need'] -= $take;
			if ( 'data' === $t['mode'] ) {
				if ( $t['e']['ok'] && $take > 0 ) {
					self::out_write( self::place( $dest, $t['e']['path'] ), (int) $t['e']['off'], $chunk );
				}
				$t['e']['off'] += $take;
				$f['bytes']    += $take;
				if ( 0 === $t['need'] ) {
					self::entry_done( $t, $f, $dest );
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
	 * A file of the TAR stream is complete: close it and give it the time of the original.
	 *
	 * @param array  $t    TAR state.
	 * @param array  $f    Counters of the phase.
	 * @param string $dest Target folder.
	 */
	private static function entry_done( &$t, &$f, $dest ) {
		if ( $t['e']['ok'] ) {
			self::out_close();
			@touch( self::place( $dest, $t['e']['path'] ), (int) $t['e']['mtime'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch
			++$f['n'];
		}
		$t['e']    = null;
		$t['mode'] = $t['pad'] > 0 ? 'pad' : 'header';
		$t['need'] = $t['pad'];
	}

	/**
	 * Remove the files the daily backup lists as deleted since its full backup.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private static function deleted( $job ) {
		$file = $job['root'] . '/deleted.json';
		$list = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$list = is_array( $list ) ? $list : array();
		$dest = $job['root'] . '/files';
		while ( $job['n'] < count( $list ) && ! Engine::stop() ) {
			$p = (string) $list[ $job['n'] ];
			if ( self::safe( $p ) && is_file( self::place( $dest, $p ) ) ) {
				@unlink( self::place( $dest, $p ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				++$job['res']['deleted'];
			}
			++$job['n'];
		}
		if ( $job['n'] >= count( $list ) ) {
			$job['phase'] = 'finish';
		}
		return $job;
	}

	/* ------------------------------------------------------------------ */
	/* End                                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Note the result, forget the data keys and remove the fetched encrypted files.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private static function finish( $job ) {
		foreach ( $job['items'] as $i => $it ) {
			$job['items'][ $i ]['key'] = '';
		}
		self::remove_tree( $job['root'] . '/fetch', 8 );
		@unlink( $job['root'] . '/deleted.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		update_option(
			self::OPTION,
			array(
				'state'     => 'ready',
				'time'      => time(),
				'duration'  => time() - (int) $job['started'],
				'target'    => (string) $job['target'],
				'base'      => (string) $job['base'],
				'scope'     => (string) $job['scope'],
				'prefix'    => self::prefix(),
				'from_prefix' => is_array( $job['dbinfo'] ) ? (string) $job['dbinfo']['prefix'] : '',
				'tables'    => (int) $job['res']['tables'],
				'sql_bytes' => (int) $job['res']['sql_bytes'],
				'files'     => (int) $job['res']['files'],
				'bytes'     => (int) $job['res']['bytes'],
				'deleted'   => (int) $job['res']['deleted'],
				'skipped'   => (int) $job['res']['skipped'],
				'fetched'   => (int) $job['res']['fetched'],
			),
			false
		);
		@unlink( $job['root'] . '/' . self::MARKER ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$job['status'] = 'done';
		return $job;
	}

	/**
	 * The job failed or was cancelled: forget the data keys and remove what it put next to the
	 * website. What does not go in a few seconds goes at the next start or with "Discard".
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	public static function cleanup( $job ) {
		foreach ( $job['items'] as $i => $it ) {
			$job['items'][ $i ]['key'] = '';
		}
		self::out_close();
		// First the mark: a step of this job running in another request then stops.
		@unlink( $job['root'] . '/' . self::MARKER ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		try {
			self::drop_tables();
			self::remove_tree( (string) $job['root'], 8 );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		delete_option( self::OPTION );
		return $job;
	}

	/**
	 * Progress text.
	 *
	 * @param array $job Job.
	 * @return string
	 */
	public static function describe( $job ) {
		switch ( $job['phase'] ) {
			case 'fetch':
				$it   = isset( $job['items'][ $job['i'] ] ) ? $job['items'][ $job['i'] ] : null;
				$name = $it && isset( $it['need'][ $job['n'] ] ) ? (string) $it['need'][ $job['n'] ] : '';
				if ( ! $it || '' === $name ) {
					return __( 'Preparing: fetching from Google Drive …', 'bck-mcp' );
				}
				/* translators: 1: file name, e.g. files-0001.bck, 2: backup ID, 3: size fetched so far, e.g. 96 MB */
				return sprintf( __( 'Preparing: fetching %1$s of %2$s from Google Drive, %3$s so far …', 'bck-mcp' ), $name, $it['id'], Selftest::size( (int) $job['res']['fetched'] ) );
			case 'sums':
				$it = isset( $job['items'][ $job['i'] ] ) ? $job['items'][ $job['i'] ] : null;
				/* translators: %s: backup ID */
				return sprintf( __( 'Preparing: checksums of the encrypted files of %s …', 'bck-mcp' ), $it ? $it['id'] : (string) $job['target'] );
			case 'manifest':
				return __( 'Preparing: decrypting the content lists …', 'bck-mcp' );
			case 'db':
				$d = is_array( $job['db'] ) ? $job['db'] : array(
					'tables' => 0,
					'sql'    => 0,
				);
				return sprintf(
					/* translators: 1: number of tables so far, 2: size of the SQL so far, e.g. 12.5 MB */
					_n( 'Preparing: putting the database next to the website, %1$s table, %2$s SQL so far …', 'Preparing: putting the database next to the website, %1$s tables, %2$s SQL so far …', (int) $d['tables'], 'bck-mcp' ),
					number_format_i18n( (int) $d['tables'] ),
					Selftest::size( (int) $d['sql'] )
				);
			case 'files':
				$f  = is_array( $job['files'] ) ? $job['files'] : array(
					'i'  => 0,
					'pi' => 0,
					'n'  => 0,
				);
				$it = isset( $job['items'][ $f['i'] ] ) ? $job['items'][ $f['i'] ] : null;
				return sprintf(
					/* translators: 1: backup ID, 2: number of the part, 3: number of files unpacked so far */
					_n( 'Preparing: unpacking the files of %1$s, part %2$s, %3$s file so far …', 'Preparing: unpacking the files of %1$s, part %2$s, %3$s files so far …', (int) $f['n'], 'bck-mcp' ),
					$it ? $it['id'] : (string) $job['target'],
					number_format_i18n( (int) $f['pi'] + 1 ),
					number_format_i18n( (int) $f['n'] )
				);
			case 'deleted':
				return __( 'Preparing: removing the files that were deleted before the backup …', 'bck-mcp' );
		}
		return __( 'Preparing: finishing …', 'bck-mcp' );
	}
}

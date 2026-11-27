<?php
/**
 * Backup job: packed and encrypted on the server. The upload to Google Drive follows as its own
 * job (Upload_Job), started by the schedule as soon as this one is done.
 *
 * Phases:
 * - scan:     list all files below the WordPress folder (path, size, mtime) into file-list.jsonl.
 * - select:   daily backup only, compare with the list of the full backup: new or changed
 *             files go into selection.jsonl, missing ones into the list of deleted files.
 * - db:       export all tables with the site prefix as SQL; every message is one gzip member,
 *             so the decrypted file is a normal .sql.gz.
 * - pack:     write a TAR stream of the selected files and cut it into parts of 32 MB, each
 *             encrypted as files-0001.bck, files-0002.bck, ...
 * - manifest: the list of packed files, deleted files, database checksum and warnings,
 *             encrypted as manifest.bck.
 * - finish:   header.json last: date, kind, parts with SHA-256, fingerprint, sealed data key.
 *             Only header.json makes a backup valid.
 *
 * Local layout: a backup is made in <workdir>/in-progress/<id>/ and moved to
 * <workdir>/backups/<id>/ when header.json is written. Files: header.json, manifest.bck,
 * database.bck, files-0001.bck ..., run.json (run statistics), drive.json (upload state) and,
 * for a full backup, file-list.jsonl (file list in plain text as the base for the daily backups;
 * it stays on the server, which holds these files in plain text anyway).
 *
 * Names: the id is 2026-11-22-01-00-full-backup or ...-daily-backup, which is also the folder
 * name. The id and the file name are bound into the encryption of every file (additional data),
 * so neither may change once a file is written.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backup job.
 */
class Backup_Job {

	const PART      = 33554432; // 32 MB of TAR stream per part.
	const MSG       = 1048576;  // 1 MB per encrypted message.
	const SQL_FLUSH = 1048576;
	const MAX_WARN  = 50;
	const FORMAT    = 'bck-1';  // Value of "format" in header.json and manifest.bck.
	const ID_RE     = '/^\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-(?:full|daily)-backup(?:-\d+)?$/';

	/**
	 * File names by role.
	 *
	 * @var array
	 */
	const FILES = array(
		'header'   => 'header.json',
		'manifest' => 'manifest.bck',
		'database' => 'database.bck',
		'run'      => 'run.json',
		'filelist' => 'file-list.jsonl',
	);

	/* ------------------------------------------------------------------ */
	/* Paths and local backups                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * WordPress folder without trailing slash.
	 *
	 * @return string
	 */
	public static function root() {
		return untrailingslashit( ABSPATH );
	}

	/**
	 * Folder holding the local backups.
	 *
	 * @return string
	 * @throws \RuntimeException If it cannot be created.
	 */
	public static function base() {
		$dir = Workdir::sub( 'backups' );
		if ( '' === $dir ) {
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
		return $dir;
	}

	/**
	 * Folders never backed up, relative to the WordPress folder.
	 *
	 * @return array path => true
	 */
	public static function excludes() {
		$list = array(
			'wp-content/cache',
			'wp-content/wpvividbackups',
			'wp-content/wpvivid_staging',
			'wp-content/wpvivid_uploads',
			'wp-content/updraft',
			'wp-content/ai1wm-backups',
			'wp-content/backups-dup-lite',
			'wp-content/backups-dup-pro',
			'wp-content/upgrade',
			'wp-content/upgrade-temp-backup',
			'wp-content/et-cache',
			'wp-content/litespeed',
			'wp-content/uploads/debug-log-manager',
			'.opcache',
		);
		$work = Workdir::path();
		$root = self::root();
		if ( '' !== $work && 0 === strpos( $work, $root . '/' ) ) {
			$list[] = substr( $work, strlen( $root ) + 1 );
		}
		$list = (array) apply_filters( 'bck_mcp_excludes', $list );
		return array_fill_keys( $list, true );
	}

	/**
	 * Folder name of a backup: the id itself.
	 *
	 * @param string $id Backup id.
	 * @return string
	 */
	public static function folder( $id ) {
		return (string) $id;
	}

	/**
	 * Folder of a finished local backup.
	 *
	 * @param string $id Backup id.
	 * @return string
	 */
	public static function dir( $id ) {
		return self::base() . '/' . self::folder( $id );
	}

	/**
	 * Name of a file in a backup folder by role.
	 *
	 * @param string $dir  Backup folder (every folder uses the same names).
	 * @param string $role header | manifest | database | run | filelist.
	 * @return string File name.
	 */
	public static function file( $dir, $role ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		return self::FILES[ $role ];
	}

	/**
	 * File parts of a backup in the order of the header: files-0001.bck, files-0002.bck, ...
	 *
	 * @param array $header Header.
	 * @return array File names.
	 */
	public static function parts( $header ) {
		$parts = array();
		foreach ( (array) $header['parts'] as $t ) {
			$n = basename( (string) $t['name'] );
			if ( preg_match( '/^files-\d{4,}\.bck$/', $n ) ) {
				$parts[] = $n;
			}
		}
		return $parts;
	}

	/**
	 * Read header.json of a backup folder.
	 *
	 * @param string $dir Backup folder.
	 * @return array|null
	 */
	public static function read_header( $dir ) {
		$file = $dir . '/' . self::FILES['header'];
		if ( ! is_file( $file ) ) {
			return null;
		}
		$header = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $header ) ? $header : null;
	}

	/**
	 * Read the header of a local backup.
	 *
	 * @param string $id Backup id.
	 * @return array|null
	 */
	public static function read_header_by_id( $id ) {
		if ( ! preg_match( self::ID_RE, (string) $id ) ) {
			return null;
		}
		return self::read_header( self::dir( $id ) );
	}

	/**
	 * Kind of a backup from its id.
	 *
	 * @param string $id Backup id.
	 * @return string full | daily.
	 */
	public static function kind_of( $id ) {
		return preg_match( '/-full-backup(-\d+)?$/', (string) $id ) ? 'full' : 'daily';
	}

	/**
	 * Local backups, newest first.
	 *
	 * @return array List of id, folder, dir, header (or null if incomplete), run_stats, drive, bytes.
	 */
	public static function local() {
		$out  = array();
		$base = self::base();
		$dirs = glob( $base . '/*', GLOB_ONLYDIR );
		foreach ( is_array( $dirs ) ? $dirs : array() as $dir ) {
			$name = basename( $dir );
			if ( ! preg_match( self::ID_RE, $name ) ) {
				continue;
			}
			$header = self::read_header( $dir );
			$id     = $header && isset( $header['id'] ) && preg_match( self::ID_RE, (string) $header['id'] ) ? (string) $header['id'] : $name;
			if ( self::folder( $id ) !== $name ) {
				continue; // Not the folder this id belongs to.
			}
			$bytes = 0;
			$files = glob( $dir . '/*.bck' );
			foreach ( is_array( $files ) ? $files : array() as $f ) {
				$bytes += (int) filesize( $f );
			}
			$out[] = array(
				'id'        => $id,
				'folder'    => $name,
				'dir'       => $dir,
				'header'    => $header,
				'run_stats' => self::run_stats( $id ),
				'drive'     => self::drive_state( $id ),
				'bytes'     => $bytes,
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return self::id_time( $b['id'] ) - self::id_time( $a['id'] ) ?: strcmp( $b['folder'], $a['folder'] );
			}
		);
		return $out;
	}

	/**
	 * Upload state of a local backup (drive.json).
	 *
	 * @param string $id Backup id.
	 * @return array status (pending | partial | ok), path, folder_id, files, error, uploaded.
	 */
	public static function drive_state( $id ) {
		$state = array(
			'status'    => 'pending',
			'path'      => '',
			'folder_id' => '',
			'files'     => array(),
			'error'     => '',
			'uploaded'  => 0,
		);
		if ( ! preg_match( self::ID_RE, (string) $id ) ) {
			return $state;
		}
		$file = self::dir( $id ) . '/drive.json';
		if ( is_file( $file ) ) {
			$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( is_array( $data ) ) {
				$state = array_merge( $state, $data );
			}
		}
		return $state;
	}

	/**
	 * Save the upload state of a local backup.
	 *
	 * @param string $id    Backup id.
	 * @param array  $state State.
	 */
	public static function save_drive_state( $id, $state ) {
		if ( ! preg_match( self::ID_RE, (string) $id ) || ! is_dir( self::dir( $id ) ) ) {
			return;
		}
		$file = self::dir( $id ) . '/drive.json';
		file_put_contents( $file . '.tmp', wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		rename( $file . '.tmp', $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}

	/**
	 * Run statistics of a local backup (run.json).
	 *
	 * @param string $id Backup id.
	 * @return array
	 */
	public static function run_stats( $id ) {
		if ( ! preg_match( self::ID_RE, (string) $id ) ) {
			return array();
		}
		$file  = self::dir( $id ) . '/' . self::FILES['run'];
		$stats = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $stats ) ? $stats : array();
	}

	/**
	 * Time of a backup from its id (site time zone).
	 *
	 * @param string $id Backup id, e.g. 2026-11-22-01-00-full-backup.
	 * @return int Timestamp, 0 if the id has no valid date.
	 */
	public static function id_time( $id ) {
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})-(\d{2})-(\d{2})/', (string) $id, $m ) ) {
			return 0;
		}
		$dt = \DateTime::createFromFormat( '!Y-m-d H:i', $m[1] . ' ' . $m[2] . ':' . $m[3], wp_timezone() );
		return $dt ? $dt->getTimestamp() : 0;
	}

	/**
	 * Newest complete full backup with its file list.
	 *
	 * @return array|null
	 */
	public static function latest_full() {
		foreach ( self::local() as $b ) {
			if ( $b['header'] && 'full' === $b['header']['kind'] && is_file( $b['dir'] . '/' . self::FILES['filelist'] ) ) {
				return $b;
			}
		}
		return null;
	}

	/**
	 * Delete a local backup (files of the plugin's own working folder only).
	 *
	 * @param string $id Backup id.
	 * @throws \RuntimeException For an invalid id or a running backup.
	 */
	public static function delete_local( $id ) {
		if ( ! preg_match( self::ID_RE, (string) $id ) ) {
			throw new \RuntimeException( __( 'Invalid backup ID.', 'bck-mcp' ) );
		}
		$job = Engine::job();
		if ( $job && 'running' === $job['status'] ) {
			throw new \RuntimeException( __( 'Nothing is deleted while a backup or check is running.', 'bck-mcp' ) );
		}
		self::remove_dir( self::dir( $id ) );
	}

	/**
	 * Remove a backup folder (flat, files only).
	 *
	 * @param string $dir Folder.
	 */
	private static function remove_dir( $dir ) {
		if ( ! is_dir( $dir ) || ! preg_match( self::ID_RE, basename( $dir ) ) ) {
			return;
		}
		Workdir::clear_dir( $dir );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/* ------------------------------------------------------------------ */
	/* Job                                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Start a full or daily backup.
	 *
	 * @param string $kind    full | daily.
	 * @param string $trigger schedule | manual | hub.
	 * @param int    $run     Number of the run in the run log.
	 * @return string Backup id.
	 * @throws \RuntimeException If the backup cannot start.
	 */
	public static function start( $kind, $trigger = 'manual', $run = 0 ) {
		if ( ! in_array( $kind, array( 'full', 'daily' ), true ) ) {
			throw new \RuntimeException( __( 'Unknown kind of backup.', 'bck-mcp' ) );
		}
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running.', 'bck-mcp' ) );
		}
		$base_id = '';
		if ( 'daily' === $kind ) {
			$full = self::latest_full();
			if ( ! $full ) {
				throw new \RuntimeException( __( 'A daily backup needs a complete full backup first.', 'bck-mcp' ) );
			}
			$base_id = $full['id'];
		}
		$dk     = sodium_crypto_secretstream_xchacha20poly1305_keygen();
		$sealed = Keys::seal( $dk );

		$base = self::base();
		$work = Workdir::sub( 'in-progress' );
		if ( '' === $work ) {
			throw new \RuntimeException( __( 'The folder in-progress cannot be created.', 'bck-mcp' ) );
		}
		$id  = wp_date( 'Y-m-d-H-i' ) . '-' . $kind . '-backup';
		$try = $id;
		for ( $n = 2; file_exists( $base . '/' . $try ) || file_exists( $work . '/' . $try ); $n++ ) {
			$try = $id . '-' . $n;
		}
		$id = $try;
		Workdir::clear_tree( $work ); // Leftovers of a run that was cut off.
		$dir = $work . '/' . $id;
		if ( ! wp_mkdir_p( $dir ) || false === file_put_contents( $dir . '/file-list.jsonl', '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new \RuntimeException( __( 'The folder for the backup cannot be created.', 'bck-mcp' ) );
		}

		$job = array(
			'type'          => 'backup',
			'trigger'       => in_array( $trigger, array( 'schedule', 'hub' ), true ) ? $trigger : 'manual',
			'run'           => (int) $run,
			'kind'          => $kind,
			'id'            => $id,
			'dir'           => $dir,
			'base_id'       => $base_id,
			'phase'         => 'scan',
			'key'           => Secrets::encrypt( base64_encode( $dk ) ),
			'sealed'        => $sealed['sealed'],
			'fp'            => $sealed['fp'],
			'scan'          => array(
				'stack'   => array( '' ),
				'size'    => 0,
				'files'   => 0,
				'bytes'   => 0,
				'skipped' => 0,
			),
			'sel'           => '',
			'sel_n'         => 0,
			'sel_b'         => 0,
			'deleted'       => 0,
			'db'            => array(),
			'pack'          => array(),
			'parts'         => array(),
			'warnings'      => array(),
			'warning_count' => 0,
		);
		sodium_memzero( $dk );
		try {
			Engine::start( $job );
		} catch ( \RuntimeException $e ) {
			self::remove_dir( $dir );
			throw $e;
		}
		return $id;
	}

	/**
	 * Data key of the running backup.
	 *
	 * @param array $job Job.
	 * @return string
	 * @throws \RuntimeException If it cannot be read.
	 */
	private static function data_key( $job ) {
		$dk = base64_decode( Secrets::decrypt( (string) $job['key'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( 32 !== strlen( (string) $dk ) ) {
			throw new \RuntimeException( __( 'The data key of the running backup cannot be read.', 'bck-mcp' ) );
		}
		return $dk;
	}

	/**
	 * Note a warning (limited list, full count).
	 *
	 * @param array  $job  Job.
	 * @param string $text Warning.
	 * @return array Job.
	 */
	private static function warn( $job, $text ) {
		++$job['warning_count'];
		if ( count( $job['warnings'] ) < self::MAX_WARN ) {
			$job['warnings'][] = $text;
		}
		return $job;
	}

	/**
	 * One step: run phases until the time budget is used up.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	public static function step( $job ) {
		while ( 'running' === $job['status'] && ! Engine::stop() ) {
			switch ( $job['phase'] ) {
				case 'scan':
					$job = self::scan( $job );
					break;
				case 'select':
					$job = self::select( $job );
					break;
				case 'db':
					$job = self::db( $job );
					break;
				case 'pack':
					$job = self::pack( $job );
					break;
				case 'manifest':
					$job = self::write_manifest( $job );
					break;
				case 'finish':
					$job = self::finish( $job );
					break;
				default:
					throw new \RuntimeException( __( 'Unknown step of the backup.', 'bck-mcp' ) );
			}
		}
		return $job;
	}

	/**
	 * Remove an unfinished backup and forget the data key.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	public static function cleanup( $job ) {
		$job['key'] = '';
		if ( ! empty( $job['dir'] ) && is_dir( $job['dir'] ) && ! is_file( $job['dir'] . '/' . self::FILES['header'] ) ) {
			self::remove_dir( $job['dir'] );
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
		$kind = 'full' === $job['kind'] ? __( 'Full backup', 'bck-mcp' ) : __( 'Daily backup', 'bck-mcp' );
		switch ( $job['phase'] ) {
			case 'scan':
				$files = (int) $job['scan']['files'];
				return sprintf(
					/* translators: 1: Full backup or Daily backup, 2: number of files, 3: size, e.g. 1.2 GB */
					_n( '%1$s: listing files, %2$s file, %3$s …', '%1$s: listing files, %2$s files, %3$s …', $files, 'bck-mcp' ),
					$kind,
					number_format_i18n( $files ),
					Selftest::size( $job['scan']['bytes'] )
				);
			case 'select':
				/* translators: %s: Full backup or Daily backup */
				return sprintf( __( '%s: comparing with the full backup …', 'bck-mcp' ), $kind );
			case 'db':
				$d = $job['db'];
				if ( empty( $d['tables'] ) ) {
					/* translators: %s: Full backup or Daily backup */
					return sprintf( __( '%s: preparing the database …', 'bck-mcp' ), $kind );
				}
				$i = min( count( $d['tables'] ), (int) $d['ti'] + 1 );
				return sprintf(
					/* translators: 1: Full backup or Daily backup, 2: number of the current table, 3: number of tables, 4: size of the SQL so far, e.g. 12.5 MB */
					__( '%1$s: database, table %2$s of %3$s, %4$s SQL …', 'bck-mcp' ),
					$kind,
					number_format_i18n( $i ),
					number_format_i18n( count( $d['tables'] ) ),
					Selftest::size( (int) $d['sql'] )
				);
			case 'pack':
				$p = $job['pack'];
				return sprintf(
					/* translators: 1: Full backup or Daily backup, 2: number of the part, 3: bytes packed so far, e.g. 1.2 GB, 4: bytes to pack, 5: number of the current file, 6: number of files */
					__( '%1$s: packing and encrypting files, part %2$s, %3$s of %4$s, file %5$s of %6$s …', 'bck-mcp' ),
					$kind,
					number_format_i18n( max( 1, (int) $p['part'] ) ),
					Selftest::size( (int) $p['bytes'] ),
					Selftest::size( (int) $job['sel_b'] ),
					number_format_i18n( (int) $p['files'] ),
					number_format_i18n( (int) $job['sel_n'] )
				);
			case 'manifest':
			case 'finish':
				/* translators: %s: Full backup or Daily backup */
				return sprintf( __( '%s: finishing …', 'bck-mcp' ), $kind );
		}
		return $kind;
	}

	/* ------------------------------------------------------------------ */
	/* Phase scan                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * List files, one folder after the other.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function scan( $job ) {
		$s    = $job['scan'];
		$root = self::root();
		$ex   = self::excludes();
		$h    = fopen( $job['dir'] . '/file-list.jsonl', 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $h ) {
			throw new \RuntimeException( __( 'The file list cannot be written.', 'bck-mcp' ) );
		}
		ftruncate( $h, (int) $s['size'] );
		fseek( $h, 0, SEEK_END );

		while ( $s['stack'] && ! Engine::stop() ) {
			$rel   = array_pop( $s['stack'] );
			$abs   = '' === $rel ? $root : $root . '/' . $rel;
			$names = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $names ) {
				/* translators: %s: folder path relative to the WordPress folder */
				$job = self::warn( $job, sprintf( __( 'Folder not readable: %s', 'bck-mcp' ), $rel ) );
				continue;
			}
			$dirs  = array();
			$lines = '';
			foreach ( $names as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$r = '' === $rel ? $name : $rel . '/' . $name;
				if ( isset( $ex[ $r ] ) ) {
					continue;
				}
				$p = $abs . '/' . $name;
				if ( is_link( $p ) ) {
					++$s['skipped'];
					continue;
				}
				if ( is_dir( $p ) ) {
					$dirs[] = $r;
					continue;
				}
				if ( ! is_file( $p ) ) {
					continue;
				}
				if ( ! preg_match( '//u', $r ) ) {
					/* translators: %s: folder path relative to the WordPress folder */
					$job = self::warn( $job, sprintf( __( 'File name with invalid characters skipped in: %s', 'bck-mcp' ), $rel ) );
					continue;
				}
				$st = @stat( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $st || ! is_readable( $p ) ) {
					/* translators: %s: file path relative to the WordPress folder */
					$job = self::warn( $job, sprintf( __( 'File not readable: %s', 'bck-mcp' ), $r ) );
					continue;
				}
				$lines .= self::line( $r, (int) $st['size'], (int) $st['mtime'] );
				++$s['files'];
				$s['bytes'] += (int) $st['size'];
			}
			foreach ( array_reverse( $dirs ) as $d ) {
				$s['stack'][] = $d;
			}
			if ( '' !== $lines ) {
				fwrite( $h, $lines ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$s['size'] += strlen( $lines );
			}
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$job['scan'] = $s;

		if ( ! $s['stack'] ) {
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $job['dir'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$need = (int) ( $s['bytes'] * 1.05 ) + 300 * 1048576;
			if ( false !== $free && $free < $need ) {
				/* translators: 1: space needed, e.g. 2.4 GB, 2: free space */
				throw new \RuntimeException( sprintf( __( 'Not enough free space on the server: about %1$s needed, %2$s free.', 'bck-mcp' ), Selftest::size( $need ), Selftest::size( (int) $free ) ) );
			}
			if ( 'daily' === $job['kind'] ) {
				$job['phase'] = 'select';
			} else {
				$job['sel']   = $job['dir'] . '/file-list.jsonl';
				$job['sel_n'] = $s['files'];
				$job['sel_b'] = $s['bytes'];
				$job['phase'] = 'db';
			}
		}
		return $job;
	}

	/**
	 * One list line.
	 *
	 * @param string $rel   Relative path.
	 * @param int    $size  Size.
	 * @param int    $mtime Modification time.
	 * @return string
	 */
	private static function line( $rel, $size, $mtime ) {
		return wp_json_encode( array( $rel, $size, $mtime ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/* ------------------------------------------------------------------ */
	/* Phase select (daily backup)                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Compare with the list of the full backup.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function select( $job ) {
		$list = self::dir( $job['base_id'] ) . '/' . self::FILES['filelist'];
		$h    = @fopen( $list, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $h ) {
			/* translators: %s: backup ID of the full backup */
			throw new \RuntimeException( sprintf( __( 'The file list of the full backup %s is missing.', 'bck-mcp' ), $job['base_id'] ) );
		}
		$old = array();
		while ( false !== ( $l = fgets( $h ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$e = json_decode( $l, true );
			if ( is_array( $e ) ) {
				$old[ $e[0] ] = $e[1] . '|' . $e[2];
			}
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$in  = fopen( $job['dir'] . '/file-list.jsonl', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $job['dir'] . '/selection.jsonl', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$n   = 0;
		$b   = 0;
		while ( false !== ( $l = fgets( $in ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$e = json_decode( $l, true );
			if ( ! is_array( $e ) ) {
				continue;
			}
			$key = $e[0];
			if ( ! isset( $old[ $key ] ) || $old[ $key ] !== $e[1] . '|' . $e[2] ) {
				fwrite( $out, $l ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				++$n;
				$b += (int) $e[1];
			}
			unset( $old[ $key ] );
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$deleted = array_keys( $old );
		sort( $deleted );
		file_put_contents( $job['dir'] . '/deleted.json', wp_json_encode( $deleted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$job['sel']     = $job['dir'] . '/selection.jsonl';
		$job['sel_n']   = $n;
		$job['sel_b']   = $b;
		$job['deleted'] = count( $deleted );
		$job['phase']   = 'db';
		return $job;
	}

	/* ------------------------------------------------------------------ */
	/* Phase db                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Quote an identifier.
	 *
	 * @param string $name Table or column.
	 * @return string
	 */
	public static function ident( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Escape a value for a MySQL string literal (as mysqldump does).
	 *
	 * @param string $v Value.
	 * @return string
	 */
	private static function esc( $v ) {
		return str_replace(
			array( '\\', "\0", "\n", "\r", "'", '"', "\x1a" ),
			array( '\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z' ),
			$v
		);
	}

	/**
	 * Export the database in batches.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function db( $job ) {
		global $wpdb;
		$d   = $job['db'];
		$dk  = self::data_key( $job );
		$buf = '';
		if ( empty( $d ) ) {
			$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$tables = array();
			foreach ( (array) $rows as $r ) {
				if ( isset( $r[1] ) && 'BASE TABLE' === strtoupper( $r[1] ) ) {
					$tables[] = $r[0];
				}
			}
			if ( ! $tables ) {
				/* translators: %s: database table prefix, e.g. wp_ */
				throw new \RuntimeException( sprintf( __( 'No tables with the prefix %s found.', 'bck-mcp' ), $wpdb->prefix ) );
			}
			$d   = array(
				'tables' => $tables,
				'ti'     => 0,
				'stage'  => 'create',
				'rows'   => 0,
				'sql'    => 0,
				'chain'  => str_repeat( '0', 64 ),
				'w'      => Crypt_File::create( $job['dir'] . '/database.bck', $dk, $job['id'] . '/database.bck' ),
			);
			$buf = '-- bck-mcp ' . VERSION . ', ' . home_url() . ', ' . wp_date( 'c' ) . "\n"
				. "SET NAMES utf8mb4;\nSET foreign_key_checks = 0;\nSET unique_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n";
		}
		$h = Crypt_File::open( $d['w'] );

		while ( $d['ti'] < count( $d['tables'] ) && ! Engine::stop() ) {
			$t = $d['tables'][ $d['ti'] ];
			if ( 'create' === $d['stage'] ) {
				$d   = self::table_info( $d, $t );
				$row = $wpdb->get_row( 'SHOW CREATE TABLE ' . self::ident( $t ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				if ( ! $row || empty( $row[1] ) ) {
					/* translators: %s: table name */
					throw new \RuntimeException( sprintf( __( 'The table %s cannot be read.', 'bck-mcp' ), $t ) );
				}
				$buf       .= 'DROP TABLE IF EXISTS ' . self::ident( $t ) . ";\n" . $row[1] . ";\n\n";
				$d['stage'] = 'rows';
			}

			if ( '' !== $d['pk'] ) {
				$where = null === $d['last'] ? '' : ' WHERE ' . self::ident( $d['pk'] ) . ' > ' . $d['last'];
				$sql   = 'SELECT * FROM ' . self::ident( $t ) . $where . ' ORDER BY ' . self::ident( $d['pk'] ) . ' LIMIT ' . (int) $d['batch'];
			} else {
				$order = $d['order'] ? ' ORDER BY ' . implode( ', ', array_map( array( __CLASS__, 'ident' ), $d['order'] ) ) : '';
				$sql   = 'SELECT * FROM ' . self::ident( $t ) . $order . ' LIMIT ' . (int) $d['batch'] . ' OFFSET ' . (int) $d['offset'];
			}
			$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( '' !== $wpdb->last_error ) {
				/* translators: 1: table name, 2: error message of the database */
				throw new \RuntimeException( sprintf( __( 'Database error in %1$s: %2$s', 'bck-mcp' ), $t, $wpdb->last_error ) );
			}
			$rows = (array) $rows;
			if ( $rows ) {
				$insert = '';
				foreach ( $rows as $r ) {
					$vals = array();
					foreach ( $r as $i => $v ) {
						if ( null === $v ) {
							$vals[] = 'NULL';
						} elseif ( ! empty( $d['bin'][ $i ] ) ) {
							$vals[] = '' === $v ? "''" : '0x' . bin2hex( $v );
						} else {
							$vals[] = "'" . self::esc( $v ) . "'";
						}
					}
					$insert .= ( '' === $insert ? 'INSERT INTO ' . self::ident( $t ) . ' VALUES ' : ',' ) . '(' . implode( ',', $vals ) . ')';
					if ( strlen( $insert ) >= self::SQL_FLUSH ) {
						$buf   .= $insert . ";\n";
						$insert = '';
					}
				}
				if ( '' !== $insert ) {
					$buf .= $insert . ";\n";
				}
				$d['rows'] += count( $rows );
				if ( '' !== $d['pk'] ) {
					$last      = end( $rows );
					$d['last'] = (string) $last[ $d['pkidx'] ];
					if ( ! preg_match( '/^-?\d+$/', $d['last'] ) ) {
						/* translators: %s: table name */
						throw new \RuntimeException( sprintf( __( 'Unexpected key value in %s.', 'bck-mcp' ), $t ) );
					}
				} else {
					$d['offset'] += count( $rows );
				}
			}
			$wpdb->flush();
			if ( count( $rows ) < (int) $d['batch'] ) {
				$buf       .= "\n";
				$d['stage'] = 'create';
				++$d['ti'];
			}
			if ( strlen( $buf ) >= self::SQL_FLUSH ) {
				$d   = self::sql_flush( $d, $h, $buf, false );
				$buf = '';
			}
		}

		if ( $d['ti'] >= count( $d['tables'] ) ) {
			$buf .= "SET foreign_key_checks = 1;\nSET unique_checks = 1;\n-- End\n";
			$d    = self::sql_flush( $d, $h, $buf, true );
			$job['phase'] = 'pack';
			$job['pack']  = array(
				'pos'   => 0,
				'cur'   => null,
				'part'  => 0,
				'plain' => 0,
				'w'     => null,
				'files' => 0,
				'bytes' => 0,
				'isize' => 0,
				'parts' => array(),
				'done'  => false,
			);
			file_put_contents( $job['dir'] . '/manifest.jsonl', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		} elseif ( '' !== $buf ) {
			$d = self::sql_flush( $d, $h, $buf, false );
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		sodium_memzero( $dk );
		$job['db'] = $d;
		return $job;
	}

	/**
	 * Column types and primary key of a table; batch size from the average row length.
	 *
	 * @param array  $d DB state.
	 * @param string $t Table.
	 * @return array DB state.
	 */
	private static function table_info( $d, $t ) {
		global $wpdb;
		$cols = (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . self::ident( $t ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$bin  = array();
		$type = array();
		foreach ( $cols as $i => $c ) {
			$ty         = strtolower( (string) $c['Type'] );
			$bin[ $i ]  = (bool) preg_match( '/blob|binary|^bit/', $ty );
			$type[ $i ] = $ty;
			$cols[ $i ] = (string) $c['Field'];
		}
		$keys  = (array) $wpdb->get_results( 'SHOW KEYS FROM ' . self::ident( $t ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$order = array();
		usort(
			$keys,
			function ( $a, $b ) {
				return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
			}
		);
		foreach ( $keys as $k ) {
			$order[] = (string) $k['Column_name'];
		}
		$pk    = '';
		$pkidx = -1;
		if ( 1 === count( $order ) ) {
			$idx = array_search( $order[0], $cols, true );
			if ( false !== $idx && preg_match( '/^(tiny|small|medium|big)?int/', $type[ $idx ] ) ) {
				$pk    = $order[0];
				$pkidx = (int) $idx;
			}
		}
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $t ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$avg    = max( 1, (int) ( is_array( $status ) && isset( $status['Avg_row_length'] ) ? $status['Avg_row_length'] : 1 ) );

		$d['bin']    = $bin;
		$d['pk']     = $pk;
		$d['pkidx']  = $pkidx;
		$d['order']  = $order;
		$d['last']   = null;
		$d['offset'] = 0;
		$d['batch']  = max( 1, min( 1000, (int) floor( 4194304 / $avg ) ) );
		return $d;
	}

	/**
	 * Pack buffered SQL as one gzip member and encrypt it as one message.
	 *
	 * @param array    $d     DB state.
	 * @param resource $h     Handle.
	 * @param string   $sql   SQL text.
	 * @param bool     $final Last message.
	 * @return array DB state.
	 */
	private static function sql_flush( $d, $h, $sql, $final ) {
		$gz         = gzencode( $sql, 6 );
		$d['chain'] = hash( 'sha256', $d['chain'] . hash( 'sha256', $gz ) );
		$d['sql']  += strlen( $sql );
		$w          = $d['w'];
		Crypt_File::push( $w, $h, $gz, $final );
		$d['w'] = $w;
		return $d;
	}

	/* ------------------------------------------------------------------ */
	/* Phase pack                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Write the TAR stream of the selected files into encrypted parts of 32 MB.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function pack( $job ) {
		$p    = $job['pack'];
		$dk   = self::data_key( $job );
		$root = self::root();
		$sel  = fopen( $job['sel'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$man  = fopen( $job['dir'] . '/manifest.jsonl', 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $sel || ! $man ) {
			throw new \RuntimeException( __( 'The file list cannot be opened.', 'bck-mcp' ) );
		}
		fseek( $sel, (int) $p['pos'] );
		ftruncate( $man, (int) $p['isize'] );
		fseek( $man, 0, SEEK_END );
		$h   = $p['w'] ? Crypt_File::open( $p['w'] ) : null;
		$buf = '';
		$fh  = null;

		while ( ! Engine::stop() ) {
			if ( null === $p['cur'] ) {
				$l = fgets( $sel );
				if ( false === $l ) {
					self::emit( $p, $h, $buf, Tar::end(), $job, $dk );
					self::close_part( $p, $h, $buf );
					$p['done'] = true;
					break;
				}
				$p['pos'] = ftell( $sel );
				$e        = json_decode( $l, true );
				if ( ! is_array( $e ) ) {
					continue;
				}
				$abs = $root . '/' . $e[0];
				clearstatcache( true, $abs );
				$st = @stat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $st || ! is_file( $abs ) ) {
					/* translators: %s: file path relative to the WordPress folder */
					$job = self::warn( $job, sprintf( __( 'File gone since it was listed: %s', 'bck-mcp' ), $e[0] ) );
					continue;
				}
				$p['cur'] = array(
					'rel'   => (string) $e[0],
					'size'  => (int) $st['size'],
					'mtime' => (int) $st['mtime'],
					'off'   => 0,
					'short' => false,
				);
				$line        = self::line( $p['cur']['rel'], $p['cur']['size'], $p['cur']['mtime'] );
				fwrite( $man, $line ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$p['isize'] += strlen( $line );
				++$p['files'];
				self::emit( $p, $h, $buf, Tar::header( $p['cur']['rel'], $p['cur']['size'], $p['cur']['mtime'], (int) $st['mode'] & 0777 ), $job, $dk );
			}

			$c = $p['cur'];
			if ( $c['off'] < $c['size'] ) {
				if ( null === $fh ) {
					$fh = @fopen( $root . '/' . $c['rel'], 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					if ( $fh ) {
						fseek( $fh, $c['off'] );
					}
				}
				$want = (int) min( self::MSG, $c['size'] - $c['off'] );
				$data = $fh ? (string) fread( $fh, $want ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( strlen( $data ) < $want ) {
					$data .= str_repeat( "\0", $want - strlen( $data ) );
					if ( ! $c['short'] ) {
						/* translators: %s: file path relative to the WordPress folder */
						$job               = self::warn( $job, sprintf( __( 'This file is not usable in this backup because it changed during the backup or could not be read: %s', 'bck-mcp' ), $c['rel'] ) );
						$p['cur']['short'] = true;
					}
				}
				self::emit( $p, $h, $buf, $data, $job, $dk );
				$p['cur']['off'] += $want;
				$p['bytes']      += $want;
				continue;
			}

			if ( $fh ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$fh = null;
			}
			self::emit( $p, $h, $buf, Tar::pad( $c['size'] ), $job, $dk );
			$p['cur'] = null;
		}

		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( $h ) {
			if ( '' !== $buf ) {
				$w = $p['w'];
				Crypt_File::push( $w, $h, $buf, false );
				$p['w'] = $w;
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		fclose( $sel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $man ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		sodium_memzero( $dk );

		if ( $p['done'] ) {
			$job['parts'] = $p['parts'];
			$job['phase'] = 'manifest';
		}
		$job['pack'] = $p;
		return $job;
	}

	/**
	 * Add data to the TAR stream: buffer into messages of 1 MB, close a part at 32 MB.
	 *
	 * @param array         $p    Pack state.
	 * @param resource|null $h    Handle of the current part.
	 * @param string        $buf  Unencrypted rest of the current message.
	 * @param string        $data Data.
	 * @param array         $job  Job.
	 * @param string        $dk   Data key.
	 */
	private static function emit( &$p, &$h, &$buf, $data, $job, $dk ) {
		while ( '' !== $data ) {
			if ( null === $h ) {
				++$p['part'];
				$name       = sprintf( 'files-%04d.bck', $p['part'] );
				$p['w']     = Crypt_File::create( $job['dir'] . '/' . $name, $dk, $job['id'] . '/' . $name );
				$p['plain'] = 0;
				$h          = Crypt_File::open( $p['w'] );
			}
			$room        = self::PART - (int) $p['plain'];
			$take        = strlen( $data ) <= $room ? $data : substr( $data, 0, $room );
			$data        = strlen( $data ) <= $room ? '' : (string) substr( $data, $room );
			$buf        .= $take;
			$p['plain'] += strlen( $take );
			while ( strlen( $buf ) >= self::MSG ) {
				$w = $p['w'];
				Crypt_File::push( $w, $h, substr( $buf, 0, self::MSG ), false );
				$p['w'] = $w;
				$buf    = (string) substr( $buf, self::MSG );
			}
			if ( $p['plain'] >= self::PART ) {
				self::close_part( $p, $h, $buf );
			}
		}
	}

	/**
	 * Finish the current part with the final message and note its checksum.
	 *
	 * @param array         $p   Pack state.
	 * @param resource|null $h   Handle.
	 * @param string        $buf Rest of the message.
	 */
	private static function close_part( &$p, &$h, &$buf ) {
		if ( null === $h ) {
			return;
		}
		$w = $p['w'];
		Crypt_File::push( $w, $h, $buf, true );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$h   = null;
		$buf = '';
		clearstatcache( true, $w['path'] );
		$p['parts'][] = array(
			'name'   => basename( $w['path'] ),
			'size'   => (int) $w['size'],
			'sha256' => (string) hash_file( 'sha256', $w['path'] ),
			'plain'  => (int) $p['plain'],
		);
		$p['w']       = null;
		$p['plain']   = 0;
	}

	/* ------------------------------------------------------------------ */
	/* Phases manifest and finish                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Encrypt the content list (manifest.bck).
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function write_manifest( $job ) {
		$list = array();
		$h    = fopen( $job['dir'] . '/manifest.jsonl', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		while ( $h && false !== ( $l = fgets( $h ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$e = json_decode( $l, true );
			if ( is_array( $e ) ) {
				$list[] = $e;
			}
		}
		if ( $h ) {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$deleted = array();
		if ( 'daily' === $job['kind'] && is_file( $job['dir'] . '/deleted.json' ) ) {
			$deleted = json_decode( (string) file_get_contents( $job['dir'] . '/deleted.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$deleted = is_array( $deleted ) ? $deleted : array();
		}
		$data = array(
			'format'   => self::FORMAT,
			'id'       => $job['id'],
			'kind'     => $job['kind'],
			'base_id'  => $job['base_id'],
			'created'  => wp_date( 'c', (int) $job['started'] ),
			'site_url' => home_url(),
			'root'     => self::root(),
			'database' => array(
				'chain'     => $job['db']['chain'],
				'sql_bytes' => (int) $job['db']['sql'],
				'tables'    => count( $job['db']['tables'] ),
				'rows'      => (int) $job['db']['rows'],
				'prefix'    => $GLOBALS['wpdb']->prefix,
			),
			'parts'    => array_map(
				function ( $pt ) {
					return array(
						'name'       => $pt['name'],
						'plain_size' => $pt['plain'],
					);
				},
				$job['parts']
			),
			'files'    => $list,
			'deleted'  => $deleted,
			'warnings' => $job['warnings'],
		);
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( __( 'The content list cannot be created.', 'bck-mcp' ) );
		}
		$dk = self::data_key( $job );
		Crypt_File::write_all( $job['dir'] . '/manifest.bck', $dk, $job['id'] . '/manifest.bck', gzencode( $json, 6 ) );
		sodium_memzero( $dk );
		$job['phase'] = 'finish';
		return $job;
	}

	/**
	 * Write header.json last, clean up and move the backup from in-progress/ to backups/.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function finish( $job ) {
		$parts = array();
		foreach ( array( 'manifest.bck', 'database.bck' ) as $n ) {
			$f = $job['dir'] . '/' . $n;
			clearstatcache( true, $f );
			$parts[] = array(
				'name'   => $n,
				'size'   => (int) filesize( $f ),
				'sha256' => (string) hash_file( 'sha256', $f ),
			);
		}
		foreach ( $job['parts'] as $pt ) {
			$parts[] = array(
				'name'   => $pt['name'],
				'size'   => (int) $pt['size'],
				'sha256' => (string) $pt['sha256'],
			);
		}
		$header = array(
			'format'          => self::FORMAT,
			'site'            => Google::site_label(),
			'id'              => $job['id'],
			'kind'            => $job['kind'],
			'base_id'         => $job['base_id'],
			'created'         => wp_date( 'c', (int) $job['started'] ),
			'fingerprint'     => $job['fp'],
			'sealed_data_key' => $job['sealed'],
			'parts'           => $parts,
			'plugin_version'  => VERSION,
		);
		$bytes = 0;
		foreach ( $parts as $t ) {
			$bytes += $t['size'];
		}
		$stats = array(
			'duration'      => time() - (int) $job['started'],
			'steps'         => (int) $job['steps'] + 1,
			'files'         => (int) $job['pack']['files'],
			'bytes'         => (int) $job['pack']['bytes'],
			'size'          => $bytes,
			'tables'        => count( $job['db']['tables'] ),
			'rows'          => (int) $job['db']['rows'],
			'sql_bytes'     => (int) $job['db']['sql'],
			'deleted'       => (int) $job['deleted'],
			'warning_count' => (int) $job['warning_count'],
			'warnings'      => array_slice( $job['warnings'], 0, 20 ),
		);
		file_put_contents( $job['dir'] . '/run.json', wp_json_encode( $stats, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$tmp = $job['dir'] . '/header.json.tmp';
		file_put_contents( $tmp, wp_json_encode( $header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( ! rename( $tmp, $job['dir'] . '/header.json' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			throw new \RuntimeException( __( 'header.json cannot be written.', 'bck-mcp' ) );
		}
		foreach ( array( 'manifest.jsonl', 'selection.jsonl', 'deleted.json' ) as $n ) {
			@unlink( $job['dir'] . '/' . $n ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( 'daily' === $job['kind'] ) {
			@unlink( $job['dir'] . '/file-list.jsonl' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		$final = self::dir( $job['id'] );
		if ( $final !== $job['dir'] ) {
			if ( file_exists( $final ) || ! rename( $job['dir'], $final ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				throw new \RuntimeException( __( 'The finished backup cannot be moved to backups/.', 'bck-mcp' ) );
			}
			$job['dir'] = $final;
		}
		$job['key']    = '';
		$job['status'] = 'done';
		return $job;
	}
}

<?php
/**
 * Upload job: brings finished local backups into Google Drive.
 *
 * Layout in Drive, below bck-mcp/<site>/:
 *   example.com-week-2026-11-22/      one week, named after the site and its full backup
 *                                     (normally the Sunday), so a ZIP download from Drive names
 *                                     the site; before 0.8.2 without the site (week-2026-11-22)
 *     2026-11-22-01-00-full-backup/   the backup: header.json, manifest.bck, database.bck,
 *                                     files-0001.bck ...
 *     2026-11-23-01-00-daily-backup/  a daily backup sits next to its full backup
 * A daily backup always lies in the week of its full backup, so deleting an old week never
 * takes the full backup away from a remaining day.
 *
 * Every file goes up as a resumable upload in chunks of 8 MB; header.json comes last, only then
 * is the backup complete in Drive. After each file, size and MD5 reported by Google are compared
 * with the local file. Each step first asks Google what has arrived (folder listing and open
 * upload session), so a step cut off by the server loses nothing and creates no second copy.
 * Short network errors are retried after a pause.
 *
 * The plugin never deletes anything in Drive. The index of uploaded backups (option bck_mcp_drive)
 * keeps sizes and checksums for the status page, the MCP server and the Drive check.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Upload to Google Drive.
 */
class Upload_Job {

	const CHUNK              = 8388608; // 8 MB, a multiple of 256 KB as Google requires.
	const OPTION_INDEX       = 'bck_mcp_drive';
	const OPTION_CHECK       = 'bck_mcp_drive_check';
	const MAX_NETWORK_ERRORS = 8;       // Network errors per job before it gives up.
	const KEEP_DAYS          = 200;     // Index entries are kept this long.
	const CLEANUP_DAYS       = 92;      // After this, a week folder may be deleted by hand.

	/* ------------------------------------------------------------------ */
	/* Start and step                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Complete local backups that are not yet fully in Drive, oldest first.
	 *
	 * @return array Backup ids.
	 */
	public static function pending() {
		$out = array();
		foreach ( array_reverse( Backup_Job::local() ) as $b ) {
			if ( $b['header'] && 'ok' !== $b['drive']['status'] ) {
				$out[] = $b['id'];
			}
		}
		return $out;
	}

	/**
	 * Start uploading all pending backups.
	 *
	 * @param string $trigger schedule | manual.
	 * @param int    $run     Run number.
	 * @throws \RuntimeException If nothing can be uploaded.
	 */
	public static function start( $trigger, $run ) {
		if ( ! Google::is_connected() ) {
			throw new \RuntimeException( __( 'Not connected to Google Drive.', 'bck-mcp' ) );
		}
		$ids = self::pending();
		if ( ! $ids ) {
			throw new \RuntimeException( __( 'All backups on the server are already in Google Drive.', 'bck-mcp' ) );
		}
		Engine::start(
			array(
				'type'               => 'upload',
				'trigger'            => 'schedule' === $trigger ? 'schedule' : 'manual',
				'run'                => (int) $run,
				'ids'                => $ids,
				'i'                  => 0,
				'cur'                => null,
				'ok'                 => array(),
				'bytes'              => 0,
				'part_count'         => 0,
				'network_seconds'    => 0.0,
				'network_errors'     => 0,
				'last_network_error' => '',
				'errors'             => array(),
			)
		);
	}

	/**
	 * One step: upload chunks until the time budget is used up.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On a failure that a retry does not fix.
	 */
	public static function step( $job ) {
		if ( $job['cur'] ) {
			$job['cur']['synced'] = false; // Ask Google first what arrived during the last step.
		}
		while ( 'running' === $job['status'] && ! Engine::stop() ) {
			try {
				if ( null === $job['cur'] ) {
					if ( $job['i'] >= count( $job['ids'] ) ) {
						$job = self::finish( $job );
						break;
					}
					$job['cur'] = self::begin( $job['ids'][ $job['i'] ] );
					if ( null === $job['cur'] ) {
						++$job['i']; // Deleted on the server in the meantime.
						continue;
					}
				}
				if ( empty( $job['cur']['synced'] ) ) {
					$job['cur'] = self::sync( $job['cur'] );
					if ( Engine::stop() ) {
						break; // Google was slow; keep the step short.
					}
				}
				$job = self::advance( $job );
			} catch ( \RuntimeException $e ) {
				if ( self::transient( $e ) && ++$job['network_errors'] <= self::MAX_NETWORK_ERRORS ) {
					$job['last_network_error'] = $e->getMessage();
					if ( $job['cur'] ) {
						$job['cur']['synced'] = false;
					}
					sleep( 5 );
					continue;
				}
				$job = self::skip( $job, $e->getMessage() );
			}
		}
		if ( $job['cur'] ) {
			self::save_state( $job['cur'], 'partial' );
		}
		return $job;
	}

	/**
	 * This backup cannot go up now: note why and carry on with the next one, so one broken
	 * backup does not hold back the newer ones. The job fails at the end and is retried later.
	 *
	 * @param array  $job   Job.
	 * @param string $error Error text.
	 * @return array Job.
	 */
	private static function skip( $job, $error ) {
		$id = $job['cur'] ? (string) $job['cur']['id'] : ( isset( $job['ids'][ $job['i'] ] ) ? (string) $job['ids'][ $job['i'] ] : '' );
		if ( $job['cur'] ) {
			self::save_state( $job['cur'], 'partial', $error );
		} elseif ( '' !== $id ) {
			$st = Backup_Job::drive_state( $id );
			if ( 'ok' !== $st['status'] ) {
				$st['error'] = $error;
				Backup_Job::save_drive_state( $id, $st );
			}
		}
		$list          = isset( $job['errors'] ) ? (array) $job['errors'] : array();
		$list[]        = $id . ': ' . $error;
		$job['errors'] = $list;
		$job['cur']    = null;
		++$job['i'];
		return $job;
	}

	/**
	 * All backups of the job were tried.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private static function finish( $job ) {
		$errors = isset( $job['errors'] ) ? (array) $job['errors'] : array();
		if ( $errors ) {
			$ok     = count( $job['ok'] );
			$failed = count( $errors );
			if ( $ok ) {
				/* translators: 1: number of backups uploaded, 2: number of backups not uploaded */
				$summary = sprintf( _n( '%1$s backup uploaded, %2$s not.', '%1$s backups uploaded, %2$s not.', $ok, 'bck-mcp' ), number_format_i18n( $ok ), number_format_i18n( $failed ) );
			} else {
				/* translators: %s: number of backups not uploaded */
				$summary = sprintf( _n( '%s backup not uploaded.', '%s backups not uploaded.', $failed, 'bck-mcp' ), number_format_i18n( $failed ) );
			}
			$job['status'] = 'failed';
			$job['error']  = $summary . ' ' . implode( ' ', $errors );
		} else {
			$job['status'] = 'done';
		}
		return $job;
	}

	/**
	 * A failure worth another try: network, timeout, rate limit, server error at Google.
	 *
	 * @param \RuntimeException $e Exception.
	 * @return bool
	 */
	private static function transient( $e ) {
		$c = (int) $e->getCode();
		return 408 === $c || 429 === $c || ( $c >= 500 && $c <= 599 );
	}

	/**
	 * Keep what has been uploaded so far; nothing in Drive is removed.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	public static function cleanup( $job ) {
		if ( ! empty( $job['cur'] ) ) {
			self::save_state( $job['cur'], 'partial', (string) $job['error'] );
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
		$n   = count( (array) $job['ids'] );
		$pos = min( $n, (int) $job['i'] + 1 );
		$cur = $job['cur'];
		if ( ! $cur ) {
			if ( $n > 1 ) {
				/* translators: 1: number of the backup being uploaded, 2: number of backups to upload */
				return sprintf( __( 'Uploading to Google Drive, backup %1$s of %2$s', 'bck-mcp' ), number_format_i18n( $pos ), number_format_i18n( $n ) ) . ' …';
			}
			return __( 'Uploading to Google Drive', 'bck-mcp' ) . ' …';
		}
		$done = 0;
		foreach ( (array) $cur['done'] as $d ) {
			$done += (int) $d['size'];
		}
		if ( $cur['f'] ) {
			$done += (int) $cur['f']['next'];
		}
		$files = count( $cur['names'] );
		$file  = min( $files, count( (array) $cur['done'] ) + 1 );
		$sent  = Selftest::size( min( $done, (int) $cur['total'] ) );
		$total = Selftest::size( (int) $cur['total'] );
		if ( $n > 1 ) {
			/* translators: 1: number of the backup, 2: number of backups, 3: backup id, 4: number of the file, 5: number of files, 6: size uploaded, e.g. 1.2 GB, 7: size of the backup */
			$text = sprintf( __( 'Uploading to Google Drive, backup %1$s of %2$s: %3$s, file %4$s of %5$s, %6$s of %7$s', 'bck-mcp' ), number_format_i18n( $pos ), number_format_i18n( $n ), $cur['id'], number_format_i18n( $file ), number_format_i18n( $files ), $sent, $total );
		} else {
			/* translators: 1: backup id, 2: number of the file, 3: number of files, 4: size uploaded, e.g. 1.2 GB, 5: size of the backup */
			$text = sprintf( __( 'Uploading to Google Drive: %1$s, file %2$s of %3$s, %4$s of %5$s', 'bck-mcp' ), $cur['id'], number_format_i18n( $file ), number_format_i18n( $files ), $sent, $total );
		}
		if ( '' !== (string) $job['last_network_error'] ) {
			$count = (int) $job['network_errors'];
			/* translators: 1: upload progress, 2: number of network errors so far, 3: message of the last network error */
			$text = sprintf( _n( '%1$s (%2$s network error, last: %3$s)', '%1$s (%2$s network errors, last: %3$s)', $count, 'bck-mcp' ), $text, number_format_i18n( $count ), $job['last_network_error'] );
		}
		return $text . ' …';
	}

	/* ------------------------------------------------------------------ */
	/* One backup                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Folder path of a backup in Drive: week, backup.
	 *
	 * Folders below the site folder: one per week (named after the site and the day of its full
	 * backup), then one per backup, e.g. example.com-week-2026-11-22/2026-11-23-01-00-daily-backup.
	 * A daily backup goes into the folder its full backup went to, even if that folder still has
	 * the name without the site.
	 *
	 * @param array $header Header of the backup.
	 * @return array Two folder names.
	 */
	public static function path( $header ) {
		$id = (string) $header['id'];
		if ( 'full' === $header['kind'] ) {
			return array( self::week( $id ), $id );
		}
		$base = (string) $header['base_id'];
		$idx  = self::index();
		if ( isset( $idx[ $base ]['path'] ) ) {
			$week = explode( '/', (string) $idx[ $base ]['path'] );
			if ( 2 === count( $week ) && '' !== self::week_day( $week[0] ) ) {
				return array( $week[0], $id );
			}
		}
		return array( self::week( $base ), $id );
	}

	/**
	 * Name of the week folder of a full backup: site and day of the full backup, e.g.
	 * example.com-week-2026-11-22, so the ZIP file Google Drive makes of it names the site.
	 *
	 * @param string $full Id of the full backup.
	 * @return string
	 */
	public static function week( $full ) {
		return Google::site_label() . '-week-' . substr( (string) $full, 0, 10 );
	}

	/**
	 * Day of a week folder from its name: example.com-week-2026-11-22, and week-2026-11-22 as
	 * before 0.8.2. Week folders are sorted by this day, not by name.
	 *
	 * @param string $name Folder name.
	 * @return string Day as YYYY-MM-DD, '' if the name is not a week folder.
	 */
	public static function week_day( $name ) {
		return preg_match( '/(?:^|-)week-(\d{4}-\d{2}-\d{2})$/', (string) $name, $m ) ? $m[1] : '';
	}

	/**
	 * Prepare the upload of one backup: files, folders, what an earlier attempt already did.
	 *
	 * @param string $id Backup id.
	 * @return array|null Upload state, null if the backup is gone.
	 * @throws \RuntimeException On failure.
	 */
	private static function begin( $id ) {
		$header = Backup_Job::read_header_by_id( $id );
		if ( ! $header ) {
			return null;
		}
		$dir   = Backup_Job::dir( $id );
		$names = array();
		foreach ( (array) $header['parts'] as $part ) {
			$names[] = (string) $part['name'];
		}
		$names[] = Backup_Job::file( $dir, 'header' );
		$total   = 0;
		foreach ( $names as $n ) {
			if ( ! preg_match( '/^[a-z0-9-]+\.(bck|json)$/', $n ) || ! is_file( $dir . '/' . $n ) ) {
				/* translators: 1: backup id, 2: file name, e.g. files-0001.bck */
				throw new \RuntimeException( sprintf( __( 'In backup %1$s, the file %2$s is missing on the server.', 'bck-mcp' ), $id, $n ) );
			}
			$total += (int) filesize( $dir . '/' . $n );
		}
		$path   = self::path( $header );
		$state  = Backup_Job::drive_state( $id );
		$folder = '';
		$done   = array();
		if ( '' !== (string) $state['folder_id'] && implode( '/', $path ) === (string) $state['path'] && Google::folder_alive( (string) $state['folder_id'] ) ) {
			$folder = (string) $state['folder_id'];
			$done   = (array) $state['files'];
		}
		if ( '' === $folder ) {
			$folder = Google::ensure_folder();
			foreach ( $path as $name ) {
				$folder = Google::ensure_child( $folder, $name );
			}
		}
		return array(
			'id'        => $id,
			'kind'      => (string) $header['kind'],
			'base_id'   => (string) $header['base_id'],
			'created'   => (string) $header['created'],
			'path'      => implode( '/', $path ),
			'folder_id' => $folder,
			'names'     => $names,
			'total'     => $total,
			'done'      => $done,
			'f'         => null,
			'synced'    => false,
			'start'     => time(),
		);
	}

	/**
	 * Compare with Drive: files already there count as done, an open session continues where
	 * Google stopped receiving.
	 *
	 * @param array $cur Upload state.
	 * @return array Upload state.
	 * @throws \RuntimeException On failure.
	 */
	private static function sync( $cur ) {
		$dir   = Backup_Job::dir( $cur['id'] );
		$found = array();
		foreach ( Google::list_folder( $cur['folder_id'] ) as $f ) {
			$found[ (string) $f['name'] ][] = $f;
		}
		$done = array();
		foreach ( $cur['names'] as $n ) {
			$list = isset( $found[ $n ] ) ? $found[ $n ] : array();
			if ( ! $list ) {
				continue;
			}
			if ( isset( $cur['done'][ $n ] ) ) {
				$d = $cur['done'][ $n ];
				foreach ( $list as $f ) {
					if ( (string) $f['id'] === (string) $d['file_id'] && isset( $f['size'], $f['md5Checksum'] )
						&& (int) $f['size'] === (int) $d['size'] && strtolower( (string) $f['md5Checksum'] ) === (string) $d['md5'] ) {
						$done[ $n ] = $d;
						break;
					}
				}
				if ( isset( $done[ $n ] ) ) {
					continue;
				}
			}
			// A complete copy nobody noted, e.g. the step ended right after Google confirmed it.
			$size = (int) filesize( $dir . '/' . $n );
			$md5  = '';
			foreach ( $list as $f ) {
				if ( isset( $f['size'], $f['md5Checksum'] ) && (int) $f['size'] === $size ) {
					$md5 = '' === $md5 ? (string) md5_file( $dir . '/' . $n ) : $md5;
					if ( hash_equals( $md5, strtolower( (string) $f['md5Checksum'] ) ) ) {
						$done[ $n ] = array(
							'file_id' => (string) $f['id'],
							'size'    => $size,
							'md5'     => $md5,
						);
						break;
					}
				}
			}
		}
		$cur['done'] = $done;

		if ( $cur['f'] ) {
			if ( isset( $done[ $cur['f']['name'] ] ) ) {
				$cur['f'] = null;
			} elseif ( '' !== (string) $cur['f']['session'] ) {
				try {
					$r = Google::upload_status( $cur['f']['session'], (int) $cur['f']['size'] );
					if ( $r['done'] ) {
						$cur = self::file_done( $cur, $r['file'] );
					} else {
						$cur['f']['next'] = (int) $r['next'];
					}
				} catch ( \RuntimeException $e ) {
					if ( ! in_array( (int) $e->getCode(), array( 404, 410 ), true ) ) {
						throw $e;
					}
					$cur['f']['session'] = ''; // Session expired: this file starts again.
					$cur['f']['next']    = 0;
				}
			}
		}
		$cur['synced'] = true;
		return $cur;
	}

	/**
	 * Next piece of work: open a session, send a chunk, or close the backup.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws \RuntimeException On failure.
	 */
	private static function advance( $job ) {
		$cur = $job['cur'];
		$dir = Backup_Job::dir( $cur['id'] );
		if ( null === $cur['f'] ) {
			$name = null;
			foreach ( $cur['names'] as $n ) {
				if ( ! isset( $cur['done'][ $n ] ) ) {
					$name = $n;
					break;
				}
			}
			if ( null === $name ) {
				return self::backup_done( $job );
			}
			$file = $dir . '/' . $name;
			clearstatcache( true, $file );
			$cur['f'] = array(
				'name'     => $name,
				'size'     => (int) filesize( $file ),
				'md5'      => (string) md5_file( $file ),
				'session'  => '',
				'next'     => 0,
				'reupload' => false,
			);
		}
		$f = $cur['f'];
		if ( '' === (string) $f['session'] ) {
			$cur['f']['session'] = Google::start_upload( $f['name'], (int) $f['size'], $cur['folder_id'] );
			$cur['f']['next']    = 0;
			$job['cur']          = $cur;
			return $job;
		}
		$len = (int) min( self::CHUNK, (int) $f['size'] - (int) $f['next'] );
		$t   = microtime( true );
		try {
			if ( $len > 0 ) {
				$r = Google::upload_chunk( $f['session'], $dir . '/' . $f['name'], (int) $f['next'], $len, (int) $f['size'] );
			} else {
				$r = Google::upload_status( $f['session'], (int) $f['size'] );
			}
		} catch ( \RuntimeException $e ) {
			if ( ! in_array( (int) $e->getCode(), array( 404, 410 ), true ) || ++$job['network_errors'] > self::MAX_NETWORK_ERRORS ) {
				throw $e;
			}
			$cur['f']['session'] = ''; // Session expired: this file starts again.
			$cur['f']['next']    = 0;
			/* translators: %s: file name, e.g. files-0001.bck */
			$job['last_network_error'] = sprintf( __( 'Upload session expired, file %s started again', 'bck-mcp' ), $f['name'] );
			$job['cur']                = $cur;
			return $job;
		}
		$job['network_seconds'] = (float) $job['network_seconds'] + microtime( true ) - $t;
		if ( $r['done'] ) {
			$cur = self::file_done( $cur, $r['file'] );
		} else {
			$cur['f']['next'] = (int) $r['next'];
		}
		$job['cur'] = $cur;
		return $job;
	}

	/**
	 * Google confirmed a file: compare size and MD5, upload once more if they differ.
	 *
	 * @param array $cur  Upload state.
	 * @param array $meta File data from Google.
	 * @return array Upload state.
	 * @throws \RuntimeException If the second upload differs too.
	 */
	private static function file_done( $cur, $meta ) {
		$f    = $cur['f'];
		$md5  = isset( $meta['md5Checksum'] ) ? strtolower( (string) $meta['md5Checksum'] ) : '';
		$size = isset( $meta['size'] ) ? (int) $meta['size'] : -1;
		if ( ! empty( $meta['id'] ) && '' !== $md5 && hash_equals( (string) $f['md5'], $md5 ) && (int) $f['size'] === $size ) {
			$cur['done'][ $f['name'] ] = array(
				'file_id' => (string) $meta['id'],
				'size'    => (int) $f['size'],
				'md5'     => (string) $f['md5'],
			);
			$cur['f'] = null;
			return $cur;
		}
		if ( ! empty( $f['reupload'] ) ) {
			/* translators: 1: file name, e.g. files-0001.bck, 2: backup id */
			throw new \RuntimeException( sprintf( __( 'Google reports a different size or checksum for %1$s in backup %2$s than on the server, also on the second upload.', 'bck-mcp' ), $f['name'], $cur['id'] ) );
		}
		$cur['f'] = array_merge(
			$f,
			array(
				'session'  => '',
				'next'     => 0,
				'reupload' => true,
			)
		);
		return $cur;
	}

	/**
	 * All files of a backup are in Drive and checked.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private static function backup_done( $job ) {
		$cur = $job['cur'];
		self::save_state( $cur, 'ok' );
		self::index_add( $cur );
		$job['ok'][]       = $cur['id'];
		$job['bytes']      = (int) $job['bytes'] + (int) $cur['total'];
		$job['part_count'] = (int) $job['part_count'] + count( $cur['names'] );
		$job['cur']        = null;
		++$job['i'];
		return $job;
	}

	/**
	 * Write drive.json of the backup.
	 *
	 * @param array  $cur    Upload state.
	 * @param string $status partial | ok.
	 * @param string $error  Error text.
	 */
	private static function save_state( $cur, $status, $error = '' ) {
		if ( 'ok' !== $status && 'ok' === Backup_Job::drive_state( $cur['id'] )['status'] ) {
			return; // Never mark a backup that is complete and checked in Drive as unfinished.
		}
		Backup_Job::save_drive_state(
			$cur['id'],
			array(
				'status'    => $status,
				'path'      => $cur['path'],
				'folder_id' => $cur['folder_id'],
				'files'     => $cur['done'],
				'error'     => $error,
				'uploaded'  => 'ok' === $status ? time() : 0,
				'updated'   => time(),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Index of the backups in Drive                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Uploaded backups by id.
	 *
	 * @return array
	 */
	public static function index() {
		wp_cache_delete( self::OPTION_INDEX, 'options' );
		$idx = get_option( self::OPTION_INDEX, array() );
		return is_array( $idx ) ? $idx : array();
	}

	/**
	 * Save the index, sorted by time, without entries older than KEEP_DAYS.
	 *
	 * @param array $idx Index.
	 */
	private static function index_save( $idx ) {
		$cut = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
		foreach ( $idx as $id => $rec ) {
			if ( (int) $rec['time'] < $cut ) {
				unset( $idx[ $id ] );
			}
		}
		uasort(
			$idx,
			function ( $a, $b ) {
				return (int) $a['time'] - (int) $b['time'];
			}
		);
		update_option( self::OPTION_INDEX, $idx, false );
	}

	/**
	 * Add entries read back from Google Drive (Drive_Import). Entries already in the index stay
	 * as they are; the index is read again here, so an entry written meanwhile is kept.
	 *
	 * @param array $records Entries by backup id, in the form of index_add().
	 */
	public static function index_import( $records ) {
		$idx = self::index();
		foreach ( $records as $id => $rec ) {
			if ( ! isset( $idx[ $id ] ) ) {
				$idx[ $id ] = $rec;
			}
		}
		self::index_save( $idx );
	}

	/**
	 * Note an uploaded backup with sizes and checksums of all its files.
	 *
	 * @param array $cur Upload state.
	 */
	private static function index_add( $cur ) {
		$dir    = Backup_Job::dir( $cur['id'] );
		$header = Backup_Job::read_header_by_id( $cur['id'] );
		$head   = Backup_Job::file( $dir, 'header' );
		$sha    = array( $head => (string) hash_file( 'sha256', $dir . '/' . $head ) );
		foreach ( $header ? (array) $header['parts'] : array() as $part ) {
			$sha[ (string) $part['name'] ] = (string) $part['sha256'];
		}
		$parts = array();
		foreach ( $cur['names'] as $n ) {
			$d       = $cur['done'][ $n ];
			$parts[] = array(
				'name'    => $n,
				'size'    => (int) $d['size'],
				'md5'     => (string) $d['md5'],
				'sha256'  => isset( $sha[ $n ] ) ? $sha[ $n ] : '',
				'file_id' => (string) $d['file_id'],
			);
		}
		$idx               = self::index();
		$idx[ $cur['id'] ] = array(
			'id'          => $cur['id'],
			'kind'        => $cur['kind'],
			'base_id'     => $cur['base_id'],
			'created'     => $cur['created'],
			'time'        => Backup_Job::id_time( $cur['id'] ),
			'path'        => $cur['path'],
			'folder_id'   => $cur['folder_id'],
			'fingerprint' => $header ? (string) $header['fingerprint'] : '',
			'parts'       => $parts,
			'bytes'       => (int) $cur['total'],
			'uploaded'    => time(),
			'duration'    => max( 0, time() - (int) $cur['start'] ),
			'check'       => array(
				'time'   => time(),
				'status' => 'ok',
				'text'   => __( 'checked during upload', 'bck-mcp' ),
				'source' => 'upload',
			),
		);
		self::index_save( $idx );
	}

	/**
	 * Totals for the status page and the MCP server.
	 *
	 * @return array backups, bytes, oldest, newest, cleanup (week folders that may go), problems.
	 */
	public static function summary() {
		$n      = 0;
		$bytes  = 0;
		$oldest = 0;
		$newest = 0;
		$weeks  = array();
		$bad    = array();
		foreach ( self::index() as $rec ) {
			$status = isset( $rec['check']['status'] ) ? (string) $rec['check']['status'] : 'ok';
			if ( 'removed' === $status ) {
				continue;
			}
			++$n;
			$bytes      += (int) $rec['bytes'];
			$t           = (int) $rec['time'];
			$oldest      = $oldest ? min( $oldest, $t ) : $t;
			$newest      = max( $newest, $t );
			$w           = strtok( (string) $rec['path'], '/' );
			$weeks[ $w ] = max( isset( $weeks[ $w ] ) ? $weeks[ $w ] : 0, $t );
			if ( 'ok' !== $status ) {
				$bad[] = $rec['id'] . ': ' . ( isset( $rec['check']['text'] ) ? $rec['check']['text'] : $status );
			}
		}
		$cleanup = array();
		foreach ( $weeks as $w => $t ) {
			if ( '' !== self::week_day( (string) $w ) && time() - $t > self::CLEANUP_DAYS * DAY_IN_SECONDS ) {
				$cleanup[] = $w;
			}
		}
		sort( $cleanup );
		return array(
			'backups'  => $n,
			'bytes'    => $bytes,
			'oldest'   => $oldest,
			'newest'   => $newest,
			'cleanup'  => $cleanup,
			'problems' => $bad,
		);
	}

	/**
	 * Ask Google whether every file of the recent backups is still there and unchanged.
	 *
	 * @param int $days Backups of the last N days (at most 60 backups per call).
	 * @return array Result.
	 * @throws \RuntimeException If Google is not reachable.
	 */
	public static function check( $days = 14 ) {
		$days = max( 1, min( 200, (int) $days ) );
		$from = time() - $days * DAY_IN_SECONDS;
		$idx  = self::index();
		$res  = array();
		$out  = array(
			'time'          => time(),
			'days'          => $days,
			'checked'       => 0,
			'ok'            => 0,
			'problem_count' => 0,
			'removed'       => 0,
			'backups'       => array(),
		);
		foreach ( array_reverse( $idx, true ) as $id => $rec ) {
			if ( (int) $rec['time'] < $from || $out['checked'] >= 60 ) {
				continue;
			}
			if ( isset( $rec['check']['status'] ) && 'removed' === $rec['check']['status'] ) {
				continue;
			}
			$found = array();
			foreach ( Google::list_folder( (string) $rec['folder_id'] ) as $f ) {
				$found[ (string) $f['name'] ][] = $f;
			}
			$missing    = array();
			$mismatched = array();
			foreach ( (array) $rec['parts'] as $part ) {
				$list = isset( $found[ $part['name'] ] ) ? $found[ $part['name'] ] : array();
				if ( ! $list ) {
					$missing[] = $part['name'];
					continue;
				}
				$match = false;
				foreach ( $list as $f ) {
					if ( isset( $f['size'], $f['md5Checksum'] ) && (int) $f['size'] === (int) $part['size'] && strtolower( (string) $f['md5Checksum'] ) === (string) $part['md5'] ) {
						$match = true;
						break;
					}
				}
				if ( ! $match ) {
					$mismatched[] = $part['name'];
				}
			}
			$all = count( (array) $rec['parts'] );
			if ( ! $missing && ! $mismatched ) {
				$status = 'ok';
				/* translators: %s: number of files of the backup */
				$text = sprintf( _n( '%s file present and unchanged', 'all %s files present and unchanged', $all, 'bck-mcp' ), number_format_i18n( $all ) );
			} elseif ( count( $missing ) === $all && time() - (int) $rec['time'] > self::CLEANUP_DAYS * DAY_IN_SECONDS ) {
				$status = 'removed';
				$text   = __( 'deleted in Drive (older than 3 months, cleanup)', 'bck-mcp' );
			} else {
				$status = $missing ? 'missing' : 'mismatch';
				$notes  = array();
				if ( $missing ) {
					/* translators: 1: number of missing files, 2: number of files of the backup */
					$notes[] = sprintf( _n( '%1$s of %2$s file missing', '%1$s of %2$s files missing', $all, 'bck-mcp' ), number_format_i18n( count( $missing ) ), number_format_i18n( $all ) );
				}
				if ( $mismatched ) {
					/* translators: %s: number of changed files */
					$notes[] = sprintf( _n( '%s file changed', '%s files changed', count( $mismatched ), 'bck-mcp' ), number_format_i18n( count( $mismatched ) ) );
				}
				$text = implode( ', ', $notes );
			}
			$res[ $id ] = array(
				'time'   => time(),
				'status' => $status,
				'text'   => $text,
				'source' => 'drive_check',
			);
			++$out['checked'];
			if ( 'ok' === $status ) {
				++$out['ok'];
			} elseif ( 'removed' === $status ) {
				++$out['removed'];
			} else {
				++$out['problem_count'];
			}
			$out['backups'][] = array(
				'id'               => $id,
				'path'             => (string) $rec['path'],
				'status'           => $status,
				'text'             => $text,
				'missing_files'    => $missing,
				'mismatched_files' => $mismatched,
			);
		}
		// Read again: an upload may have added a backup while Google was asked.
		$idx = self::index();
		foreach ( $res as $id => $check ) {
			if ( isset( $idx[ $id ] ) ) {
				$idx[ $id ]['check'] = $check;
			}
		}
		self::index_save( $idx );
		update_option(
			self::OPTION_CHECK,
			array(
				'time'          => $out['time'],
				'days'          => $days,
				'checked'       => $out['checked'],
				'ok'            => $out['ok'],
				'problem_count' => $out['problem_count'],
				'removed'       => $out['removed'],
			),
			false
		);
		return $out;
	}

	/**
	 * Result of the last Drive check.
	 *
	 * @return array|null
	 */
	public static function last_check() {
		$c = get_option( self::OPTION_CHECK );
		return is_array( $c ) ? $c : null;
	}
}

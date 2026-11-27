<?php
/**
 * Read backups back from Google Drive into the list of this installation.
 *
 * The list of uploaded backups (the index of Upload_Job) lives in the database of this site.
 * After the plugin was deleted and installed again, or on a fresh WordPress, the list is empty
 * although the backups are still in Google Drive. This reads them back:
 * - every folder named like this site that the plugin created (drive.file shows only those),
 *   and the folder the plugin uses now; none is created,
 * - in them the week folders of the last KEEP_DAYS days, newest first,
 * - in them the backup folders. A backup counts when header.json is there (it is uploaded
 *   last) and every file it names is there with the size it names.
 * header.json is plain JSON: nothing is decrypted and no key line is needed. Nothing in Google
 * Drive is changed. Google is asked again up to three times when it is busy; a run that
 * stopped goes on with the next click.
 *
 * The page calls start() and then step() until it is done; each step stops after STEP_SECONDS,
 * so a large folder does not run into the time limit of the host.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reading backups from Google Drive.
 */
class Drive_Import {

	const OPTION       = 'bck_mcp_drive_import';
	const STEP_SECONDS = 15;
	const MAX_HEADER   = 4194304; // A header.json of bck-mcp is far smaller.
	const MAX_LISTED   = 10;      // Left-out backups named in the result.

	/**
	 * Find the week folders and start reading. A run whose last step was less than an hour ago
	 * (for example one stopped because Google could not be reached) goes on instead, so its
	 * numbers stay right.
	 *
	 * @return array done, text (while reading) or message, ok, added (when done).
	 * @throws \RuntimeException If Google is not connected or a job runs.
	 */
	public static function start() {
		self::guard();
		$prev = get_option( self::OPTION );
		if ( is_array( $prev ) && isset( $prev['weeks'], $prev['touched'] ) && time() - (int) $prev['touched'] < HOUR_IN_SECONDS ) {
			return self::step();
		}
		// Only folders that exist: reading never creates a folder in Drive.
		$label   = Google::site_label();
		$folders = array();
		$s       = Google::settings();
		if ( '' !== (string) $s['folder_id'] && self::google(
			function () use ( $s ) {
				return Google::folder_alive( (string) $s['folder_id'] );
			}
		) ) {
			$folders[ (string) $s['folder_id'] ] = true;
		}
		$named = self::google(
			function () use ( $label ) {
				return Google::find_folders( $label );
			}
		);
		foreach ( $named as $f ) {
			$folders[ (string) $f['id'] ] = true;
		}
		// The index keeps KEEP_DAYS days; a week folder named after an older full backup is not read.
		$cut   = wp_date( 'Y-m-d', time() - Upload_Job::KEEP_DAYS * DAY_IN_SECONDS );
		$weeks = array();
		$old   = 0;
		foreach ( array_keys( $folders ) as $folder ) {
			$list = self::google(
				function () use ( $folder ) {
					return Google::list_folder( (string) $folder );
				}
			);
			foreach ( $list as $f ) {
				$day = Upload_Job::week_day( (string) $f['name'] );
				if ( ! self::is_folder( $f ) || '' === $day ) {
					continue;
				}
				if ( $day < $cut ) {
					++$old;
					continue;
				}
				$weeks[ (string) $f['id'] ] = array(
					'id'   => (string) $f['id'],
					'name' => (string) $f['name'],
					'day'  => $day,
				);
			}
		}
		$weeks = array_values( $weeks );
		usort(
			$weeks,
			function ( $a, $b ) {
				return strcmp( $b['day'], $a['day'] );
			}
		);
		$state = array(
			'label'   => $label,
			'weeks'   => $weeks,
			'w'       => 0,
			'items'   => null,
			'b'       => 0,
			'added'   => 0,
			'known'   => 0,
			'skipped' => array(),
			'keys'    => array(),
			'old'     => $old,
			'too_old' => 0,
			'started' => time(),
			'touched' => time(),
		);
		if ( ! $weeks ) {
			delete_option( self::OPTION );
			return self::result( $state );
		}
		update_option( self::OPTION, $state, false );
		return self::progress( $state );
	}

	/**
	 * Read on for at most STEP_SECONDS.
	 *
	 * @return array done, text (while reading) or message, ok, added (when done).
	 * @throws \RuntimeException If reading was not started, Google is not connected or a job runs.
	 */
	public static function step() {
		self::guard();
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) || ! isset( $state['weeks'], $state['w'] ) ) {
			throw new \RuntimeException( __( 'Reading was not started. Please click “Read backups from Google Drive” again.', 'bck-mcp' ) );
		}
		$t0    = microtime( true );
		$keep  = time() - Upload_Job::KEEP_DAYS * DAY_IN_SECONDS;
		$known = Upload_Job::index();
		$new   = array();
		$count = count( $state['weeks'] );
		while ( $state['w'] < $count ) {
			$week = $state['weeks'][ $state['w'] ];
			if ( ! is_array( $state['items'] ) ) {
				$items = array();
				try {
					$list = self::google(
						function () use ( $week ) {
							return Google::list_folder( (string) $week['id'] );
						}
					);
				} catch ( \RuntimeException $e ) {
					if ( 404 !== (int) $e->getCode() ) {
						throw $e; // Not reachable, sign-in refused, ...: say so, do not count the week as empty.
					}
					$list = array(); // The week folder went away meanwhile.
				}
				foreach ( $list as $f ) {
					if ( self::is_folder( $f ) && preg_match( Backup_Job::ID_RE, (string) $f['name'] ) ) {
						$items[] = array(
							'id'   => (string) $f['id'],
							'name' => (string) $f['name'],
						);
					}
				}
				usort(
					$items,
					function ( $a, $b ) {
						return strcmp( $b['name'], $a['name'] );
					}
				);
				$state['items'] = $items;
				$state['b']     = 0;
			}
			while ( $state['b'] < count( $state['items'] ) ) {
				$item = $state['items'][ $state['b'] ];
				++$state['b'];
				if ( isset( $known[ $item['name'] ] ) || isset( $new[ $item['name'] ] ) ) {
					++$state['known'];
				} elseif ( Backup_Job::id_time( $item['name'] ) < $keep ) {
					++$state['too_old'];
				} else {
					try {
						$r = self::read_backup( (string) $week['name'], $item, (string) $state['label'] );
					} catch ( \RuntimeException $e ) {
						if ( self::transient( $e ) ) {
							// Google cannot be reached: stop here; the next click goes on from the
							// last saved point and reads what this step read again.
							throw $e;
						}
						$r = $e->getMessage();
					}
					if ( is_array( $r ) ) {
						$new[ $item['name'] ] = $r;
						++$state['added'];
						$state['keys'][ $r['fingerprint'] ] = true;
					} else {
						$state['skipped'][ $item['name'] ] = (string) $r;
					}
				}
				if ( microtime( true ) - $t0 > self::STEP_SECONDS ) {
					break 2;
				}
			}
			++$state['w'];
			$state['items'] = null;
		}
		if ( $new ) {
			Upload_Job::index_import( $new );
		}
		if ( $state['w'] >= $count ) {
			delete_option( self::OPTION );
			return self::result( $state );
		}
		$state['touched'] = time();
		update_option( self::OPTION, $state, false );
		return self::progress( $state );
	}

	/**
	 * Google must be connected, and no job may run: an upload writes the same list.
	 *
	 * @throws \RuntimeException If not.
	 */
	private static function guard() {
		if ( ! Google::is_connected() ) {
			throw new \RuntimeException( __( 'Connect Google Drive first, under Settings, Google Drive.', 'bck-mcp' ) );
		}
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup, an upload or a test is running right now. Please wait until it is done.', 'bck-mcp' ) );
		}
	}

	/**
	 * A Google call, tried up to three times while Google is busy or not reachable.
	 *
	 * @param callable $fn Call.
	 * @return mixed Its result.
	 * @throws \RuntimeException The error of the last try.
	 */
	private static function google( $fn ) {
		$try = 1;
		while ( true ) {
			try {
				return $fn();
			} catch ( \RuntimeException $e ) {
				if ( $try >= 3 || ! self::transient( $e ) ) {
					throw $e;
				}
				sleep( 2 * $try );
				++$try;
			}
		}
	}

	/**
	 * Google is busy or not reachable: worth trying again later.
	 *
	 * @param \Throwable $e Error.
	 * @return bool
	 */
	private static function transient( $e ) {
		$c = (int) $e->getCode();
		return 408 === $c || 429 === $c || ( $c >= 500 && $c <= 599 );
	}

	/**
	 * A Drive entry is a folder.
	 *
	 * @param array $f Entry.
	 * @return bool
	 */
	private static function is_folder( $f ) {
		return isset( $f['mimeType'] ) && 'application/vnd.google-apps.folder' === $f['mimeType'];
	}

	/**
	 * One backup folder: the entry for the list, or why it was left out.
	 *
	 * @param string $week  Name of the week folder.
	 * @param array  $item  Backup folder: id, name.
	 * @param string $label Address of this site, e.g. example.com.
	 * @return array|string Entry, or the reason as text.
	 * @throws \RuntimeException If Google is not reachable.
	 */
	private static function read_backup( $week, $item, $label ) {
		$id    = (string) $item['name'];
		$files = array();
		$list  = self::google(
			function () use ( $item ) {
				return Google::list_folder( (string) $item['id'] );
			}
		);
		foreach ( $list as $f ) {
			if ( ! self::is_folder( $f ) ) {
				$files[ (string) $f['name'] ][] = $f;
			}
		}
		$head_name = Backup_Job::FILES['header'];
		$unread    = __( 'its header file (header.json) cannot be read.', 'bck-mcp' );
		if ( empty( $files[ $head_name ] ) ) {
			return __( 'its header file (header.json) is missing. This backup was not fully uploaded.', 'bck-mcp' );
		}
		$head = $files[ $head_name ][0];
		$size = isset( $head['size'] ) ? (int) $head['size'] : 0;
		if ( $size < 2 || $size > self::MAX_HEADER ) {
			return $unread;
		}
		$bytes  = self::google(
			function () use ( $head, $size ) {
				return Google::download( (string) $head['id'], 0, $size );
			}
		);
		$header = strlen( $bytes ) === $size ? json_decode( $bytes, true ) : null;
		if ( ! is_array( $header ) || ! isset( $header['id'], $header['kind'], $header['parts'], $header['fingerprint'], $header['sealed_data_key'] )
			|| (string) $header['id'] !== $id || ! in_array( $header['kind'], array( 'full', 'daily' ), true ) || ! is_array( $header['parts'] ) || ! $header['parts'] ) {
			return $unread;
		}
		if ( isset( $header['site'] ) && '' !== (string) $header['site'] && (string) $header['site'] !== $label ) {
			/* translators: %s: address of another site, e.g. example.com */
			return sprintf( __( 'it belongs to the site %s.', 'bck-mcp' ), (string) $header['site'] );
		}
		$base = isset( $header['base_id'] ) ? (string) $header['base_id'] : '';
		if ( 'daily' === $header['kind'] && ! preg_match( Backup_Job::ID_RE, $base ) ) {
			return $unread;
		}
		$parts = array();
		$total = 0;
		foreach ( $header['parts'] as $p ) {
			$name = is_array( $p ) && isset( $p['name'] ) ? (string) $p['name'] : '';
			$want = is_array( $p ) && isset( $p['size'] ) ? (int) $p['size'] : -1;
			if ( ! preg_match( '/^[a-z0-9-]+\.bck$/', $name ) ) {
				return $unread;
			}
			$hit = null;
			foreach ( isset( $files[ $name ] ) ? $files[ $name ] : array() as $f ) {
				if ( isset( $f['size'] ) && (int) $f['size'] === $want ) {
					$hit = $f;
					break;
				}
			}
			if ( ! $hit ) {
				/* translators: %s: file name, e.g. files-0001.bck */
				return sprintf( __( 'the file %s is missing in Google Drive or has another size.', 'bck-mcp' ), $name );
			}
			$parts[] = array(
				'name'    => $name,
				'size'    => $want,
				'md5'     => isset( $hit['md5Checksum'] ) ? strtolower( (string) $hit['md5Checksum'] ) : '',
				'sha256'  => isset( $p['sha256'] ) ? (string) $p['sha256'] : '',
				'file_id' => (string) $hit['id'],
			);
			$total  += $want;
		}
		$parts[] = array(
			'name'    => $head_name,
			'size'    => $size,
			'md5'     => isset( $head['md5Checksum'] ) ? strtolower( (string) $head['md5Checksum'] ) : '',
			'sha256'  => hash( 'sha256', $bytes ),
			'file_id' => (string) $head['id'],
		);
		$total  += $size;
		return array(
			'id'          => $id,
			'kind'        => (string) $header['kind'],
			'base_id'     => $base,
			'created'     => isset( $header['created'] ) ? (string) $header['created'] : '',
			'time'        => Backup_Job::id_time( $id ),
			'path'        => $week . '/' . $id,
			'folder_id'   => (string) $item['id'],
			'fingerprint' => (string) $header['fingerprint'],
			'parts'       => $parts,
			'bytes'       => $total,
			'uploaded'    => 0,
			'imported'    => time(),
			'check'       => array(
				'time'   => time(),
				'status' => 'ok',
				'text'   => __( 'read from Google Drive', 'bck-mcp' ),
				'source' => 'import',
			),
		);
	}

	/**
	 * Answer while reading.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function progress( $state ) {
		$n = count( $state['weeks'] );
		return array(
			'done' => false,
			'text' => sprintf(
				/* translators: 1: number of the week folder being read, 2: number of week folders, 3: number of backups read so far */
				__( 'Reading week folder %1$s of %2$s, %3$s backups read so far …', 'bck-mcp' ),
				number_format_i18n( min( $n, (int) $state['w'] + 1 ) ),
				number_format_i18n( $n ),
				number_format_i18n( (int) $state['added'] )
			),
		);
	}

	/**
	 * Answer at the end: what was read, which key opens it, what was left out and why.
	 *
	 * @param array $state State.
	 * @return array done, message, ok, added.
	 */
	private static function result( $state ) {
		$added   = (int) $state['added'];
		$known   = (int) $state['known'];
		$skipped = (array) $state['skipped'];
		$lines   = array();
		if ( $added ) {
			/* translators: %s: number of backups */
			$lines[] = sprintf( _n( '%s backup was read from Google Drive. It is now listed on the pages Backups and Restore.', '%s backups were read from Google Drive. They are now listed on the pages Backups and Restore.', $added, 'bck-mcp' ), number_format_i18n( $added ) );
			$keys    = array_keys( (array) $state['keys'] );
			if ( 1 === count( $keys ) ) {
				/* translators: %s: name of the key, e.g. UBCK-WMHD */
				$lines[] = sprintf( _n( 'To open it, you need the key line of key %s.', 'To open them, you need the key line of key %s.', $added, 'bck-mcp' ), $keys[0] );
			} else {
				/* translators: %s: list of key names, e.g. UBCK-WMHD and UBCK-K2PA */
				$lines[] = sprintf( __( 'To open them, you need the key lines of the keys %s.', 'bck-mcp' ), wp_sprintf( '%l', $keys ) );
			}
		}
		if ( $known ) {
			/* translators: %s: number of backups */
			$lines[] = sprintf( _n( '%s backup was already in the list.', '%s backups were already in the list.', $known, 'bck-mcp' ), number_format_i18n( $known ) );
		}
		if ( ! $added && ! $known && ! $skipped && empty( $state['too_old'] ) ) {
			/* translators: %s: address of this site, e.g. example.com */
			$lines[] = sprintf( __( 'No backup of this site was found in Google Drive. bck-mcp looks in every folder named %s that it created itself in this Google account. If you renamed the folder, give it this name again.', 'bck-mcp' ), (string) $state['label'] );
		}
		if ( (int) $state['old'] ) {
			/* translators: 1: number of week folders, 2: number of days */
			$lines[] = sprintf( _n( '%1$s week folder is older than %2$s days and was not read.', '%1$s week folders are older than %2$s days and were not read.', (int) $state['old'], 'bck-mcp' ), number_format_i18n( (int) $state['old'] ), number_format_i18n( Upload_Job::KEEP_DAYS ) );
		}
		if ( ! empty( $state['too_old'] ) ) {
			/* translators: 1: number of backups, 2: number of days */
			$lines[] = sprintf( _n( '%1$s backup is older than %2$s days and was not read.', '%1$s backups are older than %2$s days and were not read.', (int) $state['too_old'], 'bck-mcp' ), number_format_i18n( (int) $state['too_old'] ), number_format_i18n( Upload_Job::KEEP_DAYS ) );
		}
		if ( $skipped ) {
			/* translators: %s: number of backups */
			$lines[] = sprintf( _n( '%s backup was left out:', '%s backups were left out:', count( $skipped ), 'bck-mcp' ), number_format_i18n( count( $skipped ) ) );
			foreach ( array_slice( $skipped, 0, self::MAX_LISTED, true ) as $id => $why ) {
				$lines[] = $id . ': ' . $why;
			}
			if ( count( $skipped ) > self::MAX_LISTED ) {
				/* translators: %s: number of further backups */
				$lines[] = sprintf( __( 'and %s more.', 'bck-mcp' ), number_format_i18n( count( $skipped ) - self::MAX_LISTED ) );
			}
		}
		return array(
			'done'    => true,
			'message' => implode( "\n", $lines ),
			'ok'      => ! $skipped,
			'added'   => $added,
		);
	}
}

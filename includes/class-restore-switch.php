<?php
/**
 * Restore, second part: put the prepared backup in, undo that, delete the old state.
 *
 * Restore_Job has put a backup next to the website: files in <workdir>/restore/files, tables
 * under Restore_Job::prefix(). This class makes the two change places:
 *
 * - Files: what lies in the WordPress folder moves to <workdir>/restore/old, what lies in
 *   restore/files moves into the WordPress folder. Whole folders move with one rename each;
 *   only folders that hold something that must stay are entered.
 * - Database: the tables of the website that the backup also holds get the prefix
 *   old_prefix(), the tables of the backup get the prefix of the website, in one RENAME TABLE
 *   statement (all or nothing). Tables the backup does not hold stay untouched.
 *
 * What always stays where it is: the working folder, the folders a backup never holds
 * (Backup_Job::excludes()), this plugin's own folder (an older backup would bring back code
 * without this class), another WordPress in a folder of this one, symbolic links, the file
 * .maintenance and, when chosen, wp-config.php. The list is noted when a backup is put in and
 * used again when that is undone.
 *
 * Before the tables change places, the prepared options table gets what the website needs to
 * go on: the state of the restore, the name of the working folder, the address of the website,
 * this plugin on the list of active plugins, the session of the user who started it and,
 * when chosen, all settings of bck-mcp as they are today.
 *
 * The old state stays until it is deleted. As long as it lies there, undo() makes the two
 * change places again: the website is back as it was right before, and the backup lies
 * prepared next to it again.
 *
 * Safety:
 * - One at a time: every action here, and starting or discarding a prepared backup, holds a
 *   lock of the database connection (lock()). It goes when the request ends, however it ends.
 * - A journal (<workdir>/restore/switch.json) lists the moves before the first one is made.
 *   A request that ends in the middle leaves it behind; recover() then finishes what was
 *   through, or takes back what was done, by looking at what is there.
 * - Files .htaccess carry another name while they lie in the working folder (Restore_Job::
 *   HTACCESS), on both sides: there they could lift the lock of that folder.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the tables changed places is not known: the database did not answer. Nothing is
 * taken back on this; the journal stays and recover() decides when the database answers.
 */
class Restore_Undecided extends \RuntimeException {
}

/**
 * Putting a prepared backup in and taking it out again.
 */
class Restore_Switch {

	const OLD_PREFIX = 'bcko_';       // Start of the table prefix of the old state, see old_prefix().
	const JOURNAL    = 'switch.json'; // File in <workdir>/restore while the two change places.

	/**
	 * This request holds the lock.
	 *
	 * @var bool
	 */
	private static $locked = false;

	/* ------------------------------------------------------------------ */
	/* Names, lock, state                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Table prefix of the old state, with the same mark of the site as Restore_Job::prefix().
	 *
	 * @return string e.g. bcko_3f9c_
	 */
	public static function old_prefix() {
		global $wpdb;
		return self::OLD_PREFIX . substr( md5( (string) $wpdb->prefix ), 0, 4 ) . '_';
	}

	/**
	 * Folder of the unpacked backup.
	 *
	 * @return string
	 */
	private static function new_dir() {
		return Workdir::path() . '/restore/files';
	}

	/**
	 * Folder of the old state.
	 *
	 * @return string
	 */
	private static function old_dir() {
		return Workdir::path() . '/restore/old';
	}

	/**
	 * Name of the lock: one per website, also when several share a database.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;
		return 'bck_mcp_switch_' . md5( DB_NAME . '|' . (string) $wpdb->prefix );
	}

	/**
	 * Take the lock, or say that someone else holds it.
	 *
	 * @throws \RuntimeException If another request is at work.
	 */
	public static function lock() {
		global $wpdb;
		if ( self::$locked ) {
			return;
		}
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $got ) {
			throw new \RuntimeException( __( 'A backup is being put in or taken out right now. Please wait a moment and load the page again.', 'bck-mcp' ) );
		}
		// The lock lives as long as this session: it must not end while files are walked.
		$wpdb->query( 'SET SESSION wait_timeout = 3600' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$locked = true;
	}

	/**
	 * This very session still holds the lock. A connection that was lost and made again does
	 * not: then another request may be at work, and this one must stop.
	 *
	 * @throws \RuntimeException If the lock is gone.
	 */
	private static function hold() {
		global $wpdb;
		$mine = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $mine ) {
			self::$locked = false;
			throw new \RuntimeException( __( 'The connection to the database was lost in between. Nothing was changed; please try again.', 'bck-mcp' ) );
		}
	}

	/**
	 * Give the lock back.
	 */
	public static function unlock() {
		global $wpdb;
		if ( self::$locked ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$locked = false;
		}
	}

	/**
	 * Another request holds the lock.
	 *
	 * @return bool
	 */
	public static function busy() {
		global $wpdb;
		if ( self::$locked ) {
			return false;
		}
		return '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Tables with a prefix. "None" and "the database did not answer" must not look alike:
	 * decisions about a website hang on this list.
	 *
	 * @param string $prefix Prefix.
	 * @param bool   $strict Throw when the database does not answer (else: an empty list).
	 * @return array Table names.
	 * @throws Restore_Undecided If the database does not answer.
	 */
	private static function tables( $prefix, $strict = true ) {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $strict && '' !== (string) $wpdb->last_error ) {
			/* translators: %s: error message of the database */
			throw new Restore_Undecided( sprintf( __( 'Database error: %s', 'bck-mcp' ), (string) $wpdb->last_error ) );
		}
		foreach ( (array) $rows as $t ) {
			if ( 0 === strpos( (string) $t, $prefix ) ) {
				$out[] = (string) $t;
			}
		}
		return $out;
	}

	/**
	 * A folder exists and holds something.
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	private static function filled( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return false;
		}
		$names = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return is_array( $names ) && count( $names ) > 2;
	}

	/**
	 * Remove the empty folders of a tree, from the leaves up. Nothing that holds a file goes.
	 *
	 * @param string $dir Tree.
	 */
	private static function prune( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$names = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( is_array( $names ) ? $names : array() as $n ) {
			if ( '.' !== $n && '..' !== $n && is_dir( $dir . '/' . $n ) && ! is_link( $dir . '/' . $n ) ) {
				self::prune( $dir . '/' . $n );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * An old state lies there: a backup was put in and its old state not deleted yet. Read from
	 * what is there, not from a note, so a request that ended early cannot hide it.
	 *
	 * @return bool
	 */
	public static function old_exists() {
		if ( '' === Workdir::path() ) {
			return false;
		}
		return self::filled( self::old_dir() ) || (bool) self::tables( self::old_prefix(), false );
	}

	/**
	 * Space the old state takes.
	 *
	 * @param array|null $state State of the restore.
	 * @return int Bytes, 0 if not known.
	 */
	public static function old_bytes( $state ) {
		global $wpdb;
		$bytes = is_array( $state ) && isset( $state['old_bytes'] ) ? (int) $state['old_bytes'] : 0;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( self::old_prefix() ) . '%' ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$bytes += ( isset( $row['Data_length'] ) ? (int) $row['Data_length'] : 0 ) + ( isset( $row['Index_length'] ) ? (int) $row['Index_length'] : 0 );
		}
		return $bytes;
	}

	/* ------------------------------------------------------------------ */
	/* Journal                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Path of the journal.
	 *
	 * @return string
	 */
	private static function journal_file() {
		return Workdir::path() . '/restore/' . self::JOURNAL;
	}

	/**
	 * The journal a request left behind.
	 *
	 * @return array|null dir (apply | undo), moves, db, done, undone.
	 */
	private static function journal_read() {
		$file = self::journal_file();
		if ( '' === Workdir::path() || ! is_file( $file ) ) {
			return null;
		}
		// Serialized, not JSON: a file name need not be valid UTF-8. No objects are read back.
		$j = @unserialize( (string) file_get_contents( $file ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $j ) && isset( $j['dir'], $j['moves'], $j['done'], $j['undone'] ) && is_array( $j['moves'] ) ? $j : null;
	}

	/**
	 * Write the journal before anything moves.
	 *
	 * @param array $j Journal.
	 * @throws \RuntimeException If it cannot be written.
	 */
	private static function journal_write( $j ) {
		$file = self::journal_file();
		$data = serialize( $j ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		// Whole or not at all: written next to it, then moved into place.
		if ( ! wp_mkdir_p( dirname( $file ) ) || strlen( $data ) !== file_put_contents( $file . '.tmp', $data ) || ! @rename( $file . '.tmp', $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
			@unlink( $file . '.tmp' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new \RuntimeException( __( 'The working folder is not writable.', 'bck-mcp' ) );
		}
	}

	/**
	 * A move of the journal has been made. Every move has one end in the working folder; that
	 * end tells: something moved out lies there, something moved in is gone from there.
	 *
	 * @param array $mv array( from, to ).
	 * @return bool
	 */
	private static function moved( $mv ) {
		$work = Workdir::path() . '/restore/';
		clearstatcache();
		if ( 0 === strpos( (string) $mv[1], $work ) ) {
			return file_exists( $mv[1] ) || is_link( $mv[1] );
		}
		return ! ( file_exists( $mv[0] ) || is_link( $mv[0] ) );
	}

	/**
	 * Take back the moves that were made, the last one first.
	 *
	 * @param array $moves List of array( from, to ).
	 * @return bool Everything is where it was.
	 */
	private static function rollback( $moves ) {
		$clean = true;
		foreach ( array_reverse( (array) $moves ) as $mv ) {
			if ( ! self::moved( $mv ) ) {
				continue;
			}
			if ( file_exists( $mv[0] ) || is_link( $mv[0] ) || ! @rename( $mv[1], $mv[0] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				$clean = false;
			}
		}
		return $clean;
	}

	/**
	 * Settle what a request that ended in the middle left behind: finish it if everything was
	 * through, else take back what was done. The caller holds the lock.
	 *
	 * @return bool Nothing is left open.
	 */
	public static function recover() {
		$j = self::journal_read();
		if ( ! $j ) {
			return true;
		}
		$apply = 'apply' === $j['dir'];
		$db    = ! empty( $j['db'] );
		// The tables have changed places when none is left under the prefix they came from.
		$swapped = $db && ! self::tables( $apply ? Restore_Job::prefix() : self::old_prefix() );
		$all     = true;
		foreach ( $j['moves'] as $mv ) {
			if ( ! self::moved( $mv ) ) {
				$all = false;
				break;
			}
		}
		if ( $all && ( ! $db || $swapped ) ) {
			self::refresh();
			self::maintenance( false );
			update_option( Restore_Job::OPTION, $j['done'], false );
			if ( ! $apply ) {
				self::prune( self::old_dir() );
			}
			@unlink( self::journal_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}
		if ( $swapped ) {
			return false; // Tables through, files not: nothing this code ever leaves behind.
		}
		if ( ! self::rollback( $j['moves'] ) ) {
			return false;
		}
		self::refresh();
		self::maintenance( false );
		// The .htaccess files of the tree that did not go in carry their real names: settle()
		// gives them their waiting names again.
		$undone            = is_array( $j['undone'] ) ? $j['undone'] : array( 'state' => 'ready' );
		$undone['neutral'] = false;
		update_option( Restore_Job::OPTION, $undone, false );
		if ( $apply ) {
			self::prune( self::old_dir() );
		}
		@unlink( self::journal_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return true;
	}

	/**
	 * For the page: settle what was left open and finish the renaming of .htaccess files, if
	 * nobody else is at work.
	 *
	 * @return bool Nothing is left open (or another request is at work on it).
	 */
	public static function settle() {
		try {
			self::lock();
		} catch ( \Throwable $e ) {
			return true;
		}
		try {
			if ( ! self::recover() ) {
				return false;
			}
			$state = Restore_Job::state();
			if ( $state && isset( $state['neutral'] ) && ! $state['neutral'] ) {
				$bytes = 0;
				$other = 0;
				$memo  = Workdir::path() . '/restore/walk';
				if ( self::htaccess( self::old_dir(), false, 5, $bytes, $memo . '-old' ) && self::htaccess( self::new_dir(), false, 5, $other, $memo . '-new' ) ) {
					$state['neutral'] = true;
					if ( 'switched' === $state['state'] ) {
						$state['old_bytes'] = $bytes;
					}
					update_option( Restore_Job::OPTION, $state, false );
				}
			}
			return true;
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			self::unlock();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Files                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Paths, relative to the WordPress folder, that never move.
	 *
	 * @param bool $keep_config wp-config.php stays as well.
	 * @return array path => true
	 * @throws \RuntimeException If this plugin's own folder cannot be found in the WordPress folder.
	 */
	private static function kept( $keep_config ) {
		$root = wp_normalize_path( Backup_Job::root() );
		$keep = Backup_Job::excludes(); // Includes the working folder when it lies in the WordPress folder.
		$slug = dirname( plugin_basename( BCK_MCP_DIR . 'bck-mcp.php' ) );
		$dirs = array( untrailingslashit( wp_normalize_path( BCK_MCP_DIR ) ) );
		if ( '.' !== $slug && '' !== $slug ) {
			$dirs[] = untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ) . '/' . $slug;
		}
		$found = false;
		foreach ( $dirs as $dir ) {
			if ( 0 === strpos( $dir, $root . '/' ) ) {
				$keep[ substr( $dir, strlen( $root ) + 1 ) ] = true;
				$found                                       = true;
			}
		}
		if ( ! $found && 0 === strpos( wp_normalize_path( WP_PLUGIN_DIR ), $root . '/' ) ) {
			throw new \RuntimeException( __( 'bck-mcp cannot find its own folder inside the WordPress folder; it would not survive putting the backup in.', 'bck-mcp' ) );
		}
		$keep['.maintenance'] = true;
		if ( $keep_config ) {
			$keep['wp-config.php'] = true;
		}
		// Another WordPress in a folder of this one is another website: it stays.
		$names = @scandir( Backup_Job::root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( is_array( $names ) ? $names : array() as $n ) {
			$dir = Backup_Job::root() . '/' . $n;
			if ( '.' !== $n && '..' !== $n && is_dir( $dir ) && ( is_file( $dir . '/wp-config.php' ) || is_file( $dir . '/wp-load.php' ) ) ) {
				$keep[ (string) $n ] = true;
			}
		}
		return $keep;
	}

	/**
	 * Something that stays lies below a path.
	 *
	 * @param string $path Relative path.
	 * @param array  $keep Paths that stay.
	 * @return bool
	 */
	private static function holds_kept( $path, $keep ) {
		$lead = $path . '/';
		$len  = strlen( $lead );
		foreach ( $keep as $k => $unused ) {
			if ( 0 === strncmp( (string) $k, $lead, $len ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * List the moves that make two trees change places in the WordPress folder: everything
	 * there goes to $out, everything in $in comes there. A folder moves as a whole unless it
	 * holds something that stays; then its entries are listed one by one.
	 *
	 * @param string $rel   Folder relative to the WordPress folder, '' for the folder itself.
	 * @param string $root  WordPress folder.
	 * @param string $in    Tree that comes into the website.
	 * @param string $out   Tree the files of the website go to.
	 * @param array  $keep  Paths that stay.
	 * @param array  $moves List of array( from, to ), extended.
	 */
	private static function plan( $rel, $root, $in, $out, $keep, &$moves ) {
		$names = array();
		foreach ( array( $root, $in ) as $base ) {
			$dir  = '' === $rel ? $base : $base . '/' . $rel;
			$list = is_dir( $dir ) ? @scandir( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( is_array( $list ) ? $list : array() as $n ) {
				if ( '.' !== $n && '..' !== $n ) {
					$names[ $n ] = true;
				}
			}
		}
		foreach ( array_keys( $names ) as $n ) {
			$p    = '' === $rel ? (string) $n : $rel . '/' . $n;
			$here = $root . '/' . $p;
			$from = $in . '/' . $p;
			if ( isset( $keep[ $p ] ) || is_link( $here ) ) {
				continue; // Stays; a symbolic link is never part of a backup.
			}
			if ( self::holds_kept( $p, $keep ) && is_dir( $here ) ) {
				self::plan( $p, $root, $in, $out, $keep, $moves );
				continue;
			}
			if ( file_exists( $here ) ) {
				$moves[] = array( $here, $out . '/' . $p );
			}
			if ( file_exists( $from ) ) {
				$moves[] = array( $from, $here );
			}
		}
	}

	/**
	 * Move a file or folder; the target must not exist.
	 *
	 * @param string $from Source.
	 * @param string $to   Target.
	 * @throws \RuntimeException If it cannot be moved.
	 */
	private static function move( $from, $to ) {
		$dir = dirname( $to );
		if ( ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || file_exists( $to ) || is_link( $to ) || ! @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			/* translators: %s: path of a file or folder */
			throw new \RuntimeException( sprintf( __( '%s cannot be moved.', 'bck-mcp' ), $from ) );
		}
	}

	/**
	 * Give the files .htaccess of a tree in the working folder their waiting name, or their real
	 * name back, and add up the size of the tree.
	 *
	 * @param string $dir     Tree.
	 * @param bool   $real    true: back to .htaccess; false: to the waiting name.
	 * @param float  $seconds Time limit.
	 * @param int    $bytes   Size of all files seen, added up.
	 * @param string $memo    File that remembers where a walk stopped, so the next call goes on
	 *                        from there ('' for a walk that starts anew every time).
	 * @return bool The whole tree was walked and every such file has the name asked for.
	 */
	private static function htaccess( $dir, $real, $seconds, &$bytes, $memo = '' ) {
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		$end   = microtime( true ) + (float) $seconds;
		$wait  = '.htaccess' . Restore_Job::HTACCESS;
		$stack = array( $dir );
		$ok    = true;
		$n     = 0;
		if ( '' !== $memo && is_file( $memo ) ) {
			$m = @unserialize( (string) file_get_contents( $memo ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( is_array( $m ) && isset( $m['stack'], $m['bytes'], $m['ok'] ) && is_array( $m['stack'] ) ) {
				$stack = $m['stack'];
				$bytes = (int) $m['bytes'];
				$ok    = (bool) $m['ok'];
			}
			@unlink( $memo ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		while ( $stack ) {
			$cur   = (string) array_pop( $stack );
			$names = @scandir( $cur ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( is_array( $names ) ? $names : array() as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$p = $cur . '/' . $name;
				if ( is_link( $p ) ) {
					continue;
				}
				if ( is_dir( $p ) ) {
					$stack[] = $p;
					continue;
				}
				$bytes += (int) @filesize( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( $real && $wait === $name ) {
					$ok = @rename( $p, $cur . '/.htaccess' ) && $ok; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				} elseif ( ! $real && '.htaccess' === $name ) {
					$ok = @rename( $p, $cur . '/' . $wait ) && $ok; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				}
			}
			if ( 0 === ( ++$n % 20 ) && microtime( true ) > $end ) {
				if ( '' !== $memo ) {
					file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
						$memo,
						serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
							array(
								'stack' => $stack,
								'bytes' => $bytes,
								'ok'    => $ok,
							)
						)
					);
				}
				return false;
			}
		}
		return $ok;
	}

	/**
	 * Maintenance mode of WordPress on or off: visitors see a notice instead of a website in
	 * between two states. WordPress ignores the file after ten minutes by itself.
	 *
	 * @param bool $on On.
	 */
	private static function maintenance( $on ) {
		$file = Backup_Job::root() . '/.maintenance';
		if ( $on ) {
			@file_put_contents( $file, '<?php $upgrading = ' . time() . ';' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		} else {
			@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Not while WordPress itself is replacing its files.
	 *
	 * @throws \RuntimeException If an update is running.
	 */
	private static function not_updating() {
		$file = Backup_Job::root() . '/.maintenance';
		clearstatcache( true, $file );
		if ( is_file( $file ) && time() - (int) filemtime( $file ) < 600 ) {
			throw new \RuntimeException( __( 'WordPress is being updated right now, or an update was cut off less than ten minutes ago. Please try again later.', 'bck-mcp' ) );
		}
	}

	/**
	 * With the wp-config.php of the backup the website must still reach this database.
	 *
	 * @param array $state State of the restore.
	 * @throws \RuntimeException If the file names another database or table prefix.
	 */
	private static function config_fits( $state ) {
		global $wpdb;
		$from = isset( $state['from_prefix'] ) ? (string) $state['from_prefix'] : '';
		$file = self::new_dir() . '/wp-config.php';
		$bad  = '' !== $from && $from !== (string) $wpdb->prefix;
		if ( ! is_file( $file ) ) {
			throw new \RuntimeException( __( 'The backup holds no wp-config.php. Keep the one of today.', 'bck-mcp' ) );
		}
		$text = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ) as $c ) {
			if ( preg_match( '/define\s*\(\s*[\'"]' . $c . '[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/', $text, $m ) && defined( $c ) && (string) constant( $c ) !== $m[1] ) {
				$bad = true;
			}
		}
		if ( preg_match( '/\$table_prefix\s*=\s*[\'"]([^\'"]*)[\'"]/', $text, $m ) && (string) $wpdb->prefix !== $m[1] ) {
			$bad = true;
		}
		if ( $bad ) {
			throw new \RuntimeException( __( 'The wp-config.php of the backup names another database or another table prefix. With it the website would not reach its database. Keep the one of today.', 'bck-mcp' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Database                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Run a statement and fail loudly.
	 *
	 * @param string $sql Statement.
	 * @throws \RuntimeException On a database error.
	 */
	private static function sql( $sql ) {
		global $wpdb;
		if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			/* translators: %s: error message of the database */
			throw new \RuntimeException( sprintf( __( 'Database error: %s', 'bck-mcp' ), (string) $wpdb->last_error ) );
		}
	}

	/**
	 * The statement that makes the tables change places.
	 *
	 * @param array  $names Table names without prefix.
	 * @param string $in    Prefix of the tables that come in.
	 * @param string $out   Prefix the tables of the website get.
	 * @param bool   $undo  false: only names the backup holds are touched. true: every name on
	 *                      the list leaves the website, also one that has no table to come back.
	 * @return string RENAME TABLE statement, '' if there is nothing to do.
	 * @throws \RuntimeException If a name does not fit or a target exists.
	 */
	private static function rename_sql( $names, $in, $out, $undo ) {
		global $wpdb;
		$live  = array_flip( self::tables( (string) $wpdb->prefix ) );
		$taken = array_flip( self::tables( $out ) );
		$have  = array_flip( self::tables( $in ) );
		$pairs = array();
		foreach ( $names as $name ) {
			$name = (string) $name;
			$mine = $wpdb->prefix . $name;
			$has  = isset( $have[ $in . $name ] );
			if ( ! $undo && ! $has ) {
				continue;
			}
			if ( isset( $live[ $mine ] ) ) {
				if ( isset( $taken[ $out . $name ] ) || strlen( $out . $name ) > 64 ) {
					/* translators: %s: table name */
					throw new \RuntimeException( sprintf( __( 'The table %s cannot be moved aside.', 'bck-mcp' ), $mine ) );
				}
				$pairs[] = Backup_Job::ident( $mine ) . ' TO ' . Backup_Job::ident( $out . $name );
			}
			if ( $has ) {
				$pairs[] = Backup_Job::ident( $in . $name ) . ' TO ' . Backup_Job::ident( $mine );
			}
		}
		return $pairs ? 'RENAME TABLE ' . implode( ', ', $pairs ) : '';
	}

	/**
	 * Make the tables change places. What counts afterwards is what is there: an answer can get
	 * lost although the statement went through, and it is never sent twice.
	 *
	 * @param string $sql  RENAME TABLE statement.
	 * @param string $gone Prefix under which no table may be left afterwards.
	 * @throws \RuntimeException If the tables did not change places.
	 */
	private static function swap( $sql, $gone ) {
		global $wpdb;
		$dbh  = $wpdb->dbh;
		$err  = '';
		$lost = false;
		try {
			if ( $dbh instanceof \mysqli ) {
				// Not for ever behind a request that still reads one of the tables.
				@mysqli_query( $dbh, 'SET SESSION lock_wait_timeout = 20' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.DB.RestrictedFunctions.mysql_mysqli_query
				if ( false === mysqli_query( $dbh, $sql ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
					$err  = (string) mysqli_error( $dbh ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error
					$lost = in_array( (int) mysqli_errno( $dbh ), array( 2006, 2013 ), true ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno
				}
			} elseif ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$err = (string) $wpdb->last_error;
			}
		} catch ( \Throwable $e ) {
			$err  = $e->getMessage();
			$lost = true;
		}
		if ( $lost ) {
			// The connection broke while the statement ran or waited. The server may still carry
			// it out. Its session keeps the lock until then: wait for the lock, then look.
			self::$locked = false;
			$free         = false;
			for ( $i = 0; $i < 40 && ! $free; $i++ ) {
				sleep( 1 );
				$free = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			if ( ! $free ) {
				throw new Restore_Undecided( __( 'It is not known yet whether the backup was put in: the database did not answer. Load the page again in a minute; it shows what is there.', 'bck-mcp' ) );
			}
			try {
				self::lock();
			} catch ( \Throwable $e ) {
				throw new Restore_Undecided( __( 'It is not known yet whether the backup was put in: the database did not answer. Load the page again in a minute; it shows what is there.', 'bck-mcp' ) );
			}
		}
		if ( self::tables( $gone ) ) {
			/* translators: %s: error message of the database */
			throw new \RuntimeException( sprintf( __( 'Database error: %s', 'bck-mcp' ), '' !== $err ? $err : 'RENAME TABLE' ) );
		}
	}

	/**
	 * Copy rows of the website's options into the prepared options table, replacing what the
	 * backup holds under these names.
	 *
	 * @param string $to    Prepared options table.
	 * @param string $where Condition on option_name (SQL, already safe).
	 */
	private static function copy_options( $to, $where ) {
		global $wpdb;
		self::sql( 'DELETE FROM ' . Backup_Job::ident( $to ) . ' WHERE ' . $where );
		self::sql( 'INSERT INTO ' . Backup_Job::ident( $to ) . ' (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM ' . Backup_Job::ident( $wpdb->options ) . ' WHERE ' . $where );
	}

	/**
	 * Give the prepared database what the website needs to go on after the tables changed
	 * places. Touches only tables under Restore_Job::prefix(). May run again for another try;
	 * what cannot be done twice is noted in the state.
	 *
	 * @param array $after    State of the restore as it shall read afterwards.
	 * @param bool  $settings Keep all settings of bck-mcp as they are today.
	 * @return array The state, with what was carried over noted.
	 * @throws \RuntimeException On a database error.
	 */
	private static function carry_over( $after, $settings ) {
		global $wpdb;
		$pre  = Restore_Job::prefix();
		$have = array_flip( self::tables( $pre ) );
		$opt  = $pre . 'options';
		if ( ! isset( $have[ $opt ] ) ) {
			throw new \RuntimeException( __( 'The backup holds no options table; it cannot be put in.', 'bck-mcp' ) );
		}

		// Settings of bck-mcp: all of today, or only what the restore itself needs to go on.
		if ( $settings ) {
			// Noted before it is done: from here on the backup's own settings are gone from the
			// prepared tables, and a later try must not offer them.
			$live = Restore_Job::state();
			if ( $live && ( ! isset( $live['carried'] ) || 'current' !== $live['carried'] ) ) {
				$live['carried'] = 'current';
				update_option( Restore_Job::OPTION, $live, false );
			}
			self::copy_options( $opt, $wpdb->prepare( 'option_name LIKE %s', $wpdb->esc_like( 'bck_mcp_' ) . '%' ) );
			$after['carried'] = 'current';
		} else {
			self::copy_options( $opt, "option_name IN ( '" . implode( "', '", array( OPTION_WORKDIR, Engine::OPTION_TOKEN, Engine::OPTION_JOB, Engine::OPTION_LOCK, Restore_Job::OPTION ) ) . "' )" );
			$after['carried'] = isset( $after['carried'] ) ? (string) $after['carried'] : 'backup';
		}
		// The address of the website stays the one it is reached at today.
		self::copy_options( $opt, "option_name IN ( 'siteurl', 'home' )" );

		// This plugin stays active, even if the backup is from before it was installed.
		$self = plugin_basename( BCK_MCP_DIR . 'bck-mcp.php' );
		$row  = $wpdb->get_var( 'SELECT option_value FROM ' . Backup_Job::ident( $opt ) . " WHERE option_name = 'active_plugins'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$list = is_string( $row ) ? maybe_unserialize( $row ) : array();
		$list = is_array( $list ) ? array_values( $list ) : array();
		if ( ! in_array( $self, $list, true ) ) {
			$list[] = $self;
			sort( $list );
			if ( null === $row ) {
				self::sql( $wpdb->prepare( 'INSERT INTO ' . Backup_Job::ident( $opt ) . " (option_name, option_value, autoload) VALUES ('active_plugins', %s, 'yes')", maybe_serialize( $list ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				self::sql( $wpdb->prepare( 'UPDATE ' . Backup_Job::ident( $opt ) . " SET option_value = %s WHERE option_name = 'active_plugins'", maybe_serialize( $list ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// A backup of a website with another table prefix names roles and rights after that
		// prefix. A second run changes nothing: names that already start with the prefix of this
		// website are left alone.
		$from = isset( $after['from_prefix'] ) ? (string) $after['from_prefix'] : '';
		if ( '' !== $from && $from !== (string) $wpdb->prefix ) {
			$roles = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Backup_Job::ident( $opt ) . ' WHERE option_name = %s', $wpdb->prefix . 'user_roles' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( ! (int) $roles ) {
				self::sql( $wpdb->prepare( 'UPDATE ' . Backup_Job::ident( $opt ) . ' SET option_name = %s WHERE option_name = %s', $wpdb->prefix . 'user_roles', $from . 'user_roles' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			if ( isset( $have[ $pre . 'usermeta' ] ) ) {
				self::sql( $wpdb->prepare( 'UPDATE ' . Backup_Job::ident( $pre . 'usermeta' ) . ' SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s AND meta_key NOT LIKE %s', $wpdb->prefix, strlen( $from ) + 1, $wpdb->esc_like( $from ) . '%', $wpdb->esc_like( (string) $wpdb->prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// Whoever started this stays signed in, if the backup knows the same user.
		$uid = get_current_user_id();
		if ( $uid && isset( $have[ $pre . 'users' ], $have[ $pre . 'usermeta' ] ) ) {
			$user  = wp_get_current_user();
			$known = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM ' . Backup_Job::ident( $pre . 'users' ) . ' WHERE ID = %d AND user_login = %s', $uid, (string) $user->user_login ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$token = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $uid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $known && is_string( $token ) && '' !== $token ) {
				self::sql( $wpdb->prepare( 'DELETE FROM ' . Backup_Job::ident( $pre . 'usermeta' ) . " WHERE user_id = %d AND meta_key = 'session_tokens'", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::sql( $wpdb->prepare( 'INSERT INTO ' . Backup_Job::ident( $pre . 'usermeta' ) . " (user_id, meta_key, meta_value) VALUES (%d, 'session_tokens', %s)", $uid, $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// Last, the state of the restore as it reads once the backup is in.
		self::sql( $wpdb->prepare( 'DELETE FROM ' . Backup_Job::ident( $opt ) . ' WHERE option_name = %s', Restore_Job::OPTION ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		self::sql( $wpdb->prepare( 'INSERT INTO ' . Backup_Job::ident( $opt ) . " (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Restore_Job::OPTION, maybe_serialize( $after ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $after;
	}

	/**
	 * After the two changed places: no cached option or compiled script of the other state.
	 */
	private static function refresh() {
		wp_cache_flush();
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * After the two changed places: what now lies in the working folder gets the waiting names
	 * for its .htaccess files, and the size of the old state is noted. What does not finish in
	 * time is finished by settle() when the page is shown.
	 *
	 * @param array $state State of the restore, with 'neutral' => false.
	 */
	private static function tidy( $state ) {
		$bytes = 0;
		$other = 0;
		if ( self::htaccess( self::old_dir(), false, 60, $bytes ) && self::htaccess( self::new_dir(), false, 30, $other ) ) {
			$state['neutral'] = true;
			if ( 'switched' === $state['state'] ) {
				$state['old_bytes'] = $bytes;
			}
			update_option( Restore_Job::OPTION, $state, false );
		}
	}

	/* ------------------------------------------------------------------ */
	/* The three actions                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Put the prepared backup in.
	 *
	 * @param bool $settings Keep the settings of bck-mcp as they are today (else those of the backup).
	 * @param bool $config   Keep wp-config.php as it is today (else the one of the backup).
	 * @throws \RuntimeException If it cannot be done; the website is then as it was.
	 */
	public static function apply( $settings, $config ) {
		self::lock();
		try {
			if ( ! self::recover() ) {
				throw new \RuntimeException( __( 'An earlier try was cut off and could not be taken back completely. Nothing more is changed here.', 'bck-mcp' ) );
			}
			self::apply_locked( (bool) $settings, (bool) $config );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Put the prepared backup in; the caller holds the lock.
	 *
	 * @param bool $settings Keep the settings of bck-mcp as they are today.
	 * @param bool $config   Keep wp-config.php as it is today.
	 * @throws \RuntimeException If it cannot be done.
	 */
	private static function apply_locked( $settings, $config ) {
		$state = Restore_Job::state();
		if ( ! $state || 'ready' !== $state['state'] ) {
			throw new \RuntimeException( __( 'No backup is prepared.', 'bck-mcp' ) );
		}
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running. Please wait until it has finished.', 'bck-mcp' ) );
		}
		if ( self::old_exists() ) {
			throw new \RuntimeException( __( 'The state from before the last backup that was put in is still there. Delete it first, or undo putting that backup in.', 'bck-mcp' ) );
		}
		self::not_updating();
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		ignore_user_abort( true );
		$scope = (string) $state['scope'];
		$files = 'db' !== $scope;
		$db    = 'files' !== $scope;
		$pre   = Restore_Job::prefix();

		$names = array();
		foreach ( $db ? self::tables( $pre ) : array() as $t ) {
			$names[] = substr( $t, strlen( $pre ) );
		}
		if ( $db && ! $names ) {
			throw new \RuntimeException( __( 'The tables of the prepared backup are gone. Discard it and prepare it again.', 'bck-mcp' ) );
		}
		if ( $files && ! self::filled( self::new_dir() ) ) {
			throw new \RuntimeException( __( 'The unpacked files of the prepared backup are gone. Discard it and prepare it again.', 'bck-mcp' ) );
		}
		if ( $db && ! $settings && isset( $state['carried'] ) && 'current' === $state['carried'] ) {
			throw new \RuntimeException( __( 'In an earlier try the settings of bck-mcp in this prepared backup were already replaced by those of today. To take those of the backup, discard it and prepare it again.', 'bck-mcp' ) );
		}
		if ( $files && ! $config ) {
			self::config_fits( $state );
		}
		$keep = $files ? self::kept( $config ) : array();

		$after = array_merge(
			$state,
			array(
				'state'         => 'switched',
				'switched'      => time(),
				'keep_settings' => $settings,
				'keep_config'   => $config,
				'names'         => $names,
				'kept'          => array_keys( $keep ),
				'old_bytes'     => 0,
				'neutral'       => false,
			)
		);
		$back  = $state;

		$moves = array();
		if ( $files ) {
			$bytes = 0;
			if ( ! self::htaccess( self::new_dir(), true, 60, $bytes ) ) {
				$back['neutral'] = false;
				update_option( Restore_Job::OPTION, $back, false );
				self::tidy( $back );
				throw new \RuntimeException( __( 'Getting the unpacked files ready took too long. Nothing was changed; please try again.', 'bck-mcp' ) );
			}
			self::plan( '', Backup_Job::root(), self::new_dir(), self::old_dir(), $keep, $moves );
		}
		try {
			$rename = '';
			if ( $db ) {
				$after = self::carry_over( $after, $settings );
				if ( isset( $after['carried'] ) ) {
					$back['carried'] = $after['carried'];
				}
				$rename = self::rename_sql( $names, $pre, self::old_prefix(), false );
				if ( '' === $rename ) {
					throw new \RuntimeException( __( 'The tables of the prepared backup are gone. Discard it and prepare it again.', 'bck-mcp' ) );
				}
			}
			// Nothing may lie where the files of the website go.
			$work = Workdir::path() . '/restore/';
			foreach ( $moves as $mv ) {
				if ( 0 === strpos( (string) $mv[1], $work ) && ( file_exists( $mv[1] ) || is_link( $mv[1] ) ) ) {
					/* translators: %s: path of a file or folder */
					throw new \RuntimeException( sprintf( __( '%s cannot be moved.', 'bck-mcp' ), $mv[0] ) );
				}
			}
			self::hold();
			self::journal_write(
				array(
					'dir'    => 'apply',
					'moves'  => $moves,
					'db'     => $db,
					'done'   => $after,
					'undone' => $back,
				)
			);
			// Noted in the tables of the website as well: they are the old state in a moment,
			// and undo() reads the choices from there.
			update_option( Restore_Job::OPTION, $after, false );
			self::maintenance( true );
			foreach ( $moves as $mv ) {
				self::move( $mv[0], $mv[1] );
			}
			if ( '' !== $rename ) {
				self::hold();
				self::swap( $rename, $pre );
			}
		} catch ( Restore_Undecided $e ) {
			// Journal and maintenance notice stay: recover() decides when the database answers.
			if ( ! is_file( self::journal_file() ) ) {
				// Nothing had started yet; only the names of the .htaccess files need care.
				$back['neutral'] = false;
				update_option( Restore_Job::OPTION, $back, false );
			}
			throw new \RuntimeException( $e->getMessage() );
		} catch ( \Throwable $e ) {
			$clean = self::rollback( $moves );
			self::refresh();
			self::maintenance( false );
			if ( ! $clean ) {
				// The journal stays: recover() tries again when the page is shown.
				/* translators: %s: error message */
				throw new \RuntimeException( sprintf( __( 'The backup was not put in. Not everything has been taken back yet, though: %s Load the page again; it goes on tidying up.', 'bck-mcp' ), $e->getMessage() ) );
			}
			$back['neutral'] = false;
			update_option( Restore_Job::OPTION, $back, false );
			self::prune( self::old_dir() );
			@unlink( self::journal_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			self::tidy( $back );
			/* translators: %s: error message */
			throw new \RuntimeException( sprintf( __( 'The backup was not put in. The website is unchanged: %s', 'bck-mcp' ), $e->getMessage() ) );
		}
		self::refresh();
		self::maintenance( false );
		update_option( Restore_Job::OPTION, $after, false );
		@unlink( self::journal_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		self::tidy( $after );
	}

	/**
	 * Undo putting the backup in: the website is back as it was right before, and the backup
	 * lies prepared next to it again.
	 *
	 * @throws \RuntimeException If it cannot be done; the website then stays on the backup.
	 */
	public static function undo() {
		self::lock();
		try {
			if ( ! self::recover() ) {
				throw new \RuntimeException( __( 'An earlier try was cut off and could not be taken back completely. Nothing more is changed here.', 'bck-mcp' ) );
			}
			self::undo_locked();
		} finally {
			self::unlock();
		}
	}

	/**
	 * Undo putting the backup in; the caller holds the lock.
	 *
	 * @throws \RuntimeException If it cannot be done.
	 */
	private static function undo_locked() {
		$state = Restore_Job::state();
		if ( ! self::old_exists() || ! $state ) {
			throw new \RuntimeException( __( 'There is no state from before a backup that was put in.', 'bck-mcp' ) );
		}
		if ( 'deleting' === $state['state'] ) {
			throw new \RuntimeException( __( 'The old state is being deleted. It can no longer be brought back.', 'bck-mcp' ) );
		}
		if ( Engine::running() ) {
			throw new \RuntimeException( __( 'A backup or check is already running. Please wait until it has finished.', 'bck-mcp' ) );
		}
		self::not_updating();
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		ignore_user_abort( true );
		$scope = isset( $state['scope'] ) ? (string) $state['scope'] : 'all';
		$files = 'db' !== $scope;
		$db    = 'files' !== $scope;
		$names = isset( $state['names'] ) && is_array( $state['names'] ) ? $state['names'] : array();
		if ( $db && ! $names ) {
			// The note is missing: the tables of the old state say which ones changed places.
			foreach ( self::tables( self::old_prefix() ) as $t ) {
				$names[] = substr( $t, strlen( self::old_prefix() ) );
			}
		}
		// The same paths stay as when the backup was put in.
		$keep = isset( $state['kept'] ) && is_array( $state['kept'] )
			? array_fill_keys( array_map( 'strval', $state['kept'] ), true )
			: self::kept( ! isset( $state['keep_config'] ) || ! empty( $state['keep_config'] ) );
		// A WordPress that was put into a folder of this one since then stays as well.
		$names_here = @scandir( Backup_Job::root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( is_array( $names_here ) ? $names_here : array() as $n ) {
			$dir = Backup_Job::root() . '/' . $n;
			if ( '.' !== $n && '..' !== $n && ! isset( $keep[ $n ] ) && is_dir( $dir ) && ( is_file( $dir . '/wp-config.php' ) || is_file( $dir . '/wp-load.php' ) ) && ! file_exists( self::old_dir() . '/' . $n ) ) {
				$keep[ (string) $n ] = true;
			}
		}

		$before = array_merge( $state, array( 'state' => 'ready', 'neutral' => false ) );
		unset( $before['switched'], $before['names'], $before['kept'], $before['old_bytes'], $before['keep_settings'], $before['keep_config'] );

		$moves = array();
		if ( $files ) {
			$bytes = 0;
			if ( ! self::htaccess( self::old_dir(), true, 60, $bytes ) ) {
				$state['neutral'] = false;
				update_option( Restore_Job::OPTION, $state, false );
				self::tidy( $state );
				throw new \RuntimeException( __( 'Getting the files of the old state ready took too long. Nothing was changed; please try again.', 'bck-mcp' ) );
			}
			self::plan( '', Backup_Job::root(), self::old_dir(), self::new_dir(), $keep, $moves );
		}
		try {
			$rename = $db ? self::rename_sql( $names, self::old_prefix(), Restore_Job::prefix(), true ) : '';
			if ( $db && ( '' === $rename || ! self::tables( self::old_prefix() ) ) ) {
				throw new \RuntimeException( __( 'The tables of the old state are gone.', 'bck-mcp' ) );
			}
			$work = Workdir::path() . '/restore/';
			foreach ( $moves as $mv ) {
				if ( 0 === strpos( (string) $mv[1], $work ) && ( file_exists( $mv[1] ) || is_link( $mv[1] ) ) ) {
					/* translators: %s: path of a file or folder */
					throw new \RuntimeException( sprintf( __( '%s cannot be moved.', 'bck-mcp' ), $mv[0] ) );
				}
			}
			self::hold();
			self::journal_write(
				array(
					'dir'    => 'undo',
					'moves'  => $moves,
					'db'     => $db,
					'done'   => $before,
					'undone' => $state,
				)
			);
			self::maintenance( true );
			foreach ( $moves as $mv ) {
				self::move( $mv[0], $mv[1] );
			}
			if ( '' !== $rename ) {
				self::hold();
				self::swap( $rename, self::old_prefix() );
			}
		} catch ( Restore_Undecided $e ) {
			if ( ! is_file( self::journal_file() ) ) {
				$state['neutral'] = false;
				update_option( Restore_Job::OPTION, $state, false );
			}
			throw new \RuntimeException( $e->getMessage() );
		} catch ( \Throwable $e ) {
			$clean = self::rollback( $moves );
			self::refresh();
			self::maintenance( false );
			if ( ! $clean ) {
				/* translators: %s: error message */
				throw new \RuntimeException( sprintf( __( 'Putting the backup in was not undone. Not everything has been taken back yet, though: %s Load the page again; it goes on tidying up.', 'bck-mcp' ), $e->getMessage() ) );
			}
			$state['neutral'] = false;
			update_option( Restore_Job::OPTION, $state, false );
			@unlink( self::journal_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			self::tidy( $state );
			/* translators: %s: error message */
			throw new \RuntimeException( sprintf( __( 'Putting the backup in was not undone. The website is unchanged: %s', 'bck-mcp' ), $e->getMessage() ) );
		}
		self::refresh();
		self::maintenance( false );
		update_option( Restore_Job::OPTION, $before, false );
		self::prune( self::old_dir() );
		@unlink( self::journal_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		self::tidy( $before );
	}

	/**
	 * Delete the old state for good: its tables and its files, and what is left of the unpacked
	 * backup. After this, putting the backup in cannot be undone.
	 *
	 * @throws \RuntimeException While a job runs, or when removing the files takes too long.
	 */
	public static function delete_old() {
		global $wpdb;
		self::lock();
		try {
			if ( ! self::recover() ) {
				throw new \RuntimeException( __( 'An earlier try was cut off and could not be taken back completely. Nothing more is changed here.', 'bck-mcp' ) );
			}
			if ( Engine::running() ) {
				throw new \RuntimeException( __( 'A backup or check is already running. Please wait until it has finished.', 'bck-mcp' ) );
			}
			$state = Restore_Job::state();
			$known = $state && in_array( $state['state'], array( 'switched', 'deleting' ), true );
			if ( ! $known && ! self::old_exists() ) {
				throw new \RuntimeException( __( 'There is no state from before a backup that was put in.', 'bck-mcp' ) );
			}
			if ( $state && 'switched' === $state['state'] && isset( $state['scope'] ) && 'files' !== $state['scope'] && self::tables( Restore_Job::prefix() ) ) {
				// Tables of the backup still wait under their own prefix: it is not in completely.
				throw new \RuntimeException( __( 'An earlier try was cut off and could not be taken back completely. Nothing more is changed here.', 'bck-mcp' ) );
			}
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			// First the note: from here on there is no way back, also if this request ends early.
			$state          = is_array( $state ) ? $state : array();
			$state['state'] = 'deleting';
			update_option( Restore_Job::OPTION, $state, false );

			$old = self::tables( self::old_prefix() );
			if ( $old ) {
				$wpdb->query( 'SET foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'DROP TABLE IF EXISTS ' . implode( ', ', array_map( array( Backup_Job::class, 'ident' ), $old ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$wpdb->query( 'SET foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			if ( self::tables( self::old_prefix() ) || ! Restore_Job::remove_tree( Workdir::path() . '/restore', 60 ) ) {
				throw new \RuntimeException( __( 'Removing the old state takes longer. Please click “Delete” once more.', 'bck-mcp' ) );
			}
			delete_option( Restore_Job::OPTION );
		} finally {
			self::unlock();
		}
	}
}

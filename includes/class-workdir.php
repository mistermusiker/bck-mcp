<?php
/**
 * Private working folder, protected against web access.
 *
 * Location: wp-content/bck-mcp-<random>/ (inside uploads only if wp-content is not writable).
 * The random part keeps the folder unguessable on servers that ignore .htaccess. Inside:
 * README.txt, backups/ (finished backups only), in-progress/ (the backup being made) and
 * diagnostics/ (test files, emptied by every test).
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Working folder for backups and test files.
 */
class Workdir {

	/**
	 * Name pattern of the folder.
	 *
	 * @var string
	 */
	const NAME_RE = '/^bck-mcp-[a-f0-9]{16}$/';

	/**
	 * Version of README.txt; a higher number rewrites the file.
	 *
	 * @var int
	 */
	const README_VERSION = 4;

	/**
	 * Folder name, random per installation, e.g. bck-mcp-3f9c0a1b2c3d4e5f.
	 *
	 * @return string
	 */
	public static function name() {
		$name = get_option( OPTION_WORKDIR );
		if ( ! is_string( $name ) || ! preg_match( self::NAME_RE, $name ) ) {
			$name = 'bck-mcp-' . bin2hex( random_bytes( 8 ) );
			update_option( OPTION_WORKDIR, $name, false );
		}
		return $name;
	}

	/**
	 * Uploads folder without trailing slash.
	 *
	 * @return string
	 */
	public static function uploads_dir() {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( $uploads['basedir'] );
	}

	/**
	 * Folder that holds the working folder: wp-content, or uploads if wp-content is not writable.
	 * An existing working folder stays where it is.
	 *
	 * @return string
	 */
	public static function parent() {
		$name    = self::name();
		$content = untrailingslashit( WP_CONTENT_DIR );
		if ( is_dir( $content . '/' . $name ) ) {
			return $content;
		}
		if ( is_dir( self::uploads_dir() . '/' . $name ) ) {
			return self::uploads_dir();
		}
		return wp_is_writable( $content ) ? $content : self::uploads_dir();
	}

	/**
	 * Absolute path of the working folder, created and protected on first use.
	 *
	 * @return string Path without trailing slash, or '' if it cannot be created.
	 */
	public static function path() {
		$path = self::parent() . '/' . self::name();
		if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			return '';
		}
		self::protect( $path );
		return $path;
	}

	/**
	 * Path for display, relative to the WordPress folder, e.g. wp-content/bck-mcp-3f9c….
	 *
	 * @return string
	 */
	public static function label() {
		$path = self::parent() . '/' . self::name();
		$root = untrailingslashit( ABSPATH );
		return 0 === strpos( $path, $root . '/' ) ? substr( $path, strlen( $root ) + 1 ) : $path;
	}

	/**
	 * Public URL of the working folder (only used to check that access is blocked).
	 *
	 * @return string
	 */
	public static function url() {
		if ( untrailingslashit( WP_CONTENT_DIR ) === self::parent() ) {
			return trailingslashit( content_url() ) . self::name();
		}
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['baseurl'] ) . self::name();
	}

	/**
	 * Subfolder of the working folder, created on demand.
	 *
	 * @param string $sub Subfolder name (backups, in-progress, diagnostics).
	 * @return string Path or '' on failure.
	 */
	public static function sub( $sub ) {
		$base = self::path();
		if ( '' === $base ) {
			return '';
		}
		$path = $base . '/' . $sub;
		if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * Delete all files directly inside a folder (no recursion).
	 *
	 * @param string $dir Folder.
	 */
	public static function clear_dir( $dir ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$h = opendir( $dir );
		if ( ! $h ) {
			return;
		}
		while ( false !== ( $entry = readdir( $h ) ) ) {
			$file = $dir . '/' . $entry;
			if ( '.' !== $entry && '..' !== $entry && is_file( $file ) ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		closedir( $h );
	}

	/**
	 * Delete the files of a folder and of its direct subfolders, and the subfolders themselves.
	 * Used for in-progress/, which holds at most one backup folder with files only.
	 *
	 * @param string $dir Folder.
	 */
	public static function clear_tree( $dir ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$subs = glob( $dir . '/*', GLOB_ONLYDIR );
		foreach ( is_array( $subs ) ? $subs : array() as $sub ) {
			self::clear_dir( $sub );
			@rmdir( $sub ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		self::clear_dir( $dir );
	}

	/**
	 * Remove test files (used on deactivation).
	 */
	public static function clean() {
		$name = get_option( OPTION_WORKDIR );
		if ( ! is_string( $name ) || ! preg_match( self::NAME_RE, $name ) ) {
			return;
		}
		self::clear_dir( self::parent() . '/' . $name . '/diagnostics' );
	}

	/**
	 * Block web access with .htaccess and an empty index.php, explain the folder in README.txt.
	 *
	 * @param string $path Folder.
	 */
	private static function protect( $path ) {
		$htaccess = $path . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$htaccess,
				"# bck-mcp: no access from outside\n" .
				"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" .
				"<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
			);
		}
		if ( ! file_exists( $path . '/index.php' ) ) {
			file_put_contents( $path . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$readme = $path . '/README.txt';
		$mark   = 'bck-mcp README ' . self::README_VERSION;
		if ( ! is_file( $readme ) || false === strpos( (string) file_get_contents( $readme, false, null, 0, 200 ), $mark ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			file_put_contents( $readme, self::readme_text( $mark ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Text of README.txt.
	 *
	 * @param string $mark First line with the version.
	 * @return string
	 */
	private static function readme_text( $mark ) {
		return $mark . "\n"
			. "================\n\n"
			. "Working folder of the WordPress plugin bck-mcp (encrypted backups to Google Drive).\n"
			. "The number in the folder name is random, so nobody can guess the folder from outside.\n"
			. "The file .htaccess blocks access over the web.\n\n"
			. "backups/      Finished backups, one folder per backup, for example\n"
			. "              2026-11-22-01-00-full-backup (full backup) or\n"
			. "              2026-11-23-01-00-daily-backup (daily backup with the changes since the\n"
			. "              full backup). Only the current week stays on the server; older backups\n"
			. "              are kept in Google Drive only.\n"
			. "in-progress/  The backup being made right now. It moves to backups/ when it is\n"
			. "              finished.\n"
			. "diagnostics/  Test files of the \"Diagnostics\" page. Every test cleans up afterwards.\n"
			. "restore/      A backup prepared on the page \"Restore\": its unpacked files in files/.\n"
			. "              These are plain files of the site, not encrypted. \"Discard\" on that\n"
			. "              page removes the folder.\n\n"
			. "In a backup folder:\n"
			. "  header.json      Kind, date, checksums of all parts, fingerprint of the key and\n"
			. "                   the sealed data key. Only this file makes a backup valid.\n"
			. "  manifest.bck     List of all backed-up files; for a daily backup also the deleted ones.\n"
			. "  database.bck     The whole database.\n"
			. "  files-0001.bck   The files of the site in parts of 32 MB.\n"
			. "  run.json         Duration and notes of the run (server only).\n"
			. "  drive.json       Upload state for Google Drive (server only).\n"
			. "  file-list.jsonl  Full backup only: the file list the daily backups compare with.\n\n"
			. "All .bck files are encrypted. Only the private key line (it starts with bck_priv_)\n"
			. "opens them, and only the owner holds it. The site never stores it. Download and test\n"
			. "decryption are in the WordPress admin under bck-mcp.\n";
	}
}

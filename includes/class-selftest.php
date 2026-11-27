<?php
/**
 * Self-test, phase 0: environment checks and throughput measurement.
 *
 * Nothing here backs anything up. Test files live in the protected working folder and are
 * deleted right after each measurement. The throughput test packs program files only (no
 * uploads, no wp-config.php) and encrypts them with a throwaway key.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Environment checks and throughput measurement.
 */
class Selftest {

	const MB        = 1048576;
	const PART_SIZE = 33554432; // 32 MB, the planned part size.

	/* ------------------------------------------------------------------ */
	/* Result storage                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * One result row.
	 *
	 * @param string $label  Label.
	 * @param string $value  Measured value.
	 * @param string $status ok | warn | bad | info.
	 * @param string $note   Explanation.
	 * @return array
	 */
	public static function row( $label, $value, $status = 'info', $note = '' ) {
		return array(
			'label'  => (string) $label,
			'value'  => (string) $value,
			'status' => (string) $status,
			'note'   => (string) $note,
		);
	}

	/**
	 * Store the rows of one test.
	 *
	 * @param string $key  Test key.
	 * @param array  $rows Rows.
	 */
	public static function save( $key, $rows ) {
		$all = get_option( OPTION_RESULTS, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all[ $key ] = array(
			'time' => time(),
			'rows' => $rows,
		);
		update_option( OPTION_RESULTS, $all, false );
	}

	/**
	 * Load the stored result of one test.
	 *
	 * @param string $key Test key.
	 * @return array|null array( 'time' => int, 'rows' => array ) or null.
	 */
	public static function load( $key ) {
		$all = get_option( OPTION_RESULTS, array() );
		return ( is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) ? $all[ $key ] : null;
	}

	/**
	 * Plain-text report of all stored results, for passing on to Claude.
	 *
	 * @return string
	 */
	public static function report_text() {
		$titles = array(
			'environment' => __( 'Environment', 'bck-mcp' ),
			'throughput'  => __( 'Packing and encryption', 'bck-mcp' ),
			'limit'       => __( 'CPU time limit', 'bck-mcp' ),
			'chain'       => __( 'Loopback', 'bck-mcp' ),
			'cronjob'     => __( 'Plugin cron job', 'bck-mcp' ),
		);
		$labels = array(
			'ok'   => _x( 'ok', 'report status', 'bck-mcp' ),
			'warn' => _x( 'check', 'report status', 'bck-mcp' ),
			'bad'  => _x( 'problem', 'report status', 'bck-mcp' ),
			'info' => _x( 'info', 'report status', 'bck-mcp' ),
		);
		$format = _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' );
		/* translators: 1: plugin version, 2: address of the site, 3: date and time */
		$out = sprintf( __( 'bck-mcp %1$s · Self-test · %2$s · %3$s', 'bck-mcp' ), VERSION, home_url(), wp_date( $format ) ) . "\n";
		foreach ( $titles as $key => $title ) {
			$res = self::load( $key );
			$out .= "\n== " . $title;
			if ( ! $res ) {
				$out .= ' ' . __( '(not checked yet)', 'bck-mcp' ) . "\n";
				continue;
			}
			$out .= ' (' . wp_date( $format, (int) $res['time'] ) . ")\n";
			foreach ( (array) $res['rows'] as $r ) {
				$status = isset( $labels[ $r['status'] ] ) ? $labels[ $r['status'] ] : $r['status'];
				$out   .= '- ' . $r['label'] . ': ' . $r['value'] . ' [' . $status . ']';
				if ( '' !== $r['note'] ) {
					$out .= ' ' . $r['note'];
				}
				$out .= "\n";
			}
		}
		$out .= "\n== " . __( 'Cron job and WP-Cron (now)', 'bck-mcp' ) . "\n";
		foreach ( Probes::tick_rows() as $r ) {
			$out .= '- ' . $r['label'] . ': ' . $r['value'] . "\n";
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * CPU time of this process in seconds (user + system), or null if unknown.
	 *
	 * @return float|null
	 */
	public static function cpu() {
		if ( ! function_exists( 'getrusage' ) ) {
			return null;
		}
		$u = getrusage();
		if ( ! is_array( $u ) || ! isset( $u['ru_utime.tv_sec'] ) ) {
			return null;
		}
		return $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6;
	}

	/**
	 * Bytes as GB, MB, KB or B, the number in the format of the site language. Small files
	 * (header, run log) would otherwise show as "0.0 MB".
	 *
	 * @param float $bytes Bytes.
	 * @return string
	 */
	public static function size( $bytes ) {
		if ( $bytes >= 1024 * self::MB ) {
			return number_format_i18n( $bytes / ( 1024 * self::MB ), 2 ) . ' GB';
		}
		if ( $bytes >= self::MB ) {
			return number_format_i18n( $bytes / self::MB, 1 ) . ' MB';
		}
		if ( $bytes >= 1024 ) {
			return number_format_i18n( $bytes / 1024, 1 ) . ' KB';
		}
		return number_format_i18n( max( 0, (int) $bytes ) ) . ' B';
	}

	/**
	 * Throughput as MB/s.
	 *
	 * @param float $bytes   Bytes.
	 * @param float $seconds Seconds.
	 * @return string
	 */
	public static function rate( $bytes, $seconds ) {
		if ( $seconds <= 0 ) {
			return '-';
		}
		return number_format_i18n( $bytes / self::MB / $seconds, 1 ) . ' MB/s';
	}

	/**
	 * Seconds with one decimal.
	 *
	 * @param float $s Seconds.
	 * @return string
	 */
	public static function secs( $s ) {
		return number_format_i18n( $s, 1 ) . ' s';
	}

	/**
	 * Wall and CPU time of a measured section.
	 *
	 * @param float      $wall Wall seconds.
	 * @param float|null $cpu  CPU seconds.
	 * @return string
	 */
	private static function times( $wall, $cpu ) {
		if ( null === $cpu ) {
			/* translators: %s: seconds, e.g. 3.2 s */
			return sprintf( __( '%s clock time', 'bck-mcp' ), self::secs( $wall ) );
		}
		/* translators: 1: seconds of clock time, e.g. 3.2 s, 2: seconds of CPU time, e.g. 2.9 s */
		return sprintf( __( '%1$s clock time, %2$s CPU time', 'bck-mcp' ), self::secs( $wall ), self::secs( $cpu ) );
	}

	/**
	 * CPU seconds since $start, or null.
	 *
	 * @param float|null $start CPU time at start.
	 * @return float|null
	 */
	private static function cpu_since( $start ) {
		$now = self::cpu();
		return ( null === $now || null === $start ) ? null : max( 0, $now - $start );
	}

	/**
	 * Functions blocked by disable_functions.
	 *
	 * @return array
	 */
	private static function disabled_functions() {
		$list = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return array_values( array_filter( $list ) );
	}

	/* ------------------------------------------------------------------ */
	/* Test 1: environment                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Environment checks.
	 *
	 * @return array Rows.
	 */
	public static function environment() {
		global $wp_version;
		$rows     = array();
		$disabled = self::disabled_functions();

		$rows[] = self::row(
			'PHP',
			PHP_VERSION . ' (' . PHP_SAPI . ')',
			version_compare( PHP_VERSION, '7.4', '>=' ) ? 'ok' : 'bad',
			version_compare( PHP_VERSION, '7.4', '>=' ) ? '' : __( 'PHP 7.4 or newer is needed.', 'bck-mcp' )
		);
		$rows[] = self::row( 'WordPress', $wp_version, 'info' );
		if ( isset( $_SERVER['SERVER_SOFTWARE'] ) ) {
			$rows[] = self::row( __( 'Web server', 'bck-mcp' ), sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ), 'info' );
		}

		$rows = array_merge( $rows, self::sodium_rows() );

		$zlib   = function_exists( 'gzopen' ) && function_exists( 'deflate_init' );
		$rows[] = self::row( __( 'zlib (packing the database)', 'bck-mcp' ), $zlib ? _x( 'available', 'test value', 'bck-mcp' ) : _x( 'missing', 'test value', 'bck-mcp' ), $zlib ? 'ok' : 'bad' );

		$sha    = in_array( 'sha256', hash_algos(), true ) && function_exists( 'hash_init' );
		$rows[] = self::row( __( 'SHA-256 (checksums)', 'bck-mcp' ), $sha ? _x( 'available', 'test value', 'bck-mcp' ) : _x( 'missing', 'test value', 'bck-mcp' ), $sha ? 'ok' : 'bad' );

		if ( function_exists( 'curl_version' ) ) {
			$cv     = curl_version();
			$rows[] = self::row( 'cURL', $cv['version'] . ', ' . $cv['ssl_version'], 'ok' );
		} else {
			$rows[] = self::row( 'cURL', _x( 'missing', 'test value', 'bck-mcp' ), 'warn', __( 'WordPress falls back to a slower way.', 'bck-mcp' ) );
		}

		$rows[] = self::row( 'max_execution_time', (string) ini_get( 'max_execution_time' ) . ' s', 'info', __( 'The PHP limit for each request. The test "CPU time limit" shows the real limit.', 'bck-mcp' ) );

		$stl    = function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', $disabled, true );
		$rows[] = self::row( 'set_time_limit', $stl ? _x( 'allowed', 'test value', 'bck-mcp' ) : _x( 'blocked', 'test value', 'bck-mcp' ), $stl ? 'ok' : 'warn', $stl ? '' : __( 'The PHP limit cannot be extended.', 'bck-mcp' ) );

		$rusage = function_exists( 'getrusage' ) && ! in_array( 'getrusage', $disabled, true );
		$rows[] = self::row( 'getrusage', $rusage ? _x( 'allowed', 'test value', 'bck-mcp' ) : _x( 'blocked', 'test value', 'bck-mcp' ), $rusage ? 'ok' : 'warn', $rusage ? __( 'CPU time can be measured.', 'bck-mcp' ) : __( 'CPU time cannot be measured, only clock time.', 'bck-mcp' ) );

		$memory = (string) ini_get( 'memory_limit' );
		$bytes  = wp_convert_hr_to_bytes( $memory );
		$rows[] = self::row( 'memory_limit', $memory, ( $bytes < 0 || $bytes >= 128 * self::MB ) ? 'ok' : 'warn', ( $bytes < 0 || $bytes >= 128 * self::MB ) ? '' : __( 'Less than 128 MB.', 'bck-mcp' ) );

		$rows[] = self::row( 'fastcgi_finish_request', function_exists( 'fastcgi_finish_request' ) ? _x( 'available', 'test value', 'bck-mcp' ) : _x( 'missing', 'test value', 'bck-mcp' ), 'info', __( 'With it a request can answer and keep working in the background.', 'bck-mcp' ) );

		$relevant = array_intersect( $disabled, array( 'set_time_limit', 'ignore_user_abort', 'getrusage', 'disk_free_space', 'fastcgi_finish_request', 'proc_open', 'exec', 'shell_exec', 'popen' ) );
		$rows[]   = self::row( __( 'Blocked functions', 'bck-mcp' ), $relevant ? implode( ', ', $relevant ) : __( 'none of the important ones', 'bck-mcp' ), 'info' );

		$obd    = (string) ini_get( 'open_basedir' );
		$rows[] = self::row( 'open_basedir', '' === $obd ? _x( 'not set', 'test value', 'bck-mcp' ) : _x( 'set', 'test value', 'bck-mcp' ), 'info' );

		$rows = array_merge( $rows, self::workdir_rows() );

		// Google reachability: without sign-in the Drive API answers 401, which proves the connection works.
		$t0  = microtime( true );
		$res = wp_remote_get( 'https://www.googleapis.com/drive/v3/about?fields=user', array( 'timeout' => 15 ) );
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message */
			$rows[] = self::row( __( 'Google Drive reachable', 'bck-mcp' ), sprintf( __( 'no: %s', 'bck-mcp' ), $res->get_error_message() ), 'bad', __( 'Without a connection to Google the plugin cannot upload.', 'bck-mcp' ) );
		} else {
			$code   = (int) wp_remote_retrieve_response_code( $res );
			$ok     = $code >= 200 && $code < 500;
			$rows[] = self::row(
				__( 'Google Drive reachable', 'bck-mcp' ),
				/* translators: 1: HTTP status code, 2: milliseconds */
				sprintf( __( 'HTTP %1$s in %2$s ms', 'bck-mcp' ), $code, number_format_i18n( $ms ) ),
				$ok ? 'ok' : 'warn',
				401 === $code ? __( 'Answer without sign-in, as expected.', 'bck-mcp' ) : ''
			);
		}

		// The gateways that hold the app secret: one is enough, the other is the reserve.
		$ready = 0;
		$gws   = Google::gateways();
		foreach ( $gws as $g ) {
			$st     = Google::gateway_status( $g );
			$ready += $st['ok'] ? 1 : 0;
			$rows[] = self::row(
				/* translators: %s: host name of the sign-in service */
				sprintf( __( 'Sign-in service %s', 'bck-mcp' ), Google::gateway_host( $g ) ),
				/* translators: %s: milliseconds */
				$st['ok'] ? sprintf( __( 'ready, %s ms', 'bck-mcp' ), number_format_i18n( (int) $st['ms'] ) ) : $st['text'],
				$st['ok'] ? 'ok' : 'warn',
				$st['ok'] ? '' : __( 'As long as another sign-in service answers, everything keeps working.', 'bck-mcp' )
			);
		}
		if ( $gws && 0 === $ready ) {
			$rows[] = self::row( __( 'Sign-in service', 'bck-mcp' ), __( 'none ready', 'bck-mcp' ), 'bad', __( 'Without a sign-in service the site cannot connect to Google or renew its access. The backups then wait on the server.', 'bck-mcp' ) );
		}

		// WP-Cron.
		$wp_cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$rows[]      = self::row( 'WP-Cron', $wp_cron_off ? __( 'switched off (DISABLE_WP_CRON)', 'bck-mcp' ) : _x( 'switched on', 'test value', 'bck-mcp' ), 'info', $wp_cron_off ? __( 'Then a real cron job has to start WP-Cron.', 'bck-mcp' ) : '' );
		$crons       = _get_cron_array();
		$late        = 0;
		if ( is_array( $crons ) ) {
			foreach ( $crons as $ts => $hooks ) {
				if ( (int) $ts < time() - 600 ) {
					$late += count( (array) $hooks );
				}
			}
		}
		$rows[] = self::row( __( 'Overdue WP-Cron tasks', 'bck-mcp' ), number_format_i18n( $late ), 0 === $late ? 'ok' : 'warn', 0 === $late ? '' : __( 'More than 10 minutes overdue: WP-Cron runs irregularly.', 'bck-mcp' ) );

		return $rows;
	}

	/**
	 * libsodium availability and two round trips.
	 *
	 * @return array Rows.
	 */
	private static function sodium_rows() {
		$rows    = array();
		$needed  = array(
			'sodium_crypto_box_keypair',
			'sodium_crypto_box_publickey',
			'sodium_crypto_box_seal',
			'sodium_crypto_box_seal_open',
			'sodium_crypto_secretstream_xchacha20poly1305_keygen',
			'sodium_crypto_secretstream_xchacha20poly1305_init_push',
			'sodium_crypto_secretstream_xchacha20poly1305_push',
			'sodium_crypto_secretstream_xchacha20poly1305_init_pull',
			'sodium_crypto_secretstream_xchacha20poly1305_pull',
		);
		$missing = array();
		foreach ( $needed as $fn ) {
			if ( ! function_exists( $fn ) ) {
				$missing[] = $fn;
			}
		}
		$native = extension_loaded( 'sodium' );

		if ( $missing ) {
			/* translators: %s: list of PHP functions */
			$rows[] = self::row( __( 'libsodium (encryption)', 'bck-mcp' ), sprintf( __( 'missing: %s', 'bck-mcp' ), implode( ', ', $missing ) ), 'bad', __( 'Without libsodium the plugin cannot encrypt.', 'bck-mcp' ) );
			return $rows;
		}
		if ( $native ) {
			$version = defined( 'SODIUM_LIBRARY_VERSION' ) ? SODIUM_LIBRARY_VERSION : __( 'version unknown', 'bck-mcp' );
			/* translators: %s: version of libsodium */
			$rows[] = self::row( __( 'libsodium (encryption)', 'bck-mcp' ), sprintf( __( 'PHP extension, %s', 'bck-mcp' ), $version ), 'ok' );
		} else {
			$rows[] = self::row( __( 'libsodium (encryption)', 'bck-mcp' ), __( 'only sodium_compat from WordPress', 'bck-mcp' ), 'warn', __( 'Plain PHP and very slow. The test "Packing and encryption" shows the throughput.', 'bck-mcp' ) );
		}

		try {
			$kp     = sodium_crypto_box_keypair();
			$pk     = sodium_crypto_box_publickey( $kp );
			$key    = sodium_crypto_secretstream_xchacha20poly1305_keygen();
			$sealed = sodium_crypto_box_seal( $key, $pk );
			$opened = sodium_crypto_box_seal_open( $sealed, $kp );
			$seal   = is_string( $opened ) && hash_equals( $key, $opened );
			$rows[] = self::row( __( 'Seal and open the data key', 'bck-mcp' ), $seal ? _x( 'succeeded', 'test value', 'bck-mcp' ) : _x( 'failed', 'test value', 'bck-mcp' ), $seal ? 'ok' : 'bad' );

			list( $state, $header ) = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
			$c1 = sodium_crypto_secretstream_xchacha20poly1305_push( $state, 'Part one', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE );
			$c2 = sodium_crypto_secretstream_xchacha20poly1305_push( $state, 'Part two', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL );

			$pull = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $header, $key );
			$r1   = sodium_crypto_secretstream_xchacha20poly1305_pull( $pull, $c1 );
			$r2   = sodium_crypto_secretstream_xchacha20poly1305_pull( $pull, $c2 );
			$flow = is_array( $r1 ) && is_array( $r2 ) && 'Part one' === $r1[0] && 'Part two' === $r2[0]
				&& SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $r2[1];

			// A changed byte must be detected.
			$pull2    = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $header, $key );
			$tampered = $c1;
			$tampered[5] = chr( ord( $tampered[5] ) ^ 1 );
			$detected = false === sodium_crypto_secretstream_xchacha20poly1305_pull( $pull2, $tampered );

			$rows[] = self::row( __( 'Encrypt in parts', 'bck-mcp' ), $flow ? _x( 'succeeded', 'test value', 'bck-mcp' ) : _x( 'failed', 'test value', 'bck-mcp' ), $flow ? 'ok' : 'bad' );
			$rows[] = self::row( __( 'Change detected', 'bck-mcp' ), $detected ? _x( 'yes', 'test value', 'bck-mcp' ) : _x( 'no', 'test value', 'bck-mcp' ), $detected ? 'ok' : 'bad', __( 'A byte changed on purpose must be noticed.', 'bck-mcp' ) );
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			$rows[] = self::row( __( 'Test encryption', 'bck-mcp' ), sprintf( __( 'Error: %s', 'bck-mcp' ), $e->getMessage() ), 'bad' );
		}
		return $rows;
	}

	/**
	 * Remove the files of the throughput test (other tests share the folder diagnostics/).
	 *
	 * @param string $dir Folder.
	 */
	private static function remove_probe_files( $dir ) {
		foreach ( array( 'probe.tar', 'probe.bck', 'db.sql.gz' ) as $n ) {
			@unlink( $dir . '/' . $n ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Working folder: writable, free space, blocked from the web.
	 *
	 * @return array Rows.
	 */
	private static function workdir_rows() {
		$rows = array();
		$dir  = Workdir::path();
		if ( '' === $dir ) {
			$rows[] = self::row( __( 'Working folder', 'bck-mcp' ), __( 'cannot be created', 'bck-mcp' ), 'bad', __( 'Neither wp-content nor uploads is writable.', 'bck-mcp' ) );
			return $rows;
		}
		$writable = wp_is_writable( $dir );
		/* translators: %s: place of the working folder */
		$value  = $writable ? sprintf( __( '%s, writable', 'bck-mcp' ), Workdir::label() ) : sprintf( __( '%s, not writable', 'bck-mcp' ), Workdir::label() );
		$rows[] = self::row( __( 'Working folder', 'bck-mcp' ), $value, $writable ? 'ok' : 'bad' );

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $free ) {
			$rows[] = self::row( __( 'Free space', 'bck-mcp' ), _x( 'unknown', 'test value', 'bck-mcp' ), 'info', __( 'The server does not tell the free space.', 'bck-mcp' ) );
		} else {
			$rows[] = self::row( __( 'Free space', 'bck-mcp' ), self::size( $free ), $free > 2 * 1024 * self::MB ? 'ok' : 'warn', $free > 2 * 1024 * self::MB ? '' : __( 'Less than 2 GB free.', 'bck-mcp' ) );
		}

		// Write a file with a random secret and try to fetch it over the web.
		$secret = wp_generate_password( 32, false );
		$file   = 'probe-' . wp_generate_password( 10, false ) . '.txt';
		if ( false === file_put_contents( $dir . '/' . $file, $secret ) ) {
			$rows[] = self::row( __( 'Protection of the working folder', 'bck-mcp' ), __( 'cannot be checked, writing failed', 'bck-mcp' ), 'warn' );
			return $rows;
		}
		$res = wp_remote_get(
			Workdir::url() . '/' . $file,
			array(
				'timeout'   => 10,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		@unlink( $dir . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message */
			$rows[] = self::row( __( 'Protection of the working folder', 'bck-mcp' ), sprintf( __( 'cannot be checked: %s', 'bck-mcp' ), $res->get_error_message() ), 'warn' );
		} else {
			$code   = (int) wp_remote_retrieve_response_code( $res );
			$leak   = false !== strpos( (string) wp_remote_retrieve_body( $res ), $secret );
			$rows[] = self::row(
				__( 'Protection of the working folder', 'bck-mcp' ),
				/* translators: %s: HTTP status code */
				sprintf( __( 'Fetch from outside: HTTP %s', 'bck-mcp' ), $code ),
				$leak ? 'bad' : 'ok',
				$leak ? __( 'Files in the working folder can be read from outside! The backups in it are encrypted, but the folder must still be locked. Please ask your host why the lock (.htaccess) does not work.', 'bck-mcp' ) : __( 'Blocked from outside.', 'bck-mcp' )
			);
		}
		return $rows;
	}

	/* ------------------------------------------------------------------ */
	/* Test 2: throughput                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Throughput: count files, pack, encrypt, decrypt, hash, read the database.
	 * Stays below about 20 seconds in total.
	 *
	 * @return array Rows.
	 */
	public static function throughput() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$dir = Workdir::sub( 'diagnostics' );
		if ( '' === $dir ) {
			return array( self::row( __( 'Working folder', 'bck-mcp' ), __( 'cannot be created', 'bck-mcp' ), 'bad' ) );
		}
		self::remove_probe_files( $dir );

		$rows  = array();
		$t_all = microtime( true );

		// 1. Count files.
		$scan = self::scan_files( 4.0 );
		$n    = (int) $scan['files'];
		if ( $scan['complete'] ) {
			/* translators: 1: number of files, 2: size, e.g. 1.2 GB */
			$value = sprintf( _n( '%1$s file, %2$s', '%1$s files, %2$s', $n, 'bck-mcp' ), number_format_i18n( $n ), self::size( $scan['bytes'] ) );
			$up    = (int) $scan['upload_files'];
			/* translators: 1: number of files in uploads, 2: their size, e.g. 800.0 MB */
			$note = sprintf( _n( 'Of these uploads: %1$s file, %2$s.', 'Of these uploads: %1$s files, %2$s.', $up, 'bck-mcp' ), number_format_i18n( $up ), self::size( $scan['upload_bytes'] ) );
		} else {
			/* translators: 1: number of files counted, 2: their size, e.g. 1.2 GB */
			$value = sprintf( _n( '%1$s file, %2$s (stopped after 4 s)', '%1$s files, %2$s (stopped after 4 s)', $n, 'bck-mcp' ), number_format_i18n( $n ), self::size( $scan['bytes'] ) );
			$note  = __( 'Too many files for 4 s. The file list has to be spread over several steps.', 'bck-mcp' );
		}
		$rows[] = self::row( __( 'Files of the site', 'bck-mcp' ), $value, 'info', $note );
		/* translators: %s: files per second */
		$rows[] = self::row( __( 'Build the file list', 'bck-mcp' ), sprintf( __( '%s files/s', 'bck-mcp' ), number_format_i18n( $scan['files'] / max( $scan['seconds'], 0.001 ) ) ), 'info', self::times( $scan['seconds'], $scan['cpu'] ) );

		// 2. Pack program files into a TAR file.
		$tar    = self::write_tar_probe( $scan['probe'], $dir . '/probe.tar', 5.0, 64 * self::MB );
		$rows[] = self::row(
			__( 'Packing (TAR)', 'bck-mcp' ),
			self::rate( $tar['bytes'], $tar['seconds'] ),
			'info',
			/* translators: 1: size, e.g. 64.0 MB, 2: number of program files, 3: time used, e.g. 2.1 s clock time, 1.9 s CPU time */
			sprintf( _n( '%1$s from %2$s program file, %3$s.', '%1$s from %2$s program files, %3$s.', (int) $tar['files'], 'bck-mcp' ), self::size( $tar['bytes'] ), number_format_i18n( $tar['files'] ), self::times( $tar['seconds'], $tar['cpu'] ) )
		);

		// 3. Encrypt, then decrypt and compare.
		$enc = self::encrypt_probe( $dir . '/probe.tar', $dir . '/probe.bck', 5.0 );
		if ( isset( $enc['error'] ) ) {
			/* translators: %s: error message */
			$rows[] = self::row( __( 'Encrypt', 'bck-mcp' ), sprintf( __( 'Error: %s', 'bck-mcp' ), $enc['error'] ), 'bad' );
		} else {
			$rows[] = self::row( __( 'Encrypt', 'bck-mcp' ), self::rate( $enc['bytes'], $enc['seconds'] ), 'info', self::size( $enc['bytes'] ) . ', ' . self::times( $enc['seconds'], $enc['cpu'] ) . '.' );
			$rows[] = self::row( __( 'Decrypt to check', 'bck-mcp' ), self::rate( $enc['dec_bytes'], $enc['dec_seconds'] ), $enc['same'] ? 'ok' : 'bad', $enc['same'] ? __( 'The content matches the original.', 'bck-mcp' ) : __( 'The content differs!', 'bck-mcp' ) );
		}

		// 4. SHA-256 of the encrypted file (the checksum that goes into header.json).
		$hash_bytes = 0;
		$hash_secs  = 0.0;
		if ( is_file( $dir . '/probe.bck' ) ) {
			$t0         = microtime( true );
			hash_file( 'sha256', $dir . '/probe.bck' );
			$hash_secs  = microtime( true ) - $t0;
			$hash_bytes = (int) filesize( $dir . '/probe.bck' );
			/* translators: 1: size, e.g. 64.0 MB, 2: seconds, e.g. 0.4 s */
			$rows[] = self::row( __( 'Checksum (SHA-256)', 'bck-mcp' ), self::rate( $hash_bytes, $hash_secs ), 'info', sprintf( __( '%1$s in %2$s.', 'bck-mcp' ), self::size( $hash_bytes ), self::secs( $hash_secs ) ) );
		}

		// 5. Database.
		$db   = self::db_probe( $dir . '/db.sql.gz', 3.0 );
		$rows = array_merge( $rows, $db['rows'] );

		self::remove_probe_files( $dir );

		// 6. Estimates for the planned 32 MB parts.
		if ( $tar['bytes'] > 0 && $tar['seconds'] > 0 && empty( $enc['error'] ) && $enc['bytes'] > 0 && $enc['seconds'] > 0 && $hash_bytes > 0 && $hash_secs > 0 ) {
			$per_byte = $tar['seconds'] / $tar['bytes'] + $enc['seconds'] / $enc['bytes'] + $hash_secs / $hash_bytes;
			$part     = self::PART_SIZE * $per_byte;
			$rows[]   = self::row(
				__( 'One part of 32 MB', 'bck-mcp' ),
				/* translators: %s: seconds, e.g. 4.2 s */
				sprintf( __( 'pack, encrypt and check in about %s', 'bck-mcp' ), self::secs( $part ) ),
				$part <= 12 ? 'ok' : 'warn',
				$part <= 12 ? __( 'Fits into a step of 20 s with room for the upload.', 'bck-mcp' ) : __( 'Too slow for 32 MB per step. Smaller parts are needed.', 'bck-mcp' )
			);
			if ( $scan['complete'] ) {
				$full   = $scan['bytes'] * $per_byte;
				$steps  = (int) ceil( $full / 15 );
				$rows[] = self::row(
					__( 'Full backup, estimated', 'bck-mcp' ),
					/* translators: 1: minutes, 2: number of steps */
					sprintf( _n( 'about %1$s min of pure working time, %2$s step', 'about %1$s min of pure working time, %2$s steps', $steps, 'bck-mcp' ), number_format_i18n( max( 1, round( $full / 60 ) ) ), number_format_i18n( $steps ) ),
					'info',
					__( 'Without the database, without the upload and without pauses between the steps.', 'bck-mcp' )
				);
			}
		}
		$rows[] = self::row(
			__( 'Memory', 'bck-mcp' ),
			/* translators: %s: size, e.g. 48.0 MB */
			sprintf( __( 'at most %s', 'bck-mcp' ), self::size( memory_get_peak_usage( true ) ) ),
			'info',
			/* translators: %s: seconds, e.g. 18.2 s */
			sprintf( __( 'The test took %s in total.', 'bck-mcp' ), self::secs( microtime( true ) - $t_all ) )
		);

		return $rows;
	}

	/**
	 * Folders that are never backed up (and skipped while counting).
	 *
	 * @return array Absolute paths as keys.
	 */
	private static function excluded_paths() {
		$uploads = untrailingslashit( wp_upload_dir( null, false )['basedir'] );
		$paths   = array(
			untrailingslashit( WP_CONTENT_DIR ) . '/wpvividbackups',
			untrailingslashit( WP_CONTENT_DIR ) . '/cache',
			untrailingslashit( WP_CONTENT_DIR ) . '/upgrade',
			$uploads . '/debug-log-manager',
			$uploads . '/' . Workdir::name(),
		);
		return array_fill_keys( $paths, true );
	}

	/**
	 * Count all files below ABSPATH within a time budget and collect program files for the
	 * packing test (never uploads, never wp-config.php).
	 *
	 * @param float $budget Seconds.
	 * @return array
	 */
	private static function scan_files( $budget ) {
		$root    = untrailingslashit( ABSPATH );
		$uploads = untrailingslashit( wp_upload_dir( null, false )['basedir'] );
		$skip    = self::excluded_paths();
		$stack   = array( $root );
		$start   = microtime( true );
		$cpu0    = self::cpu();
		$res     = array(
			'files'        => 0,
			'bytes'        => 0,
			'upload_files' => 0,
			'upload_bytes' => 0,
			'probe'        => array(),
			'complete'     => true,
		);
		$probe_bytes = 0;
		$root_len    = strlen( $root ) + 1;

		while ( $stack ) {
			if ( microtime( true ) - $start > $budget ) {
				$res['complete'] = false;
				break;
			}
			$dir = array_pop( $stack );
			$h   = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $h ) {
				continue;
			}
			while ( false !== ( $entry = readdir( $h ) ) ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					if ( ! isset( $skip[ $path ] ) ) {
						$stack[] = $path;
					}
					continue;
				}
				$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				++$res['files'];
				$res['bytes'] += $size;
				if ( 0 === strpos( $path, $uploads . '/' ) ) {
					++$res['upload_files'];
					$res['upload_bytes'] += $size;
				} elseif ( $probe_bytes < 80 * self::MB && $size > 0 && 'wp-config.php' !== $entry && strlen( $path ) - $root_len <= 250 ) {
					$res['probe'][] = array( $path, $size );
					$probe_bytes   += $size;
				}
			}
			closedir( $h );
		}
		$res['seconds'] = microtime( true ) - $start;
		$res['cpu']     = self::cpu_since( $cpu0 );
		return $res;
	}

	/**
	 * Write files into a TAR file within a time and size budget.
	 *
	 * @param array  $files     List of array( path, size ).
	 * @param string $target    TAR file.
	 * @param float  $budget    Seconds.
	 * @param int    $max_bytes Stop after this many bytes.
	 * @return array
	 */
	private static function write_tar_probe( $files, $target, $budget, $max_bytes ) {
		$res = array(
			'bytes'   => 0,
			'files'   => 0,
			'seconds' => 0.0,
			'cpu'     => null,
		);
		$out = fopen( $target, 'wb' );
		if ( ! $out ) {
			return $res;
		}
		$start    = microtime( true );
		$cpu0     = self::cpu();
		$root_len = strlen( untrailingslashit( ABSPATH ) ) + 1;

		foreach ( $files as $f ) {
			if ( microtime( true ) - $start > $budget || $res['bytes'] >= $max_bytes ) {
				break;
			}
			$path   = $f[0];
			$size   = (int) $f[1];
			$header = self::tar_header( substr( $path, $root_len ), $size, (int) @filemtime( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $header ) {
				continue;
			}
			$in = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $in ) {
				continue;
			}
			fwrite( $out, $header );
			$copied = 0;
			while ( $copied < $size && ! feof( $in ) ) {
				$buf = fread( $in, min( self::MB, $size - $copied ) );
				if ( false === $buf || '' === $buf ) {
					break;
				}
				fwrite( $out, $buf );
				$copied += strlen( $buf );
			}
			fclose( $in );
			if ( $copied < $size ) {
				// The file shrank while reading: pad so the archive stays readable.
				fwrite( $out, str_repeat( "\0", $size - $copied ) );
			}
			$pad = ( 512 - ( $size % 512 ) ) % 512;
			if ( $pad ) {
				fwrite( $out, str_repeat( "\0", $pad ) );
			}
			$res['bytes'] += 512 + $size + $pad;
			++$res['files'];
		}
		fwrite( $out, str_repeat( "\0", 1024 ) );
		fclose( $out );
		$res['bytes']  += 1024;
		$res['seconds'] = microtime( true ) - $start;
		$res['cpu']     = self::cpu_since( $cpu0 );
		return $res;
	}

	/**
	 * USTAR header for a regular file. Long names are split into prefix and name; names that
	 * do not fit return false (the real packer will use PAX headers).
	 *
	 * @param string $name  Relative path.
	 * @param int    $size  Size in bytes.
	 * @param int    $mtime Modification time.
	 * @return string|false 512-byte header.
	 */
	private static function tar_header( $name, $size, $mtime ) {
		$prefix = '';
		if ( strlen( $name ) > 100 ) {
			$pos = strrpos( substr( $name, 0, 156 ), '/' );
			if ( false === $pos || strlen( $name ) - $pos - 1 > 100 ) {
				return false;
			}
			$prefix = substr( $name, 0, $pos );
			$name   = substr( $name, $pos + 1 );
		}
		$h = pack(
			'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
			$name,
			sprintf( '%07o', 0644 ),
			sprintf( '%07o', 0 ),
			sprintf( '%07o', 0 ),
			sprintf( '%011o', $size ),
			sprintf( '%011o', max( 0, $mtime ) ),
			str_repeat( ' ', 8 ),
			'0',
			'',
			'ustar',
			'00',
			'',
			'',
			'',
			'',
			$prefix,
			''
		);
		$sum = array_sum( unpack( 'C*', $h ) );
		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	/**
	 * Encrypt a file in 1 MB chunks with a throwaway key pair, then decrypt and compare.
	 *
	 * @param string $source Plain file.
	 * @param string $target Encrypted file.
	 * @param float  $budget Seconds for encrypting.
	 * @return array
	 */
	private static function encrypt_probe( $source, $target, $budget ) {
		if ( ! function_exists( 'sodium_crypto_secretstream_xchacha20poly1305_init_push' ) || ! is_file( $source ) ) {
			return array( 'error' => __( 'libsodium or the test file is missing', 'bck-mcp' ) );
		}
		try {
			$chunk  = self::MB;
			$kp     = sodium_crypto_box_keypair();
			$pk     = sodium_crypto_box_publickey( $kp );
			$key    = sodium_crypto_secretstream_xchacha20poly1305_keygen();
			$sealed = sodium_crypto_box_seal( $key, $pk );

			list( $state, $header ) = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );

			$in    = fopen( $source, 'rb' );
			$out   = fopen( $target, 'wb' );
			$total = (int) filesize( $source );
			fwrite( $out, $header );
			$plain = hash_init( 'sha256' );
			$done  = 0;
			$start = microtime( true );
			$cpu0  = self::cpu();
			while ( $done < $total ) {
				$buf = fread( $in, $chunk );
				if ( false === $buf || '' === $buf ) {
					break;
				}
				$done += strlen( $buf );
				$last  = $done >= $total || ( microtime( true ) - $start ) > $budget;
				$tag   = $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
				hash_update( $plain, $buf );
				fwrite( $out, sodium_crypto_secretstream_xchacha20poly1305_push( $state, $buf, '', $tag ) );
				if ( $last ) {
					break;
				}
			}
			fclose( $in );
			fclose( $out );
			$res = array(
				'bytes'   => $done,
				'seconds' => microtime( true ) - $start,
				'cpu'     => self::cpu_since( $cpu0 ),
			);

			// Decrypt with the key recovered from the sealed copy, as a restore would.
			$key2  = sodium_crypto_box_seal_open( $sealed, $kp );
			$in    = fopen( $target, 'rb' );
			$hdr   = fread( $in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES );
			$pull  = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $hdr, $key2 );
			$check = hash_init( 'sha256' );
			$size  = $chunk + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
			$bytes = 0;
			$final = false;
			$start = microtime( true );
			while ( ! feof( $in ) ) {
				$c = fread( $in, $size );
				if ( false === $c || '' === $c ) {
					break;
				}
				$r = sodium_crypto_secretstream_xchacha20poly1305_pull( $pull, $c );
				if ( false === $r ) {
					break;
				}
				hash_update( $check, $r[0] );
				$bytes += strlen( $r[0] );
				if ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $r[1] ) {
					$final = true;
					break;
				}
			}
			fclose( $in );
			$res['dec_bytes']   = $bytes;
			$res['dec_seconds'] = microtime( true ) - $start;
			$res['same']        = $final && hash_equals( hash_final( $plain ), hash_final( $check ) );
			return $res;
		} catch ( \Throwable $e ) {
			return array( 'error' => $e->getMessage() );
		}
	}

	/**
	 * Database: size, and read plus pack the largest table within a time budget.
	 *
	 * @param string $target gz file.
	 * @param float  $budget Seconds.
	 * @return array array( 'rows' => rows ).
	 */
	private static function db_probe( $target, $budget ) {
		global $wpdb;
		$rows   = array();
		$tables = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
		if ( ! $tables ) {
			return array( 'rows' => array( self::row( __( 'Database', 'bck-mcp' ), __( 'no tables found', 'bck-mcp' ), 'warn' ) ) );
		}
		$total   = 0;
		$largest = null;
		foreach ( $tables as $t ) {
			$total += (int) $t['Data_length'];
			if ( null === $largest || (int) $t['Data_length'] > (int) $largest['Data_length'] ) {
				$largest = $t;
			}
		}
		$rows[] = self::row(
			__( 'Database', 'bck-mcp' ),
			/* translators: 1: number of tables, 2: size of the data, e.g. 120.5 MB */
			sprintf( _n( '%1$s table, %2$s of data', '%1$s tables, %2$s of data', count( $tables ), 'bck-mcp' ), number_format_i18n( count( $tables ) ), self::size( $total ) ),
			'info',
			/* translators: 1: table name, 2: its size, e.g. 80.1 MB */
			sprintf( __( 'Largest table: %1$s, %2$s.', 'bck-mcp' ), $largest['Name'], self::size( (int) $largest['Data_length'] ) )
		);

		$table = '`' . str_replace( '`', '``', $largest['Name'] ) . '`';
		$gz    = gzopen( $target, 'wb6' );
		if ( ! $gz ) {
			$rows[] = self::row( __( 'Read and pack the database', 'bck-mcp' ), __( 'The test file cannot be created', 'bck-mcp' ), 'warn' );
			return array( 'rows' => $rows );
		}
		$offset   = 0;
		$count    = 0;
		$raw      = 0;
		$complete = false;
		$start    = microtime( true );
		$cpu0     = self::cpu();
		while ( microtime( true ) - $start < $budget ) {
			$batch = $wpdb->get_results( "SELECT * FROM {$table} LIMIT {$offset}, 500", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $batch ) {
				$complete = true;
				break;
			}
			foreach ( $batch as $r ) {
				$vals = array();
				foreach ( $r as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . esc_sql( $v ) . "'";
				}
				$line = 'INSERT INTO ' . $table . ' VALUES (' . implode( ',', $vals ) . ");\n";
				gzwrite( $gz, $line );
				$raw += strlen( $line );
				++$count;
			}
			$offset += 500;
			if ( count( $batch ) < 500 ) {
				$complete = true;
				break;
			}
		}
		gzclose( $gz );
		$secs   = microtime( true ) - $start;
		$cpu    = self::cpu_since( $cpu0 );
		$packed = (int) @filesize( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $complete ) {
			/* translators: 1: number of rows, 2: size of the SQL text, 3: size packed, 4: time used, e.g. 1.2 s clock time, 1.0 s CPU time */
			$note = sprintf( _n( '%1$s row (whole table), %2$s SQL, packed %3$s, %4$s.', '%1$s rows (whole table), %2$s SQL, packed %3$s, %4$s.', $count, 'bck-mcp' ), number_format_i18n( $count ), self::size( $raw ), self::size( $packed ), self::times( $secs, $cpu ) );
		} else {
			/* translators: 1: number of rows, 2: size of the SQL text, 3: size packed, 4: time used, e.g. 1.2 s clock time, 1.0 s CPU time */
			$note = sprintf( _n( '%1$s row, %2$s SQL, packed %3$s, %4$s.', '%1$s rows, %2$s SQL, packed %3$s, %4$s.', $count, 'bck-mcp' ), number_format_i18n( $count ), self::size( $raw ), self::size( $packed ), self::times( $secs, $cpu ) );
		}
		$rows[] = self::row( __( 'Read and pack the database', 'bck-mcp' ), self::rate( $raw, $secs ), 'info', $note );
		if ( $raw > 0 && $secs > 0 ) {
			$full   = $total / ( $raw / $secs );
			$rows[] = self::row(
				__( 'Database export, estimated', 'bck-mcp' ),
				/* translators: %s: seconds, e.g. 45.0 s */
				sprintf( __( 'about %s', 'bck-mcp' ), self::secs( $full ) ),
				$full <= 120 ? 'ok' : 'warn',
				__( 'Roughly projected from the largest table, spread over steps of 20 s.', 'bck-mcp' )
			);
		}
		return array( 'rows' => $rows );
	}

	/* ------------------------------------------------------------------ */
	/* Test 5: cron job from the plugin                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Could the plugin put its cron job into the crontab of the web space itself? Reads only: it
	 * runs "crontab -l" and looks for curl, wget and php. The content of the list is never shown or
	 * stored, only the number of entries and whether the tick address of this site is in it.
	 * Several sites of one hosting package may share the list, so only this site's own address
	 * counts as "already set up".
	 *
	 * @return array Rows. The last row is the verdict and carries the chip of the test.
	 */
	public static function cronjob() {
		$rows = array();
		$else = __( 'Then set up the cron job in the customer area of your host, if your plan offers it, or with a service such as cron-job.org. The address is under Settings, Schedule.', 'bck-mcp' );

		if ( 'Windows' === PHP_OS_FAMILY ) {
			$rows[] = self::row( __( 'Operating system', 'bck-mcp' ), 'Windows', 'info' );
			return self::cron_verdict( $rows, 'no', __( 'The plugin can set up cron jobs only on Linux servers.', 'bck-mcp' ) . ' ' . $else );
		}

		$exec   = Crontab::allowed();
		$rows[] = self::row( __( 'Run commands (exec)', 'bck-mcp' ), $exec ? _x( 'allowed', 'test value', 'bck-mcp' ) : _x( 'blocked', 'test value', 'bck-mcp' ), $exec ? 'ok' : 'info' );
		if ( ! $exec ) {
			return self::cron_verdict( $rows, 'no', __( 'PHP may not run commands on this server.', 'bck-mcp' ) . ' ' . $else );
		}
		list( $code, $out ) = Crontab::shell( 'echo bck' );
		if ( 0 !== $code || ! isset( $out[0] ) || 'bck' !== $out[0] ) {
			$rows[] = self::row( __( 'Test command', 'bck-mcp' ), __( 'no result', 'bck-mcp' ), 'info', __( 'exec is allowed, but the command line does not answer.', 'bck-mcp' ) );
			return self::cron_verdict( $rows, 'no', __( 'Commands do not run on this server.', 'bck-mcp' ) . ' ' . $else );
		}

		list( $code, $out ) = Crontab::shell( 'id -un' );
		$rows[]             = self::row( __( 'User of the web space', 'bck-mcp' ), ( 0 === $code && isset( $out[0] ) && '' !== $out[0] ) ? $out[0] : _x( 'unknown', 'test value', 'bck-mcp' ), 'info', __( 'This user owns the cron job list.', 'bck-mcp' ) );

		$found = array();
		foreach ( array( 'crontab', 'curl', 'wget', 'php' ) as $p ) {
			$found[ $p ] = Crontab::which( $p );
		}

		$rows[] = self::row( __( 'Program crontab', 'bck-mcp' ), '' !== $found['crontab'] ? $found['crontab'] : __( 'not found', 'bck-mcp' ), '' !== $found['crontab'] ? 'ok' : 'info' );
		if ( '' === $found['crontab'] ) {
			return self::cron_verdict( $rows, 'no', __( 'The program crontab is not available to this site on the server.', 'bck-mcp' ) . ' ' . $else );
		}

		$list = Crontab::read();
		$ours = false;
		if ( ! $list['ok'] ) {
			/* translators: %s: answer of the server */
			$rows[] = self::row( __( 'Cron job list', 'bck-mcp' ), __( 'not allowed', 'bck-mcp' ), 'info', '' !== $list['message'] ? sprintf( __( 'Answer from the server: %s', 'bck-mcp' ), $list['message'] ) : __( 'The server refuses without giving a reason.', 'bck-mcp' ) );
			return self::cron_verdict( $rows, 'no', __( 'The server does not allow this site its own cron job list.', 'bck-mcp' ) . ' ' . $else );
		}
		$entries = 0;
		foreach ( $list['lines'] as $line ) {
			if ( Crontab::is_entry( $line ) ) {
				++$entries;
				$ours = $ours || Crontab::is_own( $line );
			}
		}
		/* translators: %s: number of entries */
		$value  = 0 === $entries ? __( 'readable, no entries', 'bck-mcp' ) : sprintf( _n( 'readable, %s entry', 'readable, %s entries', $entries, 'bck-mcp' ), number_format_i18n( $entries ) );
		$note   = __( 'The content is neither shown nor stored.', 'bck-mcp' ) . ( $ours ? ' ' . __( 'Among them a call of the tick address of this site.', 'bck-mcp' ) : '' );
		$rows[] = self::row( __( 'Cron job list', 'bck-mcp' ), $value, 'ok', $note );
		$cs     = Crontab::settings();
		if ( ! $ours && $cs['denied'] && time() - (int) $cs['denied'] < Crontab::DENIED ) {
			$rows[] = self::row(
				__( 'Adding the line', 'bck-mcp' ),
				/* translators: %s: date and time */
				sprintf( __( 'refused by the server on %s', 'bck-mcp' ), wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), (int) $cs['denied'] ) ),
				'info',
				/* translators: %s: answer of the server */
				'' !== $cs['answer'] ? sprintf( __( 'Answer from the server: %s', 'bck-mcp' ), $cs['answer'] ) : ''
			);
			return self::cron_verdict( $rows, 'no', __( 'The server lets this site read its cron job list, but not change it.', 'bck-mcp' ) . ' ' . $else );
		}

		$callers = array();
		foreach ( array( 'curl', 'wget', 'php' ) as $p ) {
			if ( '' !== $found[ $p ] ) {
				$callers[] = $p . ' (' . $found[ $p ] . ')';
			}
		}
		$use    = '' !== $found['curl'] ? 'curl' : ( '' !== $found['wget'] ? 'wget' : ( '' !== $found['php'] ? 'php' : '' ) );
		$rows[] = self::row(
			__( 'Program for the call', 'bck-mcp' ),
			$callers ? implode( ', ', $callers ) : __( 'none found', 'bck-mcp' ),
			'' !== $use ? 'ok' : 'info',
			/* translators: %s: program, e.g. curl */
			'' !== $use ? sprintf( __( 'The cron job would call the tick address with %s.', 'bck-mcp' ), $use ) : __( 'Without curl, wget or php the cron job cannot call the address.', 'bck-mcp' )
		);

		if ( $ours ) {
			return self::cron_verdict( $rows, 'done', __( 'The cron job list already contains a call of the tick address of this site. Whether it runs is shown by the last call under Settings, Schedule.', 'bck-mcp' ) );
		}
		if ( '' === $use ) {
			return self::cron_verdict( $rows, 'no', __( 'A program that calls the address is missing.', 'bck-mcp' ) . ' ' . $else );
		}
		return self::cron_verdict( $rows, 'yes', __( 'The plugin can set up the cron job itself: under Settings, Schedule, or when you turn the schedule on in Setup. Entries of other sites in the same list stay untouched.', 'bck-mcp' ) );
	}

	/**
	 * Append the verdict row of the cron job test. It carries its own chip, because the rows
	 * before it are "ok" even when the answer is no.
	 *
	 * @param array  $rows  Rows so far.
	 * @param string $state yes | done | no.
	 * @param string $note  Explanation.
	 * @return array Rows.
	 */
	private static function cron_verdict( $rows, $state, $note ) {
		$map         = array(
			'yes'  => array( 'ok', __( 'possible', 'bck-mcp' ) ),
			'done' => array( 'ok', __( 'already set up', 'bck-mcp' ) ),
			'no'   => array( 'info', __( 'not possible', 'bck-mcp' ) ),
		);
		$m           = isset( $map[ $state ] ) ? $map[ $state ] : $map['no'];
		$row         = self::row( __( 'Result', 'bck-mcp' ), $m[1], $m[0], $note );
		$row['chip'] = $m;
		$rows[]      = $row;
		return $rows;
	}
}

<?php
/**
 * TAR (ustar with PAX long names). Every unpacking program can read the stream once the
 * decrypted parts are joined.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TAR headers and parsing.
 */
class Tar {

	const BLOCK = 512;

	/**
	 * Header for a regular file; long paths get a PAX record or the ustar prefix field.
	 *
	 * @param string $path  Relative path.
	 * @param int    $size  Size in bytes.
	 * @param int    $mtime Modification time.
	 * @param int    $mode  Permission bits.
	 * @return string One or more 512-byte blocks.
	 */
	public static function header( $path, $size, $mtime, $mode = 0644 ) {
		list( $name, $prefix, $rec ) = self::split( $path );
		$out                         = '';
		if ( '' !== $rec ) {
			$out .= self::block( 'PaxHeader/' . substr( basename( $path ), 0, 80 ), strlen( $rec ), $mtime, 0644, 'x', '' );
			$out .= $rec . self::pad( strlen( $rec ) );
		}
		return $out . self::block( $name, $size, $mtime, $mode, '0', $prefix );
	}

	/**
	 * Length of header() for a path, without building it.
	 *
	 * @param string $path Relative path.
	 * @return int Bytes.
	 */
	public static function header_len( $path ) {
		list( , , $rec ) = self::split( $path );
		return '' === $rec ? self::BLOCK : 2 * self::BLOCK + strlen( $rec ) + self::pad_len( strlen( $rec ) );
	}

	/**
	 * Where a path goes: name field, ustar prefix field, or a PAX record for long paths.
	 *
	 * @param string $path Relative path.
	 * @return array name, prefix, PAX record ('' if none).
	 */
	private static function split( $path ) {
		if ( strlen( $path ) <= 100 ) {
			return array( $path, '', '' );
		}
		$pos = strrpos( substr( $path, 0, 156 ), '/' );
		if ( false !== $pos && $pos <= 155 && strlen( $path ) - $pos - 1 <= 100 && strlen( $path ) - $pos - 1 > 0 ) {
			return array( substr( $path, $pos + 1 ), substr( $path, 0, $pos ), '' );
		}
		return array( substr( $path, -100 ), '', self::pax_record( 'path', $path ) );
	}

	/**
	 * One PAX record "<length> key=value\n"; the length counts itself.
	 *
	 * @param string $key   Key.
	 * @param string $value Value.
	 * @return string
	 */
	private static function pax_record( $key, $value ) {
		$base = strlen( ' ' . $key . '=' . $value . "\n" );
		$len  = $base + 1;
		while ( true ) {
			$next = $base + strlen( (string) $len );
			if ( $next === $len ) {
				break;
			}
			$len = $next;
		}
		return $len . ' ' . $key . '=' . $value . "\n";
	}

	/**
	 * One ustar header block.
	 *
	 * @param string $name   Name field (max 100 bytes).
	 * @param int    $size   Size.
	 * @param int    $mtime  Modification time.
	 * @param int    $mode   Mode.
	 * @param string $type   Type flag.
	 * @param string $prefix Prefix field (max 155 bytes).
	 * @return string 512 bytes.
	 */
	private static function block( $name, $size, $mtime, $mode, $type, $prefix ) {
		$h  = str_pad( substr( $name, 0, 100 ), 100, "\0" );
		$h .= sprintf( '%07o', $mode & 07777 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= sprintf( '%011o', max( 0, (int) $size ) ) . "\0";
		$h .= sprintf( '%011o', max( 0, (int) $mtime ) ) . "\0";
		$h .= '        ';
		$h .= $type;
		$h .= str_repeat( "\0", 100 );
		$h .= "ustar\0" . '00';
		$h .= str_repeat( "\0", 64 );
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= str_pad( substr( $prefix, 0, 155 ), 155, "\0" );
		$h .= str_repeat( "\0", 12 );
		$sum = array_sum( unpack( 'C*', $h ) );
		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	/**
	 * Zero padding up to the next block.
	 *
	 * @param int $size Data size.
	 * @return string
	 */
	public static function pad( $size ) {
		return str_repeat( "\0", self::pad_len( $size ) );
	}

	/**
	 * Length of the zero padding.
	 *
	 * @param int $size Data size.
	 * @return int
	 */
	public static function pad_len( $size ) {
		return ( self::BLOCK - ( (int) $size % self::BLOCK ) ) % self::BLOCK;
	}

	/**
	 * End of archive: two zero blocks.
	 *
	 * @return string
	 */
	public static function end() {
		return str_repeat( "\0", 2 * self::BLOCK );
	}

	/**
	 * Parse a header block.
	 *
	 * @param string $b 512 bytes.
	 * @return array end (bool), path, size, mtime, mode, type.
	 * @throws \RuntimeException On a damaged header.
	 */
	public static function parse_header( $b ) {
		if ( str_repeat( "\0", self::BLOCK ) === $b ) {
			return array( 'end' => true );
		}
		$stored = octdec( trim( substr( $b, 148, 8 ), " \0" ) );
		$sum    = array_sum( unpack( 'C*', substr_replace( $b, '        ', 148, 8 ) ) );
		if ( (int) $stored !== (int) $sum ) {
			throw new \RuntimeException( __( 'The TAR stream is damaged (the checksum of a header does not match).', 'bck-mcp' ) );
		}
		$name   = rtrim( substr( $b, 0, 100 ), "\0" );
		$prefix = rtrim( substr( $b, 345, 155 ), "\0" );
		return array(
			'end'   => false,
			'path'  => '' !== $prefix ? $prefix . '/' . $name : $name,
			'size'  => (int) octdec( trim( substr( $b, 124, 12 ), " \0" ) ),
			'mtime' => (int) octdec( trim( substr( $b, 136, 12 ), " \0" ) ),
			'mode'  => (int) octdec( trim( substr( $b, 100, 8 ), " \0" ) ) & 0777,
			'type'  => substr( $b, 156, 1 ),
		);
	}

	/**
	 * Parse PAX records.
	 *
	 * @param string $data Records.
	 * @return array key => value.
	 */
	public static function parse_pax( $data ) {
		$out = array();
		while ( '' !== $data ) {
			$sp  = strpos( $data, ' ' );
			$len = false === $sp ? 0 : (int) substr( $data, 0, $sp );
			if ( $len <= $sp + 1 || $len > strlen( $data ) ) {
				break;
			}
			$rec  = substr( $data, $sp + 1, $len - $sp - 2 );
			$data = (string) substr( $data, $len );
			$eq   = strpos( $rec, '=' );
			if ( false !== $eq ) {
				$out[ substr( $rec, 0, $eq ) ] = (string) substr( $rec, $eq + 1 );
			}
		}
		return $out;
	}
}

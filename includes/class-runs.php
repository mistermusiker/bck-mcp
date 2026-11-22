<?php
/**
 * Run log: one entry per run (backup with its upload, or an upload on its own).
 *
 * Holds dates, durations, steps, sizes and error texts, never file names: the MCP server hands
 * this log to Claude, and file names in the uploads can contain client names.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Run log.
 */
class Runs {

	const OPTION = 'bck_mcp_runs';
	const MAX    = 60;

	/**
	 * All runs, oldest first.
	 *
	 * @return array
	 */
	private static function load() {
		wp_cache_delete( self::OPTION, 'options' );
		$runs = get_option( self::OPTION, array() );
		return is_array( $runs ) ? array_values( $runs ) : array();
	}

	/**
	 * Save the runs, keeping the newest MAX.
	 *
	 * @param array $runs Runs, oldest first.
	 */
	private static function store( $runs ) {
		if ( count( $runs ) > self::MAX ) {
			$runs = array_slice( $runs, -self::MAX );
		}
		update_option( self::OPTION, array_values( $runs ), false );
	}

	/**
	 * Start a run.
	 *
	 * @param string $trigger schedule | manual | hub.
	 * @param string $kind    full | daily | upload | schedule_change.
	 * @param int    $attempt Attempt of the night (scheduled runs).
	 * @return int Run number.
	 */
	public static function open( $trigger, $kind, $attempt = 1 ) {
		$runs   = self::load();
		$last   = $runs ? end( $runs ) : null;
		$number = $last ? (int) $last['number'] + 1 : 1;
		$runs[] = array(
			'number'  => $number,
			'trigger' => $trigger,
			'kind'    => $kind,
			'attempt' => (int) $attempt,
			'id'      => '',
			'start'   => time(),
			'end'     => 0,
			'status'  => 'running',
			'error'   => '',
			'backup'  => null,
			'upload'  => null,
		);
		self::store( $runs );
		return $number;
	}

	/**
	 * Merge changes into a run.
	 *
	 * @param int   $number  Run number.
	 * @param array $changes Changes.
	 */
	public static function update( $number, $changes ) {
		$runs = self::load();
		foreach ( $runs as $i => $r ) {
			if ( (int) $r['number'] === (int) $number ) {
				$runs[ $i ] = array_merge( $r, $changes );
				self::store( $runs );
				return;
			}
		}
	}

	/**
	 * Close a run.
	 *
	 * @param int    $number Run number.
	 * @param string $status ok | failed | cancelled.
	 * @param string $error  Error text.
	 */
	public static function finish( $number, $status, $error = '' ) {
		self::update(
			$number,
			array(
				'status' => $status,
				'error'  => $error,
				'end'    => time(),
			)
		);
	}

	/**
	 * Remove a run that never started.
	 *
	 * @param int $number Run number.
	 */
	public static function drop( $number ) {
		$runs = array_values(
			array_filter(
				self::load(),
				function ( $r ) use ( $number ) {
					return (int) $r['number'] !== (int) $number;
				}
			)
		);
		self::store( $runs );
	}

	/**
	 * One run.
	 *
	 * @param int $number Run number.
	 * @return array|null
	 */
	public static function get( $number ) {
		foreach ( self::load() as $r ) {
			if ( (int) $r['number'] === (int) $number ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * The newest runs, newest first.
	 *
	 * @param int $n How many.
	 * @return array
	 */
	public static function latest( $n = 10 ) {
		return array_slice( array_reverse( self::load() ), 0, max( 1, (int) $n ) );
	}

	/**
	 * Note an error outside a run (e.g. in the follow-up after a job) in the newest run.
	 *
	 * @param string $text Error text.
	 */
	public static function note_error( $text ) {
		$runs = self::load();
		if ( ! $runs ) {
			return;
		}
		$i                  = count( $runs ) - 1;
		$runs[ $i ]['note'] = $text;
		self::store( $runs );
	}

	/**
	 * Summary of an ended engine job for the run log (no file names).
	 *
	 * @param array $job Job.
	 * @return array
	 */
	public static function job_info( $job ) {
		$map = array(
			'done'      => 'ok',
			'failed'    => 'failed',
			'cancelled' => 'cancelled',
		);
		return array(
			'status'        => isset( $map[ $job['status'] ] ) ? $map[ $job['status'] ] : (string) $job['status'],
			'start'         => (int) $job['started'],
			'end'           => (int) $job['updated'],
			'duration'      => max( 0, (int) $job['updated'] - (int) $job['started'] ),
			'steps'         => (int) $job['steps'],
			'sources'       => isset( $job['sources'] ) ? (array) $job['sources'] : array(),
			'interruptions' => isset( $job['interruptions'] ) ? (int) $job['interruptions'] : 0,
			'error'         => (string) $job['error'],
		);
	}
}

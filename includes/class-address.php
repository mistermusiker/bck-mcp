<?php
/**
 * Moving to another address.
 *
 * A site that moves, for example from a staging address to its live address, keeps its
 * backups, its folder in Google Drive and its link to a hub. Only the address changes, and two
 * others still know the old one: the hub asks the site there, and the folder in Google Drive
 * bears its name. This class notices the move and tells them.
 *
 * Signs of a move:
 * - The address stored here differs from home_url(). bck-mcp stores it from 0.9.21 on.
 * - On a site of a hub: the hub has not asked for more than 26 hours. The site then reports
 *   its address to the hub, and the answer says which address the hub knew. This also covers
 *   a site that moved before 0.9.21.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notices a move, reports the new address to the hub and renames the folder in Google Drive.
 */
class Address {

	const OPTION = 'bck_mcp_address';
	const QUIET  = 93600;   // 26 hours without a request of the hub, as the hub counts a silent site.
	const RETRY  = 21600;   // 6 hours between two reports to the hub or two tries to rename the folder.
	const SHOW   = 1209600; // 14 days the pages say that the site moved.

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( CRON_HOOK, array( __CLASS__, 'check' ), 35 );
	}

	/**
	 * What is stored.
	 *
	 * @return array home (address as of the last check), from (address before the last move),
	 *               moved (time of that move), folder (new name of the folder in Google Drive,
	 *               '' when it was not renamed), folder_try (time of the last try to rename it),
	 *               hub (1 when the last report to the hub worked), reported (time of the last
	 *               report), report (error of that report, '' when it worked).
	 */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'home'       => '',
				'from'       => '',
				'moved'      => 0,
				'folder'     => '',
				'folder_try' => 0,
				'hub'        => 0,
				'reported'   => 0,
				'report'     => '',
			),
			is_array( $s ) ? $s : array()
		);
	}

	/**
	 * Whether the hub has been quiet for more than 26 hours. A fresh link counts from the moment
	 * it was made.
	 *
	 * @param array|null $link Link to the hub.
	 * @return int Time of the last request of the hub (or of the link), 0 when it is not quiet.
	 */
	public static function hub_quiet( $link ) {
		if ( ! $link ) {
			return 0;
		}
		$last = max( (int) $link['seen'], (int) $link['since'] );
		return $last && time() - $last > self::QUIET ? $last : 0;
	}

	/**
	 * Every five minutes: compare the address, report it to the hub when needed and give the
	 * folder in Google Drive the new name after a move.
	 */
	public static function check() {
		$s      = self::state();
		$now    = home_url();
		$from   = '' !== (string) $s['home'] && ! Hub_Link::same( $s['home'], $now ) ? (string) $s['home'] : '';
		$recent = '' !== (string) $s['from'] && time() - (int) $s['moved'] < self::SHOW;
		$link   = Hub_Link::get();
		$due    = '' !== $from || self::hub_quiet( $link ) || ( $recent && ! $s['hub'] );
		$told   = false;
		if ( $link && $due && time() - (int) $s['reported'] > self::RETRY ) {
			$s['reported'] = time();
			try {
				$r           = Hub_Link::report_address();
				$s['report'] = '';
				$told        = true;
				if ( '' === $from && '' !== $r['old'] && ! Hub_Link::same( $r['old'], $now ) ) {
					$from = $r['old'];
				}
			} catch ( \Throwable $e ) {
				$s['report'] = $e->getMessage();
			}
		}
		if ( '' !== $from && ! ( $recent && Hub_Link::same( $s['from'], $from ) ) ) {
			$s['from']       = $from;
			$s['moved']      = time();
			$s['folder']     = '';
			$s['folder_try'] = 0;
			$s['hub']        = 0;
			$recent          = true;
		}
		if ( $told ) {
			$s['hub'] = 1;
		}
		if ( $recent && '' === (string) $s['folder'] && time() - (int) $s['folder_try'] > self::RETRY ) {
			$s['folder_try'] = time();
			try {
				$s['folder'] = Google::rename_after_move( (string) $s['from'] );
			} catch ( \Throwable $e ) {
				/* translators: %s: error message */
				Runs::note_error( sprintf( __( 'Renaming the folder in Google Drive after the move: %s', 'bck-mcp' ), $e->getMessage() ) );
			}
		}
		$s['home'] = $now;
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Sentence for the pages after a move, for 14 days.
	 *
	 * @return string '' without a recent move.
	 */
	public static function move_text() {
		$s = self::state();
		if ( '' === (string) $s['from'] || time() - (int) $s['moved'] > self::SHOW ) {
			return '';
		}
		/* translators: 1: old address, e.g. staging.example.com, 2: new address, e.g. example.com */
		$text = sprintf( __( 'This site has moved: before %1$s, now %2$s.', 'bck-mcp' ), Hub_Link::plain( $s['from'] ), Hub_Link::label() );
		$link = Hub_Link::get();
		if ( $link ) {
			$text .= ' ' . ( $s['hub']
				/* translators: %s: address of the hub, e.g. my-site.com */
				? sprintf( __( 'The hub %s knows the new address.', 'bck-mcp' ), $link['hub_label'] )
				/* translators: %s: address of the hub, e.g. my-site.com */
				: sprintf( __( 'The hub %s does not know the new address yet. bck-mcp tells it as soon as the hub can be reached.', 'bck-mcp' ), $link['hub_label'] ) );
		}
		if ( '' !== (string) $s['folder'] ) {
			/* translators: %s: folder in Google Drive, e.g. bck-mcp/example.com */
			$text .= ' ' . sprintf( __( 'The folder in Google Drive is now called %s.', 'bck-mcp' ), Google::ROOT_NAME . '/' . $s['folder'] );
		}
		return $text;
	}

	/**
	 * Sentence when the hub has been quiet for more than 26 hours.
	 *
	 * @param array|null $link Link to the hub.
	 * @return string '' while the hub asks as usual.
	 */
	public static function quiet_text( $link ) {
		$last = self::hub_quiet( $link );
		if ( ! $last ) {
			return '';
		}
		if ( $link['seen'] ) {
			/* translators: 1: address of the hub, e.g. my-site.com, 2: day and time, e.g. yesterday at 07:00 */
			$text = sprintf( __( 'The hub %1$s has not asked this site since %2$s.', 'bck-mcp' ), $link['hub_label'], Hub::when( $last ) );
		} else {
			/* translators: %s: address of the hub, e.g. my-site.com */
			$text = sprintf( __( 'The hub %s has not asked this site yet.', 'bck-mcp' ), $link['hub_label'] );
		}
		$s = self::state();
		if ( $s['reported'] && '' !== (string) $s['report'] ) {
			/* translators: %s: error message */
			$text .= ' ' . sprintf( __( 'bck-mcp tells it the address of this site every 6 hours. The last try failed: %s', 'bck-mcp' ), $s['report'] );
		}
		return $text;
	}
}

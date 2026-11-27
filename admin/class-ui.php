<?php
/**
 * Shared parts of the admin pages: title card, status cards, section cards, chips and dates.
 * Every method returns HTML built from escaped parts.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin building blocks.
 */
class Ui {

	/**
	 * Word for a state, also read out to screen readers on status cards.
	 *
	 * @param string $state ok | busy | new | warn | bad | info.
	 * @return string
	 */
	public static function state_label( $state ) {
		switch ( $state ) {
			case 'ok':
				return _x( 'OK', 'status chip', 'bck-mcp' );
			case 'busy':
				return _x( 'Running', 'status chip', 'bck-mcp' );
			case 'new':
				return _x( 'New', 'status chip', 'bck-mcp' );
			case 'warn':
				return _x( 'Check', 'status chip', 'bck-mcp' );
			case 'bad':
				return _x( 'Problem', 'status chip', 'bck-mcp' );
			default:
				return _x( 'Info', 'status chip', 'bck-mcp' );
		}
	}

	/**
	 * Date in the format of the site language.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function date( $time ) {
		return wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $time );
	}

	/**
	 * Date and time (24 h).
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function date_time( $time ) {
		return wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), (int) $time );
	}

	/**
	 * Day and month without the year.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function short_date( $time ) {
		return wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), (int) $time );
	}

	/**
	 * Day and month without the year, then the time (24 h).
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function short_date_time( $time ) {
		return wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ) . ' H:i', (int) $time );
	}

	/**
	 * Short weekday, date and time (24 h), e.g. "Sat 2026-11-21, 01:42".
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function day_date_time( $time ) {
		return wp_date( 'D ' . _x( 'Y-m-d', 'date format', 'bck-mcp' ) . ', H:i', (int) $time );
	}

	/**
	 * Weekday, short date and time, e.g. "Sat 11/21 01:42".
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function day_short_date_time( $time ) {
		return wp_date( 'D ', (int) $time ) . self::short_date_time( $time );
	}

	/**
	 * Small state chip.
	 *
	 * @param string $status ok | busy | new | warn | bad | info.
	 * @param string $label  Text.
	 * @return string
	 */
	public static function chip( $status, $label ) {
		$status = in_array( $status, array( 'ok', 'busy', 'new', 'warn', 'bad', 'info' ), true ) ? $status : 'info';
		return '<span class="bck-chip bck-chip-' . $status . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * White title card with the purpose of the page and the version. The marker after it tells
	 * WordPress where to put admin notices.
	 *
	 * @param string $title Page title.
	 * @param string $text  Purpose of the page.
	 * @return string
	 */
	public static function title( $title, $text ) {
		return '<header class="bck-title"><h1>' . esc_html( $title ) . '</h1>'
			. ( '' !== $text ? '<p>' . esc_html( $text ) . '</p>' : '' )
			. '<p class="bck-title-meta">bck-mcp ' . esc_html( VERSION ) . '</p></header>'
			. '<hr class="wp-header-end">';
	}

	/**
	 * One status card: symbol and name on top, the value large below, a detail line under it.
	 * The name sits in a row shared with the other cards of the row, so all values start on
	 * one line even when a name needs two.
	 *
	 * @param array $c label (what the card is about), state (ok | warn | bad | '' for neutral),
	 *                 icon (Dashicon name without "dashicons-"), value, text (optional),
	 *                 id (optional).
	 * @return string
	 */
	public static function stat( $c ) {
		$state = isset( $c['state'] ) && in_array( (string) $c['state'], array( 'ok', 'warn', 'bad' ), true ) ? (string) $c['state'] : '';
		$id    = ! empty( $c['id'] ) ? ' id="' . esc_attr( $c['id'] ) . '"' : '';
		$value = (string) $c['value'];
		// Screen readers hear the state after the name, unless the value already says it. Both
		// words come from the same language, so the comparison holds in every language.
		$word = '' !== $state ? self::state_label( $state ) : '';
		$sr   = '' !== $state && false === stripos( $value, $word ) ? '<span class="screen-reader-text">, ' . esc_html( $word ) . '</span>' : '';
		return '<div class="bck-stat' . ( '' !== $state ? ' bck-stat--' . $state : '' ) . '"' . $id . '>'
			. '<span class="bck-stat-icon" aria-hidden="true"><span class="dashicons dashicons-' . esc_attr( $c['icon'] ) . '"></span></span>'
			. '<h3>' . esc_html( $c['label'] ) . $sr . '</h3>'
			. '<div class="bck-stat-body"><p class="bck-stat-value">' . esc_html( $value ) . '</p>'
			. ( isset( $c['text'] ) && '' !== $c['text'] ? '<p class="bck-stat-text">' . esc_html( $c['text'] ) . '</p>' : '' )
			. '</div></div>';
	}

	/**
	 * Row of status cards.
	 *
	 * @param array $cards Cards, see stat().
	 * @return string
	 */
	public static function stats( $cards ) {
		return self::stats_row( implode( '', array_map( array( __CLASS__, 'stat' ), $cards ) ) );
	}

	/**
	 * Row around finished status cards. The outer box measures the space, so the row can choose
	 * its columns from its own width (4 cards: 4, 2 or 1 columns; 5 cards: 5, 3 + 2 or 1).
	 *
	 * @param string $html Cards from stat().
	 * @return string
	 */
	public static function stats_row( $html ) {
		return '<div class="bck-stats-box"><div class="bck-stats">' . $html . '</div></div>';
	}

	/**
	 * Start of a section card. Actions (buttons) sit on the right of the header line.
	 *
	 * @param string $id      Element id or ''.
	 * @param string $title   Heading.
	 * @param string $actions HTML of the actions or ''.
	 * @return string
	 */
	public static function open( $id, $title, $actions = '' ) {
		return '<section class="bck-section"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>'
			. '<div class="bck-section-head"><h2>' . esc_html( $title ) . '</h2>'
			. ( '' !== $actions ? '<div class="bck-section-actions">' . $actions . '</div>' : '' )
			. '</div><div class="bck-section-body">';
	}

	/**
	 * End of a section card.
	 *
	 * @return string
	 */
	public static function close() {
		return '</div></section>';
	}

	/**
	 * Explanation below a section header.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function lead( $text ) {
		return '<p class="bck-lead">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Line of a state list: chip, then the text with a hanging indent.
	 *
	 * @param string $chip HTML of the chip.
	 * @param string $html HTML of the text (escaped by the caller).
	 * @return string
	 */
	public static function status_item( $chip, $html ) {
		return '<li>' . $chip . '<span>' . $html . '</span></li>';
	}

	/**
	 * One row of a list of facts: the name, what holds, and what can be done about it.
	 *
	 * @param string $name    Name of the row.
	 * @param string $html    HTML of the value (escaped by the caller).
	 * @param string $actions HTML of the buttons or ''.
	 * @param string $id      Element id or ''.
	 * @return string
	 */
	public static function row( $name, $html, $actions = '', $id = '' ) {
		return '<div class="bck-row"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '><div class="bck-row-name">' . esc_html( $name ) . '</div>'
			. '<div class="bck-row-value">' . $html . '</div>'
			. '<div class="bck-row-act">' . $actions . '</div></div>';
	}

	/**
	 * List around rows from row().
	 *
	 * @param string $html Rows.
	 * @return string
	 */
	public static function rows( $html ) {
		return '<div class="bck-rows">' . $html . '</div>';
	}

	/**
	 * Table in a wrapper that scrolls sideways inside its card.
	 *
	 * @param string $inner HTML inside the table element.
	 * @param string $class Extra class.
	 * @return string
	 */
	public static function table( $inner, $class = '' ) {
		return '<div class="bck-table-wrap"><table class="bck-table' . ( '' !== $class ? ' ' . esc_attr( $class ) : '' ) . '">' . $inner . '</table></div>';
	}
}

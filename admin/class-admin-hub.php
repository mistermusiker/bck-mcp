<?php
/**
 * Page "All sites" of the hub, the first page of the menu there: the sites and, below them, the
 * hub itself (morning check, mails, switching it off). And the section "Hub" on the settings
 * page of every site (switch the hub on, or show and change the link to a hub).
 *
 * Rules for the page: answer "is everything fine?" first; every state as a whole sentence with
 * colour, symbol and word; every warning says whether something is lost and what to do; buttons
 * that do not work right now say why; nothing dangerous in the hub, what changes something is
 * confirmed on the site itself.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin parts of the hub.
 */
class Admin_Hub {

	const SLUG  = 'bck-mcp-sites';
	const NONCE = 'bck_mcp_hub';

	/**
	 * Symbols of the states, shown with the word.
	 *
	 * @var array
	 */
	const SYMBOLS = array(
		'ok'   => '✓',
		'busy' => '↻',
		'new'  => '+',
		'warn' => '!',
		'bad'  => '×',
	);

	/**
	 * AJAX hooks.
	 */
	public static function init() {
		$actions = array( 'refresh', 'summary', 'start', 'schedule', 'add', 'pair_status', 'pair_cancel', 'remove', 'enable', 'disable', 'mail', 'pair_info', 'pair_confirm', 'unlink', 'rights', 'adopt', 'update', 'github' );
		foreach ( $actions as $a ) {
			add_action( 'wp_ajax_bck_mcp_hub_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_post_bck_mcp_hub_left_seen', array( __CLASS__, 'post_left_seen' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Page "All sites"                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * The sentence on top of the page. The sites it names link to their details; with only one
	 * site named, a button "Show details" opens them as well.
	 *
	 * @param array $all List of array( site, ev ).
	 * @return string HTML.
	 */
	public static function summary_html( $all ) {
		$by   = array(
			'ok'   => array(),
			'busy' => array(),
			'new'  => array(),
			'warn' => array(),
			'bad'  => array(),
		);
		$safe = true;
		$news = array(); // Evaluations of the newly connected sites, in the order of $by['new'].
		foreach ( $all as $x ) {
			$level          = isset( $by[ $x['ev']['level'] ] ) ? $x['ev']['level'] : 'warn';
			$by[ $level ][] = $x['site'];
			if ( 'new' === $level ) {
				$news[] = $x['ev'];
			}
			if ( 'warn' === $level && ! $x['ev']['safe'] ) {
				$safe = false;
			}
		}
		$n     = count( $all );
		$text  = '';
		$named = array();
		if ( $by['bad'] ) {
			$level = 'bad';
			$named = $by['bad'];
			/* translators: 1: number of sites, 2: list of site addresses */
			$title = _n( '%1$s site has a problem with its backup: %2$s.', '%1$s sites have a problem with their backups: %2$s.', count( $named ), 'bck-mcp' );
		} elseif ( $by['warn'] ) {
			$level = 'warn';
			$named = $by['warn'];
			/* translators: 1: number of sites, 2: list of site addresses */
			$title = _n( '%1$s site needs checking: %2$s.', '%1$s sites need checking: %2$s.', count( $named ), 'bck-mcp' );
			if ( $safe ) {
				$text .= _n( 'There is a current backup of this site, though.', 'There is a current backup of each of these sites, though.', count( $named ), 'bck-mcp' ) . ' ';
			}
		} elseif ( $by['new'] ) {
			// Nothing is wrong: the first backup is due. The sentence asks for it.
			$level = 'new';
			$named = $by['new'];
			/* translators: 1: number of sites, 2: list of site addresses */
			$title = _n( '%2$s is newly connected and has no backup yet.', '%1$s sites are newly connected and have no backup yet: %2$s.', count( $named ), 'bck-mcp' );
			if ( 1 === count( $named ) ) {
				$text .= ( $news[0]['can_start']
					? __( 'Make the first backup now.', 'bck-mcp' )
					: __( 'Make the first backup on the site itself, under bck-mcp, Backups.', 'bck-mcp' ) ) . ' ';
				if ( $news[0]['schedule']['on'] && '' !== $news[0]['schedule']['time'] ) {
					/* translators: %s: time, e.g. 02:00 */
					$text .= sprintf( __( 'Otherwise the schedule of the site makes it in the night at %s.', 'bck-mcp' ), $news[0]['schedule']['time'] ) . ' ';
				}
			} else {
				$text .= __( 'Make the first backups now, with “Back up now” in each row.', 'bck-mcp' ) . ' ';
			}
		} elseif ( $by['busy'] ) {
			$level = 'busy';
			$named = $by['busy'];
			/* translators: 1: number of sites, 2: list of site addresses */
			$title = _n( '%1$s site is making a backup right now: %2$s.', '%1$s sites are making a backup right now: %2$s.', count( $named ), 'bck-mcp' );
		} else {
			$level = 'ok';
			if ( 1 === $n ) {
				$title = __( 'The backups of the site are fine.', 'bck-mcp' );
			} else {
				/* translators: %s: number of sites */
				$title = sprintf( _n( 'The backups of %s site are fine.', 'The backups of all %s sites are fine.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			}
		}
		$title = $named
			? sprintf( esc_html( $title ), esc_html( number_format_i18n( count( $named ) ) ), self::site_links( $named ) )
			: esc_html( $title );
		if ( in_array( $level, array( 'bad', 'warn' ), true ) && $by['new'] ) {
			/* translators: %s: list of site addresses, e.g. a.com, b.com and c.com */
			$text .= sprintf( _n( '%s is newly connected and has no backup yet.', '%s are newly connected and have no backup yet.', count( $by['new'] ), 'bck-mcp' ), wp_sprintf( '%l', wp_list_pluck( $by['new'], 'label' ) ) ) . ' ';
		}
		if ( in_array( $level, array( 'bad', 'warn', 'new' ), true ) && $by['busy'] ) {
			/* translators: %s: list of site addresses, e.g. a.com, b.com and c.com */
			$text .= sprintf( _n( '%s is making a backup right now.', '%s are making a backup right now.', count( $by['busy'] ), 'bck-mcp' ), wp_sprintf( '%l', wp_list_pluck( $by['busy'], 'label' ) ) ) . ' ';
		}
		if ( 'ok' !== $level && $by['ok'] ) {
			/* translators: %s: list of site addresses, e.g. a.com, b.com and c.com */
			$text .= sprintf( _n( 'The backups of %s are fine.', 'The backups of %s are fine.', count( $by['ok'] ), 'bck-mcp' ), wp_sprintf( '%l', wp_list_pluck( $by['ok'], 'label' ) ) ) . ' ';
		}
		$hs = Hub::settings();
		if ( $hs['check_finished'] ) {
			/* translators: %s: day and time, e.g. today at 07:00 */
			$text .= sprintf( __( 'Morning check %s.', 'bck-mcp' ), Hub::when( (int) $hs['check_finished'] ) );
		} else {
			/* translators: %s: time, e.g. 07:00 */
			$text .= sprintf( __( 'The first morning check is at %s.', 'bck-mcp' ), Hub::CHECK_AT );
		}
		$button = '';
		if ( 1 === count( $named ) && 'new' === $level && $news[0]['can_start'] ) {
			// The button starts the first backup of that site, like "Back up now" in its row.
			$button = '<button type="button" class="button button-primary" data-hub-first="' . esc_attr( (string) $named[0]['id'] ) . '">' . esc_html__( 'Make the first backup now', 'bck-mcp' ) . '</button>';
		} elseif ( 1 === count( $named ) ) {
			$button = '<button type="button" class="button" data-hub-open="' . esc_attr( (string) $named[0]['id'] ) . '">' . esc_html__( 'Show details', 'bck-mcp' ) . '</button>';
		}
		return '<div class="bck-hub-summary bck-hub-summary--' . $level . '" role="status">'
			. '<span class="bck-hub-summary-icon" aria-hidden="true">' . self::SYMBOLS[ $level ] . '</span>'
			. '<div class="bck-hub-summary-body"><p class="bck-hub-summary-title">' . $title . '</p><p class="bck-hub-summary-text">' . esc_html( trim( $text ) ) . '</p></div>'
			. $button . '</div>';
	}

	/**
	 * Site addresses as links that open the details of the site on this page.
	 *
	 * @param array $sites Sites.
	 * @return string HTML.
	 */
	private static function site_links( $sites ) {
		$links = array();
		foreach ( $sites as $s ) {
			$links[] = '<a href="#bck-hub-d-' . esc_attr( (string) $s['id'] ) . '" data-hub-open="' . esc_attr( (string) $s['id'] ) . '">' . esc_html( (string) $s['label'] ) . '</a>';
		}
		return wp_sprintf( '%l', $links );
	}

	/**
	 * Chip with symbol and word.
	 *
	 * @param string $level ok | warn | bad.
	 * @return string HTML.
	 */
	private static function state_chip( $level ) {
		return Ui::chip( $level, self::SYMBOLS[ $level ] . ' ' . Ui::state_label( $level ) );
	}

	/**
	 * Row of one site and its details row.
	 *
	 * @param array $site Site.
	 * @param array $ev   Evaluation.
	 * @param bool  $open Details open.
	 * @return string HTML.
	 */
	public static function row_html( $site, $ev, $open = false ) {
		$id    = (string) $site['id'];
		$own   = Hub::SELF === $id;
		$sub   = $own ? __( 'this site, the hub', 'bck-mcp' ) : (string) $site['name'];
		$state = self::state_chip( $ev['level'] ) . '<span class="bck-hub-say" data-asking-label="' . esc_attr__( ' Asking …', 'bck-mcp' ) . '">' . esc_html( $ev['say'] ) . '</span>';
		if ( '' !== $ev['running'] ) {
			$state .= '<span class="bck-hub-running"><span class="bck-hub-pulse" aria-hidden="true"></span>' . esc_html( $ev['running'] ) . '</span>';
		}
		foreach ( $ev['hints'] as $hint ) {
			$state .= '<span class="bck-hub-info"><span aria-hidden="true">ⓘ</span> ' . esc_html( $hint ) . '</span>';
		}
		// Version from the last answer of the site (the page asks every minute while it is open).
		if ( '' !== (string) $site['version'] ) {
			$auto   = Hub::auto_text( is_array( $site['status'] ) ? $site['status'] : null );
			$state .= '<span class="bck-hub-info bck-hub-version"><span aria-hidden="true">ⓘ</span> bck-mcp v' . esc_html( $site['version'] ) . ( '' !== $auto ? ', ' . esc_html( $auto ) : '' ) . '</span>';
		}
		if ( $ev['newest'] ) {
			$kind = 'full' === $ev['kind'] ? __( 'Full backup', 'bck-mcp' ) : ( 'daily' === $ev['kind'] ? __( 'Daily backup', 'bck-mcp' ) : '' );
			$last = esc_html( Hub::when( (int) $ev['newest'] ) ) . '<span class="bck-sub">' . esc_html( trim( $kind . ( $ev['bytes'] ? ', ' . Selftest::size( $ev['bytes'] ) : '' ), ', ' ) ) . '</span>';
		} else {
			$last = '<span class="bck-sub">' . esc_html_x( 'none yet', 'last backup of a site', 'bck-mcp' ) . '</span>';
		}
		$start  = '<button type="button" class="button bck-hub-start' . ( $ev['can_start'] ? '' : ' is-blocked' ) . '" data-hub-start="' . esc_attr( $id ) . '" data-label="' . esc_attr( $site['label'] ) . '" data-left="' . (int) $ev['left'] . '"'
			. ( 'first' === $ev['code'] ? ' data-first="1"' : '' )
			. ( $ev['can_start'] ? '' : ' aria-disabled="true" data-why="' . esc_attr( $ev['why'] ) . '" title="' . esc_attr( $ev['why'] ) . '"' ) . '>' . esc_html__( 'Back up now', 'bck-mcp' ) . '</button>';
		// Always there, so it is clear that bck-mcp can be updated from here; greyed when there is
		// no newer version or it is not possible, with the reason on a click. A site that only
		// waits for the hub is not greyed: its button updates the hub first, then the site.
		$u      = $ev['update'];
		$ready  = $u['can'] || ( $u['newer'] && $u['hub_first'] );
		$update = '<button type="button" class="button bck-hub-update' . ( $ready ? '' : ' is-blocked' ) . '" data-hub-update="' . esc_attr( $id ) . '" data-label="' . esc_attr( $site['label'] ) . '"'
			. ' data-from="' . esc_attr( $site['version'] ) . '" data-version="' . esc_attr( $u['version'] ) . '"' . ( $u['newer'] && $u['hub_first'] ? ' data-hub-first-update="1"' : '' )
			. ( $ready ? '' : ' aria-disabled="true" data-title="' . esc_attr( $u['title'] ) . '" data-why="' . esc_attr( $u['why'] ) . '" title="' . esc_attr( $u['why'] ) . '"' ) . '>'
			/* translators: %s: version, e.g. 0.9.14 */
			. esc_html( $u['newer'] ? sprintf( __( 'Update to %s', 'bck-mcp' ), $u['version'] ) : _x( 'Update', 'button: update bck-mcp on a site', 'bck-mcp' ) ) . '</button>';
		$toggle = '<button type="button" class="button bck-hub-toggle" data-hub-toggle aria-expanded="' . ( $open ? 'true' : 'false' ) . '" aria-controls="bck-hub-d-' . esc_attr( $id ) . '">' . esc_html__( 'Details', 'bck-mcp' ) . '<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>';
		return '<tr class="bck-hub-row" data-site="' . esc_attr( $id ) . '" data-level="' . esc_attr( $ev['level'] ) . '" data-running="' . ( '' !== $ev['running'] ? '1' : '0' ) . '">'
			. '<th scope="row"><span class="bck-hub-name">' . esc_html( $site['label'] ) . '</span>' . ( '' !== $sub ? '<span class="bck-sub">' . esc_html( $sub ) . '</span>' : '' ) . '</th>'
			. '<td class="bck-hub-state">' . $state . '</td>'
			. '<td class="bck-nowrap bck-hub-last" data-label="' . esc_attr__( 'Last backup: ', 'bck-mcp' ) . '">' . $last . '</td>'
			. '<td class="bck-row-actions"><div class="bck-hub-buttons">' . $update . $start . $toggle . '</div></td></tr>'
			. '<tr class="bck-hub-detail" id="bck-hub-d-' . esc_attr( $id ) . '" data-detail="' . esc_attr( $id ) . '"' . ( $open ? '' : ' hidden' ) . '><td colspan="4">' . self::detail_html( $site, $ev ) . '</td></tr>';
	}

	/**
	 * Details of one site: what is going on, what to do, the last seven nights, facts, buttons.
	 *
	 * @param array $site Site.
	 * @param array $ev   Evaluation.
	 * @return string HTML.
	 */
	private static function detail_html( $site, $ev ) {
		$id     = (string) $site['id'];
		$todo   = $ev['todo']
			? '<ol>' . implode( '', array_map( function ( $t ) { return '<li>' . esc_html( $t ) . '</li>'; }, $ev['todo'] ) ) . '</ol>'
			: '<p>' . esc_html__( 'Nothing.', 'bck-mcp' ) . '</p>';
		$nights = '';
		foreach ( $ev['nights'] as $n ) {
			$nights .= '<span class="bck-hub-night' . ( $n['ok'] ? ' is-ok' : '' ) . '" title="' . esc_attr( $n['ok'] ? __( 'backed up', 'bck-mcp' ) : __( 'no backup', 'bck-mcp' ) ) . '">' . esc_html( wp_date( 'D', (int) $n['day'] ) ) . ' ' . ( $n['ok'] ? '✓' : '·' ) . '</span>';
		}
		$facts = '';
		foreach ( $ev['facts'] as $f ) {
			$facts .= '<div><dt>' . esc_html( $f['label'] ) . '</dt><dd>' . ( isset( $f['rights'] ) ? self::rights_list( $f['rights'] ) : esc_html( $f['text'] ) ) . '</dd></div>';
		}
		$buttons = '<button type="button" class="button" data-hub-refresh="' . esc_attr( $id ) . '">' . esc_html__( 'Ask again', 'bck-mcp' ) . '</button>';
		if ( $ev['schedule']['can'] ) {
			$on       = $ev['schedule']['on'];
			$buttons .= '<button type="button" class="button' . ( $on ? '' : ' button-primary' ) . '" data-hub-schedule="' . esc_attr( $id ) . '" data-label="' . esc_attr( $site['label'] ) . '"'
				. ' data-on="' . ( $on ? '1' : '0' ) . '" data-time="' . esc_attr( $on && '' !== $ev['schedule']['time'] ? $ev['schedule']['time'] : Hub::suggest_time() ) . '">'
				. ( $on ? esc_html__( 'Change time', 'bck-mcp' ) : esc_html__( 'Turn schedule on', 'bck-mcp' ) ) . '</button>';
		}
		if ( '' !== (string) $site['backups_url'] ) {
			$buttons .= Hub::SELF === $id
				? '<a class="button" href="' . esc_url( $site['backups_url'] ) . '">' . esc_html__( 'Go to Backups', 'bck-mcp' ) . '</a>'
				: '<a class="button" href="' . esc_url( $site['backups_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open site', 'bck-mcp' ) . '<span class="dashicons dashicons-external" aria-hidden="true"></span></a>';
		}
		$buttons .= '<a class="button" href="' . esc_url( Admin_Rescue::sheet_url( Hub::SELF === $id ? '' : $id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Emergency sheet', 'bck-mcp' ) . '</a>';
		if ( Hub::SELF !== $id ) {
			$buttons .= '<button type="button" class="button bck-hub-remove" data-hub-remove="' . esc_attr( $id ) . '" data-label="' . esc_attr( $site['label'] ) . '">' . esc_html__( 'Remove site', 'bck-mcp' ) . '</button>';
		}
		return '<div class="bck-hub-panel">'
			. '<div class="bck-hub-panel-col"><h3>' . esc_html__( 'What is going on?', 'bck-mcp' ) . '</h3><p>' . esc_html( $ev['what'] ) . '</p></div>'
			. '<div class="bck-hub-panel-col"><h3>' . esc_html__( 'What you can do', 'bck-mcp' ) . '</h3>' . $todo . '</div>'
			. '<div class="bck-hub-panel-wide"><span class="bck-hub-nights-label">' . esc_html__( 'Last 7 nights', 'bck-mcp' ) . '</span><span class="bck-hub-nights">' . $nights . '</span></div>'
			. ( '' !== $facts ? '<dl class="bck-hub-facts">' . $facts . '</dl>' : '' )
			. '<div class="bck-hub-panel-actions">' . $buttons . '</div>'
			. '</div>';
	}

	/**
	 * Section "Hub" below the sites: what the hub does every morning, where its mails go and the
	 * button that switches it off. Changes are made in dialogs.
	 *
	 * @return string HTML.
	 */
	private static function hub_section() {
		$hs    = Hub::settings();
		$n     = count( Hub::ids() ) - 1;
		$state = __( 'This site is the hub.', 'bck-mcp' );
		if ( $n ) {
			/* translators: %s: number of connected sites */
			$state = sprintf( _n( 'This site is the hub for %s more site.', 'This site is the hub for %s more sites.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
		}
		/* translators: %s: time of the morning check, e.g. 07:00 */
		$check = esc_html( sprintf( __( 'Every morning at %s the hub checks every site, also in Google Drive itself, and sends a mail when one falls silent. A weekly summary arrives on Mondays.', 'bck-mcp' ), Hub::CHECK_AT ) )
			. '<span class="bck-sub">' . esc_html__( 'It also calls the connected sites every 5 minutes so that their nightly backup starts on time; for this only the hub needs a cron job.', 'bck-mcp' ) . '</span>';
		/* translators: %s: mail address */
		$mail = sprintf( esc_html__( 'to %s', 'bck-mcp' ), '<strong>' . esc_html( Hub::recipient() ) . '</strong>' )
			. '<span class="bck-sub">' . esc_html__( 'Weekly summary and notifications. The sites keep sending their own notifications themselves, to their own recipients.', 'bck-mcp' ) . '</span>';
		$rows = Ui::row( __( 'Morning check', 'bck-mcp' ), $check )
			. Ui::row(
				__( 'Hub mails', 'bck-mcp' ),
				$mail,
				'<button type="button" class="button" id="bck-hub-mail-change" data-mail="' . esc_attr( (string) $hs['mail'] ) . '" data-default="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">' . esc_html__( 'Change', 'bck-mcp' ) . '</button>'
			)
			. Ui::row(
				__( 'Hub', 'bck-mcp' ),
				esc_html( $state ),
				'<button type="button" class="button" id="bck-hub-disable">' . esc_html__( 'Switch hub off', 'bck-mcp' ) . '</button>'
			);
		return Ui::open( 'bck-hub', __( 'Hub', 'bck-mcp' ) ) . Ui::rows( $rows ) . Ui::close();
	}

	/**
	 * Button above the sites that updates every site that can be updated, the hub first. Only
	 * from two sites on; for one the button in its row is enough.
	 *
	 * @param array $all Sites with evaluation (Hub::all()).
	 * @return string HTML, '' when fewer than two sites can be updated.
	 */
	private static function update_all_button( $all ) {
		$own     = false;
		$version = '';
		$n       = 0;
		foreach ( $all as $x ) {
			$u = $x['ev']['update'];
			if ( $u['newer'] && $u['can'] && Hub::SELF === (string) $x['site']['id'] ) {
				$own = true;
			}
		}
		foreach ( $all as $x ) {
			$u = $x['ev']['update'];
			if ( $u['newer'] && ( $u['can'] || ( $own && $u['hub_first'] ) ) ) {
				$version = $u['version'];
				++$n;
			}
		}
		if ( $n < 2 ) {
			return '';
		}
		/* translators: 1: number of sites, 2: version, e.g. 0.9.14 */
		$text = sprintf( _n( 'Update %1$s site to %2$s', 'Update %1$s sites to %2$s', $n, 'bck-mcp' ), number_format_i18n( $n ), $version );
		return '<button type="button" class="button" id="bck-hub-update-all">' . esc_html( $text ) . '</button>';
	}

	/**
	 * Line above the sites: the newest version of bck-mcp published on GitHub, and how many
	 * sites run an older one. Only published versions can be updated from here. It is the
	 * first line of the section (the lead sentence was dropped in 0.9.17).
	 *
	 * @param array $all Sites with evaluation (Hub::all()).
	 * @return string HTML.
	 */
	private static function release_line( $all ) {
		$info  = Updater::info();
		$again = ' <button type="button" class="button-link" id="bck-hub-github">' . esc_html__( 'Ask GitHub again', 'bck-mcp' ) . '</button>';
		if ( ! $info ) {
			return '<p class="bck-hint bck-hub-release">' . esc_html__( 'GitHub cannot be reached right now, or the newest version there has no valid signature. Which version is the newest is therefore unknown.', 'bck-mcp' ) . $again . '</p>';
		}
		$n     = 0; // Sites with an older version.
		$ready = 0; // Of these, the ones whose button works (the hub first where needed).
		foreach ( $all as $x ) {
			$u      = $x['ev']['update'];
			$n     += $u['newer'] ? 1 : 0;
			$ready += $u['newer'] && ( $u['can'] || $u['hub_first'] ) ? 1 : 0;
		}
		$date = '';
		if ( ! empty( $info['released'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $info['released'] ) ) {
			$date = wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) strtotime( $info['released'] . ' 12:00:00' ) );
		}
		$text = '' !== $date
			/* translators: 1: version, e.g. 0.9.14, 2: date */
			? sprintf( __( 'Newest published version of bck-mcp on GitHub: %1$s from %2$s.', 'bck-mcp' ), $info['version'], $date )
			/* translators: %s: version, e.g. 0.9.14 */
			: sprintf( __( 'Newest published version of bck-mcp on GitHub: %s.', 'bck-mcp' ), $info['version'] );
		if ( $n && $ready === $n ) {
			/* translators: %s: number of sites */
			$text .= ' ' . sprintf( _n( '%s site runs an older version.', '%s sites run an older version.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
		} elseif ( $n ) {
			/* translators: 1: number of sites with an older version, 2: number of them that can be updated from here */
			$text .= ' ' . sprintf( _n( '%1$s site runs an older version.', '%1$s sites run an older version.', $n, 'bck-mcp' ), number_format_i18n( $n ) )
				/* translators: %s: number of sites */
				. ' ' . sprintf( _n( '%s of them can be updated from here; for the others the greyed button says why.', '%s of them can be updated from here; for the others the greyed button says why.', $ready, 'bck-mcp' ), number_format_i18n( $ready ) );
		} else {
			$text .= ' ' . __( 'No site runs an older version, so there is nothing to update here.', 'bck-mcp' );
		}
		return '<p class="bck-hint bck-hub-release">' . esc_html( $text ) . $again . '</p>';
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		echo '<div class="wrap bck-wrap bck-hub-page">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		/* translators: %s: time of the morning check, e.g. 07:00 */
		echo Ui::title( __( 'All sites', 'bck-mcp' ), sprintf( __( 'The state of the backups of all connected sites on one page. The hub checks every morning at %s, also in Google Drive itself, and sends a mail when a site falls silent.', 'bck-mcp' ), Hub::CHECK_AT ) );
		echo Admin::notices();
		if ( ! Hub::enabled() ) {
			$where = '<a href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-hub' ) ) . '">' . esc_html__( 'Settings, Hub', 'bck-mcp' ) . '</a>';
			echo Ui::open( '', __( 'Hub switched off', 'bck-mcp' ) )
				/* translators: %s: link to the settings section Hub */
				. '<p>' . sprintf( esc_html__( 'This site is not a hub at the moment. You can switch it on under %s.', 'bck-mcp' ), $where ) . '</p>'
				. Ui::close();
			echo '</div>';
			return;
		}
		// A site added a moment ago has not been asked yet. Ask it now, so the page shows its real
		// state at once and not "The hub has not asked yet".
		foreach ( Hub::ids() as $id ) {
			$s = Hub::site( $id );
			if ( $s && Hub::SELF !== $id && ! is_array( $s['status'] ) && ! (int) $s['last_try'] ) {
				try {
					Hub::refresh( $id, true, true );
				} catch ( \Throwable $e ) {
					continue; // The row then says that the hub has not asked yet.
				}
			}
		}
		$all  = Hub::all();
		$rows = '';
		foreach ( $all as $x ) {
			$rows .= self::row_html( $x['site'], $x['ev'] );
		}
		echo '<div id="bck-hub-summary">' . self::summary_html( $all ) . '</div>';
		$suggest = Hub::suggest_time();
		echo Ui::open( 'bck-hub-sites', __( 'Sites', 'bck-mcp' ), self::update_all_button( $all ) . '<button type="button" class="button button-primary" id="bck-hub-add" data-suggest="' . esc_attr( $suggest ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' . esc_html__( 'Add site', 'bck-mcp' ) . '</button>' );
		echo self::release_line( $all );
		echo Ui::table( '<thead><tr><th>' . esc_html__( 'Site', 'bck-mcp' ) . '</th><th>' . esc_html_x( 'State', 'column of the hub table', 'bck-mcp' ) . '</th><th>' . esc_html__( 'Last backup', 'bck-mcp' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'bck-mcp' ) . '</span></th></tr></thead><tbody>' . $rows . '</tbody>', 'bck-hub-table' );
		if ( count( $all ) < 2 ) {
			echo '<div class="bck-hub-empty"><p><strong>' . esc_html__( 'No other site connected yet.', 'bck-mcp' ) . '</strong> '
				/* translators: %s: version number, e.g. 0.7.0 */
				. esc_html( sprintf( __( 'Add the first one. All you need is its address and your login to the WP admin of that site. It must run bck-mcp %s or newer and be connected to Google Drive.', 'bck-mcp' ), Hub_Link::MIN_PEER ) ) . '</p>'
				. '<p><button type="button" class="button button-primary" data-hub-add-again data-suggest="' . esc_attr( $suggest ) . '">' . esc_html__( 'Add site', 'bck-mcp' ) . '</button></p></div>';
		}
		echo '<p class="bck-hint">' . esc_html__( 'While this page is open, the hub asks every site for its state every minute and looks into Google Drive itself at most every five minutes. “Back up now” starts a backup on the site and then uploads it to Google Drive. The hub can turn on the schedule of a site and change its time; turning it off is only possible on the site itself. Deleting, downloading and opening a backup as a test are also only available there.', 'bck-mcp' ) . '</p>';
		echo Ui::close();
		echo self::hub_section();
		// phpcs:enable
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Section "Hub" on the settings page                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Row "Hub" of the page Settings. On the hub: the link to the page All sites. On a site that
	 * belongs to a hub: the connection, what the hub may do, and the buttons to change that or
	 * to disconnect. On a single site: the button that makes it a hub.
	 *
	 * @return string HTML.
	 */
	public static function settings_row() {
		$html    = '';
		$actions = '';
		$link    = Hub_Link::get();
		if ( Hub::enabled() ) {
			$n     = count( Hub::ids() ) - 1;
			$first = __( 'This site is the hub.', 'bck-mcp' );
			if ( $n ) {
				/* translators: %s: number of connected sites */
				$first = sprintf( _n( 'This site is the hub for %s more site.', 'This site is the hub for %s more sites.', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			}
			$html    = esc_html( $first ) . '<span class="bck-sub">' . esc_html__( 'The morning check, the hub mails and switching the hub off are on the page All sites.', 'bck-mcp' ) . '</span>';
			$actions = '<a class="button" href="' . esc_url( Admin::url( self::SLUG, 'bck-hub' ) ) . '">' . esc_html__( 'Go to All sites', 'bck-mcp' ) . '</a>';
		} elseif ( $link ) {
			if ( $link['seen'] ) {
				/* translators: %s: day and time, e.g. today at 07:00 */
				$seen = sprintf( __( 'Last checked %s.', 'bck-mcp' ), Hub::when( (int) $link['seen'] ) );
			} else {
				$seen = __( 'It has not asked yet.', 'bck-mcp' );
			}
			/* translators: 1: address of the hub, e.g. my-site.com, 2: date */
			$html = sprintf( esc_html__( 'Connected to the hub %1$s since %2$s.', 'bck-mcp' ), '<strong>' . esc_html( $link['hub_label'] ) . '</strong>', esc_html( wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $link['since'] ) ) )
				. '<span class="bck-sub">' . esc_html( $seen ) . '</span>';
			$quiet = Address::quiet_text( $link );
			if ( '' !== $quiet ) {
				$html .= '<p class="bck-alert">' . esc_html( $quiet ) . '</p>';
			}
			$move = Address::move_text();
			if ( '' !== $move ) {
				$html .= '<span class="bck-sub">' . esc_html( $move ) . '</span>';
			}
			$html .= '<span class="bck-sub bck-hub-rights-head">' . esc_html__( 'What the hub may do here', 'bck-mcp' ) . '</span>'
				. self::rights_list( self::link_rights( $link ) );
			if ( is_array( $link['offer'] ) ) {
				// The button itself sits in the row "Key" above.
				$html .= '<p class="bck-alert">' . sprintf(
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					esc_html__( 'The new key %s of the hub is waiting. Accept it above under Key.', 'bck-mcp' ),
					'<strong>' . esc_html( $link['offer']['fp'] ) . '</strong>'
				) . ' <a href="#bck-key-card">' . esc_html__( 'Go to key', 'bck-mcp' ) . '</a></p>';
			}
			$html   .= self::update_note();
			$html   .= '<span class="bck-sub">' . esc_html__( 'The hub can never delete backups here, turn the schedule off, restore the site, change other settings, install other software or see your key line.', 'bck-mcp' ) . '</span>';
			$actions = '<button type="button" class="button" id="bck-hub-rights" data-start="' . ( $link['start'] ? '1' : '0' ) . '" data-schedule="' . ( $link['schedule'] ? '1' : '0' ) . '" data-update="' . ( $link['update'] ? '1' : '0' ) . '">' . esc_html__( 'Change rights', 'bck-mcp' ) . '</button>'
				. '<button type="button" class="button" id="bck-hub-unlink" data-label="' . esc_attr( $link['hub_label'] ) . '">' . esc_html_x( 'Disconnect', 'hub link', 'bck-mcp' ) . '</button>';
		} else {
			$key   = Keys::active();
			$ready = $key && Google::is_connected();
			$why   = '';
			if ( ! $key ) {
				$why = __( 'The hub needs a verified key. Please first create and check one above under Key.', 'bck-mcp' );
			} elseif ( ! Google::is_connected() ) {
				$why = __( 'The hub needs the connection to Google Drive to look there itself. Please connect Google Drive above first.', 'bck-mcp' );
			}
			$html = esc_html__( 'This site belongs to no hub.', 'bck-mcp' )
				. '<span class="bck-sub">' . esc_html__( 'With a hub you see the backups of several sites on one page. It checks every morning and sends a mail when a site falls silent. It can never delete, restore or change settings.', 'bck-mcp' ) . '</span>'
				. '<span class="bck-sub">' . esc_html__( 'This site can be the hub itself. Or you connect it to another hub: there, click “Add site” under bck-mcp, All sites.', 'bck-mcp' ) . '</span>';
			$actions = '<button type="button" class="button" id="bck-hub-enable"'
				. ' data-ready="' . ( $ready ? '1' : '0' ) . '" data-why="' . esc_attr( $why ) . '"'
				. ' data-fp="' . esc_attr( $key ? $key['fp'] : '' ) . '" data-checked="' . esc_attr( $key && $key['verified'] ? wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $key['verified'] ) : '' ) . '"'
				. ' data-mail="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">' . esc_html__( 'Make this site the hub', 'bck-mcp' ) . '</button>';
		}
		$hub  = isset( $_GET['bck_hub'] ) ? esc_url_raw( wp_unslash( $_GET['bck_hub'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = isset( $_GET['bck_code'] ) ? sanitize_text_field( wp_unslash( $_GET['bck_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$time = isset( $_GET['bck_time'] ) ? sanitize_text_field( wp_unslash( $_GET['bck_time'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$time = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ? $time : '';
		if ( '' !== $hub && '' !== $code ) {
			$html .= '<div id="bck-hub-pair" data-hub="' . esc_attr( $hub ) . '" data-code="' . esc_attr( $code ) . '" data-time="' . esc_attr( $time ) . '" hidden></div>';
		}
		return Ui::row( __( 'Hub', 'bck-mcp' ), $html, $actions, 'bck-hub' );
	}

	/**
	 * Box with the new key of the hub and the button "Accept key", for the section "Key" in the
	 * settings and the key step of the setup.
	 *
	 * @return string HTML, '' when no key of the hub is waiting.
	 */
	public static function offer_box() {
		$link = Hub_Link::get();
		if ( ! $link || ! is_array( $link['offer'] ) ) {
			return '';
		}
		$own = Keys::active();
		if ( $own ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$until = sprintf( __( 'Until then this site keeps encrypting with %s.', 'bck-mcp' ), $own['fp'] );
		} else {
			$until = __( 'Until then no backup runs on this site, not even at night.', 'bck-mcp' );
		}
		return '<div class="bck-alert bck-hub-offer"><p><strong>' . esc_html__( 'New key from the hub.', 'bck-mcp' ) . '</strong> '
			. sprintf(
				/* translators: 1: address of the hub, e.g. my-site.com, 2: key ID, e.g. MRM2-QBWM */
				esc_html__( 'The hub %1$s now encrypts new backups with key %2$s. Please accept it.', 'bck-mcp' ),
				'<strong>' . esc_html( $link['hub_label'] ) . '</strong>',
				'<strong>' . esc_html( $link['offer']['fp'] ) . '</strong>'
			) . ' '
			. esc_html( $until ) . ' '
			. esc_html__( 'After that, the key line of the hub also opens the new backups of this site. Do not create a key of your own here.', 'bck-mcp' ) . '</p>'
			. '<p><button type="button" class="button button-primary" id="bck-hub-adopt">' . esc_html__( 'Accept key', 'bck-mcp' ) . '</button></p></div>';
	}

	/**
	 * Every right of the hub on this site with whether it is allowed, in the words of the
	 * dialog "Change rights".
	 *
	 * @param array $link Link to the hub.
	 * @return array List of array( on, text ).
	 */
	private static function link_rights( $link ) {
		return array(
			array(
				'on'   => true,
				'text' => __( 'see whether the backups run (times, sizes, error messages)', 'bck-mcp' ),
			),
			array(
				'on'   => ! empty( $link['start'] ),
				'text' => __( 'start a backup, at most three a day', 'bck-mcp' ),
			),
			array(
				'on'   => ! empty( $link['schedule'] ),
				'text' => __( 'turn the schedule on and change its time, never turn it off', 'bck-mcp' ),
			),
			array(
				'on'   => ! empty( $link['update'] ),
				'text' => __( 'update bck-mcp, only to signed versions from GitHub that already run on the hub', 'bck-mcp' ),
			),
		);
	}

	/**
	 * Rights as a list: ✓ for allowed, ✗ for not allowed, the latter in soft ink.
	 *
	 * @param array $rights List of array( on, text ).
	 * @return string HTML.
	 */
	public static function rights_list( $rights ) {
		$out = '';
		foreach ( $rights as $r ) {
			$on   = ! empty( $r['on'] );
			$out .= '<li class="' . ( $on ? 'is-on' : 'is-off' ) . '"><span class="bck-hub-right-mark" aria-hidden="true">' . ( $on ? '✓' : '✗' ) . '</span>'
				. esc_html( (string) $r['text'] )
				. '<span class="screen-reader-text"> (' . esc_html( $on ? __( 'allowed', 'bck-mcp' ) : __( 'not allowed', 'bck-mcp' ) ) . ')</span></li>';
		}
		return '<ul class="bck-hub-rights">' . $out . '</ul>';
	}

	/**
	 * The last update the hub ordered on this site, as a line for the row "Hub" in the settings.
	 * Shown for 30 days.
	 *
	 * @return string HTML, '' without one.
	 */
	private static function update_note() {
		$r = Updater::result();
		if ( ! $r || time() - $r['time'] > 30 * DAY_IN_SECONDS ) {
			return '';
		}
		$when = Hub::when( $r['time'] );
		if ( 'waiting' === $r['status'] ) {
			/* translators: %s: version, e.g. 0.9.14 */
			$text = sprintf( __( 'The hub ordered the update to bck-mcp %s. It is installed as soon as the running backup or check is finished.', 'bck-mcp' ), $r['version'] );
		} elseif ( 'failed' === $r['status'] ) {
			/* translators: 1: version, e.g. 0.9.14, 2: day and time, 3: reason */
			$text = sprintf( __( 'The update to bck-mcp %1$s ordered by the hub did not work %2$s: %3$s', 'bck-mcp' ), $r['version'], $when, $r['text'] );
		} else {
			/* translators: 1: old version, e.g. 0.9.13, 2: new version, 3: day and time */
			$text = sprintf( __( 'The hub updated bck-mcp from %1$s to %2$s %3$s.', 'bck-mcp' ), '' !== $r['from'] ? $r['from'] : '?', $r['version'], $when );
		}
		return '<span class="bck-sub">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Notice on every page of a site that belongs to a hub, while a new key of the hub waits to be
	 * accepted; in red as long as the site has no key at all. That the site belongs to a hub is
	 * said on the page Backups below the sentence and in the settings, section "Hub".
	 *
	 * @return string HTML, '' when no key of a hub is waiting.
	 */
	public static function link_notice() {
		$link = Hub_Link::get();
		if ( ! $link || ! is_array( $link['offer'] ) ) {
			return '';
		}
		$own = Keys::active();
		/* translators: %s: address of the hub, e.g. my-site.com */
		$head = sprintf( __( 'This site belongs to the hub %s.', 'bck-mcp' ), $link['hub_label'] );
		/* translators: %s: key ID, e.g. MRM2-QBWM */
		$text = sprintf( __( 'The hub now encrypts new backups with key %s. Please accept it under Settings, Key.', 'bck-mcp' ), $link['offer']['fp'] )
			. ( $own ? '' : ' ' . __( 'Until then no backup runs on this site.', 'bck-mcp' ) );
		$button = '<a class="button button-primary" href="' . esc_url( Admin::url( Admin_Settings::SLUG, 'bck-key-card' ) ) . '">' . esc_html__( 'Go to key', 'bck-mcp' ) . '</a>';
		return '<div class="notice notice-' . ( $own ? 'warning' : 'error' ) . ' bck-notice-action bck-hub-notice"><p><strong>' . esc_html( $head ) . '</strong> ' . esc_html( $text ) . '</p>' . $button . '</div>';
	}

	/**
	 * Notice on every page of a site that its hub removed: who removed it and when, and what
	 * stays. It is shown until "Hide this note" or until the site is connected again.
	 *
	 * @return string HTML, '' without such a note.
	 */
	public static function left_notice() {
		$left = Hub_Link::left();
		if ( ! $left ) {
			return '';
		}
		$key = Keys::active();
		$s   = Schedule::settings();
		/* translators: 1: address of the hub, e.g. my-site.com, 2: day and time, e.g. today at 07:00 */
		$head = sprintf( __( 'The hub %1$s removed this site %2$s.', 'bck-mcp' ), $left['hub_label'], Hub::when( $left['time'] ) );
		// What "on its own" means here: the schedule and the key of this site, said with their values.
		if ( $key && $s['enabled'] ) {
			/* translators: 1: time, e.g. 02:00, 2: key ID, e.g. MRM2-QBWM */
			$own = sprintf( __( 'From now on this site backs up on its own, without a hub: every night at %1$s, with key %2$s.', 'bck-mcp' ), (string) $s['time'], $key['fp'] );
			if ( Probes::last_tick( 'cron' ) <= time() - DAY_IN_SECONDS ) {
				// The hub called this site every five minutes; no cron job of its own does.
				$own .= ' ' . __( 'The hub no longer calls this site. Without a cron job of its own, a backup starts only with the first page view after that time. How to set one up is under Settings, Schedule.', 'bck-mcp' );
			}
		} elseif ( $key ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$own = sprintf( __( 'From now on this site is on its own, without a hub. Its schedule is off, so no backup runs by itself. The key %s stays.', 'bck-mcp' ), $key['fp'] );
		} else {
			$own = __( 'The settings of this site stay as they are.', 'bck-mcp' );
		}
		$text = __( 'It is no longer in the overview there, and the hub can no longer get in here.', 'bck-mcp' ) . ' ' . $own . ' '
			. __( 'To connect it again, click “Add site” in the hub under bck-mcp, All sites.', 'bck-mcp' );
		$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="bck_mcp_hub_left_seen">' . wp_nonce_field( 'bck_mcp_hub_left_seen', '_wpnonce', true, false )
			. '<button type="submit" class="button">' . esc_html__( 'Hide this note', 'bck-mcp' ) . '</button></form>';
		return '<div class="notice notice-info bck-notice-action bck-hub-notice"><p><strong>' . esc_html( $head ) . '</strong> ' . esc_html( $text ) . '</p>' . $form . '</div>';
	}

	/**
	 * "Hide this note": drop the note that the hub removed this site, back to the page.
	 */
	public static function post_left_seen() {
		check_admin_referer( 'bck_mcp_hub_left_seen' );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'bck-mcp' ), '', array( 'response' => 403 ) );
		}
		Hub_Link::forget_left();
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : Admin::url( Admin_Settings::SLUG, 'bck-hub' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Text field from the request.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Check nonce and capability, run, answer as JSON.
	 *
	 * @param callable $fn Callback returning data.
	 */
	private static function answer( $fn ) {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'bck-mcp' ) ), 403 );
		}
		try {
			wp_send_json_success( $fn() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}
	}

	/**
	 * Only on the hub.
	 *
	 * @throws \RuntimeException If this site is no hub.
	 */
	private static function hub_only() {
		if ( ! Hub::enabled() ) {
			throw new \RuntimeException( __( 'This site is not (or no longer) a hub. Please reload the page.', 'bck-mcp' ) );
		}
	}

	/**
	 * Row of one site after a change.
	 *
	 * @param array $site Site.
	 * @param bool  $open Details open.
	 * @return array html, level, running.
	 */
	private static function row_answer( $site, $open ) {
		$ev = Hub::evaluate( $site );
		return array(
			'html'      => self::row_html( $site, $ev, $open ),
			'level'     => $ev['level'],
			'running'   => '' !== $ev['running'],
			'can_start' => (bool) $ev['can_start'],
			'why'       => (string) $ev['why'],
		);
	}

	/**
	 * Ask one site again.
	 */
	public static function ajax_refresh() {
		self::answer(
			function () {
				self::hub_only();
				$site = Hub::refresh( self::post( 'id' ), '1' === self::post( 'force' ), '1' === self::post( 'light' ) );
				return self::row_answer( $site, '1' === self::post( 'open' ) );
			}
		);
	}

	/**
	 * The sentence on top after the rows were refreshed.
	 */
	public static function ajax_summary() {
		self::answer(
			function () {
				self::hub_only();
				return array( 'html' => self::summary_html( Hub::all() ) );
			}
		);
	}

	/**
	 * Start a backup on a site.
	 */
	public static function ajax_start() {
		self::answer(
			function () {
				self::hub_only();
				$r   = Hub::start( self::post( 'id' ), self::post( 'kind' ) );
				$out = self::row_answer( $r['site'], '1' === self::post( 'open' ) );
				return array_merge(
					$out,
					array(
						'message' => $r['message'],
						'note'    => $r['note'],
					)
				);
			}
		);
	}

	/**
	 * Switch the schedule of a site on or move its time.
	 */
	public static function ajax_schedule() {
		self::answer(
			function () {
				self::hub_only();
				$r = Hub::set_schedule( self::post( 'id' ), self::post( 'time' ) );
				return array_merge(
					self::row_answer( $r['site'], '1' === self::post( 'open' ) ),
					array( 'message' => $r['message'] )
				);
			}
		);
	}

	/**
	 * Begin linking a site.
	 */
	public static function ajax_add() {
		self::answer(
			function () {
				return Hub::pair_start( self::post( 'url' ), self::post( 'time' ) );
			}
		);
	}

	/**
	 * State of a link code.
	 */
	public static function ajax_pair_status() {
		self::answer(
			function () {
				return Hub::pair_status( self::post( 'code' ) );
			}
		);
	}

	/**
	 * Cancel a link code.
	 */
	public static function ajax_pair_cancel() {
		self::answer(
			function () {
				Hub::pair_cancel( self::post( 'code' ) );
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Remove a site from the list.
	 */
	public static function ajax_remove() {
		self::answer(
			function () {
				self::hub_only();
				$told = Hub::remove( self::post( 'id' ) );
				return array(
					'told'    => $told,
					'summary' => self::summary_html( Hub::all() ),
				);
			}
		);
	}

	/**
	 * Switch the hub on.
	 */
	public static function ajax_enable() {
		self::answer(
			function () {
				Hub::enable( self::post( 'mail' ) );
				return array( 'url' => Admin::url( self::SLUG ) );
			}
		);
	}

	/**
	 * Switch the hub off.
	 */
	public static function ajax_disable() {
		self::answer(
			function () {
				Hub::disable();
				// The page All sites is gone from the menu then; the way back on is in the settings.
				return array(
					'ok'  => true,
					'url' => Admin::url( Admin_Settings::SLUG, 'bck-hub' ),
				);
			}
		);
	}

	/**
	 * Save the address for the mails of the hub.
	 */
	public static function ajax_mail() {
		self::answer(
			function () {
				Hub::save_mail( self::post( 'mail' ) );
				/* translators: %s: mail address */
				return array( 'message' => sprintf( __( 'Saved. The hub mails go to %s.', 'bck-mcp' ), Hub::recipient() ) );
			}
		);
	}

	/**
	 * What the dialog "Connect to the hub?" shows (on the site).
	 */
	public static function ajax_pair_info() {
		self::answer(
			function () {
				return Hub_Link::pair_info( self::post( 'hub' ), self::post( 'code' ) );
			}
		);
	}

	/**
	 * Link this site (on the site).
	 */
	public static function ajax_pair_confirm() {
		self::answer(
			function () {
				return Hub_Link::pair_confirm( self::post( 'hub' ), self::post( 'code' ), '1' === self::post( 'start' ), '1' === self::post( 'schedule' ), self::post( 'time' ), '1' === self::post( 'update' ) );
			}
		);
	}

	/**
	 * Separate this site from its hub.
	 */
	public static function ajax_unlink() {
		self::answer(
			function () {
				Hub_Link::unlink();
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Ask GitHub for the newest version now, not only after six hours.
	 */
	public static function ajax_github() {
		self::answer(
			function () {
				self::hub_only();
				$info = Updater::info( true );
				return array( 'version' => $info ? (string) $info['version'] : '' );
			}
		);
	}

	/**
	 * Update bck-mcp on a site, or on the hub itself, to the newest signed release.
	 */
	public static function ajax_update() {
		self::answer(
			function () {
				self::hub_only();
				if ( ! current_user_can( 'update_plugins' ) ) {
					throw new \RuntimeException( __( 'Your user may not update plugins on this site.', 'bck-mcp' ) );
				}
				$r   = Hub::update( self::post( 'id' ) );
				$out = self::row_answer( $r['site'], '1' === self::post( 'open' ) );
				return array_merge(
					$out,
					array(
						'status'  => $r['status'],
						'version' => $r['version'],
						'message' => $r['message'],
						'reload'  => (bool) $r['reload'],
					)
				);
			}
		);
	}

	/**
	 * Change what the hub may do here.
	 */
	public static function ajax_rights() {
		self::answer(
			function () {
				Hub_Link::set_rights( '1' === self::post( 'start' ), '1' === self::post( 'schedule' ), '1' === self::post( 'update' ) );
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Take over the new key of the hub.
	 */
	public static function ajax_adopt() {
		self::answer(
			function () {
				$r = Hub_Link::adopt_offer();
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				return array( 'message' => sprintf( __( 'Accepted. From now on this site encrypts new backups with key %s.', 'bck-mcp' ), $r['fp'] ) );
			}
		);
	}
}

<?php
/**
 * Page "Settings": what is set up once, as one list. Each row says what it is, what applies and
 * what can be changed: Google Drive, key, schedule (with the cron job for an on-time start),
 * notifications, updates and the hub. Every change is made in a dialog.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page "Settings".
 */
class Admin_Settings {

	const SLUG = 'bck-mcp-settings';

	/**
	 * Hooks (the page itself is registered by Admin::menu).
	 */
	public static function init() {
	}

	/**
	 * Date and time.
	 *
	 * @param int $t Timestamp.
	 * @return string
	 */
	private static function when( $t ) {
		return $t ? wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), (int) $t ) : '-';
	}

	/**
	 * A second, smaller line inside a row.
	 *
	 * @param string $html HTML (escaped by the caller).
	 * @return string
	 */
	private static function sub( $html ) {
		return '<span class="bck-sub">' . $html . '</span>';
	}

	/**
	 * Row "Key": the active key, a key that waits for its check, or none. A site that belongs
	 * to a hub uses the key of the hub and creates none of its own; the row then shows where
	 * the key came from, or the key of the hub that waits to be accepted.
	 *
	 * @return string HTML.
	 */
	private static function key_row() {
		$link    = Hub_Link::get();
		$active  = Keys::active();
		$pending = Keys::pending();
		$keys    = Keys::all();
		$hub     = $link ? '<strong>' . esc_html( $link['hub_label'] ) . '</strong>' : '';
		$html    = $link ? Admin_Hub::offer_box() : '';
		$actions = '';
		if ( '' !== $pending ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$html    .= '<p class="bck-alert">' . sprintf( esc_html__( 'Key %s is waiting for its check. Paste the line you saved. If you did not save the line, create a new key.', 'bck-mcp' ), '<strong>' . esc_html( $pending ) . '</strong>' ) . '</p>';
			$actions .= '<button type="button" class="button button-primary" id="bck-key-verify">' . esc_html__( 'Verify key', 'bck-mcp' ) . '</button>';
		}
		if ( $active ) {
			$fp       = '<strong>' . esc_html( $active['fp'] ) . '</strong>';
			$verified = esc_html( self::when( $active['verified'] ) );
			if ( '' === $active['from'] ) {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: date of creation */
				$html .= sprintf( esc_html__( '%1$s, created on %2$s', 'bck-mcp' ), $fp, esc_html( Ui::date( (int) $active['created'] ) ) );
			} elseif ( $active['adopted'] ) {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: address of the hub, 3: date and time it was accepted here, 4: date and time of the last check */
				$html .= sprintf( esc_html__( 'Key %1$s comes from the hub %2$s and was accepted here on %3$s. Last verified on %4$s.', 'bck-mcp' ), $fp, '<strong>' . esc_html( $active['from'] ) . '</strong>', esc_html( self::when( $active['adopted'] ) ), $verified );
			} else {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: address of the hub, 3: date and time of the last check */
				$html .= sprintf( esc_html__( 'Key %1$s comes from the hub %2$s. Last verified on %3$s.', 'bck-mcp' ), $fp, '<strong>' . esc_html( $active['from'] ) . '</strong>', $verified );
			}
		} elseif ( '' === $pending && ! ( $link && is_array( $link['offer'] ) ) ) {
			$html .= Ui::chip( 'bad', __( 'no key', 'bck-mcp' ) );
			if ( $link ) {
				/* translators: %s: address of the hub, e.g. my-site.com */
				$html .= self::sub( sprintf( esc_html__( 'No backups run without a verified key. As soon as the hub %s sends its key, you accept it here.', 'bck-mcp' ), $hub ) );
			} else {
				$html .= self::sub( esc_html__( 'No backups run without a verified key.', 'bck-mcp' ) );
			}
		}
		if ( $link ) {
			/* translators: %s: address of the hub, e.g. my-site.com */
			$html .= self::sub( sprintf( esc_html__( 'This site uses the key of the hub %s. The plugin seals every backup with its public part. The key line you keep for the hub also opens the backups of this site; there is no key line of its own here.', 'bck-mcp' ), $hub ) )
				. self::sub( esc_html__( 'A key of its own is not needed here. If this site should get one anyway, first disconnect it from the hub below under Hub.', 'bck-mcp' ) );
		} else {
			if ( $active ) {
				$label = __( 'Change key', 'bck-mcp' );
			} elseif ( '' !== $pending ) {
				$label = __( 'Create a new key', 'bck-mcp' );
			} else {
				$label = __( 'Create key', 'bck-mcp' );
				$html .= self::sub( esc_html__( 'The plugin encrypts every backup with the public part of the key. Only you see the key line, once. Keep the key line in two safe places, for example in the password manager and on a USB stick. Never in the same Google Drive as the backups.', 'bck-mcp' ) );
			}
			$actions .= '<button type="button" class="button' . ( ( ! $active && '' === $pending ) ? ' button-primary' : '' ) . '" id="bck-key-generate" data-has-active="' . ( $active ? '1' : '0' ) . '">' . esc_html( $label ) . '</button>';
		}
		$html .= self::verify_hint( $active, $pending ) . self::keys_fold( $keys );
		return Ui::row( __( 'Key', 'bck-mcp' ), $html, $actions, 'bck-key-card' );
	}

	/**
	 * Where the key line of the active key is checked: on the page Emergency.
	 *
	 * @param array|null $active  Active key.
	 * @param string     $pending Fingerprint of a key waiting for its check, or ''.
	 * @return string HTML, '' while there is nothing to check there.
	 */
	private static function verify_hint( $active, $pending ) {
		if ( ! $active || '' !== $pending ) {
			return '';
		}
		$page = '<a href="' . esc_url( Admin::url( Admin_Emergency::SLUG ) ) . '">' . esc_html__( 'Emergency', 'bck-mcp' ) . '</a>';
		/* translators: %s: link to the page Emergency */
		return self::sub( sprintf( esc_html__( 'Whether your key line still works, you check on the page %s.', 'bck-mcp' ), $page ) );
	}

	/**
	 * The table of all keys, folded, as soon as there is more than the one active key.
	 *
	 * @param array $keys Keys.
	 * @return string HTML.
	 */
	private static function keys_fold( $keys ) {
		if ( ! ( count( $keys ) > 1 || ( $keys && 'active' !== $keys[0]['state'] ) ) ) {
			return '';
		}
		// The active key stands in the row itself. As long as only older keys come on top, the
		// table lists just those; with a key that waits for its check it lists all of them.
		$old     = array();
		$pending = false;
		foreach ( $keys as $k ) {
			if ( 'old' === $k['state'] ) {
				$old[] = $k;
			} elseif ( 'active' !== $k['state'] ) {
				$pending = true;
			}
		}
		if ( $old && ! $pending ) {
			$n = count( $old );
			/* translators: %s: number of older keys */
			$label = sprintf( _n( '%s older key', '%s older keys', $n, 'bck-mcp' ), number_format_i18n( $n ) );
			$keys  = $old;
		} else {
			$label = __( 'All keys', 'bck-mcp' );
		}
		return '<details class="bck-more"><summary>' . esc_html( $label ) . '</summary>' . Admin_Backup::keys_html( $keys ) . '</details>';
	}

	/**
	 * What the dialogs "Schedule" and "Notifications" need: both save the same three values and
	 * each changes its part.
	 *
	 * @param array $s Settings of the schedule.
	 * @return string HTML attributes.
	 */
	private static function schedule_data( $s ) {
		return ' data-enabled="' . ( $s['enabled'] ? '1' : '0' ) . '" data-time="' . esc_attr( (string) $s['time'] ) . '" data-mail="' . esc_attr( (string) $s['mail'] ) . '"'
			. ' data-default="' . esc_attr( (string) get_option( 'admin_email' ) ) . '"';
	}

	/**
	 * Row "Schedule": the sentence that says when the backup starts and, folded, how to set up
	 * a cron job on the server. Time and the main switch are changed in a dialog.
	 *
	 * @return string HTML.
	 */
	private static function schedule_row() {
		$s    = Schedule::settings();
		$next = Schedule::next_run();
		$p    = Crontab::probe();
		if ( $s['enabled'] ) {
			$html = self::start_line( (string) $s['time'], $next, self::on_time( $p ) );
			$by   = Schedule::set_by_text();
			if ( '' !== $by ) {
				$html .= self::sub( esc_html( $by ) );
			}
		} else {
			$html = Ui::chip( 'warn', _x( 'off', 'schedule state', 'bck-mcp' ) ) . self::sub( esc_html__( 'Backups are only made by hand.', 'bck-mcp' ) );
		}
		$html   .= self::cron_fold( $p );
		$about   = __( 'A backup every night: a full backup on Sundays, on the other days a daily backup with everything that is new since the full backup. Then the plugin uploads it to Google Drive and checks every file. When the schedule is off, backups are only made by hand.', 'bck-mcp' );
		$actions = '<button type="button" class="button" id="bck-schedule-change"' . self::schedule_data( $s ) . ' data-about="' . esc_attr( $about ) . '">' . esc_html__( 'Change', 'bck-mcp' ) . '</button>';
		return Ui::row( __( 'Schedule', 'bck-mcp' ), $html, $actions, 'bck-schedule' );
	}

	/**
	 * Does the nightly backup start on time? Yes when a cron job is in the cron job list of this
	 * web space, when one called in the last 15 minutes, or when the hub calls this site.
	 *
	 * @param array $p Result of Crontab::probe().
	 * @return bool
	 */
	private static function on_time( $p ) {
		if ( ! empty( $p['present'] ) || Probes::woken_by_hub() ) {
			return true;
		}
		return Probes::last_tick( 'cron' ) > time() - 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * The one sentence of the schedule: when the backup starts.
	 *
	 * @param string     $time    Time of day, e.g. 01:00.
	 * @param array|null $next    Next run from Schedule::next_run().
	 * @param bool       $on_time Whether something calls the site on time.
	 * @return string HTML.
	 */
	private static function start_line( $time, $next, $on_time ) {
		$at = '<strong>' . esc_html( $time ) . '</strong>';
		if ( $on_time ) {
			/* translators: %s: time, e.g. 01:00 */
			$line = sprintf( esc_html__( 'The backup starts every night at %s.', 'bck-mcp' ), $at );
		} else {
			/* translators: %s: time, e.g. 01:00 */
			$line = sprintf( esc_html__( 'The backup is planned for %s. Without a cron job it only starts when someone opens the website after that.', 'bck-mcp' ), $at );
		}
		if ( $next && ! empty( $next['due'] ) ) {
			$line .= ' ' . esc_html__( "Today's backup is due. It starts as soon as the website is called next: by a visitor, by the cron job or by the hub.", 'bck-mcp' );
		}
		return '<p class="bck-start-line">' . $line . '</p>';
	}

	/**
	 * Fold-out "Set up a cron job on the server" below the sentence of the schedule. With a cron
	 * job it only says so, with the last call. On a site the hub calls, no cron job is needed.
	 * Otherwise it explains how to set one up at the host: the address, the interval and, for
	 * hosts that want a command, the line. Where the plugin can enter the cron job itself, the
	 * button for that comes first.
	 *
	 * @param array $p Result of Crontab::probe().
	 * @return string HTML.
	 */
	private static function cron_fold( $p ) {
		$c    = Crontab::settings();
		$last = Probes::last_tick( 'cron' );
		$body = '';
		// The summary only offers to set one up while none is there.
		$summary = __( 'Cron job on the server', 'bck-mcp' );
		if ( ! empty( $p['present'] ) || $last > time() - DAY_IN_SECONDS ) {
			$text = ! empty( $p['present'] ) ? __( 'A cron job is set up on this server.', 'bck-mcp' ) : __( 'A cron job calls this website.', 'bck-mcp' );
			if ( $last ) {
				/* translators: %s: day and time, e.g. today at 11:09 */
				$text .= ' ' . sprintf( __( 'Last call: %s.', 'bck-mcp' ), Hub::when( $last ) );
			} else {
				$text .= ' ' . __( 'The first call comes in a few minutes.', 'bck-mcp' );
			}
			$body .= '<p>' . esc_html( $text ) . '</p>';
			if ( ! empty( $p['present'] ) && $c['enabled'] ) {
				$body .= '<p class="bck-hint">' . esc_html__( 'The plugin added it to the cron job list of this web space. When the plugin is deactivated, it takes the line out again.', 'bck-mcp' ) . '</p>'
					. '<div class="bck-actions"><button type="button" class="button" id="bck-cron-remove">' . esc_html__( 'Remove cron job', 'bck-mcp' ) . '</button></div>';
			} elseif ( ! empty( $p['present'] ) ) {
				$body .= '<p class="bck-hint">' . esc_html__( 'It was set up in the customer area of the host. You can change or remove it there.', 'bck-mcp' ) . '</p>';
			}
		} elseif ( Probes::woken_by_hub() ) {
			$body .= '<p>' . esc_html__( 'The hub calls this website every 5 minutes. A cron job of its own is not needed.', 'bck-mcp' ) . '</p>';
		} else {
			$summary = __( 'Set up a cron job on the server', 'bck-mcp' );
			/* translators: %s: minutes between two calls, e.g. 5 */
			$body   .= '<p>' . esc_html( sprintf( __( 'WordPress starts the backup only when someone opens the website. A cron job on the server opens it every %s minutes. Then the backup starts on time.', 'bck-mcp' ), number_format_i18n( Crontab::EVERY ) ) ) . '</p>';
			if ( ! empty( $p['ok'] ) ) {
				$body .= '<div class="bck-fold-self"><p>' . esc_html__( 'The plugin can add the cron job on this server itself.', 'bck-mcp' ) . '</p>'
					. '<button type="button" class="button button-primary" id="bck-cron-install">' . esc_html__( 'Set up cron job', 'bck-mcp' ) . '</button></div>'
					. '<p>' . esc_html__( 'Or set it up by hand:', 'bck-mcp' ) . '</p>';
			}
			$copy  = esc_html__( 'Copy', 'bck-mcp' );
			$done  = esc_attr__( 'Copied', 'bck-mcp' );
			$body .= '<ol class="bck-steps">'
				. '<li>' . esc_html__( 'In the customer area of your host, open “Cron jobs” and create a new cron job.', 'bck-mcp' ) . '</li>'
				. '<li>' . esc_html__( 'Enter this address (URL):', 'bck-mcp' )
				. '<div class="bck-copyline"><code id="bck-tick-url">' . esc_html( Probes::tick_url() ) . '</code><button type="button" class="button button-small" data-copy="bck-tick-url" data-done="' . $done . '">' . $copy . '</button></div></li>'
				/* translators: %s: minutes between two calls, e.g. 5 */
				. '<li>' . esc_html( sprintf( __( 'Choose “every %s minutes” as the interval and save.', 'bck-mcp' ), number_format_i18n( Crontab::EVERY ) ) ) . '</li>'
				. '</ol>';
			try {
				$line  = Crontab::line( 'curl', 'curl' );
				$body .= '<p>' . esc_html__( 'If the host asks for a command instead of an address, use this line:', 'bck-mcp' ) . '</p>'
					. '<div class="bck-copyline"><code id="bck-cron-line">' . esc_html( $line ) . '</code><button type="button" class="button button-small" data-copy="bck-cron-line" data-done="' . $done . '">' . $copy . '</button></div>';
			} catch ( \Throwable $e ) {
				// An address that does not fit into a cron job line: the steps above are enough.
				unset( $e );
			}
			$body .= '<p class="bck-hint">' . esc_html__( 'The call only starts a backup that is due, nothing else. As soon as the first call arrives, it shows here.', 'bck-mcp' ) . '</p>';
		}
		if ( '' !== (string) $c['error'] ) {
			$body .= '<p class="bck-alert">' . esc_html( $c['error'] ) . '</p>';
		}
		return '<details class="bck-fold" id="bck-cron"><summary>' . esc_html( $summary ) . '</summary><div class="bck-fold-box">' . $body . '</div></details>';
	}

	/**
	 * Row "Notifications": where the mails about problems go.
	 *
	 * @return string HTML.
	 */
	private static function mail_row() {
		$s  = Schedule::settings();
		$to = '' !== (string) $s['mail'] ? (string) $s['mail'] : (string) get_option( 'admin_email' );
		/* translators: %s: email address */
		$html = sprintf( esc_html__( 'When there is a problem, a mail goes to %s.', 'bck-mcp' ), '<strong>' . esc_html( $to ) . '</strong>' );
		if ( '' === (string) $s['mail'] ) {
			$html .= self::sub( esc_html__( 'That is the address from the WordPress settings.', 'bck-mcp' ) );
		}
		$hint    = __( 'Leave empty to use the address from the WordPress settings. A mail is sent when the third attempt of a night fails, when the upload fails three times in a row, or when no backup has reached Google Drive for 26 hours. At most one mail a day for each problem.', 'bck-mcp' );
		$actions = '<button type="button" class="button" id="bck-mail-change"' . self::schedule_data( $s ) . ' data-hint="' . esc_attr( $hint ) . '">' . esc_html__( 'Change', 'bck-mcp' ) . '</button>'
			. '<button type="button" class="button" id="bck-mail-test">' . esc_html__( 'Send test mail', 'bck-mcp' ) . '</button>';
		return Ui::row( __( 'Notifications', 'bck-mcp' ), $html, $actions, 'bck-mail' );
	}

	/**
	 * Row "Updates": the installed and the newest version, whether WordPress installs updates
	 * of bck-mcp by itself and how long it waits first; on a site of a hub, that the hub
	 * releases new versions. The waiting time is changed in a dialog.
	 *
	 * @return string HTML.
	 */
	private static function updates_row() {
		$s       = Updater::settings();
		$info    = Updater::info();
		$p       = Updater::pending();
		$auto    = Updater::auto_enabled();
		$link    = Hub_Link::get();
		$delay   = (int) $s['delay'];
		$plugins = '<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Plugins page', 'bck-mcp' ) . '</a>';
		$chip    = '';
		if ( ! $p ) {
			if ( ! $info ) {
				$chip = Ui::chip( 'info', _x( 'unknown', 'update state', 'bck-mcp' ) );
			}
			/* translators: %s: version, e.g. 0.7.5 */
			$text = $info ? sprintf( __( 'Version %s is installed, the newest one.', 'bck-mcp' ), VERSION ) : sprintf( __( 'Version %s is installed. GitHub could not be asked for newer versions just now.', 'bck-mcp' ), VERSION );
		} elseif ( ! $auto ) {
			$chip = Ui::chip( 'info', _x( 'available', 'update state', 'bck-mcp' ) );
			/* translators: 1: newest version, 2: installed version */
			$text = sprintf( __( 'Version %1$s is available, installed is %2$s. Automatic updates are off, so it waits until you update on the Plugins page.', 'bck-mcp' ), $p['version'], VERSION );
		} elseif ( ! $p['hub_ok'] ) {
			$chip = Ui::chip( 'info', _x( 'waiting', 'update state', 'bck-mcp' ) );
			/* translators: 1: newest version, 2: installed version, 3: address of the hub, 4: version on the hub */
			$text = sprintf( __( 'Version %1$s is available, installed is %2$s. It is installed automatically as soon as it runs on the hub %3$s (there now: %4$s).', 'bck-mcp' ), $p['version'], VERSION, $p['hub_label'], '' !== (string) $p['hub'] ? $p['hub'] : _x( 'unknown', 'version', 'bck-mcp' ) );
		} elseif ( time() < $p['from'] ) {
			$chip = Ui::chip( 'info', _x( 'waiting', 'update state', 'bck-mcp' ) );
			/* translators: 1: newest version, 2: installed version, 3: date and time */
			$text = sprintf( __( 'Version %1$s is available, installed is %2$s. It is installed automatically from %3$s.', 'bck-mcp' ), $p['version'], VERSION, self::when( $p['from'] ) );
		} else {
			$chip = Ui::chip( 'info', _x( 'due', 'update state', 'bck-mcp' ) );
			/* translators: 1: newest version, 2: installed version */
			$text = sprintf( __( 'Version %1$s is available, installed is %2$s. WordPress installs it at its next update check; it checks twice a day.', 'bck-mcp' ), $p['version'], VERSION );
		}
		$html = ( '' !== $chip ? $chip . ' ' : '' ) . esc_html( $text );
		if ( ! $auto ) {
			/* translators: %s: link "Plugins page" */
			$html .= self::sub( sprintf( esc_html__( 'Automatic updates are off for bck-mcp. You switch them on on the %s.', 'bck-mcp' ), $plugins ) );
		} elseif ( $delay ) {
			/* translators: %s: number of days */
			$html .= self::sub( esc_html( sprintf( _n( 'Automatic, after %s day of waiting.', 'Automatic, after %s days of waiting.', $delay, 'bck-mcp' ), number_format_i18n( $delay ) ) ) );
		} else {
			$html .= self::sub( esc_html__( 'Automatic, without waiting time.', 'bck-mcp' ) );
		}
		if ( $link ) {
			/* translators: 1: address of the hub, e.g. my-site.com, 2: version of bck-mcp on the hub */
			$html .= self::sub( esc_html( sprintf( __( 'This site belongs to the hub %1$s (bck-mcp %2$s there). By itself it installs only versions that already run on the hub, so update the hub first. The hub passes on its version at its morning check and while its page All sites is open.', 'bck-mcp' ), $link['hub_label'], '' !== (string) $link['hub_version'] ? $link['hub_version'] : _x( 'unknown', 'version', 'bck-mcp' ) ) ) );
		}
		$options = array();
		foreach ( Updater::DELAYS as $d ) {
			/* translators: %s: number of days */
			$options[] = array( (int) $d, 0 === $d ? __( 'none, at once', 'bck-mcp' ) : sprintf( _n( '%s day', '%s days', $d, 'bck-mcp' ), number_format_i18n( $d ) ) );
		}
		$about   = __( 'New versions of bck-mcp come signed from GitHub. WordPress installs them by itself if automatic updates are switched on for bck-mcp on the Plugins page. Here you set how long this site waits first. Updating by hand on the Plugins page is always possible.', 'bck-mcp' );
		$hint    = $link ? __( 'A site of a hub waits for the hub anyway, so no extra days are needed here. If you choose days, the site waits for both; the days count from when it first sees a new version.', 'bck-mcp' ) : __( 'Counted from when this site first sees a new version. If an even newer version comes out in the meantime, the waiting starts again. A good choice: no waiting on a test site, 3 days on all others. A fault then shows up on the test site first and can be fixed before the other sites update.', 'bck-mcp' );
		$actions = '<button type="button" class="button" id="bck-updates-change" data-delay="' . $delay . '" data-options="' . esc_attr( (string) wp_json_encode( $options ) ) . '"'
			. ' data-about="' . esc_attr( $about ) . '" data-hint="' . esc_attr( $hint ) . '">' . esc_html__( 'Change', 'bck-mcp' ) . '</button>';
		return Ui::row( __( 'Updates', 'bck-mcp' ), $html, $actions, 'bck-updates' );
	}

	/**
	 * The page: one list, in the order of the setup.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		echo '<div class="wrap bck-wrap">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo Ui::title( __( 'Settings', 'bck-mcp' ), __( 'What is set up once, in one list. Each row says what applies; the button on the right changes it.', 'bck-mcp' ) );
		echo Admin::notices();
		echo Admin_Google::notice( Google::settings() );
		echo '<section class="bck-section" id="bck-settings"><div class="bck-section-body">'
			. Ui::rows(
				Admin_Google::settings_row()
				. self::key_row()
				. self::schedule_row()
				. self::mail_row()
				. self::updates_row()
				. Admin_Hub::settings_row()
			)
			. '</div></section>';
		// phpcs:enable
		echo '</div>';
	}
}

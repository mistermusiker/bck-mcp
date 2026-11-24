<?php
/**
 * Page "Settings": what is set up once, in the order of the setup. Key, Google Drive, schedule
 * with notifications, the external cron job for an on-time start, the hub (this site as the
 * hub, or its link to one), and how long automatic updates wait.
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
	 * The five status cards: key, Google Drive, schedule, external cron job, hub.
	 *
	 * @return array Cards for Ui::stats().
	 */
	private static function cards() {
		$cards   = array();
		$active  = Keys::active();
		$pending = Keys::pending();
		$link    = Hub_Link::get();
		$offer   = $link && is_array( $link['offer'] ) ? (string) $link['offer']['fp'] : '';
		if ( '' !== $pending ) {
			$cards[] = array(
				'state' => 'warn',
				'icon'  => 'admin-network',
				'label' => __( 'Key', 'bck-mcp' ),
				'value' => __( 'Not verified yet', 'bck-mcp' ),
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				'text'  => $active ? sprintf( __( 'Key %s is waiting, the current one stays active', 'bck-mcp' ), $pending ) : sprintf( __( 'Key %s is waiting', 'bck-mcp' ), $pending ),
			);
		} elseif ( $active ) {
			if ( '' !== $offer ) {
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				$text = sprintf( __( 'New key %s of the hub is waiting', 'bck-mcp' ), $offer );
			} elseif ( '' !== $active['from'] ) {
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				$text = sprintf( __( '%s, from the hub', 'bck-mcp' ), $active['fp'] );
			} elseif ( $active['verified'] ) {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: short date of the last check */
				$text = sprintf( __( '%1$s, verified %2$s', 'bck-mcp' ), $active['fp'], wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), (int) $active['verified'] ) );
			} else {
				$text = $active['fp'];
			}
			$cards[] = array(
				'state' => '' !== $offer ? 'warn' : 'ok',
				'icon'  => 'admin-network',
				'label' => __( 'Key', 'bck-mcp' ),
				'value' => _x( 'Active', 'key state', 'bck-mcp' ),
				'text'  => $text,
			);
		} elseif ( '' !== $offer ) {
			$cards[] = array(
				'state' => 'bad',
				'icon'  => 'admin-network',
				'label' => __( 'Key', 'bck-mcp' ),
				'value' => __( 'No key', 'bck-mcp' ),
				/* translators: %s: key ID, e.g. MRM2-QBWM */
				'text'  => sprintf( __( 'Key %s of the hub is waiting, accept it below', 'bck-mcp' ), $offer ),
			);
		} else {
			$cards[] = array(
				'state' => 'bad',
				'icon'  => 'admin-network',
				'label' => __( 'Key', 'bck-mcp' ),
				'value' => __( 'No key', 'bck-mcp' ),
				'text'  => __( 'No backups run without a verified key', 'bck-mcp' ),
			);
		}

		$cards[] = Admin_Google::connection_card( Google::settings() );

		$s = Schedule::settings();
		if ( $s['enabled'] ) {
			$cards[] = array(
				'state' => 'ok',
				'icon'  => 'calendar-alt',
				'label' => __( 'Schedule', 'bck-mcp' ),
				/* translators: %s: time, e.g. 01:00 */
				'value' => sprintf( __( 'Every night %s', 'bck-mcp' ), $s['time'] ),
				/* translators: %s: email address */
				'text'  => '' !== $s['mail'] ? sprintf( __( 'Notifications to %s', 'bck-mcp' ), $s['mail'] ) : __( 'Notifications to the admin address', 'bck-mcp' ),
			);
		} else {
			$cards[] = array(
				'state' => 'warn',
				'icon'  => 'calendar-alt',
				'label' => __( 'Schedule', 'bck-mcp' ),
				'value' => _x( 'Off', 'schedule state', 'bck-mcp' ),
				'text'  => __( 'Backups are only made by hand', 'bck-mcp' ),
			);
		}

		$cron  = self::cron_row();
		$quiet = ! $cron || 0 === (int) $cron['count'];
		if ( $quiet && Probes::woken_by_hub() ) {
			$cards[] = array(
				'state' => 'ok',
				'icon'  => 'clock',
				'label' => __( 'External cron job', 'bck-mcp' ),
				'value' => __( 'By the hub', 'bck-mcp' ),
				'text'  => __( 'it wakes the site every 5 minutes', 'bck-mcp' ),
			);
		} elseif ( $quiet && Crontab::settings()['enabled'] ) {
			$cards[] = array(
				'icon'  => 'clock',
				'label' => __( 'External cron job', 'bck-mcp' ),
				'value' => _x( 'Added', 'cron job state', 'bck-mcp' ),
				'text'  => __( 'the first call comes in a few minutes', 'bck-mcp' ),
			);
		} elseif ( $quiet ) {
			$cards[] = array(
				'icon'  => 'clock',
				'label' => __( 'External cron job', 'bck-mcp' ),
				'value' => _x( 'Not set up', 'cron job state', 'bck-mcp' ),
				'text'  => __( 'optional, for an on-time start', 'bck-mcp' ),
			);
		} else {
			$cards[] = array(
				'state' => 'ok' === $cron['status'] ? 'ok' : 'warn',
				'icon'  => 'clock',
				'label' => __( 'External cron job', 'bck-mcp' ),
				'value' => 'ok' === $cron['status'] ? _x( 'Set up', 'cron job state', 'bck-mcp' ) : _x( 'With gaps', 'cron job state', 'bck-mcp' ),
				'text'  => 'ok' === $cron['status'] ? __( 'calls regularly', 'bck-mcp' ) : __( 'gaps of more than 15 minutes', 'bck-mcp' ),
			);
		}
		$cards[] = Admin_Hub::card();
		return $cards;
	}

	/**
	 * Row of the external cron job from the tick statistics.
	 *
	 * @return array|null
	 */
	private static function cron_row() {
		foreach ( Probes::tick_rows() as $r ) {
			if ( isset( $r['source'] ) && 'cron' === $r['source'] ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Section "Key".
	 *
	 * @return string HTML.
	 */
	private static function key_section() {
		if ( Hub_Link::get() ) {
			return self::hub_key_section();
		}
		$active  = Keys::active();
		$pending = Keys::pending();
		$keys    = Keys::all();
		$h       = Ui::open( 'bck-key-card', __( 'Key', 'bck-mcp' ) )
			. Ui::lead( __( 'The plugin seals every backup with the public part. Only you see the private part, once, as a line of text. Keep it in your encrypted file and a second copy in another place, never in the same Google Drive or OneDrive as the backups.', 'bck-mcp' ) );
		if ( '' !== $pending ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$h .= '<p class="bck-alert">' . sprintf( esc_html__( 'Key %s is waiting for its check. Paste the line you saved. If you did not save the line, create a new key.', 'bck-mcp' ), '<strong>' . esc_html( $pending ) . '</strong>' ) . '</p>';
		}
		if ( $active ) {
			$text = sprintf(
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: date and time of creation, 3: date and time of the last check */
				esc_html__( 'Key %1$s, created on %2$s, last verified on %3$s.', 'bck-mcp' ),
				'<strong>' . esc_html( $active['fp'] ) . '</strong>',
				esc_html( self::when( $active['created'] ) ),
				esc_html( self::when( $active['verified'] ) )
			);
			$h   .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', _x( 'active', 'key state', 'bck-mcp' ) ), $text ) . '</ul>';
		} elseif ( '' === $pending ) {
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'bad', __( 'no key', 'bck-mcp' ) ), esc_html__( 'No backups run without a verified key.', 'bck-mcp' ) ) . '</ul>';
		}
		$h .= '<div class="bck-actions">';
		if ( '' !== $pending || $active ) {
			$h .= '<button type="button" class="button' . ( '' !== $pending ? ' button-primary' : '' ) . '" id="bck-key-verify">' . esc_html__( 'Verify key', 'bck-mcp' ) . '</button>';
		}
		if ( $active ) {
			$label = __( 'Change key', 'bck-mcp' );
		} elseif ( '' !== $pending ) {
			$label = __( 'Create a new key', 'bck-mcp' );
		} else {
			$label = __( 'Create key', 'bck-mcp' );
		}
		$h .= '<button type="button" class="button' . ( ( ! $active && '' === $pending ) ? ' button-primary' : '' ) . '" id="bck-key-generate" data-has-active="' . ( $active ? '1' : '0' ) . '">' . esc_html( $label ) . '</button>';
		$h .= '</div>';
		if ( count( $keys ) > 1 || ( $keys && 'active' !== $keys[0]['state'] ) ) {
			$h .= Admin_Backup::keys_html( $keys );
		}
		return $h . Ui::close();
	}

	/**
	 * Section "Key" of a site that belongs to a hub: the key comes from the hub, so this site
	 * creates none of its own. It shows where the key came from, or the key of the hub that
	 * waits to be accepted.
	 *
	 * @return string HTML.
	 */
	private static function hub_key_section() {
		$link    = Hub_Link::get();
		$active  = Keys::active();
		$pending = Keys::pending();
		$keys    = Keys::all();
		$hub     = '<strong>' . esc_html( $link['hub_label'] ) . '</strong>';
		$h       = Ui::open( 'bck-key-card', __( 'Key', 'bck-mcp' ) )
			/* translators: %s: address of the hub, e.g. my-site.com */
			. '<p class="bck-lead">' . sprintf( esc_html__( 'This site uses the key of the hub %s. The plugin seals every backup with its public part. The key line you keep for the hub also opens the backups of this site; there is no key line of its own here.', 'bck-mcp' ), $hub ) . '</p>'
			. Admin_Hub::offer_box();
		if ( '' !== $pending ) {
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			$h .= '<p class="bck-alert">' . sprintf( esc_html__( 'Key %s is waiting for its check. Paste the line you saved. If you did not save the line, create a new key.', 'bck-mcp' ), '<strong>' . esc_html( $pending ) . '</strong>' ) . '</p>';
		}
		if ( $active ) {
			$fp       = '<strong>' . esc_html( $active['fp'] ) . '</strong>';
			$verified = esc_html( self::when( $active['verified'] ) );
			if ( '' === $active['from'] ) {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: date and time of creation, 3: date and time of the last check */
				$text = sprintf( esc_html__( 'Key %1$s, created on %2$s, last verified on %3$s.', 'bck-mcp' ), $fp, esc_html( self::when( $active['created'] ) ), $verified );
				$chip = Ui::chip( 'ok', _x( 'active', 'key state', 'bck-mcp' ) );
			} elseif ( $active['adopted'] ) {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: address of the hub, 3: date and time it was accepted here, 4: date and time of the last check */
				$text = sprintf( esc_html__( 'Key %1$s comes from the hub %2$s and was accepted here on %3$s. Last verified on %4$s.', 'bck-mcp' ), $fp, '<strong>' . esc_html( $active['from'] ) . '</strong>', esc_html( self::when( $active['adopted'] ) ), $verified );
				$chip = Ui::chip( 'ok', _x( 'from the hub', 'key state', 'bck-mcp' ) );
			} else {
				/* translators: 1: key ID, e.g. MRM2-QBWM, 2: address of the hub, 3: date and time of the last check */
				$text = sprintf( esc_html__( 'Key %1$s comes from the hub %2$s. Last verified on %3$s.', 'bck-mcp' ), $fp, '<strong>' . esc_html( $active['from'] ) . '</strong>', $verified );
				$chip = Ui::chip( 'ok', _x( 'from the hub', 'key state', 'bck-mcp' ) );
			}
			$h .= '<ul class="bck-status">' . Ui::status_item( $chip, $text ) . '</ul>';
		} elseif ( '' === $pending && ! is_array( $link['offer'] ) ) {
			/* translators: %s: address of the hub, e.g. my-site.com */
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'bad', __( 'no key', 'bck-mcp' ) ), sprintf( esc_html__( 'No backups run without a verified key. As soon as the hub %s sends its key, you accept it here.', 'bck-mcp' ), $hub ) ) . '</ul>';
		}
		if ( '' !== $pending || $active ) {
			$h .= '<div class="bck-actions"><button type="button" class="button' . ( '' !== $pending ? ' button-primary' : '' ) . '" id="bck-key-verify">' . esc_html__( 'Verify key', 'bck-mcp' ) . '</button></div>';
		}
		$h .= '<p class="bck-hint">' . esc_html__( 'A key of its own is not needed here. If this site should get one anyway, first disconnect it from the hub below under Hub.', 'bck-mcp' ) . '</p>';
		if ( count( $keys ) > 1 || ( $keys && 'active' !== $keys[0]['state'] ) ) {
			$h .= Admin_Backup::keys_html( $keys );
		}
		return $h . Ui::close();
	}

	/**
	 * Section "Schedule and notifications" with the main switch.
	 *
	 * @return string HTML.
	 */
	private static function schedule_section() {
		$s    = Schedule::settings();
		$next = Schedule::next_run();
		$h    = Ui::open( 'bck-schedule', __( 'Schedule and notifications', 'bck-mcp' ) )
			. '<div><label class="bck-toggle"><input type="checkbox" id="bck-schedule-toggle"' . checked( (bool) $s['enabled'], true, false ) . '>'
			. '<span class="bck-toggle-slider" aria-hidden="true"></span><span class="bck-toggle-label">' . ( $s['enabled'] ? esc_html__( 'Schedule is on', 'bck-mcp' ) : esc_html__( 'Schedule is off', 'bck-mcp' ) ) . '</span></label></div>'
			. '<p class="bck-toggle-desc">' . esc_html__( 'A backup every night: a full backup on Sundays, on the other days a daily backup with everything that is new since the full backup. Then the plugin uploads it to Google Drive and checks every file. When the schedule is off, backups are only made by hand.', 'bck-mcp' ) . '</p>';
		if ( $s['enabled'] && $next ) {
			if ( $next['due'] ) {
				$text = __( "Today's run is due and starts with the next call (WP-Cron or external cron job).", 'bck-mcp' );
			} else {
				$day  = wp_date( 'D', $next['time'] );
				$when = wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), $next['time'] );
				/* translators: 1: weekday, short, 2: date and time */
				$text = 'full' === $next['kind'] ? sprintf( __( 'Next run: %1$s %2$s, full backup.', 'bck-mcp' ), $day, $when ) : sprintf( __( 'Next run: %1$s %2$s, daily backup.', 'bck-mcp' ), $day, $when );
			}
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', __( 'Schedule on', 'bck-mcp' ) ), esc_html( $text ) );
			$by = Schedule::set_by_text();
			if ( '' !== $by ) {
				$h .= Ui::status_item( Ui::chip( 'info', __( 'Hub', 'bck-mcp' ) ), esc_html( $by . ' ' . __( 'You can change it or switch it off here.', 'bck-mcp' ) ) );
			}
			$h .= '</ul>';
		}
		$h .= '<div class="bck-form"><table class="bck-fields"><tr><th><label for="bck-schedule-time">' . esc_html_x( 'Time', 'time of day', 'bck-mcp' ) . '</label></th><td><input type="time" id="bck-schedule-time" value="' . esc_attr( $s['time'] ) . '" step="60"></td></tr>'
			. '<tr><th><label for="bck-schedule-mail">' . esc_html__( 'Send notifications about problems to', 'bck-mcp' ) . '</label></th><td><input type="email" id="bck-schedule-mail" class="regular-text" value="' . esc_attr( $s['mail'] ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">'
			. '<p class="bck-hint">' . esc_html__( 'Leave empty to use the address from the WordPress settings. A mail is sent when the third attempt of a night fails, when the upload fails three times in a row, or when no backup has reached Google Drive for 26 hours. At most one mail a day for each problem.', 'bck-mcp' ) . '</p></td></tr></table></div>'
			. '<div class="bck-actions"><button type="button" class="button" id="bck-mail-test">' . esc_html__( 'Send test mail', 'bck-mcp' ) . '</button>'
			. '<button type="button" class="button button-primary" id="bck-schedule-save">' . esc_html__( 'Save', 'bck-mcp' ) . '</button></div>';
		return $h . Ui::close();
	}

	/**
	 * Section "External cron job": the cron job the plugin can enter itself (or remove),
	 * otherwise the address for one set up by hand; below, the calls of the last 24 hours.
	 *
	 * @return string HTML.
	 */
	private static function cron_section() {
		$c = Crontab::settings();
		$p = Crontab::probe();
		$h = Ui::open( 'bck-cron', __( 'External cron job', 'bck-mcp' ) )
			/* translators: %s: minutes between two calls */
			. Ui::lead( sprintf( _n( 'WP-Cron checks only on a page view whether a backup is due. If nobody visits the site at night, the run starts later. A cron job at your host calls the site every %s minute and starts the due run on time. A call cannot trigger anything else.', 'WP-Cron checks only on a page view whether a backup is due. If nobody visits the site at night, the run starts later. A cron job at your host calls the site every %s minutes and starts the due run on time. A call cannot trigger anything else.', Crontab::EVERY, 'bck-mcp' ), number_format_i18n( Crontab::EVERY ) ) );
		if ( $p['present'] && $c['enabled'] ) {
			if ( $c['since'] ) {
				/* translators: 1: date, 2: time, e.g. 14:05 */
				$text = sprintf( __( 'Added to the cron job list of this web space by the plugin on %1$s at %2$s. When the plugin is deactivated, it takes the line out again.', 'bck-mcp' ), wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $c['since'] ), wp_date( 'H:i', (int) $c['since'] ) );
			} else {
				$text = __( 'Added to the cron job list of this web space by the plugin. When the plugin is deactivated, it takes the line out again.', 'bck-mcp' );
			}
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', _x( 'added', 'cron job state', 'bck-mcp' ) ), esc_html( $text ) ) . '</ul>'
				. '<div class="bck-actions"><button type="button" class="button" id="bck-cron-remove">' . esc_html__( 'Remove cron job', 'bck-mcp' ) . '</button></div>';
		} elseif ( $p['present'] ) {
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', __( 'set up at the host', 'bck-mcp' ) ), esc_html__( 'The cron job list of this web space contains a call of this site, set up in the customer area of the host. You can change or remove it there.', 'bck-mcp' ) ) . '</ul>';
		} elseif ( Probes::woken_by_hub() ) {
			$link = Hub_Link::get();
			if ( $link ) {
				/* translators: %s: name of the hub site */
				$text = sprintf( __( 'The hub %s wakes this site every 5 minutes. A cron job of its own is not needed. It does no harm either and keeps the schedule on time if the hub ever fails.', 'bck-mcp' ), $link['hub_label'] );
			} else {
				$text = __( 'The hub wakes this site every 5 minutes. A cron job of its own is not needed. It does no harm either and keeps the schedule on time if the hub ever fails.', 'bck-mcp' );
			}
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'ok', __( 'by the hub', 'bck-mcp' ) ), esc_html( $text ) ) . '</ul>';
		} elseif ( $p['ok'] ) {
			$h .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'info', _x( 'not set up', 'cron job state', 'bck-mcp' ) ), esc_html__( 'The plugin can add the cron job to the cron job list of this web space itself. Other entries stay untouched; on deactivation it takes its line out again.', 'bck-mcp' ) ) . '</ul>'
				. '<div class="bck-actions"><button type="button" class="button button-primary" id="bck-cron-install">' . esc_html__( 'Set up cron job', 'bck-mcp' ) . '</button></div>';
		} else {
			/* translators: %s: minutes between two calls */
			$text = $p['why'] . ' ' . sprintf( _n( 'Then set up the cron job in the customer area of your host (often under "Cron jobs", if your plan offers them) or with a service such as cron-job.org: call this address every %s minute.', 'Then set up the cron job in the customer area of your host (often under "Cron jobs", if your plan offers them) or with a service such as cron-job.org: call this address every %s minutes.', Crontab::EVERY, 'bck-mcp' ), number_format_i18n( Crontab::EVERY ) );
			$h   .= '<ul class="bck-status">' . Ui::status_item( Ui::chip( 'info', __( 'by hand', 'bck-mcp' ) ), esc_html( $text ) ) . '</ul>';
		}
		if ( '' !== $c['error'] ) {
			$h .= '<p class="bck-alert">' . esc_html( $c['error'] ) . '</p>';
		}
		$h .= '<div class="bck-copyline"><code id="bck-tick-url">' . esc_html( Probes::tick_url() ) . '</code> <button type="button" class="button button-small" id="bck-copy-url">' . esc_html__( 'Copy', 'bck-mcp' ) . '</button></div>'
			. '<div class="bck-result">' . Admin::rows_html( Probes::tick_rows() ) . '</div>';
		$starts = array();
		foreach ( Runs::latest( 20 ) as $r ) {
			if ( 'schedule' === $r['trigger'] && 1 === (int) $r['attempt'] && in_array( $r['kind'], array( 'full', 'daily' ), true ) ) {
				$starts[] = wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), (int) $r['start'] ) . ' ' . wp_date( 'H:i', (int) $r['start'] );
			}
			if ( count( $starts ) >= 5 ) {
				break;
			}
		}
		if ( $starts ) {
			/* translators: 1: planned time, e.g. 01:00, 2: list of start times */
			$h .= '<p class="bck-hint">' . esc_html( sprintf( __( 'Start of the last nightly runs (planned %1$s): %2$s.', 'bck-mcp' ), Schedule::settings()['time'], implode( ', ', $starts ) ) ) . '</p>';
		}
		return $h . Ui::close();
	}

	/**
	 * Section "Updates": the installed and the newest version, whether WordPress installs
	 * updates of bck-mcp by itself, how many days it waits first and, on a site of a hub, that
	 * the hub releases new versions.
	 *
	 * @return string HTML.
	 */
	private static function updates_section() {
		$s       = Updater::settings();
		$info    = Updater::info();
		$p       = Updater::pending();
		$auto    = Updater::auto_enabled();
		$link    = Hub_Link::get();
		$plugins = '<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Plugins page', 'bck-mcp' ) . '</a>';
		$h       = Ui::open( 'bck-updates', __( 'Updates', 'bck-mcp' ) )
			. Ui::lead( __( 'New versions of bck-mcp come signed from GitHub. WordPress installs them by itself if automatic updates are switched on for bck-mcp on the Plugins page. Here you set how long this site waits first. Updating by hand on the Plugins page is always possible.', 'bck-mcp' ) );
		if ( ! $p ) {
			$chip = Ui::chip( $info ? 'ok' : 'info', $info ? _x( 'up to date', 'update state', 'bck-mcp' ) : _x( 'unknown', 'update state', 'bck-mcp' ) );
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
		$h .= '<ul class="bck-status">' . Ui::status_item( $chip, esc_html( $text ) );
		if ( $auto ) {
			/* translators: %s: link "Plugins page" */
			$h .= Ui::status_item( Ui::chip( 'ok', _x( 'automatic', 'update state', 'bck-mcp' ) ), sprintf( esc_html__( 'Automatic updates are switched on for bck-mcp on the %s.', 'bck-mcp' ), $plugins ) );
		} else {
			/* translators: %s: link "Plugins page" */
			$h .= Ui::status_item( Ui::chip( 'info', __( 'by hand', 'bck-mcp' ) ), sprintf( esc_html__( 'Automatic updates are off for bck-mcp. You can switch them on on the %s; the waiting time below then applies.', 'bck-mcp' ), $plugins ) );
		}
		if ( $link ) {
			/* translators: 1: address of the hub, e.g. my-site.com, 2: version of bck-mcp on the hub */
			$h .= Ui::status_item( Ui::chip( 'info', __( 'Hub', 'bck-mcp' ) ), esc_html( sprintf( __( 'This site belongs to the hub %1$s (bck-mcp %2$s there). By itself it installs only versions that already run on the hub, so update the hub first. The hub passes on its version at its morning check and while its page All sites is open.', 'bck-mcp' ), $link['hub_label'], '' !== (string) $link['hub_version'] ? $link['hub_version'] : _x( 'unknown', 'version', 'bck-mcp' ) ) ) );
		}
		$h .= '</ul><div class="bck-form"><table class="bck-fields"><tr><th><label for="bck-update-delay">' . esc_html__( 'Waiting time for automatic updates', 'bck-mcp' ) . '</label></th><td><select id="bck-update-delay">';
		foreach ( Updater::DELAYS as $d ) {
			/* translators: %s: number of days */
			$label = 0 === $d ? __( 'none, at once', 'bck-mcp' ) : sprintf( _n( '%s day', '%s days', $d, 'bck-mcp' ), number_format_i18n( $d ) );
			$h    .= '<option value="' . (int) $d . '"' . selected( $s['delay'], $d, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$hint = $link ? __( 'A site of a hub waits for the hub anyway, so no extra days are needed here. If you choose days, the site waits for both; the days count from when it first sees a new version.', 'bck-mcp' ) : __( 'Counted from when this site first sees a new version. If an even newer version comes out in the meantime, the waiting starts again. A good choice: no waiting on a test site, 3 days on all others. A fault then shows up on the test site first and can be fixed before the other sites update.', 'bck-mcp' );
		$h   .= '</select><p class="bck-hint">' . esc_html( $hint ) . '</p></td></tr></table></div>'
			. '<div class="bck-actions"><button type="button" class="button button-primary" id="bck-updates-save">' . esc_html__( 'Save', 'bck-mcp' ) . '</button></div>';
		return $h . Ui::close();
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		?>
		<div class="wrap bck-wrap">
			<?php
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo Ui::title( __( 'Settings', 'bck-mcp' ), __( 'What is set up once: your key, the connection to Google Drive, the schedule with notifications, a cron job for an on-time start if your host offers it, if you like the hub for several sites, and how long automatic updates wait.', 'bck-mcp' ) );
			echo Admin::notices();
			echo Admin_Google::notice( Google::settings() );
			echo Ui::stats( self::cards() );
			echo self::key_section();
			echo Admin_Google::connection_section();
			echo self::schedule_section();
			echo self::cron_section();
			echo Admin_Hub::settings_section();
			echo self::updates_section();
			// phpcs:enable
			?>
		</div>
		<?php
	}
}

<?php
/**
 * bck-mcp - encrypted backups to Google Drive, with an MCP server for Claude.
 *
 * Menu: Backups, Settings, Diagnostics, MCP Server, and Setup until the setup is done. An
 * install can be the hub for several sites (page All sites, class-hub.php); every other install
 * can link to it (class-hub-link.php). Updates come signed from the GitHub releases
 * (class-updater.php).
 *
 * @package BCK_MCP
 *
 * @wordpress-plugin
 * Plugin Name:       bck-mcp
 * Description:       Encrypted nightly backups to Google Drive, with failure mails and a read-only MCP server.
 * Version:           0.9.22
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Roger Kirchhoff
 * Author URI:        https://grp.solutions
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://github.com/mistermusiker/bck-mcp
 * Text Domain:       bck-mcp
 * Domain Path:       /languages
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION        = '0.9.22'; // Keep in sync with the Version header above.
const OPTION_RESULTS = 'bck_mcp_selftest_results';
const OPTION_WORKDIR = 'bck_mcp_workdir';
const OPTION_TICKS   = 'bck_mcp_ticks';
const CRON_HOOK      = 'bck_mcp_cron_probe';

define( 'BCK_MCP_DIR', plugin_dir_path( __FILE__ ) );
define( 'BCK_MCP_URL', plugin_dir_url( __FILE__ ) );

require_once BCK_MCP_DIR . 'includes/class-workdir.php';
require_once BCK_MCP_DIR . 'includes/class-selftest.php';
require_once BCK_MCP_DIR . 'includes/class-probes.php';
require_once BCK_MCP_DIR . 'includes/class-crontab.php';
require_once BCK_MCP_DIR . 'includes/class-secrets.php';
require_once BCK_MCP_DIR . 'includes/class-google.php';
require_once BCK_MCP_DIR . 'includes/class-upload-probe.php';
require_once BCK_MCP_DIR . 'includes/class-big-probe.php';
require_once BCK_MCP_DIR . 'includes/class-keys.php';
require_once BCK_MCP_DIR . 'includes/class-crypt-file.php';
require_once BCK_MCP_DIR . 'includes/class-tar.php';
require_once BCK_MCP_DIR . 'includes/class-engine.php';
require_once BCK_MCP_DIR . 'includes/class-backup-job.php';
require_once BCK_MCP_DIR . 'includes/class-verify-job.php';
require_once BCK_MCP_DIR . 'includes/class-restore-job.php';
require_once BCK_MCP_DIR . 'includes/class-restore-switch.php';
require_once BCK_MCP_DIR . 'includes/class-download.php';
require_once BCK_MCP_DIR . 'includes/class-runs.php';
require_once BCK_MCP_DIR . 'includes/class-upload-job.php';
require_once BCK_MCP_DIR . 'includes/class-drive-import.php';
require_once BCK_MCP_DIR . 'includes/class-schedule.php';
require_once BCK_MCP_DIR . 'includes/class-mcp.php';
require_once BCK_MCP_DIR . 'includes/class-hub-link.php';
require_once BCK_MCP_DIR . 'includes/class-hub.php';
require_once BCK_MCP_DIR . 'includes/class-address.php';
require_once BCK_MCP_DIR . 'includes/class-updater.php';
require_once BCK_MCP_DIR . 'includes/class-upgrade.php';
require_once BCK_MCP_DIR . 'admin/class-ui.php';
require_once BCK_MCP_DIR . 'admin/class-admin.php';
require_once BCK_MCP_DIR . 'admin/class-admin-backup.php';
require_once BCK_MCP_DIR . 'admin/class-admin-settings.php';
require_once BCK_MCP_DIR . 'admin/class-admin-setup.php';
require_once BCK_MCP_DIR . 'admin/class-admin-google.php';
require_once BCK_MCP_DIR . 'admin/class-admin-mcp.php';
require_once BCK_MCP_DIR . 'admin/class-admin-hub.php';
require_once BCK_MCP_DIR . 'admin/class-admin-rescue.php';
require_once BCK_MCP_DIR . 'admin/class-admin-restore.php';
require_once BCK_MCP_DIR . 'admin/class-admin-emergency.php';

// Stored data from an older version is converted before anything reads it: on plugins_loaded,
// after pluggable.php (wp_salt for Secrets) and before init, cron, REST and the admin.
add_action( 'plugins_loaded', array( __NAMESPACE__ . '\\Upgrade', 'maybe_run' ), 0 );

Probes::init();
Google::init();
Engine::init();
Schedule::init();
Mcp::init();
Hub_Link::init();
Hub::init();
Address::init();
Updater::init();

add_action( 'init', __NAMESPACE__ . '\\load_textdomain' );

if ( is_admin() ) {
	Admin::init();
	Admin_Backup::init();
	Admin_Settings::init();
	Admin_Setup::init();
	Admin_Google::init();
	Admin_Mcp::init();
	Admin_Hub::init();
	Admin_Rescue::init();
	Admin_Restore::init();
}

register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );

/**
 * Translations of the PHP texts (the scripts get theirs through wp_set_script_translations()).
 */
function load_textdomain() {
	load_plugin_textdomain( 'bck-mcp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}

/**
 * Activation: switch automatic updates on for a fresh site (Updater::first_activation, once),
 * start the five-minute WP-Cron event, put back the cron job line that deactivation took out,
 * and open the Setup page once (Admin_Setup::maybe_redirect, only while the setup is not done).
 */
function activate() {
	Updater::first_activation();
	Probes::schedule_wp_cron();
	Crontab::resume();
	set_transient( Admin_Setup::REDIRECT, 1, MINUTE_IN_SECONDS );
}

/**
 * Deactivation: stop the WP-Cron event, take the plugin's own cron job line out of the crontab
 * (it calls an address that is gone while the plugin is off) and remove leftover test files.
 */
function deactivate() {
	Probes::unschedule_wp_cron();
	Crontab::pause();
	Workdir::clean();
}

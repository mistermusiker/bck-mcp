<?php
/**
 * Uninstall: remove options (including those of the hub and of the link to a hub), transients,
 * the WP-Cron event and the working folder including the local backups. The backups in Google
 * Drive stay. Runs without the plugin's classes and text domain.
 *
 * @package BCK_MCP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$bck_mcp_name = get_option( 'bck_mcp_workdir' );

// Hub: one option per linked site, listed in bck_mcp_hub_sites (plus the entry "self").
$bck_mcp_hub_ids = get_option( 'bck_mcp_hub_sites', array() );
foreach ( array_merge( array( 'self' ), is_array( $bck_mcp_hub_ids ) ? $bck_mcp_hub_ids : array() ) as $bck_mcp_hub_id ) {
	if ( is_string( $bck_mcp_hub_id ) && preg_match( '/^[a-z0-9]{1,32}$/', $bck_mcp_hub_id ) ) {
		delete_option( 'bck_mcp_hub_site_' . $bck_mcp_hub_id );
	}
}

foreach ( array( 'bck_mcp_selftest_results', 'bck_mcp_workdir', 'bck_mcp_ticks', 'bck_mcp_google', 'bck_mcp_keys', 'bck_mcp_job', 'bck_mcp_lock', 'bck_mcp_engine_token', 'bck_mcp_verify_result', 'bck_mcp_cancel', 'bck_mcp_download', 'bck_mcp_runs', 'bck_mcp_drive', 'bck_mcp_drive_check', 'bck_mcp_schedule', 'bck_mcp_schedule_state', 'bck_mcp_mcp', 'bck_mcp_mcp_log', 'bck_mcp_mcp_used', 'bck_mcp_test_kill', 'bck_mcp_tick_claim', 'bck_mcp_schema', 'bck_mcp_hub', 'bck_mcp_hub_sites', 'bck_mcp_hub_pairs', 'bck_mcp_hub_lock', 'bck_mcp_hub_wake', 'bck_mcp_hub_link', 'bck_mcp_hub_nonces', 'bck_mcp_crontab', 'bck_mcp_updates' ) as $bck_mcp_option ) {
	delete_option( $bck_mcp_option );
}
foreach ( array( 'bck_mcp_chain', 'bck_mcp_limit', 'bck_mcp_upload_probe', 'bck_mcp_big_probe', 'bck_mcp_setup_redirect' ) as $bck_mcp_transient ) {
	delete_transient( $bck_mcp_transient );
}
delete_site_transient( 'bck_mcp_update' );
wp_clear_scheduled_hook( 'bck_mcp_cron_probe' );

if ( is_string( $bck_mcp_name ) && preg_match( '/^bck-mcp-[a-f0-9]{16}$/', $bck_mcp_name ) ) {
	$bck_mcp_uploads = wp_upload_dir( null, false );
	foreach ( array( untrailingslashit( WP_CONTENT_DIR ), untrailingslashit( $bck_mcp_uploads['basedir'] ) ) as $bck_mcp_parent ) {
		$bck_mcp_base = $bck_mcp_parent . '/' . $bck_mcp_name;
		if ( ! is_dir( $bck_mcp_base ) ) {
			continue;
		}
		// Two levels: backups/<folder>/files and in-progress/<folder>/files, then the files above.
		$bck_mcp_subs = array();
		foreach ( array( 'backups', 'in-progress' ) as $bck_mcp_area ) {
			$bck_mcp_found = glob( $bck_mcp_base . '/' . $bck_mcp_area . '/*', GLOB_ONLYDIR );
			foreach ( is_array( $bck_mcp_found ) ? $bck_mcp_found : array() as $bck_mcp_dir ) {
				$bck_mcp_subs[] = $bck_mcp_dir;
			}
		}
		foreach ( array( 'backups', 'in-progress', 'diagnostics' ) as $bck_mcp_area ) {
			$bck_mcp_subs[] = $bck_mcp_base . '/' . $bck_mcp_area;
		}
		$bck_mcp_subs[] = $bck_mcp_base;
		foreach ( $bck_mcp_subs as $bck_mcp_dir ) {
			if ( ! is_dir( $bck_mcp_dir ) || is_link( $bck_mcp_dir ) ) {
				continue;
			}
			foreach ( (array) scandir( $bck_mcp_dir ) as $bck_mcp_entry ) {
				$bck_mcp_file = $bck_mcp_dir . '/' . $bck_mcp_entry;
				if ( is_string( $bck_mcp_entry ) && '.' !== $bck_mcp_entry && '..' !== $bck_mcp_entry && is_file( $bck_mcp_file ) ) {
					@unlink( $bck_mcp_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
			@rmdir( $bck_mcp_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}
}

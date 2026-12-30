<?php

if (!defined('WP_UNINSTALL_PLUGIN'))
	exit;

require_once plugin_dir_path(__FILE__) . 'admin/services/HesabfaLogService.php';

hesabfaLogService::removeLogDir();

wp_clear_scheduled_hook('hesabfa_check_for_sync_cron');
wp_unschedule_hook('hesabfa_retry_webhook');
wp_unschedule_hook('hesabfa_continue_changes');

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall must find every plugin option, including non-autoloaded values, before deleting them.
$hesabfa_options = $wpdb->get_col($wpdb->prepare(
    'SELECT option_name FROM %i WHERE option_name LIKE %s',
    $wpdb->options,
    $wpdb->esc_like('hesabfa_') . '%'
));
foreach ($hesabfa_options as $hesabfa_option) {
    delete_option($hesabfa_option);
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Discover current per-user export transient names and orphaned timeouts during uninstall.
$hesabfa_transient_options = $wpdb->get_col($wpdb->prepare(
    'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
    $wpdb->options,
    $wpdb->esc_like('_transient_hesabfa_run_') . '%',
    $wpdb->esc_like('_transient_timeout_hesabfa_run_') . '%'
));
delete_transient('hesabfa_api_pause_until');
delete_transient('hesabfa_price_lists_cache');
delete_option('_transient_hesabfa_price_lists_cache');
delete_option('_transient_timeout_hesabfa_price_lists_cache');
foreach ($hesabfa_transient_options as $hesabfa_option) {
    if (preg_match('/^_transient_(?:timeout_)?(hesabfa_run_(?:export_products|product_result|export_customers|sync_orders)_\d+)$/D', $hesabfa_option, $hesabfa_matches)) {
        delete_transient($hesabfa_matches[1]);

        delete_option($hesabfa_option);
    }
}

// The old plugin owns the ssbhesabfa table. Migration only reads from it.


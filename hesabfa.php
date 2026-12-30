<?php

/**
 * @link              https://www.hesabfa.com/
 * @since             1.0.0
 * @package           hesabfa
 *
 * @wordpress-plugin
 * Plugin Name:       Hesabfa
 * Description:       Independent integration connecting WooCommerce to Hesabfa online accounting.
 * Version:           3.1.4
 * Author:            hesabfa
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hesabfa
 * Domain Path:       /languages
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 3.0.0
 */

if (!defined('WPINC')) {
	die;
}

define('hesabfa_VERSION', '3.1.4');

require_once __DIR__ . '/admin/services/HesabfaLogService.php';
require_once __DIR__ . '/includes/class-hesabfa-loader.php';

add_action('before_woocommerce_init', hesabfa_Loader::guard(function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
}));

require_once plugin_dir_path( __FILE__ ) . 'Models/Item.php';
require_once plugin_dir_path( __FILE__ ) . 'Models/Contact.php';
require_once plugin_dir_path( __FILE__ ) . 'Models/Invoice.php';
require_once plugin_dir_path( __FILE__ ) . 'Models/WarehouseReceipt.php';
require_once plugin_dir_path( __FILE__ ) . 'Models/ErrorMessage.php';
require_once plugin_dir_path( __FILE__ ) . 'Models/Response.php';

function hesabfa_activate() {
    try {
        require_once __DIR__ . '/includes/class-hesabfa-activator.php';
        hesabfa_Activator::activate();
    } catch (Throwable $e) {
        hesabfaLogService::exception('Activation', $e);
        wp_die(esc_html__('Operation failed. Please check the Hesabfa log.', 'hesabfa'));
    }
}

function hesabfa_deactivate() {
    try {
        require_once __DIR__ . '/includes/class-hesabfa-deactivator.php';
        hesabfa_Deactivator::deactivate();
    } catch (Throwable $e) {
        hesabfaLogService::exception('Deactivation', $e);
    }
}

register_activation_hook( __FILE__, 'hesabfa_activate' );
register_deactivation_hook( __FILE__, 'hesabfa_deactivate' );

require plugin_dir_path( __FILE__ ) . 'includes/class-hesabfa.php';

function hesabfa_run() {
	$plugin = new hesabfa();
	$plugin->run();
}

if (function_exists('mb_substr') && function_exists('mb_convert_encoding') && function_exists('mb_strpos') && function_exists('mb_strtolower')) {
    add_action('plugins_loaded', hesabfa_Loader::guard('hesabfa_run'));
} else {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>' . esc_html__('Hesabfa Accounting requires the PHP mbstring extension.', 'hesabfa') . '</p></div>';
    });
}

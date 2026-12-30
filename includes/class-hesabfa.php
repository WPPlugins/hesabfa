<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa
{

    protected $loader;

    protected $plugin_name;

    protected $version;
    public function __construct()
    {
        if (defined('hesabfa_VERSION')) {
            $this->version = hesabfa_VERSION;
        } else {
            $this->version = '3.1.2';
        }
        $this->plugin_name = 'hesabfa';

        $this->load_dependencies();
        $this->set_locale();
        $this->define_admin_hooks();
    }
    private function load_dependencies()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-hesabfa-loader.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-hesabfa-i18n.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-hesabfa-admin.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-hesabfa-api.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-hesabfa-validation.php';

        $this->loader = new hesabfa_Loader();
    }
    private function set_locale()
    {
        $plugin_i18n = new hesabfa_i18n();
        $this->loader->add_action('init', $plugin_i18n, 'register_languages', 0);
    }
    private function define_admin_hooks()
    {
        $plugin_admin = new hesabfa_Admin($this->get_plugin_name(), $this->get_version());
        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_styles');
        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_scripts');
        $this->loader->add_action( 'admin_init', $plugin_admin, 'hesabfa_maybe_auto_delete_old_logs' );
        $this->loader->add_filter('query_vars', $plugin_admin, 'hesabfa_query_vars');
        $this->loader->add_action('parse_request', $plugin_admin, 'hesabfa_parse_request');
        $this->loader->add_action('rest_api_init', $plugin_admin, 'hesabfa_register_webhook_route');
        $this->loader->add_action('admin_post_hesabfa_download_log', 'hesabfa_Setting', 'hesabfa_download_log');
        $this->loader->add_filter('cron_schedules', $plugin_admin, 'hesabfa_add_cron_schedules');
        if (class_exists('WooCommerce') && function_exists('wc_get_product')) {
            require_once __DIR__ . '/class-hesabfa-webhook.php';
            $this->loader->add_action(hesabfa_Webhook::RETRY_HOOK, 'hesabfa_Webhook', 'retry', 10, 5);
            $this->loader->add_action(hesabfa_Webhook::CONTINUE_HOOK, 'hesabfa_Webhook', 'resume');
            $this->loader->add_action(hesabfa_Admin::SYNC_CRON_HOOK, $plugin_admin, 'hesabfa_check_for_sync_cron_callback');
            $this->loader->add_action('init', $plugin_admin, 'hesabfa_init_internal');

            $this->loader->add_filter('duplicate_post_excludelist_filter', $plugin_admin, 'hesabfa_exclude_item_code_from_duplicate');
            $this->loader->add_filter('woocommerce_duplicate_product_exclude_meta', $plugin_admin, 'hesabfa_exclude_item_code_from_duplicate');
            $this->loader->add_action('duplicate_post_after_duplicated', $plugin_admin, 'hesabfa_clear_item_code_on_duplicate', 10, 1);
            $this->loader->add_action('woocommerce_product_duplicate', $plugin_admin, 'hesabfa_clear_item_code_on_wc_duplicate', 10, 1);
            if (get_option('hesabfa_live_mode')) {
                if ((string) get_option('hesabfa_hesabfa_default_currency') === '0') {
                    $this->loader->add_action('admin_notices', $plugin_admin, 'hesabfa_currency_notice');
                }
                $this->loader->add_filter( 'manage_edit-product_columns', $plugin_admin,'admin_products_hesabfaId_column', 12 );
                $this->loader->add_action( 'manage_product_posts_custom_column', $plugin_admin, 'admin_products_hesabfaId_column_content', 10, 2 );
                $this->loader->add_action('admin_notices', $plugin_admin, 'hesabfa_general_notices');
                $this->loader->add_action('woocommerce_new_order_item', $plugin_admin, 'hesabfa_record_line_regular_price', 10, 2);
                $this->loader->add_filter('woocommerce_product_pre_search_products', $plugin_admin, 'admin_products_search_by_hesabfa_code', 10, 6);
                $this->loader->add_filter('user_search_columns', $plugin_admin, 'admin_users_capture_search_columns', 10, 3);
                $this->loader->add_action('pre_user_query', $plugin_admin, 'admin_users_search_by_hesabfa_code');
                $this->loader->add_filter('manage_users_columns', $plugin_admin, 'admin_users_hesabfaCode_column');
                $this->loader->add_filter('manage_users_custom_column', $plugin_admin, 'admin_users_hesabfaCode_column_content', 10, 3);
                if (get_option('woocommerce_custom_orders_table_enabled') == 'yes') {
                    $this->loader->add_filter( 'woocommerce_shop_order_list_table_columns', $plugin_admin, 'custom_hesabfa_column_order_list', 20);
                    $this->loader->add_action( 'woocommerce_shop_order_list_table_custom_column', $plugin_admin, 'custom_orders_list_column_content', 10, 2 );
	                $this->loader->add_filter('bulk_actions-woocommerce_page_wc-orders', $plugin_admin, 'custom_orders_list_bulk_action', 20, 1);
	                $this->loader->add_filter('handle_bulk_actions-woocommerce_page_wc-orders', $plugin_admin, 'custom_orders_list_bulk_action_run', 10, 3);
                    $this->loader->add_filter('woocommerce_order_table_search_query_meta_keys', $plugin_admin, 'admin_orders_search_meta_keys');
                } else {
                    $this->loader->add_filter('manage_edit-shop_order_columns', $plugin_admin, 'custom_hesabfa_column_order_list', 20);
                    $this->loader->add_action('manage_shop_order_posts_custom_column', $plugin_admin, 'custom_orders_list_column_content', 20, 2);
	                $this->loader->add_filter('bulk_actions-edit-shop_order', $plugin_admin, 'custom_orders_list_bulk_action', 20, 1);
	                $this->loader->add_filter('handle_bulk_actions-edit-shop_order', $plugin_admin, 'custom_orders_list_bulk_action_run', 10, 3);
                    $this->loader->add_filter('woocommerce_shop_order_search_fields', $plugin_admin, 'admin_orders_search_meta_keys');
                }
                $additionalFieldsMode = (string) get_option('hesabfa_contact_add_additional_checkout_fields_hesabfa');
                if ($additionalFieldsMode === '1') {
                    $this->loader->add_filter('woocommerce_checkout_fields', $plugin_admin, 'add_additional_fields_to_checkout', 10, 1);
                    $this->loader->add_action('woocommerce_after_checkout_validation', $plugin_admin, 'hesabfa_validate_additional_checkout_fields', 10, 2);
                    $this->loader->add_action('woocommerce_init', $plugin_admin, 'hesabfa_register_block_checkout_fields');
                    $this->loader->add_action('woocommerce_blocks_validate_location_order_fields', $plugin_admin, 'hesabfa_validate_block_checkout_fields', 10, 3);
                    $this->loader->add_action('woocommerce_set_additional_field_value', $plugin_admin, 'hesabfa_copy_block_checkout_field', 10, 4);
                }
                if ($additionalFieldsMode === '1' || $additionalFieldsMode === '2') {
                    $this->loader->add_action('woocommerce_admin_order_data_after_billing_address', $plugin_admin, 'show_additional_fields_in_order_detail', 10, 1);
                }
                if(get_option('hesabfa_item_note_checkbox') == 'yes') {
                    $this->loader->add_action('woocommerce_before_add_to_cart_button', $plugin_admin, 'hesabfa_render_item_note_field');
                    $this->loader->add_filter('woocommerce_add_to_cart_validation', $plugin_admin, 'hesabfa_validate_item_note', 10, 3);
                    $this->loader->add_filter('woocommerce_add_cart_item_data', $plugin_admin, 'hesabfa_add_item_note_to_cart_item_data', 10, 2);
                    $this->loader->add_filter('woocommerce_get_cart_item_from_session', $plugin_admin, 'hesabfa_restore_item_note_from_session', 10, 2);
                    $this->loader->add_action('woocommerce_checkout_create_order_line_item', $plugin_admin, 'hesabfa_save_item_note_to_order_line_item', 10, 3);
                    $this->loader->add_filter('woocommerce_order_item_display_meta_key', $plugin_admin, 'hesabfa_item_note_display_meta_key', 10, 3);
                }
                $orderStatusPriority = get_option('hesabfa_save_order_option') == 0 ? 10 : 20;
                $this->loader->add_action('woocommerce_order_status_changed', $plugin_admin, 'hesabfa_hook_order_status_change', $orderStatusPriority, 3);
                $this->loader->add_action('woocommerce_new_order', $plugin_admin, 'hesabfa_hook_new_order', 10, 1);
                $this->loader->add_action('edit_user_profile', $plugin_admin, 'hesabfa_hook_edit_user');
                $this->loader->add_action('user_register', $plugin_admin, 'hesabfa_hook_user_register');
                $this->loader->add_action('personal_options_update', $plugin_admin, 'hesabfa_hook_user_register');
                $this->loader->add_action('profile_update', $plugin_admin, 'hesabfa_hook_user_register');
                $this->loader->add_action('delete_user', $plugin_admin, 'hesabfa_hook_delete_user');
                $this->loader->add_action('woocommerce_update_product', $plugin_admin, 'hesabfa_hook_new_product');
                $this->loader->add_action('woocommerce_new_product', $plugin_admin, 'hesabfa_hook_new_product');
                $this->loader->add_action('woocommerce_new_product_variation', $plugin_admin, 'hesabfa_hook_save_product_variation');
                $this->loader->add_action('before_delete_post', $plugin_admin, 'hesabfa_hook_delete_product');
                $this->loader->add_action('woocommerce_save_product_variation', $plugin_admin, 'hesabfa_hook_save_product_variation', 10, 3);
                $this->loader->add_filter('woocommerce_product_data_tabs', $plugin_admin, 'add_hesabfa_product_data_tab');
                $this->loader->add_action('woocommerce_product_data_panels', $plugin_admin, 'add_hesabfa_product_data_fields');

            } elseif (!get_option('hesabfa_live_mode')) {
                if (get_option('hesabfa_business_expired'))
                    $this->loader->add_action('admin_notices', $plugin_admin, 'hesabfa_business_expired_notice');
                else
                    $this->loader->add_action('admin_notices', $plugin_admin, 'hesabfa_live_mode_notice');
            }
            $this->loader->add_action('admin_init', $plugin_admin, 'hesabfa_guard_admin_ajax', 0);
            $this->loader->add_action('wp_ajax_hesabfa_adminExportProducts', $plugin_admin, 'adminExportProductsCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminExportProductsJobStatus', $plugin_admin, 'adminExportProductsJobStatusCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminImportProducts', $plugin_admin, 'adminImportProductsCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminExportProductsOpeningQuantity', $plugin_admin, 'adminExportProductsOpeningQuantityCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminExportProductsOpeningQuantityJobStatus', $plugin_admin, 'adminExportProductsOpeningQuantityJobStatusCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminExportCustomers', $plugin_admin, 'adminExportCustomersCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminExportCustomersJobStatus', $plugin_admin, 'adminExportCustomersJobStatusCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminSyncChanges', $plugin_admin, 'adminSyncChangesCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminSyncProducts', $plugin_admin, 'adminSyncProductsCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminCompareProducts', $plugin_admin, 'adminCompareProductsCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminApplyDifferences', $plugin_admin, 'adminApplyDifferencesCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminSyncOrders', $plugin_admin, 'adminSyncOrdersCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminUpdateProducts', $plugin_admin, 'adminUpdateProductsCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminSubmitInvoice', $plugin_admin, 'adminSubmitInvoiceCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminRemoveInvoice', $plugin_admin, 'adminRemoveInvoiceCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminCleanLogFile', $plugin_admin, 'adminCleanLogFileCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminSyncProductsManually', $plugin_admin, 'adminSyncProductsManuallyCallback', 10, 4);
            $this->loader->add_action('wp_ajax_hesabfa_adminRemoveLinks', $plugin_admin, 'adminRemoveLinksCallback', 10, 4);
            $this->loader->add_action('wp_ajax_hesabfa_adminClearPluginData', $plugin_admin, 'adminClearPluginDataCallback', 10, 4);
            $this->loader->add_action('wp_ajax_hesabfa_adminInstallPluginData', $plugin_admin, 'adminInstallPluginDataCallback', 10, 4);
            $this->loader->add_action('wp_ajax_hesabfa_adminChangeProductCode', $plugin_admin, 'adminChangeProductCodeCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminDeleteProductLink', $plugin_admin, 'adminDeleteProductLinkCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminDeleteContactLink', $plugin_admin, 'adminDeleteContactLinkCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminUpdateProduct', $plugin_admin, 'adminUpdateProductCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminChangeProductsCode', $plugin_admin, 'adminChangeProductsCodeCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminDeleteProductsLink', $plugin_admin, 'adminDeleteProductsLinkCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminUpdateProductAndVariations', $plugin_admin, 'adminUpdateProductAndVariationsCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminTestWebhook', $plugin_admin, 'adminTestWebhookCallback');
            $this->loader->add_action('wp_ajax_hesabfa_adminDuplicatesList', 'hesabfa_Duplicates', 'ajax_list');
            $this->loader->add_action('wp_ajax_hesabfa_adminDuplicatesRemove', 'hesabfa_Duplicates', 'ajax_remove');
            $this->loader->add_action('wp_ajax_hesabfa_adminDuplicatesAuto', 'hesabfa_Duplicates', 'ajax_auto');

        } else {
            $this->loader->add_action('admin_notices', $plugin_admin, 'hesabfa_missing_notice');
        }
    }
    public function run() {$this->loader->run();}
    public function get_plugin_name() {return $this->plugin_name;}
    public function get_loader() {return $this->loader;}
    public function get_version() {return $this->version;}
}

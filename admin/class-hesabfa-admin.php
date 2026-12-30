<?php

if (!defined('ABSPATH')) {
    exit;
}

include_once(plugin_dir_path(__DIR__) . 'admin/services/HesabfaLogService.php');

class hesabfa_Admin
{

    private $plugin_name;

    private $version;

    private $hesabfa_user_search_fragment;

    public function __construct($plugin_name, $version)
    {
        $this->plugin_name = $plugin_name;
        $this->version = $version;
        $this->load_dependencies();
    }
    const REQUIRED_CAPABILITY = 'manage_woocommerce';
    const AJAX_NONCE_ACTION = 'hesabfa_admin_ajax';

    private function is_plugin_screen(string $hook_suffix): bool
    {
        return in_array($hook_suffix, array(
            'toplevel_page_hesabfa-option',
            get_plugin_page_hookname('hesabfa-sync-products-manually', 'hesabfa-option'),
            get_plugin_page_hookname('hesabfa-duplicates', 'hesabfa-option'),
        ), true);
    }

    public function enqueue_styles($hook_suffix = '')
    {
        $screen = get_current_screen();
        if ($this->is_plugin_screen($hook_suffix) || ($screen && $screen->id === 'product' && get_option('hesabfa_live_mode'))) {
            $asset = __DIR__ . '/css/hesabfa-admin.css';
            $version = is_file($asset) ? $this->version . '-' . filemtime($asset) : $this->version;
            wp_enqueue_style($this->plugin_name, plugin_dir_url(__FILE__) . 'css/hesabfa-admin.css', array(), $version, 'all');
        }
        if ($screen && in_array($screen->id, array('edit-product', 'users', 'edit-shop_order', 'woocommerce_page_wc-orders'), true)
            && get_option('hesabfa_live_mode')) {
            $handle = $this->plugin_name . '-columns';
            wp_register_style($handle, false, array(), $this->version);
            wp_enqueue_style($handle);
            wp_add_inline_style($handle, '.wp-list-table .column-hesabfaCode { width: 100px; text-align: center; color: #2271b1; }');
        }
    }

    public function enqueue_scripts($hook_suffix = '')
    {
        $screen = get_current_screen();
        $needed = $this->is_plugin_screen($hook_suffix)
            || ($screen && get_option('hesabfa_live_mode') && in_array($screen->id, array(
                'product', 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders', 'user-edit', 'profile',
            ), true));

        if (!$needed || !current_user_can(self::REQUIRED_CAPABILITY)) {
            return;
        }

        $asset = __DIR__ . '/js/hesabfa-admin.js';
        $ver = is_file($asset) ? $this->version . '-' . filemtime($asset) : $this->version;
        wp_enqueue_script($this->plugin_name, plugin_dir_url(__FILE__) . 'js/hesabfa-admin.js', array('jquery'), $ver, false);
        wp_localize_script($this->plugin_name, 'hesabfaAdmin', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::AJAX_NONCE_ACTION),
            'pendingProductJobs' => $hook_suffix === 'toplevel_page_hesabfa-option'
                ? hesabfa_Admin_Functions::pendingProductExportGuids() : [],
            'unsavedChanges' => __('Unsaved changes', 'hesabfa'),
            'webhookTesting' => __('Testing…', 'hesabfa'),
            'webhookTestFailed' => __('The test request itself failed to run. Check the browser console.', 'hesabfa'),
        ));

        if ($hook_suffix === get_plugin_page_hookname('hesabfa-duplicates', 'hesabfa-option')) {
            $css = plugin_dir_path(__FILE__) . 'css/hesabfa-duplicates.css';
            $cssVersion = is_file($css) ? $this->version . '-' . filemtime($css) : $this->version;
            $asset = plugin_dir_path(__FILE__) . 'js/hesabfa-duplicates.js';
            $ver = is_file($asset) ? $this->version . '-' . filemtime($asset) : $this->version;
            wp_enqueue_style($this->plugin_name . '-duplicates', plugin_dir_url(__FILE__) . 'css/hesabfa-duplicates.css', array($this->plugin_name), $cssVersion);
            wp_enqueue_script($this->plugin_name . '-duplicates', plugin_dir_url(__FILE__) . 'js/hesabfa-duplicates.js', array(), $ver, true);
            wp_localize_script($this->plugin_name . '-duplicates', 'hesabfaDuplicates', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce(self::AJAX_NONCE_ACTION),
            ));
        }
    }
    private function load_dependencies()
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/partials/hesabfa-admin-display.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/partials/hesabfa-html-output.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/partials/hesabfa-admin-setting.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/partials/hesabfa-admin-functions.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/partials/hesabfa-duplicates.php';
    }

    public function hesabfa_live_mode_notice()
    {

        if (get_option('hesabfa_live_mode') || (isset($_POST['hesabfa_integration'], $_POST['hesabfa_api_nonce'])
            && is_string($_POST['hesabfa_api_nonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hesabfa_api_nonce'])), 'hesabfa_api_nonce'))) {
            return;
        }
        echo '<div class="error"><p>' . esc_html__('Hesabfa Plugin need to connect to Hesabfa Accounting, Please check the API credential!', 'hesabfa') . '</p></div>';
    }

    public function hesabfa_missing_notice()
    {
        echo '<div class="error"><p>' . sprintf(
            /* translators: %s: Link to WooCommerce. */
            esc_html__('Hesabfa Plugin requires the %s to work!', 'hesabfa'),
            '<a href="https://wordpress.org/plugins/woocommerce/" target="_blank" rel="noopener noreferrer">' . esc_html__('WooCommerce', 'hesabfa') . '</a>'
        ) . '</p></div>';
    }

    public function hesabfa_business_expired_notice()
    {
        echo '<div class="error"><p>' . esc_html__('Cannot connect to Hesabfa. Business expired.', 'hesabfa') . '</p></div>';
    }

    public function hesabfa_currency_notice()
    {
        echo '<div class="error"><p>' . esc_html__('Hesabfa Plugin cannot works! because WooCommerce currency in not match with Hesabfa.', 'hesabfa') . '</p></div>';
    }

    public function hesabfa_general_notices()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These query parameters only display a WooCommerce bulk-action result.
        if (empty($_GET['submit_selected_orders_invoice_in_hesabfa'])) {
            return;
        }

        $error = isset($_GET['error_msg']) && is_string($_GET['error_msg']) ? sanitize_key(wp_unslash($_GET['error_msg'])) : '';
        if ($error === 'select_max_10_items') {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html__('Error: Select maximum 10 orders. Due to some limitations in Hesabfa API, sending too many requests in one minute is not possible.', 'hesabfa'));
        } else {
            $success_count = isset($_GET['success_count']) && is_string($_GET['success_count']) ? absint($_GET['success_count']) : 0;
            printf('<div class="notice notice-success is-dismissible"><p>%s %d</p></div>',
                esc_html__('Selected orders invoices have been saved. Number of saved invoices: ', 'hesabfa'), (int) $success_count);
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    public function hesabfa_record_line_regular_price($item_id, $item)
    {
        try {
            hesabfa_Admin_Functions::recordLineRegularPrice($item_id, $item);
        } catch (\Throwable $e) {
        }
    }

    public function hesabfa_guard_admin_ajax()
    {
        if (!wp_doing_ajax()) {
            return;
        }

        $action = isset($_REQUEST['action']) && is_string($_REQUEST['action'])
            ? sanitize_text_field(wp_unslash($_REQUEST['action']))
            : '';

        $pluginActions = array(
            'hesabfa_adminChangeProductCode',
            'hesabfa_adminChangeProductsCode',
            'hesabfa_adminCleanLogFile',
            'hesabfa_adminCompareProducts',
            'hesabfa_adminApplyDifferences',
            'hesabfa_adminClearPluginData',
            'hesabfa_adminDeleteContactLink',
            'hesabfa_adminDeleteProductLink',
            'hesabfa_adminDeleteProductsLink',
            'hesabfa_adminDuplicatesAuto',
            'hesabfa_adminDuplicatesList',
            'hesabfa_adminDuplicatesRemove',
            'hesabfa_adminExportCustomers',
            'hesabfa_adminExportCustomersJobStatus',
            'hesabfa_adminExportProducts',
            'hesabfa_adminExportProductsJobStatus',
            'hesabfa_adminExportProductsOpeningQuantity',
            'hesabfa_adminExportProductsOpeningQuantityJobStatus',
            'hesabfa_adminImportProducts',
            'hesabfa_adminInstallPluginData',
            'hesabfa_adminRemoveInvoice',
            'hesabfa_adminRemoveLinks',
            'hesabfa_adminSubmitInvoice',
            'hesabfa_adminSyncChanges',
            'hesabfa_adminSyncOrders',
            'hesabfa_adminSyncProducts',
            'hesabfa_adminSyncProductsManually',
            'hesabfa_adminTestWebhook',
            'hesabfa_adminUpdateProduct',
            'hesabfa_adminUpdateProductAndVariations',
            'hesabfa_adminUpdateProducts',
        );

        if (!in_array($action, $pluginActions, true)) {
            return;
        }

        if (!current_user_can(self::REQUIRED_CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to do this.', 'hesabfa'), '', array('response' => 403));
        }

        if (!check_ajax_referer(self::AJAX_NONCE_ACTION, '_ajax_nonce', false)) {
            wp_die(esc_html__('Security check failed', 'hesabfa'), '', array('response' => 403));
        }
    }

    private static function ajaxText(string $field, string $default = ''): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- The shared admin_init guard checks the registered AJAX action and nonce before dispatch.
        return isset($_POST[$field]) && is_string($_POST[$field])
            ? sanitize_text_field(wp_unslash($_POST[$field]))
            : $default;
    }

    // Machine values must already match their sanitized form. Stripping tags must not select a different action or ID.
    public static function ajaxToken(string $field): string
    {
        $value = self::ajaxText($field);
        return isset($_POST[$field]) && $value === $_POST[$field] ? $value : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    public static function ajaxInteger(string $field, int $min = 1, int $max = PHP_INT_MAX): ?int
    {
        $value = self::ajaxToken($field);
        $number = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => $min, 'max_range' => $max)));
        return $number !== false && (string) $number === $value ? $number : null;
    }

    private function ajaxProductRows(string $idField): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- The shared admin_init guard runs before the product AJAX handlers.
        $rows = array();
        if (!isset($_POST['itemsData']) || !is_array($_POST['itemsData'])) {
            return $rows;
        }
        $items = map_deep(wp_unslash($_POST['itemsData']), 'sanitize_text_field');
        foreach ($items as $index => $item) {
            if (!is_array($item) || !isset($item[$idField], $item['code']) || !is_string($item[$idField]) || !is_string($item['code'])) {
                continue;
            }
            $id = filter_var($item[$idField], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            $code = $item['code'];
            // Only an explicitly empty code can request unlinking.
            if ($id !== false && isset($_POST['itemsData'][$index][$idField]) && (string) $id === $_POST['itemsData'][$index][$idField]
                && ($code !== '' || (isset($_POST['itemsData'][$index]['code']) && $_POST['itemsData'][$index]['code'] === ''))) {
                $rows[] = array($idField => $id, 'code' => $code);
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return $rows;
    }

    public function adminExportProductsCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            $batch = max(1, (int) self::ajaxText('batch'));
            $totalBatch = max(1, (int) self::ajaxText('totalBatch'));
            $total = max(0, (int) self::ajaxText('total'));
            $updateCount = max(0, (int) self::ajaxText('updateCount'));

            $func = new hesabfa_Admin_Functions();
            $result = $func->exportProducts($batch, $totalBatch, $total, $updateCount);
            $result->UseJobMethod = $result->UseJobMethod || hesabfa_Admin_Functions::lastSaveUsedJob();

            $this->setProductExportRedirect($result);
            wp_send_json($result);
        }
    }

    public function adminExportProductsJobStatusCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            $guid = self::ajaxText('guid');
            $total = (int) self::ajaxText('total', '0');
            $updateCount = (int) self::ajaxText('updateCount', '0');
            $expectedCount = (int) self::ajaxText('expectedCount', '0');

            $func = new hesabfa_Admin_Functions();
            $result = $func->checkProductExportJob($guid, $total, $updateCount, $expectedCount);
            $result->UseJobMethod = true;

            $this->setProductExportRedirect($result);
            wp_send_json($result);
        }
    }

    private function setProductExportRedirect(hesabfa_Response $result): void
    {
        if ($result->JobPending) {
            return;
        }
        // Older scripts always navigate after a poll. Only a completed export gets a result URL.
        $url = 'admin.php?page=hesabfa-option&tab=export';
        if ($result->Success && !$result->JobInactive) {
            $url .= '&productExportResult=true&processed=' . $result->UpdateCount;
        }
        $result->RedirectUrl = admin_url($url);
    }

    public function adminImportProductsCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            $batch = max(1, (int) self::ajaxText('batch'));
            $totalBatch = max(1, (int) self::ajaxText('totalBatch'));
            $total = max(0, (int) self::ajaxText('total'));
            $updateCount = max(0, (int) self::ajaxText('updateCount'));

            $func = new hesabfa_Admin_Functions();
            $result = $func->importProducts($batch, $totalBatch, $total, $updateCount);
            $import_count = $result['updateCount'];

            if ($result['error']) {
                if ($import_count === -1) {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productImportResult=false&error=-1');
                } else {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productImportResult=false');
                }
            } else {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productImportResult=true&processed=' . $import_count);
            }

            wp_send_json($result);
        }
    }
    public function adminExportProductsOpeningQuantityCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            $batch = (int) self::ajaxText('batch', '1');
            $totalBatch = (int) self::ajaxText('totalBatch', '0');
            $total = (int) self::ajaxText('total', '0');
            $updateCount = (int) self::ajaxText('updateCount', '0');

            $func = new hesabfa_Admin_Functions();
            $result = $func->exportOpeningQuantity($batch, $totalBatch, $total, $updateCount);
            $result['usedJob'] = !empty($result['jobPending']) || hesabfa_Admin_Functions::lastSaveUsedJob();

            if (!empty($result['jobPending'])) {
            } else if ($result['error']) {
                if ($result['errorType'] == 'shareholderError') {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=false&shareholderError=true');
                } else if ($result['errorType'] == 'noProduct') {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=false&noProduct=true');
                } else {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=false');
                }
            } else {
                if ($result["done"] == true)
                    update_option('hesabfa_use_export_product_opening_quantity', true);
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=true');
            }

            wp_send_json($result);
        }
    }
    public function adminExportProductsOpeningQuantityJobStatusCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            $guid = self::ajaxText('guid');
            $total = (int) self::ajaxText('total', '0');
            $updateCount = (int) self::ajaxText('updateCount', '0');
            $expectedCount = (int) self::ajaxText('expectedCount', '0');

            $func = new hesabfa_Admin_Functions();
            $result = $func->checkOpeningQuantityExportJob($guid, $total, $updateCount, $expectedCount);
            $result['usedJob'] = true;

            if (empty($result['jobPending'])) {
                if ($result['error']) {
                    if ($result['errorType'] == 'shareholderError') {
                        $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=false&shareholderError=true');
                    } else {
                        $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=false');
                    }
                } else {
                    if (!empty($result["done"]))
                        update_option('hesabfa_use_export_product_opening_quantity', true);
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&productOpeningQuantityExportResult=true');
                }
            }

            wp_send_json($result);
        }
    }
    public function adminExportCustomersCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            $batch = max(1, (int) self::ajaxText('batch'));
            $totalBatch = max(1, (int) self::ajaxText('totalBatch'));
            $total = max(0, (int) self::ajaxText('total'));
            $updateCount = max(0, (int) self::ajaxText('updateCount'));

            $func = new hesabfa_Admin_Functions();
            $result = $func->exportCustomers($batch, $totalBatch, $total, $updateCount);
            $result['usedJob'] = !empty($result['jobPending']) || hesabfa_Admin_Functions::lastSaveUsedJob();

            if (!empty($result['jobPending'])) {
            } else if ($result["error"]) {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&customerExportResult=false');
            } else {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&customerExportResult=true&processed=' . $result["updateCount"]);
            }
            wp_send_json($result);
        }
    }
    public function adminExportCustomersJobStatusCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            $guid = self::ajaxText('guid');
            $total = (int) self::ajaxText('total', '0');
            $updateCount = (int) self::ajaxText('updateCount', '0');
            $expectedCount = (int) self::ajaxText('expectedCount', '0');

            $func = new hesabfa_Admin_Functions();
            $result = $func->checkCustomerExportJob($guid, $total, $updateCount, $expectedCount);
            $result['usedJob'] = true;

            if (empty($result['jobPending'])) {
                if ($result["error"]) {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&customerExportResult=false');
                } else {
                    $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=export&customerExportResult=true&processed=' . $result["updateCount"]);
                }
            }

            wp_send_json($result);
        }
    }
    public function adminSyncChangesCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            require_once plugin_dir_path(__DIR__) . 'includes/class-hesabfa-webhook.php';
            $sync = new hesabfa_Webhook();
            $redirect_url = admin_url('admin.php?page=hesabfa-option&tab=sync&changesSyncResult=' . ($sync->succeeded() ? 'true' : 'false'));
            echo esc_url_raw($redirect_url);

            die();
        }
    }
    public function adminCompareProductsCallback()
    {
        if (!is_admin() || !wp_doing_ajax() || !current_user_can(self::REQUIRED_CAPABILITY)) {
            wp_send_json_error(null, 403);
        }
        $cursor = filter_var(self::ajaxText('cursor', '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($cursor === false || !get_option('hesabfa_live_mode') || !get_option('hesabfa_account_api')) {
            wp_send_json(['state' => 'error']);
        }
        wp_send_json(hesabfa_Admin_Functions::compareProducts($cursor, self::ajaxText('context')));
    }

    public function adminApplyDifferencesCallback()
    {
        if (!is_admin() || !wp_doing_ajax() || !current_user_can(self::REQUIRED_CAPABILITY)
            || !check_ajax_referer(self::AJAX_NONCE_ACTION, '_ajax_nonce', false)) {
            wp_send_json_error(null, 403);
        }
        $payload = self::ajaxText('rows');
        $rows = strlen($payload) <= 8192 ? json_decode($payload, true, 4) : null;
        if (!is_array($rows) || !$rows) {
            wp_send_json(['state' => 'invalid'], 400);
        }
        wp_send_json(hesabfa_Admin_Functions::applyDifferences(
            $rows, self::ajaxText('mode'), self::ajaxText('context')
        ));
    }

    public function adminSyncProductsCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            $batch = max(1, (int) self::ajaxText('batch'));
            $totalBatch = max(1, (int) self::ajaxText('totalBatch'));
            $total = max(0, (int) self::ajaxText('total'));

            $func = new hesabfa_Admin_Functions();
            $result = $func->syncProducts($batch, $totalBatch, $total);
            if ($result['error']) {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&productSyncResult=false');
                wp_send_json($result);
            } else {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&productSyncResult=true');
                wp_send_json($result);
            }
            die();
        }
    }
    public function adminSyncOrdersCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            $batch = max(1, (int) self::ajaxText('batch'));
            $totalBatch = max(1, (int) self::ajaxText('totalBatch'));
            $total = max(0, (int) self::ajaxText('total'));
            $updateCount = max(0, (int) self::ajaxText('updateCount'));
            $from_date = self::ajaxText('date');
            $end_date = self::ajaxText('endDate');

            $func = new hesabfa_Admin_Functions();
            $result = $func->syncOrders($from_date, $end_date, $batch, $totalBatch, $total, $updateCount);

            if (!$result['error'])
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&orderSyncResult=true&processed=' . $result["updateCount"]);
            else {
                switch ($result['error']) {
                    case 'fiscalYearError':
                        $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&orderSyncResult=false&fiscal=true');
                        break;
                    case 'inputDateError':
                        $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&orderSyncResult=false');
                        break;
                    default:
                        $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&orderSyncResult=true&processed=' . $updateCount);
                }
            }

            wp_send_json($result);
        }
    }
    public function adminUpdateProductsCallback()
    {
        if (is_admin() && wp_doing_ajax()) {

            $batch = max(1, (int) self::ajaxText('batch'));
            $totalBatch = max(1, (int) self::ajaxText('totalBatch'));
            $total = max(0, (int) self::ajaxText('total'));

            $func = new hesabfa_Admin_Functions();
            $result = $func->updateProductsInHesabfaBasedOnStore($batch, $totalBatch, $total);

            if ($result['error']) {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&productUpdateResult=false');
            } else {
                $result["redirectUrl"] = admin_url('admin.php?page=hesabfa-option&tab=sync&productUpdateResult=true');
            }
            wp_send_json($result);
        }
    }
    public function adminSubmitInvoiceCallback()
    {
        hesabfaLogService::writeLogStr('Submit Invoice Manually');

        if (is_admin() && wp_doing_ajax()) {
            $orderId = self::ajaxInteger('orderId');
            if ($orderId === null) {
                wp_send_json(false);
            }

            $func = new hesabfa_Admin_Functions();
            $result = $func->setOrder($orderId);

            if ($result && hesabfa_Admin_Functions::orderIsInPaymentStatus($orderId))
                $func->setOrderPayment($orderId);

            wp_send_json($result);
        }
    }

    public function adminRemoveInvoiceCallback()
    {
        hesabfaLogService::writeLogStr('Remove Invoice Manually');

        if (is_admin() && wp_doing_ajax()) {
            $orderId = self::ajaxInteger('orderId');
            if ($orderId === null) {
                wp_send_json(false);
            }
            $order = wc_get_order($orderId);

            if ($order) {
                $hesabfaOrderCode = $order->get_meta("orderhesabfaOrderCode", true);
                if ($hesabfaOrderCode != "") {
                    $order->delete_meta_data("orderhesabfaOrderCode");
                    $order->save_meta_data();
                    hesabfaLogService::writeLogStr("Remove Invoice Manually. Hesabfa Order Code: " . $hesabfaOrderCode . " Woocommerce Order Id: " . $orderId);
                }
            }

            wp_send_json(true);
        }
    }
    public function adminRemoveLinksCallback()
    {
        hesabfaLogService::writeLogStr('Remove Links Manually');

        if (is_admin() && wp_doing_ajax()) {
            $objectType = self::ajaxToken('objectType');
            $mode = self::ajaxToken('mode');
            $fromId = self::ajaxInteger('fromId');
            $toId = self::ajaxInteger('toId');

            $func = new hesabfa_Admin_Functions();
            $result = $func->removeLinks($objectType, $mode, $fromId, $toId);

            wp_send_json($result);
        }
    }
    public function adminClearPluginDataCallback()
    {

        hesabfaLogService::writeLogStr('Clear Plugin Data');
        if (is_admin() && wp_doing_ajax()) {

            $hesabfaApi = new hesabfa_Api();
            $result = $hesabfaApi->fixClearTags();
            if (empty($result->Success)) {
                hesabfaLogService::log(array("hesabfa - Cannot clear tags. " . hesabfa_Api::errorText($result)));
            }

            global $wpdb;

            wp_unschedule_hook('hesabfa_retry_webhook');
            wp_unschedule_hook('hesabfa_continue_changes');
            wp_clear_scheduled_hook(self::SYNC_CRON_HOOK);
            delete_transient('hesabfa_price_lists_cache');
            delete_post_meta_by_key('hesabfaItemCode');
            delete_metadata('user', 0, 'hesabfaContactCode', '', true);
            $orders = (new hesabfa_Admin_Functions())->removeLinks('order', 'all');
            if (!$orders['success']) {
                wp_send_json_error(['message' => $orders['message']], 500);
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The reset must discover all current plugin options, including non-autoloaded ones.
            $options = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('hesabfa_') . '%'));
            foreach ($options as $optionName) {
                if (in_array($optionName, array('hesabfa_log_dir_key', 'hesabfa_logs_migrated'), true)) continue;
                delete_option($optionName);
            }

            die();
        }
    }
    public function adminInstallPluginDataCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            $batch = self::ajaxInteger('batch');
            if ($batch === null) {
                wp_send_json(array('Success' => false), 400);
            }

            if ($batch === 1) {
                hesabfaLogService::writeLogStr('Install Plugin Data / Migrate Legacy Links');

                require_once plugin_dir_path(__DIR__) . 'includes/class-hesabfa-activator.php';
                hesabfa_Activator::activate();
            }

            $func = new hesabfa_Admin_Functions();
            $result = $func->migrateLegacyLinks($batch);

            wp_send_json($result);
        }
    }
    const SYNC_CRON_HOOK = 'hesabfa_check_for_sync_cron';

    public function hesabfa_init_internal()
    {
        if (in_array(get_option('hesabfa_item_update_sale_price', '0'), [3, '3'], true)) {
            update_option('hesabfa_item_update_sale_price', '0');
        }
        add_rewrite_rule('hesabfa-webhook.php$', 'index.php?hesabfa_webhook=1', 'top');

        $persistedRules = get_option('rewrite_rules');
        if (get_option('permalink_structure') && (!is_array($persistedRules) || !array_key_exists('hesabfa-webhook.php$', $persistedRules))) {
            flush_rewrite_rules(false);
        }

        if (get_option('hesabfa_account_api') && get_option('hesabfa_webhook_fallback_sync', 'yes') === 'yes') {
            if (!wp_next_scheduled(self::SYNC_CRON_HOOK)) {
                wp_schedule_event(time(), 'hesabfa_twenty_minutes', self::SYNC_CRON_HOOK);
            }
        } elseif (wp_next_scheduled(self::SYNC_CRON_HOOK)) {
            wp_clear_scheduled_hook(self::SYNC_CRON_HOOK);
        }

        if (is_admin() && !wp_doing_ajax() && current_user_can(self::REQUIRED_CAPABILITY)
            && get_option('hesabfa_account_api') && !get_option('hesabfa_webhook_endpoint_migrated')
            && !get_option('hesabfa_webhook_full') && !get_option('hesabfa_webhook_released')
            && time() >= (int) get_option('hesabfa_webhook_retry_at')) {
            hesabfa_Setting::hesabfa_set_webhook();
        }
    }

    public function hesabfa_add_cron_schedules($schedules)
    {
        $schedules['hesabfa_twenty_minutes'] = array(
            'interval' => 20 * MINUTE_IN_SECONDS,
            'display'  => __('Every 20 Minutes (Hesabfa)', 'hesabfa'),
        );

        return $schedules;
    }

    public function hesabfa_check_for_sync_cron_callback()
    {
        if (!get_option('hesabfa_account_api')) {
            return;
        }

        try {
            (new hesabfa_Admin_Functions())->resolvePendingJobs();
        } catch (\Throwable $e) {
            hesabfaLogService::writeLogStr('Resolve pending jobs failed: ' . $e->getMessage());
        }

        if (get_option('hesabfa_webhook_fallback_sync', 'yes') !== 'yes') {
            return;
        }

        update_option('hesabfa_last_fallback_run_at', time(), false);
        if (!get_option('hesabfa_webhook_released') && time() >= (int) get_option('hesabfa_webhook_retry_at')
            && (get_option('hesabfa_webhook_full') || !get_option('hesabfa_webhook_endpoint_migrated') || get_option('hesabfa_webhook_retry_at'))) {
            try {
                hesabfa_Setting::register_webhook();
            } catch (Throwable $e) {
                hesabfaLogService::exception('Webhook registration', $e);
            }
        }

        hesabfa_Webhook::resume();
    }

    public function hesabfa_register_webhook_route()
    {
        register_rest_route('hesabfa/v1', '/webhook', array(
            'methods'             => 'POST',
            'callback'            => array($this, 'hesabfa_rest_webhook_callback'),
            'permission_callback' => '__return_true',
        ));
    }

    public function hesabfa_rest_webhook_callback(WP_REST_Request $request)
    {
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-hesabfa-webhook.php';

        $remoteAddr = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $query = $request->get_query_params();
        $token = isset($query['token']) && is_string($query['token']) ? $query['token'] : null;
        $rawBody = (string) $request->get_body();

        list($status, $body) = hesabfa_Webhook::handleIncoming($remoteAddr, $rawBody, $token);

        return new WP_REST_Response($body, $status);
    }

    function adminTestWebhookCallback()
    {
        if (!is_admin() || !wp_doing_ajax()) {
            return;
        }

        require_once plugin_dir_path(__DIR__) . 'includes/class-hesabfa-webhook.php';
        $token = hesabfa_Webhook::getToken();
        $url = add_query_arg('token', $token, rest_url('hesabfa/v1/webhook'));

        $body = wp_json_encode(array(
            'Password'     => get_option('hesabfa_webhook_password'),
            'ObjectType'   => 'SelfTest',
            'Action'       => 0,
            'ObjectIdList' => array(),
        ));

        hesabfaLogService::writeLogStr("Hesabfa Webhook Self-Test: sending a round-trip request");

        $startTime = microtime(true);

        $response = wp_remote_post($url, array(
            'body'      => $body,
            'headers'   => array('Content-Type' => 'application/json'),
            'timeout'   => 20,
            'sslverify' => true,
        ));

        $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

        if (is_wp_error($response)) {
            $errorMessage = str_replace($token, '[redacted]', $response->get_error_message());

            hesabfaLogService::writeLogStr("Hesabfa Webhook Self-Test: FAILED after {$elapsedMs}ms. Error: $errorMessage");

            wp_send_json(array(
                'success'   => false,
                'elapsedMs' => $elapsedMs,
                'message'   => sprintf(
                    /* translators: 1: Request error message, 2: Elapsed milliseconds. */
                    __('The request never came back (%1$s) after %2$dms. This points to something on this server/host actively blocking or dropping the request before the round trip could finish - worth taking straight to hosting support.', 'hesabfa'),
                    $errorMessage,
                    $elapsedMs
                ),
            ));
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $responseBody = str_replace($token, '[redacted]', wp_remote_retrieve_body($response));

        hesabfaLogService::writeLogStr("Hesabfa Webhook Self-Test: got HTTP $statusCode after {$elapsedMs}ms.");

        if ($statusCode === 200 && in_array(trim($responseBody), ['"OK"', 'OK'], true)) {
            $destination = hesabfa_Setting::webhook_destination_status($url);
            $messages = [
                'matched' => __('The registered webhook URL matches this store.', 'hesabfa'),
                'mismatch' => __('The current webhook URL is missing or outdated in Hesabfa. Save the connection settings again.', 'hesabfa'),
                'full' => __('All three webhook slots belong to other destinations. Review the business webhooks before changing any slot.', 'hesabfa'),
                'unavailable' => __('Could not read the registered webhooks from Hesabfa. Check the log for GetChangeHook.', 'hesabfa'),
                'https_required' => __('The webhook URL must use HTTPS. Check the WordPress site address.', 'hesabfa'),
            ];
            hesabfaLogService::writeLogStr("Hesabfa Webhook Self-Test: registered destination $destination.");
            wp_send_json(array(
                'success'   => $destination === 'matched',
                'elapsedMs' => $elapsedMs,
                'message'   => sprintf(
                    /* translators: %d: Elapsed milliseconds. */
                    __('The site reached its own webhook in %dms. External delivery from Hesabfa is still unverified.', 'hesabfa'),
                    $elapsedMs
                ) . ' ' . $messages[$destination],
            ));
        } else {
            wp_send_json(array(
                'success'   => false,
                'elapsedMs' => $elapsedMs,
                'message'   => sprintf(
                    /* translators: 1: HTTP status code, 2: Elapsed milliseconds, 3: hesabfa_Response body excerpt. */
                    __('Unexpected webhook response (HTTP %1$d, %2$dms). Body: %3$s', 'hesabfa'),
                    $statusCode,
                    $elapsedMs,
                    mb_substr($responseBody, 0, 300)
                ),
            ));
        }

        die();
    }

    public function hesabfa_query_vars($query_vars)
    {
        $query_vars[] = 'hesabfa_webhook';
        return $query_vars;
    }
    public function custom_hesabfa_column_order_list($columns)
    {
        $reordered_columns = array();

        foreach ($columns as $key => $column) {
            $reordered_columns[$key] = $column;
            if ($key == 'order_status') {
                $reordered_columns['hesabfa-column-invoice-number'] = __('Invoice in Hesabfa', 'hesabfa');
                $reordered_columns['hesabfa-column-remove-invoice'] = __('Remove Invoice Link', 'hesabfa');
                $reordered_columns['hesabfa-column-submit-invoice'] = __('Submit Invoice', 'hesabfa');
            }
        }
        return $reordered_columns;
    }
    public function custom_orders_list_column_content($column, $post_id)
    {
        $order = ($post_id instanceof WC_Order) ? $post_id : wc_get_order($post_id);
        if (!$order) return;

        switch ($column) {
            case 'hesabfa-column-invoice-number':
                $hesabfaOrderCode = $order->get_meta('orderhesabfaOrderCode', true);
                if($hesabfaOrderCode != "") echo '<mark class="order-status"><span>' . esc_html($hesabfaOrderCode) . '</span></mark>'; else echo '<small></small>';
                break;

            case 'hesabfa-column-submit-invoice':
                echo '<a role="button" class="button btn-submit-invoice" ';
                echo 'data-order-id="' . esc_attr($order->get_id()) . '">';
                echo esc_html__('Submit Invoice', 'hesabfa');
                echo '</a>';
                break;

            case 'hesabfa-column-remove-invoice':
                echo '<a role="button" class="button btn-remove-invoice" ';
                echo 'data-order-id="' . esc_attr($order->get_id()) . '">';
                echo esc_html__('Remove Invoice Link', 'hesabfa');
                echo '</a>';
                break;
        }
    }
    public function hesabfa_parse_request(&$wp)
    {
        if (array_key_exists('hesabfa_webhook', $wp->query_vars)) {
            include plugin_dir_path(__DIR__) . 'includes/hesabfa-webhook.php';
            exit();
        }
    }
    public function custom_orders_list_bulk_action($actions) {
        $actions['submit_invoice_in_hesabfa'] = __('Submit Invoice in Hesabfa', 'hesabfa');
        return $actions;
    }
    public function custom_orders_list_bulk_action_run($redirect_to, $action, $post_ids) {
        if ( $action !== 'submit_invoice_in_hesabfa' )
            return $redirect_to;

        hesabfaLogService::writeLogStr("Submit selected orders invoice");

        if(count($post_ids) > 10)
            return $redirect_to = add_query_arg( array(
                'submit_selected_orders_invoice_in_hesabfa' => '1',
                'error_msg' => 'select_max_10_items'
            ), $redirect_to );

        $success_count = 0;
        $func = new hesabfa_Admin_Functions();

        try {
            foreach ($post_ids as $orderId) {
                $result = $func->setOrder( $orderId );
                if ( $result ) {
                    $success_count ++;
                    if ( hesabfa_Admin_Functions::orderIsInPaymentStatus( $orderId ) ) {
                        $func->setOrderPayment( $orderId );
                    }
                }
            }
        } catch(Exception $e) {
            hesabfaLogService::log(array($e->getMessage()));
        }

        return $redirect_to = add_query_arg( array(
            'submit_selected_orders_invoice_in_hesabfa' => '1',
            'success_count' => $success_count,
            'error_msg' => '0'
        ), $redirect_to );
    }

    public function hesabfa_hook_edit_user(WP_User $user)
    {
        $deactivate_user_btn_style = "
            background: #DC3545;
            color: white;
            border: none;
            padding: 0.4rem;
            border-radius: 5px;
        ";
        $code = isset($user) ? get_user_meta($user->ID, 'hesabfaContactCode', true) : '';
        ?>
        <hr>
        <table class="form-table">
            <tr>
                <th><label for="user_hesabfa_code"
                           class="text-info"><?php echo esc_html__('Contact Code in Hesabfa', 'hesabfa'); ?></label>
                </th>
                <td>
                    <input
                            type="text"
                            value="<?php if($code != null) echo esc_html($code); ?>"
                            name="user_hesabfa_code"
                            id="user_hesabfa_code"
                            class="regular-text"
                    >
                    <button
                            type="button"
                            id="hesabfa-delete-contact-link"
                            class="button"
                            style="<?php echo esc_attr($deactivate_user_btn_style); ?>"
                            data-user-id="<?php echo esc_attr($user->ID); ?>"
                    ><?php echo esc_html__('Remove person link', 'hesabfa'); ?></button>
                    <br/>
                    <div class="description mt-2">
                        <?php echo esc_html__("The contact code of this user in Hesabfa, if you want to map this user to a contact in Hesabfa, enter the Contact code.", 'hesabfa'); ?>
                    </div>
                </td>
            </tr>
        </table>
        <hr>
        <?php
    }

    public static function adminDeleteContactLink($user_hesabfa_code = '')
    {
        $user_id = self::ajaxInteger('user_id');
        if ($user_id === null || !current_user_can('edit_user', $user_id)) {
            return false;
        }

        $code = get_user_meta($user_id, 'hesabfaContactCode', true);

        if (!empty($code)) {
            delete_user_meta($user_id, 'hesabfaContactCode');

            hesabfaLogService::writeLogStr(
                'حذف ارتباط شخص. کد شخص حسابفا: ' . $code
            );
        }

        return true;
    }

    public function adminDeleteContactLinkCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            $result = self::adminDeleteContactLink();

            wp_send_json(array('success' => (bool) $result));
        }
    }

    private static $pendingContactSaves = array();

    public function hesabfa_hook_user_register($id_customer)
    {
        try {
            $id_customer = (int) $id_customer;

            if (get_option('hesabfa_contact_automatically_save_in_hesabfa', 'yes') != 'yes') {
                return;
            }

            if (user_can($id_customer, 'edit_posts')) {
                return;
            }

            if (current_filter() === 'user_register') {
                self::$pendingContactSaves[$id_customer] = true;
                if (!has_action('shutdown', array($this, 'hesabfa_save_pending_contacts'))) {
                    add_action('shutdown', array($this, 'hesabfa_save_pending_contacts'), 1);
                }
                return;
            }

            if (isset(self::$pendingContactSaves[$id_customer])) {
                return;
            }

            $this->hesabfa_save_customer_contact($id_customer);
        } catch (\Throwable $e) {
            hesabfaLogService::writeLogStr('Hesabfa: cannot save customer ' . $id_customer . ' - ' . $e->getMessage());
        }
    }

    public function hesabfa_save_pending_contacts()
    {
        $pending = array_keys(self::$pendingContactSaves);
        self::$pendingContactSaves = array();
        foreach ($pending as $id_customer) {
            try {
                clean_user_cache($id_customer);
                if ((string) get_user_meta($id_customer, 'hesabfaContactCode', true) === ''
                    && trim((string) get_user_meta($id_customer, 'billing_phone', true)) === '') {

                    $user = get_userdata($id_customer);
                    $found = $user ? hesabfa_Admin_Functions::getContactCodeByPhoneOrEmail('', $user->user_email) : false;
                    if (!$found) {
                        hesabfaLogService::writeLogStr("Customer $id_customer registered without a phone; the Hesabfa contact will be saved with the first order.");
                        continue;
                    }
                }
                $this->hesabfa_save_customer_contact((int) $id_customer);
            } catch (\Throwable $e) {
                hesabfaLogService::writeLogStr('Hesabfa: cannot save customer ' . $id_customer . ' - ' . $e->getMessage());
            }
        }
    }

    private function hesabfa_save_customer_contact(int $id_customer)
    {
        $userHesabfaCode = '';
        if (is_admin()
            && isset($_POST['user_hesabfa_code'], $_POST['_wpnonce'])
            && is_string($_POST['user_hesabfa_code']) && is_string($_POST['_wpnonce'])
            && current_user_can('edit_user', $id_customer)
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'update-user_' . $id_customer)
        ) {
            $userHesabfaCode = sanitize_text_field(wp_unslash($_POST['user_hesabfa_code']));
        }

        $function = new hesabfa_Admin_Functions();
        $function->setContact($id_customer, 'first', '', array(), $userHesabfaCode);
    }

    public function hesabfa_hook_order_status_change($id_order, $from, $to)
    {
        try {
            hesabfaLogService::writeLogStr("Order Status Hook. Order: $id_order, $from -> $to");
            $function = new hesabfa_Admin_Functions();

            $invoiceStatuses = hesabfa_Admin_Functions::orderStatuses('hesabfa_invoice_status');
            $paymentStatuses = hesabfa_Admin_Functions::orderStatuses('hesabfa_payment_status');
            $returnStatuses = hesabfa_Admin_Functions::orderStatuses('hesabfa_invoice_return_status');

            if (in_array((string) $to, $invoiceStatuses, true)) {
                $function->setOrder($id_order);
            }

            if (in_array((string) $to, $paymentStatuses, true) || $to === 'partially-paid' || $to === 'partially-completed') {
                $function->setOrderPayment($id_order);
            }

            if (in_array((string) $to, $returnStatuses, true)) {
                $order = wc_get_order($id_order);
                $originalInvoiceCode = $order ? $order->get_meta('orderhesabfaOrderCode', true) : '';
                $function->setOrder($id_order, 2, $originalInvoiceCode);
            }
        } catch (\Throwable $e) {
            hesabfaLogService::writeLogStr('Hesabfa: order status hook failed for order ' . $id_order . ' - ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }
    public function hesabfa_hook_new_order($id_order)
    {

        add_action('shutdown', function () use ($id_order) {
            try {
                hesabfaLogService::writeLogStr("New Order Hook. Order: $id_order");
                $order = wc_get_order($id_order);
                if (!$order) {
                    hesabfaLogService::writeLogStr("New Order Hook skipped. Order: $id_order, could not load order.");
                    return;
                }
                if ($order->get_meta('orderhesabfaOrderCode', true)) {
                    hesabfaLogService::writeLogStr("New Order Hook skipped. Order: $id_order, already linked to an invoice.");
                    return;
                }

                $invoiceStatuses = hesabfa_Admin_Functions::orderStatuses('hesabfa_invoice_status');
                $status = $order->get_status();
                if (!in_array($status, $invoiceStatuses, true)) {
                    $loggedStatus = sanitize_key($status);
                    hesabfaLogService::writeLogStr("New Order Hook skipped. Order: $id_order, status $loggedStatus is not configured for invoicing.");
                    return;
                }
                if (!$order->get_items()) {
                    hesabfaLogService::writeLogStr("New Order Hook skipped. Order: $id_order, order has no line items.");
                    return;
                }

                $function = new hesabfa_Admin_Functions();
                $function->setOrder($id_order);
            } catch (\Throwable $e) {
                hesabfaLogService::writeLogStr('Hesabfa: new order hook failed for order ' . $id_order . ' - ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
            }
        });
    }

    private static $processed_products = array();
    public function hesabfa_hook_new_product($id_product)
    {
        hesabfaLogService::writeLogStr("New Product Hook");

        if (isset(self::$processed_products[$id_product])) return;

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (get_post_type($id_product) !== 'product') return;
        if (get_option("hesabfa_do_not_submit_product_automatically", "no") === "yes") return;
        if (hesabfa_Admin_Functions::isSyncingFromHesabfaWebhook($id_product)) return;
        if (hesabfa_Admin_Functions::isImportingFromHesabfa()) return;
        self::$processed_products[$id_product] = true;

        try {
            $function = new hesabfa_Admin_Functions();
            $items = $function->setItems(array($id_product));
        } catch (\Throwable $e) {
            hesabfaLogService::writeLogStr('Hesabfa: cannot save product ' . $id_product . ' - ' . $e->getMessage());
            return;
        }

        if (!$items) return;

        foreach ($items as $item) {
            if (is_scalar($item->Code ?? null)) {
                hesabfaLogService::writeLogStr("Saved hesabfaCode: " . $item->Code);
            }
        }
    }

    public function hesabfa_hook_save_product_variation( $variation_id ) {
        hesabfaLogService::writeLogStr("Saving variation: " . $variation_id);

        if ( defined('DOING_AUTOSAVE') && DOING_AUTOSAVE ) return;
        if (hesabfa_Admin_Functions::isSyncingFromHesabfaWebhook($variation_id) || hesabfa_Admin_Functions::isImportingFromHesabfa()) return;
        if ( get_post_type( $variation_id ) !== 'product_variation' ) return;
        if ( get_option("hesabfa_do_not_submit_product_automatically", "no") === "yes" ) return;

        try {
            $function = new hesabfa_Admin_Functions();
            $items = $function->setItems( array( $variation_id ) );
        } catch ( \Throwable $e ) {
            hesabfaLogService::writeLogStr('Hesabfa: cannot save variation ' . $variation_id . ' - ' . $e->getMessage());
            return;
        }

        if ( empty( $items ) ) return;

        foreach ( $items as $item ) {
            if (is_scalar($item->Code ?? null)) {
                hesabfaLogService::writeLogStr("Saved hesabfaCode for variation: " . $item->Code);
            }
        }
    }

    public function hesabfa_hook_delete_product($id_product)
    {
        $post_type = get_post_type($id_product);
        if ($post_type !== 'product' && $post_type !== 'product_variation') return;

        $hesabfaCode = get_post_meta($id_product, 'hesabfaItemCode', true);
        if ($hesabfaCode !== '') {
            hesabfaLogService::writeLogStr("Product deleted, removing Hesabfa link. Product ID: $id_product. Hesabfa Code: $hesabfaCode");
        }
    }
    public function hesabfa_hook_delete_user($id_user)
    {
        $hesabfaCode = get_user_meta($id_user, 'hesabfaContactCode', true);
        if ($hesabfaCode !== '') {
            hesabfaLogService::writeLogStr("User deleted, removing Hesabfa link. User ID: $id_user. Hesabfa Code: $hesabfaCode");
        }
    }
    public function adminCleanLogFileCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            $func = new hesabfa_Admin_Functions();
            $result = $func->cleanLogFile();

            if ($result) {
                $redirect_url = admin_url('admin.php?page=hesabfa-option&tab=log&cleanLogResult=true');
            } else {
                $redirect_url = admin_url('admin.php?page=hesabfa-option&tab=log&cleanLogResult=false');
            }
            echo esc_html($redirect_url);

            die();
        }
    }
    function add_hesabfa_product_data_tab($product_data_tabs)
    {
        $product_data_tabs['hesabfa'] = array(
            'label' => __('Hesabfa', 'hesabfa'),
            'target' => 'panel_product_data_hesabfa',
        );
        return $product_data_tabs;
    }
    function add_hesabfa_product_data_fields()
    {
        ?>
        <?php
        global $post;
        $funcs = new hesabfa_Admin_Functions();
        $product = wc_get_product($post->ID);

        if ($product->get_status() === "auto-draft") {
            ?>
            <div id="panel_product_data_hesabfa" class="panel woocommerce_options_panel"
                 data-product-id="<?php echo esc_attr($post->ID) ?>">
                هنوز محصول ذخیره نشده است.
                <br>
                پس از ذخیره محصول، در این قسمت می توانید ارتباط محصول و متغیرهای آن با حسابفا
                را مدیریت کنید.
            </div>
            <?php
            return;
        }

        $rows = array();

        $rows[] = array(
            'item' => hesabfaItemService::mapProduct($product, $post->ID),
            'Id' => $post->ID,
            'Quantity' => $product->get_stock_quantity(),
            'RegularPrice' => hesabfaItemService::getBaseRegularPrice($product),
        );

        $variations = $funcs->getProductVariations($post->ID);
        if ($variations) {
            foreach ($variations as $variation) {
                $rows[] = array(
                    'item' => hesabfaItemService::mapProductVariation($product, $variation, $post->ID),
                    'Id' => $variation->get_id(),
                    'Quantity' => $variation->get_stock_quantity(),
                    'RegularPrice' => $variation->get_regular_price(),
                );
            }
        }

        ?>
        <div id="panel_product_data_hesabfa" class="panel woocommerce_options_panel hesabfa-admin-ui"
             data-product-id="<?php echo esc_attr($post->ID) ?>">
            <div class="table-wrapper">
                <table class="table table-striped">
                    <thead>
                    <tr class="small fw-bold">
                        <td>نام کالا</td>
                        <td>کد در حسابفا</td>
                        <td>ذخیره کد</td>
                        <td>حذف ارتباط</td>
                        <td>بروزرسانی قیمت و موجودی</td>
                        <td>قیمت</td>
                        <td>موجودی</td>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row):
                        $item = $row['item']; ?>
                        <tr>
                            <td><?php echo esc_html($item->Name ?? ''); ?></td>
                            <td><input type="text" value="<?php echo esc_attr($item->Code ?? ''); ?>"
                                       id="hesabfa-item-<?php echo esc_attr($row['Id']); ?>" style="width: 75px;"
                                       class="hesabfa-item-code" data-id="<?php echo esc_attr($row['Id']); ?>"></td>
                            <td><input type="button" value="ذخیره" data-id="<?php echo esc_attr($row['Id']); ?>"
                                       class="button hesabfa-item-save"></td>
                            <td><input type="button" value="حذف ارتباط" data-id="<?php echo esc_attr($row['Id']); ?>"
                                       class="button hesabfa-item-delete-link"></td>
                            <td><input type="button" value="بروزرسانی" data-id="<?php echo esc_attr($row['Id']); ?>"
                                       class="button button-primary hesabfa-item-update"></td>
                            <td id="hesabfa-item-price-<?php echo esc_attr($row['Id']) ?>">
                                <?php echo isset($item->SellPrice) ? esc_html($item->SellPrice) : esc_html($row['RegularPrice']); ?>
                            </td>
                            <td id="hesabfa-item-quantity-<?php echo esc_attr($row['Id']) ?>">
                                <?php echo esc_html($row['Quantity']); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <input type="button" value="ذخیره همه" id="hesabfa-item-save-all" class="button">
            <input type="button" value="حذف ارتباط همه" id="hesabfa-item-delete-link-all" class="button">
            <input type="button" value="بروزرسانی همه" id="hesabfa-item-update-all" class="button button-primary">
        </div>

        <?php
    }

    public function hesabfa_maybe_auto_delete_old_logs() {
        $legacyNodeFamily = get_option('hesabfa_contact_automaatic_save_node_family', null);
        if ($legacyNodeFamily !== null) {
            if (get_option('hesabfa_contact_automatic_save_node_family', null) === null) {
                update_option('hesabfa_contact_automatic_save_node_family', $legacyNodeFamily);
            }
            delete_option('hesabfa_contact_automaatic_save_node_family');
        }

        $days = (int) get_option('hesabfa_auto_delete_logs_days', 0);

        if ($days <= 0) {
            return;
        }

        $today = current_time('Y-m-d');

        if (get_option('hesabfa_auto_delete_logs_last_run') === $today) {
            return;
        }

        update_option('hesabfa_auto_delete_logs_last_run', $today, false);

        $deleted = hesabfaLogService::deleteLogsOlderThan($days);

        $deletedOperations = HesabfaPerformanceMonitor::deleteOlderThan($days);

        if ($deleted > 0 || $deletedOperations > 0) {
            hesabfaLogService::writeLogStr("Auto-delete: removed {$deleted} log file(s) and {$deletedOperations} performance record(s) older than {$days} days.");
        }
    }

    public function admin_products_hesabfaId_column( $columns ) {
        $new_columns = [];
        foreach ( $columns as $key => $title ) {
            $new_columns[ $key ] = $title;
            if ( 'sku' === $key ) {
                $new_columns['hesabfaCode'] = 'کد حسابفا';
            }
        }
        return $new_columns;
    }

    public function admin_products_hesabfaId_column_content( $column, $post_id ) {
        if ( $column !== 'hesabfaCode' ) {
            return;
        }

        $product = wc_get_product( $post_id );
        if ( ! $product ) {
            return;
        }

        $ids = [];

        $ids[] = $post_id;

        if ( $product->is_type( 'variable' ) ) {
            $variation_ids = $product->get_children();
            $ids = array_merge( $ids, $variation_ids );
        }

        $codes = [];

        foreach ( $ids as $id ) {
            $code = get_post_meta( $id, 'hesabfaItemCode', true );
            if ( ! empty( $code ) ) {
                $codes[] = $code;
            }
        }

        echo esc_html( implode( ', ', $codes ) );
    }

    public function admin_products_search_by_hesabfa_code( $results, $term, $type, $include_variations, $all_statuses, $limit ) {
        static $in_progress = false;

        if ( $in_progress || false !== $results || '' === trim( (string) $term ) ) {
            return $results;
        }

        $in_progress = true;
        try {
            $default_ids = WC_Data_Store::load( 'product' )->search_products( $term, $type, $include_variations, $all_statuses, $limit );
        } finally {
            $in_progress = false;
        }

        global $wpdb;
        $key = 'code_search_' . md5( wp_cache_get_last_changed( 'posts' ) . '|' . $term );
        $code_ids = wp_cache_get( $key, 'hesabfa' );
        if ( false === $code_ids ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Search codes across products and variations in one lookup, keyed by the posts cache generation.
            $code_ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'hesabfaItemCode' AND meta_value LIKE %s",
                '%' . $wpdb->esc_like( $term ) . '%'
            ) );
            if ( ! $wpdb->last_error && count( $code_ids ) <= 500 ) {
                wp_cache_set( $key, $code_ids, 'hesabfa', 60 );
            }
        }

        return wp_parse_id_list( array_merge( $default_ids, $code_ids ) );
    }

    public function admin_orders_search_meta_keys( $meta_keys ) {
        return array_merge( $meta_keys, array( 'orderhesabfaOrderCode', 'returnOrderhesabfaOrderCode' ) );
    }

    public function admin_users_capture_search_columns( $search_columns, $search, $query ) {
        if ( ! is_admin() || ( $GLOBALS['pagenow'] ?? '' ) !== 'users.php' ) {
            return $search_columns;
        }

        global $wpdb;

        $wild = false;
        $raw  = isset( $query->query_vars['search'] ) ? trim( $query->query_vars['search'] ) : '';
        if ( '' !== $raw ) {
            $leading_wild  = ( ltrim( $raw, '*' ) !== $raw );
            $trailing_wild = ( rtrim( $raw, '*' ) !== $raw );
            if ( $leading_wild && $trailing_wild ) {
                $wild = 'both';
            } elseif ( $leading_wild ) {
                $wild = 'leading';
            } elseif ( $trailing_wild ) {
                $wild = 'trailing';
            }
        }

        $leading_wild  = ( 'leading' === $wild || 'both' === $wild ) ? '%' : '';
        $trailing_wild = ( 'trailing' === $wild || 'both' === $wild ) ? '%' : '';
        $like = $leading_wild . $wpdb->esc_like( $search ) . $trailing_wild;

        // Match the exact unquoted SQL generated by WP_User_Query::get_search_sql().
        // Other plugins may register their own expressions. Never interpolate those.
        $this->hesabfa_user_search_fragment = null;
        $searches = array();
        foreach ( $search_columns as $column ) {
            switch ( $column ) {
                case 'ID':
                    $searches[] = $wpdb->prepare( 'ID = %s', $search );
                    break;
                case 'user_login':
                    $searches[] = $wpdb->prepare( 'user_login LIKE %s', $like );
                    break;
                case 'user_email':
                    $searches[] = $wpdb->prepare( 'user_email LIKE %s', $like );
                    break;
                case 'user_url':
                    $searches[] = $wpdb->prepare( 'user_url LIKE %s', $like );
                    break;
                case 'user_nicename':
                    $searches[] = $wpdb->prepare( 'user_nicename LIKE %s', $like );
                    break;
                case 'display_name':
                    $searches[] = $wpdb->prepare( 'display_name LIKE %s', $like );
                    break;
                default:
                    return $search_columns;
            }
        }

        $this->hesabfa_user_search_fragment = array(
            'search' => $search,
            'sql'    => ' AND (' . implode( ' OR ', $searches ) . ')',
        );

        return $search_columns;
    }

    public function admin_users_search_by_hesabfa_code( $query ) {
        if ( empty( $this->hesabfa_user_search_fragment ) ) {
            return;
        }

        $fragment = $this->hesabfa_user_search_fragment;
        $this->hesabfa_user_search_fragment = null;

        if ( false === strpos( $query->query_where, $fragment['sql'] ) ) {
            return;
        }

        global $wpdb;

        $code_users_subquery = $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'hesabfaContactCode' AND meta_value LIKE %s",
            '%' . $wpdb->esc_like( $fragment['search'] ) . '%'
        );

        $extended_sql = substr( $fragment['sql'], 0, -1 )
            . " OR ({$wpdb->users}.ID IN ({$code_users_subquery})))";

        $query->query_where = str_replace( $fragment['sql'], $extended_sql, $query->query_where );
    }

    public function admin_users_hesabfaCode_column( $columns ) {
        $columns['hesabfaCode'] = 'کد حسابفا';
        return $columns;
    }

    public function admin_users_hesabfaCode_column_content( $value, $column_name, $user_id ) {
        if ( $column_name !== 'hesabfaCode' ) {
            return $value;
        }

        $code = get_user_meta( $user_id, 'hesabfaContactCode', true );
        return $code !== '' ? esc_html( $code ) : '';
    }

    private function hesabfa_link_item_codes(array $codesByPostId): array
    {
        $codesByPostId = array_filter(array_map('trim', $codesByPostId), 'strlen');

        if (empty($codesByPostId)) {
            return array('error' => true, 'message' => 'کد کالا وارد نشده است.');
        }

        $codes = array_values(array_unique($codesByPostId));

        $api = new hesabfa_Api();
        $response = $api->itemGetItemsByCodes($codes);

        if (!is_object($response) || empty($response->Success)) {
            return array('error' => true, 'message' => 'دریافت اطلاعات از حسابفا با خطا مواجه شد.');
        }

        $found = hesabfa_Api::indexItemsByNormalizedCode($response->Result->List ?? array());

        $missing = array();
        foreach ($codes as $code) {
            if (!isset($found[hesabfa_Api::normalizeCode($code)])) {
                $missing[] = $code;
            }
        }
        if (!empty($missing)) {
            return array('error' => true, 'message' => 'این کد(ها) در حسابفا پیدا نشد: ' . implode('، ', $missing));
        }

        $final = array();
        foreach ($codesByPostId as $postId => $code) {
            $final[(int) $postId] = (string) $found[hesabfa_Api::normalizeCode($code)]->Code;
        }

        $conflicts = self::hesabfa_item_code_conflicts($final);
        if (!empty($conflicts)) {
            return array('error' => true, 'message' => implode("\n", $conflicts));
        }

        foreach ($final as $postId => $code) {
            update_post_meta($postId, 'hesabfaItemCode', $code);
            hesabfaLogService::writeLogStr("Change Product Code Success. Post Id: $postId - Hesabfa Code: $code");
        }

        return array('error' => false, 'message' => '');
    }

    public static function hesabfa_item_code_conflicts(array $codesByPostId): array
    {
        $problems = array();
        $byCode = array();

        foreach ($codesByPostId as $postId => $code) {
            $type = get_post_type((int) $postId);
            if ($type !== 'product' && $type !== 'product_variation') {
                $problems[] = "شناسه $postId محصول نیست.";
                continue;
            }
            $byCode[hesabfa_Api::normalizeCode($code)][] = (int) $postId;
        }

        $requestIds = array_map('intval', array_keys($codesByPostId));
        foreach ($byCode as $postIds) {
            $code = (string) $codesByPostId[$postIds[0]];
            if (count($postIds) > 1) {
                $problems[] = "کد $code برای چند محصول وارد شده است: " . implode('، ', $postIds);
                continue;
            }
            $others = hesabfa_Admin_Functions::findPostIdsByItemCode($code, $requestIds);
            if (!empty($others)) {
                $problems[] = "کد $code قبلاً به محصول دیگری متصل شده است: " . implode('، ', $others);
            }
        }

        if (!empty($problems)) {
            hesabfaLogService::writeLogStr('Link product codes refused: ' . implode(' | ', $problems));
        }

        return $problems;
    }

    private static function ajaxProductTarget(): array
    {
        $productId = self::ajaxInteger('productId');
        $rowId = self::ajaxInteger('attributeId');
        if (!$productId || !$rowId || get_post_type($productId) !== 'product' || !current_user_can('edit_post', $productId)
            || ($rowId !== $productId && (get_post_type($rowId) !== 'product_variation' || wp_get_post_parent_id($rowId) !== $productId))) {
            wp_send_json(array('error' => true, 'message' => __('Invalid product or insufficient permissions.', 'hesabfa')));
        }
        return array($productId, $rowId);
    }

    function adminChangeProductCodeCallback()
    {
        if (!is_admin() || !wp_doing_ajax()) {
            return;
        }

        list(, $attributeId) = self::ajaxProductTarget();
        $code = self::ajaxText('code');

        wp_send_json($this->hesabfa_link_item_codes(array($attributeId => $code)));
    }

    function adminDeleteProductLinkCallback()
    {
        if (is_admin() && wp_doing_ajax()) {
            list($productId, $attributeId) = self::ajaxProductTarget();
            delete_post_meta($attributeId, 'hesabfaItemCode');
            hesabfaLogService::writeLogStr(
            "Delete Product Code Success. Product Id: $productId - Attribute Id: $attributeId");
            wp_send_json(array('error' => false));
        }
    }

    public function adminDeleteProductsLinkCallback()
    {
        $productId = self::ajaxInteger('productId');
        if (!$productId || get_post_type($productId) !== 'product' || !current_user_can('edit_post', $productId)) {
            wp_send_json(array('error' => true, 'message' => __('Invalid product or insufficient permissions.', 'hesabfa')));
        }

        $functions = new hesabfa_Admin_Functions();
        delete_post_meta($productId, 'hesabfaItemCode');
        foreach ((array) $functions->getProductVariations($productId) as $variation) {
            delete_post_meta($variation->get_id(), 'hesabfaItemCode');
        }

        hesabfaLogService::writeLogStr("Removed Hesabfa links for product $productId and its variations.");
        wp_send_json(array('error' => false));
    }
    function adminUpdateProductCallback()
    {
        if (!is_admin() || !wp_doing_ajax()) {
            return;
        }

        list($productId, $attributeId) = self::ajaxProductTarget();
        $postId = $attributeId;
        $code = get_post_meta($postId, 'hesabfaItemCode', true);

        if (!$code) {
            wp_send_json(array('error' => true, 'message' => 'این کالا به حسابفا متصل نیست.'));
        }

        $api = new hesabfa_Api();
        $response = $api->itemGetItemsByCodes(array((string) $code));

        $item = null;
        $list = array();
        if (!empty($response->Success)) {
            $list = $response->Result->List ?? array();
            foreach ($list as $candidate) {
                if (isset($candidate->Code) && hesabfa_Api::codesMatch($candidate->Code, $code)) {
                    $item = $candidate;
                    break;
                }
            }
        }

        if (!$item) {
            hesabfaLogService::writeLogStr(
                "Admin Update Product Callback: cannot fetch item $code from Hesabfa. Got " . count($list) . " item(s) back, none matched. Error: " . ($response->ErrorMessage ?? '')
            );
            wp_send_json(array('error' => true, 'message' => 'دریافت اطلاعات از حسابفا با خطا مواجه شد.'));
        }

        hesabfaLogService::writeLogStr(
            "Admin Update Product Callback: searched code \"$code\", got " . count($list) . " item(s) back. " .
            "Using item: " . wp_json_encode(array(
                'Id'        => $item->Id ?? null,
                'Code'      => $item->Code ?? null,
                'Name'      => $item->Name ?? null,
                'SellPrice' => $item->SellPrice ?? null,
                'PriceList' => $item->PriceList ?? null,
            ), JSON_UNESCAPED_UNICODE)
        );

        $product = wc_get_product($postId);
        if (!$product) {
            wp_send_json(array('error' => true, 'message' => 'محصول یافت نشد.'));
        }

        $result = hesabfa_Admin_Functions::applyItemPriceAndQuantity($product, $item, $attributeId, $productId);
        if (!empty($result['error'])) {
            wp_send_json(['error' => true, 'message' => __('Sync products failed. Please check the log file.', 'hesabfa')]);
        }
        $result['error'] = false;

        hesabfaLogService::writeLogStr(
            "Admin Update Product Callback: product ID $productId, attribute ID $attributeId updated from Hesabfa code $code."
        );

        wp_send_json($result);
    }
    function adminChangeProductsCodeCallback()
    {
        if (!is_admin() || !wp_doing_ajax()) {
            return;
        }

        $codesByPostId = array();
        foreach ($this->ajaxProductRows('attributeId') as $entry) {
            if ($entry['code'] !== '') {
                $codesByPostId[$entry['attributeId']] = $entry['code'];
            }
        }

        wp_send_json($this->hesabfa_link_item_codes($codesByPostId));
    }
    function adminSyncProductsManuallyCallback()
    {
        if (!is_admin() || !wp_doing_ajax()) {
            return;
        }

        $toValidate = array();

        foreach ($this->ajaxProductRows('productId') as $entry) {
            $productId = $entry['productId'];
            $code = $entry['code'];

            if (!in_array(get_post_type($productId), array('product', 'product_variation'), true)) {
                continue;
            }

            if ($code === '') {
                delete_post_meta($productId, 'hesabfaItemCode');
                continue;
            }

            $toValidate[$code][] = $productId;
        }

        $notFoundCodes = array();
        $conflicts = array();

        if (!empty($toValidate)) {
            $api = new hesabfa_Api();
            $response = $api->itemGetItemsByCodes(array_map('strval', array_keys($toValidate)));

            if (empty($response->Success)) {
                wp_send_json(array('error' => true, 'notFoundCodes' => array(), 'conflicts' => array('دریافت اطلاعات از حسابفا با خطا مواجه شد.')));
            }

            $foundCodes = hesabfa_Api::indexItemsByNormalizedCode($response->Result->List ?? array());

            $final = array();
            foreach ($toValidate as $code => $productIds) {
                $code = (string) $code;
                if (!isset($foundCodes[hesabfa_Api::normalizeCode($code)])) {
                    $notFoundCodes[] = $code;
                    continue;
                }
                foreach ($productIds as $productId) {
                    $final[(int) $productId] = (string) $foundCodes[hesabfa_Api::normalizeCode($code)]->Code;
                }
            }

            $conflicts = self::hesabfa_item_code_conflicts($final);
            if (empty($conflicts)) {
                foreach ($final as $productId => $code) {
                    if ((string) get_post_meta($productId, 'hesabfaItemCode', true) !== $code) {
                        update_post_meta($productId, 'hesabfaItemCode', $code);
                        hesabfaLogService::writeLogStr("Manual product sync: linked product ID $productId to Hesabfa code $code.");
                    }
                }
            }
        }

        wp_send_json(array(
            'error'         => !empty($notFoundCodes) || !empty($conflicts),
            'notFoundCodes' => $notFoundCodes,
            'conflicts'     => $conflicts,
        ));
    }
    function adminUpdateProductAndVariationsCallback()
    {
        if (!is_admin() || !wp_doing_ajax()) {
            return;
        }

        if (get_option('hesabfa_item_update_price', 'no') == 'no' &&
            get_option('hesabfa_item_update_quantity', 'no') == 'no') {
            wp_send_json(array(
                'error'   => true,
                'message' => 'خطا: در تنظیمات افزونه، گزینه های بروزرسانی قیمت و موجودی محصول بر اساس حسابفا فعال نیستند.',
            ));
        }

        $productId = self::ajaxInteger('productId');
        $product = $productId ? wc_get_product($productId) : false;
        if (!$product) {
            wp_send_json(array('error' => true, 'message' => 'محصول یافت نشد.'));
        }

        $rowIds = array($productId);
        $funcs = new hesabfa_Admin_Functions();
        $variations = $funcs->getProductVariations($productId);
        if ($variations) {
            foreach ($variations as $variation) {
                $rowIds[] = $variation->get_id();
            }
        }

        $codesByRow = array();
        foreach ($rowIds as $rowId) {
            $code = get_post_meta($rowId, 'hesabfaItemCode', true);
            if ($code) {
                $codesByRow[$rowId] = $code;
            }
        }

        if (!$codesByRow) {
            wp_send_json(array('error' => true, 'message' => 'هیچ کالایی به حسابفا متصل نیست.'));
        }

        $api = new hesabfa_Api();
        $response = $api->itemGetItemsByCodes(array_values($codesByRow));

        $itemsByCode = array();
        if (!empty($response->Success)) {
            $itemsByCode = hesabfa_Api::indexItemsByNormalizedCode($response->Result->List ?? array());
        }

        if (!$itemsByCode) {
            hesabfaLogService::writeLogStr(
                "Admin Update Product And Variations Callback: cannot fetch items for product $productId. Error: " . ($response->ErrorMessage ?? '')
            );
            wp_send_json(array('error' => true, 'message' => 'دریافت اطلاعات از حسابفا با خطا مواجه شد.'));
        }

        $newData = array();
        $batch = new HesabfaProductSync();
        $failed = false;
        $stock = get_option('hesabfa_item_update_quantity') === 'yes' ? HesabfaProductSync::quantities($itemsByCode) : [];
        foreach ($codesByRow as $rowId => $code) {
            $item = $itemsByCode[hesabfa_Api::normalizeCode($code)] ?? null;
            if ($rowId == $productId && $product->is_type('variable')) continue;
            $rowProduct = wc_get_product($rowId);
            if (!$item || !$rowProduct) {
                $failed = true;
                continue;
            }
            $result = $batch->updateProduct($rowProduct, $item, false, $stock);
            if (!empty($result['error'])) {
                $failed = true;
                continue;
            }

            $newData[] = array(
                'attributeId' => $rowId,
                'newPrice'    => $result['newPrice'] ?? null,
                'newQuantity' => $result['newQuantity'] ?? null,
            );
        }

        $failed = !$batch->syncParents() || $failed;
        hesabfaLogService::writeLogStr(
            "Admin Update Product And Variations Callback: product ID $productId updated " . count($newData) . " row(s) from Hesabfa."
        );

        wp_send_json(['error' => $failed, 'newData' => $newData, 'message' => $failed ? __('Sync products failed. Please check the log file.', 'hesabfa') : '']);
    }
    private static function hesabfa_additional_field_definitions(): array
    {
        return array(
            'nationalCode' => array(
                'option' => 'NationalCode', 'meta' => '_billing_hesabfa_national_code', 'post' => 'billing_hesabfa_national_code',
                'block'  => 'hesabfa/national-code', 'type' => 'text', 'priority' => 30,
                'label'  => __('National code', 'hesabfa'), 'placeholder' => __('please enter your National code', 'hesabfa'),
            ),
            'economicCode' => array(
                'option' => 'EconomicCode', 'meta' => '_billing_hesabfa_economic_code', 'post' => 'billing_hesabfa_economic_code',
                'block'  => 'hesabfa/economic-code', 'type' => 'text', 'priority' => 31,
                'label'  => __('Economic code', 'hesabfa'), 'placeholder' => __('please enter your Economic code', 'hesabfa'),
            ),
            'registrationNumber' => array(
                'option' => 'RegistrationNumber', 'meta' => '_billing_hesabfa_registeration_number', 'post' => 'billing_hesabfa_registeration_number',
                'block'  => 'hesabfa/registration-number', 'type' => 'text', 'priority' => 32,
                'label'  => __('Registration number', 'hesabfa'), 'placeholder' => __('please enter your Registration number', 'hesabfa'),
            ),
            'website' => array(
                'option' => 'Website', 'meta' => '_billing_hesabfa_website', 'post' => 'billing_hesabfa_website',
                'block'  => 'hesabfa/website', 'type' => 'url', 'priority' => 33,
                'label'  => __('Website', 'hesabfa'), 'placeholder' => __('please enter your Website address', 'hesabfa'),
            ),
            'phone' => array(
                'option' => 'Phone', 'meta' => '_billing_hesabfa_phone', 'post' => 'billing_hesabfa_phone',
                'block'  => 'hesabfa/phone', 'type' => 'tel', 'priority' => 34,
                'label'  => __('Phone', 'hesabfa'), 'placeholder' => __('please enter your Phone', 'hesabfa'),
            ),
        );
    }

    private static function hesabfa_field_is_active(array $def): bool
    {
        return get_option('hesabfa_contact_' . $def['option'] . '_checkbox_hesabfa') === 'yes';
    }

    private static function hesabfa_field_is_required(array $def): bool
    {
        return in_array(get_option('hesabfa_contact_' . $def['option'] . '_isRequired_hesabfa'), array('yes', '1', 1, true), true);
    }

    function add_additional_fields_to_checkout($fields)
    {
        foreach (self::hesabfa_additional_field_definitions() as $key => $def) {
            if (!self::hesabfa_field_is_active($def)) {
                continue;
            }
            $field = array(
                'type'        => $def['type'],
                'label'       => $def['label'],
                'placeholder' => $def['placeholder'],
                'priority'    => $def['priority'],
                'required'    => self::hesabfa_field_is_required($def),
                'clear'       => true,
            );
            if ($key === 'nationalCode') {
                $field['maxlength'] = 10;
            }
            $fields['billing'][$def['post']] = $field;
        }

        return $fields;
    }

    private static function hesabfa_additional_fields_errors(array $values, string $fallbackMobile = ''): array
    {
        $defs = self::hesabfa_additional_field_definitions();
        $errors = array();

        $nationalCode = trim((string) ($values['nationalCode'] ?? ''));
        if (self::hesabfa_field_is_active($defs['nationalCode']) && $nationalCode !== '') {
            $error = hesabfa_Validation::nationalCodeError($nationalCode);
            if ($error !== '') {
                $errors[] = $error;
            } elseif (get_option('hesabfa_contact_check_mobile_and_national_code') === 'yes') {
                $mobile = trim((string) ($values['phone'] ?? ''));
                if ($mobile === '') {
                    $mobile = $fallbackMobile;
                }
                $validation = new hesabfa_Validation();
                $error = $validation->nationalCodeWithPhoneError($nationalCode, $mobile);
                if ($error !== '') {
                    $errors[] = $error;
                }
            }
        }

        $website = trim((string) ($values['website'] ?? ''));
        if (self::hesabfa_field_is_active($defs['website']) && $website !== '') {
            $error = hesabfa_Validation::websiteError($website);
            if ($error !== '') {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    function hesabfa_validate_additional_checkout_fields($data, $errors)
    {
        $values = array();
        foreach (self::hesabfa_additional_field_definitions() as $key => $def) {
            $values[$key] = isset($data[$def['post']]) ? (string) $data[$def['post']] : '';
        }

        foreach (self::hesabfa_additional_fields_errors($values, (string) ($data['billing_phone'] ?? '')) as $message) {
            $errors->add('hesabfa_validation', $message);
        }
    }

    function hesabfa_register_block_checkout_fields()
    {
        if (!function_exists('woocommerce_register_additional_checkout_field')) {
            return;
        }

        foreach (self::hesabfa_additional_field_definitions() as $key => $def) {
            if (!self::hesabfa_field_is_active($def)) {
                continue;
            }
            $args = array(
                'id'       => $def['block'],
                'label'    => $def['label'],
                'location' => 'order',
                'type'     => 'text',
                'required' => self::hesabfa_field_is_required($def),
            );
            if ($key === 'nationalCode') {
                $args['attributes'] = array('maxLength' => 10);
            }
            try {
                woocommerce_register_additional_checkout_field($args);
            } catch (\Throwable $e) {
                hesabfaLogService::writeLogStr('Cannot register block checkout field ' . $def['block'] . ': ' . $e->getMessage());
            }
        }
    }

    function hesabfa_validate_block_checkout_fields($errors, $fields, $group)
    {
        $values = array();
        foreach (self::hesabfa_additional_field_definitions() as $key => $def) {
            $values[$key] = isset($fields[$def['block']]) ? (string) $fields[$def['block']] : '';
        }

        foreach (self::hesabfa_additional_fields_errors($values) as $message) {
            $errors->add('hesabfa_validation', $message);
        }
    }

    function hesabfa_copy_block_checkout_field($key, $value, $group, $wc_object)
    {
        if (!($wc_object instanceof WC_Order)) {
            return;
        }
        foreach (self::hesabfa_additional_field_definitions() as $def) {
            if ($def['block'] === $key) {
                $wc_object->update_meta_data($def['meta'], sanitize_text_field((string) $value));
                return;
            }
        }
    }

    function show_additional_fields_in_order_detail($order)
    {
        $mode = get_option('hesabfa_contact_add_additional_checkout_fields_hesabfa');

        foreach (self::hesabfa_additional_field_definitions() as $key => $def) {
            if (!self::hesabfa_field_is_active($def)) {
                continue;
            }

            $metaKey = $def['meta'];
            if ($mode == '2') {
                $metaKey = (string) get_option('hesabfa_contact_' . $def['option'] . '_text_hesabfa');
                if ($metaKey === '') {
                    continue;
                }
            }

            $value = (string) $order->get_meta($metaKey, true);
            echo '<p><strong>' . esc_html($def['label']) . ':</strong><br>';

            if ($value === '') {
                echo '&ndash;';
            } elseif ($key === 'website') {
                $url = preg_match('#^https?://#i', $value) ? $value : 'https://' . $value;
                echo '<a target="_blank" rel="noopener noreferrer" href="' . esc_url($url) . '">' . esc_html($value) . '</a>';
            } elseif ($key === 'phone') {
                echo '<a href="' . esc_url('tel:' . preg_replace('/[^0-9+]/', '', $value)) . '">' . esc_html($value) . '</a>';
            } else {
                echo '<strong>' . esc_html($value) . '</strong>';
            }

            echo '</p>';
        }
    }

    function hesabfa_render_item_note_field() {
        global $product;
        if (!$product) return;

        $required = get_option('hesabfa_item_note_isRequired') == 'yes';

        echo '<p class="hesabfa-item-note-wrap" style="margin:0 0 10px;">';
        echo '<label for="hesabfa_item_note" style="display:block;margin-bottom:5px;">' .
            esc_html__('Description', 'hesabfa') .
            ($required ? ' <span style="color:red">*</span>' : '') .
            '</label>';
        echo '<textarea name="hesabfa_item_note" id="hesabfa_item_note" rows="2" style="width:100%;max-width:400px;"' .
            ($required ? ' required' : '') .
            '></textarea>';
        echo '</p>';
    }

    private function getCartItemNote(): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This field belongs to WooCommerce's public add-to-cart flow.
        return isset($_REQUEST['hesabfa_item_note']) && is_string($_REQUEST['hesabfa_item_note'])
            ? sanitize_textarea_field(wp_unslash($_REQUEST['hesabfa_item_note']))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    function hesabfa_validate_item_note($passed, $product_id, $quantity) {
        if (get_option('hesabfa_item_note_isRequired') != 'yes') return $passed;

        $note = $this->getCartItemNote();

        if ($note === '') {
            wc_add_notice(__('Please fill in the description field before adding this product to your cart.', 'hesabfa'), 'error');
            return false;
        }

        return $passed;
    }

    function hesabfa_add_item_note_to_cart_item_data($cart_item_data, $product_id) {
        $note = $this->getCartItemNote();

        if ($note !== '') {
            $cart_item_data['hesabfa_item_note'] = $note;
        }

        return $cart_item_data;
    }

    function hesabfa_restore_item_note_from_session($cart_item, $values) {
        if (isset($values['hesabfa_item_note'])) {
            $cart_item['hesabfa_item_note'] = $values['hesabfa_item_note'];
        }

        return $cart_item;
    }

    function hesabfa_save_item_note_to_order_line_item($item, $cart_item_key, $values) {
        if (!empty($values['hesabfa_item_note'])) {
            $item->add_meta_data('hesabfa_item_note', $values['hesabfa_item_note'], true);
        }
    }

    function hesabfa_item_note_display_meta_key($display_key, $meta, $item) {
        if (isset($meta->key) && $meta->key === 'hesabfa_item_note') {
            return __('Description', 'hesabfa');
        }

        return $display_key;
    }

    public function hesabfa_exclude_item_code_from_duplicate($meta_keys)
    {
        $meta_keys = is_array($meta_keys) ? $meta_keys : array();
        if (!in_array('hesabfaItemCode', $meta_keys, true)) {
            $meta_keys[] = 'hesabfaItemCode';
        }
        return $meta_keys;
    }

    public function hesabfa_clear_item_code_on_duplicate($new_post_id)
    {
        $new_post_id = (int) $new_post_id;
        if ($new_post_id <= 0 || get_post_type($new_post_id) !== 'product') return;
        $this->hesabfa_clear_item_codes_of_product($new_post_id);
    }

    public function hesabfa_clear_item_code_on_wc_duplicate($duplicate)
    {
        if (!is_object($duplicate) || !method_exists($duplicate, 'get_id')) return;
        $this->hesabfa_clear_item_codes_of_product((int) $duplicate->get_id());
    }

    private function hesabfa_clear_item_codes_of_product($product_id)
    {
        delete_post_meta($product_id, 'hesabfaItemCode');

        $children = get_posts(array(
            'post_type'        => 'product_variation',
            'post_parent'      => $product_id,
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Include all children of this one product, even those hidden by catalog or language filters.
            'suppress_filters' => true,
        ));
        foreach ($children as $child_id) {
            delete_post_meta($child_id, 'hesabfaItemCode');
        }

        hesabfaLogService::writeLogStr("Duplicated product $product_id: Hesabfa link removed from the copy, it will be saved as a new item.");
    }
}

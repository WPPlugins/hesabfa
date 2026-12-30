<?php

if (!defined('ABSPATH')) {
    exit;
}

class HesabfaErrorService {
    /* translators: %s: WooCommerce plugin name. */
    public function hesabfa_missing_notice() { echo '<div class="error"><p>' . esc_html(sprintf(__('Hesabfa Plugin requires the %s to work!', 'hesabfa'), '<a href="https://wordpress.org/plugins/woocommerce/" target="_blank">' . __('WooCommerce', 'hesabfa') . '</a>') . '</p></div>'); }
    public function hesabfa_live_mode_notice() { echo '<div class="error"><p>' . esc_html__('Hesabfa Plugin need to connect to Hesabfa Accounting, Please check the API credential!', 'hesabfa') . '</p></div>'; }
    public function hesabfa_business_expired_notice() { echo '<div class="error"><p>' . esc_html__('Cannot connect to Hesabfa. Business expired.', 'hesabfa') . '</p></div>'; }
    public function hesabfa_currency_notice() { echo '<div class="error"><p>' . esc_html__('Hesabfa Plugin cannot works! because WooCommerce currency in not match with Hesabfa.', 'hesabfa') . '</p></div>'; }
    public function hesabfa_general_notices() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These request parameters only select a notice to display.
        if (!empty($_REQUEST['submit_selected_orders_invoice_in_hesabfa'])) {
            $error = isset($_REQUEST['error_msg']) && is_string($_REQUEST['error_msg']) ? sanitize_key(wp_unslash($_REQUEST['error_msg'])) : '';
            if ($error === 'select_max_10_items') {
                printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                    esc_html__('Error: Select maximum 10 orders. Due to some limitations in Hesabfa API, sending too many requests in one minute is not possible.', 'hesabfa'));
            } else {
                $success_count = isset($_REQUEST['success_count']) && is_string($_REQUEST['success_count']) ? (int) $_REQUEST['success_count'] : 0;
                printf( '<div class="notice notice-success is-dismissible"><p>%s %d</p></div>', esc_html__('Selected orders invoices have been saved. Number of saved invoices: ', 'hesabfa'), esc_html($success_count));
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }
}

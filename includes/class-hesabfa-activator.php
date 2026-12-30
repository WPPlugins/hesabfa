<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Activator {
	public static function activate() {
        add_option('hesabfa_webhook_password', wp_generate_password(32, false, false));
        add_option('hesabfa_webhook_endpoint_migrated', 1);
        add_option('hesabfa_last_log_check_id', 0);
        add_option('hesabfa_live_mode', 0);
        add_option('hesabfa_debug_mode', 0);
        add_option('hesabfa_invoice_save_for_one_person_in_hesabfa', 0);
        add_option('hesabfa_invoice_freight', 0);
        add_option('hesabfa_save_order_option', 0);
        add_option('hesabfa_check_for_sync_auto', 0);
        add_option('hesabfa_contact_address_status', 2);
        add_option('hesabfa_contact_node_family', 'مشتریان فروشگاه آن‌لاین');
        add_option('hesabfa_contact_automatic_save_node_family', 'yes');
        add_option('hesabfa_contact_automatically_save_in_hesabfa', 'yes');
        add_option('hesabfa_activation_date', gmdate("Y-m-d"));
        add_option('hesabfa_use_export_product_opening_quantity', false);
        add_option('hesabfa_business_expired', 0);
        add_option('hesabfa_do_not_submit_product_automatically', "no");
        add_option('hesabfa_do_not_update_product_price_in_hesabfa', "no");
        add_option('hesabfa_contact_add_additional_checkout_fields_hesabfa', 1);
        add_option('hesabfa_auto_delete_logs_days', 0);
	}
}

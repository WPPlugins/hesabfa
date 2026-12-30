<?php

if (!defined('ABSPATH')) {
    exit;
}

class Hesabfa_Adaptaion_Plugins {
    private static function isActive(string $plugin): bool {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        return is_plugin_active($plugin);
    }

    static function isDokanActive() : bool {
        return self::isActive('dokan-lite/dokan.php');
    }
    static function isPersianWoocommerceActive() : bool {
        return self::isActive('persian-woocommerce/woocommerce-persian.php');
    }
    static function isSnappayWoocommerceGatewayActive() : bool {
        return self::isActive('snapppay-woocommerce-gateway/index.php');
    }
    static function isWoocommercePointofSaleActive() : bool {
        return self::isActive('woocommerce-point-of-sale/woocommerce-point-of-sale.php');
    }
    static function isPersianWoocommerceShippingActive() : bool {
        return self::isActive('persian-woocommerce-shipping/woocommerce-shipping.php');
    }
}

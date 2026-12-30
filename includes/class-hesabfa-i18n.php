<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_i18n {

    public function register_languages() {
        global $wp_textdomain_registry;
        // Register bundled translations for older WordPress versions and offline installs.
        // Language packs retain priority and WordPress loads the requested locale on demand.
        $wp_textdomain_registry->set_custom_path('hesabfa', dirname(__DIR__) . '/languages');
    }
}

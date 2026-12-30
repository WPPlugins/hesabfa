<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Deactivator {

	public static function deactivate() {
		wp_clear_scheduled_hook( 'hesabfa_check_for_sync_cron' );
		wp_unschedule_hook('hesabfa_retry_webhook');
		wp_unschedule_hook('hesabfa_continue_changes');
	}

}

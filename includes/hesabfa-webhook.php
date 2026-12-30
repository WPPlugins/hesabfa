<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__FILE__) . '/class-hesabfa-webhook.php';

$hesabfa_remote_addr = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This external webhook authenticates with its own token and password.
$hesabfa_token = isset($_GET['token']) && is_string($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';

$hesabfa_raw_body = (string) file_get_contents('php://input');

list($hesabfa_status, $hesabfa_body) = hesabfa_Webhook::handleIncoming($hesabfa_remote_addr, $hesabfa_raw_body, $hesabfa_token);
status_header($hesabfa_status);
header('Content-Type: text/plain; charset=utf-8');
echo esc_html($hesabfa_body);
exit;

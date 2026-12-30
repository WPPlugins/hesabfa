<?php

if (!defined('ABSPATH')) {
    exit;
}

include_once(plugin_dir_path(__DIR__) . 'admin/services/HesabfaLogService.php');
include_once(plugin_dir_path(__DIR__) . 'admin/partials/hesabfa-admin-functions.php');

class hesabfa_Webhook
{
    const ACTION_ITEM_DELETED = 53;

    const RETRY_HOOK = 'hesabfa_retry_webhook';
    const CONTINUE_HOOK = 'hesabfa_continue_changes';
    private const RETRY_DELAYS = [60, 300, 1800, 7200];
    private const DELETIONS = [
        'Product' => [self::ACTION_ITEM_DELETED],
        'Contact' => [33],
        'Invoice' => [123, 133, 143, 153, 163],
        'WarehouseReceipt' => [263],
    ];

    private $hesabfaApi;
    private $success = false;
    private $queued = false;
    private $canDefer = false;
    private $delivery = false;

    public static function getToken(): string
    {
        $token = get_option('hesabfa_webhook_token', '');
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            $token = bin2hex(random_bytes(32));
            if (!add_option('hesabfa_webhook_token', $token, '', false)) {
                $token = get_option('hesabfa_webhook_token', '');
                if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
                    $token = bin2hex(random_bytes(32));
                    if (!update_option('hesabfa_webhook_token', $token, false)) {
                        throw new RuntimeException('Cannot persist webhook token');
                    }
                }
            }
        }
        return $token;
    }

    private static function rejected(int $status, string $reason): array
    {
        // Only fixed reasons are passed here. Keep public requests from filling the log.
        $logged = (array) get_option('hesabfa_webhook_rejections', []);
        if (time() - (int) ($logged[$reason] ?? 0) >= MINUTE_IN_SECONDS) {
            $logged[$reason] = time();
            update_option('hesabfa_webhook_rejections', $logged, false);
            hesabfaLogService::writeLogStr("Hesabfa Webhook: rejected (HTTP $status) $reason");
        }
        return [$status, $reason];
    }

    public static function handleIncoming(string $remoteAddr, string $rawBody, ?string $token): array
    {
        try {
            $expected = get_option('hesabfa_webhook_token', '');
            if (!is_string($expected) || $expected === '' || $token === null || !hash_equals($expected, $token)) {
                return self::rejected(403, 'Bad token');
            }
            $data = json_decode($rawBody);
            if (!is_object($data)) {
                return self::rejected(400, 'Invalid request.');
            }
            $password = get_option('hesabfa_webhook_password');
            if (!is_string($password) || $password === '' || !is_string($data->Password ?? null)
                || !hash_equals($password, $data->Password)) {
                return self::rejected(403, 'Invalid password.');
            }

            $type = is_string($data->ObjectType ?? null) ? trim($data->ObjectType) : '';
            $action = self::integer($data->Action ?? null, 0);
            if ($type === '' || strlen($type) > 64 || $action === false || !is_array($data->ObjectIdList ?? null)) {
                return self::rejected(400, 'Invalid change notification.');
            }
            $ids = [];
            foreach ($data->ObjectIdList as $value) {
                $id = self::integer($value, 1);
                if ($id === false) {
                    return self::rejected(400, 'Invalid object identifier.');
                }
                $ids[$id] = $id;
            }
            if ($type === 'SelfTest') {
                return [200, 'OK'];
            }
            if (!isset(self::DELETIONS[$type])) {
                hesabfaLogService::writeLogStr('Hesabfa Webhook: ignored unsupported object type.');
                return [200, 'OK'];
            }
            if (!$ids) {
                return self::rejected(400, 'No object identifiers.');
            }

            update_option('hesabfa_last_webhook_arrival_at', time(), false);
            $summary = "$type action $action, objects " . count($ids);
            hesabfaLogService::writeLogStr("Hesabfa Webhook: received $summary.");
            if (!function_exists('wc_get_product')) {
                hesabfaLogService::writeLogStr('Hesabfa Webhook: WooCommerce unavailable (HTTP 503).');
                return [503, 'WooCommerce unavailable'];
            }
            $sync = new self(['ObjectType' => $type, 'Action' => $action, 'ObjectIdList' => array_values($ids)]);
            if (!$sync->succeeded()) {
                hesabfaLogService::writeLogStr("Hesabfa Webhook: failed $summary (HTTP 503).");
                return [503, 'Sync failed'];
            }
            update_option('hesabfa_last_webhook_received_at', time(), false);
            hesabfaLogService::writeLogStr("Hesabfa Webhook: processed $summary.");
            return [200, 'OK'];
        } catch (Throwable $e) {
            hesabfaLogService::exception('Webhook delivery', $e);
            return [503, 'Sync failed'];
        }
    }

    private static function integer($value, int $min)
    {
        return is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]])
            : false;
    }

    public function __construct(array $webhookResult = [], int $attempt = 0)
    {
        $this->hesabfaApi = new hesabfa_Api();
        if ($webhookResult) {
            $this->delivery = true;
            $this->success = $this->deliver($webhookResult, $attempt);
            return;
        }
        try {
            $this->success = hesabfa_Admin_Functions::withSyncLock(function () {
                return $this->pullChanges();
            }) && !$this->queued;
        } catch (Throwable $e) {
            hesabfaLogService::exception('Pull changes', $e);
        }
    }

    public function succeeded(): bool
    {
        return $this->success;
    }

    private static function connection(): string
    {
        return hash('sha256', (string) get_option('hesabfa_account_api'));
    }

    private function deliver(array $event, int $attempt): bool
    {
        if (!is_string($event['ObjectType'] ?? null) || !is_array($event['ObjectIdList'] ?? null)
            || !$event['ObjectIdList'] || self::integer($event['Action'] ?? null, 0) === false) {
            return false;
        }
        $ok = true;
        $type = $event['ObjectType'];
        $action = (int) $event['Action'];
        $started = microtime(true);
        foreach (array_chunk($event['ObjectIdList'], 100) as $ids) {
            if (!$ok || microtime(true) - $started > 15) {
                self::scheduleRetry($type, $action, $ids, $attempt);
                $ok = false;
                continue;
            }
            try {
                if (hesabfa_Admin_Functions::withSyncLock(function () use ($type, $action, $ids) {
                    return $this->setChanges($type, $action, $ids);
                })) {
                    continue;
                }
            } catch (Throwable $e) {
                hesabfaLogService::exception('Webhook batch', $e);
            }
            $ok = false;
            self::scheduleRetry($type, $action, $ids, $attempt);
        }
        return $ok;
    }

    private static function scheduleRetry(string $type, int $action, array $ids, int $attempt): bool
    {
        sort($ids, SORT_NUMERIC);
        $args = [$type, $action, $ids, $attempt + 1, self::connection()];
        if (isset(self::RETRY_DELAYS[$attempt]) && (wp_next_scheduled(self::RETRY_HOOK, $args)
            || wp_schedule_single_event(time() + self::RETRY_DELAYS[$attempt], self::RETRY_HOOK, $args))) {
            hesabfaLogService::writeLogStr("Queued $type retry " . ($attempt + 1) . ' for ' . implode(',', $ids));
            return true;
        }
        hesabfaLogService::writeLogStr("Could not retry $type IDs " . implode(',', $ids) . '. Check the connection and sync products.');
        return false;
    }

    public static function retry($type, $action, $ids, $attempt, $connection): void
    {
        if (!get_option('hesabfa_account_api') || $connection !== self::connection()) {
            return;
        }
        new self(['ObjectType' => $type, 'Action' => $action, 'ObjectIdList' => $ids], (int) $attempt);
    }

    public static function resume(): void
    {
        if (get_option('hesabfa_account_api') && get_option('hesabfa_webhook_fallback_sync', 'yes') === 'yes') {
            new self();
        }
    }

    private function pullChanges(): bool
    {
        $cursor = (int) get_option('hesabfa_last_log_check_id', 0);
        if ($cursor <= 0 && !get_option('hesabfa_empty_change_history')) {
            $latest = $this->hesabfaApi->initialChangeId();
            if ($latest === null) {
                return false;
            }
            update_option('hesabfa_last_log_check_id', $latest);
            update_option('hesabfa_empty_change_history', $latest === 0);
            delete_option('hesabfa_initial_change_cursor');
            return true;
        }

        $started = microtime(true);
        for ($page = 0; $page < 10; $page++) {
            $response = $this->hesabfaApi->settingGetChanges($cursor + 1);
            if (empty($response->Success)) {
                hesabfaLogService::writeLogStr("Cannot pull changes after $cursor. " . hesabfa_Api::errorText($response));
                return false;
            }

            $result = $response->Result;
            $rows = $result->List ?? $result->Changes ?? $result->Items ?? $result;
            if (!is_array($rows)) {
                $last = self::integer($rows->LastChangeId ?? $rows->LastId ?? $rows, 0);
                if ($last !== false && $last <= $cursor) {
                    if ($last < $cursor) {
                        update_option('hesabfa_last_log_check_id', $last);
                        update_option('hesabfa_empty_change_history', $last === 0);
                    }
                    return true;
                }
                hesabfaLogService::writeLogStr("Invalid GetChanges result after $cursor.");
                return false;
            }
            if (!$rows) {
                return true;
            }

            $changes = [];
            foreach ($rows as $row) {
                $id = self::integer($row->Id ?? null, 1);
                if (!$id || !is_string($row->ObjectType ?? null) || $row->ObjectType === '') {
                    hesabfaLogService::writeLogStr("Malformed change after $cursor.");
                    return false;
                }
                if ($id > $cursor) {
                    $changes[$id] = $row;
                }
            }
            if (!$changes) {
                return true;
            }
            ksort($changes, SORT_NUMERIC);
            foreach (array_chunk($changes, 100, true) as $window) {
                $failedAt = (int) get_option('hesabfa_failed_window', 0);
                if (!$this->processWindow($window, $failedAt === array_key_first($window))) {
                    update_option('hesabfa_failed_window', array_key_first($window), false);
                    hesabfaLogService::writeLogStr("Changes not fully processed. Will resume after $cursor.");
                    return false;
                }
                if ($failedAt) {
                    delete_option('hesabfa_failed_window');
                }
                $cursor = array_key_last($window);
                if (!update_option('hesabfa_last_log_check_id', $cursor)
                    && (int) get_option('hesabfa_last_log_check_id') !== $cursor) {
                    return false;
                }
                delete_option('hesabfa_empty_change_history');
                if (microtime(true) - $started > 20) {
                    break 2;
                }
            }
        }
        if (!wp_next_scheduled(self::CONTINUE_HOOK)) {
            wp_schedule_single_event(time() + 60, self::CONTINUE_HOOK);
        }
        return false;
    }

    private function processWindow(array $changes, bool $retry): bool
    {
        $pending = [];
        foreach ($changes as $change) {
            $type = $change->ObjectType;
            if (!isset(self::DELETIONS[$type]) || $type === 'Contact') {
                continue;
            }
            $action = self::integer($change->Action ?? null, 0);
            $id = self::integer($change->ObjectId ?? null, 1);
            if ($action === false || !$id) {
                if ($action === 101) {
                    hesabfaLogService::writeLogStr('Bulk import without individual product IDs. Sync linked products.');
                    continue;
                }
                return false;
            }
            if (in_array($action, self::DELETIONS[$type], true)) {
                unset($pending[$type][$id]);
            } else {
                $pending[$type][$id] = $action;
            }
        }

        $success = true;
        foreach ($pending as $type => $objects) {
            if (!$objects) {
                continue;
            }
            $ids = array_keys($objects);
            $action = reset($objects);
            if (!$this->setChanges($type, $action, $ids)) {
                if ($retry && $this->canDefer && self::scheduleRetry($type, $action, $ids, 0)) {
                    $this->queued = true;
                } else {
                    $success = false;
                }
            }
        }
        return $success;
    }

    public function setChanges($objectType, $action, array $idList): bool
    {
        if (!$idList || !isset(self::DELETIONS[$objectType])) {
            return true;
        }
        if (in_array((int) $action, self::DELETIONS[$objectType], true)) {
            hesabfaLogService::writeLogStr("Deleted $objectType IDs " . implode(',', $idList) . '. Store links unchanged.');
            return true;
        }
        if ($objectType !== 'Contact' && get_option('hesabfa_item_update_quantity') !== 'yes') {
            if ($this->delivery) {
                hesabfaLogService::writeLogStr('Hesabfa Webhook: stock updates disabled in catalog settings.');
            }
            if (get_option('hesabfa_item_update_price') !== 'yes') {
                return true;
            }
        }

        $this->canDefer = false;
        $objects = $this->getObjectsByIdList($idList, $objectType);
        if ($objects === false) {
            return false;
        }
        $received = [];
        foreach ($objects as $object) {
            $id = self::integer($object->Id ?? null, 1);
            if ($id && in_array($id, $idList, true)) {
                $received[$id] = true;
            } elseif (count($objects) === 1 && count($idList) === 1 && !isset($object->Id)) {
                $received[$idList[0]] = true;
            } else {
                hesabfaLogService::writeLogStr("Unexpected ID in $objectType response.");
                return false;
            }
        }
        $complete = count($received) === count($idList);
        if (!$complete) {
            hesabfaLogService::writeLogStr("Missing $objectType IDs: " . implode(',', array_diff($idList, array_keys($received))));
        }

        if ($objectType === 'Product') {
            $applied = HesabfaProductSync::applyBatch($objects, null, $this->delivery);
            $this->canDefer = $applied;
            return $applied && $complete;
        }
        if ($objectType === 'Contact') {
            foreach ($objects as $contact) {
                if (is_scalar($contact->Code ?? null)) {
                    hesabfaLogService::writeLogStr("Hesabfa contact changed: {$contact->Code}");
                }
            }
            return $complete;
        }

        $codes = [];
        foreach ($objects as $object) {
            $lines = $objectType === 'Invoice' ? ($object->InvoiceItems ?? null) : ($object->Items ?? $object->Lines ?? null);
            if (!is_array($lines)) {
                $complete = false;
                continue;
            }
            foreach ($lines as $line) {
                $code = $line->ItemCode ?? $line->Item->Code ?? ($objectType === 'WarehouseReceipt' ? ($line->Code ?? null) : null);
                $key = hesabfa_Api::normalizeCode($code);
                if ($key !== '') {
                    $codes[$key] = (string) $code;
                } elseif (!is_object($line) || $objectType === 'WarehouseReceipt') {
                    $complete = false;
                }
            }
        }
        if (!$codes) {
            if ($this->delivery) {
                hesabfaLogService::writeLogStr("Hesabfa Webhook: no item codes in $objectType.");
            }
            return $complete;
        }
        $items = $this->getObjectsByCodeList(array_values($codes));
        if ($items === false) {
            return false;
        }
        $missing = array_diff_key($codes, hesabfa_Api::indexItemsByNormalizedCode($items));
        if ($missing) {
            hesabfaLogService::writeLogStr('Missing item codes: ' . implode(',', $missing));
        }
        $applied = HesabfaProductSync::applyBatch($items, null, $this->delivery);
        $this->canDefer = $applied;
        return $applied && !$missing && $complete;
    }

    public function getObjectsByIdList($idList, $type)
    {
        switch ($type) {
            case 'Product':
                $response = $this->hesabfaApi->itemGetById($idList);
                break;
            case 'Contact':
                $response = $this->hesabfaApi->contactGetById($idList);
                break;
            case 'Invoice':
                $response = $this->hesabfaApi->invoiceGetByIdList($idList);
                break;
            case 'WarehouseReceipt':
                $response = $this->hesabfaApi->warehouseReceiptGetByIdList($idList);
                break;
            default:
                return false;
        }
        return $this->normalizeListResponse($response, $type);
    }

    public function getObjectsByCodeList($codeList, $type = 'Product')
    {
        $query = ['Take' => count($codeList), 'Filters' => [['Property' => 'Code', 'Operator' => 'in', 'Value' => array_values($codeList)]]];
        switch ($type) {
            case 'Product':
                $response = $this->hesabfaApi->itemGetItemsByCodes($codeList);
                break;
            case 'Contact':
                $response = $this->hesabfaApi->contactGetContacts($query);
                break;
            case 'Invoice':
                $response = $this->hesabfaApi->invoiceGetInvoices($query);
                break;
            default:
                return false;
        }
        return $this->normalizeListResponse($response, $type);
    }

    private function normalizeListResponse($response, string $type)
    {
        $result = $response->Result ?? null;
        if (empty($response->Success) || $result === null) {
            $this->canDefer = ($response->ErrorCode ?? null) === 112;
            hesabfaLogService::writeLogStr("Cannot fetch $type. " . hesabfa_Api::errorText($response));
            return false;
        }
        if (is_object($result) && property_exists($result, 'List')) {
            $result = $result->List;
        } elseif (is_object($result)) {
            $result = [$result];
        }
        if (!is_array($result)) {
            return false;
        }
        foreach ($result as $object) {
            if (!is_object($object)) {
                return false;
            }
        }
        return $result;
    }
}

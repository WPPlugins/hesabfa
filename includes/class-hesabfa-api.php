<?php

if (!defined('ABSPATH')) {
    exit;
}

include_once(plugin_dir_path(__DIR__) . 'admin/services/HesabfaLogService.php');
include_once plugin_dir_path(__DIR__) . 'Models/ErrorMessage.php';

class hesabfa_Api
{
    const RATE_LIMIT_KEY = 'hesabfa_api_pause_until';
    private static $nextProductRequest = 0.0;

    public static function retryAfter(): int
    {
        return max(0, (int) get_transient(self::RATE_LIMIT_KEY) - time());
    }

    private static function rateLimitResponse(int $seconds)
    {
        $response = self::errorResponse(101, hesabfa_ErrorMessage::TOO_MANY_REQUESTS . ". Retry in $seconds seconds.");
        $response->RetryAfter = $seconds;
        return $response;
    }

    private static function pauseRequests($httpResponse)
    {
        $header = wp_remote_retrieve_header($httpResponse, 'retry-after');
        $delay = is_numeric($header) ? (int) $header : 0;
        if (!$delay && is_string($header) && $header !== '') {
            $delay = (int) strtotime($header) - time();
        }
        $seconds = max(11, min(HOUR_IN_SECONDS - 1, $delay) + 1, self::retryAfter());
        set_transient(self::RATE_LIMIT_KEY, time() + $seconds, $seconds);
        return self::rateLimitResponse($seconds);
    }

    public static function errorResponse($code, $message)
    {
        return (object) array(
            'Success'      => false,
            'ErrorCode'    => $code,
            'ErrorMessage' => (string) $message,
            'Result'       => null,
        );
    }

    public function apiRequest($method, $data = array())
    {
        try {
            return $this->request($method, $data);
        } catch (Throwable $e) {
            hesabfaLogService::exception('API transport', $e);
            return self::errorResponse('NO_RESPONSE', 'Hesabfa request failed.');
        }
    }

    private function request($method, $data)
    {
        if (!is_string($method) || $method === '' || !is_array($data)) return self::errorResponse('NO_METHOD', 'No API method given');

        $apiKey = get_option('hesabfa_account_api');
        if (!is_string($apiKey) || trim($apiKey) === '') {
            return self::errorResponse(113, hesabfa_ErrorMessage::MISSING_API_KEY);
        }

        $remaining = self::retryAfter();
        if ($remaining) {
            return self::rateLimitResponse($remaining);
        }

        $host = get_option('hesabfa_api_address', 0) == 1 ? 'api.hesabfa.ir' : 'api.hesabfa.com';
        $endpoint = 'https://' . $host . '/v1/' . $method;

        $body = array_merge(array(
            'apiKey' => $apiKey,
            'loginToken' => get_option('hesabfa_account_login_token') ?: '',
        ), $data);

        $logPayload = get_option('hesabfa_debug_mode')
            && !in_array($method, array('setting/SetChangeHook', 'setting/GetChangeHook'), true);
        if ($logPayload) {
            hesabfaLogService::log(array("Debug Mode - $method Data: " . wp_json_encode($data, JSON_UNESCAPED_UNICODE)));
        }

        $options = array(
            'body' => wp_json_encode($body),
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'timeout' => 60,
            'redirection' => 5,
            'blocking' => true,
            'data_format' => 'body',
        );

        if (!is_string($options['body'])) {
            return self::errorResponse('INVALID_PAYLOAD', 'Cannot encode the Hesabfa request.');
        }
        if (in_array($method, ['item/getitems', 'item/batchsave', 'item/savejob', 'job/query', 'job/result'], true)) {
            $wait = self::$nextProductRequest - microtime(true);
            if ($wait > 0) {
                usleep((int) ceil($wait * 1000000));
            }
            self::$nextProductRequest = microtime(true) + 0.55;
        }
        $wp_remote_post = wp_remote_post($endpoint, $options);

        if (is_wp_error($wp_remote_post)) {
            $errorMessage = $wp_remote_post->get_error_message();
            hesabfaLogService::log(array("Hesabfa API: request to $method failed. Error: $errorMessage"));
            return self::errorResponse('NO_RESPONSE', 'No response from Hesabfa: ' . $errorMessage);
        }

        $result = json_decode(wp_remote_retrieve_body($wp_remote_post));

        if ($logPayload) {
            hesabfaLogService::log(array("Debug Mode - $method Result: " . wp_json_encode($result, JSON_UNESCAPED_UNICODE)));
        }

        $httpCode = (int) wp_remote_retrieve_response_code($wp_remote_post);
        $errorCode = is_numeric($result->ErrorCode ?? null) ? (int) $result->ErrorCode : 0;
        if (($httpCode === 429 || $errorCode === 101) && empty($result->Success)) {
            return self::pauseRequests($wp_remote_post);
        }
        if (!is_object($result)) {
            hesabfaLogService::log(array("Hesabfa API: invalid response from $method (HTTP $httpCode)."));
            return self::errorResponse('NO_RESPONSE', 'No response from Hesabfa' . ($httpCode ? " (HTTP $httpCode)" : ''));
        }

        $apiMessage = is_scalar($result->ErrorMessage ?? null) ? trim((string) $result->ErrorMessage) : '';
        if (in_array($result->Success ?? null, [true, 1, '1'], true)) {
            if ($httpCode < 200 || $httpCode >= 300) {
                return self::errorResponse('HTTP_ERROR', "Hesabfa returned HTTP $httpCode");
            }
            $result->Success = true;
            $result->Result = $result->Result ?? null;
            $result->ErrorCode = $errorCode;
            $result->ErrorMessage = $apiMessage;
            if (in_array(strtolower($method), ['item/getitems', 'contact/getcontacts', 'invoice/getinvoices'], true)) {
                if (is_array($result->Result)) {
                    $result->Result = (object) ['List' => $result->Result];
                }
                if (!is_array($result->Result->List ?? null)) {
                    return self::errorResponse('INVALID_LIST', "Missing list in $method response.");
                }
            }
            return $result;
        }
        if ($apiMessage !== '' && isset($result->Success)) {
            return self::errorResponse($errorCode, $apiMessage);
        }
        $messages = array(
            100 => hesabfa_ErrorMessage::INTERNAL_SERVER_ERROR,
            103 => hesabfa_ErrorMessage::MISSING_DATA,
            104 => hesabfa_ErrorMessage::MISSING_PARAMETER . '. ErrorMessage: ' . $apiMessage,
            105 => hesabfa_ErrorMessage::API_IS_DISABLED,
            106 => hesabfa_ErrorMessage::USER_IS_NOT_THE_OWNER,
            107 => hesabfa_ErrorMessage::BUSINESS_IS_NOT_FOUND,
            108 => hesabfa_ErrorMessage::BUSINESS_IS_EXPIRED,
            110 => hesabfa_ErrorMessage::ID_MUST_BE_ZERO,
            111 => hesabfa_ErrorMessage::ID_MUST_NOT_BE_ZERO,
            112 => hesabfa_ErrorMessage::OBJECT_IS_NOT_FOUND . '. ErrorMessage: ' . $apiMessage,
            113 => hesabfa_ErrorMessage::MISSING_API_KEY,
            114 => hesabfa_ErrorMessage::PARAMETER_IS_OUT_OF_RANGE . '. ErrorMessage: ' . $apiMessage,
            190 => hesabfa_ErrorMessage::APPLICATION_ERROR . '. ErrorMessage: ' . $apiMessage,
        );

        return self::errorResponse($errorCode, $messages[$errorCode] ?? ($apiMessage !== '' ? $apiMessage : 'Unknown Hesabfa error'));
    }
    public function contactGet($code) { return $this->apiRequest('contact/get', array('code' => $code)); }
    public function contactGetById($idList) { return $this->apiRequest('contact/getById', array('idList' => $idList)); }
    public function contactGetContacts($queryInfo) { return $this->apiRequest('contact/getcontacts', array('queryInfo' => $queryInfo)); }
    public function contactSave(hesabfa_Contact $contact) { return $this->apiRequest('contact/save', array('contact' => $contact)); }

    public function contactBatchSave(array $contacts) { return $this->apiRequest('contact/batchsave', array('contacts' => $contacts)); }

    public function contactJobSave(array $contacts) { return $this->apiRequest('contact/savejob', array('contacts' => $contacts )); }
    public function contactGetByPhoneOrEmail($phone, $email, $hesabfaBillingPhone = 0) {
        if($phone == '') {
            $data = array(
                'email' => $email,
            );
        } else if($email == '') {
            $data = array(
                'mobile' => $hesabfaBillingPhone != 0 ? $hesabfaBillingPhone : $phone,
                'phone' => $phone,
            );
        } else {
            $data = array(
                'mobile' => $hesabfaBillingPhone != 0 ? $hesabfaBillingPhone : $phone,
                'email' => $email,
                'phone' => $phone,
            );
        }

        return $this->apiRequest('contact/findByPhoneOrEmail', $data);
    }
    public function itemGet($code) { return $this->apiRequest('item/get', array('code' => $code)); }
    public function itemGetById($idList) { return $this->apiRequest('item/getById', array('idList' => $idList)); }
    public function itemGetItems($queryInfo = null) { return $this->apiRequest('item/getitems', array('queryInfo' => $queryInfo)); }

    public static function normalizeCode($code): string
    {
        $code = is_scalar($code) ? trim((string) $code) : '';
        if ($code !== '' && ctype_digit($code)) {
            $code = ltrim($code, '0');
            return $code === '' ? '0' : $code;
        }
        return $code;
    }

    public static function codesMatch($a, $b): bool
    {
        $key = self::normalizeCode($a);
        return $key !== '' && $key === self::normalizeCode($b);
    }

    public static function codeVariants($code): array
    {
        $code = is_scalar($code) ? trim((string) $code) : '';
        $variants = array($code);
        if ($code !== '' && ctype_digit($code)) {
            $stripped = self::normalizeCode($code);
            $variants[] = $stripped;
            for ($width = strlen($stripped) + 1; $width <= 8; $width++) {
                $variants[] = str_pad($stripped, $width, '0', STR_PAD_LEFT);
            }
        }
        return array_values(array_unique($variants));
    }

    public static function indexItemsByNormalizedCode($items): array
    {
        $indexed = array();
        foreach ((array) $items as $item) {
            if (is_object($item) && isset($item->Code)) {
                $indexed[self::normalizeCode($item->Code)] = $item;
            }
        }
        return $indexed;
    }

    public function itemGetItemsByCodes(array $codes, int $chunkSize = 50)
    {
        $unique = [];
        foreach ($codes as $code) {
            $key = self::normalizeCode($code);
            if ($key !== '') {
                $unique[$key] = trim((string) $code);
            }
        }
        $codes = array_values($unique);
        $list = array();
        $seen = array();

        foreach (array_chunk($codes, max(1, $chunkSize)) as $chunk) {
            $values = array();
            foreach ($chunk as $code) {
                array_push($values, ...self::codeVariants($code));
            }
            $values = array_values(array_unique($values));

            $response = $this->itemGetItems(array(
                'Take'    => count($values),
                'Filters' => array(array('Property' => 'Code', 'Operator' => 'in', 'Value' => $values)),
            ));

            if (!is_object($response) || empty($response->Success)) {
                return $response;
            }

            $rows = $response->Result->List ?? $response->Result;
            if (!is_array($rows)) {
                return self::errorResponse('INVALID_LIST', 'Expected a list of items.');
            }
            foreach ($rows as $item) {
                $code = self::normalizeCode($item->Code ?? null);
                if ($code === '' || !isset($unique[$code])) {
                    return self::errorResponse('INVALID_ITEM', 'Invalid or unexpected item code.');
                }
                $key = is_numeric($item->Id ?? null) ? 'id' . $item->Id : 'code' . $code;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $list[] = $item;
            }
        }

        return (object) array('Success' => true, 'Result' => (object) array('List' => $list));
    }

    public static function errorText($response): string
    {
        if (is_object($response)) {
            $code = is_scalar($response->ErrorCode ?? null) ? $response->ErrorCode : '';
            $message = is_scalar($response->ErrorMessage ?? null) ? $response->ErrorMessage : '';
            return trim($code . ' ' . $message);
        }
        return is_scalar($response) ? (string) $response : 'Invalid API response';
    }
    public function itemSave(hesabfa_Item $item) { return $this->apiRequest('item/save', array('item' => $item)); }

    public function itemBatchSave(array $items)
    {

        return $this->apiRequest('item/batchsave', array(
            'items' => $items,
        ));
    }

    public function itemJobSave(array $items) { return $this->apiRequest('item/savejob', array('items' => $items)); }
    public function itemGetQuantity($warehouseCode, $codes)
    {
        if($warehouseCode != "-1") {
            $data = array(
                'warehouseCode' => $warehouseCode,
                'codes' => $codes,
            );
        } else {
            $data = array(
                'codes' => $codes,
            );
        }

        return $this->apiRequest('item/GetQuantity', $data);
    }
    public function invoiceGet($number, $type = 0)
    {
        return $this->apiRequest('invoice/get', array(
            'number' => $number,
            'type' => $type,
        ));
    }
    public function invoiceGetByIdList($idList)
    {
        return $this->apiRequest('invoice/getById', array(
            'idList' => $idList,
        ));
    }
    public function invoiceGetInvoices($queryinfo, $type = 0)
    {
        return $this->apiRequest('invoice/getinvoices', array(
            'type' => $type,
            'queryInfo' => $queryinfo,
        ));
    }
    public function invoiceSave(hesabfa_Invoice $invoice, $GUID='')
    {
        return $this->apiRequest('invoice/save', array(
            'invoice' => $invoice,
        ));
    }
    public function invoiceSavePayment(hesabfa_InvoicePayment $invoicePayment) { return $this->apiRequest('invoice/savepayment', (array)$invoicePayment); }
    public function itemUpdateOpeningQuantity($items) { return $this->apiRequest('item/UpdateOpeningQuantity', array('items' => $items)); }
    public function itemJobUpdateOpeningQuantity($items) { return $this->apiRequest('item/UpdateOpeningQuantityJob', array('items' => $items)); }
    public function jobQuery($guid) { return $this->apiRequest('job/query', array('guid' => $guid));}
    public function jobResult($guid) { return $this->apiRequest('job/result', array('guid' => $guid)); }

    const JOB_STATUS_FINISHED = 2;

    public function extractJobGuid($response)
    {
        if (!is_object($response) || empty($response->Success)) {
            return null;
        }
        $result = $response->Result ?? null;
        $fields = is_object($result) ? array_change_key_case((array) $result) : [];
        $top = array_change_key_case((array) $response);
        $candidates = [
            $result, $fields['jobguid'] ?? null, $fields['guid'] ?? null,
            $top['jobguid'] ?? null, $top['guid'] ?? null,
            $fields['jobid'] ?? null, $fields['id'] ?? null,
        ];
        foreach ($candidates as $value) {
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value !== '0' && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $value)) {
                return $value;
            }
        }
        return null;
    }

    public function extractJobStatus($response)
    {
        if (!is_object($response) || empty($response->Success) || !isset($response->Result)) {
            return null;
        }

        $result = $response->Result;

        if (is_numeric($result)) {
            return (int) $result;
        }

        $status = $result->Status ?? $result->status ?? null;
        if (is_numeric($status)) {
            return (int) $status;
        }

        return null;
    }

    public function extractJobPercent($response)
    {
        if (!is_object($response) || empty($response->Success) || !isset($response->Result) || !is_object($response->Result)) {
            return null;
        }

        foreach (array('Percent', 'PercentComplete', 'Progress', 'ProgressPercent') as $key) {
            if (isset($response->Result->$key) && is_numeric($response->Result->$key)) {
                return (int) $response->Result->$key;
            }
        }

        return null;
    }

    public function waitForJob($guid, $maxWaitSeconds = 100, $pollIntervalSeconds = 2)
    {
        $failure = function ($message) {
            return (object) array(
                'Success' => false,
                'ErrorCode' => 'JOB_WAIT_FAILED',
                'ErrorMessage' => $message,
            );
        };

        if (empty($guid)) {
            return $failure('Hesabfa did not return a job GUID to poll.');
        }

        if (function_exists('wc_set_time_limit')) {
            wc_set_time_limit(max(30, $maxWaitSeconds + 30));
        }

        $elapsed = 0;
        while ($elapsed <= $maxWaitSeconds) {
            $queryResponse = $this->jobQuery($guid);

            if (!is_object($queryResponse) || empty($queryResponse->Success)) {
                $errorMessage = is_object($queryResponse) ? (string) ($queryResponse->ErrorMessage ?? '') : (string) $queryResponse;
                return $failure("Cannot query job status. GUID: $guid. Error: $errorMessage");
            }

            $status = $this->extractJobStatus($queryResponse);

            if ($status === self::JOB_STATUS_FINISHED) {
                $resultResponse = $this->jobResult($guid);

                if (!is_object($resultResponse) || empty($resultResponse->Success)) {
                    $errorMessage = is_object($resultResponse) ? (string) ($resultResponse->ErrorMessage ?? '') : (string) $resultResponse;
                    return $failure("Job finished but job/result failed. GUID: $guid. Error: $errorMessage");
                }

                return $resultResponse;
            }

            sleep($pollIntervalSeconds);
            $elapsed += $pollIntervalSeconds;
        }

        return $failure("Timed out waiting for job to finish after {$maxWaitSeconds}s. GUID: $guid. The job may still complete on Hesabfa's side.");
    }
    public function saveWarehouseReceipt(hesabfa_WarehouseReceipt $receipt) {
        return $this->apiRequest('invoice/SaveWarehouseReceipt', array(
            'deleteOldReceipts' => true,
            'receipt' => $receipt,
        ));
    }
    public function getReceipts($number) {
        return $this->apiRequest('receipt/getReceipts', array(
            'type' => 1,
            'queryInfo' => array('filters' => array(array('Property' => 'Invoice.Number', 'Operator' => '=', 'Value' => (int)$number))),
        ));
    }
    public function deleteReceipt($number, $type = 1) {
        return $this->apiRequest('receipt/delete', array(
            'type' => $type,
            'number' => $number,
        ));
    }
    public function warehouseReceiptGetByIdList($idList) { return $this->apiRequest('warehouse/GetById', array('idList' => $idList,)); }
    public function getWarehouseReceipt($objectId) { return $this->apiRequest('warehouse/GetById', array('id' => $objectId,)); }

    public function settingSetChangeHook($url, $hookPassword, $index = null)
    {
        $data = array(
            'url' => $url,
            'hookPassword' => $hookPassword,
        );
        if ($index !== null) {
            $data['index'] = (int) $index;
        }
        return $this->apiRequest('setting/SetChangeHook', $data);
    }

    public function settingGetChangeHook() { return $this->apiRequest('setting/GetChangeHook'); }
    public function settingGetChanges($start = 0) { return $this->apiRequest('setting/GetChanges', array('start' => $start)); }
    public function settingGetAccounts() { return $this->apiRequest('setting/GetAccounts'); }
    public function settingGetBanks() { return $this->apiRequest('setting/getBanks'); }
    public function settingGetCashes() { return $this->apiRequest('setting/GetCashes'); }
	public function settingGetProjects() { return $this->apiRequest('setting/getProjects'); }
	public function settingGetSalesmen() { return $this->apiRequest('setting/getSalesmen'); }
	public function settingGetCurrency() { return $this->apiRequest('setting/getCurrency'); }
    public function settingGetFiscalYear() { return $this->apiRequest('setting/GetFiscalYear'); }
    public function settingGetWarehouses() { return $this->apiRequest('setting/GetWarehouses'); }
    public function settingGetPriceLists() { return $this->apiRequest('setting/getDefaultPriceList'); }
    public function fixClearTags() { return $this->apiRequest('fix/clearTag'); }
    public function settingGetSubscriptionInfo() { return $this->apiRequest('setting/getBusinessInfo'); }
    public function getLastChangeId($start = 1000000000) { return $this->apiRequest('setting/GetChanges', array('start' => $start,)); }

    public static function diagnosticCode($response): string
    {
        $code = $response->ErrorCode ?? null;
        if (empty($code) || !is_scalar($code) || !preg_match('/^[A-Z0-9_]{1,32}$/D', (string) $code)) {
            return 'INVALID_RESPONSE';
        }
        $wait = (int) ($response->RetryAfter ?? 0);
        return (string) $code . ($wait > 0 ? " (retry in $wait seconds)" : '');
    }

    public function initialChangeId(bool &$pending = false): ?int
    {
        $pending = false;
        $cursor = max(0, (int) get_option('hesabfa_initial_change_cursor', 0));
        if (!$cursor) {
            $latest = $this->getLatestChangeId();
            if ($latest !== null) {
                return $latest;
            }
        }
        $started = microtime(true);
        for ($page = 0; $page < 8; $page++) {
            $response = $this->settingGetChanges($cursor > 0 ? $cursor + 1 : 0);
            if (empty($response->Success)) {
                hesabfaLogService::writeLogStr("Cannot check the last change ID. GetChanges after $cursor: " . self::diagnosticCode($response));
                return null;
            }
            $result = $response->Result ?? null;
            $rows = $result->List ?? $result->Changes ?? $result->Items ?? $result;
            $next = self::extractChangeId($rows);
            if ($rows === array() && $next === null) {
                return $cursor;
            }
            if ($next === null || $next < $cursor) {
                hesabfaLogService::writeLogStr("Cannot check the last change ID. Invalid GetChanges result after $cursor.");
                return null;
            }
            if ($next === $cursor || !is_array($rows)) {
                return $next;
            }
            $cursor = $next;
            update_option('hesabfa_initial_change_cursor', $cursor, false);
            if (microtime(true) - $started > 15) {
                break;
            }
        }

        $pending = true;
        hesabfaLogService::writeLogStr("Initial change history scan pending after ID $cursor.");
        if (get_option('hesabfa_webhook_fallback_sync', 'yes') === 'yes' && !wp_next_scheduled(hesabfa_Webhook::CONTINUE_HOOK)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, hesabfa_Webhook::CONTINUE_HOOK);
        }
        return null;
    }

    public function getLatestChangeId(): ?int
    {
        foreach (array(1000000000, 1000000) as $start) {
            $response = $this->getLastChangeId($start);
            if (!is_object($response) || empty($response->Success)) {
                continue;
            }
            $result = $response->Result ?? null;
            $rows = $result->List ?? $result->Changes ?? $result->Items ?? $result;
            // Some GetChanges responses include the latest ID alongside an empty list.
            // The final row of a nonempty page could be followed by more changes.
            if (is_array($rows) && $rows) {
                break;
            }
            foreach ([$response, $result] as $container) {
                $last = $container->LastId ?? $container->LastChangeId ?? $container->LastChangeID ?? null;
                if (is_int($last) || is_string($last)) {
                    $id = filter_var($last, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                    if ($id !== false) {
                        return $id;
                    }
                }
            }
            if (is_array($rows)) {
                continue;
            }
            $id = self::extractChangeId($result);
            if ($id !== null && $id >= 0) {
                return $id;
            }
        }
        return null;
    }

    public static function extractChangeId($result): ?int
    {
        if (is_int($result) || is_string($result)) {
            $id = filter_var($result, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            return $id === false ? null : $id;
        }

        $best = null;
        $consider = function ($value) use (&$best) {
            if (is_string($value) || is_int($value)) {
                $id = self::extractChangeId($value);
                if ($id !== null && ($best === null || $id > $best)) {
                    $best = $id;
                }
            }
        };

        if (is_array($result)) {
            foreach ($result as $row) {
                $consider(is_object($row) ? ($row->Id ?? null) : $row);
            }
            return $best;
        }

        if (is_object($result)) {
            foreach (array('LastId', 'LastChangeId', 'LastChangeID', 'Id') as $prop) {
                if (isset($result->$prop)) {
                    $consider($result->$prop);
                }
            }
            foreach (array('List', 'Changes', 'Items') as $prop) {
                if (isset($result->$prop) && is_array($result->$prop)) {
                    $nested = self::extractChangeId($result->$prop);
                    $consider($nested);
                }
            }
        }

        return $best;
    }
    public function checkMobileAndNationalCode($nationalCode, $billingPhone) {
        return $this->apiRequest('inquiry/checkMobileAndNationalCode', array(
            'nationalCode' => $nationalCode,
            'mobile' => $billingPhone,
        ));
    }
    public function credit() { return $this->apiRequest('inquiry/credit'); }
}

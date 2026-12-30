<?php

if (!defined('ABSPATH')) {
    exit;
}

include_once(plugin_dir_path(__DIR__) . 'services/hesabfaItemService.php');
require_once dirname(__DIR__) . '/services/HesabfaProductSync.php';
include_once(plugin_dir_path(__DIR__) . 'services/hesabfaCustomerService.php');
include_once(plugin_dir_path(__DIR__) . 'services/HesabfaLogService.php');
include_once(plugin_dir_path(__DIR__) . 'services/HesabfaPerformanceMonitor.php');
include_once(plugin_dir_path(__DIR__) . 'partials/hesabfa-adaptaion-plugins.php');

final class HesabfaProductExportException extends RuntimeException
{
    public int $retryAfter = 0;
    public bool $canPollAgain = false;

    public static function throwApiError(string $context, $response): void
    {
        $error = new self(esc_html($context . ' ' . hesabfa_Api::errorText($response)));
        $error->retryAfter = (int) ($response->RetryAfter ?? 0);
        $error->canPollAgain = $error->retryAfter > 0 || ($response->ErrorCode ?? null) === 'NO_RESPONSE';
        throw $error;
    }
}

class hesabfa_Admin_Functions
{
    private static $hesabfaAdaptaionPlugins;
    private static $hesabfaValidation;
    private static $hesabfaApi;
    private static $performanceMonitor;

    const JOB_ITEM_THRESHOLD = 200;
    private const PRODUCT_JOB_PAGE = 500;

    private static $lastSaveUsedJob = false;

    public static function isSyncingFromHesabfaWebhook($id_product): bool
    {
        return HesabfaProductSync::isSaving((int) $id_product);
    }

    private static $importingFromHesabfa = false;

    public static function isImportingFromHesabfa(): bool
    {
        return self::$importingFromHesabfa;
    }

    function __construct() {
        self::$hesabfaAdaptaionPlugins ??= new Hesabfa_Adaptaion_Plugins();
        self::$hesabfaValidation ??= new hesabfa_Validation();
        self::$hesabfaApi ??= new hesabfa_Api();
        self::$performanceMonitor ??= new HesabfaPerformanceMonitor();
    }

    private function saveItems(array $items)
    {
        if (empty($items)) {
            self::$lastSaveUsedJob = false;

            return (object) [
                'Success' => true,
                'Result'  => [],
            ];
        }

        if (count($items) <= self::JOB_ITEM_THRESHOLD) {
            self::$lastSaveUsedJob = false;
            return self::$hesabfaApi->itemBatchSave($items);
        }

        return $this->saveViaJob(
            $items,
            fn($items) => self::$hesabfaApi->itemJobSave($items),
            'item'
        );
    }

    private function saveContacts(array $contacts)
    {
        if (empty($contacts)) {
            self::$lastSaveUsedJob = false;

            return (object) [
                'Success' => true,
                'Result'  => [],
            ];
        }

        if (count($contacts) <= self::JOB_ITEM_THRESHOLD) {
            self::$lastSaveUsedJob = false;
            return self::$hesabfaApi->contactBatchSave($contacts);
        }

        return $this->saveViaJob(
            $contacts,
            fn($contacts) => self::$hesabfaApi->contactJobSave($contacts),
            'contact'
        );
    }

    private function saveOpeningQuantity(array $items)
    {
        if (empty($items)) {
            self::$lastSaveUsedJob = false;

            return (object) [
                'Success' => true,
                'Result'  => [],
            ];
        }

        if (count($items) <= self::JOB_ITEM_THRESHOLD) {
            self::$lastSaveUsedJob = false;
            return self::$hesabfaApi->itemUpdateOpeningQuantity($items);
        }

        return $this->saveViaJob(
            $items,
            fn($items) => self::$hesabfaApi->itemJobUpdateOpeningQuantity($items),
            'opening quantity'
        );
    }

    private function saveViaJob(array $payload, callable $jobSaveFn, string $label)
    {
        self::$lastSaveUsedJob = true;

        $jobResponse = $jobSaveFn($payload);

        if (empty($jobResponse->Success)) {
            self::$lastSaveUsedJob = false;
            return $jobResponse;
        }

        self::$lastSaveUsedJob = true;

        $guid = self::$hesabfaApi->extractJobGuid($jobResponse);

        if (!$guid) {
            hesabfaLogService::log(array("Hesabfa Job: {$label} job save succeeded but no GUID was found in the response."));
            return (object) array(
                'Success' => false,
                'ErrorCode' => 'JOB_NO_GUID',
                'ErrorMessage' => "Hesabfa did not return a job GUID for the {$label} save.",
            );
        }

        hesabfaLogService::writeLogStr("Hesabfa Job: submitted {$label} job. GUID: $guid. Count: " . count($payload));

        $linkType = $label === 'item' ? 'item' : ($label === 'contact' ? 'contact' : '');
        if ($linkType !== '') {

            self::addPendingJob($guid, $linkType, count($payload));
        }

        $response = self::$hesabfaApi->waitForJob($guid);

        if (empty($response->Success)) {
            hesabfaLogService::log(array("Hesabfa Job: {$label} job did not complete. GUID: $guid. Error: " . (string)($response->ErrorMessage ?? '')));
            return $response;
        }

        hesabfaLogService::writeLogStr("Hesabfa Job: {$label} job finished. GUID: $guid.");

        $items = self::extractJobResultItems($response);
        if ($linkType !== '' && !empty($items)) {
            self::removePendingJob($guid);
        }

        return (object) array('Success' => true, 'Result' => $items);
    }

    const PENDING_JOBS_OPTION = 'hesabfa_pending_jobs';
    const PENDING_JOB_MAX_AGE = 3 * DAY_IN_SECONDS;

    private static function productExportAccount(): string
    {
        return hash('sha256', (string) get_option('hesabfa_account_api'));
    }

    private static function isProductExportForUser(array $job, int $user): bool
    {
        // Older exports already recorded their owner and batch, but had no account fingerprint.
        return ($job['type'] ?? '') === 'item'
            && ($job['user'] ?? null) === $user
            && ($job['batch'] ?? 0) > 0 && ($job['pages'] ?? 0) >= $job['batch']
            && ($job['expected'] ?? 0) > 0
            && (int) ($job['created'] ?? 0) >= time() - self::PENDING_JOB_MAX_AGE
            && (!isset($job['account']) || $job['account'] === self::productExportAccount());
    }

    public static function pendingProductExportGuids(): array
    {
        $guids = [];
        $user = get_current_user_id();
        foreach ((array) get_option(self::PENDING_JOBS_OPTION, []) as $guid => $job) {
            if (is_array($job) && self::isProductExportForUser($job, $user)) {
                $guids[] = (string) $guid;
            }
        }
        return $guids;
    }

    private static function productResultKey(int $user): string
    {
        return 'hesabfa_run_product_result_' . $user;
    }

    private static function addPendingJob(string $guid, string $type, int $expected, array $progress = []): void
    {
        $jobs = get_option(self::PENDING_JOBS_OPTION, array());
        $jobs = is_array($jobs) ? $jobs : array();
        $jobs[$guid] = array('type' => $type, 'expected' => $expected, 'created' => time()) + $progress;
        update_option(self::PENDING_JOBS_OPTION, $jobs, false);
    }

    private static function removePendingJob(string $guid): void
    {
        $jobs = get_option(self::PENDING_JOBS_OPTION, array());
        if (is_array($jobs) && isset($jobs[$guid])) {
            unset($jobs[$guid]);
            update_option(self::PENDING_JOBS_OPTION, $jobs, false);
        }
    }

    public function resolvePendingJobs(string $type = ''): string
    {
        $jobs = get_option(self::PENDING_JOBS_OPTION, array());
        if (!is_array($jobs) || empty($jobs)) {
            return '';
        }

        $running = array();
        foreach ($jobs as $guid => $job) {
            if (!is_array($job) || !in_array($job['type'] ?? null, ['item', 'contact'], true) || !is_numeric($job['expected'] ?? null)) {
                continue;
            }
            if ($type !== '' && ($job['type'] ?? '') !== $type) {
                continue;
            }
            if (isset($job['account']) && $job['account'] !== self::productExportAccount()) {
                continue;
            }

            $query = self::$hesabfaApi->jobQuery($guid);
            if (!empty($query->RetryAfter)) {
                return hesabfa_Api::errorText($query);
            }
            $status = self::$hesabfaApi->extractJobStatus($query);

            if ($status === hesabfa_Api::JOB_STATUS_FINISHED) {
                $result = self::$hesabfaApi->jobResult($guid);
                if (!empty($result->RetryAfter)) {
                    return hesabfa_Api::errorText($result);
                }
                if (!empty($result->Success)) {
                    $items = self::extractJobResultItems($result);
                    $linked = ($job['type'] ?? '') === 'contact' ? $this->linkContactCodes($items) : $this->linkItemCodes($items);
                    // Cron may finish a batch between two browser polls. Hand its result
                    // to the waiting tab once, without advertising it as a pending job.
                    if (isset($job['user']) && self::isProductExportForUser($job, (int) $job['user'])) {
                        set_transient(self::productResultKey((int) $job['user']), [
                            'guid' => (string) $guid, 'job' => $job, 'linked' => $linked,
                        ], 5 * MINUTE_IN_SECONDS);
                    }
                    hesabfaLogService::writeLogStr("Hesabfa Job: linked results of earlier {$job['type']} job $guid. Expected: {$job['expected']}, linked: $linked.");
                    self::removePendingJob($guid);
                    continue;
                }

                hesabfaLogService::log(array("Hesabfa Job: could not retrieve results for $guid. " . hesabfa_Api::errorText($result)));
            }

            if (time() - (int) ($job['created'] ?? 0) > self::PENDING_JOB_MAX_AGE) {
                hesabfaLogService::log(array("Hesabfa Job: gave up on {$job['type']} job $guid after 3 days without a result. Status: " . wp_json_encode($status)));
                self::removePendingJob($guid);
                continue;
            }

            $running[] = $guid;
        }

        if (empty($running)) {
            return '';
        }

        return sprintf(
            /* translators: %s: ID of the running export job. */
            __('Hesabfa is still processing a previous export (job %s). Please wait a few minutes and try again, so the same records are not sent twice.', 'hesabfa'),
            implode(', ', $running)
        );
    }

    public function isDateInFiscalYear($date)
    {
        $fiscalYear = self::$hesabfaApi->settingGetFiscalYear();

        if (is_object($fiscalYear)) {
            if ($fiscalYear->Success && is_string($fiscalYear->Result->StartDate ?? null)
                && is_string($fiscalYear->Result->EndDate ?? null) && is_string($date)) {
                $fiscalYearStartTimeStamp = strtotime($fiscalYear->Result->StartDate);
                $fiscalYearEndTimeStamp = strtotime($fiscalYear->Result->EndDate);
                $dateTimeStamp = strtotime($date);

                if ($dateTimeStamp === false || $fiscalYearStartTimeStamp === false || $fiscalYearEndTimeStamp === false) {
                    return false;
                }
                if ($dateTimeStamp >= $fiscalYearStartTimeStamp && $dateTimeStamp <= $fiscalYearEndTimeStamp) {
                    return 1;
                } else {
                    return 0;
                }
            } else {
                hesabfaLogService::log(array("Cannot get FiscalDate. Error Code: $fiscalYear->ErrorCode. Error Message: $fiscalYear->ErrorMessage"));
                return false;
            }
        }
        hesabfaLogService::log(array("Cannot connect to Hesabfa for get FiscalDate."));
        return false;
    }
    public function getProductVariations($id_product)
    {
        if (!isset($id_product)) {
            return false;
        }
        $product = wc_get_product($id_product);

        if (!$product) return false;
        if ($product->is_type('variable')) {
            $children = $product->get_children();
            $variations = array();
            foreach ($children as $value) {
                $product_variatons = new WC_Product_Variation($value);
                if ($product_variatons->exists()) {
                    $variations[] = $product_variatons;
                }
            }
            return $variations;
        }
        return false;
    }

    private function buildItemsFromProductIds(array $id_product_array): array
    {
        $items = [];

        $processed = 0;
        $flushEvery = (int) apply_filters(
            'hesabfa_export_products_cache_flush_every',
            100
        );
        $flushEvery = max(1, $flushEvery);

        $seen = [];
        foreach ($id_product_array as $id_product) {
            if (isset($seen[$id_product])) continue;
            $seen[$id_product] = true;

            $product = wc_get_product($id_product);

            if (!$product) {
                continue;
            }

            if ($product->get_status() === 'draft') {
                continue;
            }

            if ($product->is_type('variation')) {
                $parent = wc_get_product($product->get_parent_id());
                if ($parent) {
                    $items[] = hesabfaItemService::mapProductVariation(
                        $parent,
                        $product,
                        $parent->get_id()
                    );
                }
                continue;
            }

            $items[] = hesabfaItemService::mapProduct(
                $product,
                $id_product
            );

            $variations = $product->is_type('variable') ? $this->getProductVariations($id_product) : [];

            if ($variations) {
                foreach ($variations as $variation) {
                    if (isset($seen[$variation->get_id()])) continue;
                    $seen[$variation->get_id()] = true;
                    $items[] =
                        hesabfaItemService::mapProductVariation(
                            $product,
                            $variation,
                            $id_product
                        );
                }
            }

            $processed++;

            if ($processed % $flushEvery === 0) {
                if (function_exists('gc_collect_cycles')) {
                    gc_collect_cycles();
                }
            }
        }

        return $this->matchExistingHesabfaItems($items);
    }

    private function linkItemCodes($resultItems): int
    {
        if (empty($resultItems) || !is_array($resultItems)) {
            return 0;
        }

        $linked = 0;

        foreach ($resultItems as $item) {

            if (!is_object($item)) {
                continue;
            }

            $code = trim((string) ($item->Code ?? ($item->code ?? '')));

            if ($code === '') {
                continue;
            }

            $metaId = self::resolveItemMetaId($item);

            if (!$metaId) {
                hesabfaLogService::writeLogStr("Link item: Hesabfa item $code has no usable Tag/ProductCode, not linked.");
                continue;
            }

            if (self::linkItemCode($metaId, $code, 'save result')) {
                $linked++;
            }
        }

        return $linked;
    }

    private static function linkItemCode(int $postId, string $code, string $context): bool
    {
        $postType = get_post_type($postId);
        if ($postType !== 'product' && $postType !== 'product_variation') {
            hesabfaLogService::writeLogStr("Link item ($context): post $postId is not a product (type: " . wp_json_encode($postType) . "), code $code not linked.");
            return false;
        }

        $current = (string) get_post_meta($postId, 'hesabfaItemCode', true);
        if ($current !== '' && !hesabfa_Api::codesMatch($current, $code)) {
            hesabfaLogService::log(array("Link item ($context): product $postId is already linked to Hesabfa code $current, refusing to overwrite it with $code."));
            return false;
        }

        $others = self::findPostIdsByItemCode($code, array($postId));
        if (!empty($others)) {
            hesabfaLogService::log(array("Link item ($context): Hesabfa code $code is already linked to product(s) " . implode(',', $others) . ", not linking it to $postId as well."));
            return false;
        }

        if ($current !== $code) {
            update_post_meta($postId, 'hesabfaItemCode', sanitize_text_field($code));
        }

        return true;
    }

    public static function findPostIdsByItemCode($code, array $excludeIds = array()): array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return array();
        }

        global $wpdb;
        $variants = hesabfa_Api::codeVariants($code);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check every code variant against current links before assigning an item, including trashed products.
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = 'hesabfaItemCode' AND pm.meta_value IN (" . implode(',', array_fill(0, count($variants), '%s')) . ")
               AND p.post_type IN ('product', 'product_variation')",
            $variants
        )));

        return array_values(array_diff($ids, array_map('intval', $excludeIds)));
    }

    private static function findPostIdByItemCode($code): int
    {
        $ids = self::findPostIdsByItemCode($code);
        return $ids ? (int) $ids[0] : 0;
    }

    private static function resolveItemMetaId($item): int
    {

        $tag = $item->Tag ?? ($item->tag ?? null);

        if (!empty($tag) && is_string($tag)) {
            $tagData = json_decode($tag, true);

            if (is_array($tagData) && !empty($tagData['id_product'])) {
                $productId = (int) $tagData['id_product'];
                $attributeId = (int) ($tagData['id_attribute'] ?? 0);

                return $attributeId > 0 ? $attributeId : $productId;
            }
        }

        if (isset($item->ProductCode) && is_numeric($item->ProductCode) && (int) $item->ProductCode > 0) {
            $postType = get_post_type((int) $item->ProductCode);
            if ($postType === 'product' || $postType === 'product_variation') {
                return (int) $item->ProductCode;
            }
        }

        return 0;
    }

    private static function itemTagPostId($item): int
    {
        $tag = is_object($item) ? ($item->Tag ?? null) : null;
        if (empty($tag) || !is_string($tag)) {
            return 0;
        }
        $tagData = json_decode($tag, true);
        if (!is_array($tagData) || empty($tagData['id_product'])) {
            return 0;
        }
        $attributeId = (int) ($tagData['id_attribute'] ?? 0);
        return $attributeId > 0 ? $attributeId : (int) $tagData['id_product'];
    }

    private function findExistingItems(string $property, array $values): array
    {
        $matches = [];
        $limit = 1000;
        foreach (array_chunk(array_unique($values), 100) as $chunk) {
            $response = self::$hesabfaApi->itemGetItems([
                'Take' => $limit,
                'Filters' => [['Property' => $property, 'Operator' => 'in', 'Value' => $chunk]],
            ]);
            if (empty($response->Success)) {
                HesabfaProductExportException::throwApiError("Cannot verify existing items by $property.", $response);
            }
            $rows = $response->Result->List;
            $received = count($rows);
            if (property_exists($response->Result, 'FilteredCount')) {
                $value = $response->Result->FilteredCount;
                $filtered = is_int($value) || is_string($value)
                    ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
                    : false;
                if ($filtered === false) {
                    throw new HesabfaProductExportException(esc_html("Invalid FilteredCount for $property. Export stopped before saving."));
                }
                if ($filtered !== $received) {
                    throw new HesabfaProductExportException(esc_html("Incomplete Hesabfa results for $property. FilteredCount: $filtered. Received: $received. Export stopped before saving."));
                }
            } elseif ($received >= $limit) {
                throw new HesabfaProductExportException(esc_html("Cannot verify all $property results. Received $received rows without FilteredCount. Export stopped before saving."));
            }
            foreach ($rows as $row) {
                if (!is_object($row) || ($property === 'Barcode' && !is_scalar($row->Barcode ?? null))) {
                    throw new HesabfaProductExportException(esc_html("Invalid Hesabfa results for $property. Export stopped before saving."));
                }
                $key = $property === 'ProductCode' ? self::itemTagPostId($row) : trim((string) $row->Barcode);
                if ($key !== 0 && $key !== '') {
                    $matches[$key][] = $row;
                }
            }
        }
        return $matches;
    }

    private function matchExistingHesabfaItems(array $items): array
    {
        $new = array();
        foreach ($items as $index => $item) {
            if (is_object($item) && trim((string) ($item->Code ?? '')) === '') {
                $new[$index] = $item;
            }
        }
        if (empty($new)) {
            return $items;
        }

        $postIds = array();
        $barcodes = array();
        foreach ($new as $index => $item) {
            $postId = self::itemTagPostId($item);
            if ($postId > 0) {
                $postIds[$index] = (string) $postId;
            }
            $barcode = trim((string) ($item->Barcode ?? ''));
            if ($barcode !== '') {
                $barcodes[$index] = $barcode;
            }
        }

        $byPost = $this->findExistingItems('ProductCode', $postIds);
        foreach ($postIds as $index => $postId) {
            if (count($byPost[$postId] ?? []) === 1) {
                unset($barcodes[$index]);
            }
        }
        $byBarcode = $this->findExistingItems('Barcode', $barcodes);

        $claimed = array();
        foreach ($new as $index => $item) {
            $postId = (int) ($postIds[$index] ?? 0);
            $match = null;
            $how = '';

            if ($postId > 0 && count($byPost[$postId] ?? array()) === 1) {
                $match = $byPost[$postId][0];
                $how = 'its Tag';
            } elseif (isset($barcodes[$index]) && count($byBarcode[$barcodes[$index]] ?? array()) === 1) {
                $match = $byBarcode[$barcodes[$index]][0];
                $how = 'barcode ' . $barcodes[$index];
            } elseif (isset($barcodes[$index]) && count($byBarcode[$barcodes[$index]] ?? array()) > 1) {
                hesabfaLogService::writeLogStr("Match existing items: several Hesabfa items have barcode {$barcodes[$index]}, product $postId is saved as a new item.");
            }

            if (!$match || empty($match->Code)) {
                continue;
            }

            $code = (string) $match->Code;
            $key = hesabfa_Api::normalizeCode($code);
            $matchTagPost = self::itemTagPostId($match);
            if ($matchTagPost > 0 && $matchTagPost !== $postId) {
                hesabfaLogService::writeLogStr("Match existing items: Hesabfa item $code (found by $how) was made from store product $matchTagPost, not $postId; product $postId is saved as a new item.");
                continue;
            }
            if (isset($claimed[$key]) || !empty(self::findPostIdsByItemCode($code, array($postId)))) {
                hesabfaLogService::writeLogStr("Match existing items: Hesabfa item $code (found by $how) is already linked to another product, product $postId is saved as a new item.");
                continue;
            }

            $claimed[$key] = true;
            $items[$index]->Code = $code;
            hesabfaLogService::writeLogStr("Match existing items: product $postId matched existing Hesabfa item $code by $how, updating it instead of creating a duplicate.");
        }

        return $items;
    }

    public function setItems($id_product_array)
    {
        if (
            !is_array($id_product_array) ||
            empty($id_product_array)
        ) {
            return false;
        }

        self::$performanceMonitor->start(
            'Item Save',
            ['requested' => count($id_product_array)]
        );

        try {

            $items = $this->buildItemsFromProductIds($id_product_array);

            if (empty($items)) {
                return false;
            }

            $response = $this->saveItems($items);

            if (
                !empty($response->Success) &&
                !empty($response->Result) && is_array($response->Result)
            ) {
                $this->linkItemCodes($response->Result);

                return $response->Result;
            }

            return false;

        } catch (Throwable $e) {

            hesabfaLogService::log([
                $e->getMessage()
            ]);

            return false;

        } finally {

            self::$performanceMonitor->end(
                'Item Save',
                [
                    'count' =>
                        isset($items) ? count($items) : 0,

                    'usedJob' =>
                        self::lastSaveUsedJob(),
                ]
            );
        }
    }

    private function startProductExportJob(array $items, hesabfa_Response $response): hesabfa_Response
    {
        $job = self::$hesabfaApi->itemJobSave($items);
        if (empty($job->Success)) {
            HesabfaProductExportException::throwApiError('Hesabfa item export job submission failed.', $job);
        }

        $guid = self::$hesabfaApi->extractJobGuid($job);
        if (!$guid) {
            throw new HesabfaProductExportException(
                'Hesabfa accepted item/savejob without a usable job GUID. Check the exported items in Hesabfa before resubmitting.'
            );
        }

        self::$lastSaveUsedJob = true;
        self::addPendingJob($guid, 'item', count($items), [
            'batch' => $response->Batch, 'pages' => $response->TotalBatch, 'user' => get_current_user_id(),
            'total' => $response->Total, 'updated' => $response->UpdateCount, 'account' => self::productExportAccount(),
        ]);
        hesabfaLogService::writeLogStr("Hesabfa Job: submitted item export job. GUID: {$guid}. Count: " . count($items));

        $response->Success = true;
        $response->UseJobMethod = true;
        $response->JobGuid = $guid;
        $response->JobPending = true;
        $response->JobItemCount = count($items);
        return $response;
    }

    private static function extractJobResultItems($resultResponse): array
    {
        if (!is_object($resultResponse) || !isset($resultResponse->Result)) {
            return [];
        }

        $result = $resultResponse->Result;

        for ($depth = 0; $depth < 4; $depth++) {
            if (is_string($result)) {
                $decoded = json_decode($result);
                if ($decoded === null) {
                    return [];
                }
                $result = $decoded;
                continue;
            }

            if (is_array($result)) {
                return array_values(array_filter($result, 'is_object'));
            }

            if (is_object($result)) {
                $next = null;
                foreach (['Items', 'List', 'Result', 'Data'] as $key) {
                    if (isset($result->$key)) {
                        $next = $result->$key;
                        break;
                    }
                }
                if ($next === null) {
                    return [];
                }
                $result = $next;
                continue;
            }

            return [];
        }

        return [];
    }

    public function checkProductExportJob($guid, $total, $updateCount, $expectedCount = 0): hesabfa_Response
    {
        $guid = trim((string) $guid);
        $response = new hesabfa_Response(false, '', true, '', (int) $updateCount, 1, (int) $total, 1);
        if ($guid === '') {
            $response->Message = 'Missing Hesabfa job GUID.';
            return $response;
        }

        try {
            $user = get_current_user_id();
            $job = get_option(self::PENDING_JOBS_OPTION, [])[$guid] ?? null;
            $linked = null;
            if ($job === null) {
                $key = self::productResultKey($user);
                $result = get_transient($key);
                if (($result['guid'] ?? '') === $guid && is_array($result['job'] ?? null)
                    && self::isProductExportForUser($result['job'], $user) && delete_transient($key)) {
                    $job = $result['job'];
                    $linked = (int) $result['linked'];
                }
            }
            if (!is_array($job) || !self::isProductExportForUser($job, $user)) {
                // A stale tab has nothing to poll. Do not query Hesabfa or report an export outcome.
                $response->JobInactive = true;
                $response->Success = true;
                $response->UpdateCount = 0;
                return $response;
            }
            $expectedCount = (int) $job['expected'];
            $response->Batch = (int) $job['batch'];
            $response->TotalBatch = (int) $job['pages'];
            $response->Total = (int) ($job['total'] ?? $total);
            $response->UpdateCount = (int) ($job['updated'] ?? $updateCount);

            if ($linked === null) {
                $query = self::$hesabfaApi->jobQuery($guid);
                if (empty($query->Success)) {
                    HesabfaProductExportException::throwApiError('Cannot query item export job.', $query);
                }

                $status = self::$hesabfaApi->extractJobStatus($query);
                if ($status === null) {
                    throw new HesabfaProductExportException('Hesabfa did not return the item export status.');
                }
                if ($status !== hesabfa_Api::JOB_STATUS_FINISHED) {
                    $response->Success = true;
                    $response->JobGuid = $guid;
                    $response->JobPending = true;
                    $response->JobItemCount = $expectedCount;
                    $response->JobPercent = (int) self::$hesabfaApi->extractJobPercent($query);
                    return $response;
                }

                $result = self::$hesabfaApi->jobResult($guid);
                if (empty($result->Success)) {
                    HesabfaProductExportException::throwApiError('Cannot retrieve item export results.', $result);
                }

                $linked = $this->linkItemCodes(self::extractJobResultItems($result));
                self::removePendingJob($guid);
                hesabfaLogService::writeLogStr("Hesabfa Job: item export job finished. GUID: {$guid}. Expected: {$expectedCount}. Linked: {$linked}.");
            }
            $response->UpdateCount += $linked;
            if ($linked < $expectedCount) {
                $response->Message = sprintf(
                    /* translators: 1: Number of products linked, 2: Number of products exported. */
                    __('Hesabfa finished the export, but only %1$d of %2$d products could be linked. Check the plugin log before exporting again.', 'hesabfa'),
                    $linked, $expectedCount
                );
                hesabfaLogService::log([$response->Message]);
                return $response;
            }
            $response->Success = true;
        } catch (HesabfaProductExportException $e) {
            $response->JobGuid = $guid;
            $response->JobPending = $e->canPollAgain;
            $response->RetryAfter = $e->retryAfter;
            $response->Message = $e->getMessage();
            hesabfaLogService::log(["Hesabfa Job $guid: " . $response->Message]);
        } catch (Throwable $e) {
            hesabfaLogService::exception('Item export results', $e);
            $response->Message = 'Cannot process the export results. Check the plugin log before exporting again.';
        }
        return $response;
    }

    public function setContact($id_customer, $type = 'first', $id_order = '', $additionalFields = array(), $userInputHesabfaCode = 0)
    {
        self::$performanceMonitor->start('Contact Save');

        try {
            $id_customer = (int) $id_customer;
            $order = $id_order ? wc_get_order($id_order) : null;

            if ($id_customer === 0 && !$order) {
                return false;
            }

            $code = $id_customer > 0 ? (string) get_user_meta($id_customer, 'hesabfaContactCode', true) : '';

            $userInputHesabfaCode = trim((string) $userInputHesabfaCode);
            if ($id_customer > 0 && $userInputHesabfaCode !== '' && $userInputHesabfaCode !== '0' && !hesabfa_Api::codesMatch($userInputHesabfaCode, $code)) {
                $checked = $this->checkContactCodeForUser($userInputHesabfaCode, $id_customer);
                if ($checked === '') {

                    return $code !== '' ? $code : false;
                }
                $code = $checked;
            }

            $phone = '';
            $email = '';
            $name = '';
            if ($id_customer > 0) {
                $customer = new WC_Customer($id_customer);
                $phone = $customer->get_billing_phone();
                $email = $customer->get_email();
                $name = trim($customer->get_first_name() . ' ' . $customer->get_last_name());
            }
            if ($order) {
                $phone = $phone ?: $order->get_billing_phone();
                $email = $email ?: $order->get_billing_email();
                $name = $name ?: trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            }
            $extraPhone = $order ? (string) $order->get_meta('_billing_hesabfa_phone') : '';

            if ($code === '') {

                $found = self::getContactCodeByPhoneOrEmail($phone, $email, $extraPhone, $name);
                if ($found === null) {
                    hesabfaLogService::log(array("Cannot add contact: Hesabfa could not be searched for an existing contact (customer ID: $id_customer, order: $id_order). Not creating one now to avoid a duplicate."));
                    return false;
                }
                if ($found !== false) {
                    $code = $found;
                    hesabfaLogService::writeLogStr("Contact: customer $id_customer / order $id_order matched existing Hesabfa contact $code.");
                }
            }

            $response = $this->saveContactWithCode($code, $id_customer, $type, $id_order, $additionalFields);

            if (empty($response->Success) && $code !== '' && $id_customer > 0 && (int) ($response->ErrorCode ?? 0) === 112
                && hesabfa_Api::codesMatch($code, (string) get_user_meta($id_customer, 'hesabfaContactCode', true))) {

                hesabfaLogService::log(array("Contact $code of customer $id_customer no longer exists in Hesabfa, removing the link and saving the customer again."));
                delete_user_meta($id_customer, 'hesabfaContactCode');
                $found = self::getContactCodeByPhoneOrEmail($phone, $email, $extraPhone, $name);
                if ($found === null) {
                    return false;
                }
                $code = $found === false ? '' : $found;
                $response = $this->saveContactWithCode($code, $id_customer, $type, $id_order, $additionalFields);
            }

            if (empty($response->Success) || !is_scalar($response->Result->Code ?? null) || empty($response->Result->Code)) {
                hesabfaLogService::log(array("Cannot add/update contact. Error Code: " . (string) ($response->ErrorCode ?? '') . ". Error Message: " . (string) ($response->ErrorMessage ?? '') . ". Customer ID: " . ($id_customer ?: "Guest (order $id_order)")));
                return false;
            }

            $savedCode = (string) $response->Result->Code;
            if ($id_customer > 0 && (string) get_user_meta($id_customer, 'hesabfaContactCode', true) !== $savedCode) {
                update_user_meta($id_customer, 'hesabfaContactCode', $savedCode);
            }

            return $savedCode;
        } catch (\Throwable $e) {
            hesabfaLogService::log(array("Cannot add/update contact. " . $e->getMessage()));
            return false;
        } finally {
            self::$performanceMonitor->end('Contact Save');
        }
    }

    private function saveContactWithCode($code, $id_customer, $type, $id_order, $additionalFields)
    {
        $hesabfaCustomer = hesabfaCustomerService::mapCustomer($code, $id_customer, $type, $id_order, $additionalFields);
        return self::$hesabfaApi->contactSave($hesabfaCustomer);
    }

    public function checkContactCodeForUser(string $code, int $userId): string
    {
        $response = self::$hesabfaApi->contactGet($code);
        if (empty($response->Success) || !is_scalar($response->Result->Code ?? null) || empty($response->Result->Code)) {
            hesabfaLogService::log(array("Contact code $code typed for user $userId was not found in Hesabfa; the link was not changed. " . hesabfa_Api::errorText($response)));
            return '';
        }

        $hesabfaCode = (string) $response->Result->Code;
        $others = self::findUserIdsByContactCode($hesabfaCode, array($userId));
        if (!empty($others)) {
            hesabfaLogService::log(array("Contact code $hesabfaCode typed for user $userId is already linked to user(s) " . implode(',', $others) . "; the link was not changed."));
            return '';
        }

        return $hesabfaCode;
    }

    public static function findUserIdsByContactCode($code, array $excludeIds = array()): array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return array();
        }
        global $wpdb;
        $variants = hesabfa_Api::codeVariants($code);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read all contact code variants across the network before assigning a customer link.
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'hesabfaContactCode' AND meta_value IN (" . implode(',', array_fill(0, count($variants), '%s')) . ")",
            $variants
        )));
        return array_values(array_diff($ids, array_map('intval', $excludeIds)));
    }

    public static function getContactCodeByPhoneOrEmail($phone, $email, $hesabfaBillingPhone = 0, $name = '')
    {
        $phone = hesabfa_Validation::canonicalPhone($phone);
        $extraPhone = hesabfa_Validation::canonicalPhone((string) $hesabfaBillingPhone);
        $email = strtolower(trim((string) $email));
        $phones = array_values(array_unique(array_filter(array($phone, $extraPhone), 'strlen')));

        if ($email === '' && empty($phones)) return false;

        self::$hesabfaApi ??= new hesabfa_Api();
        $response = self::$hesabfaApi->contactGetByPhoneOrEmail($phone, $email, $extraPhone !== '' ? $extraPhone : 0);

        if (!is_object($response) || empty($response->Success)) {
            hesabfaLogService::log(array("Cannot get Contact list. " . hesabfa_Api::errorText($response)));
            return null;
        }

        $best = null;
        $bestScore = 0;
        $ambiguous = false;
        foreach ((array) ($response->Result->List ?? array()) as $contact) {
            if (!is_object($contact)) continue;
            $code = trim((string) ($contact->Code ?? ''));
            if ($code === '' || ltrim($code, '0') === '') continue;

            $score = self::contactMatchScore($contact, $phones, $email, $name);
            if ($score > $bestScore) {
                $best = $code;
                $bestScore = $score;
                $ambiguous = false;
            } elseif ($score > 0 && $score === $bestScore) {
                $ambiguous = true;
            }
        }

        if ($best !== null && $ambiguous) {
            hesabfaLogService::writeLogStr("Contact lookup: several Hesabfa contacts match equally (phone: $phone, email: $email); using $best.");
        }

        return $best ?? false;
    }

    private static function contactMatchScore($contact, array $phones, string $email, string $name): int
    {
        $contactPhones = array_values(array_filter(array(
            hesabfa_Validation::canonicalPhone($contact->Mobile ?? ''),
            hesabfa_Validation::canonicalPhone($contact->Phone ?? ''),
        ), 'strlen'));
        $contactEmail = strtolower(trim((string) ($contact->Email ?? '')));

        $phoneKnown = !empty($phones) && !empty($contactPhones);
        $emailKnown = $email !== '' && $contactEmail !== '';
        $phoneMatch = $phoneKnown && count(array_intersect($phones, $contactPhones)) > 0;
        $emailMatch = $emailKnown && $contactEmail === $email;

        if ($phoneMatch && $emailMatch) return 4;
        if ($phoneMatch && !$emailKnown) return 3;
        if ($emailMatch && !$phoneKnown) return 3;

        if ($phoneMatch || $emailMatch) {
            $normalize = function ($s) {
                $s = preg_replace('/\s+/u', ' ', trim((string) $s));
                return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
            };
            $contactName = $normalize(($contact->Name ?? '') !== '' ? $contact->Name : trim(($contact->FirstName ?? '') . ' ' . ($contact->LastName ?? '')));
            if ($name !== '' && $contactName !== '' && $normalize($name) === $contactName) {
                return 2;
            }
        }

        return 0;
    }

    public function setOrder($id_order, $orderType = 0, $reference = null, $orderItems = [], $type = 'submit')
    {
        self::$performanceMonitor->start('Invoice Save', ['orderId' => $id_order]);

        try {
            if (!$id_order)
                return false;

            hesabfaLogService::writeLogStr("Set Order. id_order: $id_order");

            $lock = self::acquireLock('order_' . (int) $id_order, 20);
            if ($lock === false) {
                hesabfaLogService::log(["Set Order: another save of order $id_order is still running, skipped to avoid a duplicate invoice."]);
                return false;
            }

            self::refreshOrderCache((int) $id_order);
            $order = wc_get_order($id_order);
            if (!$order)
                return false;

            $orderCode = $order->get_meta('orderhesabfaOrderCode', true);
            $returnOrderCode = $order->get_meta('returnOrderhesabfaOrderCode', true);

            // Resolve the reference from the refreshed order while holding the save lock.
            $orderId = (int) $order->get_id();
            $reference = (string) $orderId;
            if ($orderType === 2) {
                $reference = is_scalar($orderCode) ? trim((string) $orderCode) : '';
                if ($reference === '' || $reference === '0') {
                    hesabfaLogService::writeLogStr("Cannot save return for order $orderId: missing original Hesabfa invoice number.");
                    return false;
                }
            }

            $number = $orderType === 2 ? $returnOrderCode : $orderCode;

            if (!$number && get_option('hesabfa_invoice_check_by_reference', 'no') === 'yes') {
                $existingNumber = $this->findInvoiceNumberByReference($reference, $orderType, $orderId);
                if ($existingNumber === '' && $orderType === 2 && $reference !== (string) $orderId) {
                    // Older returns used the WooCommerce ID. Only recover one tagged for this order.
                    $existingNumber = $this->findInvoiceNumberByReference((string) $orderId, $orderType, $orderId, true);
                }
                if ($existingNumber === null) {
                    hesabfaLogService::log(["Set Order: cannot check Hesabfa for an existing invoice of order $id_order, not saving it now to avoid a duplicate."]);
                    return false;
                }
                if ($existingNumber !== '') {
                    $number = $existingNumber;
                    hesabfaLogService::writeLogStr("Duplicate check: order $id_order already has invoice $existingNumber in Hesabfa (by reference), updating it instead of creating a new one.");
                }
            }

            $additionalFields = $this->getOrderAdditionalFields($order, $id_order);

            if (self::$hesabfaAdaptaionPlugins->isDokanActive()) {
                $dokanOption = get_option('hesabfa_invoice_dokan', 0);
                $orderCreatedVia = $order->get_created_via();

                if (
                    ($dokanOption == 1 && $orderCreatedVia !== 'checkout') ||
                    ($dokanOption == 2 && $orderCreatedVia === 'checkout')
                ) {
                    return false;
                }
            }

            if (
                in_array(
                    get_option('hesabfa_invoice_save_for_one_person_in_hesabfa'),
                    [1, 'yes'],
                    true
                )
            ) {
                $contactCode = get_option(
                    'hesabfa_invoice_save_for_one_person_in_hesabfa_code'
                );

                hesabfaLogService::log([
                    "Fixed Contact Code for All Invoices. Code: " . $contactCode
                ]);
            } else {
                $contactType = get_option('hesabfa_contact_address_status') == 3
                    ? 'shipping'
                    : 'billing';

                $contactCode = $this->setContact(
                    $order->get_customer_id(),
                    $contactType,
                    $id_order,
                    $additionalFields
                );
            }

            if (!$contactCode) {
                hesabfaLogService::log(["Cannot save invoice of order $id_order: the customer could not be saved or linked in Hesabfa (see the contact error above). The invoice was not sent."]);
                return false;
            }

            $missing = $this->ensureOrderItemsLinked($order);
            if (!empty($missing)) {
                hesabfaLogService::log(["Cannot save invoice of order $id_order: these lines have no linked Hesabfa item: " . implode('; ', $missing) . ". The invoice was not sent."]);
                return false;
            }

            $created = $order->get_date_created();
            if ($orderType !== 2 && !$created) {
                hesabfaLogService::writeLogStr("Order $id_order has no creation date.");
                return false;
            }
            $date = $orderType === 2 ? current_time('mysql') : $created->date('Y-m-d H:i:s');

            if (
                self::$hesabfaAdaptaionPlugins->isPersianWoocommerceActive() &&
                self::$hesabfaValidation->checkDateFormat($date) === 'Jalali'
            ) {
                $date = self::$hesabfaValidation->jalali_to_gregorian($date);
            }

            $note = $order->get_customer_note();

            foreach ($order->get_items('shipping') as $shippingItem) {
                $note .= "\n" .
                    __('Shipping method', 'hesabfa') .
                    ': ' .
                    $shippingItem->get_name();
            }

            $invoice = new hesabfa_Invoice();
            $invoice->InvoiceItems = [];

            $invoice->Number = $number ?? '';
            $invoice->InvoiceType = $orderType;
            $invoice->ContactCode = $contactCode;
            $invoice->Date = $date;
            $invoice->DueDate = $date;
            $invoice->Reference = $reference;
            $invoice->Status = 2;
            $invoice->Tag = wp_json_encode(['id_order' => $id_order]);
            if ($orderType === 2) {
                /* translators: %s: Original invoice number. */
                $note = trim($note . "\n" . sprintf(__('Return of invoice %s', 'hesabfa'), $reference));
            }
            $invoice->Note = $note;
            $invoice->Freight = 0;

            $itemNotesByCode = [];
            $this->addOrderInvoiceItems($invoice, $order, $itemNotesByCode);

            $freightOption = get_option('hesabfa_invoice_freight');
            $this->setInvoiceFreight($invoice, $order, $freightOption);

            if ($contactCode) {
                $contactInfo = self::$hesabfaApi->contactGet($contactCode);

                if ($contactInfo->Success) {
                    $invoice->ContactTitle = $contactInfo->Result->Name ?? '';
                }
            }

            if (get_option('hesabfa_invoice_draft_save_in_hesabfa', 'no') !== 'no') {
                $invoice->Status = 0;
            }

            $invoiceProject = get_option('hesabfa_invoice_project', -1);
            $invoiceSalesman = get_option('hesabfa_invoice_salesman', -1);
            $invoiceSalesmanPercentage = get_option(
                'hesabfa_invoice_salesman_percentage',
                0
            );

            if ($invoiceProject != -1)
                $invoice->Project = $invoiceProject;

            if ($invoiceSalesman != -1)
                $invoice->SalesmanCode = $invoiceSalesman;

            if ($invoiceSalesmanPercentage) {
                $invoice->SalesmanPercent =
                    self::$hesabfaValidation->convertPersianDigitsToEnglish(
                        $invoiceSalesmanPercentage
                    );
            }

            $response = self::$hesabfaApi->invoiceSave($invoice, '');

            if ($response->Success && (!is_scalar($response->Result->Number ?? null) || trim((string) $response->Result->Number) === '')) {
                hesabfaLogService::writeLogStr("Invoice for order $id_order returned without a number. Existing link preserved.");
                return false;
            }
            if (!$response->Success) {
                foreach ($invoice->InvoiceItems as $item) {
                    hesabfaLogService::log([
                        "Cannot add/update Invoice. Error Code: " .
                        (string)$response->ErrorCode .
                        ". Error Message: " .
                        (string)$response->ErrorMessage .
                        ". Order ID: " .
                        $id_order .
                        "\nHesabfa Id:" .
                        $item->ItemCode
                    ]);
                }

                return false;
            }

            $metaKey = $orderType === 2
                ? 'returnOrderhesabfaOrderCode'
                : 'orderhesabfaOrderCode';

            $order->update_meta_data(
                $metaKey,
                $response->Result->Number
            );

            $order->save_meta_data();

            $logMessage = $number == ''
                ? "Invoice successfully added. Invoice number: "
                : "Invoice successfully updated. Invoice number: ";

            hesabfaLogService::log([
                $logMessage .
                (string)$response->Result->Number .
                ". Order ID: " .
                $id_order
            ]);

            $warehouse = get_option(
                'hesabfa_item_update_quantity_based_on',
                '-1'
            );

            if ($warehouse !== '-1') {
                if ($orderType === 0) {
                    $this->setWarehouseReceipt(
                        $invoice->InvoiceItems,
                        (int)$response->Result->Number,
                        $warehouse,
                        $date,
                        $invoiceProject,
                        "Sale",
                        $itemNotesByCode
                    );
                } elseif ($orderType === 2) {
                    $this->setWarehouseReceipt(
                        $invoice->InvoiceItems,
                        (int)$response->Result->Number,
                        $warehouse,
                        $date,
                        $invoiceProject,
                        "Receiving",
                        $itemNotesByCode
                    );
                }
            }

            return true;

        } catch (\Throwable $e) {
            hesabfaLogService::log(["Cannot add/update Invoice. Order ID: $id_order. " . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine()]);
            return false;

        } finally {
            if (isset($lock)) {
                self::releaseLock($lock);
            }
            self::$performanceMonitor->end('Invoice Save');
        }
    }

    private function findInvoiceNumberByReference(string $reference, int $invoiceType, int $orderId, bool $requireOrderTag = false): ?string
    {
        $response = self::$hesabfaApi->invoiceGetInvoices(array(
            'Take'    => 20,
            'Filters' => array(
                array('Property' => 'Reference', 'Operator' => '=', 'Value' => (string) $reference),
            ),
        ), $invoiceType);

        if (empty($response->Success) || !is_array($response->Result->List ?? null)) {
            hesabfaLogService::writeLogStr("Duplicate check: cannot search invoices by reference $reference. " . hesabfa_Api::errorText($response));
            return null;
        }

        foreach (($response->Result->List ?? array()) as $invoice) {
            if (!isset($invoice->Reference, $invoice->Number) || (string) $invoice->Reference !== (string) $reference) {
                continue;
            }
            if (isset($invoice->InvoiceType) && (int) $invoice->InvoiceType !== $invoiceType) {
                continue;
            }
            $tag = is_string($invoice->Tag ?? null) ? json_decode($invoice->Tag, true) : null;
            if (isset($tag['id_order']) ? (int) $tag['id_order'] !== $orderId : $requireOrderTag) {
                continue;
            }
            return (string) $invoice->Number;
        }
        return '';
    }

    private function ensureOrderItemsLinked($order): array
    {
        $unlinked = array();
        $problems = array();

        foreach ($order->get_items() as $line) {
            if ((float) $line->get_quantity() <= 0) {
                continue;
            }
            $productId = (int) $line->get_product_id();
            $variationId = (int) $line->get_variation_id();
            $postId = $variationId ?: $productId;

            if (!$postId || !wc_get_product($postId)) {
                $problems[] = '"' . $line->get_name() . '" (product deleted from the store)';
                continue;
            }
            if ((string) get_post_meta($postId, 'hesabfaItemCode', true) === '') {
                $unlinked[$postId] = $line->get_name();
            }
        }

        if (!empty($unlinked)) {
            if (get_option('hesabfa_do_not_submit_product_automatically', 'no') === 'yes') {
                foreach ($unlinked as $postId => $name) {
                    $problems[] = "\"$name\" (product $postId is not linked and saving products to Hesabfa automatically is off)";
                }
            } else {
                hesabfaLogService::writeLogStr('Order ' . $order->get_id() . ': saving unlinked product(s) ' . implode(',', array_keys($unlinked)) . ' to Hesabfa before the invoice.');
                $this->setItems(array_keys($unlinked));
                foreach ($unlinked as $postId => $name) {
                    if ((string) get_post_meta($postId, 'hesabfaItemCode', true) === '') {
                        $problems[] = "\"$name\" (product $postId could not be saved to Hesabfa)";
                    }
                }
            }
        }

        return $problems;
    }

    public static function withSyncLock(callable $work, bool $requireLock = false): bool
    {
        $lock = self::acquireLock('inbound');
        if ($lock === false || ($requireLock && !is_string($lock))) {
            return false;
        }
        try {
            return $work();
        } finally {
            self::releaseLock($lock);
        }
    }

    private static function acquireLock(string $name, int $wait = 0)
    {
        global $wpdb;
        // Preserve the import lock name across upgrades while a previous batch is still running.
        $site = md5(DB_NAME . '|' . $wpdb->prefix);
        $fullName = $name === 'import'
            ? 'hesabfa_import_' . substr($site, 0, 16)
            : 'hesabfa_' . substr($site, 0, 12) . '_' . $name;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire a connection-scoped MySQL lock on each attempt. A cached result cannot grant a lock.
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $fullName, $wait));
        if ($acquired === null) {
            return null;
        }
        if ((string) $acquired !== '1') {
            return false;
        }
        self::$heldLocks[$fullName] = true;
        return $fullName;
    }

    private static function releaseLock($lock): void
    {
        if (!is_string($lock) || empty(self::$heldLocks[$lock])) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        unset(self::$heldLocks[$lock]);
    }

    private static $heldLocks = array();

    private static function refreshOrderCache(int $orderId): void
    {
        clean_post_cache($orderId);
        try {
            if (function_exists('wc_get_container') && class_exists('\Automattic\WooCommerce\Caches\OrderCache')) {
                wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($orderId);
            }
        } catch (\Throwable $e) {
        }
    }

    private function getOrderAdditionalFields($order, $id_order)
    {
        $additionalFields = [];

        $options = [
            'nationalCode' => 'hesabfa_contact_NationalCode_checkbox_hesabfa',
            'economicCode' => 'hesabfa_contact_EconomicCode_checkbox_hesabfa',
            'registrationNumber' => 'hesabfa_contact_RegistrationNumber_checkbox_hesabfa',
            'website' => 'hesabfa_contact_Website_checkbox_hesabfa',
            'phone' => 'hesabfa_contact_Phone_checkbox_hesabfa',
        ];

        $enabled = false;

        foreach ($options as $option) {
            if (get_option($option) === 'yes') {
                $enabled = true;
                break;
            }
        }

        if (!$enabled)
            return [];

        $mode = get_option(
            'hesabfa_contact_add_additional_checkout_fields_hesabfa'
        );

        if ($mode == 1) {
            $additionalFields = [
                'nationalCode' => $order->get_meta('_billing_hesabfa_national_code'),
                'economicCode' => $order->get_meta('_billing_hesabfa_economic_code'),
                'registrationNumber' => $order->get_meta('_billing_hesabfa_registeration_number'),
                'website' => $order->get_meta('_billing_hesabfa_website'),
                'phone' => $order->get_meta('_billing_hesabfa_phone'),
            ];
        } elseif ($mode == 2) {
            $readMeta = function ($option) use ($order) {
                $metaKey = (string) get_option($option);
                return $metaKey === '' ? '' : (string) $order->get_meta($metaKey, true);
            };
            $additionalFields = [
                'nationalCode' => $readMeta('hesabfa_contact_NationalCode_text_hesabfa'),
                'economicCode' => $readMeta('hesabfa_contact_EconomicCode_text_hesabfa'),
                'registrationNumber' => $readMeta('hesabfa_contact_RegistrationNumber_text_hesabfa'),
                'website' => $readMeta('hesabfa_contact_Website_text_hesabfa'),
                'phone' => $readMeta('hesabfa_contact_Phone_text_hesabfa'),
            ];
        }

        return $additionalFields;
    }

    private function addOrderInvoiceItems(hesabfa_Invoice $invoice, $order, array &$itemNotesByCode = [])
    {
        $showSaleAsDiscount = get_option('hesabfa_set_special_sale_as_discount') === 'yes';

        foreach ($order->get_items() as $product) {
            $productId = $product->get_product_id();
            $variationId = $product->get_variation_id();

            $quantity = (float) $product->get_quantity();
            if ($quantity <= 0)
                continue;

            $lineSubtotal = (float) $product->get_subtotal();
            $lineTotal = (float) $product->get_total();

            $unitPrice = $lineSubtotal / $quantity;
            $discount = max(0, $lineSubtotal - $lineTotal);

            if ($showSaleAsDiscount) {
                $regularAtOrder = (float) $product->get_meta('_hesabfa_regular_price', true);
                if ($regularAtOrder > $unitPrice) {
                    $discount += ($regularAtOrder - $unitPrice) * $quantity;
                    $unitPrice = $regularAtOrder;
                }
            }

            $hesabfaItemCode = get_post_meta(
                $variationId ?: $productId,
                'hesabfaItemCode',
                true
            );

            if (!$hesabfaItemCode) {
                hesabfaLogService::writeLogStr(
                    "Item not found. productId: $productId, " .
                    "variationId: $variationId, Order ID: " .
                    $order->get_id()
                );
            }

            $item = new hesabfa_InvoiceItem();

            $item->ItemCode = $hesabfaItemCode;
            $item->Description =
                self::$hesabfaValidation->invoiceItemDescriptionValidation(
                    $product->get_name()
                );
            $item->Quantity = $quantity;
            $item->UnitPrice = (float) $this->getPriceInHesabfaDefaultCurrency($unitPrice);
            $item->Discount = (float) $this->getPriceInHesabfaDefaultCurrency($discount);
            $item->Tax = (float) $this->getPriceInHesabfaDefaultCurrency(
                $product->get_total_tax()
            );

            $invoice->InvoiceItems[] = $item;

            if ($hesabfaItemCode) {
                $note = $product->get_meta('hesabfa_item_note', true);
                if ($note !== '') {
                    $itemNotesByCode[(string) $hesabfaItemCode] = $note;
                }
            }
        }
    }

    public static function recordLineRegularPrice($item_id, $item)
    {
        if (!($item instanceof WC_Order_Item_Product) || $item->get_meta('_hesabfa_regular_price', true) !== '') {
            return;
        }
        $wcProduct = $item->get_product();
        if (!$wcProduct) {
            return;
        }
        $regular = $wcProduct->get_regular_price();
        if ($regular !== '' && $regular !== null) {
            wc_update_order_item_meta($item_id, '_hesabfa_regular_price', wc_format_decimal($regular));
        }
    }

    private function setInvoiceFreight(hesabfa_Invoice $invoice, $order, $freightOption)
    {
    if ($freightOption == 1) {
        $freightItemCode = get_option('hesabfa_invoice_freight_code');

        if (!$freightItemCode) {
            hesabfaLogService::writeLogStr(
                hesabfa_ErrorMessage::FREIGHT_CODE_NOT_DEFINED
            );
        }

        $freightItemCode =
            self::$hesabfaValidation->convertPersianDigitsToEnglish(
                $freightItemCode
            );

        $shippingTotal = $this->getPriceInHesabfaDefaultCurrency(
            $order->get_shipping_total()
        );

        if ($shippingTotal != 0) {
            $item = new hesabfa_InvoiceItem();

            $item->ItemCode = $freightItemCode;
            $item->Description = 'هزینه حمل و نقل';
            $item->Quantity = 1;
            $item->UnitPrice = $shippingTotal;
            $item->Discount = 0;
            $item->Tax = $this->getPriceInHesabfaDefaultCurrency(
                $order->get_shipping_tax()
            );

            $invoice->InvoiceItems[] = $item;
        }

        return;
    }

    if ($freightOption == 0) {
        $invoice->Freight =
            $this->getPriceInHesabfaDefaultCurrency(
                $order->get_shipping_total() +
                $order->get_shipping_tax()
            );

        return;
    }

    if ($freightOption == 2) {
        $freightContactCode = get_option(
            'hesabfa_invoice_freight_contact_code'
        );

        if (!$freightContactCode) {
            hesabfaLogService::writeLogStr(
                hesabfa_ErrorMessage::FREIGHT_PERSON_CODE_NOT_DEFINED
            );
            return;
        }

        $freightContactCode =
            self::$hesabfaValidation->convertPersianDigitsToEnglish(
                $freightContactCode
            );

        $freightContact =
            self::$hesabfaApi->contactGet($freightContactCode);

        if (empty($freightContact->Success) || !is_scalar($freightContact->Result->Code ?? null)) {
            hesabfaLogService::log([
                "شخص " . $freightContactCode . " در حسابفا یافت نشد."
            ]);
            return;
        }

        $invoice->FreightPersonCode =
            $freightContact->Result->Code;

        $invoice->Freight =
            $this->getPriceInHesabfaDefaultCurrency(
                $order->get_shipping_total() +
                $order->get_shipping_tax()
            );
    }
}

    public function setWarehouseReceipt($items, $invoiceNumber, $warehouseCode, $date, $project, string $type, array $itemNotesByCode = []) : void
    {
        try {
            $invoiceOption = get_option('hesabfa_invoice_freight');
            if($invoiceOption == 1) {
                $invoiceFreightCode = get_option('hesabfa_invoice_freight_code');
                foreach ($items as $key => $item) {
                    if ($item->ItemCode == $invoiceFreightCode) {
                        unset($items[$key]);
                    }
                }
                $items = array_values($items);
            }

            if ($itemNotesByCode) {
                foreach ($items as $item) {
                    if (isset($item->ItemCode) && isset($itemNotesByCode[(string) $item->ItemCode])) {
                        $item->Notes = $itemNotesByCode[(string) $item->ItemCode];
                    }
                }
            }

            $receipt = new hesabfa_WarehouseReceipt();

            $receipt->WarehouseCode = $warehouseCode;
            $receipt->Date = $date;
            $receipt->InvoiceNumber = $invoiceNumber;
            $receipt->InvoiceType = $type == "Sale" ? 0 : 2;
            $receipt->Items = $items;
            if($type == "Receiving") $receipt->Receiving = true;
            if ($project != -1) {
                $receipt->Project = $project;
            }

            $response = self::$hesabfaApi->saveWarehouseReceipt($receipt);

            $saved = is_array($response->Result) ? ($response->Result[0] ?? null) : $response->Result;
            if ($response->Success && is_scalar($saved->Number ?? null))
                hesabfaLogService::log(array("Warehouse receipt successfully saved/updated. warehouse receipt number: " . $saved->Number . ". Invoice number: $invoiceNumber"));
            else
                hesabfaLogService::log(array("Cannot save/update Warehouse receipt. Error Code: " . (string)$response->ErrorCode . ". Error Message: " . (string)$response->ErrorMessage . ". Invoice number: $invoiceNumber"));

        } catch (Throwable $e)
        {
            hesabfaLogService::log([$e]);
        }
    }

    public static function getPriceInHesabfaDefaultCurrency($price)
    {
        return hesabfaItemService::getPriceInHesabfaDefaultCurrency($price);
    }

    public static function getPriceInWooCommerceDefaultCurrency($price)
    {
        if (!isset($price)) return false;

        $woocommerce_currency = get_woocommerce_currency();
        $hesabfa_currency = get_option('hesabfa_hesabfa_default_currency');

        if (!is_numeric($price))
            $price = intval($price);

        if ($hesabfa_currency == 'IRR' && $woocommerce_currency == 'IRT')
            $price /= 10;

        if ($hesabfa_currency == 'IRT' && $woocommerce_currency == 'IRR')
            $price *= 10;

        return $price;
    }

    public static function orderStatuses(string $option): array
    {
        return array_map('strval', array_filter((array) get_option($option, []), 'is_scalar'));
    }

    public static function orderIsInPaymentStatus($id_order): bool
    {
        $order = wc_get_order($id_order);
        if (!$order) {
            return false;
        }
        $status = (string) $order->get_status();
        $paymentStatuses = self::orderStatuses('hesabfa_payment_status');
        return in_array($status, $paymentStatuses, true) || $status === 'partially-paid' || $status === 'partially-completed';
    }

    public function setOrderPayment($id_order)
    {
        try {
            if (!$id_order)
                return false;

            hesabfaLogService::writeLogStr("Set Order Payment. id_order: $id_order");

            $lock = self::acquireLock('payment_' . (int) $id_order, 20);
            if ($lock === false) {
                hesabfaLogService::log(["Set Order Payment: another payment save of order $id_order is still running, skipped to avoid paying the invoice twice."]);
                return false;
            }

            self::refreshOrderCache((int) $id_order);
            $order = wc_get_order($id_order);
            if (!$order)
                return false;

            $invoiceNumber = (string) $order->get_meta("orderhesabfaOrderCode", true);
            if ($invoiceNumber === '' || !is_numeric($invoiceNumber)) {
                if ($invoiceNumber !== '') {
                    hesabfaLogService::log(["Cannot add Hesabfa Invoice payment - unexpected invoice number '$invoiceNumber'. Order ID: $id_order"]);
                }
                return false;
            }

            $invoicePayment = new hesabfa_InvoicePayment();
            $invoicePayment->number = (int) $invoiceNumber;

            if ($order->get_total() <= 0)
                return true;

            $invoicePayment->transactionNumber = $order->get_transaction_id() != "" ? $order->get_transaction_id() : "-";

            if (get_option('hesabfa_payment_option') === 'yes') {
                $bankCode = self::$hesabfaValidation->convertPersianDigitsToEnglish(
                    get_option('hesabfa_default_payment_method_code')
                );

                if (!$bankCode || !is_numeric($bankCode)) {
                    hesabfaLogService::log(["Cannot add Hesabfa Invoice payment - default payment method code is not set or not numeric. Order ID: $id_order"]);
                    return false;
                }

                $invoicePayment->bankCode = (int) $bankCode;
            } else {
                $paymentMethod = $order->get_payment_method();

                if (
                    !$paymentMethod &&
                    get_option('hesabfa_woocommerce_point_of_sale_active') === '1'
                ) {
                    $paymentMethod = 'pos';
                }

                $bankCode = $this->getBankCodeByPaymentMethod($paymentMethod);

                if (!$bankCode) {
                    hesabfaLogService::log([
                        "Cannot add Hesabfa Invoice payment - Bank Code not defined. Order ID: $id_order"
                    ]);
                    return false;
                }

                $bankCode = (string) $bankCode;
                $accountCode = substr($bankCode, 4);
                if (!is_numeric($accountCode)) {
                    hesabfaLogService::log(["Cannot add Hesabfa Invoice payment - invalid bank/cash code '$bankCode' for payment method '$paymentMethod'. Order ID: $id_order"]);
                    return false;
                }

                if (strpos($bankCode, 'bank') === 0) {
                    $invoicePayment->bankCode = (int) $accountCode;
                } elseif (strpos($bankCode, 'cash') === 0) {
                    $invoicePayment->cashCode = (int) $accountCode;
                }
            }

            $invoicePayment->date =
                $order->get_date_paid() ?: $order->get_date_modified();

            if (in_array(get_option("hesabfa_cash_in_transit"), ['1', 'yes'])) {
                $cashInTransitPath = self::getCashInTransitFullPath();

                if (!$cashInTransitPath)
                    return false;

                $invoicePayment->AccountPath = $cashInTransitPath;
            }

            if (
                in_array($order->get_payment_method(), ['cod', 'cheque']) &&
                get_option('hesabfa_submit_receipt_card') !== 'yes'
            ) {
                return true;
            }

            $response = self::$hesabfaApi->invoiceGet($invoicePayment->number);

            if (!$response->Success) {
                hesabfaLogService::log([
                    "Error while trying to get invoice. Invoice Number: {$invoicePayment->number}. " .
                    "Error Code: " . (string)$response->ErrorCode .
                    ". Error Message: " . (string)$response->ErrorMessage . "."
                ]);

                return false;
            }

            if (!is_numeric($response->Result->Paid ?? null) || !is_scalar($response->Result->Number ?? null)
                || !hesabfa_Api::codesMatch($invoicePayment->number, $response->Result->Number)) {
                hesabfaLogService::writeLogStr("Cannot verify invoice payment status for order $id_order. Payment not sent.");
                return false;
            }
            if ($response->Result->Paid > 0) {
                if (get_option('hesabfa_delete_old_receipt') !== 'yes')
                    return true;

                $receipt = self::$hesabfaApi->getReceipts(
                    $response->Result->Number
                );

                if (empty($receipt->Success) || empty($receipt->Result->List) || !is_array($receipt->Result->List)) {
                    hesabfaLogService::log(["Cannot read the receipts of invoice {$response->Result->Number}, payment of order $id_order not re-sent. " . hesabfa_Api::errorText($receipt)]);
                    return false;
                }

                foreach ($receipt->Result->List as $oldReceipt) {
                    if (!is_scalar($oldReceipt->Number ?? null) || trim((string) $oldReceipt->Number) === '') {
                        hesabfaLogService::writeLogStr("Invalid receipt for order $id_order. Payment not changed.");
                        return false;
                    }
                }
                foreach ($receipt->Result->List as $oldReceipt) {
                    $receiptNumber = $oldReceipt->Number;
                    $deleteResponse = self::$hesabfaApi->deleteReceipt($receiptNumber);

                    if (empty($deleteResponse->Success)) {
                        hesabfaLogService::log(["Cannot delete old receipt $receiptNumber of invoice {$response->Result->Number}; new payment of order $id_order not added. " . hesabfa_Api::errorText($deleteResponse)]);
                        return false;
                    }

                    hesabfaLogService::log([
                        "Receipt Deleted. Receipt Number: " . $receiptNumber
                    ]);
                }
            }

            $paymentMethod = $order->get_payment_method();

            if ($paymentMethod) {
                $fee = get_option(
                    "hesabfa_payment_transaction_fee_$paymentMethod"
                );

                $fee = $fee > 0
                    ? $fee
                    : get_option("hesabfa_invoice_transaction_fee");

                $invoicePayment->transactionFee =
                    self::$hesabfaValidation->formatTransactionFee(
                        $fee,
                        $this->getPriceInHesabfaDefaultCurrency(
                            $order->get_total()
                        )
                    );
            }

            $invoicePayment->amount =
                $this->getPriceInHesabfaDefaultCurrency(
                    $order->get_total()
                );

            $saveResponse =
                self::$hesabfaApi->invoiceSavePayment($invoicePayment);

            if ($saveResponse->Success) {
                hesabfaLogService::log([
                    "Hesabfa invoice payment added. Order ID: " .
                    $order->get_id()
                ]);

                return true;
            }

            hesabfaLogService::log([
                "Cannot add Hesabfa Invoice payment. Order ID: " .
                $order->get_id() .
                ". Error Code: " . (string)$saveResponse->ErrorCode .
                ". Error Message: " . (string)$saveResponse->ErrorMessage . "."
            ]);

            return false;

        } catch (\Throwable $e) {
            hesabfaLogService::log([
                "Error Occurred. Error: " . $e->getMessage()
            ]);

            return false;
        } finally {
            if (isset($lock)) {
                self::releaseLock($lock);
            }
        }
    }
    public function getCashInTransitFullPath() {
        $accounts = self::$hesabfaApi->settingGetAccounts();
        if (empty($accounts->Success) || !is_iterable($accounts->Result)) {
            hesabfaLogService::log(["Cannot get Hesabfa accounts for cash in transit. " . hesabfa_Api::errorText($accounts)]);
            return false;
        }
        foreach ($accounts->Result as $account) {
            if (($account->Name ?? null) === "وجوه در راه" && is_string($account->FullPath ?? null)) {
                return $account->FullPath;
            }
        }
        return false;
    }
    public function getBankCodeByPaymentMethod($payment_method)
    {
        if($payment_method == "pos_chip_and_pin")
            $payment_method = "pos";
        $code = get_option('hesabfa_payment_method_' . $payment_method);

        return ($code === false || $code === '' || $code === '-1') ? false : $code;
    }

    public function exportProducts($batch, $totalBatch, $total, &$updateCount): hesabfa_Response
    {
        $batch = max(1, (int) $batch);
        $result = new hesabfa_Response(false, '', false, '', (int) $updateCount, (int) $totalBatch, (int) $total, $batch);
        self::$lastSaveUsedJob = false;
        self::$performanceMonitor->start('Export Products', ['batch' => $batch]);

        try {
            if (in_array(get_option('hesabfa_do_not_submit_product_automatically'), ['yes', '1', 1, true], true)) {
                $result->Message = hesabfa_ErrorMessage::SAVING_PRODUCTS_IS_DISABLED;
                return $result;
            }
            $result->RetryAfter = hesabfa_Api::retryAfter();
            if ($result->RetryAfter > 0) {
                $result->Message = '101 ' . hesabfa_ErrorMessage::TOO_MANY_REQUESTS;
                return $result;
            }
            $pending = $this->resolvePendingJobs('item');
            if ($pending !== '') {
                $result->Message = $pending;
                $result->RetryAfter = hesabfa_Api::retryAfter();
                return $result;
            }

            $slice = $this->productExportPage($batch);
            $result->Total = $slice['total'];
            $result->TotalBatch = $slice['pages'];
            hesabfaLogService::writeLogStr("Exporting Unlinked Products - Batch {$batch} of {$result->TotalBatch}");
            $items = $this->buildItemsFromProductIds($slice['ids']);

            if (count($items) > self::JOB_ITEM_THRESHOLD) {
                return $this->startProductExportJob($items, $result);
            }
            if ($items) {
                $saved = self::$hesabfaApi->itemBatchSave($items);
                if (empty($saved->Success)) {
                    HesabfaProductExportException::throwApiError("Export products batch $batch failed.", $saved);
                }
                $linked = $this->linkItemCodes($saved->Result);
                $updateCount += $linked;
                $result->UpdateCount = $updateCount;
                if ($linked < count($items)) {
                    throw new HesabfaProductExportException(esc_html("Export products batch $batch linked $linked of " . count($items) . ' items. Check the plugin log before exporting again.'));
                }
            }
            $result->Success = true;
        } catch (HesabfaProductExportException $e) {
            $result->Message = $e->getMessage();
            $result->RetryAfter = $e->retryAfter;
            hesabfaLogService::log([$result->Message]);
        } catch (Throwable $e) {
            hesabfaLogService::exception('Export products', $e);
            $result->Message = 'Product export stopped. Check the Hesabfa plugin log before exporting again.';
        } finally {
            self::$performanceMonitor->end('Export Products', [
                'count' => isset($items) ? count($items) : 0,
                'usedJob' => self::lastSaveUsedJob(),
            ]);
        }
        return $result;
    }

    private function productExportPage(int $batch): array
    {
        $key = 'hesabfa_run_export_products_' . get_current_user_id();
        if ($batch === 1) {
            delete_transient(self::productResultKey(get_current_user_id()));
            $ids = $this->getUnlinkedProducts();
            $size = count($ids) > self::JOB_ITEM_THRESHOLD
                ? self::PRODUCT_JOB_PAGE
                : min(self::JOB_ITEM_THRESHOLD, max(1, (int) apply_filters('hesabfa_export_products_per_page', 50)));
            delete_transient($key);
            $snapshot = ['ids' => $ids, 'size' => $size, 'account' => self::productExportAccount()];
            if (count($ids) > $size && !set_transient($key, $snapshot, DAY_IN_SECONDS)) {
                throw new HesabfaProductExportException('Could not store the list of products to export.');
            }
        } else {
            $snapshot = get_transient($key);
            $size = (int) ($snapshot['size'] ?? 0);
            $ids = $snapshot['ids'] ?? [];
            if (!is_array($ids) || $size < 1 || ($batch - 1) * $size >= count($ids)
                || ($snapshot['account'] ?? '') !== self::productExportAccount()) {
                throw new HesabfaProductExportException('The product export expired. Start a new export of unlinked products.');
            }
        }

        return [
            'ids' => array_slice($ids, ($batch - 1) * $size, $size),
            'total' => count($ids),
            'pages' => max(1, (int) ceil(count($ids) / $size)),
        ];
    }

    private function batchSnapshot(string $type, int $batch, int $perPage, callable $fetchAll): array
    {
        $key = 'hesabfa_run_' . $type . '_' . get_current_user_id();
        $snapshot = $batch > 1 ? get_transient($key) : false;

        if (!is_array($snapshot) || !isset($snapshot['ids'], $snapshot['base'])) {
            $snapshot = array('ids' => array_map('intval', (array) $fetchAll()), 'base' => max(1, $batch));
            set_transient($key, $snapshot, DAY_IN_SECONDS);
        }

        $offset = max(0, ($batch - (int) $snapshot['base']) * $perPage);

        return array(
            'ids'   => array_slice($snapshot['ids'], $offset, $perPage),
            'total' => count($snapshot['ids']),
        );
    }

    private function getUnlinkedProducts(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Build one fresh parent/variation snapshot per export. Save the IDs only for that run.
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "
        SELECT p.ID
        FROM %i p
        LEFT JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = 'hesabfaItemCode'
        WHERE p.post_type = 'product'
          AND p.post_status IN ('publish', 'private')
          AND (
              pm.meta_id IS NULL OR pm.meta_value = ''
              OR EXISTS (
                  SELECT 1 FROM %i v
                  LEFT JOIN %i vm ON vm.post_id = v.ID AND vm.meta_key = 'hesabfaItemCode'
                  WHERE v.post_parent = p.ID AND v.post_type = 'product_variation'
                    AND v.post_status IN ('publish', 'private')
                    AND (vm.meta_id IS NULL OR vm.meta_value = '')
              )
          )
        GROUP BY p.ID
        ORDER BY p.ID ASC",
            $wpdb->posts, $wpdb->postmeta, $wpdb->posts, $wpdb->postmeta
        )));
    }

    public static function isHesabfaItemActive($item): bool
    {
        if (!is_object($item) || !property_exists($item, 'Active') || $item->Active === null) {
            return true;
        }
        return filter_var($item->Active, FILTER_VALIDATE_BOOLEAN);
    }

    public function importProducts($batch, $totalBatch, $total, &$updateCount)
    {
        $lock = self::acquireLock('import');
        if ($lock === false) {

            return [
                'error'       => false,
                'busy'        => true,
                'batch'       => (int)$batch,
                'totalBatch'  => (int)$totalBatch,
                'total'       => (int)$total,
                'updateCount' => (int)$updateCount,
                'redirectUrl' => admin_url('admin.php?page=hesabfa-option&tab=import')
            ];
        }

        try {
            return $this->importProductsBatch($batch, $totalBatch, $total, $updateCount);
        } finally {
            if (is_string($lock)) {
                self::releaseLock($lock);
            }
        }
    }

    private static function itemTagProductId($item): int
    {
        $tag = is_object($item) ? ($item->Tag ?? ($item->tag ?? null)) : null;
        if (empty($tag) || !is_string($tag)) {
            return 0;
        }
        $tagData = json_decode($tag, true);
        return (is_array($tagData) && !empty($tagData['id_product'])) ? (int) $tagData['id_product'] : 0;
    }

    private static function comparableItemName($name): string
    {
        $name = hesabfa_Validation::itemNameValidation((string) $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    private static function itemNameFitsProduct($item, $product): bool
    {
        if (!$product) {
            return false;
        }
        $itemName = self::comparableItemName($item->Name ?? '');
        if ($itemName === '') {
            return false;
        }
        if ($itemName === self::comparableItemName($product->get_name())) {
            return true;
        }
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            $parentName = $parent ? self::comparableItemName($parent->get_name()) : '';
            if ($parentName !== '' && strpos($itemName, $parentName . ' - ') === 0) {
                return true;
            }
        }
        return false;
    }

    private static function importMatchByProductCode($item): int
    {
        $postId = isset($item->ProductCode) && is_numeric($item->ProductCode) ? (int) $item->ProductCode : 0;
        if ($postId <= 0) {
            return 0;
        }
        $product = wc_get_product($postId);
        if (!$product || get_post_status($postId) === 'trash' || (string) get_post_meta($postId, 'hesabfaItemCode', true) !== '') {
            return 0;
        }

        return self::itemNameFitsProduct($item, $product) ? $postId : 0;
    }

    private static function importLinkedProductByProductCode($item): int
    {
        $postId = isset($item->ProductCode) && is_numeric($item->ProductCode) ? (int) $item->ProductCode : 0;
        if ($postId <= 0 || get_post_status($postId) === 'trash') {
            return 0;
        }
        $product = wc_get_product($postId);
        if (!$product || (string) get_post_meta($postId, 'hesabfaItemCode', true) === '') {
            return 0;
        }
        return self::itemNameFitsProduct($item, $product) ? $postId : 0;
    }

    private static function importMatchVariationByName($item): int
    {
        $itemName = self::comparableItemName($item->Name ?? '');
        $raw = trim((string) preg_replace('/\s+/u', ' ', (string) ($item->Name ?? '')));
        $pos = mb_strpos($raw, ' - ');
        if ($pos === false || $pos === 0) {
            return 0;
        }

        global $wpdb;
        $candidates = array();
        $parentTitle = mb_substr($raw, 0, $pos);
        $englishTitle = hesabfa_Validation::formatFarsiNumbers($parentTitle);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match both Persian and Latin title variants against current import candidates in a single lookup.
        $parents = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status NOT IN ('trash', 'auto-draft') AND post_title IN (%s, %s)",
            $parentTitle, $englishTitle
        ));
        foreach ($parents as $parentId) {
            $parent = wc_get_product((int) $parentId);
            if (!$parent || !$parent->is_type('variable')) {
                continue;
            }
            foreach ($parent->get_children() as $variationId) {
                if ((string) get_post_meta($variationId, 'hesabfaItemCode', true) !== '') {
                    continue;
                }
                $variation = wc_get_product($variationId);
                if (!$variation) {
                    continue;
                }
                $summary = $variation->get_attribute_summary();
                $names = array(
                    hesabfaItemService::getVariationName($parent, $variation, true),
                    hesabfaItemService::getVariationName($parent, $variation, false),
                    $parent->get_title() . ' - ' . $summary,
                    $parent->get_title() . ' - ' . implode(', ', hesabfaItemService::getAttributesValues($summary)),
                    $variation->get_name(),
                );
                foreach ($names as $name) {
                    if (self::comparableItemName($name) === $itemName) {
                        $candidates[(int) $variationId] = true;
                        break;
                    }
                }
            }
        }

        return count($candidates) === 1 ? (int) array_key_first($candidates) : 0;
    }

    private static function storeProductsByName(array $names): array
    {
        $farsiDigits = array('۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹');
        $lookup = array();
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $english = hesabfa_Validation::formatFarsiNumbers($name);
            $lookup[] = $name;
            $lookup[] = $english;
            $lookup[] = str_replace(array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9'), $farsiDigits, $english);
        }
        $lookup = array_values(array_unique($lookup));
        if (empty($lookup)) {
            return array();
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read titles and current links together for this import batch to avoid one lookup per product.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, pm.meta_value AS code
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'hesabfaItemCode'
             WHERE p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('auto-draft', 'trash')
               AND p.post_title IN (" . implode(',', array_fill(0, count($lookup), '%s')) . ")",
            $lookup
        ));

        $index = array();
        foreach ((array) $rows as $row) {
            $key = self::comparableItemName($row->post_title);
            $bucket = ((string) $row->code !== '') ? 'linked' : 'unlinked';
            $index[$key][$bucket][] = (int) $row->ID;
        }
        return $index;
    }

    const IMPORT_BUILD = '2026-10-22.4';

    private function importProductsBatch($batch, $totalBatch, $total, &$updateCount)
    {
        if (function_exists('wc_set_time_limit')) {
            wc_set_time_limit(120);
        }

        try {
            hesabfaLogService::writeLogStr("Importing Products - Batch {$batch} of {$totalBatch} (import build " . self::IMPORT_BUILD . ")");

            $per_page = max(1, (int) apply_filters('hesabfa_import_products_per_batch', 50));

            if ($batch == 1) {
                $queryInfo = [
                    'sortBy'   => 'Name',
                    'sortDesc' => false,
                    'take'     => 1,
                    'skip'     => 0,
                    'filters'  => []
                ];
                $allItems = self::$hesabfaApi->itemGetItems($queryInfo);

                if (!is_object($allItems) || empty($allItems->Success) || !is_numeric($allItems->Result->TotalCount ?? null)) {
                    $errorMessage = is_object($allItems)
                        ? (string) ($allItems->ErrorMessage ?? '')
                        : (string) $allItems;

                    hesabfaLogService::log(["Cannot import products. Error: {$errorMessage}"]);

                    return [
                        'error'       => true,
                        'batch'       => 1,
                        'totalBatch'  => 1,
                        'total'       => 0,
                        'updateCount' => (int)$updateCount,
                        'redirectUrl' => admin_url('admin.php?page=hesabfa-option&tab=import&productImportResult=false')
                    ];
                }

                $total = (int) $allItems->Result->TotalCount;
                $totalBatch = max(1, ceil($total / $per_page));
            }

            $skip = ($batch - 1) * $per_page;
            $queryInfo = [
                'sortBy'   => 'Name',
                'sortDesc' => false,
                'take'     => $per_page,
                'skip'     => $skip,
                'filters'  => []
            ];

            $response = self::$hesabfaApi->itemGetItems($queryInfo);

            if (!is_object($response) || empty($response->Success) || !is_array($response->Result->List ?? null)) {
                $errorMessage = is_object($response)
                    ? (string) ($response->ErrorMessage ?? '')
                    : (string) $response;

                hesabfaLogService::log(["Cannot import products batch {$batch}. Error: {$errorMessage}"]);

                return [
                    'error'       => true,
                    'batch'       => (int)$batch,
                    'totalBatch'  => (int)$totalBatch,
                    'total'       => (int)$total,
                    'updateCount' => (int)$updateCount,
                    'redirectUrl' => admin_url('admin.php?page=hesabfa-option&tab=import&productImportResult=false')
                ];
            }

            $items = $response->Result->List ?? [];

            if (get_option('hesabfa_import_skip_inactive_items', 'yes') === 'yes') {
                $activeItems = [];
                $skippedInactive = 0;
                foreach ($items as $item) {
                    if (self::isHesabfaItemActive($item)) {
                        $activeItems[] = $item;
                    } else {
                        $skippedInactive++;
                    }
                }
                if ($skippedInactive > 0) {
                    hesabfaLogService::writeLogStr("Importing Products - Batch {$batch}: skipped {$skippedInactive} inactive item(s)");
                }
                $items = $activeItems;
            }

            $codes = [];
            foreach ($items as $item) {
                if (isset($item->Code)) {
                    $codes[] = (string) $item->Code;
                }
            }

            $existingCodes = [];
            if (!empty($codes)) {
                global $wpdb;
                $lookupCodes = [];
                foreach ($codes as $c) {
                    $lookupCodes = array_merge($lookupCodes, hesabfa_Api::codeVariants($c));
                }
                $lookupCodes = array_values(array_unique($lookupCodes));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck existing codes for this batch after earlier imports may have linked more products.
                $existingCodes = $wpdb->get_col($wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'hesabfaItemCode' AND meta_value IN (" . implode(',', array_fill(0, count($lookupCodes), '%s')) . ")",
                    $lookupCodes
                ));
                $existingCodes = array_flip(array_map(array('hesabfa_Api', 'normalizeCode'), $existingCodes));
            }

            $failedCount = 0;
            $linkedCount = 0;
            $skippedDuplicates = 0;

            $newItems = [];
            $fromStoreItems = [];
            foreach ($items as $item) {
                if (!isset($item->Code)) {
                    $failedCount++;
                    continue;
                }
                if (isset($existingCodes[hesabfa_Api::normalizeCode($item->Code)])) continue;

                if (self::itemTagProductId($item) > 0) {
                    $fromStoreItems[] = $item;
                } else {
                    $newItems[] = $item;
                }
            }
            $toImport = array_merge($newItems, $fromStoreItems);

            $importStock = HesabfaProductSync::quantities($toImport);

            $nameIndex = self::storeProductsByName(array_map(fn($i) => (string) ($i->Name ?? ''), $toImport));

            foreach ($toImport as $item) {
                $code = (string) $item->Code;
                $nameKey = self::comparableItemName($item->Name ?? '');

                $tagPost = self::itemTagPostId($item);
                $tagType = $tagPost > 0 ? get_post_type($tagPost) : false;
                $tagFits = $tagPost > 0 && ($tagType === 'product' || $tagType === 'product_variation')
                    && get_post_status($tagPost) !== 'trash' && self::itemNameFitsProduct($item, wc_get_product($tagPost));
                if ($tagPost > 0 && !$tagFits) {
                    hesabfaLogService::writeLogStr("Importing Products: item $code has a Tag for store product $tagPost, but that product's name does not fit the item (" . ($item->Name ?? '') . "); the Tag is ignored.");
                }
                if ($tagFits) {
                    $current = (string) get_post_meta($tagPost, 'hesabfaItemCode', true);
                    if ($current === '') {
                        if (self::linkItemCode($tagPost, $code, 'import')) {
                            $linkedCount++;
                            hesabfaLogService::writeLogStr("Importing Products: item $code linked to store product $tagPost it was made from (no new product created).");
                            continue;
                        }
                    }
                }

                $sourceProduct = $tagFits ? $tagPost : self::importLinkedProductByProductCode($item);
                if ($sourceProduct) {
                    $otherCode = (string) get_post_meta($sourceProduct, 'hesabfaItemCode', true);
                    hesabfaLogService::writeLogStr("Importing Products: skipped item {$code} (" . ($item->Name ?? '') . "): it was made from store product {$sourceProduct}, which is linked to Hesabfa item {$otherCode}. Item {$code} is a duplicate in Hesabfa; no store copy created.");
                    $skippedDuplicates++;
                    continue;
                }

                $match = self::importMatchByProductCode($item);

                if (!$match) {
                    $match = self::importMatchVariationByName($item);
                }

                $barcode = trim((string) ($item->Barcode ?? ''));
                if (!$match && $barcode !== '') {
                    $skuPost = (int) wc_get_product_id_by_sku($barcode);
                    if ($skuPost > 0 && (string) get_post_meta($skuPost, 'hesabfaItemCode', true) === '') {
                        $match = $skuPost;
                    }
                }
                $unlinkedByName = $nameIndex[$nameKey]['unlinked'] ?? array();
                if (!$match && count($unlinkedByName) === 1) {
                    $match = (int) $unlinkedByName[0];
                }
                if ($match && self::linkItemCode($match, $code, 'import')) {
                    $linkedCount++;
                    $nameIndex[$nameKey]['unlinked'] = array_values(array_diff($unlinkedByName, array($match)));
                    $nameIndex[$nameKey]['linked'][] = $match;
                    hesabfaLogService::writeLogStr("Importing Products: item $code linked to existing unlinked store product $match (same SKU/name), no new product created.");
                    continue;
                }
                if (!$match && count($unlinkedByName) > 1) {
                    $failedCount++;
                    hesabfaLogService::writeLogStr("Importing Products: skipped item $code (" . ($item->Name ?? '') . "): several unlinked store products have this name (" . implode(',', $unlinkedByName) . "). Link the right one by hand.");
                    continue;
                }

                $duplicateOf = !empty($nameIndex[$nameKey]['linked']) ? (int) $nameIndex[$nameKey]['linked'][0] : 0;
                if ($duplicateOf) {
                    $otherCode = (string) get_post_meta($duplicateOf, 'hesabfaItemCode', true);
                    hesabfaLogService::writeLogStr("Importing Products: skipped item {$code} (" . ($item->Name ?? '') . "): store product {$duplicateOf} already stands for it and is linked to Hesabfa item {$otherCode}. Item {$code} looks like a duplicate in Hesabfa; no store copy created.");
                    $skippedDuplicates++;
                    continue;
                }

                try {
                    $isService = (int) ($item->ItemType ?? 0) === 1;
                    $stock = $isService ? null : ($importStock[hesabfa_Api::normalizeCode($code)] ?? null);
                    if (!$isService && $stock === null) {
                        $failedCount++;
                        hesabfaLogService::writeLogStr("Cannot import product {$code}: no stock value from Hesabfa; import can be retried.");
                        continue;
                    }

                    $product = new WC_Product_Simple();
                    $product->set_name($item->Name ?? '');
                    $product->set_status('private');
                    $product->set_regular_price(self::getPriceInWooCommerceDefaultCurrency(hesabfaItemService::getPriceFromItem($item) ?? 0));
                    $product->set_virtual($isService);
                    if (!$isService) {
                        $stock = wc_stock_amount($stock);
                        $product->set_manage_stock(true);
                        $product->set_stock_quantity($stock);
                        $product->set_stock_status($stock > 0 ? 'instock' : 'outofstock');
                    }

                    $product->update_meta_data('hesabfaItemCode', sanitize_text_field($code));
                    self::$importingFromHesabfa = true;
                    try {
                        $newId = $product->save();
                    } finally {
                        self::$importingFromHesabfa = false;
                    }

                    $updateCount++;
                    $nameIndex[$nameKey]['linked'][] = (int) $newId;

                } catch (Throwable $e) {
                    $failedCount++;
                    hesabfaLogService::writeLogStr("Failed to import product {$item->Id}: " . $e->getMessage());
                    continue;
                }
            }

            if ($linkedCount > 0) {
                hesabfaLogService::writeLogStr("Importing Products - Batch {$batch}: linked {$linkedCount} existing store product(s) instead of creating copies.");
                $updateCount += $linkedCount;
            }
            if ($skippedDuplicates > 0) {
                hesabfaLogService::writeLogStr("Importing Products - Batch {$batch}: skipped {$skippedDuplicates} Hesabfa item(s) that duplicate products already in the store.");
            }

            return [
                'error'       => ($failedCount > 0),
                'batch'       => (int)$batch,
                'totalBatch'  => (int)$totalBatch,
                'total'       => (int)$total,
                'updateCount' => (int)$updateCount,
                'redirectUrl' => admin_url('admin.php?page=hesabfa-option&tab=import&productImportResult=true&processed=' . (int)$updateCount)
            ];

        } catch (Throwable $e) {
            hesabfaLogService::log([$e]);

            return [
                'error'       => true,
                'batch'       => (int)$batch,
                'totalBatch'  => (int)$totalBatch,
                'total'       => (int)$total,
                'updateCount' => (int)$updateCount,
                'redirectUrl' => admin_url('admin.php?page=hesabfa-option&tab=import&productImportResult=false')
            ];
        }
    }

    public function exportOpeningQuantity(
        $batch = 1,
        $totalBatch = 0,
        $total = 0,
        &$updateCount = null,
        $run = ''
    ) {
        self::$lastSaveUsedJob = false;
        $batch = (int) $batch;
        $updateCount = 0;
        self::$performanceMonitor->start('Export Opening Quantity', ['batch' => $batch]);
        try {
            if (get_option('hesabfa_use_export_product_opening_quantity')) {
                return ['error' => true, 'errorType' => 'alreadyDone'];
            }
            $pending = self::pendingOpeningQuantityJob();
            if ($pending) {
                return $pending;
            }

            // Only hydrate a bounded number of WC products per PHP request. Freeze the
            // ID list, then keep just the three scalar fields needed by the API.
            $key = 'hesabfa_opening_prep_' . get_current_user_id();
            if ($batch === 1) {
                $ids = $this->getLinkedProducts(-1, 0);
                if (!$ids) {
                    return ['error' => true, 'errorType' => 'noProduct'];
                }
                $state = [
                    'run' => wp_generate_uuid4(),
                    'account' => self::productExportAccount(),
                    'size' => min(50, max(1, (int) apply_filters('hesabfa_export_opening_quantity_per_page', 50))),
                    'ids' => $ids, 'items' => [], 'next' => 1,
                ];
            } else {
                $state = get_transient($key);
                if (!is_array($state) || $state['run'] !== $run || $state['next'] !== $batch
                    || $state['account'] !== self::productExportAccount()) {
                    hesabfaLogService::writeLogStr('Opening quantity preparation expired or out of sequence. Nothing sent.');
                    return ['error' => true, 'errorType' => 'expired'];
                }
            }

            $total = count($state['ids']);
            $size = $state['size'];
            $totalBatch = (int) ceil($total / $size);
            hesabfaLogService::writeLogStr("Export Opening Quantity - Batch {$batch} of {$totalBatch} ({$total} linked)");
            $page = array_slice($state['ids'], ($batch - 1) * $size, $size);
            $items = $this->buildOpeningQuantityItems($page);
            foreach ($items as $item) {
                $state['items'][] = $item;
            }
            $progress = [
                'batch' => $batch, 'totalBatch' => $totalBatch, 'total' => $total,
                'prepared' => count($state['items']), 'checked' => min($total, $batch * $size),
                'run' => $state['run'], 'updateCount' => 0,
            ];

            if ($batch < $totalBatch) {
                $state['next'] = $batch + 1;
                if (!set_transient($key, $state, HOUR_IN_SECONDS)) {
                    throw new RuntimeException('Cannot store opening quantity preparation. Nothing sent.');
                }
                return ['error' => false, 'done' => false] + $progress;
            }

            // Claim the final page once. Never submit an incomplete or previously consumed snapshot.
            if ($batch > 1 && !delete_transient($key)) {
                return ['error' => true, 'errorType' => 'expired'];
            }
            if (!$state['items']) {
                hesabfaLogService::writeLogStr('Opening quantity: no linked item with positive stock and price. Nothing sent.');
                return ['error' => true, 'errorType' => 'noProduct'] + $progress;
            }
            if ($total > self::JOB_ITEM_THRESHOLD) {
                $job = $this->startOpeningQuantityExportJob($state['items'], $total);
                if (!empty($job['jobPending'])) {
                    if (!set_transient(self::openingJobKey(), $job, DAY_IN_SECONDS)) {
                        hesabfaLogService::writeLogStr('Opening quantity job submitted. Could not cache its status.');
                    }
                }
                return $job;
            }

            $response = $this->saveOpeningQuantity($state['items']);
            if (!is_object($response) || empty($response->Success)) {
                $error = is_object($response) ? (string) ($response->ErrorMessage ?? '') : (string) $response;
                hesabfaLogService::log(["Cannot export opening quantity. Error: {$error}"]);
                $shareholder = stripos($error, 'shareholder') !== false || strpos($error, 'سهامدار') !== false;
                return ['error' => true, 'errorType' => $shareholder ? 'shareholderError' : 'other'] + $progress;
            }
            $updateCount = count($state['items']);
            hesabfaLogService::writeLogStr("Opening quantity: successfully exported {$updateCount} items.");
            return ['error' => false, 'done' => true, 'updateCount' => $updateCount] + $progress;
        } catch (Throwable $e) {
            hesabfaLogService::log([$e->getMessage()]);
            return ['error' => true, 'errorType' => 'other'];
        } finally {
            self::$performanceMonitor->end('Export Opening Quantity', [
                'count' => isset($items) ? count($items) : 0, 'usedJob' => self::lastSaveUsedJob(),
            ]);
        }
    }

    private static function openingJobKey(): string
    {
        return 'hesabfa_opening_job_' . self::productExportAccount();
    }

    public static function pendingOpeningQuantityJob(): array
    {
        $job = get_transient(self::openingJobKey());
        return is_array($job) && !empty($job['jobGuid']) ? $job : [];
    }

    private function startOpeningQuantityExportJob(array $items, int $total): array
    {
        $jobResponse = self::$hesabfaApi->itemJobUpdateOpeningQuantity($items);
        $guid = self::$hesabfaApi->extractJobGuid($jobResponse);

        if (empty($jobResponse->Success) || !$guid) {
            self::$lastSaveUsedJob = false;

            $errorMessage = is_object($jobResponse)
                ? (string) ($jobResponse->ErrorMessage ?? '')
                : (string) $jobResponse;

            hesabfaLogService::log([
                "Hesabfa Job: opening quantity export job submission failed. Error: {$errorMessage}"
            ]);

            $errorType = (
                stripos($errorMessage, 'shareholder') !== false ||
                mb_strpos($errorMessage, 'سهامدار') !== false
            ) ? 'shareholderError' : 'other';

            return [
                'error'       => true,
                'errorType'   => $errorType,
                'batch'       => 1,
                'totalBatch'  => 1,
                'total'       => $total,
                'updateCount' => 0,
            ];
        }

        self::$lastSaveUsedJob = true;

        hesabfaLogService::writeLogStr(
            "Hesabfa Job: submitted opening quantity export job. GUID: {$guid}. Count: " . count($items)
        );

        return [
            'error'        => false,
            'batch'        => 0,
            'totalBatch'   => 1,
            'total'        => $total,
            'updateCount'  => 0,
            'done'         => false,
            'jobPending'   => true,
            'jobGuid'      => $guid,
            'jobItemCount' => count($items),
        ];
    }

    public function checkOpeningQuantityExportJob($guid, $total, $updateCount, $expectedCount = 0): array
    {
        $job = self::pendingOpeningQuantityJob();
        if (!$job || $job['jobGuid'] !== $guid) {
            return ['error' => true, 'errorType' => 'unknownJob'];
        }
        $total = $job['total'];
        $expectedCount = $job['jobItemCount'];
        $updateCount = 0;

        try {
            $queryResponse = self::$hesabfaApi->jobQuery($guid);

            if (!is_object($queryResponse) || empty($queryResponse->Success)) {
                $errorMessage = is_object($queryResponse)
                    ? (string) ($queryResponse->ErrorMessage ?? '')
                    : (string) $queryResponse;

                hesabfaLogService::log([
                    "Hesabfa Job: cannot query opening quantity job. GUID: {$guid}. Error: {$errorMessage}"
                ]);

                return [
                    'error' => false, 'batch' => 0, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount, 'done' => false,
                    'jobPending' => true, 'jobGuid' => $guid,
                ];
            }

            $status = self::$hesabfaApi->extractJobStatus($queryResponse);

            if ($status !== hesabfa_Api::JOB_STATUS_FINISHED) {
                return [
                    'error' => false, 'batch' => 0, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount, 'done' => false,
                    'jobPending' => true, 'jobGuid' => $guid,
                    'jobPercent' => (int) (self::$hesabfaApi->extractJobPercent($queryResponse) ?? 0),
                ];
            }

            $resultResponse = self::$hesabfaApi->jobResult($guid);

            if (!is_object($resultResponse) || empty($resultResponse->Success)) {
                $errorMessage = is_object($resultResponse)
                    ? (string) ($resultResponse->ErrorMessage ?? '')
                    : (string) $resultResponse;

                hesabfaLogService::log([
                    "Hesabfa Job: opening quantity job finished but job/result failed. GUID: {$guid}. Error: {$errorMessage}"
                ]);

                if (!is_object($resultResponse) || !empty($resultResponse->RetryAfter)
                    || ($resultResponse->ErrorCode ?? '') === 'NO_RESPONSE') {
                    return $job;
                }
                delete_transient(self::openingJobKey());
                $errorType = (
                    stripos($errorMessage, 'shareholder') !== false ||
                    mb_strpos($errorMessage, 'سهامدار') !== false
                ) ? 'shareholderError' : 'other';

                return [
                    'error' => true, 'errorType' => $errorType, 'batch' => 1, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount,
                    'jobPending' => false,
                ];
            }

            $updateCount += (int) $expectedCount;
            update_option('hesabfa_use_export_product_opening_quantity', true);
            delete_transient(self::openingJobKey());

            hesabfaLogService::writeLogStr(
                "Hesabfa Job: opening quantity export job finished. GUID: {$guid}."
            );

            return [
                'error' => false, 'batch' => 1, 'totalBatch' => 1,
                'total' => $total, 'updateCount' => $updateCount, 'done' => true,
                'jobPending' => false,
            ];

        } catch (Throwable $e) {

            hesabfaLogService::log([$e->getMessage()]);

            return [
                'error' => false, 'batch' => 0, 'totalBatch' => 1,
                'total' => $total, 'updateCount' => $updateCount, 'done' => false,
                'jobPending' => true, 'jobGuid' => $guid,
            ];
        }
    }

    private function buildOpeningQuantityItems(array $productIds): array
    {
        $items = [];

        foreach ($productIds as $productId) {

            $product = wc_get_product($productId);

            if (!$product) {
                continue;
            }

            $quantity = $product->get_stock_quantity();

            if ($quantity === null || $quantity <= 0) {
                continue;
            }

            $price = $product->get_regular_price();

            if ($price === '' || $price === null) {
                $price = $product->get_price();
            }

            if ($price === '' || $price === null) {
                continue;
            }

            $unitPrice =
                hesabfaItemService::getPriceInHesabfaDefaultCurrency(
                    $price
                );

            if (!$unitPrice || $unitPrice <= 0) {
                continue;
            }

            $code = get_post_meta(
                $productId,
                'hesabfaItemCode',
                true
            );

            if (!$code) {
                continue;
            }

            $items[] = [
                'code'      => $code,
                'quantity'  => (float) $quantity,
                'unitPrice' => (float) $unitPrice,
            ];
        }

        return $items;
    }

    private function getUnlinkedCustomerMetaQuery(): array
    {
        return [
            'relation' => 'OR',
            [
                'key'     => 'hesabfaContactCode',
                'compare' => 'NOT EXISTS',
            ],
            [
                'key'     => 'hesabfaContactCode',
                'value'   => '',
                'compare' => '=',
            ],
        ];
    }

    private function getUnlinkedCustomerIds(): array
    {
        return array_map('intval', get_users([
            'role'       => 'customer',
            'fields'     => 'ID',
            'number'     => -1,
            'count_total' => false,
            'orderby'    => 'ID',
            'order'      => 'ASC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One ID snapshot per export must include both absent and empty customer links.
            'meta_query' => $this->getUnlinkedCustomerMetaQuery(),
        ]));
    }

    private function buildContactsFromCustomerIds(array $customer_ids): array
    {
        $items = [];

        foreach ($customer_ids as $user_id) {
            try {
                $code = (string) get_user_meta($user_id, 'hesabfaContactCode', true);
                $items[] = hesabfaCustomerService::mapCustomer($code, $user_id, 'register');
            } catch (Throwable $e) {
                hesabfaLogService::writeLogStr("Failed to map customer ID {$user_id}: " . $e->getMessage());
            }
        }

        return $this->matchExistingContacts($items);
    }

    private function matchExistingContacts(array $contacts): array
    {
        $emails = array();
        $phones = array();
        foreach ($contacts as $contact) {
            if (!is_object($contact) || trim((string) ($contact->Code ?? '')) !== '') continue;
            if (!empty($contact->Email)) $emails[] = (string) $contact->Email;
            foreach (array('Mobile', 'Phone') as $field) {
                if (!empty($contact->$field)) $phones[] = hesabfa_Validation::canonicalPhone($contact->$field);
            }
        }
        if (empty($emails) && empty($phones)) {
            return $contacts;
        }

        $phoneVariants = array();
        foreach (array_unique($phones) as $p) {
            $phoneVariants[] = $p;
            if (preg_match('/^0(9\d{9})$/', $p, $m)) {
                array_push($phoneVariants, $m[1], '98' . $m[1], '+98' . $m[1], '0098' . $m[1]);
            }
        }

        $candidates = array();
        $searches = array('Email' => array_values(array_unique($emails)), 'Mobile' => $phoneVariants, 'Phone' => $phoneVariants);
        foreach ($searches as $property => $values) {
            foreach (array_chunk(array_values(array_unique($values)), 100) as $chunk) {
                $response = self::$hesabfaApi->contactGetContacts(array(
                    'Take'    => 1000,
                    'Filters' => array(array('Property' => $property, 'Operator' => 'in', 'Value' => $chunk)),
                ));
                if (empty($response->Success)) {
                    hesabfaLogService::writeLogStr("Match existing contacts: cannot search Hesabfa by $property. " . hesabfa_Api::errorText($response));
                    continue;
                }
                foreach (($response->Result->List ?? array()) as $found) {
                    if (is_object($found) && !empty($found->Code)) {
                        $candidates[(string) $found->Code] = $found;
                    }
                }
            }
        }
        if (empty($candidates)) {
            return $contacts;
        }

        $claimed = array();
        foreach ($contacts as $contact) {
            if (!is_object($contact) || trim((string) ($contact->Code ?? '')) !== '') continue;

            $myPhones = array_values(array_unique(array_filter(array(
                hesabfa_Validation::canonicalPhone($contact->Mobile ?? ''),
                hesabfa_Validation::canonicalPhone($contact->Phone ?? ''),
            ), 'strlen')));
            $myEmail = strtolower(trim((string) ($contact->Email ?? '')));

            $best = null;
            $bestScore = 0;
            foreach ($candidates as $code => $candidate) {
                $score = self::contactMatchScore($candidate, $myPhones, $myEmail, (string) ($contact->Name ?? ''));
                if ($score > $bestScore) {
                    $best = (string) $code;
                    $bestScore = $score;
                }
            }
            if ($best === null) continue;

            $userId = 0;
            $tag = json_decode((string) ($contact->Tag ?? ''), true);
            if (is_array($tag)) $userId = (int) ($tag['id_customer'] ?? 0);

            if (isset($claimed[$best]) || !empty(self::findUserIdsByContactCode($best, array($userId)))) {
                hesabfaLogService::writeLogStr("Match existing contacts: Hesabfa contact $best already belongs to another customer; customer $userId is saved as a new contact.");
                continue;
            }

            $claimed[$best] = true;
            $contact->Code = $best;
            hesabfaLogService::writeLogStr("Match existing contacts: customer $userId matched existing Hesabfa contact $best, updating it instead of creating a duplicate.");
        }

        return $contacts;
    }

    private function linkContactCodes($resultItems): int
    {
        if (empty($resultItems) || !is_array($resultItems)) {
            return 0;
        }

        $linked = 0;

        foreach ($resultItems as $customer) {

            if (!is_object($customer)) {
                continue;
            }

            $code = trim((string) ($customer->Code ?? ($customer->code ?? '')));
            $tag = $customer->Tag ?? ($customer->tag ?? null);

            if ($code === '' || empty($tag) || !is_string($tag)) {
                continue;
            }

            $tagData = json_decode($tag, true);

            if (!is_array($tagData) || empty($tagData['id_customer'])) {
                continue;
            }

            $userId = (int) $tagData['id_customer'];
            if (!get_userdata($userId)) {
                hesabfaLogService::writeLogStr("Link contact: user $userId from the Tag of contact $code does not exist, not linked.");
                continue;
            }

            $current = (string) get_user_meta($userId, 'hesabfaContactCode', true);
            if ($current !== '' && !hesabfa_Api::codesMatch($current, $code)) {
                hesabfaLogService::log(["Link contact: user $userId is already linked to contact $current, refusing to overwrite it with $code."]);
                continue;
            }

            $others = self::findUserIdsByContactCode($code, array($userId));
            if (!empty($others)) {
                hesabfaLogService::log(["Link contact: contact $code is already linked to user(s) " . implode(',', $others) . ", not linking it to $userId as well."]);
                continue;
            }

            if ($current !== $code) {
                update_user_meta($userId, 'hesabfaContactCode', sanitize_text_field($code));
            }

            $linked++;
        }

        return $linked;
    }

    private function saveCustomerBatch(array $customer_ids, &$updateCount): bool
    {
        $items = $this->buildContactsFromCustomerIds($customer_ids);

        if (empty($items) || count($items) !== count($customer_ids)) {
            return false;
        }

        $response = $this->saveContacts($items);

        if (!empty($response->Success) && !empty($response->Result)) {
            $linked = $this->linkContactCodes($response->Result);
            $updateCount += $linked;
            if ($linked < count($items)) {
                hesabfaLogService::log(["Export customers: sent " . count($items) . " contact(s) but linked $linked."]);
            }
            return $linked === count($items);
        }
        hesabfaLogService::log(["Export customers batch failed: " . hesabfa_Api::errorText($response)]);
        return false;
    }

    private function startCustomerExportJob(array $customerIds, int $total): array
    {
        $items = $this->buildContactsFromCustomerIds($customerIds);

        if (count($items) !== count($customerIds) || empty($items)) {
            return [
                'error'       => true,
                'batch'       => 1,
                'totalBatch'  => 1,
                'total'       => $total,
                'updateCount' => 0,
            ];
        }

        $jobResponse = self::$hesabfaApi->contactJobSave($items);
        $guid = self::$hesabfaApi->extractJobGuid($jobResponse);

        if (empty($jobResponse->Success) || !$guid) {
            self::$lastSaveUsedJob = false;

            $errorMessage = is_object($jobResponse)
                ? (string) ($jobResponse->ErrorMessage ?? '')
                : (string) $jobResponse;

            hesabfaLogService::log([
                "Hesabfa Job: customer export job submission failed. Error: {$errorMessage}"
            ]);

            return [
                'error'       => true,
                'batch'       => 1,
                'totalBatch'  => 1,
                'total'       => $total,
                'updateCount' => 0,
            ];
        }

        self::$lastSaveUsedJob = true;
        self::addPendingJob($guid, 'contact', count($items));

        hesabfaLogService::writeLogStr(
            "Hesabfa Job: submitted customer export job. GUID: {$guid}. Count: " . count($items)
        );

        return [
            'error'        => false,
            'batch'        => 0,
            'totalBatch'   => 1,
            'total'        => $total,
            'updateCount'  => 0,
            'jobPending'   => true,
            'jobGuid'      => $guid,
            'jobItemCount' => count($items),
        ];
    }

    public function checkCustomerExportJob($guid, $total, $updateCount, $expectedCount = 0): array
    {
        $guid = (string) $guid;
        $total = (int) $total;
        $updateCount = (int) $updateCount;

        if (empty($guid)) {
            return [
                'error' => true, 'batch' => 1, 'totalBatch' => 1,
                'total' => $total, 'updateCount' => $updateCount,
            ];
        }

        try {
            $queryResponse = self::$hesabfaApi->jobQuery($guid);

            if (!is_object($queryResponse) || empty($queryResponse->Success)) {
                $errorMessage = is_object($queryResponse)
                    ? (string) ($queryResponse->ErrorMessage ?? '')
                    : (string) $queryResponse;

                hesabfaLogService::log([
                    "Hesabfa Job: cannot query customer export job. GUID: {$guid}. Error: {$errorMessage}"
                ]);

                return [
                    'error' => false, 'batch' => 0, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount,
                    'jobPending' => true, 'jobGuid' => $guid,
                ];
            }

            $status = self::$hesabfaApi->extractJobStatus($queryResponse);

            if ($status !== hesabfa_Api::JOB_STATUS_FINISHED) {
                return [
                    'error' => false, 'batch' => 0, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount,
                    'jobPending' => true, 'jobGuid' => $guid,
                    'jobPercent' => (int) (self::$hesabfaApi->extractJobPercent($queryResponse) ?? 0),
                ];
            }

            $resultResponse = self::$hesabfaApi->jobResult($guid);

            if (!is_object($resultResponse) || empty($resultResponse->Success)) {
                $errorMessage = is_object($resultResponse)
                    ? (string) ($resultResponse->ErrorMessage ?? '')
                    : (string) $resultResponse;

                hesabfaLogService::log([
                    "Hesabfa Job: customer export job finished but job/result failed. GUID: {$guid}. Error: {$errorMessage}"
                ]);

                return [
                    'error' => true, 'batch' => 1, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount,
                    'jobPending' => false,
                ];
            }

            $resultItems = self::extractJobResultItems($resultResponse);
            $linked = $this->linkContactCodes($resultItems);
            self::removePendingJob($guid);
            $updateCount += $linked;

            hesabfaLogService::writeLogStr(
                "Hesabfa Job: customer export job finished. GUID: {$guid}. Expected: {$expectedCount}. Linked: {$linked}."
            );

            if ($linked < (int) $expectedCount) {
                hesabfaLogService::log([
                    "Hesabfa Job: customer export job finished but only {$linked} of {$expectedCount} contacts were linked. " .
                    "GUID: {$guid}. Raw job/result: " . substr(wp_json_encode($resultResponse), 0, 4000)
                ]);
                return [
                    'error' => true, 'batch' => 1, 'totalBatch' => 1,
                    'total' => $total, 'updateCount' => $updateCount,
                    'jobPending' => false,
                    'message' => sprintf(
                        /* translators: 1: Number of customers linked, 2: Number of customers exported. */
                        __('Hesabfa finished the export, but only %1$d of %2$d customers could be linked. Check the plugin log before exporting again.', 'hesabfa'),
                        $linked, (int) $expectedCount
                    ),
                ];
            }

            return [
                'error' => false, 'batch' => 1, 'totalBatch' => 1,
                'total' => $total, 'updateCount' => $updateCount,
                'jobPending' => false,
            ];

        } catch (Throwable $e) {

            hesabfaLogService::log([$e->getMessage()]);

            return [
                'error' => false, 'batch' => 0, 'totalBatch' => 1,
                'total' => $total, 'updateCount' => $updateCount,
                'jobPending' => true, 'jobGuid' => $guid,
            ];
        }
    }

    public function exportCustomers($batch, $totalBatch, $total, &$updateCount)
    {
        self::$performanceMonitor->start('Export Customers', ['batch' => $batch]);

        try {
            hesabfaLogService::writeLogStr("Exporting Unlinked Customers - Batch {$batch} of {$totalBatch}");

            $per_page = max(1, (int) apply_filters('hesabfa_export_customers_per_page', 50));
            $initialIds = null;

            if ($batch == 1) {
                $pending = $this->resolvePendingJobs('contact');
                if ($pending !== '') {
                    return ['error' => true, 'message' => $pending, 'batch' => 1, 'totalBatch' => 1, 'total' => 0, 'updateCount' => (int) $updateCount];
                }

                $initialIds = $this->getUnlinkedCustomerIds();
                $total = count($initialIds);
                if ($total > self::JOB_ITEM_THRESHOLD) {
                    return $this->startCustomerExportJob($initialIds, $total);
                }
                $totalBatch = max(1, ceil($total / $per_page));
            }

            $slice = $this->batchSnapshot('export_customers', (int) $batch, (int) $per_page, function () use ($initialIds) {
                return $initialIds ?? $this->getUnlinkedCustomerIds();
            });
            $customer_ids = $slice['ids'];

            if (empty($customer_ids)) {
                hesabfaLogService::writeLogStr("No unlinked customers found in batch {$batch}.");
                return compact('batch', 'totalBatch', 'total', 'updateCount') + ['error' => false];
            }

            $itemCount = count($customer_ids);
            $complete = $this->saveCustomerBatch($customer_ids, $updateCount);

            return [
                'error'       => !$complete,
                'batch'       => (int)$batch,
                'totalBatch'  => (int)$totalBatch,
                'total'       => (int)$total,
                'updateCount' => (int)$updateCount,
            ];

        } catch (Throwable $e) {
            hesabfaLogService::log([$e->getMessage()]);

            return [
                'error' => true,
            ];
        } finally {
            self::$performanceMonitor->end('Export Customers', [
                'count'   => isset($itemCount) ? $itemCount : 0,
                'usedJob' => self::lastSaveUsedJob(),
            ]);
        }
    }

    private function getUnsyncedOrders($from_date, $end_date): array
    {
        $statuses = array_values(array_filter((array) get_option('hesabfa_invoice_status', array())));
        if (empty($statuses)) {
            $statuses = array('processing', 'completed');
        }

        $args = [
            'type'         => 'shop_order',
            'status'       => array_map(function ($status) { return 'wc-' . $status; }, $statuses),
            'date_created' => $from_date . '...' . $end_date,
            'return'       => 'ids',
            'limit'        => -1,
            'orderby'      => 'ID',
            'order'        => 'ASC',
        ];
        $missingLink = ['key' => 'orderhesabfaOrderCode', 'compare' => 'NOT EXISTS'];
        if (is_callable([\Automattic\WooCommerce\Utilities\OrderUtil::class, 'custom_orders_table_usage_is_enabled'])
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One dated HPOS ID snapshot excludes linked orders before any invoices are sent.
            $args['meta_query'] = [$missingLink];
            return wc_get_orders($args);
        }

        // The posts-based order store discards meta_query in wc_get_orders(). Apply
        // the condition at its WP_Query boundary and leave other order queries alone.
        $args['hesabfa_unlinked'] = true;
        $filter = static function ($query, $vars) use ($missingLink) {
            if (!empty($vars['hesabfa_unlinked'])) {
                unset($query['hesabfa_unlinked']);
                $query['meta_query'][] = $missingLink;
            }
            return $query;
        };
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', $filter, 10, 2);
        try {
            return wc_get_orders($args);
        } finally {
            remove_filter('woocommerce_order_data_store_cpt_get_orders_query', $filter, 10);
        }
    }

    public function syncOrders($from_date, $end_date, $batch, $totalBatch, $total, $updateCount)
    {
        hesabfaLogService::writeLogStr("Sync Orders - Batch {$batch} of {$totalBatch}");

        self::$performanceMonitor->start('Sync Orders', ['batch' => $batch]);

        try {
            if (empty($from_date) || !strtotime($from_date)) {
                return [
                    'error'       => 'inputDateError',
                    'batch'       => (int) $batch,
                    'totalBatch'  => (int) $totalBatch,
                    'total'       => (int) $total,
                    'updateCount' => (int) $updateCount,
                ];
            }

            $end_date = (!empty($end_date) && strtotime($end_date))
                ? $end_date
                : gmdate('Y-m-d');

            if ($batch == 1 && $this->isDateInFiscalYear($from_date) === 0) {
                return [
                    'error'       => 'fiscalYearError',
                    'batch'       => (int) $batch,
                    'totalBatch'  => (int) $totalBatch,
                    'total'       => (int) $total,
                    'updateCount' => (int) $updateCount,
                ];
            }

            $perPage = max(1, (int) apply_filters('hesabfa_sync_orders_per_page', 20));

            $slice = $this->batchSnapshot('sync_orders', (int) $batch, $perPage, function () use ($from_date, $end_date) {
                return $this->getUnsyncedOrders($from_date, $end_date);
            });
            if ($batch == 1) {
                $total = $slice['total'];
                $totalBatch = max(1, (int) ceil($total / $perPage));
            }
            $orderIds = $slice['ids'];

            foreach ($orderIds as $orderId) {
                $result = $this->setOrder($orderId);

                if ($result) {
                    if (self::orderIsInPaymentStatus($orderId)) {
                        $this->setOrderPayment($orderId);
                    }
                    $updateCount++;
                }
            }

            return [
                'error'       => false,
                'batch'       => (int) $batch,
                'totalBatch'  => (int) $totalBatch,
                'total'       => (int) $total,
                'updateCount' => (int) $updateCount,
            ];

        } catch (Throwable $e) {
            hesabfaLogService::log([$e->getMessage()]);

            return [
                'error'       => true,
                'batch'       => (int) $batch,
                'totalBatch'  => (int) $totalBatch,
                'total'       => (int) $total,
                'updateCount' => (int) $updateCount,
            ];
        } finally {
            self::$performanceMonitor->end('Sync Orders', [
                'processed' => isset($orderIds) ? count($orderIds) : 0,
            ]);
        }
    }
    public static function compareProducts(int $cursor, string $context = ''): array
    {
        return self::withComparisonLock(static function () use ($cursor, $context) {
            return HesabfaProductComparison::page($cursor, $context);
        });
    }

    public static function applyDifferences(array $rows, string $mode, string $context): array
    {
        return self::withComparisonLock(static function () use ($rows, $mode, $context) {
            return HesabfaProductComparison::apply($rows, $mode, $context);
        });
    }

    private static function withComparisonLock(callable $work): array
    {
        require_once dirname(__DIR__) . '/services/HesabfaProductComparison.php';
        $lock = self::acquireLock('comparison');
        if (!is_string($lock)) {
            return $lock === false ? ['state' => 'wait', 'retryAfter' => 8] : ['state' => 'error'];
        }
        try {
            return $work();
        } finally {
            self::releaseLock($lock);
        }
    }

    public function syncProducts($batch, $totalBatch, $total)
    {
        self::$performanceMonitor->start('Sync Products', ['batch' => $batch]);

        try {
            hesabfaLogService::writeLogStr("Sync Products");

            $rpp = 200;

            if ($batch == 1) {
                $total = $this->countLinkedProducts();
                $totalBatch = max(1, ceil($total / $rpp));
            }

            $offset = ($batch - 1) * $rpp;
            $linked_products = $this->getLinkedProducts($rpp, $offset);

            if (empty($linked_products)) {
                return [
                    'error'      => false,
                    'batch'      => $batch,
                    'totalBatch' => $totalBatch,
                    'total'      => $total,
                ];
            }

            update_meta_cache('post', $linked_products);
            $codeStrings = [];
            foreach ($linked_products as $productId) {
                $code = get_post_meta($productId, 'hesabfaItemCode', true);
                if (hesabfa_Api::normalizeCode($code) !== '') {
                    $codeStrings[] = $code;
                }
            }

            $response = self::$hesabfaApi->itemGetItemsByCodes($codeStrings);

            if (!is_object($response) || empty($response->Success)) {
                hesabfaLogService::log([
                    "Error fetching Hesabfa items: " . hesabfa_Api::errorText($response)
                ]);
                return [
                    'error'      => true,
                    'batch'      => $batch,
                    'totalBatch' => $totalBatch,
                    'total'      => $total,
                ];
            }

            $items = $response->Result->List ?? [];
            $success = HesabfaProductSync::applyBatch($items, $linked_products);
            $missing = array_diff(array_map(['hesabfa_Api', 'normalizeCode'], $codeStrings), array_keys(hesabfa_Api::indexItemsByNormalizedCode($items)));
            if ($missing) {
                hesabfaLogService::writeLogStr('Missing item codes in product sync: ' . implode(',', $missing));
                $success = false;
            }
            return [
                'error'      => !$success,
                'batch'      => $batch,
                'totalBatch' => $totalBatch,
                'total'      => $total,
            ];

        } catch (Throwable $e) {
            hesabfaLogService::log([$e]);

            return [
                'error'      => true,
                'batch'      => $batch,
                'totalBatch' => $totalBatch,
                'total'      => $total,
            ];
        } finally {
            self::$performanceMonitor->end('Sync Products', [
                'linked' => isset($linked_products) ? count($linked_products) : 0,
            ]);
        }
    }

    public function getLinkedProducts($limit, $offset)
    {
        global $wpdb;

        $paged = (int) $limit > 0;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read one distinct page of linked product and variation IDs for the current sync.
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
            FROM %i p
            INNER JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = 'hesabfaItemCode'
            WHERE p.post_type IN ('product', 'product_variation')
              AND p.post_status NOT IN ('trash', 'auto-draft')
              AND pm.meta_value <> ''
            ORDER BY p.ID ASC LIMIT %d OFFSET %d",
            $wpdb->posts, $wpdb->postmeta,
            $paged ? (int) $limit : PHP_INT_MAX,
            $paged ? max(0, (int) $offset) : 0
        )));
    }

    public function getLinkedProductsCount()
    {
        global $wpdb;

        $changed = wp_cache_get_last_changed('posts');
        $cached = wp_cache_get('linked_product_count', 'hesabfa');
        if (is_array($cached) && $cached['changed'] === $changed) {
            return $cached['count'];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Count distinct linked IDs across both post types. Post and metadata changes invalidate this count.
        $count = $wpdb->get_var(
            "SELECT COUNT(DISTINCT p.ID)
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE p.post_type IN ('product', 'product_variation')
               AND p.post_status NOT IN ('trash', 'auto-draft')
               AND pm.meta_key = 'hesabfaItemCode' AND pm.meta_value <> ''"
        );
        if ($count !== null && !$wpdb->last_error) {
            wp_cache_set('linked_product_count', ['changed' => $changed, 'count' => (int) $count], 'hesabfa', 60);
        }
        return (int) $count;
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the actual legacy or HPOS schema before accessing an optional table.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($wpdb->last_error) {
            throw new RuntimeException('Cannot check link storage');
        }
        return $found === $table;
    }

    private static function deleteLinkRows(string $table, string $column, string $key, array $ids): int
    {
        global $wpdb;
        if (!$ids) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove one bounded ID batch. Both callers evict the affected metadata after successful writes.
        $removed = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE meta_key = %s AND %i IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
            array_merge([$table, $key, $column], $ids)
        ));
        if ($removed === false) {
            throw new RuntimeException('Cannot delete links');
        }
        return (int) $removed;
    }

    private static function invalidateLinkCaches(array $ids, string $column, bool $orders): void
    {
        if ($column === 'user_id') {
            wp_cache_delete_multiple($ids, 'user_meta');
            if (function_exists('wp_cache_set_users_last_changed')) {
                wp_cache_set_users_last_changed();
            }
            return;
        }
        if ($column === 'post_id') {
            wp_cache_delete_multiple($ids, 'post_meta');
            wp_cache_set_posts_last_changed();
        }
        if (!$orders) {
            return;
        }
        if ($column === 'order_id' && function_exists('wc_get_container')
            && method_exists(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class, 'clear_cached_data')) {
            wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class)->clear_cached_data($ids);
        }
        foreach ($ids as $id) {
            self::refreshOrderCache($id);
            if (is_callable(['WC_Order', 'generate_meta_cache_key'])) {
                wp_cache_delete(WC_Order::generate_meta_cache_key($id, 'orders'), 'orders');
            }
        }
        if (is_callable(['WC_Cache_Helper', 'invalidate_cache_group'])) {
            WC_Cache_Helper::invalidate_cache_group('orders');
        }
    }

    public function removeLinks($objectType, $mode, $fromId = 0, $toId = 0)
    {
        global $wpdb;

        if (!in_array($mode, ['all', 'range'], true)) {
            return ['success' => false, 'deleted' => 0, 'message' => 'Invalid removal mode'];
        }
        if ($mode === 'range') {
            if (!is_int($fromId) || !is_int($toId) || $fromId <= 0 || $toId < $fromId) {
                return ['success' => false, 'deleted' => 0, 'message' => 'Invalid ID range'];
            }
        }

        $sources = [];
        switch ($objectType) {
            case 'product':
                $sources[] = [$wpdb->postmeta, 'post_id', 'hesabfaItemCode'];
                break;
            case 'customer':
                $sources[] = [$wpdb->usermeta, 'user_id', 'hesabfaContactCode'];
                break;
            case 'order':
                $orderMeta = $wpdb->prefix . 'wc_orders_meta';
                try {
                    $hasHpos = self::tableExists($orderMeta);
                } catch (RuntimeException $e) {
                    return ['success' => false, 'deleted' => 0, 'message' => $e->getMessage()];
                }
                foreach (['orderhesabfaOrderCode', 'returnOrderhesabfaOrderCode'] as $key) {
                    $sources[] = [$wpdb->postmeta, 'post_id', $key];
                    if ($hasHpos) {
                        $sources[] = [$orderMeta, 'order_id', $key];
                    }
                }
                break;
            default:
                return ['success' => false, 'deleted' => 0, 'message' => 'Invalid object type'];
        }

        $deleted = 0;
        try {
            foreach ($sources as [$table, $column, $key]) {
                $next = $mode === 'range' ? $fromId : 0;
                $end = $mode === 'range' ? $toId : PHP_INT_MAX;
                do {
                    // Read fresh IDs in bounded pages so only affected metadata caches are invalidated.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Select the current affected IDs before deletion so cache eviction matches exactly this page.
                    $ids = $wpdb->get_col($wpdb->prepare(
                        'SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND %i BETWEEN %d AND %d ORDER BY %i ASC LIMIT 500',
                        $column, $table, $key, $column, $next, $end, $column
                    ));
                    if ($wpdb->last_error) {
                        throw new RuntimeException('Cannot list links');
                    }
                    if (!$ids) {
                        break;
                    }
                    $ids = array_map('intval', $ids);
                    $removed = self::deleteLinkRows($table, $column, $key, $ids);
                    $deleted += $removed;
                    self::invalidateLinkCaches($ids, $column, $objectType === 'order');
                    $last = end($ids);
                    if ($last >= $end || count($ids) < 500) {
                        break;
                    }
                    $next = $last + 1;
                } while ($next <= $end);
            }
        } catch (Throwable $e) {
            hesabfaLogService::exception('Remove links', $e);
            return ['success' => false, 'deleted' => $deleted, 'message' => 'Could not finish removing links'];
        }

        hesabfaLogService::writeLogStr(
            "Remove links. Object: {$objectType}. Mode: {$mode}"
            . ($mode === 'range' ? " ({$fromId} - {$toId})" : '')
            . ". Rows removed: {$deleted}"
        );

        return ['success' => true, 'deleted' => $deleted, 'message' => ''];
    }

    public function migrateLegacyLinks(int $batch)
    {
        global $wpdb;

        $legacyTable = $wpdb->prefix . 'ssbhesabfa';
        $batch = max(1, (int) $batch);
        $perPage = max(50, (int) apply_filters('hesabfa_migrate_legacy_links_per_page', 300));

        // Each response describes only the rows processed by this request.
        $stats = ['product' => 0, 'customer' => 0, 'order' => 0, 'returnOrder' => 0, 'skipped' => 0];

        if (!self::tableExists($legacyTable)) {
            return [
                'Success' => true,
                'Batch' => 1,
                'TotalBatch' => 1,
                'Total' => 0,
                'Stats' => $stats,
                'Message' => 'no_legacy_table',
            ];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The active row count in the legacy table determines the valid migration pages.
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE active = 1', $legacyTable));
        $totalBatch = max(1, (int) ceil($total / $perPage));
        if ($batch > $totalBatch) {
            return ['Success' => false];
        }

        if ($total === 0) {
            return [
                'Success' => true,
                'Batch' => 1,
                'TotalBatch' => 1,
                'Total' => 0,
                'Stats' => $stats,
                'Message' => 'no_legacy_links',
            ];
        }

        $offset = ($batch - 1) * $perPage;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded page of the legacy table in primary key order for this migration.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT obj_type, id_hesabfa, id_ps, id_ps_attribute
             FROM %i
             WHERE active = 1
             ORDER BY id ASC
             LIMIT %d OFFSET %d",
            $legacyTable,
            $perPage,
            $offset
        ));

        $stats = $this->applyLegacyLinksBatch($rows, $stats);

        hesabfaLogService::writeLogStr(
            "Migrate legacy links - Batch {$batch} of {$totalBatch}. " .
            "Products: {$stats['product']}, Customers: {$stats['customer']}, " .
            "Orders: {$stats['order']}, Return orders: {$stats['returnOrder']}, Skipped: {$stats['skipped']}"
        );

        return [
            'Success' => true,
            'Batch' => $batch,
            'TotalBatch' => $totalBatch,
            'Total' => $total,
            'Stats' => $stats,
        ];
    }

    private function withoutExistingLinks(array $targets, string $table, string $objectColumn, string $metaKey, array &$stats): array
    {
        if (empty($targets)) {
            return $targets;
        }
        global $wpdb;
        $ids = array_map('intval', array_keys($targets));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify existing mappings in the target store immediately before migrating each batch.
        $linked = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value <> '' AND %i IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")",
            array_merge(array($objectColumn, $table, $metaKey, $objectColumn), $ids)
        )));
        if ($wpdb->last_error) {
            throw new RuntimeException('Cannot verify current links');
        }
        if (!empty($linked)) {
            $stats['skipped'] += count($linked);
            $targets = array_diff_key($targets, array_flip($linked));
        }
        return $targets;
    }

    private function applyLegacyLinksBatch(array $rows, array $stats)
    {
        global $wpdb;

        if (empty($rows)) {
            return $stats;
        }

        $simpleProducts = [];
        $variations = [];
        $customers = [];
        $orders = [];
        $returnOrders = [];

        foreach ($rows as $row) {
            $idPs = (int) $row->id_ps;
            $idAttribute = (int) $row->id_ps_attribute;

            $code = trim((string) $row->id_hesabfa);

            if ($idPs <= 0 || $code === '' || ltrim($code, '0') === '') {
                $stats['skipped']++;
                continue;
            }

            switch ($row->obj_type) {
                case 'product':
                    if ($idAttribute > 0) {
                        $variations[$idAttribute] = ['parent' => $idPs, 'code' => $code];
                    } else {
                        $simpleProducts[$idPs] = $code;
                    }
                    break;
                case 'customer':
                    $customers[$idPs] = $code;
                    break;
                case 'order':
                    $orders[$idPs] = $code;
                    break;
                case 'returnOrder':
                    $returnOrders[$idPs] = $code;
                    break;
                default:
                    $stats['skipped']++;
                    break;
            }
        }

        if (!empty($simpleProducts)) {
            $validIds = $this->filterExistingPostIds(array_keys($simpleProducts), ['product']);
            $stats['skipped'] += count($simpleProducts) - count($validIds);
            $targets = array_intersect_key($simpleProducts, array_flip($validIds));
            $targets = $this->withoutExistingLinks($targets, $wpdb->postmeta, 'post_id', 'hesabfaItemCode', $stats);
            if (!empty($targets)) {
                $stats['product'] += $this->bulkUpsertPostMeta('hesabfaItemCode', $targets);
            }
        }

        if (!empty($variations)) {
            $parents = $this->getPostParents(array_keys($variations), 'product_variation');
            $targets = [];
            foreach ($variations as $variationId => $data) {
                if (isset($parents[$variationId]) && $parents[$variationId] === $data['parent']) {
                    $targets[$variationId] = $data['code'];
                } else {
                    $stats['skipped']++;
                }
            }
            $targets = $this->withoutExistingLinks($targets, $wpdb->postmeta, 'post_id', 'hesabfaItemCode', $stats);
            if (!empty($targets)) {
                $stats['product'] += $this->bulkUpsertPostMeta('hesabfaItemCode', $targets);
            }
        }

        if (!empty($customers)) {
            $validIds = $this->filterExistingUserIds(array_keys($customers));
            $stats['skipped'] += count($customers) - count($validIds);
            $targets = array_intersect_key($customers, array_flip($validIds));
            $targets = $this->withoutExistingLinks($targets, $wpdb->usermeta, 'user_id', 'hesabfaContactCode', $stats);
            if (!empty($targets)) {
                $stats['customer'] += $this->bulkUpsertUserMeta('hesabfaContactCode', $targets);
            }
        }

        if (!empty($orders) || !empty($returnOrders)) {
            $allOrderIds = array_unique(array_merge(array_keys($orders), array_keys($returnOrders)));
            [$legacyOrderIds, $hposOrderIds] = $this->splitOrderIdsByStorage($allOrderIds);

            foreach ([
                ['orderhesabfaOrderCode', $orders, 'order'],
                ['returnOrderhesabfaOrderCode', $returnOrders, 'returnOrder'],
            ] as [$metaKey, $targets, $statKey]) {
                if (empty($targets)) {
                    continue;
                }

                $legacyTargets = array_intersect_key($targets, array_flip($legacyOrderIds));
                $hposTargets = array_intersect_key($targets, array_flip($hposOrderIds));

                $stats['skipped'] += count(array_diff_key($targets, $legacyTargets, $hposTargets));

                $legacyTargets = $this->withoutExistingLinks($legacyTargets, $wpdb->postmeta, 'post_id', $metaKey, $stats);
                $hposTargets = $this->withoutExistingLinks($hposTargets, $wpdb->prefix . 'wc_orders_meta', 'order_id', $metaKey, $stats);

                if (!empty($legacyTargets)) {
                    $stats[$statKey] += $this->bulkUpsertPostMeta($metaKey, $legacyTargets);
                }
                if (!empty($hposTargets)) {
                    $stats[$statKey] += $this->bulkUpsertOrdersMeta($metaKey, $hposTargets);
                }
            }
        }

        return $stats;
    }

    private function filterExistingPostIds(array $ids, array $postTypes): array
    {
        return array_keys($this->getPostParents($ids, $postTypes));
    }

    private function getPostParents(array $ids, $postType): array
    {
        $ids = wp_parse_id_list($ids);
        if (!$ids) {
            return [];
        }
        // Only validate this migration batch. Include non-public products and registered order statuses.
        $parents = get_posts([
            'post_type' => $postType,
            'post_status' => array_values(array_diff(get_post_stati(), ['trash'])),
            'include' => $ids,
            'fields' => 'id=>parent',
            'orderby' => 'none',
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);
        return array_map('intval', $parents);
    }

    private function filterExistingUserIds(array $ids): array
    {
        $ids = wp_parse_id_list($ids);
        if (!$ids) {
            return [];
        }
        return array_map('intval', get_users([
            'blog_id' => 0,
            'include' => $ids,
            'fields' => 'ID',
            'orderby' => 'none',
            'count_total' => false,
        ]));
    }

    private function splitOrderIdsByStorage(array $ids)
    {
        global $wpdb;

        $ids = array_values(array_unique(array_map('absint', $ids)));
        if (empty($ids)) {
            return [[], []];
        }

        $legacyIds = $this->filterExistingPostIds($ids, ['shop_order', 'shop_order_refund']);
        $hposIds = [];
        $ordersTable = $wpdb->prefix . 'wc_orders';
        if (self::tableExists($ordersTable)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check physical HPOS rows even when WooCommerce currently reads from the posts table.
            $hposIds = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM %i WHERE id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")",
                array_merge([$ordersTable], $ids)
            )));
        }

        return [$legacyIds, $hposIds];
    }

    private function bulkUpsertMeta($table, $objectColumn, $metaKey, array $targets)
    {
        global $wpdb;

        $ids = array_map('absint', array_keys($targets));
        if (empty($ids)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Start the transaction on the connection that will replace the legacy link rows.
        if ($wpdb->query('START TRANSACTION') === false) {
            return 0;
        }

        try {
            self::deleteLinkRows($table, $objectColumn, $metaKey, $ids);

            $params = [$table, $objectColumn];
            foreach ($targets as $objectId => $value) {
                $params[] = (int) $objectId;
                $params[] = $metaKey;
                $params[] = $value;
            }

            // Two identifiers plus three bound values per row. The scanner counts the repeated tuple only once.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bind two identifiers and three values per target in one insert. Invalidate affected caches after commit.
            $result = $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (%i, meta_key, meta_value) VALUES " . implode(', ', array_fill(0, count($targets), '(%d, %s, %s)')),
                $params
            ));

            if ($result !== count($targets)) {
                throw new RuntimeException('Could not insert all link rows');
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the actual commit result before invalidating link caches.
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Cannot commit link updates');
            }
        } catch (Throwable $e) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back this connection if either the delete or the insert fails.
            $wpdb->query('ROLLBACK');
            hesabfaLogService::log(['Migrate legacy links - bulk upsert failed: ' . $e->getMessage()]);
            return 0;
        }

        self::invalidateLinkCaches($ids, $objectColumn, in_array($metaKey, ['orderhesabfaOrderCode', 'returnOrderhesabfaOrderCode'], true));
        return count($targets);
    }

    private function bulkUpsertPostMeta($metaKey, array $targets)
    {
        global $wpdb;
        return $this->bulkUpsertMeta($wpdb->postmeta, 'post_id', $metaKey, $targets);
    }

    private function bulkUpsertUserMeta($metaKey, array $targets)
    {
        global $wpdb;
        return $this->bulkUpsertMeta($wpdb->usermeta, 'user_id', $metaKey, $targets);
    }

    private function bulkUpsertOrdersMeta($metaKey, array $targets)
    {
        global $wpdb;
        return $this->bulkUpsertMeta($wpdb->prefix . 'wc_orders_meta', 'order_id', $metaKey, $targets);
    }

    private function countLinkedProducts()
    {
        return $this->getLinkedProductsCount();
    }

    private function pushLinkedProductsToHesabfa(array $ids, string $batchLabel)
    {
        self::$performanceMonitor->start(
            'Update Products In Hesabfa Based On Store',
            ['requested' => count($ids)]
        );

        try {
            $items = [];
            $sentProductIds = [];

            foreach ($ids as $id) {
                $product = wc_get_product($id);

                if (!$product) {
                    continue;
                }

                if ($product->get_status() === 'draft') {
                    continue;
                }

                if ($product->is_type('variation')) {
                    $parentId = $product->get_parent_id();
                    $parentProduct = wc_get_product($parentId);

                    if (!$parentProduct) {
                        continue;
                    }

                    $items[] = hesabfaItemService::mapProductVariation(
                        $parentProduct,
                        $product,
                        $parentId
                    );
                } else {
                    $items[] = hesabfaItemService::mapProduct($product, $id);
                }
                $sentProductIds[] = $id;
            }

            if (empty($items)) {
                return 0;
            }

            $response = self::$hesabfaApi->itemBatchSave($items);
            $apiSuccess = !empty($response->Success);
            $savedItems = $response->Result ?? null;
            $returnedCount = is_array($savedItems) ? count($savedItems) : null;

            if ($apiSuccess && $returnedCount === count($items)) {
                $this->linkItemCodes($savedItems);

                return $returnedCount;
            }

            $details = 'Sent: ' . count($items) . '. Returned: ' . ($returnedCount ?? 'unknown')
                . '. Result type: ' . gettype($savedItems) . '.';
            if ($apiSuccess) {
                $reason = 'Hesabfa reported success with an incomplete batch response.';
                if (is_array($savedItems)) {
                    $details .= $this->describeUnconfirmedProductUpdates($items, $sentProductIds, $savedItems);
                }
            } else {
                $reason = 'Hesabfa batch save failed.';
                $apiError = hesabfa_Api::errorText($response);
                if ($apiError !== '' && $apiError !== '0') {
                    $reason .= ' API error: ' . $apiError . '.';
                }
            }
            hesabfaLogService::writeLogStr("{$batchLabel} - Error: {$reason} {$details}");
            return false;

        } catch (Throwable $e) {
            hesabfaLogService::writeLogStr("{$batchLabel} - Error: " . $e->getMessage());

            return false;
        } finally {
            self::$performanceMonitor->end('Update Products In Hesabfa Based On Store', [
                'count'   => isset($items) ? count($items) : 0,
                'usedJob' => false,
            ]);
        }
    }

    private function describeUnconfirmedProductUpdates(array $items, array $productIds, array $savedItems): string
    {
        $sentByCode = [];
        foreach ($items as $index => $item) {
            $code = hesabfa_Api::normalizeCode($item->Code);
            $sentByCode[$code][] = $productIds[$index];
        }

        $returnedByCode = [];
        $rowsWithoutCode = 0;
        foreach ($savedItems as $item) {
            $rawCode = $item->Code ?? $item->code ?? '';
            $code = is_scalar($rawCode) ? hesabfa_Api::normalizeCode($rawCode) : '';
            if ($code === '') {
                $rowsWithoutCode++;
                continue;
            }
            $returnedByCode[$code] = ($returnedByCode[$code] ?? 0) + 1;
        }

        $details = '';
        foreach ($sentByCode as $code => $ids) {
            $returned = $returnedByCode[$code] ?? 0;
            $sent = count($ids);
            if ($returned < $sent) {
                $codeLabel = $code === '' ? '(empty)' : wp_json_encode((string) $code);
                $details .= ' Unconfirmed Hesabfa code ' . $codeLabel . ' (WooCommerce IDs: '
                    . implode(', ', $ids) . "; sent: {$sent}, returned: {$returned}).";
            }
        }
        if ($rowsWithoutCode > 0) {
            $details .= " Returned rows without an item code: {$rowsWithoutCode}.";
        }

        return $details;
    }

    public function updateProductsInHesabfaBasedOnStore($batch, $totalBatch, $total)
    {
        try {
            $perPage = min(self::JOB_ITEM_THRESHOLD, max(1, (int) apply_filters('hesabfa_update_products_per_page', 50)));

            if ($batch == 1) {
                $pending = $this->resolvePendingJobs('item');
                if ($pending !== '') {
                    return [
                        'error' => true,
                        'message' => $pending,
                    ];
                }

                $total = $this->getLinkedProductsCount();
                $totalBatch = max(1, (int) ceil($total / $perPage));
            }

            $batchLabel = "Update Products In Hesabfa Based On Store - Batch {$batch} of {$totalBatch}";
            hesabfaLogService::writeLogStr($batchLabel);

            $offset = ($batch - 1) * $perPage;
            $productIds = $this->getLinkedProducts($perPage, $offset);

            if (empty($productIds)) {
                return [
                    'error'       => false,
                    'batch'       => (int) $batch,
                    'totalBatch'  => (int) $totalBatch,
                    'total'       => (int) $total,
                    'updateCount' => 0,
                ];
            }

            $result = $this->pushLinkedProductsToHesabfa($productIds, $batchLabel);

            return [
                'error'       => $result === false,
                'batch'       => (int) $batch,
                'totalBatch'  => (int) $totalBatch,
                'total'       => (int) $total,
                'updateCount' => $result === false ? 0 : $result,
            ];

        } catch (Throwable $e) {
            hesabfaLogService::writeLogStr(
                "Update Products In Hesabfa Based On Store - Batch {$batch} of {$totalBatch} - Error: " . $e->getMessage()
            );

            return [
                'error'      => true,
                'batch'      => (int) $batch,
                'totalBatch' => (int) $totalBatch,
                'total'      => (int) $total,
            ];
        }
    }
    public function cleanLogFile()
    {
        hesabfaLogService::clearLog();
        return true;
    }

    public static function setItemChanges($item): bool
    {
        return HesabfaProductSync::applyBatch([$item]);
    }

    public static function applyItemPriceAndQuantity($product, $item, $id_attribute, $id_product, bool $force = false): array
    {
        if (!$product || (int) $product->get_id() !== (int) ($id_attribute ?: $id_product)) {
            return ['error' => true];
        }
        return HesabfaProductSync::apply($product, $item, $force);
    }

	function SaveAdditionalFieldsMeta($id_order, $additionalFields) {
		$order = wc_get_order($id_order);
		if (!$order) return;

        foreach (['nationalCode' => 'national_code', 'economicCode' => 'economic_code', 'registrationNumber' => 'registeration_number', 'website' => 'website', 'phone' => 'phone'] as $name => $meta) {
            if (isset($additionalFields[$name]) && is_scalar($additionalFields[$name])) {
                $order->update_meta_data('_billing_hesabfa_' . $meta, $additionalFields[$name]);
            }
        }
		$order->save_meta_data();
	}
    public static function lastSaveUsedJob(): bool { return self::$lastSaveUsedJob; }

    function get_state_city_term_name( $term_id ) {
        $term_id = (int) $term_id;

        if ( $term_id <= 0 )
            return null;

        $term = get_term( $term_id, 'state_city' );

        if ( is_wp_error( $term ) || ! $term )
            return null;

        return $term->name;
    }

    public function convertStateNameToPersian($input) {
        $persianStates = [
            'KHZ' => 'خوزستان',
            'THR' => 'تهران',
            'ILM' => 'ایلام',
            'BHR' => 'بوشهر',
            'ADL' => 'اردبیل',
            'ESF' => 'اصفهان',
            'YZD' => 'یزد',
            'KRH' => 'کرمانشاه',
            'KRN' => 'کرمان',
            'HDN' => 'همدان',
            'GZN' => 'قزوین',
            'ZJN' => 'زنجان',
            'LRS' => 'لرستان',
            'ABZ' => 'البرز',
            'EAZ' => 'آذربایجان شرقی',
            'WAZ' => 'آذربایجان غربی',
            'CHB' => 'چهارمحال و بختیاری',
            'SKH' => 'خراسان جنوبی',
            'RKH' => 'خراسان رضوی',
            'NKH' => 'خراسان شمالی',
            'SMN' => 'سمنان',
            'FRS' => 'فارس',
            'QHM' => 'قم',
            'KRD' => 'کردستان',
            'KBD' => 'کهگیلویه و بویراحمد',
            'GLS' => 'گلستان',
            'GIL' => 'گیلان',
            'MZN' => 'مازندران',
            'MKZ' => 'مرکزی',
            'HRZ' => 'هرمزگان',
            'SBN' => 'سیستان و بلوچستان'
        ];

        if (in_array($input, $persianStates))
            return $input;

        if (is_string($input) && strlen($input) === 3 && array_key_exists($input, $persianStates))
            return $persianStates[$input];

        return $input;
    }
}

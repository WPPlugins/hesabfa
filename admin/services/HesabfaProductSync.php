<?php

if (!defined('ABSPATH')) {
    exit;
}

final class HesabfaProductSync
{
    private static $saving = [];
    private static $parents = [];
    private $changedParents = [];

    public static function isSaving(int $id): bool
    {
        return isset(self::$saving[$id]) || (isset(self::$parents[$id]) && doing_action('shutdown'));
    }

    public static function applyBatch(array $items, ?array $allowedIds = null, bool $reportWebhook = false): bool
    {
        if (!$items || (get_option('hesabfa_item_update_quantity') !== 'yes' && get_option('hesabfa_item_update_price') !== 'yes')) {
            return true;
        }

        $batch = new self();
        $reportStock = $reportWebhook && get_option('hesabfa_item_update_quantity') === 'yes';
        $linked = $unmanaged = $updated = $unchanged = 0;
        $byCode = [];
        $success = true;
        foreach ($items as $item) {
            $key = hesabfa_Api::normalizeCode($item->Code ?? null);
            if ($key === '') {
                $success = false;
                continue;
            }
            if (($item->ItemType ?? 0) != 0) {
                continue;
            }
            if (isset($byCode[$key]) && ($byCode[$key]->Id ?? null) !== ($item->Id ?? null)) {
                $byCode[$key] = false;
                hesabfaLogService::writeLogStr("Ambiguous Hesabfa code $key, skipped.");
                continue;
            }
            $byCode[$key] = $item;
        }

        $allowed = $allowedIds === null ? null : array_fill_keys($allowedIds, true);
        foreach (array_chunk(array_filter($byCode), 100, true) as $chunk) {
            try {
                $links = self::links($chunk);
                $matched = [];
                foreach ($chunk as $key => $item) {
                    $ids = $links[$key] ?? [];
                    if (count($ids) > 1) {
                        hesabfaLogService::writeLogStr("Duplicate link for Hesabfa code $key on products " . implode(',', $ids) . ', skipped.');
                        continue;
                    }
                    if ($ids && ($allowed === null || isset($allowed[$ids[0]]))) {
                        $matched[$ids[0]] = $item;
                    }
                }
                if (!$matched) {
                    continue;
                }

                $linked += count($matched);
                update_meta_cache('post', array_keys($matched));
                $stock = get_option('hesabfa_item_update_quantity') === 'yes' ? self::quantities($matched) : [];
                foreach ($matched as $id => $item) {
                    try {
                        $product = wc_get_product($id);
                        $result = $batch->updateProduct($product, $item, false, $stock);
                        if (!empty($result['error'])) {
                            $success = false;
                        } elseif ($reportStock) {
                            if (isset($result['newQuantity'])) {
                                ++$updated;
                            } elseif (!$product->get_manage_stock() || $product->get_manage_stock() === 'parent') {
                                ++$unmanaged;
                            } else {
                                ++$unchanged;
                            }
                        }
                    } catch (Throwable $e) {
                        $success = false;
                        hesabfaLogService::exception("Sync product $id", $e);
                    }
                }
            } catch (Throwable $e) {
                $success = false;
                hesabfaLogService::exception('Sync batch', $e);
            }
        }
        if ($reportStock) {
            $count = count($byCode);
            hesabfaLogService::writeLogStr("Hesabfa Webhook: stock codes $count, linked $linked, updated $updated, unchanged $unchanged, unmanaged or inherited $unmanaged.");
        }
        return $batch->syncParents() && $success;
    }

    public function syncParents(): bool
    {
        $success = true;
        foreach (array_keys($this->changedParents) as $parent) {
            self::$saving[$parent] = true;
            try {
                if (!WC_Product_Variable::sync($parent)) {
                    $success = false;
                }
            } catch (Throwable $e) {
                $success = false;
                hesabfaLogService::exception("Sync variable product $parent", $e);
            } finally {
                unset(self::$saving[$parent]);
            }
        }
        $this->changedParents = [];
        return $success;
    }

    public static function links(array $items): array
    {
        global $wpdb;
        $codes = [];
        foreach ($items as $item) {
            array_push($codes, ...hesabfa_Api::codeVariants($item->Code));
        }
        $codes = array_values(array_unique($codes));
        if (!$codes) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Resolve current item-to-variation mappings in one batch before applying incoming changes.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = 'hesabfaItemCode' AND pm.meta_value IN (" . implode(',', array_fill(0, count($codes), '%s')) . ")
               AND p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')",
            $codes
        ));
        if ($wpdb->last_error || !is_array($rows)) {
            throw new RuntimeException('Cannot read product links');
        }
        $links = [];
        foreach ($rows as $row) {
            $links[hesabfa_Api::normalizeCode($row->meta_value)][] = (int) $row->post_id;
        }
        return $links;
    }

    public static function quantities(array $items, bool $requireResponse = false): array
    {
        $value = get_option('hesabfa_item_update_quantity_based_on', '-1');
        if (!is_string($value) && !is_int($value)) {
            return [];
        }
        $warehouse = (string) $value;
        if ($warehouse === '') {
            $warehouse = '-1';
        }
        $stock = $missing = [];
        foreach ($items as $item) {
            $key = hesabfa_Api::normalizeCode($item->Code ?? null);
            if ($key === '' || ($item->ItemType ?? 0) != 0) {
                continue;
            }
            if ($warehouse === '-1' && self::validNumber($item->Stock ?? null)) {
                $stock[$key] = (float) $item->Stock;
            } else {
                $missing[$key] = (string) $item->Code;
            }
        }

        foreach (array_chunk(array_values($missing), 100) as $codes) {
            $response = (new hesabfa_Api())->itemGetQuantity($warehouse, $codes);
            $rows = $response->Result->List ?? $response->Result ?? null;
            if (empty($response->Success) || !is_array($rows)) {
                hesabfaLogService::writeLogStr("Warehouse $warehouse lookup failed. " . hesabfa_Api::errorText($response));
                if ($requireResponse) {
                    throw new RuntimeException('Warehouse data unavailable');
                }
                continue;
            }
            foreach ($rows as $row) {
                $key = hesabfa_Api::normalizeCode($row->Code ?? null);
                $value = $row->Quantity ?? $row->Stock ?? null;
                if (isset($missing[$key]) && self::validNumber($value)) {
                    $stock[$key] = (float) $value;
                }
            }
        }
        return $stock;
    }

    private static function validNumber($value): bool
    {
        return is_numeric($value) && is_finite((float) $value);
    }

    public static function apply($product, $item, bool $force = false): array
    {
        $batch = new self();
        $result = $batch->updateProduct($product, $item, $force);
        if (!$batch->syncParents()) {
            $result['error'] = true;
        }
        return $result;
    }

    public function updateProduct($product, $item, bool $force = false, ?array $stock = null, ?array $fields = null): array
    {
        if (!$product || !is_object($item)) {
            return ['error' => true];
        }
        $id = 0;
        $result = [];
        try {
            $id = (int) $product->get_id();
            $key = hesabfa_Api::normalizeCode($item->Code ?? null);
            $linked = get_post_meta($id, 'hesabfaItemCode', true);
            if (!$id || $key === '' || !hesabfa_Api::codesMatch($linked, $key) || isset(self::$saving[$id])) {
                return ['error' => true];
            }
            $save = false;
            $force = $force && $fields === null;
            $priceRequested = $fields === null || !empty($fields['price']);
            $stockRequested = $fields === null || !empty($fields['stock']);
            if ($force || ($priceRequested && get_option('hesabfa_item_update_price') === 'yes')) {
                $save = self::price($product, $item, $result);
            }
            if (($force || ($stockRequested && get_option('hesabfa_item_update_quantity') === 'yes'))
                && $product->get_manage_stock() && $product->get_manage_stock() !== 'parent') {
                $stock = $stock ?? self::quantities([$item]);
                if (!isset($stock[$key])) {
                    $result['error'] = true;
                    hesabfaLogService::writeLogStr("Missing quantity for item $key, stock unchanged.");
                } else {
                    $quantity = wc_stock_amount($stock[$key]);
                    $old = $product->get_stock_quantity('edit');
                    if ($old === null || (float) $old !== (float) $quantity) {
                        $product->set_stock_quantity($quantity);
                        $product->set_stock_status($quantity > 0 ? 'instock' : 'outofstock');
                        $result['newQuantity'] = $quantity;
                        $save = true;
                    }
                }
            }

            if ($save) {
                $parent = (int) $product->get_parent_id();
                self::$saving[$id] = true;
                if ($parent > 0) {
                    self::$parents[$parent] = true;
                    self::$saving[$parent] = true;
                }
                try {
                    if (!$product->save()) {
                        throw new RuntimeException('Product not saved');
                    }
                    if ($parent > 0 && class_exists('WC_Product_Variable')) {
                        $this->changedParents[$parent] = true;
                    }
                } finally {
                    unset(self::$saving[$id], self::$saving[$parent]);
                }
            }
            if ($fields === null && $linked !== (string) $item->Code) {
                update_post_meta($id, 'hesabfaItemCode', sanitize_text_field((string) $item->Code), $linked);
            }
            if ($result && empty($result['error'])) {
                hesabfaLogService::writeLogStr("Product $id updated from Hesabfa code $key. " . wp_json_encode($result));
            }
            return $result;
        } catch (Throwable $e) {
            hesabfaLogService::exception("Save product $id", $e);
            return ['error' => true];
        }
    }

    public static function targetPrice($item)
    {
        $price = hesabfaItemService::getPriceFromItem($item);
        if (!self::validNumber($price) || (float) $price < 0) {
            return null;
        }
        return hesabfa_Admin_Functions::getPriceInWooCommerceDefaultCurrency($price);
    }

    public static function samePrice($old, $price): bool
    {
        return $old !== '' && $old !== null && round((float) $old, 4) === round((float) $price, 4);
    }

    private static function price($product, $item, array &$result): bool
    {
        $price = self::targetPrice($item);
        if ($price === null) {
            $result['error'] = true;
            hesabfaLogService::writeLogStr("Missing price for item {$item->Code}, price unchanged.");
            return false;
        }
        $variable = $product->is_type('variable');
        $old = $variable ? hesabfaItemService::getBaseRegularPrice($product) : $product->get_regular_price('edit');
        if (self::samePrice($old, $price)) {
            return false;
        }
        if ($variable) {
            if (!update_post_meta($product->get_id(), hesabfaItemService::BASE_PRICE_META, wc_format_decimal($price))) {
                $result['error'] = true;
                return false;
            }
            $result['newPrice'] = $price;
            return false;
        }
        $product->set_regular_price($price);
        $result['newPrice'] = $price;
        $sale = $product->get_sale_price('edit');
        if ($sale === '' || $sale === null) {
            return true;
        }
        $mode = get_option('hesabfa_item_update_sale_price', '0');
        $mode = is_scalar($mode) ? (string) $mode : '0';
        $updated = $sale;
        if ($mode === '2' && (float) $old > 0) {
            $updated = wc_format_decimal((float) $sale * (float) $price / (float) $old, wc_get_price_decimals(), true);
        }
        if ($mode === '1' || (float) $updated >= (float) $price) {
            $updated = '';
        }
        if ($updated !== $sale) {
            $product->set_sale_price($updated);
            $result['newSalePrice'] = $updated;
        }
        return true;
    }
}

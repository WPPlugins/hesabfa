<?php

if (!defined('ABSPATH')) {
    exit;
}

final class HesabfaProductComparison
{
    private const BATCH_SIZE = 50;
    public const UPDATE_SIZE = 20;
    private const INTERVAL = 5;
    private const NEXT_BATCH = 'hesabfa_compare_after';

    private static function enabled(): array
    {
        return [
            'price' => get_option('hesabfa_item_update_price', 'no') === 'yes',
            'stock' => get_option('hesabfa_item_update_quantity', 'no') === 'yes',
        ];
    }

    private static function context(): string
    {
        return wp_hash(wp_json_encode([
            get_current_blog_id(), get_current_user_id(), self::enabled(),
            get_option('hesabfa_account_api'),
            get_option('hesabfa_api_address'),
            get_option('hesabfa_item_update_sale_price', '0'),
            get_woocommerce_currency(),
            get_option('hesabfa_hesabfa_default_currency'),
            hesabfaItemService::getSelectedPriceListTitle(),
            get_option('hesabfa_item_update_quantity_based_on', '-1'),
        ]));
    }

    private static function token(string $context, array $product, string $field): string
    {
        return wp_hash(wp_json_encode([
            $context, $product['id'], $product['key'], $field, $product[$field], $product['editId'],
        ]));
    }

    private static function paced(callable $work): array
    {
        $delay = hesabfa_Api::retryAfter();
        if ($delay) {
            return ['state' => 'limit', 'retryAfter' => $delay];
        }
        $delay = (int) get_transient(self::NEXT_BATCH) - time();
        if ($delay > 0) {
            return ['state' => 'wait', 'retryAfter' => $delay];
        }

        $started = microtime(true);
        $interval = self::INTERVAL;
        try {
            $result = $work();
            $interval = max(self::INTERVAL, min(60, (int) ceil(2 * (microtime(true) - $started))));
            return $result + ['retryAfter' => $interval];
        } catch (Throwable $error) {
            $delay = hesabfa_Api::retryAfter();
            if ($delay) {
                return ['state' => 'limit', 'retryAfter' => $delay];
            }
            hesabfaLogService::exception('Product comparison', $error);
            return ['state' => 'error'];
        } finally {
            set_transient(self::NEXT_BATCH, time() + $interval, $interval);
        }
    }

    public static function page(int $cursor, string $context): array
    {
        $current = self::context();
        if ($cursor && !hash_equals($current, $context)) {
            return ['state' => 'restart'];
        }
        return self::paced(static function () use ($cursor, $current) {
            $links = self::linksAfter($cursor);
            $done = count($links) <= self::BATCH_SIZE;
            if (!$done) {
                array_pop($links);
            }
            $products = $links ? self::readProducts($links) : [];
            return [
                'state' => 'ok',
                'cursor' => $links ? (int) end($links)->meta_id : $cursor,
                'context' => $current,
                'enabled' => self::enabled(),
                'updateSize' => self::UPDATE_SIZE,
                'done' => $done,
                'processed' => count($products),
                'rows' => $products ? self::differences($products, $current) : [],
            ];
        });
    }

    public static function apply(array $rows, string $mode, string $context): array
    {
        if (!current_user_can('manage_woocommerce') || !get_option('hesabfa_live_mode') || !get_option('hesabfa_account_api')) {
            return ['state' => 'blocked'];
        }
        if (!$rows || count($rows) > self::UPDATE_SIZE || !in_array($mode, ['price', 'stock', 'both'], true)) {
            return ['state' => 'invalid'];
        }
        $enabled = self::enabled();
        if (($mode !== 'stock' && !$enabled['price']) || ($mode !== 'price' && !$enabled['stock'])) {
            return ['state' => 'blocked'];
        }
        if (!hash_equals(self::context(), $context)) {
            return ['state' => 'restart'];
        }
        $requests = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || $row['id'] < 1 || isset($requests[$row['id']])
                || array_diff(array_keys($row), ['id', 'price', 'stock']) || count($row) < 2) {
                return ['state' => 'invalid'];
            }
            foreach (['price', 'stock'] as $field) {
                if (array_key_exists($field, $row) && (($mode !== 'both' && $mode !== $field)
                    || !is_string($row[$field]) || $row[$field] === '' || sanitize_text_field($row[$field]) !== $row[$field])) {
                    return ['state' => 'invalid'];
                }
            }
            $requests[$row['id']] = $row;
        }

        return self::paced(static function () use ($requests, $context) {
            $results = [];
            foreach ($requests as $id => $request) {
                $results[$id] = ['id' => $id, 'state' => 'skipped'];
            }
            $targets = self::verifiedProducts($requests, $context);
            if (!$targets) {
                return ['state' => 'ok', 'results' => array_values($results)];
            }
            [$items, $stock] = self::remoteValues($targets);
            $items = array_filter($items);
            if (!$items) {
                return ['state' => 'ok', 'results' => array_values($results)];
            }
            $requests = array_intersect_key($requests, $targets);
            $state = 'restart';
            $locked = hesabfa_Admin_Functions::withSyncLock(static function () use (
                $requests, $context, $items, $stock, &$results, &$state
            ) {
                if (!self::settingsCurrent($context)) {
                    return true;
                }
                try {
                    $fresh = self::verifiedProducts($requests, $context);
                    self::writeProducts($fresh, $items, $stock, $results);
                    $state = 'ok';
                } catch (Throwable $error) {
                    hesabfaLogService::exception('Verify product corrections', $error);
                    $state = 'error';
                }
                return true;
            }, true);
            if (!$locked || $state !== 'ok') {
                return ['state' => $locked ? $state : 'busy'];
            }
            return ['state' => 'ok', 'results' => array_values($results)];
        });
    }

    private static function settingsCurrent(string $context): bool
    {
        global $wpdb;
        if (!hash_equals(self::context(), $context)) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck persisted switches after remote reads so a concurrent settings change stops writes.
        $settings = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM %i WHERE option_name IN
            ('hesabfa_item_update_price','hesabfa_item_update_quantity','hesabfa_account_api','hesabfa_live_mode')",
            $wpdb->options
        ));
        if ($wpdb->last_error || !is_array($settings)) {
            return false;
        }
        $saved = wp_list_pluck($settings, 'option_value', 'option_name');
        return !empty($saved['hesabfa_live_mode'])
            && ($saved['hesabfa_account_api'] ?? '') === get_option('hesabfa_account_api')
            && self::enabled() === [
                'price' => ($saved['hesabfa_item_update_price'] ?? '') === 'yes',
                'stock' => ($saved['hesabfa_item_update_quantity'] ?? '') === 'yes',
            ];
    }

    private static function selectedProducts(array $ids): array
    {
        global $wpdb;
        if (!$ids) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Revalidate selected links against current posts and variations before applying repairs.
        $links = $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_id, m.post_id, p.post_title, p.post_type, p.post_parent
             FROM %i m INNER JOIN %i p ON p.ID = m.post_id
             WHERE m.post_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ") AND m.meta_key = 'hesabfaItemCode' AND m.meta_value <> ''
             AND p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')",
            array_merge([$wpdb->postmeta, $wpdb->posts], $ids)
        ));
        if ($wpdb->last_error || !is_array($links)) {
            throw new RuntimeException('Cannot check selected product links');
        }
        return $links ? array_column(self::readProducts($links), null, 'id') : [];
    }

    private static function verifiedProducts(array $requests, string $context): array
    {
        $targets = [];
        $products = self::selectedProducts(array_keys($requests));
        if ($products) {
            _prime_post_caches(array_unique(array_column($products, 'editId')), false, false);
        }
        foreach ($products as $id => $product) {
            if ($product['key'] === '' || !$product['editId'] || !current_user_can('edit_post', $product['editId'])) {
                continue;
            }
            $request = $requests[$id];
            $product['fields'] = ['price' => isset($request['price']), 'stock' => isset($request['stock'])];
            if ($product['fields']['stock'] && !$product['managed']) {
                continue;
            }
            foreach ($product['fields'] as $field => $requested) {
                if ($requested && !hash_equals(self::token($context, $product, $field), $request[$field])) {
                    continue 2;
                }
            }
            $targets[$id] = $product;
        }
        return $targets;
    }

    private static function writeProducts(array $targets, array $items, array $stock, array &$results): void
    {
        if (!$targets) {
            return;
        }
        $links = HesabfaProductSync::links($items);
        $batch = new HesabfaProductSync();
        $saved = [];
        update_meta_cache('post', array_keys($targets));
        foreach ($targets as $id => $row) {
            try {
                $key = $row['key'];
                $fields = $row['fields'];
                $item = $items[$key] ?? null;
                if (!$item || ($links[$key] ?? []) !== [$id]) {
                    continue;
                }
                $product = wc_get_product($id);
                if (!$product) {
                    continue;
                }
                $expected = [];
                if ($fields['price']) {
                    $price = HesabfaProductSync::targetPrice($item);
                    if ($price === null || get_option('hesabfa_item_update_price') !== 'yes') {
                        continue;
                    }
                    $expected['price'] = $price;
                }
                if ($fields['stock']) {
                    if (!isset($stock[$key]) || get_option('hesabfa_item_update_quantity') !== 'yes'
                        || !$product->get_manage_stock() || $product->get_manage_stock() === 'parent') {
                        continue;
                    }
                    $expected['stock'] = wc_stock_amount($stock[$key]);
                }
                $changes = $batch->updateProduct($product, $item, false, $stock, $fields);
                if (empty($changes['error'])) {
                    $saved[$id] = $expected + ['id' => $id, 'state' => $changes ? 'updated' : 'matched'];
                }
            } catch (Throwable $error) {
                hesabfaLogService::exception("Apply differences for product $id", $error);
            }
        }
        if (!$batch->syncParents() || !$saved) {
            return;
        }
        foreach (self::selectedProducts(array_keys($saved)) as $id => $actual) {
            $expected = $saved[$id];
            if ($actual['key'] !== $targets[$id]['key']
                || (isset($expected['price']) && !HesabfaProductSync::samePrice($actual['price'], $expected['price']))
                || (isset($expected['stock']) && ($actual['stock'] === null || (float) $actual['stock'] !== (float) $expected['stock']))) {
                continue;
            }
            $results[$id] = $expected;
        }
    }

    private static function linksAfter(int $cursor): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Page by meta ID to avoid skipped links while the comparison is running.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_id, m.post_id, m.meta_value, p.post_title, p.post_type, p.post_parent
             FROM %i m INNER JOIN %i p ON p.ID = m.post_id
             WHERE m.meta_key = 'hesabfaItemCode' AND m.meta_id > %d AND m.meta_value <> ''
             AND p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')
             ORDER BY m.meta_id ASC LIMIT %d",
            $wpdb->postmeta, $wpdb->posts, $cursor, self::BATCH_SIZE + 1
        ));
        if ($wpdb->last_error || !is_array($rows)) {
            throw new RuntimeException('Cannot read linked products');
        }
        return $rows;
    }

    private static function readProducts(array $links): array
    {
        global $wpdb;
        if (!$links) {
            return [];
        }
        $ids = array_unique(array_map('intval', wp_list_pluck($links, 'post_id')));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh price, inventory and link metadata in one batch for comparison and write verification.
        $data = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_id, meta_key, meta_value FROM %i
             WHERE post_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")
             AND meta_key IN ('hesabfaItemCode','_regular_price','_stock','_manage_stock',%s)
             ORDER BY meta_id",
            array_merge([$wpdb->postmeta], $ids, [hesabfaItemService::BASE_PRICE_META])
        ));
        if ($wpdb->last_error || !is_array($data)) {
            throw new RuntimeException('Cannot read WooCommerce product values');
        }
        $meta = $first = $conflicts = [];
        foreach ($data as $field) {
            $id = (int) $field->post_id;
            if ($field->meta_key === 'hesabfaItemCode') {
                if ($field->meta_value === '') {
                    continue;
                }
                if (isset($first[$id]) && !hesabfa_Api::codesMatch($meta[$id][$field->meta_key], $field->meta_value)) {
                    $conflicts[$id] = true;
                }
                $first[$id] = $first[$id] ?? $field->meta_id;
            }
            $meta[$id][$field->meta_key] = $field->meta_value;
        }

        $types = wp_get_object_terms($ids, 'product_type', ['fields' => 'all_with_object_id', 'update_term_meta_cache' => false]);
        if (is_wp_error($types)) {
            throw new RuntimeException('Cannot read WooCommerce product types');
        }
        $variable = [];
        foreach ($types as $term) {
            if ($term->slug === 'variable') {
                $variable[$term->object_id] = true;
            }
        }
        $products = [];
        foreach ($links as $link) {
            $id = (int) $link->post_id;
            if (($first[$id] ?? null) !== $link->meta_id) {
                continue;
            }
            $values = $meta[$id];
            $priceKey = isset($variable[$id]) ? hesabfaItemService::BASE_PRICE_META : '_regular_price';
            $code = trim($values['hesabfaItemCode']);
            $managed = wc_string_to_bool($values['_manage_stock'] ?? 'no');
            $products[] = [
                'id' => $id,
                'editId' => $link->post_type === 'product_variation' ? (int) $link->post_parent : $id,
                'title' => $link->post_title,
                'code' => $code,
                'key' => isset($conflicts[$id]) ? '' : hesabfa_Api::normalizeCode($code),
                'price' => is_numeric($values[$priceKey] ?? null) ? $values[$priceKey] : null,
                'managed' => $managed,
                'stock' => $managed && is_numeric($values['_stock'] ?? null) ? wc_stock_amount($values['_stock']) : null,
            ];
        }
        return $products;
    }

    private static function remoteValues(array $products): array
    {
        $codes = [];
        foreach ($products as $product) {
            if ($product['key'] !== '') {
                $codes[$product['key']] = $product['code'];
            }
        }
        $items = [];
        if ($codes) {
            $response = (new hesabfa_Api())->itemGetItemsByCodes(array_values($codes));
            if (empty($response->Success)) {
                throw new RuntimeException(esc_html('Cannot load Hesabfa products. ' . hesabfa_Api::errorText($response)));
            }
            foreach ($response->Result->List as $item) {
                $key = hesabfa_Api::normalizeCode($item->Code);
                $items[$key] = array_key_exists($key, $items) || ($item->ItemType ?? 0) != 0 ? null : $item;
            }
        }
        $tracked = [];
        foreach ($products as $product) {
            $key = $product['key'];
            if ($product['managed'] && ($product['fields']['stock'] ?? true) && isset($items[$key])) {
                $tracked[$key] = $items[$key];
            }
        }
        $stock = $tracked ? HesabfaProductSync::quantities($tracked, true) : [];
        return [$items, $stock];
    }

    private static function differences(array $products, string $context): array
    {
        [$items, $stock] = self::remoteValues($products);
        $enabled = self::enabled();
        $rows = [];
        foreach ($products as $product) {
            $key = $product['key'];
            $price = isset($items[$key]) ? HesabfaProductSync::targetPrice($items[$key]) : null;
            $quantity = $product['managed'] && isset($stock[$key]) ? wc_stock_amount($stock[$key]) : null;
            $priceDiff = $price !== null && !HesabfaProductSync::samePrice($product['price'], $price);
            $stockDiff = $quantity !== null && ($product['stock'] === null || (float) $product['stock'] !== (float) $quantity);
            $incomplete = $price === null || ($product['managed'] && $quantity === null);
            if ($priceDiff || $stockDiff || $incomplete) {
                if ($priceDiff && $enabled['price']) {
                    $product['priceToken'] = self::token($context, $product, 'price');
                }
                if ($stockDiff && $enabled['stock']) {
                    $product['stockToken'] = self::token($context, $product, 'stock');
                }
                unset($product['key']);
                $rows[] = $product + [
                    'remotePrice' => $price, 'remoteStock' => $quantity,
                    'priceDiff' => $priceDiff, 'stockDiff' => $stockDiff, 'incomplete' => $incomplete,
                ];
            }
        }
        return $rows;
    }
}

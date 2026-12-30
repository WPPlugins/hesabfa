<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfaItemService
{
    const BASE_PRICE_META = '_hesabfa_base_price';

    public static function getBaseRegularPrice($product) {
        if ($product->is_type('variable')) {
            return (string) get_post_meta($product->get_id(), self::BASE_PRICE_META, true);
        }
        return $product->get_regular_price();
    }
    public static function getHesabfaPrice($product) {
        $regular = self::getBaseRegularPrice($product);
        return $regular !== '' && $regular !== null ? $regular : $product->get_price();
    }

    public static function mapProduct($product, $id)
    {
        return self::mapItem($product, $product, $id, 0, $product->get_title());
    }

    public static function mapProductVariation($product, $variation, $id_product)
    {
        $labels = !in_array(get_option('hesabfa_remove_attributes_titles', 'no'), ['yes', '1', 1], true);
        $name = self::getVariationName($product, $variation, $labels);
        return self::mapItem($product, $variation, $id_product, $variation->get_id(), $name);
    }

    private static function mapItem($parent, $product, $productId, $variationId, $name): hesabfa_Item
    {
        $item = new hesabfa_Item();
        $item->Code = get_post_meta($product->get_id(), 'hesabfaItemCode', true);
        $item->Name = hesabfa_Validation::itemNameValidation($name);
        $item->ItemType = $product->is_virtual() ? 1 : 0;
        $item->Tag = wp_json_encode(['id_product' => $productId, 'id_attribute' => $variationId]);

        if (get_option('hesabfa_do_not_update_titles_in_hesabfa', 'no') === 'no') {
            $item->PurchasesTitle = $item->Name;
            $item->SalesTitle = $item->Name;
        }
        if (!$item->Code || get_option('hesabfa_do_not_update_product_price_in_hesabfa', 'no') === 'no') {
            self::applyPrice($item, self::getPriceInHesabfaDefaultCurrency(self::getHesabfaPrice($product)));
        }
        if (get_option('hesabfa_do_not_update_product_barcode_in_hesabfa', 'no') === 'no') {
            $item->Barcode = hesabfa_Validation::itemBarcodeValidation($product->get_sku('edit'));
        }
        if (get_option('hesabfa_do_not_update_product_category_in_hesabfa', 'no') === 'no') {
            $categories = $parent->get_category_ids();
            if (isset($categories[0])) {
                $item->NodeFamily = self::getCategoryPath($categories[0]);
            }
        }
        if (get_option('hesabfa_do_not_update_product_product_code_in_hesabfa', 'no') === 'no') {
            $item->ProductCode = $variationId ?: $productId;
        }
        return $item;
    }

    public static function getVariationName($product, $variation, bool $includeLabels): string
    {
        $attributes = [];
        foreach ($variation->get_attributes() as $name => $value) {
            if ($value === '') {
                continue;
            }

            if (taxonomy_exists($name)) {
                $term = get_term_by('slug', $value, $name);
                if ($term instanceof WP_Term && $term->name !== '') {
                    $value = $term->name;
                }
            }
            $value = rawurldecode($value);

            if ($includeLabels) {
                $label = wc_attribute_label($name, $product);
                if (strpos($name, 'pa_') === 0 && ($label === $name || $label === substr($name, 3))) {
                    $label = str_replace('-', ' ', rawurldecode(substr($name, 3)));
                }
                $value = $label . ': ' . $value;
            }
            $attributes[] = $value;
        }

        $title = $product->get_title();
        return $attributes ? $title . ' - ' . implode(', ', $attributes) : $title;
    }

    public static function getAttributesValues($variationName) {
        $pairs = explode(",", $variationName);

        $values = array();
        foreach ($pairs as $pair) {
            $parts = explode(":", $pair, 2);
            $values[] = trim(end($parts));
        }
        return $values;
    }
    public static function getSelectedPriceListTitle() {
        $title = get_option('hesabfa_item_price_list', '');
        return is_string($title) ? $title : '';
    }

    public static function applyPrice(hesabfa_Item $hesabfaItem, $price) {
        $title = self::getSelectedPriceListTitle();

        if (!$title) {
            $hesabfaItem->SellPrice = $price;
            return;
        }

        $hesabfaItem->PriceList = array(
            (object) array(
                'Title' => $title,
                'Currency' => self::getPriceListCurrency($title),
                'Price' => $price,
            ),
        );
    }

    public static function getPriceFromItem($item) {
        $resolved = self::resolvePriceFromItem($item);
        return $resolved['price'];
    }

    public static function resolvePriceFromItem($item) {
        $title = self::getSelectedPriceListTitle();

        if ($title) {
            if (is_iterable($item->PriceList ?? null)) {
                foreach ($item->PriceList as $priceListEntry) {
                    if (isset($priceListEntry->Title) && $priceListEntry->Title === $title) {
                        return array(
                            'price'  => $priceListEntry->Price ?? null,
                            'source' => "price list \"$title\"",
                        );
                    }
                }
            }

            return array(
                'price'  => $item->SellPrice ?? null,
                'source' => "default SellPrice (item has no entry for configured price list \"$title\")",
            );
        }

        return array(
            'price'  => $item->SellPrice ?? null,
            'source' => 'default SellPrice (no price list configured)',
        );
    }

    public static function getPriceListCurrency($title) {
        if (!$title) return '';

        $cacheKey = 'hesabfa_price_lists_cache';
        $priceLists = get_transient($cacheKey);

        if ($priceLists === false) {
            $priceLists = array();
            $response = (new hesabfa_Api())->settingGetPriceLists();

            if (is_object($response) && !empty($response->Success) && is_iterable($response->Result ?? null)) {
                foreach ($response->Result as $priceList) {
                    if (is_string($priceList->Title ?? null) && is_string($priceList->Currency ?? null)) {
                        $priceLists[$priceList->Title] = $priceList->Currency;
                    }
                }
            }

            set_transient($cacheKey, $priceLists, HOUR_IN_SECONDS);
        }

        return $priceLists[$title] ?? '';
    }

    public static function getPriceInHesabfaDefaultCurrency($price)
    {
        if (!isset($price)) return false;

        $woocommerce_currency = get_woocommerce_currency();
        $hesabfa_currency = get_option('hesabfa_hesabfa_default_currency');

        if (!is_numeric($price)) $price = intval($price);

        if ($hesabfa_currency == 'IRR' && $woocommerce_currency == 'IRT') $price *= 10;

        if ($hesabfa_currency == 'IRT' && $woocommerce_currency == 'IRR') $price /= 10;

        return $price;
    }
    public static function getCategoryPath($id_category)
    {
        if (!isset($id_category)) return '';

        $path = get_term_parents_list((int) $id_category, 'product_cat', array(
            'format' => 'name',
            'separator' => ':',
            'link' => false,
            'inclusive' => true,
        ));
        if (is_wp_error($path) || !is_string($path)) return '';

        return substr('products: ' . $path, 0, -1);
    }
}

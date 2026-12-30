<?php

if (!defined('ABSPATH')) {
    exit;
}

$hesabfa_comparison_asset = dirname(__DIR__) . '/js/hesabfa-product-comparison.js';
wp_enqueue_script('hesabfa-product-comparison', plugin_dir_url(dirname(__FILE__)) . 'js/hesabfa-product-comparison.js', [], (string) filemtime($hesabfa_comparison_asset), true);
wp_localize_script('hesabfa-product-comparison', 'hesabfaComparison', [
    'editUrl' => admin_url('post.php'),
    'checking' => __('Checking linked products…', 'hesabfa'),
    'pause' => __('Pause check', 'hesabfa'),
    'resume' => __('Continue check', 'hesabfa'),
    'again' => __('Check again', 'hesabfa'),
    'paused' => __('Paused. Results are partial.', 'hesabfa'),
    'wait' => __('Waiting before the next batch.', 'hesabfa'),
    'limit' => __('Hesabfa request limit reached. This batch will be retried after the pause.', 'hesabfa'),
    'limitStop' => __('Hesabfa is still limiting requests. Continue later.', 'hesabfa'),
    'failed' => __('Check interrupted. Review the connection and log, then continue from this batch.', 'hesabfa'),
    'restart' => __('Connection or comparison settings changed. Start a new check.', 'hesabfa'),
    'expired' => __('Access denied or session expired. Refresh the page to check again.', 'hesabfa'),
    'done' => __('Check complete.', 'hesabfa'),
    'none' => __('No linked products found.', 'hesabfa'),
    'equal' => __('All comparable values match.', 'hesabfa'),
    'unknown' => __('Some values could not be verified. See Incomplete comparisons.', 'hesabfa'),
    'empty' => __('No rows match this filter.', 'hesabfa'),
    'unavailable' => __('Unavailable', 'hesabfa'),
    'unset' => __('Not set', 'hesabfa'),
    'unmanaged' => __('Not managed here', 'hesabfa'),
    'one' => __('Update this product', 'hesabfa'),
    'update' => __('Update', 'hesabfa'),
    'selected' => __('Update selected', 'hesabfa'),
    'all' => __('Resolve all differences', 'hesabfa'),
    'selectRow' => __('Select product', 'hesabfa'),
    'policy' => __('Only reported differences are updated. The Catalog settings for sale prices apply.', 'hesabfa'),
    'disabled' => __('Both updates are disabled in the Catalog tab. You can only view the report.', 'hesabfa'),
    'priceOff' => __('Price updates are disabled in the Catalog tab.', 'hesabfa'),
    'stockOff' => __('Stock updates are disabled in the Catalog tab.', 'hesabfa'),
    'confirm' => __('Apply the latest Hesabfa values to WooCommerce?', 'hesabfa'),
    'global' => __('This includes every page, even rows outside the current filter or search.', 'hesabfa'),
    'confirmSelected' => __('Includes your selections on other pages.', 'hesabfa'),
    'working' => __('Updating products…', 'hesabfa'),
    'updated' => __('Updated', 'hesabfa'),
    'matched' => __('Already matched', 'hesabfa'),
    'skipped' => __('Needs review', 'hesabfa'),
    'recheck' => __('Some rows could not be updated safely. Check the links and log, then run a new comparison.', 'hesabfa'),
    'blocked' => __('Updates were stopped. Check the Catalog settings and run a new comparison.', 'hesabfa'),
    'uncertain' => __('The last batch could not be verified. Run a new comparison before continuing.', 'hesabfa'),
    'stop' => __('Stop after this batch', 'hesabfa'),
    'stopped' => __('Updates stopped. Completed changes were kept.', 'hesabfa'),
    'complete' => __('Product update finished.', 'hesabfa'),
    'skip' => __('Not applicable', 'hesabfa'),
    'pending' => __('Waiting for the report to finish.', 'hesabfa'),
]);
hesabfa_Html_output::card_start(__('Price and stock differences', 'hesabfa'));
?>
<section id="hesabfa-comparison" data-total="<?php echo esc_attr($linkedProductsCount); ?>">
    <p class="description"><?php esc_html_e('Check linked products and variations against the selected price list and warehouse. The check itself does not change regular prices or independently managed stock.', 'hesabfa'); ?></p>
    <p class="description"><?php esc_html_e('Keep this tab open. Small batches pause when the tab is hidden. Results are cleared on reload.', 'hesabfa'); ?></p>
    <div class="hs-compare-line">
        <button id="hs-compare-start" type="button" class="button button-primary"><?php esc_html_e('Find differences', 'hesabfa'); ?></button>
        <button id="hs-compare-pause" type="button" class="button" hidden><?php esc_html_e('Pause check', 'hesabfa'); ?></button>
        <span id="hs-compare-status" role="status" aria-live="polite"></span>
    </div>
    <div id="hs-compare-results" hidden>
        <progress id="hs-compare-progress" aria-label="<?php esc_attr_e('Products checked', 'hesabfa'); ?>"></progress>
        <div class="hs-compare-line hs-compare-counts">
            <span><?php esc_html_e('Products checked', 'hesabfa'); ?> <bdi id="hs-compare-count" dir="ltr"></bdi></span>
            <span><?php esc_html_e('Differences', 'hesabfa'); ?> <b id="hs-compare-differences"></b></span>
            <span><?php esc_html_e('Price differences', 'hesabfa'); ?> <b id="hs-compare-prices"></b></span>
            <span><?php esc_html_e('Stock differences', 'hesabfa'); ?> <b id="hs-compare-stocks"></b></span>
            <span><?php esc_html_e('Incomplete comparisons', 'hesabfa'); ?> <b id="hs-compare-incomplete"></b></span>
        </div>
        <div class="hs-compare-line">
            <select id="hs-compare-filter" aria-label="<?php esc_attr_e('Filter results', 'hesabfa'); ?>">
                <option value="all"><?php esc_html_e('All differences', 'hesabfa'); ?></option>
                <option value="priceDiff"><?php esc_html_e('Price differences', 'hesabfa'); ?></option>
                <option value="stockDiff"><?php esc_html_e('Stock differences', 'hesabfa'); ?></option>
                <option value="incomplete"><?php esc_html_e('Incomplete comparisons', 'hesabfa'); ?></option>
            </select>
            <input type="search" id="hs-compare-search" aria-label="<?php esc_attr_e('Product name, ID or code', 'hesabfa'); ?>" placeholder="<?php esc_attr_e('Product name, ID or code', 'hesabfa'); ?>">
            <span><?php esc_html_e('Store currency', 'hesabfa'); ?> <bdi><?php echo esc_html(get_woocommerce_currency()); ?></bdi></span>
        </div>
        <div id="hs-compare-actions" hidden>
            <strong><?php esc_html_e('Update WooCommerce from Hesabfa', 'hesabfa'); ?></strong>
            <div class="hs-compare-line">
                <label for="hs-compare-mode"><?php esc_html_e('Update type', 'hesabfa'); ?></label>
                <select id="hs-compare-mode" disabled>
                    <option value=""><?php esc_html_e('Choose what to update', 'hesabfa'); ?></option>
                    <option value="price" disabled><?php esc_html_e('Price only', 'hesabfa'); ?></option>
                    <option value="stock" disabled><?php esc_html_e('Stock only', 'hesabfa'); ?></option>
                    <option value="both" disabled><?php esc_html_e('Price and stock', 'hesabfa'); ?></option>
                </select>
                <button id="hs-compare-selected" type="button" class="button button-primary" disabled><?php esc_html_e('Update selected', 'hesabfa'); ?></button>
                <button id="hs-compare-all" type="button" class="button" disabled><?php esc_html_e('Resolve all differences', 'hesabfa'); ?></button>
                <button id="hs-compare-stop" type="button" class="button" hidden><?php esc_html_e('Stop after this batch', 'hesabfa'); ?></button>
            </div>
            <p class="description"><span id="hs-compare-policy"></span>
                <a href="<?php echo esc_url(admin_url('admin.php?page=hesabfa-option&tab=catalog')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Catalog settings', 'hesabfa'); ?></a>
            </p>
            <p id="hs-compare-outcome" role="status" aria-live="polite" hidden></p>
        </div>
        <div id="hs-compare-grid" hidden>
            <table class="widefat striped">
                <thead><tr>
                    <th scope="col"><input type="checkbox" id="hs-compare-select-page" disabled aria-label="<?php esc_attr_e('Select eligible rows on this page', 'hesabfa'); ?>"></th>
                    <th scope="col"><?php esc_html_e('Product / variation', 'hesabfa'); ?></th>
                    <th scope="col"><?php esc_html_e('Hesabfa code', 'hesabfa'); ?></th>
                    <th scope="col"><?php esc_html_e('Store price', 'hesabfa'); ?></th>
                    <th scope="col"><?php esc_html_e('Hesabfa price', 'hesabfa'); ?></th>
                    <th scope="col"><?php esc_html_e('Store stock', 'hesabfa'); ?></th>
                    <th scope="col"><?php esc_html_e('Hesabfa stock', 'hesabfa'); ?></th>
                    <th scope="col"><?php esc_html_e('Row action', 'hesabfa'); ?></th>
                </tr></thead>
                <tbody id="hs-compare-rows"></tbody>
            </table>
        </div>
        <p id="hs-compare-empty" hidden></p>
        <div id="hs-compare-pages" class="hs-compare-line" hidden>
            <button type="button" id="hs-compare-prev" class="button"><?php esc_html_e('Previous page', 'hesabfa'); ?></button>
            <bdi id="hs-compare-page" dir="ltr"></bdi>
            <button type="button" id="hs-compare-next" class="button"><?php esc_html_e('Next page', 'hesabfa'); ?></button>
        </div>
    </div>
</section>
<?php
hesabfa_Html_output::card_end();

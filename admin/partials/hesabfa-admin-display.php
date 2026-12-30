<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Admin_Display
{
    public function __construct()
    {
        add_action('admin_menu', hesabfa_Loader::guard([__CLASS__, 'hesabfa_add_menu']));
    }

    static function hesabfa_add_menu()
    {
        $capability = 'manage_woocommerce';
        // Let WordPress size and color the Hesabfa mark with the current admin theme.
        $icon = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24"><path fill="black" fill-rule="evenodd" d="M1 1h4v13c0 2.4 1.3 4.1 3.6 4.8A8 8 0 0 1 7 14V8a7 7 0 1 1 14 0v6a8 8 0 0 1-1.6 5H23v4H10a9 9 0 0 1-9-9zm10 7v6q0 3.4 3 4.7 3-1.3 3-4.7V8a3 3 0 0 0-6 0Z"/></svg>';
        $iconUrl = 'data:image/svg+xml;base64,' . base64_encode($icon);
        $page = hesabfa_Loader::guard([__CLASS__, 'hesabfa_plugin_page']);
        add_menu_page("حسابفا", "حسابفا", $capability, "hesabfa-option", $page, $iconUrl, null);
        add_submenu_page("hesabfa-option", "تنظیمات حسابفا", "تنظیمات حسابفا", $capability, 'hesabfa-option', $page);
        add_submenu_page("hesabfa-option", "اتصال دستی کالاها", "اتصال دستی کالاها", $capability, 'hesabfa-sync-products-manually', hesabfa_Loader::guard(array(__CLASS__, 'hesabfa_plugin_sync_products_manually')));
        add_submenu_page("hesabfa-option", "محصولات تکراری", "محصولات تکراری", $capability, 'hesabfa-duplicates', hesabfa_Loader::guard(array('hesabfa_Duplicates', 'render_page')));
    }

    static function hesabfa_plugin_sync_products_manually()
    {
        $rpp_options = [10, 15, 20, 30, 50];
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Pagination, search and notices only affect this page's display.
        $page = isset($_GET['p']) && is_string($_GET['p']) ? max(1, (int) $_GET['p']) : 1;
        $rpp = isset($_GET['rpp']) && is_string($_GET['rpp']) ? (int) $_GET['rpp'] : 10;
        if (!in_array($rpp, $rpp_options, true)) $rpp = 10;
        $search = isset($_GET['product_search']) && is_string($_GET['product_search'])
            ? sanitize_text_field(wp_unslash($_GET['product_search']))
            : '';
        if (isset($_GET['data']) && is_string($_GET['data'])) {
            $codesNotFoundInHesabfa = array_filter(explode(',', sanitize_text_field(wp_unslash($_GET['data']))), 'strlen');
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $result = self::getProductsAndRelations($page, $rpp, $search);
        $pageCount = max(1, (int) ceil($result["totalCount"] / $rpp));
        $page = min($page, $pageCount);
        $i = ($page - 1) * $rpp;
        $adminUrl = admin_url('admin.php');
        $listUrl = add_query_arg(array(
            'page' => 'hesabfa-sync-products-manually',
            'rpp' => $rpp,
        ), $adminUrl);
        $paginationUrl = $search === ''
            ? $listUrl
            : add_query_arg('product_search', rawurlencode($search), $listUrl);

        echo '<div class="hesabfa-admin-ui hesabfa-page">';
        self::hesabfa_plugin_header();
        ?>
        <div class="hesabfa-card hesabfa-manual">
            <h1 class="hesabfa-tab-page-title">اتصال دستی کالاها به حسابفا</h1>
            <p>برای هر کالای فروشگاه، کد حسابداری همان کالا در حسابفا را وارد کنید. پیش از جستجو یا رفتن به صفحهٔ بعد، تغییرات را ذخیره کنید.</p>
            <details class="hesabfa-manual-help">
                <summary>راهنمای اتصال و حذف اتصال</summary>
                <p>این روش برای کالاهایی است که از قبل در هر دو سیستم تعریف شده‌اند. فهرست حسابفا را هم بر اساس نام مرتب کنید تا کد شش‌رقمی هر کالا را راحت‌تر پیدا کنید.</p>
                <p>برای قطع اتصال، کد را پاک کنید و تغییرات را ذخیره کنید. خود کالا در هر دو سیستم باقی می‌ماند.</p>
            </details>

            <?php if ( isset( $codesNotFoundInHesabfa ) ): ?>
            <div class="notice notice-error is-dismissible">
                <p class="hesabfa-p"><strong>خطا</strong><br> کدهای زیر در حسابفا پیدا نشد:</p>
                <p class="hesabfa-p">
                <?php foreach ($codesNotFoundInHesabfa as $code): ?>
                    <span class="hesabfa-badge"><?php echo esc_html($code); ?></span>&nbsp;
                <?php endforeach; ?>
                </p>
            </div>
            <?php endif; ?>

            <form class="hesabfa-product-search" action="<?php echo esc_url($adminUrl); ?>" method="get">
                <input type="hidden" name="page" value="hesabfa-sync-products-manually">
                <input type="hidden" name="rpp" value="<?php echo esc_attr($rpp); ?>">
                <label class="screen-reader-text" for="hesabfa-product-search">نام کالا</label>
                <input type="search" id="hesabfa-product-search" name="product_search"
                       placeholder="جستجو در نام کالاها…" value="<?php echo esc_attr($search); ?>">
                <button type="submit" class="button">جستجوی کالا</button>
                <?php if ($search !== ''): ?>
                    <a class="button" href="<?php echo esc_url($listUrl); ?>">پاک کردن جستجو</a>
                <?php endif; ?>
                <span><?php echo esc_html(number_format_i18n($result['totalCount'])); ?> کالا</span>
            </form>
            <form id="hesabfa_sync_products_manually" autocomplete="off"
                  action="<?php echo esc_attr(admin_url('admin.php?page=hesabfa-sync-products-manually&p=1')); ?>"
                  method="post">

                <div class="table-wrapper">
                <table class="widefat">
                    <thead>
                    <tr>
                        <th scope="col">#</th>
                        <th scope="col">نام کالا</th>
                        <th scope="col">شناسه محصول (SKU)</th>
                        <th scope="col">وضعیت</th>
                        <th scope="col">کد حسابفا</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($result["data"])): ?>
                        <tr><td colspan="5" class="hesabfa-empty-state"><?php echo $search !== '' ? 'کالایی با این نام پیدا نشد. نام دیگری را جستجو کنید.' : 'کالایی برای نمایش وجود ندارد.'; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($result["data"] as $p):
                        $i++; ?>
                        <tr>
                            <td><?php echo esc_html($i); ?></td>
                            <th scope="row">
                                <label for="<?php echo esc_attr($p->ID); ?>"><?php echo esc_html($p->post_title); ?></label>
                                <small><bdi dir="ltr">ID <?php echo esc_html($p->ID); ?></bdi></small>
                            </th>
                            <td><bdi><?php echo esc_html($p->sku !== '' ? $p->sku : '—'); ?></bdi></td>
                            <td><span class="hesabfa-code-state <?php echo $p->id_hesabfa ? 'is-linked' : ''; ?>">
                                <?php echo $p->id_hesabfa ? 'متصل' : 'بدون اتصال'; ?>
                            </span></td>
                            <td>
                                <input type="text" class="code-input" id="<?php echo esc_attr($p->ID); ?>"
                                       placeholder="کد حسابفا" aria-label="<?php echo esc_attr('کد حسابفا برای ' . $p->post_title); ?>" dir="ltr"
                                       name="codes[<?php echo esc_attr($p->ID); ?>]"
                                       data-parent-id="<?php echo esc_attr($p->post_parent); ?>" value="<?php echo esc_attr($p->id_hesabfa); ?>">
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>

                <?php if ($result['data']) : ?>
                    <div class="hesabfa-save-row">
                        <button type="submit" class="button button-primary" id="hesabfa_sync_products_manually-submit"
                                name="hesabfa_sync_products_manually-submit"><?php echo esc_html__('Save changes', 'hesabfa'); ?></button>
                        <span id="hesabfa-code-feedback" role="status" tabindex="-1"></span>
                    </div>
                <?php endif; ?>
            </form>
            <form method="get" class="hesabfa-pager" action="<?php echo esc_url($adminUrl); ?>">
                <input type="hidden" name="page" value="hesabfa-sync-products-manually">
                <input type="hidden" name="product_search" value="<?php echo esc_attr($search); ?>">
                <?php if ($page > 1) : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg('p', $page - 1, $paginationUrl)); ?>"><?php esc_html_e('Previous page', 'hesabfa'); ?></a>
                <?php endif; ?>
                <label for="pageNumber"><?php esc_html_e('Go to page', 'hesabfa'); ?></label>
                <input id="pageNumber" name="p" type="number" min="1" max="<?php echo esc_attr($pageCount); ?>" required value="<?php echo esc_attr($page); ?>" class="small-text">
                <span>از <?php echo esc_html(number_format_i18n($pageCount)); ?></span>
                <select id="pageRpp" name="rpp" aria-label="تعداد ردیف در هر صفحه">
                    <?php foreach ($rpp_options as $option): ?>
                        <option value="<?php echo esc_attr($option); ?>" <?php selected($rpp, $option); ?>><?php echo esc_html($option); ?> <?php esc_html_e('rows per page', 'hesabfa'); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="button"><?php esc_html_e('Go', 'hesabfa'); ?></button>
                <?php if ($page < $pageCount) : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg('p', $page + 1, $paginationUrl)); ?>"><?php esc_html_e('Next page', 'hesabfa'); ?></a>
                <?php endif; ?>
            </form>
        </div>
        </div>
        <?php
    }

    private static function getProductsAndRelations($page, $rpp, $search)
    {
        $page = max(1, (int) $page);
        $rpp = max(1, (int) $rpp);

        $queryArgs = array(
            'post_type'              => array('product', 'product_variation'),
            'post_status'             => array('publish', 'private'),
            'posts_per_page'          => $rpp,
            'paged'                   => $page,
            'orderby'                 => 'title',
            'order'                   => 'ASC',
            'fields'                  => 'ids',
            'update_post_meta_cache'  => false,
            'update_post_term_cache'  => false,
        );
        if ($search !== '') {
            $queryArgs['s'] = $search;
            $queryArgs['search_columns'] = array('post_title');
        }

        $query = new WP_Query($queryArgs);

        $data = array();
        foreach ($query->posts as $postId) {
            $post = get_post($postId);
            if (!$post) continue;
            $product = wc_get_product($postId);

            $data[] = (object) array(
                'ID'          => $postId,
                'post_title'  => $product ? $product->get_name() : $post->post_title,
                'sku'         => $product ? $product->get_sku() : '',
                'post_parent' => (int) $post->post_parent,
                'id_hesabfa'  => get_post_meta($postId, 'hesabfaItemCode', true),
            );
        }

        return array(
            'data'       => $data,
            'totalCount' => (int) $query->found_posts,
        );
    }

    public static function hesabfa_plugin_page()
    {
        if (class_exists('WooCommerce') && function_exists('wc_get_product')) {
            $setting_tabs = apply_filters('hesabfa_setting_tab', array(
                'home' => __('Home', 'hesabfa'),
                'catalog' => __('Catalog', 'hesabfa'),
                'customers' => __('Customers', 'hesabfa'),
                'invoice' => __('Invoice', 'hesabfa'),
                'payment' => __('Payment Methods', 'hesabfa'),
                'export' => __('Import and export data', 'hesabfa'),
                'sync' => __('Sync', 'hesabfa'),
                'log' => __('Log', 'hesabfa'),
            ));
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The tab selects the view; each settings save handler verifies its own nonce.
            $current_tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'home';
            if (!isset($setting_tabs[$current_tab])) {
                $current_tab = 'home';
            }
            echo '<div class="hesabfa-admin-ui hesabfa-page">';
            self::hesabfa_plugin_header();
            ?>
            <button type="button" class="hesabfa-nav-toggle" aria-controls="hesabfa-nav" aria-expanded="false" hidden>
                <?php self::icon($current_tab); ?>
                <?php echo esc_html($setting_tabs[$current_tab] ?? __('Home', 'hesabfa')); ?>
                <?php self::icon('chevron'); ?>
            </button>
            <nav class="hesabfa-nav" id="hesabfa-nav" aria-label="<?php esc_attr_e('Hesabfa settings', 'hesabfa'); ?>">
                <?php foreach ($setting_tabs as $name => $label) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=hesabfa-option&tab=' . $name)); ?>"
                       <?php if ($current_tab === $name) echo 'aria-current="page"'; ?>>
                        <?php self::icon($name); ?>
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <?php
            foreach ($setting_tabs as $setting_tabkey => $setting_tabvalue) {
                switch ($setting_tabkey) {
                    case $current_tab:
                        do_action('hesabfa_' . $setting_tabkey . '_setting_save_field');
                        do_action('hesabfa_' . $setting_tabkey . '_setting');
                        break;
                }
            }
            echo '</div>';
        } else {
            echo '<div class="wrap">' . esc_html__('Hesabfa Plugin requires the WooCommerce to work!, Please install/activate woocommerce and try again', 'hesabfa') . '</div>';
        }
    }
    public static function icon($name)
    {
        static $paths = [
            'home' => 'M3 10l9-7 9 7v10H15v-7H9v7H3z',
            'catalog' => 'M3 7l9-5 9 5v10l-9 5-9-5z M3 7l9 5 9-5 M12 12v10 M7.5 4.5l9 5',
            'customers' => 'M16 21v-2a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v2 M13 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M17 3.5a4 4 0 0 1 0 7.2 M18 14a5 5 0 0 1 4 5v2',
            'invoice' => 'M5 3h14v18l-3.5-2-3.5 2-3.5-2L5 21z M9 8h6 M9 12h4',
            'payment' => 'M4 5h16q2 0 2 2v10q0 2-2 2H4q-2 0-2-2V7q0-2 2-2z M2 10h20 M6 15h3',
            'export' => 'M7 3v17m-4-4 4 4 4-4 M17 21V4m-4 4 4-4 4 4',
            'sync' => 'M3 10a9 9 0 0 1 16-4l2 3m0-6v6h-6 M21 14A9 9 0 0 1 5 18l-2-3m0 6v-6h6',
            'log' => 'M3 12a9 9 0 1 0 2-5.6L3 9m0-6v6h6 M12 7v5l3 2',
            'external' => 'M14 3h7v7M21 3 11 13 M10 5H4v15h15v-6',
            'guide' => 'M12 6c-3-2-6-2-10-1v14c4-1 7-1 10 1 3-2 6-2 10-1V5c-4-1-7-1-10 1v14',
            'link' => 'M10 14l4-4 M8 11l-3 3a4 4 0 0 0 5 6l4-4 M16 13l3-3a4 4 0 0 0-5-6l-4 4',
            'copy' => 'M9 9h12v12H9z M15 6V3H3v12h3',
            'chevron' => 'M14 6l-6 6 6 6',
            'info' => 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0 M12 11v5m0-9v.5',
        ];
        ?>
        <svg class="hesabfa-icon" viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor"
             stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="<?php echo esc_attr($paths[$name] ?? $paths['invoice']); ?>"/>
        </svg>
        <?php
    }

    public static function hesabfa_plugin_header()
    {
        $plugin = dirname(__DIR__, 2) . '/hesabfa.php';
        $logoUrl = plugins_url('admin/img/logo-hesabfa.webp', $plugin);
        $lightLogoUrl = plugins_url('admin/img/hesabfa-logo.fa.png?ver=2', $plugin);
        ?>
        <header class="hesabfa-header">
            <a class="hesabfa-header-logo" href="<?php echo esc_url(admin_url('admin.php?page=hesabfa-option')); ?>">
                <picture>
                    <source media="print" srcset="<?php echo esc_url($logoUrl); ?>">
                    <?php // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage -- Bundled plugin logo. ?>
                    <img src="<?php echo esc_url($lightLogoUrl); ?>" alt="حسابفا" width="533" height="219">
                </picture>
                <span><?php esc_html_e('WooCommerce integration', 'hesabfa'); ?></span>
            </a>
            <div class="hesabfa-header-actions">
                <a href="https://www.hesabfa.com/help/topics/%D8%A7%D9%81%D8%B2%D9%88%D9%86%D9%87/%D9%88%D9%88%DA%A9%D8%A7%D9%85%D8%B1%D8%B3"
                   target="_blank" rel="noopener noreferrer"><?php self::icon('guide'); ?><?php esc_html_e('Plugin guide', 'hesabfa'); ?></a>
                <a href="https://app.hesabfa.com/u/login" target="_blank" rel="noopener noreferrer">
                    <?php esc_html_e('Open Hesabfa', 'hesabfa'); ?><?php self::icon('external'); ?>
                </a>
            </div>
        </header>
        <?php
    }
}

new hesabfa_Admin_Display();

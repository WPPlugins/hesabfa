<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Duplicates
{
    const PER_PAGE = 20;
    const AUTO_GROUPS_PER_REQUEST = 50;

    public static function render_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', 'hesabfa'));
        }

        echo '<div class="hesabfa-admin-ui hesabfa-page">';
        hesabfa_Admin_Display::hesabfa_plugin_header();
        $trashUrl = admin_url('edit.php?post_status=trash&post_type=product');
        ?>
        <div class="hesabfa-dup" id="hesabfa-dup-app" dir="rtl" data-trash-url="<?php echo esc_url($trashUrl); ?>">
            <h1 class="hesabfa-dup-title">محصولات تکراری</h1>
            <p class="hesabfa-dup-intro">
                محصولاتی که در فروشگاه بیش از یک بار وجود دارند را اینجا ببینید و نسخه‌های اضافه را یکجا حذف کنید.
                در هر گروه همیشه یک محصول نگه داشته می‌شود و محصولاتی که در سفارش‌ها استفاده شده‌اند به‌صورت خودکار انتخاب نمی‌شوند.
            </p>

            <div class="hesabfa-dup-stats">
                <div class="hesabfa-dup-stat">
                    <span class="hesabfa-dup-stat-value" data-stat="groups">–</span>
                    <span class="hesabfa-dup-stat-label">گروه تکراری</span>
                </div>
                <div class="hesabfa-dup-stat">
                    <span class="hesabfa-dup-stat-value" data-stat="extra">–</span>
                    <span class="hesabfa-dup-stat-label" data-stat-label="extra">محصول اضافه</span>
                </div>
                <div class="hesabfa-dup-stat hesabfa-dup-stat-accent">
                    <span class="hesabfa-dup-stat-value" data-stat="selected">0</span>
                    <span class="hesabfa-dup-stat-label">انتخاب‌شده در این صفحه</span>
                </div>
            </div>

            <nav class="hesabfa-dup-tabs" role="tablist">
                <button type="button" class="hesabfa-dup-tab is-active" role="tab" aria-selected="true" data-type="name">
                    هم‌نام
                    <small>محصولات با عنوان یکسان</small>
                </button>
                <button type="button" class="hesabfa-dup-tab" role="tab" aria-selected="false" data-type="code">
                    کد حسابفای مشترک
                    <small>چند محصول متصل به یک کالای حسابفا</small>
                </button>
            </nav>

            <div class="hesabfa-dup-toolbar">
                <div class="hesabfa-dup-toolbar-start">
                    <input type="search" class="regular-text hesabfa-dup-search" placeholder="جستجو در نام یا کد…" aria-label="جستجو">
                    <button type="button" class="button" data-action="select-suggested">انتخاب پیشنهادی</button>
                    <button type="button" class="button" data-action="clear-selection">لغو انتخاب</button>
                </div>
                <div class="hesabfa-dup-toolbar-end">
                    <label class="hesabfa-dup-mode" data-only-type="name">
                        <span>روش حذف:</span>
                        <select class="hesabfa-dup-mode-select">
                            <option value="trash" selected>انتقال به زباله‌دان (قابل بازگشت)</option>
                            <option value="delete">حذف دائمی</option>
                        </select>
                    </label>
                    <button type="button" class="button hesabfa-dup-auto" data-action="auto-clean">پاکسازی خودکار همه گروه‌ها</button>
                    <button type="button" class="button button-primary hesabfa-dup-apply" data-action="apply" disabled>
                        <span data-label-name>حذف انتخاب‌شده‌ها</span><span data-label-code class="d-none">حذف اتصال انتخاب‌شده‌ها</span>
                        (<span data-stat="selected">0</span>)
                    </button>
                </div>
            </div>

            <div class="hesabfa-dup-notice" role="status" aria-live="polite" hidden></div>

            <div class="hesabfa-dup-list" aria-busy="true">
                <div class="hesabfa-dup-loading"><span class="spinner is-active"></span> در حال جستجوی موارد تکراری…</div>
            </div>

            <div class="hesabfa-dup-pagination"></div>

            <div class="hesabfa-dup-modal" hidden role="dialog" aria-modal="true" aria-labelledby="hesabfa-dup-modal-title">
                <div class="hesabfa-dup-modal-box">
                    <h2 id="hesabfa-dup-modal-title" class="hesabfa-dup-modal-title"></h2>
                    <div class="hesabfa-dup-modal-body"></div>
                    <div class="hesabfa-dup-progress" hidden>
                        <div class="hesabfa-dup-progress-track"><div class="hesabfa-dup-progress-bar"></div></div>
                        <div class="hesabfa-dup-progress-text"></div>
                    </div>
                    <div class="hesabfa-dup-modal-actions">
                        <button type="button" class="button" data-modal="cancel">انصراف</button>
                        <button type="button" class="button button-primary hesabfa-dup-danger" data-modal="confirm"></button>
                    </div>
                </div>
            </div>
        </div>
        </div>
        <?php
    }

    public static function getGroups(string $type, int $page = 1, string $search = '', int $perPage = self::PER_PAGE, ?int $cleanupOffset = null): array
    {
        global $wpdb;

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $search = trim($search);
        $like = '%' . $wpdb->esc_like($search) . '%';

        if ($type === 'code') {
            $args = array($wpdb->postmeta, $wpdb->posts, $search, $like);
            $base = "SELECT TRIM(LEADING '0' FROM pm.meta_value) AS gkey, COUNT(DISTINCT p.ID) AS cnt
                     FROM %i pm INNER JOIN %i p ON p.ID = pm.post_id
                     WHERE pm.meta_key = 'hesabfaItemCode' AND pm.meta_value <> ''
                     AND p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('trash', 'auto-draft')
                     AND (%s = '' OR pm.meta_value LIKE %s)
                     GROUP BY gkey HAVING cnt > 1";
        } else {
            $type = 'name';
            $args = array($wpdb->posts, $search, $like);
            $base = "SELECT p.post_title AS gkey, COUNT(*) AS cnt
                     FROM %i p WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft')
                     AND p.post_title <> '' AND (%s = '' OR p.post_title LIKE %s)
                     GROUP BY p.post_title HAVING cnt > 1";
        }

        $totalsSql = "SELECT COUNT(*) AS groups_count, COALESCE(SUM(cnt - 1), 0) AS extra FROM ($base) t";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Count live duplicate groups after cleanup using fixed SQL and bound search parameters.
        $totals = $wpdb->get_row($wpdb->prepare($totalsSql, $args));

        // Cleanup changes group sizes. Sort by key alone so retained groups stay before the next batch.
        $offset = $cleanupOffset ?? (($page - 1) * $perPage);
        $pageSql = $cleanupOffset === null
            ? "$base ORDER BY cnt DESC, gkey ASC LIMIT %d OFFSET %d"
            : "$base ORDER BY gkey ASC LIMIT %d OFFSET %d";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Page the same prepared groups using the current cleanup offset after prior deletions.
        $rows = $wpdb->get_results($wpdb->prepare($pageSql, array_merge($args, array($perPage, $offset))));

        $groups = array();
        foreach ((array) $rows as $row) {
            $memberIds = self::groupMemberIds($type, (string) $row->gkey);
            if (count($memberIds) < 2) {
                continue;
            }
            $groups[] = self::describeGroup($type, (string) $row->gkey, $memberIds);
        }

        $totalGroups = (int) ($totals->groups_count ?? 0);

        return array(
            'type'        => $type,
            'page'        => $page,
            'pages'       => max(1, (int) ceil($totalGroups / $perPage)),
            'totalGroups' => $totalGroups,
            'totalExtra'  => (int) ($totals->extra ?? 0),
            'groups'      => $groups,
        );
    }

    public static function groupMemberIds(string $type, string $key): array
    {
        global $wpdb;

        if ($type === 'code') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match normalized codes with leading zeroes removed. Group membership must be current before cleanup.
            return array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT p.ID FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = 'hesabfaItemCode' AND TRIM(LEADING '0' FROM pm.meta_value) = %s AND pm.meta_value <> ''
                   AND p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('trash', 'auto-draft')
                 ORDER BY p.ID ASC",
                $key
            )));
        }

        return array_map('intval', get_posts([
            'post_type' => 'product',
            'post_status' => array_values(array_diff(get_post_stati(), ['trash', 'auto-draft'])),
            'title' => $key,
            'fields' => 'ids',
            'numberposts' => -1,
            'orderby' => 'ID',
            'order' => 'ASC',
            'cache_results' => false,
        ]));
    }

    private static function groupKeyOf(string $type, int $postId): string
    {
        if ($type === 'code') {
            $code = (string) get_post_meta($postId, 'hesabfaItemCode', true);
            $key = ltrim($code, '0');
            return $code === '' ? '' : $key;
        }
        $post = get_post($postId);
        return $post ? (string) $post->post_title : '';
    }

    private static function describeGroup(string $type, string $key, array $memberIds): array
    {
        $orders = self::orderCounts($memberIds);
        $members = array();
        foreach ($memberIds as $id) {
            $members[] = self::describeProduct($id, (int) ($orders[$id] ?? 0));
        }

        $keepId = self::suggestKeep($members);
        $title = $type === 'code' ? (string) get_post_meta($memberIds[0], 'hesabfaItemCode', true) : $key;

        return array(
            'key'     => $key,
            'title'   => $title,
            'count'   => count($members),
            'keepId'  => $keepId,
            'members' => $members,
        );
    }

    private static function describeProduct(int $id, int $orders): array
    {
        $product = wc_get_product($id);
        $post = get_post($id);
        $parentId = $post ? (int) $post->post_parent : 0;
        $editId = ($product && $product->is_type('variation')) ? $parentId : $id;

        return array(
            'id'       => $id,
            'name'     => $product ? $product->get_name() : ($post ? $post->post_title : ''),
            'type'     => $product ? $product->get_type() : '',
            'status'   => $post ? $post->post_status : '',
            'code'     => (string) get_post_meta($id, 'hesabfaItemCode', true),
            'sku'      => $product ? (string) $product->get_sku() : '',
            'price'    => $product ? (string) $product->get_regular_price() : '',
            'stock'    => ($product && $product->managing_stock()) ? $product->get_stock_quantity() : null,
            'orders'   => $orders,
            'created'  => $post ? mysql2date('Y/m/d H:i', $post->post_date) : '',
            'editUrl'  => get_edit_post_link($editId, 'raw'),
        );
    }

    private static function suggestKeep(array $members): int
    {
        usort($members, function ($a, $b) {
            if ($a['orders'] !== $b['orders']) return $b['orders'] <=> $a['orders'];
            $pa = $a['status'] === 'publish' ? 1 : 0;
            $pb = $b['status'] === 'publish' ? 1 : 0;
            if ($pa !== $pb) return $pb <=> $pa;
            $la = $a['code'] !== '' ? 1 : 0;
            $lb = $b['code'] !== '' ? 1 : 0;
            if ($la !== $lb) return $lb <=> $la;
            return $a['id'] <=> $b['id'];
        });
        return (int) $members[0]['id'];
    }

    private static function orderCounts(array $ids): array
    {
        global $wpdb;
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return array();
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count distinct orders per product and variation in one batch before selecting which duplicates to retain.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT oim.meta_value AS pid, COUNT(DISTINCT oi.order_id) AS orders
             FROM {$wpdb->prefix}woocommerce_order_itemmeta oim
             INNER JOIN {$wpdb->prefix}woocommerce_order_items oi ON oi.order_item_id = oim.order_item_id
             WHERE oim.meta_key IN ('_product_id', '_variation_id') AND oim.meta_value IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")
             GROUP BY oim.meta_value",
            $ids
        ));
        $counts = array();
        foreach ((array) $rows as $row) {
            $counts[(int) $row->pid] = (int) $row->orders;
        }
        return $counts;
    }

    public static function removeMembers(string $type, array $ids, bool $permanent = false): array
    {
        $type = $type === 'code' ? 'code' : 'name';
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        $byGroup = array();
        $skipped = array();
        foreach ($ids as $id) {
            $postType = get_post_type($id);
            $allowed = $type === 'code' ? array('product', 'product_variation') : array('product');
            if (!in_array($postType, $allowed, true) || get_post_status($id) === 'trash') {
                $skipped[] = array('id' => $id, 'reason' => 'محصول پیدا نشد یا قبلاً حذف شده است.');
                continue;
            }
            $key = self::groupKeyOf($type, $id);
            if ($key === '') {
                $skipped[] = array('id' => $id, 'reason' => 'در گروه تکراری نیست.');
                continue;
            }
            $byGroup[$key][] = $id;
        }

        $done = array();
        foreach ($byGroup as $key => $groupIds) {
            $members = self::groupMemberIds($type, (string) $key);
            $survivors = array_diff($members, $groupIds);
            if (empty($survivors)) {

                $group = self::describeGroup($type, (string) $key, $members);
                $groupIds = array_values(array_diff($groupIds, array($group['keepId'])));
                $skipped[] = array('id' => $group['keepId'], 'reason' => 'آخرین محصول گروه نگه داشته شد.');
            }
            foreach ($groupIds as $id) {
                if (!in_array($id, $members, true)) {
                    $skipped[] = array('id' => $id, 'reason' => 'دیگر تکراری نیست.');
                    continue;
                }
                if (self::removeOne($type, $id, $permanent)) {
                    $done[] = $id;
                } else {
                    $skipped[] = array('id' => $id, 'reason' => 'حذف انجام نشد.');
                }
            }
        }

        if (!empty($done)) {
            $what = $type === 'code' ? 'unlinked from Hesabfa' : ($permanent ? 'deleted permanently' : 'moved to the Trash');
            hesabfaLogService::writeLogStr('Duplicate products: ' . count($done) . " product(s) $what: " . implode(',', $done));
        }

        return array('done' => $done, 'skipped' => $skipped);
    }

    private static function removeOne(string $type, int $id, bool $permanent): bool
    {
        if ($type === 'code') {
            $code = (string) get_post_meta($id, 'hesabfaItemCode', true);
            delete_post_meta($id, 'hesabfaItemCode');
            hesabfaLogService::writeLogStr("Duplicate products: removed Hesabfa link $code from product $id (the code is linked to another product too).");
            return true;
        }

        $product = wc_get_product($id);
        if (!$product) {
            return false;
        }
        self::releaseSharedLinks($id);
        return (bool) $product->delete($permanent);
    }

    private static function releaseSharedLinks(int $productId): void
    {
        $ids = array($productId);
        $children = get_children(array(
            'post_parent' => $productId,
            'post_type'   => 'product_variation',
            'post_status' => 'any',
            'fields'      => 'ids',
        ));
        foreach ((array) $children as $childId) {
            $ids[] = (int) $childId;
        }

        foreach ($ids as $id) {
            $code = (string) get_post_meta($id, 'hesabfaItemCode', true);
            $key = ltrim($code, '0');
            if ($key === '') {
                continue;
            }
            $others = array_diff(self::groupMemberIds('code', $key), $ids);
            if (empty($others)) {
                continue;
            }
            delete_post_meta($id, 'hesabfaItemCode');
            update_post_meta($id, '_hesabfa_dup_released_code', $code);
            hesabfaLogService::writeLogStr("Duplicate products: removed Hesabfa link $code from product $id before removing it; product " . implode(',', $others) . ' keeps the link.');
        }
    }

    public static function autoClean(string $type, bool $permanent, int $offset = 0): array
    {
        $type = $type === 'code' ? 'code' : 'name';

        $page = self::getGroups($type, 1, '', self::AUTO_GROUPS_PER_REQUEST, $offset);

        $toRemove = array();
        $keptWithOrders = 0;
        $processedKeys = array();
        foreach ($page['groups'] as $group) {
            $processedKeys[] = $group['key'];
            foreach ($group['members'] as $member) {
                if ($member['id'] === $group['keepId']) continue;
                if ($member['orders'] > 0) { $keptWithOrders++; continue; }
                $toRemove[] = $member['id'];
            }
        }

        $result = empty($toRemove) ? array('done' => array(), 'skipped' => array()) : self::removeMembers($type, $toRemove, $permanent);

        // Resolved groups disappear from the query. Only advance past groups that still exist.
        foreach ($processedKeys as $key) {
            if (count(self::groupMemberIds($type, (string) $key)) > 1) {
                ++$offset;
            }
        }
        $after = self::getGroups($type, 1, '', 1);

        return array(
            'removed'         => count($result['done']),
            'keptWithOrders'  => $keptWithOrders,
            'processedGroups' => count($processedKeys),
            'offset'          => $offset,
            'remainingGroups' => $after['totalGroups'],
            'remainingExtra'  => $after['totalExtra'],
            'finished'        => empty($processedKeys) || $offset >= $after['totalGroups'],
        );
    }

    public static function ajax_list()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- All three duplicate actions are authorized by hesabfa_guard_admin_ajax() before dispatch.
        $type = hesabfa_Admin::ajaxToken('type');
        $page = hesabfa_Admin::ajaxInteger('page', 1, intdiv(PHP_INT_MAX, self::PER_PAGE));
        if (!in_array($type, array('code', 'name'), true) || $page === null) {
            wp_send_json_error(null, 400);
        }
        $search = isset($_POST['search']) && is_string($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '';
        wp_send_json_success(self::getGroups($type, $page, $search));
    }

    private static function cleanupOptions(): array
    {
        $type = hesabfa_Admin::ajaxToken('type');
        $mode = hesabfa_Admin::ajaxToken('mode');
        if (!in_array($type, array('code', 'name'), true) || !in_array($mode, array('trash', 'delete'), true)) {
            wp_send_json_error(null, 400);
        }
        return array($type, $mode === 'delete');
    }

    public static function ajax_remove()
    {
        list($type, $permanent) = self::cleanupOptions();
        if (empty($_POST['ids']) || !is_array($_POST['ids'])) {
            wp_send_json_error(null, 400);
        }
        if (count($_POST['ids']) > 200) {
            wp_send_json_error(array('message' => 'حداکثر ۲۰۰ محصول در هر درخواست.'));
        }
        $ids = array();
        foreach (array_map('sanitize_text_field', wp_unslash($_POST['ids'])) as $index => $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            // Stripping markup must never turn a malformed identifier into a deletion request.
            if ($id === false || !isset($_POST['ids'][$index]) || (string) $id !== $_POST['ids'][$index]) {
                wp_send_json_error(null, 400);
            }
            $ids[] = $id;
        }
        wp_send_json_success(self::removeMembers($type, $ids, $permanent));
    }

    public static function ajax_auto()
    {
        if (function_exists('wc_set_time_limit')) {
            wc_set_time_limit(120);
        }
        list($type, $permanent) = self::cleanupOptions();
        $offset = hesabfa_Admin::ajaxInteger('offset', 0);
        if ($offset === null) {
            wp_send_json_error(null, 400);
        }
        wp_send_json_success(self::autoClean($type, $permanent, $offset));
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}

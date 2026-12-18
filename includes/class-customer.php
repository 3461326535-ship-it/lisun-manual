<?php
/**
 * 分享管理模块 — 客户账号 CRUD + CSV 批量导入 + 标签权限
 * 存储于 wp_options，支持售前/售后分类、产品型号关联、访问统计
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-share-list.php';

class Lisun_Manual_Customer {

    use Lisun_Manual_Nonce_Trait;

    public static function init() {
        add_action('wp_ajax_lisun_add_customer', [__CLASS__, 'ajax_add']);
        add_action('wp_ajax_lisun_save_customer', [__CLASS__, 'ajax_save']);
        add_action('wp_ajax_lisun_delete_customer', [__CLASS__, 'ajax_delete']);
        add_action('wp_ajax_lisun_reset_customer_password', [__CLASS__, 'ajax_reset_password']);
        add_action('wp_ajax_lisun_import_customers_csv', [__CLASS__, 'ajax_import_csv']);
        add_action('wp_ajax_lisun_delete_access_logs', [__CLASS__, 'ajax_delete_logs']);
        add_action('wp_ajax_lisun_get_manual_tags', [__CLASS__, 'ajax_get_manual_tags']);
        add_action('wp_ajax_lisun_search_customers', [__CLASS__, 'ajax_search_customers']);
        add_action('wp_ajax_lisun_share_list', [__CLASS__, 'ajax_share_list']);
    }

    // ==================== 辅助方法 ====================

    /**
     * 获取所有客户
     */
    public static function get_all() {
        $customers = get_option('lisun_customers', []);
        // Persist the retained history before it can be rotated or cleared.
        if (!get_option('lisun_share_visits_backfilled')) {
            $updated = Lisun_Manual_Share_List::backfill($customers, get_option('lisun_access_logs', []));
            if ($updated === $customers || update_option('lisun_customers', $updated)) {
                update_option('lisun_share_visits_backfilled', 1, false);
            }
            $customers = $updated;
        }
        return $customers;
    }

    /**
     * 保存所有客户
     */
    private static function save_all($customers) {
        update_option('lisun_customers', $customers);
    }

    /**
     * 客户会话版本：改密/重置密码后递增，使已签发的客户 Cookie 失效。
     * 历史账号没有该字段时视为 1。它与 share_id（日志归属标识）相互独立。
     */
    public static function get_auth_version($customer) {
        $version = is_array($customer) && isset($customer['auth_version'])
            ? (int) $customer['auth_version']
            : 1;
        return $version > 0 ? $version : 1;
    }

    /**
     * 递增会话版本；不修改 share_id。
     */
    public static function bump_auth_version(&$customer) {
        $customer['auth_version'] = self::get_auth_version($customer) + 1;
        return $customer['auth_version'];
    }

    /**
     * 获取语言前缀（用于密码开头标识）
     * 中文站 → CN，英文站 → EN
     */
    private static function get_lang_prefix() {
        $lang = get_option('lisun_page_lang', 'zh');
        return $lang === 'en' ? 'EN' : 'CN';
    }

    /**
     * 生成随机密码（带语言前缀）
     */
    public static function generate_password($length = 12) {
        $prefix = self::get_lang_prefix();
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $password = '';
        $remaining = max(1, $length - strlen($prefix));
        for ($i = 0; $i < $remaining; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $prefix . $password;
    }

    /**
     * 获取下一个序号流水号
     */
    private static function get_next_serial() {
        $year = date('Y');
        $key  = 'lisun_customer_serial_' . $year;
        $current = get_option($key, 0);
        $next = $current + 1;
        update_option($key, $next);
        return 'SRLS' . $year . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * 只提供直接关联已发布说明书的标签。post_tag 也用于普通文章，不能只看 count。
     */
    public static function get_manual_tags() {
        global $wpdb;
        $ids = $wpdb->get_col("SELECT DISTINCT tt.term_id
            FROM {$wpdb->term_taxonomy} tt
            INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
            INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
            WHERE tt.taxonomy = 'post_tag' AND p.post_type = 'manual' AND p.post_status = 'publish'");
        // WordPress 对空 include 不做限制，必须提前返回。
        if (!$ids) return [];

        $tags = get_terms([
            'taxonomy'   => 'post_tag',
            'include'    => $ids,
            'hide_empty' => false,
            'orderby'    => 'name',
        ]);

        if (is_wp_error($tags)) {
            return [];
        }

        $result = [];
        foreach ($tags as $tag) {
            $result[] = ['id' => $tag->term_id, 'name' => strtoupper($tag->name), 'slug' => $tag->slug];
        }
        return $result;
    }

    /**
     * 按稳定的标签 ID 解析产品型号。
     *
     * 新数据优先保存 term_id；slug/name 和旧的连字符数据仅作为兼容输入。
     */
    public static function resolve_model_term($value) {
        if ($value instanceof WP_Term) {
            return $value;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (ctype_digit($raw)) {
            $term = get_term((int) $raw, 'post_tag');
            if ($term && !is_wp_error($term)) {
                return $term;
            }
        }

        $term = get_term_by('slug', $raw, 'post_tag');
        if (!$term) {
            $term = get_term_by('name', $raw, 'post_tag');
        }
        if ($term && !is_wp_error($term)) {
            return $term;
        }

        // 兼容旧数据：LPCE-2-LMS-9000C 与 LPCE-2 (LMS-9000C) 归一化后比较。
        $needle = self::model_match_key($raw);
        if ($needle === '') {
            return null;
        }

        $terms = get_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
        ]);
        if (is_wp_error($terms)) {
            return null;
        }
        foreach ($terms as $candidate) {
            if (self::model_match_key($candidate->name) === $needle ||
                self::model_match_key($candidate->slug) === $needle) {
                return $candidate;
            }
        }

        return null;
    }

    private static function model_match_key($value) {
        return strtoupper((string) preg_replace('/[^A-Z0-9]+/i', '', (string) $value));
    }

    /**
     * 把前端、CSV 或旧数据中的型号引用统一解析成标签 ID 和规范 slug。
     */
    public static function normalize_model_values($values) {
        $ids = [];
        $slugs = [];
        foreach ((array) $values as $value) {
            $raw = sanitize_text_field((string) $value);
            if ($raw === '') {
                continue;
            }
            $term = self::resolve_model_term($raw);
            if ($term && !in_array((int) $term->term_id, $ids, true)) {
                $ids[] = (int) $term->term_id;
                $slugs[] = (string) $term->slug;
            } elseif (!$term && !in_array($raw, $slugs, true)) {
                // 未匹配的旧值不丢失，后续仍可提示或人工修复。
                $slugs[] = $raw;
            }
        }
        return ['ids' => $ids, 'slugs' => $slugs];
    }

    public static function get_model_terms($data) {
        $values = !empty($data['product_model_ids'])
            ? $data['product_model_ids']
            : ($data['product_models'] ?? []);
        $terms = [];
        foreach ((array) $values as $value) {
            $term = self::resolve_model_term($value);
            if ($term && !isset($terms[$term->term_id])) {
                $terms[$term->term_id] = $term;
            }
        }
        return array_values($terms);
    }

    public static function get_model_ids($data) {
        $terms = self::get_model_terms($data);
        $ids = [];
        foreach ($terms as $term) {
            foreach (self::get_equivalent_model_ids($term) as $term_id) {
                if (!in_array($term_id, $ids, true)) {
                    $ids[] = $term_id;
                }
            }
        }
        return $ids;
    }

    /**
     * 获取同一型号的所有标签 ID。
     * 不同站点/历史导入可能同时存在带空格和不带空格的标签，
     * 例如 LPCE-2 (LMS-9000C) 与 LPCE-2(LMS-9000C)。
     */
    public static function get_equivalent_model_ids($value) {
        $term = self::resolve_model_term($value);
        if (!$term) {
            return [];
        }

        $needle = self::model_match_key($term->name);
        $ids = [];
        $terms = get_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
        ]);
        if (is_wp_error($terms)) {
            return [(int) $term->term_id];
        }

        foreach ($terms as $candidate) {
            if (self::model_match_key($candidate->name) === $needle ||
                self::model_match_key($candidate->slug) === $needle) {
                $ids[] = (int) $candidate->term_id;
            }
        }

        return !empty($ids) ? array_values(array_unique($ids)) : [(int) $term->term_id];
    }

    /**
     * 获取当前用户可管理的客户类型
     * @return string 'pre_sale' | 'after_sale' | 'both' | '' (无权限)
     */
    public static function get_user_customer_type() {
        if (current_user_can('administrator')) {
            return 'both';
        }
        $perms = get_option('lisun_customer_perms', []);
        $uid = get_current_user_id();
        return $perms[$uid] ?? '';
    }

    /**
     * 校验权限（所有 AJAX 共用）
     */
    private static function check_permission() {
        if (!current_user_can('edit_pages')) {
            wp_send_json_error(['message' => '权限不足。']);
        }
        self::check_nonce_only();
        if (!in_array(self::get_user_customer_type(), ['both', 'pre_sale', 'after_sale'], true)) {
            wp_send_json_error(['message' => '权限不足。']);
        }
    }

    // ==================== AJAX 处理器 ====================

    public static function ajax_share_list() {
        self::check_permission();
        $filters = [];
        foreach (['panel', 'type', 'search', 'visited', 'user', 'model', 'title', 'from', 'to', 'page', 'size'] as $key) {
            $input = $_POST[$key] ?? '';
            if (!is_string($input) && !is_int($input)) wp_send_json_error(['message' => '筛选参数错误。']);
            // Exact values originate in stored rows (including punctuation and HTML entities).
            $value = wp_unslash((string) $input);
            $filters[$key] = in_array($key, ['user', 'model', 'title'], true) ? $value : trim($value);
        }
        $panel = $filters['panel'];
        if (!in_array($panel, ['accounts', 'logs'], true)) wp_send_json_error(['message' => '未知列表。']);
        foreach (['from', 'to'] as $field) {
            $date = $filters[$field];
            if ($date !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                wp_send_json_error(['message' => '日期格式错误。']);
            }
        }
        if ($filters['to'] !== '' && $filters['from'] > $filters['to']) wp_send_json_error(['message' => '开始日期不能晚于结束日期。']);
        $size = (int) $filters['size'];
        if (!in_array($size, [20, 50, 100], true)) $size = $panel === 'accounts' ? 20 : 50;
        $scope = self::get_user_customer_type();
        $options = [];
        $rows = $panel === 'accounts'
            ? Lisun_Manual_Share_List::accounts(self::get_all(), $scope, $filters)
            : Lisun_Manual_Share_List::logs(self::get_all(), get_option('lisun_access_logs', []), $scope, $filters, $options);
        $total = count($rows);
        $page = max(1, min((int) $filters['page'], (int) ceil($total / $size)));
        $slice = array_slice($rows, ($page - 1) * $size, $size, true);
        ob_start();
        if ($panel === 'accounts') {
            $customers = $slice;
            include dirname(__DIR__) . '/templates/admin/customer-rows.php';
        } else {
            $access_logs = $slice;
            include dirname(__DIR__) . '/templates/admin/log-rows.php';
        }
        $html = ob_get_clean();
        wp_send_json_success(compact('html', 'page', 'size', 'total') + $options);
    }

    /**
     * AJAX: 添加客户
     */
    public static function ajax_add() {
        self::check_permission();

        $type           = sanitize_text_field($_POST['type'] ?? 'after_sale');
        $model_refs = self::normalize_model_values($_POST['product_models'] ?? []);
        $product_models = $model_refs['slugs'];
        $doc_type       = sanitize_text_field($_POST['doc_type'] ?? '');
        $doc_number     = sanitize_text_field($_POST['doc_number'] ?? '');
        $password       = is_string($_POST['password'] ?? null) ? wp_unslash($_POST['password']) : '';
        $note           = sanitize_textarea_field(wp_unslash($_POST['note'] ?? ''));

        // 校验类型权限
        $user_type = self::get_user_customer_type();
        if ($user_type && $user_type !== 'both' && $type !== $user_type) {
            wp_send_json_error(['message' => '您没有权限创建此类型客户。']);
        }
        // 校验
        if (!in_array($type, ['pre_sale', 'after_sale'], true)) {
            wp_send_json_error(['message' => '请选择有效类型。']);
        }
        if (empty($doc_number)) {
            wp_send_json_error(['message' => '请输入单据号。']);
        }

        // 单据号格式校验
        $doc_prefixes = ['quotation' => 'QTLS', 'contract' => 'PILS'];
        if (isset($doc_prefixes[$doc_type])) {
            if (strlen($doc_number) !== 12) {
                wp_send_json_error(['message' => '单据号必须为 12 位。']);
            }
            if (substr($doc_number, 0, 4) !== $doc_prefixes[$doc_type]) {
                wp_send_json_error(['message' => '前 4 位必须为 ' . $doc_prefixes[$doc_type] . '。']);
            }
            if ($doc_number[4] !== '2' || $doc_number[5] !== '0') {
                wp_send_json_error(['message' => '第 5 位必须为 2，第 6 位必须为 0。']);
            }
        } elseif ($doc_type === 'shipping') {
            // 出运明细号：EXLS/ZKLS/LS/AL033 开头，最大 14 位
            if (strlen($doc_number) > 14) {
                wp_send_json_error(['message' => '出运明细号最大 14 位。']);
            }
            $shipping_prefixes = ['AL033', 'EXLS', 'ZKLS', 'LS'];
            $matched = false;
            foreach ($shipping_prefixes as $pref) {
                if (strpos($doc_number, $pref) === 0) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                wp_send_json_error(['message' => '出运明细号必须以 EXLS、ZKLS、LS 或 AL033 开头。']);
            }
        }

        if ($type === 'pre_sale' && empty($model_refs['ids'])) {
            wp_send_json_error(['message' => '售前客户至少选择一个产品型号。']);
        }

        $username = $doc_number;

        if ($password === '') {
            $password = self::generate_password();
        }

        $customers = self::get_all();

        if (isset($customers[$username])) {
            wp_send_json_error(['message' => '用户名已存在。']);
        }

        $customers[$username] = [
            'share_id'       => wp_generate_uuid4(),
            'auth_version'   => 1,
            'serial'         => self::get_next_serial(),
            'type'           => $type,
            'product_models' => $product_models,
            'product_model_ids' => $model_refs['ids'],
            'doc_type'       => $doc_type,
            'hash'           => password_hash($password, PASSWORD_DEFAULT),
            'password_plain' => $password,   // 明文存储以便管理员查看和复制给客户
            'created'        => current_time('mysql'),
            'note'           => $note,
            'first_visit'    => null,
            'last_visit'     => null,
            'visit_count'    => 0,
        ];

        self::save_all($customers);

        wp_send_json_success([
            'username' => $username,
            'password' => $password,
            'message'  => sprintf('客户 "%s" 创建成功。', $username),
        ]);
    }

    /**
     * AJAX: 保存编辑
     */
    public static function ajax_save() {
        self::check_permission();

        $old_username   = sanitize_text_field($_POST['old_username'] ?? '');
        $type           = sanitize_text_field($_POST['type'] ?? '');
        $has_models_field = array_key_exists('product_models', $_POST);
        $model_refs = self::normalize_model_values($_POST['product_models'] ?? []);
        $product_models = $model_refs['slugs'];
        $doc_type       = sanitize_text_field($_POST['doc_type'] ?? '');
        $doc_number     = sanitize_text_field($_POST['doc_number'] ?? '');
        $note           = sanitize_textarea_field(wp_unslash($_POST['note'] ?? ''));
        $password       = is_string($_POST['password'] ?? null) ? wp_unslash($_POST['password']) : '';

        $new_username = !empty($doc_number) ? $doc_number : $old_username;

        if (empty($old_username)) {
            wp_send_json_error(['message' => '请输入用户名。']);
        }

        $customers = self::get_all();

        if (!isset($customers[$old_username])) {
            wp_send_json_error(['message' => '用户不存在。']);
        }

        if ($old_username !== $new_username && isset($customers[$new_username])) {
            wp_send_json_error(['message' => '新用户名已存在。']);
        }

        $data = $customers[$old_username];
        $scope = self::get_user_customer_type();
        if (($type !== '' && !in_array($type, ['pre_sale', 'after_sale'], true))
            || ($scope !== 'both' && (($data['type'] ?? '') !== $scope || ($type !== '' && $type !== $scope)))) {
            wp_send_json_error(['message' => '无权修改该账号类型。']);
        }
        $effective_type = $type !== '' ? $type : (string) ($data['type'] ?? '');
        $type_changed = $effective_type !== (string) ($data['type'] ?? '');
        // A legacy pre_sale account without models may still be edited for its
        // note/password, but a new/changed model submission must never clear
        // its required model list.
        if ($effective_type === 'pre_sale'
            && ($has_models_field || $type_changed)
            && empty($model_refs['ids'])) {
            wp_send_json_error(['message' => '售前客户至少选择一个产品型号。']);
        }
        if ($old_username !== $new_username && empty($data['share_id'])) {
            $data['legacy_username'] = $old_username;
            $data['share_id'] = wp_generate_uuid4();
        }
        if ($type) {
            $data['type'] = $type;
        }
        if ($has_models_field) {
            $data['product_models'] = $product_models;
            $data['product_model_ids'] = $model_refs['ids'];
        }
        if ($doc_type) {
            $data['doc_type'] = $doc_type;
        }
        $data['note'] = $note;
        if ($password !== '') {
            $old_hash = isset($data['hash']) && is_string($data['hash']) ? $data['hash'] : '';
            $password_changed = $old_hash === '' || !password_verify($password, $old_hash);
            $data['hash'] = password_hash($password, PASSWORD_DEFAULT);
            $data['password_plain'] = $password;
            if ($password_changed) {
                // 改密必须吊销旧 Cookie；share_id 保留用于日志归属。
                self::bump_auth_version($data);
            }
        }

        unset($customers[$old_username]);
        $customers[$new_username] = $data;

        self::save_all($customers);

        wp_send_json_success(['message' => '客户已更新。']);
    }

    /**
     * AJAX: 删除客户
     */
    public static function ajax_delete() {
        self::check_permission();

        $username = sanitize_text_field($_POST['username'] ?? '');

        $customers = self::get_all();

        if (!isset($customers[$username])) {
            wp_send_json_error(['message' => '用户不存在。']);
        }

        $scope = self::get_user_customer_type();
        if ($scope !== 'both' && ($customers[$username]['type'] ?? '') !== $scope) wp_send_json_error(['message' => '权限不足。']);
        unset($customers[$username]);
        self::save_all($customers);

        wp_send_json_success();
    }

    /**
     * AJAX: 重置密码
     */
    public static function ajax_reset_password() {
        self::check_permission();

        $username = sanitize_text_field($_POST['username'] ?? '');

        $customers = self::get_all();

        if (!isset($customers[$username])) {
            wp_send_json_error(['message' => '用户不存在。']);
        }

        $scope = self::get_user_customer_type();
        if ($scope !== 'both' && ($customers[$username]['type'] ?? '') !== $scope) wp_send_json_error(['message' => '权限不足。']);
        $new_password = self::generate_password();
        $customers[$username]['hash'] = password_hash($new_password, PASSWORD_DEFAULT);
        $customers[$username]['password_plain'] = $new_password;
        self::bump_auth_version($customers[$username]); // 吊销旧 Cookie，保留 share_id
        self::save_all($customers);

        wp_send_json_success([
            'username' => $username,
            'password' => $new_password,
        ]);
    }

    /**
     * AJAX: CSV 批量导入客户
     *
     * CSV 格式: doc_number, password(可选), type(pre_sale/after_sale), doc_type(quotation/contract/shipping), product_models(分号分隔), note
     */
    public static function ajax_import_csv() {
        self::check_permission();

        if (empty($_FILES['csv_file'])) {
            wp_send_json_error(['message' => '未收到CSV文件。']);
        }

        $file = $_FILES['csv_file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => '文件上传失败。']);
        }

        $handle = fopen($file['tmp_name'], 'r');
        if (!$handle) {
            wp_send_json_error(['message' => '无法打开文件。']);
        }

        // 处理 BOM
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $customers = self::get_all();
        $imported = 0;
        $skipped = 0;
        $results = [];

        $line_num = 0;
        $scope = self::get_user_customer_type();
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $line_num++;

            $username       = trim($row[0] ?? ''); // doc_number = username
            $password       = trim($row[1] ?? '');
            $type           = trim($row[2] ?? 'after_sale');
            $doc_type       = trim($row[3] ?? '');
            $models_raw     = trim($row[4] ?? '');
            $note           = trim($row[5] ?? '');

            // 跳过头行
            if ($line_num === 1 && in_array(strtolower($username), ['username', 'user', '用户名', 'doc_number', '单据号'], true)) {
                continue;
            }

            if (empty($username)) {
                $skipped++;
                continue;
            }

            if (!in_array($type, ['pre_sale', 'after_sale'], true)) {
                $type = 'after_sale';
            }

            if ($scope !== 'both' && ($type !== $scope || (isset($customers[$username]) && ($customers[$username]['type'] ?? '') !== $scope))) {
                $skipped++;
                continue;
            }
            $product_models = [];
            if (!empty($models_raw)) {
                $product_models = array_filter(array_map('trim', explode(';', $models_raw)));
            }
            $model_refs = self::normalize_model_values($product_models);
            if ($type === 'pre_sale' && empty($model_refs['ids'])) {
                $skipped++;
                continue;
            }

            if (empty($password)) {
                $password = self::generate_password();
            }

            $is_new = !isset($customers[$username]);
            $existing = $customers[$username] ?? [];
            $auth_version = self::get_auth_version($existing);
            $old_hash = isset($existing['hash']) && is_string($existing['hash']) ? $existing['hash'] : '';
            if (!$is_new && ($old_hash === '' || !password_verify($password, $old_hash))) {
                // CSV 导入也会替换密码；密码变化时吊销旧会话。
                $auth_version++;
            }

            $customers[$username] = [
                'share_id'       => $is_new ? wp_generate_uuid4() : ($existing['share_id'] ?? ''),
                'auth_version'   => $auth_version,
                'serial'         => $existing['serial'] ?? ($is_new ? self::get_next_serial() : ''),
                'type'           => $type,
                'product_models' => $model_refs['slugs'],
                'product_model_ids' => $model_refs['ids'],
                'doc_type'       => $doc_type,
                'hash'           => password_hash($password, PASSWORD_DEFAULT),
                'password_plain' => $password,   // 明文存储以便管理员查看
                'created'        => $existing['created'] ?? current_time('mysql'),
                'note'           => $note,
                'first_visit'    => $existing['first_visit'] ?? null,
                'last_visit'     => $existing['last_visit'] ?? null,
                'visit_count'    => $existing['visit_count'] ?? 0,
            ] + $existing;

            $results[] = [
                'username' => $username,
                'password' => $password,
                'is_new'   => $is_new,
            ];

            $imported++;
        }

        fclose($handle);
        self::save_all($customers);

        wp_send_json_success([
            'imported' => $imported,
            'skipped'  => $skipped,
            'results'  => $results,
        ]);
    }

    /**
     * AJAX: 清空访问日志
     */
    public static function ajax_delete_logs() {
        self::check_permission();
        self::get_all(); // Preserve visit statistics before clearing retained logs.
        $logs = get_option('lisun_access_logs', []);
        if (!is_array($logs)) {
            $logs = [];
        }
        $scope = self::get_user_customer_type();
        if ($scope === 'both') {
            update_option('lisun_access_logs', []);
            wp_send_json_success();
        }

        // 非 both 管理员只能删除自己 scope 内的客户日志；提交的过滤条件不影响范围。
        // 归属解析规则与 Lisun_Manual_Share_List::logs() 一致：优先 share_id，
        // 其次只承认升级前账号的 legacy_username/同名的无 share_id 日志。
        $customers = self::get_all();
        $remaining = [];
        foreach ($logs as $row) {
            if (!is_array($row)) {
                $remaining[] = $row;
                continue;
            }
            $owner = self::log_owner($customers, $row);
            if ($owner !== null && ($customers[$owner]['type'] ?? '') === $scope) {
                continue;
            }
            $remaining[] = $row;
        }
        update_option('lisun_access_logs', array_values($remaining));
        wp_send_json_success();
    }

    /**
     * 解析一条访问日志归属于哪个当前客户（与 Share_List::logs 的范围归属保持一致）。
     */
    private static function log_owner($customers, $row) {
        if (!is_array($customers) || !is_array($row)) {
            return null;
        }
        $share_id = isset($row['share_id']) ? (string) $row['share_id'] : '';
        if ($share_id !== '') {
            $owner = null;
            foreach ($customers as $name => $data) {
                if ((string) ($data['share_id'] ?? '') === $share_id) {
                    $owner = (string) $name;
                }
            }
            return $owner;
        }
        $legacy = isset($row['username']) ? (string) $row['username'] : '';
        if ($legacy === '') {
            return null;
        }
        $owner = null;
        foreach ($customers as $name => $data) {
            $legacy_name = $data['legacy_username'] ?? (empty($data['share_id']) ? $name : '');
            if ((string) $legacy_name === $legacy) {
                $owner = (string) $name;
            }
        }
        if ($owner === null) {
            return null;
        }
        // 旧用户名可能曾被另一位客户使用：早于当前客户创建时间的无 share_id 日志不归它。
        if (($row['time'] ?? '') < ($customers[$owner]['created'] ?? '')) {
            return null;
        }
        return $owner;
    }

    /**
     * AJAX: 获取 manual CPT 所有标签（供产品型号下拉选择，只读不可新建）
     */
    public static function ajax_get_manual_tags() {
        self::check_permission();
        wp_send_json_success(self::get_manual_tags());
    }

    /**
     * AJAX: 搜索/筛选客户
     */
    public static function ajax_search_customers() {
        self::check_permission();

        $filter_type   = sanitize_text_field($_POST['filter_type'] ?? '');
        $search        = sanitize_text_field($_POST['search'] ?? '');

        $customers = self::get_all();
        $filtered = [];
        $scope = self::get_user_customer_type();

        foreach ($customers as $username => $data) {
            if ($scope !== 'both' && ($data['type'] ?? '') !== $scope) continue;
            // 类型筛选
            if ($filter_type && ($data['type'] ?? '') !== $filter_type) {
                continue;
            }

            // 搜索：匹配用户名或产品型号
            if ($search) {
                $match_user = (stripos($username, $search) !== false);
                $match_model = false;
                $models = $data['product_models'] ?? [];
                foreach ($models as $m) {
                    if (stripos($m, $search) !== false) {
                        $match_model = true;
                        break;
                    }
                }
                if (!$match_user && !$match_model) {
                    continue;
                }
            }

            $filtered[$username] = $data;
        }

        wp_send_json_success($filtered);
    }

}

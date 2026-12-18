<?php
/**
 * 重复图片扫描与清理模块
 *
 * 分批异步处理，每批最多 50 个附件，避免 Cloudflare 524 超时。
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lisun_Manual_Image_Cleaner {

    use Lisun_Manual_Nonce_Trait;

    const CHUNK_SIZE = 50; // 每批处理的附件数

    public static function init() {
        add_action('wp_ajax_lisun_image_scan', [__CLASS__, 'ajax_scan_chunk']);
        add_action('wp_ajax_lisun_image_clean', [__CLASS__, 'ajax_clean_chunk']);
    }

    // ==================== 分批扫描 ====================

    /**
     * AJAX: 分批扫描（前端串行调用，直到 has_more=false）
     */
    public static function ajax_scan_chunk() {
        self::check_nonce();

        $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;
        $accumulated = isset($_POST['accumulated']) ? json_decode(stripslashes($_POST['accumulated']), true) : null;
        if (!is_array($accumulated)) $accumulated = ['hash_groups' => [], 'total_attachments' => 0, 'total_bytes' => 0, 'orphan_count' => 0];

        // 1. 收集所有待扫描的附件 ID（只做一次，offset=0 时）
        $all_ids = null;
        if ($offset === 0) {
            $all_ids = self::collect_attachment_ids();
            if (empty($all_ids)) {
                wp_send_json_success([
                    'done'              => true,
                    'total_attachments'  => 0,
                    'duplicate_groups'   => [],
                    'wasted_bytes'       => 0,
                    'wasted_mb'          => 0,
                    'orphan_count'       => 0,
                    'total_mb'           => 0,
                ]);
                return;
            }
            // 缓存到 transient，后续批次复用
            set_transient('lisun_img_scan_ids', $all_ids, 300);
            set_transient('lisun_img_scan_refs', [
                'referenced'  => self::get_all_referenced_attachment_ids(),
                'map_ids'     => self::get_map_attachment_ids(),
                'attached'    => self::get_attached_attachment_ids(),
            ], 300);
        } else {
            $all_ids = get_transient('lisun_img_scan_ids');
            if (empty($all_ids)) {
                wp_send_json_error(['message' => '扫描会话已过期，请重新扫描。']);
                return;
            }
        }

        $refs = get_transient('lisun_img_scan_refs') ?: [];
        $referenced_ids = isset($refs['referenced']) && is_array($refs['referenced']) ? $refs['referenced'] : [];
        $map_attachment_ids = isset($refs['map_ids']) && is_array($refs['map_ids']) ? $refs['map_ids'] : [];
        $attached_ids = isset($refs['attached']) && is_array($refs['attached']) ? $refs['attached'] : [];
        // referenced_ids 现在覆盖全站正文 / meta / options 等真实引用；
        // attached_ids 只是“挂在说明书下的子附件”这个弱信号，仅用于挑选保留副本。
        $all_referenced = array_unique(array_merge($referenced_ids, $map_attachment_ids, $attached_ids));

        // 2. 处理本批（只取 CHUNK_SIZE 个）
        $batch = array_slice($all_ids, $offset, self::CHUNK_SIZE);
        $hash_groups = $accumulated['hash_groups'];

        foreach ($batch as $attach_id) {
            $attach_id = intval($attach_id);
            $file_path = get_attached_file($attach_id);
            if (!$file_path || !file_exists($file_path)) continue;

            $md5 = md5_file($file_path);
            $file_size = filesize($file_path);
            $accumulated['total_bytes'] += $file_size;
            $accumulated['total_attachments']++;

            $is_referenced = in_array($attach_id, $all_referenced);
            if (!$is_referenced) $accumulated['orphan_count']++;

            if (!isset($hash_groups[$md5])) $hash_groups[$md5] = [];
            $hash_groups[$md5][] = [
                'id'           => $attach_id,
                'file'         => basename($file_path),
                'path'         => $file_path,
                'url'          => wp_get_attachment_url($attach_id),
                'size'         => $file_size,
                'referenced'   => $is_referenced,
                'in_img_maps'  => in_array($attach_id, $map_attachment_ids),
                'in_content'   => in_array($attach_id, $referenced_ids),
                'date'         => get_the_date('Y-m-d H:i:s', $attach_id),
            ];
        }

        $accumulated['hash_groups'] = $hash_groups;
        $offset += count($batch);
        $has_more = $offset < count($all_ids);

        // 3. 返回分片结果（中间批次不计算重复详情，最后一批统一计算）
        if ($has_more) {
            wp_send_json_success([
                'done'       => false,
                'offset'     => $offset,
                'accumulated'=> json_encode($accumulated),
                'total_ids'  => count($all_ids),
                'processed'  => $offset,
                'progress'   => round(($offset / count($all_ids)) * 100),
            ]);
        }

        // 最后一批：计算重复详情
        $duplicate_groups = [];
        $wasted_bytes = 0;

        foreach ($hash_groups as $md5 => $group) {
            if (count($group) <= 1) continue;
            usort($group, function ($a, $b) {
                $a_score = ($a['referenced'] ? 100 : 0) + ($a['in_content'] ? 50 : 0) + ($a['in_img_maps'] ? 30 : 0);
                $b_score = ($b['referenced'] ? 100 : 0) + ($b['in_content'] ? 50 : 0) + ($b['in_img_maps'] ? 30 : 0);
                if ($a_score !== $b_score) return $b_score - $a_score;
                return strcmp($a['date'], $b['date']);
            });

            $keeper = $group[0];
            $duplicates = array_slice($group, 1);
            foreach ($duplicates as $dup) {
                $wasted_bytes += $dup['size'];
                $meta = wp_get_attachment_metadata($dup['id']);
                if (!empty($meta['sizes'])) {
                    foreach ($meta['sizes'] as $size_info) {
                        if (!empty($size_info['file'])) {
                            $thumb_path = dirname($dup['path']) . '/' . $size_info['file'];
                            if (file_exists($thumb_path)) $wasted_bytes += filesize($thumb_path);
                        }
                    }
                }
            }

            $duplicate_groups[] = [
                'md5'        => $md5,
                'count'      => count($group),
                'keeper'     => $keeper,
                'duplicates' => $duplicates,
                'total_size' => array_sum(array_column($group, 'size')),
            ];
        }

        // 缓存扫描结果供清理使用
        set_transient('lisun_img_scan_result', $duplicate_groups, 300);

        $total_dup = array_sum(array_column($duplicate_groups, 'count')) - count($duplicate_groups);

        wp_send_json_success([
            'done'              => true,
            'total_attachments'  => $accumulated['total_attachments'],
            'duplicate_groups'   => $duplicate_groups,
            'duplicate_count'    => $total_dup,
            'wasted_bytes'       => $wasted_bytes,
            'wasted_mb'          => round($wasted_bytes / 1048576, 2),
            'orphan_count'       => $accumulated['orphan_count'],
            'total_mb'           => round($accumulated['total_bytes'] / 1048576, 2),
        ]);

        delete_transient('lisun_img_scan_ids');
        delete_transient('lisun_img_scan_refs');
    }

    // ==================== 分批清理 ====================

    /**
     * AJAX: 分批清理（前端串行调用，每次只处理一个重复图片，避免超时）
     */
    public static function ajax_clean_chunk() {
        self::check_nonce();
        set_time_limit(30);

        $group_index = isset($_POST['group_index']) ? intval($_POST['group_index']) : 0;
        $dup_index   = isset($_POST['dup_index'])   ? intval($_POST['dup_index'])   : 0;
        $dry_run     = !empty($_POST['dry_run']);

        $results = isset($_POST['accumulated_results']) ? json_decode(stripslashes($_POST['accumulated_results']), true) : null;
        if (!is_array($results)) {
            $results = ['deleted_count' => 0, 'freed_bytes' => 0, 'errors' => [], 'updated_maps' => 0, 'updated_posts' => 0];
        }

        $duplicate_groups = get_transient('lisun_img_scan_result');
        if (empty($duplicate_groups)) {
            wp_send_json_error(['message' => '扫描结果已过期，请重新扫描后再清理。']);
            return;
        }

        $total_groups = count($duplicate_groups);

        // 计算总重复数（用于精确进度）
        $total_dups = 0;
        foreach ($duplicate_groups as $g) {
            $total_dups += count($g['duplicates']);
        }

        // 全部组处理完毕
        if ($group_index >= $total_groups) {
            $results['freed_mb'] = round($results['freed_bytes'] / 1048576, 2);
            delete_transient('lisun_img_scan_result');
            wp_send_json_success(['done' => true, 'results' => $results]);
            return;
        }

        $group      = $duplicate_groups[$group_index];
        $keeper     = $group['keeper'];
        $keeper_url = $keeper['url'];
        $keeper_id  = $keeper['id'];
        $duplicates = $group['duplicates'];

        // 当前组所有重复项已处理完 → 跳到下一组
        if ($dup_index >= count($duplicates)) {
            $next_group = $group_index + 1;
            $has_more   = $next_group < $total_groups;

            // 累计已处理数量
            $processed = 0;
            for ($i = 0; $i <= $group_index; $i++) {
                $processed += count($duplicate_groups[$i]['duplicates']);
            }

            wp_send_json_success([
                'done'                => !$has_more,
                'group_index'         => $group_index,
                'dup_index'           => $dup_index,
                'next_group_index'    => $has_more ? $next_group : $group_index,
                'next_dup_index'      => 0,
                'total_groups'        => $total_groups,
                'accumulated_results' => json_encode($results),
                'progress'            => $has_more ? round(($processed / max($total_dups, 1)) * 100) : 100,
            ]);
            return;
        }

        // ---- 只处理当前这一个重复项 ----
        $dup    = $duplicates[$dup_index];
        $dup_id = (int) $dup['id'];
        $keeper_id = (int) $keeper_id;

        if (!isset($results['skipped_count'])) $results['skipped_count'] = 0;
        if (!isset($results['skipped']) || !is_array($results['skipped'])) $results['skipped'] = [];

        if (!$dry_run) {
            $img_maps     = get_option('lisun_img_maps', []);
            $maps_updated = false;

            // 更新 lisun_img_maps
            foreach ($img_maps as $name => &$entry) {
                if (!empty($entry['attachment_id']) && intval($entry['attachment_id']) === $dup_id) {
                    $entry['attachment_id'] = $keeper_id;
                    $entry['url']           = $keeper_url;
                    $entry['thumb']         = wp_get_attachment_image_url($keeper_id, 'thumbnail');
                    $results['updated_maps']++;
                    $maps_updated = true;
                }
            }
            unset($entry);

            // 写入映射表后再做“删除前实时复查”，避免把旧映射当成引用或漏掉新引用。
            if ($maps_updated) {
                update_option('lisun_img_maps', $img_maps);
            }

            // 只改写插件自己管理的 manual 正文；其它 post type 的正文不擅改，只保留附件。
            $results['updated_posts'] += self::update_content_image_refs($dup_id, $keeper_id, $keeper_url);

            /* 删除前实时重查全站引用（fresh=true，不受扫描快照影响）。
               只要其它位置（其它 post type 正文、特色图 / ACF 等 post/term meta、options、
               term 描述等）仍引用这个附件，就保留它，绝不物理删除。 */
            $live = array_flip(self::get_all_referenced_attachment_ids(true));
            if (isset($live[$dup_id])) {
                $results['skipped_count']++;
                $results['skipped'][] = $dup_id;
            } else {
                $meta_before = wp_get_attachment_metadata($dup_id);
                $delete_result = wp_delete_attachment($dup_id, true);
                if ($delete_result === false || is_wp_error($delete_result)) {
                    $results['errors'][] = "无法删除附件 #{$dup_id}: {$dup['file']}";
                } else {
                    $results['deleted_count']++;
                    $results['freed_bytes'] += $dup['size'];
                    if (!empty($meta_before['sizes'])) {
                        foreach ($meta_before['sizes'] as $size_info) {
                            if (!empty($size_info['file'])) {
                                $thumb_path = dirname($dup['path']) . '/' . $size_info['file'];
                                if (file_exists($thumb_path)) {
                                    $results['freed_bytes'] += filesize($thumb_path);
                                }
                            }
                        }
                    }
                }
            }
        }

        // ---- 计算下一个位置 ----
        $next_dup         = $dup_index + 1;
        $has_more_in_group = $next_dup < count($duplicates);
        $has_more_groups   = ($group_index + 1) < $total_groups;
        $has_more          = $has_more_in_group || $has_more_groups;

        // 累计已处理数量
        $processed = 0;
        for ($i = 0; $i < $group_index; $i++) {
            $processed += count($duplicate_groups[$i]['duplicates']);
        }
        $processed += $next_dup;

        wp_send_json_success([
            'done'                => !$has_more,
            'group_index'         => $group_index,
            'dup_index'           => $dup_index,
            'next_group_index'    => $has_more_in_group ? $group_index : ($has_more_groups ? $group_index + 1 : $group_index),
            'next_dup_index'      => $has_more_in_group ? $next_dup : 0,
            'total_groups'        => $total_groups,
            'accumulated_results' => json_encode($results),
            'progress'            => $has_more ? round(($processed / max($total_dups, 1)) * 100) : 100,
        ]);
    }

    // ==================== 辅助方法 ====================

    private static function collect_attachment_ids() {
        global $wpdb;

        $referenced_ids = self::get_all_referenced_attachment_ids();
        $map_ids = self::get_map_attachment_ids();
        $all_referenced = array_unique(array_merge($referenced_ids, $map_ids));

        $where = '';
        if (!empty($all_referenced)) {
            $where = "ID IN (" . implode(',', array_map('intval', $all_referenced)) . ") OR ";
        }
        $where .= "post_mime_type LIKE 'image/%'";

        // 限制总数避免无限扫描
        $ids = $wpdb->get_col("
            SELECT ID FROM {$wpdb->posts}
            WHERE post_type = 'attachment' AND ({$where})
            ORDER BY ID DESC
            LIMIT 5000
        ");

        return $ids ?: [];
    }

    private static function get_map_attachment_ids() {
        $img_maps = get_option('lisun_img_maps', []);
        $ids = [];
        foreach ($img_maps as $entry) {
            if (!empty($entry['attachment_id'])) $ids[] = intval($entry['attachment_id']);
        }
        return array_unique($ids);
    }

    /** 挂在 manual 文章下的子附件（弱信号，仅用于挑选保留副本；不作为“其它引用”阻止删除）。 */
    private static function get_attached_attachment_ids() {
        global $wpdb;
        $ids = $wpdb->get_col("
            SELECT ID FROM {$wpdb->posts}
            WHERE post_type = 'attachment'
              AND post_parent IN (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'manual')
        ");
        return array_map('intval', (array) $ids);
    }

    /**
     * 全站引用扫描：返回仍被引用的附件 ID（宁可多报，不可漏报）。
     *
     * 覆盖：
     *  - 所有 post type / 状态的 post_content：wp-image-N、wp-att-N、attachment_N、gallery 短代码
     *    （ids/include）、Gutenberg/页面构建器 JSON 的 id 字段、/uploads/ 下的图片 URL；
     *  - 全部 post meta（含特色图 _thumbnail_id、ACF、页面构建器设置等）与 term meta；
     *  - term 描述；
     *  - 全部 options（跳过 transients —— 那是缓存，包括本插件自己的扫描快照）。
     *
     * @param bool $fresh true 时忽略同一请求内的缓存重查（清理前实时校验用）
     * @return int[]
     */
    public static function get_all_referenced_attachment_ids($fresh = false) {
        static $cache = null;
        if (!$fresh && is_array($cache)) {
            return $cache;
        }
        $ids = [];
        self::collect_post_content_refs($ids);
        self::collect_term_description_refs($ids);
        self::collect_meta_refs($ids);
        self::collect_option_refs($ids);
        $ids = array_values(array_unique(array_filter(array_map('intval', array_keys($ids)))));
        sort($ids);
        $cache = $ids;
        return $cache;
    }

    /** 所有 post type / 状态的正文（分块读取，避免一次拉取全部正文占满内存）。 */
    private static function collect_post_content_refs(array &$ids) {
        global $wpdb;
        $last_id = 0;
        do {
            $rows = $wpdb->get_results(
                "SELECT ID, post_content FROM {$wpdb->posts}"
                . " WHERE ID > " . (int) $last_id
                . " AND post_content <> ''"
                . " AND (post_content LIKE '%wp-image-%' OR post_content LIKE '%wp-att-%'"
                . " OR post_content LIKE '%attachment_%' OR post_content LIKE '%[gallery%'"
                . " OR post_content LIKE '%uploads/%' OR post_content LIKE '%\"id\":%')"
                . " ORDER BY ID ASC LIMIT 200"
            );
            if (empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $last_id = max($last_id, (int) $row->ID);
                self::extract_refs_from_text((string) $row->post_content, $ids);
            }
        } while (count($rows) === 200);
    }

    private static function collect_term_description_refs(array &$ids) {
        global $wpdb;
        if (empty($wpdb->term_taxonomy)) {
            return;
        }
        $rows = $wpdb->get_results(
            "SELECT term_taxonomy_id, description FROM {$wpdb->term_taxonomy} WHERE description <> ''"
        );
        foreach ((array) $rows as $row) {
            self::extract_refs_from_text((string) $row->description, $ids);
        }
    }

    /** 全部 post meta + term meta。 */
    private static function collect_meta_refs(array &$ids) {
        global $wpdb;
        foreach (['postmeta' => 'post_id', 'termmeta' => 'term_id'] as $table => $object_col) {
            if (empty($wpdb->$table)) {
                continue;
            }
            $table_name = $wpdb->$table;
            $last = 0;
            do {
                $rows = $wpdb->get_results(
                    "SELECT meta_id, {$object_col} AS object_id, meta_key, meta_value FROM {$table_name}"
                    . " WHERE meta_id > " . (int) $last
                    . " ORDER BY meta_id ASC LIMIT 500"
                );
                if (empty($rows)) {
                    break;
                }
                foreach ($rows as $row) {
                    $last = max($last, (int) $row->meta_id);
                    if (self::is_noise_meta_key((string) $row->meta_key)) {
                        continue;
                    }
                    self::extract_refs_from_value($row->meta_value, $ids);
                }
            } while (count($rows) === 500);
        }
    }

    /** 全部 options（跳过 transients 与插件自己的扫描快照，否则扫描结果会把自己算成引用）。 */
    private static function collect_option_refs(array &$ids) {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options}");
        foreach ((array) $rows as $row) {
            $name = (string) $row->option_name;
            if ($name === '') {
                continue;
            }
            if (strpos($name, '_transient_') === 0 || strpos($name, '_site_transient_') === 0) {
                continue;
            }
            if (strpos($name, 'lisun_img_scan_') === 0) {
                continue;
            }
            self::extract_refs_from_value($row->option_value, $ids);
        }
    }

    /**
     * 明确不属于“引用”的 meta：附件自身的尺寸/文件信息、编辑锁、模板名等。
     * 不跳过的话，_wp_attachment_metadata 里的宽高/文件大小数字会被误当成附件 ID，
     * 让所有重复图看起来都被引用、清理永远无效。
     */
    private static function is_noise_meta_key($key) {
        static $skip = [
            '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_attached_file',
            '_wp_attachment_image_alt', '_edit_lock', '_edit_last', '_wp_page_template',
            '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_time', '_wp_trash_meta_status',
        ];
        if (in_array($key, $skip, true)) {
            return true;
        }
        return strpos($key, '_wp_attachment_metadata') === 0;
    }

    /** 从 meta / option 的值里提取附件 ID（整数、ID 列表、序列化/JSON、URL）。 */
    private static function extract_refs_from_value($value, array &$ids) {
        if (is_int($value)) {
            if ($value > 0) $ids[$value] = true;
            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                if (is_int($k) && $k > 0) $ids[$k] = true;
                self::extract_refs_from_value($v, $ids);
            }
            return;
        }
        if (is_object($value)) {
            self::extract_refs_from_value(get_object_vars($value), $ids);
            return;
        }
        if (!is_string($value)) {
            return;
        }
        $s = trim($value);
        if ($s === '') {
            return;
        }

        // 单个整数（_thumbnail_id、ACF 图片 ID 等）或逗号分隔 ID 列表（图库字段等）
        if (preg_match('/^\d+$/', $s)) {
            $n = (int) $s;
            if ($n > 0) $ids[$n] = true;
            return;
        }
        if (preg_match('/^\d+(?:\s*,\s*\d+)+$/', $s)) {
            foreach (preg_split('/\s*,\s*/', $s) as $n) {
                if ((int) $n > 0) $ids[(int) $n] = true;
            }
            return;
        }

        // 序列化 / JSON（ACF、页面构建器、theme_mods 等）
        $decoded = null;
        // 直接用 serialize 的形态判断，不依赖 WordPress 的 is_serialized()（方便独立测试）。
        if (preg_match('/^(?:a|O|s|i|d|b):/', $s) || $s === 'N;') {
            $decoded = @unserialize(trim($s), ['allowed_classes' => false]);
        } elseif ($s[0] === '{' || $s[0] === '[') {
            $decoded = json_decode($s, true);
        }
        if (is_array($decoded)) {
            self::extract_refs_from_value($decoded, $ids);
        }

        self::extract_refs_from_text($s, $ids);
    }

    /** 从正文 / 文本中提取附件 ID：wp-image-N、attachment_N、gallery 短代码、内嵌 JSON 的 id、图片 URL。 */
    private static function extract_refs_from_text($text, array &$ids) {
        if (!is_string($text) || $text === '') {
            return;
        }
        foreach ([
            '/wp-image-(\d+)/i',
            '/wp-att-(\d+)/i',
            '/(?<![A-Za-z0-9_])attachment_(\d+)/i',
        ] as $pattern) {
            if (preg_match_all($pattern, $text, $m)) {
                foreach ($m[1] as $n) {
                    if ((int) $n > 0) $ids[(int) $n] = true;
                }
            }
        }

        // [gallery ids="1,2,3"] / [gallery include="..."]
        if (preg_match_all('/\[gallery\b[^\]]*\]/i', $text, $g)) {
            foreach ($g[0] as $shortcode) {
                if (preg_match_all('/\b(?:ids|include)\s*=\s*["\']?([0-9,\s]+)/i', $shortcode, $gm)) {
                    foreach ($gm[1] as $list) {
                        foreach (preg_split('/[,\s]+/', trim($list)) as $n) {
                            if ((int) $n > 0) $ids[(int) $n] = true;
                        }
                    }
                }
            }
        }

        // Gutenberg / 页面构建器内嵌 JSON 中的 id 字段
        if (preg_match_all('/["\'](?:id|ids|image_id|attachment_id|thumbnail_id|featured_image)["\']\s*[:=]\s*["\']?\[?\s*([0-9,\s]+)/i', $text, $m)) {
            foreach ($m[1] as $list) {
                foreach (preg_split('/[,\s]+/', trim($list)) as $n) {
                    if ((int) $n > 0) $ids[(int) $n] = true;
                }
            }
        }
        // data-id="123" / data-attachment-id="123"
        if (preg_match_all('/\bdata-(?:id|ids|attachment-id|image-id)\s*=\s*["\']([0-9,\s]+)["\']/i', $text, $m)) {
            foreach ($m[1] as $list) {
                foreach (preg_split('/[,\s]+/', trim($list)) as $n) {
                    if ((int) $n > 0) $ids[(int) $n] = true;
                }
            }
        }

        // 图片 URL：先处理 JSON 转义（\/）和 HTML 实体，再解析 /uploads/ 下的地址
        if (strpos($text, 'uploads') === false) {
            return;
        }
        $check = html_entity_decode(str_replace('\\/', '/', $text), ENT_QUOTES, 'UTF-8');
        if (preg_match_all('~https?://[^\s"\'<>()]+~i', $check, $m)) {
            foreach (array_unique($m[0]) as $url) {
                $url = rtrim($url, ".,;:!?]}>");
                if (strpos($url, '/uploads/') === false) {
                    continue;
                }
                $aid = self::resolve_attachment_id_from_url($url);
                if ($aid > 0) $ids[$aid] = true;
            }
        }
    }

    /** URL → 附件 ID；找不到精确匹配时去掉 -WxH 尺寸后缀再试一次（缩略图 URL）。 */
    private static function resolve_attachment_id_from_url($url) {
        static $cache = [];
        $url = preg_replace('/[?#].*$/', '', (string) $url);
        if ($url === '') {
            return 0;
        }
        if (array_key_exists($url, $cache)) {
            return $cache[$url];
        }
        $id = 0;
        if (function_exists('attachment_url_to_postid')) {
            $id = (int) attachment_url_to_postid($url);
            if ($id <= 0 && preg_match('/-\d+x\d+(\.[A-Za-z0-9]+)$/', $url)) {
                $id = (int) attachment_url_to_postid(preg_replace('/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $url));
            }
        }
        $cache[$url] = $id;
        return $id;
    }

    private static function update_content_image_refs($old_id, $new_id, $new_url) {
        global $wpdb;
        $count = 0;
        $old_id = (int) $old_id;
        $new_id = (int) $new_id;
        $old_url = wp_get_attachment_url($old_id);

        // 只取可能命中的 manual 正文：wp-image-ID、JSON "id":ID、旧 URL。
        $like = ["post_content LIKE %s"];
        $args = ['%wp-image-' . $old_id . '%'];
        $like[] = "post_content LIKE %s";
        $args[] = '%"id":' . $old_id . '%';
        if ($old_url) {
            $like[] = "post_content LIKE %s";
            $args[] = '%' . $wpdb->esc_like($old_url) . '%';
        }
        array_unshift($args, "
            SELECT ID, post_content FROM {$wpdb->posts}
            WHERE post_type = 'manual'
              AND (" . implode(' OR ', $like) . ")
        ");
        $posts = $wpdb->get_results($wpdb->prepare(...$args));

        foreach ($posts as $post) {
            $content = $post->post_content;
            $changed = false;

            // 必须带数字边界：wp-image-12 不能改到 wp-image-123 上。
            $replaced = preg_replace('/wp-image-' . $old_id . '(?![0-9])/', 'wp-image-' . $new_id, $content, -1, $hits);
            if (is_string($replaced) && $hits > 0) {
                $content = $replaced;
                $changed = true;
            }
            // Gutenberg / 页面构建器 JSON 的 "id":N（同样不能改到 "id":N0 上）。
            $replaced = preg_replace('/("id"\s*:\s*)' . $old_id . '(?![0-9])/', '${1}' . $new_id, $content, -1, $hits);
            if (is_string($replaced) && $hits > 0) {
                $content = $replaced;
                $changed = true;
            }
            // 经典编辑器 [gallery ids="..."] / include="..." 里的 ID。
            $replaced = preg_replace_callback('/\[gallery\b[^\]]*\]/i', static function ($sc) use ($old_id, $new_id) {
                return preg_replace_callback(
                    '/(\b(?:ids|include)\s*=\s*["\']?)([0-9][0-9,\s]*)/i',
                    static function ($attr) use ($old_id, $new_id) {
                        return $attr[1] . preg_replace('/(?<!\d)' . $old_id . '(?!\d)/', (string) $new_id, $attr[2]);
                    },
                    $sc[0]
                );
            }, $content, -1, $hits);
            if (is_string($replaced) && $hits > 0 && $replaced !== $content) {
                $content = $replaced;
                $changed = true;
            }
            if ($old_url && strpos($content, $old_url) !== false) {
                $replaced = preg_replace_callback(
                    '~' . preg_quote($old_url, '~') . '(?![A-Za-z0-9_.%-])~i',
                    static function () use ($new_url) { return $new_url; },
                    $content,
                    -1,
                    $hits
                );
                if (is_string($replaced) && $hits > 0) {
                    $content = $replaced;
                    $changed = true;
                }
            }

            if ($changed && is_string($content)) {
                // Use the WordPress write path so post_modified, object cache
                // and save_post_manual translation-staleness detection stay in
                // sync with the actual Chinese source HTML.
                $updated = wp_update_post([
                    'ID' => (int) $post->ID,
                    'post_content' => $content,
                ], true);
                if (!is_wp_error($updated)) $count++;
            }
        }

        return $count;
    }
}

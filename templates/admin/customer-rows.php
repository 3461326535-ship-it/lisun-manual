<?php defined('ABSPATH') || exit; ?>
<?php if (!empty($customers)): ?>
    <?php foreach ($customers as $username => $data):
        $row_type = $data['type'] ?? '';
        $visits = (int) ($data['visit_count'] ?? 0);
    $model_terms = Lisun_Manual_Customer::get_model_terms($data);
    $model_values = array_map(static function ($term) {
        return ['id' => (int) $term->term_id, 'slug' => $term->slug, 'name' => strtoupper($term->name)];
    }, $model_terms);
    foreach (($data['product_models'] ?? []) as $legacy_model) {
        if (!Lisun_Manual_Customer::resolve_model_term($legacy_model)) {
            $model_values[] = ['slug' => (string) $legacy_model, 'name' => strtoupper((string) $legacy_model)];
        }
    }
    ?>
    <tr data-username="<?php echo esc_attr($username); ?>"
        data-type="<?php echo esc_attr($row_type); ?>"
        data-doctype="<?php echo esc_attr($data['doc_type'] ?? ''); ?>"
        data-note="<?php echo esc_attr($data['note'] ?? ''); ?>"
        data-models="<?php echo esc_attr(wp_json_encode(array_values($model_values))); ?>">
        <td><?php echo esc_html($data['serial'] ?? '—'); ?></td>
        <td>
            <?php if (($data['type'] ?? '') === 'pre_sale'): ?>
                <span class="lisun-type-badge lisun-type-pre">售前</span>
            <?php else: ?>
                <span class="lisun-type-badge lisun-type-after">售后</span>
            <?php endif; ?>
        </td>
        <td>
            <?php foreach ($model_values as $model): ?>
                <span class="lisun-model-chip-inline"><?php echo esc_html($model['name']); ?></span>
            <?php endforeach; ?>
            <?php if (!$model_values) echo '—'; ?>
        </td>
        <td>
            <span class="lisun-copy-text" title="点击复制"><?php echo esc_html($username); ?></span>
        </td>
        <td>
            <span class="lisun-password-text" data-username="<?php echo esc_attr($username); ?>" title="点击复制密码"><?php echo esc_html($data['password_plain'] ?? (!empty($data['hash']) ? '••••••（已加密，请重置）' : '—')); ?></span>
        </td>
        <?php foreach (['created', 'first_visit', 'last_visit'] as $field): ?>
            <td><?php echo esc_html(!empty($data[$field]) ? $data[$field] : '—'); ?></td>
        <?php endforeach; ?>
        <td>
            <?php if ($visits > 0): ?>
                <button type="button" class="button-link share-visits" aria-label="<?php echo esc_attr($username . ' 的访问日志，共访问 ' . $visits . ' 次'); ?>"><?php echo $visits; ?></button>
            <?php else: ?>0<?php endif; ?>
        </td>
        <td>
            <button type="button" class="button button-small lisun-edit-customer" data-username="<?php echo esc_attr($username); ?>">编辑</button>
            <button type="button" class="button button-small lisun-reset-password"
                    data-username="<?php echo esc_attr($username); ?>">
                重置密码
            </button>
            <?php if (!empty($model_terms) || !empty($data['product_models'] ?? [])): ?>
            <?php
            // 售前、售后统一：每个已选型号取一篇对应说明书，
            // 多个链接在复制时按当前型号顺序用换行连接。
            $copy_urls = [];
            foreach ($model_terms as $term) {
                $m = get_posts([
                    'post_type'      => 'manual',
                    'posts_per_page' => 1,
                    'tax_query'      => [['taxonomy' => 'post_tag', 'field' => 'term_id', 'terms' => Lisun_Manual_Customer::get_equivalent_model_ids($term)]],
                    'post_status'    => 'publish',
                ]);
                if (!empty($m)) {
                    $url = get_permalink($m[0]);
                    if ($url) $copy_urls[] = $url;
                }
            }
            $copy_urls = array_values(array_unique(array_filter($copy_urls)));
            // 保持“选了型号就有按钮”：历史数据若型号已删除或尚无
            // 对应说明书，沿用原逻辑复制说明书首页。
            if (empty($copy_urls)) $copy_urls[] = home_url('/manual/');
            $copy_value = implode("\n", $copy_urls);
            $copy_password = (string) ($data['password_plain'] ?? '');
            ?>
            <button type="button" class="button button-small lisun-copy-auth-url" style="color:#2271b1;"
                    data-url="<?php echo esc_attr($copy_value); ?>">
                复制链接
            </button>
            <button type="button" class="button button-small lisun-copy-all" style="color:#2271b1;"
                    data-url="<?php echo esc_attr($copy_value); ?>"
                    data-username="<?php echo esc_attr($username); ?>"
                    data-password="<?php echo esc_attr($copy_password); ?>">
                全部复制
            </button>
            <?php endif; ?>
            <button type="button" class="button button-small lisun-delete-customer"
                    data-username="<?php echo esc_attr($username); ?>"
                    style="color:#d63638;">
                删除
            </button>
        </td>
    </tr>
    <?php endforeach; ?>
<?php else: ?>
    <tr><td colspan="10" style="text-align:center;color:#999;">暂无符合条件的账号</td></tr>
<?php endif; ?>

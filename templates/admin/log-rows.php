<?php defined('ABSPATH') || exit; ?>
<?php foreach ($access_logs as $log): ?>
<tr>
    <td><?php echo esc_html($log['username']); ?>
        <?php if (!empty($log['original_username']) && $log['original_username'] !== $log['username']): ?>
            <small>（访问时：<?php echo esc_html($log['original_username']); ?>）</small>
        <?php endif; ?>
    </td>
    <td><?php echo esc_html($log['country'] ?? ''); ?></td>
    <td><?php echo esc_html($log['city'] ?? ''); ?></td>
    <td><code><?php echo esc_html($log['ip'] ?? ''); ?></code></td>
    <td>
        <?php if (!empty($log['product_model'])): ?>
            <span style="font-weight:600;color:#1677ff;"><?php echo esc_html(strtoupper($log['product_model'])); ?></span>
        <?php else: ?>
            <span style="color:#999;">—</span>
        <?php endif; ?>
    </td>
    <td>
        <?php $url = !empty($log['post_id']) ? get_permalink($log['post_id']) : false; ?>
        <?php if ($url): ?><a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener"><?php endif; ?>
        <?php echo esc_html(!empty($log['post_title']) ? $log['post_title'] : '归档页'); ?>
        <?php if ($url): ?></a><?php endif; ?>
    </td>
    <td><?php echo esc_html($log['time'] ?? ''); ?></td>
</tr>
<?php endforeach; ?>
<?php if (!$access_logs): ?><tr><td colspan="7">暂无符合条件的访问记录</td></tr><?php endif; ?>

<?php
/**
 * Nonce 验证 Trait
 * 供各模块共用，避免重复实现
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Lisun_Manual_Nonce_Trait {

    /**
     * Verify the plugin-wide AJAX nonce without deciding authorization.
     *
     * This is only for endpoints whose capability/scope check is intentionally
     * handled by the caller (for example the share-management module).
     */
    protected static function verify_manual_nonce() {
        if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'lisun_manual_nonce')) {
            wp_send_json_error(['message' => __('安全验证失败', 'lisun-manual')]);
        }
    }

    /**
     * A nonce proves intent, not permission. Every handler that does not have
     * its own capability gate must use this administrator-level check.
     */
    private static function check_nonce() {
        self::verify_manual_nonce();
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('权限不足。', 'lisun-manual')]);
        }
    }

    /**
     * For handlers that enforce a narrower scope/capability themselves after
     * verifying the shared nonce (currently only the share-management module
     * and the per-manual term panel).
     */
    protected static function check_nonce_only() {
        self::verify_manual_nonce();
    }
}

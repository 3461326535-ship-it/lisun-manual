<?php
/**
 * Standalone M0 security regressions: php tests/m0-security.php
 * Stubs only; does not load WordPress or touch a database.
 */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
$GLOBALS['caps'] = [];
$GLOBALS['json_error'] = null;
$GLOBALS['meta_updates'] = 0;

function __($text, $domain = null) { return $text; }
function wp_verify_nonce($nonce, $action = -1) { return $nonce === 'good'; }
function current_user_can($cap, $object_id = null) { return !empty($GLOBALS['caps'][$cap]); }
function wp_send_json_error($data = null, $status = null) {
    $GLOBALS['json_error'] = $data;
    throw new RuntimeException('json_error');
}
function wp_is_post_revision($post_id) { return false; }
function sanitize_text_field($value) { return (string) $value; }
function wp_unslash($value) { return $value; }
function wp_json_encode($value) { return json_encode($value); }
function get_post_meta($post_id, $key, $single = true) { return '[]'; }
function update_post_meta($post_id, $key, $value) { $GLOBALS['meta_updates']++; }
function delete_post_meta($post_id, $key) {}

require dirname(__DIR__) . '/includes/trait-nonce.php';
class M0_Nonce_Probe {
    use Lisun_Manual_Nonce_Trait;
    public static function admin_endpoint() { self::check_nonce(); }
    public static function scoped_endpoint() { self::check_nonce_only(); }
}
function m0_expect_error($callback) {
    $GLOBALS['json_error'] = null;
    try { $callback(); } catch (RuntimeException $e) {
        if ($e->getMessage() === 'json_error') return true;
        throw $e;
    }
    throw new RuntimeException('Expected JSON error');
}
function m0_assert($ok, $label) {
    if (!$ok) throw new LogicException('FAIL: ' . $label);
    echo "PASS $label\n";
}

$_POST = ['_nonce' => 'good'];
$GLOBALS['caps'] = [];
m0_assert(m0_expect_error('M0_Nonce_Probe::admin_endpoint'), 'valid nonce without capability is rejected');
$GLOBALS['caps'] = ['manage_options' => true];
try { M0_Nonce_Probe::admin_endpoint(); $ok = true; } catch (RuntimeException $e) { $ok = false; }
m0_assert($ok, 'administrator with valid nonce is accepted');
$_POST['_nonce'] = 'bad';
m0_assert(m0_expect_error('M0_Nonce_Probe::admin_endpoint'), 'invalid nonce is rejected even for administrator');
$_POST['_nonce'] = 'good';
$GLOBALS['caps'] = [];
try { M0_Nonce_Probe::scoped_endpoint(); $ok = true; } catch (RuntimeException $e) { $ok = false; }
m0_assert($ok, 'explicitly scoped endpoints still validate nonce without manage_options');

require dirname(__DIR__) . '/includes/class-cpt.php';
$GLOBALS['caps'] = ['edit_post' => true];
$_POST = [];
$GLOBALS['meta_updates'] = 0;
Lisun_Manual_CPT::save_media_metabox(10);
m0_assert($GLOBALS['meta_updates'] === 0, 'missing media metabox marker does not clear videos/software');
$_POST = ['lisun_media_metabox' => '1', 'lisun_media_nonce' => 'bad'];
Lisun_Manual_CPT::save_media_metabox(10);
m0_assert($GLOBALS['meta_updates'] === 0, 'invalid media metabox nonce is rejected');
$_POST = ['lisun_media_metabox' => '1', 'lisun_media_nonce' => 'good'];
Lisun_Manual_CPT::save_media_metabox(10);
m0_assert($GLOBALS['meta_updates'] === 2, 'explicit valid media metabox submission can still update both fields');

$translate_source = file_get_contents(dirname(__DIR__) . '/includes/class-translate.php');
$route_area = substr($translate_source, strpos($translate_source, 'public static function init()'), 6000);
m0_assert(strpos($route_area, "current_user_can('edit_posts')") === false, 'translation REST routes no longer grant edit_posts');
m0_assert(strpos($route_area, "'permission_callback' => '__return_true'") === false, 'worker REST routes are no longer anonymous');
m0_assert(strpos($translate_source, "'glossary_apply', 'push'") !== false, 'worker action whitelist still includes push');

echo "M0 security regressions OK\n";

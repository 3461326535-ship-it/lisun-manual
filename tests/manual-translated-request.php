<?php
// Exercise translated request construction without making network calls.
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/class-pdf-download.php';
function get_option($key, $default = false) {
    if ($key !== 'lisun_password_enabled') throw new Exception('Unexpected option');
    return $GLOBALS['protected'];
}
$admin = false;
$transients = [];
function current_user_can($cap, ...$args) { return $GLOBALS['admin'] && $cap === 'manage_options'; }
function get_post_status($id) { return 'publish'; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return $ttl === 60; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function get_the_ID() { return $GLOBALS['manual_id']; }
function is_singular($type) { return $type === 'manual'; }
function nocache_headers() {}
function remove_action(...$args) { $GLOBALS['grants']++; }
function get_permalink($id) { return 'https://www.lisungroup.com/?post_type=manual&p=' . $id; }
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function wp_generate_password(...$args) { return $args[0] === 48 ? str_repeat('A', 48) : 'preview'; }
function add_query_arg($key, $value, $url) { return $url . '&' . $key . '=' . $value; }
function wp_remote_post($url, $args) {
    $GLOBALS['request'] = [$url, $args['headers'], $args['body']];
    return false;
}
function is_wp_error($response) { return true; }
$class = new ReflectionClass(Lisun_Manual_Pdf_Download::class);
$locale = $class->getProperty('locale');
if (PHP_VERSION_ID < 80100) $locale->setAccessible(true);
$locale->setValue(null, 'vi');
$render = $class->getMethod('translated_html');
if (PHP_VERSION_ID < 80100) $render->setAccessible(true);
foreach ([false, true] as $protected) {
    foreach ([null, 'test cookie'] as $cookie) {
        $_COOKIE = $cookie === null ? [] : ['lisun_manual_auth' => $cookie];
        $request = null;
        $render->invoke(null, 123);
        if ($protected && !$cookie) {
            if ($request !== null) throw new Exception('Missing authentication must stop protected requests');
            continue;
        }
        if (!$request || $request[0] !== 'https://vi.lisungroup.com/?post_type=manual&p=123&lm_preview=preview') {
            throw new Exception('Missing manual route');
        }
        if (($request[1]['Cookie'] ?? null) !== ($protected ? 'lisun_manual_auth=test%20cookie' : null)) {
            throw new Exception('Unexpected translated request cookie');
        }
    }
}
echo "PASS public and protected translated requests\n";

$protected = $admin = true;
$_COOKIE = [];
$render->invoke(null, 123);
if (isset($request[1]['Cookie']) || empty($request[2]['lm_print_ticket']) || $transients) {
    throw new Exception('Admin request must use an isolated, temporary ticket');
}
$_POST = $request[2];
$_SERVER['REQUEST_METHOD'] = 'POST';
$key = 'lm_preview_' . hash('sha256', $_POST['lm_print_ticket']);
set_transient($key, 123, 60);
$grants = 0;
foreach ([124, 123, 123] as $manual_id) {
    Lisun_Manual_Pdf_Download::authorize_print_preview();
    if ($grants !== (int) ($manual_id === 123)) throw new Exception('Invalid preview scope or replay');
}
if (Lisun_Manual_Pdf_Download::CACHE_VER < 5) throw new Exception('Old PDF layout still cached');
echo "PASS admin preview scope, cleanup and PDF cache version\n";

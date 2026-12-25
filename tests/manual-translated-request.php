<?php
// Exercise translated request construction without making network calls.
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/class-pdf-download.php';
function get_option($key, $default = false) {
    if ($key !== 'lisun_password_enabled') throw new Exception('Unexpected option');
    return $GLOBALS['protected'];
}
function get_permalink($id) { return 'https://www.lisungroup.com/?post_type=manual&p=' . $id; }
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function wp_generate_password(...$args) { return 'preview'; }
function add_query_arg($key, $value, $url) { return $url . '&' . $key . '=' . $value; }
function wp_remote_post($url, $args) {
    $GLOBALS['request'] = [$url, $args['headers']];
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

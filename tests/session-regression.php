<?php
// Standalone customer-session regression tests: php tests/session-regression.php
// Covers the v2 cookie seal, expiry, tamper resistance, auth_version revocation,
// legacy-cookie migration (when OpenSSL is loaded), login throttling, safe
// redirect and scope-limited log deletion. No WordPress or network needed.
if (PHP_SAPI !== 'cli') exit;

define('ABSPATH', __DIR__);
if (!defined('DAY_IN_SECONDS')) define('DAY_IN_SECONDS', 86400);
if (!defined('LISUN_MANUAL_URL')) define('LISUN_MANUAL_URL', 'https://example.test/wp-content/plugins/lisun-manual/');

// ==================== WordPress / OpenSSL-independent stubs ====================

trait Lisun_Manual_Nonce_Trait {
    private static function check_nonce_only() {
        if (($_POST['_nonce'] ?? '') !== 'ok') wp_send_json_error(['message' => 'bad nonce']);
    }
}

$GLOBALS['opts'] = [];
$GLOBALS['transients'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['user_caps'] = ['edit_pages'];
$GLOBALS['result'] = null;
$GLOBALS['redirect'] = null;
$GLOBALS['test_manual_id'] = 123;
$GLOBALS['test_permalink'] = 'https://example.test/manual/123/';
$GLOBALS['is_singular'] = true;
$GLOBALS['is_archive'] = false;

function get_option($key, $default = false) { return $GLOBALS['opts'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['opts'][$key] = $value; return true; }
function get_transient($key) {
    $row = $GLOBALS['transients'][$key] ?? null;
    if (!is_array($row)) return false;
    if (!empty($row['expires']) && $row['expires'] <= time()) { unset($GLOBALS['transients'][$key]); return false; }
    return $row['value'];
}
function set_transient($key, $value, $ttl = 0) {
    $GLOBALS['transients'][$key] = ['value' => $value, 'expires' => $ttl > 0 ? time() + $ttl : 0];
    return true;
}
function delete_transient($key) { unset($GLOBALS['transients'][$key]); return true; }
function apply_filters($tag, $value) {
    return array_key_exists($tag, $GLOBALS['filters']) ? $GLOBALS['filters'][$tag] : $value;
}
function current_user_can($cap) { return in_array($cap, $GLOBALS['user_caps'], true); }
function get_current_user_id() { return 7; }
function wp_generate_uuid4() { static $n = 0; return '00000000-0000-4000-8000-' . str_pad((string) ++$n, 12, '0', STR_PAD_LEFT); }
function sanitize_text_field($value) { return is_string($value) ? trim(strip_tags($value)) : ''; }
function sanitize_textarea_field($value) { return is_string($value) ? trim(strip_tags($value)) : ''; }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes((string) $value); }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_html($value) { return esc_attr($value); }
function esc_url($value) { return (string) $value; }
function wp_json_encode($value) { return json_encode($value); }
function __($text, $domain = null) { return $text; }
function wp_salt($scheme = 'auth') { return 'lisun-test-salt-' . $scheme . '-0123456789abcdef'; }
function is_ssl() { return false; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function home_url($path = '') { return 'https://example.test' . $path; }
function is_wp_error($value) { return false; }
function current_time($format) { return date($format === 'mysql' ? 'Y-m-d H:i:s' : $format); }
function get_the_ID() { return $GLOBALS['test_manual_id']; }
function get_post_type($id) { return 'manual'; }
function get_post_meta($id, $key, $single) { return 'XYZ'; }
function get_the_title($id) { return 'Manual'; }
function get_permalink($id) { return $GLOBALS['test_permalink']; }
function is_singular($post_types = '') { return !empty($GLOBALS['is_singular']); }
function is_post_type_archive($post_types = '') { return !empty($GLOBALS['is_archive']); }
function get_post_type_archive_link($post_type) { return home_url('/manuals/'); }
function wp_get_post_terms($id, $taxonomy, $args) { return [101]; }
function is_admin() { return false; }
function status_header($code) { $GLOBALS['status'] = $code; }
function nocache_headers() {}
function show_admin_bar($show) {}
function wp_get_current_user() { return null; }
function wp_verify_nonce($nonce, $action = -1) { return $nonce === 'ok'; }
function wp_safe_redirect($location) { $GLOBALS['redirect'] = $location; return true; }
function wp_validate_redirect($location, $fallback = '') {
    $host = parse_url((string) $location, PHP_URL_HOST);
    $home = parse_url(home_url('/'), PHP_URL_HOST);
    if ($location && $host && strcasecmp($host, $home) === 0) return $location;
    return $fallback;
}
function wp_redirect($location) { $GLOBALS['redirect'] = $location; return true; }
function remove_query_arg($keys, $url = false) {
    if ($url === false) $url = $_SERVER['REQUEST_URI'] ?? '';
    $parts = parse_url((string) $url);
    $query = [];
    if (isset($parts['query'])) parse_str($parts['query'], $query);
    foreach ((array) $keys as $key) unset($query[$key]);
    $base = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
        . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    return $base . ($query ? '?' . http_build_query($query) : '');
}
function add_query_arg($key, $value, $url = false) {
    if ($url === false) $url = $_SERVER['REQUEST_URI'] ?? '';
    $parts = parse_url((string) $url);
    $query = [];
    if (isset($parts['query'])) parse_str($parts['query'], $query);
    $query[$key] = $value;
    $base = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
        . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    return $base . '?' . http_build_query($query);
}
function wp_send_json_success($data = null) { $GLOBALS['result'] = $data; throw new RuntimeException('success'); }
function wp_send_json_error($data = null) { $GLOBALS['result'] = $data; throw new RuntimeException('error'); }
function wp_remote_get($url, $args = []) { return ['response' => ['code' => 200], 'body' => '{}']; }
function wp_remote_retrieve_response_code($response) { return $response['response']['code'] ?? 0; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function get_term($term_id, $taxonomy) { return (int) $term_id === 101 ? new WP_Term() : null; }
function get_term_by($field, $value, $taxonomy) {
    return in_array(strtolower((string) $value), ['model1', '101'], true) ? new WP_Term() : false;
}
function get_terms($args) { return [new WP_Term()]; }
function get_posts($args) { return []; }
class WP_Term {
    public $term_id = 101;
    public $slug = 'model1';
    public $name = 'MODEL1';
}

require dirname(__DIR__) . '/includes/class-customer.php';
require dirname(__DIR__) . '/includes/class-access-control.php';

// ==================== Subprocess mode: drive access_check() end to end ====================
// access_check() exits on login/redirect/401, so those flows run in child processes.
if (isset($argv[1]) && $argv[1] === '--child') {
    $scenario = json_decode(base64_decode((string) getenv('LISUN_TEST_SCENARIO')), true);
    $GLOBALS['opts'] = $scenario['opts'];
    $GLOBALS['transients'] = $scenario['transients'] ?? [];
    $GLOBALS['user_caps'] = $scenario['user_caps'] ?? [];
    $_SERVER = array_merge($_SERVER, $scenario['server'] ?? []);
    $_POST = $scenario['post'] ?? [];
    $_COOKIE = [];
    if (!empty($scenario['cookie'])) $_COOKIE['lisun_manual_auth'] = $scenario['cookie'];
    $_FILES = [];
    $GLOBALS['test_permalink'] = $scenario['permalink'] ?? 'https://example.test/manual/123/?lang=en';
    ob_start();
    register_shutdown_function(static function () {
        $output = '';
        while (ob_get_level() > 0) {
            $output = ob_get_clean() . $output;
        }
        $out = [
            'redirect'   => $GLOBALS['redirect'],
            'cookie'     => $_COOKIE['lisun_manual_auth'] ?? null,
            'opts'       => $GLOBALS['opts'],
            'transients' => $GLOBALS['transients'],
            'output'     => $output,
            'status'     => $GLOBALS['status'] ?? null,
        ];
        file_put_contents((string) getenv('LISUN_TEST_RESULT'), json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    });
    Lisun_Manual_Access_Control::access_check();
    exit(0);
}

// ==================== Parent test helpers ====================

function check_it($condition, $label) {
    if (!$condition) throw new LogicException('FAIL: ' . $label);
    echo 'PASS ' . $label . "\n";
}
function call_private($method, ...$args) {
    $m = new ReflectionMethod('Lisun_Manual_Access_Control', $method);
    if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
    return $m->invokeArgs(null, $args);
}
function run_customer_ajax($action, $args, $expected = 'success') {
    $_POST = $args + ['_nonce' => 'ok'];
    try {
        Lisun_Manual_Customer::$action();
    } catch (RuntimeException $e) {
        if ($e->getMessage() === $expected) return $GLOBALS['result'] ?? null;
        throw $e;
    }
    throw new LogicException('Missing JSON response for ' . $action);
}
function t_b64e($bytes) { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
function t_b64d($text) {
    $b64 = strtr((string) $text, '-_', '+/');
    $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
    return base64_decode($b64, true);
}
function decode_envelope($token) {
    return json_decode(t_b64d(substr($token, 3)), true);
}
function encode_envelope($envelope) { return 'v2.' . t_b64e(json_encode($envelope)); }
function hash_for($password) { return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]); }
function seed_session_opts() {
    $GLOBALS['transients'] = [];
    $GLOBALS['filters'] = [];
    $GLOBALS['user_caps'] = ['edit_pages'];
    $GLOBALS['redirect'] = null;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $GLOBALS['opts'] = [
        'lisun_share_visits_backfilled' => 1,
        'lisun_access_logs' => [],
        'lisun_password_enabled' => true,
        'lisun_customers' => [
            'alice' => [
                'share_id' => 'share-alice', 'auth_version' => 1, 'type' => 'after_sale',
                'hash' => hash_for('Secret123'), 'password_plain' => 'Secret123',
                'created' => '2026-01-01 00:00:00', 'visit_count' => 0,
                'first_visit' => null, 'last_visit' => null, 'archive_access' => true,
            ],
            'legacyacct' => [
                'share_id' => 'share-legacy', 'type' => 'after_sale',
                'hash' => hash_for('Legacy123'), 'password_plain' => 'Legacy123',
                'created' => '2025-01-01 00:00:00', 'visit_count' => 0,
            ],
            'resetme' => [
                'share_id' => 'share-reset', 'auth_version' => 5, 'type' => 'after_sale',
                'hash' => hash_for('OldReset1'), 'password_plain' => 'OldReset1',
                'created' => '2026-01-01 00:00:00', 'visit_count' => 0,
            ],
            'saveme' => [
                'share_id' => 'share-save', 'auth_version' => 1, 'type' => 'after_sale',
                'hash' => hash_for('OldSave1'), 'password_plain' => 'OldSave1',
                'created' => '2026-01-01 00:00:00', 'visit_count' => 0,
            ],
        ],
    ];
}
function customer_record($username) { return get_option('lisun_customers', [])[$username] ?? null; }

function run_child_scenario($scenario) {
    $tmp = tempnam(sys_get_temp_dir(), 'lisun_session_');
    $env = [
        'LISUN_TEST_RESULT' => $tmp,
        'LISUN_TEST_SCENARIO' => base64_encode(json_encode($scenario)),
        'PATH' => (string) getenv('PATH'),
        'SYSTEMROOT' => (string) getenv('SYSTEMROOT'),
    ];
    $cmd = [PHP_BINARY, __FILE__, '--child'];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $env);
    if (!is_resource($proc)) throw new LogicException('cannot spawn child PHP process');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $raw = is_file($tmp) ? file_get_contents($tmp) : '';
    @unlink($tmp);
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        throw new LogicException("child scenario failed (exit {$code}): {$stdout} {$stderr}");
    }
    return $data;
}

echo "== cookie seal / tamper ==\n";
seed_session_opts();
$now = time();
$token = Lisun_Manual_Access_Control::encrypt_auth_cookie('alice', $now - 10, $now + 3600, '198.51.100.5');
check_it(is_string($token) && strncmp($token, 'v2.', 3) === 0, 'new cookie is a v2 token');
$envelope = decode_envelope($token);
$alg = $envelope['alg'] ?? '';
check_it(in_array($alg, ['gcm', 'hs256'], true), "v2 token uses GCM or HMAC-SHA256 (here: {$alg})");
$valid = Lisun_Manual_Access_Control::validate_auth_cookie($token, $now);
check_it(is_array($valid) && $valid['username'] === 'alice' && $valid['reissue'] === false, 'fresh v2 token validates and carries the username');
check_it(!empty($valid['customer']['share_id']) && $valid['customer']['share_id'] === 'share-alice', 'validated record is bound to the stored share_id');
$hidden = call_private('is_customer_authenticated');
check_it($hidden === false, 'is_customer_authenticated stays false without a cookie');
$_COOKIE['lisun_manual_auth'] = $token;
$hidden = call_private('is_customer_authenticated');
check_it(is_array($hidden) && ($hidden['username'] ?? '') === 'alice' && ($hidden['share_id'] ?? '') === 'share-alice', 'is_customer_authenticated accepts the v2 cookie');
unset($_COOKIE['lisun_manual_auth']);

// Tamper with the payload/ciphertext or the MAC/tag without re-signing.
$tampered = $envelope;
if ($alg === 'gcm') {
    $raw = t_b64d($tampered['data']);
    $raw[5] = chr(ord($raw[5]) ^ 0x01);
    $tampered['data'] = t_b64e($raw);
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope($tampered), $now) === false, 'GCM ciphertext tamper is rejected');
    $tag = t_b64d($envelope['tag']);
    $tag[0] = chr(ord($tag[0]) ^ 0x01);
    $tagTampered = $envelope;
    $tagTampered['tag'] = t_b64e($tag);
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope($tagTampered), $now) === false, 'GCM authentication tag tamper is rejected');
} else {
    $payload = json_decode(t_b64d($tampered['data']), true);
    $payload['auth_version'] = 99;
    $tampered['data'] = t_b64e(json_encode($payload));
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope($tampered), $now) === false, 'HMAC payload tamper without re-signing is rejected');
    $mac = t_b64d($envelope['mac']);
    $mac[2] = chr(ord($mac[2]) ^ 0x01);
    $macTampered = $envelope;
    $macTampered['mac'] = t_b64e($mac);
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope($macTampered), $now) === false, 'HMAC signature tamper is rejected');
    // A structurally perfect payload with an attacker-chosen MAC must not pass.
    $forgedPayload = [
        'v' => 2, 'username' => 'alice', 'share_id' => 'share-alice', 'auth_version' => 1,
        'issued_at' => $now, 'exp' => $now + 86400, 'ip' => '',
    ];
    $forged = ['alg' => 'hs256', 'data' => t_b64e(json_encode($forgedPayload)), 'mac' => t_b64e(str_repeat("\0", 32))];
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope($forged), $now) === false, 'forged HS256 payload with fake MAC is rejected');
    // HMAC key is server-side: changing the payload and re-signing with a wrong key fails too.
    $badMac = ['alg' => 'hs256', 'data' => t_b64e(json_encode($forgedPayload)),
        'mac' => t_b64e(hash_hmac('sha256', 'lisun_manual_auth:v2:hs256:' . t_b64e(json_encode($forgedPayload)), 'wrong-key', true))];
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope($badMac), $now) === false, 'HS256 signed with a wrong key is rejected');
}
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(encode_envelope(['alg' => 'none', 'data' => $envelope['data']]), $now) === false, 'unknown algorithm / alg downgrade is rejected');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie('garbage', $now) === false, 'garbage cookie is rejected');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie('v2.', $now) === false, 'empty v2 envelope is rejected');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie($token, $now + 7200) === false, 'expired v2 token is rejected by the server clock');

// Always exercise the HMAC fallback even when OpenSSL/GCM is present.
$macKey = call_private('auth_key', 'mac');
$hsPayload = [
    'v' => 2, 'username' => 'alice', 'share_id' => 'share-alice', 'auth_version' => 1,
    'issued_at' => $now - 10, 'exp' => $now + 3600, 'ip' => '198.51.100.5',
];
$hsData = t_b64e(json_encode($hsPayload));
$hsToken = encode_envelope([
    'alg' => 'hs256',
    'data' => $hsData,
    'mac' => t_b64e(hash_hmac('sha256', 'lisun_manual_auth:v2:hs256:' . $hsData, $macKey, true)),
]);
$hsValid = Lisun_Manual_Access_Control::validate_auth_cookie($hsToken, $now);
check_it(is_array($hsValid) && $hsValid['username'] === 'alice', 'HMAC-SHA256 fallback token validates');

echo "== v2 payload time checks ==\n";
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('alice', $now - 100, $now - 1), $now) === false, 'v2 token expired one second ago is rejected');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('alice', $now - 10, $now), $now) === false, 'v2 exp equal to now is rejected');
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('alice', $now - 30, $now + 30), $now)), 'v2 token valid in its window is accepted');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('alice', $now + 3600, $now + 7200), $now) === false, 'v2 token issued in the future is rejected');
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('alice', $now + 60, $now + 3600), $now)), 'small clock skew (60s) is tolerated');
$longPayload = $hsPayload;
$longPayload['exp'] = $now + Lisun_Manual_Access_Control::AUTH_COOKIE_TTL + 1000;
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(call_private('seal_auth_payload', $longPayload), $now) === false, 'v2 token with inflated exp beyond TTL is rejected');
$wrongV = $hsPayload;
$wrongV['v'] = 1;
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(call_private('seal_auth_payload', $wrongV), $now) === false, 'v2 token with payload version != 2 is rejected');
$missingShare = $hsPayload;
$missingShare['share_id'] = 'other-share';
check_it(Lisun_Manual_Access_Control::validate_auth_cookie(call_private('seal_auth_payload', $missingShare), $now) === false, 'token bound to a different share_id is rejected');

echo "== optional IP binding ==\n";
$_SERVER['REMOTE_ADDR'] = '198.51.100.5';
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie($token, $now)), 'IP change is tolerated by default (mobile networks)');
$GLOBALS['filters']['lisun_manual_auth_cookie_bind_ip'] = true;
$_SERVER['REMOTE_ADDR'] = '203.0.113.99';
check_it(Lisun_Manual_Access_Control::validate_auth_cookie($token, $now) === false, 'strict IP binding rejects a different REMOTE_ADDR when enabled');
$_SERVER['REMOTE_ADDR'] = '198.51.100.5';
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie($token, $now)), 'strict IP binding accepts the original REMOTE_ADDR');
$GLOBALS['filters'] = [];

echo "== auth_version, legacy accounts and revocation ==\n";
seed_session_opts();
$now = time();
check_it(Lisun_Manual_Customer::get_auth_version(customer_record('legacyacct')) === 1, 'account without auth_version is treated as version 1');
$legacyAccountToken = Lisun_Manual_Access_Control::encrypt_auth_cookie('legacyacct');
$parsedLegacyAccount = json_decode(t_b64d(decode_envelope($legacyAccountToken)['data'] ?? '') ?: '{}', true);
if (!isset($parsedLegacyAccount['username'])) {
    // GCM mode: plaintext is not visible; validation is the real assertion.
    check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie($legacyAccountToken)), 'token for legacy account (missing auth_version) validates');
} else {
    check_it((int) ($parsedLegacyAccount['auth_version'] ?? 0) === 1, 'new token for legacy account carries auth_version 1');
    check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie($legacyAccountToken)), 'token for legacy account (missing auth_version) validates');
}
$updated = customer_record('legacyacct');
Lisun_Manual_Customer::bump_auth_version($updated);
check_it((int) $updated['auth_version'] === 2 && $updated['share_id'] === 'share-legacy', 'bump_auth_version increments without touching share_id');
$customers = get_option('lisun_customers', []);
$customers['legacyacct'] = $updated;
update_option('lisun_customers', $customers);
check_it(Lisun_Manual_Access_Control::validate_auth_cookie($legacyAccountToken) === false, 'old token is rejected after auth_version bump');
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('legacyacct'))), 'fresh token after bump validates');

// Password reset through the real AJAX handler.
$GLOBALS['user_caps'] = ['edit_pages', 'administrator'];
$oldResetToken = Lisun_Manual_Access_Control::encrypt_auth_cookie('resetme');
$beforeReset = customer_record('resetme');
$res = run_customer_ajax('ajax_reset_password', ['username' => 'resetme']);
$afterReset = customer_record('resetme');
check_it((int) $afterReset['auth_version'] === 6, 'ajax_reset_password increments auth_version');
check_it($afterReset['share_id'] === $beforeReset['share_id'], 'ajax_reset_password keeps share_id unchanged');
check_it($afterReset['password_plain'] === $res['password'] && password_verify($res['password'], $afterReset['hash']), 'ajax_reset_password stores the new plaintext+hash (product constraint)');
check_it(!password_verify('OldReset1', $afterReset['hash']), 'old password no longer verifies after reset');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie($oldResetToken) === false, 'pre-reset cookie is revoked by ajax_reset_password');
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('resetme'))), 'post-reset cookie validates');

// Password change through the real AJAX save handler.
$oldSaveToken = Lisun_Manual_Access_Control::encrypt_auth_cookie('saveme');
run_customer_ajax('ajax_save', [
    'old_username' => 'saveme', 'doc_number' => 'saveme', 'type' => 'after_sale', 'password' => 'NewSave123',
]);
$saved = customer_record('saveme');
check_it((int) $saved['auth_version'] === 2 && $saved['share_id'] === 'share-save', 'ajax_save password change bumps auth_version and keeps share_id');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie($oldSaveToken) === false, 'pre-change cookie is revoked by ajax_save');
check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie(Lisun_Manual_Access_Control::encrypt_auth_cookie('saveme'))), 'post-change cookie validates');
run_customer_ajax('ajax_save', [
    'old_username' => 'saveme', 'doc_number' => 'saveme', 'type' => 'after_sale', 'password' => 'NewSave123',
]);
check_it((int) customer_record('saveme')['auth_version'] === 2, 'resubmitting the same password does not revoke sessions');
run_customer_ajax('ajax_save', ['old_username' => 'saveme', 'doc_number' => 'saveme', 'type' => 'after_sale', 'password' => '']);
check_it((int) customer_record('saveme')['auth_version'] === 2, 'blank password on ajax_save keeps auth_version');

// CSV import: changing an existing password revokes sessions; new accounts start at 1.
$csv = tmpfile();
fwrite($csv, "doc_number,password,type,doc_type,product_models\ncsvme,NewCsvPass2,after_sale,,,\nnewcsv,CsvPass3,pre_sale,quotation,MODEL1\n");
$GLOBALS['opts']['lisun_customers']['csvme'] = [
    'share_id' => 'share-csv', 'auth_version' => 1, 'type' => 'after_sale',
    'hash' => hash_for('OldCsvPass1'), 'password_plain' => 'OldCsvPass1',
    'created' => '2026-01-01 00:00:00', 'visit_count' => 0,
];
$csvOldToken = Lisun_Manual_Access_Control::encrypt_auth_cookie('csvme');
$_FILES['csv_file'] = ['tmp_name' => stream_get_meta_data($csv)['uri'], 'error' => UPLOAD_ERR_OK];
$csvResult = run_customer_ajax('ajax_import_csv', []);
fclose($csv);
unset($_FILES['csv_file']);
check_it($csvResult['imported'] === 2, 'CSV import imports the two valid rows');
check_it((int) customer_record('csvme')['auth_version'] === 2 && customer_record('csvme')['share_id'] === 'share-csv', 'CSV password change bumps auth_version and keeps share_id');
check_it(Lisun_Manual_Access_Control::validate_auth_cookie($csvOldToken) === false, 'CSV password change revokes the old cookie');
check_it((int) customer_record('newcsv')['auth_version'] === 1, 'CSV-created account starts at auth_version 1');

echo "== legacy AES-CBC cookie migration ==\n";
if (function_exists('openssl_encrypt') && function_exists('openssl_decrypt')) {
    seed_session_opts();
    $now = time();
    $mintLegacy = static function (array $payload, $key) {
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt(json_encode($payload), 'aes-256-cbc', $key, 0, $iv);
        return base64_encode($iv . $encrypted);
    };
    $derivedKey = hash('sha256', wp_salt('auth'), true);
    $legacyPayload = ['username' => 'alice', 'share_id' => 'share-alice', 'time' => $now - 100, 'ip' => '198.51.100.5'];
    $legacyToken = $mintLegacy($legacyPayload, $derivedKey);
    $legacyValid = Lisun_Manual_Access_Control::validate_auth_cookie($legacyToken, $now);
    check_it(is_array($legacyValid) && $legacyValid['reissue'] === true && $legacyValid['username'] === 'alice', 'valid legacy cookie is accepted and flagged for reissue');
    $rawKeyToken = $mintLegacy($legacyPayload, wp_salt('auth'));
    check_it(is_array(Lisun_Manual_Access_Control::validate_auth_cookie($rawKeyToken, $now)), 'legacy cookie signed with raw wp_salt key still validates');
    $oldLegacy = $legacyPayload;
    $oldLegacy['time'] = $now - Lisun_Manual_Access_Control::AUTH_COOKIE_LEGACY_GRACE - 1;
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie($mintLegacy($oldLegacy, $derivedKey), $now) === false, 'legacy cookie older than the grace period is rejected');
    $futureLegacy = $legacyPayload;
    $futureLegacy['time'] = $now + 3600;
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie($mintLegacy($futureLegacy, $derivedKey), $now) === false, 'legacy cookie issued in the future is rejected');
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie($mintLegacy($legacyPayload, 'wrong-key'), $now) === false, 'legacy cookie with a wrong AES key is rejected');
    // Reissue in is_customer_authenticated(): cookie value becomes v2 after validation.
    $_COOKIE['lisun_manual_auth'] = $legacyToken;
    $legacyCustomer = call_private('is_customer_authenticated');
    check_it(is_array($legacyCustomer) && $legacyCustomer['username'] === 'alice', 'legacy cookie authenticates through is_customer_authenticated');
    check_it(strncmp((string) ($_COOKIE['lisun_manual_auth'] ?? ''), 'v2.', 3) === 0, 'legacy cookie is re-signed to a v2 cookie after validation');
    unset($_COOKIE['lisun_manual_auth']);
    // Reset must reject legacy cookies: they carry no auth_version (implicitly 1).
    $updated = customer_record('alice');
    Lisun_Manual_Customer::bump_auth_version($updated);
    $customers = get_option('lisun_customers', []);
    $customers['alice'] = $updated;
    update_option('lisun_customers', $customers);
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie($legacyToken, $now) === false, 'legacy cookie is rejected once auth_version moves past 1');
} else {
    echo "SKIP legacy AES-CBC migration (OpenSSL extension not loaded in this PHP CLI)\n";
    echo "SKIP AES-256-GCM token path (OpenSSL extension not loaded; HMAC fallback paths above were exercised)\n";
    seed_session_opts();
    $now = time();
    check_it(Lisun_Manual_Access_Control::validate_auth_cookie('not-a-v2-legacy-token', $now) === false, 'legacy-shaped token is safely rejected without OpenSSL');
}

echo "== login throttling (IP + username) ==\n";
seed_session_opts();
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$keyAlice = call_private('login_throttle_key', 'alice');
$keyBob = call_private('login_throttle_key', 'Bob');
check_it($keyAlice !== $keyBob, 'throttle keys are distinct per username');
check_it(strpos($keyAlice, 'alice') === false, 'throttle key does not expose the username');
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
check_it(call_private('login_throttle_key', 'alice') !== $keyAlice, 'throttle keys are distinct per IP');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
check_it(call_private('login_lock_remaining', $keyAlice) === 0, 'no lock before any failure');
for ($i = 1; $i <= 4; $i++) call_private('register_login_failure', $keyAlice);
check_it(call_private('login_lock_remaining', $keyAlice) === 0, 'four failures do not lock');
$state = get_transient($keyAlice);
check_it(is_array($state) && (int) $state['count'] === 4, 'failure counter is four after four attempts');
check_it(!empty($GLOBALS['transients'][$keyAlice]['expires']) && $GLOBALS['transients'][$keyAlice]['expires'] > time(), 'failure counter transient has a TTL');
call_private('register_login_failure', $keyAlice);
$remaining = call_private('login_lock_remaining', $keyAlice);
check_it($remaining > 0 && $remaining <= Lisun_Manual_Access_Control::LOGIN_LOCKOUT, 'fifth failure locks the IP+username pair');
$lockMsg = call_private('login_lock_message', $remaining);
check_it(stripos($lockMsg, 'minute') !== false && preg_match('/\d+/', $lockMsg) === 1, 'locked message includes remaining minutes');
check_it(call_private('login_lock_message', 61) === 'Too many failed login attempts. Please try again in 2 minute(s).', 'remaining time is rounded up to minutes');
check_it(call_private('login_lock_remaining', $keyBob) === 0, 'lock does not affect another username');
call_private('clear_login_failures', $keyAlice);
check_it(call_private('login_lock_remaining', $keyAlice) === 0 && get_transient($keyAlice) === false, 'successful login clears the failure counter');
// Window expiry resets the counter; lock expiry releases it.
for ($i = 1; $i <= 4; $i++) call_private('register_login_failure', $keyAlice);
$GLOBALS['transients'][$keyAlice]['value']['first'] = time() - Lisun_Manual_Access_Control::LOGIN_WINDOW - 1;
$resetState = call_private('register_login_failure', $keyAlice);
check_it((int) $resetState['count'] === 1 && call_private('login_lock_remaining', $keyAlice) === 0, 'failure window expiry starts a new window');
call_private('clear_login_failures', $keyAlice);
for ($i = 1; $i <= 5; $i++) call_private('register_login_failure', $keyAlice);
$GLOBALS['transients'][$keyAlice]['value']['until'] = time() - 1;
check_it(call_private('login_lock_remaining', $keyAlice) === 0, 'lock expires when until passes');
call_private('clear_login_failures', $keyAlice);

echo "== safe redirect ==\n";
seed_session_opts();
$now = time();
$GLOBALS['test_permalink'] = 'https://example.test/manual/123/?lang=en&lisun_login=1&lisun_username=alice&lisun_password=leak';
$_SERVER['HTTP_HOST'] = 'evil.attacker.invalid';
$_SERVER['REQUEST_URI'] = '/manual/123/?lisun_login=1';
$redirect = call_private('get_login_redirect_url');
check_it(strpos($redirect, 'https://example.test/manual/123/') === 0, 'redirect stays on the canonical example.test manual URL');
check_it(strpos($redirect, 'evil.attacker.invalid') === false, 'attacker-controlled HTTP_HOST never reaches the redirect');
check_it(strpos($redirect, 'lang=en') !== false && strpos($redirect, '_t=') !== false, 'redirect preserves the page query and adds a cache buster');
check_it(strpos($redirect, 'lisun_login') === false && strpos($redirect, 'lisun_username') === false && strpos($redirect, 'lisun_password') === false, 'login fields are removed from the redirect URL');
$GLOBALS['test_permalink'] = 'https://evil.attacker.invalid/manual/123/';
$badRedirect = call_private('get_login_redirect_url');
check_it(strpos($badRedirect, 'evil.attacker.invalid') === false && strpos($badRedirect, 'https://example.test') === 0, 'off-site permalink falls back to home_url()');
$GLOBALS['test_permalink'] = 'https://example.test/manual/123/?lang=en';
$source = file_get_contents(dirname(__DIR__) . '/includes/class-access-control.php');
$code = preg_replace('#/\*.*?\*/#s', '', $source);
$code = preg_replace('#//[^\r\n]*#', '', $code);
check_it(strpos($code, 'HTTP_HOST') === false, 'access control never uses HTTP_HOST to build the redirect');
check_it(strpos($code, 'wp_redirect(') === false && strpos($code, 'wp_safe_redirect(') !== false, 'access control redirects through wp_safe_redirect()');
check_it(substr_count($code, 'self::log_access(') === 1, 'access_check has a single log_access() call site (final GET only)');

echo "== scope-limited log deletion ==\n";
seed_session_opts();
$GLOBALS['opts']['lisun_customer_perms'] = [7 => 'pre_sale'];
$GLOBALS['opts']['lisun_customers']['pre1'] = ['share_id' => 'share-pre1', 'type' => 'pre_sale', 'created' => '2026-01-01 00:00:00', 'visit_count' => 3];
$GLOBALS['opts']['lisun_customers']['aft1'] = ['share_id' => 'share-aft1', 'type' => 'after_sale', 'created' => '2026-01-01 00:00:00', 'visit_count' => 2];
$GLOBALS['opts']['lisun_customers']['renamed'] = ['share_id' => 'share-ren', 'legacy_username' => 'oldname', 'type' => 'after_sale',
    'created' => '2026-03-01 00:00:00', 'visit_count' => 1];
$GLOBALS['opts']['lisun_access_logs'] = [
    ['username' => 'pre1', 'share_id' => 'share-pre1', 'time' => '2026-06-01 10:00:00'],
    ['username' => 'aft1', 'share_id' => 'share-aft1', 'time' => '2026-06-01 10:01:00'],
    ['username' => 'renamed', 'share_id' => 'share-ren', 'time' => '2026-06-01 10:02:00'],
    ['username' => 'oldname', 'time' => '2026-06-01 10:03:00'],
    ['username' => 'oldname', 'time' => '2026-01-01 00:00:00'],
    ['username' => 'ghost', 'time' => '2026-06-01 10:04:00'],
    'not-an-array-row',
    ['username' => 'whatever', 'share_id' => 'share-pre1', 'time' => '2026-06-01 10:05:00'],
];
$res = run_customer_ajax('ajax_delete_logs', []);
$remainingLogs = get_option('lisun_access_logs', []);
check_it($res === null, 'ajax_delete_logs succeeds for a scoped manager');
check_it(count($remainingLogs) === 6, 'pre_sale scope deletion removes only that scope\'s owned rows');
check_it(!in_array('share-pre1', array_column(array_filter($remainingLogs, 'is_array'), 'share_id'), true), 'no pre_sale-owned log row remains');
check_it(in_array('share-aft1', array_column(array_filter($remainingLogs, 'is_array'), 'share_id'), true), 'after_sale log row is preserved');
check_it(count(array_filter($remainingLogs, static function ($r) { return is_array($r) && ($r['username'] ?? '') === 'ghost'; })) === 1, 'unowned log row is preserved');
check_it(count(array_filter($remainingLogs, static function ($r) { return is_array($r) && ($r['username'] ?? '') === 'oldname' && ($r['time'] ?? '') === '2026-01-01 00:00:00'; })) === 1, 'unowned historical row before account creation is preserved');
check_it(in_array('not-an-array-row', $remainingLogs, true), 'malformed log row is preserved');
check_it((int) customer_record('pre1')['visit_count'] === 3 && (int) customer_record('aft1')['visit_count'] === 2, 'visit statistics are untouched by scoped deletion');

$GLOBALS['opts']['lisun_customer_perms'] = [7 => 'both'];
run_customer_ajax('ajax_delete_logs', []);
check_it(get_option('lisun_access_logs', []) === [], 'both scope clears every log row');

$GLOBALS['opts']['lisun_access_logs'] = [
    ['username' => 'a', 'share_id' => 'share-pre1', 'time' => '2026-06-01 10:00:00'],
    ['username' => 'b', 'share_id' => 'share-aft1', 'time' => '2026-06-01 10:01:00'],
];
$GLOBALS['user_caps'] = ['edit_pages', 'administrator'];
run_customer_ajax('ajax_delete_logs', []);
check_it(get_option('lisun_access_logs', []) === [], 'administrator (both) can still clear all logs');

echo "== end-to-end login flow (child processes) ==\n";
seed_session_opts();
$opts = $GLOBALS['opts'];
$baseScenario = [
    'opts' => $opts,
    'server' => ['REMOTE_ADDR' => '203.0.113.30', 'HTTP_HOST' => 'evil.attacker.invalid', 'REQUEST_URI' => '/manual/123/?lang=en', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
    'post' => ['lisun_login' => '1', 'lisun_username' => 'alice', 'lisun_password' => 'Secret123'],
    'permalink' => 'https://example.test/manual/123/?lang=en&lisun_login=1&lisun_username=alice&lisun_password=leak',
];
$r = run_child_scenario($baseScenario);
check_it(!empty($r['cookie']) && strncmp($r['cookie'], 'v2.', 3) === 0, 'successful POST login sets a v2 cookie');
check_it(is_string($r['redirect']) && strpos($r['redirect'], 'https://example.test/manual/123/') === 0, 'successful POST login redirects to the canonical manual URL');
check_it(strpos($r['redirect'], 'evil.attacker.invalid') === false && strpos($r['redirect'], 'lisun_login') === false, 'POST redirect ignores the hostile Host and drops login params');
check_it((int) $r['opts']['lisun_customers']['alice']['visit_count'] === 0 && count($r['opts']['lisun_access_logs']) === 0, 'successful POST login does not log/count by itself');
$loginTransients = $r['transients'];
$loginCookie = $r['cookie'];

$getScenario = $baseScenario;
$getScenario['post'] = [];
$getScenario['cookie'] = $loginCookie;
$getScenario['opts'] = $r['opts'];
$getScenario['transients'] = $loginTransients;
$g = run_child_scenario($getScenario);
check_it((int) $g['opts']['lisun_customers']['alice']['visit_count'] === 1, 'the redirect GET increments visit_count exactly once');
check_it(count($g['opts']['lisun_access_logs']) === 1 && $g['opts']['lisun_access_logs'][0]['username'] === 'alice', 'the redirect GET writes exactly one log row');
check_it($g['opts']['lisun_access_logs'][0]['share_id'] === 'share-alice', 'log row keeps the stable share_id identity');
check_it($g['redirect'] === null, 'authenticated GET does not redirect');

// 5 failed attempts from the same IP+username: 1..4 stay generic, the 5th locks.
$badScenario = $baseScenario;
$badScenario['post'] = ['lisun_login' => '1', 'lisun_username' => 'alice', 'lisun_password' => 'wrong-password'];
$badScenario['transients'] = [];
for ($i = 1; $i <= 5; $i++) {
    $b = run_child_scenario($badScenario);
    $badScenario['transients'] = $b['transients'];
    check_it($b['cookie'] === null && $b['redirect'] === null && (int) $b['opts']['lisun_customers']['alice']['visit_count'] === 0,
        "failed login attempt {$i}: no cookie, no redirect, no visit logged");
    if ($i < 5) {
        check_it(strpos($b['output'], 'Invalid username or password') !== false, "failed login attempt {$i}: generic error");
    } else {
        check_it(strpos($b['output'], 'Too many failed login attempts') !== false && stripos($b['output'], 'minute') !== false,
            '5th failed attempt shows the remaining lock time');
    }
}
$lockedScenario = $badScenario;
$lockedScenario['post']['lisun_password'] = 'Secret123'; // correct password while locked
$b = run_child_scenario($lockedScenario);
check_it($b['cookie'] === null && $b['redirect'] === null, 'correct password is still rejected while the IP+username is locked');
check_it(strpos($b['output'], 'Too many failed login attempts') !== false, 'locked response keeps showing the remaining wait');
// A different IP is not affected by the first IP's lock.
$otherIp = $lockedScenario;
$otherIp['server']['REMOTE_ADDR'] = '203.0.113.31';
$otherIp['transients'] = [];
$o = run_child_scenario($otherIp);
check_it(!empty($o['cookie']) && strncmp($o['cookie'], 'v2.', 3) === 0, 'another IP can still log in with the correct password');
// Successful login clears the pair's failure counter.
$otherIp['post']['lisun_password'] = 'wrong';
$otherIp['transients'] = [];
run_child_scenario($otherIp);
$retry = $otherIp;
$retry['post']['lisun_password'] = 'Secret123';
$success = run_child_scenario($retry);
check_it(count($success['transients']) === 0, 'successful login clears the failure transient for that pair');

echo "ALL SESSION REGRESSION CHECKS PASSED\n";

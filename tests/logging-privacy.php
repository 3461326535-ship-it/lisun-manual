<?php
/** Standalone regression: diagnostic logs stay private and redact content previews. */
if (PHP_SAPI !== 'cli') exit;

$log_test_root = str_replace('\\', '/', sys_get_temp_dir()) . '/lisun-log-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
$log_test_site = $log_test_root . '/site';
$log_test_uploads = $log_test_site . '/wp-content/uploads';
mkdir($log_test_uploads, 0777, true);

define('ABSPATH', $log_test_site . '/');
define('WP_CONTENT_DIR', $log_test_site . '/wp-content');
define('LISUN_MANUAL_PATH', dirname(__DIR__) . '/');

$GLOBALS['log_test_filter_dir'] = null;
$GLOBALS['log_test_upload_calls'] = 0;
$GLOBALS['log_test_uploads'] = $log_test_uploads;
function apply_filters($tag, $value) {
    if ($tag === 'lisun_manual_debug_log_dir' && $GLOBALS['log_test_filter_dir'] !== null) {
        return $GLOBALS['log_test_filter_dir'];
    }
    return $value;
}
function wp_mkdir_p($dir) { return is_dir($dir) || @mkdir($dir, 0700, true); }
function wp_upload_dir() {
    $GLOBALS['log_test_upload_calls']++;
    return ['basedir' => $GLOBALS['log_test_uploads']];
}
function get_current_blog_id() { return 1; }
function current_time($type = 'mysql') { return date('Y-m-d H:i:s'); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }

require dirname(__DIR__) . '/includes/trait-nonce.php';
require dirname(__DIR__) . '/includes/class-translate.php';
require dirname(__DIR__) . '/includes/class-glossary.php';

$log_failed = 0;
$log_passed = 0;
function log_check($ok, $label) {
    global $log_failed, $log_passed;
    if ($ok) {
        $log_passed++;
        echo "PASS {$label}\n";
    } else {
        $log_failed++;
        echo "FAIL {$label}\n";
    }
}
function log_rmdir($dir) {
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($dir);
}

try {
    $default_dir = Lisun_Manual_Translate::get_debug_log_dir();
    $default_path = Lisun_Manual_Translate::get_debug_log_path();
    log_check(strpos($default_path, str_replace('\\', '/', $log_test_site) . '/') !== 0,
        'default debug log is outside the webroot');
    log_check(strpos($default_dir, '.lisun-manual-private/') !== false
        && substr($default_dir, -5) === '/logs', 'default debug log uses per-site private logs directory');
    log_check($default_path === $default_dir . '/lisun-debug.log', 'debug log path uses the resolved private directory');

    Lisun_Manual_Translate::diagnostic_log('LOG_TEST short diagnostic post=123 status=ok');
    $body = (string) @file_get_contents($default_path);
    log_check(strpos($body, 'short diagnostic post=123 status=ok') !== false,
        'ordinary short diagnostic is preserved');
    log_check(!file_exists($log_test_uploads . '/lisun-debug.log'), 'no log is written to legacy public uploads');
    log_check(!file_exists(WP_CONTENT_DIR . '/lisun-debug.log'), 'no log is written to WP_CONTENT_DIR');
    log_check($GLOBALS['log_test_upload_calls'] === 0, 'logger never asks wp_upload_dir() for its destination');
    if (DIRECTORY_SEPARATOR !== '\\') {
        clearstatcache();
        log_check((fileperms($default_dir) & 0777) === 0700, 'private log directory mode is 0700');
        log_check((fileperms($default_path) & 0777) === 0600, 'private log file mode is 0600');
        log_check((fileperms(dirname($default_dir)) & 0777) === 0700,
            'per-site private parent mode is 0700');
        log_check((fileperms(dirname(dirname($default_dir))) & 0777) === 0700,
            'private root directory mode is 0700');
    }

    $trace_dir_default = Lisun_Manual_Glossary::get_deepl_trace_dir();
    log_check(strpos($trace_dir_default, str_replace('\\', '/', $log_test_site) . '/') !== 0,
        'default DeepL trace directory is outside the webroot');
    log_check(strpos($trace_dir_default, '/uploads/') === false
        && strpos($trace_dir_default, '.lisun-manual-private/') !== false,
        'default DeepL trace directory uses the private site tree, not uploads');
    $trace_write = new ReflectionMethod('Lisun_Manual_Glossary', 'write_deepl_trace');
    if (PHP_VERSION_ID < 80100) $trace_write->setAccessible(true);
    $trace_id = $trace_write->invoke(null, 'request.json', '{"trace_probe":"private-trace-payload"}', ['post_id' => 42, 'index' => 1]);
    log_check(is_string($trace_id) && $trace_id !== '', 'DeepL trace write returns a trace id');
    $trace_file = $trace_dir_default . '/' . $trace_id . '.request.json';
    log_check(is_file($trace_file)
        && (string) file_get_contents($trace_file) === '{"trace_probe":"private-trace-payload"}',
        'DeepL trace file is written under the private directory with full content');
    log_check(!is_dir($log_test_uploads . '/lisun-deepl-trace')
        && !file_exists($log_test_uploads . '/lisun-deepl-trace/' . $trace_id . '.request.json'),
        'DeepL trace write creates no public uploads trace file');
    if (DIRECTORY_SEPARATOR !== '\\') {
        clearstatcache();
        log_check((fileperms($trace_dir_default) & 0777) === 0700, 'DeepL trace directory mode is 0700');
        log_check((fileperms($trace_file) & 0777) === 0600, 'DeepL trace file mode is 0600');
    }

    // Directory filter override.
    $override_dir = $log_test_root . '/filter-logs';
    $GLOBALS['log_test_filter_dir'] = $override_dir;
    log_check(Lisun_Manual_Translate::get_debug_log_dir() === $override_dir, 'debug log dir filter override takes effect');
    log_check(Lisun_Manual_Glossary::get_deepl_trace_dir() === $override_dir . '/deepl-trace',
        'DeepL trace dir follows the same filter override as the private log dir');
    Lisun_Manual_Translate::diagnostic_log('LOG_TEST filter override message');
    log_check(strpos((string) @file_get_contents($override_dir . '/lisun-debug.log'), 'filter override message') !== false,
        'diagnostic is written under the filter override');
    log_check(strpos((string) @file_get_contents($default_path), 'filter override message') === false,
        'default log is not used after filter override');

    // The entry point must also stop accidental content previews from callers
    // that were not audited (or future callers).
    $secret_body = 'SECRET_BODY_TEXT_ABC123_UNIQUE';
    $secret_response = 'SECRET_RESPONSE_TEXT_DEF456_UNIQUE';
    Lisun_Manual_Translate::diagnostic_log('DeepL diagnostic input_preview="' . $secret_body
        . '" response_preview="' . $secret_response . '" status=ok');
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, $secret_body) === false && strpos($body, $secret_response) === false,
        'quoted input/response preview fields are redacted');
    log_check(strpos($body, 'status=ok') !== false, 'redaction keeps the surrounding short diagnostic');

    $secret_source = '机密源文片段不应进入日志';
    Lisun_Manual_Translate::diagnostic_log('V2 glossary-only matched occurrence by Chinese source='
        . $secret_source . ' historical_term_id=term_demo123');
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, $secret_source) === false, 'unquoted source snippet is redacted');
    log_check(strpos($body, 'historical_term_id=term_demo123') !== false,
        'unquoted source redaction does not drop following fields');

    $secret_remote = 'SECRET_REMOTE_RESPONSE_PAYLOAD';
    Lisun_Manual_Translate::diagnostic_log('remote push response source_id=7 http=500 body={"content":"'
        . $secret_remote . '","title":"private"}');
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, $secret_remote) === false, 'remote response body field is redacted');
    log_check(strpos($body, 'source_id=7') !== false && strpos($body, 'body=[redacted]') !== false,
        'body redaction preserves request id and marker only');

    Lisun_Manual_Translate::diagnostic_log('debug login password=SuperSecretPass123 user=alice');
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, 'SuperSecretPass123') === false, 'credential-looking values are redacted');

    Lisun_Manual_Translate::diagnostic_log('remote endpoint=https://example.test/wp-json/x?consumer_key=ck_secret_value&consumer_secret=cs_secret_value');
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, 'ck_secret_value') === false && strpos($body, 'cs_secret_value') === false,
        'WooCommerce consumer key/secret query values are redacted');

    $long_secret = 'LONG_SECRET_' . str_repeat('Z', 1800);
    Lisun_Manual_Translate::diagnostic_log('raw unlabelled diagnostic ' . $long_secret);
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, 'LONG_SECRET_') === false, 'long content-like messages are not written');
    log_check(strpos($body, '[redacted long diagnostic message]') !== false
        && strpos($body, 'sha256=') !== false, 'long message becomes length + hash summary');

    // The glossary module has its own private logger; it must delegate to the
    // same private site log instead of recreating uploads/lisun-debug.log.
    $glossary_log = new ReflectionMethod('Lisun_Manual_Glossary', 'debug_log');
    if (PHP_VERSION_ID < 80100) $glossary_log->setAccessible(true);
    $glossary_log->invoke(null, 'GLOSSARY_LOG_TEST_AFTER_MOVE');
    $body = (string) @file_get_contents($override_dir . '/lisun-debug.log');
    log_check(strpos($body, '[glossary] GLOSSARY_LOG_TEST_AFTER_MOVE') !== false,
        'glossary diagnostics go to the same private site log');
    log_check(!file_exists($log_test_uploads . '/lisun-debug.log'),
        'glossary diagnostics do not recreate the old public uploads log');
} finally {
    log_rmdir($log_test_root);
}

echo "\n{$log_passed} passed, {$log_failed} failed\n";
exit($log_failed > 0 ? 1 : 0);

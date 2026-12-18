<?php
/** Standalone regression: LISUN_MANUAL_DEBUG_LOG_DIR constant override works. */
if (PHP_SAPI !== 'cli') exit;

$log_const_root = str_replace('\\', '/', sys_get_temp_dir()) . '/lisun-log-const-' . getmypid() . '-' . bin2hex(random_bytes(4));
$log_const_site = $log_const_root . '/site';
$log_const_custom = $log_const_root . '/custom-private-logs';
mkdir($log_const_site . '/wp-content/uploads', 0777, true);
define('ABSPATH', $log_const_site . '/');
define('WP_CONTENT_DIR', $log_const_site . '/wp-content');
define('LISUN_MANUAL_DEBUG_LOG_DIR', $log_const_custom);

function apply_filters($tag, $value) { return $value; }
function wp_mkdir_p($dir) { return is_dir($dir) || @mkdir($dir, 0700, true); }
function wp_upload_dir() { return ['basedir' => WP_CONTENT_DIR . '/uploads']; }
function get_current_blog_id() { return 1; }
function current_time($type = 'mysql') { return date('Y-m-d H:i:s'); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }

require dirname(__DIR__) . '/includes/trait-nonce.php';
require dirname(__DIR__) . '/includes/class-translate.php';

$failed = 0;
try {
    $dir = Lisun_Manual_Translate::get_debug_log_dir();
    if ($dir !== $log_const_custom) { fwrite(STDERR, "FAIL constant override dir\n"); $failed++; }
    Lisun_Manual_Translate::diagnostic_log('LOG_TEST constant override message');
    $custom = $log_const_custom . '/lisun-debug.log';
    if (!is_file($custom) || strpos((string) file_get_contents($custom), 'constant override message') === false) {
        fwrite(STDERR, "FAIL constant override write\n"); $failed++;
    }
    if (file_exists($log_const_site . '/wp-content/uploads/lisun-debug.log')
        || file_exists(WP_CONTENT_DIR . '/lisun-debug.log')) {
        fwrite(STDERR, "FAIL constant override wrote public content dir\n"); $failed++;
    }
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($log_const_root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($log_const_root);
}
if ($failed) exit(1);
echo "logging constant override OK\n";

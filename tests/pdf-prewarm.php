<?php
// Standalone: php tests/pdf-prewarm.php. Unwritable cache simulates persistent failure.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/class-pdf-download.php';

class WP_Query {
    public $posts;
    public function __construct($args) {
        global $published;
        $size = $args['posts_per_page'];
        $this->posts = array_slice($published, ($args['paged'] - 1) * $size, $size);
    }
}
function wp_upload_dir() { return ['basedir' => __DIR__]; }
function trailingslashit($path) { return $path . '/'; }
function wp_mkdir_p($dir) { return false; }
function get_option($key, $default) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload) { $GLOBALS['options'][$key] = $value; }
function wp_generate_password() { return 'test'; }
function set_transient($key, $value) { $GLOBALS['attempts'][] = $value['pid']; }
function delete_transient($key) {}

function check_batch($limit, $expected) {
    global $attempts, $published;
    $attempts = [];
    $result = Lisun_Manual_Pdf_Download::prewarm($limit);
    if ($attempts !== $expected || $result !== [
        'generated' => 0, 'failed' => count($expected), 'remaining' => count($published),
    ]) throw new RuntimeException(json_encode([$attempts, $result]));
}
$published = range(501, 1);
check_batch(500, range(501, 2));
check_batch(2, [1, 501]); // beyond page one, then the oldest failure
check_batch(2, [500, 499]);
$published = [501, 500, 1];
check_batch(2, [1, 501]);
check_batch(2, [500, 1]);
$published = [];
check_batch(2, []);
echo "PDF prewarm OK\n";

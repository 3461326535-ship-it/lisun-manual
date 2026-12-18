<?php
/** Standalone regression for the V2 publication race after SEO translation. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__ . '/');

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code = '', $message = '', $data = '') {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function absint($value) { return abs((int) $value); }
function clean_post_cache($post_id) {}
function get_post($post_id) { return $GLOBALS['race_fresh_post'] ?? null; }

class Lisun_Manual_V2_Repository {
    public static function source_hash($content, $title) { return $GLOBALS['race_live_hash']; }
    public static function get_active_revision_id($post_id) { return (int) $GLOBALS['race_active_revision']; }
}

require dirname(__DIR__) . '/includes/trait-nonce.php';
require dirname(__DIR__) . '/includes/class-translate.php';

$method = new ReflectionMethod('Lisun_Manual_Translate', 'verify_v2_publication_snapshot');
if (PHP_VERSION_ID < 80100) $method->setAccessible(true);

$GLOBALS['race_fresh_post'] = (object) ['ID' => 1, 'post_content' => '<p>中文</p>', 'post_title' => '标题'];
$GLOBALS['race_active_revision'] = 5;
$result = ['revision_id' => 5, 'source_hash' => 'hash-v1'];
$GLOBALS['race_live_hash'] = 'hash-v1';
$ok = $method->invoke(null, 1, $result);
if ($ok !== true) { fwrite(STDERR, "FAIL expected current snapshot accepted\n"); exit(1); }

// Simulate a Chinese edit during the SEO translation call.
$GLOBALS['race_live_hash'] = 'hash-v2';
$stale = $method->invoke(null, 1, $result);
if (!is_wp_error($stale) || $stale->get_error_code() !== 'v2_source_changed') {
    fwrite(STDERR, "FAIL source edit after initial check was not rejected\n"); exit(1);
}

// Same source text, but another task committed a newer revision while SEO ran.
$GLOBALS['race_live_hash'] = 'hash-v1';
$GLOBALS['race_active_revision'] = 6;
$newer = $method->invoke(null, 1, $result);
if (!is_wp_error($newer) || $newer->get_error_code() !== 'v2_revision_conflict') {
    fwrite(STDERR, "FAIL newer active revision was not rejected\n"); exit(1);
}
$GLOBALS['race_active_revision'] = 5;

// Structural guard: publish_v2_result must re-check after translate_seo_meta
// and again immediately before the remote push.
$source = file_get_contents(dirname(__DIR__) . '/includes/class-translate.php');
$fn = strpos($source, 'private static function publish_v2_result(');
if ($fn === false) { fwrite(STDERR, "FAIL publish_v2_result not found\n"); exit(1); }
$seo = strpos($source, '$en_seo = self::translate_seo_meta($post_id);', $fn);
$push = strpos($source, '$push = Lisun_Manual_Sync::push_translation(', $seo === false ? $fn : $seo);
if ($seo === false || $push === false) { fwrite(STDERR, "FAIL publish markers not found\n"); exit(1); }
if (substr_count(substr($source, $seo, $push - $seo), 'verify_v2_publication_snapshot(') < 2) {
    fwrite(STDERR, "FAIL publication snapshot is not checked both after SEO and before push\n"); exit(1);
}

echo "V2 publication race regression OK\n";

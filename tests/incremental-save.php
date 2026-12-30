<?php
/** Offline parity check for the editor save and the incremental REST button. */
$root = sys_get_temp_dir() . '/lisun-queue-' . bin2hex(random_bytes(8));
mkdir($root . '/wp-admin/includes', 0700, true);
touch($root . '/wp-admin/includes/upgrade.php');
define('ABSPATH', $root . '/');
define('WP_CONTENT_DIR', $root);
register_shutdown_function(static function () use ($root) {
    @unlink($root . '/lisun-debug.log');
    unlink($root . '/wp-admin/includes/upgrade.php');
    rmdir($root . '/wp-admin/includes');
    rmdir($root . '/wp-admin');
    rmdir($root);
});

trait Lisun_Manual_Nonce_Trait {}
class WP_REST_Response {
    public $data;
    public function __construct($data) { $this->data = $data; }
}
class Lisun_Manual_Glossary {
    public static $terms = [];
    public static function is_enabled() { return true; }
    public static function get_all() { return self::$terms; }
}
function check_queue($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function get_option($key, $default = null) { return $key === 'lisun_llm_provider' ? 'deepl' : $default; }
function absint($n) { return abs((int) $n); }
function get_post($id) { return $GLOBALS['manual']; }
function get_post_meta($id, $key) { return $GLOBALS['meta'][$key] ?? ''; }
function update_post_meta($id, $key, $v) { $GLOBALS['meta'][$key] = $v; }
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$key]); }
function wp_is_post_revision($id) { return false; }
function current_user_can($cap, $id) { return true; }
function is_user_logged_in() { return true; }
function add_action($name, $callback) { $GLOBALS['hooks'][$name][] = $callback; }
function dbDelta($sql) {}
function set_transient($key, $data, $ttl) {}
function sanitize_text_field($s) { return $s; }
function current_time($format) { return '2026-12-30 12:00:00'; }
function home_url($path) { return 'https://example.test/'; }
function wp_parse_url($url) { return parse_url($url); }
function wp_create_nonce($key) { return 'test'; }
function wp_salt($key) { return 'test'; }
function wp_json_encode($value) { return json_encode($value); }
function is_wp_error($value) { return false; }
function wp_remote_post($url, $args) {
    $body = json_decode($args['body'], true);
    $GLOBALS['workers'][] = [$url, $body['post_id'], $args['blocking']];
    return [];
}
$wpdb = new class {
    public $prefix = 'wp_', $insert_id = 0, $jobs = [];
    public $latest;
    public function get_row($sql) { return $this->latest; }
    public function get_charset_collate() { return ''; }
    public function prepare($sql, ...$args) { return $sql; }
    public function get_col($sql) { return ['batch_id', 'payload', 'result_json']; }
    public function get_var($sql) { return strpos($sql, 'SHOW INDEX') === 0 ? 1 : 0; }
    public function query($sql) { return 0; }
    public function insert($table, $row) { $this->jobs[] = $row; return ++$this->insert_id; }
};
require dirname(__DIR__) . '/includes/class-translate.php';

$manual = (object) ['ID' => 42, 'post_type' => 'manual', 'post_status' => 'publish',
    'post_title' => '新标题', 'post_content' => '正文'];
$meta = ['_lisun_manual_content_hash' => md5('正文'), '_lisun_manual_sync_status' => 'push_failed'];
$hooks = $workers = [];
$_POST = ['post_ID' => 42, 'lisun_auto_translate_settings_present' => 1];
Lisun_Manual_Translate::detect_content_change(42, $manual, true);
check_queue(!$hooks, 'unchecked save must skip unchanged content');
$_POST['lisun_auto_translate_incremental'] = 1;
Lisun_Manual_Translate::detect_content_change(42, $manual, true);
Lisun_Manual_Translate::detect_content_change(42, $manual, true);
check_queue(count($hooks['shutdown']) === 1 && !$wpdb->jobs, 'defer nested saves once');
$hooks['shutdown'][0]();
check_queue(count($wpdb->jobs) === 1 && $wpdb->jobs[0]['action'] === 'translate', 'one ordinary incremental job');
check_queue(count($workers) === 1 && $workers[0][1] === 42, 'prioritize this manual');
$response = Lisun_Manual_Translate::rest_translate_single(new class {
    public function get_param($key) { return 42; }
});
check_queue($response->data['success'] && $wpdb->jobs[0] === $wpdb->jobs[1], 'identical REST and editor jobs');
check_queue($workers[0] === $workers[1], 'identical worker dispatch');

$seo = new ReflectionMethod(Lisun_Manual_Translate::class, 'plan_incremental_seo');
if (PHP_VERSION_ID < 80100) $seo->setAccessible(true);
$meta += ['title' => '产品', 'description' => '说明'];
$first = $seo->invoke(null, 42, []);
$backup = ['seo_source_keys' => $first['keys'], 'en_seo' => ['title' => 'Product', 'description' => 'Manual']];
Lisun_Manual_Glossary::$terms = [['zh' => '无关', 'en' => 'Other']];
check_queue(!$seo->invoke(null, 42, $backup)['pending'], 'reuse unchanged SEO');
Lisun_Manual_Glossary::$terms[] = ['zh' => '产品', 'en' => 'Device'];
check_queue($seo->invoke(null, 42, $backup)['pending'] === ['title' => '产品'], 'only matching SEO changes');
$meta['description'] = '';
check_queue(!$seo->invoke(null, 42, $backup)['reuse'], 'removed SEO is not reused');
echo "Incremental editor and REST parity OK\n";

function __($text) { return $text; }
function _e($text) { echo $text; }
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function check_ajax_referer($key, $field) { check_queue($key === 'lisun_editor_status_42' && $field === 'nonce', 'post nonce'); }
function wp_send_json_success($data) { $GLOBALS['status_result'] = $data; }
$_POST['post_id'] = 42;
$wpdb->latest = (object) ['id' => 7, 'status' => 'processing', 'updated_at' => '12:00:00', 'result_json' => '{}'];
$meta['_lisun_manual_last_sync'] = '11:00:00';
$meta['_lisun_manual_remote_id'] = 28349;
Lisun_Manual_Translate::ajax_editor_status();
check_queue($status_result['active'] && strpos($status_result['html'], '11:00:00') !== false, 'show previous push during work');
$wpdb->latest->status = 'done';
$wpdb->latest->updated_at = '12:00:12';
$meta['_lisun_manual_last_sync'] = '12:00:09';
Lisun_Manual_Translate::ajax_editor_status();
check_queue(!$status_result['active'], 'stop after completion');
foreach (['12:00:12', '12:00:09', '28349', '术语检查通过'] as $text) {
    check_queue(strpos($status_result['html'], $text) !== false, 'missing live result ' . $text);
}
check_queue(strpos($status_result['html'], '<input') === false, 'do not replace editor controls');
$meta['_lisun_manual_v2_term_anomalies'] = [['source_path' => '<bad>', 'checks' => [['actual_count'=>0, 'expected_count'=>1]]]];
Lisun_Manual_Translate::ajax_editor_status();
check_queue(strpos($status_result['html'], '&lt;bad&gt;') !== false, 'escape glossary details');
$wpdb->latest->status = 'failed';
$wpdb->latest->error_msg = 'failed';
Lisun_Manual_Translate::ajax_editor_status();
check_queue(!$status_result['active'] && strpos($status_result['html'], '12:00:09') !== false, 'failed jobs preserve last success');
check_queue(count($wpdb->jobs) === 2 && count($workers) === 2, 'status requests never enqueue or trigger workers');
echo "Live result fragment OK\n";

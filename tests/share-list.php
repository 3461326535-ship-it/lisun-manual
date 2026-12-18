<?php
// Standalone option-store tests: php tests/share-list.php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
trait Lisun_Manual_Nonce_Trait {
    private static function check_nonce() {
        if (($_POST['_nonce'] ?? '') !== 'ok') wp_send_json_error([]);
    }
    private static function check_nonce_only() {
        self::check_nonce();
    }
}
require dirname(__DIR__) . '/includes/class-customer.php';
require dirname(__DIR__) . '/includes/class-access-control.php';
function get_option($key, $default = false) { return $GLOBALS['opts'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['opts'][$key] = $value; return true; }
function current_user_can($cap) { return $cap === 'edit_pages' || ($cap === 'administrator' && !empty($GLOBALS['admin'])); }
function get_current_user_id() { return 7; }
function wp_generate_uuid4() { static $id = 0; return 'uid-' . ++$id; }
function sanitize_text_field($value) { return $value; }
function sanitize_textarea_field($value) { return $value; }
function wp_unslash($value) { return stripslashes($value); }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_html($value) { return esc_attr($value); }
function wp_json_encode($value) { return json_encode($value); }
class WP_Term {
    public $term_id = 101;
    public $slug = 'model1';
    public $name = 'MODEL1';
}
function get_term($term_id, $taxonomy) { return (int) $term_id === 101 ? new WP_Term() : null; }
function get_term_by($field, $value, $taxonomy) {
    return in_array(strtolower((string) $value), ['model1', '101'], true) ? new WP_Term() : false;
}
function get_terms($args) { return [new WP_Term()]; }
function get_posts($args) { return []; }
function home_url($path = '') { return 'https://example.test' . $path; }
function is_wp_error($value) { return false; }
function get_permalink($id) { return false; }
function current_time($format) { return '2026-12-18 12:34:56'; }
function get_the_ID() { return 123; }
function get_post_type($id) { return 'manual'; }
function get_post_meta($id, $key, $single) { return 'XYZ'; }
function get_the_title($id) { return 'Manual'; }
function wp_send_json_success($data = null) { $GLOBALS['result'] = $data; throw new RuntimeException('success'); }
function wp_send_json_error($data) { throw new RuntimeException('error'); }
function check_share($condition, $label) {
    if (!$condition) throw new LogicException('FAIL: ' . $label);
    echo 'PASS ' . $label . "\n";
}
function run_share($action, $args, $expected = 'success') {
    $_POST = $args + ['_nonce' => 'ok'];
    try { Lisun_Manual_Customer::$action(); }
    catch (RuntimeException $e) {
        if ($e->getMessage() === $expected) return $GLOBALS['result'] ?? null;
        throw $e;
    }
    throw new LogicException('Missing JSON response');
}
$base = ['type' => 'pre_sale', 'created' => '2026-01-01 00:00:00', 'serial' => 'S1', 'visit_count' => 9];
$opts = ['lisun_customers' => ['Old' => $base, 'Hidden' => ['type' => 'after_sale']],
    'lisun_access_logs' => [
        ['username' => 'Old', 'time' => '2026-05-01 00:00:00', 'post_title' => 'ABC', 'product_model' => '11'],
        ['username' => 'Hidden', 'time' => '2026-06-01 10:00:00', 'post_title' => 'Secret'],
        ['username' => 'Old', 'time' => '2026-05-01 23:59:59', 'post_title' => 'ABC-2', 'product_model' => '112'],
        ['username' => 'Old', 'time' => '2025-01-01 00:00:00', 'post_title' => 'Previous owner'],
    ]];
run_share('ajax_share_list', ['panel' => 'accounts'], 'error');
$admin = true;
check_share(Lisun_Manual_Customer::get_user_customer_type() === 'both', 'administrator defaults to both');
$admin = false;
$opts['lisun_customer_perms'] = [7 => 'pre_sale'];
run_share('ajax_share_list', ['panel' => 'accounts', '_nonce' => 'bad'], 'error');
run_share('ajax_share_list', ['panel' => 'logs', 'from' => '2026-02-30'], 'error');
check_share(!isset($opts['lisun_share_visits_backfilled']), 'permissions, nonce and invalid date rejected before list reads');
run_share('ajax_reset_password', ['username' => 'Hidden'], 'error');
$customers = Lisun_Manual_Customer::get_all();
check_share($customers['Old']['last_visit'] === '2026-05-01 23:59:59' && $customers['Old']['visit_count'] === 9, 'unsorted history and retained lifetime count');
$filter = ['user' => 'New', 'model' => '11', 'title' => 'ABC', 'from' => '2026-05-01', 'to' => '2026-05-01'];
$pass = "new'\\password<>&";
run_share('ajax_save', ['old_username' => 'Old', 'doc_number' => 'Middle', 'password' => addslashes($pass)]);
run_share('ajax_save', ['old_username' => 'Middle', 'doc_number' => 'New', 'password' => '', 'note' => addslashes("user's note")]);
$edited = Lisun_Manual_Customer::get_all()['New'];
check_share($edited['note'] === "user's note" && $edited['password_plain'] === $pass && password_verify($pass, $edited['hash']), 'save password, preserve on blank and unslash note');
$csv = tmpfile();
fwrite($csv, "doc_number,password,type,doc_type,product_models\nOld,pass,pre_sale,quotation,MODEL1\nNew,pass,pre_sale,quotation,MODEL1\nHidden,pass,pre_sale,quotation,MODEL1\n");
$_FILES['csv_file'] = ['tmp_name' => stream_get_meta_data($csv)['uri'], 'error' => UPLOAD_ERR_OK];
$csvResult = run_share('ajax_import_csv', []);
fclose($csv);
$customers = Lisun_Manual_Customer::get_all();
check_share($csvResult['skipped'] === 1 && $customers['New']['last_visit'] === '2026-05-01 23:59:59' && $customers['Old']['last_visit'] === null, 'CSV and reused name isolation');
$logs = Lisun_Manual_Share_List::logs($customers, $opts['lisun_access_logs'], 'pre_sale', $filter, $options);
check_share(count($logs) === 1 && $logs[0]['original_username'] === 'Old' && $options === ['users' => ['New'], 'models' => ['11','112'], 'titles' => ['ABC','ABC-2']], 'two renames, exact filters, scoped options and inclusive date');
$matches = Lisun_Manual_Share_List::accounts($customers, 'pre_sale', ['visited' => 'no', 'type' => '', 'search' => 'old']);
check_share(array_keys($matches) === ['Old'], 'unvisited account filter');
$record = new ReflectionMethod('Lisun_Manual_Access_Control', 'log_access');
if (PHP_VERSION_ID < 80100) $record->setAccessible(true);
$record->invoke(null, 'New', '127.0.0.1');
$updated = Lisun_Manual_Customer::get_all();
check_share($updated['New']['last_visit'] === current_time('mysql') && $updated['New']['visit_count'] === 10 && $opts['lisun_access_logs'][0]['share_id'] === $updated['New']['share_id'], 'record new visit with stable identity');
$response = run_share('ajax_share_list', ['panel' => 'logs', 'user' => 'New', 'from' => '2026-05-01', 'to' => '2026-05-01']);
check_share($response['total'] === 2 && $response['size'] === 50 && strpos($response['html'], '23:59:59') < strpos($response['html'], '00:00:00') && !in_array('Secret', $response['titles'], true), 'log HTML and scoped dropdowns');
for ($i = 1; $i <= 21; ++$i) $opts['lisun_customers']['item' . $i] = ['serial' => 'S' . $i] + $base;
$response = run_share('ajax_share_list', ['panel' => 'accounts', 'search' => 'item', 'size' => 999, 'page' => 999]);
check_share($response['total'] === 21 && $response['page'] === 2 && $response['size'] === 20 && substr_count($response['html'], '<tr ') === 1 && strpos($response['html'], '"item1"') !== false, 'page clamp and serial tiebreak');
$response = run_share('ajax_share_list', ['panel' => 'accounts', 'type' => 'after_sale']);
check_share($response['total'] === 0 && $response['page'] === 1 && strpos($response['html'], 'Hidden') === false, 'empty unauthorized panel');
for ($i = 1; $i <= 60; ++$i) {
    array_unshift($opts['lisun_access_logs'], ['username' => 'item1', 'time' => '2026-12-12 08:00:00']);
}
$response = run_share('ajax_share_list', ['panel' => 'logs', 'user' => 'New']);
check_share($response['total'] === 3 && $response['page'] === 1, 'drill-down filters before pagination beyond newest 50');
$response = run_share('ajax_share_list', ['panel' => 'logs', 'page' => 2]);
check_share($response['page'] === 2 && $response['total'] === 63 && strpos($response['html'], 'ABC-2') !== false, 'independent log page 2');
$response = run_share('ajax_share_list', ['panel' => 'accounts', 'search' => 's2', 'size' => 100]);
check_share($response['size'] === 100 && strpos($response['html'], '"item21"') !== false, 'partial serial search and custom page size');
run_share('ajax_delete_logs', []);
$remaining_logs = $opts['lisun_access_logs'];
$empty_filter = ['user' => '', 'model' => '', 'title' => '', 'from' => '', 'to' => ''];
$scoped_left = Lisun_Manual_Share_List::logs(Lisun_Manual_Customer::get_all(), $remaining_logs, 'pre_sale', $empty_filter, $scoped_options);
check_share(count($remaining_logs) === 2 && count($scoped_left) === 0 && Lisun_Manual_Customer::get_all()['New']['last_visit'] === current_time('mysql'), 'pre_sale log clear only removes its scope and retains statistics');

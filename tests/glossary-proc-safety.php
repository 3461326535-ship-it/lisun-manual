<?php
/** Standalone regression: proc_open capture must drain stdout/stderr together and enforce timeout. */
if (PHP_SAPI !== 'cli') exit;

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/trait-nonce.php';
require dirname(__DIR__) . '/includes/class-glossary.php';

$failed = 0;
$passed = 0;
function proc_check($ok, $label, $detail = '') {
    global $failed, $passed;
    if ($ok) {
        $passed++;
        echo "PASS {$label}\n";
    } else {
        $failed++;
        echo "FAIL {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

// Child writes 200 KB to both stdout and stderr. The old sequential
// stream_get_contents(stdout) then stderr implementation deadlocks here.
$code = "fwrite(STDOUT, 'BEGIN_OUT' . chr(10)); fwrite(STDOUT, str_repeat('O', 200000)); "
    . "fwrite(STDOUT, chr(10) . 'END_OUT' . chr(10)); "
    . "fwrite(STDERR, 'BEGIN_ERR' . chr(10)); fwrite(STDERR, str_repeat('E', 200000)); "
    . "fwrite(STDERR, chr(10) . 'END_ERR' . chr(10)); exit(7);";
$command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);

$started = microtime(true);
$result = Lisun_Manual_Glossary::run_process_with_capture($command, dirname(__DIR__), null, 20);
$elapsed = microtime(true) - $started;

proc_check(!empty($result['spawned']), 'proc_open child starts');
proc_check(empty($result['timed_out']), 'large bidirectional output does not time out');
proc_check((int) $result['exit_code'] === 7, 'child exit code is preserved', 'got ' . var_export($result['exit_code'], true));
proc_check(strlen($result['stdout']) >= 200000 && strpos($result['stdout'], 'BEGIN_OUT') === 0
    && strpos($result['stdout'], 'END_OUT') !== false, 'large stdout fully captured');
proc_check(strlen($result['stderr']) >= 200000 && strpos($result['stderr'], 'BEGIN_ERR') === 0
    && strpos($result['stderr'], 'END_ERR') !== false, 'large stderr fully captured');
proc_check($elapsed < 15, 'bidirectional capture returns promptly', 'elapsed=' . round($elapsed, 2));

// A sleeping child must be terminated and the helper must return quickly with
// an explicit timeout result rather than waiting for the child's own sleep.
$code = "fwrite(STDOUT, 'STARTED' . chr(10)); fwrite(STDERR, 'ERR_STARTED' . chr(10)); usleep(8000000);";
$command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
$started = microtime(true);
$timeout = Lisun_Manual_Glossary::run_process_with_capture($command, dirname(__DIR__), null, 2.0);
$elapsed = microtime(true) - $started;

proc_check(!empty($timeout['timed_out']), 'sleeping child triggers timeout');
proc_check((int) $timeout['exit_code'] === 124, 'timeout has explicit exit code 124');
proc_check($elapsed < 5, 'timed-out child is reaped promptly', 'elapsed=' . round($elapsed, 2));
proc_check(strpos($timeout['stdout'], 'STARTED') !== false, 'partial stdout is kept on timeout');
proc_check(strpos($timeout['stderr'], 'ERR_STARTED') !== false, 'partial stderr is kept on timeout');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

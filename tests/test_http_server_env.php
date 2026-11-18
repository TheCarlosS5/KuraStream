<?php
/**
 * Test environment variable merging and subprocess inheritance for the test HTTP server helper.
 * Verifies that on Windows, case-insensitive overrides (e.g. 'PATH' overriding inherited 'Path'
 * or 'path') replace existing keys without creating duplicate keys with different casing in proc_open,
 * while on Linux case sensitivity is preserved.
 */

require_once __DIR__ . '/helpers/http_server.php';

echo "Running HTTP server environment merging tests...\n";

// 1. In-memory unit assertions for kura_merge_env
if (PHP_OS_FAMILY === 'Windows') {
    $merged = kura_merge_env(
        ['Path' => 'C:\\OldPath', 'SystemRoot' => 'C:\\Windows', 'FOO' => 'bar'],
        ['PATH' => 'C:\\NewPath', 'foo' => 'baz']
    );
    assert($merged['PATH'] === 'C:\\NewPath', 'PATH override replaces Path on Windows');
    assert(!isset($merged['Path']), 'Old Path casing must be removed on Windows');
    assert($merged['foo'] === 'baz', 'foo override replaces FOO on Windows');
    assert(!isset($merged['FOO']), 'Old FOO casing must be removed on Windows');

    $pathKeys = array_values(array_filter(array_keys($merged), fn($k) => strcasecmp($k, 'PATH') === 0));
    assert(count($pathKeys) === 1 && $pathKeys[0] === 'PATH', 'Exactly one PATH key exists with requested casing');
} else {
    $merged = kura_merge_env(
        ['Path' => '/old', 'PATH' => '/existing'],
        ['PATH' => '/new']
    );
    assert($merged['Path'] === '/old', 'Path preserved on Linux (case sensitive)');
    assert($merged['PATH'] === '/new', 'PATH updated on Linux');
}
echo "✓ In-memory kura_merge_env semantics OK\n";

// 2. Subprocess regression: proc_open with kura_merge_env and kura_php_command
// Test an explicit mixed-case inheritance: e.g. base has 'Path' and 'CUSTOM_VAR', override has 'PATH' and 'custom_var'.
$expectedPath = (getenv('SystemRoot') ?: (PHP_OS_FAMILY === 'Windows' ? 'C:\\Windows' : '/usr')) . (PHP_OS_FAMILY === 'Windows' ? '\\System32' : '/bin');

$baseEnv = [
    'Path' => (PHP_OS_FAMILY === 'Windows' ? 'C:\\OriginalNonExistentPath' : '/orig_nonexistent'),
    'CUSTOM_VAR' => 'initial_value',
];
if (PHP_OS_FAMILY === 'Windows') {
    foreach (['SystemRoot', 'WINDIR', 'ComSpec', 'SYSTEMDRIVE'] as $req) {
        $v = getenv($req);
        if ($v !== false) {
            $baseEnv[$req] = $v;
        }
    }
}

$overrides = [
    'PATH' => $expectedPath,
    'custom_var' => 'overridden_value',
];

$procEnv = kura_merge_env($baseEnv, $overrides);

// Subprocess prints JSON with its getenv inspection
$childScript = 'echo json_encode(['
    . '"path_val" => getenv("PATH"),'
    . '"custom_val" => getenv("custom_var"),'
    . '"path_keys" => array_values(array_filter(array_keys(getenv()), fn($k) => strcasecmp($k, "PATH") === 0)),'
    . '"custom_keys" => array_values(array_filter(array_keys(getenv()), fn($k) => strcasecmp($k, "custom_var") === 0)),'
    . ']);';

$cmd = kura_php_command(['-r', $childScript]);
$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $procEnv);
assert(is_resource($proc), 'Could not start child PHP subprocess');

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($proc);

assert($exitCode === 0, "Child process failed with exit code $exitCode: $stderr");
$data = json_decode($stdout, true);
assert(is_array($data), "Child process output must be valid JSON: $stdout");

assert($data['path_val'] === $expectedPath, "Child getenv('PATH') must match override: expected '$expectedPath', got '{$data['path_val']}'");

if (PHP_OS_FAMILY === 'Windows') {
    assert(count($data['path_keys']) === 1, "Must have exactly 1 PATH key on Windows (no duplicate Path/PATH), got: " . json_encode($data['path_keys']));
    assert($data['path_keys'][0] === 'PATH', "PATH key must preserve requested casing, got: " . json_encode($data['path_keys']));
    assert(count($data['custom_keys']) === 1, "Must have exactly 1 custom_var key on Windows, got: " . json_encode($data['custom_keys']));
    assert($data['custom_val'] === 'overridden_value', "custom_var must match override");
}
echo "✓ Subprocess mixed-case Path override and duplicate key elimination OK\n";

// 3. Server integration: kura_start_server with PATH override
[$server, $port] = kura_start_server(['PATH' => $expectedPath]);
try {
    assert(is_resource($server), 'kura_start_server returned resource');
    assert($port > 0, 'kura_start_server returned valid port');
} finally {
    kura_stop_server($server);
}
echo "✓ kura_start_server with PATH override OK\n";

echo "All HTTP server environment merging tests passed.\n";

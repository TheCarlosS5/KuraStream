<?php
/** The production smoke verifier must fail even when PHP compiles out assert(). */
require_once __DIR__ . '/helpers/http_server.php';

$base = sys_get_temp_dir() . '/kura_smoke_contract_' . bin2hex(random_bytes(6));
$work = $base . '/smoke';
$library = $base . '/library';
mkdir($work, 0755, true);
mkdir($library . '/Prepared/owned/media', 0755, true);
file_put_contents($work . '/.smoke_marker', '');
file_put_contents($library . '/Prepared/owned/media/main.mp4', 'owned-main');
file_put_contents($library . '/Prepared/owned/media/alternate.mp4', 'owned-alternate');
file_put_contents($work . '/state.json', json_encode([
    'package_id' => 'owned', 'episode_id' => 'owned_S1_E1',
    'viewer_token' => 'owned-fake-viewer', 'kids_token' => 'owned-fake-kids',
    'video_path' => 'media/main.mp4', 'variant_path' => 'media/alternate.mp4',
]));
$router = $base . '/broken_stack.php';
file_put_contents($router, '<?php http_response_code(500); echo "owned broken stack";');
$server = null;
try {
    $env = kura_merge_env(getenv(), [
        'KURA_PRODUCTION_SMOKE' => '1', 'DB_NAME' => 'kura_smoke_contract_test',
        'JWT_SECRET' => 'kura_owned_smoke_contract_jwt_key_20261116',
        'KURA_APP_DIR' => dirname(__DIR__), 'MEDIA_LIBRARY_PATH' => $library,
    ]);
    [$server, $port] = kura_start_server($env, $router);
    [$controlStatus] = kura_http($port, 'GET', '/api/health');
    if ($controlStatus !== 500) throw new RuntimeException('Broken-stack positive control did not return HTTP 500');
    $command = kura_php_command([
        '-d', 'zend.assertions=-1', __DIR__ . '/fixtures/prepared_deploy_smoke.php',
        '--check', '--work-dir', $work, '--library-dir', $library,
        '--nginx-url', 'http://127.0.0.1:' . $port,
    ]);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
    if (!is_resource($process)) throw new RuntimeException('Could not start smoke verifier');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode === 0 || !str_contains($stderr, 'Health check failed: HTTP 500')) {
        throw new RuntimeException('Smoke accepted a broken stack with assertions disabled: ' . $stdout . $stderr);
    }
    echo "Production smoke rejects broken HTTP with zend.assertions=-1.\n";
} finally {
    if ($server !== null) kura_stop_server($server);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($base);
}

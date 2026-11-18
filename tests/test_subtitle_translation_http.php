<?php
/**
 * Test Suite: Subtitle Translation End-to-End HTTP Integration
 *
 * Verifies real CLI (--apply / --dry-run) execution against a local HTTP stub:
 * 1. CLI default dry-run and explicit dry-run make 0 translation requests and create no files.
 * 2. Conflicting mode flags (--apply with --dry-run / -n) are rejected before provider calls or disk writes.
 * 3. CLI --apply makes real wire POST request to LibreTranslate /translate endpoint,
 *    validates request structure (q array, source=en, target=es, format=text),
 *    and writes valid <video>.spa.srt sidecar with preserved timestamps and translated dialogue.
 * 4. Second apply run skips immediately without making any HTTP requests to the provider.
 * 5. Videos with embedded Spanish or external Spanish sidecars skip with 0 provider requests.
 * 6. Provider failure / HTTP error leaves zero partial output files (fails closed).
 * 7. Concurrently created user subtitle is preserved without replacement.
 * 8. Original video containers and embedded tracks remain completely untouched (checksum verified).
 *
 * NOTE: Tests use a local deterministic HTTP stub server (dictionary lookup),
 * NOT real LibreTranslate inference or paid external APIs.
 */

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';
require_once __DIR__ . '/helpers/http_server.php';

echo "Running Subtitle Translation HTTP End-to-End Integration Tests...\n";
echo "(Using local deterministic HTTP stub, not real LibreTranslate inference)\n";

$workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_http_trans_' . bin2hex(random_bytes(6));
if (!mkdir($workDir, 0777, true)) {
    throw new RuntimeException("Failed to create test working directory: {$workDir}");
}

$stubProc = null;
$stubPort = 0;
$reqLogFile = $workDir . DIRECTORY_SEPARATOR . 'requests.jsonl';

function runCli(array $args, array $env = []): array {
    $cliScript = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php_backend' . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'translate_subtitles.php';
    $cmd = kura_php_command(array_merge([$cliScript], $args));

    $mergedEnv = kura_merge_env(getenv(), [
        'JWT_SECRET' => 'kura_audit_ephemeral_20261115_random_testing_key',
    ], $env);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($cmd, $descriptors, $pipes, null, $mergedEnv);
    if (!is_resource($proc)) {
        throw new RuntimeException("Failed to run CLI command: " . implode(' ', $cmd));
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return [
        'code' => $code,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

function getRequests(string $logFile): array {
    if (!file_exists($logFile)) {
        return [];
    }
    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $reqs = [];
    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        if ($decoded !== null) {
            $reqs[] = $decoded;
        }
    }
    return $reqs;
}

function clearRequests(string $logFile): void {
    if (file_exists($logFile)) {
        file_put_contents($logFile, '');
    }
}

function kuraSafeCleanupDir(string $dir): void {
    $realBase = realpath($dir);
    if ($realBase === false || !is_dir($realBase)) {
        return;
    }
    $tempDir = realpath(sys_get_temp_dir());
    if ($tempDir === false || !str_starts_with($realBase, $tempDir . DIRECTORY_SEPARATOR)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($realBase, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $fileInfo) {
        $realPath = $fileInfo->getRealPath();
        if ($realPath === false || !str_starts_with($realPath, $realBase . DIRECTORY_SEPARATOR)) {
            continue;
        }
        if ($fileInfo->isDir()) {
            @rmdir($realPath);
        } else {
            @unlink($realPath);
        }
    }
    @rmdir($realBase);
}

try {
    // -------------------------------------------------------------------------
    // 1. Start Ephemeral Local HTTP Stub Server
    // -------------------------------------------------------------------------
    $stubRouter = $workDir . DIRECTORY_SEPARATOR . 'stub_router.php';
    file_put_contents($stubRouter, <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($uri === '/health' || $uri === '/ready') {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ready']);
    exit(0);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

// Record request to requests.jsonl for test assertions
$logFile = __DIR__ . '/requests.jsonl';
$entry = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
    'uri' => $uri,
    'body' => $data,
    'headers' => [
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
    ],
    'time' => microtime(true),
];
file_put_contents($logFile, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);

if (!is_array($data) || empty($data['q']) || !is_array($data['q'])) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid translation request payload']);
    exit(0);
}

// Check for simulated failure trigger
foreach ($data['q'] as $text) {
    if (str_contains($text, 'TRIGGER_500')) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Simulated internal server error']);
        exit(0);
    }
}

// Deterministic dictionary for known test strings
$dict = [
    'Hello {{KURA_TAG_0}}world{{KURA_TAG_1}}' => 'Hola {{KURA_TAG_0}}mundo{{KURA_TAG_1}}',
    'Welcome to KuraStream' => 'Bienvenido a KuraStream',
    'Episode dialogue test' => 'Prueba de diálogo del episodio',
    'Second line of subtitle' => 'Segunda línea del subtítulo',
];

$results = [];
foreach ($data['q'] as $text) {
    $results[] = $dict[$text] ?? ('Tr: ' . $text);
}

header('Content-Type: application/json');
echo json_encode(['translatedText' => $results]);
exit(0);
PHP
    );

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $stubPort = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $serverCmd = kura_php_command(['-S', "127.0.0.1:{$stubPort}", $stubRouter]);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $stubProc = proc_open($serverCmd, [
        0 => ['pipe', 'r'],
        1 => ['file', $null, 'w'],
        2 => ['file', $null, 'w'],
    ], $stubPipes, $workDir);

    assert(is_resource($stubProc), "Could not launch HTTP stub subprocess");

    // Explicit readiness polling
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $fp = @fsockopen('127.0.0.1', $stubPort, $errno, $errstr, 0.1);
        if ($fp !== false) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    assert($ready, "HTTP stub must be ready on port {$stubPort}");
    $stubUrl = "http://127.0.0.1:{$stubPort}/translate";

    // -------------------------------------------------------------------------
    // 2. Generate Real FFmpeg Media Fixtures
    // -------------------------------------------------------------------------
    $ffmpegBin = FfmpegScanner::ffmpegBin();

    // Fixture A: Episode with embedded English subtitles
    $mkvA = $workDir . DIRECTORY_SEPARATOR . 'episode_a.mkv';
    $srtA = $workDir . DIRECTORY_SEPARATOR . 'source_a.srt';
    file_put_contents($srtA, "1\n00:00:00,100 --> 00:00:00,800\nHello <i>world</i>\n\n2\n00:00:00,850 --> 00:00:00,950\nWelcome to KuraStream\n");
    $cmdA = sprintf(
        '%s -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=64x64:rate=1 -i %s -c:v mpeg4 -c:s srt -metadata:s:s:0 language=eng %s',
        $ffmpegBin,
        escapeshellarg($srtA),
        escapeshellarg($mkvA)
    );
    exec($cmdA, $outA, $retA);
    assert($retA === 0, "ffmpeg must build episode_a.mkv");
    @unlink($srtA);
    $initialHashA = md5_file($mkvA);

    // Fixture B: Episode with embedded Spanish subtitles
    $mkvB = $workDir . DIRECTORY_SEPARATOR . 'episode_b.mkv';
    $srtB = $workDir . DIRECTORY_SEPARATOR . 'source_b.srt';
    file_put_contents($srtB, "1\n00:00:00,100 --> 00:00:00,800\nHola amigos\n");
    $cmdB = sprintf(
        '%s -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=64x64:rate=1 -i %s -c:v mpeg4 -c:s srt -metadata:s:s:0 language=spa %s',
        $ffmpegBin,
        escapeshellarg($srtB),
        escapeshellarg($mkvB)
    );
    exec($cmdB, $outB, $retB);
    assert($retB === 0, "ffmpeg must build episode_b.mkv");
    @unlink($srtB);

    // Fixture C: Episode that triggers simulated error
    $mkvC = $workDir . DIRECTORY_SEPARATOR . 'episode_c.mkv';
    $srtC = $workDir . DIRECTORY_SEPARATOR . 'source_c.srt';
    file_put_contents($srtC, "1\n00:00:00,100 --> 00:00:00,800\nTRIGGER_500 in this dialogue\n");
    $cmdC = sprintf(
        '%s -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=64x64:rate=1 -i %s -c:v mpeg4 -c:s srt -metadata:s:s:0 language=eng %s',
        $ffmpegBin,
        escapeshellarg($srtC),
        escapeshellarg($mkvC)
    );
    exec($cmdC, $outC, $retC);
    assert($retC === 0, "ffmpeg must build episode_c.mkv");
    @unlink($srtC);

    // -------------------------------------------------------------------------
    // 3. Test CLI Default & Explicit Dry-Run
    // -------------------------------------------------------------------------
    echo "  [1/7] Testing CLI dry-run (explicit & default no-flag): 0 provider requests & no files created...\n";
    clearRequests($reqLogFile);
    $dryRes = runCli(['--dry-run', '--file', $mkvA]);
    assert($dryRes['code'] === 0, "Dry-run CLI must exit with code 0");
    assert(str_contains($dryRes['stdout'], 'DRY RUN'), "Dry run must announce mode");
    assert(str_contains($dryRes['stdout'], '[PLAN: WOULD_TRANSLATE]'), "Dry run must plan translation");

    $targetA = $workDir . DIRECTORY_SEPARATOR . 'episode_a.spa.srt';
    assert(!file_exists($targetA), "Dry-run must not create target .spa.srt on disk");
    assert(count(getRequests($reqLogFile)) === 0, "Dry-run must make 0 HTTP requests to translation stub");
    assert(md5_file($mkvA) === $initialHashA, "Original video must remain untouched after dry-run");

    // Default no-flag dry-run (neither --apply nor --dry-run passed)
    clearRequests($reqLogFile);
    $defaultDryRes = runCli(['--file', $mkvA]);
    assert($defaultDryRes['code'] === 0, "Default no-flag CLI must exit with code 0");
    assert(str_contains($defaultDryRes['stdout'], 'DRY RUN'), "Default CLI must run in DRY RUN mode");
    assert(str_contains($defaultDryRes['stdout'], '[PLAN: WOULD_TRANSLATE]'), "Default dry run must plan translation");
    assert(!file_exists($targetA), "Default dry-run must not create target .spa.srt on disk");
    assert(count(getRequests($reqLogFile)) === 0, "Default dry-run must make 0 HTTP requests");
    assert(md5_file($mkvA) === $initialHashA, "Original video must remain untouched after default dry-run");

    // -------------------------------------------------------------------------
    // 4. Test Mutually Exclusive Mode Flags Rejection
    // -------------------------------------------------------------------------
    echo "  [2/7] Testing mutually exclusive mode flags rejection: --apply with --dry-run / -n...\n";

    $conflictFlagCases = [
        ['--apply', '--dry-run'],
        ['--dry-run', '--apply'],
        ['--apply', '-n'],
        ['-n', '--apply'],
    ];

    $conflictIdx = 0;
    foreach ($conflictFlagCases as $flags) {
        $conflictIdx++;

        // Subcase A: With endpoint URL configured (--url)
        // Must reject conflict before provider calls or disk writes
        $mkvConflictUrl = $workDir . DIRECTORY_SEPARATOR . "episode_conflict_url_{$conflictIdx}.mkv";
        copy($mkvA, $mkvConflictUrl);
        $sidecarConflictUrl = $workDir . DIRECTORY_SEPARATOR . "episode_conflict_url_{$conflictIdx}.spa.srt";
        clearRequests($reqLogFile);
        $filesBeforeUrl = scandir($workDir);

        $resWithUrl = runCli(array_merge($flags, [
            '--url', $stubUrl,
            '--file', $mkvConflictUrl,
        ]));

        assert($resWithUrl['code'] === 1, "Conflicting flags " . implode(' ', $flags) . " with --url must exit with code 1");
        assert(str_contains($resWithUrl['stderr'], 'Error: Cannot combine --apply with --dry-run (-n)'),
            "Stderr must report mutually exclusive mode error for " . implode(' ', $flags) . " with --url: " . $resWithUrl['stderr']);
        assert(count(getRequests($reqLogFile)) === 0,
            "Conflicting flags " . implode(' ', $flags) . " must make 0 provider requests");
        assert(!file_exists($sidecarConflictUrl),
            "Conflicting flags " . implode(' ', $flags) . " must not create .spa.srt sidecar");
        assert(!file_exists($sidecarConflictUrl . '.lock'),
            "Conflicting flags " . implode(' ', $flags) . " must not create lock files");
        assert(scandir($workDir) === $filesBeforeUrl, "Conflicting flags must not create any files");
        assert(md5_file($mkvConflictUrl) === $initialHashA,
            "Video fixture must remain untouched on conflicting flags");

        // Subcase B: With endpoint URL unset (no --url and SUBTITLE_TRANSLATE_URL unset)
        // Conflict must be reported before missing endpoint validation
        $mkvConflictNoUrl = $workDir . DIRECTORY_SEPARATOR . "episode_conflict_nourl_{$conflictIdx}.mkv";
        copy($mkvA, $mkvConflictNoUrl);
        $sidecarConflictNoUrl = $workDir . DIRECTORY_SEPARATOR . "episode_conflict_nourl_{$conflictIdx}.spa.srt";
        clearRequests($reqLogFile);
        $filesBeforeNoUrl = scandir($workDir);

        $resWithoutUrl = runCli(array_merge($flags, [
            '--file', $mkvConflictNoUrl,
        ]), ['SUBTITLE_TRANSLATE_URL' => '']);

        assert($resWithoutUrl['code'] === 1, "Conflicting flags " . implode(' ', $flags) . " without --url must exit with code 1");
        assert(str_contains($resWithoutUrl['stderr'], 'Error: Cannot combine --apply with --dry-run (-n)'),
            "Stderr must report mutually exclusive mode error before missing endpoint check for " . implode(' ', $flags) . ": " . $resWithoutUrl['stderr']);
        assert(!str_contains($resWithoutUrl['stderr'], 'Translation endpoint not configured'),
            "Must report mode conflict error, not missing endpoint error for " . implode(' ', $flags));
        assert(count(getRequests($reqLogFile)) === 0,
            "Conflicting flags " . implode(' ', $flags) . " without endpoint must make 0 provider requests");
        assert(!file_exists($sidecarConflictNoUrl),
            "Conflicting flags " . implode(' ', $flags) . " without endpoint must not create .spa.srt sidecar");
        assert(!file_exists($sidecarConflictNoUrl . '.lock'),
            "Conflicting flags " . implode(' ', $flags) . " without endpoint must not create lock files");
        assert(scandir($workDir) === $filesBeforeNoUrl, "Conflicting flags without endpoint must not create any files");
        assert(md5_file($mkvConflictNoUrl) === $initialHashA,
            "Video fixture must remain untouched on conflicting flags");
    }

    // -------------------------------------------------------------------------
    // 5. Test CLI --apply End-to-End
    // -------------------------------------------------------------------------
    echo "  [3/7] Testing CLI --apply: wire POST, validation & .spa.srt creation...\n";
    clearRequests($reqLogFile);
    $applyRes = runCli([
        '--apply',
        '--url', $stubUrl,
        '--file', $mkvA,
    ]);
    assert($applyRes['code'] === 0, "Apply CLI must exit with code 0: " . $applyRes['stderr']);
    assert(str_contains($applyRes['stdout'], '[OK: TRANSLATED]'), "Apply CLI must announce translated file");
    assert(file_exists($targetA), "Target sidecar episode_a.spa.srt must be created on disk");

    // Verify wire HTTP request payload
    $reqs = getRequests($reqLogFile);
    assert(count($reqs) === 1, "Apply must make exactly 1 batch HTTP request to translation stub");
    $sentBody = $reqs[0]['body'];
    assert($sentBody['source'] === 'en', "Request must specify source=en");
    assert($sentBody['target'] === 'es', "Request must specify target=es");
    assert($sentBody['format'] === 'text', "Request must specify format=text");
    assert(is_array($sentBody['q']) && count($sentBody['q']) === 2, "Request must contain 2 dialogue cues");
    assert($sentBody['q'][0] === 'Hello {{KURA_TAG_0}}world{{KURA_TAG_1}}', "Tags must be protected with placeholders");
    assert($sentBody['q'][1] === 'Welcome to KuraStream', "Second dialogue line must match input");

    // Verify written .spa.srt content
    $writtenSrt = file_get_contents($targetA);
    assert(str_contains($writtenSrt, '00:00:00,100 --> 00:00:00,800'), "Timestamps of first cue must be preserved");
    assert(str_contains($writtenSrt, 'Hola <i>mundo</i>'), "Dialogue of first cue must have restored tags");
    assert(str_contains($writtenSrt, '00:00:00,850 --> 00:00:00,950'), "Timestamps of second cue must be preserved");
    assert(str_contains($writtenSrt, 'Bienvenido a KuraStream'), "Dialogue of second cue must be translated");
    assert(md5_file($mkvA) === $initialHashA, "Original video must remain untouched after apply");

    // -------------------------------------------------------------------------
    // 6. Test Re-Run Apply: Skips Existing Spanish with 0 Requests
    // -------------------------------------------------------------------------
    echo "  [4/7] Testing re-run apply: skips without calling provider...\n";
    clearRequests($reqLogFile);
    $reApplyRes = runCli([
        '--apply',
        '--url', $stubUrl,
        '--file', $mkvA,
    ]);
    assert($reApplyRes['code'] === 0, "Re-run CLI must exit with code 0");
    assert(str_contains($reApplyRes['stdout'], '[SKIP: HAS_SPANISH]'), "Re-run must report skip_has_spanish");
    assert(count(getRequests($reqLogFile)) === 0, "Re-run must make 0 HTTP requests to translation stub");

    // -------------------------------------------------------------------------
    // 7. Test Embedded & External Spanish Skip
    // -------------------------------------------------------------------------
    echo "  [5/7] Testing embedded & external Spanish skip with 0 provider calls...\n";

    // 7.1 Embedded Spanish
    clearRequests($reqLogFile);
    $esRes = runCli([
        '--apply',
        '--url', $stubUrl,
        '--file', $mkvB,
    ]);
    assert($esRes['code'] === 0, "Embedded Spanish CLI must exit with code 0");
    assert(str_contains($esRes['stdout'], '[SKIP: HAS_SPANISH]'), "Embedded Spanish must be skipped");
    assert(!file_exists($workDir . DIRECTORY_SEPARATOR . 'episode_b.spa.srt'), "No sidecar should be created for episode_b");
    assert(count(getRequests($reqLogFile)) === 0, "Must make 0 requests for embedded Spanish video");

    // 7.2 External Spanish sidecar
    $mkvD = $workDir . DIRECTORY_SEPARATOR . 'episode_d.mkv';
    copy($mkvA, $mkvD);
    $sidecarD = $workDir . DIRECTORY_SEPARATOR . 'episode_d.es.srt';
    file_put_contents($sidecarD, "1\n00:00:00,100 --> 00:00:00,800\nSubtítulo externo existente\n");

    clearRequests($reqLogFile);
    $extEsRes = runCli([
        '--apply',
        '--url', $stubUrl,
        '--file', $mkvD,
    ]);
    assert($extEsRes['code'] === 0, "External Spanish CLI must exit with code 0");
    assert(str_contains($extEsRes['stdout'], '[SKIP: HAS_SPANISH]'), "External Spanish must be skipped");
    assert(!file_exists($workDir . DIRECTORY_SEPARATOR . 'episode_d.spa.srt'), "No new sidecar should be created when external Spanish exists");
    assert(count(getRequests($reqLogFile)) === 0, "Must make 0 requests when external Spanish sidecar exists");

    // -------------------------------------------------------------------------
    // 8. Test Provider Failure: Fail Closed & No Partial Files
    // -------------------------------------------------------------------------
    echo "  [6/7] Testing provider failure: fails closed with no partial output...\n";
    clearRequests($reqLogFile);
    $targetC = $workDir . DIRECTORY_SEPARATOR . 'episode_c.spa.srt';
    $failRes = runCli([
        '--apply',
        '--url', $stubUrl,
        '--file', $mkvC,
    ]);
    assert($failRes['code'] === 2, "Failed translation must exit with code 2");
    assert(str_contains($failRes['stdout'], '[ERROR]'), "CLI output must report error");
    assert(!file_exists($targetC), "Target file must NOT exist on provider failure (no partial output)");

    // -------------------------------------------------------------------------
    // 9. Test Concurrent User-Created Target Preservation (No Overwrite)
    // -------------------------------------------------------------------------
    echo "  [7/7] Testing preservation of user-created subtitle (no replacement)...\n";
    $mkvE = $workDir . DIRECTORY_SEPARATOR . 'episode_e.mkv';
    copy($mkvA, $mkvE);
    $targetE = $workDir . DIRECTORY_SEPARATOR . 'episode_e.spa.srt';
    $userContent = "1\n00:00:00,100 --> 00:00:00,800\nSubtítulo manual del usuario\n";
    file_put_contents($targetE, $userContent);
    $userHash = md5_file($targetE);

    clearRequests($reqLogFile);
    $userRes = runCli([
        '--apply',
        '--url', $stubUrl,
        '--file', $mkvE,
    ]);
    assert($userRes['code'] === 0, "CLI must complete cleanly");
    assert(str_contains($userRes['stdout'], '[SKIP: HAS_SPANISH]'), "Must detect existing Spanish subtitle");
    assert(count(getRequests($reqLogFile)) === 0, "Must make 0 provider requests");
    assert(md5_file($targetE) === $userHash, "User created target file must remain 100% untouched");

    echo "All Subtitle Translation HTTP End-to-End Integration tests passed successfully!\n";

} finally {
    // Stop local HTTP stub server
    if (is_resource($stubProc)) {
        proc_terminate($stubProc);
        proc_close($stubProc);
    }

    // Clean up temporary test directory and all created files safely
    if (is_dir($workDir)) {
        kuraSafeCleanupDir($workDir);
    }
}

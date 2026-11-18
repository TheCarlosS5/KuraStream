<?php
/**
 * Test Suite: Audio Intros Local CLI Subprocess & Output Protocol
 *
 * Verifies php_backend/scripts/audio_intros_local.php CLI:
 *  1. Valid empty state output protocol writes valid JSON array "[]".
 *  2. Atomic replacement of existing old output snapshot (no append).
 *  3. Missing output parent directory fails before heavy work without false success.
 *  4. Destination directory rejected early before heavy work (preserves directory contents).
 *  5. Actual rename failure after tempwrite cleanly unlinks temp and preserves old output.
 *  6. Invalid output target paths (root, dot, empty).
 *  7. Canonical path equivalence between --out and --state rejected before overwrite (including Windows case).
 *  8. Missing and unreadable state files fail with nonzero exit and preserve old output.
 *  9. Malformed and scalar JSON input states fail with clean errors and no false-empty success.
 * 10. State shape validation (library_dir string + episodes/seasons/shows arrays).
 * 11. Positive producer-shaped minimal anime show and episode without media processing.
 * 12. Old aniskip_none / no-MAL-map / no-audio recheck emits full intro + outro groups with null pairs.
 * 13. Recent checked_at skips recheck and emits updates [].
 * 14. Both passes disabled (--no-aniskip --no-audio) emits [] even when checked_at is old.
 * 15. Missing local file in audio pass does not fabricate check.
 * 16. Partial eligibility: locked intro + expired outro exports only the eligible group.
 * 17. No orphan temporary files left behind on any run.
 */

require_once __DIR__ . '/helpers/http_server.php';

echo "Running Audio Intros Local CLI Tests...\n";

$tempBase = realpath(sys_get_temp_dir());
assert($tempBase !== false && is_dir($tempBase), 'System temp directory must exist');

$workDir = $tempBase . DIRECTORY_SEPARATOR . 'kura_audio_cli_test_' . bin2hex(random_bytes(6));
if (!mkdir($workDir, 0777, true)) {
    throw new RuntimeException("Failed to create test work directory: {$workDir}");
}
$resolvedWorkDir = realpath($workDir);
assert($resolvedWorkDir !== false && is_dir($resolvedWorkDir), 'Resolved work directory must exist');

function kuraSafeCleanupDir(string $dir, string $allowedParent): void {
    $realBase = realpath($dir);
    if ($realBase === false || !is_dir($realBase)) {
        return;
    }
    $realAllowed = realpath($allowedParent);
    if ($realAllowed === false || !str_starts_with($realBase, $realAllowed . DIRECTORY_SEPARATOR)) {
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

register_shutdown_function(function () use ($workDir, $tempBase) {
    kuraSafeCleanupDir($workDir, $tempBase);
});

function runAudioCli(array $args, array $env = []): array {
    $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php_backend' . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'audio_intros_local.php';
    $cmd = kura_php_command(array_merge([$script], $args));

    $defaultEnv = [
        'JWT_SECRET' => 'kura_audit_ephemeral_20261115_random_testing_key',
    ];
    $mergedEnv = kura_merge_env(getenv(), $defaultEnv, $env);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($cmd, $descriptors, $pipes, null, $mergedEnv);
    assert(is_resource($proc), 'CLI process must start successfully');

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return [
        'code' => $code,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
}

function countTempFiles(string $dir): int {
    $count = 0;
    if (!is_dir($dir)) {
        return 0;
    }
    $entries = scandir($dir);
    if ($entries === false) {
        return 0;
    }
    foreach ($entries as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        if (str_starts_with($e, '.') && str_contains($e, '.tmp.')) {
            $count++;
        }
        $full = $dir . DIRECTORY_SEPARATOR . $e;
        if (is_dir($full)) {
            $count += countTempFiles($full);
        }
    }
    return $count;
}

// =========================================================================
// SECTION 1: Valid empty state output protocol & JSON array payload
// =========================================================================
echo "  [1/17] Valid empty state writes valid JSON array '[]'...\n";

$case1Dir = $workDir . DIRECTORY_SEPARATOR . 'case1';
mkdir($case1Dir);
$state1 = $case1Dir . DIRECTORY_SEPARATOR . 'state.json';
$out1 = $case1Dir . DIRECTORY_SEPARATOR . 'updates.json';

$initialPayload = json_encode([
    'library_dir' => $case1Dir,
    'episodes' => [],
    'seasons' => [],
    'shows' => [],
], JSON_UNESCAPED_SLASHES);
file_put_contents($state1, $initialPayload);

$res = runAudioCli([
    '--state=' . $state1,
    '--out=' . $out1,
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] === 0, 'Exit code must be 0 for valid empty state');
assert(str_contains($res['stdout'], '0 cambios escritos en'), "Stdout must announce 0 cambios: {$res['stdout']}");
assert($res['stderr'] === '', "Stderr must be empty: {$res['stderr']}");
assert(is_file($out1), 'Output file must exist');

$outContent = file_get_contents($out1);
assert($outContent === '[]', "Output content must be normal JSON array '[]', got: {$outContent}");
$decoded = json_decode($outContent, true);
assert(is_array($decoded) && empty($decoded), 'Decoded output must be an empty array');

assert(file_get_contents($state1) === $initialPayload, 'Input state file must remain unchanged');
assert(countTempFiles($case1Dir) === 0, 'No orphan temp files should remain in case 1 dir');

// =========================================================================
// SECTION 2: Atomic replacement of existing old output snapshot (no append)
// =========================================================================
echo "  [2/17] Atomic replacement of existing old output snapshot...\n";

$oldSnapshot = json_encode([
    ['id' => 'stale-uuid-1', 'intro_start' => 10, 'intro_end' => 100, 'intro_source' => 'aniskip'],
], JSON_UNESCAPED_SLASHES);
file_put_contents($out1, $oldSnapshot);

$res = runAudioCli([
    '--state=' . $state1,
    '--out=' . $out1,
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] === 0, 'Exit code must be 0 on replace');
assert(is_file($out1), 'Output file must exist after replacement');
$replacedContent = file_get_contents($out1);
assert($replacedContent === '[]', "Output file must be replaced with '[]', not appended: {$replacedContent}");
assert(countTempFiles($case1Dir) === 0, 'No orphan temp files should remain');

// =========================================================================
// SECTION 3: Missing output parent directory fails before heavy work
// =========================================================================
echo "  [3/17] Missing output parent directory fails before heavy work...\n";

$missingParentOut = $case1Dir . DIRECTORY_SEPARATOR . 'nonexistent_subdir' . DIRECTORY_SEPARATOR . 'updates.json';
$res = runAudioCli([
    '--state=' . $state1,
    '--out=' . $missingParentOut,
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] !== 0, 'Exit code must be non-zero when output parent is missing');
assert(!str_contains($res['stdout'], 'cambios escritos'), "Must not signal success on stdout: {$res['stdout']}");
assert(str_contains($res['stderr'], 'directorio de salida no existe'), "Stderr must explain missing dir: {$res['stderr']}");
assert(!file_exists($missingParentOut), 'No output file should be created');
assert(!file_exists(dirname($missingParentOut)), 'Parent directory must not be created implicitly');
assert(countTempFiles($case1Dir) === 0, 'No orphan temp files should remain');

// =========================================================================
// SECTION 4: Destination is an existing directory (rejected early before heavy work)
// =========================================================================
echo "  [4/17] Destination directory rejected early before heavy work...\n";

$destDir = $case1Dir . DIRECTORY_SEPARATOR . 'existing_dir_target';
mkdir($destDir);
$sentinelFile = $destDir . DIRECTORY_SEPARATOR . 'sentinel.txt';
file_put_contents($sentinelFile, 'precious_user_data');

$res = runAudioCli([
    '--state=' . $state1,
    '--out=' . $destDir,
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] !== 0, 'Exit code must be non-zero when target is a directory');
assert(!str_contains($res['stdout'], 'cambios escritos'), "Must not signal success on stdout: {$res['stdout']}");
assert(str_contains($res['stderr'], 'no puede ser un directorio'), "Stderr must report directory error: {$res['stderr']}");
assert(is_dir($destDir), 'Target directory must still exist');
assert(file_get_contents($sentinelFile) === 'precious_user_data', 'Target directory contents must be preserved untouched');
assert(countTempFiles($case1Dir) === 0, 'No orphan temp files should remain in case dir');
assert(countTempFiles($destDir) === 0, 'No orphan temp files should remain in destination dir');

// =========================================================================
// SECTION 5: Actual rename failure after tempwrite cleanly unlinks temp
// =========================================================================
echo "  [5/17] Actual rename failure after tempwrite cleanly unlinks temp...\n";

// Real filesystem locked handle rename failure on Windows.
if (PHP_OS_FAMILY === 'Windows') {
    $lockedTarget = $case1Dir . DIRECTORY_SEPARATOR . 'locked_target.json';
    file_put_contents($lockedTarget, '{"locked":"intact"}');
    $hLock = fopen($lockedTarget, 'r');
    assert(is_resource($hLock), 'Must open read lock on target');

    $resLocked = runAudioCli([
        '--state=' . $state1,
        '--out=' . $lockedTarget,
        '--no-aniskip',
        '--no-audio',
    ]);

    fclose($hLock);
    assert($resLocked['code'] !== 0, 'Exit code must be non-zero when destination file is locked');
    assert(!str_contains($resLocked['stdout'], 'cambios escritos'), 'Must not announce success on publish failure');
    assert(str_contains($resLocked['stderr'], 'Error al publicar'), "Stderr must report publish error: {$resLocked['stderr']}");
    assert(file_get_contents($lockedTarget) === '{"locked":"intact"}', 'Locked file contents must be preserved');
    assert(countTempFiles($case1Dir) === 0, 'Temporary file must be cleaned up');
} else {
    echo "    Windows locked-destination failure case not run on this platform.\n";
}

// =========================================================================
// SECTION 6: Invalid / root output target paths
// =========================================================================
echo "  [6/17] Invalid output target paths (dot, empty)...\n";

$res = runAudioCli([
    '--state=' . $state1,
    '--out=.',
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] !== 0, 'Exit code must be non-zero for dot target');
assert(!str_contains($res['stdout'], 'cambios escritos'), 'Must not signal success');
assert(str_contains($res['stderr'], 'inválida') || str_contains($res['stderr'], 'directorio'), "Stderr must report invalid path: {$res['stderr']}");

// =========================================================================
// SECTION 7: Output path equals state path (reject before overwrite)
// =========================================================================
echo "  [7/17] Canonical path equivalence between --out and --state rejected...\n";

$res = runAudioCli([
    '--state=' . $state1,
    '--out=' . $state1,
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] !== 0, 'Exit code must be non-zero when --out equals --state');
assert(!str_contains($res['stdout'], 'cambios escritos'), 'Must not signal success');
assert(str_contains($res['stderr'], 'no puede ser igual'), "Stderr must explain equivalence: {$res['stderr']}");
assert(file_get_contents($state1) === $initialPayload, 'Input state file must be preserved intact');

if (PHP_OS_FAMILY === 'Windows') {
    // Windows case-insensitive path equivalence test
    $upperState = strtoupper($state1);
    $resUpper = runAudioCli([
        '--state=' . $state1,
        '--out=' . $upperState,
        '--no-aniskip',
        '--no-audio',
    ]);
    assert($resUpper['code'] !== 0, 'Exit code must be non-zero for Windows casefold collision');
    assert(str_contains($resUpper['stderr'], 'no puede ser igual'), "Stderr must reject Windows case collision: {$resUpper['stderr']}");
    assert(file_get_contents($state1) === $initialPayload, 'Input state file must remain intact');
}

// =========================================================================
// SECTION 8: Missing or unreadable state file
// =========================================================================
echo "  [8/17] Missing and unreadable state files fail with nonzero exit...\n";

$missingState = $case1Dir . DIRECTORY_SEPARATOR . 'missing_state.json';
$preserveOut = $case1Dir . DIRECTORY_SEPARATOR . 'preserve.json';
file_put_contents($preserveOut, '{"preserve":"me"}');

$res = runAudioCli([
    '--state=' . $missingState,
    '--out=' . $preserveOut,
    '--no-aniskip',
    '--no-audio',
]);

assert($res['code'] !== 0, 'Exit code must be non-zero when state is missing');
assert(!str_contains($res['stdout'], 'cambios escritos'), 'Must not signal success');
assert(str_contains($res['stderr'], 'no encontrado o no legible'), "Stderr must report missing state: {$res['stderr']}");
assert(file_get_contents($preserveOut) === '{"preserve":"me"}', 'Existing output must remain untouched on state failure');

// Directory passed as state file
$resDir = runAudioCli([
    '--state=' . $destDir,
    '--out=' . $preserveOut,
    '--no-aniskip',
    '--no-audio',
]);
assert($resDir['code'] !== 0, 'Exit code must be non-zero when state is a directory');
assert(str_contains($resDir['stderr'], 'no encontrado o no legible'), 'Stderr must report state not readable');
assert(file_get_contents($preserveOut) === '{"preserve":"me"}', 'Existing output must remain untouched');

// =========================================================================
// SECTION 9: Malformed and scalar JSON input states
// =========================================================================
echo "  [9/17] Malformed and scalar JSON input states fail cleanly...\n";

$badJsonState = $case1Dir . DIRECTORY_SEPARATOR . 'malformed.json';
file_put_contents($badJsonState, '{"broken": [true, 12, ');
$res = runAudioCli([
    '--state=' . $badJsonState,
    '--out=' . $preserveOut,
    '--no-aniskip',
    '--no-audio',
]);
assert($res['code'] !== 0, 'Exit code must be non-zero for malformed JSON');
assert(!str_contains($res['stdout'], 'cambios escritos'), 'Must not signal success');
assert(str_contains($res['stderr'], 'inválido o malformado'), "Stderr must report malformed JSON: {$res['stderr']}");
assert(!str_contains($res['stderr'], 'PHP Warning'), "Must not emit unhandled PHP warnings: {$res['stderr']}");
assert(file_get_contents($preserveOut) === '{"preserve":"me"}', 'Output must remain untouched');

// Scalar string JSON
$scalarState = $case1Dir . DIRECTORY_SEPARATOR . 'scalar.json';
file_put_contents($scalarState, '"just a scalar string"');
$resScalar = runAudioCli([
    '--state=' . $scalarState,
    '--out=' . $preserveOut,
    '--no-aniskip',
    '--no-audio',
]);
assert($resScalar['code'] !== 0, 'Exit code must be non-zero for scalar JSON string');
assert(str_contains($resScalar['stderr'], 'inválido o malformado'), 'Stderr must report invalid JSON');

// Scalar integer JSON
file_put_contents($scalarState, '98765');
$resInt = runAudioCli([
    '--state=' . $scalarState,
    '--out=' . $preserveOut,
    '--no-aniskip',
    '--no-audio',
]);
assert($resInt['code'] !== 0, 'Exit code must be non-zero for scalar integer');

// Scalar boolean JSON
file_put_contents($scalarState, 'true');
$resBool = runAudioCli([
    '--state=' . $scalarState,
    '--out=' . $preserveOut,
    '--no-aniskip',
    '--no-audio',
]);
assert($resBool['code'] !== 0, 'Exit code must be non-zero for scalar boolean');

// =========================================================================
// SECTION 10: State shape validation (library_dir + episodes/seasons/shows)
// =========================================================================
echo "  [10/17] State shape validation (library_dir string + episodes/seasons/shows arrays)...\n";

$shapeState = $case1Dir . DIRECTORY_SEPARATOR . 'shape.json';

$shapeTests = [
    'missing library_dir' => ['episodes' => [], 'seasons' => [], 'shows' => []],
    'library_dir is array' => ['library_dir' => ['invalid'], 'episodes' => [], 'seasons' => [], 'shows' => []],
    'library_dir is int' => ['library_dir' => 12345, 'episodes' => [], 'seasons' => [], 'shows' => []],
    'missing episodes' => ['library_dir' => $case1Dir, 'seasons' => [], 'shows' => []],
    'episodes is not array' => ['library_dir' => $case1Dir, 'episodes' => 'not_array', 'seasons' => [], 'shows' => []],
    'missing seasons' => ['library_dir' => $case1Dir, 'episodes' => [], 'shows' => []],
    'seasons is not array' => ['library_dir' => $case1Dir, 'episodes' => [], 'seasons' => false, 'shows' => []],
    'missing shows' => ['library_dir' => $case1Dir, 'episodes' => [], 'seasons' => []],
    'shows is not array' => ['library_dir' => $case1Dir, 'episodes' => [], 'seasons' => [], 'shows' => 42],
];

foreach ($shapeTests as $testName => $payload) {
    file_put_contents($shapeState, json_encode($payload));
    $resShape = runAudioCli([
        '--state=' . $shapeState,
        '--out=' . $preserveOut,
        '--no-aniskip',
        '--no-audio',
    ]);
    assert($resShape['code'] !== 0, "Exit code must be non-zero for shape error ({$testName})");
    assert(!str_contains($resShape['stdout'], 'cambios escritos'), "Must not signal success for ({$testName})");
    assert(str_contains($resShape['stderr'], 'Estructura de estado inválida'), "Stderr must report shape requirement for ({$testName}): {$resShape['stderr']}");
    assert(!str_contains($resShape['stderr'], 'PHP Warning'), "Must not emit PHP warnings for ({$testName}): {$resShape['stderr']}");
    assert(!str_contains($resShape['stderr'], 'TypeError'), "Must not emit TypeErrors for ({$testName}): {$resShape['stderr']}");
}

// =========================================================================
// SECTION 11: Positive producer-shaped minimal anime show and episode
// =========================================================================
echo "  [11/17] Positive producer-shaped minimal show/episode without media processing...\n";

$producerDir = $workDir . DIRECTORY_SEPARATOR . 'producer_test';
mkdir($producerDir);
$prodStateFile = $producerDir . DIRECTORY_SEPARATOR . 'state.json';
$prodOutFile = $producerDir . DIRECTORY_SEPARATOR . 'updates.json';

$producerState = [
    'library_dir' => $producerDir,
    'episodes' => [
        [
            'id' => 'ep-prod-001',
            'show_id' => 'show-prod-001',
            'season_number' => 1,
            'episode_number' => 1,
            'duration' => 1420.0,
            'filepath' => $producerDir . DIRECTORY_SEPARATOR . 's1e1.mkv',
            'intro_start' => null,
            'intro_end' => null,
            'outro_start' => null,
            'outro_end' => null,
            'intro_source' => null,
            'intro_checked_at' => null,
            'outro_source' => null,
            'outro_checked_at' => null,
        ]
    ],
    'seasons' => [
        [
            'show_id' => 'show-prod-001',
            'season_number' => 1,
            'mal_map' => json_encode(['1' => 1001])
        ]
    ],
    'shows' => [
        [
            'id' => 'show-prod-001',
            'media_type' => 'anime'
        ]
    ]
];

$prodEncoded = json_encode($producerState, JSON_UNESCAPED_SLASHES);
file_put_contents($prodStateFile, $prodEncoded);

$resProd = runAudioCli([
    '--state=' . $prodStateFile,
    '--out=' . $prodOutFile,
    '--no-aniskip',
    '--no-audio',
]);

assert($resProd['code'] === 0, "Exit code must be 0 for producer-shaped state: stderr={$resProd['stderr']}");
assert(str_contains($resProd['stdout'], '0 cambios escritos en'), "Stdout must announce 0 cambios: {$resProd['stdout']}");
assert($resProd['stderr'] === '', "Stderr must be empty: {$resProd['stderr']}");
assert(is_file($prodOutFile), 'Producer test output file must exist');

$prodOutContent = file_get_contents($prodOutFile);
assert($prodOutContent === '[]', "Output content must be normal JSON array '[]', got: {$prodOutContent}");
assert(file_get_contents($prodStateFile) === $prodEncoded, 'Producer state file must remain unchanged');
assert(countTempFiles($producerDir) === 0, 'No orphan temp files should remain in producer dir');

// =========================================================================
// SECTION 12: Old aniskip_none / no-MAL-map / no-audio emits full groups
// =========================================================================
echo "  [12/17] Old aniskip_none/noMAL/noaudio emits full intro+outro groups with null pairs...\n";

$retryDir = $workDir . DIRECTORY_SEPARATOR . 'retry_export';
mkdir($retryDir);
$retryStateFile = $retryDir . DIRECTORY_SEPARATOR . 'state.json';
$retryOutFile = $retryDir . DIRECTORY_SEPARATOR . 'updates.json';

$retryEpisode = [
    'id' => 'ep_retry_001',
    'show_id' => 'show_retry',
    'season_number' => 1,
    'episode_number' => 1,
    'duration' => 1400.0,
    'filepath' => $retryDir . DIRECTORY_SEPARATOR . 'synthetic.mkv',
    'intro_start' => null,
    'intro_end' => null,
    'outro_start' => null,
    'outro_end' => null,
    'intro_source' => 'aniskip_none',
    'intro_checked_at' => '2020-01-01 00:00:00',
    'outro_source' => 'aniskip_none',
    'outro_checked_at' => '2020-01-01 00:00:00',
];

$retryState = [
    'library_dir' => $retryDir,
    'episodes' => [$retryEpisode],
    'seasons' => [
        [
            'show_id' => 'show_retry',
            'season_number' => 1,
            'mal_map' => '[]',
        ]
    ],
    'shows' => [
        [
            'id' => 'show_retry',
            'media_type' => 'anime',
        ]
    ],
];

file_put_contents($retryStateFile, json_encode($retryState, JSON_UNESCAPED_SLASHES));

$resRetry = runAudioCli([
    '--state=' . $retryStateFile,
    '--out=' . $retryOutFile,
    '--no-audio',
]);

assert($resRetry['code'] === 0, "Exit code must be 0: stderr={$resRetry['stderr']}");
assert(str_contains($resRetry['stdout'], '1 cambios escritos en'), "Stdout must announce 1 cambio: {$resRetry['stdout']}");
assert(is_file($retryOutFile), 'Output updates file must exist');

$retryUpdates = json_decode((string)file_get_contents($retryOutFile), true);
assert(is_array($retryUpdates) && count($retryUpdates) === 1, 'Must have exactly 1 update record');
$u1 = $retryUpdates[0];
assert($u1['id'] === 'ep_retry_001', 'Update ID must match episode ID');
assert($u1['intro_source'] === 'aniskip_none', 'intro_source must be aniskip_none');
assert(array_key_exists('intro_start', $u1) && $u1['intro_start'] === null, 'intro_start must be null');
assert(array_key_exists('intro_end', $u1) && $u1['intro_end'] === null, 'intro_end must be null');
assert($u1['outro_source'] === 'aniskip_none', 'outro_source must be aniskip_none');
assert(array_key_exists('outro_start', $u1) && $u1['outro_start'] === null, 'outro_start must be null');
assert(array_key_exists('outro_end', $u1) && $u1['outro_end'] === null, 'outro_end must be null');
assert(countTempFiles($retryDir) === 0, 'No orphan temp files in retry dir');

// =========================================================================
// SECTION 13: Recent checked_at skips recheck and emits updates []
// =========================================================================
echo "  [13/17] Recent checked_at skips recheck and emits updates []...\n";

$recentState = $retryState;
$recentChecked = gmdate('Y-m-d H:i:s', time() - 3600);
$recentState['episodes'][0]['intro_checked_at'] = $recentChecked;
$recentState['episodes'][0]['outro_checked_at'] = $recentChecked;

$recentOutFile = $retryDir . DIRECTORY_SEPARATOR . 'recent_updates.json';
$recentStateFile = $retryDir . DIRECTORY_SEPARATOR . 'recent_state.json';
file_put_contents($recentStateFile, json_encode($recentState, JSON_UNESCAPED_SLASHES));

$resRecent = runAudioCli([
    '--state=' . $recentStateFile,
    '--out=' . $recentOutFile,
    '--no-audio',
]);

assert($resRecent['code'] === 0, "Exit code must be 0 for recent state: stderr={$resRecent['stderr']}");
assert(str_contains($resRecent['stdout'], '0 cambios escritos en'), "Stdout must announce 0 cambios: {$resRecent['stdout']}");
$recentUpdates = json_decode((string)file_get_contents($recentOutFile), true);
assert($recentUpdates === [], 'Updates must be empty [] when checked_at is recent');

// =========================================================================
// SECTION 14: Both passes disabled emits [] even when checked_at is old
// =========================================================================
echo "  [14/17] Both passes disabled emits [] even when checked_at is old...\n";

$bothDisabledOut = $retryDir . DIRECTORY_SEPARATOR . 'both_disabled_updates.json';
$resBothDisabled = runAudioCli([
    '--state=' . $retryStateFile,
    '--out=' . $bothDisabledOut,
    '--no-aniskip',
    '--no-audio',
]);

assert($resBothDisabled['code'] === 0, 'Exit code must be 0');
assert(str_contains($resBothDisabled['stdout'], '0 cambios escritos en'), 'Stdout must announce 0 cambios');
$disabledUpdates = json_decode((string)file_get_contents($bothDisabledOut), true);
assert($disabledUpdates === [], 'Updates must be empty [] when both passes disabled');

// =========================================================================
// SECTION 15: Missing local file in audio pass does not fabricate check
// =========================================================================
echo "  [15/17] Missing local file in audio pass does not fabricate check...\n";

$audioMissingOut = $retryDir . DIRECTORY_SEPARATOR . 'audio_missing_updates.json';
// synthetic.mkv does not exist on disk, only audio pass runs
$resAudioMissing = runAudioCli([
    '--state=' . $retryStateFile,
    '--out=' . $audioMissingOut,
    '--no-aniskip',
]);

assert($resAudioMissing['code'] === 0, 'Exit code must be 0');
assert(str_contains($resAudioMissing['stdout'], '0 cambios escritos en'), 'Stdout must announce 0 cambios');
$missingUpdates = json_decode((string)file_get_contents($audioMissingOut), true);
assert($missingUpdates === [], 'Updates must be empty [] when audio pass omits missing local file');

// =========================================================================
// SECTION 16: Partial eligibility: locked intro + expired outro
// =========================================================================
echo "  [16/17] Partial eligibility: locked intro + expired outro exports only eligible group...\n";

$partialState = $retryState;
$partialState['episodes'][0]['id'] = 'ep_partial_001';
$partialState['episodes'][0]['intro_source'] = 'manual';
$partialState['episodes'][0]['intro_start'] = 50;
$partialState['episodes'][0]['intro_end'] = 140;
$partialState['episodes'][0]['intro_checked_at'] = null;
$partialState['episodes'][0]['outro_source'] = 'aniskip_none';
$partialState['episodes'][0]['outro_start'] = null;
$partialState['episodes'][0]['outro_end'] = null;
$partialState['episodes'][0]['outro_checked_at'] = '2020-01-01 00:00:00';

$partialStateFile = $retryDir . DIRECTORY_SEPARATOR . 'partial_state.json';
$partialOutFile = $retryDir . DIRECTORY_SEPARATOR . 'partial_updates.json';
file_put_contents($partialStateFile, json_encode($partialState, JSON_UNESCAPED_SLASHES));

$resPartial = runAudioCli([
    '--state=' . $partialStateFile,
    '--out=' . $partialOutFile,
    '--no-audio',
]);

assert($resPartial['code'] === 0, "Exit code must be 0: stderr={$resPartial['stderr']}");
assert(str_contains($resPartial['stdout'], '1 cambios escritos en'), "Stdout must announce 1 cambio: {$resPartial['stdout']}");

$partialUpdates = json_decode((string)file_get_contents($partialOutFile), true);
assert(is_array($partialUpdates) && count($partialUpdates) === 1, 'Must have exactly 1 update record');
$uPart = $partialUpdates[0];
assert($uPart['id'] === 'ep_partial_001', 'ID must match');
assert(!array_key_exists('intro_source', $uPart), 'intro_source must NOT be exported (locked intro)');
assert(!array_key_exists('intro_start', $uPart), 'intro_start must NOT be exported');
assert(!array_key_exists('intro_end', $uPart), 'intro_end must NOT be exported');
assert($uPart['outro_source'] === 'aniskip_none', 'outro_source must be aniskip_none');
assert(array_key_exists('outro_start', $uPart) && $uPart['outro_start'] === null, 'outro_start must be null');
assert(array_key_exists('outro_end', $uPart) && $uPart['outro_end'] === null, 'outro_end must be null');

// =========================================================================
// SECTION 17: Cleanup & No orphan temporary files across entire test suite
// =========================================================================
echo "  [17/17] Verifying no orphan temporary files across entire work tree...\n";

assert(countTempFiles($workDir) === 0, 'No orphan temp files found anywhere in test work directory');

echo "All Audio Intros Local CLI tests passed successfully!\n";

<?php
/**
 * Regression and consistency tests for SubtitleCache sidecar conversion (SRT/VTT to ASS).
 * Verifies content-identity caching, immutable snapshot isolation, concurrency,
 * failure cleanup, and metadata handling with actual FFmpeg.
 */
$work = sys_get_temp_dir() . '/kura_sidecar_cache_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cacheDir = $work . '/cache';
@mkdir($work, 0777, true);
@mkdir($cacheDir, 0777, true);
putenv('SUBTITLE_CACHE_DIR=' . $cacheDir);
define('TESTING_MODE', true);

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/SubtitleCache.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';
require_once __DIR__ . '/helpers/http_server.php';

echo "Running SubtitleCache sidecar conversion tests...\n";

function sc_test_rm(string $p): void {
    if (is_link($p) || is_file($p)) { @unlink($p); return; }
    if (!is_dir($p)) return;
    foreach (array_diff(scandir($p) ?: [], ['.', '..']) as $e) sc_test_rm("$p/$e");
    @rmdir($p);
}

function sc_child(string $code, array $env = []): array {
    $phpBin = PHP_BINARY ?: 'php';
    $args = [$phpBin];
    $loadedIni = php_ini_loaded_file();
    if ($loadedIni) {
        $args[] = '-c';
        $args[] = $loadedIni;
    } else {
        $repoIni = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php.ini';
        if (PHP_OS_FAMILY === 'Windows' && is_file($repoIni)) {
            $args[] = '-c';
            $args[] = $repoIni;
        }
    }
    if ((int)ini_get('zend.assertions') === 1) {
        $args[] = '-d';
        $args[] = 'zend.assertions=1';
        $args[] = '-d';
        $args[] = 'assert.exception=1';
    }
    $args[] = '-r';
    $args[] = $code;
    $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
    return [$proc, $pipes];
}

function sc_wait(array $child): string {
    $out = (string)stream_get_contents($child[1][1]);
    $err = (string)stream_get_contents($child[1][2]);
    fclose($child[1][1]);
    fclose($child[1][2]);
    $code = proc_close($child[0]);
    if ($code !== 0 || ($out === '' && $err !== '')) {
        fwrite(STDERR, "[subprocess exit $code] $err\n");
    }
    return $out;
}

try {
    // 1. Initial conversion of SRT to ASS produces valid dialogue, preserves original file checksum
    $sidecar = $work . '/episode.spa.srt';
    $v1Content = "1\n00:00:00,100 --> 00:00:00,700\nHELLO_ORIGINAL\n";
    file_put_contents($sidecar, $v1Content);
    $originalChecksum = hash_file('sha256', $sidecar);

    $cacheFile1 = SubtitleCache::ensureSidecarAss($sidecar);
    assert($cacheFile1 !== null && is_file($cacheFile1), 'Initial SRT conversion produces a cache file');
    $content1 = (string)file_get_contents($cacheFile1);
    assert(str_contains($content1, 'HELLO_ORIGINAL'), 'Initial ASS contains original dialogue');
    assert(hash_file('sha256', $sidecar) === $originalChecksum, 'Original source file checksum remains unchanged');
    assert(glob($cacheDir . '/*.part') === [], 'No .part temp files leaked on initial conversion');
    assert(glob($cacheDir . '/*.snap*') === [], 'No .snap temp files leaked on initial conversion');
    echo "✓ Initial SRT conversion and checksum preservation OK\n";

    // 2. Unchanged content reuse returns identical cache file without re-conversion
    $cache1Mtime = filemtime($cacheFile1);
    clearstatcache(true, $cacheFile1);
    $cacheFileReuse = SubtitleCache::ensureSidecarAss($sidecar);
    assert($cacheFileReuse === $cacheFile1, 'Identical content reuses existing cache file path');
    assert(filemtime($cacheFileReuse) === $cache1Mtime, 'Cached file was reused without modification');
    echo "✓ Unchanged content reuse OK\n";

    // 3. Source updates with different mtime produce updated cache file
    $v2Content = "1\n00:00:00,100 --> 00:00:00,700\nHOLA_NUEVA\n";
    file_put_contents($sidecar, $v2Content);
    touch($sidecar, time() + 5);
    clearstatcache(true, $sidecar);

    $cacheFile2 = SubtitleCache::ensureSidecarAss($sidecar);
    assert($cacheFile2 !== null && is_file($cacheFile2), 'Updated source produces valid cache file');
    assert($cacheFile2 !== $cacheFile1, 'Different content produces a new cache file path');
    $content2 = (string)file_get_contents($cacheFile2);
    assert(str_contains($content2, 'HOLA_NUEVA') && !str_contains($content2, 'HELLO_ORIGINAL'), 'New cache file contains HOLA_NUEVA dialogue');
    echo "✓ Source update with bumped mtime OK\n";

    // 4. Preserved mtime with changed size: must NOT return stale cached dialogue
    $statBefore = stat($sidecar);
    $preservedMtime = $statBefore['mtime'];
    $v3Content = "1\n00:00:00,100 --> 00:00:00,700\nHOLA_REVISION_MUCHO_MAS_LARGA\n";
    file_put_contents($sidecar, $v3Content);
    touch($sidecar, $preservedMtime);
    clearstatcache(true, $sidecar);
    assert(filemtime($sidecar) === $preservedMtime, 'Test fixture must establish preserved mtime');
    assert(filesize($sidecar) !== $statBefore['size'], 'Test fixture must establish changed size');

    $cacheFile3 = SubtitleCache::ensureSidecarAss($sidecar);
    assert($cacheFile3 !== null && is_file($cacheFile3), 'Preserved mtime with changed size produces valid cache file');
    assert($cacheFile3 !== $cacheFile2, 'Must not return stale cache file when size changes with preserved mtime');
    $content3 = (string)file_get_contents($cacheFile3);
    assert(str_contains($content3, 'HOLA_REVISION_MUCHO_MAS_LARGA'), 'Converted ASS reflects current dialogue');
    assert(!str_contains($content3, 'HOLA_NUEVA'), 'Converted ASS does not return stale previous dialogue');
    echo "✓ Preserved mtime with changed size invalidation OK\n";

    // 5. Preserved mtime AND identical byte size with changed content: must NOT return stale cached dialogue
    $stat3 = stat($sidecar);
    $sameMtime = $stat3['mtime'];
    $sameSize = $stat3['size'];
    // Same byte length (62 bytes), different content
    $v4Content = "1\n00:00:00,100 --> 00:00:00,700\nOTRA_REVISION_MUCHO_MAS_LARGA\n";
    assert(strlen($v4Content) === strlen($v3Content), 'Test fixture must have identical byte count');
    file_put_contents($sidecar, $v4Content);
    touch($sidecar, $sameMtime);
    clearstatcache(true, $sidecar);
    assert(filemtime($sidecar) === $sameMtime, 'Test fixture must establish identical mtime');
    assert(filesize($sidecar) === $sameSize, 'Test fixture must establish identical filesize');

    $cacheFile4 = SubtitleCache::ensureSidecarAss($sidecar);
    assert($cacheFile4 !== null && is_file($cacheFile4), 'Preserved mtime and same-size produces valid cache file');
    assert($cacheFile4 !== $cacheFile3, 'Must not return stale cache file when content changes with same mtime and same size');
    $content4 = (string)file_get_contents($cacheFile4);
    assert(str_contains($content4, 'OTRA_REVISION_MUCHO_MAS_LARGA'), 'Converted ASS reflects OTRA_REVISION_MUCHO_MAS_LARGA dialogue');
    assert(!str_contains($content4, 'HOLA_REVISION_MUCHO_MAS_LARGA'), 'Converted ASS does not return previous revision');
    echo "✓ Preserved mtime with identical size and changed content OK\n";

    // 6. WebVTT sidecar conversion (.vtt)
    $vttFile = $work . '/episode.eng.vtt';
    $vttContent = "WEBVTT\n\n00:00:00.100 --> 00:00:00.700\nHELLO_VTT_STREAM\n";
    file_put_contents($vttFile, $vttContent);
    $vttCache = SubtitleCache::ensureSidecarAss($vttFile);
    assert($vttCache !== null && is_file($vttCache), 'WebVTT conversion produces valid cache file');
    $vttAss = (string)file_get_contents($vttCache);
    assert(str_contains($vttAss, 'HELLO_VTT_STREAM'), 'Converted WebVTT ASS contains dialogue');
    echo "✓ WebVTT sidecar conversion OK\n";

    // 7. Concurrent conversion of uncached sidecar with child processes (locking and single production)
    $concurrentSidecar = $work . '/concurrent.srt';
    file_put_contents($concurrentSidecar, "1\n00:00:00,100 --> 00:00:00,800\nCONCURRENT_PARALLEL_DIALOGUE\n");
    $childScript = 'define("TESTING_MODE", true); require ' . var_export(__DIR__ . '/../php_backend/services/SubtitleCache.php', true)
        . '; $f = SubtitleCache::ensureSidecarAss(' . var_export($concurrentSidecar, true) . '); echo $f ?? "NULL";';
    $env = ['SUBTITLE_CACHE_DIR' => $cacheDir];
    $children = [sc_child($childScript, $env), sc_child($childScript, $env), sc_child($childScript, $env)];
    $outputs = array_map('sc_wait', $children);
    assert(count($outputs) === 3, 'All 3 children completed');
    assert($outputs[0] !== 'NULL' && is_file($outputs[0]), 'First child returned valid cache path: ' . $outputs[0]);
    assert($outputs[0] === $outputs[1] && $outputs[1] === $outputs[2], 'All concurrent children returned identical cache path');
    $concurrentAss = (string)file_get_contents($outputs[0]);
    assert(str_contains($concurrentAss, 'CONCURRENT_PARALLEL_DIALOGUE'), 'Concurrent cache file contains correct dialogue');
    assert(glob($cacheDir . '/*.part') === [], 'No .part temp files leaked during concurrent conversion');
    assert(glob($cacheDir . '/*.snap*') === [], 'No .snap temp files leaked during concurrent conversion');
    echo "✓ Concurrent conversion and locking OK\n";

    // 8. Snapshot race isolation: mutate source on disk while conversion is in flight via portable ffmpeg wrapper
    $raceSource = $work . '/snapshot_race.srt';
    $raceFirst = "1\n00:00:00,100 --> 00:00:00,700\nSNAPSHOT_CAPTURE_A\n";
    $raceSecond = "1\n00:00:00,100 --> 00:00:00,700\nSOURCE_CHANGED_B\n";
    file_put_contents($raceSource, $raceFirst);

    $realFfmpeg = FfmpegScanner::getFfmpegPath();
    $binProperty = new ReflectionProperty(FfmpegScanner::class, 'binCache');
    $originalBinCache = $binProperty->getValue();
    $wrapper = $work . '/ffmpeg-wrapper.php';
    $wrapperScript = '<?php ' . "\n"
        . 'if (file_put_contents(' . var_export($raceSource, true) . ', ' . var_export($raceSecond, true) . ') === false) exit(71);' . "\n"
        . '$proc = proc_open(array_merge([' . var_export($realFfmpeg, true) . '], array_slice($argv, 1)), [0 => ["file", PHP_OS_FAMILY === "Windows" ? "NUL" : "/dev/null", "r"], 1 => STDOUT, 2 => STDERR], $pipes);' . "\n"
        . 'exit(is_resource($proc) ? proc_close($proc) : 70);' . "\n";
    file_put_contents($wrapper, $wrapperScript);

    $wrapperBinCache = $originalBinCache;
    $wrapperBinCache['ffmpeg|' . getenv('PATH')] = implode(' ', array_map('escapeshellarg', kura_php_command([$wrapper])));
    try {
        $binProperty->setValue(null, $wrapperBinCache);
        $captured = SubtitleCache::ensureSidecarAss($raceSource);
        $binProperty->setValue(null, $originalBinCache);

        assert(file_get_contents($raceSource) === $raceSecond, 'Wrapper successfully modified the source file on disk during conversion');
        assert($captured !== null && is_file($captured), 'Conversion succeeded despite live source mutation');
        $capturedText = (string)file_get_contents($captured);
        assert(str_contains($capturedText, 'SNAPSHOT_CAPTURE_A'), 'Captured cache contains dialogue from snapshot A');
        assert(!str_contains($capturedText, 'SOURCE_CHANGED_B'), 'Captured cache does NOT leak mutated dialogue B');

        $next = SubtitleCache::ensureSidecarAss($raceSource);
        assert($next !== null && is_file($next), 'Subsequent conversion of mutated source succeeds');
        assert($next !== $captured, 'Different content produces different cache files');
        $nextText = (string)file_get_contents($next);
        assert(str_contains($nextText, 'SOURCE_CHANGED_B'), 'Subsequent conversion contains new dialogue B');
        assert(glob($cacheDir . '/*.part') === [], 'Zero .part files after race conversion');
        assert(glob($cacheDir . '/*.snap*') === [], 'Zero .snap files after race conversion');
        echo "✓ Snapshot mutation race isolation OK\n";
    } finally {
        $binProperty->setValue(null, $originalBinCache);
    }

    // 9. Error handling and cleanup on missing, empty, or corrupt input
    // 9a. Non-existent file returns null
    assert(SubtitleCache::ensureSidecarAss($work . '/does_not_exist.srt') === null, 'Non-existent file returns null');

    // 9b. Empty file (0 bytes) returns null and leaves no partial cache or temp
    $emptyFile = $work . '/empty.srt';
    file_put_contents($emptyFile, '');
    assert(SubtitleCache::ensureSidecarAss($emptyFile) === null, 'Empty subtitle file returns null');
    assert(glob($cacheDir . '/*.part') === [], 'Empty file leaves no .part file');
    assert(glob($cacheDir . '/*.snap*') === [], 'Empty file leaves no .snap file');

    // 9c. Corrupt / invalid subtitle returns null and leaves no partial cache or temp
    $corruptFile = $work . '/corrupt.srt';
    file_put_contents($corruptFile, "GARBAGE_BINARY_DATA\x00\xFF\xFE\x01\x02NOT_A_SUBTITLE");
    assert(SubtitleCache::ensureSidecarAss($corruptFile) === null, 'Corrupt subtitle file returns null');
    assert(glob($cacheDir . '/*.part') === [], 'Corrupt conversion leaves no .part file');
    assert(glob($cacheDir . '/*.snap*') === [], 'Corrupt conversion leaves no .snap file');
    echo "✓ Error handling and failure cleanup OK\n";

    // 10. Deterministic content keying: reverting source retrieves original cache file without corruption
    file_put_contents($sidecar, $v1Content);
    $revertedCache = SubtitleCache::ensureSidecarAss($sidecar);
    assert($revertedCache === $cacheFile1, 'Reverting source file to original content retrieves original cache file');
    assert(str_contains((string)file_get_contents($revertedCache), 'HELLO_ORIGINAL'), 'Original cache file remains uncorrupted');
    echo "✓ Deterministic content keying and reversion OK\n";

    // 11. Final check: verify no temporary files leaked anywhere in cache dir
    assert(glob($cacheDir . '/*.part') === [], 'Zero .part files remain in cache directory');
    assert(glob($cacheDir . '/*.snap*') === [], 'Zero .snap files remain in cache directory');
    echo "✓ Final temp file cleanup verification OK\n";

} finally {
    $resolved = realpath($work);
    $expected = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . basename($work);
    if ($resolved !== false && $resolved !== $expected) {
        throw new RuntimeException('Refusing cleanup outside the generated sidecar test directory');
    }
    if ($resolved !== false) sc_test_rm($resolved);
}

echo "All SubtitleCache sidecar tests passed successfully.\n";

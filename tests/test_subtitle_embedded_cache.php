<?php
/**
 * Regression test for SubtitleCache embedded subtitle track cache invalidation.
 * Verifies that replacing a media file with a new container having different size
 * but preserved mtime correctly invalidates the cached track extraction and produces
 * the new dialogue without extra probes.
 */
$work = sys_get_temp_dir() . '/kura_embedded_cache_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cacheDir = $work . '/cache';
@mkdir($work, 0777, true);
@mkdir($cacheDir, 0777, true);
putenv('SUBTITLE_CACHE_DIR=' . $cacheDir);
define('TESTING_MODE', true);

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/SubtitleCache.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';

echo "Running SubtitleCache embedded subtitle track cache tests...\n";

function sc_emb_rm(string $p): void {
    if (is_link($p) || is_file($p)) { @unlink($p); return; }
    if (!is_dir($p)) return;
    foreach (array_diff(scandir($p) ?: [], ['.', '..']) as $e) sc_emb_rm("$p/$e");
    @rmdir($p);
}

try {
    $video = $work . '/episode.mkv';
    $source = $work . '/source.srt';

    $buildMkv = function (string $text) use ($source, $video): void {
        file_put_contents($source, "1\n00:00:00,100 --> 00:00:00,700\n$text\n");
        $cmd = sprintf(
            '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=1 -i %s -map 0:v -map 1:0 -c:v libx264 -c:s srt -metadata:s:s:0 language=eng %s 2>&1',
            FfmpegScanner::ffmpegBin(),
            escapeshellarg($source),
            escapeshellarg($video)
        );
        exec($cmd, $output, $exit);
        assert($exit === 0 && is_file($video), 'ffmpeg must build fixture: ' . implode("\n", $output));
    };

    // 1. Initial extraction of embedded track
    $buildMkv('BASE_EMBEDDED');
    $originalMtime = filemtime($video);
    $originalSize = filesize($video);

    $first = SubtitleCache::ensureTrack($video, -1, 0);
    assert($first !== null && is_file($first), 'Initial extraction produces an ASS cache file');
    $firstContent = (string)file_get_contents($first);
    assert(str_contains($firstContent, 'BASE_EMBEDDED'), 'Extracted ASS contains initial dialogue');
    assert(glob($cacheDir . '/*.part') === [], 'No temp .part files leaked on extraction');
    echo "✓ Initial embedded track extraction OK\n";

    // 2. Unchanged media reuse
    $firstMtime = filemtime($first);
    $reuse = SubtitleCache::ensureTrack($video, -1, 0);
    assert($reuse === $first, 'Unchanged video reuses exact same cache file path');
    assert(filemtime($reuse) === $firstMtime, 'Cached ASS file was reused without re-extraction');
    echo "✓ Unchanged embedded track reuse OK\n";

    // 3. Media replacement with changed size and preserved mtime
    $buildMkv('NUEVO_EMBEDDED_TEXTO_MAS_LARGO');
    $newSize = filesize($video);
    assert($newSize !== $originalSize, 'Replacement MKV must have a different byte size');

    touch($video, $originalMtime);
    clearstatcache(true, $video);
    assert(filemtime($video) === $originalMtime, 'Replacement MKV has preserved mtime');

    $second = SubtitleCache::ensureTrack($video, -1, 0);
    assert($second !== null && is_file($second), 'Extraction from replaced media succeeds');
    assert($second !== $first, 'Different size with preserved mtime invalidates previous cache file path');
    $secondContent = (string)file_get_contents($second);
    assert(str_contains($secondContent, 'NUEVO_EMBEDDED_TEXTO_MAS_LARGO'), 'Extracted ASS contains new dialogue');
    assert(!str_contains($secondContent, 'BASE_EMBEDDED'), 'Extracted ASS does not contain old dialogue');
    assert(glob($cacheDir . '/*.part') === [], 'Zero .part files leaked after replacement extraction');
    echo "✓ Changed size with preserved mtime invalidation OK\n";

} finally {
    $resolved = realpath($work);
    $expected = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . basename($work);
    if ($resolved !== false && $resolved !== $expected) {
        throw new RuntimeException('Refusing cleanup outside the generated embedded test directory');
    }
    if ($resolved !== false) sc_emb_rm($resolved);
}

echo "All SubtitleCache embedded track tests passed successfully.\n";

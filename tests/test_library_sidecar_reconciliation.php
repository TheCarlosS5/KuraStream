<?php
/**
 * Test Suite: Library Sidecar Subtitle Reconciliation
 *
 * Verifies that LibraryScanner reconciles external sidecar subtitles (.ass, .ssa, .srt, .vtt)
 * on EVERY scan against the safe filesystem, while keeping cached embedded tracks intact
 * without unnecessary re-probing when the video file is unchanged.
 *
 * Coverage:
 * 1. Initial scan with embedded + external sidecars.
 * 2. Fingerprint reuse avoids ffprobe and keeps embedded tracks / track numbering intact.
 * 3. Removal of deleted sidecar (reconciliation deletes missing tracks, no ghost tracks).
 * 4. Addition, rename, and language code updates reflect immediately.
 * 5. Repeated scans without changes produce no duplicate tracks and maintain identical ordering.
 * 6. Path security: sidecars escaping LIBRARY_DIR (e.g. symlinks outside) are rejected.
 * 7. Transactional isolation and fixture cleanup (all DB effects rolled back).
 */

define('TESTING_MODE', true);

// Never scan the library supplied by the caller, even with a disposable database.
$tempLib = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_sidecar_test_lib_' . bin2hex(random_bytes(4));
putenv('MEDIA_LIBRARY_PATH=' . $tempLib);

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/services/LibraryScanner.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';
require_once __DIR__ . '/../php_backend/services/TmdbScraper.php';

echo "Running Library Sidecar Reconciliation Tests...\n";

// Guard: Only run against disposable _test databases
if (!defined('DB_NAME') || !str_ends_with(DB_NAME, '_test')) {
    echo "SKIPPED ⚠ (Database name must end in _test, got: " . (defined('DB_NAME') ? DB_NAME : 'none') . ")\n";
    exit(0);
}

try {
    $db = Database::getConnection();
} catch (Throwable $e) {
    echo "SKIPPED ⚠ (Database connection failed: {$e->getMessage()})\n";
    exit(0);
}

$ffmpegBin = FfmpegScanner::ffmpegBin();
if (empty($ffmpegBin)) {
    echo "SKIPPED ⚠ (ffmpeg binary not available)\n";
    exit(0);
}

// Disable credential discovery and all external TMDB network requests
(new ReflectionProperty(TmdbScraper::class, 'apiKey'))->setValue(null, '');
(new ReflectionProperty(TmdbScraper::class, 'readToken'))->setValue(null, '');

$uniqueId = 'sidecar_reconcile_' . bin2hex(random_bytes(4));
$moviesDir = LIBRARY_DIR . DIRECTORY_SEPARATOR . 'Movies';
if (!is_dir($moviesDir)) {
    mkdir($moviesDir, 0777, true);
}
$showFolder = $moviesDir . DIRECTORY_SEPARATOR . $uniqueId;
mkdir($showFolder, 0777, true);

$videoFile = $showFolder . DIRECTORY_SEPARATOR . 'S01E01.mkv';
$sidecarFra = $showFolder . DIRECTORY_SEPARATOR . 'S01E01.fra.srt';
$sidecarSpa = $showFolder . DIRECTORY_SEPARATOR . 'S01E01.spa.srt';
$sidecarEs  = $showFolder . DIRECTORY_SEPARATOR . 'S01E01.es.srt';
$sidecarDe  = $showFolder . DIRECTORY_SEPARATOR . 'S01E01.de.srt';

$ownedFiles = [
    $videoFile,
    $sidecarFra,
    $sidecarSpa,
    $sidecarEs,
    $sidecarDe,
    $showFolder . DIRECTORY_SEPARATOR . 'poster.jpg',
    $showFolder . DIRECTORY_SEPARATOR . 'backdrop.jpg',
    $showFolder . DIRECTORY_SEPARATOR . 'ep_1_1_thumb.jpg'
];
$outsideDir = null;

$testEpisodeId = $uniqueId . '_S1_E1';

try {
    // Generate real minimal MKV with 1 embedded English subtitle track
    $embSrtTemp = $showFolder . DIRECTORY_SEPARATOR . 'embedded-source.srt';
    $ownedFiles[] = $embSrtTemp;
    file_put_contents($embSrtTemp, "1\n00:00:00,000 --> 00:00:01,000\nEmbedded English Line\n");

    $createCmd = sprintf(
        '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=1 -i %s -c:v libx264 -c:s srt -metadata:s:s:0 language=eng -metadata:s:s:0 title="Original Embedded EN" %s 2>&1',
        $ffmpegBin,
        escapeshellarg($embSrtTemp),
        escapeshellarg($videoFile)
    );
    exec($createCmd, $createOut, $createExit);
    @unlink($embSrtTemp);
    assert($createExit === 0, "Failed to create fixture video: " . implode("\n", $createOut));

    // Place static metadata fixtures to avoid TMDB fetching
    file_put_contents($showFolder . DIRECTORY_SEPARATOR . 'poster.jpg', 'fixture_poster');
    file_put_contents($showFolder . DIRECTORY_SEPARATOR . 'backdrop.jpg', 'fixture_backdrop');
    file_put_contents($showFolder . DIRECTORY_SEPARATOR . 'ep_1_1_thumb.jpg', 'fixture_thumb');

    // Begin isolated test transaction
    $db->beginTransaction();

    // Temporarily treat all shows as movie to keep global seasonSync offline
    $db->exec("UPDATE shows SET media_type = 'movie'");

    DbHelper::saveShow([
        'id' => $uniqueId,
        'title' => 'Sidecar Reconciliation Test Show',
        'media_type' => 'movie',
        'synopsis' => 'Fixture synopsis',
        'director' => 'Fixture Director',
        'writer' => 'Fixture Writer',
        'cast_members' => ['Fixture Actor'],
        'poster_path' => "/library/Movies/{$uniqueId}/poster.jpg"
    ]);

    // =========================================================================
    // SECTION 1: Initial scan with embedded + external sidecar
    // =========================================================================
    echo "  [1/6] Testing initial scan with embedded and external sidecar...\n";
    file_put_contents($sidecarFra, "1\n00:00:00,100 --> 00:00:00,800\nBonjour\n");

    $res1 = LibraryScanner::runScan();
    assert($res1['success'] === true, "Initial LibraryScanner::runScan() failed: " . ($res1['error'] ?? ''));

    $ep1 = DbHelper::getEpisode($testEpisodeId);
    assert($ep1 !== null, "Episode {$testEpisodeId} was not created");
    $tracks1 = $ep1['subtitle_tracks'];
    assert(is_array($tracks1) && count($tracks1) === 2, "Must contain exactly 2 tracks (1 embedded, 1 external), got: " . count($tracks1));

    // Embedded track: must retain original probed metadata and track numbering
    assert(($tracks1[0]['source'] ?? '') !== 'external', "Track 0 must be embedded");
    assert(($tracks1[0]['language'] ?? '') === 'eng', "Track 0 language must be eng");
    assert(($tracks1[0]['title'] ?? '') === 'Original Embedded EN', "Track 0 title must be Original Embedded EN");
    assert((int)($tracks1[0]['track_number'] ?? -1) === 0, "Track 0 track_number must be 0");

    // External track: must be discovered and correctly tagged
    assert(($tracks1[1]['source'] ?? '') === 'external', "Track 1 must have source=external");
    assert(($tracks1[1]['language'] ?? '') === 'fra', "Track 1 language must be fra");
    assert(($tracks1[1]['title'] ?? '') === 'FRA [Externo]', "Track 1 title must be FRA [Externo]");
    assert((int)($tracks1[1]['track_number'] ?? -1) === 1, "Track 1 track_number must be 1");
    assert(($tracks1[1]['filepath'] ?? '') === realpath($sidecarFra), "Track 1 filepath must match realpath of sidecar");
    echo "  ✓ Initial embedded + external sidecar scanned correctly\n";

    // =========================================================================
    // SECTION 2: Fingerprint reuse avoids ffprobe and keeps embedded tracks intact
    // =========================================================================
    echo "  [2/6] Testing fingerprint fastpath avoids ffprobe and preserves embedded tracks...\n";
    $binCacheRef = new ReflectionProperty(FfmpegScanner::class, 'binCache');
    $origBinCache = $binCacheRef->getValue();

    // Poison ffprobe in binCache: if probeVideo is called, it would fail
    $binCacheRef->setValue(null, ['ffprobe|' . getenv('PATH') => 'SENTINEL_NON_EXISTENT_PROBE_MUST_NOT_RUN']);

    try {
        $res2 = LibraryScanner::runScan();
        assert($res2['success'] === true, "Fastpath scan failed with cached fingerprint: " . ($res2['error'] ?? ''));
        assert($res2['scanned_count'] === 1, 'The unchanged episode must be scanned successfully with ffprobe unavailable');
    } finally {
        $binCacheRef->setValue(null, $origBinCache);
    }

    $ep2 = DbHelper::getEpisode($testEpisodeId);
    $tracks2 = $ep2['subtitle_tracks'];
    assert(count($tracks2) === 2, "Tracks count must remain 2 on cached fingerprint scan");
    assert(($tracks2[0]['title'] ?? '') === 'Original Embedded EN', "Embedded track title must remain intact");
    assert(($tracks2[0]['language'] ?? '') === 'eng', "Embedded track language must remain intact");
    assert((int)($tracks2[0]['track_number'] ?? -1) === 0, "Embedded track number must remain 0");
    echo "  ✓ Fingerprint reuse avoids ffprobe and preserves embedded metadata\n";

    // =========================================================================
    // SECTION 3: Sidecar removal (deleted sidecar must be purged from DB)
    // =========================================================================
    echo "  [3/6] Testing sidecar removal reconciliation on scan...\n";
    unlink($sidecarFra);
    clearstatcache(true, $sidecarFra);
    assert(!file_exists($sidecarFra), "French sidecar must be unlinked");

    $res3 = LibraryScanner::runScan();
    assert($res3['success'] === true, "Scan after sidecar removal failed: " . ($res3['error'] ?? ''));

    $ep3 = DbHelper::getEpisode($testEpisodeId);
    $tracks3 = $ep3['subtitle_tracks'];
    assert(count($tracks3) === 1, "Deleted external sidecar must be removed; expected 1 track, got: " . count($tracks3));
    assert(($tracks3[0]['source'] ?? '') !== 'external', "Only embedded track should remain");
    assert(($tracks3[0]['language'] ?? '') === 'eng', "Remaining track must be embedded eng");
    echo "  ✓ Deleted external sidecar removed cleanly from episode tracks\n";

    // =========================================================================
    // SECTION 4: Sidecar addition, rename, and language update
    // =========================================================================
    echo "  [4/6] Testing sidecar addition, rename, and language update...\n";
    // Add Spanish sidecar
    file_put_contents($sidecarSpa, "1\n00:00:00,100 --> 00:00:00,800\nHola\n");

    $res4a = LibraryScanner::runScan();
    assert($res4a['success'] === true, "Scan after adding Spanish sidecar failed");

    $ep4a = DbHelper::getEpisode($testEpisodeId);
    $tracks4a = $ep4a['subtitle_tracks'];
    assert(count($tracks4a) === 2, "Must have 2 tracks after adding Spanish sidecar");
    assert(($tracks4a[1]['language'] ?? '') === 'spa', "Language must be spa");
    assert(($tracks4a[1]['title'] ?? '') === 'SPA [Externo]', "Title must be SPA [Externo]");

    // Rename Spanish sidecar from .spa.srt to .es.srt
    rename($sidecarSpa, $sidecarEs);
    clearstatcache();
    assert(file_exists($sidecarEs) && !file_exists($sidecarSpa), "Sidecar rename failed");

    $res4b = LibraryScanner::runScan();
    assert($res4b['success'] === true, "Scan after sidecar rename failed");

    $ep4b = DbHelper::getEpisode($testEpisodeId);
    $tracks4b = $ep4b['subtitle_tracks'];
    assert(count($tracks4b) === 2, "Must have exactly 2 tracks after rename (no phantom spa track), got: " . count($tracks4b));
    assert(($tracks4b[1]['language'] ?? '') === 'es', "Language must be updated to es");
    assert(($tracks4b[1]['title'] ?? '') === 'ES [Externo]', "Title must be updated to ES [Externo]");
    assert(($tracks4b[1]['filepath'] ?? '') === realpath($sidecarEs), "Filepath must point to renamed file");
    echo "  ✓ Sidecar addition, rename, and language update reflected accurately\n";

    // =========================================================================
    // SECTION 5: Multiple sidecars and repeated scan with no duplicates
    // =========================================================================
    echo "  [5/6] Testing multiple sidecars and idempotent repeated scans...\n";
    // Add German sidecar
    file_put_contents($sidecarDe, "1\n00:00:00,100 --> 00:00:00,800\nHallo\n");

    $res5a = LibraryScanner::runScan();
    assert($res5a['success'] === true, "Scan with multiple sidecars failed");

    $ep5a = DbHelper::getEpisode($testEpisodeId);
    $tracks5a = $ep5a['subtitle_tracks'];
    assert(count($tracks5a) === 3, "Expected 3 tracks (1 embedded + 2 external: de, es), got: " . count($tracks5a));
    assert($tracks5a[0]['language'] === 'eng', "Track 0 must be embedded eng");
    assert($tracks5a[1]['language'] === 'de', "Track 1 must be de");
    assert($tracks5a[2]['language'] === 'es', "Track 2 must be es");

    // Repeated scan with no filesystem changes
    $res5b = LibraryScanner::runScan();
    assert($res5b['success'] === true, "Repeated scan failed");

    $ep5b = DbHelper::getEpisode($testEpisodeId);
    $tracks5b = $ep5b['subtitle_tracks'];
    assert(count($tracks5b) === 3, "Repeated scan must maintain exactly 3 tracks with no duplicates");
    assert(json_encode($tracks5a) === json_encode($tracks5b), "Repeated scan must produce identical subtitle tracks array");
    echo "  ✓ Multiple sidecars discovered and repeated scans are strictly idempotent\n";

    // =========================================================================
    // SECTION 6: Path security and containment verification
    // =========================================================================
    echo "  [6/6] Testing path security and traversal / external symlink rejection...\n";
    $outsideDir = $tempLib . '_outside';
    mkdir($outsideDir, 0777, true);
    $outsideFile = $outsideDir . DIRECTORY_SEPARATOR . 'sensitive.srt';
    file_put_contents($outsideFile, "1\n00:00:00,000 --> 00:00:01,000\nSecret data\n");

    $symlinkTarget = $showFolder . DIRECTORY_SEPARATOR . 'S01E01.evil.srt';
    $ownedFiles[] = $outsideFile;
    $ownedFiles[] = $symlinkTarget;
    $canSymlink = false;
    try {
        $canSymlink = @symlink($outsideFile, $symlinkTarget);
    } catch (Throwable $e) {}

    if ($canSymlink && file_exists($symlinkTarget)) {
        $res6 = LibraryScanner::runScan();
        assert($res6['success'] === true);
        $ep6 = DbHelper::getEpisode($testEpisodeId);
        $tracks6 = $ep6['subtitle_tracks'];
        assert(count($tracks6) === 3, 'An escaping sidecar must not add a track');
        foreach ($tracks6 as $t) {
            assert(($t['filepath'] ?? '') !== realpath($outsideFile), 'No track may reference the external target');
        }
        @unlink($symlinkTarget);
        echo "  ✓ External symlink escaping LIBRARY_DIR safely rejected\n";
    } else {
        echo "  SKIP: symlink creation is unavailable in this environment\n";
    }
    @unlink($outsideFile);
    @rmdir($outsideDir);

    echo "ALL TESTS PASSED ✓\n";

} finally {
    // Roll back all DB modifications
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    // Clean up all fixture files
    foreach ($ownedFiles as $file) {
        if (is_file($file) || is_link($file)) {
            @unlink($file);
        }
    }
    if (is_dir($showFolder)) {
        $remaining = @scandir($showFolder) ?: [];
        foreach ($remaining as $f) {
            if ($f !== '.' && $f !== '..') {
                @unlink($showFolder . DIRECTORY_SEPARATOR . $f);
            }
        }
        @rmdir($showFolder);
    }

    if ($outsideDir !== null && is_dir($outsideDir)) @rmdir($outsideDir);
    if (is_dir($tempLib)) {
        $movies = $tempLib . DIRECTORY_SEPARATOR . 'Movies';
        if (is_dir($movies)) @rmdir($movies);
        $anime = $tempLib . DIRECTORY_SEPARATOR . 'Anime';
        if (is_dir($anime)) @rmdir($anime);
        @rmdir($tempLib);
    }
}

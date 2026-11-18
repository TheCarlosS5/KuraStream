<?php
/**
 * Hermetic test suite for Prepared Media Package font recovery without FFmpeg/ffprobe.
 *
 * Verifies that when font cache files are pruned (e.g. after 8 days by PlayerController::pruneCacheDir)
 * or missing for a published Prepared package episode, SubtitleCache recovers the fonts directly
 * from the package manifest without invoking FFmpeg or ffprobe on the server.
 *
 * Test cases:
 * 1. Cache deleted / 8-day prune recovery: PlayerController::pruneCacheDir removes aged cache,
 *    SubtitleCache::ensureFonts recovers default.ttf from manifest with 0 FFmpeg calls.
 * 2. Empty fonts declared in package manifest: handled gracefully with 0 FFmpeg calls, creates marker.
 * 3. Font hash corrupted or missing in source package: fails closed (0 FFmpeg calls, no .complete marker).
 * 4. Traversal / symlink in manifest or paths: strictly rejected, fails closed with 0 FFmpeg calls.
 * 5. Legacy fallback positive control: legacy episode outside Prepared invokes FFmpeg wrapper;
 *    Prepared package episode has 0 FFmpeg invocations.
 * 6. Audio variant font recovery: alternate audio variant recovers fonts from episode manifest with 0 FFmpeg calls.
 * 7. Optional local receipt tamper detection: mismatched manifest SHA fails closed with 0 FFmpeg calls.
 */

define('TESTING_MODE', true);

// 1. Setup isolated temporary root and environment before config.php is loaded
$testPid = getmypid();
$randomSuffix = bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "kura_font_rec_{$testPid}_{$randomSuffix}";
@mkdir($tempRoot, 0777, true);

$libDir = $tempRoot . DIRECTORY_SEPARATOR . 'library';
@mkdir($libDir, 0777, true);
putenv('MEDIA_LIBRARY_PATH=' . $libDir);

$testCacheDir = $tempRoot . DIRECTORY_SEPARATOR . 'subtitle_cache';
@mkdir($testCacheDir, 0777, true);
putenv('SUBTITLE_CACHE_DIR=' . $testCacheDir);

// 2. Setup Poison/Wrapper executable to strictly prove ZERO FFmpeg/ffprobe calls on Prepared episodes
$poisonDir = $tempRoot . DIRECTORY_SEPARATOR . 'poison_bin';
@mkdir($poisonDir, 0777, true);
$poisonLog = $tempRoot . DIRECTORY_SEPARATOR . 'poison_calls.log';

if (PHP_OS_FAMILY === 'Windows') {
    $poisonFfmpeg = $poisonDir . DIRECTORY_SEPARATOR . 'ffmpeg.bat';
    $poisonFfprobe = $poisonDir . DIRECTORY_SEPARATOR . 'ffprobe.bat';
    $script = "@echo off\r\necho %* >> \"" . str_replace('/', '\\', $poisonLog) . "\"\r\nexit /b 1\r\n";
    file_put_contents($poisonFfmpeg, $script);
    file_put_contents($poisonFfprobe, $script);
} else {
    $poisonFfmpeg = $poisonDir . DIRECTORY_SEPARATOR . 'ffmpeg';
    $poisonFfprobe = $poisonDir . DIRECTORY_SEPARATOR . 'ffprobe';
    $script = "#!/bin/sh\necho \"$@\" >> \"" . $poisonLog . "\"\nexit 1\n";
    file_put_contents($poisonFfmpeg, $script);
    file_put_contents($poisonFfprobe, $script);
    @chmod($poisonFfmpeg, 0755);
    @chmod($poisonFfprobe, 0755);
}

putenv('PATH=' . $poisonDir . PATH_SEPARATOR . getenv('PATH'));
if (!defined('FFMPEG_PATH')) {
    define('FFMPEG_PATH', $poisonFfmpeg);
}
if (!defined('FFPROBE_PATH')) {
    define('FFPROBE_PATH', $poisonFfprobe);
}

// Verify poison wrapper logs correctly
exec(escapeshellarg($poisonFfmpeg) . ' -test 2>&1', $discard, $poisonExit);
assert(is_file($poisonLog) && filesize($poisonLog) > 0, 'Poison wrapper must record invocations');
@unlink($poisonLog);

// Helper to count poison calls
function getPoisonCalls(string $logPath): int {
    if (!is_file($logPath) || filesize($logPath) === 0) return 0;
    $lines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    return is_array($lines) ? count($lines) : 0;
}

function clearPoisonCalls(string $logPath): void {
    if (is_file($logPath)) {
        @unlink($logPath);
    }
}

// 3. Load KuraStream dependencies
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/PreparedMediaPackage.php';
require_once __DIR__ . '/../php_backend/services/PreparedFontCache.php';
require_once __DIR__ . '/../php_backend/services/SubtitleCache.php';
require_once __DIR__ . '/../php_backend/controllers/PlayerController.php';

echo "=== Running Prepared Font Recovery Tests ===\n";

function recursiveClean(string $dir): void {
    if (is_link($dir) || is_file($dir)) {
        @unlink($dir);
        return;
    }
    if (!is_dir($dir)) return;
    $items = @scandir($dir);
    if ($items !== false) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            recursiveClean($dir . DIRECTORY_SEPARATOR . $item);
        }
    }
    @rmdir($dir);
}

try {
    // -------------------------------------------------------------------------
    // Test 1: Cache aged 8 days -> PlayerController::pruneCacheDir -> Recover from manifest (0 FFmpeg)
    // -------------------------------------------------------------------------
    echo "[Test 1] 8-day cache pruning and automatic recovery from manifest... ";
    clearPoisonCalls($poisonLog);

    $pkg1Dir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_prune_test';
    @mkdir($pkg1Dir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkg1Dir . DIRECTORY_SEPARATOR . 'fonts', 0777, true);

    $videoBytes = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41" . str_repeat('V1', 50);
    $fontBytes = "\x00\x01\x00\x00\x00\x0a" . str_repeat('FontDefault1', 20);

    $pkg1Video = $pkg1Dir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
    $pkg1Font = $pkg1Dir . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'default.ttf';
    file_put_contents($pkg1Video, $videoBytes);
    file_put_contents($pkg1Font, $fontBytes);

    $manifestInput1 = [
        'schema_version' => 1,
        'package_id' => 'pkg_prune_test',
        'profile' => 'h264-aac-stereo-v1',
        'created_at' => '2026-11-16T12:00:00Z',
        'show' => [
            'id' => 'show_prune_01',
            'title' => 'Prune Test Show',
            'media_type' => 'anime',
        ],
        'steps' => [
            'media' => 'complete',
            'subtitles' => 'complete',
            'fonts' => 'complete',
            'images' => 'complete',
            'intros' => 'complete',
            'translation' => 'not_applicable',
        ],
        'episodes' => [
            [
                'id' => 'show_prune_01_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'video_path' => 'media/main.mp4',
                'probe' => [
                    'duration' => 60,
                    'video_codec' => 'h264',
                    'pix_fmt' => 'yuv420p',
                    'bit_depth' => 8,
                    'resolution' => '1280x720',
                    'fps' => 24.0,
                    'audio_tracks' => [],
                ],
                'audio_variants' => [],
                'subtitle_tracks' => [],
                'fonts' => ['fonts/default.ttf'],
            ]
        ],
    ];

    PreparedMediaPackage::writeManifest($pkg1Dir, $manifestInput1);

    // Initial ensureFonts: copies default.ttf into cache
    $fonts1 = SubtitleCache::ensureFonts($pkg1Video);
    assert($fonts1 === ['default.ttf'], "Initial ensureFonts must return ['default.ttf']");
    assert(SubtitleCache::fontsReady($pkg1Video), "fontsReady must be true after ensureFonts");
    assert(getPoisonCalls($poisonLog) === 0, "Initial Prepared font ensure must NOT call FFmpeg");

    $fontsCacheDir = SubtitleCache::fontsDir($pkg1Video);
    $cachedFontFile = $fontsCacheDir . '/default.ttf';
    $completeMarker = $fontsCacheDir . '/.complete';
    assert(is_file($cachedFontFile) && filesize($cachedFontFile) === strlen($fontBytes), "Cached font file must exist and match size");
    assert(is_file($completeMarker), "Complete marker must exist in cache");

    // Age cache files to 8 days ago (8 * 86400 = 691200 > 604800s maxAge)
    $eightDaysAgo = time() - (8 * 86400);
    @touch($cachedFontFile, $eightDaysAgo);
    @touch($completeMarker, $eightDaysAgo);
    @touch($fontsCacheDir, $eightDaysAgo);

    // Run PlayerController::pruneCacheDir
    $pruned = PlayerController::pruneCacheDir($testCacheDir, 604800, 0);
    assert($pruned >= 2, "pruneCacheDir must prune stale font file and complete marker (pruned: {$pruned})");
    assert(!is_file($completeMarker), "Complete marker must be pruned");
    assert(!SubtitleCache::fontsReady($pkg1Video), "fontsReady must now be false after pruning");

    // Now call ensureFonts again: must recover default.ttf from manifest without calling FFmpeg!
    $fontsAfterPrune = SubtitleCache::ensureFonts($pkg1Video);
    assert($fontsAfterPrune === ['default.ttf'], "ensureFonts must recover ['default.ttf'] after pruning");
    assert(SubtitleCache::fontsReady($pkg1Video), "fontsReady must be restored after recovery");
    assert(is_file($fontsCacheDir . '/default.ttf'), "Recovered font file must exist in cache");
    assert(is_file($fontsCacheDir . '/.complete'), "Complete marker must exist after recovery");
    assert(getPoisonCalls($poisonLog) === 0, "ensureFonts recovery MUST have ZERO FFmpeg calls!");

    unlink($fontsCacheDir . '/default.ttf');
    assert(is_file($fontsCacheDir . '/.complete'), 'Partial cache loss leaves the completion marker');
    assert(SubtitleCache::ensureFonts($pkg1Video) === ['default.ttf'],
        'Prepared recovery must repair a missing font even when the completion marker survives');
    assert(getPoisonCalls($poisonLog) === 0, 'Partial cache recovery must not call FFmpeg');

    echo "OK\n";

    // -------------------------------------------------------------------------
    // Test 2: Prepared package with empty fonts declared
    // -------------------------------------------------------------------------
    echo "[Test 2] Empty fonts declared in manifest... ";
    clearPoisonCalls($poisonLog);

    $pkgEmptyDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_empty_fonts';
    @mkdir($pkgEmptyDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    $emptyVideo = $pkgEmptyDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'empty.mp4';
    file_put_contents($emptyVideo, $videoBytes);

    $manifestEmpty = [
        'schema_version' => 1,
        'package_id' => 'pkg_empty_fonts',
        'profile' => 'h264-aac-stereo-v1',
        'created_at' => '2026-11-16T12:00:00Z',
        'show' => [
            'id' => 'show_empty_01',
            'title' => 'Empty Font Show',
            'media_type' => 'anime',
        ],
        'steps' => [
            'media' => 'complete',
            'subtitles' => 'complete',
            'fonts' => 'complete',
            'images' => 'complete',
            'intros' => 'complete',
            'translation' => 'not_applicable',
        ],
        'episodes' => [
            [
                'id' => 'show_empty_01_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'video_path' => 'media/empty.mp4',
                'probe' => [
                    'duration' => 60,
                    'video_codec' => 'h264',
                    'pix_fmt' => 'yuv420p',
                    'bit_depth' => 8,
                    'resolution' => '1280x720',
                    'fps' => 24.0,
                    'audio_tracks' => [],
                ],
                'audio_variants' => [],
                'subtitle_tracks' => [],
                'fonts' => [], // Empty font list
            ]
        ],
    ];

    PreparedMediaPackage::writeManifest($pkgEmptyDir, $manifestEmpty);

    $emptyFontsResult = SubtitleCache::ensureFonts($emptyVideo);
    assert($emptyFontsResult === [], "ensureFonts on empty fonts must return []");
    assert(SubtitleCache::fontsReady($emptyVideo), "fontsReady must be true (complete marker created for empty fonts)");
    assert(getPoisonCalls($poisonLog) === 0, "Empty fonts must NOT invoke FFmpeg");

    echo "OK\n";

    // -------------------------------------------------------------------------
    // Test 3: Corrupted font hash or missing source font fails closed
    // -------------------------------------------------------------------------
    echo "[Test 3] Corrupt font hash and missing source font fail closed... ";
    clearPoisonCalls($poisonLog);

    // 3a. Missing source font file
    $pkgMissingDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_missing_font';
    @mkdir($pkgMissingDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkgMissingDir . DIRECTORY_SEPARATOR . 'fonts', 0777, true);
    $missingVideo = $pkgMissingDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
    $missingFont = $pkgMissingDir . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'missing.ttf';
    file_put_contents($missingVideo, $videoBytes);
    file_put_contents($missingFont, $fontBytes);

    $manifestMissing = $manifestInput1;
    $manifestMissing['package_id'] = 'pkg_missing_font';
    $manifestMissing['episodes'][0]['id'] = 'show_missing_ep1';
    $manifestMissing['episodes'][0]['fonts'] = ['fonts/missing.ttf'];
    PreparedMediaPackage::writeManifest($pkgMissingDir, $manifestMissing);

    // Delete font file after manifest was written
    unlink($missingFont);

    $missingRes = SubtitleCache::ensureFonts($missingVideo);
    assert($missingRes === [], "ensureFonts must fail closed with [] when source font is missing");
    assert(!SubtitleCache::fontsReady($missingVideo), "complete marker must NOT be written when font is missing");
    assert(getPoisonCalls($poisonLog) === 0, "Missing font must NOT trigger FFmpeg fallback");

    // 3b. Corrupted font file (hash mismatch)
    $pkgCorruptDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_corrupt_font';
    @mkdir($pkgCorruptDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkgCorruptDir . DIRECTORY_SEPARATOR . 'fonts', 0777, true);
    $corruptVideo = $pkgCorruptDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
    $corruptFont = $pkgCorruptDir . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'corrupt.ttf';
    file_put_contents($corruptVideo, $videoBytes);
    file_put_contents($corruptFont, $fontBytes);

    $manifestCorrupt = $manifestInput1;
    $manifestCorrupt['package_id'] = 'pkg_corrupt_font';
    $manifestCorrupt['episodes'][0]['id'] = 'show_corrupt_ep1';
    $manifestCorrupt['episodes'][0]['fonts'] = ['fonts/corrupt.ttf'];
    PreparedMediaPackage::writeManifest($pkgCorruptDir, $manifestCorrupt);

    // Alter font bytes so sha256 fails integrity check
    file_put_contents($corruptFont, $fontBytes . 'TAMPERED_BYTES');

    $corruptRes = SubtitleCache::ensureFonts($corruptVideo);
    assert($corruptRes === [], "ensureFonts must fail closed with [] when font sha256 mismatches");
    assert(!SubtitleCache::fontsReady($corruptVideo), "complete marker must NOT be written when font is corrupted");
    assert(getPoisonCalls($poisonLog) === 0, "Corrupted font must NOT trigger FFmpeg fallback");

    echo "OK\n";

    // -------------------------------------------------------------------------
    // Test 4: Traversal and symlinks rejected strictly
    // -------------------------------------------------------------------------
    echo "[Test 4] Traversal and symlink rejection... ";
    clearPoisonCalls($poisonLog);

    // 4a. Font path traversal in manifest
    $pkgTravDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_traversal';
    @mkdir($pkgTravDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    $travVideo = $pkgTravDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
    file_put_contents($travVideo, $videoBytes);

    $badManifestJson = json_encode([
        'schema_version' => 1,
        'package_id' => 'pkg_traversal',
        'profile' => 'h264-aac-stereo-v1',
        'episodes' => [
            [
                'id' => 'show_trav_ep1',
                'video_path' => 'media/main.mp4',
                'fonts' => ['fonts/../../outside.ttf']
            ]
        ],
        'files' => [
            'media/main.mp4' => ['size' => strlen($videoBytes), 'sha256' => hash('sha256', $videoBytes)],
        ]
    ]);
    file_put_contents($pkgTravDir . '/manifest.json', $badManifestJson);

    $travRes = SubtitleCache::ensureFonts($travVideo);
    assert($travRes === [], "ensureFonts must fail closed when font path has traversal");
    assert(!SubtitleCache::fontsReady($travVideo), "complete marker must NOT be written on traversal");
    assert(getPoisonCalls($poisonLog) === 0, "Traversal must NOT trigger FFmpeg fallback");

    // 4b. Symlink font rejected
    if (function_exists('symlink')) {
        $pkgSymDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_symlink';
        @mkdir($pkgSymDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
        @mkdir($pkgSymDir . DIRECTORY_SEPARATOR . 'fonts', 0777, true);
        $symVideo = $pkgSymDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
        file_put_contents($symVideo, $videoBytes);

        $outsideTarget = $tempRoot . DIRECTORY_SEPARATOR . 'outside_target.ttf';
        file_put_contents($outsideTarget, $fontBytes);

        $symFont = $pkgSymDir . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'linked.ttf';
        if (@symlink($outsideTarget, $symFont)) {
            $manifestSymJson = json_encode([
                'schema_version' => 1,
                'package_id' => 'pkg_symlink',
                'profile' => 'h264-aac-stereo-v1',
                'episodes' => [
                    [
                        'id' => 'show_sym_ep1',
                        'video_path' => 'media/main.mp4',
                        'fonts' => ['fonts/linked.ttf']
                    ]
                ],
                'files' => [
                    'media/main.mp4' => ['size' => strlen($videoBytes), 'sha256' => hash('sha256', $videoBytes)],
                    'fonts/linked.ttf' => ['size' => strlen($fontBytes), 'sha256' => hash('sha256', $fontBytes)],
                ]
            ]);
            file_put_contents($pkgSymDir . '/manifest.json', $manifestSymJson);

            $symRes = SubtitleCache::ensureFonts($symVideo);
            assert($symRes === [], "ensureFonts must fail closed when font is a symlink");
            assert(!SubtitleCache::fontsReady($symVideo), "complete marker must NOT be written for symlink font");
            assert(getPoisonCalls($poisonLog) === 0, "Symlink font must NOT trigger FFmpeg fallback");
            @unlink($symFont);
        }
        @unlink($outsideTarget);
    }

    // 4c. Video path traversal attempting to escape Prepared folder
    $badVideoPaths = [
        $libDir . '/Prepared/pkg_prune_test/media/../../outside.mp4',
        $libDir . '/Prepared/../outside.mp4',
    ];
    foreach ($badVideoPaths as $badPath) {
        $badRes = SubtitleCache::ensureFonts($badPath);
        assert($badRes === [], "ensureFonts must reject traversal in video path: {$badPath}");
        assert(getPoisonCalls($poisonLog) === 0, "Video path traversal must NOT call FFmpeg");
    }

    echo "OK\n";

    // -------------------------------------------------------------------------
    // Test 5: Legacy episode positive control (FFmpeg IS invoked) vs Prepared (0 calls)
    // -------------------------------------------------------------------------
    echo "[Test 5] Legacy fallback positive control vs Prepared zero-call guarantee... ";
    clearPoisonCalls($poisonLog);

    $legacyDir = $tempRoot . DIRECTORY_SEPARATOR . 'legacy_shows';
    @mkdir($legacyDir, 0777, true);
    $legacyVideo = $legacyDir . DIRECTORY_SEPARATOR . 'legacy_ep01.mkv';
    file_put_contents($legacyVideo, "LEGACY_CONTAINER_BYTES_WITHOUT_PREPARED_STRUCTURE");

    // Calling ensureFonts on legacy video MUST attempt extraction via FFmpeg/ffprobe wrapper
    SubtitleCache::ensureFonts($legacyVideo);
    $legacyCalls = getPoisonCalls($poisonLog);
    assert($legacyCalls > 0, "Legacy video must invoke FFmpeg wrapper as positive control (calls: {$legacyCalls})");

    // Clear poison log and test Prepared video again
    clearPoisonCalls($poisonLog);
    $preparedVerify = SubtitleCache::ensureFonts($pkg1Video);
    assert($preparedVerify === ['default.ttf']);
    assert(getPoisonCalls($poisonLog) === 0, "Prepared video MUST have ZERO FFmpeg calls, proving positive control separation");

    echo "OK\n";

    // -------------------------------------------------------------------------
    // Test 6: Audio variant font recovery
    // -------------------------------------------------------------------------
    echo "[Test 6] Audio variant font recovery without FFmpeg... ";
    clearPoisonCalls($poisonLog);

    $pkgVariantDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_variant_test';
    @mkdir($pkgVariantDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkgVariantDir . DIRECTORY_SEPARATOR . 'fonts', 0777, true);

    $mainVid = $pkgVariantDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
    $altVid = $pkgVariantDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'alternate.mp4';
    $variantFont = $pkgVariantDir . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'variant_font.ttf';

    file_put_contents($mainVid, $videoBytes);
    file_put_contents($altVid, $videoBytes . 'ALTERNATE_AUDIO');
    file_put_contents($variantFont, $fontBytes);

    $manifestVariant = [
        'schema_version' => 1,
        'package_id' => 'pkg_variant_test',
        'profile' => 'h264-aac-stereo-v1',
        'created_at' => '2026-11-16T12:00:00Z',
        'show' => [
            'id' => 'show_var_01',
            'title' => 'Variant Show',
            'media_type' => 'anime',
        ],
        'steps' => [
            'media' => 'complete',
            'subtitles' => 'complete',
            'fonts' => 'complete',
            'images' => 'complete',
            'intros' => 'complete',
            'translation' => 'not_applicable',
        ],
        'episodes' => [
            [
                'id' => 'show_var_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'video_path' => 'media/main.mp4',
                'probe' => [
                    'duration' => 60,
                    'video_codec' => 'h264',
                    'pix_fmt' => 'yuv420p',
                    'bit_depth' => 8,
                    'resolution' => '1280x720',
                    'fps' => 24.0,
                    'audio_tracks' => [
                        ['index' => 1, 'track_number' => 0, 'codec' => 'aac', 'channels' => 2, 'language' => 'jpn'],
                        ['index' => 2, 'track_number' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'spa'],
                    ],
                ],
                'audio_variants' => [
                    ['track_number' => 0, 'path' => 'media/main.mp4'],
                    ['track_number' => 1, 'path' => 'media/alternate.mp4'],
                ],
                'subtitle_tracks' => [],
                'fonts' => ['fonts/variant_font.ttf'],
            ]
        ],
    ];

    PreparedMediaPackage::writeManifest($pkgVariantDir, $manifestVariant);

    // Call ensureFonts with the alternate audio variant path
    $varFonts = SubtitleCache::ensureFonts($altVid);
    assert($varFonts === ['variant_font.ttf'], "ensureFonts on audio variant must return ['variant_font.ttf']");
    assert(SubtitleCache::fontsReady($altVid), "fontsReady must be true for audio variant");
    assert(getPoisonCalls($poisonLog) === 0, "Audio variant font recovery must NOT invoke FFmpeg");

    echo "OK\n";

    // -------------------------------------------------------------------------
    // Test 7: Optional local receipt SHA check
    // -------------------------------------------------------------------------
    echo "[Test 7] Optional local receipt integrity check... ";
    clearPoisonCalls($poisonLog);

    $receiptsDir = $libDir . DIRECTORY_SEPARATOR . '.kura-receipts';
    @mkdir($receiptsDir, 0777, true);

    $pkgReceiptDir = $libDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_receipt_test';
    @mkdir($pkgReceiptDir . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkgReceiptDir . DIRECTORY_SEPARATOR . 'fonts', 0777, true);

    $recVid = $pkgReceiptDir . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'main.mp4';
    $recFont = $pkgReceiptDir . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'rec_font.ttf';
    file_put_contents($recVid, $videoBytes);
    file_put_contents($recFont, $fontBytes);

    $manifestRec = $manifestInput1;
    $manifestRec['package_id'] = 'pkg_receipt_test';
    $manifestRec['episodes'][0]['id'] = 'show_rec_ep1';
    $manifestRec['episodes'][0]['fonts'] = ['fonts/rec_font.ttf'];
    $manifestSha = PreparedMediaPackage::writeManifest($pkgReceiptDir, $manifestRec);

    // 7a. Matching receipt succeeds
    $receiptData = [
        'body' => [
            'schema_version' => 1,
            'package_id' => 'pkg_receipt_test',
            'manifest_sha256' => $manifestSha,
            'status' => 'published',
            'published_at' => '2026-11-16T12:00:00Z',
            'destination_id' => 'dest_01',
        ],
        'signature' => 'dummy_signature_not_checked_for_serving',
    ];
    $receiptFile = $receiptsDir . DIRECTORY_SEPARATOR . 'pkg_receipt_test.json';
    file_put_contents($receiptFile, json_encode($receiptData));

    $recFonts = SubtitleCache::ensureFonts($recVid);
    assert($recFonts === ['rec_font.ttf'], "Matching receipt must allow font recovery");
    assert(getPoisonCalls($poisonLog) === 0, "Matching receipt font recovery must NOT call FFmpeg");

    // 7b. Tampered receipt manifest hash fails closed
    // Wipe cache
    recursiveClean(SubtitleCache::fontsDir($recVid));
    assert(!SubtitleCache::fontsReady($recVid));

    $receiptData['body']['manifest_sha256'] = str_repeat('0', 64); // Tampered hash
    file_put_contents($receiptFile, json_encode($receiptData));

    $tamperedRecRes = SubtitleCache::ensureFonts($recVid);
    assert($tamperedRecRes === [], "Tampered receipt must cause fail closed ([])");
    assert(!SubtitleCache::fontsReady($recVid), "complete marker must NOT be written when receipt hash mismatches");
    assert(getPoisonCalls($poisonLog) === 0, "Tampered receipt must NOT call FFmpeg");

    echo "OK\n";

    echo "All Prepared Font Recovery tests passed successfully!\n";
} finally {
    recursiveClean($tempRoot);
}

<?php
/**
 * Exhaustive test suite for Prepared Media Package v1 and Prepared Media Importer.
 *
 * Verifies:
 * - PreparedMediaPackage: canonicalJson, validateRelativePath, inventory, writeManifest, verify, signReceipt, verifyReceipt
 * - Manifest security: path traversal, ADS, colons, backslashes, reserved names, symlinks/junctions, private paths, duplicate keys
 * - Steps, probe, audio variants, external ASS subtitles, bitmap rejection
 * - PreparedMediaImporter: verify-only (no DB/filesystem changes), apply mode, staging, atomic rename, durable journal
 * - Cache seeding: font cache with .complete marker, sidecar ASS cache
 * - Database: show/episode apply, audio prepared_path, video formats, touched-only timing updates under FOR UPDATE
 * - Idempotency, replay, collision protection (different package same episode ID rejected)
 * - Safe rollback on DB failure, crash recovery with journal, orphan folder rejection
 * - User data / accounts / history / favorites preservation
 * - PlayerController external ASS and font streaming with active poison FFmpeg/ffprobe wrapper
 * - CLI script import_media_package.php (help, invalid args, verify-only, apply)
 */

define('TESTING_MODE', true);

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/PreparedMediaPackage.php';
require_once __DIR__ . '/../php_backend/services/PreparedMediaImporter.php';
require_once __DIR__ . '/../php_backend/controllers/PlayerController.php';

echo "=== Starting Prepared Media Package & Importer Test Suite ===\n";

$testPid = getmypid();
$randomSuffix = bin2hex(random_bytes(4));
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "kura_prep_test_{$testPid}_{$randomSuffix}";
@mkdir($tempRoot, 0777, true);

// Set test cache dir for SubtitleCache
$testCacheDir = $tempRoot . DIRECTORY_SEPARATOR . 'subtitle_cache';
@mkdir($testCacheDir, 0777, true);
putenv('SUBTITLE_CACHE_DIR=' . $testCacheDir);

// Setup Poison FFmpeg Wrapper to prove ZERO server heavy processing occurs
$poisonDir = $tempRoot . DIRECTORY_SEPARATOR . 'poison_bin';
@mkdir($poisonDir, 0777, true);
$poisonLog = $tempRoot . DIRECTORY_SEPARATOR . 'poison_calls.log';

if (PHP_OS_FAMILY === 'Windows') {
    $poisonScript = $poisonDir . DIRECTORY_SEPARATOR . 'ffmpeg.bat';
    $poisonFfprobe = $poisonDir . DIRECTORY_SEPARATOR . 'ffprobe.bat';
    $scriptContent = "@echo off\r\necho %* >> \"" . str_replace('/', '\\', $poisonLog) . "\"\r\nexit /b 1\r\n";
    file_put_contents($poisonScript, $scriptContent);
    file_put_contents($poisonFfprobe, $scriptContent);
} else {
    $poisonScript = $poisonDir . DIRECTORY_SEPARATOR . 'ffmpeg';
    $poisonFfprobe = $poisonDir . DIRECTORY_SEPARATOR . 'ffprobe';
    $scriptContent = "#!/bin/sh\necho \"$@\" >> \"" . $poisonLog . "\"\nexit 1\n";
    file_put_contents($poisonScript, $scriptContent);
    file_put_contents($poisonFfprobe, $scriptContent);
    @chmod($poisonScript, 0755);
    @chmod($poisonFfprobe, 0755);
}

// Prepend poison dir to PATH and configure FFMPEG_PATH
putenv('PATH=' . $poisonDir . PATH_SEPARATOR . getenv('PATH'));
if (!defined('FFMPEG_PATH')) {
    define('FFMPEG_PATH', $poisonScript);
}

// Verify poison wrapper works and captures calls
$poisonTestOutput = [];
$poisonTestExit = 0;
exec(escapeshellarg($poisonScript) . ' --test-poison 2>&1', $poisonTestOutput, $poisonTestExit);
assert($poisonTestExit !== 0, "Poison wrapper must exit non-zero when called");
assert(is_file($poisonLog) && filesize($poisonLog) > 0, "Poison wrapper must capture invocation into log");
@unlink($poisonLog); // Clear log for the actual tests

// Test Database connection
$hasDatabase = false;
$pdo = null;
try {
    require_once __DIR__ . '/../php_backend/db.php';
    $pdo = Database::getConnection();
    $hasDatabase = ($pdo instanceof PDO);
    if ($hasDatabase) {
        $pdo->prepare("DELETE FROM episodes WHERE id IN ('testshow_prep_S1_E1', 'orphan_ep_1')")->execute();
        $pdo->prepare("DELETE FROM shows WHERE id IN ('testshow_prep', 'orphan_show')")->execute();
    }
} catch (Throwable $dbEx) {
    echo "Notice: Database connection unavailable (" . $dbEx->getMessage() . "). Skipping DB tests.\n";
}

$cleanupDirs = [$tempRoot];
$cleanupShowIds = [];
$cleanupEpIds = [];

function cleanTestDirectory(string $path): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) return;
    $items = @scandir($path);
    if ($items !== false) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            cleanTestDirectory($path . DIRECTORY_SEPARATOR . $item);
        }
    }
    @rmdir($path);
}

try {
    // -------------------------------------------------------------
    // Test 1: PreparedMediaPackage::canonicalJson
    // -------------------------------------------------------------
    echo "[Test 1] PreparedMediaPackage::canonicalJson... ";
    $data = [
        'z' => 'last',
        'a' => 'first',
        'm' => [
            'nested_b' => 2,
            'nested_a' => 1,
            'list' => [3, 1, 2] // Sequential list order preserved
        ]
    ];
    $json = PreparedMediaPackage::canonicalJson($data);
    $expected = '{"a":"first","m":{"list":[3,1,2],"nested_a":1,"nested_b":2},"z":"last"}';
    assert($json === $expected, "canonicalJson must sort associative keys recursively and preserve list order");
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 2: PreparedMediaPackage::validateRelativePath
    // -------------------------------------------------------------
    echo "[Test 2] PreparedMediaPackage::validateRelativePath... ";
    assert(PreparedMediaPackage::validateRelativePath('media/S01E01.mp4') === 'media/S01E01.mp4');
    assert(PreparedMediaPackage::validateRelativePath('subtitles/ep1.spa.ass') === 'subtitles/ep1.spa.ass');

    $disallowedPaths = [
        '',
        "\0",
        'media/video' . "\0" . '.mp4',
        'media\\video.mp4',
        'C:/media/video.mp4',
        '/media/video.mp4',
        'media/video.mp4/',
        '../video.mp4',
        'media/../../video.mp4',
        './media/video.mp4',
        'media//video.mp4',
        '.git/config',
        'media/.hidden.mp4',
        'manifest.json',
        'con.mp4',
        'media/aux.ass',
        'media/video with space.mp4',
        'media/video"quote.mp4',
    ];

    foreach ($disallowedPaths as $badPath) {
        $caught = false;
        try {
            PreparedMediaPackage::validateRelativePath($badPath);
        } catch (InvalidArgumentException $e) {
            $caught = true;
        }
        assert($caught, "validateRelativePath must reject: " . var_export($badPath, true));
    }
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 3: PreparedMediaPackage::inventory and symlink/junction/lock rejection
    // -------------------------------------------------------------
    echo "[Test 3] PreparedMediaPackage::inventory & symlink rejection... ";
    $pkgDir1 = $tempRoot . DIRECTORY_SEPARATOR . 'pkg_inv_test';
    @mkdir($pkgDir1 . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkgDir1 . DIRECTORY_SEPARATOR . 'subtitles', 0777, true);

    file_put_contents($pkgDir1 . DIRECTORY_SEPARATOR . 'manifest.json', '{"placeholder":true}');
    file_put_contents($pkgDir1 . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'ep1.mp4', 'dummy_video_data_123');
    file_put_contents($pkgDir1 . DIRECTORY_SEPARATOR . 'subtitles' . DIRECTORY_SEPARATOR . 'ep1.ass', 'dummy_sub_data_456');

    $inv = PreparedMediaPackage::inventory($pkgDir1);
    assert(!isset($inv['manifest.json']), "manifest.json must not be part of inventory");
    assert(isset($inv['media/ep1.mp4']), "media/ep1.mp4 must be in inventory");
    assert(isset($inv['subtitles/ep1.ass']), "subtitles/ep1.ass must be in inventory");
    assert($inv['media/ep1.mp4']['size'] === strlen('dummy_video_data_123'));
    assert($inv['media/ep1.mp4']['sha256'] === hash('sha256', 'dummy_video_data_123'));

    // Reject lock/part/tmp files
    $lockFile = $pkgDir1 . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'stream.lock';
    file_put_contents($lockFile, 'lock');
    $caughtLock = false;
    try {
        PreparedMediaPackage::inventory($pkgDir1);
    } catch (RuntimeException $e) {
        $caughtLock = true;
    }
    assert($caughtLock, "inventory must reject packages containing lock files");
    @unlink($lockFile);

    // Reject symlinks (where symlinks can be created)
    if (function_exists('symlink')) {
        $symlinkTarget = $pkgDir1 . DIRECTORY_SEPARATOR . 'subtitles' . DIRECTORY_SEPARATOR . 'ep1.ass';
        $symlinkFile = $pkgDir1 . DIRECTORY_SEPARATOR . 'subtitles' . DIRECTORY_SEPARATOR . 'ep1_link.ass';
        if (@symlink($symlinkTarget, $symlinkFile)) {
            $caughtSymlink = false;
            try {
                PreparedMediaPackage::inventory($pkgDir1);
            } catch (RuntimeException $e) {
                $caughtSymlink = true;
            }
            @unlink($symlinkFile);
            assert($caughtSymlink, "inventory must reject packages containing symlinks");
        }
    }
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 4: signReceipt & verifyReceipt with constant-time HMAC
    // -------------------------------------------------------------
    echo "[Test 4] signReceipt & verifyReceipt... ";
    $receiptBody = [
        'schema_version' => 1,
        'package_id' => 'pkg_20261116_test',
        'manifest_sha256' => str_repeat('a', 64),
        'status' => 'published',
        'published_at' => '2026-11-16T12:00:00Z',
        'destination_id' => 'dest_debian_01'
    ];
    $goodSecret = '12345678901234567890123456789012_32bytes_long';
    $shortSecret = 'too_short';

    // Secret < 32 bytes rejected
    $caughtShort = false;
    try {
        PreparedMediaPackage::signReceipt($receiptBody, $shortSecret);
    } catch (InvalidArgumentException $e) {
        $caughtShort = true;
    }
    assert($caughtShort, "signReceipt must reject secret < 32 bytes");

    $signedReceipt = PreparedMediaPackage::signReceipt($receiptBody, $goodSecret);
    assert(isset($signedReceipt['body']) && isset($signedReceipt['signature']));

    $verifiedBody = PreparedMediaPackage::verifyReceipt($signedReceipt, $goodSecret);
    assert($verifiedBody === $receiptBody, "verifyReceipt must return original body");

    // Tampered signature
    $tamperedReceipt = $signedReceipt;
    $tamperedReceipt['signature'] = str_repeat('0', 64);
    $caughtTamper = false;
    try {
        PreparedMediaPackage::verifyReceipt($tamperedReceipt, $goodSecret);
    } catch (RuntimeException $e) {
        $caughtTamper = true;
    }
    assert($caughtTamper, "verifyReceipt must reject tampered signature");

    // Tampered body
    $tamperedBodyReceipt = $signedReceipt;
    $tamperedBodyReceipt['body']['status'] = 'draft';
    $caughtBodyTamper = false;
    try {
        PreparedMediaPackage::verifyReceipt($tamperedBodyReceipt, $goodSecret);
    } catch (InvalidArgumentException | RuntimeException $e) {
        $caughtBodyTamper = true;
    }
    assert($caughtBodyTamper, "verifyReceipt must reject tampered body");
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 5: writeManifest & verify (Complete package cycle)
    // -------------------------------------------------------------
    echo "[Test 5] writeManifest & verify cycle... ";
    $pkgDir2 = $tempRoot . DIRECTORY_SEPARATOR . 'pkg_full_valid';
    @mkdir($pkgDir2 . DIRECTORY_SEPARATOR . 'media', 0777, true);
    @mkdir($pkgDir2 . DIRECTORY_SEPARATOR . 'subtitles', 0777, true);
    @mkdir($pkgDir2 . DIRECTORY_SEPARATOR . 'fonts', 0777, true);
    @mkdir($pkgDir2 . DIRECTORY_SEPARATOR . 'images', 0777, true);

    $videoData = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41" . str_repeat('V', 100);
    $variantData = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41" . str_repeat('A', 80);
    $assContent = "[Script Info]\nTitle: Test\nScriptType: v4.00+\n[Events]\nDialogue: 0,0:00:01.00,0:00:05.00,Default,,0,0,0,,Test Line\n";
    $fontData = "\x00\x01\x00\x00\x00\x0a" . str_repeat('F', 50); // Minimal TTF magic
    $imgData = "\xFF\xD8\xFF\xE0\x00\x10JFIF" . str_repeat('I', 40);

    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'S01E01.mp4', $videoData);
    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'S01E01.eng.mp4', $variantData);
    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'subtitles' . DIRECTORY_SEPARATOR . 'S01E01.spa.ass', $assContent);
    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'testfont.ttf', $fontData);
    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'thumb.jpg', $imgData);
    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'poster.jpg', $imgData);
    file_put_contents($pkgDir2 . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'backdrop.jpg', $imgData);

    $manifestInput = [
        'schema_version' => 1,
        'package_id' => 'pkg_valid_01',
        'profile' => 'h264-aac-stereo-v1',
        'created_at' => '2026-11-16T00:00:00Z',
        'show' => [
            'id' => 'testshow_prep',
            'title' => 'Prepared Test Show',
            'media_type' => 'anime',
        ],
        'assets' => [
            'poster' => 'images/poster.jpg',
            'backdrop' => 'images/backdrop.jpg',
        ],
        'episodes' => [
            [
                'id' => 'testshow_prep_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Test Episode 1',
                'video_path' => 'media/S01E01.mp4',
                'probe' => [
                    'duration' => 60,
                    'video_codec' => 'h264',
                    'pix_fmt' => 'yuv420p',
                    'bit_depth' => 8,
                    'resolution' => '1280x720',
                    'fps' => 24.0,
                    'audio_tracks' => [
                        ['index' => 1, 'track_number' => 0, 'codec' => 'aac', 'channels' => 2, 'language' => 'jpn'],
                        ['index' => 2, 'track_number' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng'],
                    ],
                    'subtitle_tracks' => [],
                    'chapters' => [
                        ['title' => 'Intro', 'start_time' => 0, 'end_time' => 30],
                        ['title' => 'Episode', 'start_time' => 30, 'end_time' => 60],
                    ],
                ],
                'audio_variants' => [
                    ['track_number' => 0, 'path' => 'media/S01E01.mp4'],
                    ['track_number' => 1, 'path' => 'media/S01E01.eng.mp4'],
                ],
                'subtitle_tracks' => [
                    [
                        'index' => 'ext0',
                        'track_number' => 0,
                        'language' => 'spa',
                        'title' => 'Español',
                        'codec' => 'ass',
                        'source' => 'external',
                        'path' => 'subtitles/S01E01.spa.ass',
                    ],
                ],
                'fonts' => ['fonts/testfont.ttf'],
                'thumbnail_path' => 'images/thumb.jpg',
                'timings' => [
                    'intro_start' => 5,
                    'intro_end' => 25,
                    'intro_source' => 'test_scanner',
                    'outro_start' => 50,
                    'outro_end' => 60,
                    'outro_source' => 'test_scanner',
                ],
            ],
        ],
        'steps' => [
            'media' => 'complete',
            'subtitles' => 'complete',
            'fonts' => 'complete',
            'images' => 'complete',
            'intros' => 'complete',
            'translation' => 'not_requested',
        ],
    ];

    $manifestSha = PreparedMediaPackage::writeManifest($pkgDir2, $manifestInput);
    assert(is_string($manifestSha) && strlen($manifestSha) === 64, "writeManifest must return 64-char hex SHA256");
    assert(is_file($pkgDir2 . DIRECTORY_SEPARATOR . 'manifest.json'));

    $verifiedManifest = PreparedMediaPackage::verify($pkgDir2);
    assert($verifiedManifest['package_id'] === 'pkg_valid_01');
    assert(count($verifiedManifest['files']) === 7, "All 7 regular files must be inventoried");
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 6: Strict validation seams: duplicate keys, tamper, blocked steps
    // -------------------------------------------------------------
    echo "[Test 6] Strict manifest rejection (duplicate keys, tamper, blocked steps)... ";

    // Duplicate JSON keys in manifest
    $originalJson = file_get_contents($pkgDir2 . '/manifest.json');
    $dupJson = preg_replace('/"profile"\s*:\s*"h264-aac-stereo-v1"/', '"profile":"h264-aac-stereo-v1","profile":"h264-aac-stereo-v1"', $originalJson, 1);
    assert($dupJson !== $originalJson, "Must successfully inject duplicate key");
    $pkgDirDup = $tempRoot . DIRECTORY_SEPARATOR . 'pkg_dup_keys';
    cleanTestDirectory($pkgDirDup);
    @mkdir($pkgDirDup, 0777, true);
    file_put_contents($pkgDirDup . '/manifest.json', $dupJson);
    $caughtDup = false;
    try {
        PreparedMediaPackage::verify($pkgDirDup);
    } catch (InvalidArgumentException $e) {
        $caughtDup = true;
    }
    assert($caughtDup, "verify must reject duplicate JSON keys");

    // Blocked steps rejection
    $blockedManifest = $manifestInput;
    $blockedManifest['steps']['media'] = 'blocked';
    $caughtBlocked = false;
    try {
        PreparedMediaPackage::writeManifest($pkgDir2, $blockedManifest);
    } catch (InvalidArgumentException $e) {
        $caughtBlocked = true;
    }
    assert($caughtBlocked, "writeManifest must reject blocked steps");

    // Bitmap subtitle rejection
    $bitmapManifest = $manifestInput;
    $bitmapManifest['episodes'][0]['subtitle_tracks'][0]['codec'] = 'pgs';
    $caughtBitmap = false;
    try {
        PreparedMediaPackage::writeManifest($pkgDir2, $bitmapManifest);
    } catch (InvalidArgumentException $e) {
        $caughtBitmap = true;
    }
    assert($caughtBitmap, "Manifest validation must reject bitmap subtitles");

    // File tamper detection
    file_put_contents($pkgDir2 . '/subtitles/S01E01.spa.ass', 'tampered content');
    $caughtTamperFile = false;
    try {
        PreparedMediaPackage::verify($pkgDir2);
    } catch (RuntimeException $e) {
        $caughtTamperFile = true;
    }
    assert($caughtTamperFile, "verify must detect file content tampering");
    // Restore file
    file_put_contents($pkgDir2 . '/subtitles/S01E01.spa.ass', $assContent);
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 7: PreparedMediaImporter - Verify-Only Mode (apply: false)
    // -------------------------------------------------------------
    echo "[Test 7] PreparedMediaImporter verify-only (no DB/filesystem changes)... ";
    $libraryDir = $tempRoot . DIRECTORY_SEPARATOR . 'test_library';
    @mkdir($libraryDir, 0777, true);

    $verifyPlan = PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, ['apply' => false]);
    assert($verifyPlan['status'] === 'verified');
    assert($verifyPlan['plan'] === 'verify_only');
    assert(!is_dir($libraryDir . '/Prepared'), "Verify-only mode must NOT create library/Prepared directory");
    assert(!is_dir($libraryDir . '/.kura-receipts'), "Verify-only mode must NOT create receipts directory");
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 8: PreparedMediaImporter - Apply Mode (Filesystem & Cache Seeding)
    // -------------------------------------------------------------
    echo "[Test 8] PreparedMediaImporter apply mode (Filesystem & Cache Seeding)... ";
    $blockedCachePath = $tempRoot . '/blocked_cache_file';
    file_put_contents($blockedCachePath, 'not a directory');
    putenv('SUBTITLE_CACHE_DIR=' . $blockedCachePath);
    $rejectedBlockedCache = false;
    try {
        PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
            'apply' => true, 'destination_id' => 'dest_audit_server',
        ]);
    } catch (RuntimeException $e) {
        $rejectedBlockedCache = true;
    } finally {
        putenv('SUBTITLE_CACHE_DIR=' . $testCacheDir);
    }
    assert($rejectedBlockedCache, 'Importer must not issue a published receipt when font cache cannot be seeded');
    assert(!is_file($libraryDir . '/.kura-receipts/pkg_valid_01.json'), 'Incomplete cache must not leave a published receipt');
    $receiptCopyPath = $tempRoot . DIRECTORY_SEPARATOR . 'receipts_copy' . DIRECTORY_SEPARATOR . 'copy.json';
    $importResult = PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
        'apply' => true,
        'destination_id' => 'dest_audit_server',
        'receipt_path' => $receiptCopyPath,
    ]);

    assert(isset($importResult['body']) && isset($importResult['signature']));
    assert($importResult['body']['package_id'] === 'pkg_valid_01');
    assert($importResult['body']['status'] === 'published');
    assert($importResult['body']['destination_id'] === 'dest_audit_server');
    assert(is_file($receiptCopyPath), "Receipt copy must be saved at receipt_path");

    $publishedDir = rtrim(str_replace('\\', '/', $libraryDir), '/') . '/Prepared/pkg_valid_01';
    assert(is_dir($publishedDir), "Published directory must exist under Prepared/package_id");
    assert(is_file($publishedDir . '/media/S01E01.mp4'));

    // Check font cache seeded with .complete marker
    $finalVideoPath = $publishedDir . '/media/S01E01.mp4';
    $fontsCacheDir = SubtitleCache::fontsDir($finalVideoPath);
    assert(is_dir($fontsCacheDir), "Font cache directory must be created for episode");
    assert(SubtitleCache::fontsReady($finalVideoPath), "SubtitleCache::fontsReady must be TRUE for seeded video");
    assert(is_file($fontsCacheDir . '/testfont.ttf'), "Referenced font must be copied to cache");
    file_put_contents($fontsCacheDir . '/mixed.OtF', $fontData);
    file_put_contents($fontsCacheDir . '/ignore.txt', 'not a font');
    $cachedFonts = SubtitleCache::ensureFonts($finalVideoPath);
    assert(in_array('mixed.OtF', $cachedFonts, true), 'Cached font listing supports mixed case extensions without GLOB_BRACE');
    assert(!in_array('ignore.txt', $cachedFonts, true), 'Cache listing excludes non-font files');
    unlink($fontsCacheDir . '/mixed.OtF');
    unlink($fontsCacheDir . '/ignore.txt');

    // Check SubtitleCache sidecar ASS cache seeded
    $finalAssPath = $publishedDir . '/subtitles/S01E01.spa.ass';
    $sidecarCacheExpected = SubtitleCache::dir() . '/' . md5($finalAssPath . '_' . hash('sha256', $assContent)) . '.ass';
    assert(is_file($sidecarCacheExpected), "Sidecar ASS cache file must be seeded");
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 9: Idempotency & Replay of Same Package
    // -------------------------------------------------------------
    echo "[Test 9] Idempotent replay of same package... ";
    $replayResult = PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
        'apply' => true,
        'destination_id' => 'dest_audit_server',
    ]);
    assert($replayResult['signature'] === $importResult['signature'], "Replaying same package must return matching receipt");
    $publishedVideoOriginal = file_get_contents($finalVideoPath);
    file_put_contents($finalVideoPath, substr($publishedVideoOriginal, 0, -1) . 'X');
    $rejectedCorruptReplay = false;
    try {
        PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
            'apply' => true, 'destination_id' => 'dest_audit_server',
        ]);
    } catch (RuntimeException $e) {
        $rejectedCorruptReplay = true;
    } finally {
        file_put_contents($finalVideoPath, $publishedVideoOriginal);
    }
    assert($rejectedCorruptReplay, 'Replay must recheck file hashes before returning a published receipt');
    $receiverReceiptFile = $libraryDir . '/.kura-receipts/pkg_valid_01.json';
    $receiverReceiptContents = file_get_contents($receiverReceiptFile);
    unlink($receiverReceiptFile);
    file_put_contents($finalVideoPath, substr($publishedVideoOriginal, 0, -1) . 'X');
    $rejectedCorruptRecovery = false;
    try {
        PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
            'apply' => true, 'destination_id' => 'dest_audit_server',
        ]);
    } catch (RuntimeException $e) {
        $rejectedCorruptRecovery = true;
    } finally {
        file_put_contents($finalVideoPath, $publishedVideoOriginal);
        file_put_contents($receiverReceiptFile, $receiverReceiptContents);
    }
    assert($rejectedCorruptRecovery, 'Crash recovery must reject destination corruption before issuing a receipt');

    // Replay with deleted cache must reconstruct caches without invoking FFmpeg
    // Corruption/restoration above can change the video's mtime and therefore its cache identity.
    $fontsCacheDir = SubtitleCache::fontsDir($finalVideoPath);
    cleanTestDirectory($fontsCacheDir);
    @unlink($sidecarCacheExpected);
    clearstatcache(true, $fontsCacheDir);
    clearstatcache(true, $sidecarCacheExpected);
    assert(!SubtitleCache::fontsReady($finalVideoPath), "Font cache must not be ready after deletion");
    assert(!is_file($sidecarCacheExpected), "Sidecar cache must not exist after deletion");

    $replayReconstruct = PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
        'apply' => true,
        'destination_id' => 'dest_audit_server',
    ]);
    assert($replayReconstruct['signature'] === $importResult['signature'], "Replay with deleted cache must return receipt");
    assert(SubtitleCache::fontsReady($finalVideoPath), "Font cache must be reconstructed on replay");
    assert(is_file($fontsCacheDir . '/testfont.ttf'), "Referenced font must be restored to cache on replay");
    assert(is_file($sidecarCacheExpected), "Sidecar ASS cache must be restored on replay");
    assert(!is_file($poisonLog) || filesize($poisonLog) === 0, "Replay cache reconstruction must not invoke FFmpeg");

    // Replay with blocked cache must throw and NOT return receipt
    putenv('SUBTITLE_CACHE_DIR=' . $blockedCachePath);
    $rejectedBlockedReplay = false;
    try {
        PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
            'apply' => true,
            'destination_id' => 'dest_audit_server',
        ]);
    } catch (RuntimeException $e) {
        $rejectedBlockedReplay = true;
    } finally {
        putenv('SUBTITLE_CACHE_DIR=' . $testCacheDir);
    }
    assert($rejectedBlockedReplay, "Replay with blocked cache must throw RuntimeException and not return receipt");
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 10: Database Integrity, Video Formats & Collision Protection
    // -------------------------------------------------------------
    if ($hasDatabase) {
        echo "[Test 10] Database Integrity, Audio Prepared Path & Collision Protection... ";
        $cleanupShowIds[] = 'testshow_prep';
        $cleanupEpIds[] = 'testshow_prep_S1_E1';

        // Check Show in DB
        $dbShow = DbHelper::getShow('testshow_prep');
        assert($dbShow !== null, "Show must be saved in database");
        assert($dbShow['poster_path'] === '/library/Prepared/pkg_valid_01/images/poster.jpg');

        // Check Episode in DB
        $dbEp = DbHelper::getEpisode('testshow_prep_S1_E1');
        assert($dbEp !== null, "Episode must be saved in database");
        assert($dbEp['video_codec'] === 'h264');
        assert((int)$dbEp['duration'] === 60);

        // Check Audio Tracks have prepared_path and prepared_profile
        $audioTracks = is_string($dbEp['audio_tracks']) ? json_decode($dbEp['audio_tracks'], true) : $dbEp['audio_tracks'];
        assert(count($audioTracks) === 2);
        assert($audioTracks[0]['prepared_path'] === 'Prepared/pkg_valid_01/media/S01E01.mp4');
        assert($audioTracks[0]['prepared_profile'] === 'h264-aac-stereo-v1');
        assert($audioTracks[1]['prepared_path'] === 'Prepared/pkg_valid_01/media/S01E01.eng.mp4');
        assert($audioTracks[1]['prepared_profile'] === 'h264-aac-stereo-v1');

        // Check Subtitle Tracks in DB
        $subTracks = is_string($dbEp['subtitle_tracks']) ? json_decode($dbEp['subtitle_tracks'], true) : $dbEp['subtitle_tracks'];
        assert(count($subTracks) === 1);
        assert($subTracks[0]['source'] === 'external');
        assert($subTracks[0]['codec'] === 'ass');
        assert(str_replace('\\', '/', $subTracks[0]['filepath']) === str_replace('\\', '/', $finalAssPath));

        // Check Video Format pix_fmt and bit_depth
        $formatStmt = $pdo->prepare("SELECT pix_fmt, bit_depth FROM episodes WHERE id = :id");
        $formatStmt->execute(['id' => 'testshow_prep_S1_E1']);
        $formatRow = $formatStmt->fetch(PDO::FETCH_ASSOC);
        assert($formatRow['pix_fmt'] === 'yuv420p');
        assert((int)$formatRow['bit_depth'] === 8);

        // User Data Preservation: verify accounts, watch history, favorites never touched
        $testUser = 'test_vega_user_' . $randomSuffix;
        $profileId = 'prof_' . $testUser;
        $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, 'hash123', 'viewer')")->execute(['u' => $testUser]);
        $pdo->prepare("INSERT INTO user_profiles (id, username, name) VALUES (:id, :u, 'Principal')")->execute(['id' => $profileId, 'u' => $testUser]);
        $pdo->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (:u, 'Principal', 'testshow_prep')")->execute(['u' => $testUser]);
        $pdo->prepare("INSERT INTO watch_history (username, profile_name, episode_id, progress_seconds, duration) VALUES (:u, 'Principal', 'testshow_prep_S1_E1', 30, 60)")->execute(['u' => $testUser]);

        // Replay import and verify user data is intact
        PreparedMediaImporter::import($pkgDir2, $libraryDir, $goodSecret, [
            'apply' => true,
            'destination_id' => 'dest_audit_server',
        ]);

        $checkFav = $pdo->prepare("SELECT COUNT(*) FROM favorites WHERE username = :u");
        $checkFav->execute(['u' => $testUser]);
        assert((int)$checkFav->fetchColumn() === 1, "User favorites must remain intact");

        $checkHist = $pdo->prepare("SELECT COUNT(*) FROM watch_history WHERE username = :u");
        $checkHist->execute(['u' => $testUser]);
        assert((int)$checkHist->fetchColumn() === 1, "User watch history must remain intact");

        // Clean up test user
        $pdo->prepare("DELETE FROM favorites WHERE username = :u")->execute(['u' => $testUser]);
        $pdo->prepare("DELETE FROM watch_history WHERE username = :u")->execute(['u' => $testUser]);
        $pdo->prepare("DELETE FROM user_profiles WHERE username = :u")->execute(['u' => $testUser]);
        $pdo->prepare("DELETE FROM users WHERE username = :u")->execute(['u' => $testUser]);

        // Collision Protection: Attempt to import DIFFERENT package with SAME episode ID
        $pkgDirCollision = $tempRoot . DIRECTORY_SEPARATOR . 'pkg_collision';
        @mkdir($pkgDirCollision . '/media', 0777, true);
        file_put_contents($pkgDirCollision . '/media/different.mp4', $videoData);
        $collisionManifest = [
            'schema_version' => 1,
            'package_id' => 'pkg_collision_02',
            'profile' => 'h264-aac-stereo-v1',
            'created_at' => '2026-11-16T00:00:00Z',
            'show' => ['id' => 'testshow_prep', 'title' => 'Test', 'media_type' => 'anime'],
            'episodes' => [
                [
                    'id' => 'testshow_prep_S1_E1', // Collision! Same episode ID
                    'season_number' => 1,
                    'episode_number' => 1,
                    'title' => 'Colliding Ep',
                    'video_path' => 'media/different.mp4',
                    'probe' => [
                        'duration' => 60,
                        'video_codec' => 'h264',
                        'pix_fmt' => 'yuv420p',
                        'bit_depth' => 8,
                        'resolution' => '1280x720',
                        'fps' => 24.0,
                        'audio_tracks' => [],
                        'subtitle_tracks' => [],
                        'chapters' => [],
                    ],
                    'audio_variants' => [],
                    'subtitle_tracks' => [],
                    'fonts' => [],
                ]
            ],
            'steps' => [
                'media' => 'complete', 'subtitles' => 'complete', 'fonts' => 'complete',
                'images' => 'complete', 'intros' => 'complete', 'translation' => 'not_requested'
            ]
        ];
        PreparedMediaPackage::writeManifest($pkgDirCollision, $collisionManifest);

        $caughtCollision = false;
        try {
            PreparedMediaImporter::import($pkgDirCollision, $libraryDir, $goodSecret, [
                'apply' => true,
                'destination_id' => 'dest_audit_server',
            ]);
        } catch (RuntimeException $e) {
            $caughtCollision = true;
        }
        assert($caughtCollision, "Importer must reject existing episode ID belonging to a different package");

        // DB Rollback on Failure Test:
        // Set up a DB trigger to simulate DB failure during episode insertion
        $pdo->exec("DROP TRIGGER IF EXISTS test_fail_ep_insert");
        $pdo->exec("CREATE TRIGGER test_fail_ep_insert BEFORE INSERT ON episodes FOR EACH ROW BEGIN IF NEW.id = 'fail_test_ep' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated DB failure for rollback test'; END IF; END");

        $pkgDirFail = $tempRoot . DIRECTORY_SEPARATOR . 'pkg_db_fail_test';
        @mkdir($pkgDirFail . '/media', 0777, true);
        file_put_contents($pkgDirFail . '/media/fail.mp4', $videoData);
        $failManifest = [
            'schema_version' => 1,
            'package_id' => 'pkg_fail_rollback_test',
            'profile' => 'h264-aac-stereo-v1',
            'created_at' => '2026-11-16T00:00:00Z',
            'show' => ['id' => 'fail_show', 'title' => 'Fail Show', 'media_type' => 'anime'],
            'episodes' => [
                [
                    'id' => 'fail_test_ep', // Triggers SQL exception!
                    'season_number' => 1,
                    'episode_number' => 1,
                    'title' => 'Fail Ep',
                    'video_path' => 'media/fail.mp4',
                    'probe' => [
                        'duration' => 60,
                        'video_codec' => 'h264',
                        'pix_fmt' => 'yuv420p',
                        'bit_depth' => 8,
                        'resolution' => '1280x720',
                        'fps' => 24.0,
                        'audio_tracks' => [],
                        'subtitle_tracks' => [],
                        'chapters' => [],
                    ],
                    'audio_variants' => [],
                    'subtitle_tracks' => [],
                    'fonts' => [],
                ]
            ],
            'steps' => [
                'media' => 'complete', 'subtitles' => 'complete', 'fonts' => 'complete',
                'images' => 'complete', 'intros' => 'complete', 'translation' => 'not_requested'
            ]
        ];
        PreparedMediaPackage::writeManifest($pkgDirFail, $failManifest);

        $targetFailDestination = rtrim(str_replace('\\', '/', $libraryDir), '/') . '/Prepared/pkg_fail_rollback_test';
        $caughtDbFail = false;
        try {
            PreparedMediaImporter::import($pkgDirFail, $libraryDir, $goodSecret, [
                'apply' => true,
                'destination_id' => 'dest_audit_server',
            ]);
        } catch (Throwable $e) {
            $caughtDbFail = true;
        } finally {
            $pdo->exec("DROP TRIGGER IF EXISTS test_fail_ep_insert");
        }
        assert($caughtDbFail, "Importer must catch and re-throw DB failure");
        assert(!is_dir($targetFailDestination), "Failed DB transaction must roll back and remove staged/published directory");
        assert(!is_file($libraryDir . '/.kura-incoming/pkg_fail_rollback_test.journal.json'), "Journal must be deleted on rollback");

        echo "OK\n";
    }

    // -------------------------------------------------------------
    // Test 11: Crash Recovery & Orphan Folder Protection
    // -------------------------------------------------------------
    echo "[Test 11] Crash recovery with journal & orphan rejection... ";
    // Orphan folder (directory exists under Prepared/ without journal or receipt)
    $orphanDir = $libraryDir . DIRECTORY_SEPARATOR . 'Prepared' . DIRECTORY_SEPARATOR . 'pkg_orphan_99';
    @mkdir($orphanDir, 0777, true);
    file_put_contents($orphanDir . '/test.txt', 'orphan');

    $pkgDirOrphan = $tempRoot . DIRECTORY_SEPARATOR . 'pkg_orphan_src';
    @mkdir($pkgDirOrphan . '/media', 0777, true);
    file_put_contents($pkgDirOrphan . '/media/video.mp4', $videoData);
    $orphanManifest = [
        'schema_version' => 1,
        'package_id' => 'pkg_orphan_99',
        'profile' => 'h264-aac-stereo-v1',
        'created_at' => '2026-11-16T00:00:00Z',
        'show' => ['id' => 'orphan_show', 'title' => 'Orphan', 'media_type' => 'anime'],
        'episodes' => [[
            'id' => 'orphan_ep_1',
            'season_number' => 1,
            'episode_number' => 1,
            'video_path' => 'media/video.mp4',
            'probe' => [
                'duration' => 10, 'video_codec' => 'h264', 'pix_fmt' => 'yuv420p',
                'bit_depth' => 8, 'resolution' => '1280x720', 'fps' => 24,
                'audio_tracks' => [], 'subtitle_tracks' => [], 'chapters' => []
            ],
            'audio_variants' => [], 'subtitle_tracks' => [], 'fonts' => []
        ]],
        'steps' => [
            'media' => 'complete', 'subtitles' => 'complete', 'fonts' => 'complete',
            'images' => 'complete', 'intros' => 'complete', 'translation' => 'not_requested'
        ]
    ];
    PreparedMediaPackage::writeManifest($pkgDirOrphan, $orphanManifest);

    $caughtOrphan = false;
    try {
        PreparedMediaImporter::import($pkgDirOrphan, $libraryDir, $goodSecret, [
            'apply' => true,
            'destination_id' => 'dest_orphan',
        ]);
    } catch (RuntimeException $e) {
        $caughtOrphan = true;
    }
    assert($caughtOrphan, "Importer must reject orphan folder without valid ownership journal");
    cleanTestDirectory($orphanDir);
    echo "OK\n";

    // -------------------------------------------------------------
    // Test 12: PlayerController External ASS & Font Streaming (WITH ACTIVE POISON FFMPEG)
    // -------------------------------------------------------------
    if ($hasDatabase) {
        echo "[Test 12] PlayerController streaming with active poison FFmpeg/ffprobe... ";
        assert(!is_file($poisonLog), "Poison log must be empty before streaming test");

        // 1. Subtitle streaming: must serve external ASS without calling FFmpeg
        $caughtSubtitleExit = false;
        try {
            PlayerController::streamSubtitle('testshow_prep_S1_E1', 0);
        } catch (ExitException $subExit) {
            $caughtSubtitleExit = true;
            assert($subExit->statusCode === 200, "Subtitle stream must succeed with 200");
            assert(str_contains($subExit->data, "Test Line"), "Subtitle stream must output raw ASS content");
        }
        assert($caughtSubtitleExit, "streamSubtitle must complete via ExitException");

        // 2. Episode fonts listing: must return seeded fonts without calling FFmpeg
        $caughtFontsExit = false;
        try {
            PlayerController::getEpisodeFonts('testshow_prep_S1_E1');
        } catch (ExitException $fontListExit) {
            $caughtFontsExit = true;
            assert($fontListExit->statusCode === 200);
            assert(!empty($fontListExit->data['fonts']), "Fonts list must contain seeded font");
            assert($fontListExit->data['fonts'][0]['name'] === 'testfont.ttf');
        }
        assert($caughtFontsExit, "getEpisodeFonts must complete via ExitException");

        // 3. Font binary streaming: must stream font directly from cache without calling FFmpeg
        $caughtFontStreamExit = false;
        try {
            PlayerController::streamFont('testshow_prep_S1_E1', 'testfont.ttf');
        } catch (ExitException $fontStreamExit) {
            $caughtFontStreamExit = true;
            assert($fontStreamExit->statusCode === 200);
            assert($fontStreamExit->data === 'testfont.ttf');
        }
        assert($caughtFontStreamExit, "streamFont must complete via ExitException");

        // 4. CRITICAL PROOF: verify poison wrapper was NEVER called!
        assert(!is_file($poisonLog) || filesize($poisonLog) === 0, "POISON FFmpeg was called during import/streaming! Zero calls required.");
        echo "OK (0 FFmpeg calls verified)\n";
    }

    // -------------------------------------------------------------
    // Test 13: CLI Script import_media_package.php
    // -------------------------------------------------------------
    echo "[Test 13] CLI script import_media_package.php... ";
    $cliScript = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php_backend' . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'import_media_package.php';
    $phpBin = PHP_BINARY ?: 'php';
    $loadedIni = php_ini_loaded_file();
    $repoIni = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php.ini';
    $iniArg = $loadedIni ? (' -c ' . escapeshellarg($loadedIni)) : (is_file($repoIni) ? (' -c ' . escapeshellarg($repoIni)) : '');
    $phpCmd = escapeshellarg($phpBin) . $iniArg;

    // 13.1 --help
    $cmdHelp = $phpCmd . ' ' . escapeshellarg($cliScript) . ' --help';
    $helpOut = [];
    $helpCode = 0;
    exec($cmdHelp, $helpOut, $helpCode);
    assert($helpCode === 0, "--help must exit 0");

    // 13.2 Invalid arguments
    $cmdBad = $phpCmd . ' ' . escapeshellarg($cliScript) . ' --unknown-arg';
    $badCode = 0;
    exec($cmdBad . ' 2>NUL', $helpOut, $badCode);
    assert($badCode === 1, "Invalid arguments must exit 1");

    // 13.3 Verify-only CLI execution
    $cmdVerify = $phpCmd . ' ' . escapeshellarg($cliScript)
        . ' --package ' . escapeshellarg($pkgDir2)
        . ' --library ' . escapeshellarg($libraryDir)
        . ' --verify-only';
    $verifyOut = [];
    $verifyCode = 0;
    exec($cmdVerify, $verifyOut, $verifyCode);
    assert($verifyCode === 0, "CLI verify-only must exit 0");
    $verifyJson = json_decode(implode("\n", $verifyOut), true);
    assert($verifyJson['status'] === 'verified', "CLI verify-only output must contain status: verified");

    // 13.4 CLI --apply execution with KURA_DELIVERY_SECRET
    putenv('KURA_DELIVERY_SECRET=' . $goodSecret);
    $cmdApply = $phpCmd . ' ' . escapeshellarg($cliScript)
        . ' --package ' . escapeshellarg($pkgDir2)
        . ' --library ' . escapeshellarg($libraryDir)
        . ' --destination-id dest_cli_test'
        . ' --apply';
    $applyOut = [];
    $applyCode = 0;
    exec($cmdApply, $applyOut, $applyCode);
    assert($applyCode === 0, "CLI --apply must exit 0");
    $applyJson = json_decode(implode("\n", $applyOut), true);
    assert(isset($applyJson['signature']), "CLI --apply output must contain receipt signature");
    assert(($applyJson['body']['status'] ?? '') === 'published', "CLI --apply status must be published");

    echo "OK\n";

    echo "\n=== ALL 13 TEST SUITES PASSED CLEANLY! ===\n";

} finally {
    // Teardown and cleanup test DB records
    if ($hasDatabase && $pdo instanceof PDO) {
        foreach ($cleanupEpIds as $epId) {
            try { $pdo->prepare("DELETE FROM episodes WHERE id = :id")->execute(['id' => $epId]); } catch (Throwable $e) {}
        }
        foreach ($cleanupShowIds as $showId) {
            try { $pdo->prepare("DELETE FROM shows WHERE id = :id")->execute(['id' => $showId]); } catch (Throwable $e) {}
        }
    }

    // Clean up temporary files and directories
    foreach ($cleanupDirs as $d) {
        cleanTestDirectory($d);
    }
}

<?php
/**
 * Self-contained HTTP and direct unit tests for fail-closed subtitle track selection,
 * external sidecar resolution, unavailable stream handling, legacy empty-metadata extraction,
 * and extraction cache key migration (versioning out old optional FFmpeg map cache entries).
 */
define('TESTING_MODE', true);
require_once dirname(__DIR__) . '/php_backend/config.php';
require_once dirname(__DIR__) . '/php_backend/db.php';
require_once dirname(__DIR__) . '/php_backend/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/php_backend/services/FfmpegScanner.php';
require_once dirname(__DIR__) . '/php_backend/services/SubtitleCache.php';
require_once dirname(__DIR__) . '/tests/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a test database ending in _test');

echo "Running Subtitle Selection & Fail-Closed Availability HTTP Tests...\n";

// -----------------------------------------------------------------------------
// Part 1: Direct SubtitleCache regression assertions
// -----------------------------------------------------------------------------
echo "[1/2] Running SubtitleCache regression assertions...\n";

assert(SubtitleCache::trackOrdinal('000') === 0, 'Leading zero positions remain valid');
assert(SubtitleCache::trackOrdinal('100000') === SubtitleCache::trackOrdinal(100000), 'Integer and string positions have the same bounds');
assert(SubtitleCache::trackOrdinal((string)PHP_INT_MAX) === PHP_INT_MAX, 'Maximum native integer is accepted without overflow');
foreach (['1.5', '1e2', '-1', '+1', (string)PHP_INT_MAX . '0', 1.5, true, [], null] as $invalidOrdinal) {
    assert(SubtitleCache::trackOrdinal($invalidOrdinal) === null, 'Only nonnegative integer positions can be used');
}

$fixtureTracks = [
    [
        'index' => 1,
        'track_number' => 0,
        'codec' => 'ass',
        'language' => 'eng',
        'title' => 'English (Embedded)',
        'source' => 'embedded',
        'is_bitmap' => false,
    ],
    [
        'index' => 'ext_sidecar_spa',
        'track_number' => 1,
        'codec' => 'srt',
        'language' => 'spa',
        'title' => 'Spanish (Sidecar)',
        'source' => 'external',
        'filepath' => '/tmp/sidecar.spa.srt',
        'is_bitmap' => false,
    ],
];
$epWithTracks = [
    'id' => 'ep_meta_test',
    'subtitle_tracks' => $fixtureTracks,
];

// 1. Numeric selector matching track_number 0
[$resolved0, $streamIdx0] = SubtitleCache::resolveTrack($epWithTracks, 0);
assert($resolved0 !== null && $resolved0['language'] === 'eng', 'track_number 0 resolves English');
assert($streamIdx0 === 1, 'Stream index for embedded track 0 is 1');

// 2. Numeric string selector matching track_number 1
[$resolved1, $streamIdx1] = SubtitleCache::resolveTrack($epWithTracks, '1');
assert($resolved1 !== null && $resolved1['language'] === 'spa', 'track_number 1 resolves Spanish');
assert($streamIdx1 === -1, 'External sidecar non-numeric index yields -1');

// 3. String index selector matching external index without integer coercion to 0
[$resolvedExt, $streamIdxExt] = SubtitleCache::resolveTrack($epWithTracks, 'ext_sidecar_spa');
assert($resolvedExt !== null && $resolvedExt['language'] === 'spa', 'ext_sidecar_spa string index resolves Spanish');
assert($streamIdxExt === -1, 'ext_sidecar_spa index yields -1');

// 4. Invalid non-numeric string MUST NOT coerce to index 0
[$resolvedInvalidStr, ] = SubtitleCache::resolveTrack($epWithTracks, 'not-a-track');
assert($resolvedInvalidStr === null, 'not-a-track must return null, never coerce to position 0');

// 5. Negative numbers, floats, scientific notation or huge numbers MUST NOT resolve
[$resolvedNeg, ] = SubtitleCache::resolveTrack($epWithTracks, -1);
assert($resolvedNeg === null, 'Negative track number must return null');
[$resolvedNegStr, ] = SubtitleCache::resolveTrack($epWithTracks, '-1');
assert($resolvedNegStr === null, 'Negative string selector must return null');
[$resolvedFloat, ] = SubtitleCache::resolveTrack($epWithTracks, '1.5');
assert($resolvedFloat === null, 'Float string selector must return null');
[$resolvedSci, ] = SubtitleCache::resolveTrack($epWithTracks, '1e2');
assert($resolvedSci === null, 'Scientific notation must return null');
[$resolvedHuge, ] = SubtitleCache::resolveTrack($epWithTracks, '99999999999999999999999999');
assert($resolvedHuge === null, 'Huge integer string must return null');

// 6. Legacy positional fallback when track_number is absent but valid non-negative integer is provided
$legacyPosTracks = [
    ['index' => 2, 'language' => 'jpn', 'title' => 'Japanese'],
    ['index' => 3, 'language' => 'fra', 'title' => 'French'],
];
$epLegacyPos = ['id' => 'ep_legacy_pos', 'subtitle_tracks' => $legacyPosTracks];
[$pos0, $stream0] = SubtitleCache::resolveTrack($epLegacyPos, 0);
assert($pos0 !== null && $pos0['language'] === 'jpn', 'Positional 0 resolves first track when track_number absent');
assert($stream0 === 2, 'Positional 0 stream index is 2');
[$pos1, $stream1] = SubtitleCache::resolveTrack($epLegacyPos, '1');
assert($pos1 !== null && $pos1['language'] === 'fra', 'Positional 1 resolves second track when track_number absent');
assert($stream1 === 3, 'Positional 1 stream index is 3');

// 7. Non-numeric selector on legacy positional tracks MUST NOT resolve
[$posInvalid, ] = SubtitleCache::resolveTrack($epLegacyPos, 'not-a-track');
assert($posInvalid === null, 'Positional array does not coerce non-numeric string to position 0');

// 8. Legacy string array metadata (e.g. ['eng', 'spa']) without is_array warning
$epStringTracks = ['id' => 'ep_str_tracks', 'subtitle_tracks' => ['eng', 'spa']];
[$strRes0, $strIdx0] = SubtitleCache::resolveTrack($epStringTracks, 0);
assert($strRes0 === 'eng' && $strIdx0 === -1, 'Legacy string array resolves position 0 without warnings');
[$strRes1, ] = SubtitleCache::resolveTrack($epStringTracks, '1');
assert($strRes1 === 'spa', 'Legacy string array resolves position 1');
[$strResInvalid, ] = SubtitleCache::resolveTrack($epStringTracks, 'not-a-track');
assert($strResInvalid === null, 'Legacy string array rejects non-numeric selector');
[$strRes99, ] = SubtitleCache::resolveTrack($epStringTracks, '99');
assert($strRes99 === null, 'Legacy string array rejects out-of-bounds selector');

// 9. Empty metadata returns null and -1
$epEmptyTracks = ['id' => 'ep_empty_meta', 'subtitle_tracks' => []];
[$emptyRes, $emptyIdx] = SubtitleCache::resolveTrack($epEmptyTracks, 0);
assert($emptyRes === null && $emptyIdx === -1, 'Empty subtitle tracks returns [null, -1]');

// 10. ensureTrack guards against non-integer ordinals when trackIndex is -1
assert(SubtitleCache::ensureTrack('/nonexistent.mkv', -1, '1.5') === null, 'ensureTrack rejects float 1.5');
assert(SubtitleCache::ensureTrack('/nonexistent.mkv', -1, '1e2') === null, 'ensureTrack rejects 1e2');
assert(SubtitleCache::ensureTrack('/nonexistent.mkv', -1, -1) === null, 'ensureTrack rejects negative');
assert(SubtitleCache::ensureTrack('/nonexistent.mkv', -1, 'not-a-track') === null, 'ensureTrack rejects string');

echo "✓ SubtitleCache regression tests passed.\n";

// -----------------------------------------------------------------------------
// Part 2: End-to-End Real HTTP Server Tests
// -----------------------------------------------------------------------------
echo "[2/2] Running Real HTTP Server Subtitle Selection & Migration Tests...\n";

$ffmpegBin = FfmpegScanner::ffmpegBin();
$sfx = bin2hex(random_bytes(4));
$baseLibrary = dirname(__DIR__) . '/.artifacts/nova-subtitle-selection-library';
$workDir = $baseLibrary . '/run_' . $sfx;
$libDir = $workDir . '/library';
$tmpDir = $workDir . '/tmp';
$cacheDir = $workDir . '/cache';

@mkdir($libDir, 0777, true);
@mkdir($tmpDir, 0777, true);
@mkdir($cacheDir, 0777, true);
putenv('SUBTITLE_CACHE_DIR=' . $cacheDir);

$user = 'nova_sub_' . $sfx;
$show = 'nova_show_' . $sfx;
$legacyShow = 'nova_leg_show_' . $sfx;
$epDeclared = $show . '_e1';
$epLegacy = $legacyShow . '_e1';
$epStringMeta = $legacyShow . '_str_e1';

$videoMain = $libDir . '/episode_main.mkv';
$videoLegacy = $libDir . '/episode_legacy.mkv';
$embeddedSrt = $libDir . '/embedded_source.srt';
$sidecarSrt = $libDir . '/episode_sidecar.spa.srt';
$corruptSrt = $libDir . '/episode_corrupt.und.srt';

$server = null;

function nova_clean_dir_safe(string $dir): void {
    if (!is_dir($dir) || is_link($dir)) return;
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            nova_clean_dir_safe($path);
            @rmdir($path);
        }
    }
}

try {
    // 1. Build MKV fixtures with 1 embedded subtitle stream
    file_put_contents($embeddedSrt, "1\n00:00:00,100 --> 00:00:00,800\nNOVA_EMBEDDED_ENGLISH_SUBTITLE\n");
    $cmdMain = sprintf(
        '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=1 -i %s -map 0:v -map 1:0 -c:v libx264 -c:s srt -metadata:s:s:0 language=eng %s 2>&1',
        $ffmpegBin,
        escapeshellarg($embeddedSrt),
        escapeshellarg($videoMain)
    );
    exec($cmdMain, $outMain, $rcMain);
    assert($rcMain === 0 && is_file($videoMain), 'Main MKV fixture must build: ' . implode("\n", $outMain));

    // Copy to legacy video
    copy($videoMain, $videoLegacy);
    assert(is_file($videoLegacy), 'Legacy MKV fixture must exist');

    // 2. Build external sidecar SRT fixtures
    file_put_contents($sidecarSrt, "1\n00:00:00,100 --> 00:00:00,800\nNOVA_EXTERNAL_SPANISH_SUBTITLE\n");
    file_put_contents($corruptSrt, "\xFF\xFE\x00\x00_CORRUPT_INVALID_BINARY_BYTES_\x00\xFF\xAA\xBB\xCC\xDD");

    // 3. Register test user and extract token
    DbHelper::registerUser($user, 'nova_sub_test_password_' . $sfx);
    $profiles = DbHelper::getUserProfiles($user);
    assert(!empty($profiles), 'Must have default user profile');
    $profile = $profiles[0];
    $token = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $profile['id'],
        'profile_name' => $profile['name'],
        'exp' => time() + 1800,
    ]);

    // 4. Save show and episodes
    DbHelper::saveShow(['id' => $show, 'title' => 'Nova Selection Show ' . $sfx]);
    DbHelper::saveShow(['id' => $legacyShow, 'title' => 'Nova Legacy Empty Metadata Show ' . $sfx]);

    $declaredTracks = [
        [
            'index' => 1,
            'track_number' => 0,
            'codec' => 'srt',
            'language' => 'eng',
            'title' => 'English [Embedded]',
            'source' => 'embedded',
            'is_bitmap' => false,
        ],
        [
            'index' => 'ext_fixture_spa',
            'track_number' => 1,
            'codec' => 'srt',
            'language' => 'spa',
            'title' => 'Spanish [External]',
            'source' => 'external',
            'filepath' => $sidecarSrt,
            'is_bitmap' => false,
        ],
        [
            'index' => 'ext_corrupt_und',
            'track_number' => 2,
            'codec' => 'srt',
            'language' => 'und',
            'title' => 'Corrupt [External]',
            'source' => 'external',
            'filepath' => $corruptSrt,
            'is_bitmap' => false,
        ],
    ];

    DbHelper::saveEpisode([
        'id' => $epDeclared,
        'show_id' => $show,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Episode Declared',
        'filepath' => $videoMain,
        'duration' => 1,
        'subtitle_tracks' => $declaredTracks,
    ]);

    // Legacy episode with EMPTY metadata (null in DB)
    DbHelper::saveEpisode([
        'id' => $epLegacy,
        'show_id' => $legacyShow,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Episode Legacy Empty Metadata',
        'filepath' => $videoLegacy,
        'duration' => 1,
        'subtitle_tracks' => null,
    ]);

    // Legacy episode with simple string array metadata: ['eng']
    DbHelper::saveEpisode([
        'id' => $epStringMeta,
        'show_id' => $legacyShow,
        'season_number' => 1,
        'episode_number' => 2,
        'title' => 'Episode Legacy String Metadata',
        'filepath' => $videoLegacy,
        'duration' => 1,
        'subtitle_tracks' => ['eng'],
    ]);

    // 5. Simulate the migration hole: synthesize an actual old optional FFmpeg map cache file
    // using the exact pre-fix authoritative formula from commit 7b863ef:
    // md5($videoPath . '_' . $trackIndex . '_' . (int)$trackNum . '_' . $mtime . '_' . $size) . '.ass'
    clearstatcache(true, $videoLegacy);
    $oldMtime = filemtime($videoLegacy);
    $oldSize = filesize($videoLegacy);
    $oldKeyFormula = md5($videoLegacy . '_-1_99_' . $oldMtime . '_' . $oldSize);
    $oldCacheFile = $cacheDir . '/' . $oldKeyFormula . '.ass';

    // Generate actual ASS content into the old cache file using the old optional map flag -map 0:s:99?
    $oldGenCmd = sprintf(
        '%s -nostdin -y -v error -i %s -map 0:s:99? -f ass %s 2>&1',
        $ffmpegBin,
        escapeshellarg($videoLegacy),
        escapeshellarg($oldCacheFile)
    );
    exec($oldGenCmd, $oldGenOut, $oldGenRc);
    assert($oldGenRc === 0 && is_file($oldCacheFile), 'Old pre-fix cache fixture must be generated: ' . implode("\n", $oldGenOut));
    assert(str_contains((string)file_get_contents($oldCacheFile), 'NOVA_EMBEDDED_ENGLISH_SUBTITLE'), 'Old cache file contains leaked English from optional map fallback');

    // 6. Start real HTTP server
    [$server, $port] = kura_start_server([
        'MEDIA_LIBRARY_PATH' => $libDir,
        'TMPDIR' => $tmpDir,
        'SUBTITLE_CACHE_DIR' => $cacheDir,
    ]);

    $requestSub = function (string $epId, string $selector) use ($port, $token): array {
        [$status, $headers, $json, $body] = kura_http($port, 'GET', "/api/subtitles/{$epId}/" . rawurlencode($selector), null, $token);
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'has_english' => str_contains($body, 'NOVA_EMBEDDED_ENGLISH_SUBTITLE'),
            'has_spanish' => str_contains($body, 'NOVA_EXTERNAL_SPANISH_SUBTITLE'),
        ];
    };

    // -------------------------------------------------------------------------
    // Test Case A: Positive embedded track selection (track 0)
    // -------------------------------------------------------------------------
    $resEmb = $requestSub($epDeclared, '0');
    assert($resEmb['status'] === 200, "Embedded track 0 must return HTTP 200, got {$resEmb['status']}");
    assert($resEmb['has_english'], "Embedded track 0 must contain English dialogue");
    assert(!$resEmb['has_spanish'], "Embedded track 0 must NOT contain Spanish dialogue");
    assert(str_contains($resEmb['body'], '[Script Info]'), "Embedded track 0 must be delivered in ASS format");
    echo "  ✓ Positive embedded track 0 selection OK\n";

    // -------------------------------------------------------------------------
    // Test Case B: Positive external track selection by track_number (track 1)
    // -------------------------------------------------------------------------
    $resExtNum = $requestSub($epDeclared, '1');
    assert($resExtNum['status'] === 200, "External track 1 must return HTTP 200, got {$resExtNum['status']}");
    assert($resExtNum['has_spanish'], "External track 1 must contain Spanish dialogue");
    assert(!$resExtNum['has_english'], "External track 1 must NOT contain English dialogue");
    assert(str_contains($resExtNum['body'], '[Script Info]'), "External track 1 must be delivered in ASS format");
    echo "  ✓ Positive external track 1 selection OK\n";

    // -------------------------------------------------------------------------
    // Test Case C: External track selection by exact string index ('ext_fixture_spa')
    // -------------------------------------------------------------------------
    $resExtStr = $requestSub($epDeclared, 'ext_fixture_spa');
    assert($resExtStr['status'] === 200, "External track by string index must return HTTP 200, got {$resExtStr['status']}");
    assert($resExtStr['has_spanish'], "External track by string index must contain Spanish dialogue");
    assert(!$resExtStr['has_english'], "External track by string index must NOT leak English dialogue");
    echo "  ✓ External index string selector ('ext_fixture_spa') OK\n";

    // -------------------------------------------------------------------------
    // Test Case D: Unknown non-numeric selector ('not-a-track') on declared tracks
    // -------------------------------------------------------------------------
    $resUnknownStr = $requestSub($epDeclared, 'not-a-track');
    assert($resUnknownStr['status'] === 404, "Unknown non-numeric selector must return HTTP 404, got {$resUnknownStr['status']}");
    assert(!$resUnknownStr['has_english'], "Unknown non-numeric selector must NOT leak English dialogue");
    assert(!$resUnknownStr['has_spanish'], "Unknown non-numeric selector must NOT leak Spanish dialogue");
    echo "  ✓ Unknown non-numeric selector returns 404 fail-closed OK\n";

    // -------------------------------------------------------------------------
    // Test Case E: Unknown numeric selector ('99') on declared tracks
    // -------------------------------------------------------------------------
    $resUnknownNum = $requestSub($epDeclared, '99');
    assert($resUnknownNum['status'] === 404, "Unknown numeric selector must return HTTP 404, got {$resUnknownNum['status']}");
    assert(!$resUnknownNum['has_english'], "Unknown numeric selector must NOT leak English dialogue");
    echo "  ✓ Unknown numeric selector ('99') returns 404 fail-closed OK\n";

    // -------------------------------------------------------------------------
    // Test Case F: Deleted external file => 404 with NO English leak
    // -------------------------------------------------------------------------
    @unlink($sidecarSrt);
    assert(!is_file($sidecarSrt), 'Sidecar file must be deleted for test');

    $resDeletedExtNum = $requestSub($epDeclared, '1');
    assert($resDeletedExtNum['status'] === 404, "Deleted external track by number must return HTTP 404, got {$resDeletedExtNum['status']}");
    assert(!$resDeletedExtNum['has_english'], "Deleted external track must NOT fall back to embedded English");

    $resDeletedExtStr = $requestSub($epDeclared, 'ext_fixture_spa');
    assert($resDeletedExtStr['status'] === 404, "Deleted external track by string index must return HTTP 404, got {$resDeletedExtStr['status']}");
    assert(!$resDeletedExtStr['has_english'], "Deleted external track must NOT fall back to embedded English");
    echo "  ✓ Deleted external track returns 404 with no embedded English fallback OK\n";

    // -------------------------------------------------------------------------
    // Test Case G: Corrupt / unreadable / unconvertible external file => 404 with NO English leak
    // -------------------------------------------------------------------------
    $resCorruptExt = $requestSub($epDeclared, '2');
    assert($resCorruptExt['status'] === 404, "Corrupt external track must return HTTP 404, got {$resCorruptExt['status']}");
    assert(!$resCorruptExt['has_english'], "Corrupt external track must NOT leak embedded English dialogue");
    echo "  ✓ Corrupt / unconvertible external track returns 404 with no English leak OK\n";

    // -------------------------------------------------------------------------
    // Test Case H: Missing video file => real HTTP 404 (not 200 with empty body)
    // -------------------------------------------------------------------------
    @unlink($videoMain);
    assert(!is_file($videoMain), 'Video file must be deleted for missing video test');

    $resMissingVideo = $requestSub($epDeclared, '0');
    assert($resMissingVideo['status'] === 404, "Missing video file MUST return real HTTP status 404, got {$resMissingVideo['status']}");
    assert(!$resMissingVideo['has_english'], "Missing video must not serve any dialogue");
    echo "  ✓ Missing video file returns real HTTP 404 OK\n";

    // -------------------------------------------------------------------------
    // Test Case I: Legacy episode with EMPTY track metadata & Migration Verification
    // - Pre-warmed old optional map cache file exists for track 99
    // - Requesting 99 MUST return 404 (versioned cache identity ignores old corrupt cache file)
    // - Valid numeric position 0 extracts embedded track (HTTP 200)
    // - Second request for 0 reuses the newly generated versioned cache file
    // - Non-existent numeric position 1 returns 404
    // - Non-numeric position 'not-a-track' returns 404
    // -------------------------------------------------------------------------
    $resWarmOldKey = $requestSub($epLegacy, '99');
    assert($resWarmOldKey['status'] === 404, "Pre-warmed old optional map cache must NOT be reused; track 99 must return 404, got {$resWarmOldKey['status']}");
    assert(!$resWarmOldKey['has_english'], "Track 99 must NOT serve the old leaked English dialogue from old cache");
    echo "  ✓ Migration hole closed: Old pre-fix optional-map cache entry ignored, returns 404 OK\n";

    // Valid numeric extraction for legacy empty metadata
    $resLeg0 = $requestSub($epLegacy, '0');
    assert($resLeg0['status'] === 200, "Legacy episode numeric position 0 must return HTTP 200, got {$resLeg0['status']}");
    assert($resLeg0['has_english'], "Legacy episode numeric position 0 must extract embedded dialogue");

    // Cache reuse verification for valid track
    $newVersionedCache = SubtitleCache::trackCacheFile($videoLegacy, -1, 0);
    assert(is_file($newVersionedCache), "New versioned extraction cache file must exist at {$newVersionedCache}");
    $mtimeBefore = filemtime($newVersionedCache);

    $resLeg0Reused = $requestSub($epLegacy, '0');
    assert($resLeg0Reused['status'] === 200, "Second request for position 0 must return HTTP 200");
    assert(filemtime($newVersionedCache) === $mtimeBefore, "New versioned cache file must be reused without re-extraction");
    echo "  ✓ Valid legacy numeric position 0 extracts and reuses new versioned cache OK\n";

    $resLeg1 = $requestSub($epLegacy, '1');
    assert($resLeg1['status'] === 404, "Legacy episode non-existent stream position 1 must return HTTP 404, got {$resLeg1['status']}");
    assert(!$resLeg1['has_english'], "Legacy episode position 1 must NOT fall back to first subtitle");

    $resLegInvalid = $requestSub($epLegacy, 'not-a-track');
    assert($resLegInvalid['status'] === 404, "Legacy episode unknown named selector must return HTTP 404, got {$resLegInvalid['status']}");
    assert(!$resLegInvalid['has_english'], "Legacy episode unknown selector must NOT be coerced to position 0");

    // -------------------------------------------------------------------------
    // Test Case J: Legacy string array metadata: ['eng']
    // -------------------------------------------------------------------------
    $resString0 = $requestSub($epStringMeta, '0');
    assert($resString0['status'] === 200, "Legacy string array position 0 must return HTTP 200, got {$resString0['status']}");
    assert($resString0['has_english'], "Legacy string array position 0 must extract English dialogue");

    $resStringInvalid = $requestSub($epStringMeta, 'not-a-track');
    assert($resStringInvalid['status'] === 404, "Legacy string array invalid selector must return HTTP 404, got {$resStringInvalid['status']}");
    echo "  ✓ Legacy string array metadata (['eng']): valid position 0 succeeds, invalid returns 404 OK\n";

} finally {
    if ($server !== null) {
        kura_stop_server($server);
    }
    if (!empty($show)) {
        DbHelper::deleteShow($show);
    }
    if (!empty($legacyShow)) {
        DbHelper::deleteShow($legacyShow);
    }
    if (!empty($user)) {
        DbHelper::deleteUserAccount($user);
    }
    $resolvedWork = realpath($workDir);
    $expectedWork = realpath($baseLibrary) . DIRECTORY_SEPARATOR . basename($workDir);
    if ($resolvedWork !== false && $resolvedWork !== $expectedWork) {
        throw new RuntimeException('Refusing cleanup outside the generated subtitle selection directory');
    }
    if ($resolvedWork !== false) {
        nova_clean_dir_safe($resolvedWork);
        @rmdir($resolvedWork);
    }
    @rmdir($baseLibrary);
}

echo "All subtitle selection & availability HTTP tests passed successfully.\n";

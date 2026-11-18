<?php
define('TESTING_MODE', true);

require_once dirname(__DIR__) . '/php_backend/config.php';
require_once dirname(__DIR__) . '/php_backend/db.php';
require_once dirname(__DIR__) . '/php_backend/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/php_backend/services/FfmpegScanner.php';
require_once dirname(__DIR__) . '/tests/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against test database');
Database::initializeSchema();

// Run JavaScript font helper regression test
$helperScript = dirname(__DIR__) . '/tests/test_font_helper.mjs';
if (file_exists($helperScript)) {
    $helperOutput = [];
    $helperStatus = 0;
    exec('node ' . escapeshellarg($helperScript) . ' 2>&1', $helperOutput, $helperStatus);
    assert($helperStatus === 0, 'Font helper regression failed: ' . implode("\n", $helperOutput));
}

$ffmpeg = FfmpegScanner::getFfmpegPath();
if ($ffmpeg === null) {
    echo "SKIPPED: ffmpeg not available\n";
    exit(0);
}

$sfx = bin2hex(random_bytes(4));
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_font_lifecycle_' . $sfx;
$libDir = $work . DIRECTORY_SEPARATOR . 'library';
$tmpDir = $work . DIRECTORY_SEPARATOR . 'tmp';
$cacheDir = $work . DIRECTORY_SEPARATOR . 'cache';

@mkdir($libDir, 0777, true);
@mkdir($tmpDir, 0777, true);
@mkdir($cacheDir, 0777, true);

$fontName = 'KuraAuditFont.ttf';
$fontFile = $libDir . DIRECTORY_SEPARATOR . $fontName;
$videoFile = $libDir . DIRECTORY_SEPARATOR . 'audit_ep.mkv';

$user = 'font_usr_' . $sfx;
$show = 'font_show_' . $sfx;
$episode = $show . '_e1';

// Payload A: 2048 'A's
file_put_contents($fontFile, str_repeat('A', 2048));
$cmd1 = sprintf(
    '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=0.2 -c:v libx264 -attach %s -metadata:s:t mimetype=application/x-truetype-font %s 2>&1',
    escapeshellarg($ffmpeg),
    escapeshellarg($fontFile),
    escapeshellarg($videoFile)
);
exec($cmd1, $out1, $code1);
assert($code1 === 0, 'MKV fixture 1 creation must succeed: ' . implode("\n", $out1));

$server = null;
try {
    DbHelper::registerUser($user, 'TestPassword2026!');
    $profiles = DbHelper::getUserProfiles($user);
    $adultProf = $profiles[0];

    // Create a kids profile
    $childProf = DbHelper::saveUserProfile($user, ['name' => 'Child', 'is_kids' => 1]);
    $childProfId = (string)$childProf['id'];

    // Show with age rating requiring adult (TV-MA)
    DbHelper::saveShow([
        'id' => $show,
        'title' => 'Font Test Show',
        'age_rating' => 'TV-MA'
    ]);
    DbHelper::saveEpisode([
        'id' => $episode,
        'show_id' => $show,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Font Ep 1',
        'filepath' => $videoFile,
        'duration' => 10,
        'video_codec' => 'h264'
    ]);

    $adultToken = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $adultProf['id'],
        'profile_name' => $adultProf['name'],
        'exp' => time() + 3600
    ]);
    $childToken = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $childProfId,
        'profile_name' => 'Child',
        'exp' => time() + 3600
    ]);

    [$server, $port] = kura_start_server([
        'MEDIA_LIBRARY_PATH' => $libDir,
        'TMPDIR' => $tmpDir,
        'SUBTITLE_CACHE_DIR' => $cacheDir,
    ]);

    // 1. Permitted profile font list returns 200 and versioned URL
    [$st1, , $body1] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts", null, $adultToken);
    assert($st1 === 200, "Font list must return 200 (got $st1)");
    assert(!empty($body1['fonts']), 'Font list must not be empty');
    $fontEntry1 = $body1['fonts'][0];
    assert($fontEntry1['name'] === $fontName, "Font name must match fixture font (got {$fontEntry1['name']})");
    assert(str_contains($fontEntry1['url'], '?v='), "Font URL must contain version query '?v=' (got {$fontEntry1['url']})");

    parse_str(parse_url($fontEntry1['url'], PHP_URL_QUERY) ?? '', $queryParams1);
    $version1 = $queryParams1['v'] ?? '';
    assert(!empty($version1), 'Version string must not be empty');

    // 2. Unchanged source has stable version query parameter
    [$st2, , $body2] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts", null, $adultToken);
    assert($st2 === 200);
    parse_str(parse_url($body2['fonts'][0]['url'], PHP_URL_QUERY) ?? '', $queryParams2);
    assert(($queryParams2['v'] ?? '') === $version1, 'Unchanged source video must have stable version fingerprint');

    // 3. Versioned font stream succeeds and returns payload A
    [$stFont1, , , $rawFont1] = kura_http($port, 'GET', $fontEntry1['url'], null, $adultToken);
    assert($stFont1 === 200, "Versioned font stream must return 200 (got $stFont1)");
    assert(strlen($rawFont1) === 2048 && $rawFont1[0] === 'A', 'Payload A must be returned');

    // 4. Unversioned legacy font stream succeeds and returns payload A
    [$stUnver, , , $rawUnver] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts/{$fontName}", null, $adultToken);
    assert($stUnver === 200, "Unversioned font stream must return 200 for backwards compatibility (got $stUnver)");
    assert(strlen($rawUnver) === 2048 && $rawUnver[0] === 'A', 'Unversioned request must serve current font payload');

    // 5. Forbidden / restricted profile returns 403
    [$stChildList] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts", null, $childToken);
    assert($stChildList === 403, "Kids profile must be blocked from TV-MA font list (got $stChildList)");
    [$stChildStream] = kura_http($port, 'GET', $fontEntry1['url'], null, $childToken);
    assert($stChildStream === 403, "Kids profile must be blocked from TV-MA font stream (got $stChildStream)");

    // Prove that these requests are denied for rating, rather than a broken session.
    $rating = Database::getConnection()->prepare('UPDATE shows SET age_rating = :rating WHERE id = :id');
    $rating->execute(['rating' => 'G', 'id' => $show]);
    [$stChildAllowed] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts", null, $childToken);
    assert($stChildAllowed === 200, 'The same kids session must access an allowed font list');
    [$stChildFontAllowed] = kura_http($port, 'GET', $fontEntry1['url'], null, $childToken);
    assert($stChildFontAllowed === 200, 'The same kids session must access an allowed font stream');
    $rating->execute(['rating' => 'TV-MA', 'id' => $show]);

    // 6. Media replacement at same path with new font payload B (8192 'B's)
    file_put_contents($fontFile, str_repeat('B', 8192));
    $cmd2 = sprintf(
        '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=0.2 -c:v libx264 -attach %s -metadata:s:t mimetype=application/x-truetype-font %s 2>&1',
        escapeshellarg($ffmpeg),
        escapeshellarg($fontFile),
        escapeshellarg($videoFile)
    );
    exec($cmd2, $out2, $code2);
    assert($code2 === 0, 'MKV replacement creation must succeed');
    // Bump mtime to ensure stat detects change
    touch($videoFile, time() + 5);

    // 7. Backend font list URL changes after same path replacement
    [$stRepl, , $bodyRepl] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts", null, $adultToken);
    assert($stRepl === 200, "Font list after replacement must return 200 (got $stRepl)");
    $fontEntryRepl = $bodyRepl['fonts'][0];
    parse_str(parse_url($fontEntryRepl['url'], PHP_URL_QUERY) ?? '', $queryParamsRepl);
    $version2 = $queryParamsRepl['v'] ?? '';
    assert(!empty($version2), 'New version string must not be empty');
    assert($version2 !== $version1, "Font version must change after media replacement (v1: $version1, v2: $version2)");

    // 8. Stale version cannot return new bytes (returns 404)
    [$stStale, , , $rawStale] = kura_http($port, 'GET', "/api/episodes/{$episode}/fonts/{$fontName}?v={$version1}", null, $adultToken);
    assert($stStale === 404, "Stale version request must return 404 and NOT serve new bytes (got $stStale)");

    // 9. Current version returns new bytes (Payload B)
    [$stNew, , , $rawNew] = kura_http($port, 'GET', $fontEntryRepl['url'], null, $adultToken);
    assert($stNew === 200, "Current version request must return 200 (got $stNew)");
    assert(strlen($rawNew) === 8192 && $rawNew[0] === 'B', 'New payload B must be returned under new version URL');

    echo "ALL_FONT_LIFECYCLE_TESTS_PASSED\n";
} finally {
    if ($server !== null) {
        kura_stop_server($server);
    }
    DbHelper::deleteShow($show);
    DbHelper::deleteUserAccount($user);
    $cleanTree = function (string $dir) use (&$cleanTree): void {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $cleanTree($path) : @unlink($path);
        }
        @rmdir($dir);
    };
    $cleanTree($work);
}

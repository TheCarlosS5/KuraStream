<?php
define('TESTING_MODE', true);

require_once dirname(__DIR__) . '/php_backend/config.php';
require_once dirname(__DIR__) . '/php_backend/db.php';
require_once dirname(__DIR__) . '/php_backend/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/php_backend/services/FfmpegScanner.php';
require_once dirname(__DIR__) . '/tests/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against test database');
Database::initializeSchema();

$ffmpeg = FfmpegScanner::getFfmpegPath();
if ($ffmpeg === null) {
    echo "SKIPPED: ffmpeg not available\n";
    exit(0);
}

$sfx = bin2hex(random_bytes(4));
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_browser_font_' . $sfx;
$libDir = $work . DIRECTORY_SEPARATOR . 'library';
$tmpDir = $work . DIRECTORY_SEPARATOR . 'tmp';
$cacheDir = $work . DIRECTORY_SEPARATOR . 'cache';

@mkdir($libDir, 0777, true);
@mkdir($tmpDir, 0777, true);
@mkdir($cacheDir, 0777, true);

$fontFile = $libDir . DIRECTORY_SEPARATOR . 'BrowserFont.ttf';
$videoFile = $libDir . DIRECTORY_SEPARATOR . 'browser_ep.mkv';

// Initial payload: 2048 'A's
file_put_contents($fontFile, str_repeat('A', 2048));
$cmd = sprintf(
    '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=0.2 -c:v libx264 -attach %s -metadata:s:t mimetype=application/x-truetype-font %s 2>&1',
    escapeshellarg($ffmpeg),
    escapeshellarg($fontFile),
    escapeshellarg($videoFile)
);
exec($cmd, $out, $code);
assert($code === 0, 'MKV fixture creation must succeed: ' . implode("\n", $out));

$user = 'font_brw_' . $sfx;
$show = 'font_brw_' . $sfx;
$episode = $show . '_e1';

$serverProc = null;

try {
    DbHelper::registerUser($user, 'TestPassword2026!');
    $profiles = DbHelper::getUserProfiles($user);
    $profile = $profiles[0];

    DbHelper::saveShow([
        'id' => $show,
        'title' => 'Browser Font Show'
    ]);
    DbHelper::saveEpisode([
        'id' => $episode,
        'show_id' => $show,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Browser Font Ep 1',
        'filepath' => $videoFile,
        'duration' => 10,
        'video_codec' => 'h264'
    ]);

    $token = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $profile['id'],
        'profile_name' => $profile['name'],
        'exp' => time() + 1800
    ]);

    $root = dirname(__DIR__);
    [$serverProc, $port] = kura_start_server([
        'MEDIA_LIBRARY_PATH' => $libDir,
        'TMPDIR' => $tmpDir,
        'SUBTITLE_CACHE_DIR' => $cacheDir,
    ]);

    $artifactsDir = $root . DIRECTORY_SEPARATOR . '.artifacts';
    if (!is_dir($artifactsDir)) {
        @mkdir($artifactsDir, 0777, true);
    }
    $outFile = $artifactsDir . DIRECTORY_SEPARATOR . 'orion-font-results.json';

    $nodeEnv = kura_merge_env(getenv(), [
        'FONT_PROBE_BASE' => "http://127.0.0.1:$port",
        'FONT_PROBE_TOKEN' => $token,
        'FONT_PROBE_EP' => $episode,
        'FONT_PROBE_FILE' => $videoFile,
        'FONT_PROBE_FONT' => $fontFile,
        'FONT_PROBE_FFMPEG' => $ffmpeg,
        'FONT_PROBE_OUT' => $outFile
    ]);

    $nodeCmd = ['node', __DIR__ . '/test_browser_font_cache.mjs'];
    $nodeProc = proc_open($nodeCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $nodePipes, $root, $nodeEnv);
    assert(is_resource($nodeProc), 'Could not launch Node browser test process');

    $stdout = stream_get_contents($nodePipes[1]);
    $stderr = stream_get_contents($nodePipes[2]);
    fclose($nodePipes[1]);
    fclose($nodePipes[2]);
    $nodeExit = proc_close($nodeProc);

    if ($nodeExit !== 0) {
        echo "Node browser test failed (exit $nodeExit):\n$stderr\n";
    } else {
        echo $stdout;
    }
    assert($nodeExit === 0, 'Real Chromium font cache test must pass without error');
    assert(is_file($outFile), 'Output file must exist: ' . $outFile);

    echo "✓ CHROMIUM_FONT_BROWSER_CACHE_TEST_PASSED\n";
} finally {
    if ($serverProc !== null) {
        kura_stop_server($serverProc);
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

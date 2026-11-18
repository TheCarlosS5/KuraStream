<?php
define('TESTING_MODE', true);

require_once dirname(__DIR__) . '/php_backend/config.php';
require_once dirname(__DIR__) . '/php_backend/db.php';
require_once dirname(__DIR__) . '/php_backend/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/php_backend/services/FfmpegScanner.php';
require_once dirname(__DIR__) . '/tests/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a test database');
Database::initializeSchema();

$ffmpeg = FfmpegScanner::getFfmpegPath();
if ($ffmpeg === null) {
    echo "SKIPPED: ffmpeg not available\n";
    exit(0);
}

$sfx = bin2hex(random_bytes(4));
$root = dirname(__DIR__);
$work = $root . DIRECTORY_SEPARATOR . '.artifacts' . DIRECTORY_SEPARATOR . 'subtitle_browser_' . $sfx;
$libDir = $work . DIRECTORY_SEPARATOR . 'library';
$tmpDir = $work . DIRECTORY_SEPARATOR . 'tmp';
$cacheDir = $work . DIRECTORY_SEPARATOR . 'cache';
$controlFile = $work . DIRECTORY_SEPARATOR . 'control.txt';

@mkdir($libDir, 0777, true);
@mkdir($tmpDir, 0777, true);
@mkdir($cacheDir, 0777, true);
file_put_contents($controlFile, 'fresh');

$videoFile = $libDir . DIRECTORY_SEPARATOR . 'episode.mkv';
$sidecarFile = $libDir . DIRECTORY_SEPARATOR . 'episode.spa.srt';

// Generate minimal 1s video fixture
$cmd = sprintf(
    '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=1 -c:v libx264 %s 2>&1',
    escapeshellarg($ffmpeg),
    escapeshellarg($videoFile)
);
exec($cmd, $out, $code);
assert($code === 0, 'MKV fixture creation must succeed: ' . implode("\n", $out));

file_put_contents($sidecarFile, "1\n00:00:00,100 --> 00:00:00,700\nHELLO_INITIAL\n");

$user = 'sub_usr_' . $sfx;
$show = 'sub_show_' . $sfx;
$episode = $show . '_e1';
$roomId = 'KURA-' . strtoupper(bin2hex(random_bytes(12)));
$serverProc = null;

try {
    DbHelper::registerUser($user, 'TestPassword2026!');
    $profiles = DbHelper::getUserProfiles($user);
    assert(!empty($profiles) && !empty($profiles[0]['id']), 'User profile must exist');
    $profile = $profiles[0];

    DbHelper::saveShow([
        'id' => $show,
        'title' => 'Browser Subtitle Cache Show'
    ]);
    DbHelper::saveEpisode([
        'id' => $episode,
        'show_id' => $show,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Browser Subtitle Ep 1',
        'filepath' => $videoFile,
        'duration' => 10,
        'video_codec' => 'h264',
        'subtitle_tracks' => [[
            'track_number' => 0,
            'index' => 'ext_sidecar',
            'codec' => 'srt',
            'language' => 'spa',
            'source' => 'external',
            'filepath' => $sidecarFile,
            'is_bitmap' => false
        ]]
    ]);

    $token = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $profile['id'],
        'profile_name' => $profile['name'],
        'exp' => time() + 3600
    ]);

    // Setup Watch Party room and guest member capability token
    DbHelper::createPartyRoom([
        'id' => $roomId,
        'name' => 'Browser Party Subtitle Room',
        'host_user' => $user,
        'episode_id' => $episode,
        'is_public' => false,
        'allow_guests' => true
    ]);
    $memberId = 'sub_mem_' . $sfx;
    $memberToken = bin2hex(random_bytes(24));
    DbHelper::recordPartyMember($roomId, 'GuestViewer', $memberId, hash('sha256', $memberToken), 'guest', false);
    $partyTicket = AuthMiddleware::createToken([
        'type' => 'watch_party_stream',
        'room_id' => $roomId,
        'member_id' => $memberId,
        'exp' => time() + 3600
    ]);

    $routerScript = $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'test_subtitle_router.php';
    $serverEnv = [
        'KURA_SUBTITLE_TEST_ROUTER_ACTIVE' => '1',
        'MEDIA_LIBRARY_PATH' => $libDir,
        'TMPDIR' => $tmpDir,
        'SUBTITLE_CACHE_DIR' => $cacheDir,
        'SUBTITLE_TEST_CONTROL_FILE' => $controlFile,
        'SUBTITLE_LEGACY_TEXT' => "1\n00:00:00,100 --> 00:00:00,700\nOLD_WARM_SUBTITLE\n",
    ];
    [$serverProc, $port] = kura_start_server($serverEnv, $routerScript);

    $outFile = $work . DIRECTORY_SEPARATOR . 'results.json';
    $nodeEnv = kura_merge_env(getenv(), [
        'SUB_PROBE_BASE' => "http://127.0.0.1:$port",
        'SUB_PROBE_TOKEN' => $token,
        'SUB_PROBE_EPISODE' => $episode,
        'SUB_PROBE_FILE' => $sidecarFile,
        'SUB_PROBE_CONTROL' => $controlFile,
        'SUB_PROBE_PARTY_TICKET' => $partyTicket,
        'SUB_PROBE_OUT' => $outFile
    ]);

    $nodeCmd = ['node', __DIR__ . '/test_browser_subtitle_cache.mjs'];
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
    assert($nodeExit === 0, 'Real Chromium subtitle cache test must pass without error');
    assert(is_file($outFile), 'Output report file must exist: ' . $outFile);

    echo "✓ CHROMIUM_SUBTITLE_BROWSER_CACHE_TEST_PASSED\n";
} finally {
    if ($serverProc !== null) {
        kura_stop_server($serverProc);
    }
    try {
        $db = Database::getConnection();
        $db->prepare("DELETE FROM party_members WHERE room_id = :r")->execute(['r' => $roomId]);
        $db->prepare("DELETE FROM party_rooms WHERE id = :r")->execute(['r' => $roomId]);
    } catch (Throwable $_) {}
    DbHelper::deleteShow($show);
    DbHelper::deleteUserAccount($user);

    $cleanTree = function (string $dir) use (&$cleanTree, $root): void {
        $resolvedWork = realpath($dir);
        $artifactsBase = realpath($root . DIRECTORY_SEPARATOR . '.artifacts');
        if ($resolvedWork === false || $artifactsBase === false || !str_starts_with($resolvedWork, $artifactsBase . DIRECTORY_SEPARATOR)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $cleanTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    };
    $cleanTree($work);
}

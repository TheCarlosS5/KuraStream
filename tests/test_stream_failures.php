<?php
/**
 * What the player gets when the server cannot convert a video. A real PHP web server answers over HTTP:
 *  - no ffmpeg installed: a clear 500 {code: FFMPEG_MISSING} (and the availability probe says so), while byte-range
 *    direct play (?direct=1) keeps working because it does not need ffmpeg;
 *  - ffmpeg installed but the file is damaged: a 500 {code: TRANSCODE_FAILED}, never "200 OK" with an empty body;
 *  - a healthy file: 200 video/mp4 with data (the headers now go out with the first byte).
 */
define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';
require_once __DIR__ . '/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a _test database');

echo "Running stream failure behaviour tests...\n";

$sfx = bin2hex(random_bytes(3));
$lib = sys_get_temp_dir() . "/kura_stream_fail_$sfx";
$testTmpDir = "$lib/tmp";
@mkdir("$lib/Anime/X", 0777, true);
@mkdir($testTmpDir, 0777, true);
$ffmpeg = FfmpegScanner::getFfmpegPath() ?? '';
$show = "sf_show_$sfx"; $user = "sf_user_$sfx";
$db = Database::getConnection();

$cleanup = function () use ($db, $show, $user, $lib, $testTmpDir) {
    $db->prepare("DELETE FROM episodes WHERE show_id = :s")->execute(['s' => $show]);
    $db->prepare("DELETE FROM shows WHERE id = :s")->execute(['s' => $show]);
    foreach (['user_profiles', 'users'] as $t) $db->prepare("DELETE FROM {$t} WHERE username = :u")->execute(['u' => $user]);
    foreach (glob("$lib/Anime/X/*") ?: [] as $f) @unlink($f);
    foreach (glob("$lib/bin/*") ?: [] as $f) @unlink($f);
    foreach (glob("$testTmpDir/*") ?: [] as $f) @unlink($f);
    @unlink("$lib/chatty.pid");
    @rmdir("$lib/bin");
    @rmdir($testTmpDir);
    @rmdir("$lib/Anime/X"); @rmdir("$lib/Anime"); @rmdir($lib);
};

$server = null;
try {
    DbHelper::registerUser($user, 'sf_password_1');
    $profile = DbHelper::getUserProfiles($user)[0];
    $token = AuthMiddleware::createToken(['username' => $user, 'role' => 'user', 'profile_id' => $profile['id'], 'profile_name' => $profile['name'], 'ver' => 0, 'exp' => time() + 600]);

    file_put_contents("$lib/Anime/X/garbage.mkv", random_bytes(150000));
    DbHelper::saveShow(['id' => $show, 'title' => 'SF', 'synopsis' => 's', 'rating' => 5, 'year' => 2026]);
    $episode = fn($n, $file, $codec) => DbHelper::saveEpisode(['id' => "{$show}_e$n", 'show_id' => $show, 'season_number' => 1, 'episode_number' => $n,
        'title' => "E$n", 'filepath' => "$lib/Anime/X/$file", 'duration' => 2.0, 'video_codec' => $codec, 'audio_tracks' => [['codec' => 'aac', 'track_number' => 0]]]);
    $episode(1, 'garbage.mkv', 'hevc');
    $hasGood = false;
    if ($ffmpeg !== '') {
        $cmd = escapeshellarg($ffmpeg) . " -v error -y -f lavfi -i testsrc=duration=2:size=64x64:rate=10 -f lavfi -i sine=duration=2 -c:v libx264 -pix_fmt yuv420p -c:a aac -shortest " . escapeshellarg("$lib/Anime/X/good.mkv") . ' 2>&1';
        shell_exec($cmd);
        $hasGood = is_file("$lib/Anime/X/good.mkv") && filesize("$lib/Anime/X/good.mkv") > 1000;
        if ($hasGood) $episode(2, 'good.mkv', 'h264');
    }

    $start = function (array $extraEnv) use ($lib, $testTmpDir, &$server) {
        $env = array_merge([
            'MEDIA_LIBRARY_PATH' => $lib,
            'TMPDIR' => $testTmpDir,
            'HOME' => sys_get_temp_dir(),
            'DB_HOST' => DB_HOST,
            'DB_PORT' => (string)DB_PORT,
            'DB_NAME' => DB_NAME,
            'DB_USER' => DB_USER,
            'DB_PASS' => (string)DB_PASS,
        ], $extraEnv);
        [$server, $port] = kura_start_server($env);
        return $port;
    };
    $stop = function () use (&$server) {
        if ($server !== null) {
            kura_stop_server($server);
            $server = null;
        }
    };
    $get = function (int $port, string $uri, array $headers = []) use ($token) {
        $extra = "X-Requested-With: XMLHttpRequest\r\n";
        foreach ($headers as $k => $v) {
            $extra .= "$k: $v\r\n";
        }
        [$code, $respHeaders, $json, $body] = kura_http($port, 'GET', $uri, null, $token, $extra);
        $type = $respHeaders['content-type'] ?? '';
        return [$code, $type, $body];
    };

    // 1. No ffmpeg: PATH without it (the lookup uses `which`, then runs `ffmpeg -version`)
    $noFfmpegPath = PHP_OS_FAMILY === 'Windows' ? (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32' : '/nonexistent';
    $port = $start(['PATH' => $noFfmpegPath]);
    [$code, $type, $body] = $get($port, "/api/stream/{$show}_e1");
    $j = json_decode($body, true);
    assert($code === 500 && ($j['code'] ?? '') === 'FFMPEG_MISSING' && str_contains($j['error'] ?? '', 'ffmpeg'), "Missing ffmpeg is a clear 500 (got $code " . substr($body, 0, 120) . ')');
    [$code, , $body] = $get($port, "/api/stream/{$show}_e1/availability");
    $j = json_decode($body, true);
    assert($code === 200 && ($j['success'] ?? true) === false && ($j['code'] ?? '') === 'FFMPEG_MISSING', 'The availability probe reports it too (' . $body . ')');
    [$code, , $body] = $get($port, "/api/stream/{$show}_e1?direct=1", ['Range' => 'bytes=0-99']);
    assert($code === 206 && strlen($body) === 100, "Direct play does not need ffmpeg and still works (got $code, " . strlen($body) . ' bytes)');
    $stop();
    assert(empty(glob("$testTmpDir/kura_stream_err_*")), "No stderr temp files leaked after missing ffmpeg");
    echo "✓ No ffmpeg: clear error, probe says so, direct play unaffected OK\n";

    if ($ffmpeg === '') {
        echo "  Skipped the ffmpeg-present cases: ffmpeg is not installed on this host\n";
    } else {
        $port = $start([]);
        // 2. Damaged file: an error, not an empty 200
        [$code, $type, $body] = $get($port, "/api/stream/{$show}_e1");
        $j = json_decode($body, true);
        assert($code === 500 && ($j['code'] ?? '') === 'TRANSCODE_FAILED', "A damaged file is a 500, never an empty 200 (got $code $type " . substr($body, 0, 100) . ')');
        assert(empty(glob("$testTmpDir/kura_stream_err_*")), "No stderr temp files leaked after damaged file");
        echo "✓ Damaged file: 500 TRANSCODE_FAILED instead of an empty 200 OK\n";
        // 3. Healthy file still streams, with the video headers
        if ($hasGood) {
            [$code, $type, $body] = $get($port, "/api/stream/{$show}_e2");
            assert($code === 200 && stripos($type, 'video/mp4') === 0 && strlen($body) > 1000 && substr($body, 4, 4) === 'ftyp', "A healthy MKV is remuxed to fragmented MP4 (got $code $type " . strlen($body) . ' bytes)');
            assert(empty(glob("$testTmpDir/kura_stream_err_*")), "No stderr temp files leaked after healthy file");
            echo "✓ Healthy file: 200 video/mp4 with data OK\n";

            [$code, , $probe] = $get($port, "/api/stream/{$show}_e2/availability?start=1&codec=h264&transcode=1");
            $plan = json_decode($probe, true);
            assert($code === 200 && ($plan['start_exact'] ?? false) === true && $plan['start_keyframe'] === null,
                'A video encode advertises the requested time, not the previous keyframe');
            [$code, , $body] = $get($port, "/api/stream/{$show}_e2?start=1&codec=h264&transcode=1");
            assert($code === 200, 'The exact seek produced an MP4');
            if (FfmpegScanner::getFfprobePath() !== null) {
                $output = "$testTmpDir/exact-seek.mp4";
                try {
                    file_put_contents($output, $body);
                    $duration = (float)trim((string)FfmpegScanner::executeBoundedCommand(
                        FfmpegScanner::ffprobeBin() . ' -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($output),
                        15, false
                    ));
                    assert(abs($duration - 1.0) < 0.25, "Audio preroll must not extend the 1s exact seek, got {$duration}s");
                } finally {
                    @unlink($output);
                }
            }
            echo "✓ Exact seek advertises one clock for audio, video and subtitles\n";
            if (FfmpegScanner::getFfprobePath() !== null) {
                $prepared = "$lib/Prepared/test";
                $main = "$prepared/main.mp4";
                $alternate = "$prepared/alternate.mp4";
                $output = "$testTmpDir/exact-seek.mp4";
                @mkdir($prepared, 0777, true);
                try {
                    FfmpegScanner::executeBoundedCommand(
                        FfmpegScanner::ffmpegBin() . ' -v error -y -i ' . escapeshellarg("$lib/Anime/X/good.mkv")
                        . ' -c copy ' . escapeshellarg($main),
                        15
                    );
                    copy($main, $alternate);
                    DbHelper::saveEpisode(['id' => "{$show}_e4", 'show_id' => $show, 'season_number' => 1,
                        'episode_number' => 4, 'filepath' => $main, 'duration' => 2.0, 'video_codec' => 'h264',
                        'audio_tracks' => [
                            ['track_number' => 0, 'index' => 1, 'codec' => 'aac'],
                            ['track_number' => 1, 'index' => 8, 'codec' => 'aac',
                                'prepared_profile' => 'h264-aac-stereo-v1', 'prepared_path' => 'Prepared/test/alternate.mp4'],
                        ],
                    ]);
                    [$code, , $body] = $get($port, "/api/stream/{$show}_e4?audio=1&start=1&codec=h264&transcode=1");
                    assert($code === 200, 'An exact seek of alternate audio produced a video');
                    file_put_contents($output, $body);
                    $codec = trim((string)FfmpegScanner::executeBoundedCommand(
                        FfmpegScanner::ffprobeBin() . ' -v error -select_streams a:0 -show_entries stream=codec_name'
                        . ' -of csv=p=0 ' . escapeshellarg($output),
                        15, false
                    ));
                    assert($codec === 'aac', 'Seeking in prepared audio must keep its only track');
                } finally {
                    @unlink($output);
                    @unlink($alternate);
                    @unlink($main);
                    @rmdir($prepared);
                    @rmdir(dirname($prepared));
                }
            }
        }
        $stop();

        // 4. Chatty stderr child: controlled child writing >pipe capacity to stderr before video
        $binDir = "$lib/bin";
        @mkdir($binDir, 0777, true);
        $chattyPidFile = "$lib/chatty.pid";
        $fakePhp = '<?php '
            . 'if (getenv("FAKE_STREAM_PID_FILE")) file_put_contents(getenv("FAKE_STREAM_PID_FILE"), (string)getmypid());'
            . 'if (file_exists(__DIR__ . "/slow_mode.flag")) { '
            . '  echo "\0\0\0\x18ftypisom"; flush();'
            . '  for ($i = 0; $i < 600; $i++) { echo str_repeat("V", 4096); flush(); usleep(50000); }'
            . '  exit;'
            . '}'
            . 'fwrite(STDERR, str_repeat("E", 131072));'
            . 'echo "\0\0\0\x18ftypisom" . str_repeat("V", 8184);';
        file_put_contents("$binDir/fake.php", $fakePhp);
        file_put_contents("$binDir/ffmpeg.bat", '@"' . PHP_BINARY . '" -n "' . $binDir . '/fake.php" %*' . "\r\n");
        file_put_contents("$binDir/ffmpeg.cmd", '@"' . PHP_BINARY . '" -n "' . $binDir . '/fake.php" %*' . "\r\n");
        if (PHP_OS_FAMILY !== 'Windows') {
            file_put_contents("$binDir/ffmpeg", "#!/bin/sh\nexec \"" . PHP_BINARY . "\" -n \"$binDir/fake.php\" \"$@\"\n");
            @chmod("$binDir/ffmpeg", 0755);
        }

        file_put_contents("$lib/Anime/X/chatty.mkv", "fixture");
        $episode(3, 'chatty.mkv', 'hevc');

        $port = $start([
            'PATH' => $binDir . PATH_SEPARATOR . getenv('PATH'),
            'FAKE_STREAM_PID_FILE' => $chattyPidFile,
        ]);
        [$code, $type, $body] = $get($port, "/api/stream/{$show}_e3?transcode=1");
        assert($code === 200 && stripos($type, 'video/mp4') === 0 && strlen($body) >= 8192 && str_contains($body, 'ftyp'), "Chatty stderr child (>64KB pipe capacity) streams video without deadlock (got $code, len " . strlen($body) . ')');
        assert(empty(glob("$testTmpDir/kura_stream_err_*")), "No stderr temp files leaked after chatty stream");
        $stop();
        echo "✓ Chatty stderr child: 200 video streamed progressively without pipe deadlock OK\n";

        // 5. Abort cleanup: client early disconnect terminates child tree and frees slots promptly
        @unlink($chattyPidFile);
        touch("$binDir/slow_mode.flag");

        $port = $start([
            'PATH' => $binDir . PATH_SEPARATOR . getenv('PATH'),
            'FAKE_STREAM_PID_FILE' => $chattyPidFile,
        ]);
        $fp = fsockopen('127.0.0.1', $port, $errno, $errstr, 3);
        assert(is_resource($fp), "Could not connect for abort test: $errstr");
        $req = "GET /api/stream/{$show}_e3?transcode=1 HTTP/1.1\r\n"
            . "Host: 127.0.0.1:$port\r\n"
            . "Authorization: Bearer $token\r\n"
            . "X-Requested-With: XMLHttpRequest\r\n"
            . "Connection: close\r\n\r\n";
        fwrite($fp, $req);
        stream_set_blocking($fp, false);

        // Ensure 200 OK and video data actually began streaming before disconnect
        $recvd = '';
        $has200 = false;
        $hasVideo = false;
        $t0 = microtime(true);
        while (!feof($fp) && (microtime(true) - $t0) < 5.0) {
            $chunk = fread($fp, 4096);
            if ($chunk === false || $chunk === '') {
                usleep(10000);
                continue;
            }
            $recvd .= $chunk;
            if (str_contains($recvd, "HTTP/1.1 200") || str_contains($recvd, "HTTP/1.0 200")) {
                $has200 = true;
            }
            if (str_contains($recvd, 'ftyp')) {
                $hasVideo = true;
                break;
            }
        }
        assert($has200, "Must have received HTTP 200 before client abort");
        assert($hasVideo, "Must have received video start (ftyp) before client abort");
        assert(microtime(true) - $t0 < 5.0, 'Video must start before the 30-second child finishes');

        // Disconnect client now
        fclose($fp);
        $disconnectTime = microtime(true);

        $childPid = 0;
        for ($i = 0; $i < 30; $i++) {
            if (is_file($chattyPidFile) && filesize($chattyPidFile) > 0) {
                $childPid = (int)file_get_contents($chattyPidFile);
                if ($childPid > 1) break;
            }
            usleep(50000);
        }
        assert($childPid > 1, "Child process must have started");

        $alive = true;
        $reapedTime = null;
        try {
            // Child naturally runs for 30s; assert it is reaped within a strict shorter bound (e.g. < 4.0s)
            for ($i = 0; $i < 80; $i++) {
                if (PHP_OS_FAMILY === 'Windows') {
                    $p = @proc_open('cmd.exe /c tasklist /FI "PID eq ' . $childPid . '" 2>NUL', [1 => ['pipe', 'w']], $tPipes);
                    if (is_resource($p)) {
                        $tOut = stream_get_contents($tPipes[1]);
                        fclose($tPipes[1]);
                        proc_close($p);
                        $alive = str_contains($tOut, (string)$childPid);
                    }
                } else {
                    $alive = file_exists("/proc/$childPid");
                }
                if (!$alive) {
                    $reapedTime = microtime(true) - $disconnectTime;
                    break;
                }
                usleep(50000);
            }
            assert(!$alive, "Child process tree must be terminated upon client abort (still alive after abort timeout)");
            assert($reapedTime !== null && $reapedTime < 4.0, sprintf("Child was reaped promptly (%.2fs < 4.0s, child total runtime is 30s)", $reapedTime));
        } finally {
            if ($alive && $childPid > 1) {
                FfmpegScanner::terminateProcessTree($childPid);
            }
            @unlink("$binDir/slow_mode.flag");
        }

        // Verify slot is freed via real availability endpoint
        [$avCode, , $avBody] = $get($port, "/api/stream/{$show}_e3/availability?start=0&session=abort_check_1");
        $avJson = json_decode($avBody, true);
        assert($avCode === 200 && ($avJson['busy'] ?? true) === false, "Availability endpoint must report not busy after abort (got $avCode: $avBody)");

        // Verify slot is reusable via a real next stream request
        [$nextCode, $nextType, $nextBody] = $get($port, "/api/stream/{$show}_e3?transcode=1");
        assert($nextCode === 200 && stripos($nextType, 'video/mp4') === 0 && strlen($nextBody) >= 8192, "Next stream request successfully acquires slot and streams video after abort (got $nextCode)");

        // Verify stderr temp files were cleaned up after abort and nextstream
        assert(empty(glob("$testTmpDir/kura_stream_err_*")), "Stderr temp files must be removed after aborted stream and next stream");

        $stop();
        echo "✓ Abort cleanup: client early disconnect terminates child tree, frees slots, and cleans temp files OK\n";
    }
} finally {
    if ($server !== null) { kura_stop_server($server); $server = null; }
    $cleanup();
}
echo "Stream failure behaviour tests passed!\n";

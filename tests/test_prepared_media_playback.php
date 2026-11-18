<?php
/** HTTP byte/range routing for prepared audio variants, with working poison executables. */
define('TESTING_MODE', true);
$run = 'prepared_play_' . bin2hex(random_bytes(6));
$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $run;
$library = $base . '/library';
putenv('MEDIA_LIBRARY_PATH=' . $library);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../php_backend/controllers/PlayerController.php';
require_once __DIR__ . '/helpers/http_server.php';
assert(str_ends_with(DB_NAME, '_test'), 'A disposable _test database is required');
$db = Database::getConnection();
$package = $library . '/Prepared/' . $run;
$media = $package . '/media';
assert(mkdir($media, 0777, true), 'Owned fixture directory must be created');
$main = $media . '/main.mp4';
$alternate = $media . '/alternate.mp4';
$mainBytes = 'PRIMARY_MP4_BYTES_FOR_NATIVE_MULTI_TRACK';
$alternateBytes = 'SECONDARY_MP4_BYTES_FOR_PREPARED_AUDIO';
file_put_contents($main, $mainBytes);
file_put_contents($alternate, $alternateBytes);
$poisonLog = $base . '/poison.log';
$poison = $base . (PHP_OS_FAMILY === 'Windows' ? '/poison.cmd' : '/poison.sh');
file_put_contents($poison, PHP_OS_FAMILY === 'Windows'
    ? "@echo off\r\n@echo invoked>>\"" . str_replace('/', '\\', $poisonLog) . "\"\r\n@exit /b 93\r\n"
    : "#!/bin/sh\nprintf invoked >> " . escapeshellarg($poisonLog) . "\nexit 93\n");
chmod($poison, 0755);
$router = $base . '/router.php';
file_put_contents($router, '<?php' . "\n"
    . 'if (PHP_SAPI !== "cli-server" || getenv("KURA_PREPARED_PLAYBACK_TEST") !== "1") { http_response_code(404); exit; }' . "\n"
    . 'define("FFMPEG_PATH", ' . var_export($poison, true) . ');' . "\n"
    . 'define("FFPROBE_PATH", ' . var_export($poison, true) . ');' . "\n"
    . 'require ' . var_export(dirname(__DIR__) . '/php_backend/router.php', true) . ';' . "\n");
$server = null;
$user = $run;
$episodeId = $run . '_S1_E1';
$tracks = [
    ['index' => 1, 'track_number' => 0, 'codec' => 'aac', 'channels' => 2, 'language' => 'jpn',
        'prepared_profile' => 'h264-aac-stereo-v1', 'prepared_path' => 'Prepared/' . $run . '/media/main.mp4'],
    ['index' => 2, 'track_number' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'spa',
        'prepared_profile' => 'h264-aac-stereo-v1', 'prepared_path' => 'Prepared/' . $run . '/media/alternate.mp4'],
];
try {
    exec(escapeshellarg($poison), $discard, $poisonExit);
    assert($poisonExit === 93 && is_file($poisonLog), 'Poison executable must really run and record calls');
    unlink($poisonLog);
    DbHelper::registerUser($user, 'fixture-only-password-' . $run);
    $profile = DbHelper::getUserProfiles($user)[0];
    $token = AuthMiddleware::createToken(['username' => $user, 'role' => 'user', 'profile_id' => $profile['id'],
        'profile_name' => $profile['name'], 'exp' => time() + 1800]);
    DbHelper::saveShow(['id' => $run, 'title' => 'Prepared audio routing fixture']);
    DbHelper::saveEpisode(['id' => $episodeId, 'show_id' => $run, 'season_number' => 1, 'episode_number' => 1,
        'filepath' => $main, 'duration' => 10, 'size' => strlen($mainBytes), 'video_codec' => 'h264', 'audio_tracks' => $tracks]);
    DbHelper::setEpisodeVideoFormat($episodeId, 'yuv420p', 8);
    [$server, $port] = kura_start_server(['MEDIA_LIBRARY_PATH' => $library, 'KURA_PREPARED_PLAYBACK_TEST' => '1', 'KURA_ALLOW_MEDIA_PROCESSING' => '0', 'X_ACCEL' => '0'], $router);
    $url = '/api/stream/' . $episodeId;
    echo "[1/4] Prepared alternate audio serves exact bytes and HTTP ranges without FFmpeg...\n";
    [$status, , , $body] = kura_http($port, 'GET', $url . '?audio=1', null, $token);
    assert($status === 200 && $body === $alternateBytes, 'Alternate audio must serve its prepared file, not the main file');
    [$status, $headers, , $body] = kura_http($port, 'GET', $url . '?audio=1', null, $token, "Range: bytes=2-8\r\n");
    assert($status === 206 && $body === substr($alternateBytes, 2, 7), 'Ranges must use the selected variant');
    assert(($headers['content-range'] ?? '') === 'bytes 2-8/' . strlen($alternateBytes), 'Range length must refer to the variant');
    [$status, , $availability] = kura_http($port, 'GET', $url . '/availability?audio=1', null, $token);
    assert($status === 200 && ($availability['mode'] ?? '') === 'direct', 'Availability must agree with prepared streaming');

    echo "[2/4] Native direct and default audio retain the multi-track main file...\n";
    foreach (['?audio=0', '?audio=1&direct=1'] as $query) {
        [$status, , , $body] = kura_http($port, 'GET', $url . $query, null, $token);
        assert($status === 200 && $body === $mainBytes, 'Native/default playback must retain the main file');
    }
    [$status, $headers] = kura_http($port, 'HEAD', $url . '?audio=1', null, $token);
    assert($status === 200 && (int) ($headers['content-length'] ?? 0) === strlen($alternateBytes), 'HEAD must describe the variant');

    echo "[3/4] Authentication and unavailable/unsafe variant paths fail before processing...\n";
    [$status] = kura_http($port, 'GET', $url . '?audio=1');
    assert($status === 401, 'Prepared files must require the existing stream authorization');
    [$status] = kura_http($port, 'GET', $url . '?audio=99', null, $token);
    assert($status === 404, 'Unknown prepared audio cannot fall back to live remux');
    foreach (['../outside.mp4', 'Prepared/other_package/media/alternate.mp4', 'Prepared/' . $run . '/media/missing.mp4'] as $badPath) {
        $invalid = $tracks;
        $invalid[1]['prepared_path'] = $badPath;
        $db->prepare('UPDATE episodes SET audio_tracks = ? WHERE id = ?')->execute([json_encode($invalid), $episodeId]);
        [$status] = kura_http($port, 'GET', $url . '?audio=1', null, $token);
        assert($status === 404, 'Missing or escaping variant must fail closed');
    }
    echo "[4/4] Legacy metadata keeps its original stream decision...\n";
    assert(!PlayerController::canDirectPlay(['video_codec' => 'h264', 'bit_depth' => 8,
        'audio_tracks' => [['codec' => 'aac'], ['codec' => 'aac']]], $main, ['audio' => 1]), 'Legacy secondary audio must retain the existing remux behavior');
    // Even explicit requests for a conversion or live subtitle extraction must not launch a media tool.
    $db->prepare('UPDATE episodes SET audio_tracks = ? WHERE id = ?')->execute([json_encode($tracks), $episodeId]);
    foreach (['?start=2', '?audio=1&start=2&codec=h264&transcode=1', '/availability?start=2'] as $suffix) {
        [$status, , $response] = kura_http($port, 'GET', $url . $suffix, null, $token);
        assert($status === 409 && ($response['code'] ?? '') === 'MEDIA_PREPARATION_REQUIRED',
            'The receiver must refuse all server-side conversions');
    }
    [$status] = kura_http($port, 'GET', '/api/subtitles/' . $episodeId . '/0', null, $token);
    assert($status === 404, 'An unprepared subtitle must stay unavailable rather than be extracted');
    assert(!is_file($poisonLog), 'No ffmpeg/ffprobe command may run for these receiver requests');
    echo "Prepared audio HTTP routing passed.\n";
} finally {
    if ($server !== null) kura_stop_server($server);
    DbHelper::deleteShow($run);
    DbHelper::deleteUserAccount($user);
    $resolved = realpath($base);
    $temp = realpath(sys_get_temp_dir());
    if ($resolved !== false && $temp !== false && dirname($resolved) === $temp && basename($resolved) === $run) {
        foreach ([$main, $alternate, $router, $poison, $poisonLog] as $file) {
            if (is_file($file)) unlink($file);
        }
        foreach ([$media, $package, $library . '/Prepared', $library, $base] as $dir) {
            if (is_dir($dir)) rmdir($dir);
        }
    }
}

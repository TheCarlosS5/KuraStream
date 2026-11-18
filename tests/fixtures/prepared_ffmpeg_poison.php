<?php
/**
 * Auto-prepend poison fixture for production smoke testing.
 *
 * Intercepts all FFmpeg and ffprobe calls during prepared media import and streaming,
 * proving that NO server-side heavy processing is performed on the receiver.
 */

(function () {
    $smokeVal = getenv('KURA_PRODUCTION_SMOKE') ?: ($_ENV['KURA_PRODUCTION_SMOKE'] ?? ($_SERVER['KURA_PRODUCTION_SMOKE'] ?? ''));
    $smokeActive = ($smokeVal === '1');

    $dbName = (string)(getenv('DB_NAME') ?: ($_ENV['DB_NAME'] ?? ($_SERVER['DB_NAME'] ?? '')));
    $validDb = ($dbName !== '' && str_ends_with($dbName, '_test'));

    $workDir = getenv('KURA_SMOKE_WORK') ?: ($_ENV['KURA_SMOKE_WORK'] ?? ($_SERVER['KURA_SMOKE_WORK'] ?? '/kura-smoke'));
    $markerExists = is_file($workDir . '/.smoke_marker');
    $validSapi = in_array(PHP_SAPI, ['cli', 'fpm-fcgi', 'cli-server'], true);

    if (!$smokeActive || !$validDb || !$markerExists || !$validSapi) {
        if (PHP_SAPI !== 'cli') {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Not Found\n";
        }
        exit(1);
    }

    $poisonScript = $workDir . '/poison.sh';
    $binDir = $workDir . '/bin';

    if (!defined('FFMPEG_PATH')) {
        define('FFMPEG_PATH', $poisonScript);
    }
    if (!defined('FFPROBE_PATH')) {
        define('FFPROBE_PATH', $poisonScript);
    }

    putenv("FFMPEG_PATH={$poisonScript}");
    putenv("FFPROBE_PATH={$poisonScript}");

    $currentPath = (string)getenv('PATH');
    if (!str_starts_with($currentPath, $binDir . PATH_SEPARATOR)) {
        putenv("PATH={$binDir}" . PATH_SEPARATOR . $currentPath);
    }
})();

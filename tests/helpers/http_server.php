<?php
/**
 * Helpers for tests that need the real router: start `php -S` on a free port and talk HTTP to it.
 * The child process does NOT define TESTING_MODE, so it behaves like production (global error handler,
 * strict session validation).
 */

/** PHP subprocess arguments with the same available extensions as the test runner. */
function kura_php_command(array $args): array {
    $root = dirname(__DIR__, 2);
    $iniPath = PHP_OS_FAMILY === 'Windows'
        ? $root . DIRECTORY_SEPARATOR . 'php.ini'
        : (php_ini_loaded_file() ?: null);
    $extDir = null;
    $candidates = [
        ini_get('extension_dir'),
        dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext',
        $root . DIRECTORY_SEPARATOR . '.tools' . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'ext',
    ];
    foreach ($candidates as $c) {
        if (!empty($c) && is_dir($c)) {
            $extDir = realpath($c) ?: $c;
            break;
        }
    }

    $cmd = [PHP_BINARY];
    if ($extDir !== null) {
        $cmd[] = '-d';
        $cmd[] = "extension_dir={$extDir}";
    }
    if ($iniPath !== null && is_file($iniPath)) {
        $cmd[] = '-c';
        $cmd[] = $iniPath;
    } elseif ($extDir !== null) {
        $needed = array_unique(array_merge(['pdo_mysql', 'curl', 'mbstring', 'fileinfo', 'pdo_sqlite', 'openssl', 'sqlite3'], get_loaded_extensions()));
        foreach ($needed as $ext) {
            $dll = $extDir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? "php_{$ext}.dll" : "{$ext}.so");
            if (file_exists($dll)) {
                $cmd[] = '-d';
                $cmd[] = "extension={$ext}";
            }
        }
    }
    return array_merge($cmd, $args);
}

/**
 * Merges environment variable maps.
 * On Windows, environment variable names are case-insensitive. Later keys replace earlier keys
 * case-insensitively so that duplicate keys with different casing (e.g. 'Path' and 'PATH')
 * are eliminated.
 * On non-Windows (Linux, etc.), environment variable names are case-sensitive and merged standardly.
 *
 * @param array<string, string> ...$maps
 * @return array<string, string>
 */
function kura_merge_env(array ...$maps): array {
    if (PHP_OS_FAMILY !== 'Windows') {
        return array_merge(...$maps);
    }
    $merged = [];
    $lowerMap = [];
    foreach ($maps as $map) {
        foreach ($map as $key => $val) {
            $keyStr = (string)$key;
            $lower = strtolower($keyStr);
            if (isset($lowerMap[$lower])) {
                unset($merged[$lowerMap[$lower]]);
            }
            $merged[$keyStr] = (string)$val;
            $lowerMap[$lower] = $keyStr;
        }
    }
    return $merged;
}

/** @return array{0: resource, 1: int} process handle and port */
function kura_start_server(array $env = [], ?string $routerPath = null): array {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $root = dirname(__DIR__, 2);
    $router = $routerPath !== null ? $routerPath : ($root . '/php_backend/router.php');
    $cmd = kura_php_command(['-S', "127.0.0.1:$port", $router]);

    $defaults = [
        'JWT_SECRET' => defined('JWT_SECRET') ? JWT_SECRET : bin2hex(random_bytes(32)),
        'PHP_CLI_SERVER_WORKERS' => '4',
        'KURA_USE_DIST' => '0',
    ];
    $mergedEnv = kura_merge_env(getenv(), $defaults, $env);
    if (PHP_OS_FAMILY === 'Windows') {
        // PHP uses the Windows temporary-directory variables instead of TMPDIR.
        if (!empty($env['TMPDIR'])) {
            $mergedEnv = kura_merge_env($mergedEnv, [
                'TEMP' => $env['TEMP'] ?? $env['TMPDIR'],
                'TMP' => $env['TMP'] ?? $env['TMPDIR'],
            ]);
        }
        $fallback = [];
        foreach (['SystemRoot', 'WINDIR', 'ComSpec', 'PATHEXT', 'TEMP', 'TMP', 'SYSTEMDRIVE'] as $k) {
            $val = getenv($k);
            if ($val !== false) {
                $exists = false;
                foreach ($mergedEnv as $mk => $_) {
                    if (strcasecmp($mk, $k) === 0) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $fallback[$k] = $val;
                }
            }
        }
        if (!empty($fallback)) {
            $mergedEnv = kura_merge_env($mergedEnv, $fallback);
        }
    }

    $proc = proc_open($cmd,
        [0 => ['pipe', 'r'], 1 => ['file', (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w'], 2 => ['file', (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w']], $pipes, $root, $mergedEnv);
    assert(is_resource($proc), 'Could not start the PHP built-in server');
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if ($fp !== false) {
            fclose($fp);
            $up = true;
            break;
        }
        usleep(100000);
    }
    assert($up, 'Built-in server did not start');
    return [$proc, $port];
}

function kura_stop_server($proc): void {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
}

/** @return array{0: int, 1: array<string,string>, 2: array|null, 3: string} status, lower-cased headers, decoded JSON, raw body */
function kura_http(int $port, string $method, string $path, ?array $json = null, ?string $bearer = null, string $extraHeaders = ''): array {
    $headers = "Content-Type: application/json\r\n" . $extraHeaders;
    if ($bearer !== null) {
        $headers .= "Authorization: Bearer {$bearer}\r\n";
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 20,
        'header' => $headers, 'content' => $json !== null ? json_encode($json) : '']]);
    $raw = (string)@file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
    $out = [];
    foreach ($http_response_header ?? [] as $h) {
        if (str_contains($h, ':')) { [$k, $v] = explode(':', $h, 2); $out[strtolower(trim($k))] = trim($v); }
    }
    return [(int)($m[1] ?? 0), $out, json_decode($raw, true), $raw];
}

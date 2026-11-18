<?php
/**
 * CLI fixture for production stack smoke testing.
 *
 * Implements:
 * --prepare: Generates 2s MKV, runs MediaStation::prepare, installs poison wrapper, tests positive poison control
 * --import: Imports prepared package with PreparedMediaImporter, seeds users/tokens/profiles
 * --check: HTTP verification against live nginx (401, /_media/ 403, 200, audio variant 200, 206 range, HEAD, direct mode, ASS, fonts, kids 403, poison log absent)
 * --check-upload: Proves /api/import rejects unprepared multipart uploads without writing a show directory
 * --cleanup: Clean removal of seeded database records
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    fwrite(STDERR, "Error: CLI execution only.\n");
    exit(1);
}

// Exception handler to guarantee exit(1) without leaking secret traces
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
});

// Explicit contract assertion that cannot be compiled away by zend.assertions=-1
function expect(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Dynamically discover application ROOT_DIR containing php_backend/config.php
$rootDir = null;
$candidates = [
    getenv('KURA_APP_DIR') ?: null,
    '/app',
    dirname(__DIR__, 2),
    dirname(__DIR__, 1),
    getcwd(),
];
foreach ($candidates as $cand) {
    if ($cand && is_file($cand . '/php_backend/config.php')) {
        $rootDir = realpath($cand) ?: $cand;
        break;
    }
}

if ($rootDir === null) {
    fwrite(STDERR, "Error: Could not determine application ROOT_DIR containing php_backend/config.php.\n");
    exit(1);
}

require_once $rootDir . '/php_backend/config.php';

$smokeVal = getenv('KURA_PRODUCTION_SMOKE') ?: ($_ENV['KURA_PRODUCTION_SMOKE'] ?? ($_SERVER['KURA_PRODUCTION_SMOKE'] ?? ''));
$smokeActive = ($smokeVal === '1');

$dbName = (string)(getenv('DB_NAME') ?: ($_ENV['DB_NAME'] ?? ($_SERVER['DB_NAME'] ?? '')));
$validDb = ($dbName !== '' && str_ends_with($dbName, '_test'));

if (!$smokeActive || !$validDb) {
    fwrite(STDERR, "Error: Fixture requires KURA_PRODUCTION_SMOKE=1 and DB_NAME ending in _test.\n");
    exit(1);
}

// Argument parsing
$mode = null;
$workDir = getenv('KURA_SMOKE_WORK') ?: ($_ENV['KURA_SMOKE_WORK'] ?? ($_SERVER['KURA_SMOKE_WORK'] ?? '/kura-smoke'));
$outputDir = $workDir . '/packages';
$libraryDir = defined('LIBRARY_DIR') ? LIBRARY_DIR : (getenv('MEDIA_LIBRARY_PATH') ?: (ROOT_DIR . '/library'));
$nginxUrl = 'http://127.0.0.1:3001';

for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    if ($arg === '--prepare' || $arg === '--import' || $arg === '--check' || $arg === '--check-upload' || $arg === '--cleanup') {
        $mode = substr($arg, 2);
    } else if ($arg === '--work-dir' && isset($argv[$i + 1])) {
        $workDir = $argv[++$i];
    } else if (str_starts_with($arg, '--work-dir=')) {
        $workDir = substr($arg, 11);
    } else if ($arg === '--output-dir' && isset($argv[$i + 1])) {
        $outputDir = $argv[++$i];
    } else if (str_starts_with($arg, '--output-dir=')) {
        $outputDir = substr($arg, 13);
    } else if ($arg === '--library-dir' && isset($argv[$i + 1])) {
        $libraryDir = $argv[++$i];
    } else if (str_starts_with($arg, '--library-dir=')) {
        $libraryDir = substr($arg, 14);
    } else if ($arg === '--nginx-url' && isset($argv[$i + 1])) {
        $nginxUrl = $argv[++$i];
    } else if (str_starts_with($arg, '--nginx-url=')) {
        $nginxUrl = substr($arg, 12);
    }
}

if ($mode === null) {
    fwrite(STDERR, "Error: One of --prepare, --import, --check, --check-upload, --cleanup is required.\n");
    exit(1);
}

$markerFile = $workDir . '/.smoke_marker';
if (!is_file($markerFile)) {
    fwrite(STDERR, "Error: Work directory missing .smoke_marker: {$workDir}\n");
    exit(1);
}

$stateFile = $workDir . '/state.json';

function getState(string $stateFile): array {
    if (!is_file($stateFile)) {
        throw new RuntimeException("State file missing: {$stateFile}");
    }
    $data = json_decode(file_get_contents($stateFile), true);
    if (!is_array($data)) {
        throw new RuntimeException("Corrupted state file: {$stateFile}");
    }
    return $data;
}

function saveState(string $stateFile, array $data): void {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    file_put_contents($stateFile, $json);
    @chmod($stateFile, 0600);
}

function curlRequest(string $url, string $method = 'GET', array $headers = [], $postData = null): array {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    } else if ($postData !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    }

    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("cURL failed to {$url}: {$err}");
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $headerStr = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);

    $parsedHeaders = [];
    foreach (explode("\r\n", $headerStr) as $line) {
        if (str_contains($line, ':')) {
            list($k, $v) = explode(':', $line, 2);
            $parsedHeaders[strtolower(trim($k))] = trim($v);
        }
    }

    return ['status' => $httpCode, 'headers' => $parsedHeaders, 'body' => $body];
}

// -----------------------------------------------------------------------------
// MODE: PREPARE
// -----------------------------------------------------------------------------
if ($mode === 'prepare') {
    $rand = bin2hex(random_bytes(4));
    $pkgId = "smoke_pkg_{$rand}";
    $showId = "smoke_show_{$rand}";
    $epId = "smoke_ep_{$rand}";

    // 1. Setup Poison Script and Bin directory in workDir
    $binDir = $workDir . '/bin';
    @mkdir($binDir, 0777, true);
    @chmod($binDir, 0777);
    $poisonScript = $workDir . '/poison.sh';
    $poisonLog = $workDir . '/poison.log';

    $shContent = "#!/bin/sh\necho \"[\$(date -u +%FT%TZ)] poison called: \$*\" >> " . escapeshellarg($poisonLog) . "\nexit 93\n";
    file_put_contents($poisonScript, $shContent);
    @chmod($poisonScript, 0777);

    // Copy poison wrapper to ffmpeg and ffprobe inside binDir
    file_put_contents($binDir . '/ffmpeg', $shContent);
    file_put_contents($binDir . '/ffprobe', $shContent);
    @chmod($binDir . '/ffmpeg', 0777);
    @chmod($binDir . '/ffprobe', 0777);

    // 2. Positive Poison Control: verify wrapper exits 93 and writes poison.log
    $posOut = [];
    $posCode = 0;
    exec(escapeshellarg($poisonScript) . ' --positive-control 2>&1', $posOut, $posCode);
    if ($posCode !== 93 || !is_file($poisonLog) || filesize($poisonLog) === 0) {
        fwrite(STDERR, "Error: Poison positive control failed (code={$posCode}, log_exists=" . (int)is_file($poisonLog) . ")\n");
        exit(1);
    }
    file_put_contents($poisonLog, ''); // Truncate log to 0 bytes for actual runtime assertions
    @chmod($poisonLog, 0666);

    // 3. Generate 2s MKV source media
    $srcDir = $workDir . '/source';
    @mkdir($srcDir, 0777, true);
    @chmod($srcDir, 0777);
    $sourceMkv = $srcDir . '/source.mkv';

    $engSrt = $srcDir . '/eng.srt';
    file_put_contents($engSrt, "1\n00:00:00,000 --> 00:00:02,000\nEnglish Subtitle\n");

    $spaAss = $srcDir . '/spa.ass';
    file_put_contents($spaAss, "[Script Info]\nTitle: Smoke Test\nScriptType: v4.00+\n[Events]\nDialogue: 0,0:00:00.00,0:00:02.00,Default,,0,0,0,,Subtítulo en Español\n");

    $fontFile = ROOT_DIR . '/frontend/vendor/subtitles-octopus/default.ttf';
    if (!is_file($fontFile)) {
        fwrite(STDERR, "Error: Default font file not found: {$fontFile}\n");
        exit(1);
    }

    $genCmd = sprintf(
        'ffmpeg -nostdin -y -v error -f lavfi -i testsrc=duration=2:size=640x360:rate=24 ' .
        '-f lavfi -i sine=frequency=440:duration=2 ' .
        '-f lavfi -i sine=frequency=880:duration=2 ' .
        '-i %s -i %s -attach %s -metadata:s:t:0 mimetype=application/x-truetype-font ' .
        '-c:v libx264 -pix_fmt yuv420p -c:a pcm_s16le -c:s copy ' .
        '-map 0:v -map 1:a -map 2:a -map 3:s -map 4:s ' .
        '-metadata:s:a:0 language=jpn -metadata:s:a:0 title="Japonés" ' .
        '-metadata:s:a:1 language=spa -metadata:s:a:1 title="Español" ' .
        '-metadata:s:s:0 language=eng -metadata:s:s:0 title="English" ' .
        '-metadata:s:s:1 language=spa -metadata:s:s:1 title="Español" ' .
        '%s 2>&1',
        escapeshellarg($engSrt),
        escapeshellarg($spaAss),
        escapeshellarg($fontFile),
        escapeshellarg($sourceMkv)
    );

    exec($genCmd, $genOut, $genStatus);
    if ($genStatus !== 0 || !is_file($sourceMkv)) {
        fwrite(STDERR, "Error: Failed to generate test MKV source: " . implode("\n", $genOut) . "\n");
        exit(1);
    }

    // 4. Run real MediaStation::prepare
    require_once ROOT_DIR . '/php_backend/services/MediaStation.php';

    $job = [
        'package_id' => $pkgId,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'show' => [
            'id' => $showId,
            'title' => "Smoke Test Show {$rand}",
            'media_type' => 'anime',
        ],
        'episodes' => [
            [
                'id' => $epId,
                'source_file' => $sourceMkv,
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Smoke Episode 1',
            ],
        ],
    ];

    $prepRes = MediaStation::prepare($job, $outputDir, [
        'apply' => true,
        'analyze_intros' => false,
        'translate' => false,
    ]);

    if (($prepRes['status'] ?? '') !== 'ready') {
        fwrite(STDERR, "Error: MediaStation::prepare status is not ready: " . json_encode($prepRes) . "\n");
        exit(1);
    }

    $packageDir = $prepRes['package_dir'] ?? ($outputDir . '/' . $pkgId);
    $manifestPath = $packageDir . '/manifest.json';
    if (!is_file($manifestPath)) {
        fwrite(STDERR, "Error: Prepared manifest missing: {$manifestPath}\n");
        exit(1);
    }
    $manifestData = json_decode(file_get_contents($manifestPath), true);

    $state = [
        'package_id' => $pkgId,
        'show_id' => $showId,
        'episode_id' => $epId,
        'package_dir' => $packageDir,
        'manifest_sha256' => $prepRes['manifest_sha256'] ?? '',
        'video_path' => $manifestData['episodes'][0]['video_path'] ?? 'media/S01E01.mp4',
        'variant_path' => $manifestData['episodes'][0]['audio_variants'][1]['path'] ?? 'media/S01E01.spa.mp4',
        'poison_log' => $poisonLog,
        'font_name' => 'default.ttf',
    ];
    saveState($stateFile, $state);

    echo "PASS: package prepared ({$pkgId})\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// MODE: IMPORT
// -----------------------------------------------------------------------------
if ($mode === 'import') {
    $state = getState($stateFile);
    $packageDir = $state['package_dir'];
    $secret = (string)getenv('KURA_DELIVERY_SECRET');

    if (strlen($secret) < 32) {
        fwrite(STDERR, "Error: KURA_DELIVERY_SECRET must be at least 32 bytes\n");
        exit(1);
    }

    require_once ROOT_DIR . '/php_backend/services/PreparedMediaPackage.php';
    require_once ROOT_DIR . '/php_backend/services/PreparedMediaImporter.php';
    require_once ROOT_DIR . '/php_backend/db.php';
    require_once ROOT_DIR . '/php_backend/middleware/AuthMiddleware.php';

    // 1. Run PreparedMediaImporter apply
    $receipt = PreparedMediaImporter::import($packageDir, $libraryDir, $secret, [
        'apply' => true,
        'destination_id' => 'kura_smoke_dest',
    ]);

    if (($receipt['body']['status'] ?? '') !== 'published') {
        fwrite(STDERR, "Error: Importer did not return published receipt\n");
        exit(1);
    }

    // 2. Seed database users & profiles
    $pdo = Database::getConnection();
    $rand = substr($state['package_id'], -8);

    $adminUser = "smoke_adm_{$rand}";
    $viewerUser = "smoke_usr_{$rand}";
    $kidsUser = "smoke_kid_{$rand}";

    // Profiles
    $adminProfId = "prof_adm_{$rand}";
    $adultProfId = "prof_adu_{$rand}";
    $kidsProfId = "prof_kid_{$rand}";

    // Persist seeded usernames and profile IDs immediately into state before DB operations
    // so trap/cleanup can remove them even if subsequent seed queries or token generation fail
    $state['admin_user'] = $adminUser;
    $state['viewer_user'] = $viewerUser;
    $state['kids_user'] = $kidsUser;
    $state['admin_profile_id'] = $adminProfId;
    $state['adult_profile_id'] = $adultProfId;
    $state['kids_profile_id'] = $kidsProfId;
    saveState($stateFile, $state);

    $passHash = '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ0123'; // Dummy valid bcrypt

    // Users
    $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :p, 'admin')")->execute(['u' => $adminUser, 'p' => $passHash]);
    $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :p, 'viewer')")->execute(['u' => $viewerUser, 'p' => $passHash]);
    $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :p, 'viewer')")->execute(['u' => $kidsUser, 'p' => $passHash]);

    $pdo->prepare("INSERT INTO user_profiles (id, username, name, is_kids) VALUES (:id, :u, 'AdminProfile', 0)")
        ->execute(['id' => $adminProfId, 'u' => $adminUser]);
    $pdo->prepare("INSERT INTO user_profiles (id, username, name, is_kids, max_rating) VALUES (:id, :u, 'AdultProfile', 0, 'TV-MA')")
        ->execute(['id' => $adultProfId, 'u' => $viewerUser]);
    $pdo->prepare("INSERT INTO user_profiles (id, username, name, is_kids, max_rating) VALUES (:id, :u, 'KidsProfile', 1, 'TV-G')")
        ->execute(['id' => $kidsProfId, 'u' => $kidsUser]);

    // Mark show as adult restricted
    $pdo->prepare("UPDATE shows SET age_rating = 'TV-MA' WHERE id = :id")->execute(['id' => $state['show_id']]);

    // Create JWT tokens
    $adminToken = AuthMiddleware::createToken([
        'username' => $adminUser,
        'role' => 'admin',
        'profile_name' => 'AdminProfile',
        'profile_id' => $adminProfId,
        'exp' => time() + 86400,
    ]);

    $viewerToken = AuthMiddleware::createToken([
        'username' => $viewerUser,
        'role' => 'viewer',
        'profile_name' => 'AdultProfile',
        'profile_id' => $adultProfId,
        'is_kids' => false,
        'exp' => time() + 86400,
    ]);

    $kidsToken = AuthMiddleware::createToken([
        'username' => $kidsUser,
        'role' => 'viewer',
        'profile_name' => 'KidsProfile',
        'profile_id' => $kidsProfId,
        'is_kids' => true,
        'exp' => time() + 86400,
    ]);

    $state['admin_token'] = $adminToken;
    $state['viewer_token'] = $viewerToken;
    $state['kids_token'] = $kidsToken;

    saveState($stateFile, $state);

    echo "PASS: package imported and users seeded\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// MODE: CHECK
// -----------------------------------------------------------------------------
if ($mode === 'check') {
    $state = getState($stateFile);
    $epId = $state['episode_id'];
    $pkgId = $state['package_id'];
    $viewerToken = $state['viewer_token'];
    $kidsToken = $state['kids_token'];

    $authHeader = "Authorization: Bearer {$viewerToken}";
    $kidsAuthHeader = "Authorization: Bearer {$kidsToken}";

    $pkgFinalDir = $libraryDir . '/Prepared/' . $pkgId;
    $mainMp4Disk = $pkgFinalDir . '/' . $state['video_path'];
    $variantMp4Disk = $pkgFinalDir . '/' . $state['variant_path'];

    if (!is_file($mainMp4Disk) || !is_file($variantMp4Disk)) {
        fwrite(STDERR, "Error: Media files missing on disk in {$pkgFinalDir}\n");
        exit(1);
    }
    $mainDiskBytes = file_get_contents($mainMp4Disk);
    $variantDiskBytes = file_get_contents($variantMp4Disk);

    // 1. Health & Index
    $r = curlRequest("{$nginxUrl}/api/health");
    expect($r['status'] === 200, "Health check failed: HTTP {$r['status']}");

    $r = curlRequest("{$nginxUrl}/");
    expect($r['status'] === 200, "Index check failed: HTTP {$r['status']}");

    // 2. Anonymous stream (must 401)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId));
    expect($r['status'] === 401, "Anonymous stream must return 401: HTTP {$r['status']}");

    // 3. Direct /_media/ access (must 403 or 404)
    $r = curlRequest("{$nginxUrl}/_media/Prepared/{$pkgId}/media/S01E01.mp4");
    expect(in_array($r['status'], [403, 404], true), "Direct /_media/ access must return 403 or 404: HTTP {$r['status']}");

    // 4. Authorized main stream (HTTP 200, exact bytes match main MP4 via X-Accel-Redirect)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId), 'GET', [$authHeader]);
    expect($r['status'] === 200, "Authorized stream must return 200: HTTP {$r['status']}");
    expect($r['body'] === $mainDiskBytes, "Authorized stream body must match main MP4 bytes exactly");

    // 5. Audio 1 variant stream (HTTP 200, exact different bytes match variant MP4)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId) . "?audio=1", 'GET', [$authHeader]);
    expect($r['status'] === 200, "Audio variant 1 stream must return 200: HTTP {$r['status']}");
    expect($r['body'] === $variantDiskBytes, "Audio variant 1 stream body must match variant MP4 bytes");
    expect($r['body'] !== $mainDiskBytes, "Audio variant bytes must differ from main MP4 bytes");

    // 6. Range request: bytes=2-9 (HTTP 206, body 8 bytes, Content-Range)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId), 'GET', [$authHeader, 'Range: bytes=2-9']);
    expect($r['status'] === 206, "Range request must return 206: HTTP {$r['status']}");
    $expectedSlice = substr($mainDiskBytes, 2, 8);
    expect($r['body'] === $expectedSlice, "Range slice body must match file bytes 2-9");
    expect(isset($r['headers']['content-range']), "Range response must include Content-Range header");
    expect(str_starts_with($r['headers']['content-range'] ?? '', 'bytes 2-9/'), "Content-Range header format mismatch");

    // 7. HEAD request (HTTP 200, Content-Length match)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId), 'HEAD', [$authHeader]);
    expect($r['status'] === 200, "HEAD request must return 200: HTTP {$r['status']}");
    expect(isset($r['headers']['content-length']), "HEAD response must contain Content-Length");
    expect((int)($r['headers']['content-length'] ?? 0) === strlen($mainDiskBytes), "HEAD Content-Length mismatch");

    // 8. Availability mode direct (/api/stream/{id}/availability)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId) . "/availability", 'GET', [$authHeader]);
    expect($r['status'] === 200, "Stream availability must return 200: HTTP {$r['status']}");
    $checkData = json_decode($r['body'], true);
    expect(!empty($checkData['direct']) || (($checkData['mode'] ?? '') === 'direct'), "Availability probe must report direct playback mode");

    // 9. Native player direct=1 retains main
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId) . "?direct=1", 'GET', [$authHeader]);
    expect($r['status'] === 200, "Native direct=1 must return 200");
    expect($r['body'] === $mainDiskBytes, "Native direct=1 must serve main MP4 bytes");

    // 10. Spanish ASS endpoint text (/api/subtitles/{id}/{track})
    $r0 = curlRequest("{$nginxUrl}/api/subtitles/" . urlencode($epId) . "/0", 'GET', [$authHeader]);
    $r1 = curlRequest("{$nginxUrl}/api/subtitles/" . urlencode($epId) . "/1", 'GET', [$authHeader]);
    $hasSpanish = ($r0['status'] === 200 && str_contains($r0['body'], 'Subtítulo en Español')) ||
                  ($r1['status'] === 200 && str_contains($r1['body'], 'Subtítulo en Español'));
    expect($hasSpanish, "Subtitle endpoint must serve Spanish ASS text");

    // 11. Fonts list & download
    $r = curlRequest("{$nginxUrl}/api/episodes/" . urlencode($epId) . "/fonts", 'GET', [$authHeader]);
    expect($r['status'] === 200, "Fonts endpoint must return 200");
    $fontsData = json_decode($r['body'], true);
    expect(!empty($fontsData['fonts']) && is_array($fontsData['fonts']), "Fonts list must not be empty");
    expect(($fontsData['fonts'][0]['name'] ?? '') === 'default.ttf', "Fonts list must include default.ttf");

    $r = curlRequest("{$nginxUrl}/api/episodes/" . urlencode($epId) . "/fonts/default.ttf", 'GET', [$authHeader]);
    expect($r['status'] === 200, "Font download must return 200");
    $expectedFontBytes = file_get_contents(ROOT_DIR . '/frontend/vendor/subtitles-octopus/default.ttf');
    expect($r['body'] === $expectedFontBytes, "Font download bytes must match default.ttf");

    // 12. Kids restriction (HTTP 403 on adult media)
    $r = curlRequest("{$nginxUrl}/api/stream/" . urlencode($epId), 'GET', [$kidsAuthHeader, 'X-Kids-Mode: 1']);
    expect($r['status'] === 403, "Kids profile must be restricted (HTTP 403) on adult show: HTTP {$r['status']}");

    // 13. ZERO FFmpeg verification: poison log must NOT have recorded calls
    $poisonLog = $state['poison_log'];
    if (is_file($poisonLog) && filesize($poisonLog) > 0) {
        $logContent = file_get_contents($poisonLog);
        fwrite(STDERR, "Error: Poison wrapper was executed during import or playback:\n{$logContent}\n");
        exit(1);
    }

    echo "PASS: all 13 checks passed cleanly (0 FFmpeg calls verified)\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// MODE: CHECK-UPLOAD
// -----------------------------------------------------------------------------
if ($mode === 'check-upload') {
    $state = getState($stateFile);
    $adminToken = $state['admin_token'] ?? '';
    if (empty($adminToken)) {
        fwrite(STDERR, "Error: Admin token missing from state.\n");
        exit(1);
    }
    $pkgFinalDir = $libraryDir . '/Prepared/' . ($state['package_id'] ?? '');
    $mainMp4Disk = $pkgFinalDir . '/' . ($state['video_path'] ?? '');

    if (!is_file($mainMp4Disk)) {
        fwrite(STDERR, "Error: Video file for upload test missing: {$mainMp4Disk}\n");
        exit(1);
    }

    $mainDiskBytes = file_get_contents($mainMp4Disk);
    if ($mainDiskBytes === false || strlen($mainDiskBytes) === 0) {
        fwrite(STDERR, "Error: Video file for upload test is empty or unreadable: {$mainMp4Disk}\n");
        exit(1);
    }

    $rand = substr($state['package_id'], -8);
    $uploadTitle = "Upload Smoke {$rand}";
    $sanitizedUploadDir = "Upload Smoke {$rand}";
    $expectedUploadDir = $libraryDir . '/Anime/' . $sanitizedUploadDir;

    // Record upload identifiers in state before upload so cleanup finds them even on failure
    $state['upload_title'] = $uploadTitle;
    $state['upload_show_id'] = $sanitizedUploadDir;
    $state['upload_dir'] = $expectedUploadDir;
    saveState($stateFile, $state);

    // Multipart upload to /api/import
    $cFile = new CURLFile($mainMp4Disk, 'video/mp4', "upload_smoke_{$rand}.mp4");
    $postFields = [
        'title' => $uploadTitle,
        'mediaType' => 'anime',
        'seasonNumber' => 1,
        'episodeNumber' => 1,
        'videoFile' => $cFile,
    ];

    $uploadHeaders = [
        "Authorization: Bearer {$adminToken}",
    ];

    $r = curlRequest("{$nginxUrl}/api/import", 'POST', $uploadHeaders, $postFields);
    $uploadRes = json_decode($r['body'], true);
    expect($r['status'] === 409 && ($uploadRes['code'] ?? '') === 'MEDIA_PREPARATION_REQUIRED',
        "The receiver must reject the raw import with HTTP 409");
    expect(!is_dir($expectedUploadDir), "A rejected upload must leave no files in the library");

    echo "PASS: direct upload rejected; import prepared packages from the station.\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// MODE: CLEANUP
// -----------------------------------------------------------------------------
if ($mode === 'cleanup') {
    if (!is_file($stateFile)) {
        echo "PASS: cleanup skipped (no state file)\n";
        exit(0);
    }

    try {
        $state = getState($stateFile);
    } catch (Throwable $e) {
        fwrite(STDERR, "Warning: Could not read state file during cleanup: " . $e->getMessage() . "\n");
        $state = [];
    }

    require_once ROOT_DIR . '/php_backend/db.php';
    $pdo = Database::getConnection();

    // 1. Prepared episode & show (exact IDs)
    if (!empty($state['episode_id'])) {
        $pdo->prepare("DELETE FROM episodes WHERE id = :e")->execute(['e' => $state['episode_id']]);
    }
    if (!empty($state['show_id'])) {
        $pdo->prepare("DELETE FROM show_seasons WHERE show_id = :s")->execute(['s' => $state['show_id']]);
        $pdo->prepare("DELETE FROM episodes WHERE show_id = :s")->execute(['s' => $state['show_id']]);
        $pdo->prepare("DELETE FROM shows WHERE id = :s")->execute(['s' => $state['show_id']]);
    }

    // 2. Uploaded episode & show (exact IDs from state, never wildcard queries)
    if (!empty($state['upload_episode_id'])) {
        $pdo->prepare("DELETE FROM episodes WHERE id = :e")->execute(['e' => $state['upload_episode_id']]);
    }
    if (!empty($state['upload_show_id'])) {
        $pdo->prepare("DELETE FROM show_seasons WHERE show_id = :s")->execute(['s' => $state['upload_show_id']]);
        $pdo->prepare("DELETE FROM episodes WHERE show_id = :s")->execute(['s' => $state['upload_show_id']]);
        $pdo->prepare("DELETE FROM shows WHERE id = :s")->execute(['s' => $state['upload_show_id']]);
    }

    // Clean up uploaded show directory on disk (if recorded in state and within libraryDir)
    if (!empty($state['upload_dir']) && is_dir($state['upload_dir'])) {
        $uploadRoot = realpath($libraryDir . '/Anime');
        $uploadTarget = realpath($state['upload_dir']);
        expect(is_string($uploadRoot) && is_string($uploadTarget)
            && dirname($uploadTarget) === $uploadRoot && !is_link($state['upload_dir'])
            && basename($uploadTarget) === ($state['upload_show_id'] ?? ''),
            'Refusing cleanup outside the owned upload directory');
        $cleanDir = function(string $dir) use (&$cleanDir): void {
            $files = @scandir($dir);
            if ($files) {
                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') continue;
                    $p = $dir . '/' . $f;
                    is_dir($p) && !is_link($p) ? $cleanDir($p) : @unlink($p);
                }
            }
            @rmdir($dir);
        };
        $cleanDir($state['upload_dir']);
    }

    // 3. Profiles and users seeded by import (exact IDs from state)
    if (!empty($state['admin_profile_id'])) {
        $pdo->prepare("DELETE FROM user_profiles WHERE id = :id")->execute(['id' => $state['admin_profile_id']]);
    }
    if (!empty($state['adult_profile_id'])) {
        $pdo->prepare("DELETE FROM user_profiles WHERE id = :id")->execute(['id' => $state['adult_profile_id']]);
    }
    if (!empty($state['kids_profile_id'])) {
        $pdo->prepare("DELETE FROM user_profiles WHERE id = :id")->execute(['id' => $state['kids_profile_id']]);
    }

    if (!empty($state['admin_user'])) {
        $pdo->prepare("DELETE FROM user_profiles WHERE username = :u")->execute(['u' => $state['admin_user']]);
        $pdo->prepare("DELETE FROM users WHERE username = :u")->execute(['u' => $state['admin_user']]);
    }
    if (!empty($state['viewer_user'])) {
        $pdo->prepare("DELETE FROM user_profiles WHERE username = :u")->execute(['u' => $state['viewer_user']]);
        $pdo->prepare("DELETE FROM users WHERE username = :u")->execute(['u' => $state['viewer_user']]);
    }
    if (!empty($state['kids_user'])) {
        $pdo->prepare("DELETE FROM user_profiles WHERE username = :u")->execute(['u' => $state['kids_user']]);
        $pdo->prepare("DELETE FROM users WHERE username = :u")->execute(['u' => $state['kids_user']]);
    }

    echo "PASS: cleanup completed\n";
    exit(0);
}

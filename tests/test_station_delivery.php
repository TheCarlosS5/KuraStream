<?php
/**
 * Test suite for StationDelivery:
 * - Package closure and verification (delegates to PreparedMediaPackage)
 * - Signed receipt verification and HMAC tampering detection
 * - Local transport delivery (dry-run with 0 writes, staging, verification, idempotence, collision)
 * - SSH transport validation (strict host key, user_host, POSIX escaping, timeout, fake argv logger)
 * - Mandatory ledger authentication (domain-prefixed HMAC-SHA256, location binding to .station-state)
 * - Root case: same-hash different victim path in old ledger rejected with 0 effects
 * - Invalid ledger schemas: unsigned, non-int size, non-bool retire, asset role with retire=true, renamed file
 * - Dry-run recursive filesystem inventory equality assertions
 * - Verified source retirement (containment, pre-checks, authenticated journal, partial failure resume)
 */

define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/StationDelivery.php';
require_once __DIR__ . '/../php_backend/services/PreparedMediaPackage.php';
require_once __DIR__ . '/helpers/http_server.php';

echo "Running StationDelivery tests...\n";

$tempBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_delivery_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
mkdir($tempBase, 0755, true);

$secret = '12345678901234567890123456789012_secret_key_32_bytes_min';

function getFsInventory(string $dir): array {
    if (!is_dir($dir)) {
        return [];
    }
    $inv = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($dir) + 1));
        $inv[$rel] = [
            'is_dir' => $item->isDir(),
            'size' => $item->isFile() ? $item->getSize() : 0,
            'sha256' => $item->isFile() ? hash_file('sha256', $item->getPathname()) : null,
        ];
    }
    ksort($inv);
    return $inv;
}

try {
    // ------------------------------------------------------------------------
    // Helper to build a valid package fixture
    // ------------------------------------------------------------------------
    $createPackageFixture = function (string $pkgId, ?string $parentDir = null) use ($tempBase): array {
        $baseDir = $parentDir ?? ($tempBase . DIRECTORY_SEPARATOR . 'packages');
        $pkgDir = $baseDir . DIRECTORY_SEPARATOR . $pkgId;
        $mediaDir = $pkgDir . DIRECTORY_SEPARATOR . 'media';
        $subDir = $pkgDir . DIRECTORY_SEPARATOR . 'subtitles';
        $imgDir = $pkgDir . DIRECTORY_SEPARATOR . 'images';
        mkdir($mediaDir, 0755, true);
        mkdir($subDir, 0755, true);
        mkdir($imgDir, 0755, true);

        $videoFile = $mediaDir . DIRECTORY_SEPARATOR . 'S01E01.mp4';
        $subFile = $subDir . DIRECTORY_SEPARATOR . 'S01E01.spa.ass';
        $imgFile = $imgDir . DIRECTORY_SEPARATOR . 'S01E01.jpg';

        file_put_contents($videoFile, "FAKE_VIDEO_CONTENT_" . $pkgId);
        file_put_contents($subFile, "[Script Info]\nTitle: Test Subtitle " . $pkgId);
        file_put_contents($imgFile, "FAKE_JPEG_IMAGE_CONTENT_" . $pkgId);

        $manifest = [
            'schema_version' => 1,
            'package_id' => $pkgId,
            'profile' => 'h264-aac-stereo-v1',
            'created_at' => '2026-11-16T00:00:00Z',
            'show' => ['id' => 'show1', 'title' => 'Test Show', 'media_type' => 'anime'],
            'assets' => ['poster' => 'images/S01E01.jpg'],
            'steps' => [
                'media' => 'complete',
                'subtitles' => 'complete',
                'fonts' => 'complete',
                'images' => 'complete',
                'intros' => 'complete',
                'translation' => 'not_requested',
            ],
            'episodes' => [[
                'id' => $pkgId . '_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Ep 1',
                'video_path' => 'media/S01E01.mp4',
                'probe' => [
                    'duration' => 60,
                    'video_codec' => 'h264',
                    'pix_fmt' => 'yuv420p',
                    'bit_depth' => 8,
                    'resolution' => '640x360',
                    'fps' => 24,
                    'audio_tracks' => [
                        [
                            'track_number' => 0,
                            'codec' => 'aac',
                            'channels' => 2,
                            'language' => 'jpn',
                        ],
                    ],
                ],
                'audio_variants' => [
                    [
                        'track_number' => 0,
                        'path' => 'media/S01E01.mp4',
                    ],
                ],
                'subtitle_tracks' => [
                    [
                        'track_number' => 0,
                        'codec' => 'ass',
                        'source' => 'external',
                        'path' => 'subtitles/S01E01.spa.ass',
                    ],
                ],
                'fonts' => [],
                'thumbnail_path' => 'images/S01E01.jpg',
                'timings' => [
                    'intro_start' => null,
                    'intro_end' => null,
                    'outro_start' => null,
                    'outro_end' => null,
                ],
            ]],
            'files' => [],
        ];

        $sha = PreparedMediaPackage::writeManifest($pkgDir, $manifest);

        return [
            'dir' => $pkgDir,
            'manifest' => $manifest,
            'manifest_sha256' => $sha,
            'video_file' => $videoFile,
            'sub_file' => $subFile,
            'img_file' => $imgFile,
        ];
    };

    // ------------------------------------------------------------------------
    // 1. Package verification & closure checks
    // ------------------------------------------------------------------------
    echo "  [1/8] Package verification & closure...\n";
    $pkg1 = $createPackageFixture('pkg_001');
    $verifiedManifest = StationDelivery::verifyPackage($pkg1['dir']);
    assert($verifiedManifest['package_id'] === 'pkg_001', 'Package ID verified');
    assert(count($verifiedManifest['files']) === 3, 'All 3 files in inventory');

    // Corrupted file byte
    $tamperedPkg = $createPackageFixture('pkg_tampered');
    file_put_contents($tamperedPkg['video_file'], "CORRUPTED_BYTES");
    $caughtTamper = false;
    try {
        StationDelivery::verifyPackage($tamperedPkg['dir']);
    } catch (Throwable $e) {
        $caughtTamper = true;
    }
    assert($caughtTamper, 'Tampered file byte in package throws exception');

    // Unindexed file on disk
    $unindexedPkg = $createPackageFixture('pkg_unindexed');
    file_put_contents($unindexedPkg['dir'] . DIRECTORY_SEPARATOR . 'unindexed.bin', "rogue data");
    $caughtUnindexed = false;
    try {
        StationDelivery::verifyPackage($unindexedPkg['dir']);
    } catch (Throwable $e) {
        $caughtUnindexed = true;
    }
    assert($caughtUnindexed, 'Unindexed file in package is rejected');

    // Path traversal in manifest
    $traversalPkg = $createPackageFixture('pkg_traversal');
    $badManifest = $traversalPkg['manifest'];
    $badManifest['files']['../escaped.txt'] = ['size' => 10, 'sha256' => 'abc'];
    file_put_contents($traversalPkg['dir'] . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($badManifest));
    $caughtTraversal = false;
    try {
        StationDelivery::verifyPackage($traversalPkg['dir']);
    } catch (Throwable $e) {
        $caughtTraversal = true;
    }
    assert($caughtTraversal, 'Relative path traversal in manifest rejected');

    // ------------------------------------------------------------------------
    // 2. Receipt signing & HMAC verification
    // ------------------------------------------------------------------------
    echo "  [2/8] Receipt signing and HMAC verification...\n";
    $shortSecretCaught = false;
    try {
        StationDelivery::signReceipt(['test' => 1], 'short_secret');
    } catch (InvalidArgumentException $e) {
        $shortSecretCaught = true;
    }
    assert($shortSecretCaught, 'Secret < 32 bytes rejected');

    $receiptBody = [
        'schema_version' => 1,
        'package_id' => 'pkg_001',
        'manifest_sha256' => $pkg1['manifest_sha256'],
        'status' => 'published',
        'published_at' => '2026-11-16T12:00:00Z',
        'destination_id' => 'dest_main',
    ];

    $signedReceipt = StationDelivery::signReceipt($receiptBody, $secret);
    assert(!empty($signedReceipt['signature']), 'Signature generated');

    $verifiedBody = StationDelivery::verifyReceipt($signedReceipt, $secret);
    assert($verifiedBody['package_id'] === 'pkg_001', 'Receipt verified successfully');

    // Tamper with receipt body
    $tamperedReceipt = $signedReceipt;
    $tamperedReceipt['body']['status'] = 'draft';
    $tamperCaught = false;
    try {
        StationDelivery::verifyReceipt($tamperedReceipt, $secret);
    } catch (Throwable $e) {
        $tamperCaught = true;
    }
    assert($tamperCaught, 'Tampered receipt body signature verification fails');

    // Wrong secret
    $wrongSecret = 'wrong_secret_12345678901234567890123456789012';
    $wrongSecretCaught = false;
    try {
        StationDelivery::verifyReceipt($signedReceipt, $wrongSecret);
    } catch (Throwable $e) {
        $wrongSecretCaught = true;
    }
    assert($wrongSecretCaught, 'Verification with wrong secret fails');

    // ------------------------------------------------------------------------
    // 3. Local transport delivery & dry-run zero-mutation assertion
    // ------------------------------------------------------------------------
    echo "  [3/8] Local delivery transport & dry-run zero-mutation...\n";
    $incomingRoot = $tempBase . DIRECTORY_SEPARATOR . 'incoming';
    $libraryRoot = $tempBase . DIRECTORY_SEPARATOR . 'library';
    $receiptDir = $tempBase . DIRECTORY_SEPARATOR . 'pc_receipts';

    // Unit separated importer callable for deterministic unit test
    $mockImporter = function (string $incomingPkg, string $lib, string $sec, array $opts) use ($pkg1): array {
        return StationDelivery::signReceipt([
            'schema_version' => 1,
            'package_id' => 'pkg_001',
            'manifest_sha256' => $pkg1['manifest_sha256'],
            'status' => 'published',
            'published_at' => '2026-11-16T12:00:00Z',
            'destination_id' => $opts['destination_id'] ?? 'dest_local_01',
        ], $sec);
    };

    $localConfig = [
        'transport' => 'local',
        'incoming_root' => $incomingRoot,
        'library_root' => $libraryRoot,
        'destination_id' => 'dest_local_01',
        'receipt_dir' => $receiptDir,
        'importer' => $mockImporter,
    ];

    // Dry-run: apply=false MUST NOT create directories or files
    $invBeforeDeliveryDry = getFsInventory($tempBase);
    $dryRunRes = StationDelivery::deliver($pkg1['dir'], $localConfig, ['apply' => false]);
    $invAfterDeliveryDry = getFsInventory($tempBase);
    assert($dryRunRes['status'] === 'planned', 'Dry run returns planned status');
    assert($invBeforeDeliveryDry === $invAfterDeliveryDry, 'Delivery dry-run causes 0 filesystem mutations');
    assert(!is_dir($incomingRoot), 'Dry run does not create incoming root');
    assert(!is_dir($receiptDir), 'Dry run does not create receipt dir');

    // Apply: apply=true
    $applyRes = StationDelivery::deliver($pkg1['dir'], $localConfig, [
        'apply' => true,
        'secret' => $secret,
    ]);
    assert($applyRes['status'] === 'delivered', 'Delivery reports delivered');
    assert(is_file($applyRes['receipt_path']), 'Receipt file saved locally on PC');

    // Verify published receipt saved on disk
    $savedReceipt = json_decode(file_get_contents($applyRes['receipt_path']), true);
    $verifiedSaved = StationDelivery::verifyReceipt($savedReceipt, $secret);
    assert($verifiedSaved['destination_id'] === 'dest_local_01', 'Destination ID matches');
    assert($verifiedSaved['package_id'] === 'pkg_001', 'Package ID matches');

    // Idempotent retry: delivering identical package again
    $idempotentRes = StationDelivery::deliver($pkg1['dir'], $localConfig, [
        'apply' => true,
        'secret' => $secret,
    ]);
    assert($idempotentRes['status'] === 'delivered', 'Idempotent delivery succeeds');

    // Collision detection: incoming package exists but has different content
    $pkgDiff = $createPackageFixture('pkg_diff');
    $collisionIncoming = $incomingRoot . DIRECTORY_SEPARATOR . 'pkg_diff';
    mkdir($collisionIncoming, 0755, true);
    file_put_contents($collisionIncoming . DIRECTORY_SEPARATOR . 'manifest.json', '{"different":true}');
    $collisionCaught = false;
    try {
        StationDelivery::deliver($pkgDiff['dir'], $localConfig, [
            'apply' => true,
            'secret' => $secret,
        ]);
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'collision')) {
            $collisionCaught = true;
        }
    }
    assert($collisionCaught, 'Collision with differing incoming package detected and aborted');

    // ------------------------------------------------------------------------
    // 4. SSH transport security & fake argv subprocess logger
    // ------------------------------------------------------------------------
    echo "  [4/8] SSH transport security & argv logger...\n";

    // Host validation
    $badHostCaught = false;
    try {
        StationDelivery::validateUserHost('-oProxyCommand=touch /tmp/pwn');
    } catch (InvalidArgumentException $e) {
        $badHostCaught = true;
    }
    assert($badHostCaught, 'Option injection in user_host is rejected');

    $controlCharCaught = false;
    try {
        StationDelivery::validateUserHost("user\nhost");
    } catch (InvalidArgumentException $e) {
        $controlCharCaught = true;
    }
    assert($controlCharCaught, 'Control characters in user_host rejected');

    // Valid user@host
    StationDelivery::validateUserHost('kura@192.168.1.100');
    StationDelivery::validateUserHost('debian-box');
    StationDelivery::validateUserHost('admin@[::1]');

    // Remote POSIX path validation
    $nonPosixCaught = false;
    try {
        StationDelivery::validateRemotePosixPath('C:\\windows\\path', 'path');
    } catch (InvalidArgumentException $e) {
        $nonPosixCaught = true;
    }
    assert($nonPosixCaught, 'Windows path rejected for remote POSIX path');

    $traversalRemoteCaught = false;
    try {
        StationDelivery::validateRemotePosixPath('/var/incoming/../root', 'path');
    } catch (InvalidArgumentException $e) {
        $traversalRemoteCaught = true;
    }
    assert($traversalRemoteCaught, 'Traversal in remote POSIX path rejected');

    // POSIX shell argument escaping
    assert(StationDelivery::escapePosixArg('simple') === "'simple'", 'Simple string quoted');
    assert(StationDelivery::escapePosixArg("it's test") === "'it'\\''s test'", 'Single quote escaped safely');

    $badArgControl = false;
    try {
        StationDelivery::escapePosixArg("bad\0arg");
    } catch (InvalidArgumentException $e) {
        $badArgControl = true;
    }
    assert($badArgControl, 'Null byte in POSIX arg rejected');

    // Strict host key checking enforcement (missing known_hosts_file throws)
    $sshConfigMissingHosts = [
        'transport' => 'ssh',
        'destination_id' => 'remote_01',
        'user_host' => 'kura@192.168.1.50',
        'remote_incoming_root' => '/var/kura/incoming',
        'remote_library_root' => '/var/kura/library',
        'remote_import_script' => '/opt/kurastream/php_backend/scripts/import_media_package.php',
        'remote_receipt_root' => '/var/kura/receipts',
    ];
    $missingHostsCaught = false;
    try {
        StationDelivery::deliver($pkg1['dir'], $sshConfigMissingHosts, ['apply' => true, 'secret' => $secret]);
    } catch (InvalidArgumentException $e) {
        $missingHostsCaught = true;
    }
    assert($missingHostsCaught, 'Missing known_hosts_file rejected');

    // Validation of ssh_config_file and identity_file
    $fakeKnownHosts = $tempBase . DIRECTORY_SEPARATOR . 'fake_known_hosts';
    file_put_contents($fakeKnownHosts, "192.168.1.50 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI...\n");

    $dummySshConfig = $tempBase . DIRECTORY_SEPARATOR . 'test_ssh_config';
    file_put_contents($dummySshConfig, "Host *\n  ServerAliveInterval 60\n");

    $dummyIdFile = $tempBase . DIRECTORY_SEPARATOR . 'test_id_rsa';
    file_put_contents($dummyIdFile, "-----BEGIN OPENSSH PRIVATE KEY-----\ndummy\n-----END OPENSSH PRIVATE KEY-----\n");

    $badSshConfigTest = $sshConfigMissingHosts;
    $badSshConfigTest['known_hosts_file'] = $fakeKnownHosts;
    $badSshConfigTest['ssh_config_file'] = $tempBase . DIRECTORY_SEPARATOR . 'missing_ssh_config';
    $badSshConfigCaught = false;
    try {
        StationDelivery::deliver($pkg1['dir'], $badSshConfigTest, ['apply' => false]);
    } catch (InvalidArgumentException $e) {
        $badSshConfigCaught = true;
    }
    assert($badSshConfigCaught, 'Non-existent ssh_config_file rejected');

    $badIdFileTest = $sshConfigMissingHosts;
    $badIdFileTest['known_hosts_file'] = $fakeKnownHosts;
    $badIdFileTest['identity_file'] = $tempBase . DIRECTORY_SEPARATOR . 'missing_id_file';
    $badIdCaught = false;
    try {
        StationDelivery::deliver($pkg1['dir'], $badIdFileTest, ['apply' => false]);
    } catch (InvalidArgumentException $e) {
        $badIdCaught = true;
    }
    assert($badIdCaught, 'Non-existent identity_file rejected');

    // Subprocess execution with fake SSH / SCP binaries: verify -F, -i, IdentitiesOnly=yes, IdentityAgent=none, StrictHostKeyChecking=yes
    $fakeLogFile = $tempBase . DIRECTORY_SEPARATOR . 'fake_ssh_calls.json';
    @unlink($fakeLogFile);

    $fakeLoggerPhp = $tempBase . DIRECTORY_SEPARATOR . 'fake_logger.php';
    $pkg1ManifestSha = hash_file('sha256', $pkg1['dir'] . DIRECTORY_SEPARATOR . 'manifest.json');
    $stationDeliveryFile = dirname(__DIR__) . '/php_backend/services/StationDelivery.php';

    $fakeLoggerCode = '<?php' . "\n"
        . '$logFile = $argv[1];' . "\n"
        . '$callType = $argv[2];' . "\n"
        . '$manifestSha = $argv[3];' . "\n"
        . '$deliveryPath = $argv[4];' . "\n"
        . '$secret = $argv[5];' . "\n"
        . '$passedArgs = array_slice($argv, 6);' . "\n"
        . '$calls = [];' . "\n"
        . 'if (file_exists($logFile)) {' . "\n"
        . '    $calls = json_decode(file_get_contents($logFile), true) ?: [];' . "\n"
        . '}' . "\n"
        . '$calls[] = [' . "\n"
        . '    \'type\' => $callType,' . "\n"
        . '    \'argv\' => $passedArgs,' . "\n"
        . '];' . "\n"
        . 'file_put_contents($logFile, json_encode($calls, JSON_PRETTY_PRINT));' . "\n"
        . 'try {' . "\n"
        . '    if ($callType === \'scp\') {' . "\n"
        . '        $dest = end($passedArgs);' . "\n"
        . '        if (str_ends_with($dest, \'.receipt.json\')) {' . "\n"
        . '            require_once $deliveryPath;' . "\n"
        . '            $body = [' . "\n"
        . '                \'schema_version\' => 1,' . "\n"
        . '                \'status\' => \'published\',' . "\n"
        . '                \'package_id\' => \'pkg_001\',' . "\n"
        . '                \'manifest_sha256\' => $manifestSha,' . "\n"
        . '                \'destination_id\' => \'remote_01\',' . "\n"
        . '                \'published_at\' => gmdate(\'Y-m-d\TH:i:s\Z\'),' . "\n"
        . '            ];' . "\n"
        . '            $receipt = StationDelivery::signReceipt($body, $secret);' . "\n"
        . '            file_put_contents($dest, json_encode($receipt, JSON_PRETTY_PRINT));' . "\n"
        . '        }' . "\n"
        . '    }' . "\n"
        . '} catch (Throwable $e) {' . "\n"
        . '    file_put_contents($logFile . \'.err\', $e->getMessage() . "\n" . $e->getTraceAsString());' . "\n"
        . '    fwrite(STDERR, $e->getMessage() . "\n");' . "\n"
        . '    exit(1);' . "\n"
        . '}' . "\n"
        . 'exit(0);' . "\n";
    file_put_contents($fakeLoggerPhp, $fakeLoggerCode);

    $isWindows = PHP_OS_FAMILY === 'Windows';
    $fakeSshBin = $tempBase . DIRECTORY_SEPARATOR . ($isWindows ? 'fake_ssh.bat' : 'fake_ssh.sh');
    $fakeScpBin = $tempBase . DIRECTORY_SEPARATOR . ($isWindows ? 'fake_scp.bat' : 'fake_scp.sh');

    if ($isWindows) {
        $sshBat = "@echo off\r\n\"" . PHP_BINARY . "\" \"" . $fakeLoggerPhp . "\" \"" . $fakeLogFile . "\" ssh \"" . $pkg1ManifestSha . "\" \"" . $stationDeliveryFile . "\" \"" . $secret . "\" %*\r\n";
        $scpBat = "@echo off\r\n\"" . PHP_BINARY . "\" \"" . $fakeLoggerPhp . "\" \"" . $fakeLogFile . "\" scp \"" . $pkg1ManifestSha . "\" \"" . $stationDeliveryFile . "\" \"" . $secret . "\" %*\r\n";
        file_put_contents($fakeSshBin, $sshBat);
        file_put_contents($fakeScpBin, $scpBat);
    } else {
        $sshSh = "#!/bin/sh\n\"" . PHP_BINARY . "\" \"" . $fakeLoggerPhp . "\" \"" . $fakeLogFile . "\" ssh \"" . $pkg1ManifestSha . "\" \"" . $stationDeliveryFile . "\" \"" . $secret . "\" \"$@\"\n";
        $scpSh = "#!/bin/sh\n\"" . PHP_BINARY . "\" \"" . $fakeLoggerPhp . "\" \"" . $fakeLogFile . "\" scp \"" . $pkg1ManifestSha . "\" \"" . $stationDeliveryFile . "\" \"" . $secret . "\" \"$@\"\n";
        file_put_contents($fakeSshBin, $sshSh);
        file_put_contents($fakeScpBin, $scpSh);
        chmod($fakeSshBin, 0755);
        chmod($fakeScpBin, 0755);
    }

    $fullSshConfig = [
        'transport' => 'ssh',
        'destination_id' => 'remote_01',
        'user_host' => 'kura@192.168.1.50',
        'known_hosts_file' => $fakeKnownHosts,
        'ssh_config_file' => $dummySshConfig,
        'identity_file' => $dummyIdFile,
        'ssh_bin' => $fakeSshBin,
        'scp_bin' => $fakeScpBin,
        'remote_incoming_root' => '/var/kura/incoming',
        'remote_library_root' => '/var/kura/library',
        'remote_import_script' => '/opt/kurastream/php_backend/scripts/import_media_package.php',
        'remote_receipt_root' => '/var/kura/receipts',
    ];

    $deliveredSsh = StationDelivery::deliver($pkg1['dir'], $fullSshConfig, ['apply' => true, 'secret' => $secret]);
    assert($deliveredSsh['status'] === 'delivered', 'SSH delivery with fake subprocess succeeded');
    assert(file_exists($fakeLogFile), 'Fake subprocess calls logged');

    $calls = json_decode(file_get_contents($fakeLogFile), true);
    assert(is_array($calls) && count($calls) >= 5, 'All SSH/SCP delivery steps executed');

    foreach ($calls as $cIdx => $c) {
        $argvList = $c['argv'];
        assert(in_array('-F', $argvList, true), "Call {$cIdx} contains -F option");
        $fIdx = array_search('-F', $argvList, true);
        assert(StationDelivery::isPathEqual($argvList[$fIdx + 1], $dummySshConfig), "Call {$cIdx} -F points to ssh_config_file");

        assert(in_array('BatchMode=yes', $argvList, true), "Call {$cIdx} contains BatchMode=yes");
        assert(in_array('StrictHostKeyChecking=yes', $argvList, true), "Call {$cIdx} contains StrictHostKeyChecking=yes");

        assert(in_array('-i', $argvList, true), "Call {$cIdx} contains -i option");
        $iIdx = array_search('-i', $argvList, true);
        assert(StationDelivery::isPathEqual($argvList[$iIdx + 1], $dummyIdFile), "Call {$cIdx} -i points to identity_file");

        assert(in_array('IdentitiesOnly=yes', $argvList, true), "Call {$cIdx} contains IdentitiesOnly=yes");
        assert(in_array('IdentityAgent=none', $argvList, true), "Call {$cIdx} contains IdentityAgent=none");
    }

    // Explicitly verify the receipt pull step (last call) has all required options
    $lastCall = end($calls);
    assert($lastCall['type'] === 'scp', 'Receipt pull was performed via scp');
    assert(in_array('-F', $lastCall['argv'], true), 'Receipt pull contains -F option');
    assert(in_array('IdentitiesOnly=yes', $lastCall['argv'], true), 'Receipt pull contains IdentitiesOnly=yes');
    assert(in_array('IdentityAgent=none', $lastCall['argv'], true), 'Receipt pull contains IdentityAgent=none');
    assert(in_array('StrictHostKeyChecking=yes', $lastCall['argv'], true), 'Receipt pull maintains strict host key checking');

    // Fake SSH process execution and timeout kill
    $fakeSshScript = $tempBase . DIRECTORY_SEPARATOR . 'fake_ssh.php';
    file_put_contents($fakeSshScript, "<?php\nsleep(5);\nexit(0);\n");
    $timeoutCaught = false;
    try {
        StationDelivery::runProcess([PHP_BINARY, $fakeSshScript], 1);
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'timed out')) {
            $timeoutCaught = true;
        }
    }
    assert($timeoutCaught, 'Process exceeding timeout is terminated and throws');

    // ------------------------------------------------------------------------
    // 5. Source containment, path traversal & symlinks
    // ------------------------------------------------------------------------
    echo "  [5/8] Containment and path security...\n";
    $managedSourceRoot = $tempBase . DIRECTORY_SEPARATOR . 'managed_sources';
    mkdir($managedSourceRoot . DIRECTORY_SEPARATOR . 'season1', 0755, true);

    $testFile = $managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'ep1.mkv';
    file_put_contents($testFile, "REAL_SOURCE_VIDEO_BYTES_12345");

    $contained = StationDelivery::assertContained($testFile, $managedSourceRoot);
    assert(is_string($contained), 'Contained path passes');

    // File outside managed root
    $outsideFile = $tempBase . DIRECTORY_SEPARATOR . 'outside.mkv';
    file_put_contents($outsideFile, "OUTSIDE_DATA");
    $outsideCaught = false;
    try {
        StationDelivery::assertContained($outsideFile, $managedSourceRoot);
    } catch (InvalidArgumentException $e) {
        $outsideCaught = true;
    }
    assert($outsideCaught, 'File outside managed root rejected');

    // Drive root as managed root rejected
    $driveRootCaught = false;
    try {
        StationDelivery::assertContained($testFile, 'C:\\');
    } catch (InvalidArgumentException $e) {
        $driveRootCaught = true;
    }
    assert($driveRootCaught, 'Filesystem drive root rejected as managed root');

    // Platform-gated case sensitivity tests
    if (PHP_OS_FAMILY === 'Windows') {
        assert(StationDelivery::isPathEqual('C:\\path\\TO\\dir', 'c:\\path\\to\\dir') === true, 'Windows isPathEqual is case-insensitive');
        assert(StationDelivery::isPathContained('C:\\path\\TO\\dir\\file.txt', 'c:\\path\\to\\dir') === true, 'Windows isPathContained is case-insensitive');
    } else {
        assert(StationDelivery::isPathEqual('/path/TO/dir', '/path/to/dir') === false, 'POSIX isPathEqual is case-sensitive');
        assert(StationDelivery::isPathContained('/path/TO/dir/file.txt', '/path/to/dir') === false, 'POSIX isPathContained is case-sensitive');
    }

    // ------------------------------------------------------------------------
    // 6. CONFIRMED ROOT BUG TEST: Same hash, different victim path in old ledger
    // ------------------------------------------------------------------------
    echo "  [6/8] Root reproduction case: tampered ledger victim path...\n";
    $rootPkg = $createPackageFixture('pkg_root_repro');
    $rootStateDir = dirname($rootPkg['dir']) . DIRECTORY_SEPARATOR . '.station-state';
    mkdir($rootStateDir, 0755, true);

    $rootOriginal = $managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'root_orig.mp4';
    $rootVictim = $managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'root_unrelated.mp4';
    file_put_contents($rootOriginal, "IDENTICAL_BYTES_FOR_ROOT_REPRO");
    file_put_contents($rootVictim, "IDENTICAL_BYTES_FOR_ROOT_REPRO");

    $rootLedger = [
        'schema_version' => 1,
        'package_id' => 'pkg_root_repro',
        'manifest_sha256' => $rootPkg['manifest_sha256'],
        'sources' => [
            [
                'path' => $rootOriginal,
                'sha256' => hash_file('sha256', $rootOriginal),
                'size' => filesize($rootOriginal),
                'role' => 'video',
                'retire' => true,
            ],
        ],
    ];
    $rootLedger = StationDelivery::signLedger($rootLedger, $secret);

    // Root scenario: mutate ledger path to victim without updating signature
    $rootLedger['sources'][0]['path'] = $rootVictim;
    $rootLedgerPath = $rootStateDir . DIRECTORY_SEPARATOR . 'pkg_root_repro.json';
    file_put_contents($rootLedgerPath, json_encode($rootLedger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $rootReceipt = StationDelivery::signReceipt([
        'schema_version' => 1,
        'package_id' => 'pkg_root_repro',
        'manifest_sha256' => $rootPkg['manifest_sha256'],
        'status' => 'published',
        'published_at' => '2026-11-16T12:00:00Z',
        'destination_id' => 'dest_root_repro',
    ], $secret);

    // Dry-run on tampered ledger: must return rejected and cause 0 filesystem changes
    $dryInvBefore = getFsInventory($tempBase);
    $dryPlan = StationDelivery::retire($rootPkg['dir'], $rootLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => false]);
    $dryInvAfter = getFsInventory($tempBase);
    assert($dryPlan['status'] === 'rejected', 'Dry run reports rejected status on tampered ledger');
    assert($dryInvBefore === $dryInvAfter, 'Dry run caused 0 filesystem mutations');
    assert(!is_dir($rootStateDir . DIRECTORY_SEPARATOR . '.retirement-journals'), 'Dry run did not create .retirement-journals');

    // Apply on tampered ledger: MUST throw exception and NEVER delete the victim file
    $rootApplyCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $rootLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $rootApplyCaught = true;
    }
    assert($rootApplyCaught, 'Apply strictly throws on tampered ledger');
    assert(is_file($rootOriginal), 'Original file preserved');
    assert(is_file($rootVictim), 'Victim file PRESERVED (no deletion!)');

    // ------------------------------------------------------------------------
    // 7. Strict ledger schema validations & location binding
    // ------------------------------------------------------------------------
    echo "  [7/8] Strict ledger schema validations & location binding...\n";

    // Unsigned ledger rejection
    $unsignedLedger = $rootLedger;
    unset($unsignedLedger['signature']);
    file_put_contents($rootLedgerPath, json_encode($unsignedLedger));
    $unsignedCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $rootLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $unsignedCaught = true;
    }
    assert($unsignedCaught, 'Unsigned ledger rejected');

    // Location binding rejection (ledger located outside package parent .station-state)
    $outsideLedgerPath = $tempBase . DIRECTORY_SEPARATOR . 'outside.json';
    file_put_contents($outsideLedgerPath, json_encode($rootLedger));
    $outsideLedgerCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $outsideLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $outsideLedgerCaught = true;
    }
    assert($outsideLedgerCaught, 'Ledger outside packageparent/.station-state rejected');

    // Renamed state file rejection (filename does not match <package_id>.json)
    $renamedLedgerPath = $rootStateDir . DIRECTORY_SEPARATOR . 'wrong_name.json';
    file_put_contents($renamedLedgerPath, json_encode($rootLedger));
    $renamedCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $renamedLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $renamedCaught = true;
    }
    assert($renamedCaught, 'Renamed ledger file rejected');

    // Directory traversal in ledger path rejected
    $traversalLedgerPath = $rootStateDir . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '.station-state' . DIRECTORY_SEPARATOR . 'pkg_root_repro.json';
    $traversalCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $traversalLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (InvalidArgumentException $e) {
        $traversalCaught = true;
    }
    assert($traversalCaught, 'Directory traversal in ledgerPath rejected');

    // Symlink / alias path to ledger rejected BEFORE realpath resolution
    $symlinkAlias = $tempBase . DIRECTORY_SEPARATOR . 'alias_symlink.json';
    @unlink($symlinkAlias);
    $symlinkCreated = @symlink($rootLedgerPath, $symlinkAlias);
    if ($symlinkCreated) {
        $aliasCaught = false;
        try {
            StationDelivery::retire($rootPkg['dir'], $symlinkAlias, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
        } catch (InvalidArgumentException $e) {
            $aliasCaught = true;
        }
        @unlink($symlinkAlias);
        assert($aliasCaught, 'Symlink alias outside packageparent/.station-state rejected before realpath');
    }

    // Non-integer size rejection
    $badSizeLedger = $rootLedger;
    $badSizeLedger['sources'][0]['size'] = "100"; // string instead of int
    $badSizeLedger = StationDelivery::signLedger($badSizeLedger, $secret);
    file_put_contents($rootLedgerPath, json_encode($badSizeLedger));
    $badSizeCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $rootLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $badSizeCaught = true;
    }
    assert($badSizeCaught, 'String size in ledger rejected');

    // Non-bool retire flag rejection
    $badRetireLedger = $rootLedger;
    $badRetireLedger['sources'][0]['retire'] = 1; // integer instead of bool
    $badRetireLedger = StationDelivery::signLedger($badRetireLedger, $secret);
    file_put_contents($rootLedgerPath, json_encode($badRetireLedger));
    $badRetireCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $rootLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $badRetireCaught = true;
    }
    assert($badRetireCaught, 'Non-bool retire flag in ledger rejected');

    // Role asset with retire=true rejection
    $badAssetLedger = $rootLedger;
    $badAssetLedger['sources'][0]['role'] = 'asset';
    $badAssetLedger['sources'][0]['retire'] = true;
    $badAssetLedger = StationDelivery::signLedger($badAssetLedger, $secret);
    file_put_contents($rootLedgerPath, json_encode($badAssetLedger));
    $badAssetCaught = false;
    try {
        StationDelivery::retire($rootPkg['dir'], $rootLedgerPath, $rootReceipt, $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $badAssetCaught = true;
    }
    assert($badAssetCaught, 'Asset role with retire=true rejected');

    // ------------------------------------------------------------------------
    // 8. Verified source retirement & signed journal resumability
    // ------------------------------------------------------------------------
    echo "  [8/8] Verified retirement, precheck abort and signed journal resume...\n";
    $pkgStateDir = dirname($pkg1['dir']) . DIRECTORY_SEPARATOR . '.station-state';
    if (!is_dir($pkgStateDir)) {
        mkdir($pkgStateDir, 0755, true);
    }

    $retireVideo = $managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'retire_ep1.mkv';
    $retireSubDir = (PHP_OS_FAMILY === 'Windows')
        ? ($managedSourceRoot . DIRECTORY_SEPARATOR . 'season1')
        : ($managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'sub_isolated');
    if (!is_dir($retireSubDir)) {
        mkdir($retireSubDir, 0755, true);
    }
    $retireSub = $retireSubDir . DIRECTORY_SEPARATOR . 'retire_ep1.ass';
    $posterFile = $managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'poster.jpg';
    $neighborFile = $managedSourceRoot . DIRECTORY_SEPARATOR . 'season1' . DIRECTORY_SEPARATOR . 'neighbor.mkv';

    file_put_contents($retireVideo, "EP1_ORIGINAL_RAW_VIDEO_CONTENT");
    file_put_contents($retireSub, "[Script Info]\nOriginal Subtitle");
    file_put_contents($posterFile, "SHARED_POSTER_IMAGE");
    file_put_contents($neighborFile, "NEIGHBOR_EPISODE_NOT_IN_LEDGER");

    $validLedger = [
        'schema_version' => 1,
        'package_id' => 'pkg_001',
        'manifest_sha256' => $pkg1['manifest_sha256'],
        'sources' => [
            [
                'path' => $retireVideo,
                'sha256' => hash_file('sha256', $retireVideo),
                'size' => filesize($retireVideo),
                'role' => 'video',
                'retire' => true,
            ],
            [
                'path' => $retireSub,
                'sha256' => hash_file('sha256', $retireSub),
                'size' => filesize($retireSub),
                'role' => 'subtitle',
                'retire' => true,
            ],
            [
                'path' => $posterFile,
                'sha256' => hash_file('sha256', $posterFile),
                'size' => filesize($posterFile),
                'role' => 'asset',
                'retire' => false,
            ],
        ],
    ];
    $signedValidLedger = StationDelivery::signLedger($validLedger, $secret);
    $validLedgerPath = $pkgStateDir . DIRECTORY_SEPARATOR . 'pkg_001.json';
    file_put_contents($validLedgerPath, json_encode($signedValidLedger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // Valid dry-run: 0 filesystem mutations
    $beforeValidDry = getFsInventory($tempBase);
    $validPlan = StationDelivery::retire($pkg1['dir'], $validLedgerPath, $applyRes['receipt'], $secret, $managedSourceRoot, ['apply' => false]);
    $afterValidDry = getFsInventory($tempBase);
    assert($validPlan['status'] === 'planned', 'Valid ledger plan is planned');
    assert($beforeValidDry === $afterValidDry, 'Valid dry run caused 0 filesystem mutations');
    assert(!is_dir($pkgStateDir . DIRECTORY_SEPARATOR . '.retirement-journals'), 'Dry run did not create journal dir');

    // Precheck failure: tampered source file content
    $origContent = file_get_contents($retireVideo);
    file_put_contents($retireVideo, "TAMPERED_VIDEO_CONTENT");
    $tamperSourceCaught = false;
    try {
        StationDelivery::retire($pkg1['dir'], $validLedgerPath, $applyRes['receipt'], $secret, $managedSourceRoot, ['apply' => true]);
    } catch (Throwable $e) {
        $tamperSourceCaught = true;
    }
    assert($tamperSourceCaught, 'Tampered source file fails precheck');
    assert(is_file($retireSub), 'All candidate files preserved on precheck failure');
    file_put_contents($retireVideo, $origContent); // restore

    // Partial failure & signed journal resume:
    $isWindows = PHP_OS_FAMILY === 'Windows';
    $isRoot = !$isWindows && function_exists('posix_geteuid') && posix_geteuid() === 0;
    $droppedPrivileges = false;
    $nobodyUid = null;

    $chownTreeNoFollow = function (string $dir, int $uid, ?int $gid = null): void {
        if (!is_dir($dir)) {
            return;
        }
        if (is_link($dir)) {
            if (function_exists('lchown')) {
                @lchown($dir, $uid);
            }
            if ($gid !== null && function_exists('lchgrp')) {
                @lchgrp($dir, $gid);
            }
            return;
        }
        @chown($dir, $uid);
        if ($gid !== null && function_exists('chgrp')) {
            @chgrp($dir, $gid);
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                if ($item->isLink() || is_link($path)) {
                    if (function_exists('lchown')) {
                        @lchown($path, $uid);
                    }
                    if ($gid !== null && function_exists('lchgrp')) {
                        @lchgrp($path, $gid);
                    }
                    continue;
                }
                @chown($path, $uid);
                if ($gid !== null && function_exists('chgrp')) {
                    @chgrp($path, $gid);
                }
            }
        } catch (Throwable $e) {
            // Best-effort traversal
        }
    };

    if ($isRoot) {
        $nobody = function_exists('posix_getpwnam') ? @posix_getpwnam('nobody') : null;
        $nobodyUid = $nobody ? (int)$nobody['uid'] : 65534;
        $nobodyGid = $nobody ? (int)$nobody['gid'] : 65534;
        // Prepare ownership/access ONLY on fixture tempBase tree without following symlinks
        $chownTreeNoFollow($tempBase, $nobodyUid, $nobodyGid);
    }

    try {
        if ($isRoot && $nobodyUid !== null) {
            if (!@posix_seteuid($nobodyUid)) {
                throw new RuntimeException("Failed to drop effective UID to nobody ({$nobodyUid})");
            }
            $droppedPrivileges = true;
        }

        // On Windows: set $retireSub to readonly (0444) so unlink fails.
        // On POSIX: make $retireSubDir non-writable (0555) so unlink fails, while $retireVideo remains in writable directory.
        if ($isWindows) {
            chmod($retireSub, 0444);
        } else {
            chmod($retireSubDir, 0555);
        }

        $partialFailCaught = false;
        try {
            StationDelivery::retire($pkg1['dir'], $validLedgerPath, $applyRes['receipt'], $secret, $managedSourceRoot, ['apply' => true]);
        } catch (RuntimeException $e) {
            $partialFailCaught = true;
        }
        assert($partialFailCaught, 'Readonly file causes unlink failure and throws');

        $journalPath = $pkgStateDir . DIRECTORY_SEPARATOR . '.retirement-journals' . DIRECTORY_SEPARATOR . 'pkg_001.journal.json';
        assert(is_file($journalPath), 'Authenticated retirement journal written after partial run');
        $journalData = json_decode(file_get_contents($journalPath), true);
        assert(isset($journalData['signature']), 'Journal has HMAC signature');
        assert($journalData['sources'][$retireVideo]['status'] === 'deleted', 'First file marked deleted in journal');
        assert($journalData['sources'][$retireSub]['status'] === 'failed', 'Second file marked failed in journal');

        // Tamper with journal signature: resume must reject tampered journal!
        $tamperedJournal = $journalData;
        $tamperedJournal['signature'] = str_repeat('0', 64);
        file_put_contents($journalPath, json_encode($tamperedJournal));
        $tamperedJournalCaught = false;
        try {
            StationDelivery::retire($pkg1['dir'], $validLedgerPath, $applyRes['receipt'], $secret, $managedSourceRoot, ['apply' => true]);
        } catch (Throwable $e) {
            $tamperedJournalCaught = true;
        }
        assert($tamperedJournalCaught, 'Tampered journal signature rejected');
        // Restore authentic journal
        file_put_contents($journalPath, json_encode($journalData));

        // Restore permissions for resume and cleanup
        if ($isWindows) {
            chmod($retireSub, 0666);
        } else {
            chmod($retireSubDir, 0755);
            chmod($retireSub, 0666);
        }

        // Resume retirement: resumes safely and completes deletion
        $resumeRetire = StationDelivery::retire($pkg1['dir'], $validLedgerPath, $applyRes['receipt'], $secret, $managedSourceRoot, ['apply' => true]);
        assert($resumeRetire['status'] === 'retired', 'Retirement completed after resume');
        assert(!file_exists($retireVideo), 'Target video file deleted');
        assert(!file_exists($retireSub), 'Target subtitle file deleted');
        assert(file_exists($posterFile), 'Asset poster file PRESERVED');
        assert(file_exists($neighborFile), 'Neighbor file PRESERVED');
    } finally {
        if ($droppedPrivileges) {
            @posix_seteuid(0);
            if (isset($chownTreeNoFollow) && is_dir($tempBase)) {
                @$chownTreeNoFollow($tempBase, 0, 0);
            }
        }
        if (!$isWindows && isset($retireSubDir) && is_dir($retireSubDir)) {
            @chmod($retireSubDir, 0755);
        }
        if (isset($retireSub) && file_exists($retireSub)) {
            @chmod($retireSub, 0666);
        }
    }

    // ------------------------------------------------------------------------
    // 9. CLI script deliver_media_package.php
    // ------------------------------------------------------------------------
    echo "  CLI deliver_media_package.php test...\n";
    $cliScript = __DIR__ . '/../php_backend/scripts/deliver_media_package.php';
    $configFile = $tempBase . DIRECTORY_SEPARATOR . 'cli_delivery_config.json';
    $cliMockImporterScript = $tempBase . DIRECTORY_SEPARATOR . 'cli_mock_importer.php';
    $cliMockCode = '<?php' . "\n"
        . 'function kura_fixture_importer(string $finalIncoming, string $libraryRoot, string $secret, array $options): array {' . "\n"
        . '    $manifestFile = $finalIncoming . DIRECTORY_SEPARATOR . \'manifest.json\';' . "\n"
        . '    $manifest = json_decode(file_get_contents($manifestFile), true);' . "\n"
        . '    $packageId = $manifest[\'package_id\'];' . "\n"
        . '    $manifestSha = hash_file(\'sha256\', $manifestFile);' . "\n"
        . '    return StationDelivery::signReceipt([' . "\n"
        . '        \'schema_version\' => 1,' . "\n"
        . '        \'package_id\' => $packageId,' . "\n"
        . '        \'manifest_sha256\' => $manifestSha,' . "\n"
        . '        \'status\' => \'published\',' . "\n"
        . '        \'published_at\' => gmdate(\'Y-m-d\TH:i:s\Z\'),' . "\n"
        . '        \'destination_id\' => $options[\'destination_id\'] ?? \'dest_cli_mock\',' . "\n"
        . '    ], $secret);' . "\n"
        . '};' . "\n";
    file_put_contents($cliMockImporterScript, $cliMockCode);

    $cliConfigData = $localConfig;
    $cliConfigData['importer'] = 'kura_fixture_importer';
    file_put_contents($configFile, json_encode($cliConfigData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $cliCmd = kura_php_command([$cliScript, '--package', $pkg1['dir'], '--config', $configFile]);
    $proc = proc_open($cliCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $cliOut = stream_get_contents($pipes[1]);
    $cliErr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    assert($exitCode === 0, "CLI deliver dry-run returns exit code 0 (got {$exitCode}, err: {$cliErr})");
    $cliRes = json_decode($cliOut, true);
    assert(($cliRes['delivery']['status'] ?? '') === 'planned', 'CLI returns planned status in dry-run');

    // ------------------------------------------------------------------------
    // 10. Verified package cleanup (--cleanup-package & --output-root)
    // ------------------------------------------------------------------------
    echo "  [9/9] Verified package cleanup (--cleanup-package & --output-root)...\n";
    $cleanupOutputRoot = $tempBase . DIRECTORY_SEPARATOR . 'cleanup_root';
    mkdir($cleanupOutputRoot, 0755, true);

    $cleanupStateDir = $cleanupOutputRoot . DIRECTORY_SEPARATOR . '.station-state';
    mkdir($cleanupStateDir, 0755, true);
    $cleanupReceiptsDir = $cleanupOutputRoot . DIRECTORY_SEPARATOR . '.receipts';
    mkdir($cleanupReceiptsDir, 0755, true);
    $dailyReceiptFile = $cleanupReceiptsDir . DIRECTORY_SEPARATOR . 'daily_receipt.json';
    file_put_contents($dailyReceiptFile, '{"date":"2026-11-16","receipts":[]}');

    // Neighbor package in output root: must be retained
    $neighborPkgDir = $cleanupOutputRoot . DIRECTORY_SEPARATOR . 'pkg_neighbor_keep';
    mkdir($neighborPkgDir, 0755, true);
    file_put_contents($neighborPkgDir . DIRECTORY_SEPARATOR . 'manifest.json', '{"neighbor":true}');

    // Fixture for valid cleanup
    $cleanPkg = $createPackageFixture('pkg_clean_001', $cleanupOutputRoot);
    $cleanVideo = $managedSourceRoot . DIRECTORY_SEPARATOR . 'clean_ep1.mkv';
    $cleanSub = $managedSourceRoot . DIRECTORY_SEPARATOR . 'clean_ep1.ass';
    $cleanSharedPoster = $managedSourceRoot . DIRECTORY_SEPARATOR . 'clean_shared_poster.jpg';

    file_put_contents($cleanVideo, "CLEAN_VIDEO_ORIGINAL");
    file_put_contents($cleanSub, "CLEAN_SUB_ORIGINAL");
    file_put_contents($cleanSharedPoster, "CLEAN_SHARED_POSTER");

    $cleanLedger = [
        'schema_version' => 1,
        'package_id' => 'pkg_clean_001',
        'manifest_sha256' => $cleanPkg['manifest_sha256'],
        'sources' => [
            [
                'path' => $cleanVideo,
                'sha256' => hash_file('sha256', $cleanVideo),
                'size' => filesize($cleanVideo),
                'role' => 'video',
                'retire' => true,
            ],
            [
                'path' => $cleanSub,
                'sha256' => hash_file('sha256', $cleanSub),
                'size' => filesize($cleanSub),
                'role' => 'subtitle',
                'retire' => true,
            ],
            [
                'path' => $cleanSharedPoster,
                'sha256' => hash_file('sha256', $cleanSharedPoster),
                'size' => filesize($cleanSharedPoster),
                'role' => 'asset',
                'retire' => false,
            ],
        ],
    ];
    $cleanLedger = StationDelivery::signLedger($cleanLedger, $secret);
    $cleanLedgerPath = $cleanupStateDir . DIRECTORY_SEPARATOR . 'pkg_clean_001.json';
    file_put_contents($cleanLedgerPath, json_encode($cleanLedger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $cleanReceipt = StationDelivery::signReceipt([
        'schema_version' => 1,
        'package_id' => 'pkg_clean_001',
        'manifest_sha256' => $cleanPkg['manifest_sha256'],
        'status' => 'published',
        'published_at' => '2026-11-16T12:00:00Z',
        'destination_id' => 'dest_cleanup',
    ], $secret);

    // 1. Dryrun: must NOT delete anything
    $dryInvBefore = getFsInventory($cleanupOutputRoot);
    $dryCleanPlan = StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
        'apply' => false,
        'cleanup_package' => true,
        'output_root' => $cleanupOutputRoot,
    ]);
    $dryInvAfter = getFsInventory($cleanupOutputRoot);
    assert($dryCleanPlan['status'] === 'planned', 'Dryrun cleanup returns planned status');
    assert(($dryCleanPlan['package_cleaned'] ?? null) === false, 'Dryrun reports package_cleaned false');
    assert($dryInvBefore === $dryInvAfter, 'Dryrun caused 0 mutations in output_root');
    assert(file_exists($cleanVideo), 'Dryrun did not delete video source');
    assert(file_exists($cleanSub), 'Dryrun did not delete subtitle source');
    assert(is_dir($cleanPkg['dir']), 'Dryrun did not delete package dir');

    // 2. Bad output_root checks: MUST reject BEFORE unlinking any sources
    // 2a. Repo root
    $repoRoot = realpath(dirname(__DIR__));
    $badRootCaught = false;
    try {
        StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
            'apply' => true,
            'cleanup_package' => true,
            'output_root' => $repoRoot,
        ]);
    } catch (InvalidArgumentException $e) {
        $badRootCaught = true;
    }
    assert($badRootCaught, 'Repository root rejected as output_root');
    assert(file_exists($cleanVideo), 'Video source preserved on repo root rejection');
    assert(file_exists($cleanSub), 'Sub source preserved on repo root rejection');
    assert(is_dir($cleanPkg['dir']), 'Package preserved on repo root rejection');

    // 2b. Filesystem root
    $fsRoot = (PHP_OS_FAMILY === 'Windows') ? 'C:\\' : '/';
    $fsRootCaught = false;
    try {
        StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
            'apply' => true,
            'cleanup_package' => true,
            'output_root' => $fsRoot,
        ]);
    } catch (InvalidArgumentException $e) {
        $fsRootCaught = true;
    }
    assert($fsRootCaught, 'Filesystem root rejected as output_root');
    assert(file_exists($cleanVideo), 'Video source preserved on fs root rejection');

    // 2c. Incorrect output_root (not the direct parent of packageDir)
    $wrongRoot = $tempBase;
    $wrongRootCaught = false;
    try {
        StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
            'apply' => true,
            'cleanup_package' => true,
            'output_root' => $wrongRoot,
        ]);
    } catch (InvalidArgumentException $e) {
        $wrongRootCaught = true;
    }
    assert($wrongRootCaught, 'Incorrect output_root rejected');
    assert(file_exists($cleanVideo), 'Video source preserved on wrong root rejection');

    // 2d. Package basename != package_id
    $mismatchFixture = $createPackageFixture('pkg_mismatch_temp', $cleanupOutputRoot);
    $mismatchDir = $cleanupOutputRoot . DIRECTORY_SEPARATOR . 'different_basename';
    rename($mismatchFixture['dir'], $mismatchDir);
    // Update manifest inside to have package_id 'pkg_clean_001' so manifest matches receipt
    $mismatchManifest = json_decode(file_get_contents($mismatchDir . DIRECTORY_SEPARATOR . 'manifest.json'), true);
    $mismatchManifest['package_id'] = 'pkg_clean_001';
    PreparedMediaPackage::writeManifest($mismatchDir, $mismatchManifest);
    $mismatchCaught = false;
    try {
        StationDelivery::retire($mismatchDir, $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
            'apply' => true,
            'cleanup_package' => true,
            'output_root' => $cleanupOutputRoot,
        ]);
    } catch (InvalidArgumentException $e) {
        $mismatchCaught = true;
    }
    assert($mismatchCaught, 'Package directory basename mismatch rejected');
    assert(file_exists($cleanVideo), 'Video source preserved on basename mismatch rejection');
    StationDelivery::removeDirectoryRecursive($mismatchDir);

    // 2e. Symlink output_root
    $symlinkRoot = $tempBase . DIRECTORY_SEPARATOR . 'sym_cleanup_root';
    $symlinkCreated = @symlink($cleanupOutputRoot, $symlinkRoot);
    if ($symlinkCreated) {
        $symlinkCaught = false;
        try {
            StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
                'apply' => true,
                'cleanup_package' => true,
                'output_root' => $symlinkRoot,
            ]);
        } catch (InvalidArgumentException $e) {
            $symlinkCaught = true;
        }
        assert($symlinkCaught, 'Symlink output_root rejected');
        assert(file_exists($cleanVideo), 'Video source preserved on symlink root rejection');
        @unlink($symlinkRoot);
    }

    // 2f. Dryrun with bad root: returns rejected, not suppressed
    $badDryPlan = StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
        'apply' => false,
        'cleanup_package' => true,
        'output_root' => $repoRoot,
    ]);
    assert($badDryPlan['status'] === 'rejected', 'Dryrun reports rejected when root is invalid');

    // 3. Valid Apply: deletes ONLY package, deletes retired sources, retains shared asset, neighbor package, daily receipts and .station-state
    $applyCleanRes = StationDelivery::retire($cleanPkg['dir'], $cleanLedgerPath, $cleanReceipt, $secret, $managedSourceRoot, [
        'apply' => true,
        'cleanup_package' => true,
        'output_root' => $cleanupOutputRoot,
    ]);
    assert($applyCleanRes['status'] === 'retired', 'Retire with cleanup returns status retired');
    assert($applyCleanRes['package_cleaned'] === true, 'Retire reports package_cleaned true');
    assert(!file_exists($cleanPkg['dir']), 'Package directory was deleted');
    assert(!file_exists($cleanVideo), 'Retired video source was deleted');
    assert(!file_exists($cleanSub), 'Retired subtitle source was deleted');
    assert(file_exists($cleanSharedPoster), 'Shared poster asset was PRESERVED');
    assert(is_dir($neighborPkgDir), 'Neighbor package directory was PRESERVED');
    assert(file_exists($neighborPkgDir . DIRECTORY_SEPARATOR . 'manifest.json'), 'Neighbor package content was PRESERVED');
    assert(is_dir($cleanupOutputRoot), 'output_root directory was PRESERVED');
    assert(is_file($cleanLedgerPath), '.station-state ledger was PRESERVED');
    assert(is_file($dailyReceiptFile), 'Daily receipt file was PRESERVED');

    // 4. CLI deliver_media_package.php flag checks:
    // 4a. Incoherent flags: --cleanup-package without --retire-sources
    $cliIncoherent1 = kura_php_command([$cliScript, '--package', $pkg1['dir'], '--config', $configFile, '--cleanup-package']);
    $proc = proc_open($cliIncoherent1, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $errOut = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    assert($code !== 0, 'CLI fails when --cleanup-package passed without --retire-sources');
    assert(str_contains($errOut, '--cleanup-package requiere --retire-sources'), 'CLI error message mentions requirement');

    // 4b. Incoherent flags: --cleanup-package without --output-root
    $cliIncoherent2 = kura_php_command([$cliScript, '--package', $pkg1['dir'], '--config', $configFile, '--retire-sources', '--cleanup-package']);
    $proc = proc_open($cliIncoherent2, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $errOut = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    assert($code !== 0, 'CLI fails when --cleanup-package passed without --output-root');
    assert(str_contains($errOut, '--cleanup-package requiere --output-root'), 'CLI error message mentions requirement');

    // 4c. Incoherent flags: --output-root without --cleanup-package
    $cliIncoherent3 = kura_php_command([$cliScript, '--package', $pkg1['dir'], '--config', $configFile, '--output-root', $cleanupOutputRoot]);
    $proc = proc_open($cliIncoherent3, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $errOut = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    assert($code !== 0, 'CLI fails when --output-root passed without --cleanup-package');
    assert(str_contains($errOut, '--output-root requiere --cleanup-package'), 'CLI error message mentions requirement');

    // 5. CLI valid execution tests
    putenv("KURA_DELIVERY_SECRET={$secret}");
    // 5a. CLI dryrun with --cleanup-package
    $cliDryPkg = $createPackageFixture('pkg_cli_dry', $cleanupOutputRoot);
    $cliDryVideo = $managedSourceRoot . DIRECTORY_SEPARATOR . 'cli_dry_video.mp4';
    file_put_contents($cliDryVideo, "CLI_DRY_VIDEO_CONTENT");
    $cliDryLedger = [
        'schema_version' => 1,
        'package_id' => 'pkg_cli_dry',
        'manifest_sha256' => $cliDryPkg['manifest_sha256'],
        'sources' => [[
            'path' => $cliDryVideo,
            'sha256' => hash_file('sha256', $cliDryVideo),
            'size' => filesize($cliDryVideo),
            'role' => 'video',
            'retire' => true,
        ]],
    ];
    $cliDryLedger = StationDelivery::signLedger($cliDryLedger, $secret);
    $cliDryLedgerPath = $cleanupStateDir . DIRECTORY_SEPARATOR . 'pkg_cli_dry.json';
    file_put_contents($cliDryLedgerPath, json_encode($cliDryLedger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $cliDryCmd = kura_php_command([
        $cliScript,
        '--package', $cliDryPkg['dir'],
        '--config', $configFile,
        '--retire-sources',
        '--managed-input-root', $managedSourceRoot,
        '--ledger', $cliDryLedgerPath,
        '--cleanup-package',
        '--output-root', $cleanupOutputRoot,
    ]);
    $proc = proc_open($cliDryCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, kura_merge_env(getenv(), ['KURA_DELIVERY_SECRET' => $secret]));
    $cliDryOut = stream_get_contents($pipes[1]);
    $cliDryErr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $dryExit = proc_close($proc);
    assert($dryExit === 0, "CLI dryrun with cleanup returns 0 (got {$dryExit}, err: {$cliDryErr})");
    $cliDryData = json_decode($cliDryOut, true);
    assert(($cliDryData['delivery']['status'] ?? '') === 'planned', 'CLI dryrun delivery is planned');
    assert(($cliDryData['retirement']['status'] ?? '') === 'planned', 'CLI dryrun retirement is planned');
    assert(($cliDryData['retirement']['package_cleaned'] ?? null) === false, 'CLI dryrun reports package_cleaned false');
    assert(is_dir($cliDryPkg['dir']), 'CLI dryrun does not delete package directory');
    assert(file_exists($cliDryVideo), 'CLI dryrun does not delete source video');

    // 5b. CLI apply with --cleanup-package
    $cliApplyPkg = $createPackageFixture('pkg_cli_apply', $cleanupOutputRoot);
    $cliApplyVideo = $managedSourceRoot . DIRECTORY_SEPARATOR . 'cli_apply_video.mp4';
    file_put_contents($cliApplyVideo, "CLI_APPLY_VIDEO_CONTENT");
    $cliApplyLedger = [
        'schema_version' => 1,
        'package_id' => 'pkg_cli_apply',
        'manifest_sha256' => $cliApplyPkg['manifest_sha256'],
        'sources' => [[
            'path' => $cliApplyVideo,
            'sha256' => hash_file('sha256', $cliApplyVideo),
            'size' => filesize($cliApplyVideo),
            'role' => 'video',
            'retire' => true,
        ]],
    ];
    $cliApplyLedger = StationDelivery::signLedger($cliApplyLedger, $secret);
    $cliApplyLedgerPath = $cleanupStateDir . DIRECTORY_SEPARATOR . 'pkg_cli_apply.json';
    file_put_contents($cliApplyLedgerPath, json_encode($cliApplyLedger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $cliApplyCmd = kura_php_command([
        '-d', 'auto_prepend_file=' . $cliMockImporterScript,
        $cliScript,
        '--package', $cliApplyPkg['dir'],
        '--config', $configFile,
        '--apply',
        '--retire-sources',
        '--managed-input-root', $managedSourceRoot,
        '--ledger', $cliApplyLedgerPath,
        '--cleanup-package',
        '--output-root', $cleanupOutputRoot,
    ]);
    $proc = proc_open($cliApplyCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, kura_merge_env(getenv(), ['KURA_DELIVERY_SECRET' => $secret]));
    $cliApplyOut = stream_get_contents($pipes[1]);
    $cliApplyErr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $applyExit = proc_close($proc);
    assert($applyExit === 0, "CLI apply with cleanup returns 0 (got {$applyExit}, err: {$cliApplyErr})");
    $cliApplyData = json_decode($cliApplyOut, true);
    assert(($cliApplyData['retirement']['status'] ?? '') === 'retired', 'CLI apply retirement is retired');
    assert(($cliApplyData['retirement']['package_cleaned'] ?? null) === true, 'CLI apply reports package_cleaned true');
    assert(!file_exists($cliApplyPkg['dir']), 'CLI apply deletes package directory');
    assert(!file_exists($cliApplyVideo), 'CLI apply deletes retired source video');
    assert(is_dir($cleanupOutputRoot), 'CLI apply preserves output_root');
    assert(is_dir($neighborPkgDir), 'CLI apply preserves neighbor package');

    if (PHP_OS_FAMILY === 'Windows') {
        $readonlyPkg = $createPackageFixture('pkg_cleanup_readonly', $cleanupOutputRoot);
        $readonlyLedger = StationDelivery::signLedger([
            'schema_version' => 1, 'package_id' => 'pkg_cleanup_readonly',
            'manifest_sha256' => $readonlyPkg['manifest_sha256'], 'sources' => [],
        ], $secret);
        $readonlyLedgerPath = $cleanupStateDir . '/pkg_cleanup_readonly.json';
        file_put_contents($readonlyLedgerPath, json_encode($readonlyLedger));
        $readonlyReceipt = StationDelivery::signReceipt([
            'schema_version' => 1, 'package_id' => 'pkg_cleanup_readonly',
            'manifest_sha256' => $readonlyPkg['manifest_sha256'], 'status' => 'published',
            'published_at' => '2026-11-16T12:00:00Z', 'destination_id' => 'dest_cleanup',
        ], $secret);
        chmod($readonlyPkg['dir'] . '/media/S01E01.mp4', 0444);
        $cleanupFailureReported = false;
        try {
            StationDelivery::retire($readonlyPkg['dir'], $readonlyLedgerPath, $readonlyReceipt,
                $secret, $managedSourceRoot, [
                    'apply' => true, 'cleanup_package' => true, 'output_root' => $cleanupOutputRoot,
                ]);
        } catch (RuntimeException $e) {
            $cleanupFailureReported = true;
        }
        assert($cleanupFailureReported, 'Failed package removal must not report package_cleaned=true');
    }

    echo "All StationDelivery tests passed!\n";
} finally {
    if (is_dir($tempBase)) {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempBase, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $item) {
            if (!$item->isLink()) {
                @chmod($item->getPathname(), $item->isDir() ? 0777 : 0666);
            }
        }
        StationDelivery::removeDirectoryRecursive($tempBase);
    }
}

<?php
/**
 * Test Suite: SubtitleTranslator Service and CLI
 *
 * Tests:
 * 1. Language detection regressions (boundary matching, explicit English not overridden, regional/forced tags).
 * 2. Usable English text prioritization over bitmap formats (PGS/VobSub) and OCR not implemented skip.
 * 3. SRT parsing, markup protection/restoration, and fail closed on empty/malformed subtitles.
 * 4. Strict translation response validation (types, UTF-8, empty dialogue, injected cue markers, counts).
 * 5. URL validation (local loopback only) and provider-echoes-key secrecy (exceptions never leak secrets or bodies).
 * 6. Concurrency, lock file stability (no unlinking), and atomic publishing without replacement.
 * 7. Self-contained real ffmpeg media fixture end-to-end (dry-run, apply, sidecar creation, re-run skip, original untouched).
 * 8. CLI command execution contract (--help, --dry-run, argument errors).
 */

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/SubtitleTranslator.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';
require_once __DIR__ . '/helpers/http_server.php';

echo "Running SubtitleTranslator Behavioral and Regression Tests...\n";

// Helper for temporary directories
$tempDirs = [];
function makeTestTempDir(string $prefix = 'kura_trans_test_'): string {
    global $tempDirs;
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0777, true)) {
        throw new RuntimeException("Failed to create temporary directory: {$dir}");
    }
    $tempDirs[] = $dir;
    return $dir;
}

function runTranslatorCli(array $arguments, array $env = []): array {
    $command = kura_php_command(array_merge([dirname(__DIR__) . '/php_backend/scripts/translate_subtitles.php'], $arguments));
    $mergedEnv = !empty($env) ? kura_merge_env(getenv(), $env) : null;
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $mergedEnv);
    assert(is_resource($process), 'CLI subprocess must start');
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return [preg_split('/\R/', trim($output . $error)), $exit];
}

try {
    // =========================================================================
    // SECTION 1: Language Detection Regressions
    // =========================================================================
    echo "  [1/9] Testing language detection & boundary matching...\n";

    // 1.1 Root repro: "Space and time" title with 'eng' language must NOT match Spanish
    assert(
        SubtitleTranslator::isSpanishLanguage('eng', 'Space and time') === false,
        "isSpanishLanguage must return false for English title 'Space and time' with 'eng' code"
    );

    // 1.2 Unrelated English title with 'und' language should not match Spanish on 'spa' substring in 'Space'
    assert(
        SubtitleTranslator::isSpanishLanguage('und', 'Space Adventure') === false,
        "isSpanishLanguage must not match 'Space' as Spanish"
    );

    // 1.3 Valid Spanish ISO codes & regional variants
    $validSpanishCodes = ['es', 'spa', 'esl', 'esp', 'es-419', 'es-ES', 'es-mx', 'es-AR', 'spa-lat', 'spa-es'];
    foreach ($validSpanishCodes as $code) {
        assert(
            SubtitleTranslator::isSpanishLanguage($code, '') === true,
            "isSpanishLanguage must recognize Spanish code '{$code}'"
        );
        assert(
            SubtitleTranslator::isSpanishLanguageCode($code) === true,
            "isSpanishLanguageCode must return true for '{$code}'"
        );
    }

    // 1.4 Valid Spanish title keywords (whole-word)
    $validSpanishTitles = [
        'Spanish Full',
        'Español Latino (Forced)',
        'Castellano Completo',
        'Audio Latino',
        'Subtítulos en Español',
    ];
    foreach ($validSpanishTitles as $title) {
        assert(
            SubtitleTranslator::isSpanishLanguage('und', $title) === true,
            "isSpanishLanguage must recognize Spanish keyword in title '{$title}'"
        );
    }

    // 1.5 Explicit English language tag is NEVER overridden by title
    assert(
        SubtitleTranslator::isSpanishLanguage('eng', 'Spanish Dub Commentary') === false,
        "Explicit 'eng' code must never be classified as Spanish even if title mentions Spanish"
    );

    // 1.6 English codes & title keywords
    assert(SubtitleTranslator::isEnglishLanguage('en', '') === true, "'en' must be English");
    assert(SubtitleTranslator::isEnglishLanguage('eng', '') === true, "'eng' must be English");
    assert(SubtitleTranslator::isEnglishLanguage('en-US', '') === true, "'en-US' must be English");
    assert(SubtitleTranslator::isEnglishLanguage('und', 'English Dialogue') === true, "English title must match");
    assert(SubtitleTranslator::isEnglishLanguage('spa', 'English') === false, "Explicit 'spa' code must never be English");

    // 1.7 Sidecar filenames in temporary directory (root repro: SpaceAdventure.mkv + SpaceAdventure.en.srt)
    $langTestDir = makeTestTempDir('kura_lang_test_');
    $spaceMkv = $langTestDir . DIRECTORY_SEPARATOR . 'SpaceAdventure.mkv';
    $spaceEnSrt = $langTestDir . DIRECTORY_SEPARATOR . 'SpaceAdventure.en.srt';
    file_put_contents($spaceMkv, 'dummy video');
    file_put_contents($spaceEnSrt, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

    // Root repro: SpaceAdventure.en.srt must NOT be detected as Spanish
    assert(
        SubtitleTranslator::hasSpanishSubtitles($spaceMkv, ['subtitle_tracks' => []]) === false,
        "hasSpanishSubtitles must return false for SpaceAdventure.mkv with SpaceAdventure.en.srt"
    );

    // Now add Spanish sidecar variants and check detection
    $spanishSidecars = [
        'SpaceAdventure.spa.srt',
        'SpaceAdventure.es.srt',
        'SpaceAdventure.es-419.srt',
        'SpaceAdventure.Spanish.srt',
        'SpaceAdventure.spa.forced.srt',
        'SpaceAdventure - es.srt',
    ];

    foreach ($spanishSidecars as $sidecarName) {
        $sidecarPath = $langTestDir . DIRECTORY_SEPARATOR . $sidecarName;
        file_put_contents($sidecarPath, "1\n00:00:01,000 --> 00:00:02,000\nHola\n");
        assert(
            SubtitleTranslator::hasSpanishSubtitles($spaceMkv, ['subtitle_tracks' => []]) === true,
            "hasSpanishSubtitles must detect sidecar '{$sidecarName}' as Spanish"
        );
        @unlink($sidecarPath);
    }

    // =========================================================================
    // SECTION 2: English Subtitle Prioritization (Textual over Bitmap)
    // =========================================================================
    echo "  [2/9] Testing English subtitle track prioritization...\n";

    // 2.1 Video with embedded PGS (track 0) and embedded ASS (track 1)
    $probeMixed = [
        'subtitle_tracks' => [
            [
                'track_number' => 0,
                'codec' => 'hdmv_pgs_subtitle',
                'is_bitmap' => true,
                'language' => 'eng',
                'title' => 'English PGS',
            ],
            [
                'track_number' => 1,
                'codec' => 'ass',
                'is_bitmap' => false,
                'language' => 'eng',
                'title' => 'English Dialogue',
            ]
        ]
    ];
    $selectedTrack = SubtitleTranslator::findEnglishSubtitleTrack($spaceMkv, $probeMixed);
    assert($selectedTrack !== null, "Must find an English subtitle track");
    assert($selectedTrack['track_number'] === 1, "Must prioritize usable text track (track 1) over PGS track (track 0)");
    assert($selectedTrack['is_bitmap'] === false, "Selected track must be text, not bitmap");

    // 2.2 Video with ONLY bitmap subtitle
    $probeBitmapOnly = [
        'subtitle_tracks' => [
            [
                'track_number' => 0,
                'codec' => 'hdmv_pgs_subtitle',
                'is_bitmap' => true,
                'language' => 'eng',
                'title' => 'English PGS',
            ]
        ]
    ];
    // Remove external .en.srt first to test embedded-only
    @unlink($spaceEnSrt);
    $selectedBitmap = SubtitleTranslator::findEnglishSubtitleTrack($spaceMkv, $probeBitmapOnly);
    assert($selectedBitmap !== null, "Must return bitmap track when no text track exists");
    assert($selectedBitmap['is_bitmap'] === true, "Must flag track as bitmap");

    // scanFile must report skip_bitmap_only with "OCR not implemented"
    $scanBitmap = SubtitleTranslator::scanFile($spaceMkv, $probeBitmapOnly);
    assert($scanBitmap['status'] === 'skip_bitmap_only', "scanFile with bitmap probe must report skip_bitmap_only");
    assert(
        in_array($selectedBitmap['codec'], SubtitleTranslator::BITMAP_CODECS, true),
        "Codec must be recognized as bitmap"
    );

    // =========================================================================
    // SECTION 3: SRT Parsing, Timecode Validation & Fail-Closed Behavior
    // =========================================================================
    echo "  [3/9] Testing SRT parsing, formatting tags & fail-closed...\n";

    // 3.1 Normal SRT parsing
    $sampleSrt = <<<SRT
1
00:00:01,000 --> 00:00:03,500
Hello <i>world</i>!
Line two of dialogue.

2
00:00:04,100 --> 00:00:06,800
{\an8}Top-aligned text with <b>bold</b>

SRT;

    $cues = SubtitleTranslator::parseSrt($sampleSrt);
    assert(count($cues) === 2, "Must parse exactly 2 cues");
    assert($cues[0]['index'] === '1', "First cue index must be 1");
    assert($cues[0]['timecode'] === '00:00:01,000 --> 00:00:03,500', "Timecode must match exactly");
    assert(count($cues[0]['lines']) === 2, "First cue must have 2 dialogue lines");

    // 3.2 Tag protection and restoration
    $tags = [];
    $protected = SubtitleTranslator::protectMarkup($cues[0]['lines'][0], $tags);
    assert(str_contains($protected, '{{KURA_TAG_0}}'), "Tags must be replaced by placeholders");
    assert(str_contains($protected, '{{KURA_TAG_1}}'), "Closing tags must also be replaced");
    $restored = SubtitleTranslator::restoreMarkup($protected, $tags);
    assert($restored === $cues[0]['lines'][0], "Restored text must match original exactly");

    // 3.3 Fail-closed if placeholder was dropped by translation
    $droppedExceptionCaught = false;
    try {
        SubtitleTranslator::restoreMarkup("Hola mundo sin etiquetas", $tags);
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'dropped or mangled markup placeholder')) {
            $droppedExceptionCaught = true;
        }
    }
    assert($droppedExceptionCaught, "Must fail closed if translation dropped markup placeholder");

    // 3.4 Fail-closed on empty or malformed subtitles
    $emptyExceptionCaught = false;
    try {
        SubtitleTranslator::translateSrtContent("", "http://127.0.0.1:5000/translate");
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'Cannot translate empty or malformed subtitles')) {
            $emptyExceptionCaught = true;
        }
    }
    assert($emptyExceptionCaught, "translateSrtContent must fail closed on empty subtitle content");

    $malformedExceptionCaught = false;
    try {
        SubtitleTranslator::translateSrtContent("This is just plain text without SRT timing codes", "http://127.0.0.1:5000/translate");
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'Cannot translate empty or malformed subtitles')) {
            $malformedExceptionCaught = true;
        }
    }
    assert($malformedExceptionCaught, "translateSrtContent must fail closed on malformed subtitle content");

    // =========================================================================
    // SECTION 4: Translation Response Validation (Standard and Custom Transport)
    // =========================================================================
    echo "  [4/9] Testing translation response validation...\n";

    $inputs = ['Hello', 'World'];

    // 4.1 Count mismatch
    $countCaught = false;
    try {
        SubtitleTranslator::validateTranslations(['Hola'], $inputs);
    } catch (RuntimeException $e) {
        $countCaught = str_contains($e->getMessage(), 'count mismatch');
    }
    assert($countCaught, "Must reject count mismatch");

    // 4.2 Non-string item
    $nonStringCaught = false;
    try {
        SubtitleTranslator::validateTranslations(['Hola', 12345], $inputs);
    } catch (RuntimeException $e) {
        $nonStringCaught = str_contains($e->getMessage(), 'not a string');
    }
    assert($nonStringCaught, "Must reject non-string response item");

    // 4.3 Invalid UTF-8
    $invalidUtf8Caught = false;
    try {
        SubtitleTranslator::validateTranslations(['Hola', "\xC3\x28"], $inputs);
    } catch (RuntimeException $e) {
        $invalidUtf8Caught = str_contains($e->getMessage(), 'invalid UTF-8');
    }
    assert($invalidUtf8Caught, "Must reject invalid UTF-8 sequences");

    // 4.4 Empty dialogue for non-empty input
    $emptyDiagCaught = false;
    try {
        SubtitleTranslator::validateTranslations(['Hola', '   '], $inputs);
    } catch (RuntimeException $e) {
        $emptyDiagCaught = str_contains($e->getMessage(), 'empty dialogue');
    }
    assert($emptyDiagCaught, "Must reject empty dialogue for non-empty input");

    // 4.5 Injected cue delimiter ('-->')
    $injectedArrowCaught = false;
    try {
        SubtitleTranslator::validateTranslations(['Hola --> 00:00:10,000', 'Mundo'], $inputs);
    } catch (RuntimeException $e) {
        $injectedArrowCaught = str_contains($e->getMessage(), 'forbidden cue timecode delimiter');
    }
    assert($injectedArrowCaught, "Must reject injected timecode delimiter '-->'");

    // 4.6 Injected SRT cue block structure
    $injectedBlockCaught = false;
    try {
        SubtitleTranslator::validateTranslations(["Hola\n\n2\nInjected", 'Mundo'], $inputs);
    } catch (RuntimeException $e) {
        $injectedBlockCaught = str_contains($e->getMessage(), 'injected SRT block structure');
    }
    assert($injectedBlockCaught, "Must reject injected SRT cue block numbers");

    // 4.7 Validation also applied to custom injected test transport
    $mockTransportBad = function(array $texts, string $url, ?string $key, int $timeout) {
        return ['Hola', null]; // Bad item type
    };
    $customTransportCaught = false;
    try {
        SubtitleTranslator::translateBatch(['One', 'Two'], "http://127.0.0.1:5000/translate", null, 30, $mockTransportBad);
    } catch (RuntimeException $e) {
        $customTransportCaught = str_contains($e->getMessage(), 'not a string');
    }
    assert($customTransportCaught, "Validation must be enforced on custom injected test transport");

    // =========================================================================
    // SECTION 5: URL Validation & Secret Redaction (Provider echoes key)
    // =========================================================================
    echo "  [5/9] Testing URL validation & secret redaction...\n";

    // 5.1 Valid local loopback URLs
    $validUrls = [
        'http://127.0.0.1:5000/translate',
        'http://localhost:5000/translate',
        'http://[::1]:5000/translate',
        'https://127.0.0.1:8443/translate',
    ];
    foreach ($validUrls as $u) {
        assert(SubtitleTranslator::validateLocalUrl($u) === $u, "Valid local URL should pass: {$u}");
    }

    // 5.2 Disallowed URLs
    $disallowed = [
        'http://api.libretranslate.com/translate' => 'External endpoints are forbidden',
        'http://user:pass@127.0.0.1:5000/translate' => 'userinfo',
        'http://127.0.0.1:5000/translate?key=secret' => 'query parameters',
        'ftp://127.0.0.1/translate' => 'scheme',
    ];
    foreach ($disallowed as $badUrl => $expectedFragment) {
        $badCaught = false;
        try {
            SubtitleTranslator::validateLocalUrl($badUrl);
        } catch (InvalidArgumentException $e) {
            $badCaught = str_contains($e->getMessage(), $expectedFragment);
        }
        assert($badCaught, "Disallowed URL must be rejected: {$badUrl}");
    }

    // 5.3 Provider echoes key regression
    // If provider fails with HTTP 401 and returns body containing secret API key:
    // the exception must NEVER leak the secret key or raw body!
    $secretKey = "SECRET_KEY_AUDIT_20261115_TEST";
    $fakeServerDir = makeTestTempDir('kura_stub_');
    $stubScript = $fakeServerDir . DIRECTORY_SEPARATOR . 'stub.php';
    // Small PHP server script echoing secret
    file_put_contents($stubScript, <<<PHP
<?php
http_response_code(401);
header('Content-Type: application/json');
echo json_encode(['error' => 'Unauthorized request with key: {$secretKey}']);
PHP
    );

    // Run temporary built-in server on ephemeral port
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $stubPort = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $serverCmd = kura_php_command(['-S', "127.0.0.1:{$stubPort}", $stubScript]);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open($serverCmd, [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);

    try {
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $stubPort, $errno, $errstr, 0.1);
            if ($connection !== false) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        assert($ready, 'Local translation stub must be ready');
        $leakCaught = false;
        $stubUrl = "http://127.0.0.1:{$stubPort}/";
        try {
            SubtitleTranslator::translateBatch(['Hello'], $stubUrl, $secretKey, 3);
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            assert(!str_contains($msg, $secretKey), "Exception message MUST NOT leak API key!");
            assert(!str_contains($msg, 'Unauthorized request with key'), "Exception message MUST NOT leak provider error body!");
            assert(str_contains($msg, '401'), "Exception message should report safe HTTP 401 code");
            $leakCaught = true;
        }
        assert($leakCaught, "Must catch exception on 401 error");
    } finally {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    // =========================================================================
    // SECTION 6: Concurrency, Persistent Lock & Atomic Publish Without Replacement
    // =========================================================================
    echo "  [6/9] Testing concurrency, persistent lock & no-overwrite publish...\n";

    $concDir = makeTestTempDir('kura_conc_test_');
    $dummyVideo = $concDir . DIRECTORY_SEPARATOR . 'episode.mkv';
    $targetSrt = $concDir . DIRECTORY_SEPARATOR . 'episode.spa.srt';
    $lockFile = $targetSrt . '.lock';

    // Generate valid video container without embedded Spanish
    $buildCmd = sprintf(
        '%s -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=32x32:rate=1 -c:v mpeg4 %s',
        FfmpegScanner::ffmpegBin(),
        escapeshellarg($dummyVideo)
    );
    exec($buildCmd, $bOut, $bExit);
    assert($bExit === 0, "ffmpeg must generate valid video fixture for concurrency test");

    // 6.1 Test skip_locked when lock is held
    $lockFp = fopen($lockFile, 'c+');
    assert($lockFp !== false, "Must open lock file");
    assert(flock($lockFp, LOCK_EX | LOCK_NB), "Must acquire exclusive lock");

    // Create an external English sidecar so file is eligible
    $extEnSrt = $concDir . DIRECTORY_SEPARATOR . 'episode.en.srt';
    file_put_contents($extEnSrt, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

    $lockedResult = SubtitleTranslator::processVideo($dummyVideo, true, "http://127.0.0.1:5000/translate");
    assert($lockedResult['status'] === 'skip_locked', "Must report skip_locked when lock held by another process");
    flock($lockFp, LOCK_UN);
    fclose($lockFp);

    // 6.2 Test atomic publish WITHOUT replacement:
    // If target .spa.srt already exists (e.g. user created or concurrent process finished):
    $existingContent = "1\n00:00:01,000 --> 00:00:02,000\nSubtítulo en español existente del usuario\n";
    file_put_contents($targetSrt, $existingContent);

    $noOverwriteResult = SubtitleTranslator::processVideo($dummyVideo, true, "http://127.0.0.1:5000/translate");
    assert($noOverwriteResult['status'] === 'skip_has_spanish', "Must skip when target already exists");
    assert(file_get_contents($targetSrt) === $existingContent, "Existing Spanish file must NEVER be overwritten!");

    // Clean up target for subsequent tests
    @unlink($targetSrt);

    // =========================================================================
    // SECTION 7: Self-Contained Real FFmpeg Fixture End-to-End
    // =========================================================================
    echo "  [7/9] Testing real ffmpeg fixture end-to-end (dry-run, apply, re-run)...\n";

    $ffmpegBin = FfmpegScanner::ffmpegBin();
    $mediaDir = makeTestTempDir('kura_media_fixture_');
    $rawSrtSource = $mediaDir . DIRECTORY_SEPARATOR . 'source.srt';
    file_put_contents($rawSrtSource, "1\n00:00:00,100 --> 00:00:00,800\nHello <i>world</i>\n\n2\n00:00:00,850 --> 00:00:00,950\nWelcome to KuraStream\n");

    $realMkv = $mediaDir . DIRECTORY_SEPARATOR . 'real_episode.mkv';
    $cmd = sprintf(
        '%s -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=64x64:rate=1 -i %s -c:v mpeg4 -c:s srt -metadata:s:s:0 language=eng %s',
        $ffmpegBin,
        escapeshellarg($rawSrtSource),
        escapeshellarg($realMkv)
    );
    exec($cmd, $cmdOut, $cmdRet);
    assert($cmdRet === 0, "ffmpeg must successfully create test MKV fixture with embedded English subtitles");
    @unlink($rawSrtSource);

    $originalMkvHash = md5_file($realMkv);

    // 7.1 Dry-Run test
    $dryRunResult = SubtitleTranslator::processVideo($realMkv, false);
    assert($dryRunResult['status'] === 'planned', "Dry-run must return planned status");
    assert($dryRunResult['action'] === 'would_translate', "Dry-run action must be would_translate");
    $expectedTarget = $mediaDir . DIRECTORY_SEPARATOR . 'real_episode.spa.srt';
    assert(!file_exists($expectedTarget), "Dry-run must not create target file on disk");
    assert(md5_file($realMkv) === $originalMkvHash, "Original video must remain completely untouched");

    // 7.2 Apply test with mock translation transport
    $mockTransport = function(array $texts, string $url, ?string $key, int $timeout) {
        $dict = [
            'Hello {{KURA_TAG_0}}world{{KURA_TAG_1}}' => 'Hola {{KURA_TAG_0}}mundo{{KURA_TAG_1}}',
            'Welcome to KuraStream' => 'Bienvenido a KuraStream',
        ];
        $out = [];
        foreach ($texts as $t) {
            $out[] = $dict[$t] ?? ('Tr: ' . $t);
        }
        return $out;
    };

    $applyResult = SubtitleTranslator::processVideo(
        $realMkv,
        true,
        "http://127.0.0.1:5000/translate",
        null,
        $mockTransport
    );

    assert($applyResult['status'] === 'applied', "Apply mode must report applied status");
    assert(file_exists($expectedTarget), "Target .spa.srt sidecar must exist on disk");
    assert(md5_file($realMkv) === $originalMkvHash, "Original video must remain completely untouched after apply");

    // Validate generated SRT content
    $generatedContent = file_get_contents($expectedTarget);
    assert(str_contains($generatedContent, 'Hola <i>mundo</i>'), "Generated SRT must contain translated text with restored HTML tags");
    assert(str_contains($generatedContent, 'Bienvenido a KuraStream'), "Generated SRT must contain second translated cue");
    assert(str_contains($generatedContent, '00:00:00,100 --> 00:00:00,800'), "Timestamps must match original cue");

    // 7.3 Re-run test: Now that real_episode.spa.srt exists, it must skip!
    $reRunResult = SubtitleTranslator::processVideo($realMkv, true, "http://127.0.0.1:5000/translate", null, $mockTransport);
    assert($reRunResult['status'] === 'skip_has_spanish', "Re-run must report skip_has_spanish because .spa.srt already exists");

    // =========================================================================
    // SECTION 8: CLI Command Execution Contract
    // =========================================================================
    echo "  [8/9] Testing CLI execution contract...\n";

    $cliScript = dirname(__DIR__) . '/php_backend/scripts/translate_subtitles.php';

    // 8.1 CLI --help
    $helpOutput = [];
    $helpRet = 0;
    [$helpOutput, $helpRet] = runTranslatorCli(['--help']);
    assert($helpRet === 0, "CLI --help must exit with 0");
    $helpText = implode("\n", $helpOutput);
    assert(str_contains($helpText, 'KuraStream Subtitle Translator CLI'), "CLI help must show header");
    assert(str_contains($helpText, '--dry-run'), "CLI help must document --dry-run");
    assert(str_contains($helpText, '--apply'), "CLI help must document --apply");
    assert(!str_contains($helpText, '--key'), "CLI help must NOT document --key option (secrets via env only)");

    // 8.2 CLI without arguments must exit with code 1
    $noArgOutput = [];
    $noArgRet = 0;
    [$noArgOutput, $noArgRet] = runTranslatorCli([]);
    assert($noArgRet === 1, "CLI with no arguments must exit with code 1");

    // 8.3 CLI dry-run on fixture directory
    $dryCliOutput = [];
    $dryCliRet = 0;
    [$dryCliOutput, $dryCliRet] = runTranslatorCli(['--dry-run', '--dir', $mediaDir]);
    assert($dryCliRet === 0, "CLI --dry-run must exit with code 0");
    $dryCliText = implode("\n", $dryCliOutput);
    assert(str_contains($dryCliText, 'DRY RUN'), "CLI dry run must display DRY RUN mode");
    assert(str_contains($dryCliText, 'Summary:'), "CLI dry run must display summary");

    // 8.4 CLI apply with invalid remote endpoint must be rejected
    $badEndpointOutput = [];
    $badEndpointRet = 0;
    [$badEndpointOutput, $badEndpointRet] = runTranslatorCli(['--apply', '--url', 'http://external-api.com/translate', '--dir', $mediaDir]);
    assert($badEndpointRet === 1, "CLI apply with external endpoint must exit with code 1");

    // 8.5 CLI conflicting mode flags must be rejected
    $conflictCliOutput = [];
    $conflictCliRet = 0;
    [$conflictCliOutput, $conflictCliRet] = runTranslatorCli(['--apply', '--dry-run', '--dir', $mediaDir]);
    assert($conflictCliRet === 1, "CLI with conflicting --apply and --dry-run must exit with code 1");
    assert(str_contains(implode("\n", $conflictCliOutput), 'mutually exclusive'), "CLI output must explain mode conflict");

    // =========================================================================
    // SECTION 9: Fail-Closed Probe Failure Regressions & Safe Skip
    // =========================================================================
    echo "  [9/9] Testing fail-closed probe failure regressions & safe skip...\n";

    $cacheProperty = new ReflectionProperty(FfmpegScanner::class, 'binCache');
    $originalCache = $cacheProperty->getValue();

    try {
        $probeTestDir = makeTestTempDir('kura_failclosed_test_');

        // 9.1 Real embeddedSpanish + English sidecar with probe failure:
        // Must yield 0 provider calls, report error status, and create no output file.
        $mkvWithSpa = $probeTestDir . DIRECTORY_SEPARATOR . 'embedded_spa.mkv';
        $srtSpaSource = $probeTestDir . DIRECTORY_SEPARATOR . 'source_spa.srt';
        file_put_contents($srtSpaSource, "1\n00:00:00,100 --> 00:00:00,700\nHola en español\n");
        $cmdBuildSpa = sprintf(
            '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=1 -i %s -map 0:v -map 1:0 -c:v libx264 -c:s srt -metadata:s:s:0 language=spa %s 2>&1',
            FfmpegScanner::ffmpegBin(),
            escapeshellarg($srtSpaSource),
            escapeshellarg($mkvWithSpa)
        );
        exec($cmdBuildSpa, $spaOut, $spaExit);
        assert($spaExit === 0, "ffmpeg must build MKV with embedded Spanish");
        @unlink($srtSpaSource);

        // Add external English sidecar
        $sidecarEn = $probeTestDir . DIRECTORY_SEPARATOR . 'embedded_spa.en.srt';
        file_put_contents($sidecarEn, "1\n00:00:00,100 --> 00:00:00,700\nHello in English\n");

        // Verify normal scan detects Spanish
        $normalScan = SubtitleTranslator::scanFile($mkvWithSpa);
        assert($normalScan['status'] === 'skip_has_spanish', "Healthy probe must detect embedded Spanish");

        // Inject ffprobe failure via reflection binCache
        $brokenCache = $cacheProperty->getValue();
        $brokenCache['ffprobe|' . getenv('PATH')] = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(1);');
        $cacheProperty->setValue(null, $brokenCache);

        $failClosedCalls = 0;
        $failClosedProvider = function(array $texts) use (&$failClosedCalls) {
            $failClosedCalls++;
            return array_fill(0, count($texts), 'Traducido');
        };

        $targetOutput = $probeTestDir . DIRECTORY_SEPARATOR . 'embedded_spa.spa.srt';
        $failResult = SubtitleTranslator::processVideo(
            $mkvWithSpa,
            true,
            'http://127.0.0.1:5000/translate',
            null,
            $failClosedProvider
        );

        assert($failResult['status'] === 'error', "Probe failure must fail-closed with error status");
        assert(str_contains($failResult['reason'], 'probe'), "Error reason must explain probe failure");
        assert($failClosedCalls === 0, "Must make 0 provider calls when embedded subtitles cannot be inspected");
        assert(!file_exists($targetOutput), "Must create no output file on probe failure");

        // CLI must also fail closed with non-success exit code on probe failure (using controlled ffprobe stub)
        $stubBinDir = makeTestTempDir('kura_stub_bin_');
        if (PHP_OS_FAMILY === 'Windows') {
            file_put_contents($stubBinDir . DIRECTORY_SEPARATOR . 'ffprobe.bat', "@exit 1\r\n");
        } else {
            $stubScript = $stubBinDir . DIRECTORY_SEPARATOR . 'ffprobe';
            file_put_contents($stubScript, "#!/bin/sh\nexit 1\n");
            chmod($stubScript, 0755);
        }
        $stubEnv = ['PATH' => $stubBinDir . PATH_SEPARATOR . getenv('PATH')];

        [$cliFailOut, $cliFailCode] = runTranslatorCli(['--apply', '--url', 'http://127.0.0.1:5000/translate', '--file', $mkvWithSpa], $stubEnv);
        assert($cliFailCode !== 0, "CLI must exit with non-zero code on probe failure");
        assert(str_contains(implode("\n", $cliFailOut), '[ERROR]'), "CLI output must report ERROR");
        assert(!file_exists($targetOutput), "CLI must not create output file on probe failure");

        // Restore healthy cache for subsequent tests
        $cacheProperty->setValue(null, $originalCache);

        // 9.2 Failure during prepublish recheck: yields no output
        $mkvPrepublish = $probeTestDir . DIRECTORY_SEPARATOR . 'prepublish_fail.mkv';
        $srtEngSource = $probeTestDir . DIRECTORY_SEPARATOR . 'source_eng.srt';
        file_put_contents($srtEngSource, "1\n00:00:00,100 --> 00:00:00,700\nEnglish line\n");
        $cmdBuildEng = sprintf(
            '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=1 -i %s -map 0:v -map 1:0 -c:v libx264 -c:s srt -metadata:s:s:0 language=eng %s 2>&1',
            FfmpegScanner::ffmpegBin(),
            escapeshellarg($srtEngSource),
            escapeshellarg($mkvPrepublish)
        );
        exec($cmdBuildEng, $engOut, $engExit);
        assert($engExit === 0, "ffmpeg must build MKV with embedded English");
        @unlink($srtEngSource);

        $prepublishTarget = $probeTestDir . DIRECTORY_SEPARATOR . 'prepublish_fail.spa.srt';

        // Transport injects probe failure during translation, simulating probe failing before publish
        $prepublishCalls = 0;
        $prepublishTransport = function(array $texts) use ($cacheProperty, &$prepublishCalls) {
            $prepublishCalls++;
            $broken = $cacheProperty->getValue();
            $broken['ffprobe|' . getenv('PATH')] = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(1);');
            $cacheProperty->setValue(null, $broken);
            return array_fill(0, count($texts), 'Texto traducido');
        };

        $prepublishResult = SubtitleTranslator::processVideo(
            $mkvPrepublish,
            true,
            'http://127.0.0.1:5000/translate',
            null,
            $prepublishTransport
        );

        assert($prepublishResult['status'] === 'error', "Failure during prepublish recheck must return error status");
        assert(str_contains($prepublishResult['reason'], 'before publish'), "Reason must indicate prepublish failure");
        assert(!file_exists($prepublishTarget), "Must yield no output when probe fails before publish");
        // Verify no orphaned temporary part files
        $partFiles = glob($probeTestDir . DIRECTORY_SEPARATOR . '.*.part');
        assert(empty($partFiles), "Temporary part files must be cleaned up on prepublish failure");

        // Restore healthy cache
        $cacheProperty->setValue(null, $originalCache);

        // 9.3 Known externalSpanish safe skip (skips safely even if probe fails)
        $mkvExtSpa = $probeTestDir . DIRECTORY_SEPARATOR . 'external_safe.mkv';
        copy($mkvWithSpa, $mkvExtSpa);
        $sidecarSpa = $probeTestDir . DIRECTORY_SEPARATOR . 'external_safe.spa.srt';
        file_put_contents($sidecarSpa, "1\n00:00:00,100 --> 00:00:00,700\nSubtitulo externo existente\n");

        // Inject broken probe
        $broken = $cacheProperty->getValue();
        $broken['ffprobe|' . getenv('PATH')] = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(1);');
        $cacheProperty->setValue(null, $broken);

        $safeSkipCalls = 0;
        $safeSkipResult = SubtitleTranslator::processVideo(
            $mkvExtSpa,
            true,
            'http://127.0.0.1:5000/translate',
            null,
            function($texts) use (&$safeSkipCalls) { $safeSkipCalls++; return $texts; }
        );

        assert($safeSkipResult['status'] === 'skip_has_spanish', "Known external Spanish must safely skip even with probe failure");
        assert(str_contains($safeSkipResult['reason'], 'external sidecar'), "Reason must indicate external sidecar skip");
        assert($safeSkipCalls === 0, "Must make 0 provider calls for known external Spanish");

        // Restore healthy cache
        $cacheProperty->setValue(null, $originalCache);

        // 9.4 Healthy metadata English-only still translates
        $mkvHealthy = $probeTestDir . DIRECTORY_SEPARATOR . 'healthy_eng.mkv';
        copy($mkvPrepublish, $mkvHealthy);
        $healthyTarget = $probeTestDir . DIRECTORY_SEPARATOR . 'healthy_eng.spa.srt';

        $healthyCalls = 0;
        $healthyResult = SubtitleTranslator::processVideo(
            $mkvHealthy,
            true,
            'http://127.0.0.1:5000/translate',
            null,
            function(array $texts) use (&$healthyCalls) {
                $healthyCalls++;
                return array_fill(0, count($texts), 'Linea en español');
            }
        );

        assert($healthyResult['status'] === 'applied', "Healthy metadata English-only video must translate successfully");
        assert($healthyCalls === 1, "Provider must be called exactly once");
        assert(file_exists($healthyTarget), "Output .spa.srt must be published");
        assert(str_contains(file_get_contents($healthyTarget), 'Linea en español'), "Output must contain translated dialogue");

        // Re-run skips immediately
        $reRunHealthy = SubtitleTranslator::processVideo($mkvHealthy, true, 'http://127.0.0.1:5000/translate');
        assert($reRunHealthy['status'] === 'skip_has_spanish', "Subsequent run must skip because .spa.srt now exists");

    } finally {
        $cacheProperty->setValue(null, $originalCache);
    }

    echo "All SubtitleTranslator tests passed successfully!\n";

} finally {
    // Clean up all temporary test directories and files
    foreach ($tempDirs as $td) {
        if (is_dir($td)) {
            $files = glob($td . '/*');
            if ($files) {
                foreach ($files as $f) {
                    @unlink($f);
                }
            }
            // In case of hidden files like .lock
            $hidden = glob($td . '/.*');
            if ($hidden) {
                foreach ($hidden as $f) {
                    if (basename($f) !== '.' && basename($f) !== '..') {
                        @unlink($f);
                    }
                }
            }
            @rmdir($td);
        }
    }
}

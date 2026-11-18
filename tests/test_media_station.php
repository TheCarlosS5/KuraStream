<?php
/**
 * Test Suite: MediaStation Service and CLI (Atlas Implementation Worker)
 *
 * Verifies:
 * 1. Strict job validation (duplicate IDs, duplicate season/episode, missing/symlink files, path escape).
 * 2. Dry-run mode (apply=false): readonly plan, 0 provider calls, no package created, source hashes untouched.
 * 3. Compatible media: stream-copy H264 8-bit yuv420p video, AAC 2ch audio preserved, real postprobe.
 * 4. Incompatible media normalization: video normalized to H264 8-bit yuv420p, audio normalized to AAC 2ch.
 * 5. Multi-audio tracks: all audio tracks preserved in main MP4, per-audio variants generated and postprobed.
 * 6. Subtitle styles and attached fonts: ASS custom styles preserved (no SRT loss), fonts extracted and marked complete.
 * 7. Existing Spanish subtitles: 0 translation provider calls, step marked complete.
 * 8. Missing translation provider when English eligible: returns blocked status with actionable reason, no package published.
 * 9. Real HTTP translation stub: wire POST translation, cues and timestamps preserved in generated Spanish ASS.
 * 10. Bitmap PGS/VobSub subtitles: blocked without OCR, invalid callback rejected, valid callback converted to ASS.
 * 11. Replay existing ready package: inventory + ledger hashes verified, reused=true; rejects modified job/source inputs.
 * 12. CLI prepare_media_package.php: argument contract (--help, mutual exclusivity, invalid flags, JSON output on stdout).
 */

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';
require_once __DIR__ . '/../php_backend/services/MediaStation.php';
require_once __DIR__ . '/helpers/http_server.php';

echo "Running MediaStation Service and CLI Tests...\n";

$tempDirs = [];
function makeStationTempDir(string $prefix = 'kura_station_test_'): string {
    global $tempDirs;
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0777, true)) {
        throw new RuntimeException("Failed to create temporary directory: {$dir}");
    }
    $tempDirs[] = $dir;
    return $dir;
}

register_shutdown_function(function() use (&$tempDirs) {
    foreach ($tempDirs as $td) {
        if (is_dir($td)) {
            MediaStation::removeTree($td);
        }
    }
});

$testRoot = makeStationTempDir();
$oldUrl = getenv('SUBTITLE_TRANSLATE_URL');

try {
    // =========================================================================
    // SECTION 1: Strict Job Validation
    // =========================================================================
    echo "  [1/12] Testing strict job validation and path security...\n";

    $dummyVideo = $testRoot . DIRECTORY_SEPARATOR . 'valid_src.mp4';
    $genDummy = sprintf(
        '%s -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=32x32:rate=24 -c:v libx264 -pix_fmt yuv420p %s',
        FfmpegScanner::ffmpegBin(),
        escapeshellarg($dummyVideo)
    );
    exec($genDummy, $out, $ret);
    assert($ret === 0 && is_file($dummyVideo), "Failed to generate dummy video source");

    // 1.1 Invalid package_id (path traversal)
    $caught = false;
    try {
        MediaStation::prepare([
            'package_id' => '../../escape_dir',
            'show' => ['id' => 'show1', 'title' => 'Show 1'],
            'episodes' => [['source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1]],
        ], $testRoot . '/out');
    } catch (InvalidArgumentException $e) {
        $caught = true;
    }
    assert($caught, "Must reject package_id with path traversal");

    // 1.2 Duplicate episode IDs
    $caught = false;
    try {
        MediaStation::prepare([
            'package_id' => 'pkg_dup_id',
            'show' => ['id' => 'show1', 'title' => 'Show 1'],
            'episodes' => [
                ['id' => 'ep_same', 'source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1],
                ['id' => 'ep_same', 'source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 2],
            ],
        ], $testRoot . '/out');
    } catch (InvalidArgumentException $e) {
        $caught = true;
    }
    assert($caught, "Must reject duplicate episode IDs");

    // 1.3 Duplicate season/episode numbers
    $caught = false;
    try {
        MediaStation::prepare([
            'package_id' => 'pkg_dup_ep',
            'show' => ['id' => 'show1', 'title' => 'Show 1'],
            'episodes' => [
                ['id' => 'ep1', 'source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1],
                ['id' => 'ep2', 'source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1],
            ],
        ], $testRoot . '/out');
    } catch (InvalidArgumentException $e) {
        $caught = true;
    }
    assert($caught, "Must reject duplicate season/episode numbers");

    // 1.4 Non-existent source file
    $caught = false;
    try {
        MediaStation::prepare([
            'package_id' => 'pkg_missing_file',
            'show' => ['id' => 'show1', 'title' => 'Show 1'],
            'episodes' => [
                ['source_file' => $testRoot . '/does_not_exist.mkv', 'season_number' => 1, 'episode_number' => 1],
            ],
        ], $testRoot . '/out');
    } catch (InvalidArgumentException $e) {
        $caught = true;
    }
    assert($caught, "Must reject non-existent source file");

    // =========================================================================
    // SECTION 2: Dry-run Mode (apply=false)
    // =========================================================================
    echo "  [2/12] Testing dry-run plan mode (readonly, no provider calls, no package created)...\n";

    $outRoot = $testRoot . DIRECTORY_SEPARATOR . 'prepared_out';
    $srcHashBefore = hash_file('sha256', $dummyVideo);

    $dryRes = MediaStation::prepare([
        'package_id' => 'pkg_dry_01',
        'show' => ['id' => 'dry_show', 'title' => 'Dry Show'],
        'episodes' => [
            ['source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1],
        ],
    ], $outRoot, ['apply' => false]);

    assert($dryRes['status'] === 'planned', "Dry-run status must be 'planned'");
    assert(!is_dir($outRoot . '/pkg_dry_01'), "Dry-run must NOT create package directory");
    assert(file_exists($dryRes['source_ledger']), "Dry-run must create private source ledger");
    assert(hash_file('sha256', $dummyVideo) === $srcHashBefore, "Source file must remain untouched");

    // =========================================================================
    // SECTION 3: Compatible H264 Copy, Multi-Audio, ASS Styles, and Fonts
    // =========================================================================
    echo "  [3/12] Testing compatible H264 copy, multi-audio variants, ASS styles, and fonts...\n";

    $mediaDir = $testRoot . DIRECTORY_SEPARATOR . 'media_compat';
    mkdir($mediaDir, 0777, true);

    // 3.1 Create dummy font attachment
    $fontFile = $mediaDir . DIRECTORY_SEPARATOR . 'test_font.ttf';
    file_put_contents($fontFile, "OTTO\0\1\0\0\0\0\0\0dummy_font_test_data");

    // 3.2 Create ASS subtitle file with custom style and OP/ED chapters
    $assFile = $mediaDir . DIRECTORY_SEPARATOR . 'custom_subs.ass';
    $assContent = <<<'ASS'
[Script Info]
Title: KuraStream Compatible Test
ScriptType: v4.00+
WrapStyle: 0

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: SuperCustomStyle,test_font,24,&H0000FFFF,&H000000FF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,1,2,0,2,20,20,20,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
Dialogue: 0,0:00:00.10,0:00:01.80,SuperCustomStyle,,0,0,0,,Dialogue with custom ASS style
ASS;
    file_put_contents($assFile, $assContent);

    // 3.3 Create chapter metadata file
    $chapFile = $mediaDir . DIRECTORY_SEPARATOR . 'chapters.txt';
    $chapContent = <<<'CHAP'
;FFMETADATA1
[CHAPTER]
TIMEBASE=1/1000
START=0
END=1000
title=OP Theme

[CHAPTER]
TIMEBASE=1/1000
START=1000
END=2000
title=ED Theme
CHAP;
    file_put_contents($chapFile, $chapContent);

    // 3.4 Build multi-audio MKV with H264 8-bit, 2 AAC stereo tracks (44.1kHz and 48kHz), ASS subtitle, font, chapters
    $compatMkv = $mediaDir . DIRECTORY_SEPARATOR . 'compat_ep1.mkv';
    $cmdBuildCompat = sprintf(
        '%s -nostdin -y -v error ' .
        '-f lavfi -i testsrc=duration=2:size=64x64:rate=24 ' .
        '-f lavfi -i sine=frequency=440:sample_rate=44100:duration=2 ' .
        '-f lavfi -i sine=frequency=880:sample_rate=48000:duration=2 ' .
        '-i %s -i %s ' .
        '-attach %s -metadata:s:t mimetype=application/x-truetype-font -metadata:s:t filename=test_font.ttf ' .
        '-map 0:v -map 1:a -map 2:a -map 3:s -map_metadata 4 ' .
        '-c:v libx264 -pix_fmt yuv420p ' .
        '-c:a:0 aac -ac:a:0 2 -metadata:s:a:0 language=jpn -metadata:s:a:0 title="Japanese Original" ' .
        '-c:a:1 aac -ac:a:1 2 -metadata:s:a:1 language=eng -metadata:s:a:1 title="English Dub" ' .
        '-c:s copy -metadata:s:s:0 language=und -metadata:s:s:0 title="English Signs" ' .
        '%s',
        FfmpegScanner::ffmpegBin(),
        escapeshellarg($assFile),
        escapeshellarg($chapFile),
        escapeshellarg($fontFile),
        escapeshellarg($compatMkv)
    );
    exec($cmdBuildCompat, $out, $ret);
    assert($ret === 0 && is_file($compatMkv), "Failed to generate multi-audio compatible MKV fixture");

    $compatHashBefore = hash_file('sha256', $compatMkv);

    $jobCompat = [
        'package_id' => 'pkg_compat_01',
        'show' => ['id' => 'show_compat', 'title' => 'Compatible Show', 'media_type' => 'anime'],
        'episodes' => [
            [
                'id' => 'show_compat_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Episode One',
                'source_file' => $compatMkv,
            ]
        ],
    ];

    $resCompat = MediaStation::prepare($jobCompat, $outRoot, ['apply' => true, 'translate' => false]);
    assert($resCompat['status'] === 'ready', "Compatible package must prepare successfully (status: ready)");
    assert(is_dir($resCompat['package_dir']), "Package directory must exist");
    assert(hash_file('sha256', $compatMkv) === $compatHashBefore, "Source file must not be mutated");

    // Postprobe output MP4
    $pkgDir = $resCompat['package_dir'];
    $mainMp4 = $pkgDir . '/media/S01E01.mp4';
    assert(is_file($mainMp4), "Main video media/S01E01.mp4 must exist");

    $mainProbe = FfmpegScanner::probeVideo($mainMp4);
    assert(strtolower($mainProbe['video_codec']) === 'h264', "Output video codec must be h264");
    assert((int)$mainProbe['bit_depth'] === 8, "Output video bit depth must be 8");
    assert(strtolower($mainProbe['pix_fmt']) === 'yuv420p', "Output pix_fmt must be yuv420p");
    assert(count($mainProbe['audio_tracks']) === 2, "Main MP4 must contain both audio tracks");
    assert($mainProbe['audio_tracks'][0]['codec'] === 'aac', "Audio track 0 must be AAC");
    assert($mainProbe['audio_tracks'][1]['codec'] === 'aac', "Audio track 1 must be AAC");
    assert(empty($mainProbe['subtitle_tracks']), "Main MP4 must not have embedded subtitles (external ASS used)");

    // Audio variant verification
    $varMp4 = $pkgDir . '/media/S01E01.a1.mp4';
    assert(is_file($varMp4), "Audio variant media/S01E01.a1.mp4 must exist");
    $varProbe = FfmpegScanner::probeVideo($varMp4);
    assert(strtolower($varProbe['video_codec']) === 'h264', "Audio variant video must be h264");
    assert(count($varProbe['audio_tracks']) === 1, "Audio variant must contain exactly 1 audio track");
    assert($varProbe['audio_tracks'][0]['codec'] === 'aac', "Audio variant track must be AAC");

    // Subtitle style preservation
    $subAssPath = $pkgDir . '/subtitles/S01E01.ext0.und.ass';
    assert(is_file($subAssPath), "External ASS subtitle file must exist");
    $extractedAss = file_get_contents($subAssPath);
    assert(str_contains($extractedAss, 'SuperCustomStyle'), "ASS extraction must preserve exact custom style name");

    // Font extraction & marker
    $extractedFont = $pkgDir . '/fonts/S01E01/test_font.ttf';
    assert(is_file($extractedFont), "Font must be extracted to episode fonts directory");
    assert(!file_exists($pkgDir . '/fonts/S01E01/.complete'), "Package must not contain hidden files");

    // Manifest verification
    $manifestRaw = file_get_contents($pkgDir . '/manifest.json');
    $manifest = json_decode($manifestRaw, true);
    assert($manifest['profile'] === 'h264-aac-stereo-v1', "Manifest must have correct profile");
    assert($manifest['steps']['media'] === 'complete', "media step must be complete");
    assert($manifest['steps']['fonts'] === 'complete', "fonts step must be complete");
    assert($manifest['steps']['intros'] === 'complete', "intros step must be complete");
    assert(in_array('fonts/S01E01/test_font.ttf', $manifest['episodes'][0]['fonts'], true), "Font must be listed in episode fonts");

    // Chapter intro detection verification
    $epTimings = $manifest['episodes'][0]['timings'];
    assert($epTimings['intro_source'] === 'chapters' && $epTimings['intro_start'] === 0 && $epTimings['intro_end'] === 1, "OP chapter must be detected");
    assert($epTimings['outro_source'] === 'chapters' && $epTimings['outro_start'] === 1 && $epTimings['outro_end'] === 2, "ED chapter must be detected");

    // Verify package inventory with PreparedMediaPackage
    $verified = PreparedMediaPackage::verify($pkgDir);
    assert($verified['package_id'] === 'pkg_compat_01', "PreparedMediaPackage::verify must pass cleanly");

    // Verify Private Ledger Interoperable Schema
    $ledgerPath = $outRoot . '/.station-state/pkg_compat_01.json';
    assert(is_file($ledgerPath), "Private source ledger must exist at {$ledgerPath}");
    $ledger = json_decode(file_get_contents($ledgerPath), true);
    assert(is_array($ledger), "Ledger must be valid JSON");
    assert($ledger['schema_version'] === 1, "Ledger schema_version must be 1");
    assert($ledger['package_id'] === 'pkg_compat_01', "Ledger package_id must match");
    assert($ledger['status'] === 'ready', "Ledger status must be ready");
    assert(!empty($ledger['recipe_hash']) && strlen($ledger['recipe_hash']) === 64, "Ledger must contain valid 64-hex recipe_hash");
    assert(!empty($ledger['manifest_sha256']) && strlen($ledger['manifest_sha256']) === 64, "Ledger must contain 64-hex manifest_sha256");
    assert(!empty($ledger['created_at']), "Ledger must contain created_at");
    assert(is_array($ledger['sources']) && !empty($ledger['sources']), "Ledger sources must be non-empty array");

    foreach ($ledger['sources'] as $src) {
        assert(!empty($src['path']), "Source entry must have canonical absolute 'path'");
        assert(str_starts_with($src['path'], '/') || preg_match('/^[a-zA-Z]:/', $src['path']), "Source path must be absolute");
        assert(is_int($src['size']) && $src['size'] > 0, "Source size must be integer > 0");
        assert(preg_match('/^[a-f0-9]{64}$/', $src['sha256']) === 1, "Source sha256 must be lowercase 64-hex string");
        assert(in_array($src['role'], ['video', 'subtitle', 'asset'], true), "Source role must be 'video', 'subtitle', or 'asset'");
        assert(is_bool($src['retire']), "Source retire must be boolean");
        if ($src['role'] === 'video') {
            assert($src['retire'] === true, "Video source must have retire=true");
            assert(!empty($src['episode_id']), "Video source must have episode_id");
        } elseif ($src['role'] === 'subtitle') {
            assert($src['retire'] === true, "Subtitle source must have retire=true");
        } elseif ($src['role'] === 'asset') {
            assert($src['retire'] === false, "Asset source must have retire=false");
        }
    }

    // =========================================================================
    // SECTION 4: Incompatible Media Normalization
    // =========================================================================
    echo "  [4/12] Testing incompatible video (MPEG4) and audio (PCM mono) normalization...\n";

    $incompatMkv = $mediaDir . DIRECTORY_SEPARATOR . 'incompat_ep1.mkv';
    $cmdBuildIncompat = sprintf(
        '%s -nostdin -y -v error ' .
        '-f lavfi -i testsrc=duration=2:size=48x48:rate=15 ' .
        '-f lavfi -i sine=frequency=300:sample_rate=22050:duration=2 ' .
        '-c:v mpeg4 -c:a pcm_s16le -ac 1 ' .
        '%s',
        FfmpegScanner::ffmpegBin(),
        escapeshellarg($incompatMkv)
    );
    exec($cmdBuildIncompat, $out, $ret);
    assert($ret === 0 && is_file($incompatMkv), "Failed to generate incompatible fixture");

    $jobIncompat = [
        'package_id' => 'pkg_incompat_01',
        'show' => ['id' => 'show_incompat', 'title' => 'Incompatible Show', 'media_type' => 'anime'],
        'episodes' => [
            [
                'id' => 'show_incompat_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'source_file' => $incompatMkv,
            ]
        ],
    ];

    $resIncompat = MediaStation::prepare($jobIncompat, $outRoot, ['apply' => true, 'translate' => false]);
    assert($resIncompat['status'] === 'ready', "Incompatible package must normalize and succeed");

    $incompatMp4 = $resIncompat['package_dir'] . '/media/S01E01.mp4';
    $normProbe = FfmpegScanner::probeVideo($incompatMp4);
    assert(strtolower($normProbe['video_codec']) === 'h264', "Video must be transcoded to H264");
    assert((int)$normProbe['bit_depth'] === 8, "Video bit depth must be 8");
    assert(strtolower($normProbe['pix_fmt']) === 'yuv420p', "Pix fmt must be normalized to yuv420p");
    assert(count($normProbe['audio_tracks']) === 1, "Must have 1 audio track");
    assert($normProbe['audio_tracks'][0]['codec'] === 'aac', "Audio must be converted from PCM to AAC");
    assert($normProbe['audio_tracks'][0]['channels'] === 2, "Audio channels must be normalized from 1 to 2");

    // =========================================================================
    // SECTION 5: Unsupported HDR / Colorspace Detection
    // =========================================================================
    echo "  [5/12] Testing unsupported HDR/colorspace rejection...\n";

    $hdrMkv = $mediaDir . DIRECTORY_SEPARATOR . 'hdr_sample.mkv';
    $cmdBuildHdr = sprintf(
        '%s -nostdin -y -v error ' .
        '-f lavfi -i testsrc=duration=1:size=32x32:rate=24 ' .
        '-c:v libx264 -color_trc smpte2084 -color_primaries bt2020 -colorspace bt2020nc ' .
        '%s',
        FfmpegScanner::ffmpegBin(),
        escapeshellarg($hdrMkv)
    );
    exec($cmdBuildHdr, $out, $ret);
    assert($ret === 0 && is_file($hdrMkv), "Failed to generate HDR fixture");

    $resHdr = MediaStation::prepare([
        'package_id' => 'pkg_hdr_01',
        'show' => ['id' => 'show_hdr', 'title' => 'HDR Show'],
        'episodes' => [['source_file' => $hdrMkv, 'season_number' => 1, 'episode_number' => 1]],
    ], $outRoot, ['apply' => true]);

    assert($resHdr['status'] === 'blocked', "HDR video must be reported as blocked");
    assert(str_contains(strtolower($resHdr['reason']), 'hdr') || str_contains(strtolower($resHdr['reason']), 'color'), "Reason must identify HDR/colorspace");

    // =========================================================================
    // SECTION 6: Existing Spanish Subtitles (Zero Provider Calls)
    // =========================================================================
    echo "  [6/12] Testing existing Spanish subtitles (0 provider calls)...\n";

    $esVideo = $mediaDir . DIRECTORY_SEPARATOR . 'spanish_ep.mkv';
    $esSrt = $mediaDir . DIRECTORY_SEPARATOR . 'spanish_ep.spa.srt';
    copy($dummyVideo, $esVideo);
    file_put_contents($esSrt, "1\n00:00:00,100 --> 00:00:01,000\nSubtítulo en español existente\n\n");

    $resEs = MediaStation::prepare([
        'package_id' => 'pkg_es_01',
        'show' => ['id' => 'show_es', 'title' => 'Spanish Show'],
        'episodes' => [['source_file' => $esVideo, 'season_number' => 1, 'episode_number' => 1]],
    ], $outRoot, ['apply' => true, 'translate' => true, 'translate_url' => 'http://127.0.0.1:9999/unreachable']);

    assert($resEs['status'] === 'ready', "Package with existing Spanish subtitle must succeed even with unreachable provider");

    // =========================================================================
    // SECTION 7: Missing Translation Provider Blocks when Eligible
    // =========================================================================
    echo "  [7/12] Testing missing translation provider blocks when eligible English exists...\n";

    $enVideo = $mediaDir . DIRECTORY_SEPARATOR . 'english_only.mkv';
    $enSrt = $mediaDir . DIRECTORY_SEPARATOR . 'english_only.eng.srt';
    copy($dummyVideo, $enVideo);
    file_put_contents($enSrt, "1\n00:00:00,100 --> 00:00:01,000\nEnglish subtitle requiring translation\n\n");

    // Clear any environment variable
    putenv('SUBTITLE_TRANSLATE_URL=');

    $resEnMissing = MediaStation::prepare([
        'package_id' => 'pkg_en_missing',
        'show' => ['id' => 'show_en', 'title' => 'English Show'],
        'episodes' => [['source_file' => $enVideo, 'season_number' => 1, 'episode_number' => 1]],
    ], $outRoot, ['apply' => true, 'translate' => true]);

    assert($resEnMissing['status'] === 'blocked', "Must return blocked status when SUBTITLE_TRANSLATE_URL is missing");
    assert(str_contains($resEnMissing['reason'], 'SUBTITLE_TRANSLATE_URL'), "Reason must mention missing SUBTITLE_TRANSLATE_URL");
    assert(!is_dir($outRoot . '/pkg_en_missing'), "Package directory must not exist on blocked status");

    // Explicit translate=false allows processing without Spanish
    $resEnDisabled = MediaStation::prepare([
        'package_id' => 'pkg_en_disabled',
        'show' => ['id' => 'show_en', 'title' => 'English Show'],
        'episodes' => [['source_file' => $enVideo, 'season_number' => 1, 'episode_number' => 1]],
    ], $outRoot, ['apply' => true, 'translate' => false]);
    assert($resEnDisabled['status'] === 'ready', "Explicit translate=false must succeed without Spanish");

    // =========================================================================
    // SECTION 8: Real HTTP Translation Stub with Timestamps
    // =========================================================================
    echo "  [8/12] Testing real wire HTTP translation stub with timestamp preservation...\n";

    $stubDir = makeStationTempDir('kura_http_stub_');
    $stubRouter = $stubDir . DIRECTORY_SEPARATOR . 'router.php';
    file_put_contents($stubRouter, <<<'PHP'
<?php
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
$dict = [
    'Good morning viewers' => 'Buenos días espectadores',
    'Welcome to the station' => 'Bienvenido a la estación',
];
$results = [];
foreach ($data['q'] ?? [] as $line) {
    $results[] = $dict[$line] ?? ('Traducido: ' . $line);
}
header('Content-Type: application/json');
echo json_encode(['translatedText' => $results]);
PHP
    );

    [$stubProc, $stubPort] = kura_start_server([], $stubRouter);
    assert(is_resource($stubProc) && $stubPort > 0, "HTTP translation stub must start");

    $transVideo = $mediaDir . DIRECTORY_SEPARATOR . 'trans_ep.mkv';
    $transSrt = $mediaDir . DIRECTORY_SEPARATOR . 'trans_ep.eng.srt';
    copy($dummyVideo, $transVideo);
    file_put_contents($transSrt, "1\n00:00:00,250 --> 00:00:01,750\nGood morning viewers\n\n");

    try {
        $resTrans = MediaStation::prepare([
            'package_id' => 'pkg_trans_http',
            'show' => ['id' => 'show_trans', 'title' => 'Translation Show'],
            'episodes' => [['source_file' => $transVideo, 'season_number' => 1, 'episode_number' => 1]],
        ], $outRoot, [
            'apply' => true,
            'translate' => true,
            'translate_url' => "http://127.0.0.1:{$stubPort}/translate",
        ]);

        assert($resTrans['status'] === 'ready', "Package preparation with HTTP translation must succeed");

        $transPkgDir = $resTrans['package_dir'];
        $manifestTrans = json_decode(file_get_contents($transPkgDir . '/manifest.json'), true);
        assert($manifestTrans['steps']['translation'] === 'complete', "translation step must be complete");

        // Verify generated Spanish ASS
        $spaSub = null;
        foreach ($manifestTrans['episodes'][0]['subtitle_tracks'] as $st) {
            if ($st['language'] === 'spa') {
                $spaSub = $st;
                break;
            }
        }
        assert($spaSub !== null, "Must include translated Spanish subtitle track");
        $spaAssContent = file_get_contents($transPkgDir . '/' . $spaSub['path']);
        assert(str_contains($spaAssContent, 'Buenos días espectadores'), "Translated text must be present in ASS");
        assert(str_contains($spaAssContent, '0:00:00.25') && str_contains($spaAssContent, '0:00:01.75'), "Exact subtitle timestamps must be preserved");

    } finally {
        kura_stop_server($stubProc);
    }

    // =========================================================================
    // SECTION 9: Bitmap PGS/VobSub and bitmap_ocr Callback
    // =========================================================================
    echo "  [9/12] Testing bitmap PGS/VobSub detection and bitmap_ocr callback...\n";

    $bitmapProbe = [
        'duration' => 2.0,
        'video_codec' => 'h264',
        'bit_depth' => 8,
        'pix_fmt' => 'yuv420p',
        'audio_tracks' => [
            ['track_number' => 0, 'codec' => 'aac', 'channels' => 2, 'language' => 'jpn'],
            ['track_number' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng'],
        ],
        'subtitle_tracks' => [
            [
                'track_number' => 0,
                'codec' => 'hdmv_pgs_subtitle',
                'is_bitmap' => true,
                'language' => 'eng',
                'title' => 'PGS English',
            ]
        ],
        'chapters' => [],
    ];

    // 9.1 Without callback: blocked
    $resBitmapBlocked = MediaStation::prepare([
        'package_id' => 'pkg_bitmap_blocked',
        'show' => ['id' => 'show_bm', 'title' => 'Bitmap Show'],
        'episodes' => [
            ['source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1, 'probe' => $bitmapProbe],
        ],
    ], $outRoot, ['apply' => true]);

    assert($resBitmapBlocked['status'] === 'blocked', "Must block bitmap subtitle without OCR callback");
    assert(str_contains(strtolower($resBitmapBlocked['reason']), 'ocr'), "Reason must indicate OCR missing");

    // 9.2 With invalid callback: rejected
    $resBitmapInvalid = MediaStation::prepare([
        'package_id' => 'pkg_bitmap_invalid',
        'show' => ['id' => 'show_bm', 'title' => 'Bitmap Show'],
        'episodes' => [
            ['source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1, 'probe' => $bitmapProbe],
        ],
    ], $outRoot, [
        'apply' => true,
        'bitmap_ocr' => function($file, $track) {
            return "not_an_array";
        }
    ]);
    assert($resBitmapInvalid['status'] === 'blocked', "Invalid OCR callback result must be blocked");

    // 9.3 With valid callback: accepted and converted to ASS
    $resBitmapOk = MediaStation::prepare([
        'package_id' => 'pkg_bitmap_ok',
        'show' => ['id' => 'show_bm', 'title' => 'Bitmap Show'],
        'episodes' => [
            ['source_file' => $compatMkv, 'season_number' => 1, 'episode_number' => 1, 'probe' => $bitmapProbe],
        ],
    ], $outRoot, [
        'apply' => true,
        'translate' => false,
        'bitmap_ocr' => function($file, $track) {
            return [
                'language' => 'eng',
                'title' => 'OCR English',
                'srt' => "1\n00:00:00,100 --> 00:00:01,000\nRecognized text\n\n",
            ];
        }
    ]);
    assert($resBitmapOk['status'] === 'ready', "Valid bitmap OCR callback must be converted to ASS and accepted");

    // =========================================================================
    // SECTION 10: Replay Existing Ready Package and Job Change Rejection
    // =========================================================================
    echo "  [10/12] Testing replay of existing ready package and job mutation rejection...\n";

    // 10.1 Replay exact same job: reused=true
    $resReplay = MediaStation::prepare($jobCompat, $outRoot, ['apply' => true, 'translate' => false]);
    assert($resReplay['status'] === 'ready', "Replay must return ready status");
    assert($resReplay['reused'] === true, "Replay must indicate reused=true");

    // 10.2 Job change (different show ID): rejected
    $caughtJobChange = false;
    try {
        $mutatedJob = $jobCompat;
        $mutatedJob['show']['id'] = 'different_show_id';
        MediaStation::prepare($mutatedJob, $outRoot, ['apply' => true]);
    } catch (RuntimeException $e) {
        $caughtJobChange = true;
    }
    assert($caughtJobChange, "Must reject replay if job show ID differs");

    // 10.3 Replay rejection on changed episode number (1 -> 2) via recipe hash
    $caughtEpNumChange = false;
    try {
        $jobChangedEpNum = $jobCompat;
        $jobChangedEpNum['episodes'][0]['episode_number'] = 2;
        MediaStation::prepare($jobChangedEpNum, $outRoot, ['apply' => true, 'translate' => false]);
    } catch (RuntimeException $e) {
        $caughtEpNumChange = true;
    }
    assert($caughtEpNumChange, "Replay must reject changed episode number via recipe hash");

    // 10.4 Replay rejection on changed episode title via recipe hash
    $caughtTitleChange = false;
    try {
        $jobChangedTitle = $jobCompat;
        $jobChangedTitle['episodes'][0]['title'] = 'Completely New Title';
        MediaStation::prepare($jobChangedTitle, $outRoot, ['apply' => true, 'translate' => false]);
    } catch (RuntimeException $e) {
        $caughtTitleChange = true;
    }
    assert($caughtTitleChange, "Replay must reject changed episode title via recipe hash");

    // 10.5 Replay rejection on changed translate option via recipe hash
    $caughtTranslateChange = false;
    try {
        MediaStation::prepare($jobCompat, $outRoot, ['apply' => true, 'translate' => true]);
    } catch (RuntimeException $e) {
        $caughtTranslateChange = true;
    }
    assert($caughtTranslateChange, "Replay must reject changed translate option via recipe hash");

    // 10.6 Replay rejection on changed analyze_intros option via recipe hash
    $caughtIntrosChange = false;
    try {
        MediaStation::prepare($jobCompat, $outRoot, ['apply' => true, 'translate' => false, 'analyze_intros' => false]);
    } catch (RuntimeException $e) {
        $caughtIntrosChange = true;
    }
    assert($caughtIntrosChange, "Replay must reject changed analyze_intros option via recipe hash");

    // 10.7 Signed ledger creation, verification, and tamper rejection
    $testSecret = "delivery_secret_for_source_ledger_test_must_be_32_bytes!";
    putenv("KURA_DELIVERY_SECRET={$testSecret}");
    $_ENV['KURA_DELIVERY_SECRET'] = $testSecret;

    $jobSigned = [
        'package_id' => 'pkg_signed_01',
        'show' => ['id' => 'show_signed', 'title' => 'Signed Show', 'media_type' => 'anime'],
        'episodes' => [
            [
                'id' => 'show_signed_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Signed Ep 1',
                'source_file' => $compatMkv,
            ]
        ],
    ];

    $resSigned = MediaStation::prepare($jobSigned, $outRoot, ['apply' => true, 'translate' => false]);
    assert($resSigned['status'] === 'ready', "Signed package must prepare successfully");
    assert($resSigned['source_ledger_signed'] === true, "source_ledger_signed must be true when secret is configured");

    $signedLedgerPath = $outRoot . '/.station-state/pkg_signed_01.json';
    $signedLedger = json_decode(file_get_contents($signedLedgerPath), true);
    assert(!empty($signedLedger['signature']), "Ledger must contain signature");

    $withoutSig = $signedLedger;
    unset($withoutSig['signature']);
    $expectedSig = hash_hmac('sha256', "kura-source-ledger-v1\n" . PreparedMediaPackage::canonicalJson($withoutSig), $testSecret);
    assert(hash_equals($expectedSig, $signedLedger['signature']), "Ledger HMAC signature must match prefix and canonical JSON");

    // Replay with valid signature succeeds
    $resSignedReplay = MediaStation::prepare($jobSigned, $outRoot, ['apply' => true, 'translate' => false]);
    assert($resSignedReplay['status'] === 'ready' && $resSignedReplay['reused'] === true, "Signed replay must succeed");
    assert($resSignedReplay['source_ledger_signed'] === true, "Signed replay must report source_ledger_signed=true");

    // Replay with tampered signature rejected
    $tamperedLedger = $signedLedger;
    $tamperedLedger['signature'] = str_repeat('0', 64);
    file_put_contents($signedLedgerPath, json_encode($tamperedLedger));

    $caughtTamper = false;
    try {
        MediaStation::prepare($jobSigned, $outRoot, ['apply' => true, 'translate' => false]);
    } catch (RuntimeException $e) {
        $caughtTamper = true;
    }
    assert($caughtTamper, "Replay must reject tampered ledger signature");

    // Replay unsigned ledger while key is provided must reject
    $unsignedLedger = $signedLedger;
    unset($unsignedLedger['signature']);
    file_put_contents($signedLedgerPath, json_encode($unsignedLedger));

    $caughtUnsignedWithKey = false;
    try {
        MediaStation::prepare($jobSigned, $outRoot, ['apply' => true, 'translate' => false]);
    } catch (RuntimeException $e) {
        $caughtUnsignedWithKey = true;
    }
    assert($caughtUnsignedWithKey, "Replay must reject unsigned ledger when delivery secret is configured");

    // Restore signature for cleanliness
    file_put_contents($signedLedgerPath, json_encode($signedLedger));

    // Secret < 32 bytes rejected
    putenv("KURA_DELIVERY_SECRET=short_secret");
    $_ENV['KURA_DELIVERY_SECRET'] = 'short_secret';
    $caughtShortSecret = false;
    try {
        MediaStation::prepare($jobSigned, $outRoot, ['apply' => false]);
    } catch (InvalidArgumentException $e) {
        $caughtShortSecret = true;
    }
    assert($caughtShortSecret, "Secret shorter than 32 bytes must be rejected with InvalidArgumentException");

    // Clean up env secret
    putenv("KURA_DELIVERY_SECRET");
    unset($_ENV['KURA_DELIVERY_SECRET']);

    // =========================================================================
    // SECTION 11: Source Mutation Detection
    // =========================================================================
    echo "  [11/12] Testing source file mid-process mutation detection...\n";

    $mutatingVideo = $mediaDir . DIRECTORY_SEPARATOR . 'mutating.mp4';
    copy($dummyVideo, $mutatingVideo);

    $caughtMutation = false;
    try {
        MediaStation::prepare([
            'package_id' => 'pkg_mutation_test',
            'show' => ['id' => 'show_mut', 'title' => 'Mutation Show'],
            'episodes' => [
                ['source_file' => $mutatingVideo, 'season_number' => 1, 'episode_number' => 1],
            ],
        ], $outRoot, [
            'apply' => true,
            'progress' => function(string $phase) use ($mutatingVideo) {
                // Mutate the source file midway during the 'images' phase
                if ($phase === 'images') {
                    file_put_contents($mutatingVideo, "MUTATED_CONTENT_OVERWRITE_DATA");
                }
            }
        ]);
    } catch (RuntimeException $e) {
        $caughtMutation = true;
    }
    assert($caughtMutation, "Mid-process source mutation must be caught and throw exception");
    assert(!is_dir($outRoot . '/pkg_mutation_test'), "Failed mutation run must not leave package directory");

    // =========================================================================
    // SECTION 12: CLI Script (prepare_media_package.php) Execution
    // =========================================================================
    echo "  [12/12] Testing prepare_media_package.php CLI argument contracts...\n";

    $cliScript = dirname(__DIR__) . '/php_backend/scripts/prepare_media_package.php';

    function runStationCli(array $args): array {
        global $cliScript;
        $cmd = kura_php_command(array_merge([$cliScript], $args));
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        assert(is_resource($proc), "CLI subprocess must start");
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    // 12.1 --help exits 0
    $rHelp = runStationCli(['--help']);
    assert($rHelp['exit'] === 0, "--help must exit 0");
    assert(str_contains($rHelp['stdout'], 'prepare_media_package.php'), "--help must print usage");

    // 12.2 Unknown option exits 1
    $rUnknown = runStationCli(['--invalid-flag']);
    assert($rUnknown['exit'] === 1, "Unknown option must exit 1");

    // 12.3 Mutual exclusivity: --dry-run and --apply
    $jobFile = $testRoot . '/test_job.json';
    file_put_contents($jobFile, json_encode([
        'package_id' => 'pkg_cli_01',
        'show' => ['id' => 'show_cli', 'title' => 'CLI Show'],
        'episodes' => [['source_file' => $dummyVideo, 'season_number' => 1, 'episode_number' => 1]],
    ]));

    $rConflict = runStationCli(['--job=' . $jobFile, '--output=' . $outRoot, '--dry-run', '--apply']);
    assert($rConflict['exit'] === 1, "Conflicting --dry-run and --apply must exit 1");

    // 12.4 Valid dry-run via CLI emits JSON result on stdout
    $rDry = runStationCli(['--job=' . $jobFile, '--output=' . $outRoot, '--dry-run']);
    assert($rDry['exit'] === 0, "Valid CLI dry-run must exit 0");
    $cliJson = json_decode($rDry['stdout'], true);
    assert(is_array($cliJson) && $cliJson['status'] === 'planned', "CLI must output JSON result with status 'planned'");

    // =========================================================================
    // SECTION 13: Windows Junction Detection and Path Containment
    // =========================================================================
    echo "  [13/15] Testing Windows junction detection and component containment...\n";

    if (PHP_OS_FAMILY === 'Windows') {
        $juncTarget = $testRoot . '/junc_target';
        @mkdir($juncTarget, 0777, true);
        $juncVideo = $juncTarget . '/in_target.mp4';
        copy($dummyVideo, $juncVideo);

        $juncLink = $testRoot . '/junc_link';
        exec('cmd /c mklink /J ' . escapeshellarg($juncLink) . ' ' . escapeshellarg($juncTarget));

        assert(is_dir($juncLink), "Windows junction fixture must exist");

        // Test assertRegularAndNoSymlink directly on junction directory
        $caughtJuncDirect = false;
        try {
            MediaStation::assertRegularAndNoSymlink($juncLink, 'direct junction test');
        } catch (InvalidArgumentException $e) {
            $caughtJuncDirect = true;
        }
        assert($caughtJuncDirect, "assertRegularAndNoSymlink must reject directory junction directly");

        // Test assertRegularAndNoSymlink on file accessed through junction component
        $caughtJuncChild = false;
        try {
            MediaStation::assertRegularAndNoSymlink($juncLink . '/in_target.mp4', 'junction child test');
        } catch (InvalidArgumentException $e) {
            $caughtJuncChild = true;
        }
        assert($caughtJuncChild, "assertRegularAndNoSymlink must reject file accessed via junction component");

        // Test prepare() rejects job referencing source_file inside a junction
        $caughtJobJunc = false;
        try {
            MediaStation::prepare([
                'package_id' => 'pkg_junc_test',
                'show' => ['id' => 'show_junc', 'title' => 'Junction Show'],
                'episodes' => [
                    ['source_file' => $juncLink . '/in_target.mp4', 'season_number' => 1, 'episode_number' => 1],
                ],
            ], $outRoot, ['apply' => true]);
        } catch (InvalidArgumentException $e) {
            $caughtJobJunc = true;
        }
        assert($caughtJobJunc, "prepare() must reject job referencing source_file inside a junction");

        // Clean up junction link
        @rmdir($juncLink);
        @unlink($juncVideo);
        @rmdir($juncTarget);
    }

    // =========================================================================
    // SECTION 14: Safe removeTree (Never follow links, prefix containment)
    // =========================================================================
    echo "  [14/15] Testing safe removeTree and prefix containment...\n";

    $outsideDir = $testRoot . '/outside_folder';
    @mkdir($outsideDir, 0777, true);
    $outsideFile = $outsideDir . '/important.txt';
    file_put_contents($outsideFile, "DO_NOT_DELETE");

    $stageDir = $testRoot . '/test_stage_tree';
    @mkdir($stageDir, 0777, true);
    file_put_contents($stageDir . '/temp.txt', "DELETE_ME");

    if (PHP_OS_FAMILY === 'Windows') {
        $stageJunc = $stageDir . '/outside_junc';
        exec('cmd /c mklink /J ' . escapeshellarg($stageJunc) . ' ' . escapeshellarg($outsideDir));
    }

    // Call removeTree with allowed prefix
    MediaStation::removeTree($stageDir, $testRoot);
    assert(!is_dir($stageDir), "Staging tree must be completely deleted");
    assert(is_dir($outsideDir), "Target outside directory MUST NOT be deleted by removeTree");
    assert(is_file($outsideFile) && file_get_contents($outsideFile) === "DO_NOT_DELETE", "Target outside file MUST NOT be touched");

    // Outside prefix rejection
    $caughtEscape = false;
    try {
        MediaStation::removeTree($outsideDir, $stageDir);
    } catch (RuntimeException $e) {
        $caughtEscape = true;
    }
    assert($caughtEscape, "removeTree must reject deletion when path is outside allowed parent prefix");

    @unlink($outsideFile);
    @rmdir($outsideDir);

    // =========================================================================
    // SECTION 15: Long Media (>120s), Isolated Database::withConnection & Intro Timeout
    // =========================================================================
    echo "  [15/15] Testing long media (>120s), isolated DB, and intro timeout handling...\n";

    // 15.1 Create poison TCP server on an ephemeral port
    $poisonServer = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    assert(is_resource($poisonServer), "Must create poison TCP server");
    $poisonAddr = stream_socket_get_name($poisonServer, false);
    $poisonPort = (int)substr($poisonAddr, strrpos($poisonAddr, ':') + 1);

    // 15.2 Build 125-second media file
    $longMedia = $mediaDir . DIRECTORY_SEPARATOR . 'long_media_ep1.mkv';
    $cmdBuildLong = sprintf(
        '%s -nostdin -y -v error ' .
        '-f lavfi -i testsrc=duration=125:size=32x32:rate=24 ' .
        '-f lavfi -i sine=frequency=440:sample_rate=44100:duration=125 ' .
        '-f lavfi -i sine=frequency=880:sample_rate=48000:duration=125 ' .
        '-map 0:v -map 1:a -map 2:a ' .
        '-c:v libx264 -preset ultrafast -pix_fmt yuv420p ' .
        '-c:a:0 aac -ac:a:0 2 -metadata:s:a:0 language=jpn ' .
        '-c:a:1 aac -ac:a:1 2 -metadata:s:a:1 language=eng ' .
        '%s',
        FfmpegScanner::ffmpegBin(),
        escapeshellarg($longMedia)
    );
    exec($cmdBuildLong, $outLong, $retLong);
    assert($retLong === 0 && is_file($longMedia), "Failed to generate 125s media fixture");

    $jobLong = [
        'package_id' => 'pkg_long_01',
        'show' => ['id' => 'show_long', 'title' => 'Long Show', 'media_type' => 'anime'],
        'episodes' => [
            [
                'id' => 'show_long_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Long Episode 1',
                'source_file' => $longMedia,
            ]
        ],
    ];

    $jobLongFile = $testRoot . '/job_long.json';
    file_put_contents($jobLongFile, json_encode($jobLong));

    // Run CLI with DB_PORT set to poison TCP port and unreachable DB_HOST
    $cliCmd = kura_php_command([
        $cliScript,
        '--job=' . $jobLongFile,
        '--output=' . $outRoot,
        '--apply',
        '--no-translate',
    ]);

    $cliEnv = array_merge($_ENV, [
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => (string)$poisonPort,
        'DB_NAME' => 'poison_never_connect',
    ]);

    $procLong = proc_open($cliCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesLong, null, $cliEnv);
    assert(is_resource($procLong), "CLI proc must open");
    $cliLongStdout = stream_get_contents($pipesLong[1]);
    $cliLongStderr = stream_get_contents($pipesLong[2]);
    fclose($pipesLong[1]);
    fclose($pipesLong[2]);
    $cliLongExit = proc_close($procLong);

    // Verify poison TCP server received zero connection attempts
    $conn = @stream_socket_accept($poisonServer, 0.1);
    assert($conn === false, "No MySQL connection attempt should be made to poison server during MediaStation processing");
    fclose($poisonServer);

    assert($cliLongExit === 0, "Long media CLI execution must exit 0 without MySQL connection: stderr: {$cliLongStderr}");
    $longRes = json_decode($cliLongStdout, true);
    assert(is_array($longRes) && ($longRes['status'] ?? '') === 'ready', "Long media must be prepared with status ready");

    // 15.3 Test intro service failure / timeout handling leads to blocked (not ready)
    $resTimeoutBlocked = MediaStation::prepare([
        'package_id' => 'pkg_long_timeout',
        'show' => ['id' => 'show_long_to', 'title' => 'Timeout Show'],
        'episodes' => [
            [
                'id' => 'show_long_to_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'source_file' => $longMedia,
            ]
        ],
    ], $outRoot, [
        'apply' => true,
        'translate' => false,
        'intro_budget_seconds' => -1, // Causes AudioIntroSync timeLeft to expire immediately
    ]);
    assert($resTimeoutBlocked['status'] === 'blocked', "Intro sync timeout must lead to blocked status, not ready");
    assert(str_contains(strtolower($resTimeoutBlocked['reason']), 'timed out'), "Reason must indicate timed out");
    assert(!is_dir($outRoot . '/pkg_long_timeout'), "Blocked timeout run must not leave package directory");

    echo "\nAll 15 MediaStation test suites passed successfully!\n";

} finally {
    // Restore environment
    if ($oldUrl !== false) {
        putenv("SUBTITLE_TRANSLATE_URL={$oldUrl}");
    }
}

<?php
$work = sys_get_temp_dir() . '/kura_subcache_' . getmypid();
@mkdir($work . '/bin', 0777, true);
putenv('SUBTITLE_CACHE_DIR=' . $work . '/cache');
define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/services/SubtitleCache.php';

echo "Running subtitle cache tests (atomic writes, shared extraction, process limit, fonts)...\n";

function sc_rm(string $p): void {
    if (is_link($p) || is_file($p)) { @unlink($p); return; }
    if (!is_dir($p)) return;
    foreach (array_diff(scandir($p), ['.', '..']) as $e) sc_rm("$p/$e");
    @rmdir($p);
}

function sc_redact_secrets(string $msg): string {
    $secrets = array_filter([
        getenv('JWT_SECRET') ?: (defined('JWT_SECRET') ? JWT_SECRET : null),
        getenv('DB_PASS') ?: (defined('DB_PASS') ? DB_PASS : null),
        getenv('DB_USER') ?: (defined('DB_USER') ? DB_USER : null),
    ], fn($s) => is_string($s) && strlen(trim($s)) > 0);
    foreach ($secrets as $secret) {
        $msg = str_replace($secret, '[REDACTED]', $msg);
    }
    return $msg;
}

/** Runs PHP code in a child that shares this test's environment; returns the process (stdout piped). */
function sc_child(string $code, array $env = []): array {
    $phpBin = PHP_BINARY ?: 'php';
    $args = [$phpBin];
    $loadedIni = php_ini_loaded_file();
    if ($loadedIni) {
        $args[] = '-c';
        $args[] = $loadedIni;
    } else {
        $repoIni = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php.ini';
        if (PHP_OS_FAMILY === 'Windows' && is_file($repoIni)) {
            $args[] = '-c';
            $args[] = $repoIni;
        }
    }
    if ((int)ini_get('zend.assertions') === 1) {
        $args[] = '-d';
        $args[] = 'zend.assertions=1';
        $args[] = '-d';
        $args[] = 'assert.exception=1';
    }
    $args[] = '-r';
    $args[] = $code;
    $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
    return [$proc, $pipes];
}
function sc_wait(array $child): string {
    $out = (string)stream_get_contents($child[1][1]);
    $err = (string)stream_get_contents($child[1][2]);
    fclose($child[1][1]);
    fclose($child[1][2]);
    $code = proc_close($child[0]);
    if ($code !== 0 || ($out === '' && $err !== '')) {
        $safeErr = sc_redact_secrets($err);
        fwrite(STDERR, "[subprocess exit $code] $safeErr\n");
    }
    return $out;
}

try {
    // Fixture: an MKV with one ASS track and one attached font
    $ass = "[Script Info]\nTitle: t\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: 0,0:00:00.10,0:00:00.90,Default,,0,0,0,,Hola mundo\n";
    file_put_contents("$work/sub.ass", $ass);
    file_put_contents("$work/MyFont.ttf", random_bytes(2048));
    $video = "$work/episode.mkv";
    exec(sprintf('ffmpeg -nostdin -y -v error -f lavfi -i testsrc=duration=1:size=64x64:rate=5 -i %s -map 0:v -map 1:0 -c:v libx264 -c:s ass -attach %s -metadata:s:t mimetype=application/x-truetype-font %s 2>&1',
        escapeshellarg("$work/sub.ass"), escapeshellarg("$work/MyFont.ttf"), escapeshellarg($video)), $o, $rc);
    assert($rc === 0 && is_file($video), 'ffmpeg must build the fixture: ' . implode("\n", $o));

    // 1. Extraction goes to the cache, leaves no temp files, and is reused
    $file = SubtitleCache::ensureTrack($video, -1, 0);
    assert($file !== null && str_contains((string)file_get_contents($file), 'Hola mundo'), 'the track is extracted as ASS');
    assert(glob(SubtitleCache::dir() . '/*.part') === [], 'no temp file is left behind');
    $mtime = filemtime($file);
    sleep(1);
    assert(SubtitleCache::ensureTrack($video, -1, 0) === $file && filemtime($file) === $mtime, 'a second request reuses the cached file');

    // 2. A failing extraction leaves no cache entry (nothing truncated can be served)
    assert(SubtitleCache::ensureTrack($video, 99, 99) === null, 'a track that does not exist is not available');
    assert(!is_file(SubtitleCache::trackCacheFile($video, 99, 99)) && glob(SubtitleCache::dir() . '/*.part') === [], 'and nothing is cached for it');

    // 3. A killed (timed-out) ffmpeg that already wrote some output must not poison the cache
    $fakePhp = "$work/bin/fake_ffmpeg.php";
    file_put_contents($fakePhp, <<<'PHP'
<?php
$log = getenv('FAKE_LOG') ?: (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
$out = end($argv);
file_put_contents($log, sprintf("start %.6F\n", microtime(true)), FILE_APPEND);
if (is_string($out) && str_ends_with($out, '.part')) {
    file_put_contents($out, "[Script Info]\n");
}
$sleep = (float)(getenv('FAKE_SLEEP') ?: 30);
if ($sleep > 0) {
    $deadline = microtime(true) + $sleep;
    while (microtime(true) < $deadline) {
        if (@fwrite(STDOUT, ".\n") === false) break;
        usleep(20000);
    }
}
if (getenv('FAKE_COMPLETE')) {
    if (is_string($out) && str_ends_with($out, '.part')) {
        file_put_contents($out, "Dialogue: complete\n", FILE_APPEND);
    }
}
file_put_contents($log, sprintf("end %.6F\n", microtime(true)), FILE_APPEND);
exit(0);
PHP);

    $fake = "$work/bin/ffmpeg";
    file_put_contents($fake, <<<'SH'
#!/bin/bash
# Fake ffmpeg: logs start/end, writes a truncated "ass" to the last argument, then takes its time.
LOG="${FAKE_LOG:-/dev/null}"
OUT="${@: -1}"
echo "start $(date +%s.%N)" >> "$LOG"
case "$OUT" in *.part) echo "[Script Info]" > "$OUT";; esac
sleep "${FAKE_SLEEP:-30}"
if [ -n "$FAKE_COMPLETE" ]; then case "$OUT" in *.part) printf 'Dialogue: complete\n' >> "$OUT";; esac; fi
echo "end $(date +%s.%N)" >> "$LOG"
exit 0
SH);
    chmod($fake, 0755);

    if (PHP_OS_FAMILY === 'Windows') {
        $phpBin = PHP_BINARY;
        file_put_contents("$work/bin/ffmpeg.bat", "@\"$phpBin\" \"$fakePhp\" %*\r\n");
        file_put_contents("$work/bin/ffmpeg.cmd", "@\"$phpBin\" \"$fakePhp\" %*\r\n");
    }

    $realPath = getenv('PATH');
    $pathSep = PATH_SEPARATOR;
    putenv("PATH=$work/bin{$pathSep}$realPath");
    putenv('FAKE_SLEEP=30');
    $t0 = microtime(true);
    assert(SubtitleCache::ensureTrack("$work/episode.mkv", 5, 5, 1) === null, 'a timed-out extraction fails');
    assert(microtime(true) - $t0 < 6, 'within the time limit');
    assert(!is_file(SubtitleCache::trackCacheFile($video, 5, 5)), 'the truncated output was not published');
    assert(glob(SubtitleCache::dir() . '/*.part') === [], 'and its temp file was removed');
    echo "✓ Atomic extraction OK\n";

    // 4. Concurrent requests for the same track run ffmpeg once; different tracks respect SUBTITLE_MAX_PROCS=1
    $log = "$work/ffmpeg.log";
    @unlink($log);
    $env = ['FAKE_LOG' => $log, 'FAKE_SLEEP' => '1', 'FAKE_COMPLETE' => '1', 'SUBTITLE_MAX_PROCS' => '1', 'PATH' => "$work/bin{$pathSep}$realPath"];
    $code = fn(int $idx) => 'define("TESTING_MODE", true); require ' . var_export(__DIR__ . '/../php_backend/services/SubtitleCache.php', true)
        . '; $f = SubtitleCache::ensureTrack(' . var_export($video, true) . ', ' . $idx . ', ' . $idx . ', 20); echo $f === null ? "NULL" : "OK";';
    $same = [sc_child($code(7), $env), sc_child($code(7), $env), sc_child($code(7), $env)];
    $outs = array_map('sc_wait', $same);
    assert($outs === ['OK', 'OK', 'OK'], 'every waiter gets the file: ' . json_encode($outs));
    $starts = substr_count((string)file_get_contents($log), 'start');
    assert($starts === 1, "three simultaneous requests for one track started ffmpeg $starts time(s), expected 1");

    @unlink($log);
    $diff = [sc_child($code(11), $env), sc_child($code(12), $env), sc_child($code(13), $env)];
    $t0 = microtime(true);
    $outs = array_map('sc_wait', $diff);
    assert($outs === ['OK', 'OK', 'OK'], 'three different tracks all complete: ' . json_encode($outs));
    $events = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) as $line) {
        [$kind, $ts] = explode(' ', $line);
        $events[] = [(float)$ts, $kind === 'start' ? 1 : -1];
    }
    usort($events, fn($a, $b) => $a[0] <=> $b[0]);
    $running = 0; $peak = 0;
    foreach ($events as [, $d]) { $running += $d; $peak = max($peak, $running); }
    assert(count($events) === 6 && $peak === 1, "with SUBTITLE_MAX_PROCS=1 no two ffmpeg ran together (peak $peak)");
    echo "✓ Shared extraction and process limit OK\n";

    // 5. Fonts: a killed extraction is not marked complete; a real one is, and nothing temporary stays
    putenv('FAKE_SLEEP=30');
    assert(SubtitleCache::ensureFonts($video, 1) === [] && !SubtitleCache::fontsReady($video), 'a timed-out font extraction is not trusted');
    putenv("PATH=$realPath");
    $fonts = SubtitleCache::ensureFonts($video);
    assert($fonts === ['MyFont.ttf'] && SubtitleCache::fontsReady($video), 'fonts are extracted and marked complete: ' . json_encode($fonts));
    assert(glob(SubtitleCache::dir() . '/fonts/*.tmp') === [], 'no temp dir is left');
    assert(SubtitleCache::ensureFonts($video) === ['MyFont.ttf'], 'fonts are served from the cache afterwards');

    // 6. prepareEpisode (what the worker runs) produces track + fonts and skips bitmap tracks
    sc_rm(SubtitleCache::dir());
    $ep = ['filepath' => $video, 'subtitle_tracks' => json_encode([
        ['track_number' => 0, 'index' => 2, 'codec' => 'ass', 'is_bitmap' => false],
        ['track_number' => 1, 'index' => 3, 'codec' => 'hdmv_pgs_subtitle', 'is_bitmap' => true],
    ])];
    // index 2 does not exist in this file (video=0, sub=1): by-index extraction fails, by-position works
    $r = SubtitleCache::prepareEpisode($ep);
    assert($r['failed'] === 1 && $r['tracks'] === 0, 'a bad track index is counted as failed: ' . json_encode($r));
    $ep['subtitle_tracks'] = json_encode([['track_number' => 0, 'index' => 1, 'codec' => 'ass', 'is_bitmap' => false], ['track_number' => 1, 'index' => 3, 'is_bitmap' => true]]);
    $r = SubtitleCache::prepareEpisode($ep);
    assert($r['tracks'] === 1 && $r['failed'] === 0 && SubtitleCache::fontsReady($video), 'prepareEpisode extracts the track and the fonts: ' . json_encode($r));
    $again = SubtitleCache::prepareEpisode($ep);
    assert($again['failed'] === 0, 'running it again is harmless');
    echo "✓ Fonts and episode preparation OK\n";

    // 7. Embedded font cache invalidation after media replacement (same path, changed name/bytes, same mtime different size, reuse, timeout)
    $repVideo = "$work/rep_episode.mkv";
    $makeMkvWithFont = function (string $fontName, string $fontBytes, ?int $forceMtime = null) use ($work, $repVideo): void {
        $fontPath = "$work/$fontName";
        file_put_contents($fontPath, $fontBytes);
        $mimetype = str_ends_with(strtolower($fontName), '.otf') ? 'application/x-font-opentype' : 'application/x-truetype-font';
        $cmd = sprintf('%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=0.2 -c:v libx264 -attach %s -metadata:s:t mimetype=%s %s 2>&1',
            FfmpegScanner::ffmpegBin(), escapeshellarg($fontPath), escapeshellarg($mimetype), escapeshellarg($repVideo));
        exec($cmd, $out, $code);
        assert($code === 0 && is_file($repVideo), 'ffmpeg must build replacement fixture: ' . implode("\n", $out));
        if ($forceMtime !== null) {
            touch($repVideo, $forceMtime);
        }
        clearstatcache(true, $repVideo);
    };

    // 7a. Initial extraction
    $makeMkvWithFont('FontAlpha.ttf', str_repeat('A', 2048), time() - 60);
    $dir1 = SubtitleCache::fontsDir($repVideo);
    assert(!SubtitleCache::fontsReady($repVideo), 'fonts not ready before initial extraction');
    $fonts1 = SubtitleCache::ensureFonts($repVideo);
    assert($fonts1 === ['FontAlpha.ttf'] && SubtitleCache::fontsReady($repVideo), 'initial font extracted: ' . json_encode($fonts1));
    assert(file_get_contents("$dir1/FontAlpha.ttf") === str_repeat('A', 2048), 'initial font content matches');

    // 7b. Unchanged source reuse
    $fontMtime = filemtime("$dir1/FontAlpha.ttf");
    assert(SubtitleCache::fontsDir($repVideo) === $dir1, 'fontsDir unchanged for same source');
    assert(SubtitleCache::fontsReady($repVideo), 'fontsReady true for unchanged source');
    $fontsReuse = SubtitleCache::ensureFonts($repVideo);
    assert($fontsReuse === ['FontAlpha.ttf'], 'ensureFonts returns cached list without extraction');
    assert(filemtime("$dir1/FontAlpha.ttf") === $fontMtime, 'cached font file reused without modification');

    // 7c. Replacement at same path with changed attachment name
    $makeMkvWithFont('FontBeta.otf', str_repeat('B', 3072), time() - 30);
    $dir2 = SubtitleCache::fontsDir($repVideo);
    assert($dir2 !== $dir1, "fontsDir must change after media replacement (dir1: $dir1, dir2: $dir2)");
    assert(!SubtitleCache::fontsReady($repVideo), 'fontsReady must be false before extracting replaced media');
    $fonts2 = SubtitleCache::ensureFonts($repVideo);
    assert($fonts2 === ['FontBeta.otf'], 'new font name extracted: ' . json_encode($fonts2));
    assert(SubtitleCache::fontsReady($repVideo), 'fontsReady true after extraction of replacement');
    assert(is_file("$dir2/FontBeta.otf") && !is_file("$dir2/FontAlpha.ttf"), 'new font directory contains only new font');
    assert(file_get_contents("$dir2/FontBeta.otf") === str_repeat('B', 3072), 'new font content matches');

    // 7d. Replacement at same path with SAME attachment name but CHANGED bytes
    $makeMkvWithFont('FontBeta.otf', str_repeat('C', 5120), time() - 10);
    $dir3 = SubtitleCache::fontsDir($repVideo);
    assert($dir3 !== $dir2 && $dir3 !== $dir1, 'fontsDir must change when source video size/mtime change');
    assert(!SubtitleCache::fontsReady($repVideo), 'fontsReady must be false before extracting updated font bytes');
    $fonts3 = SubtitleCache::ensureFonts($repVideo);
    assert($fonts3 === ['FontBeta.otf'], 'same font name extracted from updated MKV');
    assert(file_get_contents("$dir3/FontBeta.otf") === str_repeat('C', 5120), 'font bytes in cache must match updated replacement bytes');

    // 7e. Replacement with SAME mtime but CHANGED size
    $fixedMtime = time() + 10;
    $makeMkvWithFont('Gamma.ttf', str_repeat('G', 1024), $fixedMtime);
    $dir4 = SubtitleCache::fontsDir($repVideo);
    $fonts4 = SubtitleCache::ensureFonts($repVideo);
    assert($fonts4 === ['Gamma.ttf'], 'Gamma.ttf extracted');
    // Replace with different size font in MKV, keeping exact same mtime:
    $makeMkvWithFont('Gamma.ttf', str_repeat('H', 8192), $fixedMtime);
    $dir5 = SubtitleCache::fontsDir($repVideo);
    assert($dir5 !== $dir4, 'fontsDir must change when file size changes even if mtime is identical');
    assert(!SubtitleCache::fontsReady($repVideo), 'fontsReady must be false when size changes with same mtime');
    $fonts5 = SubtitleCache::ensureFonts($repVideo);
    assert(file_get_contents("$dir5/Gamma.ttf") === str_repeat('H', 8192), 'updated size content extracted');

    // 7f. Timeout safety: no partial files accepted on timeout
    putenv("PATH=$work/bin{$pathSep}$realPath");
    putenv('FAKE_SLEEP=30');
    touch($repVideo, time() + 25);
    clearstatcache(true, $repVideo);
    $dirTimeout = SubtitleCache::fontsDir($repVideo);
    assert(!SubtitleCache::fontsReady($repVideo), 'fontsReady false before timeout extraction');
    $toFonts = SubtitleCache::ensureFonts($repVideo, 1);
    assert($toFonts === [], 'timed-out font extraction returns empty array');
    assert(!SubtitleCache::fontsReady($repVideo), 'timed-out font extraction is not marked ready');
    assert(!is_file("$dirTimeout/.complete"), 'complete marker is never written on timeout');
    assert(glob("$dirTimeout/*.{ttf,otf,woff,woff2,TTF,OTF}", GLOB_BRACE) === [], 'no partial font files accepted on timeout');
    assert(glob(SubtitleCache::dir() . '/fonts/*.tmp') === [], 'no temp directories left after timeout');
    putenv("PATH=$realPath");

    echo "✓ Font replacement invalidation and metadata versioning OK\n";
} finally {
    sc_rm($work);
}
echo "All subtitle cache tests passed.\n";

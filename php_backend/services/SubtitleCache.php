<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/FfmpegScanner.php';
require_once __DIR__ . '/PreparedFontCache.php';

/**
 * Extracted subtitle tracks (.ass) and embedded fonts, shared by the web requests and the background worker.
 *
 * Every file is written to a temporary name and renamed into place only when ffmpeg finished successfully, so a
 * killed or timed-out extraction can never leave a truncated file that is then served for a week. Fonts get a
 * `.complete` marker for the same reason. Extractions of the same target wait for each other (flock) instead of
 * racing, and at most SUBTITLE_MAX_PROCS ffmpeg subtitle extractions run at once so a page full of viewers
 * opening the same episode does not fork a dozen ffmpeg processes.
 */
class SubtitleCache {
    public static function dir(): string {
        $dir = getenv('SUBTITLE_CACHE_DIR');
        return ($dir !== false && $dir !== '') ? rtrim($dir, '/\\') : sys_get_temp_dir() . '/kura_subs_cache';
    }

    public static function fontsDir(string $videoPath): string {
        clearstatcache(true, $videoPath);
        $mtime = @filemtime($videoPath);
        $size = @filesize($videoPath);
        $meta = ($mtime !== false && $size !== false) ? ($mtime . '_' . $size) : '0_0';
        return self::dir() . '/fonts/' . md5($videoPath . '_' . $meta);
    }

    public static function maxProcesses(): int {
        $n = (int)(getenv('SUBTITLE_MAX_PROCS') ?: 3);
        return max(1, min(16, $n));
    }

    /** Accept integer positions without float coercion or overflow. */
    public static function trackOrdinal($value): ?int {
        if (is_int($value)) return $value >= 0 ? $value : null;
        if (!is_string($value) || !preg_match('/\A[0-9]+\z/', $value)) return null;
        $digits = ltrim($value, '0');
        if ($digits === '') return 0;
        $maximum = (string)PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return null;
        }
        return (int)$digits;
    }

    /** @return array{0: array|string|null, 1: int} selected metadata and stream index (-1 = by position) */
    public static function resolveTrack(array $ep, $trackNum): array {
        $tracks = !empty($ep['subtitle_tracks']) ? (is_array($ep['subtitle_tracks']) ? $ep['subtitle_tracks'] : json_decode($ep['subtitle_tracks'], true)) : [];
        $t = null;
        $trackIndex = -1;
        if (is_array($tracks) && count($tracks) > 0) {
            $ordinal = self::trackOrdinal($trackNum);
            $selectorStr = is_scalar($trackNum) ? (string)$trackNum : '';

            $t = array_values(array_filter($tracks, fn($x) => is_array($x) && isset($x['track_number']) && (string)$x['track_number'] === $selectorStr))[0] ?? null;
            if (!$t && $ordinal !== null && isset($tracks[$ordinal])) {
                $t = $tracks[$ordinal];
            }
            if (!$t && $selectorStr !== '') {
                $t = array_values(array_filter($tracks, fn($x) => is_array($x) && isset($x['index']) && (string)$x['index'] === $selectorStr))[0] ?? null;
            }
            if ($t && is_array($t) && isset($t['index'])) {
                $trackIndex = is_numeric($t['index']) ? (int)$t['index'] : -1;
            }
        }
        return [$t, $trackIndex];
    }

    public static function trackCacheFile(string $videoPath, int $trackIndex, $trackNum): string {
        clearstatcache(true, $videoPath);
        $mtime = @filemtime($videoPath);
        $size = @filesize($videoPath);
        $meta = ($mtime !== false && $size !== false) ? ($mtime . '_' . $size) : '0_0';
        $safeOrdinal = self::trackOrdinal($trackNum) ?? 0;
        // Older optional FFmpeg maps could cache the first subtitle under a missing track's key.
        return self::dir() . '/' . md5('v2_' . $videoPath . '_' . $trackIndex . '_' . $safeOrdinal . '_' . $meta) . '.ass';
    }

    public static function isUsable(string $file): bool {
        clearstatcache(true, $file);
        return is_file($file) && filesize($file) > 0;
    }

    /** Takes one of the extraction slots, waiting up to $waitSeconds. Returns the lock handle or null. */
    private static function acquireSlot(int $waitSeconds)  {
        $dir = self::dir() . '/.slots';
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $deadline = microtime(true) + $waitSeconds;
        do {
            for ($i = 0; $i < self::maxProcesses(); $i++) {
                $fp = @fopen($dir . '/slot' . $i, 'c');
                if ($fp && flock($fp, LOCK_EX | LOCK_NB)) {
                    return $fp;
                }
                if ($fp) fclose($fp);
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        return null;
    }

    private static function release($fp): void {
        if (is_resource($fp)) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** Writes $cmdFor($tmpFile) output to $target atomically. Returns whether $target is usable afterwards. */
    private static function produce(string $target, callable $cmdFor, int $timeoutSeconds): bool {
        if (!kuraMediaProcessingAllowed()) return self::isUsable($target);
        $dir = dirname($target);
        if (!is_dir($dir)) @mkdir($dir, 0777, true);

        // Same target: one extraction at a time; the ones that waited find the file ready.
        $lockFp = @fopen($target . '.lock', 'c');
        if (!$lockFp) {
            clearstatcache(true, $target);
            return self::isUsable($target);
        }
        if (!self::lockWithTimeout($lockFp, $timeoutSeconds + 5)) {
            fclose($lockFp);
            clearstatcache(true, $target);
            return self::isUsable($target);
        }
        try {
            clearstatcache(true, $target);
            if (self::isUsable($target)) {
                return true;
            }
            $slot = self::acquireSlot($timeoutSeconds);
            if ($slot === null) {
                return false;   // every extraction slot stayed busy: the caller answers "not available yet"
            }
            $tmp = $target . '.' . getmypid() . '.part';
            try {
                $cmd = (string)$cmdFor($tmp);
                $ok = ($cmd !== '') && self::runFfmpeg($cmd, $timeoutSeconds);
                if ($ok && self::isUsable($tmp) && @rename($tmp, $target)) {
                    return true;
                }
                return false;
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
                self::release($slot);
            }
        } finally {
            if ($lockFp) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }
    }

    private static function lockWithTimeout($fp, int $seconds): bool {
        $deadline = microtime(true) + $seconds;
        do {
            if (flock($fp, LOCK_EX | LOCK_NB)) return true;
            usleep(50000);
        } while (microtime(true) < $deadline);
        return false;
    }

    /** Runs a command and returns true only when it exited 0 within the time limit. */
    private static function runFfmpeg(string $cmd, int $timeoutSeconds): bool {
        $nullDev = (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        fclose($pipes[0]);
        $start = microtime(true);
        $exit = null;
        $timedOut = false;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                break;
            }
            if (microtime(true) - $start > $timeoutSeconds) {
                $timedOut = true;
                if (PHP_OS_FAMILY === 'Windows') {
                    @exec('taskkill /F /T /PID ' . (int)$status['pid'] . ' 2>NUL');
                } else {
                    @proc_terminate($proc, 9);
                }
                break;
            }
            usleep(20000);
        }
        $closeCode = proc_close($proc);
        if ($exit === null) {
            $exit = $closeCode;
        }
        return !$timedOut && $exit === 0;
    }

    /** Extracts an embedded text track as ASS into the cache (atomically). */
    public static function ensureTrack(string $videoPath, int $trackIndex, $trackNum, int $timeoutSeconds = 20): ?string {
        $ordinal = self::trackOrdinal($trackNum);
        if ($trackIndex === -1 && $ordinal === null) {
            return null;
        }
        $safeTrackNum = $ordinal ?? 0;
        $cacheFile = self::trackCacheFile($videoPath, $trackIndex, $safeTrackNum);
        if (self::isUsable($cacheFile)) {
            return $cacheFile;
        }
        $mapArg = ($trackIndex !== -1) ? "-map 0:{$trackIndex}" : '-map 0:s:' . $safeTrackNum;
        $ok = self::produce($cacheFile, fn(string $tmp) =>
            sprintf('%s -nostdin -y -v error -i %s %s -f ass %s', FfmpegScanner::ffmpegBin(), escapeshellarg($videoPath), $mapArg, escapeshellarg($tmp)), $timeoutSeconds);
        return $ok ? $cacheFile : null;
    }

    /** Converts an external SRT/VTT sidecar to ASS in the cache (atomically). */
    public static function ensureSidecarAss(string $sidecarPath, int $timeoutSeconds = 15): ?string {
        clearstatcache(true, $sidecarPath);
        if (!is_file($sidecarPath)) {
            return null;
        }
        $content = @file_get_contents($sidecarPath);
        if ($content === false || $content === '') {
            return null;
        }

        $contentHash = hash('sha256', $content);
        $cacheFile = self::dir() . '/' . md5($sidecarPath . '_' . $contentHash) . '.ass';
        if (self::isUsable($cacheFile)) {
            return $cacheFile;
        }

        $sidecarExt = strtolower(pathinfo($sidecarPath, PATHINFO_EXTENSION));
        $ext = in_array($sidecarExt, ['vtt', 'srt'], true) ? $sidecarExt : ($sidecarExt !== '' ? $sidecarExt : 'srt');

        $snap = null;
        try {
            $ok = self::produce($cacheFile, function(string $tmp) use ($content, $ext, &$snap, $cacheFile) {
                $snap = $cacheFile . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.snap.' . $ext;
                $written = @file_put_contents($snap, $content);
                if ($written !== strlen($content)) {
                    if (is_file($snap)) {
                        @unlink($snap);
                    }
                    return '';
                }
                return sprintf('%s -nostdin -y -v error -i %s -f ass %s', FfmpegScanner::ffmpegBin(), escapeshellarg($snap), escapeshellarg($tmp));
            }, $timeoutSeconds);
            return $ok ? $cacheFile : null;
        } finally {
            if ($snap !== null && is_file($snap)) {
                @unlink($snap);
            }
        }
    }

    public static function fontsReady(string $videoPath): bool {
        $marker = self::fontsDir($videoPath) . '/.complete';
        clearstatcache(true, $marker);
        return is_file($marker);
    }

    /**
     * Extracts the attached fonts into fonts/<md5(video)>/ via a temporary directory. The `.complete` marker is
     * written only after ffmpeg ran to the end (it exits non-zero on "no output file", which is expected here, so
     * a timeout/kill is what counts as failure), so an interrupted run is repeated instead of trusted.
     * @return string[] font file names
     */
    public static function ensureFonts(string $videoPath, int $timeoutSeconds = 15): array {
        $dest = self::fontsDir($videoPath);
        if (PreparedFontCache::isPreparedVideo($videoPath)) {
            $cached = PreparedFontCache::recover($videoPath, $dest, true);
            if ($cached !== null) return $cached;
            if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0777, true);
            $preparedLock = @fopen($dest . '.lock', 'c');
            if (!$preparedLock) return [];
            try {
                if (!self::lockWithTimeout($preparedLock, $timeoutSeconds + 5)) return [];
                $recovered = PreparedFontCache::recover($videoPath, $dest);
                if ($recovered === null) @unlink($dest . '/.complete');
                return $recovered ?? [];
            } finally {
                flock($preparedLock, LOCK_UN);
                fclose($preparedLock);
            }
        }
        if (kuraMediaProcessingAllowed() && !self::fontsReady($videoPath)) {
            if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0777, true);
            $lockFp = @fopen($dest . '.lock', 'c');
            if ($lockFp && self::lockWithTimeout($lockFp, $timeoutSeconds + 5) && !self::fontsReady($videoPath)) {
                $tmpDir = $dest . '.' . getmypid() . '.tmp';
                self::removeTree($tmpDir);
                $slot = self::acquireSlot($timeoutSeconds);
                if ($slot !== null) {
                    try {
                        $result = FfmpegScanner::extractFonts($videoPath, $tmpDir, $timeoutSeconds, $finished);
                    } finally {
                        self::release($slot);
                    }
                    if ($finished) {
                        if (!is_dir($dest)) @mkdir($dest, 0777, true);
                        foreach ($result as $font) {
                            @rename($tmpDir . '/' . $font, $dest . '/' . $font);
                        }
                        @touch($dest . '/.complete');
                    }
                }
                self::removeTree($tmpDir);
            }
            if ($lockFp) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }
        $fonts = [];
        // GLOB_BRACE is unavailable on musl-based Linux distributions.
        foreach (glob($dest . '/*') ?: [] as $f) {
            if (is_file($f) && !is_link($f)
                && in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ['ttf', 'otf', 'woff', 'woff2'], true)) {
                $fonts[] = basename($f);
            }
        }
        return $fonts;
    }

    private static function removeTree(string $path): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        if (!is_dir($path)) return;
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    /**
     * Prepares everything a player asks for on an episode: each text subtitle track and the fonts.
     * @return array{tracks:int, fonts:int, failed:int}
     */
    public static function prepareEpisode(array $ep): array {
        $out = ['tracks' => 0, 'fonts' => 0, 'failed' => 0];
        $file = (string)($ep['filepath'] ?? '');
        if ($file === '' || !is_file($file)) {
            return $out;
        }
        $tracks = !empty($ep['subtitle_tracks']) ? (is_array($ep['subtitle_tracks']) ? $ep['subtitle_tracks'] : json_decode($ep['subtitle_tracks'], true)) : [];
        $hasEmbeddedText = false;
        foreach (is_array($tracks) ? $tracks : [] as $pos => $t) {
            if (is_array($t) && !empty($t['is_bitmap'])) continue;
            if (is_array($t) && ($t['source'] ?? '') === 'external') {
                if (!empty($t['filepath']) && is_file($t['filepath']) && !in_array(strtolower(pathinfo($t['filepath'], PATHINFO_EXTENSION)), ['ass', 'ssa'], true)) {
                    self::ensureSidecarAss($t['filepath']) !== null ? $out['tracks']++ : $out['failed']++;
                }
                continue;
            }
            $hasEmbeddedText = true;
            // The same lookup streamSubtitle does for the track number the client sends.
            $trackNum = (is_array($t) && isset($t['track_number'])) ? $t['track_number'] : $pos;
            [, $trackIndex] = self::resolveTrack($ep, $trackNum);
            self::ensureTrack($file, $trackIndex, $trackNum) !== null ? $out['tracks']++ : $out['failed']++;
        }
        if ($hasEmbeddedText && !self::fontsReady($file)) {
            $out['fonts'] = count(self::ensureFonts($file));
        }
        return $out;
    }
}

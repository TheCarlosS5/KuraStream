<?php
require_once __DIR__ . '/../config.php';

class FfmpegScanner {
    public static function parseFrameRate(?string $value): float {
        if ($value === null) return 0.0;
        $value = trim($value);
        if ($value === '') return 0.0;

        if (!preg_match('/^([+]?(?:\d+(?:\.\d*)?|\.\d+))(?:\/([+]?(?:\d+(?:\.\d*)?|\.\d+)))?$/', $value, $matches)) {
            return 0.0;
        }

        $numerator = (float)$matches[1];
        $denominator = isset($matches[2]) ? (float)$matches[2] : 1.0;
        if ($numerator <= 0 || $denominator <= 0) return 0.0;

        $fps = $numerator / $denominator;
        if (!is_finite($fps) || $fps <= 0) return 0.0;

        $fps = round($fps, 3);
        return $fps > 0 ? $fps : 0.0;
    }

    /** 8 for yuv420p/nv12/rgb24..., 10 for yuv420p10le/p010le..., 12 for yuv444p12le (the digits after p/gray). */
    public static function bitDepthFromPixFmt(?string $pixFmt): int {
        $pixFmt = strtolower(trim((string)$pixFmt));
        if ($pixFmt === '') {
            return 8;
        }
        // Semi-planar high bit depth (p010le, p012le, p016le): the depth is written with a leading zero.
        if (preg_match('/^p0?(10|12|16)(?:le|be)?$/', $pixFmt, $m)) {
            return (int)$m[1];
        }
        if (preg_match('/(?:p|gray|gbrp|rgb|bgr|argb|rgba|bgra)(9|10|12|14|16)(?:le|be)?$/', $pixFmt, $m)) {
            return (int)$m[1];
        }
        return 8;
    }

    /** Bit depth of a video stream from ffprobe's fields (bits_per_raw_sample wins, then the pixel format). */
    public static function bitDepthOfStream(array $stream): int {
        $raw = (int)($stream['bits_per_raw_sample'] ?? 0);
        if ($raw >= 8 && $raw <= 16) {
            return $raw;
        }
        return self::bitDepthFromPixFmt($stream['pix_fmt'] ?? '');
    }

    /** Quick probe of just the first video stream's format: [pix_fmt, bit_depth] or null when it cannot be read. */
    public static function probeVideoFormat(string $filepath, int $timeoutSeconds = 10): ?array {
        $cmd = sprintf(
            '%s -v quiet -select_streams v:0 -show_entries stream=pix_fmt,bits_per_raw_sample -print_format json %s',
            self::ffprobeBin(),
            escapeshellarg($filepath)
        );
        $output = self::executeBoundedCommand($cmd, $timeoutSeconds, false);
        $data = $output ? json_decode($output, true) : null;
        $stream = $data['streams'][0] ?? null;
        if (!is_array($stream) || empty($stream['pix_fmt'])) {
            return null;
        }
        return ['pix_fmt' => (string)$stream['pix_fmt'], 'bit_depth' => self::bitDepthOfStream($stream)];
    }

    /**
     * The last video keyframe at or before $seconds (relative to the file start), or null when it cannot be found.
     * A stream-copy remux started with -ss begins at that keyframe, not at $seconds, and its output timestamps are
     * shifted to zero, so a player that assumed $seconds would run subtitles and progress early by the gap (often
     * several seconds with anime GOPs). Only packet headers are read: nothing is decoded.
     */
    public static function keyframeAtOrBefore(string $filepath, float $seconds, int $timeoutSeconds = 4): ?float {
        if ($seconds <= 0) {
            return 0.0;
        }
        // One ffprobe: packet headers around the target plus the container start time (usually 0, which the 20 s
        // window absorbs when it is not).
        $from = max(0.0, $seconds - 20);
        $to = $seconds + 0.05;
        $cmd = sprintf(
            '%s -v quiet -select_streams v:0 -show_entries packet=pts_time,flags:format=start_time -read_intervals %s -of csv=p=1 %s',
            self::ffprobeBin(),
            // Not escapeshellarg: on Windows it turns '%' into a space. Both ends are formatted numbers.
            sprintf('%.3F%%%.3F', $from, $to),
            escapeshellarg($filepath)
        );
        $output = self::executeBoundedCommand($cmd, $timeoutSeconds, false);
        if (!$output) {
            return null;
        }
        $base = 0.0;
        $keyframes = [];
        foreach (preg_split('/\R/', trim($output)) as $line) {
            $parts = explode(',', trim($line));
            if (($parts[0] ?? '') === 'format' && is_numeric($parts[1] ?? null)) {
                $base = (float)$parts[1];
            } elseif (($parts[0] ?? '') === 'packet' && is_numeric($parts[1] ?? null) && str_contains($parts[2] ?? '', 'K')) {
                $keyframes[] = (float)$parts[1];
            }
        }
        $best = null;
        foreach ($keyframes as $pts) {
            $relative = $pts - $base;
            if ($relative <= $seconds + 0.001 && ($best === null || $relative > $best)) {
                $best = $relative;
            }
        }
        return $best === null ? null : max(0.0, $best);
    }

    /**
     * @param bool $mergeStderr false for binary stdout (raw PCM, images): stderr text would corrupt it.
     */
    public static function executeBoundedCommand(string $cmd, int $timeoutSeconds = 15, bool $mergeStderr = true): ?string {
        if (!kuraMediaProcessingAllowed()) return null;
        $stdoutFile = tempnam(sys_get_temp_dir(), 'kura_ebc_');
        if ($stdoutFile === false) {
            return null;
        }

        $process = null;
        $pipes = [];

        try {
            $nullDev = (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
            $cmdWithRedirect = $mergeStderr ? $cmd . ' 2>&1' : $cmd;
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $stdoutFile, 'w'],
                2 => ['file', $nullDev, 'w'],
            ];

            $process = @proc_open($cmdWithRedirect, $descriptors, $pipes);
            if (!is_resource($process)) {
                return null;
            }

            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
                unset($pipes[0]);
            }

            $startTime = microtime(true);
            $timedOut = false;

            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }

                if ((microtime(true) - $startTime) > $timeoutSeconds) {
                    $timedOut = true;
                    self::terminateProcessTree((int)$status['pid'], $process);
                    error_log("[FfmpegScanner] Proceso excedió el tiempo límite ({$timeoutSeconds}s): {$cmd}");
                    break;
                }

                usleep(10000); // 10ms
            }

            if ($timedOut) {
                return null;
            }

            $output = @file_get_contents($stdoutFile);
            return $output !== false ? $output : '';
        } finally {
            if (!empty($pipes)) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        @fclose($pipe);
                    }
                }
            }
            if (is_resource($process)) {
                @proc_close($process);
            }
            if (is_string($stdoutFile) && file_exists($stdoutFile)) {
                @unlink($stdoutFile);
            }
        }
    }

    /** @internal Terminate an owned process and its child tree safely. */
    public static function terminateProcessTree(int $pid, $process = null): void {
        if (PHP_OS_FAMILY === 'Windows') {
            if ($pid > 1) {
                @exec('taskkill /F /T /PID ' . (int)$pid . ' 2>NUL');
            }
            if (is_resource($process)) {
                @proc_terminate($process, 9);
            }
            return;
        }

        // On Linux/Unix, find verified descendant PIDs without external dependencies (no pkill/procps)
        $descendants = self::getDescendantPidsLinux($pid);
        $toKill = array_reverse($descendants);
        $toKill[] = $pid;

        foreach ($toKill as $p) {
            if ($p <= 1) continue;
            if (function_exists('posix_kill')) {
                @posix_kill($p, 9);
            } else {
                @exec("kill -9 {$p} 2>/dev/null");
            }
        }

        if (is_resource($process)) {
            @proc_terminate($process, 9);
        }
    }

    private static function getDescendantPidsLinux(int $rootPid): array {
        if ($rootPid <= 1) {
            return [];
        }

        $descendants = [];
        $queue = [$rootPid];
        $visited = [];
        $foundViaChildren = false;

        while (!empty($queue)) {
            $current = array_shift($queue);
            $visited[$current] = true;
            $childrenFile = "/proc/{$current}/task/{$current}/children";
            if (is_file($childrenFile) && is_readable($childrenFile)) {
                $content = @file_get_contents($childrenFile);
                if ($content !== false && trim($content) !== '') {
                    $foundViaChildren = true;
                    foreach (preg_split('/\s+/', trim($content)) as $cpidStr) {
                        $cpid = (int)$cpidStr;
                        if ($cpid > 1 && !isset($visited[$cpid])) {
                            $descendants[] = $cpid;
                            $queue[] = $cpid;
                        }
                    }
                }
            }
        }

        if ($foundViaChildren) {
            return array_values(array_unique($descendants));
        }

        if (is_dir('/proc')) {
            $allParents = [];
            $entries = @scandir('/proc');
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if (!ctype_digit($entry)) continue;
                    $p = (int)$entry;
                    if ($p <= 1) continue;
                    $statusFile = "/proc/{$p}/status";
                    if (is_file($statusFile) && is_readable($statusFile)) {
                        $s = @file_get_contents($statusFile);
                        if ($s && preg_match('/^PPid:\s*(\d+)/m', $s, $m)) {
                            $ppid = (int)$m[1];
                            $allParents[$ppid][] = $p;
                        }
                    }
                }
            }
            $collect = function(int $parent) use (&$collect, &$allParents, &$descendants) {
                foreach ($allParents[$parent] ?? [] as $child) {
                    if (!in_array($child, $descendants, true)) {
                        $descendants[] = $child;
                        $collect($child);
                    }
                }
            };
            $collect($rootPid);
        }

        return array_values(array_unique($descendants));
    }

    public static function probeVideo(string $filepath, int $timeoutSeconds = 15): array {
        $cmd = sprintf(
            '%s -v quiet -print_format json -show_format -show_streams -show_chapters %s',
            self::ffprobeBin(),
            escapeshellarg($filepath)
        );

        $output = self::executeBoundedCommand($cmd, $timeoutSeconds);
        if (!$output) {
            throw new RuntimeException("FFprobe error: No se pudo leer el archivo multimedia o ffprobe fallo para: " . basename($filepath));
        }

        $data = json_decode($output, true);
        if (!is_array($data)) {
            throw new RuntimeException("FFprobe error: Respuesta JSON invalida para: " . basename($filepath));
        }

        $format = $data['format'] ?? [];
        $streams = $data['streams'] ?? [];

        $duration = (float)($format['duration'] ?? 0);
        $videoStreams = array_values(array_filter($streams, function($s) {
            if (($s['codec_type'] ?? '') !== 'video') return false;
            if (isset($s['disposition']['attached_pic']) && $s['disposition']['attached_pic'] == 1) return false;
            return true;
        }));
        
        if (empty($videoStreams)) {
            throw new RuntimeException("FFprobe error: No se encontro ningun flujo de video en: " . basename($filepath));
        }
        $videoStream = $videoStreams[0];
        
        $height = isset($videoStream['height']) ? (int)$videoStream['height'] : 0;
        $resolution = $height > 0 ? "{$height}p" : 'unknown';
        $videoCodec = (string)($videoStream['codec_name'] ?? 'unknown');
        $pixFmt = (string)($videoStream['pix_fmt'] ?? '');
        $bitDepth = self::bitDepthOfStream($videoStream);
        
        $fps = self::parseFrameRate((string)($videoStream['r_frame_rate'] ?? ''));
        
        $audioTracks = [];
        $subtitleTracks = [];
        $attachments = [];
        $audioIdx = 0;
        $subIdx = 0;

        $bitmapCodecs = ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle', 'xsub', 'pgssub'];

        foreach ($streams as $s) {
            $type = $s['codec_type'] ?? '';
            $tags = $s['tags'] ?? [];
            $lang = $tags['language'] ?? 'und';
            $title = $tags['title'] ?? ($lang !== 'und' ? strtoupper($lang) : "Pista " . ($type === 'audio' ? $audioIdx + 1 : $subIdx + 1));
            $isDefault = isset($s['disposition']['default']) && (int)$s['disposition']['default'] === 1;

            if ($type === 'audio') {
                $channels = isset($s['channels']) ? (int)$s['channels'] : 2;
                $channelLayout = $s['channel_layout'] ?? ($channels === 1 ? 'mono' : ($channels === 2 ? 'stereo' : "{$channels}ch"));
                $sampleRate = isset($s['sample_rate']) ? (int)$s['sample_rate'] : 44100;
                $bitRate = isset($s['bit_rate']) ? (int)$s['bit_rate'] : null;

                $audioTracks[] = [
                    'index' => $s['index'] ?? $audioIdx,
                    'track_number' => $audioIdx,
                    'codec' => $s['codec_name'] ?? 'unknown',
                    'language' => $lang,
                    'title' => $title,
                    'channels' => $channels,
                    'channel_layout' => $channelLayout,
                    'sample_rate' => $sampleRate,
                    'bit_rate' => $bitRate,
                    'disposition' => [
                        'default' => $isDefault
                    ]
                ];
                $audioIdx++;
            } else if ($type === 'subtitle') {
                $codecName = strtolower($s['codec_name'] ?? 'unknown');
                $isBitmap = in_array($codecName, $bitmapCodecs, true);

                $subtitleTracks[] = [
                    'index' => $s['index'] ?? $subIdx,
                    'track_number' => $subIdx,
                    'codec' => $codecName,
                    'language' => $lang,
                    'title' => $title,
                    'is_bitmap' => $isBitmap,
                    'disposition' => [
                        'default' => $isDefault
                    ]
                ];
                $subIdx++;
            } else if ($type === 'attachment') {
                $filename = $tags['filename'] ?? ($tags['FILENAME'] ?? '');
                if (!empty($filename)) {
                    $cleanFilename = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', basename($filename));
                    $attachments[] = [
                        'index' => $s['index'] ?? null,
                        'filename' => $cleanFilename,
                        'mimetype' => $tags['mimetype'] ?? ($tags['MIMETYPE'] ?? ''),
                        'codec' => $s['codec_name'] ?? ''
                    ];
                }
            }
        }

        // Parse chapters
        $rawChapters = $data['chapters'] ?? [];
        $chapters = [];
        foreach ($rawChapters as $c) {
            $cTags = $c['tags'] ?? [];
            $chapTitle = $cTags['title'] ?? ($cTags['TITLE'] ?? 'Chapter ' . (count($chapters) + 1));
            $startTime = round((float)($c['start_time'] ?? 0.0), 3);
            $endTime = round((float)($c['end_time'] ?? 0.0), 3);
            $chapters[] = [
                'title' => trim($chapTitle),
                'start' => $startTime,
                'start_time' => $startTime,
                'end' => $endTime,
                'end_time' => $endTime
            ];
        }

        return [
            'duration' => $duration,
            'resolution' => $resolution,
            'video_codec' => $videoCodec,
            'pix_fmt' => $pixFmt,
            'bit_depth' => $bitDepth,
            'fps' => $fps,
            'audio_tracks' => $audioTracks,
            'subtitle_tracks' => $subtitleTracks,
            'chapters' => $chapters,
            'attachments' => $attachments
        ];
    }

    /**
     * Dumps each font attachment to an explicit path (no chdir: concurrent requests share the process cwd).
     * @param bool|null $finished set to whether ffmpeg ran to the end (false on a timeout or when it could not start);
     *                            ffmpeg exits non-zero here ("no output file"), so only a kill counts as failure.
     */
    public static function extractFonts(string $videoPath, string $destDir, int $timeoutSeconds = 15, &$finished = null): array {
        $finished = false;
        if (!file_exists($videoPath) || !is_file($videoPath)) return [];
        if (!is_dir($destDir)) @mkdir($destDir, 0755, true);

        $probeCmd = sprintf(
            '%s -v quiet -print_format json -show_streams -select_streams t %s',
            self::ffprobeBin(),
            escapeshellarg($videoPath)
        );
        $output = self::executeBoundedCommand($probeCmd, $timeoutSeconds, false); // stderr would corrupt the JSON
        if ($output === null) return [];
        $finished = true;   // probed fine; a file without attachments is a finished extraction

        $data = json_decode($output, true);
        $streams = $data['streams'] ?? [];
        if (!is_array($streams) || empty($streams)) return [];

        $fontMimes = [
            'font/ttf',
            'font/otf',
            'application/x-truetype-font',
            'application/vnd.ms-opentype',
            'application/font-sfnt',
        ];
        $fontExts = ['ttf', 'otf', 'woff', 'woff2'];

        $absDestDir = realpath($destDir) ?: $destDir;
        $dumpArgs = [];
        $candidates = [];

        foreach ($streams as $s) {
            $streamIdx = $s['index'] ?? null;
            if ($streamIdx === null) continue;

            $tags = $s['tags'] ?? [];
            $filename = (string)($tags['filename'] ?? ($tags['FILENAME'] ?? ''));
            $mimetype = strtolower(trim((string)($tags['mimetype'] ?? ($tags['MIMETYPE'] ?? ''))));
            $mimeBase = explode(';', $mimetype)[0];
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

            $isFont = in_array($mimeBase, $fontMimes, true) || in_array($ext, $fontExts, true);
            if (!$isFont) continue;

            $safeName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', basename($filename));
            if ($safeName === '' || str_replace('.', '', $safeName) === '') {
                $safeName = "font_{$streamIdx}.ttf";
            }

            $destPath = rtrim($absDestDir, '/\\') . '/' . $safeName;
            $dumpArgs[] = sprintf('-dump_attachment:%d %s', (int)$streamIdx, escapeshellarg($destPath));
            $candidates[] = [
                'name' => $safeName,
                'path' => $destPath,
            ];
        }

        if (empty($dumpArgs)) return [];

        $cmd = sprintf(
            '%s -nostdin -y -v error %s -i %s',
            self::ffmpegBin(),
            implode(' ', $dumpArgs),
            escapeshellarg($videoPath)
        );
        $finished = self::executeBoundedCommand($cmd, $timeoutSeconds) !== null;

        $extracted = [];
        foreach ($candidates as $c) {
            if (file_exists($c['path']) && filesize($c['path']) > 0) {
                $extracted[] = $c['name'];
            }
        }
        return array_values(array_unique($extracted));
    }

    public static function extractThumbnail(string $videoPath, string $destThumbPath, float $seekSeconds = 120, int $timeoutSeconds = 15): bool {
        if (file_exists($destThumbPath) && filesize($destThumbPath) > 0) return true;
        $dir = dirname($destThumbPath);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);

        // thumbnail=120 picks the most representative of ~5 s of frames, so a title card or a
        // fade to white/black at the seek point no longer becomes the episode's image. Scaling
        // first keeps that buffer small and the JPEG light (cards never show it above ~400px).
        $cmd = sprintf(
            '%s -y -ss %f -i %s -vf "scale=640:-2,thumbnail=120" -frames:v 1 -q:v 3 %s',
            self::ffmpegBin(),
            $seekSeconds,
            escapeshellarg($videoPath),
            escapeshellarg($destThumbPath)
        );
        self::executeBoundedCommand($cmd, $timeoutSeconds);
        return file_exists($destThumbPath) && filesize($destThumbPath) > 0;
    }

    /**
     * The ffmpeg / ffprobe to put at the start of a shell command, quoted. It honours FFMPEG_PATH / FFPROBE_PATH and
     * the lookup the scanner already does (PHP-FPM runs with a short PATH, so a bare "ffmpeg" can fail there while the
     * configured path works), and falls back to the bare name so nothing changes where it already worked.
     */
    public static function ffmpegBin(): string {
        // Cached per PATH: the lookup forks a shell, and the answer only changes if PATH does
        return self::$binCache['ffmpeg|' . getenv('PATH')] ??= escapeshellarg(self::getFfmpegPath() ?? 'ffmpeg');
    }

    public static function ffprobeBin(): string {
        return self::$binCache['ffprobe|' . getenv('PATH')] ??= escapeshellarg(self::getFfprobePath() ?? 'ffprobe');
    }

    /** @var array<string,string> */
    private static array $binCache = [];

    public static function getFfmpegPath(): ?string {
        if (!kuraMediaProcessingAllowed()) return null;
        if (defined('FFMPEG_PATH') && FFMPEG_PATH !== '') {
            return FFMPEG_PATH;
        }
        $cmd = DIRECTORY_SEPARATOR === '\\' ? 'where.exe ffmpeg 2>NUL' : 'which ffmpeg 2>/dev/null';
        $out = @shell_exec($cmd);
        if ($out) {
            $lines = array_filter(array_map('trim', explode("\n", $out)));
            if (!empty($lines)) {
                return reset($lines);
            }
        }
        $test = @shell_exec('ffmpeg -version 2>&1');
        if ($test && str_contains($test, 'ffmpeg version')) {
            return 'ffmpeg';
        }
        return null;
    }

    public static function getFfprobePath(): ?string {
        if (!kuraMediaProcessingAllowed()) return null;
        if (defined('FFPROBE_PATH') && FFPROBE_PATH !== '') {
            return FFPROBE_PATH;
        }
        $cmd = DIRECTORY_SEPARATOR === '\\' ? 'where.exe ffprobe 2>NUL' : 'which ffprobe 2>/dev/null';
        $out = @shell_exec($cmd);
        if ($out) {
            $lines = array_filter(array_map('trim', explode("\n", $out)));
            if (!empty($lines)) {
                return reset($lines);
            }
        }
        $test = @shell_exec('ffprobe -version 2>&1');
        if ($test && str_contains($test, 'ffprobe version')) {
            return 'ffprobe';
        }
        return null;
    }
}

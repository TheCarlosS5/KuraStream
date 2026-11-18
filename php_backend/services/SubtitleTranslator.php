<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/FfmpegScanner.php';

class SubtitleTranslator {
    /** Supported video container extensions */
    public const VIDEO_EXTENSIONS = ['mkv', 'mp4', 'avi', 'm4v', 'webm', 'ts', 'mov'];

    /** Supported subtitle sidecar extensions */
    public const SIDECAR_EXTENSIONS = ['srt', 'vtt', 'ass', 'ssa'];

    /** Bitmap subtitle codecs that cannot be directly extracted as text */
    public const BITMAP_CODECS = [
        'hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle', 'xsub', 'pgssub', 'dvdsub'
    ];

    /** Known Spanish language codes and variants */
    public const SPANISH_CODES = [
        'es', 'spa', 'esl', 'esp', 'es-419', 'es-es', 'es-mx', 'es-ar',
        'es-co', 'es-cl', 'es-pe', 'es-ve', 'es-la', 'es-us', 'spa-es', 'spa-lat'
    ];

    /** Known English language codes */
    public const ENGLISH_CODES = [
        'en', 'eng', 'en-us', 'en-gb', 'en-ca', 'en-au', 'en-nz'
    ];

    /**
     * Check if a language tag represents an English code.
     */
    public static function isEnglishLanguageCode(?string $lang): bool {
        $clean = strtolower(trim((string)$lang));
        if ($clean === '' || $clean === 'und') {
            return false;
        }
        if (in_array($clean, self::ENGLISH_CODES, true)) {
            return true;
        }
        return str_starts_with($clean, 'en-') || str_starts_with($clean, 'en_')
            || str_starts_with($clean, 'eng-') || str_starts_with($clean, 'eng_');
    }

    /**
     * Check if a language tag represents a Spanish code.
     */
    public static function isSpanishLanguageCode(?string $lang): bool {
        $clean = strtolower(trim((string)$lang));
        if ($clean === '' || $clean === 'und') {
            return false;
        }
        if (in_array($clean, self::SPANISH_CODES, true)) {
            return true;
        }
        return str_starts_with($clean, 'es-') || str_starts_with($clean, 'es_')
            || str_starts_with($clean, 'spa-') || str_starts_with($clean, 'spa_');
    }

    /**
     * Determine if a given language tag or title string represents Spanish.
     * Explicit English codes never match Spanish, and titles match only on whole-word terms.
     */
    public static function isSpanishLanguage(?string $lang, ?string $title = ''): bool {
        $cleanLang = strtolower(trim((string)$lang));
        $cleanTitle = strtolower(trim((string)$title));

        // Explicit English tag takes precedence and is NEVER Spanish
        if (self::isEnglishLanguageCode($cleanLang)) {
            return false;
        }

        // Direct Spanish code match
        if (self::isSpanishLanguageCode($cleanLang)) {
            return true;
        }

        // Title match strictly on whole-word Spanish terms
        if ($cleanTitle !== '') {
            if (preg_match('/\b(?:spanish|español|espanol|castellano|latino)\b/iu', $cleanTitle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a given language tag or title string represents English.
     * Explicit Spanish codes never match English, and titles match only on whole-word terms.
     */
    public static function isEnglishLanguage(?string $lang, ?string $title = ''): bool {
        $cleanLang = strtolower(trim((string)$lang));
        $cleanTitle = strtolower(trim((string)$title));

        // Explicit Spanish tag takes precedence and is NEVER English
        if (self::isSpanishLanguageCode($cleanLang)) {
            return false;
        }

        // Direct English code match
        if (self::isEnglishLanguageCode($cleanLang)) {
            return true;
        }

        // Title match strictly on whole-word English terms
        if ($cleanTitle !== '') {
            if (preg_match('/\b(?:english|eng)\b/iu', $cleanTitle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Expected standard output sidecar path for a given video file.
     */
    public static function targetSidecarPath(string $videoPath): string {
        $dir = dirname($videoPath);
        $base = pathinfo($videoPath, PATHINFO_FILENAME);
        return $dir . DIRECTORY_SEPARATOR . $base . '.spa.srt';
    }

    /**
     * Check whether an external Spanish sidecar file exists for a given video file.
     */
    public static function hasSpanishSidecar(string $videoPath): bool {
        $videoDir = dirname($videoPath);
        $videoBase = pathinfo($videoPath, PATHINFO_FILENAME);

        if (!is_dir($videoDir) || !is_readable($videoDir)) {
            return false;
        }

        $files = @scandir($videoDir) ?: [];
        foreach ($files as $f) {
            if ($f === '.' || $f === '..') continue;
            $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
            if (!in_array($ext, self::SIDECAR_EXTENSIONS, true)) continue;

            $fileBase = pathinfo($f, PATHINFO_FILENAME);
            // Must be associated with this video (exact match or separated by whitespace/dot/dash/underscore)
            if ($fileBase !== $videoBase
                && !preg_match('/^' . preg_quote($videoBase, '/') . '[\s\._\-]/i', $fileBase)) {
                continue;
            }

            $suffix = substr($fileBase, strlen($videoBase));

            // Direct check for canonical Spanish extensions (.spa, .es)
            if (strcasecmp($suffix, '.spa') === 0 || strcasecmp($suffix, '.es') === 0) {
                $sidecarPath = $videoDir . DIRECTORY_SEPARATOR . $f;
                if (is_file($sidecarPath) && filesize($sidecarPath) > 0) {
                    return true;
                }
            }

            // Match language token in suffix: e.g. .spa.forced, .es-419.default, _spanish
            $tokens = preg_split('/[\._\-\s]+/u', $suffix, -1, PREG_SPLIT_NO_EMPTY);
            if (!empty($tokens)) {
                $firstToken = strtolower($tokens[0]);
                // If first token is explicitly English, this sidecar is English, NOT Spanish
                if (self::isEnglishLanguageCode($firstToken) || $firstToken === 'english' || $firstToken === 'eng') {
                    continue;
                }
                if (self::isSpanishLanguageCode($firstToken)
                    || in_array($firstToken, ['spanish', 'español', 'espanol', 'castellano', 'latino'], true)) {
                    $sidecarPath = $videoDir . DIRECTORY_SEPARATOR . $f;
                    if (is_file($sidecarPath) && filesize($sidecarPath) > 0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Check whether a video has existing Spanish subtitles (embedded in container or external sidecar).
     *
     * @throws RuntimeException If probe is not provided and container cannot be probed.
     */
    public static function hasSpanishSubtitles(string $videoPath, ?array $probe = null): bool {
        // 1. Check external sidecar files matching video basename in same directory
        if (self::hasSpanishSidecar($videoPath)) {
            return true;
        }

        // 2. Check embedded container subtitle tracks
        if (!is_file($videoPath)) {
            return false;
        }

        $probeData = $probe ?? FfmpegScanner::probeVideo($videoPath);
        $subTracks = $probeData['subtitle_tracks'] ?? [];
        foreach ($subTracks as $st) {
            $lang = $st['language'] ?? 'und';
            $title = $st['title'] ?? '';
            if (self::isSpanishLanguage($lang, $title)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find an available English subtitle track (embedded or external textual sidecar).
     * Prioritizes usable textual subtitles (SRT, ASS, VTT) over bitmap formats (PGS, VobSub).
     * Returns track metadata or null if no English subtitle exists.
     */
    public static function findEnglishSubtitleTrack(string $videoPath, ?array $probe = null): ?array {
        $videoDir = dirname($videoPath);
        $videoBase = pathinfo($videoPath, PATHINFO_FILENAME);

        $textTracks = [];
        $bitmapTracks = [];

        // 1. Check embedded tracks
        if (is_file($videoPath)) {
            $probeData = $probe ?? FfmpegScanner::probeVideo($videoPath);
            $subTracks = $probeData['subtitle_tracks'] ?? [];
            foreach ($subTracks as $st) {
                $lang = $st['language'] ?? 'und';
                $title = $st['title'] ?? '';
                if (self::isEnglishLanguage($lang, $title)) {
                    $codec = strtolower((string)($st['codec'] ?? 'unknown'));
                    $isBitmap = !empty($st['is_bitmap']) || in_array($codec, self::BITMAP_CODECS, true);
                    $trackInfo = [
                        'source' => 'embedded',
                        'track_number' => (int)($st['track_number'] ?? 0),
                        'index' => $st['index'] ?? null,
                        'codec' => $codec,
                        'is_bitmap' => $isBitmap,
                        'language' => $lang,
                        'title' => $title,
                        'filepath' => $videoPath,
                    ];
                    if ($isBitmap) {
                        $bitmapTracks[] = $trackInfo;
                    } else {
                        $textTracks[] = $trackInfo;
                    }
                }
            }
        }

        // 2. Check external English sidecars (all sidecars are text formats)
        if (is_dir($videoDir) && is_readable($videoDir)) {
            $files = @scandir($videoDir) ?: [];
            foreach ($files as $f) {
                if ($f === '.' || $f === '..') continue;
                $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                if (!in_array($ext, self::SIDECAR_EXTENSIONS, true)) continue;

                $fileBase = pathinfo($f, PATHINFO_FILENAME);
                if ($fileBase !== $videoBase
                    && !preg_match('/^' . preg_quote($videoBase, '/') . '[\s\._\-]/i', $fileBase)) {
                    continue;
                }

                $suffix = substr($fileBase, strlen($videoBase));
                $tokens = preg_split('/[\._\-\s]+/u', $suffix, -1, PREG_SPLIT_NO_EMPTY);
                if (empty($tokens)) continue;

                $firstToken = strtolower($tokens[0]);
                if (self::isEnglishLanguageCode($firstToken) || $firstToken === 'english' || $firstToken === 'eng') {
                    $sidecarPath = $videoDir . DIRECTORY_SEPARATOR . $f;
                    if (is_file($sidecarPath) && filesize($sidecarPath) > 0) {
                        $textTracks[] = [
                            'source' => 'external',
                            'track_number' => 0,
                            'index' => 'ext_en',
                            'codec' => $ext,
                            'is_bitmap' => false,
                            'language' => 'en',
                            'title' => 'External English',
                            'filepath' => $sidecarPath,
                        ];
                    }
                }
            }
        }

        // Prioritize usable text tracks
        if (!empty($textTracks)) {
            return $textTracks[0];
        }

        // If no usable text track, return bitmap track if available
        if (!empty($bitmapTracks)) {
            return $bitmapTracks[0];
        }

        return null;
    }

    /**
     * Inspect a video file and evaluate translation eligibility.
     */
    public static function scanFile(string $videoPath, ?array $probe = null): array {
        $realPath = realpath($videoPath) ?: $videoPath;
        $targetFile = self::targetSidecarPath($realPath);

        if (!is_file($realPath)) {
            return [
                'filepath' => $realPath,
                'status' => 'error',
                'reason' => 'File not found: ' . basename($realPath),
                'target_file' => $targetFile,
                'english_track' => null,
            ];
        }

        // 1. Known external Spanish sidecars skip safely before probing
        if (self::hasSpanishSidecar($realPath)) {
            return [
                'filepath' => $realPath,
                'status' => 'skip_has_spanish',
                'reason' => 'Spanish subtitles already exist (external sidecar)',
                'target_file' => $targetFile,
                'english_track' => null,
            ];
        }

        // 2. Probe video container once to inspect embedded subtitles (fail-closed if probe fails)
        $probeData = $probe;
        if ($probeData === null) {
            try {
                $probeData = FfmpegScanner::probeVideo($realPath);
            } catch (Throwable $e) {
                return [
                    'filepath' => $realPath,
                    'status' => 'error',
                    'reason' => 'Failed to probe video subtitles: ' . $e->getMessage(),
                    'target_file' => $targetFile,
                    'english_track' => null,
                ];
            }
        }

        // 3. Check if Spanish is embedded in container
        if (self::hasSpanishSubtitles($realPath, $probeData)) {
            return [
                'filepath' => $realPath,
                'status' => 'skip_has_spanish',
                'reason' => 'Spanish subtitles already exist (embedded in container)',
                'target_file' => $targetFile,
                'english_track' => null,
            ];
        }

        // 4. Check for English subtitles using verified probe metadata
        $engTrack = self::findEnglishSubtitleTrack($realPath, $probeData);
        if ($engTrack === null) {
            return [
                'filepath' => $realPath,
                'status' => 'skip_no_english',
                'reason' => 'No English subtitles found (absent or undetermined)',
                'target_file' => $targetFile,
                'english_track' => null,
            ];
        }

        // 5. Check for bitmap formats (PGS, VobSub) -> report OCR not implemented
        if (!empty($engTrack['is_bitmap'])) {
            return [
                'filepath' => $realPath,
                'status' => 'skip_bitmap_only',
                'reason' => sprintf('OCR not implemented for bitmap subtitles (%s)', $engTrack['codec']),
                'target_file' => $targetFile,
                'english_track' => $engTrack,
            ];
        }

        return [
            'filepath' => $realPath,
            'status' => 'ready_for_translation',
            'reason' => sprintf('Eligible: English track (%s, codec: %s)', $engTrack['source'], $engTrack['codec']),
            'target_file' => $targetFile,
            'english_track' => $engTrack,
        ];
    }

    /**
     * Extract English subtitle track to SubRip (.srt) format using ffmpeg.
     */
    public static function extractEnglishToSrt(string $videoPath, array $englishTrack, int $timeoutSeconds = 30): string {
        $source = $englishTrack['source'] ?? 'embedded';

        if ($source === 'external') {
            $sidecarPath = $englishTrack['filepath'] ?? '';
            $ext = strtolower(pathinfo($sidecarPath, PATHINFO_EXTENSION));
            if ($ext === 'srt') {
                $content = @file_get_contents($sidecarPath);
                if ($content !== false && trim($content) !== '') {
                    return $content;
                }
            }

            // Convert external ASS/VTT to SRT via ffmpeg
            $cmd = sprintf(
                '%s -nostdin -y -v error -i %s -c:s srt -f srt -',
                FfmpegScanner::ffmpegBin(),
                escapeshellarg($sidecarPath)
            );
            $output = FfmpegScanner::executeBoundedCommand($cmd, $timeoutSeconds);
            if ($output === null || trim($output) === '') {
                throw new RuntimeException("Failed to convert external subtitle to SRT: {$sidecarPath}");
            }
            return $output;
        }

        // Embedded track extraction
        $trackNum = (int)($englishTrack['track_number'] ?? 0);
        $cmd = sprintf(
            '%s -nostdin -y -v error -i %s -map 0:s:%d -c:s srt -f srt -',
            FfmpegScanner::ffmpegBin(),
            escapeshellarg($videoPath),
            $trackNum
        );

        $output = FfmpegScanner::executeBoundedCommand($cmd, $timeoutSeconds);
        if ($output === null || trim($output) === '') {
            throw new RuntimeException("Failed to extract embedded subtitle track #{$trackNum} from: " . basename($videoPath));
        }

        return $output;
    }

    /**
     * Parse raw SRT content into an array of structured cue objects.
     * Validates timing line structure.
     */
    public static function parseSrt(string $srtContent): array {
        // Strip UTF-8 BOM if present
        $srtContent = preg_replace('/^\xEF\xBB\xBF/', '', $srtContent);
        // Normalize CRLF to LF
        $srtContent = str_replace(["\r\n", "\r"], "\n", $srtContent);
        $blocks = preg_split('/\n\s*\n/', trim($srtContent));

        $cues = [];
        $seq = 1;

        foreach ($blocks as $block) {
            $lines = explode("\n", trim($block));
            if (count($lines) < 2) continue;

            $index = trim($lines[0]);
            $timecode = trim($lines[1]);
            $dialogueLines = array_slice($lines, 2);

            // If line 0 is the timecode line (some malformed SRTs omit index number)
            if (str_contains($index, '-->') && !str_contains($timecode, '-->')) {
                $dialogueLines = array_slice($lines, 1);
                $timecode = $index;
                $index = (string)$seq;
            }

            // Validate standard SRT timecode pattern (00:00:00,000 --> 00:00:00,000)
            if (!preg_match('/^\d{2}:\d{2}:\d{2}[,\.]\d{3}\s*-->\s*\d{2}:\d{2}:\d{2}[,\.]\d{3}/', $timecode)) {
                continue;
            }

            $cues[] = [
                'index' => $index,
                'timecode' => $timecode,
                'lines' => $dialogueLines,
            ];
            $seq++;
        }

        return $cues;
    }

    /**
     * Rebuild an array of structured cues into raw SRT text.
     */
    public static function buildSrt(array $cues): string {
        $blocks = [];
        foreach ($cues as $c) {
            $lines = !empty($c['lines']) ? implode("\n", $c['lines']) : '';
            $blocks[] = $c['index'] . "\n" . $c['timecode'] . "\n" . $lines;
        }
        return implode("\n\n", $blocks) . "\n";
    }

    /**
     * Protect HTML tags and ASS formatting escapes with replacement placeholders.
     */
    public static function protectMarkup(string $text, array &$tags): string {
        return preg_replace_callback('/<[^>]+>|\{[^}]+\}/u', function ($m) use (&$tags) {
            $key = '{{KURA_TAG_' . count($tags) . '}}';
            $tags[$key] = $m[0];
            return $key;
        }, $text);
    }

    /**
     * Restore HTML tags and ASS formatting escapes from replacement placeholders.
     * Fails closed if any placeholder is corrupted or missing.
     */
    public static function restoreMarkup(string $translatedText, array $tags): string {
        foreach ($tags as $key => $tag) {
            if (!str_contains($translatedText, $key)) {
                throw new RuntimeException("Translation dropped or mangled markup placeholder: {$tag}");
            }
            $translatedText = str_replace($key, $tag, $translatedText);
        }
        return $translatedText;
    }

    /**
     * Validate that the translation endpoint URL is local-only (loopback),
     * has no userinfo or query parameters, and uses http/https scheme.
     */
    public static function validateLocalUrl(string $url): string {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException("Invalid translation URL format");
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException("Invalid translation URL scheme: only http and https are supported");
        }

        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new InvalidArgumentException("Translation URL must not contain credentials or userinfo");
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException("Translation URL must not contain query parameters or fragments");
        }

        $host = strtolower($parts['host']);
        $cleanHost = trim($host, '[]');

        $isLocal = ($cleanHost === 'localhost' || $cleanHost === '127.0.0.1' || $cleanHost === '::1');
        if (!$isLocal) {
            throw new InvalidArgumentException("Translation URL must be a local loopback endpoint (localhost, 127.0.0.1, or ::1). External endpoints are forbidden.");
        }

        return $url;
    }

    /**
     * Validate translation response array items for type, UTF-8 validity, non-empty dialogue,
     * and absence of injected cue delimiters/timestamps.
     */
    public static function validateTranslations(array $results, array $expectedInputs): array {
        if (count($results) !== count($expectedInputs)) {
            throw new RuntimeException(sprintf(
                "LibreTranslate output count mismatch: expected %d, got %d",
                count($expectedInputs),
                count($results)
            ));
        }

        foreach ($results as $i => $item) {
            if (!is_string($item)) {
                throw new RuntimeException("Translation item #{$i} is not a string (type: " . gettype($item) . ")");
            }

            if (!mb_check_encoding($item, 'UTF-8')) {
                throw new RuntimeException("Translation item #{$i} contains invalid UTF-8 byte sequences");
            }

            $trimmed = trim($item);
            $expectedTrimmed = trim($expectedInputs[$i]);
            if ($trimmed === '' && $expectedTrimmed !== '') {
                throw new RuntimeException("Translation item #{$i} returned empty dialogue for non-empty input");
            }

            // Reject injected cue timecode delimiter
            if (str_contains($item, '-->')) {
                throw new RuntimeException("Translation item #{$i} contains forbidden cue timecode delimiter ('-->')");
            }

            // Reject injected SRT cue blocks
            if (preg_match('/(?:\r?\n){2,}\d+(?:\r?\n)/', $item)) {
                throw new RuntimeException("Translation item #{$i} contains injected SRT block structure");
            }
        }

        return $results;
    }

    /**
     * Send a batch of dialogue strings to LibreTranslate `/translate` endpoint.
     * Sanitizes errors to never leak secrets, URLs, or provider error bodies.
     */
    public static function translateBatch(
        array $texts,
        string $apiUrl,
        ?string $apiKey = null,
        int $timeout = 30,
        ?callable $transport = null
    ): array {
        if (empty($texts)) {
            return [];
        }

        self::validateLocalUrl($apiUrl);

        if ($transport !== null) {
            $rawResults = $transport($texts, $apiUrl, $apiKey, $timeout);
            if (!is_array($rawResults)) {
                throw new RuntimeException("Custom transport returned non-array result");
            }
            return self::validateTranslations($rawResults, $texts);
        }

        $payload = [
            'q' => $texts,
            'source' => 'en',
            'target' => 'es',
            'format' => 'text',
        ];
        if (!empty($apiKey)) {
            $payload['api_key'] = $apiKey;
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'timeout' => $timeout,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
            ]
        ]);

        $raw = @file_get_contents($apiUrl, false, $ctx);
        if ($raw === false) {
            throw new RuntimeException("LibreTranslate request failed or timed out");
        }

        $httpCode = 0;
        if (!empty($http_response_header) && preg_match('#HTTP/\S+\s+(\d{3})#', $http_response_header[0], $hm)) {
            $httpCode = (int)$hm[1];
        }

        // Never echo $raw or $apiUrl in exception messages to avoid leaking keys or provider bodies
        if ($httpCode !== 200) {
            throw new RuntimeException("LibreTranslate request failed with HTTP status code {$httpCode}");
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("LibreTranslate returned invalid non-JSON response");
        }

        if (isset($data['error'])) {
            throw new RuntimeException("LibreTranslate service reported an error");
        }

        $results = $data['translatedText'] ?? null;
        if (!is_array($results) && is_string($results) && count($texts) === 1) {
            $results = [$results];
        }

        if (!is_array($results)) {
            throw new RuntimeException("LibreTranslate response missing translatedText array");
        }

        return self::validateTranslations($results, $texts);
    }

    /**
     * Translates entire parsed SRT content in bounded batches, preserving cue numbers,
     * timestamps, line structure, and markup tags.
     * Fails closed on empty or malformed cues.
     */
    public static function translateSrtContent(
        string $srtContent,
        string $apiUrl,
        ?string $apiKey = null,
        int $batchSize = 50,
        int $timeout = 30,
        ?callable $transport = null
    ): string {
        $cues = self::parseSrt($srtContent);
        if (empty($cues)) {
            throw new RuntimeException("Cannot translate empty or malformed subtitles (no valid cues parsed)");
        }

        $flatItems = [];
        $flatIndices = [];

        foreach ($cues as $cIdx => $c) {
            foreach ($c['lines'] as $lIdx => $line) {
                $trimmed = trim($line);
                // Skip empty lines or pure music notes
                if ($trimmed === '' || preg_match('/^[\s♪♫♬♩#]+$/u', $trimmed)) {
                    continue;
                }

                $tags = [];
                $cleanText = self::protectMarkup($line, $tags);

                $flatIndices[] = [$cIdx, $lIdx, $tags];
                $flatItems[] = $cleanText;
            }
        }

        if (!empty($flatItems)) {
            $translatedFlat = [];
            $batches = array_chunk($flatItems, max(1, min(200, $batchSize)));

            foreach ($batches as $batch) {
                $translatedBatch = self::translateBatch($batch, $apiUrl, $apiKey, $timeout, $transport);
                foreach ($translatedBatch as $item) {
                    $translatedFlat[] = $item;
                }
            }

            if (count($translatedFlat) !== count($flatItems)) {
                throw new RuntimeException("Translation count mismatch during SRT processing");
            }

            // Restore translated lines into cues
            foreach ($flatIndices as $pos => $meta) {
                [$cIdx, $lIdx, $tags] = $meta;
                $translatedLine = self::restoreMarkup($translatedFlat[$pos], $tags);
                $cues[$cIdx]['lines'][$lIdx] = $translatedLine;
            }
        }

        return self::buildSrt($cues);
    }

    /**
     * Process a video file for translation:
     * - In dry-run mode ($apply = false): inspects media and returns the plan.
     * - In apply mode ($apply = true): translates and atomically writes <videoBase>.spa.srt without replacement under exclusive lock.
     */
    public static function processVideo(
        string $videoPath,
        bool $apply = false,
        ?string $apiUrl = null,
        ?string $apiKey = null,
        ?callable $transport = null,
        int $batchSize = 50,
        int $timeout = 30
    ): array {
        $scan = self::scanFile($videoPath);
        if ($scan['status'] !== 'ready_for_translation') {
            return $scan;
        }

        $targetFile = $scan['target_file'];

        if (!$apply) {
            return [
                'filepath' => $videoPath,
                'status' => 'planned',
                'action' => 'would_translate',
                'reason' => $scan['reason'],
                'target_file' => $targetFile,
                'english_track' => $scan['english_track'],
            ];
        }

        // Apply mode requires local translation URL
        $url = $apiUrl ?: (getenv('SUBTITLE_TRANSLATE_URL') ?: null);
        if (empty($url)) {
            throw new RuntimeException("Translation endpoint not configured. Set SUBTITLE_TRANSLATE_URL environment variable.");
        }
        self::validateLocalUrl($url);
        $key = $apiKey ?: (getenv('SUBTITLE_TRANSLATE_KEY') ?: (getenv('LIBRETRANSLATE_API_KEY') ?: null));

        // Atomic lock to prevent concurrent translation races across processes
        $lockFile = $targetFile . '.lock';
        $lockFp = @fopen($lockFile, 'c+');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp) fclose($lockFp);
            return [
                'filepath' => $videoPath,
                'status' => 'skip_locked',
                'reason' => 'Another process is currently translating this file',
                'target_file' => $targetFile,
                'english_track' => $scan['english_track'],
            ];
        }

        try {
            // Re-check under lock: verify target or external sidecar was not created in the interim
            if (file_exists($targetFile) || self::hasSpanishSidecar($videoPath)) {
                return [
                    'filepath' => $videoPath,
                    'status' => 'skip_has_spanish',
                    'reason' => 'Spanish subtitles already exist (detected under lock)',
                    'target_file' => $targetFile,
                    'english_track' => $scan['english_track'],
                ];
            }

            // Re-probe under lock to verify container state (fail closed if probe fails)
            try {
                $lockProbe = FfmpegScanner::probeVideo($videoPath);
            } catch (Throwable $e) {
                return [
                    'filepath' => $videoPath,
                    'status' => 'error',
                    'reason' => 'Failed to probe video subtitles under lock: ' . $e->getMessage(),
                    'target_file' => $targetFile,
                    'english_track' => $scan['english_track'],
                ];
            }

            if (self::hasSpanishSubtitles($videoPath, $lockProbe)) {
                return [
                    'filepath' => $videoPath,
                    'status' => 'skip_has_spanish',
                    'reason' => 'Spanish subtitles already exist (detected under lock)',
                    'target_file' => $targetFile,
                    'english_track' => $scan['english_track'],
                ];
            }

            // 1. Extract English subtitles to SRT
            $rawSrt = self::extractEnglishToSrt($videoPath, $scan['english_track'], $timeout);

            // 2. Translate dialogue (fail closed on malformed cues or response issues)
            $translatedSrt = self::translateSrtContent($rawSrt, $url, $key, $batchSize, $timeout, $transport);

            // 3. Re-check all Spanish before atomic publish
            if (file_exists($targetFile) || self::hasSpanishSidecar($videoPath)) {
                return [
                    'filepath' => $videoPath,
                    'status' => 'skip_has_spanish',
                    'reason' => 'Spanish subtitles already exist (detected before publish)',
                    'target_file' => $targetFile,
                    'english_track' => $scan['english_track'],
                ];
            }

            // Re-probe before publish to verify container state (fail closed if probe fails)
            try {
                $publishProbe = FfmpegScanner::probeVideo($videoPath);
            } catch (Throwable $e) {
                return [
                    'filepath' => $videoPath,
                    'status' => 'error',
                    'reason' => 'Failed to probe video subtitles before publish: ' . $e->getMessage(),
                    'target_file' => $targetFile,
                    'english_track' => $scan['english_track'],
                ];
            }

            if (self::hasSpanishSubtitles($videoPath, $publishProbe)) {
                return [
                    'filepath' => $videoPath,
                    'status' => 'skip_has_spanish',
                    'reason' => 'Spanish subtitles already exist (detected before publish)',
                    'target_file' => $targetFile,
                    'english_track' => $scan['english_track'],
                ];
            }

            // Complete the file privately, then publish without replacing any existing entry.
            $temporary = dirname($targetFile) . DIRECTORY_SEPARATOR . '.' . basename($targetFile)
                . '.' . bin2hex(random_bytes(8)) . '.part';
            try {
                $bytes = @file_put_contents($temporary, $translatedSrt, LOCK_EX);
                if ($bytes !== strlen($translatedSrt)) {
                    throw new RuntimeException('Failed to write complete translated subtitles');
                }
                // A hard link publishes the completed inode atomically and fails if target exists.
                if (!@link($temporary, $targetFile)) {
                    if (file_exists($targetFile) || is_link($targetFile)) {
                        return [
                            'filepath' => $videoPath,
                            'status' => 'skip_has_spanish',
                            'reason' => 'Preserved concurrently created Spanish subtitles',
                            'target_file' => $targetFile,
                            'english_track' => $scan['english_track'],
                        ];
                    }
                    throw new RuntimeException('Filesystem does not support atomic subtitle publication');
                }
            } finally {
                @unlink($temporary);
            }

            return [
                'filepath' => $videoPath,
                'status' => 'applied',
                'action' => 'translated',
                'reason' => 'Successfully translated English subtitles to Spanish',
                'target_file' => $targetFile,
                'bytes' => strlen($translatedSrt),
                'english_track' => $scan['english_track'],
            ];
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            // Persistent .lock file is preserved to avoid old-inode/new-inode race across processes
        }
    }
}

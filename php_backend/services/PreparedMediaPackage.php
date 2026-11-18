<?php
/**
 * PreparedMediaPackage - Frozen Shared Contract (docs/PREPARED_PACKAGE_V1.md)
 *
 * Implements strict manifest validation, inventory computation, canonical JSON,
 * and cryptographic HMAC receipt signing/verification for prepared media packages.
 */

class PreparedMediaPackage {
    private const REQUIRED_STEPS = ['media', 'subtitles', 'fonts', 'images', 'intros'];
    private const ALLOWED_STEP_STATUSES = ['complete', 'not_applicable'];
    private const ALLOWED_TRANSLATION_STATUSES = ['complete', 'not_applicable', 'not_requested'];
    private const ALLOWED_FONT_EXTENSIONS = ['ttf', 'otf', 'woff', 'woff2'];
    private const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * Serializes an array to deterministic canonical JSON with sorted object keys.
     * Sequential list array order is strictly preserved.
     */
    public static function canonicalJson(array $value): string {
        $sorted = self::sortKeysRecursive($value);
        $json = json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException("Failed to encode canonical JSON: " . json_last_error_msg());
        }
        return $json;
    }

    private static function sortKeysRecursive(mixed $val): mixed {
        if (!is_array($val)) {
            return $val;
        }
        if (array_is_list($val)) {
            return array_map([self::class, 'sortKeysRecursive'], $val);
        }
        ksort($val, SORT_STRING);
        foreach ($val as $k => $v) {
            $val[$k] = self::sortKeysRecursive($v);
        }
        return $val;
    }

    /**
     * Validates a relative POSIX path within a package.
     * Returns the valid normalized relative path or throws InvalidArgumentException.
     */
    public static function validateRelativePath(string $path): string {
        if ($path === '') {
            throw new InvalidArgumentException("Relative path cannot be empty");
        }
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException("Path contains NUL byte");
        }
        if (str_contains($path, '\\')) {
            throw new InvalidArgumentException("Windows backslashes are forbidden in package paths: {$path}");
        }
        if (str_contains($path, ':')) {
            throw new InvalidArgumentException("Colons (drive letters or stream names) are forbidden in package paths: {$path}");
        }
        if (str_starts_with($path, '/')) {
            throw new InvalidArgumentException("Absolute paths are forbidden: {$path}");
        }
        if (str_ends_with($path, '/')) {
            throw new InvalidArgumentException("Trailing slashes are forbidden in file paths: {$path}");
        }
        if ($path === 'manifest.json') {
            throw new InvalidArgumentException("manifest.json cannot be referenced as a relative asset payload");
        }

        $segments = explode('/', $path);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new InvalidArgumentException("Invalid path traversal or empty segment in path: {$path}");
            }
            if (str_starts_with($seg, '.')) {
                throw new InvalidArgumentException("Hidden files and meta directories are forbidden: {$path}");
            }
            // Check Windows reserved device names (CON, PRN, AUX, NUL, COM1-9, LPT1-9)
            $base = strtolower(explode('.', $seg, 2)[0]);
            if (in_array($base, ['con', 'prn', 'aux', 'nul'], true) || preg_match('/^(com[1-9]|lpt[1-9])$/', $base)) {
                throw new InvalidArgumentException("Reserved device name in path: {$seg}");
            }
            if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $seg)) {
                throw new InvalidArgumentException("Disallowed characters in path segment: {$seg}");
            }
        }

        return $path;
    }

    /**
     * Exhaustively scans a package directory for all regular files except manifest.json.
     * Rejects symlinks, junctions, reparse escapes, and non-contained files.
     *
     * @return array<string, array{size: int, sha256: string}>
     */
    public static function inventory(string $directory): array {
        if (!is_dir($directory)) {
            throw new InvalidArgumentException("Package directory does not exist: {$directory}");
        }
        if (is_link($directory)) {
            throw new RuntimeException("Package directory itself is a symlink: {$directory}");
        }

        $realBase = realpath($directory);
        if ($realBase === false) {
            throw new RuntimeException("Cannot resolve realpath for directory: {$directory}");
        }

        $inventory = [];
        $queue = [''];

        while (!empty($queue)) {
            $relDir = array_shift($queue);
            $currentDir = $relDir === '' ? $directory : $directory . '/' . $relDir;
            $entries = @scandir($currentDir);
            if ($entries === false) {
                throw new RuntimeException("Failed reading directory: {$currentDir}");
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $relPath = $relDir === '' ? $entry : $relDir . '/' . $entry;
                $fullPath = $directory . '/' . $relPath;

                // 1. Symlink and lstat mode checks
                if (is_link($fullPath)) {
                    throw new RuntimeException("Symlink detected in package: {$relPath}");
                }
                $stat = @lstat($fullPath);
                if ($stat === false) {
                    throw new RuntimeException("Cannot lstat file: {$relPath}");
                }
                if (($stat['mode'] & 0120000) === 0120000) {
                    throw new RuntimeException("Symlink mode detected: {$relPath}");
                }

                // 2. Realpath containment and junction check
                $realItem = realpath($fullPath);
                if ($realItem === false) {
                    throw new RuntimeException("Cannot resolve realpath: {$relPath}");
                }
                $normReal = str_replace('\\', '/', $realItem);
                $normBase = rtrim(str_replace('\\', '/', $realBase), '/');
                $expectedPath = $normBase . '/' . $relPath;

                if (!str_starts_with($normReal, $normBase . '/')) {
                    throw new RuntimeException("Path escapes directory containment: {$relPath}");
                }
                if (strcasecmp($normReal, $expectedPath) !== 0) {
                    throw new RuntimeException("Reparse point or case-mismatched path detected: {$relPath}");
                }

                if (is_dir($fullPath)) {
                    if (str_starts_with($entry, '.')) {
                        throw new RuntimeException("Hidden directories are forbidden: {$relPath}");
                    }
                    self::validateRelativePath($relPath . '/dummy');
                    $queue[] = $relPath;
                } else if (is_file($fullPath)) {
                    if ($relPath === 'manifest.json') {
                        continue;
                    }
                    if (str_starts_with($entry, '.') || str_ends_with($entry, '.lock') || str_ends_with($entry, '.part') || str_ends_with($entry, '.tmp')) {
                        throw new RuntimeException("Hidden or temporary/lock file in package: {$relPath}");
                    }
                    $cleanRel = self::validateRelativePath($relPath);
                    $inventory[$cleanRel] = [
                        'size' => (int)filesize($fullPath),
                        'sha256' => hash_file('sha256', $fullPath),
                    ];
                } else {
                    throw new RuntimeException("Special or non-regular file in package: {$relPath}");
                }
            }
        }

        ksort($inventory, SORT_STRING);
        return $inventory;
    }

    /**
     * Calculates package inventory, validates manifest against package files,
     * writes manifest.json atomically, and returns its SHA-256 hash.
     */
    public static function writeManifest(string $directory, array $manifest): string {
        $inventory = self::inventory($directory);
        $manifest['files'] = $inventory;

        self::validateManifestData($manifest, $inventory);

        $json = self::canonicalJson($manifest) . "\n";
        $manifestPath = $directory . '/manifest.json';
        $tmpFile = $manifestPath . '.tmp.' . bin2hex(random_bytes(6));

        if (@file_put_contents($tmpFile, $json) !== strlen($json)) {
            @unlink($tmpFile);
            throw new RuntimeException("Failed writing manifest temporary file: {$tmpFile}");
        }

        if (!@rename($tmpFile, $manifestPath)) {
            @unlink($tmpFile);
            throw new RuntimeException("Failed committing manifest file: {$manifestPath}");
        }

        return hash('sha256', $json);
    }

    /**
     * Verifies a package directory against its manifest.json.
     * Does NOT invoke FFmpeg or ffprobe.
     *
     * @return array Verified manifest data
     */
    public static function verify(string $directory): array {
        if (!is_dir($directory)) {
            throw new InvalidArgumentException("Package directory does not exist: {$directory}");
        }

        $manifestPath = $directory . '/manifest.json';
        if (!is_file($manifestPath)) {
            throw new RuntimeException("Package manifest.json does not exist: {$manifestPath}");
        }

        $rawJson = @file_get_contents($manifestPath);
        if ($rawJson === false || $rawJson === '') {
            throw new RuntimeException("Failed reading manifest.json or file is empty");
        }

        // Strict parsing: check for duplicate keys
        self::assertNoDuplicateJsonKeys($rawJson);

        $manifest = json_decode($rawJson, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($manifest)) {
            throw new InvalidArgumentException("Invalid JSON in manifest: " . json_last_error_msg());
        }

        // Check for private paths or Windows paths in all values
        self::assertNoPrivateOrWindowsPaths($manifest, 'manifest');

        // Compute actual inventory of regular files
        $inventory = self::inventory($directory);

        // Validate complete structure and cross-reference with inventory
        self::validateManifestData($manifest, $inventory);

        return $manifest;
    }

    /**
     * Signs a delivery receipt with HMAC-SHA256 using a secret of >= 32 bytes.
     *
     * @return array{body: array, signature: string}
     */
    public static function signReceipt(array $body, string $secret): array {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException("Receipt secret must be at least 32 bytes");
        }

        self::validateReceiptBody($body);

        $canonical = self::canonicalJson($body);
        $signature = hash_hmac('sha256', $canonical, $secret);

        return [
            'body' => $body,
            'signature' => $signature,
        ];
    }

    /**
     * Verifies a signed receipt using constant-time HMAC comparison.
     *
     * @return array The validated receipt body
     */
    public static function verifyReceipt(array $receipt, string $secret): array {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException("Receipt secret must be at least 32 bytes");
        }
        if (!isset($receipt['body']) || !is_array($receipt['body'])) {
            throw new InvalidArgumentException("Receipt missing body object");
        }
        if (!isset($receipt['signature']) || !is_string($receipt['signature'])) {
            throw new InvalidArgumentException("Receipt missing signature string");
        }

        self::validateReceiptBody($receipt['body']);

        $canonical = self::canonicalJson($receipt['body']);
        $expected = hash_hmac('sha256', $canonical, $secret);

        if (!hash_equals($expected, $receipt['signature'])) {
            throw new RuntimeException("Receipt signature verification failed");
        }

        return $receipt['body'];
    }

    private static function validateReceiptBody(array $body): void {
        if (($body['schema_version'] ?? null) !== 1) {
            throw new InvalidArgumentException("Receipt schema_version must be integer 1");
        }
        if (empty($body['package_id']) || !is_string($body['package_id']) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $body['package_id'])) {
            throw new InvalidArgumentException("Invalid package_id in receipt body");
        }
        if (empty($body['manifest_sha256']) || !is_string($body['manifest_sha256']) || !preg_match('/^[0-9a-f]{64}$/', $body['manifest_sha256'])) {
            throw new InvalidArgumentException("Invalid manifest_sha256 in receipt body");
        }
        if (($body['status'] ?? null) !== 'published') {
            throw new InvalidArgumentException("Receipt status must be 'published'");
        }
        if (empty($body['published_at']) || !is_string($body['published_at'])) {
            throw new InvalidArgumentException("Receipt published_at must be non-empty ISO 8601 string");
        }
        if (empty($body['destination_id']) || !is_string($body['destination_id'])) {
            throw new InvalidArgumentException("Receipt destination_id must be non-empty string");
        }
    }

    private static function validateManifestData(array $manifest, array $inventory): void {
        if (($manifest['schema_version'] ?? null) !== 1) {
            throw new InvalidArgumentException("Manifest schema_version must be 1");
        }
        if (($manifest['profile'] ?? null) !== 'h264-aac-stereo-v1') {
            throw new InvalidArgumentException("Manifest profile must be 'h264-aac-stereo-v1'");
        }
        $pkgId = $manifest['package_id'] ?? '';
        if (!is_string($pkgId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $pkgId)) {
            throw new InvalidArgumentException("Invalid package_id format: {$pkgId}");
        }
        if (empty($manifest['created_at']) || !is_string($manifest['created_at'])) {
            throw new InvalidArgumentException("created_at must be non-empty string");
        }

        // Show metadata
        if (!isset($manifest['show']) || !is_array($manifest['show'])) {
            throw new InvalidArgumentException("show must be an object");
        }
        $show = $manifest['show'];
        if (empty($show['id']) || !is_string($show['id']) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $show['id'])) {
            throw new InvalidArgumentException("Invalid show.id format");
        }
        if (empty($show['title']) || !is_string($show['title'])) {
            throw new InvalidArgumentException("show.title must be a non-empty string");
        }
        if (empty($show['media_type']) || !is_string($show['media_type'])) {
            throw new InvalidArgumentException("show.media_type must be a non-empty string");
        }

        $referencedFiles = [];

        // Assets
        if (isset($manifest['assets'])) {
            if (!is_array($manifest['assets'])) {
                throw new InvalidArgumentException("assets must be an object");
            }
            foreach (['poster', 'backdrop'] as $assetKey) {
                if (!empty($manifest['assets'][$assetKey])) {
                    $path = self::validateRelativePath($manifest['assets'][$assetKey]);
                    self::assertFileInInventory($path, $inventory, self::ALLOWED_IMAGE_EXTENSIONS);
                    $referencedFiles[$path] = true;
                }
            }
        }

        // Steps validation: blocked / failed / pending cannot be published
        if (!isset($manifest['steps']) || !is_array($manifest['steps'])) {
            throw new InvalidArgumentException("steps must be an object");
        }
        $steps = $manifest['steps'];
        foreach (self::REQUIRED_STEPS as $reqStep) {
            $status = $steps[$reqStep] ?? null;
            if (!in_array($status, self::ALLOWED_STEP_STATUSES, true)) {
                throw new InvalidArgumentException("Required step '{$reqStep}' has non-ready status: " . var_export($status, true));
            }
        }
        $transStatus = $steps['translation'] ?? null;
        if (!in_array($transStatus, self::ALLOWED_TRANSLATION_STATUSES, true)) {
            throw new InvalidArgumentException("translation step has non-ready status: " . var_export($transStatus, true));
        }

        // Episodes validation
        if (!isset($manifest['episodes']) || !is_array($manifest['episodes']) || empty($manifest['episodes'])) {
            throw new InvalidArgumentException("episodes must be a non-empty array");
        }

        $seenEpisodeIds = [];
        foreach ($manifest['episodes'] as $ep) {
            if (!is_array($ep)) {
                throw new InvalidArgumentException("Each episode must be an object");
            }

            $epId = $ep['id'] ?? '';
            if (!is_string($epId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $epId)) {
                throw new InvalidArgumentException("Invalid episode id format: {$epId}");
            }
            if (isset($seenEpisodeIds[$epId])) {
                throw new InvalidArgumentException("Duplicate episode id in package: {$epId}");
            }
            $seenEpisodeIds[$epId] = true;

            if (!isset($ep['season_number']) || !is_int($ep['season_number']) || $ep['season_number'] < 0) {
                throw new InvalidArgumentException("episode season_number must be non-negative integer");
            }
            if (!isset($ep['episode_number']) || !is_int($ep['episode_number']) || $ep['episode_number'] < 0) {
                throw new InvalidArgumentException("episode episode_number must be non-negative integer");
            }

            // Video path
            if (empty($ep['video_path']) || !is_string($ep['video_path'])) {
                throw new InvalidArgumentException("episode video_path is required");
            }
            $videoPath = self::validateRelativePath($ep['video_path']);
            self::assertFileInInventory($videoPath, $inventory, ['mp4']);
            $referencedFiles[$videoPath] = true;

            // Probe validation
            if (!isset($ep['probe']) || !is_array($ep['probe'])) {
                throw new InvalidArgumentException("episode probe must be an object");
            }
            $probe = $ep['probe'];
            $duration = $probe['duration'] ?? null;
            if (!is_numeric($duration) || !is_finite((float)$duration) || (float)$duration <= 0) {
                throw new InvalidArgumentException("probe.duration must be finite positive number");
            }
            if (($probe['video_codec'] ?? '') !== 'h264') {
                throw new InvalidArgumentException("probe.video_codec must be 'h264'");
            }
            if (($probe['pix_fmt'] ?? '') !== 'yuv420p') {
                throw new InvalidArgumentException("probe.pix_fmt must be 'yuv420p'");
            }
            if (($probe['bit_depth'] ?? null) !== 8) {
                throw new InvalidArgumentException("probe.bit_depth must be 8");
            }
            if (empty($probe['resolution']) || !preg_match('/^\d+x\d+$/', (string)$probe['resolution'])) {
                throw new InvalidArgumentException("probe.resolution must match format WxH");
            }
            $fps = $probe['fps'] ?? null;
            if (!is_numeric($fps) || !is_finite((float)$fps) || (float)$fps <= 0) {
                throw new InvalidArgumentException("probe.fps must be finite positive number");
            }

            // Audio tracks & variants
            if (!isset($probe['audio_tracks']) || !is_array($probe['audio_tracks'])) {
                throw new InvalidArgumentException("probe.audio_tracks must be an array");
            }
            $audioTracks = $probe['audio_tracks'];
            $probeTrackNums = [];
            foreach ($audioTracks as $at) {
                if (!is_array($at)) {
                    throw new InvalidArgumentException("Audio track must be an object");
                }
                $tNum = $at['track_number'] ?? null;
                if (!is_int($tNum) || $tNum < 0) {
                    throw new InvalidArgumentException("audio_track track_number must be non-negative integer");
                }
                if (isset($probeTrackNums[$tNum])) {
                    throw new InvalidArgumentException("Duplicate audio track_number {$tNum} in probe");
                }
                $probeTrackNums[$tNum] = true;

                if (($at['codec'] ?? '') !== 'aac') {
                    throw new InvalidArgumentException("audio_track codec must be 'aac'");
                }
                if (($at['channels'] ?? null) !== 2) {
                    throw new InvalidArgumentException("audio_track channels must be 2 (stereo)");
                }
                if (empty($at['language']) || !is_string($at['language'])) {
                    throw new InvalidArgumentException("audio_track language must be non-empty string");
                }
            }

            if (!isset($ep['audio_variants']) || !is_array($ep['audio_variants'])) {
                throw new InvalidArgumentException("episode audio_variants must be an array");
            }
            $variants = $ep['audio_variants'];
            $variantTrackNums = [];
            foreach ($variants as $av) {
                if (!is_array($av)) {
                    throw new InvalidArgumentException("Audio variant must be an object");
                }
                $tNum = $av['track_number'] ?? null;
                if (!is_int($tNum) || $tNum < 0) {
                    throw new InvalidArgumentException("audio_variant track_number must be non-negative integer");
                }
                if (isset($variantTrackNums[$tNum])) {
                    throw new InvalidArgumentException("Duplicate audio_variant track_number {$tNum}");
                }
                $variantTrackNums[$tNum] = true;

                if (empty($av['path']) || !is_string($av['path'])) {
                    throw new InvalidArgumentException("audio_variant path is required");
                }
                $vPath = self::validateRelativePath($av['path']);
                self::assertFileInInventory($vPath, $inventory, ['mp4']);
                $referencedFiles[$vPath] = true;
            }

            // Audio tracks vs variants coherence (silent video with 0 tracks is allowed)
            if (count($probeTrackNums) !== count($variantTrackNums)) {
                throw new InvalidArgumentException("audio_variants count (" . count($variantTrackNums) . ") does not match probe.audio_tracks count (" . count($probeTrackNums) . ")");
            }
            foreach (array_keys($probeTrackNums) as $ptn) {
                if (!isset($variantTrackNums[$ptn])) {
                    throw new InvalidArgumentException("Missing audio_variant for probe track_number {$ptn}");
                }
            }

            // Subtitle tracks
            if (!isset($ep['subtitle_tracks']) || !is_array($ep['subtitle_tracks'])) {
                throw new InvalidArgumentException("episode subtitle_tracks must be an array");
            }
            foreach ($ep['subtitle_tracks'] as $st) {
                if (!is_array($st)) {
                    throw new InvalidArgumentException("Subtitle track must be an object");
                }
                $codec = strtolower((string)($st['codec'] ?? ''));
                if (in_array($codec, ['pgs', 'vobsub', 'dvdsub', 'hdmv_pgs_subtitle'], true) || !empty($st['is_bitmap'])) {
                    throw new InvalidArgumentException("Bitmap subtitles are unsupported and cannot be published");
                }
                if ($codec !== 'ass') {
                    throw new InvalidArgumentException("Prepared catalog subtitle tracks must be 'ass'");
                }
                if (($st['source'] ?? '') !== 'external') {
                    throw new InvalidArgumentException("Prepared catalog subtitle tracks must have source 'external'");
                }
                if (empty($st['path']) || !is_string($st['path'])) {
                    throw new InvalidArgumentException("subtitle_track path is required");
                }
                $subPath = self::validateRelativePath($st['path']);
                self::assertFileInInventory($subPath, $inventory, ['ass']);
                $referencedFiles[$subPath] = true;
            }

            // Fonts
            if (!isset($ep['fonts']) || !is_array($ep['fonts'])) {
                throw new InvalidArgumentException("episode fonts must be an array");
            }
            foreach ($ep['fonts'] as $fontPath) {
                if (!is_string($fontPath)) {
                    throw new InvalidArgumentException("Font path must be a string");
                }
                $fPath = self::validateRelativePath($fontPath);
                self::assertFileInInventory($fPath, $inventory, self::ALLOWED_FONT_EXTENSIONS);
                $referencedFiles[$fPath] = true;
            }

            // Thumbnail
            if (!empty($ep['thumbnail_path'])) {
                $tPath = self::validateRelativePath($ep['thumbnail_path']);
                self::assertFileInInventory($tPath, $inventory, self::ALLOWED_IMAGE_EXTENSIONS);
                $referencedFiles[$tPath] = true;
            }

            // Timings
            if (isset($ep['timings'])) {
                if (!is_array($ep['timings'])) {
                    throw new InvalidArgumentException("timings must be an object");
                }
                foreach (['intro_start', 'intro_end', 'outro_start', 'outro_end'] as $timingField) {
                    $tVal = $ep['timings'][$timingField] ?? null;
                    if ($tVal !== null && (!is_numeric($tVal) || !is_finite((float)$tVal) || (float)$tVal < 0)) {
                        throw new InvalidArgumentException("Invalid timing bound for {$timingField}");
                    }
                }
            }
        }

        // Exhaustive inventory coherence check:
        // 1. Every declared file in manifest.files must exist in inventory with exact size and sha256
        if (!isset($manifest['files']) || !is_array($manifest['files'])) {
            throw new InvalidArgumentException("manifest.files must be an object");
        }
        $manifestFiles = $manifest['files'];

        if (count($manifestFiles) !== count($inventory)) {
            throw new RuntimeException("Manifest files count (" . count($manifestFiles) . ") does not match package inventory count (" . count($inventory) . ")");
        }

        foreach ($inventory as $path => $invInfo) {
            if (!isset($manifestFiles[$path])) {
                throw new RuntimeException("Inventory file '{$path}' is missing from manifest files");
            }
            $mInfo = $manifestFiles[$path];
            if ((int)($mInfo['size'] ?? -1) !== (int)$invInfo['size']) {
                throw new RuntimeException("Size mismatch for file '{$path}': manifest={$mInfo['size']}, disk={$invInfo['size']}");
            }
            if (($mInfo['sha256'] ?? '') !== $invInfo['sha256']) {
                throw new RuntimeException("SHA-256 mismatch for file '{$path}'");
            }
            if (!isset($referencedFiles[$path])) {
                throw new RuntimeException("Inventory file '{$path}' is untracked/unreferenced in manifest");
            }
        }
    }

    private static function assertFileInInventory(string $path, array $inventory, array $allowedExtensions): void {
        if (!isset($inventory[$path])) {
            throw new RuntimeException("Referenced file '{$path}' does not exist in package inventory");
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExtensions, true)) {
            throw new InvalidArgumentException("Referenced file '{$path}' has disallowed extension: .{$ext}");
        }
    }

    private static function assertNoPrivateOrWindowsPaths(mixed $val, string $context): void {
        if (is_array($val)) {
            foreach ($val as $k => $v) {
                self::assertNoPrivateOrWindowsPaths($v, $context . '.' . $k);
            }
            return;
        }
        if (is_string($val)) {
            if (str_contains($val, '\\')) {
                throw new InvalidArgumentException("Manifest contains Windows backslash in {$context}: {$val}");
            }
            if (preg_match('/^[a-zA-Z]:/', $val)) {
                throw new InvalidArgumentException("Manifest contains Windows drive letter in {$context}: {$val}");
            }
            if (str_contains($val, '.artifacts') || str_contains($val, 'source_ledger')) {
                throw new InvalidArgumentException("Manifest contains private station path in {$context}: {$val}");
            }
        }
    }

    /**
     * Strict JSON duplicate key detector.
     * Scans JSON string and throws InvalidArgumentException if any object has duplicate keys.
     */
    private static function assertNoDuplicateJsonKeys(string $json): void {
        $len = strlen($json);
        $stack = []; // elements are array<string, bool> for objects or false for arrays
        $i = 0;

        while ($i < $len) {
            $ch = $json[$i];

            if ($ch === '{') {
                $stack[] = [];
                $i++;
                continue;
            }
            if ($ch === '}') {
                array_pop($stack);
                $i++;
                continue;
            }
            if ($ch === '[') {
                $stack[] = false;
                $i++;
                continue;
            }
            if ($ch === ']') {
                array_pop($stack);
                $i++;
                continue;
            }

            if ($ch === '"') {
                // Parse string token
                $start = $i + 1;
                $i++;
                while ($i < $len) {
                    if ($json[$i] === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($json[$i] === '"') {
                        break;
                    }
                    $i++;
                }
                $strToken = substr($json, $start, $i - $start);
                $i++; // skip closing quote

                // Look ahead for colon (whitespace allowed)
                $j = $i;
                while ($j < $len && ($json[$j] === ' ' || $json[$j] === "\t" || $json[$j] === "\r" || $json[$j] === "\n")) {
                    $j++;
                }

                if ($j < $len && $json[$j] === ':') {
                    // This was an object key
                    $currentObjectIdx = count($stack) - 1;
                    if ($currentObjectIdx >= 0 && is_array($stack[$currentObjectIdx])) {
                        if (isset($stack[$currentObjectIdx][$strToken])) {
                            throw new InvalidArgumentException("Duplicate JSON key '{$strToken}' detected in object");
                        }
                        $stack[$currentObjectIdx][$strToken] = true;
                    }
                }
                continue;
            }

            $i++;
        }
    }
}

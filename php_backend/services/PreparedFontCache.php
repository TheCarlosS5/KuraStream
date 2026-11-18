<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/PreparedMediaPackage.php';

/**
 * Service to recover font caches directly from published Prepared Media Packages (docs/PREPARED_PACKAGE_V1.md)
 * without invoking FFmpeg or ffprobe on the server.
 *
 * When font cache files are pruned or missing for a published Prepared package episode,
 * this service safely re-extracts/copies the declared fonts from the package directory into the
 * cache after strict canonical path, containment, manifest schema, and size/sha256 integrity verification.
 *
 * It guarantees:
 * - ZERO server transcoding/remuxing (no FFmpeg/ffprobe calls).
 * - Fails closed on any corruption, missing font, traversal, symlink, or junction attempt.
 * - Leaves original package files and fonts completely immutable (read/copy only).
 * - Preserves metadata independence so cache can be pruned and safely regenerated on demand.
 */
class PreparedFontCache {
    /**
     * Normalized root directory of the media library.
     */
    public static function libraryDir(): string {
        $env = getenv('MEDIA_LIBRARY_PATH');
        if ($env !== false && $env !== '') {
            $env = str_replace('\\', '/', $env);
            if (!str_starts_with($env, '/') && !preg_match('#^[a-zA-Z]:/#', $env)) {
                $base = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__, 2);
                $env = rtrim(str_replace('\\', '/', $base), '/') . '/' . ltrim($env, './');
            }
            return rtrim($env, '/');
        }
        if (defined('LIBRARY_DIR')) {
            return rtrim(str_replace('\\', '/', LIBRARY_DIR), '/');
        }
        if (defined('ROOT_DIR')) {
            return rtrim(str_replace('\\', '/', ROOT_DIR), '/') . '/library';
        }
        return dirname(__DIR__, 2) . '/library';
    }

    /**
     * Root directory for prepared packages: LIBRARY_DIR/Prepared
     */
    public static function preparedBaseDir(): string {
        return self::libraryDir() . '/Prepared';
    }

    public static function pathStartsWith(string $path, string $prefix): bool {
        if (PHP_OS_FAMILY === 'Windows') {
            return str_starts_with(strtolower($path), strtolower($prefix));
        }
        return str_starts_with($path, $prefix);
    }

    public static function pathEquals(string $path1, string $path2): bool {
        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp($path1, $path2) === 0;
        }
        return $path1 === $path2;
    }

    /**
     * Determines whether a video path belongs to (or attempts to belong to) a Prepared package.
     */
    public static function isPreparedVideo(string $videoPath): bool {
        if ($videoPath === '' || str_contains($videoPath, "\0")) {
            return false;
        }

        $normVideo = str_replace('\\', '/', $videoPath);
        $normBase = rtrim(str_replace('\\', '/', self::preparedBaseDir()), '/');

        if (self::pathStartsWith($normVideo, $normBase . '/')) {
            return true;
        }

        if (str_starts_with($normVideo, 'Prepared/')) {
            return true;
        }

        $realBase = realpath($normBase);
        if ($realBase !== false) {
            $normRealBase = rtrim(str_replace('\\', '/', $realBase), '/');
            $realVideo = realpath($videoPath);
            if ($realVideo !== false) {
                $normRealVideo = str_replace('\\', '/', $realVideo);
                if (self::pathStartsWith($normRealVideo, $normRealBase . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Recovers font cache for a Prepared package episode from its manifest.json.
     * Does NOT invoke FFmpeg or ffprobe.
     *
     * @param string $videoPath Path to episode video file or audio variant
     * @param string $destDir Destination cache directory (SubtitleCache::fontsDir($videoPath))
     * @return string[]|null List of recovered font basenames on success, or null on failure (fail closed)
     */
    public static function recover(string $videoPath, string $destDir, bool $cacheOnly = false): ?array {
        $tmpDir = null;
        try {
            if ($videoPath === '' || str_contains($videoPath, "\0") || is_link($videoPath)) {
                return null;
            }
            $vStat = @lstat($videoPath);
            if ($vStat === false || (($vStat['mode'] & 0120000) === 0120000) || !is_file($videoPath)) {
                return null;
            }
            $realVideo = realpath($videoPath);
            if ($realVideo === false) {
                return null;
            }
            $normRealVideo = str_replace('\\', '/', $realVideo);

            $libDir = self::libraryDir();
            $realLib = realpath($libDir);
            if ($realLib === false) {
                return null;
            }
            $normRealLib = rtrim(str_replace('\\', '/', $realLib), '/');
            $preparedBase = $normRealLib . '/Prepared';
            $realPrepared = realpath($preparedBase);
            if ($realPrepared === false || is_link($preparedBase)) {
                return null;
            }
            $pStat = @lstat($preparedBase);
            if ($pStat === false || (($pStat['mode'] & 0120000) === 0120000)) {
                return null;
            }
            $normRealPrepared = rtrim(str_replace('\\', '/', $realPrepared), '/');

            if (!self::pathStartsWith($normRealVideo, $normRealPrepared . '/')) {
                return null;
            }

            // Raw path check: forbid traversal
            $normVideo = str_replace('\\', '/', $videoPath);
            if (str_contains($normVideo, '..')) {
                return null;
            }

            $relFromPrepared = substr($normRealVideo, strlen($normRealPrepared) + 1);
            $segments = explode('/', $relFromPrepared);
            $packageId = $segments[0] ?? '';
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $packageId)) {
                return null;
            }

            $packageDir = $normRealPrepared . '/' . $packageId;
            if (!is_dir($packageDir) || is_link($packageDir)) {
                return null;
            }
            $pkgStat = @lstat($packageDir);
            if ($pkgStat === false || (($pkgStat['mode'] & 0120000) === 0120000)) {
                return null;
            }
            $realPkg = realpath($packageDir);
            if ($realPkg === false) {
                return null;
            }
            $normRealPkg = str_replace('\\', '/', $realPkg);
            if (!self::pathEquals($normRealPkg, $packageDir)) {
                return null;
            }

            // Relative POSIX path of video inside package
            $videoRel = substr($normRealVideo, strlen($normRealPkg) + 1);
            try {
                $videoRel = PreparedMediaPackage::validateRelativePath($videoRel);
            } catch (Throwable) {
                return null;
            }

            // Ensure intermediate directories between packageDir and video are not symlinks
            $videoDirname = dirname($videoRel);
            if ($videoDirname !== '.' && $videoDirname !== '') {
                $curr = $normRealPkg;
                foreach (explode('/', $videoDirname) as $sd) {
                    if ($sd === '' || $sd === '.') continue;
                    $curr .= '/' . $sd;
                    if (is_link($curr)) return null;
                    $s = @lstat($curr);
                    if ($s === false || (($s['mode'] & 0120000) === 0120000)) return null;
                }
            }

            // Manifest verification
            $manifestPath = $normRealPkg . '/manifest.json';
            if (!is_file($manifestPath) || is_link($manifestPath)) {
                return null;
            }
            $mStat = @lstat($manifestPath);
            if ($mStat === false || (($mStat['mode'] & 0120000) === 0120000)) {
                return null;
            }
            $realManifest = realpath($manifestPath);
            if ($realManifest === false || !self::pathEquals(str_replace('\\', '/', $realManifest), $manifestPath)) {
                return null;
            }
            $rawJson = @file_get_contents($manifestPath);
            if ($rawJson === false || $rawJson === '') {
                return null;
            }

            self::assertNoDuplicateJsonKeys($rawJson);

            $manifest = json_decode($rawJson, true);
            if (!is_array($manifest)) {
                return null;
            }

            if (($manifest['schema_version'] ?? null) !== 1) {
                return null;
            }
            if (($manifest['profile'] ?? null) !== 'h264-aac-stereo-v1') {
                return null;
            }
            if (($manifest['package_id'] ?? null) !== $packageId) {
                return null;
            }
            if (!isset($manifest['episodes']) || !is_array($manifest['episodes']) || empty($manifest['episodes'])) {
                return null;
            }
            if (!isset($manifest['files']) || !is_array($manifest['files'])) {
                return null;
            }

            // Optional local receipt check if present (does not require delivery secret)
            $receiptFile = $normRealLib . '/.kura-receipts/' . $packageId . '.json';
            if (is_file($receiptFile) && !is_link($receiptFile)) {
                $recStat = @lstat($receiptFile);
                if ($recStat !== false && (($recStat['mode'] & 0120000) !== 0120000)) {
                    $rawRec = @file_get_contents($receiptFile);
                    $rec = json_decode($rawRec ?: '', true);
                    if (is_array($rec) && isset($rec['body']['manifest_sha256']) && is_string($rec['body']['manifest_sha256'])) {
                        $manifestSha = hash_file('sha256', $manifestPath);
                        if (!is_string($manifestSha) || !hash_equals($rec['body']['manifest_sha256'], $manifestSha)) {
                            return null;
                        }
                    }
                }
            }

            // Match episode by main video_path or audio_variant path
            $matchedEp = null;
            foreach ($manifest['episodes'] as $ep) {
                if (!is_array($ep)) continue;
                if (isset($ep['video_path']) && is_string($ep['video_path'])) {
                    try {
                        $mainRel = PreparedMediaPackage::validateRelativePath($ep['video_path']);
                        if ($mainRel === $videoRel) {
                            $matchedEp = $ep;
                            break;
                        }
                    } catch (Throwable) {
                        return null;
                    }
                }
                if (!empty($ep['audio_variants']) && is_array($ep['audio_variants'])) {
                    foreach ($ep['audio_variants'] as $av) {
                        if (is_array($av) && !empty($av['path']) && is_string($av['path'])) {
                            try {
                                $avRel = PreparedMediaPackage::validateRelativePath($av['path']);
                                if ($avRel === $videoRel) {
                                    $matchedEp = $ep;
                                    break 2;
                                }
                            } catch (Throwable) {
                                return null;
                            }
                        }
                    }
                }
            }

            if ($matchedEp === null) {
                return null;
            }

            if (!isset($matchedEp['fonts']) || !is_array($matchedEp['fonts'])) {
                return null;
            }

            $fontList = array_values(array_unique($matchedEp['fonts']));

            // Case: Episode has 0 fonts declared
            if (empty($fontList)) {
                if ($cacheOnly) {
                    return is_file($destDir . '/.complete') ? [] : null;
                }
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0777, true);
                }
                $completeMarker = $destDir . '/.complete';
                if (!is_file($completeMarker)) {
                    $tmpMarker = $destDir . '/.complete.tmp.' . bin2hex(random_bytes(4));
                    if (@file_put_contents($tmpMarker, '') === false) return null;
                    if (is_file($completeMarker)) @unlink($completeMarker);
                    if (!@rename($tmpMarker, $completeMarker)) {
                        @unlink($tmpMarker);
                        return null;
                    }
                }
                return is_file($completeMarker) ? [] : null;
            }

            // Validate all declared fonts before staging
            $validatedFonts = [];
            foreach ($fontList as $fontRel) {
                if (!is_string($fontRel)) {
                    return null;
                }
                try {
                    $cleanRel = PreparedMediaPackage::validateRelativePath($fontRel);
                } catch (Throwable) {
                    return null;
                }

                $ext = strtolower(pathinfo($cleanRel, PATHINFO_EXTENSION));
                if (!in_array($ext, ['ttf', 'otf', 'woff', 'woff2'], true)) {
                    return null;
                }

                if (!isset($manifest['files'][$cleanRel]) || !is_array($manifest['files'][$cleanRel])) {
                    return null;
                }
                $mFile = $manifest['files'][$cleanRel];
                $expectedSize = $mFile['size'] ?? null;
                $expectedSha = $mFile['sha256'] ?? null;

                if (!is_int($expectedSize) || $expectedSize < 0) {
                    return null;
                }
                if (!is_string($expectedSha) || !preg_match('/^[0-9a-f]{64}$/', $expectedSha)) {
                    return null;
                }

                $srcFont = $normRealPkg . '/' . $cleanRel;
                if (!is_file($srcFont) || is_link($srcFont)) {
                    return null;
                }
                $fStat = @lstat($srcFont);
                if ($fStat === false || (($fStat['mode'] & 0120000) === 0120000)) {
                    return null;
                }
                $realSrcFont = realpath($srcFont);
                if ($realSrcFont === false) {
                    return null;
                }
                $normRealSrc = str_replace('\\', '/', $realSrcFont);
                if (!self::pathStartsWith($normRealSrc, $normRealPkg . '/')) {
                    return null;
                }
                if (!self::pathEquals($normRealSrc, $srcFont)) {
                    return null;
                }

                clearstatcache(true, $srcFont);
                if (filesize($srcFont) !== $expectedSize) {
                    return null;
                }
                $actualSha = hash_file('sha256', $srcFont);
                if (!is_string($actualSha) || !hash_equals($expectedSha, $actualSha)) {
                    return null;
                }

                $validatedFonts[] = [
                    'clean_rel' => $cleanRel,
                    'src_path' => $srcFont,
                    'basename' => basename($cleanRel),
                    'expected_size' => $expectedSize,
                    'expected_sha' => $expectedSha,
                ];
            }

            $cachedNames = [];
            $cacheValid = is_file($destDir . '/.complete');
            foreach ($validatedFonts as $font) {
                $cached = $destDir . '/' . $font['basename'];
                clearstatcache(true, $cached);
                if (!is_file($cached) || is_link($cached) || filesize($cached) !== $font['expected_size']
                    || !hash_equals($font['expected_sha'], (string)hash_file('sha256', $cached))) {
                    $cacheValid = false;
                    break;
                }
                $cachedNames[] = $font['basename'];
            }
            if ($cacheValid) {
                sort($cachedNames, SORT_STRING);
                return $cachedNames;
            }
            if ($cacheOnly) return null;

            // Staging into atomic temporary directory
            $tmpDir = $destDir . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (is_dir($tmpDir)) {
                self::removeDirTree($tmpDir);
            }
            if (!@mkdir($tmpDir, 0777, true)) {
                return null;
            }

            foreach ($validatedFonts as $vf) {
                $stagedPath = $tmpDir . '/' . $vf['basename'];
                if (!@copy($vf['src_path'], $stagedPath)) {
                    self::removeDirTree($tmpDir);
                    return null;
                }
                clearstatcache(true, $stagedPath);
                if (filesize($stagedPath) !== $vf['expected_size']) {
                    self::removeDirTree($tmpDir);
                    return null;
                }
                $stagedSha = hash_file('sha256', $stagedPath);
                if (!is_string($stagedSha) || !hash_equals($vf['expected_sha'], $stagedSha)) {
                    self::removeDirTree($tmpDir);
                    return null;
                }
            }

            // All fonts verified in staging: commit to destDir atomically
            if (!is_dir($destDir)) {
                @mkdir($destDir, 0777, true);
            }

            $recoveredNames = [];
            foreach ($validatedFonts as $vf) {
                $stagedPath = $tmpDir . '/' . $vf['basename'];
                $finalPath = $destDir . '/' . $vf['basename'];
                if (is_file($finalPath)) {
                    @unlink($finalPath);
                }
                if (!@rename($stagedPath, $finalPath)) {
                    self::removeDirTree($tmpDir);
                    return null;
                }
                $recoveredNames[] = $vf['basename'];
            }

            // Atomically create .complete marker only after all fonts succeed
            $tmpMarker = $destDir . '/.complete.tmp.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmpMarker, '') === false) {
                if (is_file($tmpMarker)) @unlink($tmpMarker);
                self::removeDirTree($tmpDir);
                return null;
            }
            $completeMarker = $destDir . '/.complete';
            if (is_file($completeMarker)) {
                @unlink($completeMarker);
            }
            if (!@rename($tmpMarker, $completeMarker)) {
                if (is_file($tmpMarker)) @unlink($tmpMarker);
                self::removeDirTree($tmpDir);
                return null;
            }

            self::removeDirTree($tmpDir);

            sort($recoveredNames, SORT_STRING);
            return $recoveredNames;
        } catch (Throwable) {
            if ($tmpDir !== null && is_dir($tmpDir)) {
                self::removeDirTree($tmpDir);
            }
            return null;
        }
    }

    private static function assertNoDuplicateJsonKeys(string $json): void {
        $len = strlen($json);
        $stack = [];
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
                $i++;

                $j = $i;
                while ($j < $len && ($json[$j] === ' ' || $json[$j] === "\t" || $json[$j] === "\r" || $json[$j] === "\n")) {
                    $j++;
                }

                if ($j < $len && $json[$j] === ':') {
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

    private static function removeDirTree(string $path): void {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) return;
        $entries = @scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                self::removeDirTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}

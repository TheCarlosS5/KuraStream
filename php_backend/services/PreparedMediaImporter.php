<?php
/**
 * PreparedMediaImporter - Frozen Shared Contract (docs/PREPARED_PACKAGE_V1.md)
 *
 * Implements verification, staging, atomic delivery, cache seeding,
 * and transactional database registration for prepared media packages.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/PreparedMediaPackage.php';
require_once __DIR__ . '/SubtitleCache.php';

class PreparedMediaImporter {
    /**
     * Imports or verifies a prepared media package into the media library.
     *
     * @param string $packageDirectory Path to prepared package root
     * @param string $libraryDirectory Path to media library root
     * @param string $secret Shared delivery secret (KURA_DELIVERY_SECRET) >= 32 bytes
     * @param array{apply?: bool, destination_id?: string, receipt_path?: ?string} $options
     * @return array In verify mode: verification plan; in apply mode: signed delivery receipt
     */
    public static function import(string $packageDirectory, string $libraryDirectory, string $secret, array $options = []): array {
        $apply = !empty($options['apply']);
        $destinationId = isset($options['destination_id']) ? trim((string)$options['destination_id']) : '';
        $receiptPath = !empty($options['receipt_path']) ? (string)$options['receipt_path'] : null;

        // 1. First step: full strict verification of package without invoking FFmpeg/ffprobe
        $manifest = PreparedMediaPackage::verify($packageDirectory);
        $manifestFile = $packageDirectory . '/manifest.json';
        $manifestSha = hash_file('sha256', $manifestFile);

        $preparedBase = rtrim(str_replace('\\', '/', $libraryDirectory), '/') . '/Prepared';
        $packageId = $manifest['package_id'];
        $finalDestination = $preparedBase . '/' . $packageId;

        // Verify-only mode: NO DB writes, NO filesystem mutations, NO receipt signing
        if (!$apply) {
            return [
                'status' => 'verified',
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'destination_path' => $finalDestination,
                'episodes_count' => count($manifest['episodes']),
                'files_count' => count($manifest['files']),
                'plan' => 'verify_only',
            ];
        }

        // Apply mode validations
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException("Delivery secret must be at least 32 bytes");
        }
        if ($destinationId === '') {
            throw new InvalidArgumentException("destination_id is required when apply is true");
        }

        require_once __DIR__ . '/../db.php';

        $receiptsDir = rtrim(str_replace('\\', '/', $libraryDirectory), '/') . '/.kura-receipts';
        $locksDir = rtrim(str_replace('\\', '/', $libraryDirectory), '/') . '/.kura-locks';
        $incomingDir = rtrim(str_replace('\\', '/', $libraryDirectory), '/') . '/.kura-incoming';

        @mkdir($preparedBase, 0755, true);
        @mkdir($receiptsDir, 0755, true);
        @mkdir($locksDir, 0755, true);
        @mkdir($incomingDir, 0755, true);

        // Acquire persistent per-package exclusive lock
        $lockFile = $locksDir . '/' . $packageId . '.lock';
        $lockFp = @fopen($lockFile, 'c');
        if (!$lockFp || !flock($lockFp, LOCK_EX)) {
            if ($lockFp) fclose($lockFp);
            throw new RuntimeException("Could not acquire exclusive lock for package: {$packageId}");
        }

        try {
            $receiptFile = $receiptsDir . '/' . $packageId . '.json';
            $journalFile = $incomingDir . '/' . $packageId . '.journal.json';

            // Check if published receipt already exists
            if (is_file($receiptFile)) {
                $rawReceipt = @file_get_contents($receiptFile);
                $existingReceipt = json_decode($rawReceipt ?: '', true);
                if (is_array($existingReceipt)) {
                    $verifiedBody = PreparedMediaPackage::verifyReceipt($existingReceipt, $secret);
                    if (($verifiedBody['manifest_sha256'] ?? '') !== $manifestSha) {
                        throw new RuntimeException("Collision: package ID '{$packageId}' already exists with different manifest hash");
                    }
                    // Replay / idempotent retry: verify destination files and DB
                    if (is_dir($finalDestination)) {
                        $destInventory = self::verifiedDestinationInventory($finalDestination, $manifestSha);
                        if (count($destInventory) === count($manifest['files'])) {
                            // Check DB records exist
                            $allEpsExist = true;
                            foreach ($manifest['episodes'] as $ep) {
                                $existingEp = DbHelper::getEpisode($ep['id']);
                                if (!$existingEp) {
                                    $allEpsExist = false;
                                    break;
                                }
                            }
                            if ($allEpsExist) {
                                // Replay must reseed / verify missing caches failclosed
                                self::seedCaches($manifest, $finalDestination);
                                if ($receiptPath !== null) {
                                    self::writeReceiptCopy($receiptPath, $existingReceipt);
                                }
                                return $existingReceipt;
                            }
                        }
                    }
                }
            }

            // Check DB episode collisions (reject if existing episode belongs to a different package)
            foreach ($manifest['episodes'] as $ep) {
                $existingEp = DbHelper::getEpisode($ep['id']);
                if ($existingEp) {
                    $existingFile = str_replace('\\', '/', (string)($existingEp['filepath'] ?? ''));
                    $expectedPrefix = str_replace('\\', '/', $finalDestination) . '/';
                    if (!str_starts_with($existingFile, $expectedPrefix)) {
                        throw new RuntimeException("Collision: episode ID '{$ep['id']}' already exists in library for a different package: {$existingFile}");
                    }
                }
            }

            $isRecoveredFromCrash = false;

            // Destination directory inspection
            if (is_dir($finalDestination)) {
                // Must have a valid ownership journal matching this package and manifest hash
                if (!is_file($journalFile)) {
                    throw new RuntimeException("Orphan folder exists at destination without ownership journal: {$finalDestination}");
                }
                $rawJournal = @file_get_contents($journalFile);
                $journal = json_decode($rawJournal ?: '', true);
                if (!is_array($journal) || ($journal['manifest_sha256'] ?? '') !== $manifestSha || ($journal['package_id'] ?? '') !== $packageId) {
                    throw new RuntimeException("Destination folder exists with mismatched or invalid ownership journal");
                }
                // Valid journal found: verify destination contents
                $destInventory = self::verifiedDestinationInventory($finalDestination, $manifestSha);
                if (count($destInventory) !== count($manifest['files'])) {
                    throw new RuntimeException("Crash recovery failed: destination files incomplete");
                }
                $isRecoveredFromCrash = true;
            } else {
                // Fresh stage and copy
                $stageDir = $incomingDir . '/stage_' . $packageId . '_' . bin2hex(random_bytes(6));
                @mkdir($stageDir, 0755, true);

                try {
                    self::copyDirectory($packageDirectory, $stageDir);

                    // Verify staged files match inventory
                    $stagedInventory = PreparedMediaPackage::inventory($stageDir);
                    if (count($stagedInventory) !== count($manifest['files'])) {
                        throw new RuntimeException("Staged package inventory count mismatch");
                    }
                    foreach ($stagedInventory as $fPath => $fInfo) {
                        if (($manifest['files'][$fPath]['sha256'] ?? '') !== $fInfo['sha256']) {
                            throw new RuntimeException("Staged file hash mismatch for {$fPath}");
                        }
                    }

                    // Write durable journal BEFORE atomic rename
                    $journalData = [
                        'schema_version' => 1,
                        'package_id' => $packageId,
                        'manifest_sha256' => $manifestSha,
                        'destination_id' => $destinationId,
                        'stage_path' => $stageDir,
                        'destination_path' => $finalDestination,
                        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                        'status' => 'staged',
                    ];
                    self::writeAtomicJson($journalFile, $journalData);

                    // Atomic rename from stage into final destination
                    if (!@rename($stageDir, $finalDestination)) {
                        throw new RuntimeException("Failed atomic rename of stage directory to final destination");
                    }

                    // Update journal status to renamed
                    $journalData['status'] = 'renamed';
                    self::writeAtomicJson($journalFile, $journalData);
                } catch (Throwable $stageError) {
                    if (is_dir($stageDir)) {
                        self::removeDirTree($stageDir);
                    }
                    throw $stageError;
                }
            }

            // Fail-closed cache seeding for fonts and sidecar ASS subtitles before DB apply and receipt
            self::seedCaches($manifest, $finalDestination);

            // Transactional DB apply
            try {
                DbHelper::transactional(function (PDO $db) use ($manifest, $finalDestination, $packageId) {
                    // 1. Show registration (preserves existing show metadata if already present)
                    $showData = $manifest['show'];
                    $existingShow = DbHelper::getShow($showData['id']);
                    if (!$existingShow) {
                        $posterPath = !empty($manifest['assets']['poster'])
                            ? '/library/Prepared/' . $packageId . '/' . $manifest['assets']['poster']
                            : '';
                        $backdropPath = !empty($manifest['assets']['backdrop'])
                            ? '/library/Prepared/' . $packageId . '/' . $manifest['assets']['backdrop']
                            : '';

                        DbHelper::saveShow([
                            'id' => $showData['id'],
                            'title' => $showData['title'],
                            'synopsis' => '',
                            'rating' => 0.0,
                            'year' => null,
                            'studio' => '',
                            'director' => '',
                            'writer' => '',
                            'cast_members' => [],
                            'poster_path' => $posterPath,
                            'backdrop_path' => $backdropPath,
                            'media_type' => $showData['media_type'] ?? 'anime',
                            'backdrop_loops' => [],
                            'genres' => '',
                            'trailer_key' => null,
                            'age_rating' => 'TV-14',
                            'status' => 'finished',
                        ]);
                    }

                    // 2. Episodes registration
                    $variantMapByTrack = [];
                    foreach ($manifest['episodes'] as $ep) {
                        $epId = $ep['id'];

                        // Select under FOR UPDATE lock
                        $checkStmt = $db->prepare("SELECT * FROM episodes WHERE id = :id FOR UPDATE");
                        $checkStmt->execute(['id' => $epId]);
                        $existing = $checkStmt->fetch();

                        $finalVideoPath = $finalDestination . '/' . $ep['video_path'];
                        if ($existing) {
                            $existingPath = str_replace('\\', '/', (string)($existing['filepath'] ?? ''));
                            $expectedPrefix = str_replace('\\', '/', $finalDestination) . '/';
                            if (!str_starts_with($existingPath, $expectedPrefix)) {
                                throw new RuntimeException("Collision: episode {$epId} exists under different path: {$existingPath}");
                            }
                        }

                        $fileMtime = @filemtime($finalVideoPath);
                        if ($fileMtime === false) $fileMtime = time();
                        $fileSize = @filesize($finalVideoPath);
                        if ($fileSize === false) $fileSize = (int)($manifest['files'][$ep['video_path']]['size'] ?? 0);

                        // Audio variants map
                        $vMap = [];
                        foreach ($ep['audio_variants'] as $v) {
                            $vMap[$v['track_number']] = $v['path'];
                        }

                        // Prepare probe audio tracks with prepared_path and prepared_profile
                        $audioTracks = $ep['probe']['audio_tracks'] ?? [];
                        foreach ($audioTracks as &$at) {
                            $tNum = $at['track_number'] ?? null;
                            if ($tNum !== null && isset($vMap[$tNum])) {
                                $at['prepared_path'] = 'Prepared/' . $packageId . '/' . $vMap[$tNum];
                                $at['prepared_profile'] = 'h264-aac-stereo-v1';
                            }
                        }
                        unset($at);

                        // Prepare external ASS subtitle tracks
                        $subTracks = [];
                        foreach ($ep['subtitle_tracks'] as $st) {
                            $subFinal = $finalDestination . '/' . $st['path'];
                            $subTracks[] = [
                                'index' => $st['index'] ?? ('ext_' . ($st['track_number'] ?? 0)),
                                'track_number' => $st['track_number'] ?? count($subTracks),
                                'language' => $st['language'] ?? 'und',
                                'title' => $st['title'] ?? 'Subtítulo',
                                'codec' => 'ass',
                                'source' => 'external',
                                'filepath' => $subFinal,
                                'path' => $subFinal,
                                'is_bitmap' => false,
                                'disposition' => [
                                    'default' => false,
                                ],
                            ];
                        }

                        // Thumbnail web URL
                        $thumbUrl = '';
                        if (!empty($ep['thumbnail_path'])) {
                            $thumbUrl = '/library/Prepared/' . $packageId . '/' . $ep['thumbnail_path'];
                        }

                        // Timings: preserve manual marks on replay
                        $introStart = $ep['timings']['intro_start'] ?? null;
                        $introEnd = $ep['timings']['intro_end'] ?? null;
                        $outroStart = $ep['timings']['outro_start'] ?? null;
                        $chapters = $ep['probe']['chapters'] ?? [];

                        if ($existing) {
                            if ($introStart === null && $existing['intro_start'] !== null) {
                                $introStart = (int)$existing['intro_start'];
                            }
                            if ($introEnd === null && $existing['intro_end'] !== null) {
                                $introEnd = (int)$existing['intro_end'];
                            }
                            if ($outroStart === null && $existing['outro_start'] !== null) {
                                $outroStart = (int)$existing['outro_start'];
                            }
                            if (empty($chapters) && !empty($existing['chapters']) && $existing['chapters'] !== '[]') {
                                $chapters = is_string($existing['chapters']) ? json_decode($existing['chapters'], true) : $existing['chapters'];
                            }
                        }

                        DbHelper::saveEpisode([
                            'id' => $epId,
                            'show_id' => $manifest['show']['id'],
                            'season_number' => (int)$ep['season_number'],
                            'episode_number' => (int)$ep['episode_number'],
                            'title' => (string)($ep['title'] ?? ''),
                            'synopsis' => '',
                            'filepath' => $finalVideoPath,
                            'duration' => (int)($ep['probe']['duration'] ?? 0),
                            'size' => (int)$fileSize,
                            'file_mtime' => (int)$fileMtime,
                            'video_codec' => (string)($ep['probe']['video_codec'] ?? 'h264'),
                            'resolution' => (string)($ep['probe']['resolution'] ?? '1280x720'),
                            'fps' => (float)($ep['probe']['fps'] ?? 24.0),
                            'audio_tracks' => $audioTracks,
                            'subtitle_tracks' => $subTracks,
                            'thumbnail_path' => $thumbUrl,
                            'intro_start' => $introStart !== null ? (int)$introStart : null,
                            'intro_end' => $introEnd !== null ? (int)$introEnd : null,
                            'outro_start' => $outroStart !== null ? (int)$outroStart : null,
                            'chapters' => $chapters,
                        ]);

                        // Set pix_fmt and bit_depth
                        DbHelper::setEpisodeVideoFormat(
                            $epId,
                            $ep['probe']['pix_fmt'] ?? 'yuv420p',
                            (int)($ep['probe']['bit_depth'] ?? 8)
                        );

                        // Touched-only updates for intro/outro metadata columns under FOR UPDATE
                        $timingUpdates = [];
                        $timingParams = ['id' => $epId];
                        if (!empty($ep['timings']['intro_source']) && $ep['timings']['intro_source'] !== 'none') {
                            $timingUpdates[] = 'intro_source = :intro_source, intro_checked_at = CURRENT_TIMESTAMP';
                            $timingParams['intro_source'] = $ep['timings']['intro_source'];
                        }
                        if (!empty($ep['timings']['outro_source']) && $ep['timings']['outro_source'] !== 'none') {
                            $timingUpdates[] = 'outro_source = :outro_source, outro_checked_at = CURRENT_TIMESTAMP';
                            $timingParams['outro_source'] = $ep['timings']['outro_source'];
                        }
                        if (isset($ep['timings']['outro_end']) && $ep['timings']['outro_end'] !== null) {
                            $timingUpdates[] = 'outro_end = :outro_end';
                            $timingParams['outro_end'] = (int)$ep['timings']['outro_end'];
                        }
                        if (!empty($timingUpdates)) {
                            $db->prepare("UPDATE episodes SET " . implode(', ', $timingUpdates) . " WHERE id = :id")->execute($timingParams);
                        }
                    }
                });
            } catch (Throwable $dbError) {
                // On DB failure: rollback published folder if we just staged it (do not touch other jobs)
                if (!$isRecoveredFromCrash) {
                    self::safeRecursiveRemove($finalDestination, $preparedBase, $packageId);
                }
                if (is_file($journalFile)) {
                    @unlink($journalFile);
                }
                throw $dbError;
            }

            // Sign published delivery receipt only when DB and filesystem caches are complete
            $receiptBody = [
                'schema_version' => 1,
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'status' => 'published',
                'published_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'destination_id' => $destinationId,
            ];

            $receipt = PreparedMediaPackage::signReceipt($receiptBody, $secret);

            // Persist durable receipt atomically
            self::writeAtomicJson($receiptFile, $receipt);

            if ($receiptPath !== null) {
                self::writeReceiptCopy($receiptPath, $receipt);
            }

            // Cleanup journal now that receipt is securely persisted
            if (is_file($journalFile)) {
                @unlink($journalFile);
            }

            return $receipt;
        } finally {
            if ($lockFp) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }
    }

    private static function writeReceiptCopy(string $receiptPath, array $receipt): void {
        $dir = dirname($receiptPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        self::writeAtomicJson($receiptPath, $receipt);
    }

    private static function writeAtomicJson(string $path, array $data): void {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $json) !== strlen($json)) {
            @unlink($tmp);
            throw new RuntimeException("Failed writing temporary JSON file: {$tmp}");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Failed committing atomic JSON file: {$path}");
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($path, 0644);
        }
    }

    private static function safeRecursiveRemove(string $path, string $expectedParent, string $expectedBasename): void {
        $realPath = realpath($path);
        $realParent = realpath($expectedParent);
        if ($realPath === false || $realParent === false) {
            return;
        }
        $normPath = rtrim(str_replace('\\', '/', $realPath), '/');
        $normParent = rtrim(str_replace('\\', '/', $realParent), '/');

        if (!str_starts_with($normPath, $normParent . '/')) {
            throw new RuntimeException("Refusing to remove path outside expected parent: {$normPath}");
        }
        if (basename($normPath) !== $expectedBasename) {
            throw new RuntimeException("Refusing to remove path with unexpected basename: {$normPath}");
        }
        self::removeDirTree($realPath);
    }

    private static function removeDirTree(string $dir): void {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') continue;
                self::removeDirTree($dir . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($dir);
    }

    private static function verifiedDestinationInventory(string $directory, string $expectedManifestSha): array {
        $actualManifestSha = hash_file('sha256', $directory . '/manifest.json');
        if (!is_string($actualManifestSha) || !hash_equals($expectedManifestSha, $actualManifestSha)) {
            throw new RuntimeException('Published destination manifest no longer matches the delivery');
        }
        // A replayed receipt can authorize source deletion: recheck every byte, not only file counts.
        $verified = PreparedMediaPackage::verify($directory);
        return $verified['files'];
    }

    private static function copyDirectory(string $src, string $dst): void {
        if (!is_dir($dst)) {
            @mkdir($dst, 0755, true);
        }
        $items = @scandir($src);
        if ($items === false) {
            throw new RuntimeException("Cannot read source directory: {$src}");
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $srcPath = $src . DIRECTORY_SEPARATOR . $item;
            $dstPath = $dst . DIRECTORY_SEPARATOR . $item;
            if (is_link($srcPath)) {
                throw new RuntimeException("Refusing to copy symlink: {$srcPath}");
            }
            if (is_dir($srcPath)) {
                self::copyDirectory($srcPath, $dstPath);
                if (PHP_OS_FAMILY !== 'Windows') {
                    @chmod($dstPath, 0755);
                }
            } else if (is_file($srcPath)) {
                if (!@copy($srcPath, $dstPath)) {
                    throw new RuntimeException("Failed copying file {$srcPath} to {$dstPath}");
                }
                if (PHP_OS_FAMILY !== 'Windows') {
                    @chmod($dstPath, 0644);
                }
            }
        }
    }

    /**
     * Fail-closed cache seeding for fonts and sidecar ASS subtitles.
     * Must complete successfully before a receipt can be issued.
     *
     * @param array $manifest Verified manifest
     * @param string $finalDestination Absolute path to published package root
     * @throws RuntimeException if any directory, font copy, complete marker, or sidecar cache write/verification fails
     */
    private static function seedCaches(array $manifest, string $finalDestination): void {
        foreach ($manifest['episodes'] as $ep) {
            $finalVideo = $finalDestination . '/' . $ep['video_path'];
            if (!is_file($finalVideo)) {
                throw new RuntimeException("Episode video file not found at destination: {$finalVideo}");
            }

            $fontsDir = SubtitleCache::fontsDir($finalVideo);
            if (!is_dir($fontsDir)) {
                if (!@mkdir($fontsDir, 0755, true) && !is_dir($fontsDir)) {
                    throw new RuntimeException("Failed to create fonts cache directory: {$fontsDir}");
                }
            }

            // Seed and verify each referenced font
            $fontList = is_array($ep['fonts'] ?? null) ? $ep['fonts'] : [];
            foreach ($fontList as $fontRelPath) {
                $srcFont = $finalDestination . '/' . $fontRelPath;
                if (!is_file($srcFont)) {
                    throw new RuntimeException("Referenced font file not found in package: {$srcFont}");
                }

                $expectedSize = (int)($manifest['files'][$fontRelPath]['size'] ?? filesize($srcFont));
                $expectedSha = (string)($manifest['files'][$fontRelPath]['sha256'] ?? hash_file('sha256', $srcFont));

                $dstFont = $fontsDir . '/' . basename($fontRelPath);
                $needsCopy = true;

                clearstatcache(true, $dstFont);
                if (is_file($dstFont) && filesize($dstFont) === $expectedSize) {
                    $existingSha = hash_file('sha256', $dstFont);
                    if (is_string($existingSha) && hash_equals($expectedSha, $existingSha)) {
                        $needsCopy = false;
                    }
                }

                if ($needsCopy) {
                    $tmpFont = $dstFont . '.tmp.' . bin2hex(random_bytes(6));
                    if (!@copy($srcFont, $tmpFont)) {
                        if (is_file($tmpFont)) @unlink($tmpFont);
                        throw new RuntimeException("Failed to copy font from {$srcFont} to {$tmpFont}");
                    }
                    clearstatcache(true, $tmpFont);
                    $tmpSize = filesize($tmpFont);
                    $tmpSha = hash_file('sha256', $tmpFont);
                    if ($tmpSize !== $expectedSize || !is_string($tmpSha) || !hash_equals($expectedSha, $tmpSha)) {
                        @unlink($tmpFont);
                        throw new RuntimeException("Font copy integrity check failed for {$dstFont}");
                    }
                    if (!@rename($tmpFont, $dstFont)) {
                        @unlink($tmpFont);
                        throw new RuntimeException("Failed to atomically commit font file to {$dstFont}");
                    }
                    if (PHP_OS_FAMILY !== 'Windows') {
                        @chmod($dstFont, 0644);
                    }
                }

                clearstatcache(true, $dstFont);
                if (!is_file($dstFont) || filesize($dstFont) !== $expectedSize) {
                    throw new RuntimeException("Font cache file verification failed: {$dstFont}");
                }
            }

            // Atomically mark fonts as complete ONLY after all fonts for this episode succeed
            $completeMarker = $fontsDir . '/.complete';
            $needsMarker = true;
            clearstatcache(true, $completeMarker);
            if (is_file($completeMarker)) {
                $needsMarker = false;
            }

            if ($needsMarker) {
                $tmpMarker = $fontsDir . '/.complete.tmp.' . bin2hex(random_bytes(6));
                if (@file_put_contents($tmpMarker, '') === false) {
                    if (is_file($tmpMarker)) @unlink($tmpMarker);
                    throw new RuntimeException("Failed to write font cache complete marker tmp: {$tmpMarker}");
                }
                if (!@rename($tmpMarker, $completeMarker)) {
                    if (is_file($tmpMarker)) @unlink($tmpMarker);
                    throw new RuntimeException("Failed to commit font cache complete marker: {$completeMarker}");
                }
            }

            clearstatcache(true, $completeMarker);
            if (!is_file($completeMarker)) {
                throw new RuntimeException("Font cache complete marker is missing: {$completeMarker}");
            }

            // Seed sidecar ASS conversion cache
            $subTracks = is_array($ep['subtitle_tracks'] ?? null) ? $ep['subtitle_tracks'] : [];
            foreach ($subTracks as $st) {
                $assRelPath = $st['path'] ?? null;
                if (!is_string($assRelPath) || $assRelPath === '') {
                    continue;
                }
                $assFinalPath = $finalDestination . '/' . $assRelPath;
                if (!is_file($assFinalPath)) {
                    throw new RuntimeException("Referenced subtitle file not found: {$assFinalPath}");
                }
                $content = @file_get_contents($assFinalPath);
                if ($content === false) {
                    throw new RuntimeException("Failed to read subtitle file: {$assFinalPath}");
                }

                $cacheDir = SubtitleCache::dir();
                if (!is_dir($cacheDir)) {
                    if (!@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
                        throw new RuntimeException("Failed to create subtitle cache directory: {$cacheDir}");
                    }
                }

                $contentSha = hash('sha256', $content);
                $sidecarCacheFile = $cacheDir . '/' . md5($assFinalPath . '_' . $contentSha) . '.ass';
                $expectedLen = strlen($content);

                $needsWrite = true;
                clearstatcache(true, $sidecarCacheFile);
                if (is_file($sidecarCacheFile) && filesize($sidecarCacheFile) === $expectedLen) {
                    $existingHash = hash_file('sha256', $sidecarCacheFile);
                    if (is_string($existingHash) && hash_equals($contentSha, $existingHash)) {
                        $needsWrite = false;
                    }
                }

                if ($needsWrite) {
                    $tmpSidecar = $sidecarCacheFile . '.tmp.' . bin2hex(random_bytes(6));
                    $bytesWritten = @file_put_contents($tmpSidecar, $content);
                    if ($bytesWritten !== $expectedLen) {
                        if (is_file($tmpSidecar)) @unlink($tmpSidecar);
                        throw new RuntimeException("Failed writing full bytes for sidecar cache: {$sidecarCacheFile} (wrote {$bytesWritten} of {$expectedLen})");
                    }
                    clearstatcache(true, $tmpSidecar);
                    $tmpSha = hash_file('sha256', $tmpSidecar);
                    if (!is_string($tmpSha) || !hash_equals($contentSha, $tmpSha)) {
                        @unlink($tmpSidecar);
                        throw new RuntimeException("Sidecar cache hash verification failed for {$sidecarCacheFile}");
                    }
                    if (!@rename($tmpSidecar, $sidecarCacheFile)) {
                        if (is_file($tmpSidecar)) @unlink($tmpSidecar);
                        throw new RuntimeException("Failed to commit sidecar cache file: {$sidecarCacheFile}");
                    }
                    if (PHP_OS_FAMILY !== 'Windows') {
                        @chmod($sidecarCacheFile, 0644);
                    }
                }

                clearstatcache(true, $sidecarCacheFile);
                if (!is_file($sidecarCacheFile) || filesize($sidecarCacheFile) !== $expectedLen) {
                    throw new RuntimeException("Sidecar cache file verification failed: {$sidecarCacheFile}");
                }
            }
        }
    }
}

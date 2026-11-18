<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/FfmpegScanner.php';
require_once __DIR__ . '/SubtitleTranslator.php';
require_once __DIR__ . '/SubtitleCache.php';
require_once __DIR__ . '/IntroSync.php';
require_once __DIR__ . '/AudioIntroSync.php';
require_once __DIR__ . '/AudioOutroSync.php';
require_once __DIR__ . '/PreparedMediaPackage.php';

/**
 * Powerful Station Media Packager: prepares standalone, verified packages ready for server ingestion.
 */
class MediaStation {
    public const PROFILE = 'h264-aac-stereo-v1';

    /**
     * Prepare a standalone media package from a strict job specification.
     *
     * @param array $job Detailed job definition
     * @param string $outputRoot Destination directory where packages are placed
     * @param array $options Execution options
     * @return array Status and package metadata
     */
    public static function prepare(array $job, string $outputRoot, array $options = []): array {
        $cleanRoot = rtrim(str_replace('\\', '/', $outputRoot), '/');
        if ($cleanRoot === '') {
            throw new InvalidArgumentException("Output root path cannot be empty");
        }
        if (!is_dir($cleanRoot)) {
            if (!@mkdir($cleanRoot, 0777, true) && !is_dir($cleanRoot)) {
                throw new RuntimeException("Cannot create output root directory: {$cleanRoot}");
            }
        }

        $apply = !empty($options['apply']);
        $translate = !isset($options['translate']) || !empty($options['translate']);
        $analyzeIntros = !isset($options['analyze_intros']) || !empty($options['analyze_intros']);
        $translateUrl = $options['translate_url'] ?? (getenv('SUBTITLE_TRANSLATE_URL') ?: '');
        $timeoutSeconds = isset($options['timeout_seconds']) ? max(1, (int)$options['timeout_seconds']) : 21600;
        $introBudget = isset($options['intro_budget_seconds']) ? (int)$options['intro_budget_seconds'] : min(180, $timeoutSeconds);
        $progressCb = isset($options['progress']) && is_callable($options['progress']) ? $options['progress'] : null;
        $bitmapOcr = isset($options['bitmap_ocr']) && is_callable($options['bitmap_ocr']) ? $options['bitmap_ocr'] : null;
        $threads = isset($options['threads']) ? max(1, (int)$options['threads']) : 2;

        // Delivery secret for source ledger authentication (exact secret, no trim, >= 32 bytes)
        $secret = getenv('KURA_DELIVERY_SECRET');
        if ($secret === false || $secret === null) {
            $secret = $_ENV['KURA_DELIVERY_SECRET'] ?? '';
        }
        if ($secret !== '' && strlen($secret) < 32) {
            throw new InvalidArgumentException("KURA_DELIVERY_SECRET must be at least 32 bytes");
        }
        $hasSecret = ($secret !== '' && strlen($secret) >= 32);

        $report = function (string $phase, array $meta = []) use ($progressCb): void {
            if ($progressCb !== null) {
                $progressCb($phase, $meta);
            }
        };

        // Strict Job Validation
        if (empty($job['package_id']) || !is_string($job['package_id'])) {
            throw new InvalidArgumentException("Job must contain a valid string 'package_id'");
        }
        $packageId = trim($job['package_id']);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $packageId)) {
            throw new InvalidArgumentException("Invalid package_id format: '{$packageId}'");
        }

        $createdAt = !empty($job['created_at']) && is_string($job['created_at']) ? $job['created_at'] : gmdate('c');

        // Deterministic recipe hash for immutable job identity and replay verification
        $recipeData = [
            'analyze_intros' => (bool)$analyzeIntros,
            'job' => $job,
            'profile' => self::PROFILE,
            'translate' => (bool)$translate,
        ];
        $recipeHash = hash('sha256', PreparedMediaPackage::canonicalJson($recipeData));

        $show = $job['show'] ?? null;
        if (!is_array($show) || empty($show['id']) || empty($show['title'])) {
            throw new InvalidArgumentException("Job must contain a valid 'show' object with 'id' and 'title'");
        }
        $mediaType = (string)($show['media_type'] ?? 'anime');

        $episodes = $job['episodes'] ?? null;
        if (!is_array($episodes) || empty($episodes)) {
            throw new InvalidArgumentException("Job must contain at least one episode in 'episodes'");
        }

        // Validate episodes and check uniqueness
        $seenIds = [];
        $seenKeys = [];
        $validatedEpisodes = [];

        foreach ($episodes as $idx => $ep) {
            if (!is_array($ep)) {
                throw new InvalidArgumentException("Episode at index {$idx} must be an associative array");
            }
            $season = (int)($ep['season_number'] ?? 1);
            if ($season < 0) {
                throw new InvalidArgumentException("Invalid season_number in episode at index {$idx}");
            }
            if (!isset($ep['episode_number']) || !is_numeric($ep['episode_number'])) {
                throw new InvalidArgumentException("Missing or invalid episode_number in episode at index {$idx}");
            }
            $epNum = (int)$ep['episode_number'];
            if ($epNum < 0) {
                throw new InvalidArgumentException("Invalid episode_number in episode at index {$idx}");
            }

            $epKey = "{$season}_{$epNum}";
            if (isset($seenKeys[$epKey])) {
                throw new InvalidArgumentException("Duplicate episode found for season {$season} episode {$epNum}");
            }
            $seenKeys[$epKey] = true;

            $defaultId = sprintf('%s_S%d_E%d', $show['id'], $season, $epNum);
            $epId = trim((string)($ep['id'] ?? $defaultId));
            if ($epId === '') {
                $epId = $defaultId;
            }
            if (isset($seenIds[$epId])) {
                throw new InvalidArgumentException("Duplicate episode ID: '{$epId}'");
            }
            $seenIds[$epId] = true;

            $srcFile = (string)($ep['source_file'] ?? '');
            if ($srcFile === '') {
                throw new InvalidArgumentException("Episode '{$epId}' is missing source_file");
            }

            $canonPath = self::assertRegularAndNoSymlink($srcFile, "source_file in episode '{$epId}'");

            $validatedEpisodes[] = [
                'id' => $epId,
                'season_number' => $season,
                'episode_number' => $epNum,
                'title' => (string)($ep['title'] ?? "Episodio {$epNum}"),
                'source_file' => $srcFile,
                'canonical_file' => $canonPath,
                'timings' => is_array($ep['timings'] ?? null) ? $ep['timings'] : null,
                'probe' => is_array($ep['probe'] ?? null) ? $ep['probe'] : null,
            ];
        }

        // Validate optional assets
        $validatedAssets = [];
        if (!empty($job['assets']) && is_array($job['assets'])) {
            foreach (['poster', 'backdrop'] as $assetKey) {
                if (!empty($job['assets'][$assetKey])) {
                    $assetPath = (string)$job['assets'][$assetKey];
                    $canonAsset = self::assertRegularAndNoSymlink($assetPath, "asset '{$assetKey}'");
                    $validatedAssets[$assetKey] = [
                        'path' => $assetPath,
                        'canonical_path' => $canonAsset,
                    ];
                }
            }
        }

        // Compute baseline source inventory and ledger entries
        $sourceHashes = [];
        $sourceLedgerEntries = [];

        foreach ($validatedEpisodes as $vep) {
            $vf = $vep['canonical_file'];
            $vSize = (int)filesize($vf);
            $vHash = hash_file('sha256', $vf);
            $sourceHashes[$vf] = ['size' => $vSize, 'sha256' => $vHash];
            $sourceLedgerEntries[] = [
                'path' => $vf,
                'size' => $vSize,
                'sha256' => strtolower($vHash),
                'role' => 'video',
                'retire' => true,
                'episode_id' => $vep['id'],
            ];

            // Inspect potential text sidecar files in the same directory
            $vDir = dirname($vf);
            $vBase = pathinfo($vf, PATHINFO_FILENAME);
            $scandir = @scandir($vDir) ?: [];
            foreach ($scandir as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                if (!in_array($ext, SubtitleTranslator::SIDECAR_EXTENSIONS, true)) continue;

                $entryBase = pathinfo($entry, PATHINFO_FILENAME);
                if ($entryBase !== $vBase && !preg_match('/^' . preg_quote($vBase, '/') . '[\s\._\-]/i', $entryBase)) {
                    continue;
                }
                $scPath = $vDir . DIRECTORY_SEPARATOR . $entry;
                try {
                    $scCanon = self::assertRegularAndNoSymlink($scPath, "sidecar '{$entry}'");
                } catch (Throwable $e) {
                    continue;
                }
                if (!isset($sourceHashes[$scCanon])) {
                    $scSize = (int)filesize($scCanon);
                    $scHash = hash_file('sha256', $scCanon);
                    $sourceHashes[$scCanon] = ['size' => $scSize, 'sha256' => $scHash];
                    $sourceLedgerEntries[] = [
                        'path' => $scCanon,
                        'size' => $scSize,
                        'sha256' => strtolower($scHash),
                        'role' => 'subtitle',
                        'retire' => true,
                        'episode_id' => $vep['id'],
                    ];
                }
            }
        }

        foreach ($validatedAssets as $assetKey => $ass) {
            $af = $ass['canonical_path'];
            if (!isset($sourceHashes[$af])) {
                $aSize = (int)filesize($af);
                $aHash = hash_file('sha256', $af);
                $sourceHashes[$af] = ['size' => $aSize, 'sha256' => $aHash];
                $sourceLedgerEntries[] = [
                    'path' => $af,
                    'size' => $aSize,
                    'sha256' => strtolower($aHash),
                    'role' => 'asset',
                    'retire' => false,
                    'episode_id' => null,
                ];
            }
        }

        $packageDir = $cleanRoot . '/' . $packageId;
        $stateDir = $cleanRoot . '/.station-state';
        if (!is_dir($stateDir)) {
            @mkdir($stateDir, 0777, true);
        }
        $ledgerPath = $stateDir . '/' . $packageId . '.json';

        // Check if existing ready package matches this exact job for idempotent replay
        if (is_dir($packageDir)) {
            if (!file_exists($ledgerPath)) {
                throw new RuntimeException("Package directory exists but private source ledger is missing: {$packageDir}");
            }
            $existingLedgerRaw = @file_get_contents($ledgerPath);
            $existingLedger = $existingLedgerRaw ? json_decode($existingLedgerRaw, true) : null;
            if (!is_array($existingLedger) || ($existingLedger['status'] ?? '') !== 'ready') {
                throw new RuntimeException("Package directory exists with invalid or non-ready ledger: {$packageDir}");
            }

            // Verify delivery secret signature if secret is provided
            if ($hasSecret) {
                if (empty($existingLedger['signature'])) {
                    throw new RuntimeException("Existing package source ledger is unsigned; delivery secret requires signed ledger");
                }
                $existingWithoutSig = $existingLedger;
                unset($existingWithoutSig['signature']);
                $expectedSig = hash_hmac('sha256', "kura-source-ledger-v1\n" . PreparedMediaPackage::canonicalJson($existingWithoutSig), $secret);
                if (!hash_equals($expectedSig, (string)$existingLedger['signature'])) {
                    throw new RuntimeException("Existing package source ledger signature verification failed");
                }
            }

            // Verify recipe hash matches exact job and processing options
            if (!isset($existingLedger['recipe_hash']) || $existingLedger['recipe_hash'] !== $recipeHash) {
                throw new RuntimeException("Package ID {$packageId} already exists but recipe differs (job metadata or processing options changed)");
            }

            // Verify source files and baseline hashes
            $prevSources = [];
            foreach ($existingLedger['sources'] ?? [] as $ps) {
                $srcKey = $ps['path'] ?? $ps['canonical_path'] ?? null;
                if ($srcKey !== null) {
                    $prevSources[$srcKey] = $ps;
                }
            }
            foreach ($sourceHashes as $srcPath => $srcMeta) {
                if (!isset($prevSources[$srcPath])) {
                    throw new RuntimeException("Package ID {$packageId} already exists with different source files");
                }
                if ($prevSources[$srcPath]['size'] !== $srcMeta['size'] || strtolower($prevSources[$srcPath]['sha256']) !== strtolower($srcMeta['sha256'])) {
                    throw new RuntimeException("Package ID {$packageId} already exists but source file hashes have changed: {$srcPath}");
                }
            }

            // Verify manifest integrity
            $verifiedManifest = PreparedMediaPackage::verify($packageDir);
            $manifestSha = hash_file('sha256', $packageDir . '/manifest.json');
            if ($manifestSha !== ($existingLedger['manifest_sha256'] ?? '')) {
                throw new RuntimeException("Existing package manifest SHA-256 does not match ledger");
            }

            return [
                'status' => 'ready',
                'package_id' => $packageId,
                'package_dir' => $packageDir,
                'manifest_sha256' => $manifestSha,
                'source_ledger' => $ledgerPath,
                'source_ledger_signed' => !empty($existingLedger['signature']),
                'reused' => true,
            ];
        }

        // Phase 0: Probing sources and planning
        $report('probe', ['episodes_count' => count($validatedEpisodes)]);

        $sourceProbes = [];
        $planEpisodes = [];
        $blockedReason = null;

        foreach ($validatedEpisodes as $vep) {
            $epId = $vep['id'];
            $srcFile = $vep['canonical_file'];

            $probe = $vep['probe'] ?? null;
            if ($probe === null) {
                $probe = FfmpegScanner::probeVideo($srcFile, min(60, $timeoutSeconds));
            }
            $sourceProbes[$epId] = $probe;

            // Inspect video stream for HDR or exotic color primaries
            $unsupportedColor = self::checkUnsupportedColor($srcFile);
            if ($unsupportedColor !== null) {
                $blockedReason = "Unsupported video colorspace/HDR detected on episode '{$epId}': {$unsupportedColor}";
                break;
            }

            // Check subtitle tracks: bitmap PGS/VobSub handling
            $subTracks = $probe['subtitle_tracks'] ?? [];
            foreach ($subTracks as $st) {
                $codec = strtolower((string)($st['codec'] ?? ''));
                $isBitmap = !empty($st['is_bitmap']) || in_array($codec, SubtitleTranslator::BITMAP_CODECS, true);
                if ($isBitmap) {
                    if ($bitmapOcr !== null) {
                        $ocrRes = $bitmapOcr($srcFile, $st);
                        if (!is_array($ocrRes) || empty($ocrRes['srt']) || empty($ocrRes['language'])) {
                            $blockedReason = "Bitmap subtitle track #{$st['track_number']} on episode '{$epId}' rejected by bitmap_ocr callback";
                            break 2;
                        }
                    } else {
                        $blockedReason = "Bitmap subtitles detected (codec: {$codec}) on episode '{$epId}'; OCR capability missing";
                        break 2;
                    }
                }
            }

            // Check Spanish availability and translation eligibility
            $hasSpanish = SubtitleTranslator::hasSpanishSubtitles($srcFile, $probe);
            $engTrack = SubtitleTranslator::findEnglishSubtitleTrack($srcFile, $probe);
            $needsTranslation = (!$hasSpanish && $engTrack !== null);

            if ($needsTranslation && $translate) {
                if (empty($translateUrl)) {
                    $blockedReason = "Spanish subtitles missing for English track on episode '{$epId}' and SUBTITLE_TRANSLATE_URL is not configured";
                    break;
                }
                try {
                    SubtitleTranslator::validateLocalUrl($translateUrl);
                } catch (Throwable $e) {
                    $blockedReason = "Invalid local translation URL: " . $e->getMessage();
                    break;
                }
            }

            // Record dry-run plan
            $videoCompatible = (strtolower($probe['video_codec'] ?? '') === 'h264'
                && (int)($probe['bit_depth'] ?? 8) === 8
                && strtolower($probe['pix_fmt'] ?? '') === 'yuv420p');

            $planEpisodes[] = [
                'id' => $epId,
                'video_action' => $videoCompatible ? 'remux_copy' : 'transcode_libx264',
                'audio_tracks_count' => count($probe['audio_tracks'] ?? []),
                'subtitle_tracks_count' => count($subTracks),
                'needs_translation' => $needsTranslation && $translate,
            ];
        }

        // If blocked, write private ledger state and return blocked status
        if ($blockedReason !== null) {
            self::writeLedger($ledgerPath, [
                'schema_version' => 1,
                'package_id' => $packageId,
                'status' => 'blocked',
                'reason' => $blockedReason,
                'created_at' => $createdAt,
                'recipe_hash' => $recipeHash,
                'job' => $job,
                'sources' => $sourceLedgerEntries,
            ], $secret);
            return [
                'status' => 'blocked',
                'package_id' => $packageId,
                'package_dir' => $packageDir,
                'source_ledger' => $ledgerPath,
                'source_ledger_signed' => $hasSecret,
                'reason' => $blockedReason,
                'error' => $blockedReason,
            ];
        }

        // If dry-run (apply=false), record planned state and exit without mutating filesystem
        if (!$apply) {
            self::writeLedger($ledgerPath, [
                'schema_version' => 1,
                'package_id' => $packageId,
                'status' => 'planned',
                'created_at' => $createdAt,
                'recipe_hash' => $recipeHash,
                'job' => $job,
                'sources' => $sourceLedgerEntries,
            ], $secret);
            return [
                'status' => 'planned',
                'package_id' => $packageId,
                'package_dir' => $packageDir,
                'source_ledger' => $ledgerPath,
                'source_ledger_signed' => $hasSecret,
                'plan' => $planEpisodes,
            ];
        }

        // Acquire exclusive lock for execution
        $lockFile = $stateDir . '/' . $packageId . '.lock';
        $lockFp = @fopen($lockFile, 'c+');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp) fclose($lockFp);
            throw new RuntimeException("Another process is currently preparing package {$packageId}");
        }

        $stagingRoot = $cleanRoot . '/.station-stage';
        if (!is_dir($stagingRoot)) {
            @mkdir($stagingRoot, 0777, true);
        }
        $stagingDir = $stagingRoot . '/' . $packageId . '.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (!mkdir($stagingDir, 0777, true)) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            throw new RuntimeException("Cannot create temporary staging directory: {$stagingDir}");
        }

        @mkdir($stagingDir . '/media', 0777, true);
        @mkdir($stagingDir . '/subtitles', 0777, true);
        @mkdir($stagingDir . '/fonts', 0777, true);
        @mkdir($stagingDir . '/images', 0777, true);

        try {
            $manifestEpisodes = [];
            $outputProbes = [];
            $allTimings = [];
            $translationApplied = false;

            // Phase 1: Media processing (H264 + AAC + variants)
            $report('media', ['episodes_count' => count($validatedEpisodes)]);

            foreach ($validatedEpisodes as $vep) {
                $epId = $vep['id'];
                $srcFile = $vep['canonical_file'];
                $srcProbe = $sourceProbes[$epId];
                $sxxExx = sprintf('S%02dE%02d', $vep['season_number'], $vep['episode_number']);

                $mainRel = "media/{$sxxExx}.mp4";
                $mainAbs = "{$stagingDir}/{$mainRel}";

                $vCodec = strtolower((string)($srcProbe['video_codec'] ?? ''));
                $bitDepth = (int)($srcProbe['bit_depth'] ?? 8);
                $pixFmt = strtolower((string)($srcProbe['pix_fmt'] ?? ''));
                $isH264Compatible = ($vCodec === 'h264' || $vCodec === 'avc1') && $bitDepth === 8 && $pixFmt === 'yuv420p';

                $vArgs = $isH264Compatible
                    ? '-c:v copy'
                    : sprintf('-c:v libx264 -crf 20 -preset veryfast -pix_fmt yuv420p -threads %d', $threads);

                $audioTracks = $srcProbe['audio_tracks'] ?? [];
                $aArgs = [];

                if (empty($audioTracks)) {
                    $aArgs[] = '-an';
                } else {
                    foreach ($audioTracks as $aIdx => $at) {
                        $aArgs[] = sprintf('-map 0:a:%d', $aIdx);
                        $ac = strtolower((string)($at['codec'] ?? ''));
                        $ch = (int)($at['channels'] ?? 2);
                        if ($ac === 'aac' && $ch === 2) {
                            $aArgs[] = sprintf('-c:a:%d copy', $aIdx);
                        } else {
                            $aArgs[] = sprintf('-c:a:%d aac -ac 2 -b:a:%d 192k', $aIdx, $aIdx);
                        }
                        $lang = !empty($at['language']) ? $at['language'] : 'und';
                        $title = !empty($at['title']) ? $at['title'] : ($lang !== 'und' ? strtoupper($lang) : "Audio " . ($aIdx + 1));
                        $aArgs[] = sprintf('-metadata:s:a:%d language=%s', $aIdx, escapeshellarg($lang));
                        $aArgs[] = sprintf('-metadata:s:a:%d title=%s', $aIdx, escapeshellarg($title));
                        $isDef = !empty($at['disposition']['default']) || $aIdx === 0;
                        $aArgs[] = sprintf('-disposition:a:%d %s', $aIdx, $isDef ? 'default' : '0');
                    }
                }

                $cmd = sprintf(
                    '%s -nostdin -y -v error -i %s -map 0:v:0 %s %s -sn -map_chapters 0 -movflags +faststart %s',
                    FfmpegScanner::ffmpegBin(),
                    escapeshellarg($srcFile),
                    $vArgs,
                    implode(' ', $aArgs),
                    escapeshellarg($mainAbs)
                );

                $out = FfmpegScanner::executeBoundedCommand($cmd, $timeoutSeconds);
                if (!is_file($mainAbs) || filesize($mainAbs) === 0) {
                    throw new RuntimeException("FFmpeg failed to generate main video file {$mainRel} for episode '{$epId}'");
                }

                // Verify output video with ffprobe
                $outProbe = FfmpegScanner::probeVideo($mainAbs, min(60, $timeoutSeconds));
                if (strtolower((string)($outProbe['video_codec'] ?? '')) !== 'h264' || (int)($outProbe['bit_depth'] ?? 0) !== 8) {
                    throw new RuntimeException("Generated video is not H.264 8-bit for episode '{$epId}'");
                }
                foreach ($outProbe['audio_tracks'] ?? [] as $outAt) {
                    if (strtolower((string)($outAt['codec'] ?? '')) !== 'aac' || (int)($outAt['channels'] ?? 0) !== 2) {
                        throw new RuntimeException("Generated audio track is not AAC stereo for episode '{$epId}'");
                    }
                }
                $outputProbes[$epId] = $outProbe;

                // Per-audio non-default variants
                $numAudio = count($outProbe['audio_tracks'] ?? []);
                $audioVariants = [];

                if ($numAudio > 0) {
                    $audioVariants[] = ['track_number' => 0, 'path' => $mainRel];
                    for ($ti = 1; $ti < $numAudio; $ti++) {
                        $varRel = "media/{$sxxExx}.a{$ti}.mp4";
                        $varAbs = "{$stagingDir}/{$varRel}";

                        $varCmd = sprintf(
                            '%s -nostdin -y -v error -i %s -map 0:v:0 -map 0:a:%d -c:v copy -c:a copy -movflags +faststart %s',
                            FfmpegScanner::ffmpegBin(),
                            escapeshellarg($mainAbs),
                            $ti,
                            escapeshellarg($varAbs)
                        );
                        FfmpegScanner::executeBoundedCommand($varCmd, $timeoutSeconds);
                        if (!is_file($varAbs) || filesize($varAbs) === 0) {
                            throw new RuntimeException("Failed to generate audio variant {$varRel} for episode '{$epId}'");
                        }

                        $varProbe = FfmpegScanner::probeVideo($varAbs, min(30, $timeoutSeconds));
                        if (strtolower((string)($varProbe['video_codec'] ?? '')) !== 'h264' || count($varProbe['audio_tracks'] ?? []) !== 1) {
                            throw new RuntimeException("Audio variant verification failed for {$varRel}");
                        }

                        $audioVariants[] = ['track_number' => $ti, 'path' => $varRel];
                    }
                }

                // Phase 2: Subtitle processing (preserving ASS styles and fonts)
                $report('subtitles', ['episode_id' => $epId]);
                $manifestSubs = [];

                // 2.1 Embedded tracks
                foreach ($srcProbe['subtitle_tracks'] ?? [] as $st) {
                    $codec = strtolower((string)($st['codec'] ?? ''));
                    $isBitmap = !empty($st['is_bitmap']) || in_array($codec, SubtitleTranslator::BITMAP_CODECS, true);

                    if ($isBitmap) {
                        if ($bitmapOcr !== null) {
                            $ocrData = $bitmapOcr($srcFile, $st);
                            $extKey = 'ext' . count($manifestSubs);
                            $subRel = "subtitles/{$sxxExx}.{$extKey}." . ($ocrData['language'] ?? 'und') . ".ass";
                            $subAbs = "{$stagingDir}/{$subRel}";

                            $tmpSrt = $stagingDir . '/subtitles/' . $sxxExx . '.ocr.tmp.srt';
                            file_put_contents($tmpSrt, $ocrData['srt']);
                            self::convertSrtToAss($tmpSrt, $subAbs);
                            @unlink($tmpSrt);

                            $manifestSubs[] = [
                                'index' => $extKey,
                                'track_number' => count($manifestSubs),
                                'language' => (string)($ocrData['language'] ?? 'und'),
                                'title' => (string)($ocrData['title'] ?? 'OCR Subtitle'),
                                'codec' => 'ass',
                                'source' => 'external',
                                'path' => $subRel,
                            ];
                        }
                        continue;
                    }

                    $extKey = 'ext' . count($manifestSubs);
                    $lang = !empty($st['language']) ? $st['language'] : 'und';
                    $subRel = "subtitles/{$sxxExx}.{$extKey}.{$lang}.ass";
                    $subAbs = "{$stagingDir}/{$subRel}";

                    $extractCmd = sprintf(
                        '%s -nostdin -y -v error -i %s -map 0:s:%d %s',
                        FfmpegScanner::ffmpegBin(),
                        escapeshellarg($srcFile),
                        (int)$st['track_number'],
                        escapeshellarg($subAbs)
                    );
                    FfmpegScanner::executeBoundedCommand($extractCmd, min(60, $timeoutSeconds));

                    if (is_file($subAbs) && filesize($subAbs) > 0) {
                        $manifestSubs[] = [
                            'index' => $extKey,
                            'track_number' => count($manifestSubs),
                            'language' => $lang,
                            'title' => !empty($st['title']) ? $st['title'] : ($lang !== 'und' ? strtoupper($lang) : "Track " . (count($manifestSubs) + 1)),
                            'codec' => 'ass',
                            'source' => 'external',
                            'path' => $subRel,
                        ];
                    }
                }

                // 2.2 Text sidecars
                $vDir = dirname($srcFile);
                $vBase = pathinfo($srcFile, PATHINFO_FILENAME);
                $scandir = @scandir($vDir) ?: [];
                foreach ($scandir as $entry) {
                    if ($entry === '.' || $entry === '..') continue;
                    $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                    if (!in_array($ext, SubtitleTranslator::SIDECAR_EXTENSIONS, true)) continue;

                    $entryBase = pathinfo($entry, PATHINFO_FILENAME);
                    if ($entryBase !== $vBase && !preg_match('/^' . preg_quote($vBase, '/') . '[\s\._\-]/i', $entryBase)) {
                        continue;
                    }
                    $scPath = $vDir . DIRECTORY_SEPARATOR . $entry;
                    try {
                        $scPathCanon = self::assertRegularAndNoSymlink($scPath, "sidecar '{$entry}'");
                    } catch (Throwable $e) {
                        continue;
                    }

                    $extKey = 'ext' . count($manifestSubs);
                    $lang = 'und';
                    if (SubtitleTranslator::hasSpanishSidecar($scPathCanon)) {
                        $lang = 'spa';
                    } elseif (preg_match('/[\._\-](eng?|english)[\._\-]/i', $entry) || preg_match('/[\._\-](eng?|english)$/i', $entryBase)) {
                        $lang = 'eng';
                    }

                    $subRel = "subtitles/{$sxxExx}.{$extKey}.{$lang}.ass";
                    $subAbs = "{$stagingDir}/{$subRel}";

                    if ($ext === 'ass' || $ext === 'ssa') {
                        copy($scPathCanon, $subAbs);
                    } else {
                        self::convertSrtToAss($scPathCanon, $subAbs);
                    }

                    if (is_file($subAbs) && filesize($subAbs) > 0) {
                        $manifestSubs[] = [
                            'index' => $extKey,
                            'track_number' => count($manifestSubs),
                            'language' => $lang,
                            'title' => strtoupper($lang) . ' (Sidecar)',
                            'codec' => 'ass',
                            'source' => 'external',
                            'path' => $subRel,
                        ];
                    }
                }

                // 2.3 Translation (English -> Spanish) if requested and missing
                $hasSpaTrack = false;
                foreach ($manifestSubs as $ms) {
                    if (SubtitleTranslator::isSpanishLanguage($ms['language'], $ms['title'])) {
                        $hasSpaTrack = true;
                        break;
                    }
                }

                if (!$hasSpaTrack && $translate) {
                    $engTrack = SubtitleTranslator::findEnglishSubtitleTrack($srcFile, $srcProbe);
                    if ($engTrack !== null) {
                        $rawSrt = SubtitleTranslator::extractEnglishToSrt($srcFile, $engTrack, min(60, $timeoutSeconds));
                        $spaSrt = SubtitleTranslator::translateSrtContent(
                            $rawSrt,
                            $translateUrl,
                            null,
                            50,
                            min(120, $timeoutSeconds)
                        );

                        $extKey = 'ext' . count($manifestSubs);
                        $spaRel = "subtitles/{$sxxExx}.{$extKey}.spa.ass";
                        $spaAbs = "{$stagingDir}/{$spaRel}";
                        $tmpSrt = tempnam(sys_get_temp_dir(), 'kura_trans_');
                        file_put_contents($tmpSrt, $spaSrt);
                        self::convertSrtToAss($tmpSrt, $spaAbs);
                        @unlink($tmpSrt);

                        if (!is_file($spaAbs) || filesize($spaAbs) === 0) {
                            throw new RuntimeException("Failed to convert translated Spanish subtitle to ASS for episode '{$epId}'");
                        }

                        $manifestSubs[] = [
                            'index' => $extKey,
                            'track_number' => count($manifestSubs),
                            'language' => 'spa',
                            'title' => 'Español (Auto)',
                            'codec' => 'ass',
                            'source' => 'external',
                            'path' => $spaRel,
                        ];
                        $translationApplied = true;
                    }
                }

                // Phase 3: Font extraction
                $report('fonts', ['episode_id' => $epId]);
                $fontsRel = "fonts/{$sxxExx}";
                $fontsAbs = "{$stagingDir}/{$fontsRel}";

                $tmpFontDir = sys_get_temp_dir() . '/kura_fonts_' . getmypid() . '_' . bin2hex(random_bytes(4));
                @mkdir($tmpFontDir, 0777, true);
                $fontFinished = false;
                FfmpegScanner::extractFonts($srcFile, $tmpFontDir, min(60, $timeoutSeconds), $fontFinished);

                $manifestFonts = [];
                $scandirFonts = @scandir($tmpFontDir) ?: [];
                foreach ($scandirFonts as $fEntry) {
                    if ($fEntry === '.' || $fEntry === '..' || str_starts_with($fEntry, '.')) continue;
                    $fSrc = $tmpFontDir . '/' . $fEntry;
                    if (is_file($fSrc) && filesize($fSrc) > 0) {
                        if (!is_dir($fontsAbs)) {
                            @mkdir($fontsAbs, 0777, true);
                        }
                        $destFont = $fontsAbs . '/' . $fEntry;
                        copy($fSrc, $destFont);
                        $manifestFonts[] = "{$fontsRel}/{$fEntry}";
                    }
                }
                self::removeTree($tmpFontDir, sys_get_temp_dir());
                sort($manifestFonts);

                // Phase 4: Thumbnail generation
                $report('images', ['episode_id' => $epId]);
                $thumbRel = "images/{$sxxExx}.jpg";
                $thumbAbs = "{$stagingDir}/{$thumbRel}";
                $dur = (float)($outProbe['duration'] ?? 10.0);
                $seek = min(120.0, max(0.5, $dur / 2));

                if (!FfmpegScanner::extractThumbnail($srcFile, $thumbAbs, $seek, min(30, $timeoutSeconds))) {
                    // Fallback to initial frames if 120s seek is past duration
                    FfmpegScanner::extractThumbnail($srcFile, $thumbAbs, 0.5, min(30, $timeoutSeconds));
                }
                if (!is_file($thumbAbs) || filesize($thumbAbs) === 0) {
                    throw new RuntimeException("Failed to generate thumbnail for episode '{$epId}'");
                }

                // Query video width and height for strict WxH resolution format
                $resCmd = sprintf(
                    '%s -v quiet -select_streams v:0 -show_entries stream=width,height -print_format json %s',
                    FfmpegScanner::ffprobeBin(),
                    escapeshellarg($mainAbs)
                );
                $resOut = FfmpegScanner::executeBoundedCommand($resCmd, 10, false);
                $resData = $resOut ? json_decode($resOut, true) : null;
                $w = (int)($resData['streams'][0]['width'] ?? 0);
                $h = (int)($resData['streams'][0]['height'] ?? 0);
                $outResolution = ($w > 0 && $h > 0) ? "{$w}x{$h}" : '640x360';

                $outFps = (float)($outProbe['fps'] ?? 0.0);
                if ($outFps <= 0) {
                    $outFps = 24.0;
                }
                $outDuration = (float)($outProbe['duration'] ?? 0.0);
                if ($outDuration <= 0) {
                    $outDuration = 1.0;
                }

                $manifestEpisodes[] = [
                    'id' => $epId,
                    'season_number' => $vep['season_number'],
                    'episode_number' => $vep['episode_number'],
                    'title' => $vep['title'],
                    'video_path' => $mainRel,
                    'probe' => [
                        'duration' => round($outDuration, 3),
                        'video_codec' => 'h264',
                        'pix_fmt' => 'yuv420p',
                        'bit_depth' => 8,
                        'audio_tracks' => $outProbe['audio_tracks'] ?? [],
                        'subtitle_tracks' => [],
                        'chapters' => $outProbe['chapters'] ?? [],
                        'resolution' => $outResolution,
                        'fps' => $outFps,
                    ],
                    'audio_variants' => $audioVariants,
                    'subtitle_tracks' => $manifestSubs,
                    'fonts' => $manifestFonts,
                    'thumbnail_path' => $thumbRel,
                    'timings' => [
                        'intro_start' => null,
                        'intro_end' => null,
                        'intro_source' => 'none',
                        'outro_start' => null,
                        'outro_end' => null,
                        'outro_source' => 'none',
                    ],
                ];
            }

            // Phase 5: Heavy Intro Analysis (chapters + AudioIntroSync/AudioOutroSync)
            if ($analyzeIntros) {
                $report('intros', ['episodes_count' => count($validatedEpisodes)]);
                try {
                    $allTimings = self::analyzeIntros(
                        $show['id'],
                        $validatedEpisodes,
                        $outputProbes,
                        $sourceProbes,
                        $introBudget
                    );
                } catch (Throwable $introEx) {
                    $introErr = "Intro analysis failed: " . $introEx->getMessage();
                    self::writeLedger($ledgerPath, [
                        'schema_version' => 1,
                        'package_id' => $packageId,
                        'status' => 'blocked',
                        'reason' => $introErr,
                        'created_at' => $createdAt,
                        'recipe_hash' => $recipeHash,
                        'job' => $job,
                        'sources' => $sourceLedgerEntries,
                    ], $secret);
                    return [
                        'status' => 'blocked',
                        'package_id' => $packageId,
                        'package_dir' => $packageDir,
                        'source_ledger' => $ledgerPath,
                        'source_ledger_signed' => $hasSecret,
                        'reason' => $introErr,
                        'error' => $introErr,
                    ];
                }

                foreach ($manifestEpisodes as &$me) {
                    $eid = $me['id'];
                    if (isset($allTimings[$eid])) {
                        $me['timings'] = $allTimings[$eid];
                    }
                }
                unset($me);
            }

            // Phase 6: Show Assets (poster and backdrop)
            $report('images', ['assets' => true]);
            $assetsManifest = [];
            $firstSxxExx = sprintf('S%02dE%02d', $validatedEpisodes[0]['season_number'], $validatedEpisodes[0]['episode_number']);
            $firstThumbAbs = "{$stagingDir}/images/{$firstSxxExx}.jpg";

            // Poster
            $posterRel = 'images/poster.jpg';
            $posterAbs = "{$stagingDir}/{$posterRel}";
            if (!empty($validatedAssets['poster']['canonical_path'])) {
                copy($validatedAssets['poster']['canonical_path'], $posterAbs);
            } elseif (is_file($firstThumbAbs)) {
                copy($firstThumbAbs, $posterAbs);
            }
            if (is_file($posterAbs)) {
                $assetsManifest['poster'] = $posterRel;
            }

            // Backdrop
            $backdropRel = 'images/backdrop.jpg';
            $backdropAbs = "{$stagingDir}/{$backdropRel}";
            if (!empty($validatedAssets['backdrop']['canonical_path'])) {
                copy($validatedAssets['backdrop']['canonical_path'], $backdropAbs);
            } elseif (is_file($firstThumbAbs)) {
                copy($firstThumbAbs, $backdropAbs);
            }
            if (is_file($backdropAbs)) {
                $assetsManifest['backdrop'] = $backdropRel;
            }

            // Verify source integrity before committing
            foreach ($sourceHashes as $srcPath => $baseMeta) {
                clearstatcache(true, $srcPath);
                $currSize = (int)@filesize($srcPath);
                $currHash = @hash_file('sha256', $srcPath);
                if ($currSize !== $baseMeta['size'] || $currHash !== $baseMeta['sha256']) {
                    throw new RuntimeException("Source file mutated during processing: {$srcPath}");
                }
            }

            // Clean up any empty directory before building inventory
            foreach (['fonts', 'subtitles', 'images', 'media'] as $sub) {
                $dir = $stagingDir . '/' . $sub;
                if (is_dir($dir)) {
                    $items = @scandir($dir) ?: [];
                    if (count($items) <= 2) {
                        @rmdir($dir);
                    }
                }
            }

            // Phase 7: Inventory & Manifest Writing
            $report('inventory', ['package_id' => $packageId]);

            $translationStep = 'not_requested';
            if ($translate) {
                $translationStep = 'complete';
            }

            $steps = [
                'media' => 'complete',
                'subtitles' => 'complete',
                'fonts' => 'complete',
                'images' => 'complete',
                'intros' => $analyzeIntros ? 'complete' : 'not_applicable',
                'translation' => $translationStep,
            ];

            $manifest = [
                'schema_version' => 1,
                'package_id' => $packageId,
                'profile' => self::PROFILE,
                'created_at' => $createdAt,
                'show' => [
                    'id' => $show['id'],
                    'title' => $show['title'],
                    'media_type' => $mediaType,
                ],
                'assets' => $assetsManifest,
                'episodes' => $manifestEpisodes,
                'steps' => $steps,
            ];

            $manifestSha = PreparedMediaPackage::writeManifest($stagingDir, $manifest);

            // Phase 8: Package verification
            $report('verify', ['package_id' => $packageId]);
            PreparedMediaPackage::verify($stagingDir);

            // Phase 9: Private source ledger writing (atomic, verified, signed if secret provided)
            self::writeLedger($ledgerPath, [
                'schema_version' => 1,
                'package_id' => $packageId,
                'status' => 'ready',
                'manifest_sha256' => $manifestSha,
                'created_at' => $createdAt,
                'recipe_hash' => $recipeHash,
                'job' => $job,
                'sources' => $sourceLedgerEntries,
            ], $secret);

            // Phase 10: Atomic promotion (READY only after ledger is published successfully)
            if (!@rename($stagingDir, $packageDir)) {
                throw new RuntimeException("Failed to atomically rename staging directory to {$packageDir}");
            }

            $report('complete', ['package_id' => $packageId, 'manifest_sha256' => $manifestSha]);

            return [
                'status' => 'ready',
                'package_id' => $packageId,
                'package_dir' => $packageDir,
                'manifest_sha256' => $manifestSha,
                'source_ledger' => $ledgerPath,
                'source_ledger_signed' => $hasSecret,
                'reused' => false,
            ];

        } catch (Throwable $e) {
            // Write failed state to private ledger for retryability without modifying source files
            self::writeLedger($ledgerPath, [
                'schema_version' => 1,
                'package_id' => $packageId,
                'status' => 'failed',
                'error' => $e->getMessage(),
                'created_at' => $createdAt,
                'recipe_hash' => $recipeHash,
                'job' => $job,
                'sources' => $sourceLedgerEntries,
            ], $secret);
            throw $e;
        } finally {
            if (is_dir($stagingDir)) {
                self::removeTree($stagingDir, $stagingRoot);
            }
            if ($lockFp) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }
    }

    /**
     * Inspect source video stream for unsupported HDR or exotic color primaries.
     */
    private static function checkUnsupportedColor(string $filepath): ?string {
        $cmd = sprintf(
            '%s -v quiet -select_streams v:0 -show_entries stream=color_space,color_transfer,color_primaries -print_format json %s',
            FfmpegScanner::ffprobeBin(),
            escapeshellarg($filepath)
        );
        $out = FfmpegScanner::executeBoundedCommand($cmd, 10, false);
        if (!$out) return null;

        $data = json_decode($out, true);
        $st = $data['streams'][0] ?? [];
        $cs = strtolower((string)($st['color_space'] ?? ''));
        $ct = strtolower((string)($st['color_transfer'] ?? ''));
        $cp = strtolower((string)($st['color_primaries'] ?? ''));

        // Flag HDR transfer curves and wide gamuts
        if (str_contains($ct, 'smpte2084') || str_contains($ct, 'arib-std-b67') || str_contains($ct, 'hlg') || str_contains($ct, 'pq')) {
            return "HDR transfer ({$ct})";
        }
        if (str_contains($cp, 'bt2020') || str_contains($cp, 'dci-p3')) {
            return "Wide gamut ({$cp})";
        }
        if (str_contains($cs, 'bt2020')) {
            return "BT.2020 colorspace ({$cs})";
        }

        return null;
    }

    /**
     * Detect OP or ED boundaries from chapter markers using standard regex patterns.
     */
    public static function detectChapterTiming(array $chapters, string $type): ?array {
        foreach ($chapters as $ch) {
            $t = trim($ch['title'] ?? ($ch['tags']['title'] ?? ''));
            $st = (float)($ch['start_time'] ?? ($ch['start'] ?? 0));
            $et = (float)($ch['end_time'] ?? ($ch['end'] ?? 0));

            if ($type === 'op') {
                if (preg_match('/^(op|opening|intro|theme|opening\s*theme)$/i', $t) ||
                    preg_match('/\b(opening|intro)\b/i', $t) ||
                    (preg_match('/\bop\b/i', $t) && !preg_match('/\b(episode|option)\b/i', $t))) {
                    return [
                        'start' => (int)round($st),
                        'end' => (int)round($et),
                    ];
                }
            } elseif ($type === 'ed') {
                if (preg_match('/^(ed|ending|outro|credits|ending\s*theme)$/i', $t) ||
                    preg_match('/\b(ending|outro|credits)\b/i', $t) ||
                    (preg_match('/\bed\b/i', $t) && !preg_match('/\b(edition|editor)\b/i', $t))) {
                    return [
                        'start' => (int)round($st),
                        'end' => (int)round($et),
                    ];
                }
            }
        }
        return null;
    }

    /**
     * Convert SRT format to standard ASS format via FFmpeg.
     */
    private static function convertSrtToAss(string $srtPath, string $assPath): void {
        $cmd = sprintf(
            '%s -nostdin -y -v error -i %s %s',
            FfmpegScanner::ffmpegBin(),
            escapeshellarg($srtPath),
            escapeshellarg($assPath)
        );
        FfmpegScanner::executeBoundedCommand($cmd, 30);
    }

    /**
     * Heavy intro analysis combining chapters with isolated AudioIntroSync and AudioOutroSync passes.
     * Uses Database::withConnection to run isolated SQLite passes without opening configured databases.
     */
    private static function analyzeIntros(
        string $showId,
        array $validatedEpisodes,
        array $outputProbes,
        array $sourceProbes,
        int $budgetSeconds
    ): array {
        $timings = [];
        foreach ($validatedEpisodes as $vep) {
            $epId = $vep['id'];
            $epTimings = $vep['timings'] ?? [];
            $ch = $sourceProbes[$epId]['chapters'] ?? [];

            $introStart = isset($epTimings['intro_start']) ? (int)$epTimings['intro_start'] : null;
            $introEnd = isset($epTimings['intro_end']) ? (int)$epTimings['intro_end'] : null;
            $introSource = $epTimings['intro_source'] ?? 'none';

            $outroStart = isset($epTimings['outro_start']) ? (int)$epTimings['outro_start'] : null;
            $outroEnd = isset($epTimings['outro_end']) ? (int)$epTimings['outro_end'] : null;
            $outroSource = $epTimings['outro_source'] ?? 'none';

            if ($introStart === null && !empty($ch)) {
                $op = self::detectChapterTiming($ch, 'op');
                if ($op) {
                    $introStart = (int)round($op['start']);
                    $introEnd = (int)round($op['end']);
                    $introSource = 'chapters';
                }
            }
            if ($outroStart === null && !empty($ch)) {
                $ed = self::detectChapterTiming($ch, 'ed');
                if ($ed) {
                    $outroStart = (int)round($ed['start']);
                    $outroEnd = (int)round($ed['end']);
                    $outroSource = 'chapters';
                }
            }

            $timings[$epId] = [
                'intro_start' => $introStart,
                'intro_end' => $introEnd,
                'intro_source' => $introSource,
                'outro_start' => $outroStart,
                'outro_end' => $outroEnd,
                'outro_source' => $outroSource,
            ];
        }

        // Check if any episode can benefit from AudioIntroSync / AudioOutroSync
        $needsAudioAnalysis = false;
        foreach ($validatedEpisodes as $vep) {
            $epId = $vep['id'];
            $dur = (float)($outputProbes[$epId]['duration'] ?? $sourceProbes[$epId]['duration'] ?? 0);
            if ($dur > 120.0 && ($timings[$epId]['intro_source'] === 'none' || $timings[$epId]['outro_source'] === 'none')) {
                $needsAudioAnalysis = true;
                break;
            }
        }

        if (!$needsAudioAnalysis) {
            return $timings;
        }

        // Set up isolated SQLite in-memory database
        $sqlite = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $sqlite->exec('CREATE TABLE episodes (
            id TEXT PRIMARY KEY, show_id TEXT, season_number INT, episode_number INT, duration REAL,
            filepath TEXT, intro_start INT, intro_end INT, outro_start INT, outro_end INT,
            intro_source TEXT, intro_checked_at TEXT, outro_source TEXT, outro_checked_at TEXT,
            chapters TEXT, audio_tracks TEXT, subtitle_tracks TEXT
        )');
        $sqlite->exec('CREATE TABLE show_seasons (show_id TEXT, season_number INT, mal_map TEXT, PRIMARY KEY (show_id, season_number))');

        $insEp = $sqlite->prepare('INSERT INTO episodes (
            id, show_id, season_number, episode_number, duration, filepath,
            intro_start, intro_end, outro_start, outro_end, intro_source, intro_checked_at,
            outro_source, outro_checked_at, chapters, audio_tracks, subtitle_tracks
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

        $insSeason = $sqlite->prepare('INSERT OR IGNORE INTO show_seasons (show_id, season_number, mal_map) VALUES (?, ?, ?)');

        foreach ($validatedEpisodes as $vep) {
            $epId = $vep['id'];
            $dur = (float)($outputProbes[$epId]['duration'] ?? $sourceProbes[$epId]['duration'] ?? 0);
            $insSeason->execute([$showId, $vep['season_number'], json_encode([])]);
            $insEp->execute([
                $epId,
                $showId,
                $vep['season_number'],
                $vep['episode_number'],
                $dur,
                $vep['canonical_file'],
                $timings[$epId]['intro_start'],
                $timings[$epId]['intro_end'],
                $timings[$epId]['outro_start'],
                $timings[$epId]['outro_end'],
                $timings[$epId]['intro_source'] !== 'none' ? $timings[$epId]['intro_source'] : null,
                null,
                $timings[$epId]['outro_source'] !== 'none' ? $timings[$epId]['outro_source'] : null,
                null,
                json_encode($sourceProbes[$epId]['chapters'] ?? []),
                json_encode($outputProbes[$epId]['audio_tracks'] ?? []),
                json_encode([]),
            ]);
        }

        // Run isolated computation via Database::withConnection without opening configured DB
        Database::withConnection($sqlite, function() use ($showId, $budgetSeconds, $sqlite, &$timings) {
            $introRes = AudioIntroSync::syncShow($showId, $budgetSeconds);
            if (!empty($introRes['error'])) {
                throw new RuntimeException("AudioIntroSync failed: " . $introRes['error']);
            }
            if (!empty($introRes['timed_out'])) {
                throw new RuntimeException("AudioIntroSync timed out");
            }

            $outroRes = AudioOutroSync::syncShow($showId, $budgetSeconds);
            if (!empty($outroRes['error'])) {
                throw new RuntimeException("AudioOutroSync failed: " . $outroRes['error']);
            }
            if (!empty($outroRes['timed_out'])) {
                throw new RuntimeException("AudioOutroSync timed out");
            }

            $stmt = $sqlite->prepare('SELECT id, intro_start, intro_end, intro_source, outro_start, outro_end, outro_source FROM episodes');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $eid = $row['id'];
                if (isset($timings[$eid])) {
                    if ($row['intro_source'] !== null && $row['intro_start'] !== null && $row['intro_end'] !== null) {
                        $timings[$eid]['intro_start'] = (int)$row['intro_start'];
                        $timings[$eid]['intro_end'] = (int)$row['intro_end'];
                        $timings[$eid]['intro_source'] = (string)$row['intro_source'];
                    }
                    if ($row['outro_source'] !== null && $row['outro_start'] !== null && $row['outro_end'] !== null) {
                        $timings[$eid]['outro_start'] = (int)$row['outro_start'];
                        $timings[$eid]['outro_end'] = (int)$row['outro_end'];
                        $timings[$eid]['outro_source'] = (string)$row['outro_source'];
                    }
                }
            }
        });

        return $timings;
    }

    /**
     * Safely write atomic private source ledger JSON outside the package directory.
     * Enforces exclusive temporary creation, byte count verification, flush, and atomic rename.
     * If secret is provided, computes HMAC signature over prefix and canonical JSON.
     */
    private static function writeLedger(string $ledgerPath, array $ledgerData, ?string $secret = null): void {
        $ledgerDir = dirname($ledgerPath);
        if (!is_dir($ledgerDir)) {
            if (!@mkdir($ledgerDir, 0777, true) && !is_dir($ledgerDir)) {
                throw new RuntimeException("Cannot create ledger directory: {$ledgerDir}");
            }
        }

        // Apply cryptographic signature if secret provided
        if ($secret !== null && $secret !== '') {
            if (strlen($secret) < 32) {
                throw new InvalidArgumentException("Delivery secret must be at least 32 bytes");
            }
            $ledgerWithoutSig = $ledgerData;
            unset($ledgerWithoutSig['signature']);
            $sigPayload = "kura-source-ledger-v1\n" . PreparedMediaPackage::canonicalJson($ledgerWithoutSig);
            $ledgerData['signature'] = hash_hmac('sha256', $sigPayload, $secret);
        }

        $json = json_encode($ledgerData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException("Failed to encode ledger data to JSON");
        }

        $tmp = $ledgerPath . '.' . getmypid() . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $fp = @fopen($tmp, 'xb');
        if (!$fp) {
            throw new RuntimeException("Failed to open exclusive temporary ledger file: {$tmp}");
        }

        $written = @fwrite($fp, $json);
        $flushed = @fflush($fp);
        $closed = @fclose($fp);

        if ($written !== strlen($json) || !$flushed || !$closed) {
            @unlink($tmp);
            throw new RuntimeException("Failed to write complete ledger payload to temporary file: {$tmp}");
        }

        if (!@rename($tmp, $ledgerPath)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to atomically rename ledger file from {$tmp} to {$ledgerPath}");
        }
    }

    /**
     * Detect whether a path is a Windows directory junction or reparse point.
     */
    public static function isWindowsJunction(string $path): bool {
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }
        if (preg_match('~^[a-zA-Z]:[/\\\\]?$~', $path)) {
            return false;
        }
        if (is_link($path)) {
            return true;
        }
        $rl = @readlink($path);
        if ($rl === false || $rl === '') {
            return false;
        }
        $normRl = strtolower(rtrim(str_replace('\\', '/', $rl), '/'));
        $normPath = strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        return $normRl !== $normPath;
    }

    /**
     * Assert that a path is a regular, readable file with no symlinks or junction components.
     */
    public static function assertRegularAndNoSymlink(string $path, string $field): string {
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidArgumentException("Path for {$field} cannot be empty or contain NUL bytes");
        }
        if (is_link($path)) {
            throw new InvalidArgumentException("Symlinks forbidden for {$field}: {$path}");
        }
        if (!file_exists($path) || !is_readable($path)) {
            throw new InvalidArgumentException("File not found or unreadable for {$field}: {$path}");
        }
        $canon = realpath($path);
        if ($canon === false) {
            throw new RuntimeException("Cannot resolve canonical path for {$field}: {$path}");
        }

        // Component-by-component traversal to reject any junction or symlink ancestors
        $cleanPath = str_replace('\\', '/', $path);
        $segments = explode('/', $cleanPath);
        $accum = '';
        foreach ($segments as $seg) {
            if ($seg === '') {
                $accum = '/';
                continue;
            }
            $accum = ($accum === '' || $accum === '/') ? $seg : $accum . '/' . $seg;
            if (preg_match('~^[a-zA-Z]:[/\\\\]?$~', $accum)) {
                continue;
            }
            if (file_exists($accum)) {
                if (is_link($accum)) {
                    throw new InvalidArgumentException("Symlink component forbidden for {$field}: {$accum}");
                }
                if (self::isWindowsJunction($accum)) {
                    throw new InvalidArgumentException("Junction component forbidden for {$field}: {$accum}");
                }
                $compReal = realpath($accum);
                if ($compReal !== false) {
                    $normReal = str_replace('\\', '/', $compReal);
                    $normAccum = rtrim($accum, '/');
                    if (strcasecmp(basename($normReal), basename($normAccum)) !== 0) {
                        throw new InvalidArgumentException("Junction or divergent component forbidden for {$field}: {$accum}");
                    }
                }
            }
        }

        if (!is_file($canon)) {
            throw new InvalidArgumentException("Target must be a regular file for {$field}: {$path}");
        }

        return $canon;
    }

    /**
     * Recursively delete directory contents without following symlinks or junctions.
     * Deletes only within $allowedParent (if provided) and unlinks links/junctions directly
     * without recursing into target directories outside the staging tree.
     */
    public static function removeTree(string $dir, ?string $allowedParent = null): void {
        if (!file_exists($dir)) {
            return;
        }

        $normDir = str_replace('\\', '/', $dir);
        if ($allowedParent !== null) {
            $normParent = rtrim(str_replace('\\', '/', $allowedParent), '/');
            if (!str_starts_with($normDir, $normParent . '/') && $normDir !== $normParent) {
                throw new RuntimeException("removeTree rejected: {$normDir} is outside allowed parent {$normParent}");
            }
        }

        if (is_link($dir) || self::isWindowsJunction($dir)) {
            if (PHP_OS_FAMILY === 'Windows') {
                if (!@rmdir($dir)) {
                    @unlink($dir);
                }
            } else {
                @unlink($dir);
            }
            return;
        }

        if (!is_dir($dir)) {
            @unlink($dir);
            return;
        }

        $items = @scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $itemPath = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($itemPath) || self::isWindowsJunction($itemPath)) {
                if (PHP_OS_FAMILY === 'Windows') {
                    if (!@rmdir($itemPath)) {
                        @unlink($itemPath);
                    }
                } else {
                    @unlink($itemPath);
                }
            } elseif (is_dir($itemPath)) {
                self::removeTree($itemPath, $allowedParent);
            } else {
                @unlink($itemPath);
            }
        }

        @rmdir($dir);
    }
}

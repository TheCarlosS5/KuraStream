<?php
/**
 * Test suite for StationQueue:
 * - Durable queue initialization and directory structure
 * - Enqueue validation, identity hashing, and idempotency
 * - Dry-run non-mutating execution
 * - Claim with flock semantics and live process exclusive hold
 * - Multi-process concurrency race (two PHP subprocesses claim one job)
 * - Lease expired live flock protection (cannot steal live flock despite expired clock)
 * - Crash recovery (recovering job when flock released and lease expired)
 * - State transitions, blocked/failed handling, and explicit retry
 * - End-to-end workOnce pipeline (prepare -> deliver -> receipt -> retire)
 * - CLI station_queue.php commands (enqueue, status, work, retry)
 */

define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/services/StationQueue.php';
require_once __DIR__ . '/../php_backend/services/StationDelivery.php';
require_once __DIR__ . '/helpers/http_server.php';

echo "Running StationQueue tests...\n";

$tempBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_queue_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
mkdir($tempBase, 0755, true);

$secret = '12345678901234567890123456789012_secret_key_32_bytes_min';
putenv('KURA_DELIVERY_SECRET=' . $secret);

try {
    $queueDir = $tempBase . DIRECTORY_SEPARATOR . 'queue';
    $queue = new StationQueue($queueDir);

    // ------------------------------------------------------------------------
    // 1. Enqueue & Idempotency
    // ------------------------------------------------------------------------
    echo "  [1/7] Enqueue validation and idempotency...\n";

    $jobPayload1 = [
        'package_id' => 'job_test_001',
        'show' => ['id' => 'show_alpha', 'title' => 'Alpha Show'],
        'episodes' => [['id' => 'alpha_e1', 'season_number' => 1, 'episode_number' => 1]],
    ];

    // Enqueue new job
    $res1 = $queue->enqueue($jobPayload1);
    assert($res1['existing'] === false, 'New job is not existing');
    assert($res1['job_id'] === 'job_test_001', 'Job ID returned');
    assert($res1['status'] === 'pending', 'Status is pending');

    // Idempotent re-enqueue of exact same job
    $res2 = $queue->enqueue($jobPayload1);
    assert($res2['existing'] === true, 'Exact same job returns existing=true');
    assert($res2['job_id'] === 'job_test_001', 'Same job ID');

    // Reject same package_id with different payload
    $diffPayload = $jobPayload1;
    $diffPayload['show']['title'] = 'Changed Title';
    $diffCaught = false;
    try {
        $queue->enqueue($diffPayload);
    } catch (InvalidArgumentException $e) {
        $diffCaught = true;
    }
    assert($diffCaught, 'Different payload with same package_id rejected');

    // Reject invalid package_id
    $invalidIdCaught = false;
    try {
        $queue->enqueue(['package_id' => '../escaped_id']);
    } catch (InvalidArgumentException $e) {
        $invalidIdCaught = true;
    }
    assert($invalidIdCaught, 'Invalid package_id format rejected');

    // ------------------------------------------------------------------------
    // 2. Dry-run execution
    // ------------------------------------------------------------------------
    echo "  [2/7] Dry-run execution (0 writes, never claims)...\n";
    $dryRes = $queue->workOnce('station-pc1', $tempBase . '/out', ['apply' => false]);
    assert($dryRes['status'] === 'dry_run', 'Dry run returns dry_run status');
    assert($dryRes['next_pending_job'] === 'job_test_001', 'Identifies pending job');

    $statusCheck = $queue->status('job_test_001');
    assert($statusCheck['status'] === 'pending', 'Job remains pending during dry-run');
    assert($statusCheck['claimed_by'] === null, 'Job was not claimed');

    // ------------------------------------------------------------------------
    // 3. Claim with flock semantics
    // ------------------------------------------------------------------------
    echo "  [3/7] Claim with flock semantics...\n";
    $claimed = $queue->claim('station-pc1', 60);
    assert($claimed !== null, 'Job successfully claimed');
    assert($claimed['job_id'] === 'job_test_001', 'Claimed correct job ID');
    assert($claimed['status'] === 'processing', 'Status changed to processing');
    assert($claimed['claimed_by'] === 'station-pc1', 'Claimed by station-pc1');

    // Second claim while first worker holds lock: cannot claim
    $queue2 = new StationQueue($queueDir);
    $secondClaim = $queue2->claim('station-pc2', 60);
    assert($secondClaim === null, 'Second worker cannot claim active job');

    // Release claim
    $queue->finishClaim('job_test_001');

    // ------------------------------------------------------------------------
    // 4. Subprocess concurrency race (two PHP processes racing one job)
    // ------------------------------------------------------------------------
    echo "  [4/7] Subprocess concurrency race...\n";
    $jobPayloadRace = [
        'package_id' => 'job_race_001',
        'show' => ['id' => 'race_show', 'title' => 'Race Show'],
        'episodes' => [['id' => 'race_e1', 'season_number' => 1, 'episode_number' => 1]],
    ];
    $queue->enqueue($jobPayloadRace);

    // PHP snippet executed by each child process
    $childPhp = sprintf(
        'require "%s"; $q = new StationQueue("%s"); $c = $q->claim($argv[1], 30); echo json_encode($c ? $c["job_id"] : null); if ($c) { sleep(1); $q->finishClaim($c["job_id"]); }',
        addslashes(__DIR__ . '/../php_backend/services/StationQueue.php'),
        addslashes($queueDir)
    );

    $cmd1 = kura_php_command(['-r', $childPhp, 'worker_A']);
    $cmd2 = kura_php_command(['-r', $childPhp, 'worker_B']);

    $p1 = proc_open($cmd1, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open($cmd2, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);

    $out1 = stream_get_contents($pipes1[1]);
    $err1 = stream_get_contents($pipes1[2]);
    fclose($pipes1[1]);
    fclose($pipes1[2]);
    proc_close($p1);

    $out2 = stream_get_contents($pipes2[1]);
    $err2 = stream_get_contents($pipes2[2]);
    fclose($pipes2[1]);
    fclose($pipes2[2]);
    proc_close($p2);

    $val1 = json_decode(trim($out1), true);
    $val2 = json_decode(trim($out2), true);

    $winnerCount = ($val1 === 'job_race_001' ? 1 : 0) + ($val2 === 'job_race_001' ? 1 : 0);
    $nullCount = ($val1 === null ? 1 : 0) + ($val2 === null ? 1 : 0);

    assert($winnerCount === 1, "Exactly one subprocess wins the race (got A: {$out1}, B: {$out2})");
    assert($nullCount === 1, "The other subprocess receives null");

    // ------------------------------------------------------------------------
    // 5. Live flock cannot be stolen despite expired lease clock
    // ------------------------------------------------------------------------
    echo "  [5/7] Live flock cannot be stolen despite expired lease clock...\n";
    $jobPayloadLive = [
        'package_id' => 'job_live_001',
        'show' => ['id' => 'live_show', 'title' => 'Live Show'],
        'episodes' => [['id' => 'live_e1', 'season_number' => 1, 'episode_number' => 1]],
    ];
    $queue->enqueue($jobPayloadLive);

    $claimedLive = $queue->claim('station-live-holder', 60);
    assert($claimedLive !== null, 'Claimed job');
    $heldJobId = $claimedLive['job_id'];

    // Manually expire lease timestamp in the job JSON on disk
    $jobFile = $queueDir . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . $heldJobId . '.json';
    $jobData = json_decode(file_get_contents($jobFile), true);
    $jobData['lease_expires_at'] = time() - 3600; // 1 hour ago!
    file_put_contents($jobFile, json_encode($jobData));

    // Try to steal with another queue instance
    $thiefQueue = new StationQueue($queueDir);
    $stolen = $thiefQueue->claim('station-thief', 60);
    assert($stolen === null, 'Cannot steal job while original worker holds active live flock');

    // Now release lock from holder
    $queue->finishClaim($heldJobId);

    // ------------------------------------------------------------------------
    // 6. Crash recovery when flock is released and lease expired
    // ------------------------------------------------------------------------
    echo "  [6/7] Crash recovery after dead process releases flock...\n";
    // Now that the lock is released AND lease_expires_at is in the past:
    $recovered = $thiefQueue->claim('station-rescuer', 60);
    assert($recovered !== null, 'Crashed job successfully recovered');
    assert($recovered['job_id'] === $heldJobId, 'Recovered correct job ID');
    assert($recovered['claimed_by'] === 'station-rescuer', 'Claimed by rescuer');
    assert($recovered['attempts'] >= 2, 'Attempt counter incremented on recovery');

    $thiefQueue->finishClaim($heldJobId);

    // Status transitions & retry test
    $queue->transition($heldJobId, 'blocked', ['error' => 'Need admin review']);
    $blockedStatus = $queue->status($heldJobId);
    assert($blockedStatus['status'] === 'blocked', 'Status is blocked');

    // Blocked job cannot be claimed
    assert($queue->claim('station-any', 60) === null, 'Blocked job is not claimable');

    // Explicit retry restores to pending
    $retried = $queue->retry($heldJobId);
    assert($retried['status'] === 'pending', 'Retry sets status back to pending');
    assert($retried['error'] === null, 'Error cleared on retry');

    // ------------------------------------------------------------------------
    // 7. Full pipeline integration: Prepare -> Deliver -> Receipt -> Retire
    // ------------------------------------------------------------------------
    echo "  [7/7] Full pipeline workOnce integration...\n";

    $pipelineJobId = 'job_pipe_001';
    $managedSourcesDir = $tempBase . DIRECTORY_SEPARATOR . 'pipeline_sources';
    $outputDir = $tempBase . DIRECTORY_SEPARATOR . 'pipeline_output';
    $incomingDir = $tempBase . DIRECTORY_SEPARATOR . 'pipeline_incoming';
    $libraryDir = $tempBase . DIRECTORY_SEPARATOR . 'pipeline_library';
    $receiptsDir = $tempBase . DIRECTORY_SEPARATOR . 'pipeline_receipts';

    mkdir($managedSourcesDir, 0755, true);
    mkdir($outputDir, 0755, true);
    mkdir($incomingDir, 0755, true);
    mkdir($libraryDir, 0755, true);
    mkdir($receiptsDir, 0755, true);

    $pipeVideo = $managedSourcesDir . DIRECTORY_SEPARATOR . 'ep1_orig.mkv';
    $pipeSub = $managedSourcesDir . DIRECTORY_SEPARATOR . 'ep1_orig.ass';
    $pipePoster = $managedSourcesDir . DIRECTORY_SEPARATOR . 'poster_orig.jpg';
    $pipeNeighbor = $managedSourcesDir . DIRECTORY_SEPARATOR . 'neighbor_orig.mkv';

    file_put_contents($pipeVideo, "PIPELINE_SOURCE_VIDEO_CONTENT");
    file_put_contents($pipeSub, "[Script Info]\nPipeline Subtitle");
    file_put_contents($pipePoster, "PIPELINE_POSTER_IMAGE");
    file_put_contents($pipeNeighbor, "PIPELINE_NEIGHBOR_MEDIA");

    $pipeQueueDir = $tempBase . DIRECTORY_SEPARATOR . 'pipeline_queue';
    $pipeQueue = new StationQueue($pipeQueueDir);

    $pipeJob = [
        'package_id' => $pipelineJobId,
        'show' => ['id' => 'pipe_show', 'title' => 'Pipeline Show', 'media_type' => 'anime'],
        'episodes' => [[
            'id' => $pipelineJobId . '_S1_E1',
            'season_number' => 1,
            'episode_number' => 1,
            'source_file' => $pipeVideo,
        ]],
    ];
    $pipeQueue->enqueue($pipeJob);

    // Injected mock preparer that builds a valid compliant prepared package
    $preparer = function (array $job, string $outRoot, array $opts) use ($pipelineJobId, $tempBase, $pipeVideo, $pipeSub, $pipePoster): array {
        $pkgDir = $outRoot . DIRECTORY_SEPARATOR . $pipelineJobId;
        $mediaDir = $pkgDir . DIRECTORY_SEPARATOR . 'media';
        $subDir = $pkgDir . DIRECTORY_SEPARATOR . 'subtitles';
        $imgDir = $pkgDir . DIRECTORY_SEPARATOR . 'images';
        mkdir($mediaDir, 0755, true);
        mkdir($subDir, 0755, true);
        mkdir($imgDir, 0755, true);

        $outVideo = $mediaDir . DIRECTORY_SEPARATOR . 'S01E01.mp4';
        $outSub = $subDir . DIRECTORY_SEPARATOR . 'S01E01.spa.ass';
        $outImg = $imgDir . DIRECTORY_SEPARATOR . 'S01E01.jpg';

        file_put_contents($outVideo, "PREPARED_H264_VIDEO");
        file_put_contents($outSub, "[Script Info]\nTitle: Prepared");
        file_put_contents($outImg, "PREPARED_THUMBNAIL");

        $manifest = [
            'schema_version' => 1,
            'package_id' => $pipelineJobId,
            'profile' => 'h264-aac-stereo-v1',
            'created_at' => '2026-11-16T00:00:00Z',
            'show' => ['id' => 'pipe_show', 'title' => 'Pipeline Show', 'media_type' => 'anime'],
            'assets' => ['poster' => 'images/S01E01.jpg'],
            'steps' => [
                'media' => 'complete',
                'subtitles' => 'complete',
                'fonts' => 'complete',
                'images' => 'complete',
                'intros' => 'complete',
                'translation' => 'not_requested',
            ],
            'episodes' => [[
                'id' => $pipelineJobId . '_S1_E1',
                'season_number' => 1,
                'episode_number' => 1,
                'title' => 'Ep 1',
                'video_path' => 'media/S01E01.mp4',
                'probe' => [
                    'duration' => 60,
                    'video_codec' => 'h264',
                    'pix_fmt' => 'yuv420p',
                    'bit_depth' => 8,
                    'resolution' => '640x360',
                    'fps' => 24,
                    'audio_tracks' => [[
                        'track_number' => 0,
                        'codec' => 'aac',
                        'channels' => 2,
                        'language' => 'jpn',
                    ]],
                ],
                'audio_variants' => [[
                    'track_number' => 0,
                    'path' => 'media/S01E01.mp4',
                ]],
                'subtitle_tracks' => [[
                    'track_number' => 0,
                    'codec' => 'ass',
                    'source' => 'external',
                    'path' => 'subtitles/S01E01.spa.ass',
                ]],
                'fonts' => [],
                'thumbnail_path' => 'images/S01E01.jpg',
                'timings' => [
                    'intro_start' => null,
                    'intro_end' => null,
                    'outro_start' => null,
                    'outro_end' => null,
                ],
            ]],
            'files' => [
                'media/S01E01.mp4' => ['size' => filesize($outVideo), 'sha256' => hash_file('sha256', $outVideo)],
                'subtitles/S01E01.spa.ass' => ['size' => filesize($outSub), 'sha256' => hash_file('sha256', $outSub)],
                'images/S01E01.jpg' => ['size' => filesize($outImg), 'sha256' => hash_file('sha256', $outImg)],
            ],
        ];

        if (class_exists('PreparedMediaPackage') && method_exists('PreparedMediaPackage', 'writeManifest')) {
            $sha = PreparedMediaPackage::writeManifest($pkgDir, $manifest);
        } else {
            file_put_contents($pkgDir . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($manifest));
            $sha = hash_file('sha256', $pkgDir . DIRECTORY_SEPARATOR . 'manifest.json');
        }

        // Write private source ledger in exact bound location packageparent/.station-state/<package_id>.json
        $stateDir = $outRoot . DIRECTORY_SEPARATOR . '.station-state';
        if (!is_dir($stateDir)) {
            mkdir($stateDir, 0755, true);
        }
        $ledgerFile = $stateDir . DIRECTORY_SEPARATOR . $pipelineJobId . '.json';

        $ledger = [
            'schema_version' => 1,
            'package_id' => $pipelineJobId,
            'manifest_sha256' => $sha,
            'sources' => [
                [
                    'path' => $pipeVideo,
                    'sha256' => hash_file('sha256', $pipeVideo),
                    'size' => filesize($pipeVideo),
                    'role' => 'video',
                    'retire' => true,
                ],
                [
                    'path' => $pipeSub,
                    'sha256' => hash_file('sha256', $pipeSub),
                    'size' => filesize($pipeSub),
                    'role' => 'subtitle',
                    'retire' => true,
                ],
                [
                    'path' => $pipePoster,
                    'sha256' => hash_file('sha256', $pipePoster),
                    'size' => filesize($pipePoster),
                    'role' => 'asset',
                    'retire' => false,
                ],
            ],
        ];
        $sec = getenv('KURA_DELIVERY_SECRET');
        $ledger = StationDelivery::signLedger($ledger, $sec);
        file_put_contents($ledgerFile, json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return [
            'status' => 'ready',
            'package_dir' => $pkgDir,
            'manifest_sha256' => $sha,
            'source_ledger' => $ledgerFile,
        ];
    };

    $mockImporter = function (string $incomingPkg, string $lib, string $sec, array $opts) use ($pipelineJobId): array {
        $manifestFile = $incomingPkg . '/manifest.json';
        $manifestSha = hash_file('sha256', $manifestFile);
        return StationDelivery::signReceipt([
            'schema_version' => 1,
            'package_id' => $pipelineJobId,
            'manifest_sha256' => $manifestSha,
            'status' => 'published',
            'published_at' => '2026-11-16T12:00:00Z',
            'destination_id' => $opts['destination_id'] ?? 'dest_main_pipe',
        ], $sec);
    };

    $deliveryConfig = [
        'transport' => 'local',
        'incoming_root' => $incomingDir,
        'library_root' => $libraryDir,
        'destination_id' => 'dest_main_pipe',
        'receipt_dir' => $receiptsDir,
        'importer' => $mockImporter,
    ];

    file_put_contents($outputDir . '/neighbor.keep', 'keep this unrelated output');
    $pipeRes = $pipeQueue->workOnce('station-worker-1', $outputDir, [
        'apply' => true,
        'preparer' => $preparer,
        'delivery_config' => $deliveryConfig,
        'retire_sources' => true,
        'cleanup_package' => true,
        'managed_input_root' => $managedSourcesDir,
    ]);

    assert($pipeRes['status'] === 'completed', 'workOnce completed');
    assert($pipeRes['final_status'] === 'retired', 'Job transitioned all the way to retired');
    assert(($pipeQueue->status($pipelineJobId)['retirement']['package_cleaned'] ?? false) === true,
        'Queue records confirmed cleanup of the prepared working copy');
    assert(!is_dir($outputDir . '/' . $pipelineJobId), 'Only the delivered prepared working copy is removed');
    assert(is_file($outputDir . '/neighbor.keep'), 'Neighboring output is preserved');
    assert(is_file($outputDir . '/.station-state/' . $pipelineJobId . '.json'), 'Private source ledger is preserved');
    assert(is_file($outputDir . '/.station-state/.retirement-journals/' . $pipelineJobId . '.journal.json'),
        'Signed retirement journal survives package cleanup');

    // Verify disk states:
    // 1. Source video and subtitle unlinked
    assert(!file_exists($pipeVideo), 'Original video retired');
    assert(!file_exists($pipeSub), 'Original subtitle retired');
    // 2. Poster and neighbor preserved
    assert(file_exists($pipePoster), 'Shared poster preserved');
    assert(file_exists($pipeNeighbor), 'Neighbor file untouched');
    // 3. Receipt exists locally
    $savedReceiptFile = $receiptsDir . DIRECTORY_SEPARATOR . $pipelineJobId . '.receipt.json';
    assert(is_file($savedReceiptFile), 'Published receipt stored in receipt_dir');

    // ------------------------------------------------------------------------
    // CLI tests (station_queue.php)
    // ------------------------------------------------------------------------
    echo "  CLI integration tests...\n";
    $cliScript = __DIR__ . '/../php_backend/scripts/station_queue.php';

    // Test CLI status
    $cliCmd = kura_php_command([$cliScript, 'status', '--queue', $pipeQueueDir, '--job-id', $pipelineJobId]);
    $proc = proc_open($cliCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $cliOut = stream_get_contents($pipes[1]);
    $cliErr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    assert($code === 0, "CLI status returns exit 0 (got code {$code}, err: {$cliErr})");
    $cliData = json_decode($cliOut, true);
    assert($cliData['status'] === 'retired', 'CLI reports retired status');

    echo "  Invalid delivery configuration must fail before processing...\n";
    $invalidJsonConfig = $tempBase . '/invalid_delivery.json';
    file_put_contents($invalidJsonConfig, '{broken');
    foreach ([$tempBase . '/missing_delivery.json', $invalidJsonConfig, false, [], null] as $case => $invalidConfig) {
        $badQueue = new StationQueue($tempBase . '/bad_config_queue_' . $case);
        $badQueue->enqueue(['package_id' => 'bad_delivery_' . $case]);
        $prepareCalls = 0;
        $badResult = $badQueue->workOnce('config-test', $tempBase . '/bad_output', [
            'apply' => true,
            'delivery_config' => $invalidConfig,
            'retire_sources' => true,
            'preparer' => function () use (&$prepareCalls): array {
                $prepareCalls++;
                return ['status' => 'ready'];
            },
        ]);
        assert($badResult['status'] === 'failed', 'An explicitly invalid delivery config must never report completion');
        assert($prepareCalls === 0, 'Reject invalid delivery config before spending time processing media');
    }

    // ------------------------------------------------------------------------
    // CLI one-pass exit code tests (--once / without --watch)
    // ------------------------------------------------------------------------
    echo "  CLI one-pass work exit code tests...\n";

    $cleanupQueue = new StationQueue($tempBase . '/cleanup_without_retirement');
    $cleanupQueue->enqueue(['package_id' => 'invalid_cleanup_flags']);
    $unexpectedPreparation = false;
    $invalidCleanup = $cleanupQueue->workOnce('cleanup-test', $outputDir, [
        'apply' => true, 'cleanup_package' => true,
        'preparer' => function () use (&$unexpectedPreparation): array {
            $unexpectedPreparation = true;
            return ['status' => 'ready'];
        },
    ]);
    assert($invalidCleanup['status'] === 'failed' && !$unexpectedPreparation,
        'Cleanup without verified retirement must fail before processing');

    // Case A: failed job on invalid delivery config -> exit 1, prints JSON failed, persisted failed, no output media
    $cliFailQueueDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_fail_queue';
    $cliFailOutputDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_fail_output';
    mkdir($cliFailOutputDir, 0755, true);
    $cliFailQueue = new StationQueue($cliFailQueueDir);
    $failJobId = 'cli_job_fail_delivery';
    $cliFailQueue->enqueue([
        'package_id' => $failJobId,
        'show' => ['id' => 'show_fail', 'title' => 'Fail Show'],
        'episodes' => [['id' => 'fail_e1', 'season_number' => 1, 'episode_number' => 1]],
    ]);

    $missingConfig = $tempBase . DIRECTORY_SEPARATOR . 'nonexistent_delivery_config.json';
    $cliFailCmd = kura_php_command([
        $cliScript,
        'work',
        '--queue', $cliFailQueueDir,
        '--station', 'station-cli-fail',
        '--output', $cliFailOutputDir,
        '--apply',
        '--once',
        '--delivery-config', $missingConfig,
    ]);
    $procFail = proc_open($cliFailCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesFail);
    $outFail = stream_get_contents($pipesFail[1]);
    $errFail = stream_get_contents($pipesFail[2]);
    fclose($pipesFail[1]);
    fclose($pipesFail[2]);
    $exitFail = proc_close($procFail);

    assert($exitFail === 1, "CLI work must exit 1 on failure (got code {$exitFail}, err: {$errFail})");
    $dataFail = json_decode(trim($outFail), true);
    assert(is_array($dataFail), "CLI work must print valid JSON (got: {$outFail})");
    assert(($dataFail['status'] ?? '') === 'failed', "CLI work printed status must be 'failed'");
    assert(($dataFail['job_id'] ?? '') === $failJobId, "CLI work printed job_id must match");

    $persistedFail = $cliFailQueue->status($failJobId);
    assert(($persistedFail['status'] ?? '') === 'failed', "Persisted job status must be 'failed'");

    $failOutContents = array_diff(scandir($cliFailOutputDir), ['.', '..']);
    assert(empty($failOutContents), "No output media should be created when delivery config is invalid");

    // Case B: blocked job (bitmap subtitles without OCR callback, no transcoding) -> exit 2
    $cliBlockedQueueDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_blocked_queue';
    $cliBlockedOutputDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_blocked_output';
    $cliBlockedSourcesDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_blocked_sources';
    mkdir($cliBlockedOutputDir, 0755, true);
    mkdir($cliBlockedSourcesDir, 0755, true);

    $dummyVideo = $cliBlockedSourcesDir . DIRECTORY_SEPARATOR . 'dummy_blocked_video.mkv';
    file_put_contents($dummyVideo, "BLOCKED_TEST_DUMMY_VIDEO");

    $cliBlockedQueue = new StationQueue($cliBlockedQueueDir);
    $blockedJobId = 'cli_job_blocked_001';
    $cliBlockedQueue->enqueue([
        'package_id' => $blockedJobId,
        'show' => ['id' => 'show_block', 'title' => 'Blocked Show', 'media_type' => 'anime'],
        'episodes' => [[
            'id' => 'ep_block_1',
            'season_number' => 1,
            'episode_number' => 1,
            'source_file' => $dummyVideo,
            'probe' => [
                'duration' => 60,
                'video_codec' => 'h264',
                'pix_fmt' => 'yuv420p',
                'bit_depth' => 8,
                'resolution' => '640x360',
                'fps' => 24,
                'audio_tracks' => [[
                    'track_number' => 0,
                    'codec' => 'aac',
                    'channels' => 2,
                    'language' => 'jpn',
                ]],
                'subtitle_tracks' => [[
                    'track_number' => 0,
                    'codec' => 'hdmv_pgs_subtitle',
                    'is_bitmap' => true,
                ]],
            ],
        ]],
    ]);

    $cliBlockedCmd = kura_php_command([
        $cliScript,
        'work',
        '--queue', $cliBlockedQueueDir,
        '--station', 'station-cli-blocked',
        '--output', $cliBlockedOutputDir,
        '--apply',
        '--once',
    ]);
    $procBlocked = proc_open($cliBlockedCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesBlocked);
    $outBlocked = stream_get_contents($pipesBlocked[1]);
    $errBlocked = stream_get_contents($pipesBlocked[2]);
    fclose($pipesBlocked[1]);
    fclose($pipesBlocked[2]);
    $exitBlocked = proc_close($procBlocked);

    assert($exitBlocked === 2, "CLI work must exit 2 on blocked job (got code {$exitBlocked}, err: {$errBlocked})");
    $dataBlocked = json_decode(trim($outBlocked), true);
    assert(is_array($dataBlocked), "CLI work must print valid JSON on blocked job (got: {$outBlocked})");
    assert(($dataBlocked['status'] ?? '') === 'blocked', "CLI work printed status must be 'blocked'");
    assert(($dataBlocked['job_id'] ?? '') === $blockedJobId, "CLI work printed job_id must match");

    $persistedBlocked = $cliBlockedQueue->status($blockedJobId);
    assert(($persistedBlocked['status'] ?? '') === 'blocked', "Persisted job status must be 'blocked'");

    // Case C: idle queue (no jobs) -> exit 0
    $cliIdleQueueDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_idle_queue';
    $cliIdleOutputDir = $tempBase . DIRECTORY_SEPARATOR . 'cli_idle_output';
    mkdir($cliIdleOutputDir, 0755, true);
    new StationQueue($cliIdleQueueDir);

    $cliIdleCmd = kura_php_command([
        $cliScript,
        'work',
        '--queue', $cliIdleQueueDir,
        '--station', 'station-cli-idle',
        '--output', $cliIdleOutputDir,
        '--apply',
        '--once',
    ]);
    $procIdle = proc_open($cliIdleCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesIdle);
    $outIdle = stream_get_contents($pipesIdle[1]);
    $errIdle = stream_get_contents($pipesIdle[2]);
    fclose($pipesIdle[1]);
    fclose($pipesIdle[2]);
    $exitIdle = proc_close($procIdle);

    assert($exitIdle === 0, "CLI work must exit 0 when idle (got code {$exitIdle}, err: {$errIdle})");
    $dataIdle = json_decode(trim($outIdle), true);
    assert(is_array($dataIdle) && ($dataIdle['status'] ?? '') === 'idle', "CLI work printed status must be 'idle'");

    // Case D: dry run (no --apply) -> exit 0
    $cliDryCmd = kura_php_command([
        $cliScript,
        'work',
        '--queue', $cliFailQueueDir,
        '--station', 'station-cli-dry',
        '--output', $cliFailOutputDir,
        '--once',
    ]);
    $procDry = proc_open($cliDryCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesDry);
    $outDry = stream_get_contents($pipesDry[1]);
    $errDry = stream_get_contents($pipesDry[2]);
    fclose($pipesDry[1]);
    fclose($pipesDry[2]);
    $exitDry = proc_close($procDry);

    assert($exitDry === 0, "CLI work must exit 0 on dry run (got code {$exitDry}, err: {$errDry})");
    $dataDry = json_decode(trim($outDry), true);
    assert(is_array($dataDry) && ($dataDry['status'] ?? '') === 'dry_run', "CLI work printed status must be 'dry_run'");

    echo "All StationQueue tests passed!\n";
} finally {
    if (is_dir($tempBase)) {
        StationDelivery::removeDirectoryRecursive($tempBase);
    }
}

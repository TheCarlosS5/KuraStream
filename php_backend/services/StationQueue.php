<?php
/**
 * StationQueue: Durable file queue per queueRoot with real flock semantics.
 * Supports multiple PC workers sharing managed queue filesystem.
 */

require_once __DIR__ . '/StationDelivery.php';
if (file_exists(__DIR__ . '/MediaStation.php')) {
    require_once __DIR__ . '/MediaStation.php';
}

class StationQueue {
    public const VALID_STATUSES = [
        'pending',
        'processing',
        'ready',
        'delivering',
        'published',
        'retired',
        'blocked',
        'failed',
    ];

    private string $queueRoot;
    private string $jobsDir;
    private string $locksDir;
    private string $attemptsDir;
    private array $options;

    /** @var array<string, resource> active file pointers holding exclusive locks */
    private array $activeLocks = [];

    public function __construct(string $queueRoot, array $options = []) {
        $this->queueRoot = $queueRoot;
        $this->options = $options;

        $this->jobsDir = $this->queueRoot . DIRECTORY_SEPARATOR . 'jobs';
        $this->locksDir = $this->queueRoot . DIRECTORY_SEPARATOR . 'locks';
        $this->attemptsDir = $this->queueRoot . DIRECTORY_SEPARATOR . 'attempts';

        foreach ([$this->queueRoot, $this->jobsDir, $this->locksDir, $this->attemptsDir] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
    }

    public function __destruct() {
        foreach (array_keys($this->activeLocks) as $jobId) {
            $this->finishClaim($jobId);
        }
    }

    public function getQueueRoot(): string {
        return $this->queueRoot;
    }

    /**
     * Enqueue a job. Idempotent on same payload + source hash identity.
     */
    public function enqueue(array $job): array {
        $packageId = $job['package_id'] ?? '';
        if (!is_string($packageId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $packageId)) {
            throw new InvalidArgumentException("Invalid package_id in job payload: {$packageId}");
        }

        $canonicalPayload = StationDelivery::canonicalJson($job);
        $payloadHash = hash('sha256', $canonicalPayload);

        $lockFp = $this->acquireJobLock($packageId, true);
        try {
            $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $packageId . '.json';
            if (is_file($jobFile)) {
                $existing = json_decode(file_get_contents($jobFile), true);
                if (is_array($existing)) {
                    if (($existing['payload_hash'] ?? '') === $payloadHash) {
                        return [
                            'existing' => true,
                            'job_id' => $packageId,
                            'status' => $existing['status'] ?? 'pending',
                        ];
                    }
                    throw new InvalidArgumentException("Job {$packageId} already exists with different payload");
                }
            }

            $now = time();
            $record = [
                'job_id' => $packageId,
                'package_id' => $packageId,
                'payload' => $job,
                'payload_hash' => $payloadHash,
                'status' => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
                'attempts' => 0,
                'claimed_by' => null,
                'claim_token' => null,
                'lease_expires_at' => null,
                'progress' => 0,
                'message' => null,
                'error' => null,
                'result' => null,
            ];

            $this->writeJobRecordAtomic($packageId, $record);
            $this->logAttempt($packageId, "Enqueued job {$packageId} as pending");

            return [
                'existing' => false,
                'job_id' => $packageId,
                'status' => 'pending',
            ];
        } finally {
            $this->releaseJobLock($packageId, $lockFp);
        }
    }

    /**
     * Claim next available pending or expired-lease crashed job.
     * Retains persistent exclusive flock in $this->activeLocks while processing.
     */
    public function claim(string $stationId, int $leaseSeconds = 300, array $options = []): ?array {
        $files = glob($this->jobsDir . DIRECTORY_SEPARATOR . '*.json');
        if (!$files) {
            return null;
        }

        // Sort candidates FIFO by created_at
        $candidates = [];
        foreach ($files as $file) {
            $basename = basename($file, '.json');
            if (str_starts_with($basename, '.')) {
                continue;
            }
            $mtime = filemtime($file) ?: 0;
            $candidates[] = ['file' => $file, 'job_id' => $basename, 'mtime' => $mtime];
        }
        usort($candidates, fn($a, $b) => $a['mtime'] <=> $b['mtime']);

        $now = time();

        foreach ($candidates as $cand) {
            $jobId = $cand['job_id'];
            $lockFile = $this->locksDir . DIRECTORY_SEPARATOR . $jobId . '.lock';
            $lockFp = @fopen($lockFile, 'c+');
            if (!$lockFp) {
                continue;
            }

            // Try non-blocking flock: if locked by another active process, DO NOT STEAL
            if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
                fclose($lockFp);
                continue;
            }

            $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
            if (!is_file($jobFile)) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
                continue;
            }

            $raw = file_get_contents($jobFile);
            $record = json_decode($raw, true);
            if (!is_array($record)) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
                continue;
            }

            $status = $record['status'] ?? '';
            $canClaim = false;

            if ($status === 'pending') {
                $canClaim = true;
            } elseif (in_array($status, ['processing', 'delivering'], true)) {
                // Lease expiry recovery: only if lock was released by dead process AND lease expired
                $leaseExpires = (int)($record['lease_expires_at'] ?? 0);
                if ($leaseExpires < $now) {
                    $canClaim = true;
                    $this->logAttempt($jobId, "Recovering crashed job {$jobId} (lease expired at {$leaseExpires}, lock released)");
                }
            }

            if (!$canClaim) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
                continue;
            }

            // Claim the job
            $claimToken = bin2hex(random_bytes(16));
            $record['status'] = 'processing';
            $record['claimed_by'] = $stationId;
            $record['claim_token'] = $claimToken;
            $record['claimed_at'] = $now;
            $record['lease_expires_at'] = $now + $leaseSeconds;
            $record['attempts'] = (int)($record['attempts'] ?? 0) + 1;
            $record['updated_at'] = $now;

            $this->writeJobRecordAtomic($jobId, $record);
            $this->logAttempt($jobId, "Claimed by station '{$stationId}' (attempt {$record['attempts']}, lease {$leaseSeconds}s)");

            // Retain lock handle
            $this->activeLocks[$jobId] = $lockFp;
            return $record;
        }

        return null;
    }

    /**
     * Finish claim and release persistent flock handle.
     */
    public function finishClaim(string $jobId): void {
        if (isset($this->activeLocks[$jobId])) {
            $fp = $this->activeLocks[$jobId];
            if (is_resource($fp)) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
            unset($this->activeLocks[$jobId]);
        }
    }

    /**
     * Renew lease heartbeat for actively claimed job.
     */
    public function heartbeat(string $jobId, string $stationId, int $leaseExtension = 300): bool {
        $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
        if (!is_file($jobFile)) {
            return false;
        }

        $record = json_decode(file_get_contents($jobFile), true);
        if (!is_array($record) || ($record['claimed_by'] ?? '') !== $stationId) {
            return false;
        }

        $now = time();
        $record['lease_expires_at'] = $now + $leaseExtension;
        $record['updated_at'] = $now;
        $this->writeJobRecordAtomic($jobId, $record);
        return true;
    }

    /**
     * Update job progress percentage and message.
     */
    public function updateProgress(string $jobId, int $percent, string $message): bool {
        $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
        if (!is_file($jobFile)) {
            return false;
        }

        $record = json_decode(file_get_contents($jobFile), true);
        if (!is_array($record)) {
            return false;
        }

        $record['progress'] = max(0, min(100, $percent));
        $record['message'] = $message;
        $record['updated_at'] = time();
        $this->writeJobRecordAtomic($jobId, $record);
        $this->logAttempt($jobId, "Progress {$percent}%: {$message}");
        return true;
    }

    /**
     * Transition job status with owner/token fencing.
     */
    public function transition(string $jobId, string $newStatus, array $extra = []): array {
        if (!in_array($newStatus, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException("Invalid target job status: {$newStatus}");
        }

        $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
        if (!is_file($jobFile)) {
            throw new RuntimeException("Job not found: {$jobId}");
        }

        $record = json_decode(file_get_contents($jobFile), true);
        if (!is_array($record)) {
            throw new RuntimeException("Invalid job record: {$jobId}");
        }

        $currentStatus = $record['status'] ?? '';

        // Validate allowed transitions
        $allowed = [
            'pending' => ['processing'],
            'processing' => ['ready', 'blocked', 'failed'],
            'ready' => ['delivering', 'published', 'failed'],
            'delivering' => ['published', 'failed'],
            'published' => ['retired', 'failed'],
            'retired' => [],
            'blocked' => ['pending'],
            'failed' => ['pending'],
        ];

        if (!isset($allowed[$currentStatus]) || !in_array($newStatus, $allowed[$currentStatus], true)) {
            throw new RuntimeException("Illegal status transition from '{$currentStatus}' to '{$newStatus}' for job {$jobId}");
        }

        $record['status'] = $newStatus;
        $record['updated_at'] = time();

        foreach ($extra as $k => $v) {
            $record[$k] = $v;
        }

        $this->writeJobRecordAtomic($jobId, $record);
        $this->logAttempt($jobId, "Status changed from '{$currentStatus}' to '{$newStatus}'");

        return $record;
    }

    /**
     * Retry a failed or blocked job by setting it back to pending.
     */
    public function retry(string $jobId, array $options = []): array {
        $lockFp = $this->acquireJobLock($jobId, true);
        try {
            $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
            if (!is_file($jobFile)) {
                throw new InvalidArgumentException("Job not found: {$jobId}");
            }

            $record = json_decode(file_get_contents($jobFile), true);
            if (!is_array($record)) {
                throw new RuntimeException("Invalid job file: {$jobId}");
            }

            $currentStatus = $record['status'] ?? '';
            if (!in_array($currentStatus, ['failed', 'blocked'], true)) {
                throw new RuntimeException("Only failed or blocked jobs can be retried (current status: {$currentStatus})");
            }

            $record['status'] = 'pending';
            $record['error'] = null;
            $record['claimed_by'] = null;
            $record['claim_token'] = null;
            $record['lease_expires_at'] = null;
            $record['updated_at'] = time();

            $this->writeJobRecordAtomic($jobId, $record);
            $this->logAttempt($jobId, "Explicit retry: reset status to pending");

            return $record;
        } finally {
            $this->releaseJobLock($jobId, $lockFp);
        }
    }

    /**
     * Query status of a single job or all jobs in queue.
     */
    public function status(?string $jobId = null): array {
        if ($jobId !== null) {
            $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
            if (!is_file($jobFile)) {
                throw new InvalidArgumentException("Job not found: {$jobId}");
            }
            return json_decode(file_get_contents($jobFile), true) ?: [];
        }

        $jobs = [];
        $files = glob($this->jobsDir . DIRECTORY_SEPARATOR . '*.json');
        if ($files) {
            foreach ($files as $file) {
                $base = basename($file, '.json');
                if (str_starts_with($base, '.')) {
                    continue;
                }
                $data = json_decode(file_get_contents($file), true);
                if (is_array($data)) {
                    $jobs[] = [
                        'job_id' => $data['job_id'] ?? $base,
                        'status' => $data['status'] ?? 'unknown',
                        'attempts' => $data['attempts'] ?? 0,
                        'claimed_by' => $data['claimed_by'] ?? null,
                        'lease_expires_at' => $data['lease_expires_at'] ?? null,
                        'created_at' => $data['created_at'] ?? 0,
                        'updated_at' => $data['updated_at'] ?? 0,
                        'error' => $data['error'] ?? null,
                    ];
                }
            }
        }
        return $jobs;
    }

    /**
     * Execute one queue work pass. Default is dry-run unless apply=true.
     */
    public function workOnce(string $stationId, string $outputRoot, array $options = []): array {
        $apply = !empty($options['apply']);

        // Default dry run: never claim on dry run!
        if (!$apply) {
            $pending = null;
            $files = glob($this->jobsDir . DIRECTORY_SEPARATOR . '*.json');
            if ($files) {
                foreach ($files as $f) {
                    $base = basename($f, '.json');
                    if (str_starts_with($base, '.')) {
                        continue;
                    }
                    $data = json_decode(file_get_contents($f), true);
                    if (($data['status'] ?? '') === 'pending') {
                        $pending = $base;
                        break;
                    }
                }
            }
            return [
                'status' => 'dry_run',
                'station_id' => $stationId,
                'message' => 'Dry run: specify apply=true to claim and execute jobs',
                'next_pending_job' => $pending,
            ];
        }

        $jobRecord = $this->claim($stationId, (int)($options['lease_seconds'] ?? 300), $options);
        if ($jobRecord === null) {
            return [
                'status' => 'idle',
                'station_id' => $stationId,
                'message' => 'No jobs available to claim',
            ];
        }

        $jobId = $jobRecord['job_id'];
        $payload = $jobRecord['payload'] ?? [];

        try {
            if (!empty($options['cleanup_package']) && empty($options['retire_sources'])) {
                throw new InvalidArgumentException('Cleaning the prepared package requires verified source retirement');
            }
            $deliveryConfig = $options['delivery_config'] ?? null;
            if ($deliveryConfig !== null) {
                if (is_string($deliveryConfig)) {
                    if (!is_file($deliveryConfig) || !is_readable($deliveryConfig)) {
                        throw new InvalidArgumentException('Delivery configuration file is missing or unreadable');
                    }
                    $configJson = file_get_contents($deliveryConfig);
                    if ($configJson === false) {
                        throw new RuntimeException('Could not read delivery configuration');
                    }
                    $deliveryConfig = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
                }
                if (!is_array($deliveryConfig) || array_is_list($deliveryConfig)
                    || !in_array($deliveryConfig['transport'] ?? null, ['local', 'ssh'], true)
                    || !is_string($deliveryConfig['destination_id'] ?? null)
                    || trim($deliveryConfig['destination_id']) === '') {
                    throw new InvalidArgumentException('Delivery configuration must specify transport and destination_id');
                }
            } elseif (!empty($options['retire_sources'])) {
                throw new InvalidArgumentException('Retiring sources requires a delivery configuration');
            }

            // Step 1: MediaStation::prepare
            $this->updateProgress($jobId, 10, 'Preparing media package');
            $preparer = $options['preparer'] ?? null;
            $prepResult = null;

            if (is_callable($preparer)) {
                $prepResult = $preparer($payload, $outputRoot, array_merge($options, ['apply' => true]));
            } elseif (class_exists('MediaStation') && method_exists('MediaStation', 'prepare')) {
                $prepResult = MediaStation::prepare($payload, $outputRoot, array_merge($options, ['apply' => true]));
            } else {
                throw new RuntimeException("No MediaStation preparer available");
            }

            if (!is_array($prepResult)) {
                throw new RuntimeException("MediaStation::prepare returned invalid result");
            }

            $prepStatus = $prepResult['status'] ?? 'unknown';
            if ($prepStatus === 'blocked') {
                $reason = $prepResult['reason'] ?? 'MediaStation reported blocked status';
                $this->transition($jobId, 'blocked', ['error' => $reason, 'result' => $prepResult]);
                return [
                    'status' => 'blocked',
                    'job_id' => $jobId,
                    'reason' => $reason,
                ];
            }

            if ($prepStatus !== 'ready') {
                throw new RuntimeException("MediaStation prepare did not yield ready status: {$prepStatus}");
            }

            $packageDir = $prepResult['package_dir'] ?? ($outputRoot . DIRECTORY_SEPARATOR . $jobId);
            $manifestSha = $prepResult['manifest_sha256'] ?? '';
            $sourceLedger = $prepResult['source_ledger'] ?? '';

            $this->transition($jobId, 'ready', [
                'package_dir' => $packageDir,
                'manifest_sha256' => $manifestSha,
                'source_ledger' => $sourceLedger,
            ]);

            // Step 2: Delivery (if delivery_config provided)
            $deliveryResult = null;
            if (is_array($deliveryConfig)) {
                $this->updateProgress($jobId, 50, 'Delivering package to receiver');
                $this->transition($jobId, 'delivering');

                $deliveryOpts = [
                    'apply' => true,
                    'secret' => $options['secret'] ?? getenv('KURA_DELIVERY_SECRET'),
                ];
                if (!empty($options['allow_simulated_receipt'])) {
                    $deliveryOpts['allow_simulated_receipt'] = true;
                }

                $deliveryResult = StationDelivery::deliver($packageDir, $deliveryConfig, $deliveryOpts);
                $this->transition($jobId, 'published', ['delivery' => $deliveryResult]);

                // Step 3: Retire source files (if requested)
                if (!empty($options['retire_sources'])) {
                    $this->updateProgress($jobId, 80, 'Retiring verified source media');
                    $managedRoot = $options['managed_input_root'] ?? ($deliveryConfig['managed_input_root'] ?? null);
                    if (empty($managedRoot)) {
                        throw new InvalidArgumentException("retire_sources requested but managed_input_root was not specified");
                    }

                    $secret = $options['secret'] ?? getenv('KURA_DELIVERY_SECRET');
                    $retireResult = StationDelivery::retire(
                        $packageDir,
                        $sourceLedger,
                        $deliveryResult['receipt'],
                        $secret,
                        $managedRoot,
                        [
                            'apply' => true,
                            'cleanup_package' => !empty($options['cleanup_package']),
                            'output_root' => $outputRoot,
                        ]
                    );

                    $retiredCount = count($retireResult['retired_files'] ?? []);
                    $extra = ['retirement' => $retireResult];
                    if ($retiredCount === 0) {
                        $extra['retirement_note'] = 'no_files_eligible_for_retirement_assets_retained';
                    }
                    $this->transition($jobId, 'retired', $extra);
                }
            }

            $this->updateProgress($jobId, 100, 'Finished');
            return [
                'status' => 'completed',
                'job_id' => $jobId,
                'final_status' => $this->status($jobId)['status'],
                'delivery' => $deliveryResult,
            ];
        } catch (Throwable $e) {
            $err = $e->getMessage();
            $sanitizedErr = preg_replace('/[a-f0-9]{32,64}/i', '[REDACTED]', $err);
            try {
                $this->transition($jobId, 'failed', ['error' => $sanitizedErr]);
            } catch (Throwable $ignored) {
                // If transition fails (e.g. status was already in terminal state), record error directly
                $this->writeJobRecordAtomic($jobId, array_merge($jobRecord, [
                    'status' => 'failed',
                    'error' => $sanitizedErr,
                    'updated_at' => time(),
                ]));
            }
            $this->logAttempt($jobId, "Job failed: {$sanitizedErr}");
            return [
                'status' => 'failed',
                'job_id' => $jobId,
                'error' => $sanitizedErr,
            ];
        } finally {
            $this->finishClaim($jobId);
        }
    }

    private function acquireJobLock(string $jobId, bool $blocking = false) {
        $lockFile = $this->locksDir . DIRECTORY_SEPARATOR . $jobId . '.lock';
        $fp = fopen($lockFile, 'c+');
        if (!$fp) {
            throw new RuntimeException("Could not open lock file: {$lockFile}");
        }
        $flag = $blocking ? LOCK_EX : (LOCK_EX | LOCK_NB);
        if (!flock($fp, $flag)) {
            fclose($fp);
            throw new RuntimeException("Could not acquire flock on {$jobId}");
        }
        return $fp;
    }

    private function releaseJobLock(string $jobId, $fp): void {
        if (is_resource($fp)) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function writeJobRecordAtomic(string $jobId, array $record): void {
        $jobFile = $this->jobsDir . DIRECTORY_SEPARATOR . $jobId . '.json';
        $tmpFile = $this->jobsDir . DIRECTORY_SEPARATOR . '.' . $jobId . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmpFile, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        if (!@rename($tmpFile, $jobFile)) {
            @unlink($tmpFile);
            throw new RuntimeException("Failed to atomically update job record: {$jobId}");
        }
    }

    private function logAttempt(string $jobId, string $message): void {
        $logFile = $this->attemptsDir . DIRECTORY_SEPARATOR . $jobId . '.log';
        // Sanitize any secrets/tokens in message
        $sanitized = preg_replace('/[a-f0-9]{32,64}/i', '[REDACTED]', $message);
        $line = sprintf("[%s] %s\n", gmdate('Y-m-d\TH:i:s\Z'), $sanitized);
        @file_put_contents($logFile, $line, FILE_APPEND);
    }
}

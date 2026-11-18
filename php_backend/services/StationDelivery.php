<?php
/**
 * StationDelivery: Delivery and verified retirement of prepared media packages.
 *
 * Implements:
 * 1. StationDelivery::deliver(string $packageDir, array $config, array $options = []): array
 * 2. StationDelivery::retire(string $packageDir, string $ledgerPath, array $receipt, string $secret, string $managedSourceRoot, array $options = []): array
 */

require_once __DIR__ . '/PreparedMediaPackage.php';
if (file_exists(__DIR__ . '/PreparedMediaImporter.php')) {
    require_once __DIR__ . '/PreparedMediaImporter.php';
}

class StationDelivery {
    public const DEFAULT_TIMEOUT_SECONDS = 300;
    public const LEDGER_DOMAIN = "kura-source-ledger-v1\n";
    public const JOURNAL_DOMAIN = "kura-retirement-journal-v1\n";

    /**
     * Canonical JSON encoder with sorted keys (delegates to PreparedMediaPackage).
     */
    public static function canonicalJson(array $value): string {
        return PreparedMediaPackage::canonicalJson($value);
    }

    /**
     * Sign receipt body with HMAC-SHA256 (delegates to PreparedMediaPackage).
     */
    public static function signReceipt(array $body, string $secret): array {
        return PreparedMediaPackage::signReceipt($body, $secret);
    }

    /**
     * Verify receipt signature and structure (delegates to PreparedMediaPackage).
     */
    public static function verifyReceipt(array $receipt, string $secret): array {
        return PreparedMediaPackage::verifyReceipt($receipt, $secret);
    }

    /**
     * Validate relative POSIX path for package files (delegates to PreparedMediaPackage).
     */
    public static function validateRelativePath(string $path): string {
        return PreparedMediaPackage::validateRelativePath($path);
    }

    /**
     * Verify complete closure of a prepared package directory (delegates to PreparedMediaPackage).
     */
    public static function verifyPackage(string $packageDir): array {
        return PreparedMediaPackage::verify($packageDir);
    }

    /**
     * Sign a private source ledger using domain-prefixed canonical JSON HMAC-SHA256.
     */
    public static function signLedger(array $ledger, string $secret): array {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException("Delivery secret must be at least 32 bytes");
        }
        $withoutSig = $ledger;
        unset($withoutSig['signature']);
        $domainPrefixed = self::LEDGER_DOMAIN . PreparedMediaPackage::canonicalJson($withoutSig);
        $ledger['signature'] = hash_hmac('sha256', $domainPrefixed, $secret);
        return $ledger;
    }

    /**
     * Cryptographically verify a private source ledger HMAC signature.
     */
    public static function verifyLedger(array $ledger, string $secret): array {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException("Delivery secret must be at least 32 bytes");
        }
        if (!isset($ledger['signature']) || !is_string($ledger['signature']) || !preg_match('/^[0-9a-f]{64}$/', $ledger['signature'])) {
            throw new InvalidArgumentException("Ledger missing valid 64-character lowercase hex signature");
        }
        $withoutSig = $ledger;
        unset($withoutSig['signature']);
        $domainPrefixed = self::LEDGER_DOMAIN . PreparedMediaPackage::canonicalJson($withoutSig);
        $expectedSig = hash_hmac('sha256', $domainPrefixed, $secret);
        if (!hash_equals($expectedSig, $ledger['signature'])) {
            throw new InvalidArgumentException("Ledger cryptographic signature verification failed (tampered or untrusted ledger)");
        }
        return $withoutSig;
    }

    /**
     * Normalize directory separators to platform standard.
     */
    public static function normalizeSeparators(string $path): string {
        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    /**
     * Compare two paths for equality (case-insensitive on Windows ONLY).
     */
    public static function isPathEqual(string $pathA, string $pathB): bool {
        $normA = self::normalizeSeparators($pathA);
        $normB = self::normalizeSeparators($pathB);
        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp($normA, $normB) === 0;
        }
        return $normA === $normB;
    }

    /**
     * Check if a path is strictly inside a parent directory (case-insensitive on Windows ONLY).
     */
    public static function isPathContained(string $child, string $parentDir): bool {
        $normChild = self::normalizeSeparators($child);
        $normParent = rtrim(self::normalizeSeparators($parentDir), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp(substr($normChild, 0, strlen($normParent)), $normParent) === 0;
        }
        return str_starts_with($normChild, $normParent);
    }

    /**
     * Check if a path or any ancestor is a symlink or junction.
     */
    public static function hasSymlinkOrReparse(string $path, ?string $stopAtDir = null): bool {
        $realStop = $stopAtDir !== null ? (realpath($stopAtDir) ?: $stopAtDir) : null;
        $current = $path;
        while (true) {
            if (is_link($current)) {
                return true;
            }
            if ($realStop !== null && self::isPathEqual($current, $realStop)) {
                break;
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            if ($realStop !== null && strlen($parent) < strlen($realStop)) {
                break;
            }
            $current = $parent;
        }
        return false;
    }

    /**
     * Assert path is strictly contained inside boundary root without symlinks/traversal.
     */
    public static function assertContained(string $path, string $root, string $label = 'Path', bool $allowNonExistentLeaf = false): string {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot)) {
            throw new InvalidArgumentException("{$label} root does not exist or is not a directory: {$root}");
        }

        $trimmedRoot = rtrim($realRoot, DIRECTORY_SEPARATOR);
        if ($trimmedRoot === '' || preg_match('/^[a-zA-Z]:$/', $trimmedRoot)) {
            throw new InvalidArgumentException("{$label} root cannot be the filesystem root: {$root}");
        }

        $repoRoot = realpath(dirname(__DIR__, 2));
        if ($repoRoot !== false && $realRoot === $repoRoot) {
            throw new InvalidArgumentException("{$label} root cannot be the repository root: {$root}");
        }

        // Check lexical path for symlink or junction BEFORE calling realpath!
        if (is_link($path) || self::hasSymlinkOrReparse($path, $realRoot)) {
            throw new InvalidArgumentException("{$label} contains symlink or reparse point: {$path}");
        }

        $realPath = realpath($path);
        if ($realPath === false) {
            if ($allowNonExistentLeaf) {
                $parent = dirname($path);
                $realParent = realpath($parent);
                if ($realParent === false) {
                    throw new InvalidArgumentException("{$label} parent directory does not exist: {$parent}");
                }
                if (is_link($parent) || self::hasSymlinkOrReparse($parent, $realRoot)) {
                    throw new InvalidArgumentException("{$label} contains symlink or reparse point: {$parent}");
                }
                if (!self::isPathContained($realParent . DIRECTORY_SEPARATOR, $realRoot) && !self::isPathEqual($realParent, $realRoot)) {
                    throw new InvalidArgumentException("{$label} parent path {$parent} escapes boundary root {$realRoot}");
                }
                return $realParent . DIRECTORY_SEPARATOR . basename($path);
            }
            throw new InvalidArgumentException("{$label} path does not exist: {$path}");
        }

        if (self::hasSymlinkOrReparse($realPath, $realRoot)) {
            throw new InvalidArgumentException("{$label} contains symlink or reparse point: {$path}");
        }

        if (!self::isPathContained($realPath, $realRoot) && !self::isPathEqual($realPath, $realRoot)) {
            throw new InvalidArgumentException("{$label} path {$path} escapes boundary root {$realRoot}");
        }

        return $realPath;
    }

    /**
     * Validate user@host string strictly against option injection and control chars.
     */
    public static function validateUserHost(string $userHost): void {
        if (preg_match('/[\x00-\x1F\x7F]/', $userHost)) {
            throw new InvalidArgumentException("Control characters rejected in SSH user_host");
        }
        if (str_starts_with($userHost, '-')) {
            throw new InvalidArgumentException("Option injection rejected in SSH user_host");
        }
        if (!preg_match('/^(?:([a-zA-Z0-9_\-\.]+)\@)?([a-zA-Z0-9\.\-]+|\[[0-9a-fA-F:]+\])$/', $userHost)) {
            throw new InvalidArgumentException("Invalid SSH user_host specification: {$userHost}");
        }
    }

    /**
     * Escape an argument for a remote POSIX shell.
     */
    public static function escapePosixArg(string $arg): string {
        if (preg_match('/[\x00-\x1F\x7F]/', $arg)) {
            throw new InvalidArgumentException("Control characters forbidden in remote argument");
        }
        return "'" . str_replace("'", "'\\''", $arg) . "'";
    }

    /**
     * Validate remote POSIX absolute path.
     */
    public static function validateRemotePosixPath(string $path, string $label): void {
        if (!str_starts_with($path, '/')) {
            throw new InvalidArgumentException("{$label} must be an absolute POSIX path starting with /: {$path}");
        }
        if (preg_match('/[\x00-\x1F\x7F\r\n\t]/', $path) || str_contains($path, '\\')) {
            throw new InvalidArgumentException("{$label} contains invalid characters or backslashes: {$path}");
        }
        if (str_contains($path, '/../') || str_ends_with($path, '/..')) {
            throw new InvalidArgumentException("{$label} contains path traversal: {$path}");
        }
    }

    /**
     * Execute a process via proc_open with argv array and explicit timeout.
     */
    public static function runProcess(array $argv, int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS, ?string $cwd = null): array {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $proc = @proc_open($argv, $descriptors, $pipes, $cwd, null);
        if (!is_resource($proc)) {
            $bin = $argv[0] ?? 'process';
            throw new RuntimeException("Failed to spawn process: {$bin}");
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $start = microtime(true);

        while (true) {
            $status = proc_get_status($proc);
            $stdout .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);

            if (!$status['running']) {
                break;
            }

            if ((microtime(true) - $start) > $timeoutSeconds) {
                proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                throw new RuntimeException("Process timed out after {$timeoutSeconds}s");
            }

            usleep(10000);
        }

        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($proc);
        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /**
     * Deliver a prepared package to destination (local or ssh).
     */
    public static function deliver(string $packageDir, array $config, array $options = []): array {
        $apply = !empty($options['apply']);
        $secret = $options['secret'] ?? getenv('KURA_DELIVERY_SECRET');

        $manifest = self::verifyPackage($packageDir);
        $manifestPath = $packageDir . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifestSha = hash_file('sha256', $manifestPath);
        $packageId = $manifest['package_id'];

        $destinationId = $config['destination_id'] ?? '';
        if (empty($destinationId) || !is_string($destinationId)) {
            throw new InvalidArgumentException("destination_id is required in delivery config");
        }

        $transport = $config['transport'] ?? 'local';

        if ($transport === 'local') {
            return self::deliverLocal($packageDir, $manifestSha, $packageId, $config, $options, $apply, $secret);
        }

        if ($transport === 'ssh') {
            return self::deliverSsh($packageDir, $manifestSha, $packageId, $config, $options, $apply, $secret);
        }

        throw new InvalidArgumentException("Unsupported delivery transport: {$transport}");
    }

    private static function deliverLocal(string $packageDir, string $manifestSha, string $packageId, array $config, array $options, bool $apply, ?string $secret): array {
        $incomingRoot = $config['incoming_root'] ?? '';
        $libraryRoot = $config['library_root'] ?? '';
        $destinationId = $config['destination_id'];

        if (empty($incomingRoot) || empty($libraryRoot)) {
            throw new InvalidArgumentException("local transport requires incoming_root and library_root");
        }

        $finalIncoming = rtrim($incomingRoot, '/\\') . DIRECTORY_SEPARATOR . $packageId;

        // Dry-run mode: MUST NOT create any directories or files
        if (!$apply) {
            return [
                'status' => 'planned',
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'transport' => 'local',
                'destination_id' => $destinationId,
                'incoming_target' => $finalIncoming,
                'library_root' => $libraryRoot,
            ];
        }

        if (!is_string($secret) || strlen($secret) < 32) {
            throw new InvalidArgumentException("KURA_DELIVERY_SECRET must be set and >= 32 bytes for delivery");
        }

        if (!is_dir($incomingRoot)) {
            mkdir($incomingRoot, 0755, true);
        }

        $stageDir = rtrim($incomingRoot, '/\\') . DIRECTORY_SEPARATOR . '.stage_' . $packageId . '_' . bin2hex(random_bytes(6));
        mkdir($stageDir, 0755, true);

        try {
            self::copyDirectoryVerified($packageDir, $stageDir);
            self::verifyPackage($stageDir);

            if (file_exists($finalIncoming)) {
                try {
                    self::verifyPackage($finalIncoming);
                    $existingSha = hash_file('sha256', $finalIncoming . DIRECTORY_SEPARATOR . 'manifest.json');
                    if ($existingSha !== $manifestSha) {
                        throw new RuntimeException("Incoming collision: existing package at {$finalIncoming} differs");
                    }
                    self::removeDirectoryRecursive($stageDir);
                } catch (Exception $e) {
                    throw new RuntimeException("Incoming collision at {$finalIncoming}: " . $e->getMessage());
                }
            } else {
                if (!@rename($stageDir, $finalIncoming)) {
                    throw new RuntimeException("Failed to move staging directory to final incoming target {$finalIncoming}");
                }
            }

            // Run importer
            $receipt = null;
            if (!empty($config['importer']) && is_callable($config['importer'])) {
                $receipt = ($config['importer'])($finalIncoming, $libraryRoot, $secret, [
                    'apply' => true,
                    'destination_id' => $destinationId,
                ]);
            } elseif (class_exists('PreparedMediaImporter') && method_exists('PreparedMediaImporter', 'import')) {
                $receipt = PreparedMediaImporter::import($finalIncoming, $libraryRoot, $secret, [
                    'apply' => true,
                    'destination_id' => $destinationId,
                ]);
            } else {
                throw new RuntimeException("PreparedMediaImporter not available");
            }

            $receiptBody = self::verifyReceipt($receipt, $secret);
            if ($receiptBody['status'] !== 'published') {
                throw new RuntimeException("Delivery failed: receipt status is '{$receiptBody['status']}'");
            }
            if ($receiptBody['package_id'] !== $packageId) {
                throw new RuntimeException("Receipt package_id mismatch: expected {$packageId}, got {$receiptBody['package_id']}");
            }
            if ($receiptBody['manifest_sha256'] !== $manifestSha) {
                throw new RuntimeException("Receipt manifest_sha256 mismatch");
            }
            if ($receiptBody['destination_id'] !== $destinationId) {
                throw new RuntimeException("Receipt destination_id mismatch");
            }

            $receiptDir = $config['receipt_dir'] ?? (dirname($packageDir) . DIRECTORY_SEPARATOR . '.receipts');
            if (!is_dir($receiptDir)) {
                mkdir($receiptDir, 0755, true);
            }
            $receiptPath = $receiptDir . DIRECTORY_SEPARATOR . $packageId . '.receipt.json';
            file_put_contents($receiptPath, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return [
                'status' => 'delivered',
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'destination_id' => $destinationId,
                'receipt' => $receipt,
                'receipt_path' => $receiptPath,
            ];
        } catch (Throwable $e) {
            if (is_dir($stageDir)) {
                self::removeDirectoryRecursive($stageDir);
            }
            throw $e;
        }
    }

    private static function deliverSsh(string $packageDir, string $manifestSha, string $packageId, array $config, array $options, bool $apply, ?string $secret): array {
        $userHost = $config['user_host'] ?? '';
        self::validateUserHost($userHost);

        $port = (int)($config['port'] ?? 22);
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException("Invalid SSH port: {$port}");
        }

        $knownHostsFile = $config['known_hosts_file'] ?? null;
        $strictKnownHosts = !empty($config['strict_known_hosts']);
        if (!$strictKnownHosts && ($knownHostsFile === null || !is_file($knownHostsFile))) {
            throw new InvalidArgumentException("known_hosts_file is required unless strict_known_hosts is explicitly enabled");
        }

        $sshConfigFile = $config['ssh_config_file'] ?? null;
        if ($sshConfigFile !== null) {
            if (!is_string($sshConfigFile) || !is_file($sshConfigFile) || !is_readable($sshConfigFile)) {
                throw new InvalidArgumentException("SSH config file not found or not readable: {$sshConfigFile}");
            }
        }

        $idFile = $config['identity_file'] ?? ($config['id_file'] ?? null);
        if ($idFile !== null) {
            if (!is_string($idFile) || !is_file($idFile) || !is_readable($idFile)) {
                throw new InvalidArgumentException("SSH identity file not found or not readable: {$idFile}");
            }
        }

        $remoteIncomingRoot = $config['remote_incoming_root'] ?? '';
        $remoteLibraryRoot = $config['remote_library_root'] ?? '';
        $remoteImportScript = $config['remote_import_script'] ?? '';
        $remoteReceiptRoot = $config['remote_receipt_root'] ?? '';
        $destinationId = $config['destination_id'];

        self::validateRemotePosixPath($remoteIncomingRoot, 'remote_incoming_root');
        self::validateRemotePosixPath($remoteLibraryRoot, 'remote_library_root');
        self::validateRemotePosixPath($remoteImportScript, 'remote_import_script');
        self::validateRemotePosixPath($remoteReceiptRoot, 'remote_receipt_root');

        $remotePhp = $config['remote_php'] ?? 'php';
        if (preg_match('/[^a-zA-Z0-9_\-\.\/]/', $remotePhp) || str_starts_with($remotePhp, '-')) {
            throw new InvalidArgumentException("Invalid remote_php binary");
        }

        if (!$apply) {
            $plan = [
                'status' => 'planned',
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'transport' => 'ssh',
                'destination_id' => $destinationId,
                'remote_user_host' => $userHost,
                'remote_incoming' => rtrim($remoteIncomingRoot, '/') . '/' . $packageId,
                'remote_receipt' => rtrim($remoteReceiptRoot, '/') . '/' . $packageId . '.receipt.json',
            ];
            if ($sshConfigFile !== null) {
                $plan['ssh_config_file'] = $sshConfigFile;
            }
            if ($idFile !== null) {
                $plan['identity_file'] = $idFile;
            }
            return $plan;
        }

        if (!is_string($secret) || strlen($secret) < 32) {
            throw new InvalidArgumentException("KURA_DELIVERY_SECRET must be set and >= 32 bytes for delivery");
        }

        $sshBin = $config['ssh_bin'] ?? 'ssh';
        $scpBin = $config['scp_bin'] ?? 'scp';
        $timeout = (int)($config['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS);

        $sshBase = [$sshBin];
        $scpBase = [$scpBin];

        if ($sshConfigFile !== null) {
            $sshBase[] = '-F';
            $sshBase[] = $sshConfigFile;
            $scpBase[] = '-F';
            $scpBase[] = $sshConfigFile;
        }

        $sshBase[] = '-p';
        $sshBase[] = (string)$port;
        $scpBase[] = '-P';
        $scpBase[] = (string)$port;

        $sshBase[] = '-o';
        $sshBase[] = 'BatchMode=yes';
        $sshBase[] = '-o';
        $sshBase[] = 'StrictHostKeyChecking=yes';

        $scpBase[] = '-o';
        $scpBase[] = 'BatchMode=yes';
        $scpBase[] = '-o';
        $scpBase[] = 'StrictHostKeyChecking=yes';

        if ($knownHostsFile !== null) {
            $sshBase[] = '-o';
            $sshBase[] = 'UserKnownHostsFile=' . $knownHostsFile;
            $scpBase[] = '-o';
            $scpBase[] = 'UserKnownHostsFile=' . $knownHostsFile;
        }

        if ($idFile !== null) {
            $sshBase[] = '-i';
            $sshBase[] = $idFile;
            $sshBase[] = '-o';
            $sshBase[] = 'IdentitiesOnly=yes';
            $sshBase[] = '-o';
            $sshBase[] = 'IdentityAgent=none';

            $scpBase[] = '-i';
            $scpBase[] = $idFile;
            $scpBase[] = '-o';
            $scpBase[] = 'IdentitiesOnly=yes';
            $scpBase[] = '-o';
            $scpBase[] = 'IdentityAgent=none';
        }

        $remoteStage = rtrim($remoteIncomingRoot, '/') . '/.stage_' . $packageId . '_' . bin2hex(random_bytes(6));
        $mkdirCmd = array_merge($sshBase, [$userHost, 'mkdir -p ' . self::escapePosixArg($remoteStage)]);
        $res = self::runProcess($mkdirCmd, $timeout);
        if ($res['exit_code'] !== 0) {
            throw new RuntimeException("SSH mkdir remote staging failed (exit {$res['exit_code']}): " . trim($res['stderr']));
        }

        try {
            $uploadCmd = array_merge($scpBase, ['-r', $packageDir, "{$userHost}:{$remoteStage}/"]);
            $res = self::runProcess($uploadCmd, $timeout);
            if ($res['exit_code'] !== 0) {
                throw new RuntimeException("SCP upload failed (exit {$res['exit_code']}): " . trim($res['stderr']));
            }

            $remoteIncoming = rtrim($remoteIncomingRoot, '/') . '/' . $packageId;
            $mvScript = sprintf(
                'if [ -e %1$s ] || [ -L %1$s ]; then '
                . 'if [ -d %1$s ] && [ ! -L %1$s ] && [ ! -L %4$s ] '
                . '&& sha256sum %4$s | grep -q %5$s; then '
                . 'rm -rf -- %2$s; else echo collision >&2; exit 2; fi; '
                . 'else mv %2$s/%3$s %1$s && rmdir %2$s; fi',
                self::escapePosixArg($remoteIncoming),
                self::escapePosixArg($remoteStage),
                self::escapePosixArg(basename($packageDir)),
                self::escapePosixArg($remoteIncoming . '/manifest.json'),
                self::escapePosixArg('^' . $manifestSha . '  ')
            );
            $mvCmd = array_merge($sshBase, [$userHost, $mvScript]);
            $res = self::runProcess($mvCmd, $timeout);
            if ($res['exit_code'] !== 0) {
                throw new RuntimeException("Remote move to incoming failed (exit {$res['exit_code']}): " . trim($res['stderr']));
            }

            $remoteReceiptPath = rtrim($remoteReceiptRoot, '/') . '/' . $packageId . '.receipt.json';
            $importScriptParts = [
                self::escapePosixArg($remotePhp),
                self::escapePosixArg($remoteImportScript),
                '--package',
                self::escapePosixArg($remoteIncoming),
                '--library',
                self::escapePosixArg($remoteLibraryRoot),
                '--destination-id',
                self::escapePosixArg($destinationId),
                '--receipt',
                self::escapePosixArg($remoteReceiptPath),
                '--apply',
            ];
            $remoteExec = implode(' ', $importScriptParts);
            $importCmd = array_merge($sshBase, [$userHost, $remoteExec]);
            $res = self::runProcess($importCmd, $timeout);
            if ($res['exit_code'] !== 0) {
                throw new RuntimeException("Remote import script failed (exit {$res['exit_code']}): " . trim($res['stderr']));
            }

            $receiptDir = $config['receipt_dir'] ?? (dirname($packageDir) . DIRECTORY_SEPARATOR . '.receipts');
            if (!is_dir($receiptDir)) {
                mkdir($receiptDir, 0755, true);
            }
            $localReceiptPath = $receiptDir . DIRECTORY_SEPARATOR . $packageId . '.receipt.json';

            $pullCmd = array_merge($scpBase, ["{$userHost}:{$remoteReceiptPath}", $localReceiptPath]);
            $res = self::runProcess($pullCmd, $timeout);
            if ($res['exit_code'] !== 0 || !is_file($localReceiptPath)) {
                throw new RuntimeException("Failed to pull remote receipt file (exit {$res['exit_code']}): " . trim($res['stderr']));
            }

            $receiptRaw = file_get_contents($localReceiptPath);
            $receipt = json_decode($receiptRaw, true);
            if (!is_array($receipt)) {
                throw new RuntimeException("Pulled receipt is invalid JSON");
            }

            $receiptBody = self::verifyReceipt($receipt, $secret);
            if ($receiptBody['status'] !== 'published') {
                throw new RuntimeException("Receipt status is not published: {$receiptBody['status']}");
            }
            if ($receiptBody['package_id'] !== $packageId) {
                throw new RuntimeException("Receipt package_id mismatch");
            }
            if ($receiptBody['manifest_sha256'] !== $manifestSha) {
                throw new RuntimeException("Receipt manifest_sha256 mismatch");
            }
            if ($receiptBody['destination_id'] !== $destinationId) {
                throw new RuntimeException("Receipt destination_id mismatch");
            }

            return [
                'status' => 'delivered',
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'destination_id' => $destinationId,
                'receipt' => $receipt,
                'receipt_path' => $localReceiptPath,
            ];
        } catch (Throwable $e) {
            $cleanupCmd = array_merge($sshBase, [$userHost, 'rm -rf ' . self::escapePosixArg($remoteStage)]);
            @self::runProcess($cleanupCmd, 30);
            throw $e;
        }
    }

    /**
     * Retire source media after verified published receipt.
     */
    public static function retire(
        string $packageDir,
        string $ledgerPath,
        array $receipt,
        string $secret,
        string $managedSourceRoot,
        array $options = []
    ): array {
        $apply = !empty($options['apply']);

        if (!is_string($secret) || strlen($secret) < 32) {
            throw new InvalidArgumentException("Delivery secret must be at least 32 bytes");
        }

        // 1. Verify published receipt HMAC signature and body
        $receiptBody = self::verifyReceipt($receipt, $secret);
        if (($receiptBody['status'] ?? '') !== 'published') {
            throw new InvalidArgumentException("Retirement rejected: receipt status is not published");
        }
        $receiptSig = $receipt['signature'] ?? '';
        if (!is_string($receiptSig) || !preg_match('/^[0-9a-f]{64}$/', $receiptSig)) {
            throw new InvalidArgumentException("Receipt signature missing or invalid");
        }

        // 2. Verify package manifest matches receipt
        $realPkg = realpath($packageDir);
        if ($realPkg === false || !is_dir($realPkg)) {
            throw new InvalidArgumentException("packageDir not found or not a directory: {$packageDir}");
        }

        $manifest = self::verifyPackage($realPkg);
        $packageId = $manifest['package_id'];
        $manifestFile = $realPkg . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifestSha = hash_file('sha256', $manifestFile);

        if (!hash_equals($receiptBody['manifest_sha256'], $manifestSha)) {
            throw new InvalidArgumentException("Receipt manifest_sha256 does not match package manifest");
        }
        if ($receiptBody['package_id'] !== $packageId) {
            throw new InvalidArgumentException("Receipt package_id does not match package manifest");
        }
        if (!empty($options['destination_id']) && ($receiptBody['destination_id'] ?? '') !== $options['destination_id']) {
            throw new InvalidArgumentException("Receipt destination_id mismatch");
        }

        // 3. Strict ledger location binding: must be packageparent/.station-state/package_id.json
        $packageParent = dirname($realPkg);
        $expectedStateDir = $packageParent . DIRECTORY_SEPARATOR . '.station-state';
        $expectedLedgerPath = $expectedStateDir . DIRECTORY_SEPARATOR . $packageId . '.json';

        // Check lexical path for directory traversal segments (.. or .)
        $normLedgerLexical = self::normalizeSeparators($ledgerPath);
        $parts = explode(DIRECTORY_SEPARATOR, $normLedgerLexical);
        foreach ($parts as $part) {
            if ($part === '..' || $part === '.') {
                throw new InvalidArgumentException("Ledger path cannot contain relative traversal segments or aliases: {$ledgerPath}");
            }
        }

        // Lexical path must match expected location exactly (case-insensitive on Windows ONLY)
        if (!self::isPathEqual($ledgerPath, $expectedLedgerPath)) {
            throw new InvalidArgumentException("Ledger path must match exact expected location under package parent .station-state: {$expectedLedgerPath} (got {$ledgerPath})");
        }

        // Check for symlinks or reparse points on raw lexical path and parent components BEFORE realpath
        if (is_link($ledgerPath) || self::hasSymlinkOrReparse($ledgerPath, $packageParent)) {
            throw new InvalidArgumentException("Ledger path contains symlinks or reparse points: {$ledgerPath}");
        }

        $realLedger = realpath($ledgerPath);
        if ($realLedger === false || !is_file($realLedger)) {
            throw new InvalidArgumentException("Private ledger file not found: {$ledgerPath}");
        }

        $realExpected = realpath($expectedLedgerPath);
        if ($realExpected === false || !self::isPathEqual($realLedger, $realExpected)) {
            throw new InvalidArgumentException("Ledger path must match exact expected location under package parent .station-state: {$expectedLedgerPath} (got {$ledgerPath})");
        }

        // Double check resolved path has no symlinks or reparse points
        if (is_link($realLedger) || self::hasSymlinkOrReparse($realLedger, $packageParent)) {
            throw new InvalidArgumentException("Ledger path contains symlinks or reparse points");
        }

        // 4. Ledger JSON parsing and HMAC signature authentication BEFORE any writes or source actions
        $ledgerRaw = @file_get_contents($realLedger);
        $ledger = json_decode($ledgerRaw ?: '', true);
        if (!is_array($ledger)) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => 'Private ledger is invalid JSON'];
            }
            throw new InvalidArgumentException("Private ledger is invalid JSON");
        }

        // Authenticate ledger signature against domain-prefixed canonical JSON
        try {
            self::verifyLedger($ledger, $secret);
        } catch (Throwable $e) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => $e->getMessage()];
            }
            throw $e;
        }
        $ledgerSignature = $ledger['signature'];

        // Strict ledger schema validation
        if (!isset($ledger['schema_version']) || $ledger['schema_version'] !== 1) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => 'Ledger schema_version must be integer 1'];
            }
            throw new InvalidArgumentException("Ledger schema_version must be integer 1");
        }
        if (($ledger['package_id'] ?? '') !== $packageId) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => 'Ledger package_id mismatch'];
            }
            throw new InvalidArgumentException("Ledger package_id mismatch: {$ledger['package_id']} vs {$packageId}");
        }
        if (($ledger['manifest_sha256'] ?? '') !== $manifestSha) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => 'Ledger manifest_sha256 mismatch'];
            }
            throw new InvalidArgumentException("Ledger manifest_sha256 mismatch");
        }
        if (!isset($ledger['sources']) || !is_array($ledger['sources']) || !array_is_list($ledger['sources'])) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => 'Ledger missing valid sources array list'];
            }
            throw new InvalidArgumentException("Ledger missing valid sources array list");
        }

        // 5. Verify managed source root
        $realManagedRoot = realpath($managedSourceRoot);
        if ($realManagedRoot === false || !is_dir($realManagedRoot)) {
            throw new InvalidArgumentException("managedSourceRoot does not exist or is not a directory: {$managedSourceRoot}");
        }
        $trimmedManaged = rtrim($realManagedRoot, DIRECTORY_SEPARATOR);
        if ($trimmedManaged === '' || preg_match('/^[a-zA-Z]:$/', $trimmedManaged)) {
            throw new InvalidArgumentException("managedSourceRoot cannot be the filesystem drive root");
        }
        $repoRoot = realpath(dirname(__DIR__, 2));
        if ($repoRoot !== false && $realManagedRoot === $repoRoot) {
            throw new InvalidArgumentException("managedSourceRoot cannot be the repository root");
        }
        if (self::isPathEqual($realPkg, $realManagedRoot) || self::isPathContained($realPkg, $realManagedRoot)) {
            throw new InvalidArgumentException("managedSourceRoot cannot contain packageDir");
        }

        // 5b. Validate package cleanup target and output_root BEFORE touching sources or journal
        $realOutputRoot = null;
        if (!empty($options['cleanup_package'])) {
            try {
                $outputRoot = $options['output_root'] ?? null;
                if (!is_string($outputRoot) || trim($outputRoot) === '') {
                    throw new InvalidArgumentException("output_root is required when cleanup_package is enabled");
                }
                if (!is_dir($outputRoot)) {
                    throw new InvalidArgumentException("output_root does not exist or is not a directory: {$outputRoot}");
                }
                if (is_link($outputRoot) || self::hasSymlinkOrReparse($outputRoot)) {
                    throw new InvalidArgumentException("output_root cannot be a symlink or reparse point: {$outputRoot}");
                }
                $realOutputRoot = realpath($outputRoot);
                if ($realOutputRoot === false || !is_dir($realOutputRoot)) {
                    throw new InvalidArgumentException("output_root does not exist or is not a directory: {$outputRoot}");
                }
                if (is_link($realOutputRoot) || self::hasSymlinkOrReparse($realOutputRoot)) {
                    throw new InvalidArgumentException("output_root cannot be a symlink or reparse point: {$outputRoot}");
                }
                $trimmedOutput = rtrim($realOutputRoot, DIRECTORY_SEPARATOR);
                if ($trimmedOutput === '' || preg_match('/^[a-zA-Z]:$/', $trimmedOutput)) {
                    throw new InvalidArgumentException("output_root cannot be the filesystem root: {$outputRoot}");
                }
                $repoRoot = realpath(dirname(__DIR__, 2));
                if ($repoRoot !== false && self::isPathEqual($realOutputRoot, $repoRoot)) {
                    throw new InvalidArgumentException("output_root cannot be the repository root: {$outputRoot}");
                }
                $pkgParent = dirname($realPkg);
                if (!self::isPathEqual($pkgParent, $realOutputRoot)) {
                    throw new InvalidArgumentException("packageDir must be a direct child of output_root: {$packageDir} is not directly under {$outputRoot}");
                }
                $pkgBasename = basename($realPkg);
                if ($pkgBasename !== $packageId) {
                    throw new InvalidArgumentException("packageDir basename must match package_id exactly (expected '{$packageId}', got '{$pkgBasename}')");
                }
                $lexicalPkgBasename = basename(rtrim(self::normalizeSeparators($packageDir), DIRECTORY_SEPARATOR));
                if ($lexicalPkgBasename !== $packageId) {
                    throw new InvalidArgumentException("packageDir basename must match package_id exactly (expected '{$packageId}', got '{$lexicalPkgBasename}')");
                }
                if (self::isPathEqual($realPkg, $realOutputRoot)) {
                    throw new InvalidArgumentException("packageDir cannot be the output_root itself");
                }
                $protectedDirs = ['.station-state', '.receipts', '.retirement-journals'];
                if (in_array(strtolower($pkgBasename), $protectedDirs, true)) {
                    throw new InvalidArgumentException("packageDir cannot be a protected station directory");
                }
                if (self::isPathContained($realOutputRoot, $realPkg)) {
                    throw new InvalidArgumentException("packageDir cannot contain output_root");
                }
                if (is_link($packageDir) || self::hasSymlinkOrReparse($packageDir, $realOutputRoot)) {
                    throw new InvalidArgumentException("packageDir contains symlinks or reparse points: {$packageDir}");
                }
                if (is_link($realPkg) || self::hasSymlinkOrReparse($realPkg, $realOutputRoot)) {
                    throw new InvalidArgumentException("packageDir contains symlinks or reparse points: {$packageDir}");
                }
            } catch (Throwable $e) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => $e->getMessage()];
                }
                throw $e;
            }
        }

        // 6. Strict validation of all sources in ledger
        $candidates = [];
        $preserved = [];
        try {
            foreach ($ledger['sources'] as $idx => $src) {
                if (!is_array($src)) {
                    throw new InvalidArgumentException("Source entry at index {$idx} must be an object");
                }
                $path = $src['path'] ?? null;
                if (!is_string($path) || $path === '') {
                    throw new InvalidArgumentException("Source entry at index {$idx} missing valid path");
                }
                $sha256 = $src['sha256'] ?? null;
                if (!is_string($sha256) || !preg_match('/^[0-9a-f]{64}$/', $sha256)) {
                    throw new InvalidArgumentException("Source entry at index {$idx} missing valid 64-character lowercase hex sha256");
                }
                $size = $src['size'] ?? null;
                if (!is_int($size) || $size < 0) {
                    throw new InvalidArgumentException("Source entry at index {$idx} size must be non-negative integer");
                }
                $role = $src['role'] ?? null;
                if (!is_string($role) || !in_array($role, ['video', 'subtitle', 'asset'], true)) {
                    throw new InvalidArgumentException("Source entry at index {$idx} role must be 'video', 'subtitle', or 'asset'");
                }
                $retireFlag = $src['retire'] ?? null;
                if (!is_bool($retireFlag)) {
                    throw new InvalidArgumentException("Source entry at index {$idx} retire flag must be boolean");
                }

                if ($retireFlag && $role === 'asset') {
                    throw new InvalidArgumentException("Asset role cannot be marked for retirement in entry {$idx}");
                }

                if ($retireFlag && in_array($role, ['video', 'subtitle'], true)) {
                    $canonicalSource = self::assertContained($path, $realManagedRoot, 'Source file', true);
                    $candidates[$canonicalSource] = [
                        'original_path' => $path,
                        'sha256' => $sha256,
                        'size' => $size,
                        'role' => $role,
                    ];
                } else {
                    $preserved[] = [
                        'path' => $path,
                        'role' => $role,
                        'retire' => $retireFlag,
                        'reason' => !$retireFlag ? 'retire_false' : 'non_retirable_role',
                    ];
                }
            }
        } catch (Throwable $e) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => $e->getMessage()];
            }
            throw $e;
        }

        // 7. Retirement journal resolution & authentication
        $journalDir = $options['journal_dir'] ?? ($expectedStateDir . DIRECTORY_SEPARATOR . '.retirement-journals');
        if (isset($options['journal_dir'])) {
            if (is_link($options['journal_dir']) || self::hasSymlinkOrReparse($options['journal_dir'], $expectedStateDir)) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'journal_dir override contains symlink or reparse point'];
                }
                throw new InvalidArgumentException("journal_dir override contains symlink or reparse point");
            }
            $realJournalDir = realpath($options['journal_dir']);
            if ($realJournalDir === false || (!self::isPathContained($realJournalDir, $expectedStateDir) && !self::isPathEqual($realJournalDir, $expectedStateDir))) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'journal_dir override must reside inside verified private station state directory'];
                }
                throw new InvalidArgumentException("journal_dir override must reside inside verified private station state directory");
            }
        }
        $journalPath = $journalDir . DIRECTORY_SEPARATOR . $packageId . '.journal.json';

        $existingJournal = null;
        if (is_file($journalPath)) {
            $jRaw = file_get_contents($journalPath);
            $parsedJournal = json_decode($jRaw, true);
            if (!is_array($parsedJournal)) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'Existing retirement journal is invalid JSON'];
                }
                throw new RuntimeException("Existing retirement journal is invalid JSON");
            }
            // Authenticate existing journal HMAC signature
            if (!isset($parsedJournal['signature']) || !is_string($parsedJournal['signature'])) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'Existing retirement journal missing signature'];
                }
                throw new RuntimeException("Existing retirement journal missing signature");
            }
            $unsignedJ = $parsedJournal;
            unset($unsignedJ['signature']);
            $expectedJSig = hash_hmac('sha256', self::JOURNAL_DOMAIN . PreparedMediaPackage::canonicalJson($unsignedJ), $secret);
            if (!hash_equals($expectedJSig, $parsedJournal['signature'])) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'Existing retirement journal signature mismatch / tampered journal'];
                }
                throw new RuntimeException("Existing retirement journal signature mismatch / tampered journal");
            }
            if (($parsedJournal['package_id'] ?? '') !== $packageId || ($parsedJournal['manifest_sha256'] ?? '') !== $manifestSha) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'Existing journal does not match package ID or manifest SHA'];
                }
                throw new RuntimeException("Existing journal does not match package ID or manifest SHA");
            }
            if (($parsedJournal['ledger_signature'] ?? '') !== $ledgerSignature) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'Existing journal does not match current authenticated ledger signature'];
                }
                throw new RuntimeException("Existing journal does not match current authenticated ledger signature");
            }
            if (($parsedJournal['receipt_signature'] ?? '') !== $receiptSig) {
                if (!$apply) {
                    return ['status' => 'rejected', 'error' => 'Existing journal does not match current receipt signature'];
                }
                throw new RuntimeException("Existing journal does not match current receipt signature");
            }
            $existingJournal = $parsedJournal;
        }

        // 8. PRECHECK PHASE: ALL candidate files must exist and match hash/size before any deletion begins
        try {
            foreach ($candidates as $filePath => $info) {
                $existingStatus = $existingJournal['sources'][$filePath]['status'] ?? 'pending';
                if ($existingStatus === 'deleted') {
                    if (file_exists($filePath)) {
                        throw new RuntimeException("Precheck failed: file marked deleted in authenticated journal still exists on disk: {$filePath}");
                    }
                    continue;
                }

                if (!is_file($filePath)) {
                    throw new RuntimeException("Precheck failed: source file missing without authenticated deleted journal record: {$filePath}");
                }
                $actualSize = filesize($filePath);
                if ($actualSize !== $info['size']) {
                    throw new RuntimeException("Precheck failed: size changed for {$filePath} (expected {$info['size']}, got {$actualSize})");
                }
                $actualSha = hash_file('sha256', $filePath);
                if (!hash_equals($info['sha256'], $actualSha)) {
                    throw new RuntimeException("Precheck failed: hash changed for {$filePath}");
                }
            }
        } catch (Throwable $e) {
            if (!$apply) {
                return ['status' => 'rejected', 'error' => $e->getMessage()];
            }
            throw $e;
        }

        // 9. Dry-run mode: MUST NOT create any directories or files
        if (!$apply) {
            $plan = [
                'status' => 'planned',
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'files_to_retire' => array_keys($candidates),
                'total_bytes' => array_sum(array_column($candidates, 'size')),
                'preserved_files' => $preserved,
                'journal_path' => $journalPath,
                'package_cleaned' => false,
            ];
            if (!empty($options['cleanup_package'])) {
                $plan['cleanup_package'] = true;
                $plan['package_dir'] = $realPkg;
            }
            return $plan;
        }

        // 10. Apply mode: create journal directory and write authenticated journal
        if (!is_dir($journalDir)) {
            mkdir($journalDir, 0755, true);
        }

        $journal = [
            'schema_version' => 1,
            'package_id' => $packageId,
            'manifest_sha256' => $manifestSha,
            'ledger_signature' => $ledgerSignature,
            'receipt_signature' => $receiptSig,
            'destination_id' => $options['destination_id'] ?? ($receiptBody['destination_id'] ?? null),
            'created_at' => $existingJournal['created_at'] ?? gmdate('Y-m-d\TH:i:s\Z'),
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'sources' => $existingJournal['sources'] ?? [],
        ];

        foreach ($candidates as $filePath => $info) {
            if (!isset($journal['sources'][$filePath])) {
                $journal['sources'][$filePath] = [
                    'status' => 'pending',
                    'size' => $info['size'],
                    'sha256' => $info['sha256'],
                ];
            }
        }
        self::writeJournalAtomic($journalPath, $journal, $secret);

        $retiredFiles = [];
        $reclaimedBytes = 0;

        foreach ($candidates as $filePath => $info) {
            if (($journal['sources'][$filePath]['status'] ?? '') === 'deleted') {
                continue;
            }

            $unlinked = @unlink($filePath);
            if (!$unlinked) {
                $err = error_get_last()['message'] ?? 'unlink failed';
                $journal['sources'][$filePath]['status'] = 'failed';
                $journal['sources'][$filePath]['error'] = $err;
                $journal['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
                self::writeJournalAtomic($journalPath, $journal, $secret);
                throw new RuntimeException("Failed to unlink {$filePath}: {$err}");
            }

            $journal['sources'][$filePath]['status'] = 'deleted';
            $journal['sources'][$filePath]['deleted_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $journal['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
            self::writeJournalAtomic($journalPath, $journal, $secret);

            $retiredFiles[] = $filePath;
            $reclaimedBytes += $info['size'];
        }

        // Clean up empty directories up to managed root (excluding managed root itself)
        foreach ($retiredFiles as $retiredPath) {
            $parent = dirname($retiredPath);
            while (!self::isPathEqual($parent, $realManagedRoot) && self::isPathContained($parent, $realManagedRoot)) {
                $items = @scandir($parent);
                if ($items !== false && count($items) === 2) {
                    @rmdir($parent);
                    $parent = dirname($parent);
                } else {
                    break;
                }
            }
        }

        // Optional package cleanup: only executed after successful source retirement
        $packageCleaned = false;
        if (!empty($options['cleanup_package']) && $realPkg !== false && $realOutputRoot !== null) {
            self::assertContained($realPkg, $realOutputRoot, 'Package working copy');
            self::removeDirectoryRecursive($realPkg);
            clearstatcache(true, $realPkg);
            if (file_exists($realPkg)) {
                throw new RuntimeException('Prepared package cleanup failed; published media and signed retirement records are preserved');
            }
            $packageCleaned = true;
        }

        return [
            'status' => 'retired',
            'package_id' => $packageId,
            'manifest_sha256' => $manifestSha,
            'retired_files' => $retiredFiles,
            'preserved_files' => $preserved,
            'bytes_reclaimed' => $reclaimedBytes,
            'journal_path' => $journalPath,
            'package_cleaned' => $packageCleaned,
        ];
    }

    private static function writeJournalAtomic(string $journalPath, array $journal, string $secret): void {
        $unsigned = $journal;
        unset($unsigned['signature']);
        $domainPrefixed = self::JOURNAL_DOMAIN . PreparedMediaPackage::canonicalJson($unsigned);
        $journal['signature'] = hash_hmac('sha256', $domainPrefixed, $secret);
        $json = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = $journalPath . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $json) !== strlen($json)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to write retirement journal: {$journalPath}");
        }
        if (!@rename($tmp, $journalPath)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to atomically commit retirement journal: {$journalPath}");
        }
    }

    private static function copyDirectoryVerified(string $src, string $dst): void {
        $realSrc = realpath($src);
        if ($realSrc === false) {
            throw new InvalidArgumentException("Source directory not found: {$src}");
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realSrc, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isLink()) {
                throw new InvalidArgumentException("Symlink rejected during copy: {$item->getPathname()}");
            }
            $subPath = substr($item->getPathname(), strlen($realSrc) + 1);
            $targetPath = $dst . DIRECTORY_SEPARATOR . $subPath;

            if ($item->isDir()) {
                if (!is_dir($targetPath)) {
                    mkdir($targetPath, 0755, true);
                }
            } else {
                $parent = dirname($targetPath);
                if (!is_dir($parent)) {
                    mkdir($parent, 0755, true);
                }
                $srcSha = hash_file('sha256', $item->getPathname());
                if (!copy($item->getPathname(), $targetPath)) {
                    throw new RuntimeException("Failed to copy {$item->getPathname()} to {$targetPath}");
                }
                $dstSha = hash_file('sha256', $targetPath);
                if (!hash_equals($srcSha, $dstSha)) {
                    throw new RuntimeException("Corruption during copy: hash mismatch for {$targetPath}");
                }
            }
        }
    }

    public static function removeDirectoryRecursive(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}

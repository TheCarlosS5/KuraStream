<?php
/**
 * CLI runner for media package delivery and verified source retirement:
 *   php deliver_media_package.php --package <dir> --config <file> [--apply] [--retire-sources] [--managed-input-root <dir>] [--ledger <file>] [--cleanup-package] [--output-root <dir>]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../services/StationDelivery.php';

function printUsage(): void {
    fwrite(STDERR, "Uso: deliver_media_package.php --package <dir> --config <file> [--apply] [--retire-sources] [--managed-input-root <dir>] [--ledger <file>] [--cleanup-package] [--output-root <dir>]\n");
}

function parseCliArgs(array $argv): array {
    $options = [];
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if (str_starts_with($arg, '--')) {
            $key = substr($arg, 2);
            if ($i + 1 < $count && !str_starts_with($argv[$i + 1], '--')) {
                $options[$key] = $argv[++$i];
            } else {
                $options[$key] = true;
            }
        }
    }
    return $options;
}

$options = parseCliArgs($argv);

$packageDir = $options['package'] ?? '';
$configFile = $options['config'] ?? '';

if (empty($packageDir) || empty($configFile)) {
    printUsage();
    exit(1);
}

if (!is_dir($packageDir)) {
    fwrite(STDERR, "Error: directorio de paquete no encontrado: {$packageDir}\n");
    exit(1);
}

if (!is_file($configFile)) {
    fwrite(STDERR, "Error: archivo de configuración no encontrado: {$configFile}\n");
    exit(1);
}

$configRaw = file_get_contents($configFile);
$config = json_decode($configRaw, true);
if (!is_array($config)) {
    fwrite(STDERR, "Error: configuración no contiene JSON válido\n");
    exit(1);
}

$apply = !empty($options['apply']);
$retireSources = !empty($options['retire-sources']);
$cleanupPackage = !empty($options['cleanup-package']);
$outputRoot = $options['output-root'] ?? null;
$secret = getenv('KURA_DELIVERY_SECRET') ?: null;

// Validate CLI flag combinations BEFORE delivery:
if ($cleanupPackage && !$retireSources) {
    fwrite(STDERR, "Error: --cleanup-package requiere --retire-sources\n");
    exit(1);
}

if ($cleanupPackage && (empty($outputRoot) || !is_string($outputRoot))) {
    fwrite(STDERR, "Error: --cleanup-package requiere --output-root\n");
    exit(1);
}

if (!$cleanupPackage && $outputRoot !== null) {
    fwrite(STDERR, "Error: --output-root requiere --cleanup-package\n");
    exit(1);
}

$managedRoot = null;
$ledgerFile = null;
if ($retireSources) {
    $managedRoot = $options['managed-input-root'] ?? ($config['managed_input_root'] ?? null);
    $ledgerFile = $options['ledger'] ?? null;

    if (empty($managedRoot)) {
        fwrite(STDERR, "Error: --retire-sources requiere --managed-input-root\n");
        exit(1);
    }
    if (empty($ledgerFile) || !is_file($ledgerFile)) {
        fwrite(STDERR, "Error: --retire-sources requiere archivo --ledger válido\n");
        exit(1);
    }
    if (!is_string($secret) || strlen($secret) < 32) {
        fwrite(STDERR, "Error: KURA_DELIVERY_SECRET >= 32 bytes requerido para retiro\n");
        exit(1);
    }
}

try {
    $deliverResult = StationDelivery::deliver($packageDir, $config, [
        'apply' => $apply,
        'secret' => $secret,
    ]);

    $output = [
        'delivery' => $deliverResult,
    ];

    if ($retireSources) {
        $retireOptions = [
            'apply' => $apply,
        ];
        if ($cleanupPackage) {
            $retireOptions['cleanup_package'] = true;
            $retireOptions['output_root'] = $outputRoot;
        }

        if ($apply) {
            $receipt = $deliverResult['receipt'] ?? null;
            if (!is_array($receipt)) {
                fwrite(STDERR, "Error: no se obtuvo recibo firmado de la entrega\n");
                exit(1);
            }

            $retireResult = StationDelivery::retire(
                $packageDir,
                $ledgerFile,
                $receipt,
                $secret,
                $managedRoot,
                $retireOptions
            );
            $output['retirement'] = $retireResult;
        } else {
            // Dry-run mode: verify ledger, prechecks, output_root and build cleanup plan without mutations
            $manifest = StationDelivery::verifyPackage($packageDir);
            $packageId = $manifest['package_id'];
            $manifestFile = $packageDir . DIRECTORY_SEPARATOR . 'manifest.json';
            $manifestSha = hash_file('sha256', $manifestFile);

            $simulatedReceipt = StationDelivery::signReceipt([
                'schema_version' => 1,
                'package_id' => $packageId,
                'manifest_sha256' => $manifestSha,
                'status' => 'published',
                'published_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'destination_id' => $config['destination_id'] ?? 'dry_run_destination',
            ], $secret);

            $retireResult = StationDelivery::retire(
                $packageDir,
                $ledgerFile,
                $simulatedReceipt,
                $secret,
                $managedRoot,
                $retireOptions
            );

            if (($retireResult['status'] ?? '') === 'rejected') {
                fwrite(STDERR, "Error: " . ($retireResult['error'] ?? 'Retirement dry-run rejected') . "\n");
                exit(1);
            }
            $output['retirement'] = $retireResult;
        }
    }

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}

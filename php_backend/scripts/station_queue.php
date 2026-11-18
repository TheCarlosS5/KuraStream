<?php
/**
 * CLI runner for StationQueue:
 *   php station_queue.php enqueue --job <file> --queue <dir>
 *   php station_queue.php work --queue <dir> --station <id> --output <dir> [--apply] [--delivery-config <file>] [--retire-sources] [--cleanup-package] [--managed-input-root <dir>] [--once] [--watch]
 *   php station_queue.php status --queue <dir> [--job-id <id>]
 *   php station_queue.php retry --queue <dir> --job-id <id>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../services/StationQueue.php';

function printUsage(): void {
    fwrite(STDERR, "Uso: station_queue.php <command> [options]\n");
    fwrite(STDERR, "Comandos:\n");
    fwrite(STDERR, "  enqueue --job <file> --queue <dir>\n");
    fwrite(STDERR, "  work --queue <dir> --station <id> --output <dir> [--apply] [--delivery-config <file>] [--retire-sources] [--cleanup-package] [--managed-input-root <dir>] [--once] [--watch]\n");
    fwrite(STDERR, "  status --queue <dir> [--job-id <id>]\n");
    fwrite(STDERR, "  retry --queue <dir> --job-id <id>\n");
}

function parseCliArgs(array $argv): array {
    $command = $argv[1] ?? '';
    $options = [];
    $count = count($argv);
    for ($i = 2; $i < $count; $i++) {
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
    return [$command, $options];
}

[$command, $options] = parseCliArgs($argv);

if (empty($command)) {
    printUsage();
    exit(1);
}

try {
    switch ($command) {
        case 'enqueue': {
            $queueDir = $options['queue'] ?? '';
            $jobFile = $options['job'] ?? '';
            if (empty($queueDir) || empty($jobFile)) {
                fwrite(STDERR, "Error: --queue y --job son obligatorios para enqueue\n");
                exit(1);
            }
            if (!is_file($jobFile)) {
                fwrite(STDERR, "Error: archivo de trabajo no encontrado: {$jobFile}\n");
                exit(1);
            }
            $raw = file_get_contents($jobFile);
            $job = json_decode($raw, true);
            if (!is_array($job)) {
                fwrite(STDERR, "Error: archivo de trabajo no contiene JSON válido\n");
                exit(1);
            }

            $queue = new StationQueue($queueDir);
            $result = $queue->enqueue($job);
            echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            exit(0);
        }

        case 'work': {
            $queueDir = $options['queue'] ?? '';
            $stationId = $options['station'] ?? '';
            $outputDir = $options['output'] ?? '';
            if (empty($queueDir) || empty($stationId) || empty($outputDir)) {
                fwrite(STDERR, "Error: --queue, --station y --output son obligatorios para work\n");
                exit(1);
            }

            $queue = new StationQueue($queueDir);
            $isWatch = !empty($options['watch']) && empty($options['once']);
            $workOpts = [
                'apply' => !empty($options['apply']),
                'delivery_config' => $options['delivery-config'] ?? null,
                'retire_sources' => !empty($options['retire-sources']),
                'cleanup_package' => !empty($options['cleanup-package']),
                'managed_input_root' => $options['managed-input-root'] ?? null,
            ];

            do {
                $res = $queue->workOnce($stationId, $outputDir, $workOpts);
                echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

                if (!$isWatch || !$workOpts['apply']) {
                    break;
                }

                if (($res['status'] ?? '') === 'idle') {
                    sleep(2);
                }
            } while ($isWatch);

            if (!$isWatch) {
                $status = $res['status'] ?? '';
                if ($status === 'failed') {
                    exit(1);
                }
                if ($status === 'blocked') {
                    exit(2);
                }
            }

            exit(0);
        }

        case 'status': {
            $queueDir = $options['queue'] ?? '';
            if (empty($queueDir)) {
                fwrite(STDERR, "Error: --queue es obligatorio para status\n");
                exit(1);
            }
            $jobId = $options['job-id'] ?? null;
            $queue = new StationQueue($queueDir);
            $status = $queue->status($jobId);
            echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            exit(0);
        }

        case 'retry': {
            $queueDir = $options['queue'] ?? '';
            $jobId = $options['job-id'] ?? '';
            if (empty($queueDir) || empty($jobId)) {
                fwrite(STDERR, "Error: --queue y --job-id son obligatorios para retry\n");
                exit(1);
            }
            $queue = new StationQueue($queueDir);
            $retried = $queue->retry($jobId);
            echo json_encode($retried, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            exit(0);
        }

        default:
            fwrite(STDERR, "Error: comando desconocido '{$command}'\n");
            printUsage();
            exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Error fatal: " . $e->getMessage() . "\n");
    exit(1);
}

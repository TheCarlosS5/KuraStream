<?php
/**
 * CLI script for Station Media Package Preparation.
 * Prepares standalone packages with media, subtitles, fonts, images, and intros.
 *
 * Usage:
 *   php php_backend/scripts/prepare_media_package.php --job=job.json --output=/path/to/prepared [--apply|--dry-run]
 *       [--no-translate] [--no-intros] [--translate-url=http://127.0.0.1:5000/translate] [--timeout=21600] [--progress]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (!defined('TESTING_MODE')) {
    define('TESTING_MODE', true);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../services/MediaStation.php';

$rawArgs = array_slice($argv, 1);

$help = false;
$jobPath = null;
$outputDir = null;
$dryRun = false;
$apply = false;
$noTranslate = false;
$noIntros = false;
$translateUrl = null;
$timeout = null;
$streamProgress = false;

$i = 0;
while ($i < count($rawArgs)) {
    $arg = $rawArgs[$i];

    if ($arg === '--help' || $arg === '-h') {
        $help = true;
        $i++;
        continue;
    }

    if ($arg === '--dry-run') {
        $dryRun = true;
        $i++;
        continue;
    }

    if ($arg === '--apply') {
        $apply = true;
        $i++;
        continue;
    }

    if ($arg === '--no-translate') {
        $noTranslate = true;
        $i++;
        continue;
    }

    if ($arg === '--no-intros') {
        $noIntros = true;
        $i++;
        continue;
    }

    if ($arg === '--progress') {
        $streamProgress = true;
        $i++;
        continue;
    }

    if (str_starts_with($arg, '--job=')) {
        $jobPath = substr($arg, 6);
        $i++;
        continue;
    }
    if ($arg === '--job') {
        if (!isset($rawArgs[$i + 1])) {
            fwrite(STDERR, "Error: --job requiere una ruta de archivo\n");
            exit(1);
        }
        $jobPath = $rawArgs[$i + 1];
        $i += 2;
        continue;
    }

    if (str_starts_with($arg, '--output=')) {
        $outputDir = substr($arg, 9);
        $i++;
        continue;
    }
    if ($arg === '--output') {
        if (!isset($rawArgs[$i + 1])) {
            fwrite(STDERR, "Error: --output requiere una ruta de directorio\n");
            exit(1);
        }
        $outputDir = $rawArgs[$i + 1];
        $i += 2;
        continue;
    }

    if (str_starts_with($arg, '--translate-url=')) {
        $translateUrl = substr($arg, 16);
        $i++;
        continue;
    }
    if ($arg === '--translate-url') {
        if (!isset($rawArgs[$i + 1])) {
            fwrite(STDERR, "Error: --translate-url requiere una URL de traducción local\n");
            exit(1);
        }
        $translateUrl = $rawArgs[$i + 1];
        $i += 2;
        continue;
    }

    if (str_starts_with($arg, '--timeout=')) {
        $timeout = (int)substr($arg, 10);
        $i++;
        continue;
    }
    if ($arg === '--timeout') {
        if (!isset($rawArgs[$i + 1]) || !is_numeric($rawArgs[$i + 1])) {
            fwrite(STDERR, "Error: --timeout requiere un número entero de segundos\n");
            exit(1);
        }
        $timeout = (int)$rawArgs[$i + 1];
        $i += 2;
        continue;
    }

    fwrite(STDERR, "Error: Opción desconocida o inválida: {$arg}\n");
    exit(1);
}

if ($help) {
    echo "Uso: prepare_media_package.php --job FILE --output DIR [opciones]\n\n";
    echo "Opciones requeridas:\n";
    echo "  --job FILE           Ruta al archivo JSON de definición del trabajo\n";
    echo "  --output DIR         Directorio raíz de salida para paquetes preparados\n\n";
    echo "Opciones de ejecución:\n";
    echo "  --dry-run            Inspecciona y calcula el plan sin procesar archivos (por defecto)\n";
    echo "  --apply              Ejecuta el procesamiento multimedia real (exclusivo con --dry-run)\n";
    echo "  --no-translate       Deshabilita la traducción automática de subtítulos en inglés\n";
    echo "  --no-intros          Deshabilita el análisis y detección de intros y outros\n";
    echo "  --translate-url URL  URL del endpoint local de traducción (p. ej. http://127.0.0.1:5000/translate)\n";
    echo "  --timeout SECONDS    Límite de tiempo máximo en segundos para comandos ffmpeg\n";
    echo "  --progress           Emite eventos de progreso estructurados JSON a stderr\n";
    echo "  --help, -h           Muestra este mensaje de ayuda\n";
    exit(0);
}

if ($jobPath === null || trim($jobPath) === '') {
    fwrite(STDERR, "Error: La opción --job es obligatoria\n");
    exit(1);
}

if ($outputDir === null || trim($outputDir) === '') {
    fwrite(STDERR, "Error: La opción --output es obligatoria\n");
    exit(1);
}

if ($dryRun && $apply) {
    fwrite(STDERR, "Error: Las opciones --dry-run y --apply son mutuamente excluyentes\n");
    exit(1);
}

if (!is_file($jobPath) || !is_readable($jobPath)) {
    fwrite(STDERR, "Error: Archivo de trabajo no encontrado o no legible: {$jobPath}\n");
    exit(1);
}

$rawJob = @file_get_contents($jobPath);
if ($rawJob === false) {
    fwrite(STDERR, "Error: No se pudo leer el archivo de trabajo: {$jobPath}\n");
    exit(1);
}

$job = json_decode($rawJob, true);
if (!is_array($job) || json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "Error: JSON inválido en el archivo de trabajo: " . json_last_error_msg() . "\n");
    exit(1);
}

$options = [
    'apply' => $apply,
    'translate' => !$noTranslate,
    'analyze_intros' => !$noIntros,
];

if ($translateUrl !== null && $translateUrl !== '') {
    $options['translate_url'] = $translateUrl;
}
if ($timeout !== null && $timeout > 0) {
    $options['timeout_seconds'] = $timeout;
}

if ($streamProgress) {
    $options['progress'] = function (string $phase, array $meta = []): void {
        fwrite(STDERR, json_encode(['phase' => $phase, 'meta' => $meta], JSON_UNESCAPED_SLASHES) . "\n");
    };
}

try {
    $result = MediaStation::prepare($job, $outputDir, $options);
    $jsonOut = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    echo $jsonOut . "\n";

    if (($result['status'] ?? '') === 'blocked') {
        $reason = $result['reason'] ?? 'Bloqueado por requisitos no cumplidos';
        fwrite(STDERR, "Paquete bloqueado: {$reason}\n");
        exit(1);
    }

    exit(0);
} catch (Throwable $e) {
    $msg = $e->getMessage();
    fwrite(STDERR, "Error al preparar el paquete: {$msg}\n");
    exit(1);
}

<?php
/**
 * CLI script for importing prepared media packages into KuraStream.
 *
 * Usage:
 *   php import_media_package.php --package <DIR> --library <DIR> [OPTIONS]
 *
 * Options:
 *   --package <DIR>         Path to prepared package directory (required)
 *   --library <DIR>         Path to media library root directory (required)
 *   --destination-id <ID>   Destination identifier (required with --apply)
 *   --receipt <FILE>        Optional path to write a copy of the published receipt
 *   --verify-only           Verify package without applying changes (default)
 *   --apply                 Apply package and publish to library
 *   --help, -h              Display this help message
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    fwrite(STDERR, "Error: This script can only be executed from the CLI.\n");
    exit(1);
}

// Help check
foreach ($argv as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php import_media_package.php --package <DIR> --library <DIR> [OPTIONS]\n\n";
        echo "Options:\n";
        echo "  --package <DIR>         Path to prepared package directory (required)\n";
        echo "  --library <DIR>         Path to media library root directory (required)\n";
        echo "  --destination-id <ID>   Destination identifier (required with --apply)\n";
        echo "  --receipt <FILE>        Optional path to write a copy of the published receipt\n";
        echo "  --verify-only           Verify package without applying changes (default)\n";
        echo "  --apply                 Apply package and publish to library\n";
        echo "  --help, -h              Display this help message\n";
        exit(0);
    }
}

$packageDir = null;
$libraryDir = null;
$destinationId = null;
$receiptPath = null;
$verifyOnly = false;
$apply = false;

for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    if ($arg === '--package') {
        if (!isset($argv[$i + 1])) {
            fwrite(STDERR, "Error: Missing value for --package\n");
            exit(1);
        }
        $packageDir = $argv[++$i];
    } else if (str_starts_with($arg, '--package=')) {
        $packageDir = substr($arg, 10);
    } else if ($arg === '--library') {
        if (!isset($argv[$i + 1])) {
            fwrite(STDERR, "Error: Missing value for --library\n");
            exit(1);
        }
        $libraryDir = $argv[++$i];
    } else if (str_starts_with($arg, '--library=')) {
        $libraryDir = substr($arg, 10);
    } else if ($arg === '--destination-id') {
        if (!isset($argv[$i + 1])) {
            fwrite(STDERR, "Error: Missing value for --destination-id\n");
            exit(1);
        }
        $destinationId = $argv[++$i];
    } else if (str_starts_with($arg, '--destination-id=')) {
        $destinationId = substr($arg, 17);
    } else if ($arg === '--receipt') {
        if (!isset($argv[$i + 1])) {
            fwrite(STDERR, "Error: Missing value for --receipt\n");
            exit(1);
        }
        $receiptPath = $argv[++$i];
    } else if (str_starts_with($arg, '--receipt=')) {
        $receiptPath = substr($arg, 10);
    } else if ($arg === '--verify-only') {
        $verifyOnly = true;
    } else if ($arg === '--apply') {
        $apply = true;
    } else {
        fwrite(STDERR, "Error: Unrecognized option '{$arg}'\n");
        exit(1);
    }
}

// Mutually exclusive flags
if ($verifyOnly && $apply) {
    fwrite(STDERR, "Error: Options --verify-only and --apply are mutually exclusive.\n");
    exit(1);
}

// Default to verify-only if neither was specified
if (!$verifyOnly && !$apply) {
    $verifyOnly = true;
}

// Validate inputs BEFORE touching DB or loading DB configs
if ($packageDir === null || trim($packageDir) === '') {
    fwrite(STDERR, "Error: --package is required.\n");
    exit(1);
}
if (!is_dir($packageDir)) {
    fwrite(STDERR, "Error: Package directory does not exist: {$packageDir}\n");
    exit(1);
}

if ($libraryDir === null || trim($libraryDir) === '') {
    fwrite(STDERR, "Error: --library is required.\n");
    exit(1);
}
if (!is_dir($libraryDir)) {
    fwrite(STDERR, "Error: Library directory does not exist: {$libraryDir}\n");
    exit(1);
}

if ($apply) {
    if ($destinationId === null || trim($destinationId) === '') {
        fwrite(STDERR, "Error: --destination-id is required when --apply is set.\n");
        exit(1);
    }
    $secret = (string)getenv('KURA_DELIVERY_SECRET');
    if (strlen($secret) < 32) {
        fwrite(STDERR, "Error: KURA_DELIVERY_SECRET environment variable must be set and at least 32 bytes.\n");
        exit(1);
    }
} else {
    $secret = (string)getenv('KURA_DELIVERY_SECRET');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../services/PreparedMediaPackage.php';
require_once __DIR__ . '/../services/PreparedMediaImporter.php';

try {
    $options = [
        'apply' => $apply,
        'destination_id' => $destinationId ?? '',
        'receipt_path' => $receiptPath,
    ];

    $result = PreparedMediaImporter::import($packageDir, $libraryDir, $secret, $options);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}

<?php
/**
 * KuraStream - Subtitle Translation CLI
 *
 * Automatically translates English subtitles to Spanish (<videoBasename>.spa.srt)
 * using a local LibreTranslate instance, only when the video lacks Spanish subtitles.
 *
 * Usage:
 *   php php_backend/scripts/translate_subtitles.php [options] <path>
 *
 * Options:
 *   --help, -h          Show this help message and exit.
 *   --dry-run, -n       Inspect files and show planned actions without translating or writing files (default).
 *   --apply             Execute translation and write .spa.srt files (mutually exclusive with --dry-run / -n).
 *   --recursive, -r     Scan subdirectories recursively when a directory is specified.
 *   --file <path>       Explicit path to a video file.
 *   --dir <path>        Explicit path to a directory containing video files.
 *   --url <url>         LibreTranslate endpoint URL (defaults to SUBTITLE_TRANSLATE_URL env).
 *   --batch-size <n>    Number of dialogue lines per translation batch (default: 50, max: 200).
 *   --timeout <n>       HTTP request timeout in seconds (default: 30).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../services/SubtitleTranslator.php';

function printHelp(): void {
    echo <<<HELP
KuraStream Subtitle Translator CLI

Usage:
  php php_backend/scripts/translate_subtitles.php [options] [path]

Options:
  --help, -h          Show this help message and exit (code 0).
  --dry-run, -n       Dry run mode: inspect media and show translation plan without
                      calling the translation API or creating files (default).
                      Mutually exclusive with --apply.
  --apply             Execute translation and write <videoBasename>.spa.srt sidecars.
                      Requires local SUBTITLE_TRANSLATE_URL or --url.
                      Mutually exclusive with --dry-run / -n.
  --recursive, -r     Scan directory recursively. By default, only immediate files
                      in the target directory are inspected.
  --file <path>       Process a single video file.
  --dir <path>        Process all video files in the specified directory.
  --url <url>         LibreTranslate endpoint (defaults to SUBTITLE_TRANSLATE_URL).
                      Must be local loopback (localhost, 127.0.0.1, or ::1).
  --batch-size <n>    Dialogue strings per batch (default: 50, range: 1-200).
  --timeout <n>       HTTP request timeout in seconds (default: 30).

Environment Variables:
  SUBTITLE_TRANSLATE_URL
                      URL of local LibreTranslate endpoint (e.g. http://127.0.0.1:5000/translate).
  SUBTITLE_TRANSLATE_KEY / LIBRETRANSLATE_API_KEY
                      Optional API key passed to local LibreTranslate body. Never logged.

Examples:
  # Show translation plan for a single file (dry-run):
  php php_backend/scripts/translate_subtitles.php --dry-run /media/episode1.mkv

  # Show translation plan for a directory:
  php php_backend/scripts/translate_subtitles.php --dir /media/anime/

  # Translate subtitles with local LibreTranslate:
  SUBTITLE_TRANSLATE_URL=http://127.0.0.1:5000/translate \\
    php php_backend/scripts/translate_subtitles.php --apply --recursive /media/anime/

Rules:
  - Skips video if ANY Spanish subtitle exists (embedded stream or external sidecar).
  - Translates textual English subtitles (SRT, ASS, VTT, MOV_TEXT).
  - Skips bitmap subtitles (PGS, VobSub) with explicit reason ("OCR not implemented").
  - Output is strictly <videoBasename>.spa.srt (recognized as Spanish by KuraStream scanner).
  - Atomic publishing under per-target lock; re-verifies Spanish absence under lock.

HELP;
}

function parseCliArgs(array $argv): array {
    $options = [
        'help' => false,
        'apply' => false,
        'dry_run' => false,
        'recursive' => false,
        'file' => null,
        'dir' => null,
        'url' => null,
        'batch_size' => 50,
        'timeout' => 30,
        'target' => null,
    ];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];

        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
        } elseif ($arg === '--apply') {
            $options['apply'] = true;
        } elseif ($arg === '--dry-run' || $arg === '-n') {
            $options['dry_run'] = true;
        } elseif ($arg === '--recursive' || $arg === '-r') {
            $options['recursive'] = true;
        } elseif ($arg === '--file') {
            if (isset($argv[$i + 1])) {
                $options['file'] = $argv[++$i];
            }
        } elseif (str_starts_with($arg, '--file=')) {
            $options['file'] = substr($arg, 7);
        } elseif ($arg === '--dir') {
            if (isset($argv[$i + 1])) {
                $options['dir'] = $argv[++$i];
            }
        } elseif (str_starts_with($arg, '--dir=')) {
            $options['dir'] = substr($arg, 6);
        } elseif ($arg === '--url') {
            if (isset($argv[$i + 1])) {
                $options['url'] = $argv[++$i];
            }
        } elseif (str_starts_with($arg, '--url=')) {
            $options['url'] = substr($arg, 6);
        } elseif ($arg === '--batch-size') {
            if (isset($argv[$i + 1])) {
                $options['batch_size'] = (int)$argv[++$i];
            }
        } elseif (str_starts_with($arg, '--batch-size=')) {
            $options['batch_size'] = (int)substr($arg, 13);
        } elseif ($arg === '--timeout') {
            if (isset($argv[$i + 1])) {
                $options['timeout'] = (int)$argv[++$i];
            }
        } elseif (str_starts_with($arg, '--timeout=')) {
            $options['timeout'] = (int)substr($arg, 10);
        } elseif (!str_starts_with($arg, '-') && $options['target'] === null) {
            $options['target'] = $arg;
        }
    }

    return $options;
}

function collectVideoFiles(string $path, bool $recursive): array {
    $videoFiles = [];
    $validExts = SubtitleTranslator::VIDEO_EXTENSIONS;

    if (is_file($path)) {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, $validExts, true)) {
            $videoFiles[] = realpath($path) ?: $path;
        }
        return $videoFiles;
    }

    if (!is_dir($path)) {
        return [];
    }

    if ($recursive) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)
        );
        foreach ($it as $fileInfo) {
            if ($fileInfo->isFile()) {
                $ext = strtolower($fileInfo->getExtension());
                if (in_array($ext, $validExts, true)) {
                    $videoFiles[] = $fileInfo->getRealPath() ?: $fileInfo->getPathname();
                }
            }
        }
    } else {
        $entries = @scandir($path) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $path . DIRECTORY_SEPARATOR . $entry;
            if (is_file($full)) {
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                if (in_array($ext, $validExts, true)) {
                    $videoFiles[] = realpath($full) ?: $full;
                }
            }
        }
    }

    sort($videoFiles, SORT_NATURAL | SORT_FLAG_CASE);
    return $videoFiles;
}

// Main execution
$options = parseCliArgs($argv ?? []);

if ($options['help']) {
    printHelp();
    exit(0);
}

// Reject mutually exclusive execution mode flags
if ($options['apply'] && $options['dry_run']) {
    fwrite(STDERR, "Error: Cannot combine --apply with --dry-run (-n). Modes are mutually exclusive.\n");
    exit(1);
}

// Determine target path
$targetPath = $options['file'] ?? ($options['dir'] ?? $options['target']);
if (empty($targetPath)) {
    fwrite(STDERR, "Error: No target file or directory specified.\n");
    fwrite(STDERR, "Use --help for usage instructions.\n");
    exit(1);
}

if (!file_exists($targetPath)) {
    fwrite(STDERR, "Error: Target path does not exist: {$targetPath}\n");
    exit(1);
}

$isApply = $options['apply'];
$apiUrl = $options['url'] ?: (getenv('SUBTITLE_TRANSLATE_URL') ?: null);
$apiKey = getenv('SUBTITLE_TRANSLATE_KEY') ?: (getenv('LIBRETRANSLATE_API_KEY') ?: null);
$batchSize = max(1, min(200, (int)$options['batch_size']));
$timeout = max(5, (int)$options['timeout']);

if ($isApply) {
    if (empty($apiUrl)) {
        fwrite(STDERR, "Error: Translation endpoint not configured for --apply.\n");
        fwrite(STDERR, "Set SUBTITLE_TRANSLATE_URL environment variable or pass --url <endpoint>.\n");
        exit(1);
    }
    try {
        SubtitleTranslator::validateLocalUrl($apiUrl);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
        exit(1);
    }
}

$videoFiles = collectVideoFiles($targetPath, $options['recursive']);
if (empty($videoFiles)) {
    echo "No video files found matching supported extensions (" . implode(', ', SubtitleTranslator::VIDEO_EXTENSIONS) . ") in: {$targetPath}\n";
    exit(0);
}

$modeLabel = $isApply ? "APPLY (writing .spa.srt)" : "DRY RUN (no files will be written)";
echo "=== KuraStream Subtitle Translator ===\n";
echo "Mode:       {$modeLabel}\n";
echo "Target:     {$targetPath}\n";
echo "Recursive:  " . ($options['recursive'] ? 'yes' : 'no') . "\n";
echo "Videos:     " . count($videoFiles) . " found\n";
if ($isApply) {
    echo "Endpoint:   {$apiUrl}\n";
}
echo "--------------------------------------\n";

$stats = [
    'total' => count($videoFiles),
    'skip_has_spanish' => 0,
    'skip_no_english' => 0,
    'skip_bitmap_only' => 0,
    'skip_locked' => 0,
    'planned' => 0,
    'applied' => 0,
    'errors' => 0,
];

foreach ($videoFiles as $idx => $vFile) {
    $num = $idx + 1;
    $baseName = basename($vFile);

    try {
        $result = SubtitleTranslator::processVideo(
            $vFile,
            $isApply,
            $apiUrl,
            $apiKey,
            null,
            $batchSize,
            $timeout
        );

        $status = $result['status'] ?? 'unknown';

        switch ($status) {
            case 'skip_has_spanish':
                $stats['skip_has_spanish']++;
                echo "[{$num}/{$stats['total']}] [SKIP: HAS_SPANISH] {$baseName} - {$result['reason']}\n";
                break;

            case 'skip_no_english':
                $stats['skip_no_english']++;
                echo "[{$num}/{$stats['total']}] [SKIP: NO_ENGLISH] {$baseName} - {$result['reason']}\n";
                break;

            case 'skip_bitmap_only':
                $stats['skip_bitmap_only']++;
                echo "[{$num}/{$stats['total']}] [SKIP: BITMAP_ONLY] {$baseName} - {$result['reason']}\n";
                break;

            case 'skip_locked':
                $stats['skip_locked']++;
                echo "[{$num}/{$stats['total']}] [SKIP: LOCKED] {$baseName} - {$result['reason']}\n";
                break;

            case 'planned':
                $stats['planned']++;
                $targetName = basename($result['target_file']);
                echo "[{$num}/{$stats['total']}] [PLAN: WOULD_TRANSLATE] {$baseName} -> {$targetName} ({$result['reason']})\n";
                break;

            case 'applied':
                $stats['applied']++;
                $targetName = basename($result['target_file']);
                $bytes = $result['bytes'] ?? 0;
                echo "[{$num}/{$stats['total']}] [OK: TRANSLATED] {$baseName} -> {$targetName} ({$bytes} bytes)\n";
                break;

            default:
                $stats['errors']++;
                $reason = $result['reason'] ?? 'Unknown status';
                echo "[{$num}/{$stats['total']}] [ERROR] {$baseName} - {$reason}\n";
                break;
        }
    } catch (Throwable $e) {
        $stats['errors']++;
        echo "[{$num}/{$stats['total']}] [ERROR] {$baseName} - " . $e->getMessage() . "\n";
    }
}

echo "--------------------------------------\n";
echo "Summary:\n";
echo "  Total videos scanned:    {$stats['total']}\n";
echo "  Skipped (has Spanish):   {$stats['skip_has_spanish']}\n";
echo "  Skipped (no English):    {$stats['skip_no_english']}\n";
echo "  Skipped (bitmap only):   {$stats['skip_bitmap_only']}\n";
if ($stats['skip_locked'] > 0) {
    echo "  Skipped (locked):        {$stats['skip_locked']}\n";
}
if (!$isApply) {
    echo "  Planned for translation: {$stats['planned']}\n";
} else {
    echo "  Successfully translated: {$stats['applied']}\n";
}
echo "  Errors:                  {$stats['errors']}\n";

if ($stats['errors'] > 0) {
    exit(2);
}

exit(0);

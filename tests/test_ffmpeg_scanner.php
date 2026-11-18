<?php
define('TESTING_MODE', true);

require_once __DIR__ . '/../php_backend/services/FfmpegScanner.php';

echo "Running FFmpeg Scanner Tests...\n";

// Replacing parseFrameRate() with honest values without inventing defaults
assert(FfmpegScanner::parseFrameRate('24000/1001') === 23.976, '24000/1001 should parse to 23.976 fps');
assert(FfmpegScanner::parseFrameRate('24/1') === 24.0, '24/1 should parse to 24 fps');
assert(FfmpegScanner::parseFrameRate('60/1') === 60.0, '60/1 should parse to 60 fps');
assert(FfmpegScanner::parseFrameRate('30000/1001') === 29.97, '30000/1001 should parse to 29.97 fps');

// Honest zero/null handling - never invent 24.0 fps
assert(FfmpegScanner::parseFrameRate('') === 0.0, 'Missing frame rate must return 0.0 fps');
assert(FfmpegScanner::parseFrameRate(null) === 0.0, 'Null frame rate must return 0.0 fps');
assert(FfmpegScanner::parseFrameRate('24/0') === 0.0, 'Zero denominator must return 0.0 fps');
assert(FfmpegScanner::parseFrameRate('0/1') === 0.0, 'Zero frame rate must return 0.0 fps');
assert(FfmpegScanner::parseFrameRate('0.0001/1') === 0.0, 'Frame rates rounded to zero must return 0.0 fps');
assert(FfmpegScanner::parseFrameRate('-24/1') === 0.0, 'Non-positive frame rate must return 0.0 fps');
assert(FfmpegScanner::parseFrameRate('not-a-rate') === 0.0, 'Invalid frame rate must return 0.0 fps');

echo "✓ Frame-rate parsing preserves valid fps and honestly returns 0.0 on invalid input\n";

function ebcPhpCmd(string $code): string {
    $b64 = base64_encode($code);
    return escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("eval(base64_decode('$b64'));");
}

echo "Running FFmpeg executeBoundedCommand Tests...\n";

// 1. Quiet timed-out child (must return null promptly without waiting for sleep)
$t0 = microtime(true);
$resQuiet = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('sleep(4); echo 42;'), 1);
$elQuiet = microtime(true) - $t0;
assert($resQuiet === null, 'Quiet timed-out child must return null');
assert($elQuiet < 2.0, "Quiet timed-out child must finish promptly, took {$elQuiet}s");
echo "✓ Quiet child timeout returns null promptly ({$elQuiet}s)\n";

// 2. Success completed behavior (exit 0)
$resSuccess = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('echo "success_payload";'), 5);
assert($resSuccess === 'success_payload', "Expected 'success_payload', got " . var_export($resSuccess, true));
echo "✓ Success command returns output\n";

// 3. Nonzero completed exit returns output (font extraction relies on nonzero exit retaining output)
$resNonzero = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('fwrite(STDOUT, "dumped_attachment_output"); exit(1);'), 5);
assert($resNonzero === 'dumped_attachment_output', "Completed nonzero exit must return output, got " . var_export($resNonzero, true));
echo "✓ Nonzero completed command returns output\n";

// 4. Merged vs unmerged stderr
$resMerged = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('fwrite(STDOUT, "out_part\n"); fwrite(STDERR, "err_part\n");'), 5, true);
assert(str_contains($resMerged, 'out_part') && str_contains($resMerged, 'err_part'), 'Merged output must contain stdout and stderr');
echo "✓ Merged stderr contains stdout and stderr\n";

$resUnmerged = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('fwrite(STDOUT, "clean_json"); fwrite(STDERR, "corrupting_log");'), 5, false);
assert(trim($resUnmerged) === 'clean_json', 'Unmerged output must not contain stderr text');
echo "✓ Unmerged stderr preserves pristine stdout\n";

// 5. Large stdout and stderr without deadlocks
$largeStdout = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('echo str_repeat("A", 2097152);'), 10);
assert(strlen($largeStdout) === 2097152, 'Large 2MB stdout read without deadlock');
echo "✓ Large 2MB stdout completed without deadlock\n";

$largeMerged = FfmpegScanner::executeBoundedCommand(ebcPhpCmd('fwrite(STDOUT, str_repeat("A", 1048576)); fwrite(STDERR, str_repeat("B", 1048576));'), 10, true);
assert(strlen($largeMerged) >= 2097152, 'Large 2MB merged output read without deadlock');
echo "✓ Large 2MB merged stdout/stderr completed without deadlock\n";

// 6. Cleanup and no lingering child after timeout
$lingerMarker = sys_get_temp_dir() . '/kura_test_linger_' . getmypid() . '.txt';
@unlink($lingerMarker);
$lingerCmd = ebcPhpCmd('sleep(2); file_put_contents(' . var_export($lingerMarker, true) . ', "lingered");');
$resLinger = FfmpegScanner::executeBoundedCommand($lingerCmd, 1);
assert($resLinger === null, 'Linger test must timeout');
sleep(2);
$didLinger = file_exists($lingerMarker);
@unlink($lingerMarker);
assert(!$didLinger, 'Timed-out process tree must be killed and not linger');
echo "✓ Timed-out child process tree terminated with no lingering process\n";

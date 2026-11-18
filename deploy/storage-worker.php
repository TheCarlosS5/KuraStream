<?php
// Prepared packages arrive complete; this receiver only runs light maintenance.
require __DIR__ . '/../php_backend/worker.php';

$worker = new KuraWorker();
$worker->register('subtitles_prepare', static fn(array $job): array => [
    'skipped' => true,
    'reason' => 'Subtitles and fonts are prepared on the processing station.',
]);
$worker->register('library_scan', static function (array $job): array {
    throw new RuntimeException('Import prepared packages from the processing station instead of scanning media on this receiver.');
});
$worker->register('season_sync', static function (array $job): array {
    throw new RuntimeException('Run intro analysis on the processing station.');
});
$worker->run(in_array('--once', $argv, true));

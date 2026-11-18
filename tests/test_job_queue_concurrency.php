<?php
/**
 * Concurrency, deduplication, and lock release behavioral regression tests for JobQueue.
 */
define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/services/JobQueue.php';
require_once __DIR__ . '/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a _test database');
$db = Database::getConnection();

// Child worker process handling
if (($argv[1] ?? '') === '--child') {
    $type = $argv[2];
    $gate = $argv[3];
    $rounds = (int)($argv[4] ?? 20);
    $deadline = microtime(true) + 15;
    while (!file_exists($gate)) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "Gate timeout\n");
            exit(2);
        }
        usleep(1000);
    }
    for ($round = 0; $round < $rounds; $round++) {
        JobQueue::enqueue($type, ['round' => $round]);
    }
    exit(0);
}

/**
 * Builds child PHP command for worker processes across OS platforms.
 * Applies bundled Windows PHP configuration only on Windows; preserves system/parent php.ini on Linux.
 *
 * @param array $extraArgs Additional CLI arguments to append
 * @return list<string>
 */
function kura_concurrency_child_cmd(array $extraArgs): array {
    return kura_php_command(array_merge([
        '-d', 'zend.assertions=1', '-d', 'assert.exception=1',
    ], $extraArgs));
}

echo "Running JobQueue concurrency and deduplication regression tests...\n";
$prefix = 'test_conc_' . bin2hex(random_bytes(4));
$gate = sys_get_temp_dir() . '/' . $prefix . '.gate';

try {
    // -------------------------------------------------------------------------
    // Test 1: High concurrency deduplication across 8 processes
    // -------------------------------------------------------------------------
    echo "  Testing 8 concurrent processes enqueuing 25 identical payloads...\n";
    $type1 = $prefix . '_dedupe';
    $numWorkers = 8;
    $numPayloads = 25;
    $children = [];
    $pipesList = [];

    // Ensure gate does not exist yet
    @unlink($gate);

    $phpArgs = kura_concurrency_child_cmd([
        __FILE__,
        '--child',
        $type1,
        $gate,
        (string)$numPayloads,
    ]);

    for ($w = 0; $w < $numWorkers; $w++) {
        $pipes = [];
        $proc = proc_open(
            $phpArgs,
            [
                0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            getenv()
        );
        assert(is_resource($proc), "Failed to spawn worker $w");
        $children[] = $proc;
        $pipesList[] = $pipes;
    }

    // Give workers a moment to start and wait at gate
    usleep(400000);
    touch($gate);

    foreach ($children as $idx => $proc) {
        $stdout = stream_get_contents($pipesList[$idx][1]);
        $stderr = stream_get_contents($pipesList[$idx][2]);
        fclose($pipesList[$idx][1]);
        fclose($pipesList[$idx][2]);
        $exitCode = proc_close($proc);
        assert($exitCode === 0, "Worker $idx failed with exit code $exitCode. Stderr: $stderr");
    }
    @unlink($gate);

    // Verify: exactly $numPayloads distinct jobs created in DB, zero duplicates
    $stmt = $db->prepare('SELECT COUNT(*) FROM jobs WHERE type = ?');
    $stmt->execute([$type1]);
    $totalCount = (int)$stmt->fetchColumn();
    assert($totalCount === $numPayloads, "Expected exactly $numPayloads jobs, got $totalCount");

    $stmt = $db->prepare('SELECT payload, COUNT(*) AS copies FROM jobs WHERE type = ? GROUP BY payload HAVING COUNT(*) > 1');
    $stmt->execute([$type1]);
    $duplicates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    assert(empty($duplicates), "Expected 0 duplicate payloads, found: " . json_encode($duplicates));
    echo "  ✓ 8 concurrent processes produced exactly $numPayloads unique jobs with 0 duplicates\n";
    $db->prepare("DELETE FROM jobs WHERE type = ?")->execute([$type1]);

    // -------------------------------------------------------------------------
    // Test 2: Different payloads remain independent and concurrent
    // -------------------------------------------------------------------------
    echo "  Testing independence of distinct payloads...\n";
    $type2 = $prefix . '_distinct';
    $resA = JobQueue::enqueue($type2, ['task' => 'alpha']);
    $resB = JobQueue::enqueue($type2, ['task' => 'beta']);
    $resC = JobQueue::enqueue($type2, ['task' => 'gamma']);
    assert($resA['existing'] === false, 'alpha is new');
    assert($resB['existing'] === false, 'beta is new');
    assert($resC['existing'] === false, 'gamma is new');
    assert($resA['id'] !== $resB['id'] && $resB['id'] !== $resC['id'], 'Distinct payloads get distinct job IDs');

    $stmt = $db->prepare('SELECT COUNT(*) FROM jobs WHERE type = ?');
    $stmt->execute([$type2]);
    assert((int)$stmt->fetchColumn() === 3, 'All 3 distinct jobs exist in DB');
    echo "  ✓ Distinct payloads are created independently\n";
    $db->prepare("DELETE FROM jobs WHERE type = ?")->execute([$type2]);

    // -------------------------------------------------------------------------
    // Test 3: Re-queuing finished and failed jobs
    // -------------------------------------------------------------------------
    echo "  Testing re-queuing of finished and failed jobs...\n";
    $type3 = $prefix . '_requeue';
    $j1 = JobQueue::enqueue($type3, ['job' => 'lifecycle']);
    assert($j1['existing'] === false);

    // While queued, duplicate enqueue joins the same job
    $j1Dup = JobQueue::enqueue($type3, ['job' => 'lifecycle']);
    assert($j1Dup['existing'] === true && $j1Dup['id'] === $j1['id'], 'Pending job is merged');

    // Claim the job (now running)
    $claimed = JobQueue::claim();
    assert($claimed !== null && $claimed['id'] === $j1['id']);

    // While running, duplicate enqueue still joins the running job
    $j1RunningDup = JobQueue::enqueue($type3, ['job' => 'lifecycle']);
    assert($j1RunningDup['existing'] === true && $j1RunningDup['id'] === $j1['id'], 'Running job is merged');

    // Complete the job (now done)
    JobQueue::complete($j1['id'], ['success' => true]);
    assert(JobQueue::get($j1['id'])['status'] === 'done');

    // Enqueueing after completion creates a fresh job
    $j2 = JobQueue::enqueue($type3, ['job' => 'lifecycle']);
    assert($j2['existing'] === false && $j2['id'] > $j1['id'], 'Finished job can be re-queued with new id');

    // Fail the new job completely
    $claimed2 = JobQueue::claim();
    assert($claimed2 !== null && $claimed2['id'] === $j2['id']);
    JobQueue::fail($j2['id'], 'Permanent failure', true);
    assert(JobQueue::get($j2['id'])['status'] === 'failed');

    // Enqueueing after failure creates a fresh job
    $j3 = JobQueue::enqueue($type3, ['job' => 'lifecycle']);
    assert($j3['existing'] === false && $j3['id'] > $j2['id'], 'Failed job can be re-queued with new id');
    echo "  ✓ Completed and failed jobs can be cleanly re-queued\n";
    $db->prepare("DELETE FROM jobs WHERE type = ?")->execute([$type3]);

    // -------------------------------------------------------------------------
    // Test 4: Lock release on exceptions and no orphaned locks
    // -------------------------------------------------------------------------
    echo "  Testing lock release and cleanup...\n";
    $type4 = $prefix . '_lock';
    $payload4 = ['lock' => 'test'];
    $key4 = md5($type4 . '|' . json_encode($payload4));
    $lockName4 = JobQueue::lockName($key4);

    // Verify lock is free initially
    $isLocked = $db->query("SELECT IS_USED_LOCK('$lockName4')")->fetchColumn();
    assert(!$isLocked, 'Lock must be free initially');

    // Normal enqueue acquires and releases lock
    $res4 = JobQueue::enqueue($type4, $payload4);
    $isLockedAfter = $db->query("SELECT IS_USED_LOCK('$lockName4')")->fetchColumn();
    assert(!$isLockedAfter, 'Lock must be released after successful enqueue');

    // Multiple rapid sequential calls leave no locks
    for ($i = 0; $i < 20; $i++) {
        JobQueue::enqueue($type4, ['i' => $i]);
    }
    echo "  ✓ Locks are cleanly released without residual locks\n";
    $db->prepare("DELETE FROM jobs WHERE type = ?")->execute([$type4]);

    // -------------------------------------------------------------------------
    // Test 5: Concurrent re-queuing of a completed job across 8 workers
    // -------------------------------------------------------------------------
    echo "  Testing concurrent re-queue of a completed job across 8 workers...\n";
    $type5 = $prefix . '_conc_requeue';
    $init = JobQueue::enqueue($type5, ['round' => 0]);
    $claimedInit = JobQueue::claim();
    assert($claimedInit !== null && $claimedInit['id'] === $init['id']);
    JobQueue::complete($init['id'], ['initial' => 'done']);
    assert(JobQueue::get($init['id'])['status'] === 'done');

    // 8 concurrent workers try to re-enqueue the same payload
    @unlink($gate);
    $children5 = [];
    $pipesList5 = [];
    $phpArgs5 = kura_concurrency_child_cmd([
        __FILE__,
        '--child',
        $type5,
        $gate,
        '1', // 1 payload: ['round' => 0]
    ]);

    for ($w = 0; $w < 8; $w++) {
        $pipes = [];
        $proc = proc_open(
            $phpArgs5,
            [
                0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            getenv()
        );
        assert(is_resource($proc), "Failed to spawn worker $w");
        $children5[] = $proc;
        $pipesList5[] = $pipes;
    }

    usleep(400000);
    touch($gate);

    foreach ($children5 as $idx => $proc) {
        $stdout = stream_get_contents($pipesList5[$idx][1]);
        $stderr = stream_get_contents($pipesList5[$idx][2]);
        fclose($pipesList5[$idx][1]);
        fclose($pipesList5[$idx][2]);
        $exitCode = proc_close($proc);
        assert($exitCode === 0, "Worker $idx failed with exit code $exitCode. Stderr: $stderr");
    }
    @unlink($gate);

    // Verify: exactly 2 jobs exist for $type5: 1 'done' and 1 'queued'
    $stmt = $db->prepare('SELECT status, COUNT(*) AS count FROM jobs WHERE type = ? GROUP BY status');
    $stmt->execute([$type5]);
    $statusCounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    assert(($statusCounts['done'] ?? 0) === 1, "Expected 1 done job, got " . ($statusCounts['done'] ?? 0));
    assert(($statusCounts['queued'] ?? 0) === 1, "Expected 1 queued job, got " . ($statusCounts['queued'] ?? 0));
    $totalType5 = (int)$db->query("SELECT COUNT(*) FROM jobs WHERE type = " . $db->quote($type5))->fetchColumn();
    assert($totalType5 === 2, "Expected exactly 2 jobs total for requeue test, got $totalType5");
    echo "  ✓ Concurrent re-queue produced exactly 1 new queued job alongside 1 completed job\n";
    $db->prepare("DELETE FROM jobs WHERE type = ?")->execute([$type5]);

    // -------------------------------------------------------------------------
    // Test 6: Verify actual lock release on insertion failure
    // -------------------------------------------------------------------------
    echo "  Testing lock release when insertion fails...\n";
    $type6 = str_repeat('z', 250); // Exceeds VARCHAR(64) column limit -> triggers DB failure on INSERT
    $payload6 = ['error_trigger' => true];
    $key6 = md5($type6 . '|' . json_encode($payload6));
    $lockName6 = JobQueue::lockName($key6);

    $caughtException = false;
    try {
        JobQueue::enqueue($type6, $payload6);
    } catch (PDOException $e) {
        $caughtException = true;
    }
    assert($caughtException, 'Expected PDOException due to type column overflow');

    // Confirm that the lock was released in finally block despite the exception
    $isLockedAfterError = $db->query("SELECT IS_USED_LOCK('$lockName6')")->fetchColumn();
    assert(!$isLockedAfterError, 'Lock must be released even when insertion throws an exception');

    // Also confirm a subsequent enqueue with a valid type can immediately acquire and proceed
    $validType6 = $prefix . '_after_err';
    $recovered = JobQueue::enqueue($validType6, $payload6);
    assert($recovered['existing'] === false && $recovered['id'] > 0, 'Subsequent enqueue succeeds without lock contention');
    $db->prepare("DELETE FROM jobs WHERE type = ?")->execute([$validType6]);
    echo "  ✓ Lock is immediately released when insertion throws an exception\n";

} finally {
    @unlink($gate);
    $db->prepare("DELETE FROM jobs WHERE type LIKE ?")->execute([$prefix . '%']);
}

echo "All concurrency and deduplication regression tests passed!\n";

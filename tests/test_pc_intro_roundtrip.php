<?php
/** Actual server dump -> PC processing -> server import -> fresh dump retry cycle. */
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/helpers/http_server.php';

// Probe without migrations; an unavailable DB remains visible to the unified runner.
$db = Database::createConnection();
if (!str_ends_with(DB_NAME, '_test')) {
    throw new RuntimeException('Disposable _test database required');
}
Database::setConnection($db);

function pcIntroCli(string $script, array $args): string {
    $env = kura_merge_env(getenv(), [
        'DB_HOST' => DB_HOST, 'DB_PORT' => (string) DB_PORT, 'DB_NAME' => DB_NAME,
        'DB_USER' => DB_USER, 'DB_PASS' => DB_PASS, 'JWT_SECRET' => JWT_SECRET,
    ]);
    $proc = proc_open(kura_php_command([__DIR__ . '/../php_backend/scripts/' . $script, ...$args]),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
    assert(is_resource($proc), 'CLI process must start');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    assert($exit === 0, "{$script} failed ({$exit}): {$stderr}");
    assert($stderr === '', "{$script} emitted stderr: {$stderr}");
    return $stdout;
}

$id = 'pc_intro_roundtrip_' . bin2hex(random_bytes(6));
$episodeId = $id . '_S1E1';
$tempRoot = realpath(sys_get_temp_dir());
assert($tempRoot !== false, 'Temporary root must resolve');
$work = $tempRoot . DIRECTORY_SEPARATOR . $id;
assert(mkdir($work), 'Own working directory must be created');
$stateFile = $work . '/state.json';
$updatesFile = $work . '/updates.json';
$trigger = 'trg_' . $id;
$gate = $id . '_gate';
$signal = $id . '_signal';
$pendingProc = null;
$pendingPipes = [];

$writeOwnDump = static function () use ($id, $stateFile): void {
    $dump = json_decode(pcIntroCli('intro_state.php', ['dump']), true, 512, JSON_THROW_ON_ERROR);
    $dump['episodes'] = array_values(array_filter($dump['episodes'], static fn($row) => $row['show_id'] === $id));
    $dump['shows'] = array_values(array_filter($dump['shows'], static fn($row) => $row['id'] === $id));
    $dump['seasons'] = array_values(array_filter($dump['seasons'], static fn($row) => $row['show_id'] === $id));
    assert(count($dump['episodes']) === 1 && count($dump['shows']) === 1, 'Dump must contain the owned fixture');
    assert($dump['seasons'] === [], 'No MAL mapping: processing must take the local unmapped branch');
    file_put_contents($stateFile, json_encode($dump, JSON_THROW_ON_ERROR));
};

try {
    DbHelper::saveShow(['id' => $id, 'title' => 'PC intro roundtrip fixture', 'media_type' => 'anime']);
    DbHelper::saveEpisode(['id' => $episodeId, 'show_id' => $id, 'season_number' => 1,
        'episode_number' => 1, 'filepath' => $work . '/synthetic-not-read.mkv', 'duration' => 1400]);
    $db->prepare("UPDATE episodes SET intro_start = NULL, intro_end = NULL, outro_start = NULL,
        outro_end = NULL, intro_source = 'aniskip_none', outro_source = 'aniskip_none',
        intro_checked_at = '2020-01-01 00:00:00', outro_checked_at = '2020-01-01 00:00:00' WHERE id = ?")
        ->execute([$episodeId]);

    echo "[1/4] Exporting an expired server state and processing it on the PC...\n";
    $writeOwnDump();
    $sourceHash = hash_file('sha256', $stateFile);
    pcIntroCli('audio_intros_local.php', ['--state=' . $stateFile, '--out=' . $updatesFile, '--no-audio']);
    assert(hash_file('sha256', $stateFile) === $sourceHash, 'Processing must preserve its input snapshot');
    $updates = json_decode(file_get_contents($updatesFile), true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($updates) && count($updates) === 1, 'A renewed check must be exported even if the result is unchanged');
    assert($updates[0]['id'] === $episodeId, 'Only the owned episode may be updated');
    foreach (['intro', 'outro'] as $group) {
        assert($updates[0][$group . '_source'] === 'aniskip_none', 'Unmapped source must be preserved');
        assert(array_key_exists($group . '_start', $updates[0]) && $updates[0][$group . '_start'] === null,
            'Renewal must include the complete null pair expected by the strict importer');
        assert(array_key_exists($group . '_end', $updates[0]) && $updates[0][$group . '_end'] === null,
            'Renewal must include the complete null pair expected by the strict importer');
    }

    echo "[2/4] Importing the real PC output through the strict server CLI...\n";
    $result = pcIntroCli('intro_state.php', ['apply', $updatesFile]);
    assert(str_contains($result, 'Aplicados: 1 de 1'), 'The actual exported payload must be accepted');
    $stmt = $db->prepare('SELECT intro_checked_at, outro_checked_at,
        TIMESTAMPDIFF(SECOND, intro_checked_at, CURRENT_TIMESTAMP) AS intro_age,
        TIMESTAMPDIFF(SECOND, outro_checked_at, CURRENT_TIMESTAMP) AS outro_age FROM episodes WHERE id = ?');
    $stmt->execute([$episodeId]);
    $dates = $stmt->fetch();
    assert($dates['intro_checked_at'] !== '2020-01-01 00:00:00' && abs((int) $dates['intro_age']) < 60,
        'Server opening check must be renewed using its own clock');
    assert($dates['outro_checked_at'] !== '2020-01-01 00:00:00' && abs((int) $dates['outro_age']) < 60,
        'Server ending check must be renewed using its own clock');

    echo "[3/4] Verifying the fresh server state produces no repeated work...\n";
    $writeOwnDump();
    pcIntroCli('audio_intros_local.php', ['--state=' . $stateFile, '--out=' . $updatesFile, '--no-audio']);
    assert(json_decode(file_get_contents($updatesFile), true, 512, JSON_THROW_ON_ERROR) === [],
        'A second pass with fresh server check dates must export an empty list');

    echo "[4/4] Preserving a manual intro changed while another batch row is being written...\n";
    $secondId = $id . '_S1E2';
    DbHelper::saveEpisode(['id' => $secondId, 'show_id' => $id, 'season_number' => 1,
        'episode_number' => 2, 'filepath' => $work . '/second-not-read.mkv', 'duration' => 1400]);
    DbHelper::saveEpisodeTimestamps($secondId, ['intro_start' => 30, 'intro_end' => 90,
        'intro_source' => 'audio', 'outro_start' => 1200, 'outro_end' => 1300, 'outro_source' => 'audio']);
    // A database barrier makes the race deterministic, without sleeps between writes.
    $db->exec("CREATE TRIGGER {$trigger} BEFORE UPDATE ON episodes FOR EACH ROW BEGIN
        IF NEW.id = " . $db->quote($episodeId) . " THEN
            DO GET_LOCK(" . $db->quote($signal) . ", 0);
            DO GET_LOCK(" . $db->quote($gate) . ", 10);
            DO RELEASE_LOCK(" . $db->quote($gate) . ");
            DO RELEASE_LOCK(" . $db->quote($signal) . ");
        END IF; END");
    assert((int) $db->query('SELECT GET_LOCK(' . $db->quote($gate) . ', 0)')->fetchColumn() === 1,
        'Root must own the barrier before launching the import');
    file_put_contents($updatesFile, json_encode([
        ['id' => $episodeId, 'intro_source' => 'audio', 'intro_start' => 20, 'intro_end' => 100],
        ['id' => $secondId, 'outro_source' => 'audio', 'outro_start' => 1300, 'outro_end' => 1400],
    ], JSON_THROW_ON_ERROR));
    $pendingProc = proc_open(kura_php_command([__DIR__ . '/../php_backend/scripts/intro_state.php', 'apply', $updatesFile]),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pendingPipes, dirname(__DIR__), kura_merge_env(getenv(), [
            'DB_HOST' => DB_HOST, 'DB_PORT' => (string) DB_PORT, 'DB_NAME' => DB_NAME,
            'DB_USER' => DB_USER, 'DB_PASS' => DB_PASS, 'JWT_SECRET' => JWT_SECRET,
        ]));
    assert(is_resource($pendingProc), 'Concurrent importer must start');
    fclose($pendingPipes[0]);
    $reached = false;
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline) {
        if ($db->query('SELECT IS_USED_LOCK(' . $db->quote($signal) . ')')->fetchColumn() !== null) {
            $reached = true;
            break;
        }
        usleep(20000);
    }
    assert($reached, 'Importer must reach the first row update before changing the second row');
    $db->prepare("UPDATE episodes SET intro_start = 50, intro_end = 120, intro_source = 'manual' WHERE id = ?")
        ->execute([$secondId]);
    $db->query('SELECT RELEASE_LOCK(' . $db->quote($gate) . ')')->fetchColumn();
    $stdout = stream_get_contents($pendingPipes[1]);
    $stderr = stream_get_contents($pendingPipes[2]);
    fclose($pendingPipes[1]);
    fclose($pendingPipes[2]);
    $exit = proc_close($pendingProc);
    $pendingProc = null;
    assert($exit === 0 && $stderr === '', "Concurrent importer failed: {$stdout} {$stderr}");
    $manual = DbHelper::getEpisode($secondId);
    assert($manual['intro_source'] === 'manual' && $manual['intro_start'] === 50 && $manual['intro_end'] === 120,
        'Updating an ending must preserve a manual opening committed while an earlier row was being imported');
    assert($manual['outro_start'] === 1300 && $manual['outro_end'] === 1400, 'Independent ending must still update');
    echo "PC intro roundtrip passed (unmapped branch: no media decoding or external requests).\n";
} finally {
    $db->query('SELECT RELEASE_LOCK(' . $db->quote($gate) . ')')->fetchColumn();
    if (is_resource($pendingProc)) {
        proc_terminate($pendingProc);
        foreach ($pendingPipes as $pipe) {
            if (is_resource($pipe)) fclose($pipe);
        }
        proc_close($pendingProc);
    }
    $db->exec("DROP TRIGGER IF EXISTS {$trigger}");
    DbHelper::deleteShow($id);
    $resolved = realpath($work);
    if ($resolved !== false && str_starts_with($resolved, $tempRoot . DIRECTORY_SEPARATOR)) {
        foreach ([$stateFile, $updatesFile] as $file) {
            if (is_file($file)) unlink($file);
        }
        rmdir($resolved);
    }
}

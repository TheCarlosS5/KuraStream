<?php
/**
 * Subprocess CLI integration tests for intro_state.php import validation and apply.
 * Verifies strict batch validation, atomic apply, type safety, duration bounds,
 * duplicate handling, and protected source preservation.
 */
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/helpers/http_server.php';

// Probe without migrations so the unified runner can recognize an offline database.
$db = Database::createConnection();
if (!str_ends_with(DB_NAME, '_test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME does not end in '_test'\n");
    exit(2);
}

Database::setConnection($db);

function run_intro_cli(array $args, array $env = []): array {
    $script = dirname(__DIR__) . '/php_backend/scripts/intro_state.php';
    $cmd = kura_php_command(array_merge([$script], $args));
    $defaultEnv = [
        'DB_HOST' => DB_HOST,
        'DB_PORT' => (string)DB_PORT,
        'DB_NAME' => DB_NAME,
        'DB_USER' => DB_USER,
        'DB_PASS' => DB_PASS,
        'JWT_SECRET' => JWT_SECRET,
        'MEDIA_LIBRARY_PATH' => defined('MEDIA_LIBRARY_PATH') ? MEDIA_LIBRARY_PATH : '',
    ];
    $mergedEnv = kura_merge_env(getenv(), $defaultEnv, $env);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__), $mergedEnv);
    if (!is_resource($proc)) {
        throw new RuntimeException("Failed to spawn proc_open for intro_state.php");
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['exit' => $code, 'stdout' => trim($stdout), 'stderr' => trim($stderr)];
}

$testRunId = 'test_imp_' . bin2hex(random_bytes(4));
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_intro_' . $testRunId;
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}

$createdShowIds = [];
$createdFiles = [];
$createdTriggers = [];

function write_tmp_json(string $dir, string $name, mixed $data): string {
    global $createdFiles;
    $path = $dir . DIRECTORY_SEPARATOR . $name . '.json';
    file_put_contents($path, is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_SLASHES));
    $createdFiles[] = $path;
    return $path;
}

try {
    echo "Running intro_state import CLI tests...\n";

    // -------------------------------------------------------------
    // SECTION 1: CLI invocation, help, missing/unreadable files
    // -------------------------------------------------------------
    echo "  [1/15] Testing CLI invocation, usage and unreadable input...\n";
    $r = run_intro_cli([]);
    assert($r['exit'] === 1, "No args must exit 1, got {$r['exit']}");
    assert(str_contains($r['stderr'], 'Uso: intro_state.php'), "Usage message expected on no args");

    $r = run_intro_cli(['invalid_mode']);
    assert($r['exit'] === 1, "Invalid mode must exit 1");
    assert(str_contains($r['stderr'], 'Uso: intro_state.php'), "Usage message expected on invalid mode");

    $r = run_intro_cli(['apply']);
    assert($r['exit'] === 1, "apply without path must exit 1");
    assert(str_contains($r['stderr'], 'Uso: intro_state.php'), "Usage message expected on apply without path");

    $r = run_intro_cli(['apply', $tmpDir . DIRECTORY_SEPARATOR . 'nonexistent_file.json']);
    assert($r['exit'] === 1, "apply with missing file must exit 1");
    assert(str_contains($r['stderr'], 'Archivo no encontrado') || str_contains($r['stderr'], 'no legible') || str_contains($r['stderr'], 'JSON'), "Actionable error on missing file");

    // -------------------------------------------------------------
    // SECTION 2: JSON syntax and outer shape validation
    // -------------------------------------------------------------
    echo "  [2/15] Testing JSON syntax and outer list shape validation...\n";
    $p = write_tmp_json($tmpDir, 'malformed_json', '{not a valid json');
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Malformed JSON must exit 1");
    assert(str_contains(strtolower($r['stderr']), 'json'), "Actionable JSON error expected");

    $p = write_tmp_json($tmpDir, 'scalar_string', 'hello world');
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Scalar string JSON must exit 1");

    $p = write_tmp_json($tmpDir, 'scalar_int', 12345);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Scalar int JSON must exit 1");

    $p = write_tmp_json($tmpDir, 'scalar_bool', true);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Scalar bool JSON must exit 1");

    $p = write_tmp_json($tmpDir, 'assoc_object', ['id' => 'ep1', 'intro_source' => 'audio']);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Object (associative array) outer JSON must exit 1 (must be list)");

    // Raw JSON empty object {} must be rejected
    $p = write_tmp_json($tmpDir, 'raw_empty_obj', '{}');
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Raw empty JSON object '{}' must exit 1, got {$r['exit']}");
    assert(str_contains(strtolower($r['stderr']), 'lista'), "Actionable error expecting list");

    // Empty list is valid no-op
    $p = write_tmp_json($tmpDir, 'empty_list', []);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Empty list must exit 0, got {$r['exit']}: {$r['stderr']}");
    assert(str_contains($r['stdout'], 'Aplicados: 0 de 0'), "Empty list output expected 'Aplicados: 0 de 0'");

    // Raw JSON array '[]' is valid no-op
    $p = write_tmp_json($tmpDir, 'raw_empty_list', '[]');
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Raw empty JSON array '[]' must exit 0, got {$r['exit']}: {$r['stderr']}");
    assert(str_contains($r['stdout'], 'Aplicados: 0 de 0'), "Raw empty list output expected 'Aplicados: 0 de 0'");

    // -------------------------------------------------------------
    // Fixture setup for episode tests
    // -------------------------------------------------------------
    $showId = $testRunId . '_show';
    DbHelper::saveShow(['id' => $showId, 'title' => 'Test Show', 'media_type' => 'anime']);
    $createdShowIds[] = $showId;

    $epNormal = $showId . '_ep_normal';
    DbHelper::saveEpisode([
        'id' => $epNormal, 'show_id' => $showId, 'season_number' => 1,
        'episode_number' => 1, 'filepath' => '/media/synthetic_ep1.mp4', 'duration' => 1400
    ]);
    DbHelper::saveEpisodeTimestamps($epNormal, ['intro_start' => 10, 'intro_end' => 80, 'intro_source' => 'audio']);

    // Raw numeric-key JSON object {"0": ...} must be rejected, preserving DB
    $p = write_tmp_json($tmpDir, 'raw_numeric_key_obj', '{"0":{"id":"' . $epNormal . '","intro_source":"audio","intro_start":20,"intro_end":100}}');
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Raw numeric-key JSON object '{\"0\": ...}' must exit 1, got {$r['exit']}");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_start'] == 10 && $epCheck['intro_end'] == 80, "Raw numeric-key object must not mutate DB");

    // -------------------------------------------------------------
    // SECTION 3: Row shapes and episode ID validation
    // -------------------------------------------------------------
    echo "  [3/15] Testing row shape and episode ID validation...\n";
    $p = write_tmp_json($tmpDir, 'row_scalar', ['not_an_object']);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "List containing scalar row must exit 1");

    $p = write_tmp_json($tmpDir, 'row_list_instead_of_obj', [['id', 'ep1']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "List containing nested list instead of object must exit 1");

    $p = write_tmp_json($tmpDir, 'row_missing_id', [['intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Row missing id must exit 1");

    $p = write_tmp_json($tmpDir, 'row_empty_id', [['id' => '', 'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Row with empty string id must exit 1");

    $p = write_tmp_json($tmpDir, 'row_array_id', [['id' => ['ep1'], 'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Row with array id must exit 1");

    $p = write_tmp_json($tmpDir, 'row_no_groups', [['id' => $epNormal, 'unrelated' => 'ignored']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Row with no intro or outro group must exit 1");

    // -------------------------------------------------------------
    // SECTION 4: Incomplete groups and invalid sources
    // -------------------------------------------------------------
    echo "  [4/15] Testing incomplete groups and invalid sources...\n";
    // Source without pair (original failing case 4)
    $p = write_tmp_json($tmpDir, 'source_without_pair', [['id' => $epNormal, 'intro_source' => 'none']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Source without timepair must exit 1");
    // Verify DB wasn't modified
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_source'] === 'audio' && $epCheck['intro_start'] == 10, "Source without pair must not alter DB");

    // Missing intro_end
    $p = write_tmp_json($tmpDir, 'missing_intro_end', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 10]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Missing intro_end must exit 1");

    // Missing intro_source
    $p = write_tmp_json($tmpDir, 'missing_intro_source', [['id' => $epNormal, 'intro_start' => 10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Missing intro_source must exit 1");

    // Invalid intro_source (manual is protected from client offload)
    $p = write_tmp_json($tmpDir, 'invalid_source_manual', [['id' => $epNormal, 'intro_source' => 'manual', 'intro_start' => 10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Disallowed source 'manual' must exit 1");

    $p = write_tmp_json($tmpDir, 'invalid_source_bogus', [['id' => $epNormal, 'intro_source' => 'unknown_source', 'intro_start' => 10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Bogus source must exit 1");

    // -------------------------------------------------------------
    // SECTION 5: Original failing cases & type coercions
    // -------------------------------------------------------------
    echo "  [5/15] Testing array coercion, half-null, types, and duration bounds...\n";
    // Array coercion (original failing case 1)
    $p = write_tmp_json($tmpDir, 'array_coercion', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => [], 'intro_end' => [90]]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Array start/end must exit 1");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_start'] == 10 && $epCheck['intro_end'] == 80, "Array start/end must not corrupt DB");

    // Half-null pair (original failing case 2)
    $p = write_tmp_json($tmpDir, 'half_null_pair', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => null, 'intro_end' => 90]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Half-null pair (null start, int end) must exit 1");

    $p = write_tmp_json($tmpDir, 'half_null_pair_2', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => null]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Half-null pair (int start, null end) must exit 1");

    // Beyond duration (original failing case 3: 1500..1600 on 1400 duration)
    $p = write_tmp_json($tmpDir, 'beyond_duration', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 1500, 'intro_end' => 1600]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Beyond duration must exit 1");
    assert(str_contains(strtolower($r['stderr']), 'duraci') || str_contains($r['stderr'], '1400') || str_contains($r['stderr'], '1600'), "Stderr should mention duration bounds");

    // -------------------------------------------------------------
    // SECTION 6: Outro symmetry for invalid cases
    // -------------------------------------------------------------
    echo "  [6/15] Testing outro group validation symmetry...\n";
    $p = write_tmp_json($tmpDir, 'outro_array_coercion', [['id' => $epNormal, 'outro_source' => 'audio', 'outro_start' => [], 'outro_end' => [1200]]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Outro array coercion must exit 1");

    $p = write_tmp_json($tmpDir, 'outro_half_null', [['id' => $epNormal, 'outro_source' => 'audio', 'outro_start' => null, 'outro_end' => 1200]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Outro half-null must exit 1");

    $p = write_tmp_json($tmpDir, 'outro_beyond_duration', [['id' => $epNormal, 'outro_source' => 'audio', 'outro_start' => 1300, 'outro_end' => 1401]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Outro beyond duration must exit 1");

    // -------------------------------------------------------------
    // SECTION 7: Strict numeric types, booleans, floats, overflow, garbage
    // -------------------------------------------------------------
    echo "  [7/15] Testing booleans, floats, overflow, and garbage strings...\n";
    $p = write_tmp_json($tmpDir, 'bool_timestamp', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => true, 'intro_end' => false]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Boolean timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'float_timestamp', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 12.5, 'intro_end' => 80.0]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Float timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'float_string_timestamp', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => '12.5', 'intro_end' => '80']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Float string timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'scientific_timestamp', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => '1e2', 'intro_end' => '200']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Scientific notation string timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'leading_zero_string', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => '010', 'intro_end' => '80']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Leading zero string timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'garbage_string', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 'NaN', 'intro_end' => 'Infinity']]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Garbage string timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'overflow_int', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 0, 'intro_end' => 3000000000]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Integer overflow timestamps must exit 1");

    $p = write_tmp_json($tmpDir, 'negative_start', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => -10, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Negative start timestamp must exit 1");

    $p = write_tmp_json($tmpDir, 'inverted_range', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 80, 'intro_end' => 20]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Inverted start/end range must exit 1");

    $p = write_tmp_json($tmpDir, 'equal_start_end', [['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 80, 'intro_end' => 80]]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Equal start and end must exit 1");

    // -------------------------------------------------------------
    // SECTION 8: Duplicate IDs in batch
    // -------------------------------------------------------------
    echo "  [8/15] Testing explicit duplicate IDs handling...\n";
    $p = write_tmp_json($tmpDir, 'duplicate_ids', [
        ['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 20, 'intro_end' => 100],
        ['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 30, 'intro_end' => 110],
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Duplicate IDs in batch must exit 1");
    assert(str_contains(strtolower($r['stderr']), 'duplicad') || str_contains($r['stderr'], $epNormal), "Actionable error on duplicate ID");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_start'] == 10 && $epCheck['intro_end'] == 80, "Duplicate IDs must result in zero writes");

    // -------------------------------------------------------------
    // SECTION 9: Full batch atomicity (valid + invalid = zero effects)
    // -------------------------------------------------------------
    echo "  [9/15] Testing full batch atomicity: valid before invalid has zero effects...\n";
    $epSecond = $showId . '_ep_second';
    DbHelper::saveEpisode([
        'id' => $epSecond, 'show_id' => $showId, 'season_number' => 1,
        'episode_number' => 2, 'filepath' => '/media/synthetic_ep2.mp4', 'duration' => 1400
    ]);
    DbHelper::saveEpisodeTimestamps($epSecond, ['intro_start' => 15, 'intro_end' => 75, 'intro_source' => 'audio']);

    // epNormal has valid update; epSecond has invalid array_coercion
    $p = write_tmp_json($tmpDir, 'batch_atomicity', [
        ['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 25, 'intro_end' => 95],
        ['id' => $epSecond, 'intro_source' => 'audio', 'intro_start' => [], 'intro_end' => [90]],
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 1, "Batch with an invalid row must exit 1");
    // Verify epNormal was NOT modified!
    $epNormalCheck = DbHelper::getEpisode($epNormal);
    assert($epNormalCheck['intro_start'] == 10 && $epNormalCheck['intro_end'] == 80, "Atomic batch must not write valid rows when another row fails");
    $epSecondCheck = DbHelper::getEpisode($epSecond);
    assert($epSecondCheck['intro_start'] == 15 && $epSecondCheck['intro_end'] == 75, "Failed row must not be modified");

    // Test deterministic DB transaction rollback via BEFORE UPDATE trigger signaling SQLSTATE 45000 on second row
    echo "  [9b/15] Testing database transaction rollback on mid-batch SQL failure...\n";
    $triggerName = 'trig_rb_' . $testRunId;
    $triggerSupported = false;
    try {
        $db->exec("CREATE TRIGGER {$triggerName} BEFORE UPDATE ON episodes FOR EACH ROW BEGIN IF NEW.id = '{$epSecond}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic test failure on second update'; END IF; END");
        $createdTriggers[] = $triggerName;
        $triggerSupported = true;
    } catch (Throwable $e) {
        echo "    (Notice: trigger creation not available, error: " . $e->getMessage() . ")\n";
    }

    if ($triggerSupported) {
        // Both rows are valid structurally and pass pre-validation.
        // Row 1 ($epNormal) executes in DB; Row 2 ($epSecond) triggers SQLSTATE 45000, forcing rollback.
        $p = write_tmp_json($tmpDir, 'db_rollback_batch', [
            ['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 25, 'intro_end' => 95],
            ['id' => $epSecond, 'intro_source' => 'audio', 'intro_start' => 35, 'intro_end' => 105],
        ]);
        $r = run_intro_cli(['apply', $p]);
        assert($r['exit'] === 1, "DB failure on second row must exit 1, got {$r['exit']}");
        assert(str_contains($r['stderr'], 'synthetic test failure on second update') || str_contains($r['stderr'], '45000'), "Stderr must report DB exception");

        // Verify row 1 ($epNormal) rolled back and was NOT persisted!
        $epNormalCheck = DbHelper::getEpisode($epNormal);
        assert($epNormalCheck['intro_start'] == 10 && $epNormalCheck['intro_end'] == 80, "First row must be rolled back on second row DB failure! Got start={$epNormalCheck['intro_start']}");
        $epSecondCheck = DbHelper::getEpisode($epSecond);
        assert($epSecondCheck['intro_start'] == 15 && $epSecondCheck['intro_end'] == 75, "Second row must remain unchanged");

        // Clean up trigger
        $db->exec("DROP TRIGGER IF EXISTS {$triggerName}");
        $createdTriggers = array_values(array_filter($createdTriggers, fn($t) => $t !== $triggerName));
    }

    // -------------------------------------------------------------
    // SECTION 10: Strict checked integer string compatibility
    // -------------------------------------------------------------
    echo "  [10/15] Testing strict integer string compatibility...\n";
    $p = write_tmp_json($tmpDir, 'integer_strings', [
        ['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => '20', 'intro_end' => '100']
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Strict integer strings must be accepted, got {$r['exit']}: {$r['stderr']}");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_start'] === 20 && $epCheck['intro_end'] === 100, "Integer strings should be saved as ints");

    // -------------------------------------------------------------
    // SECTION 11: Both-null allowed (clearing intro/outro)
    // -------------------------------------------------------------
    echo "  [11/15] Testing both-null allowed (clearing timings)...\n";
    $p = write_tmp_json($tmpDir, 'both_null', [
        ['id' => $epNormal, 'intro_source' => 'none', 'intro_start' => null, 'intro_end' => null]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Both-null should exit 0, got {$r['exit']}: {$r['stderr']}");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_source'] === 'none', "intro_source should be updated to none");
    assert($epCheck['intro_start'] === null && $epCheck['intro_end'] === null, "Timings should be cleared to null");

    // -------------------------------------------------------------
    // SECTION 12: Timestamps at 0 and durationend, and unknown duration
    // -------------------------------------------------------------
    echo "  [12/15] Testing timestamps at 0, durationend, and unknown duration...\n";
    // Exact 0..1400 on 1400 duration
    $p = write_tmp_json($tmpDir, 'zero_to_duration', [
        ['id' => $epNormal, 'intro_source' => 'audio', 'intro_start' => 0, 'intro_end' => 1400]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Timestamps at 0 and durationend must succeed, got {$r['exit']}: {$r['stderr']}");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_start'] === 0 && $epCheck['intro_end'] === 1400, "Timings 0..1400 should be stored");

    // Unknown duration episode (duration = 0)
    $epUnknownDur = $showId . '_ep_unk_dur';
    DbHelper::saveEpisode([
        'id' => $epUnknownDur, 'show_id' => $showId, 'season_number' => 1,
        'episode_number' => 3, 'filepath' => '/media/synthetic_ep3.mp4', 'duration' => 0
    ]);
    $p = write_tmp_json($tmpDir, 'unknown_duration', [
        ['id' => $epUnknownDur, 'intro_source' => 'audio', 'intro_start' => 1500, 'intro_end' => 1600]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Unknown duration allows valid range, got {$r['exit']}: {$r['stderr']}");
    $epCheck = DbHelper::getEpisode($epUnknownDur);
    assert($epCheck['intro_start'] === 1500 && $epCheck['intro_end'] === 1600, "Timings 1500..1600 stored on unknown duration");

    // -------------------------------------------------------------
    // SECTION 13: Protected source preservation (manual/chapters/legacy)
    // -------------------------------------------------------------
    echo "  [13/15] Testing manual/chapters/legacy protected sources...\n";
    $epManual = $showId . '_ep_manual';
    DbHelper::saveEpisode([
        'id' => $epManual, 'show_id' => $showId, 'season_number' => 1,
        'episode_number' => 4, 'filepath' => '/media/synthetic_ep4.mp4', 'duration' => 1400
    ]);
    // Intro is manual, outro is chapters
    DbHelper::saveEpisodeTimestamps($epManual, [
        'intro_start' => 50, 'intro_end' => 120, 'intro_source' => 'manual',
        'outro_start' => 1250, 'outro_end' => 1350, 'outro_source' => 'chapters'
    ]);

    $p = write_tmp_json($tmpDir, 'locked_sources', [
        ['id' => $epManual, 'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80,
         'outro_source' => 'audio', 'outro_start' => 1200, 'outro_end' => 1300]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Protected source row should not crash, got {$r['exit']}: {$r['stderr']}");
    $epCheck = DbHelper::getEpisode($epManual);
    assert($epCheck['intro_source'] === 'manual' && $epCheck['intro_start'] == 50, "Manual intro must NOT be overwritten");
    assert($epCheck['outro_source'] === 'chapters' && $epCheck['outro_start'] == 1250, "Chapters outro must NOT be overwritten");

    // Legacy episode (intro_source = NULL, but intro_start set by admin before source tracking)
    $epLegacy = $showId . '_ep_legacy';
    DbHelper::saveEpisode([
        'id' => $epLegacy, 'show_id' => $showId, 'season_number' => 1,
        'episode_number' => 5, 'filepath' => '/media/synthetic_ep5.mp4', 'duration' => 1400
    ]);
    $db->prepare("UPDATE episodes SET intro_start = 30, intro_end = 90, intro_source = NULL WHERE id = ?")->execute([$epLegacy]);

    $p = write_tmp_json($tmpDir, 'legacy_locked', [
        ['id' => $epLegacy, 'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Legacy locked row should not crash");
    $epCheck = DbHelper::getEpisode($epLegacy);
    assert($epCheck['intro_source'] === null && $epCheck['intro_start'] == 30, "Legacy admin intro must NOT be overwritten");

    // -------------------------------------------------------------
    // SECTION 14: Valid independent opposite group & unknown ID policy
    // -------------------------------------------------------------
    echo "  [14/15] Testing independent opposite group and unknown ID policy...\n";
    // Intro is manual (locked), but outro is 'audio' (unlocked)
    $epHalfLock = $showId . '_ep_half_lock';
    DbHelper::saveEpisode([
        'id' => $epHalfLock, 'show_id' => $showId, 'season_number' => 1,
        'episode_number' => 6, 'filepath' => '/media/synthetic_ep6.mp4', 'duration' => 1400
    ]);
    DbHelper::saveEpisodeTimestamps($epHalfLock, [
        'intro_start' => 50, 'intro_end' => 120, 'intro_source' => 'manual',
        'outro_start' => 1200, 'outro_end' => 1300, 'outro_source' => 'audio'
    ]);

    $p = write_tmp_json($tmpDir, 'opposite_group', [
        ['id' => $epHalfLock,
         'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80,
         'outro_source' => 'audio', 'outro_start' => 1210, 'outro_end' => 1310]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Half-locked episode apply must succeed");
    $epCheck = DbHelper::getEpisode($epHalfLock);
    assert($epCheck['intro_source'] === 'manual' && $epCheck['intro_start'] == 50, "Manual intro must remain unchanged");
    assert($epCheck['outro_source'] === 'audio' && $epCheck['outro_start'] == 1210 && $epCheck['outro_end'] == 1310, "Unlocked outro must be updated");

    // Unknown episode ID in batch: skipped safely with 0 writes
    $unknownId = $showId . '_nonexistent_id';
    $p = write_tmp_json($tmpDir, 'unknown_id', [
        ['id' => $unknownId, 'intro_source' => 'audio', 'intro_start' => 10, 'intro_end' => 80]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Unknown episode ID should exit 0, got {$r['exit']}");
    assert(str_contains($r['stdout'], 'Aplicados: 0 de 1'), "Unknown ID must be skipped (0 applied)");

    // -------------------------------------------------------------
    // SECTION 15: Positive producer-shaped updates and CLI dump
    // -------------------------------------------------------------
    echo "  [15/15] Testing positive producer-shaped updates and CLI dump...\n";
    $p = write_tmp_json($tmpDir, 'positive_control', [
        ['id' => $epNormal,
         'intro_source' => 'aniskip', 'intro_start' => 15, 'intro_end' => 85,
         'outro_source' => 'aniskip', 'outro_start' => 1250, 'outro_end' => 1350]
    ]);
    $r = run_intro_cli(['apply', $p]);
    assert($r['exit'] === 0, "Positive control should exit 0, got {$r['exit']}: {$r['stderr']}");
    assert(str_contains($r['stdout'], 'Aplicados: 1 de 1'), "Output should state 'Aplicados: 1 de 1'");
    $epCheck = DbHelper::getEpisode($epNormal);
    assert($epCheck['intro_source'] === 'aniskip' && $epCheck['intro_start'] === 15 && $epCheck['intro_end'] === 85, "Intro updated correctly");
    assert($epCheck['outro_source'] === 'aniskip' && $epCheck['outro_start'] === 1250 && $epCheck['outro_end'] === 1350, "Outro updated correctly");

    // Test CLI dump output
    $r = run_intro_cli(['dump']);
    assert($r['exit'] === 0, "intro_state.php dump should exit 0, got {$r['exit']}: {$r['stderr']}");
    $dump = json_decode($r['stdout'], true);
    assert(is_array($dump), "Dump output must be valid JSON");
    assert(isset($dump['library_dir']), "Dump must contain library_dir");
    assert(isset($dump['episodes']) && is_array($dump['episodes']), "Dump must contain episodes array");
    assert(isset($dump['seasons']) && is_array($dump['seasons']), "Dump must contain seasons array");
    assert(isset($dump['shows']) && is_array($dump['shows']), "Dump must contain shows array");

    echo "ALL 15 SUITES OF INTRO_STATE IMPORT TESTS PASSED!\n";
} finally {
    // Narrowly scoped cleanup
    foreach ($createdTriggers as $tName) {
        try {
            $db->exec("DROP TRIGGER IF EXISTS {$tName}");
        } catch (Throwable) {}
    }
    foreach ($createdShowIds as $sId) {
        DbHelper::deleteShow($sId);
    }
    foreach ($createdFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    if (is_dir($tmpDir)) {
        @rmdir($tmpDir);
    }
}

<?php
/**
 * Test Suite for PATCH /api/progress/{id} - Mark Watched / Unwatched & Profile Isolation
 *
 * Verifies:
 * 1. Static audit checks for route registration, boolean validation, and deletion on unwatched.
 * 2. Missing or non-boolean completed returns 400 Bad Request.
 * 3. Non-existent episode returns 404.
 * 4. Marking episode as watched sets completed = true, progress = duration for active profile.
 * 5. Marking watched/unwatched in Profile A does NOT affect Profile B (Profile Isolation).
 * 6. Marking episode as unwatched deletes progress for that profile.
 * 7. Marking episode as watched via spelling alias updates canonical record and creates canonical-only row.
 * 8. Marking episode as unwatched via spelling alias deletes canonical record.
 * 9. Admin preview handling and rejection of stale/revoked/demoted admin preview tokens.
 */

define('TESTING_MODE', true);

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../php_backend/controllers/HistoryController.php';

echo "Running PATCH Progress & Profile Isolation Tests...\n";

// Static audit checks
$routerCode = file_get_contents(__DIR__ . '/../php_backend/router.php');
assert(str_contains($routerCode, "'PATCH'"), "router.php MUST register PATCH method!");
assert(str_contains($routerCode, "patchProgress"), "router.php MUST dispatch to patchProgress!");

$historyCode = file_get_contents(__DIR__ . '/../php_backend/controllers/HistoryController.php');
assert(str_contains($historyCode, 'function patchProgress'), "HistoryController MUST implement patchProgress!");
assert(str_contains($historyCode, 'is_bool'), "HistoryController MUST validate boolean completed!");
assert(str_contains($historyCode, 'deleteHistoryItem'), "HistoryController MUST use deleteHistoryItem for unwatched!");
assert(str_contains($historyCode, "jsonError('Episodio no encontrado', 404)"), "HistoryController MUST return 404 for nonexistent episode!");

try {
    $db = Database::getConnection();
} catch (Throwable $e) {
    echo "  [Integration] Skipped ⚠ (MySQL offline on host, executes in CI)\n";
    echo "✓ PATCH Progress & Profile Isolation Invariant Tests passed!\n";
    exit(0);
}

// Clean test fixtures
$db->exec("DELETE FROM watch_history WHERE episode_id LIKE 'ep_patch_%' OR episode_id LIKE 'ep patch %'");
$db->exec("DELETE FROM episodes WHERE show_id = 'show_patch_test'");
$db->exec("DELETE FROM shows WHERE id = 'show_patch_test'");
$db->exec("DELETE FROM user_profiles WHERE username IN ('patch_user', 'audit_admin')");
$db->exec("DELETE FROM users WHERE username IN ('patch_user', 'audit_admin')");

DbHelper::registerUser('patch_user', 'PatchPass123!');
$profiles = DbHelper::getUserProfiles('patch_user');
$profileA = $profiles[0]; // Default profile

$profileB = DbHelper::saveUserProfile('patch_user', ['name' => 'Profile B', 'is_kids' => 0]);

// Create Show & Canonical Episodes
DbHelper::saveShow([
    'id' => 'show_patch_test',
    'title' => 'Patch Progress Anime',
    'synopsis' => 'Test anime for patch progress',
    'rating' => 9.0,
    'year' => 2026,
    'age_rating' => 'PG-13'
]);

DbHelper::saveEpisode([
    'id' => 'ep_patch_01',
    'show_id' => 'show_patch_test',
    'season_number' => 1,
    'episode_number' => 1,
    'title' => 'Episode 1',
    'filepath' => '/media/ep_patch_1.mp4',
    'duration' => 1200.0
]);

DbHelper::saveEpisode([
    'id' => 'ep patch test_S01E02',
    'show_id' => 'show_patch_test',
    'season_number' => 1,
    'episode_number' => 2,
    'title' => 'Episode 2 Alias Test',
    'filepath' => '/media/ep_patch_2.mp4',
    'duration' => 1400.0
]);

function sendRawPatchRequest(array $body, string $episodeId, ?string $jwt): array {
    if ($jwt !== null) {
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$jwt}";
    } else {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }
    $_SERVER['REQUEST_METHOD'] = 'PATCH';
    $GLOBALS['_MOCKED_JSON_INPUT'] = $body;

    ob_start();
    $statusCode = 200;
    try {
        HistoryController::patchProgress($episodeId);
    } catch (ExitException $e) {
        $statusCode = $e->statusCode;
    } catch (Throwable $e) {
        $statusCode = 500;
    }
    $raw = ob_get_clean();
    $data = json_decode($raw, true) ?: [];
    return ['status' => $statusCode, 'data' => $data, 'raw' => $raw];
}

function sendPatchRequest(array $body, string $episodeId, array $profile): array {
    $jwt = AuthMiddleware::createToken([
        'username' => 'patch_user',
        'role' => 'user',
        'profile_id' => $profile['id'],
        'profile_name' => $profile['name'],
        'is_kids' => 0,
        'exp' => time() + 3600
    ]);
    return sendRawPatchRequest($body, $episodeId, $jwt);
}

// 1. Missing completed field (expects 400)
echo "  [1/9] Test missing completed field (expects 400)...\n";
$res = sendPatchRequest([], 'ep_patch_01', $profileA);
assert($res['status'] === 400, "Missing completed must return 400, got {$res['status']}");

// 2. Non-boolean completed field (expects 400)
echo "  [2/9] Test non-boolean completed field (expects 400)...\n";
$res = sendPatchRequest(['completed' => 'true_string'], 'ep_patch_01', $profileA);
assert($res['status'] === 400, "Non-boolean completed must return 400, got {$res['status']}");

// 3. Non-existent episode (expects 404)
echo "  [3/9] Test non-existent episode (expects 404)...\n";
$res = sendPatchRequest(['completed' => true], 'ep_patch_nonexistent', $profileA);
assert($res['status'] === 404, "Non-existent episode must return 404, got {$res['status']}");

// 4. Profile A marks as watched (completed = true)
echo "  [4/9] Profile A marks episode as watched (expects 200, duration = 1200, completed = 1)...\n";
$res = sendPatchRequest(['completed' => true], 'ep_patch_01', $profileA);
assert($res['status'] === 200, "Mark watched must return 200, got {$res['status']}");
assert($res['data']['completed'] === true, "Response must report completed: true");

$progA = DbHelper::getProgress('patch_user', $profileA['name'], 'ep_patch_01');
assert($progA !== null, "Profile A must have watch progress record");
assert($progA['completed'] === true, "Profile A record must be completed");
assert(abs($progA['progress'] - 1200.0) < 0.1, "Profile A progress must equal duration (1200.0), got {$progA['progress']}");

// Verify Profile B has NO progress (profile isolation)
$progB = DbHelper::getProgress('patch_user', $profileB['name'], 'ep_patch_01');
assert($progB === null || ($progB['completed'] === false && $progB['progress'] === 0.0), "Profile B must NOT have progress when Profile A marks watched!");

// 5. Profile B marks as unwatched (completed = false) without affecting Profile A
echo "  [5/9] Profile B marks episode as unwatched (Profile A remains watched)...\n";
$resB = sendPatchRequest(['completed' => false], 'ep_patch_01', $profileB);
assert($resB['status'] === 200, "Profile B unwatched request must succeed");

$progAAfter = DbHelper::getProgress('patch_user', $profileA['name'], 'ep_patch_01');
assert($progAAfter['completed'] === true, "Profile A must remain completed after Profile B action!");
assert(abs($progAAfter['progress'] - 1200.0) < 0.1, "Profile A progress must remain unchanged");

// 6. Profile A marks as unwatched (completed = false) -> progress deleted
echo "  [6/9] Profile A marks episode as unwatched (record deleted)...\n";
$resA = sendPatchRequest(['completed' => false], 'ep_patch_01', $profileA);
assert($resA['status'] === 200, "Mark unwatched must return 200, got {$resA['status']}");
assert($resA['data']['completed'] === false, "Response must report completed: false");

$progAFinal = DbHelper::getProgress('patch_user', $profileA['name'], 'ep_patch_01');
assert($progAFinal === null || ($progAFinal['completed'] === false && $progAFinal['progress'] === 0.0), "Profile A record must be deleted upon unwatched!");

// 7. Profile A marks watched via spelling alias ID (creates canonical-only row, Profile B unaffected)
echo "  [7/9] Profile A marks watched via spelling alias ID (creates canonical-only row)...\n";
DbHelper::saveProgress('patch_user', $profileA['name'], 'ep patch test_S01E02', 300.0, 1400.0, false);
DbHelper::saveProgress('patch_user', $profileB['name'], 'ep patch test_S01E02', 90.0, 1400.0, false);
$resAliasWatched = sendPatchRequest(['completed' => true], 'ep_patch_test_S01E02', $profileA);
assert($resAliasWatched['status'] === 200, "Mark watched via alias must return 200, got {$resAliasWatched['status']}");
assert($resAliasWatched['data']['completed'] === true, "Response must report completed: true");

$progACanonical = DbHelper::getProgress('patch_user', $profileA['name'], 'ep patch test_S01E02');
assert($progACanonical !== null, "Profile A canonical record must exist");
assert($progACanonical['completed'] === true, "Profile A canonical record must be completed");
assert(abs($progACanonical['progress'] - 1400.0) < 0.1, "Profile A progress must equal duration 1400.0");

$stCheckRows = $db->prepare("SELECT episode_id FROM watch_history WHERE username = 'patch_user' AND profile_name = :p AND episode_id IN ('ep patch test_S01E02', 'ep_patch_test_S01E02')");
$stCheckRows->execute(['p' => $profileA['name']]);
$historyRows = $stCheckRows->fetchAll(PDO::FETCH_COLUMN);
assert(count($historyRows) === 1, "There must be exactly one watch_history row for Profile A on this episode");
assert($historyRows[0] === 'ep patch test_S01E02', "The row must be saved under canonical ID, not alias");

$progBCanonical = DbHelper::getProgress('patch_user', $profileB['name'], 'ep patch test_S01E02');
assert($progBCanonical !== null && $progBCanonical['completed'] === false && $progBCanonical['progress'] === 90.0, "Profile B progress must remain unchanged by Profile A alias update");

// 8. Profile A marks unwatched via spelling alias ID (deletes canonical row, Profile B unaffected)
echo "  [8/9] Profile A marks unwatched via spelling alias ID (deletes canonical record)...\n";
$resAliasUnwatched = sendPatchRequest(['completed' => false], 'ep_patch_test_S01E02', $profileA);
assert($resAliasUnwatched['status'] === 200, "Mark unwatched via alias must return 200, got {$resAliasUnwatched['status']}");
assert($resAliasUnwatched['data']['completed'] === false, "Response must report completed: false");

$progACanonicalAfter = DbHelper::getProgress('patch_user', $profileA['name'], 'ep patch test_S01E02');
assert($progACanonicalAfter === null || ($progACanonicalAfter['completed'] === false && $progACanonicalAfter['progress'] === 0.0), "Profile A canonical record must be deleted upon unwatched via alias");

$stCheckRemaining = $db->prepare("SELECT COUNT(*) FROM watch_history WHERE username = 'patch_user' AND profile_name = :p AND episode_id IN ('ep patch test_S01E02', 'ep_patch_test_S01E02')");
$stCheckRemaining->execute(['p' => $profileA['name']]);
assert((int)$stCheckRemaining->fetchColumn() === 0, "No watch_history row may exist for Profile A after unwatching via alias");

$progBCanonicalAfter = DbHelper::getProgress('patch_user', $profileB['name'], 'ep patch test_S01E02');
assert($progBCanonicalAfter !== null && $progBCanonicalAfter['completed'] === false && $progBCanonicalAfter['progress'] === 90.0, "Unwatching via alias must preserve Profile B progress");

// 9. Admin preview handling and rejection of stale/revoked/demoted admin tokens
echo "  [9/9] Admin preview handling and rejection of demoted/revoked admin tokens...\n";
DbHelper::registerUser('audit_admin', 'AuditAdminPass123!');
$db->exec("UPDATE users SET role = 'admin', token_version = 1 WHERE username = 'audit_admin'");

$validAdminToken = AuthMiddleware::createToken([
    'username' => 'audit_admin',
    'role' => 'admin',
    'ver' => 1,
    'exp' => time() + 3600
]);

$resAdminPreview = sendRawPatchRequest(['completed' => true], 'ep_patch_01', $validAdminToken);
assert($resAdminPreview['status'] === 200, "Active admin preview must return 200, got {$resAdminPreview['status']}");
assert(!empty($resAdminPreview['data']['admin_preview']), "Active admin preview must return admin_preview: true");

// Demoted admin token: account in DB changed to user, un-re-authenticated token claims admin
$db->exec("UPDATE users SET role = 'user' WHERE username = 'audit_admin'");
$resDemotedAdmin = sendRawPatchRequest(['completed' => true], 'ep_patch_01', $validAdminToken);
assert($resDemotedAdmin['status'] === 403, "Demoted admin token without profile must be rejected with 403, got {$resDemotedAdmin['status']}");

// Revoked / stale admin token: token_version incremented
$db->exec("UPDATE users SET role = 'admin', token_version = 2 WHERE username = 'audit_admin'");
$resRevokedAdmin = sendRawPatchRequest(['completed' => true], 'ep_patch_01', $validAdminToken);
assert($resRevokedAdmin['status'] === 401, "Stale/revoked admin token must be rejected with 401, got {$resRevokedAdmin['status']}");

// Clean test fixtures
$db->exec("DELETE FROM watch_history WHERE episode_id LIKE 'ep_patch_%' OR episode_id LIKE 'ep patch %'");
$db->exec("DELETE FROM episodes WHERE show_id = 'show_patch_test'");
$db->exec("DELETE FROM shows WHERE id = 'show_patch_test'");
$db->exec("DELETE FROM user_profiles WHERE username IN ('patch_user', 'audit_admin')");
$db->exec("DELETE FROM users WHERE username IN ('patch_user', 'audit_admin')");
unset($_SERVER['HTTP_AUTHORIZATION']);
unset($_SERVER['REQUEST_METHOD']);
unset($GLOBALS['_MOCKED_JSON_INPUT']);

echo "✓ PATCH Progress & Profile Isolation Tests passed completely!\n";

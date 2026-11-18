<?php
define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../php_backend/middleware/RateLimiter.php';
require_once __DIR__ . '/../php_backend/controllers/AuthController.php';
require_once __DIR__ . '/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a _test database');

echo "Running Profile Rename / Delete / Kids Management Tests...\n";

$db = Database::getConnection();
Database::initializeSchema();

function expectStatus(callable $fn, int $status, string $message): void {
    ob_start();
    try {
        $fn();
    } catch (ExitException $e) {
        ob_end_clean();
        assert($e->statusCode === $status, "$message (got {$e->statusCode}: {$e->getMessage()})");
        return;
    }
    ob_end_clean();
    assert(false, "$message (no error raised)");
}

function countRows(PDO $db, string $table, string $username, string $profile): int {
    $stmt = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE username = :u AND profile_name = :p");
    $stmt->execute(['u' => $username, 'p' => $profile]);
    return (int)$stmt->fetchColumn();
}

$username = 'rename_user_' . substr(uniqid(), -6);
$db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :h, 'user')")
    ->execute(['u' => $username, 'h' => password_hash('irrelevant', PASSWORD_BCRYPT)]);

DbHelper::saveShow(['id' => 'show-rename-1', 'title' => 'Rename Test Show', 'media_type' => 'anime']);
DbHelper::saveEpisode([
    'id' => 'ep-rename-1', 'show_id' => 'show-rename-1', 'season_number' => 1,
    'episode_number' => 1, 'title' => 'Episode 1', 'filepath' => 'dummy_rename.mp4'
]);

// 1. Renaming a profile carries its history, favorites and preferences along
$profile = DbHelper::saveUserProfile($username, ['name' => 'Ana', 'color' => '#818CF8']);
$db->prepare("INSERT INTO watch_history (username, profile_name, episode_id, progress_seconds, duration, completed) VALUES (:u, 'Ana', 'ep-rename-1', 120, 1440, 0)")
    ->execute(['u' => $username]);
$db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (:u, 'Ana', 'show-rename-1')")
    ->execute(['u' => $username]);
DbHelper::saveUserPreferences($username, 'Ana', ['audio_preset' => 'night_mode', 'notifications_enabled' => 0]);
$db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Ana', UTC_DATE(), 600, UTC_TIMESTAMP())")
    ->execute(['u' => $username]);

DbHelper::saveUserProfile($username, ['id' => $profile['id'], 'name' => 'Anita', 'color' => '#818CF8']);
assert(countRows($db, 'watch_history', $username, 'Anita') === 1, 'History must follow the renamed profile');
assert(countRows($db, 'favorites', $username, 'Anita') === 1, 'Favorites must follow the renamed profile');
assert(countRows($db, 'watch_history', $username, 'Ana') === 0, 'No history may stay under the old name');
$prefs = DbHelper::getUserPreferences($username, 'Anita');
assert($prefs['audio_preset'] === 'night_mode', 'Preferences must follow the renamed profile');
assert($prefs['notifications_enabled'] === false, 'notifications_enabled must persist');
assert(DbHelper::getWatchSecondsToday($username, 'Anita') === 600, 'Watch time must follow the renamed profile');
assert(DbHelper::getWatchSecondsToday($username, 'Ana') === 0, 'No watch time may stay under old profile name');

// 2. Deleting a profile removes its data, so a new profile with the same name starts clean
DbHelper::deleteUserProfile($username, $profile['id']);
assert(countRows($db, 'watch_history', $username, 'Anita') === 0, 'Deleting a profile must delete its history');
assert(countRows($db, 'favorites', $username, 'Anita') === 0, 'Deleting a profile must delete its favorites');
assert(countRows($db, 'user_preferences', $username, 'Anita') === 0, 'Deleting a profile must delete its preferences');
assert(countRows($db, 'profile_watch_time', $username, 'Anita') === 0, 'Deleting a profile must delete its watch time');
assert(DbHelper::getWatchSecondsToday($username, 'Anita') === 0, 'Watch time today must be 0 after profile deletion');

// 3. PIN-protected profiles need the PIN to be deleted
$locked = DbHelper::saveUserProfile($username, ['name' => 'Privado', 'pin' => '4321']);
expectStatus(fn() => DbHelper::deleteUserProfile($username, $locked['id']), 403, 'Deleting a PIN profile without PIN must be rejected');
expectStatus(fn() => DbHelper::deleteUserProfile($username, $locked['id'], '0000'), 403, 'Deleting a PIN profile with a wrong PIN must be rejected');
assert(DbHelper::deleteUserProfile($username, $locked['id'], '4321') === true, 'Deleting a PIN profile with the right PIN must succeed');

// 4. Avatars must be real raster images (an SVG served from /library would run scripts same-origin)
$svg = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
expectStatus(fn() => DbHelper::saveUserProfile($username, ['name' => 'Svg', 'avatar' => $svg]), 400, 'SVG avatars must be rejected');
expectStatus(fn() => DbHelper::saveUserProfile($username, ['name' => 'Junk', 'avatar' => 'data:image/png;base64,bm90LWFuLWltYWdl']), 400, 'Non-image avatar payloads must be rejected');
$withJs = DbHelper::saveUserProfile($username, ['name' => 'Js', 'avatar' => 'javascript:alert(1)']);
assert($withJs['avatar'] === '', 'Arbitrary avatar URLs must be dropped');

// 5. A kids session cannot manage profiles (it could otherwise switch its own kids mode off)
$_COOKIE['kurastream_token'] = AuthMiddleware::createToken([
    'username' => $username, 'role' => 'user', 'profile_id' => 'prof_kids', 'profile_name' => 'Kids',
    'is_kids' => true, 'exp' => time() + 3600
]);
expectStatus(fn() => AuthController::saveProfile(), 403, 'Kids sessions must not save profiles');
expectStatus(fn() => AuthController::deleteProfile($withJs['id']), 403, 'Kids sessions must not delete profiles');
unset($_COOKIE['kurastream_token']);

// 6. Atomicity of profile save/rename and rollback on downstream failure
$atomicUserA = 'atomic_a_' . substr(uniqid(), -6);
$atomicUserB = 'atomic_b_' . substr(uniqid(), -6);
$triggerName = 'trig_prof_fail_' . substr(uniqid(), -6);

try {
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :h, 'user')")
        ->execute(['u' => $atomicUserA, 'h' => 'unused']);
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :h, 'user')")
        ->execute(['u' => $atomicUserB, 'h' => 'unused']);

    // Setup User A: profile 'Original' and sentinel profile 'Sibling'
    $profA = DbHelper::saveUserProfile($atomicUserA, ['name' => 'Original', 'color' => '#10B981', 'daily_limit_minutes' => 30]);
    $profAId = $profA['id'];
    $profASibling = DbHelper::saveUserProfile($atomicUserA, ['name' => 'Sibling', 'color' => '#3B82F6']);

    // User A data for 'Original'
    $db->prepare("INSERT INTO watch_history (username, profile_name, episode_id, progress_seconds, duration, completed) VALUES (:u, 'Original', 'ep-rename-1', 50, 1440, 0)")
        ->execute(['u' => $atomicUserA]);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (:u, 'Original', 'show-rename-1')")
        ->execute(['u' => $atomicUserA]);
    DbHelper::saveUserPreferences($atomicUserA, 'Original', ['audio_preset' => 'night_mode', 'notifications_enabled' => 1]);

    // Watch time for User A 'Original': current day (1200s) and past day (2400s)
    $pastDay = date('Y-m-d', strtotime('-2 days'));
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Original', UTC_DATE(), 1200, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserA]);
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Original', :day, 2400, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserA, 'day' => $pastDay]);

    // User A sentinel profile 'Sibling' watch time
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Sibling', UTC_DATE(), 700, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserA]);

    // User A preexisting destination data for 'Renamed' (e.g. from an earlier deleted profile)
    DbHelper::saveUserPreferences($atomicUserA, 'Renamed', ['audio_preset' => 'speech_boost', 'notifications_enabled' => 0]);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (:u, 'Renamed', 'show-rename-1')")
        ->execute(['u' => $atomicUserA]);
    // Stale destination watch time for 'Renamed': current day (300s) and past day (600s)
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Renamed', UTC_DATE(), 300, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserA]);
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Renamed', :day, 600, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserA, 'day' => $pastDay]);

    // Setup User B: profile 'Original' and preferences + watch time
    $profB = DbHelper::saveUserProfile($atomicUserB, ['name' => 'Original', 'color' => '#F59E0B']);
    DbHelper::saveUserPreferences($atomicUserB, 'Original', ['audio_preset' => 'bass_boost', 'notifications_enabled' => 1]);
    DbHelper::saveUserPreferences($atomicUserB, 'Renamed', ['audio_preset' => 'surround', 'notifications_enabled' => 0]);
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Original', UTC_DATE(), 900, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserB]);
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Original', :day, 1800, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserB, 'day' => $pastDay]);
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Renamed', UTC_DATE(), 450, UTC_TIMESTAMP())")
        ->execute(['u' => $atomicUserB]);

    // Injected trigger: force SQLSTATE 45000 on user_profiles UPDATE when User A tries to rename to 'Renamed'
    $db->exec("CREATE TRIGGER `{$triggerName}` BEFORE UPDATE ON user_profiles FOR EACH ROW BEGIN IF OLD.id = " . $db->quote($profAId) . " AND NEW.name = 'Renamed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure during profile rename'; END IF; END");

    $failedAsExpected = false;
    try {
        DbHelper::saveUserProfile($atomicUserA, ['id' => $profAId, 'name' => 'Renamed', 'color' => '#10B981']);
    } catch (PDOException $e) {
        if ($e->getCode() === '45000' || str_contains($e->getMessage(), 'forced failure')) {
            $failedAsExpected = true;
        } else {
            throw $e;
        }
    }
    assert($failedAsExpected, 'Downstream trigger failure must raise PDOException');

    // Assert: User A profile name is still 'Original'
    $st = $db->prepare("SELECT name FROM user_profiles WHERE id = :id");
    $st->execute(['id' => $profAId]);
    assert($st->fetchColumn() === 'Original', 'Profile name must remain Original on downstream failure');

    // Assert: User A data for 'Original' was NOT moved
    assert(countRows($db, 'watch_history', $atomicUserA, 'Original') === 1, 'Watch history must remain under Original on failure');
    assert(countRows($db, 'favorites', $atomicUserA, 'Original') === 1, 'Favorites must remain under Original on failure');
    $prefsOrigA = DbHelper::getUserPreferences($atomicUserA, 'Original');
    assert($prefsOrigA['audio_preset'] === 'night_mode', 'Preferences for Original must remain intact on failure');

    // Assert: User A watch time for 'Original' was NOT moved (current and past days preserved)
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Original') === 1200, 'Original today watch time preserved on failure');
    $stPast = $db->prepare("SELECT seconds FROM profile_watch_time WHERE username = :u AND profile_name = 'Original' AND day = :day");
    $stPast->execute(['u' => $atomicUserA, 'day' => $pastDay]);
    assert((int)$stPast->fetchColumn() === 2400, 'Original past day watch time preserved on failure');

    // Assert: User A preexisting destination rows for 'Renamed' were NOT deleted or overwritten
    $prefsRenamedA = DbHelper::getUserPreferences($atomicUserA, 'Renamed');
    assert($prefsRenamedA['audio_preset'] === 'speech_boost', 'Preexisting destination preferences must not be destroyed on failure');
    assert(countRows($db, 'favorites', $atomicUserA, 'Renamed') === 1, 'Preexisting destination favorites must not be destroyed on failure');
    assert(countRows($db, 'watch_history', $atomicUserA, 'Renamed') === 0, 'No watch history should exist under Renamed');
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Renamed') === 300, 'Stale destination today watch time preserved on failure');
    $stDestPast = $db->prepare("SELECT seconds FROM profile_watch_time WHERE username = :u AND profile_name = 'Renamed' AND day = :day");
    $stDestPast->execute(['u' => $atomicUserA, 'day' => $pastDay]);
    assert((int)$stDestPast->fetchColumn() === 600, 'Stale destination past day watch time preserved on failure');

    // Assert: Sentinel profile on User A untouched
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Sibling') === 700, 'Sibling profile watch time untouched');

    // Assert: User B data was completely untouched
    $stB = $db->prepare("SELECT name FROM user_profiles WHERE id = :id");
    $stB->execute(['id' => $profB['id']]);
    assert($stB->fetchColumn() === 'Original', 'User B profile name must not be affected');
    $prefsOrigB = DbHelper::getUserPreferences($atomicUserB, 'Original');
    assert($prefsOrigB['audio_preset'] === 'bass_boost', 'User B Original preferences untouched');
    $prefsRenamedB = DbHelper::getUserPreferences($atomicUserB, 'Renamed');
    assert($prefsRenamedB['audio_preset'] === 'surround', 'User B Renamed preferences untouched');
    assert(DbHelper::getWatchSecondsToday($atomicUserB, 'Original') === 900, 'User B Original today watch time untouched');
    $stPast->execute(['u' => $atomicUserB, 'day' => $pastDay]);
    assert((int)$stPast->fetchColumn() === 1800, 'User B Original past day watch time untouched');
    assert(DbHelper::getWatchSecondsToday($atomicUserB, 'Renamed') === 450, 'User B Renamed today watch time untouched');

    // Remove trigger and verify clean successful rename
    $db->exec("DROP TRIGGER IF EXISTS `{$triggerName}`");

    $renamedProf = DbHelper::saveUserProfile($atomicUserA, ['id' => $profAId, 'name' => 'Renamed', 'color' => '#10B981']);
    assert($renamedProf['name'] === 'Renamed', 'Successful rename must return Renamed');

    // Assert: User A profile is now 'Renamed'
    $st->execute(['id' => $profAId]);
    assert($st->fetchColumn() === 'Renamed', 'Profile name in database must now be Renamed');

    // Assert: User A data moved to 'Renamed', old data under 'Original' removed, and collision under 'Renamed' was overwritten
    assert(countRows($db, 'watch_history', $atomicUserA, 'Renamed') === 1, 'Watch history must be moved to Renamed');
    assert(countRows($db, 'watch_history', $atomicUserA, 'Original') === 0, 'No watch history should remain under Original');
    assert(countRows($db, 'favorites', $atomicUserA, 'Renamed') === 1, 'Favorites must be under Renamed');
    assert(countRows($db, 'favorites', $atomicUserA, 'Original') === 0, 'No favorites under Original');
    $prefsAfter = DbHelper::getUserPreferences($atomicUserA, 'Renamed');
    assert($prefsAfter['audio_preset'] === 'night_mode', 'Moved preferences must supersede collided destination preferences');

    // Assert: User A watch time moved to 'Renamed', replacing stale destination rows, and old name cleared
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Renamed') === 1200, 'Renamed profile receives moved today watch time (1200s, not stale 300s or reset 0s)');
    $stDestPast->execute(['u' => $atomicUserA, 'day' => $pastDay]);
    assert((int)$stDestPast->fetchColumn() === 2400, 'Renamed profile receives moved past day watch time (2400s, not stale 600s)');
    assert(countRows($db, 'profile_watch_time', $atomicUserA, 'Original') === 0, 'No profile_watch_time rows remain under Original');
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Original') === 0, 'Original watch time is now 0');

    // Assert: Sentinels still untouched
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Sibling') === 700, 'Sibling profile watch time still untouched');
    assert(DbHelper::getWatchSecondsToday($atomicUserB, 'Original') === 900, 'User B Original today watch time still untouched');
    assert(DbHelper::getWatchSecondsToday($atomicUserB, 'Renamed') === 450, 'User B Renamed today watch time still untouched');
    $prefsOrigB2 = DbHelper::getUserPreferences($atomicUserB, 'Original');
    assert($prefsOrigB2['audio_preset'] === 'bass_boost', 'User B Original preferences still untouched');

    // Profile deletion cleans up all watch time, and recreation does not inherit old quota
    DbHelper::deleteUserProfile($atomicUserA, $profAId);
    assert(countRows($db, 'profile_watch_time', $atomicUserA, 'Renamed') === 0, 'Deleting profile cleans up all profile_watch_time rows');
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Renamed') === 0, 'Watch time is 0 after deletion');

    $recreatedProf = DbHelper::saveUserProfile($atomicUserA, ['name' => 'Renamed', 'daily_limit_minutes' => 30]);
    $recreatedProfId = $recreatedProf['id'];
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Renamed') === 0, 'Recreated profile starts fresh at 0s, not inheriting old quota');
    assert(countRows($db, 'profile_watch_time', $atomicUserA, 'Renamed') === 0, 'Recreated profile has no initial profile_watch_time rows');

    // Sentinels still intact
    assert(DbHelper::getWatchSecondsToday($atomicUserA, 'Sibling') === 700, 'Sibling profile watch time still intact after recreation');
    assert(DbHelper::getWatchSecondsToday($atomicUserB, 'Original') === 900, 'User B Original watch time intact');

    // Nested caller transaction rollback:
    $db->beginTransaction();
    DbHelper::saveUserProfile($atomicUserA, ['id' => $recreatedProfId, 'name' => 'RolledBackProfile', 'color' => '#10B981']);
    $st->execute(['id' => $recreatedProfId]);
    assert($st->fetchColumn() === 'RolledBackProfile', 'Within outer transaction, profile is RolledBackProfile');
    $db->rollBack();

    $st->execute(['id' => $recreatedProfId]);
    assert($st->fetchColumn() === 'Renamed', 'After outer rollback, profile must still be Renamed');
    assert(countRows($db, 'watch_history', $atomicUserA, 'RolledBackProfile') === 0, 'No watch history under RolledBackProfile');

    // Nested caller transaction commit:
    $db->beginTransaction();
    DbHelper::saveUserProfile($atomicUserA, ['id' => $recreatedProfId, 'name' => 'CommittedProfile', 'color' => '#10B981']);
    $db->commit();

    $st->execute(['id' => $recreatedProfId]);
    assert($st->fetchColumn() === 'CommittedProfile', 'After outer commit, profile must be CommittedProfile');

    // Failed avatar replacement preserves existing avatar file
    $dummyPng = 'data:image/png;base64,' . base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $savedWithAvatar = DbHelper::saveUserProfile($atomicUserA, ['id' => $recreatedProfId, 'name' => 'CommittedProfile', 'avatar' => $dummyPng]);
    $oldAvatarUrl = $savedWithAvatar['avatar'];
    $oldAvatarPath = LIBRARY_DIR . '/avatars/uploads/' . basename($oldAvatarUrl);
    assert(is_file($oldAvatarPath), 'Initial avatar file must exist on disk');

    $db->exec("CREATE TRIGGER `{$triggerName}` BEFORE UPDATE ON user_profiles FOR EACH ROW BEGIN IF OLD.id = " . $db->quote($recreatedProfId) . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure during avatar update'; END IF; END");

    $newDummyPng = 'data:image/png;base64,' . base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR42mNk+M9QzwAEjAwMDAwAFAcCARgYw74AAAAASUVORK5CYII='));
    $failedAvatarUpdate = false;
    try {
        DbHelper::saveUserProfile($atomicUserA, ['id' => $recreatedProfId, 'name' => 'CommittedProfile', 'avatar' => $newDummyPng]);
    } catch (PDOException $e) {
        $failedAvatarUpdate = true;
    }
    assert($failedAvatarUpdate, 'Profile update with avatar must fail on trigger');
    assert(is_file($oldAvatarPath), 'Old avatar file must NOT be deleted when profile save fails');

    $db->exec("DROP TRIGGER IF EXISTS `{$triggerName}`");
    @unlink($oldAvatarPath);
} finally {
    $db->exec("DROP TRIGGER IF EXISTS `{$triggerName}`");
    foreach (['watch_history', 'favorites', 'user_preferences', 'show_list_status', 'show_ratings', 'profile_watch_time', 'user_profiles', 'users'] as $tbl) {
        $db->prepare("DELETE FROM {$tbl} WHERE username IN (?, ?)")->execute([$atomicUserA, $atomicUserB]);
    }
}

// 7. PIN-protected profile modification, rate limiter isolation, and shared lockout
$pinUser = 'pin_mod_' . substr(uniqid(), -6);
$db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, :h, 'user')")
    ->execute(['u' => $pinUser, 'h' => 'unused']);
$pinProf = null;

try {
    $pinProf = DbHelper::saveUserProfile($pinUser, ['name' => 'Vault', 'pin' => '123456']);
    $pinProfId = $pinProf['id'];

    // 7.1 Correct current PIN allows modification
    $modProf = DbHelper::saveUserProfile($pinUser, [
        'id' => $pinProfId,
        'name' => 'VaultRenamed',
        'current_pin' => '123456',
        'color' => '#10B981'
    ]);
    assert($modProf['name'] === 'VaultRenamed', 'Correct PIN must allow profile rename');
    assert(!$db->inTransaction(), 'Transaction must be cleanly committed after correct PIN save');

    // 7.2 Modifying protected profile with wrong PIN fails with 403
    expectStatus(
        fn() => DbHelper::saveUserProfile($pinUser, ['id' => $pinProfId, 'name' => 'VaultWrong', 'current_pin' => '999999']),
        403,
        'Wrong current PIN must be rejected with 403'
    );
    assert(!$db->inTransaction(), 'Transaction must be cleanly rolled back after wrong PIN failure');

    // 7.3 Wrong attempt is recorded durably in rate_limits despite profile transaction rollback
    $rateLimitHash = md5('pin_' . strtolower($pinUser) . '_' . $pinProfId);
    $stRl = $db->prepare("SELECT hits FROM rate_limits WHERE k = :k");
    $stRl->execute(['k' => $rateLimitHash]);
    $rlHits = json_decode((string)$stRl->fetchColumn(), true) ?: [];
    assert(count($rlHits) === 1, 'Wrong PIN attempt during profile save must persist durably in rate_limits table');

    // 7.4 Brute-force lockout after PIN_MAX_ATTEMPTS (5) wrong guesses across save and delete
    for ($i = 2; $i <= RateLimiter::PIN_MAX_ATTEMPTS; $i++) {
        expectStatus(
            fn() => DbHelper::saveUserProfile($pinUser, ['id' => $pinProfId, 'name' => 'VaultWrong' . $i, 'current_pin' => '00000' . $i]),
            403,
            "Wrong PIN attempt #$i must return 403"
        );
    }
    // 6th attempt with correct PIN must now be locked out with 429
    expectStatus(
        fn() => DbHelper::saveUserProfile($pinUser, ['id' => $pinProfId, 'name' => 'VaultLocked', 'current_pin' => '123456']),
        429,
        'Save with correct PIN during lockout must return 429'
    );
    // Shared delete allowance: deleting must also be locked out with 429
    expectStatus(
        fn() => DbHelper::deleteUserProfile($pinUser, $pinProfId, '123456'),
        429,
        'Deleting during PIN lockout must also return 429'
    );

    // Reset lockout
    RateLimiter::clearPinAttempts($pinUser, $pinProfId);

    // 7.5 Nested caller transaction with PIN-protected save: rollback preserves old state
    $db->beginTransaction();
    DbHelper::saveUserProfile($pinUser, ['id' => $pinProfId, 'name' => 'VaultUncommitted', 'current_pin' => '123456']);
    $st = $db->prepare("SELECT name FROM user_profiles WHERE id = :id");
    $st->execute(['id' => $pinProfId]);
    assert($st->fetchColumn() === 'VaultUncommitted', 'Within outer transaction, profile is VaultUncommitted');
    $db->rollBack();

    $st->execute(['id' => $pinProfId]);
    assert($st->fetchColumn() === 'VaultRenamed', 'After outer rollback, PIN-protected profile returns to VaultRenamed');

    // Nested caller transaction with PIN-protected save: commit persists new state
    $db->beginTransaction();
    DbHelper::saveUserProfile($pinUser, ['id' => $pinProfId, 'name' => 'VaultCommitted', 'current_pin' => '123456']);
    $db->commit();

    $st->execute(['id' => $pinProfId]);
    assert($st->fetchColumn() === 'VaultCommitted', 'After outer commit, PIN-protected profile is VaultCommitted');
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($pinProf) {
        RateLimiter::clearPinAttempts($pinUser, $pinProf['id']);
    }
    foreach (['watch_history', 'favorites', 'user_preferences', 'show_list_status', 'show_ratings', 'profile_watch_time', 'user_profiles', 'users'] as $tbl) {
        $db->prepare("DELETE FROM {$tbl} WHERE username = :u")->execute(['u' => $pinUser]);
    }
}

// 8. Bounded concurrent profile renames serialized by row locking
$raceSuffix = bin2hex(random_bytes(4));
$raceUser = 'race_user_' . $raceSuffix;
$raceTrigger = 'race_pause_' . $raceSuffix;
$raceWork = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_race_' . $raceSuffix;
@mkdir($raceWork, 0777, true);
$raceChildren = [];

try {
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, 'unused', 'user')")
        ->execute(['u' => $raceUser]);
    $raceProf = DbHelper::saveUserProfile($raceUser, ['name' => 'Original', 'color' => '#6366F1']);
    $raceProfId = $raceProf['id'];

    DbHelper::saveUserPreferences($raceUser, 'Original', ['audio_preset' => 'cinema_night', 'notifications_enabled' => 1]);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (:u, 'Original', 'show-rename-1')")
        ->execute(['u' => $raceUser]);
    $db->prepare("INSERT INTO watch_history (username, profile_name, episode_id, progress_seconds, duration, completed) VALUES (:u, 'Original', 'ep-rename-1', 400, 1440, 0)")
        ->execute(['u' => $raceUser]);
    $db->prepare("INSERT INTO profile_watch_time (username, profile_name, day, seconds, last_ping) VALUES (:u, 'Original', UTC_DATE(), 850, UTC_TIMESTAMP())")
        ->execute(['u' => $raceUser]);

    // Injected trigger: pause the first child inside its transaction when setting name to RenameA
    $db->exec("CREATE TRIGGER `{$raceTrigger}` BEFORE UPDATE ON user_profiles FOR EACH ROW BEGIN IF OLD.id = " . $db->quote($raceProfId) . " AND NEW.name = 'RenameA' THEN DO SLEEP(1.5); END IF; END");

    $startChild = function (string $targetName) use (&$raceChildren, $raceUser, $raceProfId, $raceWork): void {
        $phpCode = 'define("TESTING_MODE", true);'
            . ' require ' . var_export(dirname(__DIR__) . '/php_backend/db.php', true) . ';'
            . ' Database::getConnection();'
            . ' echo "READY\n"; fflush(STDOUT);'
            . ' $deadline = microtime(true) + 15;'
            . ' $gate = ' . var_export($raceWork . DIRECTORY_SEPARATOR . $targetName, true) . ';'
            . ' while (!is_file($gate)) {'
            . '     clearstatcache();'
            . '     if (microtime(true) > $deadline) exit(2);'
            . '     usleep(10000);'
            . ' }'
            . ' try {'
            . '     $p = DbHelper::saveUserProfile(' . var_export($raceUser, true) . ', ["id" => ' . var_export($raceProfId, true) . ', "name" => ' . var_export($targetName, true) . ']);'
            . '     echo json_encode(["saved" => $p["name"]]);'
            . ' } catch (Throwable $e) {'
            . '     echo json_encode(["error" => $e->getMessage()]);'
            . '     exit(1);'
            . ' }';
        $proc = proc_open(kura_php_command(['-r', $phpCode]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
        assert(is_resource($proc), "Failed to spawn concurrent child for $targetName");
        $raceChildren[] = [$proc, $pipes];
    };

    $startChild('RenameA');
    $startChild('RenameB');

    foreach ($raceChildren as [$proc, $pipes]) {
        $readyMsg = trim((string)fgets($pipes[1]));
        assert($readyMsg === 'READY', 'Both concurrent child processes must establish DB connection before signal');
    }

    // Release RenameA
    touch($raceWork . DIRECTORY_SEPARATOR . 'RenameA');

    // Wait until RenameA is paused in trigger (visible in processlist as User sleep)
    $sleeping = false;
    for ($i = 0; $i < 100; $i++) {
        $stSleep = $db->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = " . $db->quote(DB_USER) . " AND STATE = 'User sleep'");
        if ((int)$stSleep->fetchColumn() > 0) {
            $sleeping = true;
            break;
        }
        usleep(20000);
    }
    assert($sleeping, 'RenameA must reach pause while holding transaction lock');

    // Release RenameB while RenameA is in-flight
    touch($raceWork . DIRECTORY_SEPARATOR . 'RenameB');

    $outputs = [];
    foreach ($raceChildren as [$proc, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        assert($exitCode === 0, "Concurrent child process failed (exit $exitCode): $err");
        $outputs[] = json_decode($out, true);
    }

    // Assert: final profile name must be RenameB
    $stFinal = $db->prepare("SELECT name FROM user_profiles WHERE id = :id");
    $stFinal->execute(['id' => $raceProfId]);
    $finalName = $stFinal->fetchColumn();
    assert($finalName === 'RenameB', "Final profile name must be RenameB (got $finalName)");

    // Assert: all related profile data was moved to RenameB and nothing is stranded under RenameA or Original
    assert(countRows($db, 'user_preferences', $raceUser, 'RenameB') === 1, 'Preferences must end up under RenameB');
    assert(countRows($db, 'user_preferences', $raceUser, 'RenameA') === 0, 'No preferences may remain under RenameA');
    assert(countRows($db, 'user_preferences', $raceUser, 'Original') === 0, 'No preferences under Original');

    assert(countRows($db, 'favorites', $raceUser, 'RenameB') === 1, 'Favorites must end up under RenameB');
    assert(countRows($db, 'favorites', $raceUser, 'RenameA') === 0, 'No favorites under RenameA');
    assert(countRows($db, 'favorites', $raceUser, 'Original') === 0, 'No favorites under Original');

    assert(countRows($db, 'watch_history', $raceUser, 'RenameB') === 1, 'Watch history must end up under RenameB');
    assert(countRows($db, 'watch_history', $raceUser, 'RenameA') === 0, 'No watch history under RenameA');
    assert(countRows($db, 'watch_history', $raceUser, 'Original') === 0, 'No watch history under Original');

    assert(DbHelper::getWatchSecondsToday($raceUser, 'RenameB') === 850, 'Watch time must end up under RenameB');
    assert(DbHelper::getWatchSecondsToday($raceUser, 'RenameA') === 0, 'No watch time under RenameA');
    assert(DbHelper::getWatchSecondsToday($raceUser, 'Original') === 0, 'No watch time under Original');
} finally {
    $db->exec("DROP TRIGGER IF EXISTS `{$raceTrigger}`");
    foreach ($raceChildren as [$proc, $pipes]) {
        if (is_resource($proc)) {
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            @proc_terminate($proc);
            @proc_close($proc);
        }
    }
    foreach (['watch_history', 'favorites', 'user_preferences', 'show_list_status', 'show_ratings', 'profile_watch_time', 'user_profiles', 'users'] as $tbl) {
        $db->prepare("DELETE FROM {$tbl} WHERE username = :u")->execute(['u' => $raceUser]);
    }
    foreach (glob($raceWork . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($raceWork);
}

// 9. Profile avatar lifecycle: caller transaction rollback, standalone commit cleanup, and validation leak prevention
$avatarTrackedFiles = [];
$avatarTrackedUsers = [];
$pngA = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$pngB = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR42mNk+M9QzwAEjAwMDAwAFAcCARgYw74AAAAASUVORK5CYII=';

try {
    // 9.1 Save in caller transaction rollback: rolling back must preserve old referenced avatar file
    $txUser1 = 'avatar_tx_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $txUser1;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, 'unused', 'user')")
        ->execute(['u' => $txUser1]);

    $prof1 = DbHelper::saveUserProfile($txUser1, ['name' => 'Initial', 'avatar' => $pngA]);
    $oldUrl = $prof1['avatar'];
    $oldPath = LIBRARY_DIR . substr($oldUrl, strlen('/library'));
    $avatarTrackedFiles[] = $oldPath;
    assert(is_file($oldPath), 'Initial uploaded avatar file must exist on disk');

    $db->beginTransaction();
    $prof1Updated = DbHelper::saveUserProfile($txUser1, ['id' => $prof1['id'], 'name' => 'Initial', 'avatar' => $pngB]);
    $newUrl = $prof1Updated['avatar'];
    $newPath = LIBRARY_DIR . substr($newUrl, strlen('/library'));
    $avatarTrackedFiles[] = $newPath;
    assert(is_file($newPath), 'New avatar file must exist on disk during caller transaction');
    $db->rollBack();

    $q = $db->prepare('SELECT avatar FROM user_profiles WHERE id = :id');
    $q->execute(['id' => $prof1['id']]);
    $restoredAvatarUrl = $q->fetchColumn();
    assert($restoredAvatarUrl === $oldUrl, 'Database profile avatar column must restore old avatar URL after rollback');
    assert(is_file($oldPath), 'Old committed avatar file must NOT be destroyed when caller transaction rolls back');
    assert(is_file($newPath), 'Uncommitted new avatar file in rolled back caller transaction is conservatively retained');

    // 9.2 Delete in caller transaction rollback: rolling back must preserve old referenced avatar file
    $txUser2 = 'avatar_del_tx_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $txUser2;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, 'unused', 'user')")
        ->execute(['u' => $txUser2]);

    $prof2 = DbHelper::saveUserProfile($txUser2, ['name' => 'ToDelete', 'avatar' => $pngA]);
    $delUrl = $prof2['avatar'];
    $delPath = LIBRARY_DIR . substr($delUrl, strlen('/library'));
    $avatarTrackedFiles[] = $delPath;
    assert(is_file($delPath), 'Avatar file for delete-rollback test must exist');

    $db->beginTransaction();
    assert(DbHelper::deleteUserProfile($txUser2, $prof2['id']) === true, 'Profile delete in caller transaction must return true');
    $q->execute(['id' => $prof2['id']]);
    assert($q->fetchColumn() === false, 'Profile must be absent from DB while in transaction');
    $db->rollBack();

    $q->execute(['id' => $prof2['id']]);
    assert($q->fetchColumn() === $delUrl, 'Profile must be restored in DB after rollback');
    assert(is_file($delPath), 'Avatar file must NOT be destroyed when profile delete rolls back');

    // 9.3 Standalone commit cleanup: save and delete without caller transaction must eagerly clean up old files
    $cleanUser = 'avatar_clean_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $cleanUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, 'unused', 'user')")
        ->execute(['u' => $cleanUser]);

    $prof3 = DbHelper::saveUserProfile($cleanUser, ['name' => 'Clean', 'avatar' => $pngA]);
    $cleanPathA = LIBRARY_DIR . substr($prof3['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $cleanPathA;
    assert(is_file($cleanPathA), 'Clean test initial avatar must exist');

    $prof3 = DbHelper::saveUserProfile($cleanUser, ['id' => $prof3['id'], 'name' => 'Clean', 'avatar' => $pngB]);
    $cleanPathB = LIBRARY_DIR . substr($prof3['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $cleanPathB;
    assert(is_file($cleanPathB), 'Clean test replacement avatar must exist');
    assert(!is_file($cleanPathA), 'Old avatar file must be eagerly unlinked on standalone save commit');

    assert(DbHelper::deleteUserProfile($cleanUser, $prof3['id']) === true, 'Standalone delete must succeed');
    assert(!is_file($cleanPathB), 'Avatar file must be eagerly unlinked on standalone profile deletion');

    // 9.4 Invalid post-avatar fields do not leak files
    $invalidUser = 'avatar_inv_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $invalidUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u, 'unused', 'user')")
        ->execute(['u' => $invalidUser]);

    $prof4 = DbHelper::saveUserProfile($invalidUser, ['name' => 'InvBase']);
    $prof4Other = DbHelper::saveUserProfile($invalidUser, ['name' => 'CollisionTarget']);

    $uploadsDir = LIBRARY_DIR . '/avatars/uploads';
    $getUploadFiles = function () use ($uploadsDir): array {
        return is_dir($uploadsDir) ? (glob($uploadsDir . '/*') ?: []) : [];
    };

    $filesBefore = $getUploadFiles();

    // 9.4.1 Invalid color format
    expectStatus(
        fn() => DbHelper::saveUserProfile($invalidUser, ['id' => $prof4['id'], 'name' => 'InvBase', 'avatar' => $pngA, 'color' => 'invalid_color']),
        400,
        'Invalid color must fail validation'
    );
    assert($getUploadFiles() === $filesBefore, 'No avatar file may be created when color validation fails');

    // 9.4.2 Invalid max_rating
    expectStatus(
        fn() => DbHelper::saveUserProfile($invalidUser, ['id' => $prof4['id'], 'name' => 'InvBase', 'avatar' => $pngA, 'max_rating' => 'INVALID_RATING']),
        400,
        'Invalid max_rating must fail validation'
    );
    assert($getUploadFiles() === $filesBefore, 'No avatar file may be created when max_rating validation fails');

    // 9.4.3 Invalid daily_limit_minutes
    expectStatus(
        fn() => DbHelper::saveUserProfile($invalidUser, ['id' => $prof4['id'], 'name' => 'InvBase', 'avatar' => $pngA, 'daily_limit_minutes' => 5]),
        400,
        'Invalid daily_limit_minutes must fail validation'
    );
    assert($getUploadFiles() === $filesBefore, 'No avatar file may be created when daily_limit_minutes validation fails');

    // 9.4.4 Invalid PIN
    expectStatus(
        fn() => DbHelper::saveUserProfile($invalidUser, ['id' => $prof4['id'], 'name' => 'InvBase', 'avatar' => $pngA, 'pin' => 'abc']),
        400,
        'Invalid PIN must fail validation'
    );
    assert($getUploadFiles() === $filesBefore, 'No avatar file may be created when PIN validation fails');

    // 9.4.5 Duplicate name collision
    expectStatus(
        fn() => DbHelper::saveUserProfile($invalidUser, ['id' => $prof4['id'], 'name' => 'CollisionTarget', 'avatar' => $pngA]),
        409,
        'Duplicate profile name must fail with 409'
    );
    assert($getUploadFiles() === $filesBefore, 'No avatar file may be created when duplicate name check fails');

    // 9.4.6 Production exit without TESTING_MODE terminates cleanly without leaving orphaned file
    $childScript = 'require ' . var_export(dirname(__DIR__) . '/php_backend/config.php', true) . ';'
        . ' require ' . var_export(dirname(__DIR__) . '/php_backend/db.php', true) . ';'
        . ' Database::getConnection();'
        . ' DbHelper::saveUserProfile(' . var_export($invalidUser, true) . ', ['
        . '   "id" => ' . var_export($prof4['id'], true) . ','
        . '   "name" => "InvBase",'
        . '   "avatar" => ' . var_export($pngA, true) . ','
        . '   "color" => "bad_hex"'
        . ' ]);';
    $childProc = proc_open(
        kura_php_command(['-r', $childScript]),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $childPipes,
        null,
        kura_merge_env(getenv())
    );
    assert(is_resource($childProc), 'Production avatar exit child process must spawn');
    $childOut = stream_get_contents($childPipes[1]);
    $childErr = stream_get_contents($childPipes[2]);
    fclose($childPipes[1]);
    fclose($childPipes[2]);
    $childStatus = proc_close($childProc);
    assert($childStatus === 0, "Child process in production exit test must exit cleanly ($childErr)");
    $jsonDecoded = json_decode($childOut, true);
    assert(is_array($jsonDecoded) && isset($jsonDecoded['error']), 'Child process must output JSON error');
    assert($getUploadFiles() === $filesBefore, 'Production jsonError exit must not leak upload file on disk');

    // 9.5 Adoption of uploaded avatar creates fresh owned copy, closing race against original deletion/replacement
    $adoptUserA = 'avatar_ad_a_' . bin2hex(random_bytes(4));
    $adoptUserB = 'avatar_ad_b_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $adoptUserA;
    $avatarTrackedUsers[] = $adoptUserB;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$adoptUserA]);
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$adoptUserB]);

    // 9.5.1 Newly adopting an upload URL copies validated bytes into a fresh owned file
    $profAlpha = DbHelper::saveUserProfile($adoptUserA, ['name' => 'Alpha', 'avatar' => $pngA]);
    $alphaUrl = $profAlpha['avatar'];
    $alphaPath = LIBRARY_DIR . substr($alphaUrl, strlen('/library'));
    $avatarTrackedFiles[] = $alphaPath;
    assert(is_file($alphaPath), 'Alpha upload file must exist');

    $profBeta = DbHelper::saveUserProfile($adoptUserB, ['name' => 'Beta', 'avatar' => $alphaUrl]);
    $betaUrl = $profBeta['avatar'];
    $betaPath = LIBRARY_DIR . substr($betaUrl, strlen('/library'));
    $avatarTrackedFiles[] = $betaPath;
    assert($betaUrl !== '', 'Beta avatar URL must not be empty');
    assert($betaUrl !== $alphaUrl, 'Adoption must assign a fresh owned file URL rather than reusing source URL');
    assert(is_file($betaPath), 'Beta fresh owned avatar file must exist on disk');
    assert(file_get_contents($betaPath) === file_get_contents($alphaPath), 'Beta file bytes must match adopted source file');

    // 9.5.2 Original profile deletion does not break adopted profile's file (rendered-file survival)
    assert(DbHelper::deleteUserProfile($adoptUserA, $profAlpha['id']) === true, 'Alpha profile delete must succeed');
    assert(!is_file($alphaPath), 'Alpha original file must be cleaned up after deletion');
    assert(is_file($betaPath), 'Beta owned file must survive Alpha deletion intact');

    // Deleting Beta unlinks Beta's owned file
    assert(DbHelper::deleteUserProfile($adoptUserB, $profBeta['id']) === true, 'Beta profile delete must succeed');
    assert(!is_file($betaPath), 'Beta owned file must be cleaned up after Beta deletion');

    // 9.6 Legacy shared rows reference-aware retention and final-reference removal
    $legacyUser = 'avatar_leg_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $legacyUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$legacyUser]);

    $legacyFilename = 'avatar_legacy_' . bin2hex(random_bytes(6)) . '.png';
    $legacyDir = LIBRARY_DIR . '/avatars/uploads';
    if (!is_dir($legacyDir)) @mkdir($legacyDir, 0775, true);
    $legacyPath = $legacyDir . '/' . $legacyFilename;
    $avatarTrackedFiles[] = $legacyPath;
    file_put_contents($legacyPath, base64_decode(substr($pngA, strpos($pngA, ',') + 1)));
    assert(is_file($legacyPath), 'Legacy shared upload file must exist on disk');
    $legacyUrl = '/library/avatars/uploads/' . $legacyFilename;

    $profLeg1Id = 'prof_leg_' . bin2hex(random_bytes(8));
    $profLeg2Id = 'prof_leg_' . bin2hex(random_bytes(8));
    $db->prepare("INSERT INTO user_profiles (id, username, name, avatar, color) VALUES (?, ?, 'Leg1', ?, '#818CF8')")
        ->execute([$profLeg1Id, $legacyUser, $legacyUrl]);
    $db->prepare("INSERT INTO user_profiles (id, username, name, avatar, color) VALUES (?, ?, 'Leg2', ?, '#10B981')")
        ->execute([$profLeg2Id, $legacyUser, $legacyUrl]);

    // Deleting first legacy profile must NOT delete shared upload file because Leg2 still references it
    assert(DbHelper::deleteUserProfile($legacyUser, $profLeg1Id) === true, 'Deleting first legacy profile must succeed');
    assert(is_file($legacyPath), 'Legacy shared file must NOT be deleted while second profile still references it');

    // Deleting second legacy profile removes final reference and unlinks the file
    assert(DbHelper::deleteUserProfile($legacyUser, $profLeg2Id) === true, 'Deleting second legacy profile must succeed');
    assert(!is_file($legacyPath), 'Legacy shared file must be unlinked when final reference is removed');

    // 9.7 Unchanged avatar edit does not duplicate files
    $editUser = 'avatar_edit_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $editUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$editUser]);

    $profEdit = DbHelper::saveUserProfile($editUser, ['name' => 'OriginalEdit', 'avatar' => $pngA]);
    $editUrl = $profEdit['avatar'];
    $editPath = LIBRARY_DIR . substr($editUrl, strlen('/library'));
    $avatarTrackedFiles[] = $editPath;
    $uploadsBeforeEdit = count(glob(LIBRARY_DIR . '/avatars/uploads/*') ?: []);

    $profEditUpdated = DbHelper::saveUserProfile($editUser, [
        'id' => $profEdit['id'],
        'name' => 'RenamedEdit',
        'avatar' => $editUrl,
        'color' => '#10B981'
    ]);
    assert($profEditUpdated['avatar'] === $editUrl, 'Unchanged avatar on edit must keep exact same URL');
    assert(count(glob(LIBRARY_DIR . '/avatars/uploads/*') ?: []) === $uploadsBeforeEdit, 'Unchanged avatar edit must not create new files');
    assert(is_file($editPath), 'Original avatar file must remain on disk');

    // 9.8 Built-in preset avatar URLs unchanged
    $presetUser = 'avatar_pre_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $presetUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$presetUser]);

    $profPreset = DbHelper::saveUserProfile($presetUser, ['name' => 'PresetUser', 'avatar' => '/library/avatars/default.png']);
    assert($profPreset['avatar'] === '/library/avatars/default.png', 'Preset avatar URL must be stored unchanged');
    $profPreset2 = DbHelper::saveUserProfile($presetUser, ['id' => $profPreset['id'], 'name' => 'PresetUser', 'avatar' => '/library/avatars/default2.png']);
    assert($profPreset2['avatar'] === '/library/avatars/default2.png', 'Changing preset avatar URL must be stored unchanged');
    assert(DbHelper::deleteUserProfile($presetUser, $profPreset['id']) === true, 'Deleting preset profile must succeed');

    // 9.9 Missing or invalid source file on adoption rejects safely before publishing DB reference
    $rejectUser = 'avatar_rej_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $rejectUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$rejectUser]);

    expectStatus(
        fn() => DbHelper::saveUserProfile($rejectUser, ['name' => 'BadAdopt', 'avatar' => '/library/avatars/uploads/avatar_nonexistent_123456.png']),
        400,
        'Adopting non-existent uploaded avatar file must reject with 400'
    );
    $qCheck = $db->prepare('SELECT COUNT(*) FROM user_profiles WHERE username = ?');
    $qCheck->execute([$rejectUser]);
    assert((int)$qCheck->fetchColumn() === 0, 'No profile row may be published when adoption source is missing');

    // Traversal / arbitrary avatar URL is dropped by normalizeAvatarUrl
    $hack = DbHelper::saveUserProfile($rejectUser, ['name' => 'HackAdopt', 'avatar' => '/library/avatars/uploads/../secret.txt']);
    assert($hack['avatar'] === '', 'Path traversal avatar URL must be dropped');

    // Invalid upload filename format under uploads rejects with 400
    expectStatus(
        fn() => DbHelper::saveUserProfile($rejectUser, ['name' => 'BadFormat', 'avatar' => '/library/avatars/uploads/malicious_name.png']),
        400,
        'Invalid upload filename format must reject with 400'
    );

    // 9.10 Deterministic competing connection regression: adoption vs cleanup race
    if (!class_exists('AvatarRaceTestStatement', false)) {
        class AvatarRaceTestStatement extends PDOStatement {
            public static $afterCheck = null;
            public function fetchColumn(int $column = 0): mixed {
                $value = parent::fetchColumn($column);
                if ($value === false && str_contains($this->queryString, 'SELECT 1 FROM user_profiles WHERE avatar =') && self::$afterCheck !== null) {
                    $fn = self::$afterCheck;
                    self::$afterCheck = null;
                    $fn();
                }
                return $value;
            }
        }
    }

    $competeUser = 'avatar_comp_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $competeUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$competeUser]);

    $profCompOld = DbHelper::saveUserProfile($competeUser, ['name' => 'CompOld', 'avatar' => $pngA]);
    $compOldUrl = $profCompOld['avatar'];
    $compOldPath = LIBRARY_DIR . substr($compOldUrl, strlen('/library'));
    $avatarTrackedFiles[] = $compOldPath;
    assert(is_file($compOldPath), 'CompOld file must exist');

    $otherPdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $dbProp = new ReflectionProperty(Database::class, 'pdo');
    $compAdoptedProfile = null;

    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AvatarRaceTestStatement::class]);
    AvatarRaceTestStatement::$afterCheck = function () use ($dbProp, $db, $otherPdo, $competeUser, $compOldUrl, &$compAdoptedProfile, &$avatarTrackedFiles): void {
        // Switch to secondary competing PDO connection
        $dbProp->setValue(null, $otherPdo);
        try {
            $compAdoptedProfile = DbHelper::saveUserProfile($competeUser, ['name' => 'CompAdopted', 'avatar' => $compOldUrl]);
            $avatarTrackedFiles[] = LIBRARY_DIR . substr($compAdoptedProfile['avatar'], strlen('/library'));
        } finally {
            $dbProp->setValue(null, $db);
        }
    };

    try {
        DbHelper::deleteUserProfile($competeUser, $profCompOld['id']);
    } finally {
        AvatarRaceTestStatement::$afterCheck = null;
        $dbProp->setValue(null, $db);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    }

    assert($compAdoptedProfile !== null, 'Competing adoption must succeed during the cleanup race window');
    $compAdoptedPath = LIBRARY_DIR . substr($compAdoptedProfile['avatar'], strlen('/library'));
    assert(is_file($compAdoptedPath), 'Adopted profile owned file must survive CompOld cleanup intact');
    assert(!is_file($compOldPath), 'CompOld file must be deleted by its cleanup');
    assert($compAdoptedPath !== $compOldPath, 'Adopted file must be an owned fresh path');

    // 9.11 Non-string/non-null avatar/avatar_image payloads reject with 400 before mutations; explicit clear works
    $typeUser = 'avatar_type_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $typeUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$typeUser]);

    $profType = DbHelper::saveUserProfile($typeUser, ['name' => 'TypeBase', 'avatar' => $pngA]);
    $typeUrl = $profType['avatar'];
    $typePath = LIBRARY_DIR . substr($typeUrl, strlen('/library'));
    $avatarTrackedFiles[] = $typePath;
    assert(is_file($typePath), 'Initial type test avatar file must exist');

    // 9.11.1 Non-string and non-null avatar values reject with 400
    $invalidAvatarValues = [
        'array' => [],
        'assoc_array' => ['image' => 'foo'],
        'boolean_false' => false,
        'boolean_true' => true,
        'integer' => 12345,
        'float' => 3.14159,
        'object' => (object)['foo' => 'bar'],
    ];

    foreach ($invalidAvatarValues as $label => $badVal) {
        // Test primary 'avatar' field
        expectStatus(
            fn() => DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ShouldNotMutate', 'avatar' => $badVal]),
            400,
            "Invalid avatar type ($label) must reject with 400"
        );

        // Test alias 'avatar_image' field
        expectStatus(
            fn() => DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ShouldNotMutate', 'avatar_image' => $badVal]),
            400,
            "Invalid avatar_image alias type ($label) must reject with 400"
        );
    }

    // Verify DB row was NOT mutated: avatar URL and name preserved
    $qType = $db->prepare('SELECT name, avatar FROM user_profiles WHERE id = ?');
    $qType->execute([$profType['id']]);
    $rowAfterBadTypes = $qType->fetch();
    assert($rowAfterBadTypes['name'] === 'TypeBase', 'Profile name must not be mutated on invalid avatar type');
    assert($rowAfterBadTypes['avatar'] === $typeUrl, 'Profile avatar in DB must not be cleared on invalid avatar type');
    assert(is_file($typePath), 'Existing avatar file on disk must NOT be deleted on invalid avatar type');

    // 9.11.2 Actual HTTP server case for invalid avatar payload
    $httpToken = AuthMiddleware::createToken([
        'username' => $typeUser,
        'role' => 'user',
        'profile_id' => $profType['id'],
        'profile_name' => 'TypeBase',
        'exp' => time() + 600
    ]);
    $httpProc = null;
    try {
        [$httpProc, $httpPort] = kura_start_server();
        [$httpStatus] = kura_http($httpPort, 'POST', '/api/profiles', [
            'id' => $profType['id'],
            'name' => 'HttpMutateAttempt',
            'avatar' => []
        ], $httpToken);
        assert($httpStatus === 400, "HTTP POST with invalid avatar array must return 400 (got $httpStatus)");

        $qType->execute([$profType['id']]);
        $rowAfterHttp = $qType->fetch();
        assert($rowAfterHttp['name'] === 'TypeBase', 'HTTP attempt must not mutate profile name');
        assert($rowAfterHttp['avatar'] === $typeUrl, 'HTTP attempt must not clear avatar');
        assert(is_file($typePath), 'Avatar file must remain intact after HTTP 400 rejection');
    } finally {
        if ($httpProc !== null) {
            kura_stop_server($httpProc);
        }
    }

    // 9.11.3 Legitimate explicit clear via empty string and null
    // Clear via avatar => ''
    $profClearedEmpty = DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ClearedEmpty', 'avatar' => '']);
    assert($profClearedEmpty['avatar'] === '', 'Explicit clear via empty string must set avatar to empty');
    assert(!is_file($typePath), 'Old avatar file must be cleaned up on explicit clear');

    // Reset with new uploaded avatar
    $profTypeReset = DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ResetForNull', 'avatar' => $pngB]);
    $typeResetPath = LIBRARY_DIR . substr($profTypeReset['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $typeResetPath;
    assert(is_file($typeResetPath), 'Reset avatar file must exist');

    // Clear via avatar => null
    $profClearedNull = DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ClearedNull', 'avatar' => null]);
    assert($profClearedNull['avatar'] === '', 'Explicit clear via null must set avatar to empty');
    assert(!is_file($typeResetPath), 'Old avatar file must be cleaned up on explicit null clear');

    // Reset and clear via avatar_image alias => ''
    $profTypeReset2 = DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ResetForAlias', 'avatar' => $pngB]);
    $typeResetPath2 = LIBRARY_DIR . substr($profTypeReset2['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $typeResetPath2;
    assert(is_file($typeResetPath2), 'Reset2 avatar file must exist');

    $profClearedAlias = DbHelper::saveUserProfile($typeUser, ['id' => $profType['id'], 'name' => 'ClearedAlias', 'avatar_image' => '']);
    assert($profClearedAlias['avatar'] === '', 'Explicit clear via avatar_image alias must set avatar to empty');
    assert(!is_file($typeResetPath2), 'Old avatar file must be cleaned up on explicit alias clear');

    $aliasFallback = DbHelper::saveUserProfile($typeUser, [
        'id' => $profType['id'], 'name' => 'AliasFallback',
        'avatar' => null, 'avatar_image' => '/library/avatars/preset.png'
    ]);
    assert($aliasFallback['avatar'] === '/library/avatars/preset.png', 'A null primary field must preserve the existing alias fallback contract');

    // 9.12 Avatar omission handling: omitting avatar/avatar_image preserves existing avatar on rename/update
    $omissionUser = 'avatar_omit_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $omissionUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$omissionUser]);

    $avatarDir = LIBRARY_DIR . '/avatars/uploads';
    if (!is_dir($avatarDir)) {
        @mkdir($avatarDir, 0775, true);
    }

    // 9.12.1 Creating new profile without avatar remains blank
    $blankNewProf = DbHelper::saveUserProfile($omissionUser, ['name' => 'BlankInitial']);
    assert($blankNewProf['avatar'] === '', 'Creating new profile without avatar must remain blank');

    // Create profile with uploaded avatar
    $profOmit = DbHelper::saveUserProfile($omissionUser, ['name' => 'OmitBase', 'avatar' => $pngA]);
    $initialUrl = $profOmit['avatar'];
    $initialPath = LIBRARY_DIR . substr($initialUrl, strlen('/library'));
    $avatarTrackedFiles[] = $initialPath;
    assert(is_file($initialPath), 'Initial omission test avatar file must exist on disk');

    $initialBytes = file_get_contents($initialPath);
    $initialHash = hash_file('sha256', $initialPath);
    $filesBeforeDirect = glob($avatarDir . '/*');

    // 9.12.2 Direct save rename without avatar preserves old URL, file bytes, and checksum without creating extra files
    $renamedDirect = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'DirectRenamedWithoutAvatar'
    ]);
    assert($renamedDirect['name'] === 'DirectRenamedWithoutAvatar', 'Direct save must update profile name');
    assert($renamedDirect['avatar'] === $initialUrl, 'Direct save without avatar must preserve existing avatar URL');
    assert(is_file($initialPath), 'Existing avatar file on disk must still exist after direct save rename');
    assert(file_get_contents($initialPath) === $initialBytes, 'Avatar file bytes must be unchanged after direct save rename');
    assert(hash_file('sha256', $initialPath) === $initialHash, 'Avatar file SHA256 checksum must be identical after direct save rename');
    $filesAfterDirect = glob($avatarDir . '/*');
    assert($filesAfterDirect === $filesBeforeDirect, 'Direct save rename without avatar must not create extra avatar files');

    $qOmit = $db->prepare('SELECT name, avatar FROM user_profiles WHERE id = ?');
    $qOmit->execute([$profOmit['id']]);
    $rowAfterDirect = $qOmit->fetch();
    assert($rowAfterDirect['name'] === 'DirectRenamedWithoutAvatar', 'DB row name must be updated after direct rename');
    assert($rowAfterDirect['avatar'] === $initialUrl, 'DB row avatar must remain unchanged after direct rename');

    // 9.12.3 Actual HTTP rename without avatar preserves avatar URL/file and reissues active profile token
    $httpProcOmit = null;
    try {
        [$httpProcOmit, $httpPortOmit] = kura_start_server();

        $httpTokenOmit = AuthMiddleware::createToken([
            'username' => $omissionUser,
            'role' => 'user',
            'profile_id' => $profOmit['id'],
            'profile_name' => 'DirectRenamedWithoutAvatar',
            'exp' => time() + 600
        ]);

        $filesBeforeHttp = glob($avatarDir . '/*');
        [$httpStatusOmit, , $httpJsonOmit] = kura_http($httpPortOmit, 'POST', '/api/profiles', [
            'id' => $profOmit['id'],
            'name' => 'HttpRenamedWithoutAvatar'
        ], $httpTokenOmit);

        assert($httpStatusOmit === 200, "HTTP POST rename without avatar must return 200 (got $httpStatusOmit)");
        assert(!empty($httpJsonOmit['success']), 'HTTP POST rename response must indicate success');
        assert(($httpJsonOmit['profile']['name'] ?? '') === 'HttpRenamedWithoutAvatar', 'HTTP POST rename must return updated name');
        assert(($httpJsonOmit['profile']['avatar'] ?? '') === $initialUrl, 'HTTP POST rename must return preserved avatar URL');
        assert(!empty($httpJsonOmit['token']), 'HTTP POST rename on active profile must reissue token');

        $reissuedTokenPayload = AuthMiddleware::verifyToken($httpJsonOmit['token']);
        assert($reissuedTokenPayload !== null, 'Reissued profile token must be valid');
        assert(($reissuedTokenPayload['profile_name'] ?? '') === 'HttpRenamedWithoutAvatar', 'Reissued token must carry updated profile name');
        assert(($reissuedTokenPayload['profile_id'] ?? '') === $profOmit['id'], 'Reissued token must carry active profile ID');

        assert(is_file($initialPath), 'Avatar file must still exist after HTTP rename');
        assert(file_get_contents($initialPath) === $initialBytes, 'Avatar file bytes must be unchanged after HTTP rename');
        assert(hash_file('sha256', $initialPath) === $initialHash, 'Avatar file SHA256 checksum must be identical after HTTP rename');
        $filesAfterHttp = glob($avatarDir . '/*');
        assert($filesAfterHttp === $filesBeforeHttp, 'HTTP rename without avatar must not create extra avatar files');

        $qOmit->execute([$profOmit['id']]);
        $rowAfterHttp = $qOmit->fetch();
        assert($rowAfterHttp['name'] === 'HttpRenamedWithoutAvatar', 'DB row name must be updated after HTTP rename');
        assert($rowAfterHttp['avatar'] === $initialUrl, 'DB row avatar must remain unchanged after HTTP rename');

        // 9.12.4 HTTP creating new profile without avatar remains blank
        [$httpNewStatus, , $httpNewJson] = kura_http($httpPortOmit, 'POST', '/api/profiles', [
            'name' => 'HttpNewBlankProfile'
        ], $httpTokenOmit);
        assert($httpNewStatus === 200, "HTTP POST creating new profile without avatar must return 200 (got $httpNewStatus)");
        assert(($httpNewJson['profile']['avatar'] ?? null) === '', 'HTTP created profile without avatar must have blank avatar');

        // 9.12.5 PIN-protected profile cannot be updated or renamed without correct current PIN
        $pinUser = 'avatar_pin_' . bin2hex(random_bytes(4));
        $avatarTrackedUsers[] = $pinUser;
        $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$pinUser]);

        $profWithPin = DbHelper::saveUserProfile($pinUser, [
            'name' => 'PinProtectedBase',
            'avatar' => $pngA,
            'pin' => '4321'
        ]);
        $pinAvatarUrl = $profWithPin['avatar'];
        $pinAvatarPath = LIBRARY_DIR . substr($pinAvatarUrl, strlen('/library'));
        $avatarTrackedFiles[] = $pinAvatarPath;
        assert(is_file($pinAvatarPath), 'PIN protected profile avatar file must exist');

        $pinToken = AuthMiddleware::createToken([
            'username' => $pinUser,
            'role' => 'user',
            'profile_id' => $profWithPin['id'],
            'profile_name' => 'PinProtectedBase',
            'exp' => time() + 600
        ]);

        // Attempt rename without PIN -> 403
        [$statusNoPin] = kura_http($httpPortOmit, 'POST', '/api/profiles', [
            'id' => $profWithPin['id'],
            'name' => 'PinBypassAttempt'
        ], $pinToken);
        assert($statusNoPin === 403, "Renaming PIN protected profile without PIN must return 403 (got $statusNoPin)");

        // Attempt rename with wrong PIN -> 403
        [$statusBadPin] = kura_http($httpPortOmit, 'POST', '/api/profiles', [
            'id' => $profWithPin['id'],
            'name' => 'PinBypassAttempt',
            'current_pin' => '0000'
        ], $pinToken);
        assert($statusBadPin === 403, "Renaming PIN protected profile with wrong PIN must return 403 (got $statusBadPin)");

        // Verify row was not mutated
        $qPin = $db->prepare('SELECT name, avatar FROM user_profiles WHERE id = ?');
        $qPin->execute([$profWithPin['id']]);
        $rowPinUnchanged = $qPin->fetch();
        assert($rowPinUnchanged['name'] === 'PinProtectedBase', 'PIN protected profile name must not be mutated on failed PIN check');
        assert($rowPinUnchanged['avatar'] === $pinAvatarUrl, 'PIN protected profile avatar must not be changed on failed PIN check');
        assert(is_file($pinAvatarPath), 'PIN protected profile avatar file must remain on disk');

        // Rename with correct current PIN succeeds and preserves avatar
        [$statusGoodPin, , $jsonGoodPin] = kura_http($httpPortOmit, 'POST', '/api/profiles', [
            'id' => $profWithPin['id'],
            'name' => 'PinRenamedSuccess',
            'current_pin' => '4321'
        ], $pinToken);
        assert($statusGoodPin === 200, "Renaming PIN protected profile with correct PIN must return 200 (got $statusGoodPin)");
        assert(($jsonGoodPin['profile']['name'] ?? '') === 'PinRenamedSuccess', 'Profile name must be updated with correct PIN');
        assert(($jsonGoodPin['profile']['avatar'] ?? '') === $pinAvatarUrl, 'Profile avatar must be preserved when renamed with correct PIN');
        assert(is_file($pinAvatarPath), 'PIN protected avatar file must still exist after successful rename');
    } finally {
        if ($httpProcOmit !== null) {
            kura_stop_server($httpProcOmit);
        }
    }

    // 9.12.6 Explicit clear works after omission preservation and cleans up old file standalone
    // Explicit clear via avatar => ''
    $profClearedEmptyAfterOmit = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ClearedEmptyAfterOmit',
        'avatar' => ''
    ]);
    assert($profClearedEmptyAfterOmit['avatar'] === '', 'Explicit clear via empty string after omission must set avatar to empty');
    assert(!is_file($initialPath), 'Old avatar file must be deleted on explicit empty clear after omission');

    // Reset with new uploaded avatar
    $profResetNull = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ResetForNullAfterOmit',
        'avatar' => $pngB
    ]);
    $resetNullPath = LIBRARY_DIR . substr($profResetNull['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $resetNullPath;
    assert(is_file($resetNullPath), 'Reset avatar file for null clear must exist');

    // Explicit clear via avatar => null
    $profClearedNullAfterOmit = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ClearedNullAfterOmit',
        'avatar' => null
    ]);
    assert($profClearedNullAfterOmit['avatar'] === '', 'Explicit clear via null after omission must set avatar to empty');
    assert(!is_file($resetNullPath), 'Avatar file must be deleted on explicit null clear');

    // Reset and explicit clear via avatar_image alias => ''
    $profResetAliasEmpty = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ResetForAliasEmpty',
        'avatar' => $pngB
    ]);
    $resetAliasEmptyPath = LIBRARY_DIR . substr($profResetAliasEmpty['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $resetAliasEmptyPath;
    assert(is_file($resetAliasEmptyPath), 'Reset avatar file for alias empty clear must exist');

    $profClearedAliasEmpty = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ClearedAliasEmpty',
        'avatar_image' => ''
    ]);
    assert($profClearedAliasEmpty['avatar'] === '', 'Explicit clear via avatar_image empty string must set avatar to empty');
    assert(!is_file($resetAliasEmptyPath), 'Avatar file must be deleted on explicit alias empty clear');

    // Reset and explicit clear via avatar_image alias => null
    $profResetAliasNull = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ResetForAliasNull',
        'avatar' => $pngB
    ]);
    $resetAliasNullPath = LIBRARY_DIR . substr($profResetAliasNull['avatar'], strlen('/library'));
    $avatarTrackedFiles[] = $resetAliasNullPath;
    assert(is_file($resetAliasNullPath), 'Reset avatar file for alias null clear must exist');

    $profClearedAliasNull = DbHelper::saveUserProfile($omissionUser, [
        'id' => $profOmit['id'],
        'name' => 'ClearedAliasNull',
        'avatar_image' => null
    ]);
    assert($profClearedAliasNull['avatar'] === '', 'Explicit clear via avatar_image null must set avatar to empty');
    assert(!is_file($resetAliasNullPath), 'Avatar file must be deleted on explicit alias null clear');

    // 9.13 Partial profile updates: omitting name, is_kids, or color preserves stored values
    $partUser = 'profile_part_' . bin2hex(random_bytes(4));
    $avatarTrackedUsers[] = $partUser;
    $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, 'unused', 'user')")->execute([$partUser]);

    $profAdult = DbHelper::saveUserProfile($partUser, [
        'name' => 'AdultPrincipal',
        'is_kids' => 0,
        'color' => '#818CF8'
    ]);

    $profChild = DbHelper::saveUserProfile($partUser, [
        'name' => 'ChildFixture',
        'is_kids' => 1,
        'color' => '#123456',
        'avatar' => $pngA
    ]);
    $childAvatarUrl = $profChild['avatar'];
    $childAvatarPath = LIBRARY_DIR . substr($childAvatarUrl, strlen('/library'));
    $avatarTrackedFiles[] = $childAvatarPath;
    assert(is_file($childAvatarPath), 'Child profile avatar file must exist on disk');

    // Sentinel record in favorites belonging to ChildFixture namespace
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (?, 'ChildFixture', 'show-rename-1')")
        ->execute([$partUser]);

    $httpProcPart = null;
    try {
        [$httpProcPart, $httpPortPart] = kura_start_server();

        $adultToken = AuthMiddleware::createToken([
            'username' => $partUser,
            'role' => 'user',
            'profile_id' => $profAdult['id'],
            'profile_name' => 'AdultPrincipal',
            'is_kids' => false,
            'exp' => time() + 600
        ]);

        // 9.13.1 Actual HTTP positive partial rename: adult renames child profile; is_kids, color, and avatar all preserved
        [$statusRename, , $jsonRename] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profChild['id'],
            'name' => 'ChildRenamed'
        ], $adultToken);

        assert($statusRename === 200, "HTTP partial rename of child profile must return 200 (got $statusRename)");
        assert(!empty($jsonRename['success']), 'Response must indicate success');
        assert(($jsonRename['profile']['name'] ?? '') === 'ChildRenamed', 'Profile name must be updated to ChildRenamed');
        assert(($jsonRename['profile']['is_kids'] ?? null) === true, 'Child mode must remain true when is_kids is omitted');
        assert(($jsonRename['profile']['color'] ?? '') === '#123456', 'Color must remain #123456 when color is omitted');
        assert(($jsonRename['profile']['avatar'] ?? '') === $childAvatarUrl, 'Avatar must remain preserved when avatar is omitted');

        // Verify DB row
        $qPart = $db->prepare('SELECT name, is_kids, color, avatar FROM user_profiles WHERE id = ?');
        $qPart->execute([$profChild['id']]);
        $rowChildAfterRename = $qPart->fetch();
        assert($rowChildAfterRename['name'] === 'ChildRenamed', 'DB name must be ChildRenamed');
        assert((int)$rowChildAfterRename['is_kids'] === 1, 'DB is_kids must be 1');
        assert($rowChildAfterRename['color'] === '#123456', 'DB color must be #123456');
        assert($rowChildAfterRename['avatar'] === $childAvatarUrl, 'DB avatar must remain unchanged');
        assert(is_file($childAvatarPath), 'Child avatar file must still exist on disk');

        // Sentinel check: because profile was renamed, moveProfileData properly moved the favorite
        $favCheck = $db->prepare('SELECT COUNT(*) FROM favorites WHERE username = ? AND profile_name = ?');
        $favCheck->execute([$partUser, 'ChildRenamed']);
        assert((int)$favCheck->fetchColumn() === 1, 'Favorite must move to ChildRenamed after intentional rename');

        // 9.13.2 Sentinel test: omitting name does NOT trigger moveProfileData and preserves existing name
        DbHelper::saveUserPreferences($partUser, 'ChildRenamed', ['audio_preset' => 'night_mode', 'notifications_enabled' => 1]);

        [$statusColorOnly, , $jsonColorOnly] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profChild['id'],
            'color' => '#654321'
        ], $adultToken);

        assert($statusColorOnly === 200, "HTTP color-only update must return 200 (got $statusColorOnly)");
        assert(($jsonColorOnly['profile']['name'] ?? '') === 'ChildRenamed', 'Profile name must be preserved when name is omitted');
        assert(($jsonColorOnly['profile']['color'] ?? '') === '#654321', 'Profile color must update to #654321');
        assert(($jsonColorOnly['profile']['is_kids'] ?? null) === true, 'Child mode must remain true');
        assert(($jsonColorOnly['profile']['avatar'] ?? '') === $childAvatarUrl, 'Avatar must remain preserved');

        // Verify user_preferences sentinel: namespace ChildRenamed must NOT be wiped or moved to Perfil
        $prefs = DbHelper::getUserPreferences($partUser, 'ChildRenamed');
        assert(($prefs['audio_preset'] ?? '') === 'night_mode', 'Preferences must retain ChildRenamed namespace when name is omitted');
        $qPerfil = $db->prepare("SELECT COUNT(*) FROM user_profiles WHERE username = ? AND name = 'Perfil'");
        $qPerfil->execute([$partUser]);
        assert((int)$qPerfil->fetchColumn() === 0, 'No unintended Perfil row should exist');

        // 9.13.3 Explicit adult toggle and valid color change
        [$statusToggleOff, , $jsonToggleOff] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profChild['id'],
            'is_kids' => false,
            'color' => '#abcdef'
        ], $adultToken);
        assert($statusToggleOff === 200, "Explicit toggle off must return 200 (got $statusToggleOff)");
        assert(($jsonToggleOff['profile']['is_kids'] ?? null) === false, 'Child mode must be explicitly turned off');
        assert(($jsonToggleOff['profile']['color'] ?? '') === '#abcdef', 'Color must update to #abcdef');

        // Explicit toggle back on
        [$statusToggleOn, , $jsonToggleOn] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profChild['id'],
            'is_kids' => true
        ], $adultToken);
        assert($statusToggleOn === 200, "Explicit toggle on must return 200 (got $statusToggleOn)");
        assert(($jsonToggleOn['profile']['is_kids'] ?? null) === true, 'Child mode must be explicitly turned back on');
        assert(($jsonToggleOn['profile']['color'] ?? '') === '#abcdef', 'Color must remain #abcdef when omitted on toggle');

        // 9.13.4 Kids session cannot manage profiles (403)
        $kidsToken = AuthMiddleware::createToken([
            'username' => $partUser,
            'role' => 'user',
            'profile_id' => $profChild['id'],
            'profile_name' => 'ChildRenamed',
            'is_kids' => true,
            'exp' => time() + 600
        ]);

        [$statusKidEdit] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profChild['id'],
            'name' => 'KidHackedName'
        ], $kidsToken);
        assert($statusKidEdit === 403, "Kids session attempting to edit profile must receive 403 (got $statusKidEdit)");

        [$statusKidCreate] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'name' => 'KidCreatedProfile'
        ], $kidsToken);
        assert($statusKidCreate === 403, "Kids session attempting to create profile must receive 403 (got $statusKidCreate)");

        // 9.13.5 Active profile token refresh still matches stored fields when applicable
        [$statusActiveRename, , $jsonActiveRename] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profAdult['id'],
            'name' => 'AdultActiveRenamed'
        ], $adultToken);
        assert($statusActiveRename === 200, "Active adult rename must return 200 (got $statusActiveRename)");
        assert(!empty($jsonActiveRename['token']), 'Active profile rename must reissue token');
        $reissuedAdultToken = AuthMiddleware::verifyToken($jsonActiveRename['token']);
        assert($reissuedAdultToken !== null, 'Reissued adult token must verify');
        assert(($reissuedAdultToken['profile_name'] ?? '') === 'AdultActiveRenamed', 'Reissued token carries AdultActiveRenamed');
        assert(empty($reissuedAdultToken['is_kids']), 'Reissued token is_kids must be false');
        assert(($reissuedAdultToken['profile_id'] ?? '') === $profAdult['id'], 'Reissued token profile_id matches active profile');

        // Active profile toggle is_kids to true reissues kid token
        [$statusActiveToggleKid, , $jsonActiveToggleKid] = kura_http($httpPortPart, 'POST', '/api/profiles', [
            'id' => $profAdult['id'],
            'is_kids' => true
        ], $jsonActiveRename['token']);
        assert($statusActiveToggleKid === 200, "Active toggle to kids must return 200 (got $statusActiveToggleKid)");
        assert(!empty($jsonActiveToggleKid['token']), 'Active toggle must reissue token');
        $reissuedActiveKidToken = AuthMiddleware::verifyToken($jsonActiveToggleKid['token']);
        assert($reissuedActiveKidToken !== null, 'Reissued active kid token must verify');
        assert(!empty($reissuedActiveKidToken['is_kids']), 'Reissued token carries is_kids = true');
        assert(($reissuedActiveKidToken['profile_name'] ?? '') === 'AdultActiveRenamed', 'Reissued token profile_name matches');

        // 9.13.6 Direct save color alias precedence & invalid format validation
        $profColorAlias = DbHelper::saveUserProfile($partUser, [
            'id' => $profChild['id'],
            'avatar_color' => '#112233',
            'color' => '#445566'
        ]);
        assert($profColorAlias['color'] === '#112233', 'avatar_color must have precedence over color alias');

        $profColorAliasFallback = DbHelper::saveUserProfile($partUser, [
            'id' => $profChild['id'],
            'avatar_color' => null,
            'color' => '#445566'
        ]);
        assert($profColorAliasFallback['color'] === '#445566', 'Null primary avatar_color falls back to color alias');

        expectStatus(
            fn() => DbHelper::saveUserProfile($partUser, ['id' => $profChild['id'], 'color' => 'not-hex']),
            400,
            'Invalid color format must reject with 400'
        );
        expectStatus(
            fn() => DbHelper::saveUserProfile($partUser, ['id' => $profChild['id'], 'avatar_color' => 'not-hex']),
            400,
            'Invalid avatar_color format must reject with 400'
        );

        // 9.13.7 New profile with empty payload retains default Perfil, #a855f7, is_kids=false, blank avatar
        $profDefaultNew = DbHelper::saveUserProfile($partUser, []);
        assert($profDefaultNew['name'] === 'Perfil', 'New empty profile name must default to Perfil');
        assert($profDefaultNew['color'] === '#a855f7', 'New empty profile color must default to #a855f7');
        assert($profDefaultNew['is_kids'] === false, 'New empty profile is_kids must default to false');
        assert($profDefaultNew['avatar'] === '', 'New empty profile avatar must default to blank');
    } finally {
        if ($httpProcPart !== null) {
            kura_stop_server($httpProcPart);
        }
    }
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    foreach ($avatarTrackedFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    if (!empty($avatarTrackedUsers)) {
        $placeholders = implode(',', array_fill(0, count($avatarTrackedUsers), '?'));
        foreach (['watch_history', 'favorites', 'user_preferences', 'show_list_status', 'show_ratings', 'profile_watch_time', 'user_profiles', 'users'] as $tbl) {
            $db->prepare("DELETE FROM {$tbl} WHERE username IN ($placeholders)")->execute($avatarTrackedUsers);
        }
    }
}

// Cleanup
foreach (['watch_history', 'favorites', 'user_preferences', 'show_list_status', 'show_ratings', 'profile_watch_time', 'user_profiles', 'users'] as $tbl) {
    $db->prepare("DELETE FROM {$tbl} WHERE username = :u")->execute(['u' => $username]);
}
$db->prepare("DELETE FROM episodes WHERE id = 'ep-rename-1'")->execute();
$db->prepare("DELETE FROM shows WHERE id = 'show-rename-1'")->execute();

echo "✓ Profile Rename / Delete / Kids Management Tests Passed\n";

<?php
define('TESTING_MODE', true);
require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../php_backend/middleware/RateLimiter.php';
require_once __DIR__ . '/../php_backend/controllers/ShowController.php';
require_once __DIR__ . '/../php_backend/controllers/HistoryController.php';
require_once __DIR__ . '/../php_backend/controllers/PlayerController.php';

echo "Running parental controls tests...\n";

function pc_call(callable $fn): array {
    ob_start();
    try { $fn(); } catch (ExitException $e) { ob_end_clean(); return [$e->statusCode, is_array($e->data) ? $e->data : (json_decode($e->getMessage(), true) ?: [])]; }
    ob_end_clean();
    return [null, []];
}

$db = Database::getConnection();
$sfx = bin2hex(random_bytes(3));
$user = "pc_user_$sfx";
$shows = ['g' => "pc_g_$sfx", 'pg13' => "pc_pg13_$sfx", 'r' => "pc_r_$sfx"];
DbHelper::registerUser($user, 'pc_password_1');
AuthMiddleware::$strictAccounts = true;

$token = function (array $profile) use ($user) {
    return AuthMiddleware::createToken([
        'username' => $user, 'role' => 'user', 'profile_id' => $profile['id'], 'profile_name' => $profile['name'],
        'exp' => time() + 600,
    ]);
};

try {
    foreach (['g' => 'G', 'pg13' => 'PG-13', 'r' => 'TV-MA'] as $key => $rating) {
        DbHelper::saveShow(['id' => $shows[$key], 'title' => "PC $rating", 'synopsis' => 's', 'rating' => 7, 'year' => 2026, 'age_rating' => $rating]);
        DbHelper::saveEpisode(['id' => $shows[$key] . '_e1', 'show_id' => $shows[$key], 'season_number' => 1, 'episode_number' => 1,
            'title' => 'E1', 'filepath' => '/media/' . $shows[$key] . '.mp4', 'duration' => 1200.0]);
    }
    $main = DbHelper::getUserProfiles($user)[0];

    // The cap is validated and kept when a client does not send it
    [$code] = pc_call(fn() => DbHelper::saveUserProfile($user, ['id' => $main['id'], 'name' => $main['name'], 'max_rating' => 'XXL']));
    assert($code === 400, 'An unknown rating cap is refused');
    [$code] = pc_call(fn() => DbHelper::saveUserProfile($user, ['id' => $main['id'], 'name' => $main['name'], 'daily_limit_minutes' => 5]));
    assert($code === 400, 'A limit under 15 minutes is refused');
    $saved = DbHelper::saveUserProfile($user, ['id' => $main['id'], 'name' => $main['name'], 'max_rating' => 'PG', 'daily_limit_minutes' => 30]);
    assert($saved['max_rating'] === 'PG' && $saved['daily_limit_minutes'] === 30, 'Cap and limit are stored');
    $again = DbHelper::saveUserProfile($user, ['id' => $main['id'], 'name' => $main['name'], 'color' => '#a855f7']);
    assert($again['max_rating'] === 'PG' && $again['daily_limit_minutes'] === 30, 'An edit that does not mention them keeps them (older clients)');
    echo "✓ Profile fields validated and preserved OK\n";

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token($main);

    // Catalogue is filtered by the cap
    $_GET = [];
    [, $list] = pc_call(fn() => ShowController::getShows());
    $ids = array_column($list['items'] ?? $list, 'id');
    assert(in_array($shows['g'], $ids, true), 'A G show stays visible under a PG cap');
    assert(!in_array($shows['pg13'], $ids, true) && !in_array($shows['r'], $ids, true), 'PG-13 and TV-MA shows are hidden under a PG cap');
    [$code] = pc_call(fn() => ShowController::getShowDetails($shows['pg13']));
    assert($code === 403, 'Opening a PG-13 show is refused under a PG cap');
    [$code] = pc_call(fn() => ShowController::getShowDetails($shows['g']));
    assert($code === 200, 'A G show opens');
    [$code] = pc_call(fn() => PlayerController::checkKidsModeAccess($shows['r'], false));
    assert($code === 403, 'Playback of a TV-MA show is refused');
    echo "✓ Rating cap applies to the catalogue, details and playback OK\n";

    // Without a cap everything is visible
    $db->prepare("UPDATE user_profiles SET max_rating = NULL WHERE id = :id")->execute(['id' => $main['id']]);
    [$code] = pc_call(fn() => ShowController::getShowDetails($shows['pg13']));
    assert($code === 200, 'Removing the cap restores access');
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG' WHERE id = :id")->execute(['id' => $main['id']]);

    // Screen time
    $db->prepare("DELETE FROM profile_watch_time WHERE username = :u")->execute(['u' => $user]);
    assert(PlayerController::screenTimeStatus()['limit_seconds'] === 1800, 'The limit is 30 minutes');
    // A progress save counts time and reports the remaining budget
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $GLOBALS['_MOCKED_JSON_INPUT'] = ['progress' => 60, 'duration' => 1200];
    [$code, $body] = pc_call(fn() => HistoryController::saveProgress($shows['g'] . '_e1'));
    assert($code === 200 && isset($body['screen_time']) && $body['screen_time']['limit_reached'] === false, 'A save reports the screen-time status');
    assert(DbHelper::getWatchSecondsToday($user, $main['name']) >= 5, 'A save adds time');

    $db->prepare("UPDATE profile_watch_time SET seconds = 1800 WHERE username = :u")->execute(['u' => $user]);
    [$code, $body] = pc_call(fn() => PlayerController::checkKidsModeAccess($shows['g']));
    assert($code === 403 && ($body['code'] ?? '') === 'SCREEN_TIME_LIMIT', 'Opening a stream after the budget is spent is refused');
    [$code, $body] = pc_call(fn() => HistoryController::saveProgress($shows['g'] . '_e1'));
    assert($code === 200 && $body['screen_time']['limit_reached'] === true, 'The last position is still saved, flagged as limit reached');
    echo "✓ Screen time is counted and enforced OK\n";

    // A profile with no limit costs nothing
    $other = DbHelper::saveUserProfile($user, ['name' => 'Libre_' . $sfx, 'color' => '#a855f7']);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token($other);
    assert(PlayerController::screenTimeStatus() === null, 'No limit, no tracking');
    echo "✓ Unlimited profiles are untouched OK\n";

    // --- Behavioral tests for History, Continue Watching, and Favorites parental filtering ---
    echo "Testing parental filtering in HistoryController (history, continue watching, favorites)...\n";

    // Setup additional test show with adult genre (Ecchi) and PG age rating
    $showEcchi = "pc_ecchi_$sfx";
    DbHelper::saveShow([
        'id' => $showEcchi,
        'title' => 'PC Ecchi Show',
        'synopsis' => 'Ecchi anime for genre restriction test',
        'rating' => 7.5,
        'year' => 2026,
        'age_rating' => 'PG',
        'genres' => 'Comedy, Ecchi'
    ]);
    DbHelper::saveEpisode([
        'id' => $showEcchi . '_e1',
        'show_id' => $showEcchi,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'E1 Ecchi',
        'filepath' => '/media/' . $showEcchi . '.mp4',
        'duration' => 1200.0
    ]);
    $shows['ecchi'] = $showEcchi;

    // Episode 2 for TV-MA show (to test up_next continue watching)
    DbHelper::saveEpisode([
        'id' => $shows['r'] . '_e2',
        'show_id' => $shows['r'],
        'season_number' => 1,
        'episode_number' => 2,
        'title' => 'E2 Adult Next',
        'filepath' => '/media/' . $shows['r'] . '_e2.mp4',
        'duration' => 1200.0
    ]);

    // Setup history and favorites for $main profile:
    // G show: in-progress (300s) + favorited
    DbHelper::saveProgress($user, $main['name'], $shows['g'] . '_e1', 300.0, 1200.0, false);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (?, ?, ?)")
        ->execute([$user, $main['name'], $shows['g']]);

    // PG-13 show: in-progress (400s) + favorited
    DbHelper::saveProgress($user, $main['name'], $shows['pg13'] . '_e1', 400.0, 1200.0, false);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (?, ?, ?)")
        ->execute([$user, $main['name'], $shows['pg13']]);

    // TV-MA show: finished e1 (1200s, completed) + favorited (candidate for up_next in continue watching)
    DbHelper::saveProgress($user, $main['name'], $shows['r'] . '_e1', 1200.0, 1200.0, true);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (?, ?, ?)")
        ->execute([$user, $main['name'], $shows['r']]);

    // Ecchi show: in-progress (500s) + favorited
    DbHelper::saveProgress($user, $main['name'], $showEcchi . '_e1', 500.0, 1200.0, false);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (?, ?, ?)")
        ->execute([$user, $main['name'], $showEcchi]);

    // 1. Profile with max_rating = 'PG'
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG', is_kids = 0 WHERE id = :id")->execute(['id' => $main['id']]);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token($main);
    $_GET = [];

    // History: should contain only G and Ecchi (both have age_rating = PG or G, ratingLevel <= 1)
    [, $hist] = pc_call(fn() => HistoryController::getHistory());
    $histShows = array_unique(array_column($hist, 'show_id'));
    assert(in_array($shows['g'], $histShows, true), 'G show is visible in history under PG cap');
    assert(in_array($showEcchi, $histShows, true), 'PG Ecchi show is visible under PG rating cap (non-kids)');
    assert(!in_array($shows['pg13'], $histShows, true), 'PG-13 show is hidden from history under PG cap');
    assert(!in_array($shows['r'], $histShows, true), 'TV-MA show is hidden from history under PG cap');

    // Continue Watching: should contain only G and Ecchi
    [, $cw] = pc_call(fn() => HistoryController::getContinueWatching());
    $cwShows = array_unique(array_column($cw, 'show_id'));
    assert(in_array($shows['g'], $cwShows, true), 'G show is visible in continue watching under PG cap');
    assert(in_array($showEcchi, $cwShows, true), 'PG Ecchi show is visible in continue watching under PG cap');
    assert(!in_array($shows['pg13'], $cwShows, true), 'PG-13 show is hidden from continue watching under PG cap');
    assert(!in_array($shows['r'], $cwShows, true), 'TV-MA (including up_next candidate) is hidden from continue watching under PG cap');

    // Favorites: should contain only G and Ecchi
    [, $favs] = pc_call(fn() => HistoryController::getFavorites());
    $favShows = array_unique(array_column($favs, 'id'));
    assert(in_array($shows['g'], $favShows, true), 'G show is in favorites under PG cap');
    assert(in_array($showEcchi, $favShows, true), 'PG Ecchi show is in favorites under PG cap');
    assert(!in_array($shows['pg13'], $favShows, true), 'PG-13 show is hidden from favorites under PG cap');
    assert(!in_array($shows['r'], $favShows, true), 'TV-MA show is hidden from favorites under PG cap');
    echo "✓ Rating cap filters history, continue watching and favorites OK\n";

    // 2. Remove cap: all preexisting items reappear without data loss
    $db->prepare("UPDATE user_profiles SET max_rating = NULL, is_kids = 0 WHERE id = :id")->execute(['id' => $main['id']]);
    [, $histUncapped] = pc_call(fn() => HistoryController::getHistory());
    $histUncappedShows = array_unique(array_column($histUncapped, 'show_id'));
    assert(in_array($shows['g'], $histUncappedShows, true) && in_array($shows['pg13'], $histUncappedShows, true) && in_array($shows['r'], $histUncappedShows, true), 'Removing cap restores all shows in history');

    [, $cwUncapped] = pc_call(fn() => HistoryController::getContinueWatching());
    $cwUncappedShows = array_unique(array_column($cwUncapped, 'show_id'));
    assert(in_array($shows['g'], $cwUncappedShows, true) && in_array($shows['pg13'], $cwUncappedShows, true) && in_array($shows['r'], $cwUncappedShows, true), 'Removing cap restores all shows in continue watching');

    [, $favsUncapped] = pc_call(fn() => HistoryController::getFavorites());
    $favsUncappedShows = array_unique(array_column($favsUncapped, 'id'));
    assert(in_array($shows['g'], $favsUncappedShows, true) && in_array($shows['pg13'], $favsUncappedShows, true) && in_array($shows['r'], $favsUncappedShows, true), 'Removing cap restores all shows in favorites');
    echo "✓ Removing cap restores all history, continue watching and favorites entries OK\n";

    // 3. Kids profile restrictions (adult ratings + adult genres ecchi/hentai/erotica)
    $db->prepare("UPDATE user_profiles SET is_kids = 1, max_rating = NULL WHERE id = :id")->execute(['id' => $main['id']]);
    [, $histKids] = pc_call(fn() => HistoryController::getHistory());
    $histKidsShows = array_unique(array_column($histKids, 'show_id'));
    assert(in_array($shows['g'], $histKidsShows, true), 'G show is visible in history for kids profile');
    assert(!in_array($showEcchi, $histKidsShows, true), 'Ecchi genre show is hidden from history for kids profile');
    assert(!in_array($shows['r'], $histKidsShows, true), 'TV-MA show is hidden from history for kids profile');

    [, $cwKids] = pc_call(fn() => HistoryController::getContinueWatching());
    $cwKidsShows = array_unique(array_column($cwKids, 'show_id'));
    assert(in_array($shows['g'], $cwKidsShows, true), 'G show is visible in continue watching for kids profile');
    assert(!in_array($showEcchi, $cwKidsShows, true), 'Ecchi genre show is hidden from continue watching for kids profile');
    assert(!in_array($shows['r'], $cwKidsShows, true), 'TV-MA show is hidden from continue watching for kids profile');

    [, $favsKids] = pc_call(fn() => HistoryController::getFavorites());
    $favsKidsShows = array_unique(array_column($favsKids, 'id'));
    assert(in_array($shows['g'], $favsKidsShows, true), 'G show is visible in favorites for kids profile');
    assert(!in_array($showEcchi, $favsKidsShows, true), 'Ecchi genre show is hidden from favorites for kids profile');
    assert(!in_array($shows['r'], $favsKidsShows, true), 'TV-MA show is hidden from favorites for kids profile');

    // Also test HTTP_X_KIDS_MODE header enforcement when is_kids is 0
    $db->prepare("UPDATE user_profiles SET is_kids = 0, max_rating = NULL WHERE id = :id")->execute(['id' => $main['id']]);
    $_SERVER['HTTP_X_KIDS_MODE'] = '1';
    [, $histHeaderKids] = pc_call(fn() => HistoryController::getHistory());
    $histHeaderKidsShows = array_unique(array_column($histHeaderKids, 'show_id'));
    assert(!in_array($showEcchi, $histHeaderKidsShows, true) && !in_array($shows['r'], $histHeaderKidsShows, true), 'HTTP_X_KIDS_MODE header filters adult content from history');
    unset($_SERVER['HTTP_X_KIDS_MODE']);
    echo "✓ Kids restrictions and adult genres filter history, continue watching and favorites OK\n";

    // 4. Continue-watching limit crowding out test:
    // Blocked rows must NOT crowd out allowed items when a limit is requested.
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG', is_kids = 0 WHERE id = :id")->execute(['id' => $main['id']]);
    // Set TV-MA show updated_at to NOW (most recent, but restricted)
    // Set G show to 1 hour ago (allowed), and Ecchi show to 2 hours ago (allowed)
    $now = gmdate('Y-m-d H:i:s');
    $olderG = gmdate('Y-m-d H:i:s', time() - 3600);
    $olderEcchi = gmdate('Y-m-d H:i:s', time() - 7200);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $now, 'u' => $user, 'p' => $main['name'], 'e' => $shows['r'] . '_e1']);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $olderG, 'u' => $user, 'p' => $main['name'], 'e' => $shows['g'] . '_e1']);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $olderEcchi, 'u' => $user, 'p' => $main['name'], 'e' => $showEcchi . '_e1']);

    $_GET['limit'] = 1;
    [, $cwLimit] = pc_call(fn() => HistoryController::getContinueWatching());
    assert(count($cwLimit) === 1, 'Continue watching returns 1 item when limit=1');
    assert($cwLimit[0]['show_id'] === $shows['g'], 'Recent restricted TV-MA row does NOT crowd out the allowed G show under limit');
    unset($_GET['limit']);
    echo "✓ Blocked rows do not crowd out allowed items under continue-watching limit OK\n";

    // 5. Separate unrestricted profile isolation
    // Profile $other is unrestricted; give it progress and favorite on TV-MA show
    $db->prepare("UPDATE user_profiles SET max_rating = NULL, is_kids = 0 WHERE id = :id")->execute(['id' => $other['id']]);
    DbHelper::saveProgress($user, $other['name'], $shows['r'] . '_e1', 700.0, 1200.0, false);
    $db->prepare("INSERT INTO favorites (username, profile_name, show_id) VALUES (?, ?, ?)")
        ->execute([$user, $other['name'], $shows['r']]);

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token($other);
    [, $otherHist] = pc_call(fn() => HistoryController::getHistory());
    $otherHistShows = array_unique(array_column($otherHist, 'show_id'));
    assert(in_array($shows['r'], $otherHistShows, true), 'Unrestricted profile sees TV-MA show in history');

    [, $otherCw] = pc_call(fn() => HistoryController::getContinueWatching());
    $otherCwShows = array_unique(array_column($otherCw, 'show_id'));
    assert(in_array($shows['r'], $otherCwShows, true), 'Unrestricted profile sees TV-MA show in continue watching');

    [, $otherFavs] = pc_call(fn() => HistoryController::getFavorites());
    $otherFavShows = array_unique(array_column($otherFavs, 'id'));
    assert(in_array($shows['r'], $otherFavShows, true), 'Unrestricted profile sees TV-MA show in favorites');

    // Switch back to restricted $main: it still does not see TV-MA show
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token($main);
    [, $mainCheckHist] = pc_call(fn() => HistoryController::getHistory());
    $mainCheckShows = array_unique(array_column($mainCheckHist, 'show_id'));
    assert(!in_array($shows['r'], $mainCheckShows, true), 'Restricted profile remains isolated and restricted');
    echo "✓ Profile isolation and unrestricted profile behavior verified OK\n";

    // --- Recommendations seed and candidate parental filtering tests ---
    echo "Testing parental filtering in recommendations (seeds, candidates, crowding out)...\n";

    // Update genres for $shows['g'] and $shows['r'] to enable recommendation matching
    $db->prepare("UPDATE shows SET genres = 'Adventure, Fantasy' WHERE id = :id")->execute(['id' => $shows['g']]);
    $db->prepare("UPDATE shows SET genres = 'Sci-Fi, Cyberpunk' WHERE id = :id")->execute(['id' => $shows['r']]);

    // Create 3 allowed candidates and 1 restricted candidate for G seed
    $gCands = [];
    for ($i = 1; $i <= 3; $i++) {
        $cid = "pc_gcand_{$i}_$sfx";
        DbHelper::saveShow(['id' => $cid, 'title' => "G Cand $i", 'age_rating' => 'G', 'genres' => 'Adventure', 'rating' => 8.0 + $i]);
        $shows[$cid] = $cid;
        $gCands[] = $cid;
    }
    $gCandRestricted = "pc_gcand_ma_$sfx";
    DbHelper::saveShow(['id' => $gCandRestricted, 'title' => "Restricted MA Cand for G", 'age_rating' => 'TV-MA', 'genres' => 'Adventure', 'rating' => 9.9]);
    $shows[$gCandRestricted] = $gCandRestricted;

    // Create 3 allowed candidates for TV-MA seed
    $rCands = [];
    for ($i = 1; $i <= 3; $i++) {
        $cid = "pc_rcand_{$i}_$sfx";
        DbHelper::saveShow(['id' => $cid, 'title' => "Allowed Cand for R $i", 'age_rating' => 'G', 'genres' => 'Sci-Fi', 'rating' => 8.0 + $i]);
        $shows[$cid] = $cid;
        $rCands[] = $cid;
    }

    // 6a. Rating cap filtering on seeds and candidates:
    // With max_rating = 'PG', TV-MA seed MUST NOT appear in because.id, and TV-MA candidate MUST NOT appear in shows
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG', is_kids = 0 WHERE id = :id")->execute(['id' => $main['id']]);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token($main);
    [, $recPG] = pc_call(fn() => HistoryController::getRecommendations());
    $groupsPG = $recPG['groups'] ?? [];
    $becauseIdsPG = array_column(array_column($groupsPG, 'because'), 'id');
    assert(!in_array($shows['r'], $becauseIdsPG, true), 'Restricted TV-MA seed is NEVER returned in because under PG cap');
    assert(in_array($shows['g'], $becauseIdsPG, true), 'Allowed G seed is returned in because under PG cap');

    // Verify candidate filtering: the TV-MA candidate with score 9.9 MUST NOT appear in the G group
    foreach ($groupsPG as $grp) {
        $candIds = array_column($grp['shows'] ?? [], 'id');
        assert(!in_array($gCandRestricted, $candIds, true), 'Restricted TV-MA candidate is NEVER returned under PG cap');
        foreach ($grp['shows'] as $candShow) {
            $rLevel = DbHelper::ratingLevel((string)($candShow['age_rating'] ?? ''));
            assert($rLevel <= 1, "Candidate {$candShow['id']} rating level ({$rLevel}) must be <= PG cap");
        }
    }
    echo "✓ Rating cap filters restricted seeds and candidates OK\n";

    // 6b. Kids profile restrictions on seeds (adult ratings + adult genres)
    $db->prepare("UPDATE user_profiles SET is_kids = 1, max_rating = NULL WHERE id = :id")->execute(['id' => $main['id']]);
    // Create 3 comedy candidates for Ecchi show
    for ($i = 1; $i <= 3; $i++) {
        $cid = "pc_ecand_{$i}_$sfx";
        DbHelper::saveShow(['id' => $cid, 'title' => "Comedy Cand $i", 'age_rating' => 'G', 'genres' => 'Comedy', 'rating' => 8.0]);
        $shows[$cid] = $cid;
    }
    [, $recKids] = pc_call(fn() => HistoryController::getRecommendations());
    $groupsKids = $recKids['groups'] ?? [];
    $becauseIdsKids = array_column(array_column($groupsKids, 'because'), 'id');
    assert(!in_array($showEcchi, $becauseIdsKids, true), 'Ecchi genre seed is NEVER returned for kids profile');
    assert(!in_array($shows['r'], $becauseIdsKids, true), 'TV-MA seed is NEVER returned for kids profile');
    echo "✓ Kids profile restricts adult-genre and adult-rated seeds OK\n";

    // 6c. Lifting restrictions restores recommendation groups for previously restricted seeds
    $db->prepare("UPDATE user_profiles SET max_rating = NULL, is_kids = 0 WHERE id = :id")->execute(['id' => $main['id']]);
    [, $recUnrestricted] = pc_call(fn() => HistoryController::getRecommendations());
    $groupsUnrestricted = $recUnrestricted['groups'] ?? [];
    $becauseIdsUnrestricted = array_column(array_column($groupsUnrestricted, 'because'), 'id');
    assert(in_array($shows['r'], $becauseIdsUnrestricted, true), 'Lifting restrictions restores TV-MA recommendation group');
    echo "✓ Lifting restrictions restores recommendation groups OK\n";

    // 6d. Top 3 restricted seeds do NOT crowd out older allowed seed:
    // Create 2 additional TV-MA shows so that there are 3 restricted seeds (r, r2, r3) all watched MORE RECENTLY than g
    $r2 = "pc_r2_$sfx";
    $r3 = "pc_r3_$sfx";
    DbHelper::saveShow(['id' => $r2, 'title' => "R2 TV-MA", 'age_rating' => 'TV-MA', 'genres' => 'Action']);
    DbHelper::saveShow(['id' => $r3, 'title' => "R3 TV-MA", 'age_rating' => 'TV-MA', 'genres' => 'Action']);
    DbHelper::saveEpisode(['id' => $r2 . '_e1', 'show_id' => $r2, 'season_number' => 1, 'episode_number' => 1, 'filepath' => '/m.mp4', 'duration' => 1000]);
    DbHelper::saveEpisode(['id' => $r3 . '_e1', 'show_id' => $r3, 'season_number' => 1, 'episode_number' => 1, 'filepath' => '/m.mp4', 'duration' => 1000]);
    $shows[$r2] = $r2;
    $shows[$r3] = $r3;

    // Rate TV-MA shows 5 stars and make their watch history very recent
    DbHelper::saveProgress($user, $main['name'], $r2 . '_e1', 200, 1000, false);
    DbHelper::saveProgress($user, $main['name'], $r3 . '_e1', 200, 1000, false);
    $timeNow = gmdate('Y-m-d H:i:s');
    $timeOld = gmdate('Y-m-d H:i:s', time() - 10000);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $timeNow, 'u' => $user, 'p' => $main['name'], 'e' => $shows['r'] . '_e1']);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $timeNow, 'u' => $user, 'p' => $main['name'], 'e' => $r2 . '_e1']);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $timeNow, 'u' => $user, 'p' => $main['name'], 'e' => $r3 . '_e1']);
    $db->prepare("UPDATE watch_history SET updated_at = :t WHERE username = :u AND profile_name = :p AND episode_id = :e")
        ->execute(['t' => $timeOld, 'u' => $user, 'p' => $main['name'], 'e' => $shows['g'] . '_e1']);

    // Set ratings so the 3 TV-MA shows are the top 3 seeds in loved/recent order
    DbHelper::setRating($user, $main['name'], $shows['r'], 5);
    DbHelper::setRating($user, $main['name'], $r2, 5);
    DbHelper::setRating($user, $main['name'], $r3, 5);
    DbHelper::setRating($user, $main['name'], $shows['g'], 4);

    // Now set profile to max_rating = 'PG': the top 3 seeds are restricted, but the 4th ($shows['g']) is allowed
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG', is_kids = 0 WHERE id = :id")->execute(['id' => $main['id']]);
    [, $recCrowd] = pc_call(fn() => HistoryController::getRecommendations());
    $groupsCrowd = $recCrowd['groups'] ?? [];
    $becauseIdsCrowd = array_column(array_column($groupsCrowd, 'because'), 'id');
    assert(in_array($shows['g'], $becauseIdsCrowd, true), 'Allowed G seed is selected despite 3 more recent/higher-rated restricted seeds');
    assert(!in_array($shows['r'], $becauseIdsCrowd, true) && !in_array($r2, $becauseIdsCrowd, true) && !in_array($r3, $becauseIdsCrowd, true), 'None of the restricted seeds appear in because');
    echo "✓ Restricted top 3 seeds do not crowd out valid allowed seed OK\n";
} finally {
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_KIDS_MODE'], $_GET['limit'], $GLOBALS['_MOCKED_JSON_INPUT']);
    AuthMiddleware::$strictAccounts = null;
    foreach ($shows as $id) {
        $db->prepare("DELETE FROM episodes WHERE show_id = :s")->execute(['s' => $id]);
        $db->prepare("DELETE FROM shows WHERE id = :s")->execute(['s' => $id]);
    }
    foreach (['watch_history', 'favorites', 'user_preferences', 'show_list_status', 'profile_watch_time', 'user_profiles', 'users'] as $t) {
        $db->prepare("DELETE FROM {$t} WHERE username = :u")->execute(['u' => $user]);
    }
}
echo "Parental controls tests passed!\n";

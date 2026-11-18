<?php
define('TESTING_MODE', true);
require_once dirname(__DIR__) . '/php_backend/config.php';
require_once dirname(__DIR__) . '/php_backend/db.php';
require_once dirname(__DIR__) . '/php_backend/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/tests/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a test database');

echo "Running Comments Parental Controls HTTP Tests...\n";

$db = Database::getConnection();
$sfx = bin2hex(random_bytes(4));

$userA = 'cpc_usr_a_' . $sfx;
$userB = 'cpc_usr_b_' . $sfx;

$showTVMA = 'cpc_tvma_' . $sfx;
$showG = 'cpc_g_' . $sfx;
$showEcchi = 'cpc_ecchi_' . $sfx;

$server = null;

try {
    // 1. Fixture setup
    DbHelper::registerUser($userA, 'test_password_a_' . $sfx);
    DbHelper::registerUser($userB, 'test_password_b_' . $sfx);

    // Profiles for Account A
    $profLimited = DbHelper::saveUserProfile($userA, ['name' => 'Limited_' . $sfx, 'max_rating' => 'PG']);
    $profKids = DbHelper::saveUserProfile($userA, ['name' => 'Kids_' . $sfx, 'is_kids' => 1]);
    $profAdult = DbHelper::saveUserProfile($userA, ['name' => 'Adult_' . $sfx]);
    $profFlex = DbHelper::saveUserProfile($userA, ['name' => 'Flex_' . $sfx]);

    // Profile for Account B (Isolation)
    $profB = DbHelper::saveUserProfile($userB, ['name' => 'MainB_' . $sfx]);

    // Shows
    DbHelper::saveShow([
        'id' => $showTVMA,
        'title' => 'TV-MA Title ' . $sfx,
        'folder_name' => 'folder_tvma_' . $sfx,
        'age_rating' => 'TV-MA',
        'rating' => 8.5,
        'year' => 2026,
    ]);
    DbHelper::saveShow([
        'id' => $showG,
        'title' => 'G Title ' . $sfx,
        'folder_name' => 'folder_g_' . $sfx,
        'age_rating' => 'G',
        'rating' => 8.0,
        'year' => 2026,
    ]);
    DbHelper::saveShow([
        'id' => $showEcchi,
        'title' => 'Ecchi Title ' . $sfx,
        'folder_name' => 'folder_ecchi_' . $sfx,
        'age_rating' => 'PG',
        'genres' => 'Comedy, Ecchi',
        'rating' => 7.5,
        'year' => 2026,
    ]);

    // Seed fixture comments
    DbHelper::addComment($showTVMA, $userA, $profAdult['name'], 'tvma fixture comment', '');
    DbHelper::addComment($showG, $userA, $profAdult['name'], 'g fixture comment', '');
    DbHelper::addComment($showEcchi, $userA, $profAdult['name'], 'ecchi fixture comment', '');

    // Mint tokens
    $makeToken = function (string $u, array $p): string {
        return AuthMiddleware::createToken([
            'username' => $u,
            'role' => 'user',
            'profile_id' => $p['id'],
            'profile_name' => $p['name'],
            'exp' => time() + 1200,
        ]);
    };

    $tokenLimited = $makeToken($userA, $profLimited);
    $tokenKids = $makeToken($userA, $profKids);
    $tokenAdult = $makeToken($userA, $profAdult);
    $tokenFlex = $makeToken($userA, $profFlex);
    $tokenB = $makeToken($userB, $profB);

    // 2. Start HTTP server
    $db->prepare("DELETE FROM rate_limits WHERE k = :k")->execute(['k' => md5('comment_127.0.0.1')]);
    [$server, $port] = kura_start_server(['RATE_LIMIT_MULTIPLIER' => '100']);

    // 3. Unrestricted access
    [$stAdultRead, , $bodyAdultRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenAdult);
    assert($stAdultRead === 200, 'Adult profile can read TV-MA comments');
    assert(str_contains(json_encode($bodyAdultRead), 'tvma fixture comment'), 'Adult read contains TV-MA comment');

    [$stAdultWrite, , $bodyAdultWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'adult comment test'], $tokenAdult);
    assert($stAdultWrite === 200 && !empty($bodyAdultWrite['success']), 'Adult profile can post comment on TV-MA show');

    // Guest read access (open by default) vs write refusal (guest cannot post)
    [$stGuestRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA);
    assert($stGuestRead === 200, 'Guest can read unrestricted comments by default');
    [$stGuestWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'guest post attempt']);
    assert($stGuestWrite === 401, 'Guest cannot post comments (401)');
    echo "✓ Unrestricted access verified OK\n";

    // 4. Restricted GET/POST 403 with no inserted row
    $countBefore = (int)$db->query("SELECT COUNT(*) FROM comments WHERE show_id = " . $db->quote($showTVMA))->fetchColumn();

    [$stLimRead, , $bodyLimRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenLimited);
    assert($stLimRead === 403, 'Capped profile cannot read TV-MA comments (403)');
    assert(!str_contains(json_encode($bodyLimRead), 'tvma fixture comment'), 'Capped profile receives no restricted comment text');

    [$stLimWrite, , $bodyLimWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'blocked post attempt'], $tokenLimited);
    assert($stLimWrite === 403, 'Capped profile cannot post comment on TV-MA show (403)');
    assert(empty($bodyLimWrite['success']), 'Write response does not indicate success');

    $countAfter = (int)$db->query("SELECT COUNT(*) FROM comments WHERE show_id = " . $db->quote($showTVMA))->fetchColumn();
    assert($countBefore === $countAfter, 'No row inserted into comments table on 403');
    echo "✓ Restricted GET/POST 403 and zero insertion verified OK\n";

    // 5. Preserving allowed comments and alias handling
    // 5a. Allowed comments work for capped profile on permitted show
    [$stLimGRead, , $bodyLimGRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showG, null, $tokenLimited);
    assert($stLimGRead === 200, 'Capped profile can read G show comments');
    assert(str_contains(json_encode($bodyLimGRead), 'g fixture comment'), 'Permitted comments returned');

    [$stLimGWrite, , $bodyLimGWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showG, 'content' => 'permitted comment on G show'], $tokenLimited);
    assert($stLimGWrite === 200 && !empty($bodyLimGWrite['success']), 'Capped profile can post on permitted show');

    // 5b. Aliases: Title / Folder-like alias cannot bypass restriction on TV-MA show
    $tvmaTitle = 'TV-MA Title ' . $sfx;
    $tvmaFolderAlias = 'TV_MA_Title_' . $sfx; // folder-style alias with underscores
    [$stAliasTitleRead] = kura_http($port, 'GET', '/api/comments?show_id=' . urlencode($tvmaTitle), null, $tokenLimited);
    assert($stAliasTitleRead === 403, 'Title alias does not bypass comment read restriction (403)');

    [$stAliasFolderRead] = kura_http($port, 'GET', '/api/comments?show_id=' . urlencode($tvmaFolderAlias), null, $tokenLimited);
    assert($stAliasFolderRead === 403, 'Folder alias does not bypass comment read restriction (403)');

    [$stAliasTitleWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $tvmaTitle, 'content' => 'alias write attempt'], $tokenLimited);
    assert($stAliasTitleWrite === 403, 'Title alias does not bypass comment write restriction (403)');

    [$stAliasFolderWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $tvmaFolderAlias, 'content' => 'alias folder write attempt'], $tokenLimited);
    assert($stAliasFolderWrite === 403, 'Folder alias does not bypass comment write restriction (403)');

    // 5c. Aliases: Allowed show accessed via alias correctly resolves to show comments
    $gTitle = 'G Title ' . $sfx;
    $gFolderAlias = 'G_Title_' . $sfx;
    [$stGAliasRead, , $bodyGAliasRead] = kura_http($port, 'GET', '/api/comments?show_id=' . urlencode($gTitle), null, $tokenLimited);
    assert($stGAliasRead === 200, 'Permitted show comments accessible via title alias');
    assert(str_contains(json_encode($bodyGAliasRead), 'g fixture comment'), 'Comments loaded via title alias');

    [$stGFolderRead, , $bodyGFolderRead] = kura_http($port, 'GET', '/api/comments?show_id=' . urlencode($gFolderAlias), null, $tokenLimited);
    assert($stGFolderRead === 200, 'Permitted show comments accessible via folder alias');
    assert(str_contains(json_encode($bodyGFolderRead), 'g fixture comment'), 'Comments loaded via folder alias');

    [$stGAliasWrite, , $bodyGAliasWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $gFolderAlias, 'content' => 'alias comment post'], $tokenLimited);
    assert($stGAliasWrite === 200 && !empty($bodyGAliasWrite['success']), 'Comment post via title alias succeeds');
    assert(($bodyGAliasWrite['comment']['show_id'] ?? '') === $showG, 'Comment saved under canonical show ID');
    echo "✓ Allowed comments and alias resolution verified OK\n";

    // 6. Bypass prevention via X-Kids-Mode header
    // A kids profile cannot bypass restriction by sending X-Kids-Mode: 0
    [$stKidsBypassRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenKids, "X-Kids-Mode: 0\r\n");
    assert($stKidsBypassRead === 403, 'X-Kids-Mode: 0 header cannot bypass kids profile restriction (403)');

    [$stKidsBypassWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'bypass attempt'], $tokenKids, "X-Kids-Mode: 0\r\n");
    assert($stKidsBypassWrite === 403, 'X-Kids-Mode: 0 header cannot bypass kids profile write restriction (403)');

    // A guest with X-Kids-Mode: 1 is restricted on TV-MA comments but allowed on G show
    [$stGuestKidsTVMA] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, null, "X-Kids-Mode: 1\r\n");
    assert($stGuestKidsTVMA === 403, 'Guest with X-Kids-Mode: 1 is blocked on TV-MA show (403)');

    [$stGuestKidsG] = kura_http($port, 'GET', '/api/comments?show_id=' . $showG, null, null, "X-Kids-Mode: 1\r\n");
    assert($stGuestKidsG === 200, 'Guest with X-Kids-Mode: 1 can read G show comments (200)');
    echo "✓ X-Kids-Mode header bypass prevention verified OK\n";

    // 7. Kids maturity and genre rules (Ecchi genre restricted for Kids profile even with PG rating)
    [$stKidsEcchiRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showEcchi, null, $tokenKids);
    assert($stKidsEcchiRead === 403, 'Kids profile restricted from Ecchi genre show comments (403)');

    $countEcchiBefore = (int)$db->query("SELECT COUNT(*) FROM comments WHERE show_id = " . $db->quote($showEcchi))->fetchColumn();
    [$stKidsEcchiWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showEcchi, 'content' => 'kids ecchi comment attempt'], $tokenKids);
    assert($stKidsEcchiWrite === 403, 'Kids profile cannot post comment on Ecchi genre show (403)');
    $countEcchiAfter = (int)$db->query("SELECT COUNT(*) FROM comments WHERE show_id = " . $db->quote($showEcchi))->fetchColumn();
    assert($countEcchiBefore === $countEcchiAfter, 'No row inserted for kids genre restriction');

    // Adult profile can read/write on Ecchi show
    [$stAdultEcchiRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showEcchi, null, $tokenAdult);
    assert($stAdultEcchiRead === 200, 'Adult profile can read Ecchi show comments');
    [$stAdultEcchiWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showEcchi, 'content' => 'adult ecchi comment'], $tokenAdult);
    assert($stAdultEcchiWrite === 200, 'Adult profile can post on Ecchi show');
    echo "✓ Kids maturity and genre restrictions verified OK\n";

    // 8. Changed rating caps / No stale JWT policy
    // Initially profFlex has no cap in DB -> TV-MA accessible
    [$stFlexInitRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenFlex);
    assert($stFlexInitRead === 200, 'Flex profile with no cap can read TV-MA comments');

    // Parent updates profile cap to PG in DB
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG' WHERE id = :id")->execute(['id' => $profFlex['id']]);

    // Using the EXISTING tokenFlex (which was issued when profile had no cap):
    [$stFlexCappedRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenFlex);
    assert($stFlexCappedRead === 403, 'Session reflects newly set rating cap immediately without stale JWT bypass (403)');

    [$stFlexCappedWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'stale token post'], $tokenFlex);
    assert($stFlexCappedWrite === 403, 'Write reflects newly set rating cap immediately (403)');

    // Parent removes cap in DB
    $db->prepare("UPDATE user_profiles SET max_rating = NULL WHERE id = :id")->execute(['id' => $profFlex['id']]);

    // Same tokenFlex immediately regains access
    [$stFlexRestoredRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenFlex);
    assert($stFlexRestoredRead === 200, 'Removing rating cap immediately restores access');

    [$stFlexRestoredWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'restored post'], $tokenFlex);
    assert($stFlexRestoredWrite === 200, 'Removing rating cap immediately restores post access');
    echo "✓ Dynamic rating cap changes and stale token prevention verified OK\n";

    // 9. Profile and Account isolation
    // User A (Limited profile) is blocked on TV-MA show (403)
    // User B (Unrestricted profile) is allowed on TV-MA show (200)
    [$stUserBRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $showTVMA, null, $tokenB);
    assert($stUserBRead === 200, 'Account B with unrestricted profile can read TV-MA comments');

    [$stUserBWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $showTVMA, 'content' => 'user B comment'], $tokenB);
    assert($stUserBWrite === 200, 'Account B with unrestricted profile can post on TV-MA show');
    echo "✓ Profile and account isolation verified OK\n";

    // 10. Sensible error behavior for unknown shows
    $unknownShow = 'unknown_show_' . $sfx;
    [$stUnknownRead] = kura_http($port, 'GET', '/api/comments?show_id=' . $unknownShow, null, $tokenAdult);
    assert($stUnknownRead === 404, 'Unknown show comments GET returns 404');

    [$stUnknownWrite] = kura_http($port, 'POST', '/api/comments', ['show_id' => $unknownShow, 'content' => 'unknown show comment'], $tokenAdult);
    assert($stUnknownWrite === 404, 'Unknown show comments POST returns 404');
    echo "✓ Unknown show error handling verified OK\n";

    echo "All comments parental controls tests passed successfully!\n";
} finally {
    if ($server !== null) {
        kura_stop_server($server);
    }
    // Cleanup own rows
    foreach ([$showTVMA, $showG, $showEcchi] as $sId) {
        $db->prepare("DELETE FROM comments WHERE show_id = :s")->execute(['s' => $sId]);
        DbHelper::deleteShow($sId);
    }
    $db->prepare("DELETE FROM comments WHERE username IN (:u1, :u2)")->execute(['u1' => $userA, 'u2' => $userB]);
    DbHelper::deleteUserAccount($userA);
    DbHelper::deleteUserAccount($userB);
}

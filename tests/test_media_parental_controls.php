<?php
define('TESTING_MODE', true);
require_once dirname(__DIR__) . '/php_backend/config.php';
require_once dirname(__DIR__) . '/php_backend/db.php';
require_once dirname(__DIR__) . '/php_backend/services/FfmpegScanner.php';
require_once dirname(__DIR__) . '/php_backend/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/tests/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a test database');

echo "Running Media & Auxiliary Endpoints Parental Controls HTTP Tests...\n";

$ffmpegPath = FfmpegScanner::getFfmpegPath();
if ($ffmpegPath === null) {
    echo "SKIPPED: ffmpeg binary is not available on this platform.\n";
    return;
}

$db = Database::getConnection();
$sfx = bin2hex(random_bytes(6));

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kura_media_policy_' . $sfx;
$libDir = $work . DIRECTORY_SEPARATOR . 'library';
$tmpDir = $work . DIRECTORY_SEPARATOR . 'tmp';
$cacheDir = $work . DIRECTORY_SEPARATOR . 'cache';

$userA = 'mpc_usr_a_' . $sfx;
$adminUser = 'mpc_admin_' . $sfx;

$showTvma = 'mpc_tvma_' . $sfx;
$showG = 'mpc_g_' . $sfx;
$showEcchi = 'mpc_ecchi_' . $sfx;

$epTvma = $showTvma . '_e1';
$epG = $showG . '_e1';
$epEcchi = $showEcchi . '_e1';

$roomId = 'KURA-PARTY-' . strtoupper($sfx);

$server = null;

try {
    // 1. Filesystem & self-contained MKV fixtures using FfmpegScanner::ffmpegBin()
    @mkdir($libDir, 0777, true);
    @mkdir($tmpDir, 0777, true);
    @mkdir($cacheDir, 0777, true);

    $fontName = 'KuraTestFont.ttf';
    $fontSignature = 'KURASTREAM_FONT_SIG_' . $sfx;
    $fontBytes = $fontSignature . '_' . str_repeat('ABCDEF0123456789', 128); // ~2KB fixture font payload
    $fontFile = $work . DIRECTORY_SEPARATOR . $fontName;
    file_put_contents($fontFile, $fontBytes);

    $ffmpegBin = FfmpegScanner::ffmpegBin();
    $makeMkvWithFont = function (string $outPath) use ($ffmpegBin, $fontFile): void {
        $cmd = sprintf(
            '%s -nostdin -y -v error -f lavfi -i color=size=32x32:duration=0.4:rate=5 -c:v libx264 -attach %s -metadata:s:t mimetype=application/x-truetype-font %s 2>&1',
            $ffmpegBin,
            escapeshellarg($fontFile),
            escapeshellarg($outPath)
        );
        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);
        assert($exitCode === 0 && is_file($outPath) && filesize($outPath) > 0, 'ffmpeg must build fixture: ' . implode("\n", $output));
    };

    $videoTvma = $libDir . DIRECTORY_SEPARATOR . 'tvma_ep.mkv';
    $videoG = $libDir . DIRECTORY_SEPARATOR . 'g_ep.mkv';
    $videoEcchi = $libDir . DIRECTORY_SEPARATOR . 'ecchi_ep.mkv';

    $makeMkvWithFont($videoTvma);
    $makeMkvWithFont($videoG);
    $makeMkvWithFont($videoEcchi);

    // 2. Database fixtures: Users, Profiles, Shows, Episodes
    DbHelper::registerUser($userA, 'pass_a_' . $sfx);
    DbHelper::registerUser($adminUser, 'pass_admin_' . $sfx, 'admin');

    $profLimited = DbHelper::saveUserProfile($userA, ['name' => 'Limited_' . $sfx, 'max_rating' => 'PG']);
    $profKids = DbHelper::saveUserProfile($userA, ['name' => 'Kids_' . $sfx, 'is_kids' => 1]);
    $profAdult = DbHelper::saveUserProfile($userA, ['name' => 'Adult_' . $sfx]);
    $profFlex = DbHelper::saveUserProfile($userA, ['name' => 'Flex_' . $sfx]);

    DbHelper::saveShow([
        'id' => $showTvma,
        'title' => 'TV-MA Title ' . $sfx,
        'age_rating' => 'TV-MA',
        'rating' => 8.5,
        'year' => 2026,
    ]);
    DbHelper::saveEpisode([
        'id' => $epTvma,
        'show_id' => $showTvma,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'TV-MA Ep',
        'filepath' => $videoTvma,
        'video_codec' => 'h264',
        'duration' => 120,
    ]);

    DbHelper::saveShow([
        'id' => $showG,
        'title' => 'G Title ' . $sfx,
        'age_rating' => 'G',
        'rating' => 7.0,
        'year' => 2026,
    ]);
    DbHelper::saveEpisode([
        'id' => $epG,
        'show_id' => $showG,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'G Ep',
        'filepath' => $videoG,
        'video_codec' => 'h264',
        'duration' => 120,
    ]);

    DbHelper::saveShow([
        'id' => $showEcchi,
        'title' => 'Ecchi Title ' . $sfx,
        'age_rating' => 'PG',
        'genres' => 'Comedy, Ecchi',
        'rating' => 7.5,
        'year' => 2026,
    ]);
    DbHelper::saveEpisode([
        'id' => $epEcchi,
        'show_id' => $showEcchi,
        'season_number' => 1,
        'episode_number' => 1,
        'title' => 'Ecchi Ep',
        'filepath' => $videoEcchi,
        'video_codec' => 'h264',
        'duration' => 120,
    ]);

    $makeToken = function (string $u, ?array $p = null, string $role = 'user'): string {
        $claims = [
            'username' => $u,
            'role' => $role,
            'exp' => time() + 1800,
        ];
        if ($p !== null) {
            $claims['profile_id'] = $p['id'];
            $claims['profile_name'] = $p['name'];
        }
        return AuthMiddleware::createToken($claims);
    };

    $tokenLimited = $makeToken($userA, $profLimited);
    $tokenKids = $makeToken($userA, $profKids);
    $tokenAdult = $makeToken($userA, $profAdult);
    $tokenFlex = $makeToken($userA, $profFlex);
    $tokenAdmin = $makeToken($adminUser, null, 'admin'); // unbound admin

    // 3. Start real HTTP test server
    [$server, $port] = kura_start_server([
        'MEDIA_LIBRARY_PATH' => $libDir,
        'TMPDIR' => $tmpDir,
        'SUBTITLE_CACHE_DIR' => $cacheDir,
        'RATE_LIMIT_MULTIPLIER' => '100',
    ]);

    // 4. Restricted Requests: PG-capped profile on TV-MA show -> 403 on all auxiliary media endpoints
    $fontsCacheBase = $cacheDir . DIRECTORY_SEPARATOR . 'fonts';
    $fontsBefore = is_dir($fontsCacheBase) ? glob($fontsCacheBase . '/*') : [];
    assert(empty($fontsBefore), 'Font cache must be empty prior to requests');

    [$stAvailLim] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability', null, $tokenLimited);
    assert($stAvailLim === 403, 'Capped profile cannot query stream availability for restricted show (403)');

    [$stFontsLim] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts', null, $tokenLimited);
    assert($stFontsLim === 403, 'Capped profile cannot list fonts for restricted show (403)');

    [$stFontStreamLim] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts/' . urlencode($fontName), null, $tokenLimited);
    assert($stFontStreamLim === 403, 'Capped profile cannot stream font binary for restricted show (403)');

    [$stVideoLim] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '?direct=1', null, $tokenLimited);
    assert($stVideoLim === 403, 'Capped profile cannot stream video for restricted show (403)');

    [$stDetailLim] = kura_http($port, 'GET', '/api/episodes/' . $epTvma, null, $tokenLimited);
    assert($stDetailLim === 403, 'Capped profile cannot get episode details for restricted show (403)');

    // Assert font extraction was NOT triggered for forbidden requests
    $fontsAfter = is_dir($fontsCacheBase) ? glob($fontsCacheBase . '/*') : [];
    assert(empty($fontsAfter), 'Forbidden font requests must NOT trigger font extraction into cache');
    echo "✓ Restricted requests blocked (403) and font extraction prevented OK\n";

    // 5. Permitted Requests: PG-capped profile on G show -> 200, fonts extracted and served
    [$stAvailG] = kura_http($port, 'GET', '/api/stream/' . $epG . '/availability', null, $tokenLimited);
    assert($stAvailG === 200, 'Permitted G episode stream availability returns 200');

    [$stFontsG, , $bodyFontsG] = kura_http($port, 'GET', '/api/episodes/' . $epG . '/fonts', null, $tokenLimited);
    assert($stFontsG === 200, 'Permitted G episode font list returns 200');
    assert(!empty($bodyFontsG['fonts'][0]['name']) && $bodyFontsG['fonts'][0]['name'] === $fontName, 'Font list contains expected embedded font');

    [$stFontBinG, , , $rawFontG] = kura_http($port, 'GET', '/api/episodes/' . $epG . '/fonts/' . urlencode($fontName), null, $tokenLimited);
    assert($stFontBinG === 200, 'Permitted font binary returns 200');
    assert(str_contains($rawFontG, $fontSignature), 'Permitted font binary payload matches fixture signature');

    // Adult profile on TV-MA show -> 200
    [$stAvailAdult] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability', null, $tokenAdult);
    assert($stAvailAdult === 200, 'Adult profile stream availability returns 200 on TV-MA episode');

    [$stFontsAdult, , $bodyFontsAdult] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts', null, $tokenAdult);
    assert($stFontsAdult === 200, 'Adult profile font list returns 200 on TV-MA episode');
    assert(!empty($bodyFontsAdult['fonts'][0]['name']) && $bodyFontsAdult['fonts'][0]['name'] === $fontName, 'Adult font list contains expected embedded font');

    [$stFontBinAdult, , , $rawFontAdult] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts/' . urlencode($fontName), null, $tokenAdult);
    assert($stFontBinAdult === 200, 'Adult font binary returns 200 on TV-MA episode');
    assert(str_contains($rawFontAdult, $fontSignature), 'Adult font binary matches fixture signature');
    echo "✓ Permitted requests succeed and fonts served OK\n";

    // 6. Kids Maturity & Genre Restrictions: Ecchi genre (rated PG) restricted for Kids profile
    [$stAvailKidsEcchi] = kura_http($port, 'GET', '/api/stream/' . $epEcchi . '/availability', null, $tokenKids);
    assert($stAvailKidsEcchi === 403, 'Kids profile blocked from Ecchi episode availability (403)');

    [$stFontsKidsEcchi] = kura_http($port, 'GET', '/api/episodes/' . $epEcchi . '/fonts', null, $tokenKids);
    assert($stFontsKidsEcchi === 403, 'Kids profile blocked from Ecchi episode fonts list (403)');

    [$stFontBinKidsEcchi] = kura_http($port, 'GET', '/api/episodes/' . $epEcchi . '/fonts/' . urlencode($fontName), null, $tokenKids);
    assert($stFontBinKidsEcchi === 403, 'Kids profile blocked from Ecchi episode font binary (403)');

    // Adult profile can access Ecchi episode
    [$stAvailAdultEcchi] = kura_http($port, 'GET', '/api/stream/' . $epEcchi . '/availability', null, $tokenAdult);
    assert($stAvailAdultEcchi === 200, 'Adult profile allowed on Ecchi episode availability');
    echo "✓ Kids maturity and adult-genre restrictions verified OK\n";

    // 7. Dynamic DB Cap Change / No Stale JWT Policy
    // Flex profile starts with no cap -> 200
    [$stFlexInitAvail] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability', null, $tokenFlex);
    assert($stFlexInitAvail === 200, 'Flex profile without cap accesses TV-MA availability');

    // Parent caps profile to PG in MariaDB
    $db->prepare("UPDATE user_profiles SET max_rating = 'PG' WHERE id = :id")->execute(['id' => $profFlex['id']]);

    // Same existing tokenFlex now blocked with 403
    [$stFlexCappedAvail] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability', null, $tokenFlex);
    assert($stFlexCappedAvail === 403, 'Dynamic rating cap update in DB immediately restricts availability (403)');

    [$stFlexCappedFonts] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts', null, $tokenFlex);
    assert($stFlexCappedFonts === 403, 'Dynamic rating cap update in DB immediately restricts fonts (403)');

    // Parent removes cap in MariaDB
    $db->prepare("UPDATE user_profiles SET max_rating = NULL WHERE id = :id")->execute(['id' => $profFlex['id']]);

    // Same tokenFlex immediately regains 200 access
    [$stFlexRestoredAvail] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability', null, $tokenFlex);
    assert($stFlexRestoredAvail === 200, 'Removing rating cap immediately restores availability');
    echo "✓ Dynamic DB rating cap change and stale token avoidance verified OK\n";

    // 8. Unbound Admin Preview
    [$stAdminAvail] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability', null, $tokenAdmin);
    assert($stAdminAvail === 200, 'Unbound admin preview playback allowed on availability');

    [$stAdminFonts] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts', null, $tokenAdmin);
    assert($stAdminFonts === 200, 'Unbound admin preview playback allowed on fonts');
    echo "✓ Unbound admin preview playback verified OK\n";

    // 9. Watch Party Guest & Account Capabilities
    DbHelper::createPartyRoom([
        'id' => $roomId,
        'name' => 'Party Room ' . $sfx,
        'host_user' => $userA,
        'episode_id' => $epTvma,
        'allow_guests' => 1,
    ]);

    // 9a. Anonymous guest member (no account bound)
    $guestMemberId = 'mem_guest_' . $sfx;
    $guestTokenHash = hash('sha256', 'mptk_guest_' . $sfx);
    DbHelper::recordPartyMember($roomId, 'Guest_' . $sfx, $guestMemberId, $guestTokenHash, 'guest', false, null, null);

    $guestTicket = AuthMiddleware::createToken([
        'type' => 'watch_party_stream',
        'room_id' => $roomId,
        'member_id' => $guestMemberId,
        'exp' => time() + 900,
    ]);

    [$stGuestAvail] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability?ticket=' . $guestTicket);
    assert($stGuestAvail === 200, 'Watch party guest capability allows availability access on open room');

    [$stGuestFonts] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts?ticket=' . $guestTicket);
    assert($stGuestFonts === 200, 'Watch party guest capability allows font list access on open room');

    // 9b. Account-bound member with Limited profile (PG cap) on TV-MA episode
    $accountMemberId = 'mem_acc_' . $sfx;
    $accountTokenHash = hash('sha256', 'mptk_acc_' . $sfx);
    DbHelper::recordPartyMember($roomId, 'AccMember_' . $sfx, $accountMemberId, $accountTokenHash, 'guest', false, $userA, $profLimited['id']);

    $accountMemberTicket = AuthMiddleware::createToken([
        'type' => 'watch_party_stream',
        'room_id' => $roomId,
        'member_id' => $accountMemberId,
        'exp' => time() + 900,
    ]);

    // Account member uses capability ticket + valid user token -> blocked by PG rating cap on TV-MA show
    [$stAccMemAvail] = kura_http($port, 'GET', '/api/stream/' . $epTvma . '/availability?ticket=' . $accountMemberTicket, null, $tokenLimited);
    assert($stAccMemAvail === 403, 'Account member with PG cap is blocked on TV-MA room availability (403)');

    [$stAccMemFonts] = kura_http($port, 'GET', '/api/episodes/' . $epTvma . '/fonts?ticket=' . $accountMemberTicket, null, $tokenLimited);
    assert($stAccMemFonts === 403, 'Account member with PG cap is blocked on TV-MA room fonts (403)');
    echo "✓ Watch party guest and account-bound capability behavior verified OK\n";

    echo "All media and auxiliary endpoints parental controls tests passed successfully!\n";
} finally {
    if ($server !== null) {
        kura_stop_server($server);
    }
    // Cleanup DB fixtures
    $db->prepare("DELETE FROM party_members WHERE room_id = :r")->execute(['r' => $roomId]);
    $db->prepare("DELETE FROM party_rooms WHERE id = :r")->execute(['r' => $roomId]);
    foreach ([$showTvma, $showG, $showEcchi] as $sId) {
        $db->prepare("DELETE FROM episodes WHERE show_id = :s")->execute(['s' => $sId]);
        DbHelper::deleteShow($sId);
    }
    DbHelper::deleteUserAccount($userA);
    DbHelper::deleteUserAccount($adminUser);

    // Cleanup filesystem work tree
    $cleanTree = function ($dir) use (&$cleanTree) {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($p)) $cleanTree($p);
            else @unlink($p);
        }
        @rmdir($dir);
    };
    $cleanTree($work);
}

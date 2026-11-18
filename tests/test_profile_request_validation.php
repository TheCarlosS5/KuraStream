<?php
define('TESTING_MODE', true);

require_once __DIR__ . '/../php_backend/config.php';
require_once __DIR__ . '/../php_backend/db.php';
require_once __DIR__ . '/../php_backend/middleware/AuthMiddleware.php';
require_once __DIR__ . '/helpers/http_server.php';

assert(str_ends_with(DB_NAME, '_test'), 'Must run against a _test database');

echo "Running profile request body validation regression tests...\n";

$db = Database::getConnection();
Database::initializeSchema();

$suffix = bin2hex(random_bytes(6));
$user = "lyra_test_user_{$suffix}";
$password = 'lyra_pass_' . bin2hex(random_bytes(8));
$server = null;

try {
    DbHelper::registerUser($user, $password, 'user');
    $profiles = DbHelper::getUserProfiles($user);
    assert(!empty($profiles), 'Registration should have created an initial default profile');
    $initialProfile = $profiles[0];
    $initialProfileId = (string)$initialProfile['id'];

    $kidsProfile = DbHelper::saveUserProfile($user, [
        'name' => 'Niños Lyra',
        'is_kids' => 1
    ]);
    $kidsProfileId = (string)$kidsProfile['id'];

    $token = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $initialProfileId,
        'profile_name' => $initialProfile['name'],
        'is_kids' => false,
        'exp' => time() + 3600
    ]);

    $kidsToken = AuthMiddleware::createToken([
        'username' => $user,
        'role' => 'user',
        'profile_id' => $kidsProfileId,
        'profile_name' => $kidsProfile['name'],
        'is_kids' => true,
        'exp' => time() + 3600
    ]);

    [$server, $port] = kura_start_server();

    $postRaw = function (string $body, ?string $authToken = null) use ($port): array {
        $headers = "Content-Type: application/json\r\n";
        if ($authToken !== null) {
            $headers .= "Authorization: Bearer {$authToken}\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'ignore_errors' => true,
                'timeout' => 10,
                'header' => $headers,
                'content' => $body
            ]
        ]);
        $raw = (string)@file_get_contents("http://127.0.0.1:{$port}/api/profiles", false, $context);
        preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $statusMatch);
        $status = (int)($statusMatch[1] ?? 0);
        $json = json_decode($raw, true);
        return [$status, $json, $raw];
    };

    $getProfilesFromDb = function () use ($db, $user): array {
        $stmt = $db->prepare("SELECT id, name, color, is_kids FROM user_profiles WHERE username = :u ORDER BY id ASC");
        $stmt->execute(['u' => $user]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    $initialDbProfiles = $getProfilesFromDb();
    $initialCount = count($initialDbProfiles);
    assert($initialCount === 2, "Expected initial profile and kids profile, got {$initialCount}");

    // 1. Auth & Kids Gating: must reject before body handling
    echo "  [1/4] Testing auth and kids gating precedence...\n";

    // Missing token
    [$noAuthStatus, $noAuthJson] = $postRaw('{"name":', null);
    assert($noAuthStatus === 401, "Missing auth must return 401 even with malformed body, got {$noAuthStatus}");
    assert(count($getProfilesFromDb()) === $initialCount, "Missing auth must not mutate profiles");

    // Kids session token
    [$kidsStatus, $kidsJson] = $postRaw('{"name":', $kidsToken);
    assert($kidsStatus === 403, "Kids session must return 403 even with malformed body, got {$kidsStatus}");
    assert(isset($kidsJson['error']) && str_contains($kidsJson['error'], 'infantiles'), "Kids error must mention infantiles");
    assert(count($getProfilesFromDb()) === $initialCount, "Kids session must not mutate profiles");

    echo "    ✓ Auth and kids gating precedence OK\n";

    // 2. Reject malformed / empty body / arrays / scalars / null with 400
    echo "  [2/4] Testing invalid JSON shapes rejection...\n";

    $invalidShapes = [
        'malformed_json_unclosed' => '{"name":',
        'malformed_json_syntax'   => '{"name": "test",}',
        'malformed_json_single'   => '{',
        'boolean_true'            => 'true',
        'boolean_false'           => 'false',
        'list_strings'            => '["hello"]',
        'list_empty'              => '[]',
        'null_value'              => 'null',
        'empty_body'              => '',
        'whitespace_body'         => "   \n\t  ",
        'number_scalar'           => '12345',
        'string_scalar'           => '"just a string"'
    ];

    foreach ($invalidShapes as $shapeName => $body) {
        [$status, $json, $raw] = $postRaw($body, $token);
        assert(
            $status === 400,
            "Invalid body shape '{$shapeName}' must return 400, got {$status}. Response: {$raw}"
        );
        assert(
            is_array($json) && !empty($json['error']),
            "Invalid body shape '{$shapeName}' must return a JSON object with 'error'"
        );

        $currentDbProfiles = $getProfilesFromDb();
        assert(
            count($currentDbProfiles) === $initialCount,
            "Invalid body shape '{$shapeName}' must not create new profiles"
        );
        assert(
            $currentDbProfiles === $initialDbProfiles,
            "Invalid body shape '{$shapeName}' must not modify existing profiles"
        );
    }

    echo "    ✓ All invalid body shapes rejected with 400 and zero writes OK\n";

    // 3. Positive: valid JSON object creates profile
    echo "  [3/4] Testing valid JSON object profile creation...\n";

    $validPayload = json_encode([
        'name' => 'Valid Lyra Profile',
        'color' => '#10b981',
        'is_kids' => false
    ]);
    [$valStatus, $valJson, $valRaw] = $postRaw($validPayload, $token);
    assert($valStatus === 200, "Valid profile creation must return 200, got {$valStatus}. Response: {$valRaw}");
    assert(!empty($valJson['success']), "Response success flag must be true");
    assert(!empty($valJson['profile']['id']), "Response must contain created profile id");
    assert($valJson['profile']['name'] === 'Valid Lyra Profile', "Created profile name mismatch");

    $afterCreateProfiles = $getProfilesFromDb();
    assert(count($afterCreateProfiles) === $initialCount + 1, "Profile count must increase by 1");

    // Positive: default {} behavior is preserved
    [$emptyObjStatus, $emptyObjJson, $emptyObjRaw] = $postRaw('{}', $token);
    assert($emptyObjStatus === 200, "Empty JSON object {} must be accepted with defaults, got {$emptyObjStatus}. Response: {$emptyObjRaw}");
    assert(!empty($emptyObjJson['success']), "Response success flag must be true for {}");
    assert($emptyObjJson['profile']['name'] === 'Perfil', "Empty JSON object must default name to 'Perfil'");

    echo "    ✓ Valid JSON objects accepted and created correctly OK\n";

    // 4. Active-profile update reissues token
    echo "  [4/4] Testing active profile update token refresh...\n";

    $updatePayload = json_encode([
        'id' => $initialProfileId,
        'name' => 'Updated Active Profile'
    ]);
    [$upStatus, $upJson, $upRaw] = $postRaw($updatePayload, $token);
    assert($upStatus === 200, "Active profile update must return 200, got {$upStatus}. Response: {$upRaw}");
    assert(!empty($upJson['token']), "Updating the active profile must issue a refreshed token");

    $refreshedPayload = AuthMiddleware::sessionPayload($upJson['token']);
    assert($refreshedPayload !== null, "Refreshed token must be a valid session token");
    assert($refreshedPayload['profile_id'] === $initialProfileId, "Refreshed token profile_id must match active profile");
    assert($refreshedPayload['profile_name'] === 'Updated Active Profile', "Refreshed token profile_name must match updated name");

    echo "    ✓ Active profile update and token reissue OK\n";

} finally {
    if ($server !== null) {
        kura_stop_server($server);
    }
    if ($db instanceof PDO) {
        $db->prepare("DELETE FROM user_profiles WHERE username = :u")->execute(['u' => $user]);
        $db->prepare("DELETE FROM users WHERE username = :u")->execute(['u' => $user]);
    }
}

echo "All profile request validation regression tests passed successfully.\n";

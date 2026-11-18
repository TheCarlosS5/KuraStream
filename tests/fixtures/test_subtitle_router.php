<?php
// Guard: strictly require built-in cli-server and explicit test env marker
$activeMarker = getenv('KURA_SUBTITLE_TEST_ROUTER_ACTIVE') ?: ($_SERVER['KURA_SUBTITLE_TEST_ROUTER_ACTIVE'] ?? null);
if (PHP_SAPI !== 'cli-server' || empty($activeMarker)) {
    http_response_code(404);
    exit;
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

// 1. Expose real production player.js with private fetchSubtitle exported, over HTTP
if ($uri === '/player.js' && isset($_GET['test_export'])) {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: no-store');
    $content = file_get_contents(dirname(__DIR__, 2) . '/frontend/player.js');
    echo $content . "\nexport { fetchSubtitle };\n";
    exit;
}

// 2. Controlled legacy header fixture control
$controlFile = getenv('SUBTITLE_TEST_CONTROL_FILE');
if ($controlFile && is_file($controlFile)) {
    $mode = trim(file_get_contents($controlFile));
    if ($mode === 'legacy_warm' && preg_match('#^/api/subtitles?/([^/]+)/([^/]+)$#', $uri, $m)) {
        require_once dirname(__DIR__, 2) . '/php_backend/config.php';
        require_once dirname(__DIR__, 2) . '/php_backend/db.php';
        require_once dirname(__DIR__, 2) . '/php_backend/middleware/AuthMiddleware.php';
        require_once dirname(__DIR__, 2) . '/php_backend/controllers/PlayerController.php';

        PlayerController::authorizeStreamAccess(urldecode($m[1]));
        header('Content-Type: text/plain; charset=utf-8');
        setCorsHeaders();
        header('Cache-Control: public, max-age=86400');
        $legacyText = getenv('SUBTITLE_LEGACY_TEXT') ?: "1\n00:00:00,100 --> 00:00:00,700\nOLD_WARM_SUBTITLE\n";
        echo $legacyText;
        exit;
    }
}

// Delegate all requests to the actual production router
require dirname(__DIR__, 2) . '/php_backend/router.php';

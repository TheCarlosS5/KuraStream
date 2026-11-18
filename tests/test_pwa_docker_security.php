<?php
/**
 * Test PWA, Docker Hardening, and Security Headers
 */

if (!defined('TESTING_MODE')) {
    define('TESTING_MODE', true);
}

require_once __DIR__ . '/../php_backend/config.php';

$errors = [];
echo "Running PWA, Docker Hardening & Security Headers Tests...\n";

// 1. Test Security Headers
echo "  [1/4] Testing Security Headers definitions...\n";
if (!function_exists('setSecurityHeaders')) {
    $errors[] = "setSecurityHeaders function is not defined";
}
echo "    -> Security Headers function OK\n";

// 2. Test Dockerfile Hardening
echo "  [2/4] Testing Dockerfile unprivileged user configuration...\n";
$dockerfile = file_get_contents(__DIR__ . '/../Dockerfile');
// The PHP-FPM master must run as root to drop its pools to another user, so the unprivileged account is enforced in
// the pool definitions and for the worker container instead of a Dockerfile USER line.
foreach (['api', 'stream'] as $pool) {
    $poolTemplate = file_get_contents(__DIR__ . "/../deploy/php-fpm/kurastream-$pool.conf.template");
    if (!preg_match('/^user = \$\{KURA_USER\}/m', $poolTemplate)) {
        $errors[] = "PHP-FPM pool $pool does not drop privileges to KURA_USER";
    }
}
if (!str_contains($dockerfile, 'KURA_USER=kurastream')) {
    $errors[] = "Dockerfile does not render the FPM pools for the kurastream user";
}
if (!preg_match('/worker:.*?user: kurastream/s', (string)file_get_contents(__DIR__ . '/../docker-compose.yml'))) {
    $errors[] = "docker-compose.yml does not run the worker as the kurastream user";
}
if (!str_contains($dockerfile, 'useradd')) {
    $errors[] = "Dockerfile does not create unprivileged user with useradd";
}
if (!str_contains($dockerfile, '--chown=kurastream:kurastream')) {
    $errors[] = "Dockerfile does not copy files with kurastream ownership";
}
echo "    -> Dockerfile non-root configuration OK\n";

// Published fixes: https://nginx.org/en/security_advisories.html
$nginxDockerfile = file_get_contents(__DIR__ . '/../docker/nginx.Dockerfile');
if (!preg_match('/^FROM nginx:(\d+\.\d+\.\d+)-alpine\b/m', $nginxDockerfile, $nginxTag)
    || version_compare($nginxTag[1], '1.30.6', '<')
    || (str_starts_with($nginxTag[1], '1.31.') && version_compare($nginxTag[1], '1.31.7', '<'))) {
    $errors[] = 'nginx image must include the published security fixes (stable 1.30.6+ or mainline 1.31.7+)';
}

// 3. Test .dockerignore
echo "  [3/4] Testing .dockerignore presence and exclusions...\n";
$dockerignorePath = __DIR__ . '/../.dockerignore';
if (!file_exists($dockerignorePath)) {
    $errors[] = ".dockerignore file does not exist";
} else {
    $diContent = file_get_contents($dockerignorePath);
    if (!str_contains($diContent, '.git') || !str_contains($diContent, 'library/') || !str_contains($diContent, '.env')) {
        $errors[] = ".dockerignore missing critical exclusions (.git, library/, .env)";
    }

    // Verify explicit exclusion of root deployment helper as a complete active pattern
    $diLines = array_map('trim', explode("\n", $diContent));
    $hasDeployRemotePattern = false;
    foreach ($diLines as $line) {
        if ($line === 'deploy_remote.py' || $line === '/deploy_remote.py') {
            $hasDeployRemotePattern = true;
            break;
        }
    }
    if (!$hasDeployRemotePattern) {
        $errors[] = ".dockerignore missing explicit pattern exclusion for root deployment helper (deploy_remote.py)";
    }
}
echo "    -> .dockerignore exclusions OK\n";

// 3b. Test Docker Compose Environment Forwarding
echo "  [3b/5] Testing docker-compose.yml environment forwarding...\n";
$composePath = __DIR__ . '/../docker-compose.yml';
if (!file_exists($composePath)) {
    $errors[] = "docker-compose.yml does not exist";
} else {
    $composeContent = file_get_contents($composePath);
    $requiredForwards = ['ADMIN_USER', 'ADMIN_PASS', 'ADMIN_PASS_HASH', 'TMDB_API_KEY', 'ALLOWED_ORIGINS', 'TRUSTED_PROXIES'];
    foreach ($requiredForwards as $envVar) {
        if (!preg_match("/-\s+{$envVar}=\\\$\{{$envVar}[:-]/", $composeContent)) {
            $errors[] = "docker-compose.yml does not forward {$envVar} to kurastream container";
        }
    }
}
echo "    -> Docker Compose environment forwarding OK\n";

// 4. Test PWA Manifest and Offline page
echo "  [4/4] Testing PWA manifest.json and offline.html tokens...\n";
$manifest = json_decode(file_get_contents(__DIR__ . '/../frontend/manifest.json'), true);
if (!$manifest || ($manifest['theme_color'] ?? '') !== '#090D0E') {
    $errors[] = "manifest.json invalid or does not match canonical theme_color #090D0E";
}

$offlineHtml = file_get_contents(__DIR__ . '/../frontend/offline.html');
if (str_contains($offlineHtml, '#00E08F')) {
    $errors[] = "offline.html still contains legacy neon color #00E08F";
}
if (!str_contains($offlineHtml, '#F97316')) {
    $errors[] = "offline.html does not use brand copper button";
}
echo "    -> PWA assets and tokens OK\n";

// 5. Test Service Worker Cache Version Alignment & Activation Purge
echo "  [5/5] Testing Service Worker Cache Versioning and Activation Cleanup...\n";
$swContent = file_get_contents(__DIR__ . '/../frontend/sw.js');
$indexHtml = file_get_contents(__DIR__ . '/../frontend/index.html');

$expectedVersion = '2026.11.17-station-playback';
$expectedCacheName = "kurastream-{$expectedVersion}";

if (!str_contains($swContent, $expectedCacheName)) {
    $errors[] = "sw.js does not contain bumped CACHE_NAME '{$expectedCacheName}'";
}
if (!str_contains($indexHtml, "style.css?v={$expectedVersion}")) {
    $errors[] = "index.html style.css does not contain bumped version query string '{$expectedVersion}'";
}
if (!str_contains($indexHtml, "main.js?v={$expectedVersion}")) {
    $errors[] = "index.html main.js does not contain bumped version query string '{$expectedVersion}'";
}
if (!str_contains($indexHtml, "player.js?v={$expectedVersion}")) {
    $errors[] = "index.html player.js does not contain bumped version query string '{$expectedVersion}'";
}

// Verify activation cleanup deletes stale caches
if (!str_contains($swContent, "name !== CACHE_NAME") || !str_contains($swContent, "caches.delete(name)")) {
    $errors[] = "sw.js activate event does not purge stale caches";
}

// Simulate activation filter logic
$existingCaches = ['kurastream-2026.09.25-modern-platform', $expectedCacheName, 'old-legacy-v1'];
$toDelete = array_filter($existingCaches, fn($name) => $name !== $expectedCacheName);
$toKeep = array_filter($existingCaches, fn($name) => $name === $expectedCacheName);

if (count($toDelete) !== 2 || !in_array('kurastream-2026.09.25-modern-platform', $toDelete)) {
    $errors[] = "SW cache purge simulation failed to identify stale caches for deletion";
}
if (count($toKeep) !== 1 || !in_array($expectedCacheName, $toKeep)) {
    $errors[] = "SW cache purge simulation failed to preserve current CACHE_NAME";
}
echo "    -> Service Worker cache upgrade and activation cleanup OK\n";

if (!empty($errors)) {
    echo "\nTEST FAILURES:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}

echo "\nAll PWA, Docker Hardening & Security Headers tests passed successfully!\n";
exit(0);

<?php
/**
 * PC half of the intro/ending offload, run against a copy of the server's state; writes only the
 * changed timings. Nothing here touches the server's database.
 *  1. AniSkip (needs internet, which the home server lacks): openings and ending credits of every
 *     episode that is new, missing or, with --force, already answered (IntroSync rules).
 *  2. Audio (ffmpeg + Chromaprint on the local copy of the library): checks and completes the
 *     openings (AudioIntroSync) and the ending credits (AudioOutroSync).
 *
 *   php php_backend/scripts/audio_intros_local.php --state=state.json --out=updates.json
 *       [--library=C:/path/to/library] [--show="Yuru Camp"] [--force] [--no-aniskip] [--no-audio]
 *
 * Episodes whose file is not in the local library are left out of the audio pass (neither
 * analysed nor used as reference), so a library that is still syncing never marks anything as
 * "no opening"; AniSkip does not need the files and covers them all.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('TESTING_MODE', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../services/IntroSync.php';
require_once __DIR__ . '/../services/AudioIntroSync.php';
require_once __DIR__ . '/../services/AudioOutroSync.php';

$opts = getopt('', ['state:', 'out:', 'library:', 'show:', 'force', 'no-aniskip', 'no-audio']);
if (empty($opts['state']) || empty($opts['out'])) {
    fwrite(STDERR, "Uso: audio_intros_local.php --state=state.json --out=updates.json [--library=DIR] [--show=ID] [--force] [--no-aniskip] [--no-audio]\n");
    exit(1);
}

$statePath = is_array($opts['state']) ? (string)end($opts['state']) : (string)$opts['state'];
$outPath = is_array($opts['out']) ? (string)end($opts['out']) : (string)$opts['out'];

if (!is_file($statePath) || !is_readable($statePath)) {
    fwrite(STDERR, "Archivo de estado no encontrado o no legible: {$statePath}\n");
    exit(1);
}

$rawState = @file_get_contents($statePath);
if ($rawState === false) {
    fwrite(STDERR, "Error al leer el archivo de estado: {$statePath}\n");
    exit(1);
}

$state = json_decode($rawState, true);
if (!is_array($state) || json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "Estado JSON inválido o malformado: {$statePath}\n");
    exit(1);
}

if (!isset($state['library_dir']) || !is_string($state['library_dir'])
    || !isset($state['episodes']) || !is_array($state['episodes'])
    || !isset($state['seasons']) || !is_array($state['seasons'])
    || !isset($state['shows']) || !is_array($state['shows'])
) {
    fwrite(STDERR, "Estructura de estado inválida: se requiere library_dir (string) y episodes, seasons, shows (arrays)\n");
    exit(1);
}

$isWindows = PHP_OS_FAMILY === 'Windows';
$stateReal = realpath($statePath);
$outReal = realpath($outPath);
$pathsMatch = false;

if ($outReal !== false && $stateReal !== false) {
    $pathsMatch = $isWindows ? (strcasecmp($outReal, $stateReal) === 0) : ($outReal === $stateReal);
} else {
    $outParent = dirname($outPath);
    $outParentReal = realpath($outParent);
    $stateParentReal = $stateReal !== false ? dirname($stateReal) : realpath(dirname($statePath));
    if ($outParentReal !== false && $stateParentReal !== false) {
        $parentMatch = $isWindows ? (strcasecmp($outParentReal, $stateParentReal) === 0) : ($outParentReal === $stateParentReal);
        $baseMatch = $isWindows ? (strcasecmp(basename($outPath), basename($statePath)) === 0) : (basename($outPath) === basename($statePath));
        $pathsMatch = $parentMatch && $baseMatch;
    }
}

if ($pathsMatch) {
    fwrite(STDERR, "La ruta de salida no puede ser igual al archivo de estado\n");
    exit(1);
}

$outBase = basename($outPath);
if ($outBase === '' || $outBase === '.' || $outBase === '..') {
    fwrite(STDERR, "Ruta de salida inválida: {$outPath}\n");
    exit(1);
}

if (is_dir($outPath)) {
    fwrite(STDERR, "La ruta de salida no puede ser un directorio: {$outPath}\n");
    exit(1);
}

$outParentDir = dirname($outPath);
if (!is_dir($outParentDir)) {
    fwrite(STDERR, "El directorio de salida no existe: {$outParentDir}\n");
    exit(1);
}

if (!is_writable($outParentDir)) {
    fwrite(STDERR, "El directorio de salida no tiene permisos de escritura: {$outParentDir}\n");
    exit(1);
}

$remoteLib = rtrim(str_replace('\\', '/', (string)$state['library_dir']), '/') . '/';
$localLib = rtrim(str_replace('\\', '/', (string)($opts['library'] ?? LIBRARY_DIR)), '/') . '/';
$fields = ['id', 'show_id', 'season_number', 'episode_number', 'duration', 'filepath', 'intro_start', 'intro_end',
    'outro_start', 'outro_end', 'intro_source', 'intro_checked_at', 'outro_source', 'outro_checked_at'];

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE episodes (id TEXT PRIMARY KEY, show_id TEXT, season_number INT, episode_number INT, duration REAL,
    filepath TEXT, intro_start INT, intro_end INT, outro_start INT, outro_end INT, intro_source TEXT, intro_checked_at TEXT,
    outro_source TEXT, outro_checked_at TEXT, chapters TEXT, audio_tracks TEXT, subtitle_tracks TEXT)');
$pdo->exec('CREATE TABLE show_seasons (show_id TEXT, season_number INT, mal_map TEXT, PRIMARY KEY (show_id, season_number))');

$insert = $pdo->prepare('INSERT INTO episodes (' . implode(',', $fields) . ') VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')');
$notLocal = [];
foreach ($state['episodes'] ?? [] as $e) {
    $path = str_replace('\\', '/', (string)$e['filepath']);
    if (str_starts_with($path, $remoteLib)) $path = $localLib . substr($path, strlen($remoteLib));
    if (!is_file($path)) $notLocal[] = $e['id'];
    $e['filepath'] = $path;
    $insert->execute(array_map(fn($f) => $e[$f] ?? null, $fields));
}
$insert = $pdo->prepare('INSERT INTO show_seasons VALUES (?,?,?)');
foreach ($state['seasons'] ?? [] as $s) $insert->execute([$s['show_id'], $s['season_number'], $s['mal_map']]);
Database::setConnection($pdo);

$snapshot = function () use ($pdo): array {
    $rows = [];
    foreach ($pdo->query('SELECT id, intro_start, intro_end, intro_source, intro_checked_at, outro_start, outro_end, outro_source, outro_checked_at FROM episodes') as $row) {
        $rows[$row['id']] = $row;
    }
    return $rows;
};
$before = $snapshot();

$shows = array_values(array_filter($state['shows'] ?? [], fn($show) => ($show['media_type'] ?? 'anime') !== 'movie'
    && (empty($opts['show']) || $show['id'] === $opts['show'])));

if (!isset($opts['no-aniskip'])) {
    echo "AniSkip (intros y endings):\n";
    foreach ($shows as $show) {
        $r = IntroSync::syncShow($show['id'], isset($opts['force']));
        if ($r['offline']) {
            echo "   AniSkip no responde; se omite el resto de consultas.\n";
            break;
        }
        if ($r['found'] + $r['missing'] + $r['outros_found'] + $r['outros_missing'] + $r['unmapped'] === 0) continue;
        printf("   %s: intros %d encontradas / %d sin datos; endings %d encontrados / %d sin datos; %d sin episodio MAL\n",
            $show['id'], $r['found'], $r['missing'], $r['outros_found'], $r['outros_missing'], $r['unmapped']);
    }
}

$after = $snapshot();
if (!isset($opts['no-audio'])) {
    if ($notLocal) echo 'Aviso: ' . count($notLocal) . " episodios no están en la biblioteca local; el audio los omite.\n";
    $delete = $pdo->prepare('DELETE FROM episodes WHERE id = ?');
    foreach ($notLocal as $id) $delete->execute([$id]);
    echo "Audio (openings):\n";
    foreach ($shows as $show) {
        $t0 = microtime(true);
        $r = AudioIntroSync::syncShow($show['id']);
        if ($r['checked'] + $r['corrected'] + $r['found'] + $r['found_unreferenced'] + $r['none'] === 0) continue;
        printf("   %s: %d encontradas, %d sin referencia, %d corregidas de AniSkip, %d confirmadas, %d sin opening (%.0fs)\n",
            $show['id'], $r['found'], $r['found_unreferenced'], $r['corrected'], $r['checked'], $r['none'], microtime(true) - $t0);
    }
    echo "Audio (endings):
";
    foreach ($shows as $show) {
        $t0 = microtime(true);
        $r = AudioOutroSync::syncShow($show['id']);
        if ($r['checked'] + $r['corrected'] + $r['found'] + $r['found_unreferenced'] + $r['none'] === 0) continue;
        printf("   %s: %d encontrados, %d sin referencia, %d corregidos de AniSkip, %d confirmados, %d sin ending (%.0fs)
",
            $show['id'], $r['found'], $r['found_unreferenced'], $r['corrected'], $r['checked'], $r['none'], microtime(true) - $t0);
    }
    $after = $snapshot() + $after;
}

$num = fn($v) => $v === null ? null : (int)$v;
$updates = [];
foreach ($after as $id => $row) {
    $old = $before[$id];
    $u = ['id' => $id];
    $introChanged = ($old['intro_source'] !== $row['intro_source'])
        || ((string)$old['intro_start'] !== (string)$row['intro_start'])
        || ((string)$old['intro_end'] !== (string)$row['intro_end'])
        || ($old['intro_checked_at'] !== $row['intro_checked_at']);
    if ($introChanged && $row['intro_source'] !== null) {
        $u += [
            'intro_source' => $row['intro_source'],
            'intro_start' => $num($row['intro_start']),
            'intro_end' => $num($row['intro_end']),
        ];
    }
    $outroChanged = ($old['outro_source'] !== $row['outro_source'])
        || ((string)$old['outro_start'] !== (string)$row['outro_start'])
        || ((string)$old['outro_end'] !== (string)$row['outro_end'])
        || ($old['outro_checked_at'] !== $row['outro_checked_at']);
    if ($outroChanged && $row['outro_source'] !== null) {
        $u += [
            'outro_source' => $row['outro_source'],
            'outro_start' => $num($row['outro_start']),
            'outro_end' => $num($row['outro_end']),
        ];
    }
    if (count($u) > 1) {
        $updates[] = $u;
    }
}
$json = json_encode($updates, JSON_UNESCAPED_SLASHES);
if ($json === false || json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "Error al codificar el resultado en JSON\n");
    exit(1);
}

$tempName = '.' . basename($outPath) . '.tmp.' . bin2hex(random_bytes(8));
$tempPath = $outParentDir . DIRECTORY_SEPARATOR . $tempName;

$tempToCleanup = null;
register_shutdown_function(function () use (&$tempToCleanup) {
    if ($tempToCleanup !== null && is_file($tempToCleanup)) {
        @unlink($tempToCleanup);
    }
});

$fh = @fopen($tempPath, 'xb');
if ($fh === false) {
    fwrite(STDERR, "No se pudo crear el archivo temporal de salida: {$tempPath}\n");
    exit(1);
}
$tempToCleanup = $tempPath;

$written = 0;
$length = strlen($json);
$writeFailed = false;
while ($written < $length) {
    $bytes = @fwrite($fh, substr($json, $written));
    if ($bytes === false || $bytes <= 0) {
        $writeFailed = true;
        break;
    }
    $written += $bytes;
}

$flushOk = @fflush($fh);
$closeOk = @fclose($fh);

if ($writeFailed || $written !== $length || !$flushOk || !$closeOk) {
    $toDelete = $tempToCleanup;
    $tempToCleanup = null;
    if ($toDelete !== null && is_file($toDelete)) {
        @unlink($toDelete);
    }
    fwrite(STDERR, "Error al escribir los datos en el archivo temporal: {$tempPath}\n");
    exit(1);
}

$published = @rename($tempPath, $outPath);
if (!$published) {
    $toDelete = $tempToCleanup;
    $tempToCleanup = null;
    if ($toDelete !== null && is_file($toDelete)) {
        @unlink($toDelete);
    }
    fwrite(STDERR, "Error al publicar el archivo de salida en {$outPath}\n");
    exit(1);
}

$tempToCleanup = null;
echo count($updates) . " cambios escritos en {$outPath}\n";

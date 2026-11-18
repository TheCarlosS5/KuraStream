<?php
/**
 * Server half of the intro/ending offload (light work only: no media decoding, no internet):
 *   php php_backend/scripts/intro_state.php dump > state.json      # episodes + season MAL maps
 *   php php_backend/scripts/intro_state.php apply updates.json     # store results computed on a PC
 * The rest (AniSkip lookups and the audio pass, php_backend/scripts/audio_intros_local.php) runs
 * on a desktop PC; see scripts/audio_intros_from_pc.py, which drives both halves over SSH.
 * Timings an admin set (or the file's chapters) are re-checked here and never replaced.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../services/IntroSync.php';

$mode = $argv[1] ?? '';

if ($mode === 'dump') {
    $db = Database::getConnection();
    echo json_encode([
        'library_dir' => realpath(LIBRARY_DIR) ?: LIBRARY_DIR,
        'episodes' => $db->query('SELECT id, show_id, season_number, episode_number, duration, filepath, intro_start, intro_end, outro_start, outro_end, intro_source, intro_checked_at, outro_source, outro_checked_at FROM episodes')->fetchAll(),
        'seasons' => $db->query('SELECT show_id, season_number, mal_map FROM show_seasons')->fetchAll(),
        'shows' => $db->query('SELECT id, media_type FROM shows')->fetchAll(),
    ]);
    exit(0);
}

if ($mode === 'apply') {
    if (empty($argv[2])) {
        fwrite(STDERR, "Uso: intro_state.php dump | apply <updates.json>\n");
        exit(1);
    }

    $jsonFile = $argv[2];
    if (!is_file($jsonFile) || !is_readable($jsonFile)) {
        fwrite(STDERR, "Archivo no encontrado o no legible: {$jsonFile}\n");
        exit(1);
    }

    $raw = @file_get_contents($jsonFile);
    if ($raw === false) {
        fwrite(STDERR, "Error al leer el archivo: {$jsonFile}\n");
        exit(1);
    }

    $updates = json_decode($raw, false);
    if (json_last_error() !== JSON_ERROR_NONE) {
        fwrite(STDERR, "JSON inválido: " . json_last_error_msg() . "\n");
        exit(1);
    }

    if (!is_array($updates)) {
        fwrite(STDERR, "El JSON debe ser una lista de actualizaciones\n");
        exit(1);
    }

    if (empty($updates)) {
        echo "Aplicados: 0 de 0\n";
        exit(0);
    }

    $allowedSources = ['audio', 'aniskip', 'aniskip_checked', 'aniskip_none', 'none'];

    $parseTimestamp = function (mixed $val, ?int &$out): bool {
        if (is_int($val)) {
            if ($val < 0 || $val > 2147483647) return false;
            $out = $val;
            return true;
        }
        if (is_string($val) && preg_match('/^(0|[1-9]\d{0,9})$/', $val)) {
            $intVal = (int)$val;
            if ((string)$intVal === $val && $intVal >= 0 && $intVal <= 2147483647) {
                $out = $intVal;
                return true;
            }
        }
        return false;
    };

    $db = Database::getConnection();
    $seenIds = [];
    $validatedRows = [];

    // Pre-validate entire batch BEFORE any mutation
    foreach ($updates as $idx => $uObj) {
        if (!is_object($uObj) || !($uObj instanceof stdClass)) {
            fwrite(STDERR, "Fila inválida en el índice {$idx}: se esperaba un objeto\n");
            exit(1);
        }
        $u = (array)$uObj;

        if (!array_key_exists('id', $u) || !is_string($u['id']) || trim($u['id']) === '') {
            fwrite(STDERR, "Fila en el índice {$idx} sin ID de episodio válido\n");
            exit(1);
        }

        $id = $u['id'];
        if (isset($seenIds[$id])) {
            fwrite(STDERR, "ID de episodio duplicado en el lote: {$id}\n");
            exit(1);
        }
        $seenIds[$id] = true;

        $hasIntroGroup = array_key_exists('intro_source', $u) || array_key_exists('intro_start', $u) || array_key_exists('intro_end', $u);
        $hasOutroGroup = array_key_exists('outro_source', $u) || array_key_exists('outro_start', $u) || array_key_exists('outro_end', $u);

        if (!$hasIntroGroup && !$hasOutroGroup) {
            fwrite(STDERR, "El episodio {$id} no incluye campos completos de intro ni outro\n");
            exit(1);
        }

        $parsedIntroStart = null;
        $parsedIntroEnd = null;
        $introSource = null;
        if ($hasIntroGroup) {
            if (!array_key_exists('intro_source', $u) || !array_key_exists('intro_start', $u) || !array_key_exists('intro_end', $u)) {
                fwrite(STDERR, "Grupo 'intro' incompleto en el episodio {$id}: requiere intro_source, intro_start e intro_end\n");
                exit(1);
            }
            if (!is_string($u['intro_source']) || !in_array($u['intro_source'], $allowedSources, true)) {
                $srcStr = is_scalar($u['intro_source']) ? (string)$u['intro_source'] : gettype($u['intro_source']);
                fwrite(STDERR, "Fuente de intro inválida en el episodio {$id}: '{$srcStr}'\n");
                exit(1);
            }
            $introSource = $u['intro_source'];

            if ($u['intro_start'] === null && $u['intro_end'] === null) {
                $parsedIntroStart = null;
                $parsedIntroEnd = null;
            } elseif ($u['intro_start'] === null || $u['intro_end'] === null) {
                fwrite(STDERR, "Valores de tiempo de intro inválidos en el episodio {$id}: no se permite medio nulo\n");
                exit(1);
            } else {
                $s = null;
                $e = null;
                if (!$parseTimestamp($u['intro_start'], $s) || !$parseTimestamp($u['intro_end'], $e)) {
                    fwrite(STDERR, "Tipo de tiempo de intro inválido en el episodio {$id}\n");
                    exit(1);
                }
                if ($e <= $s) {
                    fwrite(STDERR, "Rango de intro inválido en el episodio {$id}: end ({$e}) debe ser mayor que start ({$s})\n");
                    exit(1);
                }
                $parsedIntroStart = $s;
                $parsedIntroEnd = $e;
            }
        }

        $parsedOutroStart = null;
        $parsedOutroEnd = null;
        $outroSource = null;
        if ($hasOutroGroup) {
            if (!array_key_exists('outro_source', $u) || !array_key_exists('outro_start', $u) || !array_key_exists('outro_end', $u)) {
                fwrite(STDERR, "Grupo 'outro' incompleto en el episodio {$id}: requiere outro_source, outro_start e outro_end\n");
                exit(1);
            }
            if (!is_string($u['outro_source']) || !in_array($u['outro_source'], $allowedSources, true)) {
                $srcStr = is_scalar($u['outro_source']) ? (string)$u['outro_source'] : gettype($u['outro_source']);
                fwrite(STDERR, "Fuente de outro inválida en el episodio {$id}: '{$srcStr}'\n");
                exit(1);
            }
            $outroSource = $u['outro_source'];

            if ($u['outro_start'] === null && $u['outro_end'] === null) {
                $parsedOutroStart = null;
                $parsedOutroEnd = null;
            } elseif ($u['outro_start'] === null || $u['outro_end'] === null) {
                fwrite(STDERR, "Valores de tiempo de outro inválidos en el episodio {$id}: no se permite medio nulo\n");
                exit(1);
            } else {
                $s = null;
                $e = null;
                if (!$parseTimestamp($u['outro_start'], $s) || !$parseTimestamp($u['outro_end'], $e)) {
                    fwrite(STDERR, "Tipo de tiempo de outro inválido en el episodio {$id}\n");
                    exit(1);
                }
                if ($e <= $s) {
                    fwrite(STDERR, "Rango de outro inválido en el episodio {$id}: end ({$e}) debe ser mayor que start ({$s})\n");
                    exit(1);
                }
                $parsedOutroStart = $s;
                $parsedOutroEnd = $e;
            }
        }

        // Validate duration bounds if episode exists with known positive duration
        $epRow = DbHelper::getEpisode($id);
        if ($epRow !== null) {
            $duration = isset($epRow['duration']) && is_numeric($epRow['duration']) ? (float)$epRow['duration'] : 0.0;
            if ($duration > 0) {
                if ($hasIntroGroup && $parsedIntroEnd !== null && $parsedIntroEnd > $duration) {
                    fwrite(STDERR, "intro_end ({$parsedIntroEnd}) excede la duración del episodio {$id} ({$duration})\n");
                    exit(1);
                }
                if ($hasOutroGroup && $parsedOutroEnd !== null && $parsedOutroEnd > $duration) {
                    fwrite(STDERR, "outro_end ({$parsedOutroEnd}) excede la duración del episodio {$id} ({$duration})\n");
                    exit(1);
                }
            }
        }

        $validatedRows[] = [
            'id' => $id,
            'has_intro' => $hasIntroGroup,
            'intro_source' => $introSource,
            'intro_start' => $parsedIntroStart,
            'intro_end' => $parsedIntroEnd,
            'has_outro' => $hasOutroGroup,
            'outro_source' => $outroSource,
            'outro_start' => $parsedOutroStart,
            'outro_end' => $parsedOutroEnd,
        ];
    }

    // Apply phase: executed within a transaction, re-checking protected sources
    $applied = 0;
    $db->beginTransaction();
    try {
        foreach ($validatedRows as $row) {
            $id = $row['id'];
            $stmt = $db->prepare('SELECT id, duration, intro_start, intro_end, intro_source, outro_start, outro_end, outro_source FROM episodes WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$current) {
                // Unknown/missing episode: skip safely with no writes
                continue;
            }

            // Recheck duration bounds under FOR UPDATE in case duration changed since prevalidation
            $curDuration = isset($current['duration']) && is_numeric($current['duration']) ? (float)$current['duration'] : 0.0;
            if ($curDuration > 0) {
                if ($row['has_intro'] && $row['intro_end'] !== null && $row['intro_end'] > $curDuration) {
                    throw new RuntimeException("intro_end ({$row['intro_end']}) excede la duración del episodio {$id} ({$curDuration})");
                }
                if ($row['has_outro'] && $row['outro_end'] !== null && $row['outro_end'] > $curDuration) {
                    throw new RuntimeException("outro_end ({$row['outro_end']}) excede la duración del episodio {$id} ({$curDuration})");
                }
            }

            $data = [];
            if ($row['has_intro'] && !IntroSync::introLocked($current)) {
                $data['intro_source'] = $row['intro_source'];
                $data['intro_start'] = $row['intro_start'];
                $data['intro_end'] = $row['intro_end'];
            }
            if ($row['has_outro'] && !IntroSync::outroLocked($current)) {
                $data['outro_source'] = $row['outro_source'];
                $data['outro_start'] = $row['outro_start'];
                $data['outro_end'] = $row['outro_end'];
            }

            if (!empty($data)) {
                // Update only imported groups; a snapshot read must not rewrite unrelated manual marks.
                $assignments = [];
                foreach ($data as $field => $value) {
                    $assignments[] = "{$field} = :{$field}";
                }
                foreach (['intro', 'outro'] as $group) {
                    if (array_key_exists($group . '_source', $data)) {
                        $assignments[] = $group . '_checked_at = CURRENT_TIMESTAMP';
                    }
                }
                $stmt = $db->prepare('UPDATE episodes SET ' . implode(', ', $assignments) . ' WHERE id = :id');
                $stmt->execute($data + ['id' => $id]);
                $applied++;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, "Error al aplicar actualizaciones: " . $e->getMessage() . "\n");
        exit(1);
    }

    echo "Aplicados: {$applied} de " . count($updates) . "\n";
    exit(0);
}

fwrite(STDERR, "Uso: intro_state.php dump | apply <updates.json>\n");
exit(1);

<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../services/TmdbScraper.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../services/LibraryPaths.php';
require_once __DIR__ . '/../middleware/RateLimiter.php';

class ShowController {
    public static function isKidsProfileActive(): bool {
        $token = AuthMiddleware::getBearerToken();
        $payload = AuthMiddleware::sessionPayload($token);
        if ($payload && !empty($payload['is_kids'])) {
            return true;
        }
        if (isset($_SERVER['HTTP_X_KIDS_MODE']) && $_SERVER['HTTP_X_KIDS_MODE'] === '1') {
            return true;
        }
        return false;
    }

    /** Highest age-rating level (0-3) the active profile may open, or null when it has no cap. */
    public static function activeMaxLevel(): ?int {
        $payload = AuthMiddleware::sessionPayload(AuthMiddleware::getBearerToken());
        return isset($payload['max_level']) && $payload['max_level'] !== null ? (int)$payload['max_level'] : null;
    }

    /** Kids rules plus the profile's own rating cap: the one question every catalogue path asks. */
    public static function isRestrictedForActiveProfile(array $show): bool {
        if (self::isKidsProfileActive() && self::isAdultOrMaturityRestricted($show)) {
            return true;
        }
        $max = self::activeMaxLevel();
        if ($max === null) {
            return false;
        }
        $rating = $show['rating_mpaa'] ?? ($show['age_rating'] ?? '');
        return DbHelper::ratingLevel((string)$rating) > $max;
    }

    public static function isAdultOrMaturityRestricted(array $show): bool {
        if (!empty($show['is_adult'])) {
            return true;
        }
        $rating = strtoupper(trim((string)($show['rating_mpaa'] ?? ($show['age_rating'] ?? ''))));
        if (in_array($rating, ['R', 'TV-MA', '18+', 'NC-17', 'RX', 'R18'])) {
            return true;
        }
        $genres = strtolower(is_array($show['genres'] ?? null) ? implode(' ', $show['genres']) : (string)($show['genres'] ?? ''));
        if (str_contains($genres, 'ecchi') || str_contains($genres, 'hentai') || str_contains($genres, 'erotica')) {
            return true;
        }
        return false;
    }

    public static function getShows(): void {
        AuthMiddleware::requireCatalogAccess();
        $type = (string)($_GET['type'] ?? 'all');
        $status = (string)($_GET['status'] ?? 'all');
        $sort = (string)($_GET['sort'] ?? 'default');

        $opts = ['type' => $type, 'status' => $status, 'sort' => $sort, 'kids' => self::isKidsProfileActive(), 'max_level' => self::activeMaxLevel()];
        // Optional paging (the web and the Android app still ask for everything at once).
        $paged = isset($_GET['limit']) && is_numeric($_GET['limit']);
        if ($paged) {
            $opts['limit'] = (int)$_GET['limit'];
            $opts['offset'] = isset($_GET['offset']) && is_numeric($_GET['offset']) ? (int)$_GET['offset'] : 0;
        }

        $result = DbHelper::getCatalogShows($opts);
        @header('X-Total-Count: ' . $result['total']);
        jsonResponse($result['items'], 200, true);
    }

    private static function getTmdbSearchCache(string $key): ?array {
        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'kura_tmdb_cache';
        $file = $cacheDir . DIRECTORY_SEPARATOR . 'search_' . md5($key) . '.json';
        if (file_exists($file)) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data) && isset($data['exp']) && $data['exp'] > time()) {
                return $data['results'];
            }
        }
        return null;
    }

    private static function setTmdbSearchCache(string $key, array $results, int $ttl = 300): void {
        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'kura_tmdb_cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0777, true);
        }
        $file = $cacheDir . DIRECTORY_SEPARATOR . 'search_' . md5($key) . '.json';
        @file_put_contents($file, json_encode([
            'exp' => time() + $ttl,
            'results' => $results
        ]));
    }

    public static function searchShows(): void {
        // TMDB proxy: never let anonymous visitors spend the server's API quota.
        AuthMiddleware::requireAuth();
        $query = trim($_GET['query'] ?? '');
        $type = $_GET['type'] ?? 'anime';

        if (empty($query)) {
            jsonError('Término de búsqueda requerido', 400);
        }

        RateLimiter::enforce('tmdb_search', 30, 60);

        $cacheKey = strtolower($type) . '_' . strtolower($query);
        $cached = self::getTmdbSearchCache($cacheKey);
        if ($cached !== null) {
            $results = $cached;
        } else {
            $results = TmdbScraper::search($query, $type);
            self::setTmdbSearchCache($cacheKey, $results, 300);
        }

        if (self::isKidsProfileActive() || self::activeMaxLevel() !== null) {
            $results = array_values(array_filter($results, fn($s) => !self::isRestrictedForActiveProfile($s)));
        }
        jsonResponse($results);
    }

    public static function getShowDetails(string $id): void {
        AuthMiddleware::requireCatalogAccess();
        try {
            $show = DbHelper::getShow($id);
            if (!$show) {
                $show = DbHelper::findShowByFolderOrTitle($id, $id);
            }
            if (!$show) {
                jsonError('Show no encontrado', 404);
            }

            if (self::isRestrictedForActiveProfile($show)) {
                jsonError('Contenido restringido por el perfil activo', 403);
            }

            $rawEpisodes = DbHelper::getEpisodesForShow($show['id']);
            $episodes = array_map([DbHelper::class, 'serializeEpisodeForClient'], $rawEpisodes);
            
            $seasons = [];
            foreach ($episodes as $ep) {
                $sNum = (int)($ep['season_number'] ?? 1);
                if (!isset($seasons[$sNum])) {
                    $seasons[$sNum] = [];
                }
                $seasons[$sNum][] = $ep;
            }

            // Own poster/banner/synopsis per season (see SeasonSync); `seasons` keeps its old shape.
            $seasonInfo = array_map([DbHelper::class, 'serializeSeasonForClient'], DbHelper::getShowSeasons($show['id']));

            // Show fields at the top level (what the clients read), plus a `show` object with the same fields for
            // older callers. The episode lists are sent once at the top level: they used to be repeated inside
            // `show` as well, so every episode travelled four times.
            $response = $show;
            $response['show'] = $show;
            $response['episodes'] = $episodes;
            $response['seasons'] = $seasons;
            $response['season_info'] = $seasonInfo;

            jsonResponse($response, 200, true);
        } catch (Throwable $e) {
            if (get_class($e) === 'ExitException' || get_class($e) === 'Exception' && $e->getMessage() === 'ExitException') {
                throw $e;
            }
            jsonError('Error interno al obtener los detalles del show', 500);
        }
    }

    public static function toggleStatus(): void {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: [];

        $showId = $data['showId'] ?? '';
        $status = $data['status'] ?? '';

        if (empty($showId) || empty($status)) {
            jsonError('showId y status requeridos', 400);
        }

        if (!in_array($status, ['airing', 'upcoming', 'finished'])) {
            if ($status === 'true' || $status === true) $status = 'airing';
            else $status = 'finished';
        }

        $success = DbHelper::updateShowStatus($showId, $status);
        if (!$success) {
            jsonError('Error al actualizar el estado del show', 500);
        }

        jsonResponse(['success' => true, 'status' => $status]);
    }

    public static function getComments(): void {
        AuthMiddleware::requireCatalogAccess();
        $showId = trim((string)($_GET['show_id'] ?? ($_GET['showId'] ?? '')));
        if (empty($showId)) {
            jsonError('show_id requerido', 400);
        }

        $show = DbHelper::getShow($showId);
        if (!$show) {
            $show = DbHelper::findShowByFolderOrTitle($showId, $showId);
        }
        if (!$show) {
            jsonError('Show no encontrado', 404);
        }

        if (self::isRestrictedForActiveProfile($show)) {
            jsonError('Contenido restringido por el perfil activo', 403);
        }

        // The viewer is optional (guests read comments too); it only decides which ones show a delete button
        $viewer = AuthMiddleware::sessionPayload(AuthMiddleware::getBearerToken());
        $comments = DbHelper::getComments(
            $show['id'],
            $viewer['username'] ?? null,
            ($viewer['role'] ?? '') === 'admin'
        );
        jsonResponse(['success' => true, 'comments' => $comments]);
    }

    /** The author (any profile of the account) or an administrator can remove a comment. */
    public static function deleteComment(string $id): void {
        $user = AuthMiddleware::requireAuth();
        $owner = DbHelper::getCommentOwner($id);
        if ($owner === null) {
            jsonError('Comentario no encontrado', 404);
        }
        $isAdmin = ($user['role'] ?? '') === 'admin';
        if (!$isAdmin && strcasecmp($owner, (string)($user['username'] ?? '')) !== 0) {
            jsonError('Solo puedes eliminar tus propios comentarios', 403);
        }
        DbHelper::deleteComment($id);
        jsonResponse(['success' => true]);
    }

    public static function addComment(?array $inputData = null): void {
        $authProfile = AuthMiddleware::requireProfile();
        RateLimiter::enforce('comment', 5, 60); // Máx 5 comentarios por minuto
        $username = $authProfile['username'];
        $profile = trim((string)($authProfile['profile_name'] ?? ($authProfile['profile_id'] ?? '')));

        if ($inputData !== null) {
            $data = $inputData;
        } else {
            $raw = file_get_contents('php://input');
            $data = json_decode($raw, true) ?: ($GLOBALS['_MOCKED_JSON_INPUT'] ?? []);
        }

        $showId = trim((string)($data['show_id'] ?? ($data['showId'] ?? '')));
        $content = trim((string)($data['content'] ?? ($data['comment'] ?? '')));
        $episodeId = trim((string)($data['episode_id'] ?? ''));

        if (empty($showId) || empty($content)) {
            jsonError('show_id y content requeridos', 400);
        }

        if (mb_strlen($content) > 1000) {
            jsonError('El comentario no puede superar 1000 caracteres', 400);
        }

        $show = DbHelper::getShow($showId);
        if (!$show) {
            $show = DbHelper::findShowByFolderOrTitle($showId, $showId);
        }
        if (!$show) {
            jsonError('Show no encontrado', 404);
        }

        if (self::isRestrictedForActiveProfile($show)) {
            jsonError('Contenido restringido por el perfil activo', 403);
        }

        if (!empty($episodeId)) {
            $ep = DbHelper::getEpisode($episodeId);
            if (!$ep || ($ep['show_id'] !== $showId && $ep['show_id'] !== $show['id'])) {
                jsonError('Episodio no encontrado para este show', 404);
            }
        }

        $comment = DbHelper::addComment($show['id'], $username, $profile, $content, $episodeId);
        jsonResponse(['success' => true, 'comment' => $comment]);
    }

    public static function searchTmdb(): void {
        AuthMiddleware::requireAdmin();
        $query = trim($_GET['query'] ?? ($_GET['q'] ?? ''));
        $type = $_GET['type'] ?? 'anime';

        if (empty($query)) {
            jsonResponse([]);
            return;
        }

        $results = TmdbScraper::search($query, $type);
        jsonResponse($results);
    }

    public static function getRandomShow(): void {
        AuthMiddleware::requireCatalogAccess();
        $isKids = self::isKidsProfileActive();
        $show = DbHelper::getRandomShow($isKids, self::activeMaxLevel());
        jsonResponse([
            'success' => true,
            'show' => $show
        ]);
    }

    public static function deleteShow(string $id): void {
        AuthMiddleware::requireAdmin();

        // The id comes from the URL (already percent-decoded by the router). "." / ".." / "x/../y" must never
        // be turned into a path: they would resolve to a whole category directory such as Anime/.
        if (!LibraryPaths::isSafeSegment($id)) {
            jsonError('Identificador de show inválido', 400);
        }

        $show = DbHelper::getShow($id);

        // Unknown id: nothing to delete. The filesystem is never searched by similarity.
        if ($show) {
            $mediaType = $show['media_type'] ?? 'anime';
            $folderPath = LibraryPaths::showDir($mediaType, $show['id']);

            if ($folderPath !== null) {
                // Delete only the selected show's canonical source directory. The library scanner imports every
                // folder containing video files, so this must happen before the database record is removed.
                if (is_link($folderPath)) {
                    // A symlinked show folder: remove the link itself, never its target.
                    if (!@unlink($folderPath) && !@rmdir($folderPath)) {
                        jsonError('No se pudo eliminar la carpeta de medios. Revisa los permisos e inténtalo de nuevo.', 500);
                    }
                } elseif (is_dir($folderPath)) {
                    $realFolderPath = LibraryPaths::resolveExistingShowDir($mediaType, $show['id']);
                    if ($realFolderPath === null) {
                        jsonError('La carpeta del show está fuera de la biblioteca; no se eliminó nada.', 403);
                    }
                    if (!LibraryPaths::deleteTree($realFolderPath)) {
                        jsonError('No se pudo eliminar la carpeta de medios. Revisa los permisos e inténtalo de nuevo.', 500);
                    }
                }
            }

            // Only remove the catalog entry after the media source is gone.
            DbHelper::deleteShow($show['id']);
        }

        jsonResponse(['success' => true]);
    }
}


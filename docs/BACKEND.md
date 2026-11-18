# Backend

PHP 8.4 sin framework sobre MariaDB/MySQL. Todo entra por `php_backend/router.php`.

## Capas

| Carpeta / archivo | Qué hace |
|---|---|
| `router.php` | Sirve los archivos de `frontend/` (o `frontend/dist/` si existe el build), `/library/*` y despacha cada ruta `/api/*` a su controlador. |
| `config.php` | Lee `.env`, valida `JWT_SECRET`, CORS y cabeceras de seguridad (`kuraSecurityHeaders()`, de donde también se genera la configuración de nginx). |
| `db.php` | Conexión PDO (`Database`) y todas las consultas (`DbHelper`). Los controladores no escriben SQL suelto. |
| `error_handling.php` | Convierte los fallos en JSON legible; con la base caída responde 503 + `Retry-After`, nunca un 500 con el mensaje del driver. |
| `middleware/` | `AuthMiddleware` (JWT, perfil activo, modo niños), `Input` (validación), `RateLimiter` (límites por dirección y por PIN). |
| `controllers/` | Un controlador por dominio: `Auth`, `Show`, `Player`, `History`, `Party`, `Calendar`, `Admin`, `AdminUsers`, `AppDownload`. |
| `services/` | Trabajo que no es HTTP: escaneo de la biblioteca, ffmpeg/ffprobe, TMDB/AniList/AniSkip, detección de intros por audio, caché de subtítulos, cola de trabajos, respaldos, migraciones. |
| `worker.php` | Proceso en segundo plano (ver abajo). |
| `scripts/` | Comandos de consola (ver [MANTENIMIENTO.md](MANTENIMIENTO.md)). |

## Rutas de la API

El detalle de cada petición y respuesta está en [android/API_CONTRACT.md](android/API_CONTRACT.md). Aquí va el mapa
completo, incluida la administración, que ese documento no cubre. La fuente de verdad es `router.php`.

| Grupo | Rutas |
|---|---|
| Sesión | `POST /api/login`, `/api/register`, `/api/logout`, `/api/account/password`, `/api/account/logout-all` |
| Estado | `GET /api/health` |
| Perfiles | `GET·POST /api/profiles`, `POST /api/profiles/select`, `DELETE /api/profiles/{id}` (o `POST /api/profiles/delete`) |
| Catálogo | `GET /api/shows`, `/api/shows/search`, `/api/shows/random`, `/api/shows/{id}`, `/api/calendar`, `/api/recommendations` |
| Episodios | `GET /api/episodes/{id}`, `/api/episodes/{id}/fonts`, `/api/episodes/{id}/fonts/{font}` |
| Reproducción | `GET·HEAD /api/stream/{id}`, `GET /api/stream/{id}/availability`, `GET /api/subtitles/{id}/{pista}` |
| Progreso | `GET·POST·PATCH /api/progress/{id}`, `GET·POST·DELETE /api/history`, `GET /api/history/continue`, `POST /api/history/mark` |
| Listas | `GET·POST /api/favorites`, `GET /api/favorites/check`, `GET·POST /api/list-status`, `GET·POST /api/ratings` |
| Usuario | `GET·POST /api/user/preferences`, `GET /api/user/stats`, `/api/user/summary`, `GET /api/notifications`, `POST /api/notifications/seen` |
| Comentarios | `GET·POST /api/comments`, `DELETE /api/comments/{id}` |
| Fiestas | `POST /api/party/create`, `join`, `leave`, `sync`, `message`, `settings`, `refresh-ticket`, `sse-ticket`; `GET /api/party/stream` (SSE), `poll`, `public-rooms` |
| App Android | `GET /api/app/android` (versión publicada), `GET /api/app/android/download` (APK) |

### Administración (`/api/admin/*`, solo administradores)

| Área | Rutas |
|---|---|
| Biblioteca | `POST scan` (o `repair-library`), `GET·DELETE staged`, `POST staged/{id}/publish`, `POST publish`, `POST import-show`, `POST /api/import` |
| Metadatos | `GET preview-tmdb`, `GET tmdb/search`, `POST scrape-show-cover`, `POST update-show-title`, `POST toggle-show-status`, `POST sync-statuses`, `POST episodes/update`, `POST shows/{id}/sync-episodes-tmdb`, `POST shows/{id}/sync-seasons` |
| Imágenes | `POST upload-logo`, `reset-logo`, `upload-show-media`, `upload-backdrop-loop`, `delete-backdrop-loop`, `upload-episode-thumb` |
| Intro y créditos | `POST save-episode-timings`, `GET·POST detect-timings`, `POST apply-timings`, `POST /api/episodes/{id}/timestamps` |
| Operación | `GET stats`, `active-streams`, `activity`, `logs`, `diagnostics`, `system`, `jobs`, `jobs/{id}`, `GET·POST backups`, `GET backups/{archivo}`, `GET display/status`, `POST display/power` |
| Usuarios | `GET users`, `POST users/{id}/disable`, `role`, `reset-password`, `logout-all`, `DELETE users/{id}` |

## Migraciones

Están en `php_backend/migrations/NNN_nombre.sql`. `MigrationManager` las aplica solas en la primera petición después de
copiar el código (o a mano con `php -r 'require "php_backend/db.php"; Database::initializeSchema();'`) y las anota por
**nombre de archivo** en `schema_migrations`.

- Para cambiar el esquema se añade un archivo nuevo con el siguiente número. Una migración ya aplicada no se edita:
  no volvería a ejecutarse.
- Hay dos archivos con el número 013 (`013_party_room_last_sync_member` y `013_users_token_version`). No es un error:
  vienen de dos ramas que se unieron y, como el registro es por nombre, ambas se aplican.

## Worker y trabajos en segundo plano

`php php_backend/worker.php` corre junto al servidor web (servicio `kurastream-worker` en Debian, servicio `worker` en
Docker). `--once` procesa lo pendiente y termina.

- Ejecuta los trabajos que encolan las peticiones lentas (escaneo de la biblioteca, sincronización de temporadas,
  respaldos). Se ven en *Admin > Operación* y en `GET /api/admin/jobs`.
- Hace las tareas periódicas: borrar salas de fiesta caducadas, limpiar la caché de subtítulos y los contadores del
  limitador, el respaldo diario de la base y la sincronización de temporadas atrasadas.
- `JOBS_MODE` decide quién hace el trabajo lento: `auto` (por defecto) lo encola solo si hay un worker vivo, así que
  con `npm run dev` y sin worker todo sigue funcionando en la misma petición; `queue` siempre encola; `inline` nunca.

## Streaming

`PlayerController` elige el camino más barato para cada episodio:

1. **Archivo directo** (MP4 compatible, o `?direct=1` desde la app Android): rangos HTTP. Detrás de nginx lo entrega
   nginx mismo con `X-Accel-Redirect`.
2. **Remux** (MKV → MP4 fragmentado, copia sin recodificar): ffmpeg en vivo. Un remux empieza en el fotograma clave
   anterior al punto pedido; `GET /api/stream/{id}/availability?start=` devuelve ese punto (`start_keyframe`) para que
   el reproductor alinee subtítulos y progreso.
3. **Transcodificación** (códec o profundidad de color que el navegador no reproduce): limitada por
   `TRANSCODE_MAX_WORKERS` y, para vídeo, por `KURA_MAX_VIDEO_ENCODES` (una a la vez por defecto: el servidor de casa
   tiene dos núcleos).

Los subtítulos y las fuentes incrustadas se extraen una vez y se guardan en la caché (`SubtitleCache`).

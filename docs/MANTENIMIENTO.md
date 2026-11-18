# Mantenimiento

Lo que hay que saber para el día a día: comandos, la detección de intros y créditos, la versión de assets, las pruebas
y el CI. La instalación y los respaldos están en [deploy/README.md](../deploy/README.md).

## Comandos

| Comando | Para qué |
|---|---|
| `npm run dev` | Servidor de desarrollo (`php -S`) en el puerto 3000. Usa el PHP de `.tools/php` si existe, o el del sistema. |
| `npm run build` | Build de producción de la web en `frontend/dist/` (archivos con hash, minificados). Si esa carpeta existe, el servidor la sirve en lugar de las fuentes; `KURA_USE_DIST=0` fuerza las fuentes. |
| `npm test` | Suite de PHP. |
| `npm run lint` | ESLint. |
| `npm run test:e2e` / `npm run test:e2e:dist` | Playwright contra las fuentes / contra el build. |
| `php php_backend/worker.php [--once]` | Worker en segundo plano (ver [BACKEND.md](BACKEND.md)). |
| `php php_backend/scripts/sync_seasons.php [--all] [--show="X"] [--force] [--intros-only]` | Pósters y fondos por temporada (TMDB + AniList) e intros de AniSkip. Necesita internet. |
| `php php_backend/scripts/enrich_metadata.php` | Vuelve a pedir a TMDB la sinopsis y las portadas de todo el catálogo. |
| `php php_backend/scripts/print_security_headers.php > deploy/nginx/security-headers.conf` | Regenera las cabeceras de nginx después de tocar `kuraSecurityHeaders()`. Una prueba falla si se olvida. |
| `scripts/restore_backup.sh <respaldo.sql.gz> --yes` | Restaura un respaldo (antes guarda la base actual). |
| `scripts/debian_setup.sh` | Instalación completa en Debian/Ubuntu. |
| `node scripts/generate_app_release.mjs <apk>` | Escribe `app-release.json` junto al APK para que el servidor muestre versión y notas. |
| `node scripts/check_vulnerable_deps.mjs [--gradle <archivo>]` | Busca vulnerabilidades conocidas (osv.dev) en las dependencias npm y Android. |

## Intros y créditos ("Saltar intro")

Cada episodio guarda el inicio y fin de su opening y de sus créditos, con el origen del dato (`intro_source`,
`outro_source`): `manual` (lo puso un administrador), `chapters` (capítulos del archivo), `aniskip`, `audio` o `none`.
Lo que puso un administrador o viene de los capítulos **nunca** se reemplaza automáticamente.

El servidor de casa no tiene internet y es demasiado débil para decodificar audio, así que el trabajo pesado se hace
desde un PC que tenga internet y una copia de la biblioteca:

```bash
KURA_SSH_PASS=... python scripts/audio_intros_from_pc.py [--show "Yuru Camp"] [--force] [--no-audio] [--no-aniskip]
```

1. El servidor vuelca el estado de episodios y temporadas (`php_backend/scripts/intro_state.php dump`).
2. El PC consulta AniSkip y compara el audio de episodios vecinos con ffmpeg + Chromaprint
   (`php_backend/scripts/audio_intros_local.php`): corrige los tiempos de AniSkip que no coinciden con el archivo y
   rellena los que faltan.
3. El servidor guarda solo los tiempos que cambiaron (`intro_state.php apply`).

Variables: `KURA_SSH_HOST`, `KURA_SSH_USER`, `KURA_SSH_PASS` (o una llave SSH), `KURA_APP_DIR`, `KURA_LIBRARY`.
Necesita `paramiko`. Con `--no-audio` no hace falta la biblioteca en el PC.

Para corregir un episodio a mano: *Admin > Intro y créditos*.

## Versión de assets

Las fuentes de la web llevan una versión (`?v=2026.10.28-noche`) para que el navegador y el service worker no mezclen
archivos viejos con nuevos. **Si cambias cualquier archivo de `frontend/`, súbela en todos estos sitios a la vez**:

- `frontend/index.html` (cada `?v=`)
- `frontend/sw.js` (`CACHE_NAME` y la lista de archivos)
- `frontend/js/main.js` y `frontend/js/features/player/player_controller.js` (el `import` de `player.js?v=`)
- `tests/test_pwa_docker_security.php` y `tests/e2e/pwa.spec.js`

El build (`npm run build`) no depende de esto: pone un hash del contenido en cada nombre de archivo.

## Publicar una versión de la app Android

1. Sube `versionCode` y `versionName` en `android/app/build.gradle.kts`.
2. Compila (`android\gradlew.bat assembleDebug`, o el APK firmado que genera el CI al unir a `main`).
3. Copia el APK a la raíz del servidor como `KuraStream.apk` (o `KuraStream-debug.apk`) junto con su
   `app-release.json`. La web (`#/app`) y la actualización dentro de la app lo toman de ahí.

Más detalle en [android/README.md](../android/README.md).

## Pruebas

```bash
npm test                                             # PHP
npx eslint frontend --rule '{"no-undef":"error"}'    # el config no activa no-undef
node tests/ui_catalogue_rendering.mjs
node tests/ui_review_regressions.mjs
npm run test:e2e
android\gradlew.bat testDebugUnitTest lintDebug      # y después: gradlew --stop
```

- **Sin base de datos**, cerca de la mitad de las suites de PHP se saltan ("MySQL offline"). Para ejecutarlas hace
  falta una base cuyo nombre termine en `_test` (`DB_NAME=kurastream_test npm test`); el runner se niega a usar
  cualquier otra porque las pruebas crean y borran usuarios, series y salas.
- **Pruebas E2E de Playwright** (`npm run test:e2e` / `npm run test:e2e:dist`): usan por defecto `DB_NAME=kurastream_test`,
  rechazan cualquier base que no termine en `_test` (sin excepciones, ignorando `KURA_ALLOW_NON_TEST_DB`) y nunca
  reutilizan servidores en ejecución (`reuseExistingServer: false`) para no alterar bases de datos de desarrollo o producción.
- **En Windows** fallan tres suites aunque el código esté bien, porque dependen de Linux: `test_db_outage`,
  `test_nginx_deploy` y `test_subtitle_cache` (usan `bash`, rutas `/srv/...` y un `PATH` con `:`). El resultado que
  cuenta para ellas es el del CI.
- Las pruebas nuevas de PHP van en `tests/test_*.php` y se registran en `tests/run_all_tests.php`.

## CI (GitHub Actions)

`.github/workflows/ci.yml` corre en cada push a `main`, `feat/*`, `feature/*` y `refactor/*`:

- **test**: ESLint, pruebas de interfaz en Node, Playwright (fuentes y build), la suite de PHP con MySQL real, build de
  Docker con prueba de humo detrás de nginx, y capturas de pantalla. El paso final *Verify All Test Suites Passed*
  es el que marca el fallo y resume qué parte falló.
- **Android Native CI**: pruebas unitarias, vulnerabilidades conocidas en las dependencias, lint, APK debug y release
  (con una llave desechable).
- **Android Release APK (signed)**: solo en `main` y solo si existen los secretos `KURA_KEYSTORE_*`.

`.github/workflows/security.yml` busca credenciales con Gitleaks.

Cuando el paso de vulnerabilidades falla por una dependencia transitiva (una que el proyecto no pide directamente),
se fija la versión corregida con un bloque `constraints` en `android/app/build.gradle.kts`.

## Qué no se sube al repositorio

`.env`, `apikeys.txt`, la biblioteca (`library/`), los APK, los respaldos (`backups/`) y los scripts de instalación de
un solo uso con contraseñas dentro (están listados en `.gitignore`). Los volcados de la base de datos contienen los
hashes de las contraseñas y los PIN de la familia: tampoco deberían estar en un repositorio público.

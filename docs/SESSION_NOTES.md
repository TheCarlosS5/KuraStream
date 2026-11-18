# Bitácora de continuidad — KuraStream

## 2026-11-17 — continuación de ClaudeCLI con Codex

Se retomó la sesión local de ClaudeCLI `3463de54-3146-42c4-9943-1d716adb22ae`, interrumpida por límite de uso mientras ajustaba las películas en Android. Se conservaron sus cambios sin confirmar: fichas y reproductores para películas, estados de emisión y sincronización de temporadas.

### Decisiones expresas del usuario

- Web: toda portada ausente o que falle debe mostrar el logo KS real de KuraStream.
- Android: conexión automática a `https://kurastream.online`, sin configuración de dominio ni botón para cambiarlo.
- Excepción exclusiva para desarrollo, implementación y corrección: se puede apuntar silenciosamente al servidor local al compilar. No añadir paneles ni opciones visibles para hacerlo. Las versiones de producción conservan siempre el dominio público.
- Registrar los cambios y conservar estas decisiones para próximas sesiones. También están en `AGENTS.md`, que deben leer los agentes del proyecto.

### Implementación

- `frontend/assets/illustrations/{poster,backdrop}_placeholder.svg`: logo KS existente incrustado en ambas imágenes; no requiere descargar una segunda imagen.
- `frontend/js/main.js`: manejo central de errores de imágenes, primero intenta portada alternativa del hero y después el reemplazo KS; añade cobertura a historial y recomendación aleatoria y corrige portada vacía de populares.
- `php_backend/router.php`: devuelve el mismo reemplazo KS a los consumidores de `/api/placeholder-poster`.
- `frontend/index.html`, `frontend/sw.js`, `frontend/js/features/player/player_controller.js`, `tests/test_pwa_docker_security.php` y `tests/e2e/pwa.spec.js`: versión de assets y caché sincronizada con `main.js` para actualizar instalaciones PWA.
- `android/app/src/main/java/com/kurastream/app/core/network/KuraServer.kt`: configuración única del servidor incorporado en la compilación.
- `android/app/src/main/java/com/kurastream/app/core/preferences/KuraPreferencesDataSource.kt`: dominio fijo, migración de instalaciones anteriores y rechazo de cambios a dominios distintos.
- `android/app/src/main/java/com/kurastream/app/MainActivity.kt`: inicio directo en login/perfiles/inicio; descarta la sesión de un servidor anterior al migrar.
- `android/app/src/main/java/com/kurastream/app/navigation/AppNavGraph.kt` y `feature/settings/SettingsScreen.kt`: elimina la ruta de configuración de servidor y su tarjeta de ajustes.
- `android/app/build.gradle.kts`: dominio público por defecto; override local exclusivamente `debug` con la propiedad Gradle `KURA_DEV_SERVER_URL`.

### Continuación de películas y pruebas

- Se conservaron los cambios de Claude en `frontend/css/catalog.css`, `frontend/player.js`, `php_backend/services/LibraryScanner.php`, `php_backend/services/SeasonSync.php`, `tests/test_season_sync.php`, `android/.../feature/player/PlayerScreen.kt` y `android/app/src/main/res/values/strings.xml`: presentación de películas y estados de emisión.
- `android/.../feature/detail/ShowDetailScreen.kt`: se completó la ficha para poder volver a reproducir una película vista y usar «Película» en la fila, también para archivos antiguos titulados «Capítulo 1».
- `frontend/js/main.js`: las etiquetas accesibles de películas usan el título de la película en lugar de «Capítulo 1».
- `tests/ui_catalogue_rendering.mjs`: pruebas de etiquetas de películas, portada rota y secuencia fondo → portada → KS sin bucles.
- `tests/e2e/artwork_fallback.spec.js`: pruebas reales en navegador de portadas ausentes y 404 para anime/películas, y miniaturas anchas.
- `android/.../core/preferences/FixedServerPreferencesTest.kt`: instalación nueva, migración desde otro servidor, conservación de sesión del servidor correcto y rechazo de dominios distintos.

### Desarrollo local sin interfaz de dominio

Desde `android/`, compilar con `./gradlew.bat assembleDebug -PKURA_DEV_SERVER_URL=http://127.0.0.1:3000`. En un teléfono por USB, preparar `adb reverse tcp:3000 tcp:3000`; un emulador puede usar `http://10.0.2.2:3000`. Sin esa propiedad, incluso `debug` conecta a `https://kurastream.online`. `release` ignora la propiedad de desarrollo. No guardar la propiedad en archivos versionados ni distribuir un APK local como versión pública.

### Verificación y entrega

- Web: ESLint (`no-undef`), build y `node tests/ui_catalogue_rendering.mjs` aprobados.
- Navegador: 2/2 pruebas aprobadas, escritorio Chromium y móvil Pixel 5; logo revisado visualmente en `.artifacts/ks-fallback-chromium.png`.
- PHP: `php_backend/router.php` sin errores de sintaxis. `npm test`: 55 aprobadas, 39 omitidas por MySQL no disponible y 12 fallidas por exigir una base desechable `_test`; estas últimas no llegaron a verificar su comportamiento funcional. `test_season_sync.php` y `test_pwa_docker_security.php` aprobaron.
- Android: `assembleDebug testDebugUnitTest lintDebug` aprobados en la comprobación final; 179 pruebas, cero fallos y cero omitidas. Daemon detenido al terminar. APK con dominio público: `android/app/build/outputs/apk/debug/app-debug.apk`.
- Verificado con `generateDebugBuildConfig generateReleaseBuildConfig -PKURA_DEV_SERVER_URL=http://127.0.0.1:3000`: debug genera URL local y release genera `https://kurastream.online`. Después se recompila sin override para entregar APK con dominio público.
- No se ha desplegado al servidor Debian; las reglas del repositorio prohíben operarlo desde esta tarea. No se ha instalado ni verificado esta compilación en el teléfono físico.


## 2026-11-17 — actualizaciones Android, reproducción y estados de emisión

- Actualizaciones: `MainActivity.kt` consulta al abrir o volver a primer plano y, con la app visible, cada 15 minutos. `AppUpdateViewModel.kt` y `UpdateDialog.kt` mueven el aviso fuera de `HomeScreen.kt` y `HomeViewModel.kt`. El aviso espera a que la persona salga del reproductor. «Más tarde» silencia esa versión durante la sesión.
- Publicación: `KuraApiService.kt` consulta el endpoint público sin credenciales y pide datos frescos. `AppInfoMapping.kt` acepta una versión superior marcada como `release`, con SHA-256 válido y la ruta de descarga oficial. `AppUpdateRepository.kt` verifica huella, paquete y código de versión del APK antes de entregarlo al instalador de Android. El instalador valida la firma y pide confirmación. `android/README.md` conserva el proceso de publicación del APK firmado y sus metadatos.
- Reproducción web: `frontend/player.js` espera la nueva fuente antes de invocar reproducción, invalida consultas obsoletas al cambiar o cerrar el video, cancela reintentos al recuperarse y recarga la fuente al reintentar. Las pistas preparadas viajan con su parámetro de audio y los videos conocidos de más de 8 bits pasan por el servidor. Se sincronizaron las referencias y pruebas de caché con `2026.11.17-playback`.
- Reproducción Android: `PlayerViewModel.kt` reconoce el 503 por el código HTTP y limita la espera del reintento a un intervalo de 1 a 60 segundos. Conserva posición y pistas al volver a pedir el stream.
- Catálogo: `SeasonSync.php` recalcula el estado de la serie y de sus temporadas. Si AniList todavía indica emisión pero la fecha completa del final ya pasó, trata ese bloque como terminado. Una continuación anunciada se muestra como «Próximamente» mientras no haya una temporada activa. `tests/test_season_sync.php` cubre los casos de Mushoku Tensei y Grand Blue. En producción queda pendiente desplegar y volver a sincronizar ambas fichas desde administración o con `php php_backend/scripts/sync_seasons.php --show=<id-del-catálogo> --seasons-only`.
- Pruebas: `AppInfoMappingTest.kt`, `tests/e2e/player_seeking.spec.js`, `tests/e2e/episode_audio_selection.spec.js` y `tests/e2e/prepared_audio.spec.js` cubren metadatos, fuente antes de reproducir, audio preparado y decisión de formato. Las pruebas PHP de rutas, videos dañados, reproducción real y audio preparado pasaron contra MariaDB local desechable.
- Recomendación: conservar Android en el mismo repositorio mientras comparta API, decisiones de streaming y publicación con el backend. El APK ya se puede compilar, firmar y versionar por separado con el trabajo de CI de Android.
- Verificación final: 106 pruebas PHP aprobadas en MariaDB desechable, 179 pruebas Android aprobadas con build debug y lint, y 8 pruebas de reproducción en Chromium de escritorio y móvil. También pasaron el build web, ESLint y las regresiones de catálogo.
- El script estático opcional de contratos Android aún marca dos discrepancias que ya existían en HEAD: espera un SVG de marca sustituido por PNG y compileSdk 37 en un proyecto que compila con 36. Sus comprobaciones de reproducción sí pasaron.
- El aviso de actualización y el nuevo APK firmado quedan pendientes de verificación en un teléfono. No se desplegó ni se cambió la base del servidor público.


## 2026-11-17 — segunda revisión de arranque y saltos

- `frontend/player.js`: el detalle y la posición de reanudación se piden en paralelo. El historial completo pasa a después del primer fotograma disponible o al abrir el panel de episodios. Se cancelan consultas al salir del reproductor y cuando un salto reemplaza la fuente pendiente. La consulta de disponibilidad tiene un límite de 2,5 segundos antes de pedir la transmisión en el punto original. Un fotograma de referencia ausente ya no se interpreta como el segundo cero. Las referencias y pruebas de caché usan `2026.11.17-player-startup`.
- `android/.../feature/player/PlayerViewModel.kt`: conexión a Media3, ficha y reanudación avanzan en paralelo. Se entrega el punto de inicio al preparar el archivo y se evita procesar callbacks del archivo anterior o reiniciar por un reintento superado. Un salto nuevo invalida la búsqueda del desplazamiento anterior. El guardado conserva la prioridad del progreso local pendiente.
- `tests/e2e/player_seeking.spec.js`: reproduce un MP4 real y verifica el tiempo del video tras el salto. Retiene la consulta de historial hasta que el video se solicita, prueba reanudación a 15 segundos sin fotograma informado y comprueba que el video se pide cuando la consulta de disponibilidad queda sin respuesta.
- `android/.../feature/player/PlayerStartupTest.kt`: retiene la conexión al reproductor y comprueba que ya se pidieron el episodio, la serie y la posición antes de resolverla.
- Web verificada en Chromium de escritorio y móvil con ocho pruebas de reproducción, ESLint, compilación, pruebas de catálogo y versión de caché PWA.
- La latencia hasta el primer fotograma en un teléfono Android físico y en producción sigue sin medirse. No se desplegaron estos cambios.
- Android verificado con `assembleDebug testDebugUnitTest lintDebug` en la compilación final. Pasaron 180 pruebas y se detuvo Gradle. El APK de pruebas con el dominio público quedó en `android/app/build/outputs/apk/debug/app-debug.apk`.


## 2026-11-17 — revisión general antes de publicar y reloj de subtítulos

- `php_backend/controllers/PlayerController.php`: el diagnóstico de disponibilidad distingue entre copia desde un fotograma de referencia y conversión exacta. Al convertir con un salto, codifica también el audio para evitar que paquetes de un tramo anterior desplacen el reloj. Las variantes preparadas seleccionan su única pista por orden local, sin reutilizar el índice del contenedor original.
- `frontend/player.js`: usa la posición real del fotograma para copia, la posición solicitada para conversión exacta y pide un corte exacto si falta un reloj comprobable. Vuelve a sincronizar el renderizador ASS en los eventos de salto y metadatos. Se coordinó la versión de caché `2026.11.17-playback-clock` con el shell y sus pruebas.
- Android: `CatalogRepository.kt`, `KuraApiService.kt`, `KuraDtos.kt` y `PlayerViewModel.kt` aplican el mismo contrato de reloj. La consulta de disponibilidad usa el ticket de la sala cuando corresponde. Al generar subtítulos, Android resta el comienzo real del fragmento.
- La prueba HTTP de `tests/test_stream_failures.php` comprueba con FFmpeg y FFprobe que un salto exacto no añade audio anterior, y que una pista preparada conserva audio al convertir. También pasaron las pruebas de ASS, fotogramas de referencia, subtítulos internos y externos, y rutas de reproducción preparadas.
- `tests/e2e/player_seeking.spec.js` comprueba el subtítulo dibujado en el lienzo real al avanzar y retroceder, además del corte exacto bajo respuesta demorada o incompleta. Se ajustaron selectores de las pruebas generales al catálogo y calendario actuales. La prueba Android de reintento de progreso espera la primera entrega fallida antes de simular el regreso de la red.
- Para publicar esta revisión, mantener juntos el cambio de servidor y el de la web. La medición en un teléfono Android y la comprobación del APK firmado siguen pendientes. No se ha desplegado.
- Verificación web y servidor: 13 pruebas Chromium aprobadas entre escritorio y móvil, con una omisión deliberada del recorrido exclusivo de escritorio en móvil. Incluye subtítulos dibujados antes y después de ambos saltos, selección de audio, opciones del reproductor, progreso y Watch Party. La suite completa PHP aprobó las 106 pruebas con MariaDB local desechable. También pasaron ESLint, compilación web y regresiones de catálogo.
- Verificación final de Android: `assembleDebug testDebugUnitTest lintDebug` pasó con 180 pruebas, incluida la verificación reproducible del reintento de progreso. El archivo de prueba es `android/app/build/outputs/apk/debug/app-debug.apk`. Gradle quedó detenido.

## 2026-11-17 — preparación multimedia en la PC

- El acceso directo `C:/Users/Admin/Desktop/KuraStream - Procesar y enviar.lnk` abre `processing/start-station.ps1`. La estación activa `KURA_ALLOW_MEDIA_PROCESSING=1` en su propio proceso para convertir video, preparar las pistas de audio, extraer subtítulos y fuentes, y enviar el paquete a Debian.
- `php_backend/config.php`, `docker-compose.yml`, las rutas de reproducción y administración, y el worker mantienen apagadas las operaciones multimedia en el receptor. Debian verifica y publica los paquetes, entrega el video por rangos y sirve las pistas, los subtítulos y las fuentes preparados. Los intentos de conversión durante la reproducción reciben `MEDIA_PREPARATION_REQUIRED`. Los títulos antiguos que necesiten preparación se procesan y se reenvían desde la PC.
- `frontend/player.js` y `PlayerViewModel.kt` retiran el pedido automático de conversión exacta cuando no se confirma el reloj. Los saltos de los MP4 preparados permanecen locales al reproductor. Android reserva el respaldo H.264 para el servidor local de desarrollo. La versión web de caché es `2026.11.17-station-playback`.
- En `AGENTS.md` y `deploy/README.md` queda registrada la regla para próximas sesiones. Esta revisión se realiza en el repositorio local.
- Pasaron 106 pruebas PHP con MariaDB local desechable y ocho pruebas del reproductor en Chromium de escritorio y móvil. La prueba HTTP del receptor comprobó rangos, audio preparado y rechazo de conversiones sin invocar FFmpeg ni FFprobe. También pasaron la compilación web, ESLint, las regresiones del catálogo y la comprobación de sintaxis y ruta del acceso directo.
- En Android pasaron `assembleDebug testDebugUnitTest lintDebug` y las 180 pruebas unitarias. Gradle quedó detenido.
- Quedan pendientes el ensayo con Docker en Linux, un envío real a Debian y la reproducción en un Android físico. Esta revisión no se desplegó.
- Comprobación posterior de conexión desde la PC. SSH de la estación respondió con la ayuda del receptor de paquetes. `https://kurastream.online/api/health` devolvió HTTP 200 con la base de datos conectada y el almacenamiento legible. La comprobación fue de solo lectura.

## Publicación web y Android 2.9.0

- La revisión para `main` reúne el código, la documentación y las pruebas. El volcado de la base local queda fuera de la publicación y de su historial nuevo. Android reserva el código de versión 15 para un APK de producción firmado.

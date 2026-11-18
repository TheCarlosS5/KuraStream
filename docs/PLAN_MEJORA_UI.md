# Plan de mejora UI/UX (17-11-2026)

Revisión hecha en local (MariaDB aislada + `php -S`, recorrido con Playwright en 1440 px y 390 px).
Objetivo: que la familia *quiera* usar KuraStream. Pulido = claridad, jerarquía, consistencia y
estados bien resueltos (cargando, vacío, error), **no** animaciones exageradas.

## Estado verificado

- APIs probadas de punta a punta desde la interfaz: login, registro, perfiles, catálogo, ficha,
  calendario, Mi Lista, valoración, estado de lista, marcar visto, comentarios (crear/borrar),
  escaneo admin, streaming (remux MKV), progreso, crear sala de fiesta. Sin errores 4xx/5xx.
- `npm test` con base `_test`: 106/106. ESLint, build y `ui_catalogue_rendering` en verde.
- Ya corregido en `claude/ui-ux-2026-11-17`: reparto de voces (6 principales + "Ver reparto
  completo", encima de los comentarios), admin pasa por "¿Quién está viendo?", calendario con
  estado de carga, miniaturas rotas con placeholder, "Marcar como visto" ya no tapa la sinopsis.

## Reglas comunes para cada paquete (además de `AGENTS.md`)

1. Trabaja **solo** en los archivos de tu paquete. Si necesitas tocar otro, que sea un hunk pequeño.
2. **No subas la versión de assets** (`?v=`, `CACHE_NAME`): la sube el integrador una sola vez.
3. Sin `<script>` inline, sin atributos `on*`, sin CDNs ni fuentes externas (CSP estricta).
4. Sin reemplazos masivos ni reformateo. LF. Comentarios en inglés, interfaz en español.
5. Animaciones: solo transiciones cortas (≤ 200 ms) de opacidad/color; respeta
   `prefers-reduced-motion` y el modo "Ligero" (`perf_mode`).
6. Móvil primero: comprueba 390 px y 1440 px. Objetivos táctiles ≥ 40 px.
7. Verifica antes de terminar: `npx eslint frontend --rule '{"no-undef":"error"}'`, `npm run build`,
   `node tests/ui_catalogue_rendering.mjs`, `npm test`. **No lances Gradle** salvo el paquete Android.
8. Haz commit en tu rama con un mensaje claro y resume qué cambiaste y qué no pudiste verificar.

## Paquetes

### P1 · Temas y personalización (`tokens.css`, nuevo `js/core/theme.js`, sección Ajustes)
- Selector de tema en *Ajustes > Este dispositivo*: **Oscuro** (actual), **Medianoche** (negro OLED),
  **Claro** y **Automático** (sigue `prefers-color-scheme`). Color de acento elegible (5-6 colores).
- Todo vía variables CSS en `:root[data-theme=...]` / `[data-accent=...]`; nada de colores fijos
  nuevos. Aplicar el tema antes del primer pintado (en `js/boot/`, sin script inline) para evitar
  parpadeo. Guardar en `localStorage` con try/catch.
- Revisar contraste AA del tema claro en catálogo, ficha, reproductor (el reproductor sigue oscuro).

### P2 · Ficha de anime (`renderShowDetail` y estilos de la ficha en `catalog.css`)
- Cabecera con fondo (backdrop difuminado y degradado) cuando existe; sin backdrop, fondo neutro.
- Botón principal claro: "Reproducir T1:E1" / "Continuar T1:E5 · 12 min" según el progreso.
- Lista de episodios en móvil: título completo en 2 líneas (hoy se corta a 1), miniatura más
  pequeña, progreso visible. Selector de temporada que parezca un selector (hoy es una píldora).
- Sinopsis de episodio sin traducir: si no hay texto en español, no mostrar el inglés a medias;
  mostrar "Sin descripción en español" atenuado o la sinopsis en un `<details>` "Ver en inglés".
- Barra "Populares" en móvil: tarjetas horizontales compactas, no una lista larga al final.

### P3 · Inicio y catálogo (`initCatalogView`, toolbar de filtros, tarjetas, hero)
- Filtros: hoy hay dos filas con dos "Todos" y estado mezclado con orden. Rediseñar en
  **Estado** (chips) · **Ordenar** (select) · **Género** (select o chips con scroll), una sola fila
  en escritorio y desplazable en móvil.
- Insignia de nota: la estrella hueca parece un botón de favorito. Estrella rellena pequeña y
  número con la tipografía normal (hoy monoespaciada).
- Filas tipo "Continuar viendo", "Nuevos capítulos", "Porque viste X" (ya existe
  `/api/recommendations`) antes del catálogo completo, con scroll horizontal y flechas en
  escritorio.
- Hero sin backdrop: usar el póster ampliado y difuminado en lugar de un fondo vacío.
- Esqueletos de carga coherentes en tarjetas (sin brillo exagerado).

### P4 · Watch Party y Calendario (`js/modules/party.js`, modal de fiesta, `loadCalendarView`)
- El código real es `KURA-` + 24 hex, pero el placeholder dice `KURA-9X2F`. Lo principal debe
  ser **compartir enlace** (copiar / Web Share API) y pegar enlace o código; aceptar el enlace
  completo en el campo y extraer el código.
- Prefijar "Tu nombre o apodo" con el nombre del perfil activo.
- Crear sala: si se abre desde una ficha o el reproductor, preseleccionar ese episodio; el select
  agrupado por anime/temporada.
- Calendario: las portadas de AniList salen vacías en la tabla; revisar `loading`/tamaño.
  En móvil la tabla debe convertirse en tarjetas. Los días ya pasados de la semana muestran 0
  (la API solo trae desde hoy): indicarlo ("Ya emitidos") o pedir la semana completa.

### P5 · Perfiles, primera visita y estados vacíos (selector de perfiles, auth modal, vacíos)
- "¿Quién está viendo?": avatares con imagen predefinida o color, tamaños táctiles, editar
  perfil en línea; el perfil infantil marcado claramente.
- Usuario sin perfil elegido navegando como "Invitado": tras login siempre pasar por el
  selector; en Ajustes no debe aparecer "Invitado" si hay sesión.
- Modal de login/registro: mensajes de error claros, mostrar/ocultar contraseña, Enter envía.
- Estados vacíos de Mi Lista, Historial, Estadísticas y búsqueda: ilustración existente + acción
  útil ("Explorar catálogo").
- Notificaciones (campana): lista legible, marcar como vistas, enlace al episodio.

### P6 · Android: logo de la web (`android/` únicamente)
- Icono de la app = logo de la web (`frontend/assets/branding/brand_mark.svg`, `icon-512.png`):
  icono adaptativo (`mipmap-anydpi-v26` con foreground/background), icono monocromo (Android 13),
  `roundIcon`, y splash (`SplashScreen` API) con el logo.
- Logo en la pantalla de conexión/login y en la barra superior en lugar de solo texto.
- Verificar con `android\gradlew.bat assembleDebug testDebugUnitTest lintDebug` y `gradlew --stop`.

## Resultado de la ronda (integrado en `claude/ui-ux-2026-11-17`)

Los seis paquetes se hicieron con `agy` (Gemini 3.8 Flash high) en worktrees propios y se revisaron
antes de integrarlos. Cambios del integrador sobre lo entregado:
- P6: el icono adaptativo, el splash, el logo de la app y el de notificaciones usaban el kanji 蔵;
  se regeneraron desde `icon-512.png` (el "KS" de la web).
- P1: el tema por defecto es **Oscuro** ("Automático" queda como opción); `theme.js` en `sw.js`;
  la nota de los pósters se leía mal en el tema claro.
- Rechazado (P1 y P4): forzar `DB_NAME=kurastream_test` en `tests/run_all_tests.php`, porque haría
  correr las suites de BD con las credenciales de `.env` contra el servidor real.
- Rechazado (P4): ampliar `img-src` a `*.anilist.co`; las portadas vienen de `s4.anilist.co`.
- `tests/ui_review_regressions.mjs` carga las funciones auxiliares nuevas.

Verificado: ESLint, build, `ui_catalogue_rendering`, `ui_review_regressions` (13/13),
`ui_admin_health`, `test_frontend_build`, `npm test` con BD `_test` (106/106), Android
`assembleDebug testDebugUnitTest lintDebug`, y recorrido con Playwright (1440 px, 390 px, tema claro)
sin errores de consola ni de API. Ya fallaban antes de esta ronda y siguen igual:
`test_browser_subtitle_cache.mjs`, `test_browser_font_cache.mjs`, `test_audio_normalization.mjs`.
No probado: el icono en un móvil real; una fiesta con dos personas (`php -S` en Windows no lo permite).

## Siguiente ronda sugerida
- Tema claro: el fondo de reserva del hero es oscuro; hacer uno claro. "Watch Party" (verde) en la
  barra tiene poco contraste en claro.
- La detección de sinopsis en inglés deja pasar algunos textos (p. ej. New Game, ep. 8).
- El botón "Reproducir T2:E1" debería saltar episodios "No disponible".
- Subir la versión de la app Android (`versionCode`/`versionName`) y publicar el APK con el icono nuevo.

## Pendiente de backend / datos (no UI, para otra ronda)
- `cast_members` guarda nombres japoneses con escape doble (`\\u5c71...`) en algunos títulos;
  el JSON se decodifica bien en la web, pero conviene normalizar al guardar y preferir el nombre
  romanizado de TMDB (`original_name` vs `name`).
- Sinopsis de episodios en inglés: pedir a TMDB `es-ES`, luego `es-MX`, y solo entonces inglés.
- `frontend/js/modules/catalog.js` no lo importa nadie (tiene `onclick` inline): borrarlo junto
  con su entrada en `sw.js` y `tests/ui_review_regressions.mjs`.
- `php -S` en Windows atiende una petición a la vez: una fiesta con SSE bloquea a los demás.
  Para probar fiestas con dos personas usar Docker/Linux.

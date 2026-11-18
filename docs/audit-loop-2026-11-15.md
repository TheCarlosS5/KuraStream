# Auditoría continua: 15 de noviembre de 2026

Rama: `codex/audit-loop-2026-11-15`, desde `0bff915`.
Codex reproduce y revisa; los trabajadores de `agy` usan
`gemini-3.8-flash-high` con `--effort high`.

## Estado al 16 de noviembre

**Revisión posterior de preparación para producción:** corrección de empaquetado
`9d6c0eb`, 99/99 PHP, 81 pruebas web aprobadas con una omisión prevista y 3/3
del build actual. Sin agentes/pruebas activos. El veredicto sigue pendiente
de validación Linux y operativa, descrita en [ESTADO_PRODUCCION.md](ESTADO_PRODUCCION.md).
No se ha publicado ni desplegado esta revisión.

Última corrección: intercambio de intros PC → Linux (`fb9864e`), con
**99/99 suites PHP** aprobadas en la ronda 11 y salida 0. También quedaron
verificados el rechazo de modos contradictorios de traducción
(`cacca56`, ronda 10: **96/96 PHP**, salida 0), campos omitidos de perfil (`438611a`,
`9f485d9`), selección de subtítulos (`d7b9be3`), conversiones (`7b863ef`) y
revalidación del texto (`3f2b146`). Pasan **96 suites PHP** y **6 pruebas web**
de autenticación/perfiles tras esos cambios, además de las **12 pruebas web** de PWA y
reproducción, y **3 del build** con assets `audit4`. Los 6 casos de perfiles
de la ronda anterior también pasan. Android completó sus tres verificaciones.

La creación de enlaces simbólicos no estuvo disponible en este Windows;
ese subcaso se omite expresamente. Los resultados siguientes conservan el
orden histórico de las iteraciones. El ciclo se detiene por petición del usuario.
El bloque de caché está incorporado. El punto de relevo se encuentra en
[CONTINUAR_AUDITORIA.md](CONTINUAR_AUDITORIA.md).
El fallo posterior de selección y respuestas de recurso ausente también quedó
incorporado y verificado; no hay agentes ni pruebas pendientes de este bloque.
La ronda de campos omitidos y la posterior de opciones de traducción están
incorporadas y comprobadas. Atlas terminó la revisión del diseño de estaciones;
el pipeline completo sigue pendiente. No hay agentes ni verificaciones
pendientes de esos bloques.

**Ronda cerrada:** importación validada/transaccional de intros, publicación
segura de resultados y exportación de fechas renovadas. Vega `40334`/`49924`
y Atlas `61567`/`78125` terminaron. Las 99/99 sí cubren estos cambios; los seis
archivos conservaron sus hashes. No quedan agentes ni pruebas pendientes.
MariaDB desechable sigue en `33316`: su usuario no dispone de `SHUTDOWN`; no
se forzó su cierre ni se probaron otras credenciales. Meta en pausa solicitada.

## Entorno de comprobación

- MariaDB portátil del proyecto, en una instancia desechable vinculada a
  `127.0.0.1:33316`, base `kurastream_audit_test`.
- Datos y trazas locales en `.artifacts/` (ignorados por Git).
- Sin acceso al servidor Debian ni a la BD de la aplicación.
- La primera verificación Android se detuvo antes de compilar: la ruta local
  del SDK no existía. Se instaló el SDK oficial de Google bajo `.tools/`, se
  actualizó `android/local.properties` (ignorado) y se repitió Gradle; la
  compilación y sus tres verificaciones finalizaron correctamente; los
  daemons de Gradle se detuvieron al terminar.

## Primera pasada

- PHP sin MySQL: 40 suites pasan, 39 omitidas, 3 fallan (82 en total).
- PHP con la BD desechable: 65 suites pasan, 17 fallan (82 en total).
  Varios fallos HTTP apuntan a extensiones/configuración ausentes en procesos
  PHP hijos; se deben volver a comprobar tras corregir el arranque.
- ESLint de `frontend`, build y `ui_catalogue_rendering.mjs`: salida 0.
  La prueba de catálogo imprime un error interno del doble DOM
  (`favIcon.setAttribute`); queda pendiente revisar esa cobertura.

## Hallazgos reproducidos

| Hallazgo | Evidencia previa al arreglo | Estado |
| --- | --- | --- |
| Playwright puede usar la BD de la aplicación y reutilizar su servidor | `DB_NAME` predeterminado `kurastream`; `reuseExistingServer` activo fuera de CI | Corregido y verificado: `523a052` |
| El test de caída de BD no obtiene respuesta HTTP en Windows | `test_db_outage.php`: estado 0 en `/api/health` | Corregido y verificado: `e33db33` |
| La URI de X-Accel depende del separador de la plataforma | `test_nginx_deploy.php`: falla la codificación de `/srv/lib/...` | Corregido y verificado: `e33db33` |
| El test concurrente de subtítulos falla en Windows | Los tres procesos devuelven `NULL` | Corregido y verificado: `45eca57` |
| Marcar como visto un alias de episodio crea historial huérfano | Respuesta 200; episodio canónico sigue en 300 s/sin completar, alias queda en 1200 s/completado | Corregido y verificado: `7da15a8` |
| Las listas personales ignoran restricciones de edad nuevas | Tras imponer PG, detalle TV-MA devuelve 403; historial, continuar y favoritos devuelven el título con 200 | Corregido y verificado: `5ee3b4f` |
| La deduplicación de trabajos tiene una carrera entre SELECT e INSERT | Ocho procesos, 40 encargos distintos: 12 encargos duplicados, hasta cuatro copias | Corregido y verificado: `3bdd364` |
| Las recomendaciones revelan el título restringido que las origina | Un perfil PG recibe el título TV-MA en `groups[].because`, aunque los candidatos sean G | Corregido y verificado: `355bd9e` |
| El PHP de preparación E2E puede apuntar a una BD distinta del servidor | `webServer.env` no es el entorno del trabajador; el `php` directo además no existe en PATH | Corregido y verificado: `3fa5e6b` |
| El límite de comandos silenciosos no se cumple | Un comando de 4 s con límite de 1 s devuelve `42` tras 4,065 s | Corregido y verificado: `915ce1e` |
| El primer clic administrativo se pierde durante la carga del módulo | Con 1200 ms de demora: handler ausente, primer clic sin efecto, segundo clic funciona | Corregido y verificado: `2f56e7b` |
| El primer clic de favoritos se pierde durante la consulta inicial | Handler inicialmente ausente; después de esperar, el segundo clic agrega el título | Reproducción lista; pendiente de corrección |
| El editor web rechaza PIN existentes de 5 o 6 dígitos | Backend y editor Android admiten 4–6; web limita entrada y validación a exactamente 4 | Pendiente de corrección |
| El streaming en Windows se bloquea con stderr abundante | Hijo controlado escribe 128 KiB de stderr antes del vídeo; HTTP sin respuesta a los 3 s | Corrección de Vega en revisión |
| El guardado fallido de un perfil deja sus datos bajo otro nombre | Fallo controlado del UPDATE: perfil `Original`, preferencias `Renamed` | Corrección delegada a Nova |
| Sustituir un vídeo conserva las fuentes incrustadas anteriores | Vídeo nuevo, misma ruta: caché lista y `Original.ttf` en vez de `Replacement.ttf` | Reproducción lista; pendiente de corrección |
| Un perfil restringido lee y publica comentarios del título bloqueado | Detalle TV-MA: 403; comentarios: GET 200 con texto y POST 200 con inserción para perfil PG | Corrección delegada a Lyra |
| Un cambio de PATH de pruebas se ignora en Windows | El hijo recibe claves `Path` y `PATH`; `getenv('PATH')` conserva el valor heredado | Corrección de Vega en revisión |

Las reproducciones son scripts locales de `.artifacts/`, con usuarios y filas
propios que eliminan al terminar. Los resultados de los trabajadores se revisan
antes de incorporarlos como correcciones verificadas.

## Correcciones verificadas

- `7da15a8`: `HistoryController.php` usa el ID canónico para marcar/desmarcar
  episodios y resuelve la sesión vigente para la vista previa administrativa.
  `test_patch_progress_isolation.php` prueba ambos alias, ausencia de filas
  huérfanas, conservación de 90 s del otro perfil y rechazo de administradores
  revocados o degradados. Suite enfocada y reproducción original: salida 0.
- `523a052`: ambas configuraciones de Playwright usan el entorno validado de
  `scripts/e2e-test-env.mjs`, rechazan bases sin `_test` y desactivan la
  reutilización del servidor. Se documentó en README y mantenimiento.
  `test_e2e_isolation.mjs`: 16/16 pasan; ESLint: salida 0; listado de 58 pruebas
  de fuentes y 3 de build: salida 0.
- Chromium de Playwright instalado para comprobación real. Las tres pruebas de
  `tests/e2e_dist/built_app.spec.js` pasan. La primera ejecución de fuentes se
  solapó con la instalación del navegador y no sirve como validación final.
  La segunda está en revisión; el fixture de autenticación intenta ejecutar
  `php` directamente y oculta sus errores, dejando el episodio sin crear
  (guardar progreso responde 404). No se ha alterado el contrato del backend
  para acomodar ese fixture.

## Segunda pasada y nuevas verificaciones

- `e33db33`: arranque HTTP con extensiones y entorno de Windows; sockets de
  disponibilidad cerrados; URI de medios confinada y codificada por segmentos.
  Caída de BD, plantillas Nginx, catálogo y revocación de sesiones pasan.
  La pila real Nginx/PHP-FPM no se ejecutó en Windows.
- `4142ae2`: los hijos de pruebas de login, PIN y rate limiting reutilizan
  `kura_php_command`; `TMPDIR` se traduce a las variables de Windows para los
  marcadores de migración. Las cuatro suites que fallaban pasan completas.
- `3bdd364`: bloqueo por BD y payload, lectura actual y liberación en `finally`.
  Ocho procesos ya no duplican encargos. También pasan reencolado después de
  terminar/fallar, bloqueo liberado tras error de inserción y worker `--once`
  sin `PHPRC` externo. El nuevo test está registrado en el runner.
- `45eca57`: extracción de subtítulos sin tuberías bloqueantes, terminación del
  árbol propio en Windows, comprobaciones de caché recientes y fallo cerrado
  si no se puede abrir el lock. La suite conserva las comprobaciones de
  timeout, exclusión, límite de procesos, fuentes y preparación.
- `355bd9e`: los títulos que originan recomendaciones también se filtran antes
  del límite de tres; las restricciones no desplazan títulos permitidos.
  La suite parental y la reproducción original pasan.
- `3fa5e6b`: entorno explícito de BD de pruebas en los hijos E2E; ejecución sin
  shell y datos JSON codificados, sin interpolar texto como código PHP.
  Pruebas de literales y sanitización, ESLint sin advertencias y autenticación
  real en los proyectos desktop/mobile: 2/2 pasan. Limpieza de datos propios
  mediante `afterEach`.

Última pasada completa de PHP con BD desechable: **81 pasan, 2 fallan, 83 suites**
(`.artifacts/integration-round2.txt`). Quedan fallando `test_stream_failures.php`
y `test_transcode_management.php`; Vega está corrigiendo su uso de shell y
arranque de hijos en Windows. Este resultado antecede a la nueva corrección de
`FfmpegScanner`, incorporada después en `915ce1e`. Algunas suites que pasan omiten
subcasos que requieren servicios nativos de Linux; el contador de suites no
equivale a haber ejecutado esos subcasos.

La pasada completa de navegador de fuentes se detuvo con 18 aprobadas y 6
fallos tras alcanzar el límite configurado; no demuestra cobertura total.
Autenticación ya pasa por separado. Favoritos sigue en trabajo. Administración,
el fixture del reproductor y el doble DOM de catálogo se verificaron después
por separado, sin afirmar que la pasada completa de fuentes esté resuelta.

Para el trabajo web se consultaron las guías `conditional-async-dependencies`
y `performance` de `modern-web-guidance`. Para los formularios de PIN también
se consultaron `forms` y `validate-input-after-interaction`.

## Tercera pasada: comandos y ciclo de vida web

- `915ce1e`: el comando silencioso con límite de 1 s termina en 1,132 s y
  devuelve `null`. Pasan comandos terminados con error, stderr mezclado o
  separado, salida de 2 MiB y limpieza. La suite de subtítulos/fuentes pasa.
  La terminación de descendientes en Linux no se ejecutó en este equipo.
- `b62c911`: el doble DOM del catálogo implementa las operaciones que usa la
  vista y exige cero errores internos; comprueba datos y acciones reales.
  Los fixtures del reproductor usan sesiones válidas y distinguen respuestas
  de disponibilidad y vídeo. Catálogo, ESLint y cuatro casos de navegador pasan.
- `2f56e7b`: el panel administrativo se hace visible después de inicializar
  sus acciones. Salir durante la descarga cancela la inicialización y sus
  sondeos; un fallo tardío no cambia la ruta actual. Pasan 20 casos de fuentes
  desktop/mobile, 3 del build, ESLint, build, catálogo y comprobación PHP de PWA.
  Después también pasa el flujo multimedia de escritorio de 35 pasos; su caso
  móvil se omite expresamente porque está destinado a escritorio.

La reproducción original de stderr abundante ya obtiene HTTP 200 y 8192 bytes
en 0,430 s con el parche de Vega. Aún no se incorpora: la comprobación de
ffmpeg ausente descubrió la colisión `Path`/`PATH` y se está reforzando la prueba
de desconexión para distinguir la terminación del hijo de su salida natural.

## Cuarta pasada: verificaciones incorporadas

- `80ad976`: el guardado de perfiles y el traslado de sus datos se revierten
  juntos ante un fallo del UPDATE. Reproducción original y regresión pasan.
- `469ff46`: stderr a archivo temporal en Windows, terminación del árbol propio
  al desconectar, liberación del cupo y limpieza. Pasan las suites de entorno
  de procesos, fallos de streaming, gestión de transcode y FFmpeg. Se conservan
  omisiones explícitas de los subcasos exclusivos de Linux.
- `99ef0d1`: selección Android valida PIN de 4–6 dígitos. Pasaron
  `assembleDebug testDebugUnitTest lintDebug` en 14 min 34 s; Gradle detenido.
  Se ignora la caché generada `android/.kotlin/`.
- `58fac5e`: el tiempo diario sigue al perfil renombrado y se elimina al borrar
  el perfil. Reproducción: 1800 s antes y después del renombrado; un perfil
  recreado empieza en 0. La regresión cubre días anteriores y reversión.
- `e30a6e8`: comentarios aplican las restricciones actuales del perfil tanto
  al leer como al publicar. Reproducción original: ambas peticiones ahora 403
  sin devolver texto restringido. Pasan regresión HTTP, API y moderación.

La instancia desechable se encontró detenida y se reanudó en el mismo puerto
33316 y directorio propio; las comprobaciones pendientes se repitieron con BD.
No se ha ejecutado todavía otra pasada completa de PHP. Los parches web y de
invalidación de fuentes siguen en revisión. Una nueva reproducción demuestra
detalle/vídeo 403 pero disponibilidad/fuentes 200 para un perfil PG; Lyra está
corrigiendo las rutas auxiliares de medios.

## Quinta pasada: fuentes incrustadas

- `3e80237`: la identidad de la caché de fuentes incluye fecha y tamaño del
  vídeo, con comprobación reciente de sus metadatos. La reproducción original
  pasa de servir `Original.ttf` a extraer `Replacement.ttf` tras sustituir el
  vídeo. La suite real de subtítulos pasa, incluyendo cambio de nombre y
  contenido de fuentes, misma fecha con distinto tamaño, reutilización del
  archivo sin cambios y rechazo de extracciones interrumpidas.
- Esta corrección es de la caché del servidor. Las URLs de fuentes conservan
  su política HTTP de 24 horas; queda pendiente coordinar su invalidación en
  navegador con la composición del ticket de watch party.

## Revisión del parche web pendiente

Los diez casos nuevos de favoritos/PIN pasan en una ejecución independiente,
pero no cubrían dos regresiones reproducidas después por el orquestador:

- Una respuesta inicial atrasada de estado de lista sobrescribe una selección
  ya guardada: `watching` pasa a vacío. La valoración usa el mismo patrón y
  también debe comprobarse.
- Tras navegar de la serie A a B y guardar favoritos en ambas, completar la
  solicitud de A habilita el botón de B aunque su solicitud siga pendiente.

Las reproducciones están en `.artifacts/detail-select-race.txt` y
`.artifacts/favorite-navigation-race.txt`. Se entregaron a Orion para corregir
el parche y ampliar sus pruebas; los archivos web siguen sin incorporarse.

## Nueva reproducción: renombrados simultáneos

Dos procesos con conexiones de BD preparadas guardan nombres distintos del
mismo perfil. Una pausa controlada en el UPDATE del primero permite iniciar
el segundo antes de su commit. Ambos informan éxito; el nombre final es
`RenameB`, pero las preferencias permanecen en `RenameA`. La transacción
resuelve fallos de guardado, pero por sí sola no impide leer el nombre previo
antes de una operación concurrente. Nova tiene asignada la serialización del
guardado del mismo perfil y una regresión concurrente autónoma.

## Medios auxiliares: corrección incorporada

`91b9a08` aplica las restricciones parentales actuales a disponibilidad y
fuentes. La reproducción original ahora devuelve 403 sin fuentes ni bytes
restringidos. La regresión HTTP genera sus propios MKV con adjuntos conocidos;
no depende de archivos de diagnóstico ignorados. Pasan denegación antes de
extraer, acceso permitido con fuentes, cambios de límites con el mismo token,
perfil infantil, vista previa administrativa y capacidades de watch party.

Las dos reproducciones originales de carreras web pasan sobre el parche
actual: conserva `watching` al llegar el GET atrasado y mantiene deshabilitado
el botón de B mientras su solicitud sigue pendiente. Aún faltan la revisión
final y los gates web antes de incorporarlo.

## Serialización de perfiles verificada

`0bbe27f` bloquea la fila del perfil antes de leer el nombre y verificar el
PIN, tanto al guardar como al eliminar. El limitador utiliza una conexión
separada dentro de transacciones de negocio, para conservar los intentos y
no cerrar la transacción del llamador. Pasan las reproducciones de renombrado
simultáneo, PIN correcto y cinco intentos fallidos dentro de transacciones
revertidas (el siguiente intento recibe 429). También pasan las suites de
perfiles, PIN y limitador de BD con 14 procesos concurrentes.

Se inició una nueva pasada completa de PHP con BD desechable en
`.artifacts/integration-round3.txt`; su resultado todavía no se considera
verificado mientras siga ejecutándose.

## Resultado de la tercera pasada completa y web incorporada

PHP terminó con **86 aprobadas, 0 omitidas y 1 fallida de 87**. La fallida
fue `test_security_review_claims.php`, que exigía conversión numérica explícita
del PID en el comando de terminación. `0665e18` la añadió; la comprobación
completa de seguridad pasa por separado. No se presenta esto como una nueva
pasada completa 87/87. Los subcasos exclusivos de Linux siguen sin ejecutarse.

Un descendiente del servidor temporal del test de traducción mantenía abierto
el pipe del runner. Tras identificar y cerrar únicamente esos servidores
propios, la misma ejecución pudo concluir. Los hijos de ese test ya utilizan
el PHP y la configuración compartidos, con espera de disponibilidad.

`52f689c` incorpora favoritos disponibles al primer clic, protección frente
a respuestas antiguas y PIN web de 4–6 dígitos en selección y administración
de perfiles. Se evita acumular listeners entre visitas. Pasan ESLint, build,
catálogo, ambas reproducciones originales de carrera y 24 casos de navegador
desktop/mobile con favoritos, PIN, PWA, autenticación y funciones generales.

La traducción selectiva y su publicación atómica siguen sin incorporar hasta
completar y revisar el test HTTP de la CLI. La guía de procesamiento está en
`docs/PC_A_LINUX.md` y distingue los pasos manuales de los aún pendientes.

## Traducción selectiva incorporada y nueva pasada completa

`36390ce` añade la CLI y el servicio para inglés → español cuando no hay
pistas españolas internas o externas. Conserva medios originales y produce
un nuevo `.spa.srt`. La publicación utiliza un temporal completo y un enlace
atómico sin reemplazo; la CLI solo admite un proveedor local configurable.
`38baebf` limita su punto de entrada al uso por consola.

Pasan las ocho secciones de pruebas de idiomas, formato, errores y CLI, y
las seis secciones de integración con servidor HTTP local simulado y MKV
generados por las propias pruebas. Se verifican el POST, tiempos, etiquetas,
omisión de español, reintentos y conservación de originales. No se ha probado
inferencia de un modelo real ni traducido la biblioteca del usuario.

La cuarta pasada completa de PHP terminó con **88 aprobadas, 0 omitidas y
0 fallidas de 88** (`.artifacts/integration-round4.txt`). Esto no convierte
los subcasos exclusivos de Linux omitidos internamente en cobertura local.
La pasada completa de fuentes en navegador quedó iniciada después de PHP.

## Revisión de fallo de análisis y build publicado

Las tres pruebas del build actual pasan (`.artifacts/built-round4.txt`).
La pasada completa de fuentes sigue en curso.

Nueva reproducción del traductor: un MKV real contiene español incrustado y
un SRT inglés externo. En condiciones normales se omite; al simular un fallo
de `ffprobe`, se produce una traducción nueva porque se interpreta la falta
de metadatos como falta de español. Vega tiene asignada una corrección que
impida traducir cuando no pueda comprobarse esa ausencia, con pruebas de
fallo inicial y durante la comprobación previa a publicar.

La pasada completa de fuentes concluyó con **81 aprobadas y 1 omitida de
82** en 5,8 minutos. La omisión corresponde al flujo de aceptación destinado
solo a escritorio cuando se ejecuta el proyecto móvil. Junto con el build
3/3 y PHP 88/88, establece la nueva referencia de pruebas; no elimina el
fallo de análisis de subtítulos recién reproducido y aún en corrección.

## Caché HTTP de fuentes: reproducción en Chromium

La reproducción real de navegador confirma que la caché del servidor ya
se renueva, pero la URL de la fuente permanece igual. Tras sustituir el MKV,
una petición normal sigue obteniendo 2048 bytes antiguos; una recarga explícita
obtiene los 8192 bytes nuevos. No depende del renderizado de una fuente válida:
se compara el cuerpo binario recibido por `fetch`.

Orion tiene asignado versionar las URLs, refrescar la lista de fuentes del
reproductor y combinar el parámetro de versión con el ticket de watch party.
La reproducción está en `.artifacts/repro-font-browser-cache.php` y su
acompañante `.mjs`, con biblioteca, cuenta y servidor de prueba propios.

## Fallo de análisis corregido y revisión de avatares

`fb56ef0` impide que un fallo de análisis autorice la traducción. Se verifica
el contenedor una vez por evaluación y se vuelve a comprobar bajo bloqueo y
antes de publicar. Un subtítulo español externo conocido permite omitir el
vídeo aunque falle el análisis. La reproducción original devuelve ahora error,
cero llamadas al traductor y ningún archivo español nuevo. Pasan las nueve
secciones de regresión y las seis de integración HTTP local simulado.

Otra reproducción independiente confirma un fallo de avatares: guardar un
perfil dentro de una transacción externa borra el archivo anterior antes de
que el llamador confirme. Al revertir, la BD recupera la URL anterior pero
su archivo ya no existe. Nova tiene asignada la corrección de esta pérdida
y la revisión equivalente al eliminar perfiles. Las pruebas utilizan una
cuenta y una biblioteca temporales propias.

## Avatares y fuentes incorporados el 16 de noviembre

`19d3b04` protege los archivos de avatar cuando el llamador revierte una
transacción y conserva las imágenes todavía referenciadas por otros perfiles.
La validación de campos se completa antes de escribir una subida, incluso
cuando el error termina el proceso PHP en producción. Cambia `php_backend/db.php`
y amplía `tests/test_profile_rename_delete_and_kids.php`. En transacciones
externas se retienen archivos de forma conservadora porque el llamador puede
revertirlas después de retornar; no se inventan callbacks de confirmación.

`d5bc404` incorpora la corrección de fuentes:

- `php_backend/controllers/PlayerController.php`: añade versión a las URLs y
  rechaza una versión antigua antes de servir bytes nuevos bajo esa URL.
- `frontend/player.js` y `frontend/js/player/font_helper.js`: consulta metadata
  nueva al crear el renderizador y combina versión y ticket mediante las APIs
  de URL. Una respuesta tardía ya no rellena una caché compartida de metadata.
- `frontend/index.html`, `frontend/sw.js`, `frontend/js/main.js` y
  `frontend/js/features/player/player_controller.js`: versión `audit3` coherente;
  el nuevo módulo también se precarga para uso sin conexión.
- `tests/test_font_helper.mjs`, `tests/test_font_lifecycle.php` y
  `tests/test_browser_font_cache.php`/`.mjs`: combinación de tickets, permisos,
  sustitución real de MKV, caché de Chromium y respuesta tardía tras reiniciar.
  Los tests heredan la configuración `_test`; no contienen credenciales de la
  instancia temporal de auditoría.
- `tests/run_all_tests.php`: registra la suite de fuentes; esta también invoca
  las pruebas del helper JavaScript.
- `tests/test_pwa_docker_security.php` y `tests/e2e/pwa.spec.js`: versión esperada
  y comprobación de que el módulo real del reproductor puede cargarse offline.

La quinta pasada PHP terminó con **90 aprobadas, 0 omitidas y 0 fallidas**
(`.artifacts/integration-round5.txt`). Pasan también ESLint, build y catálogo,
el refuerzo del control parental con la misma sesión permitida para G y
bloqueada para TV-MA, y **12 pruebas web desktop/mobile** de PWA, búsqueda y
audio (`.artifacts/root-font-final-e2e.txt`). Los subcasos exclusivos de Linux
siguen fuera de la cobertura nativa de este PC.

El ciclo no termina con esos resultados: una nueva reproducción instrumenta
la consulta de referencias del avatar y confirma una adopción desde otra
conexión justo antes del borrado. La adopción confirma su transacción, pero
su archivo desaparece. Nova tiene asignada esta carrera adicional; aún no
se considera corregida por `19d3b04`.

El build publicado también pasa sus **3 pruebas de navegador** con los
nuevos bundles (`.artifacts/built-round5.txt`).

## Adopción concurrente de avatares corregida

`0647181` hace que adoptar una URL de imagen subida cree una copia raster
propia antes de guardar la referencia. La lectura está acotada a 5 MB más
un byte de detección de exceso. El borrado concurrente de la foto original
ya no rompe la imagen adoptada. Editar un perfil conservando su mismo avatar
no crea otra copia; los presets mantienen sus URLs. Las referencias compartidas
antiguas conservan la protección hasta que se retire su última referencia.

Cambian `php_backend/db.php` y las regresiones de
`tests/test_profile_rename_delete_and_kids.php`. La reproducción con dos
conexiones confirma ahora la adopción y la existencia del archivo final.
Pasan las regresiones de perfiles, incluida la desaparición del origen,
presets, ediciones sin cambio, referencias antiguas y transacciones revertidas
(`.artifacts/root-avatar-adoption-review.txt`). La siguiente pasada completa
de PHP sigue pendiente, después del trabajo del escáner en curso.

## Nueva reproducción: sidecars eliminados tras un escaneo

Un vídeo sin cambios reutiliza sus pistas persistidas en la BD, incluidas las
externas. El escáner añade los archivos nuevos, pero conserva los eliminados.
La reproducción crea un MKV con SRT inglés externo, escanea, elimina ese SRT,
añade uno español y vuelve a escanear. El resultado conserva inglés y español,
aunque el archivo inglés ya no existe. Los cambios de BD se revierten y las
consultas externas se deshabilitan en el diagnóstico.

Vega tiene asignada la reconciliación de pistas externas actuales, conservando
los metadatos embebidos y la reutilización del análisis del vídeo. La
reproducción está en `.artifacts/repro-scanner-deleted-sidecar.php`; todavía
no se considera reparada.

## Nueva reproducción: cuerpo JSON de perfiles

La petición real `POST /api/profiles`, con una cuenta temporal autenticada,
acepta un JSON truncado, una lista y `null` como si fueran un objeto vacío:
responde 200 y crea un perfil. Un booleano devuelve 500 por el argumento de
tipo incorrecto. Un objeto válido crea el perfil esperado. La reproducción
está en `.artifacts/repro-profile-json-shape.php`; limpia cada perfil creado
y finalmente retira la cuenta y el servidor temporales.

Lyra tiene asignado exigir un objeto JSON válido antes de modificar perfiles,
devolver 400 para los otros cuerpos y conservar el comportamiento de los
objetos válidos, incluida la renovación del token del perfil activo. El
arreglo y su nueva prueba HTTP siguen pendientes de revisión.

## Sexta pasada: escáner y validación de perfiles verificados

- `d7950a2`: `php_backend/services/LibraryScanner.php` reconstruye las pistas
  externas desde el disco en cada escaneo, conservando las incrustadas y la
  reutilización del análisis del vídeo. `tests/test_library_sidecar_reconciliation.php`
  comprueba borrado, adición, cambio de idioma, renombrado e idempotencia con
  MKV real. El test usa siempre una biblioteca temporal propia y exige que
  el episodio se escanee con `ffprobe` inaccesible; leer metadatos anteriores
  tras omitir un análisis fallido no basta para aprobarlo.
- `0384dc7`: `php_backend/db.php` rechaza avatares y alias de tipo inválido
  antes de cambiar datos. Las regresiones de
  `tests/test_profile_rename_delete_and_kids.php` comprueban por HTTP y BD que
  una lista no borra la foto ni cambia el nombre. Se conserva el borrado
  explícito válido y el fallback de `avatar_image` cuando `avatar` es `null`.
- `3110451`: `php_backend/controllers/AuthController.php` exige un objeto
  JSON válido. `tests/test_profile_request_validation.php` verifica 400 y
  ausencia de cambios para cuerpos truncados, listas, escalares y `null`;
  conserva objetos válidos, `{}`, controles de acceso y token renovado al
  modificar el perfil activo. `tests/run_all_tests.php` registra las dos
  nuevas suites de esta ronda.

La pasada completa terminó con **92 aprobadas, 0 omitidas y 0 fallidas de
92 suites** (`.artifacts/integration-round6.txt`). Los hashes de los siete
archivos relevantes no cambiaron durante la ejecución. El subcaso de enlaces
simbólicos del nuevo test se omite de forma explícita; no se presenta como
cobertura nativa de Linux.

Pasan además **6 pruebas desktop/mobile** de autenticación, aislamiento de
historial y flujos de PIN (`.artifacts/root-profile-round6-e2e.txt`). No hubo
cambios en frontend ni Android en este bloque, por lo que se conservan sus
verificaciones anteriores sin repetirlas innecesariamente.

## Nueva reproducción: tres capas de caché de subtítulos

`.artifacts/repro-subtitle-cache.php` y su acompañante `.mjs` generan un MKV,
un SRT y una cuenta propios y comprueban tres fallos por separado en Chromium:

1. El `Map` del reproductor conserva texto por episodio y número de pista.
   Tras reabrir el episodio, dos llamadas al fetcher real producen una sola
   petición y ambas devuelven el texto anterior. Esta fase aísla la caché
   de memoria con respuestas HTTP que no se almacenan.
2. La URL mutable `/api/subtitles/...` devuelve `public, max-age=86400`.
   Tras sustituir el SRT y avanzar su fecha, una petición normal conserva
   el texto anterior; una recarga HTTP explícita obtiene el nuevo. Esta fase
   usa el endpoint real y la caché real del navegador.
3. La conversión de SRT/VTT utiliza ruta y fecha como identidad de caché.
   Cambiar el contenido conservando la fecha devuelve una conversión vieja
   incluso con recarga HTTP. Otra fase vuelve a sembrar una conversión actual
   y cambia una frase por otra de la misma longitud: ambos archivos tienen
   62 bytes y la misma fecha, pero se sigue sirviendo la frase anterior.
   Añadir solo el tamaño a la identidad tampoco cubriría ese caso.

Los resultados previos están en `.artifacts/subtitle-cache-before.txt`.
Orion tiene asignados el fetcher del reproductor, la revalidación HTTP y las
versiones `audit4`; Vega, la identidad de contenido y consistencia de las
conversiones de texto. Sus cambios aún no se presentan como verificados.
Se consultó la guía `performance` de Modern Web Guidance para conservar la
caché de recursos versionados y revalidar el texto mutable.

## Nueva reproducción: extracción incrustada tras sustituir el vídeo

`.artifacts/repro-embedded-subtitle-cache.php` genera un MKV con una pista
de texto, solicita su ASS y sustituye el contenedor por otro manteniendo la
fecha del archivo. El tamaño cambia de 2009 a 2026 bytes. La extracción
directa con FFmpeg confirma el texto nuevo, pero una segunda petición HTTP
al endpoint real devuelve el anterior. La comprobación no utiliza la caché
de un navegador, por lo que aísla la identidad del caché de extracción.

La evidencia está en `.artifacts/embedded-subtitle-before.txt`. El siguiente
trabajo de Vega, después de terminar la conversión de sidecars que ya tiene
asignada, debe incluir el tamaño en la identidad del contenedor y comprobar
la invalidación con esta sustitución. No se ha corregido ni se presenta como
cobertura de modificaciones de vídeo con todos sus metadatos idénticos.

## Caché de subtítulos incorporado y séptima pasada

`7b863ef` cambia `SubtitleCache.php`: conversiones SRT/VTT identificadas por
contenido, captura inmutable para FFmpeg, comprobación de escritura completa
y limpieza en `finally`. Las pistas incrustadas incorporan tamaño y fecha en
su identidad. Los tests nuevos de sidecars e incrustados comprueban cambios
de igual tamaño/fecha, conversión concurrente y modificación del origen justo
antes de FFmpeg; no se limitan a revertir un archivo después de convertirlo.
La reproducción HTTP del MKV sustituido devuelve ahora el texto nuevo.

`3f2b146` cambia el fetcher en `frontend/player.js` y las tres ramas de
`PlayerController::streamSubtitle`: sin Map perpetuo y con revalidación de
texto mutable. `index.html`, `sw.js`, `main.js`, el controlador frontend y las
dos pruebas de versión están sincronizados a `2026.11.16-audit4`.

El nuevo test PHP/MJS de navegador y su router aislado comprueban una respuesta
vieja de 24 horas, el fetcher real, permisos, tickets y respuestas tardías. La
fixture solo funciona en CLI-server con marcador de test; el helper HTTP
acepta un router opcional y conserva el entorno portable y puerto dinámico.
El runner registra las nuevas pruebas.

La revisión detectó una falsa aprobación: calentar `/0` no calentaba `/0?`,
que era la URL real del fetcher. El test corregido compara ambas URLs. Un
control negativo que desactiva la revalidación solo en una copia temporal
falla en la aserción de migración; el código real pasa. No se simulan rutas
del navegador durante esa fase de caché HTTP real.

La séptima pasada PHP terminó con **95 aprobadas, 0 omitidas y 0 fallidas de
95 suites** (`.artifacts/integration-round7.txt`), con los 16 archivos revisados
sin cambios durante la ejecución. Pasan ESLint, build `1ae183ce`, catálogo,
**12 casos web** (`.artifacts/root-subtitle-e2e.txt`) y **3 del build**
(`.artifacts/built-round7.txt`). Se mantienen los límites de cobertura nativa
de Linux y de inferencia real del traductor ya documentados.

## Nueva reproducción: selección y disponibilidad de subtítulos

La prueba HTTP `.artifacts/repro-subtitle-selection.php` crea un MKV inglés y
un SRT español propios. Las selecciones numéricas correctas funcionan, pero
`ext_fixture` se convierte prematuramente a posición 0 y sirve inglés. Un
selector desconocido también obtiene esa primera pista. Al borrar el SRT,
la selección externa termina en el mapeo opcional de FFmpeg y vuelve a servir
inglés; al borrar el vídeo, el método solo declara 404 dentro de TESTING_MODE
y el endpoint real responde 200 vacío.

La evidencia está en `.artifacts/subtitle-selection-before.txt`. Nova tiene
asignados el resolver y los errores reales de disponibilidad, preservando los
selectores numéricos válidos, la compatibilidad con metadata antigua, permisos,
tiempos y las correcciones de caché. El nuevo trabajo está recogido también
en el archivo de relevo para que otro cliente pueda retomarlo.

La primera reparación pasa las selecciones y 404 de la reproducción original,
incluida extracción numérica válida con metadata vacía o lista antigua de
idiomas. La sesión del agente se interrumpió y, tras comprobar que no quedaba
proceso vivo, se continuó la misma conversación con una revisión adicional.

Un control de migración genera de verdad la salida de FFmpeg con el antiguo
`-map 0:s:99?` bajo su clave persistida anterior. El endpoint nuevo devuelve
404 para 99 sin caché, pero 200 con inglés al existir esa entrada incorrecta.
La evidencia ampliada está en `.artifacts/subtitle-selection-current.txt`.
El followup añade invalidación de esas claves antiguas y una prueba HTTP de
migración antes de considerar cerrado el arreglo.

## Selección de subtítulos incorporada; octava pasada verificada

`d7b9be3` corrige `PlayerController::streamSubtitle`, el resolver y el mapeo
de `SubtitleCache`. Las pistas externas ausentes o no convertibles ya no
caen en extracción incrustada. El índice externo se resuelve sin convertirlo
a posición cero, los selectores desconocidos y medios ausentes reciben 404
real, y el mapeo incrustado deja de ser opcional. La nueva identidad de caché
descarta resultados de mapeos antiguos incorrectos. Una validación compartida
de ordinales evita floats y desbordamientos sin límites numéricos arbitrarios.

`tests/test_subtitle_selection_http.php` comprueba selectores positivos,
externos por índice, errores reales, metadata vacía o de idiomas antiguos,
reutilización correcta de caché y una entrada antigua creada con FFmpeg real
mediante su mapeo opcional previo. El runner registra la prueba. Pasan las
comprobaciones específicas y de control parental; el agente también comprobó
caché, tiempos, fuentes y política de invitados.

La pasada completa terminó con **96 aprobadas, 0 omitidas y 0 fallidas de
96 suites**, salida 0 y cuatro archivos relevantes sin cambios durante la
ejecución (`.artifacts/integration-round8.txt`). No se modificó frontend ni
Android en esta ronda; sus verificaciones anteriores siguen siendo la
referencia, con los límites de cobertura nativa ya descritos. El relevo queda
actualizado y la auditoría continua sigue activa.

## Nueva reproducción: renombrar sin enviar avatar borra la foto

`.artifacts/repro-avatar-omitted.php` crea una cuenta con foto raster subida
y envía por HTTP únicamente el ID del perfil y un nombre nuevo. El endpoint
responde 200 y borra la referencia y el archivo anterior. La evidencia está
en `.artifacts/avatar-omitted-before.txt`.

Lyra tiene asignada una corrección acotada a conservar el avatar existente
cuando no se envía ninguno de sus dos campos. Debe preservar el borrado
explícito válido, los alias, rechazos de tipos inválidos, adopciones y
transacciones de las rondas anteriores. No se cambia por inferencia la
semántica de otros campos de perfil. El relevo incluye sesión y archivos
asignados; el arreglo aún no se considera verificado.

Una segunda reproducción HTTP usa una sesión adulta para renombrar un perfil
infantil enviando solo ID y nombre. El servidor responde 200, desactiva
`is_kids` y sustituye su color por el predeterminado. La evidencia está en
`.artifacts/profile-omitted-fields-before.txt`; no se describe como un bypass
de permisos. La corrección de conservación de esos campos se ha preparado
para la misma conversación de Lyra después de finalizar su tarea de avatar,
sin ediciones concurrentes sobre `db.php`.
La petición HTTP que envía solo ID y color también cambia el nombre de
`ChildFixture` a `Perfil` y desactiva el modo infantil. Se añadió esa evidencia
(`.artifacts/profile-omitted-name-before.txt`) al mismo followup preparado,
para conservar el nombre ausente y evitar mover datos de perfil por un
renombrado que el usuario no solicitó.

## Omisión de avatar incorporada; demás campos en curso

`438611a` cambia `DbHelper::saveUserProfile` para conservar el avatar existente
cuando ambos campos están ausentes. Las regresiones de perfiles cubren edición
directa y HTTP, bytes y checksum conservados, ausencia de duplicados, borrado
explícito, creación sin foto, alias, PIN y token renovado. Pasan la reproducción
original y la ejecución independiente del test completo de perfiles
(`.artifacts/root-avatar-omission-review.txt`). La pasada general aún espera el
arreglo de los demás campos de esta ronda.

La primera sesión de Lyra terminó y la misma conversación continúa en
`52697` con nombre, modo infantil y color omitidos. El relevo ya señala esa
sesión actual; no hay ediciones de agentes concurrentes sobre los archivos.

## Campos de perfil incorporados; novena pasada en curso

`9f485d9` conserva nombre, modo infantil y color cuando sus campos están
ausentes. Se mantienen los valores predeterminados de creación, alias,
validación de datos explícitos y cambios deliberados. La prueba de perfiles
incluye HTTP real, favoritos en el espacio de nombre correcto, denegación de
administración infantil y renovación del token del perfil activo.

La revisión independiente confirma que un cambio de color conserva nombre,
modo infantil y preferencias; un cambio explícito a adulto se aplica y un
renombrado explícito mueve las preferencias. Un color inválido no modifica
el perfil. Pasan las suites de perfiles y validación JSON en
`.artifacts/root-profile-fields-review.txt` y
`.artifacts/root-profile-fields-json-review.txt`.

No quedan agentes pendientes. La novena pasada completa de PHP está en curso
en `.artifacts/integration-round9.txt`, con 96 suites previstas. La rama
contiene ambos commits de omisiones (`438611a` y `9f485d9`); falta registrar
el resultado final de esa pasada.

## Novena pasada verificada y checkpoint limpio

La pasada completa terminó con **96 aprobadas, 0 omitidas y 0 fallidas de
96 suites**, salida 0 y `SOURCE_CHANGED_COUNT=0` para los dos archivos del
arreglo (`.artifacts/integration-round9.txt`). Incluye `438611a` y `9f485d9`.

Pasan también **6 pruebas web** en escritorio y móvil de autenticación,
aislamiento de historial y selección, creación, edición y borrado con PIN:
`.artifacts/root-profile-round9-e2e.txt`, 42,8 s. Las comprobaciones HTTP
independientes de cambios parciales, preferencias, alias y permisos pasan.
No cambió frontend ni Kotlin en este bloque; no se repitieron sus builds sin
necesidad. Se mantienen las limitaciones documentadas sobre Linux y el motor
real de traducción.

No quedan agentes ni procesos de comprobación pendientes. El relevo
`docs/CONTINUAR_AUDITORIA.md` queda actualizado para la siguiente iteración.

## Nueva reproducción: simulación ignorada junto a apply

La CLI de traducción registra `--dry-run` pero determina la escritura solo
por `--apply`. La reproducción real
`.artifacts/repro-translator-conflicting-flags.php` ejecuta ambos sobre un MKV
inglés propio y un proveedor HTTP simulado. Sale con código 0, anuncia APPLY,
hace una petición al proveedor y crea una pista española. La evidencia está
en `.artifacts/translator-conflicting-flags-before.txt`.

Vega tiene asignado rechazar la combinación contradictoria en cualquier orden,
incluido `-n`, antes de procesar archivos. Debe mantener la simulación normal
y el apply legítimo como controles positivos. El test HTTP existente se
ampliará para comprobar cero peticiones y cero escrituras en esos rechazos.

La revisión de recorrido mediante junction en este Windows no reprodujo
salida de la carpeta: solo se encontró el vídeo interno. Se conserva el
resultado como evidencia acotada, sin afirmar una vulnerabilidad ni cobertura
de enlaces de Linux por ese experimento.

## Cierre de modos de traducción y aclaración PC → Linux

`cacca56` rechaza `--apply` combinado con `--dry-run` o `-n` antes de
resolver proveedor o escribir. La regresión HTTP cubre ambos órdenes,
con/sin endpoint y fixtures ingleses independientes. Root corrigió la
comprobación de locks para comprobar el nombre real `.spa.srt.lock` y el
inventario completo antes/después. Se conservan simulación predeterminada,
apply normal, omisión de español y subtítulos creados por el usuario.

Pasan la prueba HTTP, la unitaria y la reproducción independiente (salida 1,
cero peticiones, ningún español creado). Logs `root-translator-flags-*.txt`.
La suite completa `.artifacts/integration-round10.txt` termina con salida 0:
96 aprobadas, 0 omitidas, 0 fallidas. Los archivos revisados no cambiaron.

La guía `PC_A_LINUX.md` explica estaciones potentes, lotes, resultados portables,
verificación/importación ligera y retirada solo tras confirmación. La revisión
Atlas finalizó como propuesta local ignorada, no implementación. Root identificó
condiciones aún pendientes: audio secundario web requiere integración o variantes;
los metadatos de pistas deben corresponder al contenedor final; fuentes/ASS usan
claves del destino; publicación debe recuperarse de fallos entre filesystem y BD.
No se ha operado sobre Debian, bibliotecas reales ni inferencia de modelo real.
Relevo actualizado; sin trabajadores o pruebas pendientes de este bloque.

## Reproducciones nuevas en el intercambio PC → Linux

Root ejecutó `intro_state.php apply` en la BD desechable con un episodio
sintético de duración 1400. Arrays `[]` y `[90]` se almacenan como 0–1;
null–90 y 1500–1600 también sustituyen marcas válidas; source sin tiempos
cambia la procedencia manteniendo los números. Todos salen con código 0.
El control válido 20–100 sí funciona. Evidencia:
`.artifacts/intro-state-invalid-before.txt`.

Una segunda reproducción muestra que el lote válido+inválido modifica la
primera fila y acepta la segunda (`Aplicados: 2 de 2`), en lugar de conservar
el lote completo. El control de intro manual + ending automático independiente
conserva la intro y sí cambia el ending. Evidencia:
`.artifacts/intro-import-batch-before.txt`. Vega tiene asignados el script,
la suite nueva y su registro; sesión `40334`.

En la PC, `audio_intros_local.php` con estado vacío y `--no-aniskip --no-audio`
anuncia resultados escritos y devuelve 0 cuando la carpeta de salida no existe.
El archivo nunca se crea; solo hay warning. Evidencia:
`.artifacts/local-intro-output-before.txt`. Atlas tiene asignados ese script
y una suite propia; sesión `61567`. Root registrará la segunda suite después
de que Vega termine el registro para evitar escritura concurrente del runner.
No se han procesado medios reales ni consultado AniSkip para reproducirlo.

## Cierre final solicitado por el usuario: resultados PC → Linux

`fb9864e` incorpora los dos scripts y tres suites nuevas registradas. Los
trabajadores reales de agy (Gemini 3.8 Flash high) terminaron SUCCESS; root
revisó y comprobó los resultados de forma independiente.

- `php_backend/scripts/intro_state.php`: conserva tipos JSON reales; exige
  lista/filas objeto, grupos completos, fuentes admitidas y tiempos enteros
  dentro de rangos válidos. Valida todo antes de escribir, aplica mediante
  transacción y vuelve a comprobar duración/protecciones bajo bloqueo.
  Escribe únicamente los grupos recibidos y sus fechas de comprobación.
- `php_backend/scripts/audio_intros_local.php`: valida estado/destino y publica
  JSON completo mediante temporal exclusivo del mismo directorio; errores
  no anuncian éxito ni reemplazan la salida anterior. Solo limpia temporales
  creados por esa ejecución. Exporta grupos completos cuando se renuevan sus
  fechas aunque los números/orígenes sean iguales.
- `tests/test_intro_state_import.php`: CLI real, datos inválidos, lotes,
  límites, nulls, fuentes protegidas y fallo SQL en la segunda actualización
  mediante trigger propio que demuestra rollback de la primera.
- `tests/test_audio_intros_local_cli.php`: entradas/salidas, reemplazo completo,
  fallo real de rename en Windows, ausencia de temporales y renovación/omisión
  de comprobaciones sin red ni decodificación.
- `tests/test_pc_intro_roundtrip.php`: dump real → PC → importación → nuevo
  dump sin repetición, más una edición manual simultánea coordinada con
  barreras de BD. Antes, esa edición provocaba error SQL 1020 en el importador;
  la escritura limitada a grupos importados permite completarla conservando
  la intro manual y actualizando el ending.
- `tests/run_all_tests.php`: registra las tres suites. Root eliminó un hook
  artificial de fallo de rename y credenciales fijas de BD del test local;
  usa fallos reales y entorno heredado. Las pruebas nuevas de BD conservan
  errores reconocibles por el runner cuando MySQL no está disponible.

Verificación final: `.artifacts/integration-round11.txt`, sesión `7331`
terminada con salida 0: **99 aprobadas, 0 omitidas, 0 fallidas**. Los seis
archivos fijados en `round11-source-hashes.json` no cambiaron durante la
pasada. Pruebas enfocadas: `root-intro-import-final.txt`,
`root-local-intro-final.txt`, `root-pc-intro-roundtrip-green.txt`. Las dos
pruebas con DB_PORT=1 fallan de la forma esperada/reconocible, no pasan sin BD.
No cambió frontend ni Android; no se repitieron sus builds sin necesidad.

No se provocaron short writes del SO ni se verificó Linux nativo. No se
conectó a Debian, procesó/retiró biblioteca real ni instaló un traductor real.
El pipeline completo de estaciones sigue pendiente, con alcance explicado en
`PC_A_LINUX.md`. Guía, relevo y estado local actualizados. El usuario pidió
parar después de estas correcciones: no iniciar otra ronda. No quedan agentes
ni verificaciones activos; MariaDB de pruebas quedó encendida en loopback
33316 tras denegarse el apagado por falta de SHUTDOWN. Sin cierre forzado.

## Revisión acotada solicitada para producción

El usuario pidió cuánto falta para terminar/publicar y continuar ante bloqueos
críticos. Se revisó el empaquetado y la evidencia del stack sin contactar a
Debian, leer credenciales ni instalar Docker/WSL. Docker no está disponible
en PATH y WSL informa que no está instalado.

Root comprobó por metadatos que el helper raíz deploy_remote.py existe y está
versionado; Dockerfile copia todo el contexto y .dockerignore no lo excluía.
No se leyó su contenido ni se afirmó que una imagen afectada se haya publicado.
Vega reparó el empaquetado mediante agy, Gemini 3.8 Flash high, sesión 51767
terminada SUCCESS. `9d6c0eb` incorpora:

- `.dockerignore`: exclusión explícita del helper raíz.
- `tests/test_pwa_docker_security.php`: contrato de exclusión activa y completa;
  root evitó tratar un comentario inline como si fuera un patrón válido.
- `.github/workflows/ci.yml`: inspección de la imagen construida antes de pasar
  credenciales de arranque; exige ausencia de archivos sensibles y presencia
  de router, worker y entrypoint. No se ejecutó Docker localmente.

Verificación independiente: prueba PHP de empaquetado, parseo YAML y bash -n
aprobados. La suite PHP final devuelve 0: 99 aprobadas, 0 omitidas, 0 fallidas
(`production-readiness-php.txt`). Playwright completo actual: 81 aprobadas,
1 omisión prevista (caso solo escritorio en móvil), 8,1 min, salida 0
(`production-readiness-source-e2e.txt`). Build 1ae183ce: 3 aprobadas, 7,1 s,
salida 0. ESLint, build y catálogo terminan 0. npm audit reporta 0 avisos.
Los tres archivos del arreglo conservaron sus hashes. No hay trabajadores
ni comprobaciones pendientes.

Veredicto: las pruebas locales están cerradas; aún falta CI Linux del commit
candidato y ensayo aislado del stack/actualización con respaldo y rollback.
No se da luz verde basándose solo en HTTP 200 o pruebas Windows. La cadena
completa de estaciones PC → Linux y la inferencia de traducción real siguen
pendientes según su guía. No hubo push, despliegue, publicación ni cambios
en medios reales. El objetivo infinito anterior sigue pausado; esta revisión
fue acotada a la pregunta posterior de producción. Relevo y matriz actualizados.
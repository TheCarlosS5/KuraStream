# Relevo de la auditoría de KuraStream

**Último punto de guardado solicitado por el usuario:**
[CONTINUAR_PIPELINE.md](CONTINUAR_PIPELINE.md). Ese archivo reemplaza los
estados anteriores de agentes y pruebas descritos aquí.

Estado preparado el 16 de noviembre de 2026. Repositorio:
`C:\Users\Admin\Desktop\KuraStream`.

**Petición más reciente: terminar la parte pendiente PC → Linux. En curso.**
Actualización de continuación: la preparación, importación, cola y entrega ya
están implementadas en esta rama, todavía sin commit final. Root verificó las
cinco suites nuevas y la reproducción HTTP con FFmpeg bloqueado. La suite
completa actual contiene 104 archivos; su resultado se guarda en
`.artifacts/root-full-php-prepared.txt`. El modelo Argos en→es está instalado
y dio traducción real; siete pruebas del protocolo local pasan. La prueba
de audio preparado en Playwright pasó en escritorio y móvil (2/2).

La validación Linux usa exclusivamente una VM QEMU Alpine propia, no Debian
del usuario: PID 4344, SSH 127.0.0.1:23322, disco ignorado
`.tools/linux-staging/staging-disk.qcow2`. No recrear el disco al continuar.
El acceso usa identidad/config/known_hosts de `.artifacts/linux-staging-ssh/`
y `.artifacts/staging-ssh.ps1`. Estado del bootstrap: `/stage/setup-tests.log`
en la VM; Docker ya responde, MariaDB de prueba está creada. Se construyen
imágenes y faltan el ensayo Nginx/FPM y la entrega SSH completa.

Seguimientos activos `agy` Gemini 3.8 Flash high: Orion 17375 (rutas de
retirada y config SSH), Vega 65560 (correcciones del harness Docker).
Atlas 93883 terminó la documentación. Logs actuales:
`.artifacts/agy-delivery-final-review.txt`,
`.artifacts/agy-production-harness-fix.txt`,
`.artifacts/agy-station-docs-final.txt`. Consultar su evento final antes de
reiniciar trabajo. La información siguiente sobre procesos iniciales y
modelo pendiente es histórica y queda reemplazada por esta actualización.

El usuario pidió continuar tras un corte intencional. Se verificó que siguen
vivos los tres `agy`; no se reiniciaron. Todos usan Gemini 3.8 Flash high:

- Vega `16209`, `.artifacts/agy-prepared-importer-stream.txt`: contrato común
  `PreparedMediaPackage`, importador y CLI, pruebas propias.
- Atlas `11511`, `.artifacts/agy-media-station-stream.txt`: `MediaStation`, CLI
  de preparación y pruebas de vídeo/subtítulos reales.
- Orion `80642`, `.artifacts/agy-station-delivery-stream.txt`: cola, entrega
  local/SSH y retirada verificada, sus CLI y pruebas.
- Root integra `PlayerController.php` y `frontend/player.js` para variantes
  de audio listas; seis referencias de assets pasan a `2026.11.16-audit5`.
  Estos cambios aún necesitan su revisión y pruebas, no están terminados.

Contrato compartido: `docs/PREPARED_PACKAGE_V1.md`. Los archivos nuevos siguen
sin commit mientras los agentes trabajan. No editar sus archivos ni iniciar
la suite completa hasta que terminen. Root debe integrar y registrar pruebas,
probar el viaje completo con FFmpeg real en la estación y wrappers venenosos
en el receptor, y no dar por terminada la cadena por pasar tests aislados.

Pendientes concretos de integración: eliminar el fallback duplicado de
`PreparedMediaPackage` que Atlas incluyó provisionalmente en `MediaStation`,
unificar el registro privado de fuentes con la retirada y autenticar ese
registro antes de borrar, verificar metadatos/rutas ASS/fonts en reproducción,
probar traducción real y cerrar la comprobación Linux/ensayo sin tocar Debian.
Existe entorno nuevo aislado `.tools/translator-venv` con Python 3.12.16 y
Argos Translate 1.11.0; aún no se descargó/probó el modelo inglés-español.
uv 0.13.8 se descargó del release oficial y su SHA-256 fue verificado.

Guía `modern-web-guidance` aplicada por root antes del JS: búsquedas de audio
y compatibilidad, guía `performance` leída completa (386 líneas) desde el
temporal `mwg-guide-8968-1794870453145.md`. Regla aplicable: «DON'T bypass
versioning»; conservar las seis versiones coherentes. Copiar la guía al
estado ignorado para relevo. No instalar dependencias en el Python global.

**Petición posterior:** revisar cuánto falta para publicar y continuar si hay
bloqueos críticos. Ver [ESTADO_PRODUCCION.md](ESTADO_PRODUCCION.md). La pausa
descrita abajo cierra el ciclo anterior; la revisión acotada ya cerró sus pruebas locales.
Vega `51767` terminó el empaquetado Docker (`9d6c0eb`); Playwright completo
`57954` terminó con 81 aprobadas y una omisión prevista, y el build tiene
3/3 aprobadas. La pasada PHP final `70752` terminó con salida 0 y 99/99 aprobadas,
log `.artifacts/production-readiness-php.txt`. Esta revisión local está cerrada,
sin agentes ni pruebas activos. No se accede a Debian ni se despliega
o publica una imagen. El veredicto sigue pendiente de validación Linux.

## Leer primero

1. Este archivo: punto de continuación y límites de lo comprobado.
2. [AGENTS.md](../AGENTS.md): reglas del repositorio y comandos obligatorios.
3. [Auditoría detallada](audit-loop-2026-11-15.md): hallazgos, commits y evidencias,
   en orden histórico. Sus apartados antiguos pueden describir tareas ya resueltas.
4. [PC → Linux](PC_A_LINUX.md): traducción selectiva y preparación, transferencia,
   verificación, publicación y retirada local de medios.
5. Estado local actualizado: `.artifacts/audit-orchestration-state.json`.
   Contiene conexiones **desechables de prueba**, procesos, tareas y logs.
   `.artifacts/` está ignorado por Git; este archivo de relevo sí se versiona.

## Instrucción original y detención solicitada

Codex actúa como orquestador: reproduce fallos, delega reparaciones mediante
**Antigravity CLI `agy`, modelo `gemini-3.8-flash-high`, esfuerzo `high`**, revisa
y comprueba el resultado. Mantener iteraciones hasta que el usuario las detenga,
sin preguntas rutinarias. El objetivo continuo no está marcado como completo.

**Detención solicitada por el usuario:** correcciones actuales cerradas y
verificadas, ciclo detenido para dejar la meta en pausa. No abrir nuevas
rondas ni reanudar sin petición del usuario. Esto no significa que el pipeline
completo PC → Linux esté implementado: sus pendientes se conservan abajo.

Todos los cambios de aplicación van en la rama propia:

```text
codex/audit-loop-2026-11-15
```

No cambiar de rama ni mezclar trabajo ajeno. Usar `git status` y `git log` como
fuentes de verdad. No se ha hecho push, merge ni despliegue.

## Última ronda cerrada: fiabilidad del intercambio de intros PC → Linux

Los cuatro trabajos de `agy` terminaron SUCCESS: Vega `40334`/`49924` y
Atlas `61567`/`78125`, Gemini 3.8 Flash high. No quedan agentes activos.
Revisión independiente y pruebas enfocadas de root aprobadas:

- `intro_state.php`: lista JSON real, filas objeto, grupos completos,
  tiempos enteros/rangos/duración, validación previa de todo el lote y
  transacción con rollback. Relee fuentes/duración bajo bloqueo y escribe
  solo los grupos importados para conservar marcas manuales independientes.
- `audio_intros_local.php`: valida entrada y destino, salida completa mediante
  temporal propio y rename, sin éxito falso ni sustituir la salida anterior
  cuando falla. Exporta renovaciones de comprobación aunque origen/tiempos
  no cambien, sin generar trabajo repetido a partir de un estado reciente.
- Tres suites nuevas registradas: `test_intro_state_import.php`,
  `test_audio_intros_local_cli.php` y `test_pc_intro_roundtrip.php`.
  Root eliminó un interruptor de fallo simulado en producción y mantuvo la
  prueba real de archivo bloqueado en Windows; no forzó short writes del SO.
  Las suites de BD usan conexión de prueba sin migrar una base ajena; una
  conexión fallida queda visible al runner para su omisión normal sin MySQL.

La prueba de ida/vuelta falla antes del arreglo de renovación y pasa después:
dump del servidor → PC sin correspondencia MAL → importación → nuevo dump
sin repetición. También coordina dos escrituras mediante barreras de BD para
comprobar que una intro manual simultánea sobreviva a importar un ending.
El rechazo de lote y el rollback real con fallo SQL en la segunda fila pasan.
Logs: `.artifacts/root-intro-import-final.txt`, `root-local-intro-final.txt`,
`root-pc-intro-roundtrip-green.txt`; reproducciones antes/después bajo
`.artifacts/intro-state-invalid-*`, `intro-import-batch-*` y `intro-retry-export-*`.

**Corrección incorporada en `fb9864e`. Suite general aprobada:** sesión `7331`
terminada con salida 0, `.artifacts/integration-round11.txt`: **99 aprobadas,
0 omitidas, 0 fallidas**. Los seis archivos de código/pruebas conservaron sus
hashes durante la pasada (`.artifacts/round11-source-hashes.json`). No hay
agentes ni verificaciones pendientes. Las 96/96 anteriores son históricas.
La prueba de archivo bloqueado se ejecutó en Windows; no equivale a cobertura
nativa de Linux ni a haber provocado un short write del sistema operativo.

## Prioridad reiterada por el usuario: estaciones de procesamiento

El usuario aclaró que quiere una o varias PCs potentes dedicadas a procesar
**todos los medios y subtítulos** y entregar resultados preparados a la otra
PC Linux, que almacena y sirve. No reducir este requisito a traducción o copia
de originales. El flujo y el estado real están ampliados en
`docs/PC_A_LINUX.md`, apartado «Objetivo: una o varias PCs dedicadas».

Si el usuario pide reanudar esta implementación, orientar la siguiente fase
hacia ese flujo: estación ejecutable, trabajos reintentables y paquetes con
resultados reutilizables e importación ligera. La cola distribuida, el
importador general y la publicación/borrado automático **no existen aún**;
no presentar la documentación como implementación de toda la cadena. No
conectar a Debian ni transferir/borrar medios reales para demostrar el diseño.

**Revisión de integración terminada:** Atlas, sesión `44154`, log
`.artifacts/agy-atlas-processing-station-review-stream.txt`. Solo lee el
repositorio y entregó `.artifacts/processing-station-integration-review.md`:
contrato de paquete, componentes reutilizables y un primer tramo ejecutable
propuesto de preparación/importación local. No implementó el pipeline ni
modificó archivos de aplicación. Es una propuesta pendiente de resolver:
audio secundario en web, metadatos post-conversión coherentes (no conservar
índices embebidos que ya no existen), publicación recuperable si falla la BD,
y rechazo completo de enlaces/rutas e inventario. No asumir que el esquema
de ejemplo cumple esas condiciones ni copiar sus claves de caché a mano;
usar los métodos actuales de `SubtitleCache`.

## Última ronda verificada: opciones contradictorias de la CLI de traducción

Después de la pasada 96/96 y web 6/6, se confirmó que `--apply --dry-run`
activa escritura: la CLI llama al proveedor y crea un `.spa.srt`, aunque se
haya solicitado simulación. Reproducción con MKV y proveedor HTTP simulado
propios: `.artifacts/repro-translator-conflicting-flags.php`; evidencia
`.artifacts/translator-conflicting-flags-before.txt`: modo APPLY, una petición
y archivo español creado. No se utilizó un modelo real ni medios del usuario.

**Vega terminó la reparación**, con `agy`, Gemini 3.8 Flash high.
Sesión local `55018`; log `.artifacts/agy-vega-translator-flags-stream.txt`;
instrucciones `.artifacts/translator-conflicting-flags-task.txt`. La CLI rechaza
opciones contradictorias antes de pedir proveedor o escribir; las regresiones
cubren ambos órdenes, el alias `-n` y la ausencia de proveedor. Root corrigió
una aserción de locks que buscaba un nombre incorrecto y añadió comparación
del inventario antes/después. Pasan las pruebas HTTP y unitarias y la
reproducción real: salida 1, cero peticiones y ningún subtítulo creado.
Evidencias: `.artifacts/root-translator-flags-{http,unit,repro}.txt`.
Corrección incorporada en `cacca56`. La sesión `91141` terminó con salida 0:
`.artifacts/integration-round10.txt`, **96 aprobadas, 0 omitidas, 0 fallidas**.
Los tres archivos revisados conservan sus hashes. No quedan trabajadores ni
pruebas activos de esa ronda; el estado final de pausa figura al principio.

La revisión previa de un junction de Windows no reprodujo recorrido fuera de
la carpeta: `.artifacts/translator-traversal-before.txt`, un solo vídeo interno.
No tratar esa hipótesis como fallo confirmado ni como cobertura de Linux.

## Última ronda verificada: campos omitidos al editar perfiles

Después de la pasada 96/96, una petición HTTP de renombrado que no envía ni
`avatar` ni `avatar_image` borra la foto existente y su archivo. Reproducción:
`.artifacts/repro-avatar-omitted.php`; evidencia
`.artifacts/avatar-omitted-before.txt`: `status=200`, `avatar_cleared=true`,
`old_file_exists=false`. Solo se usan cuenta e imagen temporales propias.

**Avatar corregido en `438611a`**. La sesión `7476` terminó correctamente.
Pasan la reproducción HTTP y las regresiones independientes de perfiles
(`.artifacts/root-avatar-omission-review.txt`); el agente también comprobó
JSON y PIN. Se conserva el avatar si ambos campos están ausentes, sin romper
borrado explícito, alias, tipos inválidos, adopciones ni rollback.

El siguiente hallazgo confirmado ya se envió a la **misma** conversación:
renombrar con solo ID/nombre un perfil infantil cambia
`is_kids` de true a 0 y el color de `#123456` a `#a855f7`. La petición usa una
sesión adulta autorizada; no es un bypass sin permisos. Reproducción y resultado:
`.artifacts/repro-profile-omitted-fields.php` y
`.artifacts/profile-omitted-fields-before.txt`. Instrucciones listas en
`.artifacts/profile-omitted-fields-followup.txt`. La sesión `52697` terminó y
la reparación está incorporada en **`9f485d9`** (`db.php` y prueba de perfiles).
Pasan las reproducciones HTTP, la comprobación independiente de cambios
explícitos/permisos/preferencias y las suites de perfiles y JSON. Logs:
`.artifacts/root-profile-partial-matrix.txt`, `root-profile-fields-review.txt`
y `root-profile-fields-json-review.txt`.

**Pasada completa aprobada:** `.artifacts/integration-round9.txt`,
96 suites, 0 fallidas y `SOURCE_CHANGED_COUNT=0`. También pasan las 6 pruebas
web de perfiles/autenticación en escritorio y móvil:
`.artifacts/root-profile-round9-e2e.txt` (42,8 s). Las sesiones `29652` y
`31517` terminaron con salida 0. No hay agentes ni pruebas pendientes; no
relanzar `7476` ni `52697`. Los 96/96 de la ronda 8 son la referencia anterior.
También se confirmó que actualizar solo el color cambia el nombre existente
a `Perfil` y desactiva el modo infantil. Evidencia:
`.artifacts/repro-profile-omitted-name.php` y
`.artifacts/profile-omitted-name-before.txt`. El mismo followup preparado
incluye conservar el nombre cuando sus campos están ausentes, sin cambiar
los valores predeterminados al crear un perfil nuevo.

## Última ronda cerrada después del checkpoint

Después de `cd8db1e` se confirmó otro fallo con HTTP real:
`.artifacts/repro-subtitle-selection.php` y
`.artifacts/subtitle-selection-before.txt`. Con un MKV inglés y SRT español:

- Los selectores numéricos válidos `0` y `1` entregan sus pistas correctas.
- El índice externo `ext_fixture` y un selector desconocido devuelven la
  primera pista inglesa, en vez de resolver el índice o rechazar el recurso.
- Al borrar el SRT español, pedir su pista devuelve 200 con inglés incrustado.
- Al borrar el vídeo, el endpoint devuelve 200 vacío en vez de 404.

**Reparación incorporada en `d7b9be3`**, tras trabajar con Nova mediante `agy`,
Gemini 3.8 Flash high. La sesión original `27512` se interrumpió; se comprobó
que su proceso ya no existía antes de continuar la misma conversación. El
followup `79280` terminó correctamente. No relanzar esos agentes. Sus logs son
`.artifacts/agy-nova-subtitle-selection-stream.txt` y
`.artifacts/agy-nova-subtitle-selection-review-stream.txt`.

Cambian `PlayerController.php`, `SubtitleCache.php`, la nueva prueba real HTTP
`tests/test_subtitle_selection_http.php` y el registro del runner. La prueba
específica y el control parental pasan. La **suite PHP completa terminó con
96/96 aprobadas**, salida 0 y `SOURCE_CHANGED_COUNT=0`:
`.artifacts/integration-round8.txt`, sesión local `85052` ya terminada.
No quedan agentes ni pruebas pendientes. Los 95 tests del checkpoint siguiente
son la referencia anterior a esta ronda.

El primer arreglo ya pasa la reproducción de selección, los 404 reales y la
prueba HTTP nueva. La revisión detectó una entrada persistida por la versión
anterior: el mapeo opcional de FFmpeg crea un ASS inglés bajo la clave de la
pista inexistente 99. El código nuevo lee esa caché antes de ejecutar su mapeo
estricto y todavía devuelve 200 con inglés. El diagnóstico actualizado registra
`legacyEmpty99: 404` pero `legacyWarmInvalid99: 200`. El arreglo versiona esa
identidad; la reproducción y el test ahora reciben 404 en ambos casos. La
revisión también unifica números de pista sin desbordamiento y los errores 404.

## Dónde quedó el trabajo

- Traducción inglés → español implementada como CLI, conservando las pistas
  originales y omitiendo medios con español interno o externo. También evita
  traducir si falla el análisis de pistas. Guía y comandos en `PC_A_LINUX.md`.
- Se corrigieron múltiples fallos de perfiles, PIN, restricciones parentales,
  concurrencia, reproducción, fuentes y pruebas portables; ver el registro.
- Último bloque: texto de subtítulos antiguo por caché de memoria del jugador,
  HTTP de 24 horas, conversión SRT/VTT y extracción de MKV sustituido.
- `7b863ef` ya guarda el arreglo del servidor: identidad por contenido para
  sidecars, snapshot coherente durante FFmpeg, rechazo de escrituras parciales,
  limpieza y tamaño del contenedor en la identidad de pistas incrustadas.
- `3f2b146` guarda el cliente y sus pruebas finales: texto revalidado, URLs de
  caché coincidentes, permisos, respuestas tardías y assets `audit4` coherentes.
  El bloque está incorporado y comprobado; no quedan cambios de aplicación
  sin commit ni trabajadores pendientes de este bloque.

Commits recientes útiles: `3110451` (JSON de perfiles), `0384dc7` (tipos de
avatar sin borrar fotos), `d7950a2` (reconciliación de sidecars), `0647181`
(adopción de avatares), `d5bc404` (fuentes versionadas), `fb56ef0` (fallo de
análisis de subtítulos) y `36390ce`/`38baebf` (traducción y guard de CLI).

## Verificación más reciente

- **PHP, ronda 11: 99/99 aprobadas**, salida 0, seis archivos comprobados sin
  cambios durante la ejecución. Incluye `fb9864e`, las tres suites nuevas,
  rollback real de BD, fallos reales de publicación en Windows e intercambio
  PC → servidor con renovación de fechas y una edición manual simultánea.
- **PHP, ronda 10: 96/96 aprobadas**, con BD desechable y salida 0. Incluye
  `cacca56`, rechazo de modos contradictorios, los controles positivos de
  traducción y las correcciones anteriores. Sin cambios web o Android en
  esta ronda; sus comprobaciones previas siguen descritas abajo.
- **PHP, ronda 9: 96/96 aprobadas**, con los archivos relevantes sin cambios.
  Incluye la conservación de avatar (`438611a`) y nombre/modo infantil/color
  (`9f485d9`) omitidos. **6/6 pruebas web** de perfiles y autenticación pasan
  después de esas modificaciones; logs indicados al principio del relevo.
- **PHP, ronda 8: 96 suites aprobadas, 0 fallidas**, con los cuatro archivos
  relevantes sin cambios durante la ejecución. Incluye `d7b9be3` y las pruebas
  reales de selección, migración de caché, navegador, permisos y traducción.
  `.artifacts/integration-round8.txt`.

- **PHP, ronda 7: 95 suites aprobadas, 0 fallidas**, con BD de prueba.
  `.artifacts/integration-round7.txt`; los 16 archivos comprobados no cambiaron
  durante la ejecución (`SOURCE_CHANGED_COUNT=0`).
- Pruebas independientes de sidecars, snapshot concurrente, extracción
  incrustada, tiempos y permisos aprobadas. Logs `root-*-cache-review.txt`,
  `root-subtitle-offset-review.txt` y `root-subtitle-parental-review.txt`.
- Navegador real de subtítulos aprobado:
  `.artifacts/root-subtitle-browser-review.txt`.
- Control negativo correcto: al desactivar la revalidación **solo en una copia
  temporal**, el test falla justo en la migración de la caché vieja:
  `.artifacts/root-subtitle-browser-negative.txt`. Esa excepción es esperada.
- ESLint, build y catálogo pasan. Logs `root-subtitle-web-*.txt`.
  Build actual: `1ae183ce`.
- **12 pruebas web** de PWA, búsqueda y audio aprobadas:
  `.artifacts/root-subtitle-e2e.txt`.
- **3 pruebas del build** aprobadas: `.artifacts/built-round7.txt`.
- Android ya pasó `assembleDebug`, `testDebugUnitTest` y `lintDebug` en la
  ronda anterior; Gradle se detuvo. No cambió Kotlin en este bloque.
- No afirmar cobertura nativa de Linux: algunos subcasos internos de Linux y
  creación de enlaces simbólicos no se ejecutaron en este Windows.

## Si el usuario decide reanudar

1. Comprobar rama, `git status` y estado local. Los trabajos de intros
   (`40334`, `61567`, `49924`, `78125`) y la pasada PHP `7331` terminaron;
   no relanzar sus tareas originales. También terminaron Vega `55018` y Atlas
   `44154` de las rondas anteriores.
   Priorizar la estación solicitada: revisar el contrato propuesto y resolver
   las condiciones pendientes antes de asignar implementación en archivos
   separados. Primer tramo propuesto: preparación local con medios propios,
   manifiesto portable y verificación/importación local sin FFmpeg ni ffprobe,
   comprobada mediante wrappers que fallen si se invocan. El transporte real,
   la publicación y la retirada automática siguen pendientes.
   No repetir trabajo aprobado sin cambios o nuevas dudas que lo justifiquen.
2. Continuar buscando fallos nuevos. Las hipótesis siguientes **no son fallos
   confirmados** y necesitan reproducción antes de delegar:
   - Validación de tamaño de avatares antes de decodificar base64 y leer cuerpos
     completos: `AuthController::saveProfile` y `DbHelper::saveUserProfile`.
   - Contención de rutas de avatar con un directorio padre enlazado y comparación
     de mayúsculas/minúsculas en Linux.
   - IDs HTML duplicados `detail-rating`; existe un workaround para el select,
     por lo que primero hay que demostrar un fallo funcional.
3. Reproducir con medios y usuarios propios, delegar con `agy` y verificar el
   resultado. No repetir gates aprobados sin cambios o dudas nuevas que lo exijan.
4. Mantener actualizados este archivo y el estado local cuando arranque otra
   ronda, para que un corte de cuota conserve el punto exacto de continuación.

## Archivos importantes del último bloque

- `frontend/player.js`: fetch de subtítulos sin Map perpetuo y con revalidación.
- `php_backend/controllers/PlayerController.php`: subtítulos mutables con
  `Cache-Control: private, no-cache`; permisos siguen antes de servir contenido.
- `php_backend/services/SubtitleCache.php`: conversiones y extracción.
- Assets coherentes: `2026.11.16-audit4`, caché
  `kurastream-2026.11.16-audit4-v1`, en las seis ubicaciones de AGENTS.md.
- `tests/test_browser_subtitle_cache.php` y `.mjs`: HTTP real, caché vieja,
  cambio de pista, tickets y respuesta tardía.
- `tests/fixtures/test_subtitle_router.php`: fixture **solo** para CLI-server
  con marcador explícito de test; no eliminar ese guard.
- `tests/helpers/http_server.php`: permite router opcional y conserva la
  preparación portable de PHP, entorno Windows y puerto dinámico.
- `tests/test_subtitle_sidecar_cache.php` y
  `tests/test_subtitle_embedded_cache.php`: regresiones del servidor.

Detalle importante del test: `/api/subtitles/episodio/0` y la misma URL con
`?` final pueden ser claves distintas de caché. La prueba de migración debe
calentar **exactamente** la URL solicitada por el fetcher. No usar rutas
simuladas del navegador durante esa fase de caché HTTP real.

## Entorno y precauciones para retomar

- BD portátil propia en `127.0.0.1:33316`, nombre terminado en `_test`.
  Sus valores locales están en `testEnv` del estado ignorado; no copiarlos a
  código versionado ni leer la configuración real para sustituirlos.
- Datos: `.artifacts/audit-db-20261115`. Último PID del servidor: `9512`;
  permanece encendido en `33316`, sin pruebas ejecutándose.
  El apagado ordenado fue rechazado por falta de privilegio `SHUTDOWN` del
  usuario desechable; no se intentaron otras credenciales ni cierre forzado.
  Evidencia: `.artifacts/audit-db-final-shutdown.txt`. Verificar proceso,
  comando y listener antes de actuar; el PID es orientativo.
- Todos los medios usados son fixtures propios bajo `.artifacts/` o temporales.
  No se tradujo, transfirió ni borró la biblioteca real.
- **No leer** `.env`, `apikeys.txt`, dumps, `deploy_remote.py` ni scripts Python
  de instalación. **No operar contra Debian ni la BD de la aplicación.**
- No reiniciar un trabajador vivo por timeout. Consultar su mismo handle o el
  proceso; exigir resultado terminal antes de reutilizar su conversación.
- Los trabajadores de caché, selección y omisiones de perfil terminaron.
  También terminaron las CLI de traducción, intercambio de intros y la revisión
  de integración de la estación. No relanzar sus tareas originales.
- Si se modifica frontend, aplicar `modern-web-guidance`; guía ya consultada:
  `.artifacts/modern-web-guidance-subtitle.md`. Mantener LF y las seis versiones
  de assets sincronizadas. Preservar la CSP estricta.

### Límite de la traducción comprobada

El transporte y la CLI se comprobaron con un servidor HTTP local determinista.
**No se instaló ni probó inferencia del modelo real de LibreTranslate.** No se
encontraron Docker/LibreTranslate en PATH ni un motor escuchando en el puerto
5000. La guía explica su arranque manual. El traslado y borrado PC → Linux
también están documentados como pasos manuales verificados por el operador;
no existe un publicador/borrador automático ejecutado sobre medios reales.

## Mensaje sugerido para una sesión nueva

> Continúa la meta de auditoría de KuraStream. Lee primero
> `docs/CONTINUAR_AUDITORIA.md` y `AGENTS.md`, verifica el estado real y sigue
> en `codex/audit-loop-2026-11-15`. Coordina reparaciones con `agy`, Gemini
> 3.8 Flash en high; no repitas trabajo aprobado ni preguntes por decisiones
> rutinarias ya autorizadas.

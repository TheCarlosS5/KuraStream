# Continuar el flujo PC → Linux

> Despliegue posterior completado en `192.168.18.38:3000`. El acceso directo
> Windows y la recuperación están en [ESTACION_INSTALADA.md](ESTACION_INSTALADA.md).

> **AUDITORÍA CERRADA.** La versión está lista para desplegarse: el ensayo
> Docker final terminó con salida 0 y sus cinco fases aprobadas. Consulta
> [el veredicto y las evidencias](ESTADO_PRODUCCION.md). Las secciones
> siguientes conservan el historial; no reactivar tareas pendientes antiguas
> sin una nueva petición del usuario.

## Estado final de alcance: terminar para producción

El usuario pidió cerrar la auditoría cuando quede lista para producción.
El alcance está cerrado: **no iniciar nuevas mejoras; terminar el ensayo
Docker pendiente y corregir solamente fallos que impidan aprobarlo**.

Código final guardado en `2064a56` (incluye `d5fe518` y `b35e5b2`).
Último ajuste del control Docker: `708fa80` cambia la imagen Nginx de 1.27
a la oficial estable **1.30.6-alpine**, que incluye las correcciones de
[los avisos oficiales](https://nginx.org/en/security_advisories.html).
La etiqueta se comprobó en el
[registro de imágenes oficiales](https://raw.githubusercontent.com/docker-library/official-images/master/library/nginx).
Dockerfile actualizado ya sincronizado en la VM antes de construir Nginx;
prueba específica aprobada `.artifacts/root-final-nginx-image-policy.txt`.
No quedan subagentes activos. Los apartados históricos inferiores conservan
sus estados antiguos y quedan reemplazados por este punto:

- **106/106 suites PHP aprobadas**, sin fallos ni omisiones:
  `.artifacts/root-production-final-php.txt`, sesión 59442 terminada.
- CLI una pasada: fallos salen 1, bloqueados 2; verificada Windows/Linux.
- Fuentes tras caducidad o pérdida parcial de caché: copia desde el paquete,
  validando hashes, sin FFmpeg. Repro antes
  `.artifacts/root-prepared-font-prune-before.txt`; resultado real corregido
  `/stage/font-prune-recovery-after.json` muestra default.ttf antes/después y
  `ffmpegCalled: false`. Prueba hermética registrada:
  `tests/test_prepared_font_recovery.php`.
- Limpieza opcional de la copia preparada disponible en CLI directo y cola.
  Exige retirada verificada y raíz de salida delimitada. Read-only Windows
  no puede producir una confirmación falsa de limpieza. Root retiró un nuevo
  hook de ejecución de scripts que el agente había añadido solo para probar;
  las pruebas usan auto_prepend_file, sin ampliar funciones de producción.
- **Viaje real Windows → SSH → Linux → recibo → retirada de fuentes Y copia
  preparada aprobado**: `.artifacts/root-final-ssh-working-copy-cleanup.txt`.
  `packageCleaned: true`, `ledgerRetained: true`, póster compartido conservado;
  `/stage/receiver/poison-calls.log` vacío. Solo se usaron medios generados.
- Ensayo final nativo nginx/FPM aprobado otra vez con el código final y
  aserciones desactivadas: `/stage/native-prepared-final.log`; fuentes,
  subtítulos, audio alternativo, rangos, kids y subida con bytes exactos.
- Pruebas Linux finales de fuentes/entrega/cola aprobadas:
  `/stage/linux-final-font-cleanup.log`.
- Se mantuvieron las aprobaciones web anteriores: 83 y una omisión prevista,
  build/dist 3/3. El frontend no cambió en esta última iteración.

**Único control pendiente:** el ensayo Docker real. La VM usa emulación
software y la compilación de las extensiones PHP tarda mucho. Procesos
iniciales 2260 (setup) y 2567 (buildx); helper propio **11003** espera imágenes,
reconstruye con la fuente final que ya está en `/stage/repo` y ejecuta smoke.
Consultar sus mismos logs y PID; no duplicar ni reiniciar por un timeout:

**Actualización del último tramo:** ambas imágenes ya terminaron. PHP final
`a2450b007b5a5c4f46cd9a7381e0602729795fe4a6dbb33906d2bc031e3d9922`;
Nginx `21b85db53f077dbfc69594f34eb7be4c5659ffe8da8f4abdbf3428c373ef78fc`.
Se verificó dentro de los contenedores PHP 8.4.27 con pdo_mysql, pdo_sqlite,
curl y mbstring y Nginx **1.30.6** (logs locales
`.artifacts/root-docker-php-extensions.txt`,
`.artifacts/root-docker-nginx-version.txt`).

El primer harness se interrumpió antes de preparar medios para corregir su
usuario de CLI: creaba archivos como root mientras FPM usa kurastream. El
harness ahora ejecuta cada fixture como kurastream en procesos PHP separados
y reutiliza un contenedor auxiliar, manteniendo Nginx/FPM en contenedores
distintos y la comprobación obligatoria del log FFmpeg escribible por ese UID.
Esto evita clonar repetidamente la imagen grande con vfs. La versión actual
ya se está ejecutando: **runner PID 30365**, archivo
`/stage/run-reviewed-production-final.sh`, log **`/stage/reviewed-production-final.log`**,
salida **`/stage/reviewed-production-final.exit`**. El helper 11003 está detenido;
su log/exit antiguo NO es el veredicto final. Puede quedar el proceso anterior
30193 terminando su limpieza propia, sin medios ni registros sembrados.

```powershell
& .artifacts/staging-ssh.ps1 'tail -n 25 /stage/reviewed-production-final.log; cat /stage/reviewed-production-final.exit; docker ps -a --format "{{.ID}} {{.Image}} {{.Status}} {{.Names}}"; df -h /stage'
```

No reiniciar el runner 30365 mientras siga vivo. El único resultado suficiente
para cerrar es código 0 **y** el marcador SUCCESS completo del harness, con
sus fases y verificaciones. Las advertencias de IPv4 forwarding pertenecen
solo a esta VM con bridge desactivado: el ensayo usa explícitamente host network.

```powershell
& .artifacts/staging-ssh.ps1 'tail -n 5 /stage/setup-tests.log; tail -n 2 /stage/docker-build.log; tail -n 8 /stage/reviewed-docker-orchestration.log; tail -n 15 /stage/reviewed-production-smoke.log; cat /stage/reviewed-production-smoke.exit'
```

Logs adicionales: `/stage/reviewed-app-build.log`,
`/stage/reviewed-nginx-build.log`. Se crearon cuatro archivos **vacíos propios**
en la copia de la VM (`.env`, `apikeys.txt`, `deploy_remote.py`,
`scripts/kura_owned_packaging_sentinel.py`) para demostrar que `.dockerignore`
los excluye. No son archivos del usuario y no se copiaron secretos reales.

Cuando el ensayo Docker final termine con 0 y sus comprobaciones obligatorias
pasen, actualizar el veredicto de `ESTADO_PRODUCCION.md`, guardar la evidencia,
cerrar el objetivo y detener la auditoría como pidió el usuario. No hace falta
acceso al servidor Debian para aprobar el código para despliegue; ese acceso
continúa prohibido por `AGENTS.md`. No se ha desplegado ni publicado nada.

---

Punto de guardado solicitado por el usuario el 16 de noviembre de 2026.
Rama: `codex/audit-loop-2026-11-15`. El flujo está implementado, pero el ensayo
de producción todavía no está cerrado. No se ha desplegado ni contactado el
servidor Debian del usuario. El usuario reactivó el objetivo de auditoría
después de este guardado; la iteración actual sigue activa.

## Iteración posterior al guardado a30f7ed

- Ensayo nativo Linux nginx/PHP-FPM **aprobado**:
  `/stage/native-nginx.log`. Ensayo del paquete preparado con 13 verificaciones
  HTTP, fuentes y ASS, cero llamadas FFmpeg y subida administrativa con
  reproducción 200/206 **aprobado**: `/stage/native-prepared-smoke.log`.
  Copia local de evidencia: `.artifacts/root-linux-native-validation.txt`.
- La suite Linux de MediaStation terminó sus 15 secciones. StationDelivery
  falló porque su prueba asumía que chmod del archivo impide unlink en POSIX;
  se corrige la prueba para usar permisos del directorio y ejecución sin root.
- Root reprodujo y corrigió que la cola declarara completado un trabajo con
  archivo de entrega inexistente o JSON roto. Rechaza antes de preparar medios;
  no permite retirada sin configuración de entrega. Prueba específica verde:
  `.artifacts/root-queue-config-after.txt`.
- Root reprodujo un recibo publicado pese al fallo de siembra de caché:
  `.artifacts/root-import-cache-before.txt`. Worker está corrigiendo escrituras
  obligatorias y reparación de cachés al repetir la importación. Corregido y
  verificado por root en Windows y Linux, commit `a6d2846`; prueba
  `.artifacts/root-import-cache-after.txt` y `/stage/linux-reviewed-cache-queue.log`.
- El harness Docker permitía éxito con reproducción de subida fallida y usaba
  assert que una imagen puede desactivar. Worker convierte esas comprobaciones
  en verificaciones obligatorias y añade limpieza exacta al fallar. Corregido
  en `e637385`, incluida limpieza de inserción duplicada encontrada al revisar.
  Nativo Linux pasó con `zend.assertions=-1`, 13 verificaciones y subida con
  bytes exactos: `/stage/native-prepared-strict.log`. Prueba negativa añadida
  `tests/test_production_smoke_contract.php` y aprobada en ambos sistemas:
  `.artifacts/root-smoke-assertions-disabled.txt`, `/stage/linux-smoke-contract.log`.
- La retirada POSIX ya pasó bajo usuario sin privilegios y el resto de rutas
  de reproducción pasó en `/stage/linux-delivery-playback-final.log`.
- Batería completa posterior: **105/105 aprobadas**, cero fallos y omisiones,
  `.artifacts/root-post-checkpoint-full-php.txt`, sesión 48165 terminada.
- Workers terminados con SUCCESS, todos `agy` Gemini 3.8 Flash high:
  sesión 81394 `.artifacts/agy-harness-failclosed.txt`;
  sesión 29741 `.artifacts/agy-import-cache-failclosed.txt`;
  sesión 51085 `.artifacts/agy-delivery-posix-test.txt`.
  Solo el worker del importador usó la base Windows aislada confirmada.
- Root reprodujo otro fallo CLI: `work --once` devuelve JSON `failed` pero
  sale con código 0. Evidencia `.artifacts/root-queue-cli-exit-before.json`.
  Corrección delegada (único worker vivo): sesión **35412**,
  `.artifacts/agy-queue-cli-exit-status.txt`. No reiniciar antes de comprobar
  el evento terminal. El resultado 105/105 corresponde al código anterior a
  esta corrección pendiente. Revisar, probar, sincronizar la CLI y hacer commit.
- Docker sigue construyendo en la VM: instalación Debian completada y extensión
  PHP en curso. No reiniciar: procesos buildx 2567 / cliente 2548 seguían vivos.
  El código `e637385` ya está sincronizado en `/stage/repo`.
  Un helper propio vivo **PID 11003**, `/stage/finish-reviewed-docker-smoke.sh`,
  espera el marcador KURA_IMAGES_READY del proceso padre **2260**, reconstruye
  ambas imágenes con la fuente revisada y ejecuta el harness. Logs:
  `/stage/reviewed-docker-orchestration.log`, `/stage/reviewed-app-build.log`,
  `/stage/reviewed-nginx-build.log`, `/stage/reviewed-production-smoke.log`;
  salida final `/stage/reviewed-production-smoke.exit`.
  No duplicar ese helper mientras siga vivo. Antes de su reconstrucción, pasar
  la CLI pendiente a la VM. Si ya reconstruyó, volver a construir con esa CLI.
  Transferencias ahora por SCP con la misma identidad/host key propias: el
  HTTP auxiliar responde conexiones incompletas, no usar wget desde él.
  Reiniciarlo fue rechazado por revisión automática; SCP funcionó sin reinicio.

## Leer primero

1. `AGENTS.md`: límites y comprobaciones del repositorio. No leer `.env`,
   `apikeys.txt`, `deploy_remote.py` ni los Python de instalación de `scripts/`.
2. `docs/PC_A_LINUX.md`: uso de preparación, cola, entrega y retirada.
3. `docs/PREPARED_PACKAGE_V1.md`: contrato de manifest, recibo y ledger firmado.
4. `processing/translator/README.md`: motor Argos real en la PC.
5. `.artifacts/pipeline-checkpoint.json`: procesos y evidencias locales.

## Implementado

- `MediaStation.php` y `prepare_media_package.php`: H264 de 8 bits, todos los
  audios AAC estéreo, variantes por audio, ASS, fuentes, miniaturas e intros;
  preparación aislada con SQLite y originales intactos. HDR y bitmap sin OCR
  quedan bloqueados explícitamente; no presentarlos como formatos soportados.
- `PreparedMediaPackage.php`, `PreparedMediaImporter.php` e
  `import_media_package.php`: inventario SHA-256, publicación inmutable,
  registro en MariaDB y siembra de cachés sin FFmpeg en el receptor.
- `StationQueue.php`, `StationDelivery.php` y sus CLI: bloqueos persistentes,
  SSH con host key estricta, recibos HMAC y retirada opcional de fuentes
  dentro de una raíz administrada. Ledger y diario de retirada autenticados.
- `PlayerController.php` y `frontend/player.js`: audio alternativo preparado
  servido directamente con rangos. Seis referencias de assets en audit5.
- `processing/translator/`: servicio loopback Argos inglés→español; omite
  traducción si ya hay español. Python/modelo/dependencias viven en `.tools/`.

## Evidencia confirmada

- Cinco suites específicas pasaron en Windows. Importador actualizado vuelve
  a verificar hashes al repetir una publicación y al recuperar un journal;
  una reproducción anterior devolvía recibo con vídeo corrupto del mismo
  tamaño. Repro: `.artifacts/root-import-replay-before.txt`; corrección y
  prueba aprobada: `.artifacts/root-import-replay-after.txt`.
- Se corrigió la comprobación estática que confundía el argv tipado de
  `proc_open` con un comando de shell. Prueba específica aprobada en
  `.artifacts/root-security-claims-prepared.txt`.
- Primera batería PHP: 103/104; el fallo era esa comprobación. La pasada
  final terminó con **104/104 aprobadas, cero fallos y cero suites omitidas**:
  `.artifacts/root-final-prepared-php.txt`.
- Playwright completo: 83 aprobadas, una omisión prevista.
  `.artifacts/root-prepared-full-browser.txt`. Audio preparado escritorio y
  móvil: 2/2, `.artifacts/root-prepared-audio-browser.txt`.
- ESLint, build y catálogo aprobados. Build/dist terminó con **3/3 aprobadas**:
  `.artifacts/root-final-prepared-dist.txt`.
- Siete pruebas del protocolo del traductor aprobadas con
  `python processing/translator/test_server.py`.
- Inferencia real y generación ASS en español con tiempos intactos y fuente
  sin modificar: `.artifacts/root-real-translation-ass.txt`.
- Viaje REAL Windows → SSH/SCP → VM Linux → MariaDB → recibo firmado →
  retirada del vídeo y sidecar: `.artifacts/root-station-ssh-retry.json`.
  El primer intento falló por una extensión que faltaba en la VM y conservó
  ambos originales; después se reintentó el mismo paquete correctamente.
  Póster compartido retenido y `/stage/receiver/poison-calls.log` vacío.
- Se corrigió el reintento SSH con incoming ya existente: solo reutiliza
  manifest de hash idéntico, y el importador verifica todos los contenidos.
- Linux reveló `GLOB_BRACE` ausente en musl: `SubtitleCache.php` usa ahora
  listado portable con filtro de extensiones, incluida capitalización mixta.
  Suite del importador ya aprobada en la VM tras el arreglo.

## Trabajo que queda

1. Consultar el resultado Linux antes de repetir pruebas. Windows PHP/dist ya
   terminó correctamente; no repetirlo salvo cambios o una preocupación nueva.
2. Terminar el ensayo `scripts/test_production_stack.sh` con las imágenes
   reales nginx/FPM. El harness se corrigió tras descubrir que `/kura-tests`
   hacía resolver mal ROOT_DIR; necesita revisión y ejecución real. Comprobar
   reproducción, variantes, rangos, ASS/fuentes, kids y carga multipart con
   usuarios Linux distintos. No afirmar que Docker pasó todavía.
3. Sincronizar el código FINAL a la VM y reconstruir al menos la capa COPY:
   la construcción inicial capturó un estado anterior. Después ejecutar el
   harness; corregir y volver a probar únicamente si aparecen fallos reales.
4. Actualizar `docs/ESTADO_PRODUCCION.md` y este relevo con los resultados.
   El despliegue real, sus credenciales, DNS/TLS y datos siguen sin validarse.

## VM y procesos propios

Todo está aislado de la instalación del usuario. No recrear ni truncar el
disco `.tools/linux-staging/staging-disk.qcow2` (24 GiB). QEMU PID 4344,
Alpine 3.22.8, SSH en **127.0.0.1:23322**, consola TCP 23323, monitor 23324.
Credenciales de aplicación de esta VM son ficticias y están solo en scripts
ignorados; no buscar otras credenciales ni probar contraseñas de root.

```powershell
# Desde la raíz del repositorio; config/identidad/host key exclusivos de la VM.
& .artifacts/staging-ssh.ps1 'tail -n 15 /stage/linux-focused.log; tail -n 8 /stage/docker-build.log; tail -n 8 /stage/setup-tests.log'
```

- VM: Docker `vfs`, sin bridge/iptables; usar `docker build --network host`.
  El harness acepta `KURA_BUILD_NETWORK=host`. MariaDB escucha 127.0.0.1:3306
  y solo contiene `kurastream_test`. Se habilitó loopback y TCP explícitamente
  y se instalaron ctype/iconv/simplexml además de los paquetes iniciales.
- `/stage/setup-tests.sh` construye imágenes en segundo plano; resultados
  `/stage/docker-build.log`, `/stage/nginx-build.log`, `/stage/setup-tests.log`.
  QEMU usa emulación software y la extracción de imágenes tarda varios minutos.
- `/stage/run-linux-focused.sh` ejecuta las cinco suites nuevas y
  `test_nginx_deploy`; progreso en `/stage/linux-focused.log`.
- `.artifacts/archive-staging-source.py` crea archivo de fuente permitido,
  excluyendo secretos, scripts de instalación y datos. Servidor HTTP propio
  en 127.0.0.1:24100 sirve SOLO `.artifacts/linux-staging-http` (sesión 37104).
- Traductor real en 127.0.0.1:5031, sesión 22848. Protocolo actualizado exige
  reiniciar su proceso antes de comprobar el cambio de clave Unicode en vivo;
  la prueba unitaria ya valida ese arreglo.
- Consola serie: sesión 54375, escribe `.artifacts/linux-staging-console.log`.
  La entrada se envía agregando líneas LF a
  `.artifacts/linux-staging-console-input.txt`, no mediante stdin.
- MariaDB Windows de prueba: PID 9512, puerto 33316, base
  `kurastream_audit_test`. Configuración ficticia en
  `.artifacts/audit-orchestration-state.json`; no imprimir datos sensibles.
- Batería Windows final PHP→dist: sesión 1720 terminada correctamente. Ya no hay workers `agy`
  trabajando: Atlas terminó; Orion terminó con 503 después de cambios que
  root verificó; Vega se detuvo al intentar validar contra una BD local
  incorrecta. No relanzar ese intento: usar únicamente la BD aislada conocida.
  Logs de workers: `agy-delivery-final-review.txt`,
  `agy-production-harness-fix.txt`, `agy-station-docs-final.txt` en `.artifacts/`.

Al cerrar definitivamente, detener únicamente los servicios propios o apagar
la VM de forma ordenada. No matar otros procesos Python del equipo.

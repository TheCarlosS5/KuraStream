# Del PC de Procesamiento al Servidor Linux (Guía de Estación KuraStream)

Para esta instalación, usa el acceso directo **KuraStream - Procesar y enviar**.
Las rutas reales, el menú y el servidor están en [Estación instalada](ESTACION_INSTALADA.md).

KuraStream está diseñado para que los equipos potentes de la casa (PCs de escritorio con CPU/GPU dedicada) asuman **todo el procesamiento pesado** y entreguen paquetes multimedia terminados y verificados a un servidor Linux modesto (Debian con 2 núcleos y 3.7 GB de RAM), el cual se limita exclusivamente a **almacenamiento definitivo, base de datos y servicio de streaming**.

El principio rector es: **cero procesamiento y cero transcodificación pesada en el servidor Linux**.

La importación y reproducción normal de los paquetes `Prepared` llevan esa
carga a la estación. Las subidas antiguas, los análisis solicitados manualmente
y la transcodificación forzada conservan su procesamiento en el servidor.
Para este flujo, todos los ingresos deben pasar por la preparación en la PC.

---

## 1. División de Roles y Arquitectura

```
+-----------------------------------------------------------------------------------+
|                            PC POTENTE (ESTACIÓN DE TRABAJO)                       |
|                                                                                   |
|  1. Inspección técnica profunda (FfmpegScanner / ffprobe)                         |
|  2. Transcodificación / remux a perfil universal 'h264-aac-stereo-v1'             |
|  3. Preservación de todos los audios y generación de variantes media/SxxExx.aN.mp4 |
|  4. Extracción de subtítulos ASS y fuentes tipográficas (.ttf/.otf)               |
|  5. Traducción local selectiva (Inglés -> Español SOLO si falta español)          |
|  6. Extracción de miniaturas por episodio (images/SxxExx.jpg), póster y fondo     |
|  7. Detección de capítulos y análisis pesado de huellas acústicas (intros/outros) |
|  8. Sellado e inventario estricto SHA-256 (PreparedMediaPackage + manifest.json)  |
|  9. Registro privado firmado (.station-state/<package_id>.json con roles/retire)  |
+-----------------------------------------------------------------------------------+
                                         |
                                         | Entrega SSH / SCP / red local
                                         v
+-----------------------------------------------------------------------------------+
|                         SERVIDOR LINUX (ALMACENAMIENTO Y STREAMING)               |
|                                                                                   |
|  - Ubicación inmutable: <library>/Prepared/<package_id>/                          |
|  - Verificación atómica e importación ligera a MariaDB (import_media_package.php) |
|  - Siembra de fuentes en caché de subtítulos sin conversiones                     |
|  - Emisión de recibo de publicación firmado con HMAC-SHA256 (KURA_DELIVERY_SECRET)|
|  - Streaming HTTP directo de MP4 y variantes estéreo hacia Web y Android          |
|  - CERO ejecuciones de FFmpeg ni transcodificaciones en segundo plano             |
+-----------------------------------------------------------------------------------+
                                         |
                                         | Retorno de recibo firmado
                                         v
+-----------------------------------------------------------------------------------+
|                        RETIRO DE FUENTES EN PC (OPCIONAL Y VERIFICADO)            |
|                                                                                   |
|  - Verificación de recibo publicado ("status": "published")                      |
|  - Autenticación criptográfica del ledger ("kura-source-ledger-v1\n")            |
|  - Verificación de hashes SHA-256 en disco antes de tocar nada                    |
|  - Retiro de archivos con retire=true (vídeo y sidecars) en raíz administrada     |
|  - Preservación permanente de assets compartidos (retire=false)                   |
+-----------------------------------------------------------------------------------+
```

---

## 2. Formato del Archivo de Trabajo (Job JSON)

La preparación de un paquete inicia siempre con un archivo JSON estructurado que define el trabajo. Este archivo es aceptado tanto por `MediaStation::prepare()` como por el gestor de colas `station_queue.php`.

### Ejemplo de Trabajo Real (`job.json`)

```json
{
  "package_id": "shingeki_s01_batch1",
  "created_at": "2026-11-16T18:00:00Z",
  "show": {
    "id": "shingeki-no-kyojin",
    "title": "Ataque a los Titanes",
    "media_type": "anime"
  },
  "assets": {
    "poster": "C:/MediaInput/Shingeki/poster.jpg",
    "backdrop": "C:/MediaInput/Shingeki/backdrop.jpg"
  },
  "episodes": [
    {
      "season_number": 1,
      "episode_number": 1,
      "title": "A ti, dentro de dos mil años",
      "source_file": "C:/MediaInput/Shingeki/Season 1/S01E01.mkv"
    },
    {
      "season_number": 1,
      "episode_number": 2,
      "title": "Aquel día",
      "source_file": "C:/MediaInput/Shingeki/Season 1/S01E02.mkv"
    }
  ]
}
```

### Reglas de Validación Estricta
- **`package_id`**: Cadena alfanumérica de hasta 64 caracteres que puede incluir guiones bajos y medios (`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`).
- **`episodes`**: Lista de episodios donde no se permiten combinaciones duplicadas de `season_number` y `episode_number`, ni identificadores `id` repetidos.
- **Seguridad de rutas**: Cada `source_file` y `asset` debe ser un archivo regular existente y legible en disco. Se prohíben terminantemente enlaces simbólicos (`symlinks`), uniones NTFS de Windows (`junctions`) o rutas que escapen del árbol canónico.

---

## 3. Límites Técnicos "Fail-Closed"

La estación opera bajo el principio de **falla cerrada (fail-closed)**: ante características técnicas incompatibles o capacidades faltantes, el proceso se bloquea limpiamente (`status: blocked`), registrando la causa y evitando la publicación de archivos corruptos o incompletos.

### 1. Detección de HDR y Espacios de Color Exóticos
Los perfiles de color HDR (curvas SMPTE 2084 / PQ, ARIB STD-B67 / HLG) o espacios de color amplios (BT.2020, DCI-P3) no son reproducibles directamente en clientes web básicos sin mapas tonales complejos.
- Si la estación detecta estas propiedades durante la inspección de vídeo, **bloquea el paquete** de inmediato informando el espacio detectado.
- *Por qué*: Evita generar vídeos con colores lavados o falsas conversiones universales descalibradas.

### 2. Subtítulos Gráficos Bitmap (PGS / VobSub)
Los formatos gráficos de subtítulos (`hdmv_pgs_subtitle`, `dvd_subtitle`) no contienen texto procesable y no pueden ser leídos por reproductores web sin OCR.
- Si el medio contiene subtítulos bitmap y no se suministra un adaptador de reconocimiento óptico (`bitmap_ocr`), la estación **bloquea el paquete**.
- *Por qué*: No se permite descartar silenciosamente pistas del archivo original ni publicar paquetes sin subtítulos que el usuario espera encontrar.

---

## 4. Traducción Automática de Subtítulos (Argos / LibreTranslate Local)

### Regla Inmutable de Traducción
> **Inglés → Español se ejecuta ÚNICAMENTE si no existe ninguna pista en español.**

1. Si el archivo original o su carpeta ya contiene español (pista interna `spa`/`es` o archivo sidecar como `S01E01.spa.srt` / `S01E01.spa.ass`), se conserva la pista original, **se omite toda llamada de red** y el paso de traducción se registra como `complete`.
2. Si falta el español y existe una pista elegible en inglés, se extrae a un archivo temporal SRT, se traduce contra el endpoint local, se convierte a formato ASS preservando tiempos y estilos, y se registra como `subtitles/SxxExx.extN.spa.ass`.
3. Si se requiere traducción pero el servicio local no está activo o configurado, la estación se **bloquea (`status: blocked`)** en lugar de generar una publicación incompleta.

### Configuración del Motor de Traducción con Python 3.12 y `uv`

El servicio incluido ejecuta Argos en CPU. Descarga sus dependencias y modelo
una vez; la traducción posterior es local. Desde la raíz, con `uv` disponible:

```powershell
uv venv --python 3.12 .tools/translator-venv
uv pip install --python .tools/translator-venv/Scripts/python.exe -r processing/translator/requirements.txt
& .tools/translator-venv/Scripts/python.exe processing/translator/install_model.py
& .tools/translator-venv/Scripts/python.exe processing/translator/server.py --port 5031
```

También puedes usar Python 3.12 directamente, como explica
[el README del traductor](../processing/translator/README.md). Este servicio
acepta el formato de peticiones de texto de LibreTranslate; no hace falta
instalar LibreTranslate ni Docker en la estación.

La variable de entorno en la estación para apuntar al motor es:
```powershell
$env:SUBTITLE_TRANSLATE_URL = "http://127.0.0.1:5031/translate"
```
*(Por motivos de seguridad, la estación rechaza cualquier URL que no sea loopback `127.0.0.1`, `localhost` o `::1`).*

---

## 5. Comandos CLI Exactos en la Estación

Todos los comandos se ejecutan desde la raíz del repositorio de KuraStream.

El acceso directo **KuraStream - Procesar y enviar.lnk** habilita las herramientas multimedia en la estación. Si ejecutas los comandos de preparación de esta sección a mano, establece `$env:KURA_ALLOW_MEDIA_PROCESSING = '1'` en esa sesión de PowerShell de la PC. El receptor Debian importa y publica los paquetes preparados.

### A. Preparación Directa de Paquetes (`prepare_media_package.php`)

```powershell
# 1. Modo inspección / plan (dry-run): no modifica el disco ni llama al traductor
php php_backend/scripts/prepare_media_package.php `
  --job=C:\KuraPipeline\jobs\shingeki.json `
  --output=C:\KuraPipeline\output `
  --dry-run

# 2. Preparación real (apply):
php php_backend/scripts/prepare_media_package.php `
  --job=C:\KuraPipeline\jobs\shingeki.json `
  --output=C:\KuraPipeline\output `
  --apply

# Opciones adicionales disponibles:
#   --no-translate        Deshabilita la traducción automática
#   --no-intros           Deshabilita el análisis acústico de intros y créditos
#   --translate-url=URL   Especifica el endpoint local (ej. http://127.0.0.1:5000/translate)
#   --timeout=SECONDS     Límite de tiempo máximo para procesos FFmpeg (por defecto 21600)
#   --progress            Emite eventos JSON de progreso en stderr por fase
```

### B. Gestión de Colas Multi-Estación (`station_queue.php`)

Si múltiples equipos o procesos comparten una cola de trabajo en una carpeta o recurso compartido:

```powershell
# 1. Encolar un trabajo
php php_backend/scripts/station_queue.php enqueue `
  --job C:\KuraPipeline\jobs\shingeki.json `
  --queue C:\KuraPipeline\queue

# 2. Consultar el estado de la cola o de un trabajo
php php_backend/scripts/station_queue.php status --queue C:\KuraPipeline\queue
php php_backend/scripts/station_queue.php status --queue C:\KuraPipeline\queue --job-id shingeki_s01_batch1

# 3. Procesar trabajos (modo worker para un PC concreto)
# Ejecutar un único trabajo disponible:
php php_backend/scripts/station_queue.php work `
  --queue C:\KuraPipeline\queue `
  --station PC_POTENTE_01 `
  --output C:\KuraPipeline\output `
  --apply `
  --once

# Modo continuo (watch) con entrega automática y retiro verificado:
php php_backend/scripts/station_queue.php work `
  --queue C:\KuraPipeline\queue `
  --station PC_POTENTE_01 `
  --output C:\KuraPipeline\output `
  --apply `
  --watch `
  --delivery-config C:\KuraPipeline\delivery.json `
  --retire-sources `
  --managed-input-root C:\MediaInput

# 4. Reintentar un trabajo fallido o bloqueado
php php_backend/scripts/station_queue.php retry `
  --queue C:\KuraPipeline\queue `
  --job-id shingeki_s01_batch1
```

---

## 6. Configuración y Ejecución de la Entrega (`deliver_media_package.php`)

La entrega copia el paquete preparado a la zona de entrada privada de Linux y desencadena la importación mediante SSH.

### Archivo de Configuración de Entrega (`delivery.json`)

```json
{
  "transport": "ssh",
  "user_host": "kura@192.168.1.100",
  "port": 22,
  "id_file": "C:/Users/Admin/.ssh/id_ed25519",
  "known_hosts_file": "C:/Users/Admin/.ssh/known_hosts",
  "remote_incoming_root": "/srv/kura-incoming",
  "remote_library_root": "/srv/kura-media/library",
  "remote_import_script": "/srv/kurastream/php_backend/scripts/import_media_package.php",
  "remote_receipt_root": "/srv/kura-incoming/receipts",
  "destination_id": "linux_production_server",
  "remote_php": "php",
  "timeout_seconds": 600
}
```

### Ejecución de Entrega y Retiro

```powershell
# Definir la clave secreta compartida (mínimo 32 bytes exactos)
$env:KURA_DELIVERY_SECRET = "clave_secreta_compartida_super_segura_de_al_menos_32_bytes_123456"

# 1. Simulación de entrega (dry-run):
php php_backend/scripts/deliver_media_package.php `
  --package C:\KuraPipeline\output\shingeki_s01_batch1 `
  --config C:\KuraPipeline\delivery.json

# 2. Entrega real con verificación de recibo de Linux y retiro de fuentes:
php php_backend/scripts/deliver_media_package.php `
  --package C:\KuraPipeline\output\shingeki_s01_batch1 `
  --config C:\KuraPipeline\delivery.json `
  --apply `
  --retire-sources `
  --managed-input-root C:\MediaInput `
  --ledger C:\KuraPipeline\output\.station-state\shingeki_s01_batch1.json

# 3. Entrega real con verificación, retiro de fuentes Y limpieza del paquete preparado en PC:
php php_backend/scripts/deliver_media_package.php `
  --package C:\KuraPipeline\output\shingeki_s01_batch1 `
  --config C:\KuraPipeline\delivery.json `
  --apply `
  --retire-sources `
  --managed-input-root C:\MediaInput `
  --ledger C:\KuraPipeline\output\.station-state\shingeki_s01_batch1.json `
  --cleanup-package `
  --output-root C:\KuraPipeline\output
```

#### Reglas de las Opciones `--cleanup-package` y `--output-root`
- **Explicitud y dependencias**: `--cleanup-package` requiere obligatoriamente `--retire-sources` y `--output-root <dir>`. El CLI valida la coherencia de flags y aborta con código de error antes de iniciar cualquier entrega si faltan parámetros o si se especifican opciones contradictorias.
- **Nunca por defecto ni en dry-run**: La limpieza de paquetes jamás se activa de forma implícita. En simulaciones (`dry-run`, sin `--apply`), se valida la configuración y se reporta el plan de limpieza sin efectuar mutaciones en disco (`package_cleaned: false`).
- **Validaciones previas inflexibles**: Antes de iniciar cualquier borrado de fuentes o del paquete, el backend verifica que:
  - `output_root` sea un directorio regular existente y canónico. No puede ser enlace simbólico, unión NTFS (`junction`), raíz del sistema de archivos (`/` o `C:\`) ni la raíz del repositorio.
  - El directorio del paquete sea un hijo directo de `output_root` y su `basename` coincida exactamente con el `package_id` del manifiesto verificado.
  - El ledger privado esté vinculado en `<output_root>/.station-state/<package_id>.json`.
  - El paquete no apunte ni contenga directorios protegidos de estado (`.station-state`, `.receipts`, `.retirement-journals`).
- **Preservación estricta de entorno**: Se elimina exclusivamente la carpeta del paquete verificado tras el retiro exitoso de fuentes, reportando `package_cleaned: true`. La raíz `output_root`, los paquetes vecinos, los recibos diarios y los registros de auditoría se preservan intactos.

---

## 7. Importación en Linux (`import_media_package.php`)

En el servidor Linux, la importación se ejecuta contra el paquete recibido en la zona de entrada. Esto puede ser invocado automáticamente por la entrega vía SSH o de forma manual:

```bash
# Definir la misma clave secreta compartida en el servidor
export KURA_DELIVERY_SECRET="clave_secreta_compartida_super_segura_de_al_menos_32_bytes_123456"

# 1. Verificar el paquete sin modificar la base de datos (verify-only):
php /srv/kurastream/php_backend/scripts/import_media_package.php \
  --package /srv/kura-incoming/shingeki_s01_batch1 \
  --library /srv/kura-media/library \
  --verify-only

# 2. Aplicar importación y generar recibo firmado:
php /srv/kurastream/php_backend/scripts/import_media_package.php \
  --package /srv/kura-incoming/shingeki_s01_batch1 \
  --library /srv/kura-media/library \
  --destination-id linux_production_server \
  --receipt /srv/kura-incoming/receipts/shingeki_s01_batch1.receipt.json \
  --apply
```

El importador:
- Valida la integridad completa del paquete y hashes SHA-256 (`PreparedMediaPackage::verify()`).
- Mueve atómicamente el paquete a `/srv/kura-media/library/Prepared/shingeki_s01_batch1/`.
- Inserta o actualiza los episodios en MariaDB con los metadatos preparados y variantes de audio sin invocar FFmpeg.
- Siembra las fuentes en el directorio final de cachés (`SubtitleCache::fontsDir`).
- Escribe el recibo firmado con HMAC-SHA256 con el estado `"status": "published"`.

---

## 8. Seguridad en el Retiro de Archivos Fuente

La retirada elimina los originales elegibles. El paquete preparado en la
estación, el recibo y los registros se conservan para recuperación; no se
elimina automáticamente toda la carpeta de salida del PC.

Con la cola puedes añadir `--cleanup-package` junto con `--retire-sources`.
En ese caso, `--output` ya identifica la raíz de salida permitida: la cola
retira la copia preparada después de confirmar la entrega y conserva los
recibos y diarios. Un archivo que no pueda borrarse se informa como fallo;
no se confirma una limpieza que quedó incompleta.

Las fuentes de los paquetes publicados se recuperan directamente del paquete
si Linux limpia o pierde su caché. Se verifican sus hashes sin procesar otra
vez el vídeo. Esto también cubre la pérdida de una fuente mientras permanece
el marcador de caché completa.

El retiro de archivos originales en la PC es una operación destructiva controlada que sigue reglas inflexibles:

1. **Nunca automático**: La simple finalización de la copia SCP o de la red **jamás autoriza el borrado** de fuentes.
2. **Recibo publicado obligatorio**: Se exige un recibo firmado por el servidor Linux que coincida con el `manifest_sha256` y `package_id`, con estado `"published"`.
3. **Autenticación del registro privado**: El ledger generado durante la preparación debe contener una firma HMAC válida calculada con el prefijo `"kura-source-ledger-v1\n"` y la clave `KURA_DELIVERY_SECRET`.
4. **Contención en raíz administrada**: Solo se eliminan archivos ubicados estrictamente dentro de `--managed-input-root`. No se permite que apunte a la raíz del disco (`C:\`), al repositorio ni a carpetas con enlaces simbólicos.
5. **Verificación de integridad previa al borrado**: Antes de eliminar cada archivo, se comprueba en el instante que su tamaño y SHA-256 en disco coincidan exactamente con los registrados antes del procesamiento.
6. **Preservación de assets**:
   - Vídeos (`role: "video"`) y subtítulos asociados (`role: "subtitle"`): se retiran (`retire: true`).
   - Carátulas y pósteres compartidos (`role: "asset"`): **nunca se eliminan** (`retire: false`), ya que suelen pertenecer a la serie entera.
7. **Diario de retiro**: Todo retiro escribe un diario atómico `.retirement-journal.json` con la lista de archivos borrados y hashes confirmados.

### 8.1 Limpieza del Paquete Preparado y Recuperación Limitada tras Cleanup

Cuando se utiliza la opción `--cleanup-package --output-root <dir>`, la estación elimina permanentemente la copia de trabajo local del paquete multimedia terminado una vez que el servidor Linux emite el recibo firmado de publicación y se retiran los archivos fuente con `retire: true`.

#### Advertencia sobre Recuperación Limitada (Disaster Recovery)
- **Recuperación en la estación de trabajo**: Dado que tanto los vídeos y subtítulos fuente (marcados con `retire: true`) como el paquete preparado en disco local son eliminados, la estación de trabajo no puede reconstruir localmente el contenido de forma autónoma tras la limpieza.
- **Ubicación canónica definitiva**: La única copia completa y reproducible de los medios reside a partir de ese momento en el servidor Linux (`<library>/Prepared/<package_id>/`).
- **Trazabilidad y auditoría local**: La estación conserva intactos el recibo firmado (`.receipts/<package_id>.receipt.json`), el ledger firmado (`.station-state/<package_id>.json`) y el diario atómico (`.retirement-journals/<package_id>.journal.json`). Ante una catástrofe que requiera re-procesar los medios en la PC, los archivos fuente originales deberán ser restaurados desde copias de seguridad externas o descargados nuevamente desde el servidor Linux.

---

## 9. Reintentos, Idempotencia y Recuperación de Fallos

- **Replay Idempotente de Paquetes Listos**:
  Si un trabajo ya fue preparado exitosamente en la estación, volver a ejecutar `MediaStation::prepare()` o la cola no repite la codificación de vídeo:
  - Calcula el `recipe_hash` del trabajo (`job`, `profile`, `translate`, `analyze_intros`).
  - Si el paquete existe, su manifiesto es válido y los hashes de fuentes coinciden, devuelve `status: ready` con `reused: true` de forma instantánea.
  - Si los episodios, títulos o banderas de procesamiento cambiaron, el hash difiere y **rechaza la reutilización**.
- **Bloqueos Concurrenciales**: Cada trabajo mantiene un archivo `.lock` exclusivo con `flock`. Múltiples trabajadores en paralelo nunca colisionan en el mismo lote.
- **Limpieza de Directorios Temporales**: Todo directorio de trabajo en staging (`.station-stage`) se limpia de forma no destructiva en el bloque `finally` mediante `MediaStation::removeTree()`, el cual elimina únicamente elementos propios sin seguir enlaces ni borrar destinos externos.
- **Reintento de Trabajos**: Si la conexión SSH cae o falta un recurso, el trabajo queda en estado `failed` o `blocked`. El comando `station_queue.php retry` permite reencolarlo sin corromper el estado anterior.

> [!NOTE]
> **Validación completada**: el flujo real PC → SSH → Linux, el recibo firmado y la retirada verificada pasaron. El ensayo Docker final aprobó sus cinco fases con salida 0, incluyendo reproducción preparada sin FFmpeg y subida administrativa con bytes exactos. Consulta [el veredicto de producción](ESTADO_PRODUCCION.md) para las evidencias y los pasos de instalación en el destino.

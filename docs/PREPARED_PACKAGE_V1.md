# Contrato de paquetes preparados v1

Contrato de integración para la implementación PC → Linux. Las rutas del
manifiesto son relativas POSIX al paquete; nunca contienen rutas de Windows.
Los originales y el registro privado de la estación no viajan en el manifiesto.

```json
{
  "schema_version": 1,
  "package_id": "job_20261116_001",
  "profile": "h264-aac-stereo-v1",
  "created_at": "2026-11-16T00:00:00Z",
  "show": {"id": "demo", "title": "Demo", "media_type": "anime"},
  "assets": {"poster": "images/poster.jpg", "backdrop": "images/backdrop.jpg"},
  "episodes": [{
    "id": "demo_S1_E1",
    "season_number": 1,
    "episode_number": 1,
    "title": "Episodio 1",
    "video_path": "media/S01E01.mp4",
    "probe": {"duration": 60, "video_codec": "h264", "pix_fmt": "yuv420p", "bit_depth": 8,
      "audio_tracks": [{"index": 1, "track_number": 0, "codec": "aac", "channels": 2, "language": "jpn"}],
      "subtitle_tracks": [], "chapters": [], "resolution": "640x360", "fps": 24},
    "audio_variants": [{"track_number": 0, "path": "media/S01E01.mp4"}],
    "subtitle_tracks": [{"index": "ext0", "track_number": 0, "language": "spa", "title": "Español",
      "codec": "ass", "source": "external", "path": "subtitles/S01E01.spa.ass"}],
    "fonts": [],
    "thumbnail_path": "images/S01E01.jpg",
    "timings": {"intro_start": null, "intro_end": null, "intro_source": "none",
      "outro_start": null, "outro_end": null, "outro_source": "none"}
  }],
  "steps": {"media": "complete", "subtitles": "complete", "fonts": "complete",
    "images": "complete", "intros": "complete", "translation": "not_requested"},
  "files": {"media/S01E01.mp4": {"size": 1234, "sha256": "64 lowercase hexadecimal characters"}}
}
```

El ejemplo abrevia el inventario: en un paquete válido `files` incluye todos
los archivos regulares salvo `manifest.json`, sin entradas extra ni faltantes.
Todas las referencias deben existir en ese inventario. Cada episodio tiene
vídeo real H.264 de 8 bits, audio AAC estéreo y una variante MP4 preparada por
pista adicional; no se pierde ningún idioma. `probe` corresponde a la salida,
no a los índices de streams del original. Los subtítulos del catálogo apuntan
a ASS externos ya preparados. Las fuentes acompañan los ASS aunque el MP4 no
contenga adjuntos. Pistas no procesables impiden marcar el paquete como listo.

`package_id` usa `[A-Za-z0-9][A-Za-z0-9_-]{0,63}`. Los pasos obligatorios se
marcan `complete` o `not_applicable`; `translation` puede además ser
`not_requested` si se deshabilitó explícitamente. Un estado bloqueado no es
publicable. Por defecto se solicita inglés → español solo cuando falta español.

## Interfaces compartidas

`MediaStation::prepare(array $job, string $outputRoot, array $options = []): array`
prepara un paquete en `$outputRoot/<package_id>`; opciones `apply` (false por
defecto), `translate` (true), `translate_url` (loopback), `analyze_intros` (true),
`timeout_seconds` y `progress` (callback opcional por fase). Devuelve
`status: ready|planned|blocked`, `package_dir`, `manifest_sha256` cuando listo y
`source_ledger` (ruta privada, fuera del paquete). Un error no crea un paquete listo.

Trabajo: `package_id`, `created_at`, `show` y `episodes`; cada episodio aporta
`source_file`, `season_number`, `episode_number`, `title` opcional y `id` opcional
(por defecto `<show.id>_S<season>_E<episode>`). `assets` puede aportar rutas locales
`poster` y `backdrop`.

Registro privado de la estación (`<outputRoot>/.station-state/<package_id>.json`):
conserva los metadatos de las fuentes fuera del inventario del paquete público:
`schema_version` (1), `package_id`, `status` (`ready|planned|blocked|failed|retired`),
`manifest_sha256`, `created_at`, `recipe_hash` (SHA-256 de `job`, `profile` y opciones
`translate` y `analyze_intros` en JSON canónico), `job` y `sources`. Cada entrada
de `sources` contiene:
- `path`: ruta canónica absoluta del archivo en el sistema de origen.
- `size`: tamaño entero en bytes.
- `sha256`: hash en minúsculas de 64 caracteres hexadecimales.
- `role`: `'video'` | `'subtitle'` | `'asset'`.
- `retire`: booleano (`true` para vídeo y subtítulos sidecar propios; `false` para assets compartidos).
- `episode_id`: identificador de episodio asociado (opcional en assets).

Autenticación del registro: si se define `KURA_DELIVERY_SECRET` (al menos 32 bytes exactos),
el registro incluye `signature`: `hash_hmac('sha256', "kura-source-ledger-v1\n" . PreparedMediaPackage::canonicalJson($ledgerSinFirma), $secret)`.
La estación y el servicio de retiro rechazan reutilizar o retirar fuentes sin verificar previamente
esta firma. Reintentar un trabajo listo verifica `recipe_hash`, el inventario y los hashes de fuentes.

`PreparedMediaPackage` ofrece:

- `canonicalJson(array $value): string`, con claves de objetos ordenadas.
- `validateRelativePath(string $path): string`, devuelve la ruta válida o lanza.
- `inventory(string $directory): array`, sin incluir `manifest.json`, rechaza enlaces.
- `writeManifest(string $directory, array $manifest): string`, calcula inventario,
  valida referencias/estado y escribe JSON completo; devuelve SHA-256 del manifiesto.
- `verify(string $directory): array`, devuelve manifiesto tras validar formato,
  rutas, inventario exhaustivo, tamaño y SHA-256. No invoca FFmpeg/ffprobe.
- `signReceipt(array $body, string $secret): array` y
  `verifyReceipt(array $receipt, string $secret): array`; HMAC-SHA256 sobre JSON
  canónico del cuerpo, devuelve cuerpo validado y comprueba firma con tiempo constante.

Recibo: `{"body":{"schema_version":1,"package_id":"...","manifest_sha256":"...",
"status":"published","published_at":"...","destination_id":"..."},"signature":"..."}`.
La clave llega exclusivamente por `KURA_DELIVERY_SECRET` y tiene al menos
32 bytes; nunca se incluye en paquetes, argumentos de procesos o logs.

## Publicación e importación

`PreparedMediaImporter::import(string $packageDirectory, string $libraryDirectory,
string $secret, array $options = []): array` devuelve recibo firmado. Opciones:
`apply` (false por defecto), `destination_id` (obligatorio al aplicar),
`receipt_path` (opcional, además del recibo duradero del receptor).

Destino inmutable: `<library>/Prepared/<package_id>/`. Ese nivel no forma parte
del escaneo tradicional Anime/Movies; sus episodios se registran directamente
desde el manifiesto. Se preservan datos de usuarios y marcas manuales/capítulos.
Colisiones de IDs o destinos ajenos se rechazan; reintentos del mismo paquete
verifican destino/recibo y son idempotentes. Un fallo no autoriza borrar origen.
El importador deja diario recuperable para el límite filesystem/transacción y
solo firma `published` cuando BD, recursos y cachés estén disponibles.

En `audio_tracks`, el importador añade `prepared_path` relativo a la biblioteca
y `prepared_profile: "h264-aac-stereo-v1"` por pista. Backend y web resuelven
estas variantes preparadas; clientes nativos pueden usar el MP4 principal con
todas sus pistas. No hace falta una migración nueva para esos campos JSON.

Los ASS se registran con ruta externa final; sus fuentes se siembran mediante
`SubtitleCache::fontsDir($rutaFinal)` y marcador completo, nunca copiando claves
de Windows. La importación y reproducción del paquete no repiten FFmpeg/ffprobe.

La estación reserva trabajos exclusivos y conserva estado privado con hashes
de los originales. Transporte y limpieza exigen recibo firmado ligado al hash
del manifiesto; limpiar fuentes requiere una raíz de entrada administrada
explícita, comprobar nuevamente hashes y no seguir enlaces. Nada se elimina
por defecto ni por el mero éxito de SCP.

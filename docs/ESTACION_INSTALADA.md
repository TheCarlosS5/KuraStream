# Estación Windows y servidor Debian instalados

Despliegue realizado el 16 de noviembre de 2026, hora de Bogotá.

Web pública: **https://kurastream.online**; APK actualizado **2.8.0**.
Consulta [dominio, firma del APK y acceso administrativo](DOMINIO_CLOUDFLARE.md).

Web LAN: **http://192.168.18.38:3000**. El `/24` describe la subred;
no se añade a la dirección del navegador ni de SSH.

## Procesar desde el escritorio

Abre **KuraStream - Procesar y enviar** en el escritorio.

1. Elige **1** para abrir `C:\KuraPipeline\entrada`.
2. Copia allí una carpeta por serie o lote. Coloca los vídeos y sus
   subtítulos juntos. Usa nombres como `S01E01.mkv` y
   `S01E01.eng.srt` / `S01E01.spa.ass`. Puedes añadir `poster.jpg`
   y `backdrop.jpg` en la carpeta de la serie.
3. Elige **2**, selecciona esa carpeta y escribe el título y el ID de la
   serie. Si ya existe en KuraStream, usa su ID existente para añadir
   episodios a la misma serie. Revisa temporada y primer episodio:
   los nombres `SxxExx` tienen prioridad; los demás se numeran por orden
   de ruta a partir de tus respuestas.
4. La estación prepara el lote, traduce inglés a español únicamente
   cuando falta español, genera variantes de audio, miniaturas y análisis,
   y lo envía por SSH. Los archivos existentes con español se conservan.
5. Debian verifica los hashes, importa y devuelve un recibo firmado.
   **Solo entonces se borran los vídeos y sidecars originales de Entrada
   y la copia preparada de ese lote.** Las imágenes compartidas, recibos
   y registros privados permanecen.

La opción **3** procesa continuamente trabajos ya encolados; no vigila ni
importa automáticamente todas las carpetas de Entrada. La **4** muestra
el estado; la **7** vuelve a encolar un trabajo fallido o bloqueado una
vez corregida su causa. Si un paquete queda bloqueado, los originales
permanecen. HDR y subtítulos bitmap sin OCR se bloquean expresamente.

La opción 2 prepara series/anime. Para películas o metadatos más completos,
crea un JSON de trabajo siguiendo [PC → Linux](PC_A_LINUX.md) y encola:

```powershell
& .tools/php/php.exe -c php.ini php_backend/scripts/station_queue.php enqueue `
  --job C:\KuraPipeline\trabajos\mi-trabajo.json `
  --queue C:\KuraPipeline\cola
```

Después usa la opción 3 del acceso directo. Los JSON creados por el menú
quedan en `C:\KuraPipeline\trabajos`; la cola en `cola`, los paquetes
temporales en `salida` y los logs del traductor en `logs`.

Para validar la conexión sin procesar ni borrar medios:

```powershell
.\processing\start-station.ps1 -Action Validate
.\processing\start-station.ps1 -Action Status
```

La configuración privada está en
`%LOCALAPPDATA%\KuraStreamStation`. El secreto de firma se guarda cifrado
con DPAPI para este usuario de Windows. SSH usa una clave dedicada y la
clave del servidor fijada en `known_hosts`; no se guarda la contraseña
SSH en el launcher ni en Git. No compartas esa carpeta privada.

El traductor se inicia localmente al procesar, si hace falta. La ventana
de procesamiento debe permanecer abierta durante el trabajo. No ejecutes
varios procesos de la estación sin necesidad.

## Instalación del receptor

- Código activo: `/srv/kurastream/current`, enlace a
  `/srv/kurastream/releases/20261117-957a71a`.
- Biblioteca conservada: `/home/carlos/KuraStream/library` (unos 118 GB).
- Configuración privada conservada: `/srv/kurastream/shared`.
- Entrada SSH: `/srv/kurastream/incoming`; recibos: subcarpeta `receipts`.
- Caché: `/var/cache/kurastream/subtitles`.
- Respaldos diarios: `/var/backups/kurastream/daily`.
- Servicios: `nginx`, `php8.4-fpm`, `kurastream-worker`, `mariadb`.

Nginx sirve los archivos; PHP-FPM autoriza y atiende la API. Los pools
se ajustaron a seis procesos API y cuatro de streaming para compartir
los 3.7 GiB de RAM con KuraGames, KuraOS y KuraScroll. El mantenimiento
usa `deploy/storage-worker.php`: evita el escaneo y la extracción
programada de subtítulos antiguos; mantiene respaldos y tareas ligeras.

El puerto sigue siendo 3000. Se deshabilitó el servicio antiguo
`kurastream.service` que usaba `php -S`. Los otros tres servicios siguen
activos. La descarga se actualizó después al APK 2.8.0 ya compilado y
verificado, sin recompilar Android; revisa la nota de firma en la guía del dominio.

La biblioteca antigua no se recodificó ni se tradujo en bloque: este
despliegue preserva los 244 episodios existentes. El flujo preparado se
aplica a los trabajos enviados desde la estación. Algunas funciones
antiguas solicitadas manualmente, como transcodificar medios anteriores,
todavía pueden usar el procesador del receptor. Para el flujo ligero,
ingresa los nuevos medios por la estación y evita esas funciones en Debian.

La web LAN conserva HTTP; la web pública usa HTTPS mediante Cloudflare
Tunnel en Debian, con certificado válido. El contexto seguro se verificó
en navegador. Los detalles y las limitaciones del proveedor están en
[Dominio Cloudflare](DOMINIO_CLOUDFLARE.md).

## Comprobaciones realizadas

- Respaldo de código/configuración y base real antes del cambio.
- Restauración del respaldo en una base `_test`, con recuentos iguales.
- Nueva versión probada con una copia de la base y puerto interno 3001.
- Flujo Windows → SSH → Debian con traducción real, recibo firmado y
  eliminación verificada de archivos sintéticos propios.
- Reproducción completa, audio alternativo, HEAD y rangos con bytes
  exactos; español ASS servido y cero llamadas FFmpeg durante esas pruebas.
- Cambio a producción con los recuentos de usuarios, perfiles, catálogo,
  historial y favoritos conservados.
- Lectura por rangos de un vídeo existente; navegador HTTP 200 sin
  errores JavaScript; respaldo automático generado y gzip validado.
- Base de aceptación y sus permisos temporales eliminados.

Evidencias locales en `.artifacts/debian-*.log` y
`.artifacts/debian-production-browser.png`. El APK previo sigue disponible.

## Recuperación

Respaldo protegido en Debian:
`/var/backups/kurastream/deploy-20261117-0340-957a71a`.
Contiene `previous-app.tar.gz`, `database.sql.gz`, la copia final previa
al cambio `database-final.sql.gz`, el servicio antiguo y los recuentos.
No contiene otra copia de los 118 GB de vídeos: esos archivos no se movieron.

Para volver temporalmente al código antiguo, sin sobrescribir datos:

```bash
sudo systemctl stop kurastream-worker
sudo cp /var/backups/kurastream/deploy-20261117-0340-957a71a/staging-nginx.conf /etc/nginx/conf.d/kurastream.conf
sudo nginx -t && sudo systemctl reload nginx
sudo systemctl enable --now kurastream.service
```

Esto libera el puerto 3000 y arranca la carpeta antigua conservada. La base
actual permanece; no restaures automáticamente el dump porque perderías
los cambios de los usuarios posteriores al despliegue. Si una recuperación
requiere restaurarla, detén los escritores, crea antes otro respaldo y
restaura únicamente el dump elegido de forma explícita.

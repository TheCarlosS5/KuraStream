# KuraStream: código validado para despliegue

> Dominio público configurado posteriormente: **https://kurastream.online**.
> APK **2.8.0**, descarga verificada; consulta [DOMINIO_CLOUDFLARE.md](DOMINIO_CLOUDFLARE.md).

> **Actualización: desplegado en Debian real** el 16 de noviembre de 2026
> en **http://192.168.18.38:3000**, por autorización posterior del usuario.
> Se conservaron biblioteca y datos. Consulta [la instalación y el acceso
> directo de procesamiento](ESTACION_INSTALADA.md). El informe siguiente
> conserva la aceptación previa al despliegue.

Revisión cerrada el 16 de noviembre de 2026 en
`codex/audit-loop-2026-11-15`.

**Veredicto: la versión está lista para desplegarse.** Se completaron las
correcciones y el ensayo real de las imágenes Docker, además del ensayo
nativo Linux. La auditoría se detiene aquí como pidió el usuario.

## Evidencia de aceptación

| Control | Resultado |
| --- | --- |
| Backend y MariaDB desechable | **106/106 suites aprobadas**, sin fallos ni omisiones |
| Navegadores de escritorio y móvil | **83 aprobadas**, una omisión prevista de un caso exclusivo de escritorio que sí pasó en escritorio |
| Build de producción | **3/3 aprobadas**; ESLint, construcción y catálogo aprobados |
| Docker real | **Salida 0**, cinco fases completas y marcador SUCCESS |
| PHP y Nginx de las imágenes | PHP **8.4.27**, pdo_mysql/pdo_sqlite/curl/mbstring presentes; Nginx **1.30.6** |
| Permisos de producción | CLI de fixtures y pools FPM como kurastream, UID 1000; Nginx en otro contenedor con otro UID |
| Exclusión de credenciales | Comprobación dentro de la imagen: archivos sensibles ausentes y router/worker/entrypoint presentes; se usaron sentinelas vacíos propios, nunca secretos del usuario |
| Reproducción preparada | **13 comprobaciones HTTP aprobadas**: autenticación, acceso interno, bytes exactos, audio alternativo, rangos, HEAD, ASS, fuentes y restricciones infantiles; **cero llamadas FFmpeg** en el receptor |
| Subida administrativa | Multipart seguido de reproducción **200/206 con bytes exactos** |
| Traducción | Inferencia real local inglés→español y ASS con tiempos preservados; se omite si ya hay español |
| Ciclo de cachés | Fuentes recuperadas tras ocho días de antigüedad o pérdida parcial, desde el paquete y sin FFmpeg |
| PC → SSH → Linux | Entrega real con recibo firmado, retirada de originales y copia preparada; póster compartido, recibo y ledger conservados |

La imagen Nginx se actualizó a la versión estable con las correcciones
publicadas en [los avisos oficiales](https://nginx.org/en/security_advisories.html).

## Artefactos revisados

- Aplicación: `sha256:a2450b007b5a5c4f46cd9a7381e0602729795fe4a6dbb33906d2bc031e3d9922`.
- Nginx: `sha256:21b85db53f077dbfc69594f34eb7be4c5659ffe8da8f4abdbf3428c373ef78fc`.
- Código funcional de la estación: `2064a56`, fuentes `d5fe518`, CLI `b35e5b2`.
- Imagen Nginx corregida: `708fa80`; harness con usuario no privilegiado: `b09f14e`.

Evidencia local ignorada por Git:

- `.artifacts/root-production-final-php.txt`.
- `.artifacts/root-prepared-full-browser.txt`, `.artifacts/root-final-prepared-dist.txt`.
- `.artifacts/root-docker-production-stack.log`, `.artifacts/root-docker-final-acceptance.txt`.
- `.artifacts/root-docker-php-extensions.txt`, `.artifacts/root-docker-nginx-version.txt`.
- `.artifacts/root-final-ssh-working-copy-cleanup.txt`.
- `.artifacts/root-prepared-font-prune-before.txt`, `.artifacts/root-prepared-font-prune-after.json`.

El ensayo Docker dejó una advertencia de timeout en una consulta secundaria
de color de ffprobe durante la preparación bajo emulación. El paquete y sus
salidas posteriores se verificaron y todas las comprobaciones obligatorias
pasaron; no se desactivaron ni sustituyeron por aserciones eliminables.

## Instalación en el destino

La validación utilizó una VM Linux propia y bases terminadas en `_test`.
El servidor Debian real no se contactó ni se modificó; tampoco se publicó
la rama ni se afirma una ejecución remota de CI. El workflow actualizado
queda disponible para ejecutarse al publicar la rama por el procedimiento
habitual.

Antes de instalar en el destino, el operador debe configurar sus secretos,
rutas y acceso HTTPS, conservar un respaldo restaurable y la versión anterior.
Las pruebas de respaldo/restauración se ejecutaron sobre datos desechables;
no se verificó un respaldo del servidor real.

El flujo y los comandos están en [PC → Linux](PC_A_LINUX.md). El perfil
soportado, y los casos HDR/bitmap que se bloquean expresamente, están
documentados allí y en [el contrato del paquete](PREPARED_PACKAGE_V1.md).
La limpieza de la copia preparada es opcional y exige retirada verificada.
La inferencia local se configura con [el README del traductor](../processing/translator/README.md).

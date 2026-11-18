# Dominio público y APK publicados

Configurado el 16 de noviembre de 2026, hora de Bogotá.

- Web: **https://kurastream.online**.
- También funciona **https://www.kurastream.online**.
- APK: **https://kurastream.online/api/app/android/download**.
- Información de versión: **https://kurastream.online/api/app/android**.
- El acceso LAN sigue en **http://192.168.18.38:3000**.

## DNS y túnel

Hostinger conserva el registro del dominio. Sus nameservers se cambiaron
a `aria.ns.cloudflare.com` y `steven.ns.cloudflare.com`. Cloudflare ya
mostró la zona activa. El certificado Universal SSL se emitió y HTTPS se
comprobó sin omitir la verificación del certificado.

El registro raíz es CNAME proxied hacia
`cedd59ae-2914-4421-9b0a-2a06a1e81c2f.cfargotunnel.com`; `www` conserva
su CNAME al dominio raíz. El túnel **KuraStream Debian** tiene rutas
publicadas para ambos hostnames hacia `http://127.0.0.1:3002`.
El túnel anterior de otra aplicación no se modificó.

En Debian corre `cloudflared-kurastream.service`, habilitado al arrancar,
con usuario de sistema `cloudflared`, reinicio ante fallos y límite de
192 MiB. Se instaló cloudflared 2026.11.0 desde el repositorio APT firmado
oficial. No requiere abrir puertos del router ni mantener Windows encendido.

El token queda en `/etc/cloudflared/kurastream.token`, modo 0640,
propietario `root:cloudflared`; no está en Git ni en los argumentos del
proceso. Se retiró su copia temporal en Windows y en la carpeta de Carlos.
Las métricas solo escuchan en `127.0.0.1:20241`.

## Nginx y caché

La web LAN mantiene el puerto 3000. La entrada del túnel escucha únicamente
en `127.0.0.1:3002`. Nginx confía en `CF-Connecting-IP` solo desde loopback
y pasa la IP real a PHP para los límites de peticiones. El mapa de HTTPS
se aplica a ese listener; el inicio de sesión público comprobó cookies
`Secure` y `HttpOnly`. HTTP público redirige con 308 a HTTPS.

Archivos de la instalación:

- `/etc/nginx/conf.d/00-kurastream-tunnel-map.conf`: copia de
  `deploy/nginx/cloudflare-tunnel-map.conf`, en contexto `http`.
- `/etc/nginx/kurastream.d/cloudflare-tunnel.conf`: copia de
  `deploy/nginx/cloudflare-tunnel-server.conf`, incluida en el servidor.
- `/etc/nginx/conf.d/kurastream.conf`: su parámetro FastCGI es
  `fastcgi_param HTTPS $kura_external_https if_not_empty;`.

Al regenerar la configuración principal desde la plantilla, conserva ese
parámetro y los dos includes de la instalación. Antes de recargar, ejecuta
`sudo nginx -t`. El servicio versionado está en
`deploy/systemd/cloudflared-kurastream.service`.

Se desplegó una regla de caché activa llamada
**KuraStream API y medios autenticados sin cache**, acción **Bypass cache**:

```text
(starts_with(http.request.uri.path, "/api/") or starts_with(http.request.uri.path, "/_media/"))
```

No se trata de una forma de eludir límites del proveedor. La
[documentación de Cloudflare](https://developers.cloudflare.com/cloudflare-one/faq/cloudflare-tunnels-faq/)
indica que servir vídeo y archivos grandes mediante su CDN requiere un
servicio de pago específico en los planes Free/Pro/Business. La conexión
y las pruebas técnicas pasaron, pero este túnel gratuito no debe
considerarse una solución ilimitada de distribución de vídeo. No se
contrató un servicio de pago como parte de este despliegue.

## APK 2.8.0

Se reemplazó la descarga antigua 2.7.1 por el APK 2.8.0, versionCode 14,
variante **debug**, aplicación `com.kurastream.app.debug`, compilado el
15 de noviembre con las fuentes actuales. No había archivos de fuentes
Android posteriores al APK. Se verificó la firma y el manifest, y se
descargó por la URL pública comprobando el hash exacto:

```text
a5599a7b95e09f3ad9d76b3a8726b71d8122a4635c9aac50c26e0bb61990d20b
```

La firma difiere de la descarga 2.7.1 anterior. **Para actualizar desde
esa versión hay que desinstalarla e instalar esta.** Se pierden los
ajustes locales y la sesión del teléfono; cuenta e historial permanecen
en Debian. No se encontró la clave anterior en las ubicaciones revisadas.

El APK y `app-release.json` están en
`/srv/kurastream/shared/apk-2.8.0`. Se conservó el APK anterior en la
carpeta original de Carlos. `ANDROID_APK_PATH` se actualizó en los pools
FPM y el entorno del wrapper CLI. La respuesta pública anuncia la versión,
variante, tamaño y SHA-256 del archivo que realmente se sirve.

También se corrigió `scripts/generate_app_release.mjs`: su detección de
ejecución CLI ahora funciona con rutas de Windows; las cuatro pruebas
de generación de metadatos pasaron, incluida la ejecución del CLI.

## Acceso administrativo

La contraseña de ejemplo del administrador de entorno era rechazada por
el backend. Se sustituyó por una aleatoria, guardada como bcrypt en la
configuración privada del servidor; el inicio de sesión HTTPS pasó.
Las cuentas de MariaDB permanecen intactas.

En el escritorio de Windows está **KuraStream - Acceso administrador**.
Abre un archivo privado en `%LOCALAPPDATA%\KuraStreamStation`, accesible
solo para este usuario y SYSTEM. No se publicó la contraseña en Git,
capturas, logs ni en esta guía. El respaldo previo de configuración es
solo para recuperación; no restaures la contraseña de ejemplo.

## Evidencias y operación

Se verificaron salud pública HTTPS para ambos nombres, navegador sin
errores JavaScript, contexto seguro, descarga exacta del APK, reproducción
por rangos de un vídeo existente, rechazo anónimo después de la petición
autorizada, ausencia de caché compartida en la API y cookie segura al entrar.

Evidencia local ignorada: `.artifacts/debian-public-acceptance.log`,
`.artifacts/debian-apk-published.log`, `.artifacts/cloudflare-public-browser.png`,
`.artifacts/debian-tunnel-readonly-check.log`.

```bash
sudo systemctl status cloudflared-kurastream nginx php8.4-fpm kurastream-worker
sudo journalctl -u cloudflared-kurastream -n 30 --no-pager
curl --fail https://kurastream.online/api/health
```

Para despublicar el túnel sin detener el acceso LAN:
`sudo systemctl disable --now cloudflared-kurastream`.
La configuración previa de Nginx quedó en
`/var/backups/kurastream/cloudflare-20261117/nginx-before.conf`.
Si restauras ese archivo, retira también el include del listener 3002
antes de recargar. Consulta [Estación instalada](ESTACION_INSTALADA.md)
para el flujo Windows → Debian y la recuperación de la aplicación.

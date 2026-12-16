# Google Drive (v0.2.0, etapa 3A: capa de almacenamiento)

Capa transversal para gastos, bitácoras, evidencias y reportes. **No incluye**
OCR de tickets ni el módulo de gastos (etapas posteriores).

## Seguridad

- Permiso único: `https://www.googleapis.com/auth/drive.file` (solo archivos
  creados por Dayana). No se piden permisos generales de Drive.
- Solo el administrador (`TELEGRAM_ALLOWED_USER_ID`) puede conectar.
  `/drive conectar` entrega un **enlace firmado, de 10 min** que redirige a
  Google; el `state` es aleatorio, caduca y se consume una sola vez.
- Los tokens se guardan **cifrados** (APP_KEY) y no salen en JSON, logs ni
  Telegram. Si cambias `APP_KEY`, hay que reconectar.
- Nunca se publica un archivo: compartir es solo `type=user`, `role=reader`
  a un correo concreto (`GoogleDriveService::shareReadOnly`).
- Temporales en el disco privado `drive_temp` (`storage/app/private/drive-temp`,
  sin URL pública), con nombre aleatorio.

## Instalación (equipo local, redirect `localhost`)

1. En `.env` (nunca en git) define `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`
   y `GOOGLE_REDIRECT_URI=http://localhost:8000/integrations/google/callback`
   (debe coincidir exactamente con el de Google Cloud).
2. `php artisan migrate` (3 tablas nuevas, aditivas) y `php artisan serve`
   (puerto 8000).
3. En Telegram: `/drive conectar` → abre el enlace en el navegador del mismo
   equipo → acepta con la cuenta de prueba → "Google Drive conectado".
4. `/drive` muestra el estado; `/drive desconectar` revoca el acceso.

La app OAuth está "en pruebas": el refresh token de apps en pruebas caduca a
los 7 días; si pasa, `/drive` pedirá reconectar.

### VPS (pendiente, requiere autorización)

Hace falta un redirect URI **HTTPS** del dominio del VPS agregado en Google
Cloud, `GOOGLE_REDIRECT_URI` con ese valor, y `APP_URL` correcto. No se ha
configurado ni desplegado nada.

## Estructura en Drive (jerarquía)

```
Dayana Assistant /
  <Área> /
    Gastos / <Año> / <NN - Mes> / <Viaje> / Comprobantes | Reportes
    Servicios / <Cliente> / <Visita u orden de trabajo> / Fotografías | Reportes
    Documentos generales
  Pruebas
```

Se describe con `App\Support\DriveDestination`:

```php
DriveDestination::expense('termsa', '2026-03-14', 'Viaje a Hermosillo', 'Comprobantes');
DriveDestination::service('termsa', 'Cliente Norte', 'OT-0042', 'Fotografías');
DriveDestination::general('termsa');
DriveDestination::test();            // fuera de cualquier área
```

Las carpetas se crean **bajo demanda**, una sola vez: búsqueda previa en Drive
(se adopta una existente), caché local de ids (`drive_folders`) y candado
contra duplicados concurrentes. Los nombres se limpian (sin `/`, `\` ni
caracteres de control). Sin `destination`, `store()` usa la ruta anterior
(`Área / Proyecto|General / categoría`).

### Nombres de archivo

En Drive: `2026-03-14_comprobantes_ticket-gasolina_a1b2c3.png`
(fecha, subcarpeta, nombre original legible y 6 caracteres del SHA-256).
El nombre original se conserva en MySQL (`drive_files.original_name`), junto
con `drive_name`, `drive_path` (ruta), `sha256`, `size_bytes` y `mime_type`.

## Uso desde código

```php
$file = app(DriveStorageService::class)->store($user, [
    'contents' => $bytes,            // o 'path' => '/ruta/local'
    'name' => 'ticket.jpg',
    'workspace' => 'termsa',
    'project' => null,               // opcional
    'category' => 'gastos',
    'idempotency_key' => 'gasto-123', // opcional
]);
// $file->drive_file_id, ->drive_folder_id, ->web_view_link
```

- Valida categoría, área/proyecto autorizados, tamaño (`ASSISTANT_DRIVE_MAX_MB`)
  y tipo **por contenido** (jpg, png, webp, heic, pdf, txt, csv, docx, xlsx).
- Sin `idempotency_key`, mismo contenido + mismo destino = mismo archivo.
- Idempotencia: cada archivo lleva la marca `dayana_key` en Drive; si un
  timeout pierde la respuesta, el reintento lo encuentra y no lo duplica.
- Reintentos con espera exponencial para red, 429, 5xx y límites de cuota;
  los errores 4xx permanentes no se reintentan. El token se renueva solo.
- El temporal se borra **únicamente** tras guardar el registro como
  `uploaded`. Si algo falla, queda y se reintenta con `/drive reintentar` o
  `php artisan drive:retry-pending`.

## Verificación de integridad

`php artisan drive:local upload` sube una imagen PNG real (480x270, o la que
indiques con `--file=ruta.jpg`) y compara, antes de subir y después de
descargar desde Drive: tamaño, MIME, MD5 y SHA-256. Opciones: `--kind=test`
(por defecto), `expense`, `service` o `general`; `--workspace=`; `--new`.

## Variables

Ver `.env.example` (`GOOGLE_*`, `ASSISTANT_DRIVE_*`).

## Pruebas

`tests/Feature/GoogleDriveTest.php` (APIs de Google simuladas; sin red ni
credenciales).

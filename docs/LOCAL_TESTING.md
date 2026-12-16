# Pruebas locales de v0.2.0 (Windows / PowerShell)

Reglas: el VPS no se toca; no se usa `migrate:fresh` ni `db:wipe`; no se
arranca `telegram:listen`, `queue:work` ni nada que use el token del bot de
producción; los secretos se escriben solo en tu `.env` y nunca se pegan en
chats. Ejecuta todo desde la carpeta del proyecto:

    cd C:\Users\juan9\OneDrive\Escritorio\Proyectos\jh-assistant

## FASE 1: Identificar la configuración (solo lectura, sin secretos)

    git status
    git log --oneline -3
    php artisan --version

Valores NO secretos del `.env` (imprime solo estas claves):

    Get-Content .env | Where-Object { $_ -match '^(APP_ENV|APP_URL|DB_CONNECTION|DB_HOST|DB_PORT|DB_DATABASE|QUEUE_CONNECTION|CACHE_STORE|TELEGRAM_MODE)=' }

Qué claves secretas existen, sin mostrar valores:

    Select-String -Path .env -Pattern '^(TELEGRAM_BOT_TOKEN|OPENAI_API_KEY|GOOGLE_CLIENT_ID|GOOGLE_CLIENT_SECRET|APP_KEY)=.+' | ForEach-Object { ($_.Line -split '=')[0] + '=<definido>' }

Que no haya procesos de Dayana corriendo (listener/worker con el token real):

    Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Select-Object ProcessId, CommandLine

Estado de la base de desarrollo (solo lectura):

    php artisan migrate:status
    php artisan db:show --counts

Guarda la salida de `db:show --counts`: se compara después.

## FASE 2: Base aislada y MysqlMigrationsTest

Ubica el cliente de MySQL (`where.exe mysql`; si no aparece, usa su ruta
completa, p. ej. `C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe`).

    mysql -u root -p

Dentro de MySQL (elige tú la contraseña de `dayana_verify`; no la pegues en chats):

    CREATE DATABASE jh_assistant_verify CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER 'dayana_verify'@'localhost' IDENTIFIED BY 'ELIGE_UNA_CONTRASEÑA';
    GRANT ALL PRIVILEGES ON jh_assistant_verify.* TO 'dayana_verify'@'localhost';
    SHOW DATABASES;
    EXIT;

Ese usuario solo tiene permisos sobre `jh_assistant_verify`: aunque algo
fallara, no puede tocar la base de desarrollo.

Correr la prueba (variables solo para esta ventana de PowerShell):

    $env:MYSQL_VERIFY_DATABASE = "jh_assistant_verify"
    $env:MYSQL_VERIFY_USERNAME = "dayana_verify"
    $sec = Read-Host "Contraseña de dayana_verify" -AsSecureString
    $env:MYSQL_VERIFY_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec))
    php artisan test --filter=MysqlMigrationsTest
    Remove-Item Env:MYSQL_VERIFY_*

Esperado: 1 passed. Por qué no toca tu base: PHPUnit usa SQLite en memoria
(`phpunit.xml`); la prueba arma su propia conexión solo con `MYSQL_VERIFY_*`,
exige nombre terminado en `_verify`, aborta si coincide con cualquier
conexión configurada o si la base no está vacía, y revierte al terminar.

Comprobación de que nada cambió:

    php artisan db:show --counts      # igual que en la Fase 1
    mysql -u dayana_verify -p -e "USE jh_assistant_verify; SHOW TABLES;"   # vacía

**ALTO: pega los resultados antes de seguir.**

## FASE 3: Respaldo de la base local

Usa `--result-file` (con `>` PowerShell 5 guarda en UTF-16 y corrompe el dump):

    New-Item -ItemType Directory -Force C:\Users\juan9\backups\dayana | Out-Null
    $f = "C:\Users\juan9\backups\dayana\dev_" + (Get-Date -Format "yyyyMMdd_HHmm") + ".sql"
    mysqldump -u TU_USUARIO_DEV -p --single-transaction --routines --triggers --default-character-set=utf8mb4 --result-file=$f NOMBRE_BASE_DEV
    (Get-Item $f).Length
    Select-String -Path $f -Pattern "Dump completed"

(`NOMBRE_BASE_DEV` = el `DB_DATABASE` de la Fase 1.) Debe pesar más de 0 y
mostrar "Dump completed". Guárdalo fuera del repositorio.

Opcional, probar que el respaldo se puede restaurar (en la base de pruebas,
nunca en la de desarrollo):

    mysql -u dayana_verify -p jh_assistant_verify -e "source C:/Users/juan9/backups/dayana/ARCHIVO.sql"
    mysql -u dayana_verify -p -e "USE jh_assistant_verify; SHOW TABLES;"

Si lo haces, vacía la base de pruebas después (`DROP DATABASE` solo de
`jh_assistant_verify`, desde root) y vuelve a crearla vacía antes de repetir
MysqlMigrationsTest.

## FASE 4: Migraciones sobre la base local (con autorización)

Sin cambiar nada, ver qué se aplicaría:

    php artisan migrate:status
    php artisan migrate --pretend

Deben aparecer SOLO 6 migraciones nuevas (todas `create_*`: memories,
memory_events, conversation_summaries, google_connections, drive_folders,
drive_files). **ALTO: pega el estado y espera autorización.** Con la
autorización:

    php artisan migrate
    php artisan migrate:status
    php artisan db:show --counts

Verifica que las tablas anteriores conservan sus filas (mismos conteos que en
la Fase 1) y que aparecen 6 tablas nuevas vacías.

## FASE 5: Variables de Google Drive

Agrega estas líneas a tu `.env` (las editas tú; los valores de CLIENT_ID y
CLIENT_SECRET salen del JSON descargado; no los pegues en chats):

    APP_URL=http://localhost:8000
    GOOGLE_CLIENT_ID=
    GOOGLE_CLIENT_SECRET=
    GOOGLE_REDIRECT_URI=http://localhost:8000/integrations/google/callback

El redirect debe ser idéntico al de Google Cloud. No cambies `APP_KEY`: los
tokens se cifran con ella. Después:

    php artisan config:clear
    git status      # .env y el JSON de Google NO deben aparecer

Mueve el JSON de credenciales fuera del repositorio.

## FASE 6: OAuth, carpeta y archivo de prueba

No se usa Telegram (así no hay conflicto con el bot de producción).

Ventana 1 (déjala abierta):

    php artisan serve

Ventana 2:

    php artisan drive:local link

Abre el enlace en el navegador, entra con la cuenta de prueba y acepta
(aviso de "app no verificada": Avanzado, continuar; es normal en modo
pruebas). Debe decir "Google Drive conectado". Luego:

    php artisan drive:local status
    php artisan drive:local upload

`status` debe mostrar `connected` y `Tokens cifrados en la base: SI`.
`upload` sube un PNG de 1x1 dos veces y debe mostrar todo `[OK]`.
En Drive aparecerá `Dayana Assistant / <Área> / General / documentos`.

## FASE 7: Validaciones

- Idempotencia: repite `php artisan drive:local upload`; el mismo `file_id`
  y sigue habiendo un solo archivo en Drive. (`--new` sube otro distinto.)
- Cifrado: `mysql -u TU_USUARIO_DEV -p -e "SELECT LEFT(access_token,6) FROM NOMBRE_BASE_DEV.google_connections;"`
  debe empezar con `eyJpdi` (nunca `ya29.`).
- Temporales: `dir storage\app\private\drive-temp` sin archivos.
- Desconectar al terminar (revoca en Google y borra tokens):
  `php artisan tinker --execute="app(App\Services\GoogleOAuthService::class)->revoke(App\Models\User::where('telegram_user_id', config('services.telegram.allowed_user_id'))->first());"`

Nota: en modo pruebas el token de Google caduca a los 7 días.

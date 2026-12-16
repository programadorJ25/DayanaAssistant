# Validación local real de Dayana Expenses

Objetivo: probar con un **bot de pruebas** y tu Drive real, sin tocar el bot de
producción, el VPS ni tu `.env`. Todo en Git Bash, dentro de `jh-assistant`.

> Reglas: nunca `telegram:listen` ni `queue:work` con el token de producción; no
> `migrate:fresh` ni `db:wipe`; ningún token en el chat.

## 0. Aplicar el código y correr pruebas

```
git am --3way /ruta/a/etapa-3b-ajustes.patch
composer test
```

## 1. Bot de pruebas (independiente)

1. En Telegram, con @BotFather: `/newbot` → nombre «Dayana Pruebas» → usuario
   terminado en `bot` (p. ej. `dayana_pruebas_juan_bot`). Copia el token **solo** a tu terminal/archivo.
2. Crea un entorno aparte sin tocar `.env`:
   ```
   cp .env .env.dayanatest
   ```
   Edita **únicamente en `.env.dayanatest`**: `TELEGRAM_BOT_TOKEN` (token del bot de
   pruebas), `TELEGRAM_BOT_USERNAME`, `TELEGRAM_MODE=polling`, `APP_ENV=local`.
   `.env.*` está en `.gitignore`; no se sube.
3. Verifica que es el bot de pruebas y no el de producción (debe mostrar el usuario
   de pruebas, **no** `dayan2501bot`):
   ```
   php artisan tinker --env=dayanatest --execute="echo app(App\Services\TelegramService::class)->getMe()['result']['username'];"
   ```
   Si muestra `dayan2501bot`, **detente**.
4. Abre el bot de pruebas en Telegram y mándale `/start` (solo te responderá a ti:
   `TELEGRAM_ALLOWED_USER_ID`).

## 2. Revisar la migración (sin ejecutarla)

```
php artisan migrate --pretend --env=dayanatest
```
Debe mostrar **solo** `create table expenses` y `create table expense_preferences`
(más sus índices). Si aparece algo más, avísame antes de seguir.

## 3. Respaldo de la base de desarrollo

```
mkdir -p ~/backups
/c/xampp/mysql/bin/mysqldump.exe -u root --single-transaction jh_assistant > ~/backups/jh_assistant_antes_3b_$(date +%Y%m%d_%H%M).sql
ls -l ~/backups
```
(Si `root` tiene contraseña agrega `-p`.) Comprueba que el archivo pesa más de 0 KB.

## 4. Antes de arrancar el worker: que no haya trabajo viejo

```
/c/xampp/mysql/bin/mysql.exe -u root jh_assistant -e "SELECT COUNT(*) AS jobs_pendientes FROM jobs; SELECT status, COUNT(*) FROM telegram_updates GROUP BY status;"
```
Si hay `jobs_pendientes` > 0 o `telegram_updates` pendientes, **no arranques el
worker** y pásame la salida (no se reprocesan jobs antiguos sin autorización).

## 5. Migrar (solo las 2 tablas nuevas)

```
php artisan migrate --env=dayanatest
php artisan drive:local status --env=dayanatest
```
`drive:local status` debe decir que Drive está conectado (si no: `php artisan drive:local link --env=dayanatest`).

## 6. Arrancar listener y worker (dos terminales)

Terminal 1:
```
php artisan telegram:listen --env=dayanatest
```
Terminal 2 (mismos parámetros que Supervisor en el VPS):
```
php artisan queue:work database --queue=telegram,default --sleep=3 --tries=3 --timeout=600 --env=dayanatest
```
Para detener: `Ctrl+C` en cada una. Si cambias código, reinicia el worker.

## 7. Pruebas con fotos y PDF reales

Antes: `/consumo` en el bot de pruebas (anota el gasto del día). Luego:

| # | Qué enviar | Resultado esperado |
|---|---|---|
| 1 | Foto nítida de un ticket (como *foto*) | Respuesta con comercio, fecha, importe, moneda, folio y botones; comprobante guardado en Drive en `Gastos/Año/Mes/Sin viaje/Comprobantes` |
| 2 | PDF (factura o ticket) | Igual que 1 |
| 3 | `/viaje Prueba Monterrey` y otra foto | Se guarda en la carpeta del viaje |
| 4 | Foto borrosa o recortada | Campos «no identificado», aviso de poca legibilidad; no inventa importes |
| 5 | Foto de algo que no es un ticket | Aviso «no parece un comprobante» |
| 6 | Ticket en otra moneda o sin moneda | Moneda correcta, o `MXN` marcada como supuesta |
| 7 | Imagen HEIC enviada **como archivo** | Se guarda; se lee solo si hay Imagick con HEIC |
| 8 | La **misma** foto otra vez | «Ya tenía este comprobante: gasto #N», sin otra lectura |
| 9 | **Otra** foto del mismo ticket | Segundo gasto con aviso «Se parece al gasto #N»; descarta el sobrante con `/descartar N` |
| 10 | `/corregir N total 123.45 comercio Prueba pago empresa reembolso no` | Datos actualizados |
| 11 | Botón ✅ Confirmar y luego otra vez el mismo botón | Confirma una vez; la segunda dice «ya estaba confirmado» |
| 12 | `/gasto 150 comida` y `/gasto 20 usd taxi` | Gastos manuales confirmados, `sin ticket`, el primero con `MXN*` |
| 13 | `/comprobado N` | «Comprobación administrativa: comprobada» y el comprobante sigue «guardado en Drive» |
| 14 | `/gastos hoy`, `/gastos semana`, `/gastos viaje Prueba Monterrey`, `/gastos pendientes`, `/gastos porcomprobar`, `/gastos reembolso` | Listados y totales por moneda (sin mezclar) |

En Drive verifica que cada comprobante aparece **una sola vez** y abre bien.

## 8. Reintentos sin duplicar

1. En `.env.dayanatest` pon `ASSISTANT_EXPENSES_OCR_ENABLED=false`; reinicia el worker.
2. Envía una foto → debe quedar «Pendiente de procesamiento» con el comprobante guardado.
3. Vuelve a `true`, reinicia el worker y manda `/gasto reintentar N` → pasa a «Pendiente de confirmación».
4. Comprueba que no se duplicó nada:
   ```
   /c/xampp/mysql/bin/mysql.exe -u root jh_assistant -e "SELECT id,status,ocr_attempts,ocr_error,drive_file_id FROM expenses ORDER BY id; SELECT COUNT(*) AS archivos_gastos FROM drive_files WHERE category='gastos';"
   ```
   `archivos_gastos` = número de comprobantes distintos que enviaste (no de envíos).

## 9. Consumo de IA por comprobante

```
php artisan expenses:usage --env=dayanatest
```
Muestra tokens y costo de cada lectura y el promedio; compáralo con `/consumo`
antes/después. Pásame la tabla.

## 10. Qué enviarme

- Salida de los pasos 1.3, 2, 4 y 5.
- Resultado de la tabla del paso 7 (qué falló o te pareció raro; capturas sin datos sensibles).
- Salida del paso 8.4 y del paso 9.
- Lo que veas en `storage/logs/laravel.log` si algo falla (sin tokens).

## Limpieza

`Ctrl+C` en listener y worker. Los archivos de prueba en Drive y los gastos de
prueba puedes borrarlos tú; el bot de producción y el VPS no se tocan.

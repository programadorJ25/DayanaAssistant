# Despliegue y operación de Dayana Assistant

Aplica al VPS descrito en el contexto del proyecto: Ubuntu 24.04, PHP 8.3,
MySQL 8, Nginx, Supervisor y cron, aplicación en `/var/www/jh-assistant`.
Los archivos de `deploy/` son **plantillas**: compáralas con lo que hay
instalado antes de aplicarlas.

## 1. Configuración efectiva frente al repositorio

| Elemento | Repositorio (por defecto) | VPS (efectivo) | Dónde se define |
|---|---|---|---|
| `retry_after` de la cola | 90 s | **660 s** (verificado con Tinker) | `DB_QUEUE_RETRY_AFTER` en el `.env` del VPS |
| Timeout del job | 600 s | 600 s | `ProcessTelegramUpdate::TIMEOUT` |
| Timeout del worker | no definido | 600 s | `--timeout=600` en Supervisor |
| `stopwaitsecs` del worker | no definido | 700 s | Supervisor |
| Bloqueo por update | 650 s | 650 s | `ProcessTelegramUpdate` |
| Intentos y espera | 3; 10, 30, 60 s | igual | `ProcessTelegramUpdate` |

La relación que debe cumplirse: **stopwaitsecs (700) > retry_after (660) >
timeout del job (600)**. `assistant:health` marca falla si `retry_after` no
supera el timeout del job. Estos tiempos no se modifican sin justificación.

El valor de 660 s solo existe en el `.env` del VPS: al desplegar o restaurar,
verifica que `DB_QUEUE_RETRY_AFTER=660` siga presente.

## 2. Procesos

Dos procesos bajo Supervisor (plantilla en `deploy/supervisor/dayana.conf`):

- `dayana-listener`: `telegram:listen` (solo en modo `polling`).
- `dayana-worker`: `queue:work database --queue=telegram,default`.

Ambos arrancan con `assistant:wait-for-db`, que espera hasta 120 s a que
MySQL acepte consultas. Con `startsecs=10` esa espera no cuenta como salida
rápida, así que el proceso no pasa a FATAL si MySQL tarda en arrancar.

Cron (usuario de la aplicación):

```
* * * * * cd /var/www/jh-assistant && php artisan schedule:run >> /dev/null 2>&1
```

El scheduler ejecuta: `assistant:notify` (cada minuto), `WorkerHeartbeat`
y `assistant:health --alert --ping` (cada 5 minutos).

## 3. Orden de arranque

Instala el archivo de `deploy/systemd/supervisor-after-mysql.conf` como
`/etc/systemd/system/supervisor.service.d/after-mysql.conf`, y luego:

```bash
sudo systemctl daemon-reload
systemctl cat supervisor        # verifica que aparece el drop-in
```

Usa `Wants` y no `Requires`: reiniciar MySQL no detiene Supervisor.

## 4. Vigilante de Supervisor

Supervisor no reinicia un proceso en FATAL. `deploy/bin/dayana-watchdog.sh`
lo hace cada minuto (cron en `deploy/cron/dayana-watchdog`, instalado en
`/etc/cron.d/dayana-watchdog`). Garantías:

- Solo arranca procesos en **FATAL**.
- **Nunca** arranca un proceso en **STOPPED** (detenido a propósito).
- No actúa mientras exista el archivo de mantenimiento.
- Espera 120 s entre arranques del mismo proceso.

Prueba sin cambios: `DRY_RUN=1 sh deploy/bin/dayana-watchdog.sh`.

## 5. Mantenimiento

Para detener procesos a propósito sin que nadie los reactive ni lleguen
alertas:

```bash
touch /var/www/jh-assistant/storage/framework/dayana.maintenance
sudo supervisorctl stop dayana-listener dayana-worker
# ... trabajo de mantenimiento ...
sudo supervisorctl start dayana-worker dayana-listener
rm /var/www/jh-assistant/storage/framework/dayana.maintenance
```

`php artisan down` también pausa las alertas. Si un monitor externo está
configurado, pausa también su chequeo mientras dura el mantenimiento.

## 6. Salud y monitoreo

```bash
php artisan assistant:health                # tabla de comprobaciones
php artisan assistant:health --telegram     # incluye consulta a Telegram
php artisan assistant:health --json         # para scripts
```

Comprobaciones: base de datos; `retry_after` frente al timeout; latido del
worker (job cada 5 min); jobs sin atender en la cola `telegram`; latido del
listener (modo polling); mensajes sin procesar o fallidos; `failed_jobs`;
y con `--telegram`, coherencia entre el modo configurado y el webhook.

- `--alert`: avisa por Telegram ante fallas (una vez por problema, con
  enfriamiento de 60 min) y avisa cuando se recupera. Pausado en
  mantenimiento.
- `--ping`: hace ping a `ASSISTANT_HEALTH_PING_URL` solo si no hay fallas.
  Con un monitor tipo dead-man's switch (Healthchecks.io, UptimeRobot) se
  detecta también un VPS caído, algo que el propio bot no puede avisar.

## 7. Recuperación (guía rápida)

```bash
sudo supervisorctl status
php artisan assistant:health
tail -n 50 storage/logs/laravel.log
php artisan telegram:mode status
```

- Worker o listener en FATAL: el vigilante lo arranca en menos de 2 min; a
  mano, `sudo supervisorctl start <programa>`.
- MySQL reiniciado: los procesos esperan hasta 120 s y se recuperan solos.
- Mensajes pendientes o fallidos: **no se reprocesan automáticamente**.
  Revísalos con `telegram_updates` y `failed_jobs`; reprocesar
  (`php artisan queue:retry ...`) requiere autorización explícita porque el
  bot responderá en Telegram a mensajes antiguos. Cada operación es
  idempotente por `update_id`.

## 8. Despliegue de una versión nueva

1. Respaldo de la base de datos antes de migrar.
2. `git pull` de la rama autorizada; `composer install --no-dev -o`.
3. `php artisan migrate --force` (solo migraciones aditivas).
4. `php artisan queue:restart`; el worker termina su job y se reinicia.
5. Verifica `php artisan assistant:health` y envía `/ping` al bot.

## 9. Respaldos (recomendado, no automatizado aquí)

Respaldo diario de MySQL fuera del VPS con restauración probada, por
ejemplo con `mysqldump --single-transaction` y copia cifrada a otro
proveedor. Falta definir destino y retención.

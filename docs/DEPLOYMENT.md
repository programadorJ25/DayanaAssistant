# Despliegue y operación de Dayana Assistant

Aplica al VPS descrito en el contexto del proyecto: Ubuntu 24.04, PHP 8.3,
MySQL 8, Nginx, Supervisor y cron, aplicación en `/var/www/jh-assistant`.
Los archivos de `deploy/` son **plantillas**: compáralas con lo que hay
instalado antes de aplicarlas.

## 1. Configuración efectiva frente al repositorio

| Elemento | Repositorio (por defecto) | VPS (efectivo) | Dónde se define |
|---|---|---|---|
| `retry_after` de la cola | **660 s** (desde la revisión de la etapa 1) | **660 s** (verificado con Tinker) | `DB_QUEUE_RETRY_AFTER` (opcional en el `.env`; el valor por defecto de `config/queue.php` ya es 660) |
| Timeout del job | 600 s | 600 s | `ProcessTelegramUpdate::TIMEOUT` |
| Timeout del worker | no definido | 600 s | `--timeout=600` en Supervisor |
| `stopwaitsecs` del worker | no definido | 700 s | Supervisor |
| Bloqueo por update | 650 s | 650 s | `ProcessTelegramUpdate` |
| Intentos y espera | 3; 10, 30, 60 s | igual | `ProcessTelegramUpdate` |

La relación que debe cumplirse: **stopwaitsecs (700) > retry_after (660) >
timeout del job (600)**. `assistant:health` marca falla si `retry_after` no
supera el timeout del job. Estos tiempos no se modifican sin justificación.

El valor por defecto en el repositorio ya es 660 s y sigue siendo ajustable por
entorno con `DB_QUEUE_RETRY_AFTER`. Si el `.env` define otro valor, ese manda:
al desplegar o restaurar, confirma que sea 660 (`assistant:health` falla si no
supera el timeout del job). Una prueba (`DeployConfigTest`) vigila además que
la plantilla de Supervisor conserve `--timeout=600` y `stopwaitsecs=700`.

## 2. Procesos

Dos procesos bajo Supervisor (plantilla en `deploy/supervisor/dayana.conf`):

- `dayana-listener`: `telegram:listen` (solo en modo `polling`).
- `dayana-worker`: `queue:work database --queue=telegram,default`.

Ambos (listener **y** worker) arrancan con `assistant:wait-for-db`, que espera
hasta 120 s a que MySQL acepte consultas; también tras cada reinicio por
`autorestart`. Con `startsecs=10` esa espera no cuenta como salida
rápida, así que el proceso no pasa a FATAL si MySQL tarda en arrancar.

Cron (usuario de la aplicación):

```
* * * * * cd /var/www/jh-assistant && php artisan schedule:run >> /dev/null 2>&1
```

El scheduler ejecuta: `assistant:notify` (cada minuto) y `WorkerHeartbeat`
(cada 5 minutos).

`assistant:health` **no** corre en el scheduler sino en su propio cron
(`deploy/cron/dayana-health`, instalado en `/etc/cron.d/dayana-health`): el
scheduler guarda sus candados en la base de datos y dejaría de ejecutarlo
justo cuando MySQL falla.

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
- No actúa durante `artisan down` (despliegue en curso).
- Espera 120 s entre arranques del mismo proceso.
- Solo corre una instancia a la vez: usa `flock`; si la corrida anterior
  sigue en curso, la nueva sale sin hacer nada.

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

**Funciona con MySQL caído.** El comando corre desde cron, el cooldown y el
estado de "en alerta" se guardan en archivos (`ASSISTANT_HEALTH_STATE_STORE=file`,
no en la base de datos), el aviso sale por HTTP directo a Telegram y los
errores se registran en `storage/logs`. Si MySQL cae, `base_de_datos` falla,
se envía la alerta y **no** se hace el ping al monitor externo. Si cae el VPS
completo, lo detecta el monitor externo por la falta de ping (pendiente de
contratar, ver sección 10).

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
- Mensajes pendientes o fallidos: **no se reprocesan automáticamente** ni
  se asume que los jobs pendientes de un incidente anterior sigan existiendo
  tras recuperar el worker (puede haberlos procesado, fallado o expirado).
  Primero revisa el estado real: `telegram_updates`, `jobs` y `failed_jobs`.
  Reprocesar (`php artisan queue:retry ...` o `assistant:requeue-pending
  --confirm`) requiere autorización explícita de Juan, porque el bot
  responderá en Telegram a mensajes antiguos. Cada operación es idempotente
  por `update_id`.
- `php artisan assistant:requeue-pending` es una herramienta **manual**: sin
  `--confirm` solo lista los mensajes en estado `pending` con más de 30 min
  (`--older-than`); con `--confirm` los vuelve a encolar. No toca `failed` ni
  `processed` y no está programada.

### Garantía de no pérdida de mensajes

Guardar el mensaje (`telegram_updates`) y encolar su job ocurren en una sola
transacción de MySQL (`TelegramUpdateService::receive`):

- Si MySQL falla antes o durante el guardado o el encolado, no queda ningún
  registro parcial y el error sube a quien llamó.
- Webhook: responde 503 y Telegram reintenta la entrega.
- Polling: el offset de `getUpdates` solo avanza después de guardar; ante un
  error el listener espera (backoff de 5 a 60 s) y vuelve a pedir el mismo
  mensaje. Telegram conserva las actualizaciones sin confirmar hasta 24 h.
- Un mensaje entregado dos veces no duplica trabajo (`update_id` único).
- Límite: la atomicidad depende de que la cola use la **misma conexión** de
  MySQL que el resto de la aplicación (`DB_QUEUE_CONNECTION` vacío o igual a
  `DB_CONNECTION`). Si apuntara a otra conexión, el guardado y el encolado ya
  no serían una sola transacción. Confirma el valor en el `.env` del VPS.
- Casos que dejan un mensaje en `pending` sin job (por ejemplo, borrar la
  tabla `jobs` a mano) los detecta `assistant:health` (`mensajes_sin_procesar`)
  y se resuelven manualmente con `assistant:requeue-pending`.

## 8. Despliegue de una versión nueva

1. Respaldo de la base de datos antes de migrar (ver `docs/BACKUP_RESTORE.md`)
   y comprobar que el archivo existe y pasó la verificación.
2. `git pull` de la rama autorizada; `composer install --no-dev -o`.
3. `php artisan migrate --force` (solo migraciones aditivas).
4. `php artisan queue:restart`; el worker termina su job y se reinicia.
5. Verifica `php artisan assistant:health` y envía `/ping` al bot.

## 9. Respaldos y restauración

Política propuesta, scripts y procedimiento de restauración en
`docs/BACKUP_RESTORE.md`. **No está activada**: falta que Juan apruebe la
política y elija el destino fuera del VPS.

## 10. Pendientes antes de producción

- Monitor externo independiente del VPS (Healthchecks.io o UptimeRobot)
  conectado con `ASSISTANT_HEALTH_PING_URL`: pendiente.
- Aprobar política de respaldos y destino externo; probar una restauración.
- Comparar `deploy/` con la configuración real del VPS (Supervisor y
  `systemctl cat supervisor`).
- Autorización explícita para tocar mensajes pendientes o fallidos.

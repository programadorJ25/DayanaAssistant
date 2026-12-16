# Política de respaldos y restauración

**Estado: propuesta, no activada.** Nada de esto se ejecuta hasta que Juan
apruebe la política y decida el destino fuera del VPS. Ningún paso de este
documento modifica producción por sí solo.

## 1. Qué se protege

- **Base de datos MySQL** de Dayana (tareas, notas, visitas, mediciones,
  mensajes, `telegram_updates`, presupuesto de IA). Es lo irremplazable.
- **Archivo `.env` del VPS** (token de Telegram, clave de OpenAI,
  `DB_QUEUE_RETRY_AFTER`, etc.): se guarda aparte y **cifrado**, nunca en el
  mismo lugar que los volcados ni en el repositorio.
- El código vive en Git; los archivos adjuntos (cuando existan en v0.4.0)
  requerirán su propia política.

## 2. Política propuesta (a decidir por Juan)

| Punto | Propuesta | Decisión |
|---|---|---|
| Frecuencia | Diario 03:30 + uno **antes de cada despliegue/migración** | pendiente |
| Objetivo de pérdida máxima (RPO) | 24 h (si es mucho, subir a cada 6 h) | pendiente |
| Retención local | 14 días, nunca menos de 3 copias | pendiente |
| Copia fuera del VPS | Sí, cifrada, a otro proveedor (S3/B2/Drive/otro) | **destino por elegir** |
| Retención externa | 30 días diarios + 6 mensuales | pendiente |
| Prueba de restauración | Mensual, y siempre antes del primer despliegue productivo | pendiente |
| Tiempo máximo para restaurar (RTO) | 2 h | pendiente |

Un respaldo que nunca se probó no cuenta como respaldo.

## 3. Herramientas incluidas

- `deploy/bin/dayana-backup.sh`: `mysqldump --single-transaction` comprimido.
  Se escribe a un archivo temporal y se renombra solo si el volcado terminó
  (`Dump completed`), el gzip es válido y el tamaño es razonable. Aplica
  retención conservando un mínimo. Rechaza credenciales con permisos
  inseguros.
- `deploy/cron/dayana-backup`: plantilla de cron (03:30) para
  `/etc/cron.d/dayana-backup`. No se instala hasta aprobar la política.
- `tests/Shell/backup_test.sh`: prueba del script con un `mysqldump` falso
  (no toca MySQL).

Preparación en el VPS (una sola vez, tras aprobar):

```bash
# Usuario de MySQL solo para respaldos (privilegios mínimos).
# Ejecutar en el cliente mysql como administrador; elige tú la contraseña.
#   CREATE USER 'dayana_backup'@'localhost' IDENTIFIED BY '<contraseña>';
#   GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT
#       ON nombre_de_la_base.* TO 'dayana_backup'@'localhost';

sudo install -m 600 /dev/null /root/.dayana-backup.cnf
sudo nano /root/.dayana-backup.cnf      # [client] user=dayana_backup / password=...
sudo mkdir -p /var/backups/dayana && sudo chmod 700 /var/backups/dayana
```

Prueba manual (no cambia nada en MySQL, solo lee):

```bash
sudo DAYANA_DB_NAME=nombre_de_la_base sh /var/www/jh-assistant/deploy/bin/dayana-backup.sh
ls -lh /var/backups/dayana
```

## 4. Copia fuera del VPS

El script **no** copia fuera: depende de la decisión de destino. Cuando se
elija, la copia debe ir cifrada (por ejemplo `age` o `gpg`) con la llave
guardada fuera del VPS, y sumarse al mismo cron con su propia verificación.

## 5. Restauración

Regla de oro: **nunca restaures encima de producción como primer paso.**
Restaura en una base de prueba, verifica y solo entonces decide.

```bash
# 1. Elegir el respaldo y verificarlo.
ls -lt /var/backups/dayana | head
gzip -t /var/backups/dayana/dayana-<base>-<fecha>.sql.gz

# 2. Crear una base vacía de prueba (no la de producción).
#    mysql> CREATE DATABASE dayana_restore_test CHARACTER SET utf8mb4;

# 3. Cargar el volcado en esa base.
gzip -dc /var/backups/dayana/dayana-<base>-<fecha>.sql.gz \
  | mysql --defaults-extra-file=/root/.dayana-backup.cnf dayana_restore_test

# 4. Verificar contenido.
#    mysql> SELECT COUNT(*) FROM tasks;
#    mysql> SELECT COUNT(*) FROM telegram_updates;
#    mysql> SELECT MAX(created_at) FROM telegram_updates;   -- ¿es reciente?
```

Para una restauración real tras una pérdida de datos:

1. Pon el sistema en mantenimiento (`dayana.maintenance` y detener
   listener y worker; ver `docs/DEPLOYMENT.md` sección 5).
2. Haz un respaldo del estado actual aunque esté dañado.
3. Restaura el volcado elegido en la base de producción **solo con la
   autorización de Juan**.
4. Revisa `.env` (`DB_QUEUE_RETRY_AFTER=660`), arranca worker y listener y
   ejecuta `php artisan assistant:health`.
5. **No reprocesar** mensajes pendientes o fallidos automáticamente; la
   decisión es de Juan (ver sección 7 de `docs/DEPLOYMENT.md`).

## 6. Qué hacer ante el incidente de respaldo

- Si `dayana-backup.sh` falla, sale con error y escribe en
  `/var/log/dayana-backup.log`; no deja archivos a medias.
- Revisa ese log cada semana mientras no haya alerta automática; añadir un
  aviso por Telegram o un ping de monitor externo al terminar el respaldo
  queda como mejora pendiente.

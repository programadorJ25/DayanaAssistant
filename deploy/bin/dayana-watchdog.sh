#!/bin/sh
# Vigilante de Supervisor para Dayana Assistant.
#
# Supervisor no reinicia por sí solo un proceso en estado FATAL. Este script
# lo arranca de nuevo, con estas garantías:
#   - Solo actúa sobre procesos en FATAL.
#   - NUNCA arranca un proceso en STOPPED (detenido a propósito con
#     `supervisorctl stop`).
#   - No hace nada mientras exista el archivo de mantenimiento.
#   - No hace nada si Laravel está en `artisan down` (despliegue en curso).
#   - Espera un tiempo de enfriamiento entre arranques del mismo proceso.
#   - Solo corre una instancia a la vez (flock): si la corrida anterior sigue
#     en curso, la nueva sale sin hacer nada.
#
# Variables opcionales:
#   DAYANA_PROGRAMS            programas a vigilar (default: listener y worker)
#   SUPERVISORCTL              comando de supervisorctl
#   DAYANA_MAINTENANCE_FLAG    archivo que pausa el vigilante
#   DAYANA_DOWN_FILE           archivo de `artisan down` (también pausa)
#   DAYANA_WATCHDOG_STATE_DIR  carpeta de estado
#   DAYANA_WATCHDOG_COOLDOWN   segundos entre arranques (default 120)
#   DRY_RUN=1                  solo registra, no arranca nada

set -u

PROGRAMS="${DAYANA_PROGRAMS:-dayana-listener dayana-worker}"
SUPERVISORCTL="${SUPERVISORCTL:-supervisorctl}"
MAINTENANCE_FLAG="${DAYANA_MAINTENANCE_FLAG:-/var/www/jh-assistant/storage/framework/dayana.maintenance}"
DOWN_FILE="${DAYANA_DOWN_FILE:-/var/www/jh-assistant/storage/framework/down}"
STATE_DIR="${DAYANA_WATCHDOG_STATE_DIR:-/var/tmp/dayana-watchdog}"
COOLDOWN="${DAYANA_WATCHDOG_COOLDOWN:-120}"
DRY_RUN="${DRY_RUN:-0}"

log() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') dayana-watchdog: $*"
    if command -v logger >/dev/null 2>&1; then
        logger -t dayana-watchdog "$*" 2>/dev/null || true
    fi
}

# Mantenimiento: no hacer nada y no registrar ruido.
if [ -e "$MAINTENANCE_FLAG" ] || [ -e "$DOWN_FILE" ]; then
    exit 0
fi

mkdir -p "$STATE_DIR" 2>/dev/null || true

# Una sola instancia a la vez. La primera corrida se vuelve a ejecutar
# a sí misma bajo flock; si el candado está ocupado, sale (código 99).
# Sin flock (no debería pasar en Ubuntu) se sigue sin candado y solo
# protege el tiempo de enfriamiento.
if [ "${DAYANA_WATCHDOG_LOCKED:-0}" != "1" ] && command -v flock >/dev/null 2>&1; then
    DAYANA_WATCHDOG_LOCKED=1 flock -n -E 99 "$STATE_DIR/watchdog.lock" sh "$0" "$@"
    rc=$?
    if [ "$rc" -eq 99 ]; then
        log "Otra ejecución sigue en curso; esta se omite."
        exit 0
    fi
    exit "$rc"
fi

for name in $PROGRAMS; do
    line=$($SUPERVISORCTL status "$name" 2>&1 | head -n 1)
    state=$(echo "$line" | awk '{print $2}')

    case "$state" in
        RUNNING|STARTING|BACKOFF|STOPPING)
            # Sano, o Supervisor sigue reintentando por su cuenta.
            ;;
        STOPPED)
            # Detenido a propósito: respetar.
            ;;
        EXITED)
            log "$name en EXITED; sin acción (revisar manualmente)."
            ;;
        FATAL)
            last_file="$STATE_DIR/$name.last"
            now=$(date +%s)
            last=0
            if [ -f "$last_file" ]; then
                last=$(cat "$last_file" 2>/dev/null || echo 0)
            fi

            if [ $((now - last)) -lt "$COOLDOWN" ]; then
                continue
            fi

            if [ "$DRY_RUN" = "1" ]; then
                log "DRY_RUN: arrancaría $name (estaba en FATAL)."
                continue
            fi

            out=$($SUPERVISORCTL start "$name" 2>&1)
            echo "$now" > "$last_file" 2>/dev/null || true
            log "$name estaba en FATAL; start -> $out"
            ;;
        *)
            log "Estado no reconocido para $name: $line"
            ;;
    esac
done

exit 0

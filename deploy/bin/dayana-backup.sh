#!/bin/sh
# Respaldo local de la base de datos de Dayana Assistant (mysqldump).
#
# - Las credenciales NO van en este script ni en el repositorio: se leen de
#   un archivo de opciones de MySQL (formato ~/.my.cnf) con permisos 600.
# - Escribe a un archivo temporal y lo renombra solo si el volcado terminó
#   bien y pasa la verificación; nunca deja un respaldo a medias.
# - Borra respaldos viejos, pero siempre conserva los N más recientes.
# - NO copia fuera del VPS: eso lo decide Juan (ver docs/BACKUP_RESTORE.md).
#
# Variables:
#   DAYANA_DB_NAME           base de datos a respaldar (obligatoria)
#   DAYANA_BACKUP_CNF        archivo de opciones con usuario/contraseña
#                            (default /root/.dayana-backup.cnf)
#   DAYANA_BACKUP_DIR        destino (default /var/backups/dayana)
#   DAYANA_BACKUP_KEEP_DAYS  días a conservar (default 14)
#   DAYANA_BACKUP_MIN_KEEP   mínimo de respaldos que nunca se borran (default 3)
#   MYSQLDUMP                comando mysqldump (default mysqldump)

set -u

DB_NAME="${DAYANA_DB_NAME:-}"
CNF="${DAYANA_BACKUP_CNF:-/root/.dayana-backup.cnf}"
DEST="${DAYANA_BACKUP_DIR:-/var/backups/dayana}"
KEEP_DAYS="${DAYANA_BACKUP_KEEP_DAYS:-14}"
MIN_KEEP="${DAYANA_BACKUP_MIN_KEEP:-3}"
MYSQLDUMP="${MYSQLDUMP:-mysqldump}"

log() { echo "$(date '+%Y-%m-%d %H:%M:%S') dayana-backup: $*"; }
die() { log "ERROR: $*"; exit 1; }

[ -n "$DB_NAME" ] || die "falta DAYANA_DB_NAME."
[ -r "$CNF" ] || die "no se puede leer el archivo de credenciales ($CNF)."

# El archivo de credenciales no debe ser legible por otros usuarios.
perm=$(stat -c '%a' "$CNF" 2>/dev/null || echo "")
case "$perm" in
    600|400) ;;
    *) die "permisos inseguros en $CNF ($perm); usa chmod 600." ;;
esac

umask 077
mkdir -p "$DEST" || die "no se pudo crear $DEST."

stamp=$(date '+%Y%m%d-%H%M%S')
final="$DEST/dayana-$DB_NAME-$stamp.sql.gz"
tmp="$final.partial"

trap 'rm -f "$tmp"' EXIT

# --single-transaction: respaldo consistente sin bloquear (InnoDB).
# Se omiten tablas desechables (sesiones y caché) para ahorrar espacio;
# la tabla jobs sí se respalda: contiene trabajo pendiente.
if ! "$MYSQLDUMP" --defaults-extra-file="$CNF" \
        --single-transaction --routines --triggers --no-tablespaces \
        --ignore-table="$DB_NAME.sessions" \
        --ignore-table="$DB_NAME.cache" \
        --ignore-table="$DB_NAME.cache_locks" \
        "$DB_NAME" 2>/dev/null | gzip -c > "$tmp"; then
    die "falló mysqldump."
fi

# El pipe oculta el código de mysqldump: se verifica el resultado.
gzip -t "$tmp" 2>/dev/null || die "el archivo comprimido está dañado."

size=$(wc -c < "$tmp" | tr -d ' ')
[ "$size" -gt 200 ] || die "el respaldo es sospechosamente pequeño ($size bytes)."

# mysqldump termina el archivo con esta línea cuando acabó completo.
if ! gzip -dc "$tmp" | tail -n 5 | grep -q "Dump completed"; then
    die "el volcado no terminó correctamente (falta 'Dump completed')."
fi

mv "$tmp" "$final" || die "no se pudo guardar el respaldo."
trap - EXIT
log "respaldo creado: $final ($size bytes)."

# Retención: borrar los más viejos que KEEP_DAYS, conservando MIN_KEEP.
count=0
for f in $(ls -1t "$DEST"/dayana-"$DB_NAME"-*.sql.gz 2>/dev/null); do
    count=$((count + 1))
    [ "$count" -le "$MIN_KEEP" ] && continue
    if [ -n "$(find "$f" -mtime +"$KEEP_DAYS" 2>/dev/null)" ]; then
        rm -f "$f" && log "retención: se eliminó $f"
    fi
done

exit 0

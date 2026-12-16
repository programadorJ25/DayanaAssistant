#!/bin/sh
# Prueba del script de respaldo con un mysqldump falso (no toca MySQL).
#   sh tests/Shell/backup_test.sh
set -u

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SCRIPT="$ROOT/deploy/bin/dayana-backup.sh"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

CNF="$TMP/backup.cnf"
printf '[client]\nuser=prueba\npassword=prueba-no-real\n' > "$CNF"
chmod 600 "$CNF"

# mysqldump falso: modo ok (volcado completo), cortado o con error.
FAKE="$TMP/mysqldump"
cat > "$FAKE" <<'FAKEEOF'
#!/bin/sh
case "${FAKE_MODE:-ok}" in
    ok)
        i=0
        while [ $i -lt 40 ]; do
            echo "-- fila de prueba numero $i con relleno para pasar el minimo"
            i=$((i + 1))
        done
        echo "-- Dump completed on 2026-12-16 11:00:00"
        ;;
    cortado)
        i=0
        while [ $i -lt 40 ]; do
            echo "-- fila de prueba numero $i con relleno para pasar el minimo"
            i=$((i + 1))
        done
        ;;
    error)
        exit 2
        ;;
esac
FAKEEOF
chmod +x "$FAKE"

FAILS=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; FAILS=$((FAILS + 1)); }

run() {
    DAYANA_DB_NAME=dayana DAYANA_BACKUP_CNF="$CNF" \
        DAYANA_BACKUP_DIR="$TMP/dest" MYSQLDUMP="$FAKE" \
        FAKE_MODE="$1" sh "$SCRIPT" >/dev/null 2>&1
}
count() { ls "$TMP/dest"/*.sql.gz 2>/dev/null | wc -l | tr -d ' '; }
partials() { ls "$TMP/dest"/*.partial 2>/dev/null | wc -l | tr -d ' '; }

# 1. Caso normal.
run ok
[ $? -eq 0 ] && [ "$(count)" = "1" ] && pass "crea un respaldo verificado" || fail "crea un respaldo verificado"
f=$(ls "$TMP/dest"/*.sql.gz | head -n 1)
gzip -dc "$f" | grep -q "Dump completed" && pass "el respaldo contiene el volcado completo" || fail "el respaldo contiene el volcado completo"

# 2. Volcado cortado: no se conserva nada.
rm -rf "$TMP/dest"
run cortado
[ $? -ne 0 ] && [ "$(count)" = "0" ] && [ "$(partials)" = "0" ] && pass "un volcado cortado no deja respaldo" || fail "un volcado cortado no deja respaldo"

# 3. mysqldump con error: no se conserva nada.
rm -rf "$TMP/dest"
run error
[ $? -ne 0 ] && [ "$(count)" = "0" ] && [ "$(partials)" = "0" ] && pass "un error de mysqldump no deja respaldo" || fail "un error de mysqldump no deja respaldo"

# 4. Credenciales con permisos inseguros: se rechaza.
rm -rf "$TMP/dest"; chmod 644 "$CNF"
run ok
[ $? -ne 0 ] && [ "$(count)" = "0" ] && pass "rechaza credenciales con permisos inseguros" || fail "rechaza credenciales con permisos inseguros"
chmod 600 "$CNF"

# 5. Retención: borra los viejos pero conserva el mínimo.
rm -rf "$TMP/dest"; mkdir -p "$TMP/dest"
for n in 1 2 3 4 5; do
    touch -d "$((20 + n)) days ago" "$TMP/dest/dayana-dayana-2026010$n-000000.sql.gz"
done
run ok
# 5 viejos + 1 nuevo: se conservan los 3 más recientes (el nuevo y 2 viejos).
[ "$(count)" = "3" ] && pass "la retención conserva el mínimo" || fail "la retención conserva el mínimo (quedaron $(count))"

echo
if [ "$FAILS" -eq 0 ]; then echo "Todas las pruebas pasaron."; exit 0; fi
echo "$FAILS prueba(s) fallaron."; exit 1

#!/bin/sh
# Prueba del vigilante con un supervisorctl falso. Uso:
#   sh tests/Shell/watchdog_test.sh
set -u

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SCRIPT="$ROOT/deploy/bin/dayana-watchdog.sh"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

FAKE="$TMP/supervisorctl"
cat > "$FAKE" <<'FAKEEOF'
#!/bin/sh
case "$1" in
    status) cat "$FAKE_DIR/$2.status" ;;
    start)  echo "$2" >> "$FAKE_DIR/started.log"; echo "$2: started" ;;
esac
FAKEEOF
chmod +x "$FAKE"

FAILS=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; FAILS=$((FAILS + 1)); }

run() {
    # $1 = estado listener, $2 = estado worker
    rm -f "$TMP/started.log"
    echo "dayana-listener   $1" > "$TMP/dayana-listener.status"
    echo "dayana-worker     $2" > "$TMP/dayana-worker.status"
    FAKE_DIR="$TMP" SUPERVISORCTL="$FAKE" \
        DAYANA_MAINTENANCE_FLAG="$TMP/maintenance.flag" \
        DAYANA_DOWN_FILE="$TMP/down" \
        DAYANA_WATCHDOG_STATE_DIR="$TMP/state" \
        DAYANA_WATCHDOG_COOLDOWN=120 \
        sh "$SCRIPT" >/dev/null 2>&1
}

started() { [ -f "$TMP/started.log" ] && cat "$TMP/started.log" || true; }

# 1. FATAL se reinicia.
rm -rf "$TMP/state"; rm -f "$TMP/maintenance.flag"
run "RUNNING   pid 10, uptime 1:00:00" "FATAL     Exited too quickly (process log may have details)"
[ "$(started)" = "dayana-worker" ] && pass "FATAL se arranca" || fail "FATAL se arranca (obtuvo: $(started))"

# 2. Enfriamiento: una segunda corrida inmediata no vuelve a arrancar.
run "RUNNING   pid 10, uptime 1:00:00" "FATAL     Exited too quickly (process log may have details)"
[ -z "$(started)" ] && pass "respeta el enfriamiento" || fail "respeta el enfriamiento"

# 3. STOPPED (detenido a propósito) nunca se arranca.
rm -rf "$TMP/state"
run "STOPPED   Dec 16 10:00 AM" "STOPPED   Dec 16 10:00 AM"
[ -z "$(started)" ] && pass "STOPPED no se reactiva" || fail "STOPPED no se reactiva"

# 4. Mantenimiento: ni siquiera un FATAL se toca.
rm -rf "$TMP/state"; touch "$TMP/maintenance.flag"
run "FATAL     Exited too quickly" "FATAL     Exited too quickly"
[ -z "$(started)" ] && pass "mantenimiento pausa el vigilante" || fail "mantenimiento pausa el vigilante"
rm -f "$TMP/maintenance.flag"

# 5. RUNNING, BACKOFF y EXITED no se tocan.
rm -rf "$TMP/state"
run "BACKOFF   Exited too quickly (process log may have details)" "EXITED    Dec 16 10:00 AM (exit status 0)"
[ -z "$(started)" ] && pass "BACKOFF y EXITED sin acción" || fail "BACKOFF y EXITED sin acción"

# 6. Ambos en FATAL: se arrancan los dos.
rm -rf "$TMP/state"
run "FATAL     Exited too quickly" "FATAL     Exited too quickly"
[ "$(started | sort | tr '\n' ' ')" = "dayana-listener dayana-worker " ] && pass "ambos FATAL se arrancan" || fail "ambos FATAL se arrancan"

# 7. DRY_RUN no arranca nada.
rm -rf "$TMP/state"
rm -f "$TMP/started.log"
echo "dayana-listener   FATAL" > "$TMP/dayana-listener.status"
echo "dayana-worker     RUNNING" > "$TMP/dayana-worker.status"
FAKE_DIR="$TMP" SUPERVISORCTL="$FAKE" DRY_RUN=1 \
    DAYANA_MAINTENANCE_FLAG="$TMP/maintenance.flag" \
    DAYANA_DOWN_FILE="$TMP/down" \
    DAYANA_WATCHDOG_STATE_DIR="$TMP/state" sh "$SCRIPT" >/dev/null 2>&1
[ -z "$(started)" ] && pass "DRY_RUN no arranca nada" || fail "DRY_RUN no arranca nada"

# 8. `artisan down` (despliegue en curso) también pausa el vigilante.
rm -rf "$TMP/state"; touch "$TMP/down"
run "FATAL     Exited too quickly" "FATAL     Exited too quickly"
[ -z "$(started)" ] && pass "artisan down pausa el vigilante" || fail "artisan down pausa el vigilante"
rm -f "$TMP/down"

# 9. Ejecuciones simultáneas: con el candado ocupado no se hace nada.
if command -v flock >/dev/null 2>&1; then
    rm -rf "$TMP/state"; mkdir -p "$TMP/state"
    flock "$TMP/state/watchdog.lock" sleep 3 &
    HOLDER=$!
    sleep 1
    run "FATAL     Exited too quickly" "FATAL     Exited too quickly"
    [ -z "$(started)" ] && pass "con el candado ocupado no arranca nada" || fail "con el candado ocupado no arranca nada"
    # Esperar a que el proceso que sostiene el candado termine solo.
    wait "$HOLDER" 2>/dev/null
    run "FATAL     Exited too quickly" "FATAL     Exited too quickly"
    [ "$(started | sort | tr '\n' ' ')" = "dayana-listener dayana-worker " ] && pass "con el candado libre sí arranca" || fail "con el candado libre sí arranca"
else
    echo "skip - flock no disponible; prueba de candado omitida"
fi

echo
if [ "$FAILS" -eq 0 ]; then echo "Todas las pruebas pasaron."; exit 0; fi
echo "$FAILS prueba(s) fallaron."; exit 1

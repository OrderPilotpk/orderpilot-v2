#!/usr/bin/env bash
# Safety negative controls for the E2E harness (scripts/e2e-run.sh + scripts/lib/e2e-process.sh).
#
#   bash scripts/e2e-harness-safety-test.sh            fast controls (no Docker, no database)
#   bash scripts/e2e-harness-safety-test.sh --signal   also the slow control: a real run is terminated by a signal mid-flight
#
# Every control uses an UNRELATED SENTINEL listener (a plain node TCP server that logs any connection). The harness must refuse
# to run when a port is taken, must never connect to the sentinel, and must never terminate it. Nothing here touches the fixed
# ports 8000/5173 unless the slow control is requested AND both are free.
set -uo pipefail
cd "$(dirname "$0")/.."
# shellcheck source=lib/e2e-process.sh
. scripts/lib/e2e-process.sh

FAILED=0
pass() { echo "  ok   $1"; }
fail() { echo "  FAIL $1"; FAILED=1; }
SENTINEL_DIR="$(mktemp -d)"
SENTINELS=()

free_port() { local p; for _ in $(seq 1 200); do p=$((56000 + RANDOM % 3000)); [ -z "$(e2e_port_owner "$p")" ] && { echo "$p"; return; }; done; return 1; }

# start_sentinel PORT -> sets SENTINEL_WINPID; connections are appended to $SENTINEL_DIR/PORT.log
start_sentinel() {
  local port="$1" log="$SENTINEL_DIR/$1.log"
  : > "$log"
  ( exec node -e "require('net').createServer(s=>{require('fs').appendFileSync('$log','CONNECT\n');s.destroy()}).listen($port,'127.0.0.1')" ) >/dev/null 2>&1 &
  local pid=$!
  SENTINEL_WINPID="$(cat /proc/$pid/winpid)"
  SENTINELS+=("$SENTINEL_WINPID")
  for _ in $(seq 1 30); do [ "$(e2e_port_owner "$port")" = "$SENTINEL_WINPID" ] && return 0; sleep 0.3; done
  echo "sentinel did not start on $port" >&2; return 1
}
alive() { tasklist //FI "PID eq $1" 2>/dev/null | grep -q " $1 "; }
connections() { wc -l < "$SENTINEL_DIR/$1.log" | tr -d ' '; }
cleanup_all() { for w in "${SENTINELS[@]}"; do taskkill //PID "$w" //F >/dev/null 2>&1 || true; done; rm -rf "$SENTINEL_DIR"; }
trap cleanup_all EXIT

echo "1. an occupied API or web port fails closed, and the sentinel is neither contacted nor killed"
for which in api web; do
  P="$(free_port)"; Q="$(free_port)"
  if [ "$which" = api ]; then start_sentinel "$P"; env E2E_API_PORT="$P" E2E_WEB_PORT="$Q" bash scripts/e2e-run.sh --preflight-only >/tmp/e2e-safety.out 2>&1; code=$?
  else start_sentinel "$Q"; env E2E_API_PORT="$P" E2E_WEB_PORT="$Q" bash scripts/e2e-run.sh --preflight-only >/tmp/e2e-safety.out 2>&1; code=$?; fi
  W="$SENTINEL_WINPID"; sp="$([ "$which" = api ] && echo "$P" || echo "$Q")"
  [ "$code" = 3 ] && pass "$which port taken: exit 3" || fail "$which port taken: expected exit 3, got $code"
  grep -q "already in use" /tmp/e2e-safety.out && pass "$which: says why" || fail "$which: message missing"
  alive "$W" && pass "$which: sentinel still alive" || fail "$which: sentinel was killed"
  [ "$(connections "$sp")" = 0 ] && pass "$which: sentinel never connected to" || fail "$which: sentinel received a connection"
done

echo "2. both ports free: the preflight passes"
P="$(free_port)"; Q="$(free_port)"
env E2E_API_PORT="$P" E2E_WEB_PORT="$Q" bash scripts/e2e-run.sh --preflight-only >/dev/null 2>&1 && pass "free ports accepted" || fail "free ports refused"

echo "3. cleanup stops only what this run started"
S="$(free_port)"; start_sentinel "$S"; SW="$SENTINEL_WINPID"
T="$(free_port)"
e2e_start tracked . -- node -e "require('net').createServer().listen($T,'127.0.0.1')"
TW="$E2E_LAST_WINPID"
e2e_wait_owned tracked "$T" "$TW" 20 && pass "started service verified as the owner of its port" || fail "ownership verification failed"
e2e_cleanup
sleep 1
alive "$TW" && fail "tracked service survived cleanup" || pass "tracked service terminated"
alive "$SW" && pass "unrelated sentinel untouched" || fail "sentinel was killed by cleanup"
[ "$(connections "$S")" = 0 ] && pass "sentinel never connected to" || fail "sentinel received a connection"
[ -z "$(e2e_port_owner "$T")" ] && pass "the run's port is free again" || fail "the run's port is still occupied"

echo "4. a port owned by someone else is refused, not taken over"
S2="$(free_port)"; start_sentinel "$S2"; S2W="$SENTINEL_WINPID"
e2e_start impostor . -- node -e "setInterval(()=>{},1000)"
IW="$E2E_LAST_WINPID"
e2e_wait_owned impostor "$S2" "$IW" 5 2>/tmp/e2e-safety.err; code=$?
[ "$code" = 4 ] && pass "ownership mismatch rejected (exit 4)" || fail "expected exit 4, got $code"
e2e_cleanup
alive "$S2W" && pass "the real owner of the port was not killed" || fail "the real owner of the port was killed"
[ "$(connections "$S2")" = 0 ] && pass "never connected to it" || fail "connected to it"

echo "5. a service that dies during startup fails the run and leaves nothing behind"
D="$(free_port)"
e2e_start dying . -- node -e "process.exit(1)"
e2e_wait_owned dying "$D" "$E2E_LAST_WINPID" 10 2>/dev/null; code=$?
[ "$code" = 1 ] && pass "startup failure detected (exit 1)" || fail "expected exit 1, got $code"
e2e_cleanup && pass "cleanup after a failed start is safe"

echo "6. a signal during a run stops the run's own processes and nothing else"
if [ "${1:-}" = "--signal" ]; then
  if [ -n "$(e2e_port_owner 8000)" ] || [ -n "$(e2e_port_owner 5173)" ]; then
    fail "slow control skipped: 8000/5173 are in use (left alone)"
  else
    S3="$(free_port)"; start_sentinel "$S3"; S3W="$SENTINEL_WINPID"
    bash scripts/disposable-pg-test.sh --exec bash scripts/e2e-run.sh >/tmp/e2e-signal.out 2>&1 &
    RUN=$!
    for _ in $(seq 1 120); do [ -n "$(e2e_port_owner 8000)" ] && [ -n "$(e2e_port_owner 5173)" ] && break; sleep 1; done
    [ -n "$(e2e_port_owner 8000)" ] && pass "the run's services came up" || fail "the run's services did not come up"
    kill -TERM "$RUN" 2>/dev/null
    for _ in $(seq 1 60); do kill -0 "$RUN" 2>/dev/null || break; sleep 1; done
    kill -0 "$RUN" 2>/dev/null && fail "the run did not stop after the signal" || pass "the run stopped after the signal"
    sleep 2
    [ -z "$(e2e_port_owner 8000)" ] && [ -z "$(e2e_port_owner 5173)" ] && pass "API and web ports released" || fail "a service of the run is still listening"
    [ -z "$(docker ps -a --format '{{.Names}}' | grep op-disposable)" ] && pass "disposable container removed" || fail "disposable container left behind"
    alive "$S3W" && pass "unrelated sentinel untouched" || fail "sentinel was killed"
  fi
else
  echo "  (skipped; pass --signal to run it)"
fi

[ "$FAILED" = 0 ] && echo "ALL E2E HARNESS SAFETY CONTROLS PASSED" || echo "SOME CONTROLS FAILED"
exit "$FAILED"

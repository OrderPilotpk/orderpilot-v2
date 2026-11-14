#!/usr/bin/env bash
# Phase 10 seeded browser E2E. Run ONLY through the disposable runner:
#   bash scripts/disposable-pg-test.sh --exec bash scripts/e2e-run.sh
# Seeds synthetic data into the throw-away container, serves the API on 127.0.0.1:8000 and the dashboard on :5173 (the Vite proxy
# forwards /api to 8000, and the Playwright config uses 5173, so these ports are fixed), runs the Playwright spec, then stops
# exactly the two servers it started. The billing flags below are switched on ONLY for this disposable server process.
#
# Safety: if either port is already in use the run FAILS CLOSED before anything is started (it never connects to, or kills, a
# process it did not start). `--preflight-only` performs just that check.
set -euo pipefail
cd "$(dirname "$0")/.."
# shellcheck source=lib/e2e-process.sh
. scripts/lib/e2e-process.sh

API_PORT="${E2E_API_PORT:-8000}"
WEB_PORT="${E2E_WEB_PORT:-5173}"

e2e_assert_ports_free "$API_PORT" "$WEB_PORT" || exit $?
if [ "${1:-}" = "--preflight-only" ]; then echo "ports ${API_PORT} and ${WEB_PORT} are free"; exit 0; fi

: "${DISPOSABLE_PG_TOKEN:?run through scripts/disposable-pg-test.sh --exec}"
export COMMERCIAL_PREPAID_BILLING_ENABLED=true COMMERCIAL_PAYG_COMMISSION_V2=true COMMERCIAL_ACCESS_LIFECYCLE_MODE=observe
export SUPERADMIN_2FA_REQUIRED=false APP_DEBUG=false MAIL_MAILER=array QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array
E2E_FIXTURES="$(mktemp)"
export E2E_FIXTURES

finish() {
  local code=$?
  trap - EXIT INT TERM HUP
  e2e_cleanup
  rm -f "$E2E_FIXTURES"
  exit "$code"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

php tests/E2E/seed.php > "$E2E_FIXTURES"
echo "seeded: $(cut -c1-120 "$E2E_FIXTURES")..."

# Start the two services (each exec'd, so the tracked PID is the service itself), then prove they are ours.
e2e_start api public -- php -S "127.0.0.1:${API_PORT}" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
API_WINPID="$E2E_LAST_WINPID"
e2e_start web ../frontend -- node node_modules/vite/bin/vite.js --port "${WEB_PORT}" --strictPort
WEB_WINPID="$E2E_LAST_WINPID"

e2e_wait_owned api "$API_PORT" "$API_WINPID" 60
e2e_wait_owned web "$WEB_PORT" "$WEB_WINPID" 60
curl -fsS -o /dev/null "http://127.0.0.1:${API_PORT}/up"

cd ../frontend
if [ -z "${PW_CHROMIUM:-}" ] && [ -f "$HOME/AppData/Local/ms-playwright/chromium-1248/chrome-win64/chrome.exe" ]; then export PW_CHROMIUM="$HOME/AppData/Local/ms-playwright/chromium-1248/chrome-win64/chrome.exe"; fi
# In the background and waited for, so a signal is handled at once (and the test runner is stopped with everything else).
npx playwright test e2e/phase10-billing-release.spec.ts --reporter=list &
PW_PID=$!
e2e_track playwright "$PW_PID" || true
wait "$PW_PID"

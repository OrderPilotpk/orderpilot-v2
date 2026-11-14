#!/usr/bin/env bash
# Phase 10 seeded browser E2E. Run ONLY through the disposable runner:
#   bash scripts/disposable-pg-test.sh --exec bash scripts/e2e-run.sh
# Seeds synthetic data into the throw-away container, serves the API on 127.0.0.1:8000 and the dashboard on :5173 (the Vite proxy
# forwards /api), runs the Playwright spec, then stops both servers. The billing flags below are switched on ONLY for this
# disposable server process; nothing is written to any .env file or shared environment.
set -euo pipefail
cd "$(dirname "$0")/.."

: "${DISPOSABLE_PG_TOKEN:?run through scripts/disposable-pg-test.sh --exec}"
export COMMERCIAL_PREPAID_BILLING_ENABLED=true COMMERCIAL_PAYG_COMMISSION_V2=true COMMERCIAL_ACCESS_LIFECYCLE_MODE=observe
export SUPERADMIN_2FA_REQUIRED=false APP_DEBUG=false MAIL_MAILER=array QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array
export E2E_FIXTURES="$(mktemp)"

php tests/E2E/seed.php > "$E2E_FIXTURES"
echo "seeded: $(cat "$E2E_FIXTURES" | cut -c1-120)..."

(cd public && php -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/tmp/e2e-api.log 2>&1) &
API_PID=$!
(cd ../frontend && npx vite --port 5173 --strictPort >/tmp/e2e-vite.log 2>&1) &
VITE_PID=$!
cleanup() {
  kill "$API_PID" "$VITE_PID" 2>/dev/null || true
  # npx/vite leave grandchildren behind on Windows: stop whatever still listens on the two ports we opened.
  for port in 8000 5173; do
    for pid in $(netstat -ano 2>/dev/null | grep ":${port} .*LISTENING" | awk '{print $5}' | sort -u); do taskkill //PID "$pid" //F >/dev/null 2>&1 || true; done
  done
  rm -f "$E2E_FIXTURES"
}
trap cleanup EXIT

for _ in $(seq 1 40); do
  curl -s -o /dev/null http://127.0.0.1:8000/up && curl -s -o /dev/null http://localhost:5173/ && break
  sleep 1
done

cd ../frontend
if [ -z "${PW_CHROMIUM:-}" ] && [ -f "$HOME/AppData/Local/ms-playwright/chromium-1248/chrome-win64/chrome.exe" ]; then export PW_CHROMIUM="$HOME/AppData/Local/ms-playwright/chromium-1248/chrome-win64/chrome.exe"; fi
npx playwright test e2e/phase10-billing-release.spec.ts --reporter=list

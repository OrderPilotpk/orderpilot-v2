base = open('scripts/e2e-run.sh', encoding='utf-8').read()

seed_line = 'php tests/E2E/seed.php > "$E2E_FIXTURES"'
assert seed_line in base
base = base.replace(seed_line, seed_line + '''
export APP_KEY="$(php artisan key:generate --show)"
STORE_SLUG="$(php tests/E2E/zz-seed-design.tmp.php | tail -1)"
echo "storefront slug: ${STORE_SLUG}"
export VITE_API_URL="http://127.0.0.1:${API_PORT}/api/v1/storefront" VITE_STOREFRONT_SLUG="${STORE_SLUG}"
export CORS_ALLOWED_ORIGINS="http://localhost:${WEB_PORT},http://127.0.0.1:${WEB_PORT}"''', 1)

web = 'e2e_start web ../frontend -- node node_modules/vite/bin/vite.js'
assert web in base
base = base.replace(web, 'e2e_start web ../webui -- node node_modules/vite/bin/vite.js', 1)

cut = base.index('cd ../frontend')
base = base[:cut] + '''cd ..
export CAPTURE_BASE="http://localhost:${WEB_PORT}" CAPTURE_API="http://127.0.0.1:${API_PORT}"
if [ -z "${PW_CHROMIUM:-}" ] && [ -f "$HOME/AppData/Local/ms-playwright/chromium-1248/chrome-win64/chrome.exe" ]; then export PW_CHROMIUM="$HOME/AppData/Local/ms-playwright/chromium-1248/chrome-win64/chrome.exe"; fi
node design-capture.tmp.mjs
'''
base = base.replace('APP_DEBUG=false', 'APP_DEBUG=true')
open('scripts/design-shots.tmp.sh', 'w', encoding='utf-8').write(base)
print('ok')

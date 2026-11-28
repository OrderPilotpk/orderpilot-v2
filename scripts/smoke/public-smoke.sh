#!/usr/bin/env bash
# Public smoke test for one environment. Read-only apart from one login attempt with a clearly fake account.
# It needs no credentials and sends no real data. Run it against staging first, then against production right after a deploy.
#
#   bash scripts/smoke/public-smoke.sh <api-base> <dashboard-url> <storefront-url>
#   bash scripts/smoke/public-smoke.sh https://staging-api.orderpilot.pk https://staging.orderpilot.pk https://<storefront-host>
#
# Exit code 0 = every check passed, 1 = at least one failed. Each line is PASS, FAIL or WARN with the reason.
set -uo pipefail

API="${1:?api base, for example https://staging-api.orderpilot.pk}"
DASH="${2:?dashboard url}"
STORE="${3:--}"   # pass - to skip the storefront checks when no restaurant address is known
API="${API%/}"; DASH="${DASH%/}"; STORE="${STORE%/}"
UA="orderpilot-smoke/1.0"
FAILS=0

pass() { printf 'PASS  %s\n' "$1"; }
fail() { printf 'FAIL  %s\n' "$1"; FAILS=$((FAILS + 1)); }
warn() { printf 'WARN  %s\n' "$1"; }

code() { curl -sS -o /dev/null -m 20 -A "$UA" -w '%{http_code}' "$@" 2>/dev/null || echo 000; }
body() { curl -sS -m 20 -A "$UA" "$@" 2>/dev/null || true; }
hdrs() { curl -sS -o /dev/null -D - -m 20 -A "$UA" "$@" 2>/dev/null | tr -d '\r' || true; }
ms()   { curl -sS -o /dev/null -m 20 -A "$UA" -w '%{time_total}' "$@" 2>/dev/null | awk '{printf "%d", $1 * 1000}'; }

check_code() { # name expected actual
  if [ "$3" = "$2" ]; then pass "$1 ($3)"; else fail "$1: expected $2, got $3"; fi
}

echo "== Reachability =="
check_code "API health /up" 200 "$(code "$API/up")"
check_code "Dashboard loads" 200 "$(code "$DASH/")"
[ "$STORE" != "-" ] && check_code "Storefront loads" 200 "$(code "$STORE/")"
case "$(body "$DASH/")" in *"<div id=\"root\""*|*"<div id='root'"*) pass "Dashboard serves the app shell";; *) fail "Dashboard did not return the app shell (blank page risk)";; esac
check_code "Dashboard deep link falls back to the app (SPA routing)" 200 "$(code "$DASH/orders")"
[ "$STORE" != "-" ] && check_code "Storefront deep link falls back to the app (SPA routing)" 200 "$(code "$STORE/order/00000000-0000-0000-0000-000000000000/track")"

echo "== Bad input must never give a server error =="
check_code "Tracking a malformed order id is a clean 404" 404 "$(code "$API/api/v1/storefront/orders/not-a-uuid/status")"
check_code "Tracking an unknown order id is a clean 404" 404 "$(code "$API/api/v1/storefront/orders/00000000-0000-4000-8000-000000000000/status")"
check_code "Unknown restaurant menu is a clean 404" 404 "$(code "$API/api/v1/storefront/this-restaurant-does-not-exist-zz/menu")"
check_code "Order with an empty body is rejected, not a 500" 422 "$(code -X POST -H 'Content-Type: application/json' -d '{}' "$API/api/v1/storefront/this-restaurant-does-not-exist-zz/web-orders")" || true
LONG="$(head -c 4000 /dev/zero | tr '\0' 'a')"
c="$(code "$API/api/v1/storefront/$LONG/menu")"; if [ "$c" -ge 500 ] 2>/dev/null; then fail "A very long slug caused a server error ($c)"; else pass "A very long slug does not cause a server error ($c)"; fi

echo "== Nothing private without a login =="
for path in /api/v1/auth/me /api/v1/restaurant/orders /api/v1/restaurant/menu/items /api/v1/workspace /api/v1/superadmin/overview /api/v1/superadmin/businesses; do
  c="$(code "$API$path")"
  if [ "$c" = "401" ] || [ "$c" = "403" ]; then pass "$path refuses anonymous access ($c)"; else fail "$path answered $c without a login (expected 401 or 403)"; fi
done
c="$(code -X POST -H 'Content-Type: application/json' -d '{"email":"smoke-test@invalid.example","password":"not-a-real-password"}' "$API/api/v1/auth/login")"
if [ "$c" = "401" ] || [ "$c" = "422" ] || [ "$c" = "429" ]; then pass "Login with a fake account is refused cleanly ($c)"; else fail "Login with a fake account answered $c"; fi

echo "== Browser safety =="
ORIGIN="$DASH"
H="$(hdrs -X OPTIONS -H "Origin: $ORIGIN" -H 'Access-Control-Request-Method: GET' -H 'Access-Control-Request-Headers: authorization' "$API/api/v1/auth/me")"
if printf '%s' "$H" | grep -qi "^access-control-allow-origin: $ORIGIN"; then pass "CORS allows the dashboard origin"; else fail "CORS does not allow the dashboard origin $ORIGIN"; fi
EVIL="$(hdrs -X OPTIONS -H 'Origin: https://evil.example' -H 'Access-Control-Request-Method: GET' "$API/api/v1/auth/me")"
if printf '%s' "$EVIL" | grep -qi "^access-control-allow-origin: \(https://evil.example\|\*\)"; then fail "CORS allows an unknown origin (https://evil.example)"; else pass "CORS refuses an unknown origin"; fi
URLS=("$API/up" "$DASH/"); [ "$STORE" != "-" ] && URLS+=("$STORE/")
for url in "${URLS[@]}"; do
  H="$(hdrs "$url")"
  printf '%s' "$H" | grep -qi '^strict-transport-security:' && pass "HSTS present on $url" || warn "No HSTS header on $url"
  printf '%s' "$H" | grep -qi '^x-content-type-options: *nosniff' && pass "nosniff present on $url" || warn "No X-Content-Type-Options on $url"
done
HTTP_URL="http://${API#https://}"
c="$(code "$HTTP_URL/up")"; if [ "$c" = "301" ] || [ "$c" = "302" ] || [ "$c" = "308" ] || [ "$c" = "307" ]; then pass "Plain http redirects to https ($c)"; else warn "Plain http to the API answered $c (expected a redirect)"; fi
H="$(hdrs "$API/up")"
if printf '%s' "$H" | grep -qiE '^(x-powered-by|server): .*(php|laravel)'; then warn "The API shows its technology in a header"; else pass "The API does not announce its technology"; fi

echo "== Certificates (days left) =="
HOSTS=("${API#https://}" "${DASH#https://}"); [ "$STORE" != "-" ] && HOSTS+=("${STORE#https://}")
for host in "${HOSTS[@]}"; do
  host="${host%%/*}"
  end="$(echo | openssl s_client -servername "$host" -connect "$host:443" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)"
  if [ -z "$end" ]; then warn "Could not read the certificate of $host"; continue; fi
  left=$(( ( $(date -d "$end" +%s 2>/dev/null || echo 0) - $(date +%s) ) / 86400 ))
  if [ "$left" -lt 14 ]; then fail "Certificate of $host expires in $left days"; else pass "Certificate of $host valid for $left more days"; fi
done

echo "== Speed (three tries, slowest shown) =="
for url in "${URLS[@]}"; do
  worst=0
  for _ in 1 2 3; do t="$(ms "$url")"; [ "${t:-0}" -gt "$worst" ] && worst="$t"; done
  if [ "$worst" -gt 3000 ]; then fail "$url slowest answer ${worst} ms (over 3000)"; elif [ "$worst" -gt 1200 ]; then warn "$url slowest answer ${worst} ms"; else pass "$url slowest answer ${worst} ms"; fi
done

echo
if [ "$FAILS" -eq 0 ]; then echo "RESULT: all checks passed"; else echo "RESULT: $FAILS check(s) failed"; fi
[ "$FAILS" -eq 0 ]

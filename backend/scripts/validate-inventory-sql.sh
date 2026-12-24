#!/usr/bin/env bash
# Runs docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql against the DISPOSABLE migrated database only.
# Usage: scripts/disposable-pg-test.sh --exec bash scripts/validate-inventory-sql.sh
# Refuses to run unless the disposable-run environment (DISPOSABLE_PG_TOKEN, loopback host, port 55000-55999) is present.
set -euo pipefail
cd "$(dirname "$0")/.."
[ -n "${DISPOSABLE_PG_TOKEN:-}" ] || { echo "not a disposable run" >&2; exit 2; }
[ "${DB_HOST:-}" = "127.0.0.1" ] || { echo "unexpected host" >&2; exit 2; }
case "${DB_PORT:-}" in 55[0-9][0-9][0-9]) ;; *) echo "unexpected port" >&2; exit 2 ;; esac
NAME="$(docker ps --filter "publish=${DB_PORT}" --format '{{.Names}}' | head -n1)"
[ -n "$NAME" ] || { echo "container not found" >&2; exit 2; }
docker exec -i "$NAME" psql -X -q -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d "$DB_DATABASE" < ../docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql 2>&1 | grep '^NOTICE:  INVENTORY' || true

#!/usr/bin/env bash
# Local backup and restore drill (fail-closed). It proves that a pg_dump backup of an OrderPilot database restores into a
# second, empty database with every table, row and money total intact, and measures how long backup and restore take.
#
#   scripts/backup-restore-drill.sh
#
# It reuses scripts/disposable-pg-test.sh (--exec): a throw-away PostgreSQL container on 127.0.0.1 is created, migrated,
# verified against its per-run token and removed at the end. Nothing else is ever touched: the drill reads no .env database
# setting, connects to no server other than that container, and refuses to continue if the target is not that container.
#
# What happens inside the container:
#   1. the database (already migrated by the runner) is seeded with a small realistic dataset (scripts/backup-restore-drill-seed.php)
#   2. a baseline is taken: rows + a checksum of the full row text of EVERY table, and money totals
#   3. pg_dump -Fc (custom format) is run from inside the container, and timed
#   4. a second, empty database is created and the dump is restored with pg_restore, timed
#   5. the same baseline is taken on the restored database and compared table by table
#   6. self-test: one value of the restored copy is changed on purpose and the comparison must notice it
# Exit code 0 only when the result is PASS and the self-test caught the change.
set -euo pipefail

cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'   # Git Bash must not rewrite /tmp/... paths meant for the container

if [ "${1:-}" != "--inner" ]; then
  # Outer call: hand over to the disposable runner, which starts the container, migrates, exports the verified environment,
  # runs this same script with --inner against it, and always removes the container.
  export QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array MAIL_MAILER=array PULSE_ENABLED=false TELESCOPE_ENABLED=false
  exec bash scripts/disposable-pg-test.sh --exec bash scripts/backup-restore-drill.sh --inner
fi

# ---- inner: everything below runs against the verified throw-away container only ----------------------------------------

die() { echo "DRILL ABORTED: $*" >&2; exit 2; }

[ "${APP_ENV:-}" = "pgsql.testing" ] || die "APP_ENV is not pgsql.testing"
[ "${DB_HOST:-}" = "127.0.0.1" ] || die "DB_HOST is not 127.0.0.1"
[ "${DB_DATABASE:-}" = "orderpilot_concurrency_test" ] || die "DB_DATABASE is not the disposable database"
[ "${DB_USERNAME:-}" = "orderpilot_test" ] || die "DB_USERNAME is not the disposable user"
[ -n "${DISPOSABLE_PG_TOKEN:-}" ] || die "no disposable token in the environment"
case "${DB_PORT:-}" in 55[0-9][0-9][0-9]) ;; *) die "DB_PORT is not in the disposable range 55000-55999" ;; esac

# Find the container that publishes exactly this port and prove it is the runner's: name prefix AND the database comment token.
CONTAINER="$(docker ps --filter "publish=${DB_PORT}" --format '{{.Names}}' | head -n 1)"
case "$CONTAINER" in op-disposable-pg-*) ;; *) die "no op-disposable-pg-* container publishes port ${DB_PORT}" ;; esac
COMMENT="$(docker exec "$CONTAINER" psql -U "$DB_USERNAME" -d "$DB_DATABASE" -At -c "SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = '${DB_DATABASE}'")"
[ "$COMMENT" = "orderpilot-disposable-test-db:${DISPOSABLE_PG_TOKEN}" ] || die "the database in ${CONTAINER} does not carry this run's token"

RESTORE_DB="orderpilot_drill_restore"
DUMP="/tmp/orderpilot-drill.dump"
psql_in() { docker exec -i "$CONTAINER" psql -U "$DB_USERNAME" -v ON_ERROR_STOP=1 -X -At -F '|' "$@"; }
now() { date +%s.%N; }
elapsed() { awk -v a="$1" -v b="$2" 'BEGIN { printf "%.2f", b - a }'; }

echo "== Drill target: container ${CONTAINER} on 127.0.0.1:${DB_PORT} (token verified), PostgreSQL $(psql_in -d "$DB_DATABASE" -c 'SHOW server_version')"

echo "== 1. Seeding a realistic dataset into ${DB_DATABASE}"
php artisan tinker --execute="require base_path('scripts/backup-restore-drill-seed.php');"

# ---- baseline -------------------------------------------------------------------------------------------------------------
# One query per database: for every table in the public schema, its row count and an md5 over the sorted text of all its rows.
baseline_sql() {
  psql_in -d "$1" -c "SELECT string_agg(format('SELECT %L AS t, count(*) AS n, COALESCE(md5(string_agg(x::text, %L ORDER BY x::text)), %L) AS h FROM public.%I x', tablename, '|', '-', tablename), E' UNION ALL\n' ORDER BY tablename) FROM pg_tables WHERE schemaname = 'public'" \
    | psql_in -d "$1" -f - 2>&1 | grep -v '^$' | sort
}
# Money and key totals that matter to the business (a checksum could be fooled by a consistent corruption; a total is readable).
totals_sql() {
  psql_in -d "$1" -c "
    SELECT 'businesses', count(*) FROM businesses
    UNION ALL SELECT 'users', count(*) FROM users
    UNION ALL SELECT 'wallet balance (paisa)', COALESCE(sum(balance_minor), 0) FROM business_wallets
    UNION ALL SELECT 'wallet reserved (paisa)', COALESCE(sum(reserved_minor), 0) FROM business_wallets
    UNION ALL SELECT 'ledger rows', count(*) FROM wallet_transactions
    UNION ALL SELECT 'ledger sum of balance deltas', COALESCE(sum(balance_delta_minor), 0) FROM wallet_transactions
    UNION ALL SELECT 'verified top-ups (paisa)', COALESCE(sum(amount_minor), 0) FROM wallet_topups WHERE status = 'verified'
    UNION ALL SELECT 'orders', count(*) FROM restaurant_orders
    UNION ALL SELECT 'order totals (PKR)', COALESCE(sum(total), 0) FROM restaurant_orders
    UNION ALL SELECT 'billing entry fees (paisa)', COALESCE(sum(fee_amount_minor), 0) FROM order_billing_entries
    UNION ALL SELECT 'messages', count(*) FROM messages
    UNION ALL SELECT 'customers', count(*) FROM customers
    UNION ALL SELECT 'schema objects (indexes+constraints)', (SELECT count(*) FROM pg_indexes WHERE schemaname = 'public') + (SELECT count(*) FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace WHERE n.nspname = 'public')
    ORDER BY 1" | sort
}

echo "== 2. Baseline of ${DB_DATABASE}"
BASE_SRC="$(baseline_sql "$DB_DATABASE")"
TOT_SRC="$(totals_sql "$DB_DATABASE")"
echo "   $(echo "$BASE_SRC" | wc -l | tr -d ' ') tables fingerprinted, $(echo "$BASE_SRC" | awk -F'|' '$2 > 0' | wc -l | tr -d ' ') of them hold rows"

echo "== 3. Backup: pg_dump --format=custom inside the container"
T0="$(now)"
docker exec "$CONTAINER" pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" --format=custom --file="$DUMP"
T1="$(now)"
BACKUP_SECONDS="$(elapsed "$T0" "$T1")"
DUMP_BYTES="$(docker exec "$CONTAINER" stat -c %s "$DUMP")"
echo "   backup took ${BACKUP_SECONDS}s, ${DUMP_BYTES} bytes"
docker exec "$CONTAINER" pg_restore --list "$DUMP" >/dev/null || die "pg_restore cannot read the dump"

echo "== 4. Restore: a second, EMPTY database in the same container, then pg_restore"
psql_in -d postgres -c "DROP DATABASE IF EXISTS ${RESTORE_DB}" -c "CREATE DATABASE ${RESTORE_DB}" >/dev/null
[ "$(psql_in -d "$RESTORE_DB" -c "SELECT count(*) FROM pg_tables WHERE schemaname = 'public'")" = "0" ] || die "the restore target is not empty"
T2="$(now)"
docker exec "$CONTAINER" pg_restore -U "$DB_USERNAME" -d "$RESTORE_DB" --exit-on-error --no-owner --no-privileges "$DUMP"
T3="$(now)"
RESTORE_SECONDS="$(elapsed "$T2" "$T3")"
echo "   restore took ${RESTORE_SECONDS}s"

echo "== 5. Comparison, table by table"
BASE_DST="$(baseline_sql "$RESTORE_DB")"
TOT_DST="$(totals_sql "$RESTORE_DB")"

FAILURES=0
TABLES_OK=0
TABLES_EMPTY_OK=0
printf '   %-46s %10s %10s  %s\n' "table" "source" "restored" "checksum"
while IFS='|' read -r table rows hash; do
  dst_line="$(echo "$BASE_DST" | awk -F'|' -v t="$table" '$1 == t')"
  dst_rows="$(echo "$dst_line" | cut -d'|' -f2)"
  dst_hash="$(echo "$dst_line" | cut -d'|' -f3)"
  if [ -n "$dst_line" ] && [ "$rows" = "$dst_rows" ] && [ "$hash" = "$dst_hash" ]; then
    if [ "$rows" = "0" ]; then TABLES_EMPTY_OK=$((TABLES_EMPTY_OK + 1)); else TABLES_OK=$((TABLES_OK + 1)); printf '   %-46s %10s %10s  match\n' "$table" "$rows" "$dst_rows"; fi
  else
    FAILURES=$((FAILURES + 1)); printf '   %-46s %10s %10s  MISMATCH\n' "$table" "$rows" "${dst_rows:-missing}"
  fi
done <<< "$BASE_SRC"
EXTRA="$(comm -13 <(echo "$BASE_SRC" | cut -d'|' -f1 | sort) <(echo "$BASE_DST" | cut -d'|' -f1 | sort))"
[ -z "$EXTRA" ] || { FAILURES=$((FAILURES + 1)); echo "   tables only in the restored database: $EXTRA"; }
echo "   ${TABLES_OK} tables with data match, ${TABLES_EMPTY_OK} empty tables match"

echo
printf '   %-46s %16s %16s  %s\n' "key totals" "source" "restored" ""
while IFS='|' read -r name value; do
  dst_value="$(echo "$TOT_DST" | awk -F'|' -v n="$name" '$1 == n {print $2}')"
  if [ "$value" = "$dst_value" ]; then status="match"; else status="MISMATCH"; FAILURES=$((FAILURES + 1)); fi
  printf '   %-46s %16s %16s  %s\n' "$name" "$value" "${dst_value:-missing}" "$status"
done <<< "$TOT_SRC"

echo
echo "== 6. Self-test of the comparison: change one wallet balance in the RESTORED copy by 1 paisa"
psql_in -d "$RESTORE_DB" -c "UPDATE business_wallets SET balance_minor = balance_minor + 1 WHERE id = (SELECT id FROM business_wallets ORDER BY id LIMIT 1)" >/dev/null
TAMPERED="$(baseline_sql "$RESTORE_DB" | awk -F'|' '$1 == "business_wallets"')"
ORIGINAL="$(echo "$BASE_SRC" | awk -F'|' '$1 == "business_wallets"')"
if [ "$TAMPERED" != "$ORIGINAL" ]; then SELFTEST="PASS (the 1 paisa change was detected)"; else SELFTEST="FAIL (a changed balance was NOT detected)"; FAILURES=$((FAILURES + 1)); fi
echo "   comparison self-test: ${SELFTEST}"

echo
echo "================ BACKUP / RESTORE DRILL RESULT ================"
printf 'backup  (pg_dump -Fc)   : %ss  (%s bytes)\n' "$BACKUP_SECONDS" "$DUMP_BYTES"
printf 'restore (pg_restore)    : %ss\n' "$RESTORE_SECONDS"
printf 'tables compared         : %s (%s with data)\n' "$((TABLES_OK + TABLES_EMPTY_OK))" "$TABLES_OK"
printf 'mismatches              : %s\n' "$FAILURES"
if [ "$FAILURES" -eq 0 ]; then echo "RESULT: PASS"; exit 0; else echo "RESULT: FAIL"; exit 1; fi

#!/usr/bin/env bash
# Disposable PostgreSQL test runner (fail-closed).
#
#   scripts/disposable-pg-test.sh [phpunit.pgsql.xml [php artisan test args...]]
#   scripts/disposable-pg-test.sh --exec <command...>     (same container and environment, any command)
#
# Starts a throw-away pgvector container bound to 127.0.0.1 on a random port in 55000-55999, marks its database with a
# per-run token, verifies the target through the same guard the tests use, migrates it, runs the tests, and removes the
# container. It never reads DB_* values from .env files (they are overridden by the exports below) and refuses to continue
# if anything about the target is not the container it just created. The local PostgreSQL service (port 5432) is never used.
set -euo pipefail

cd "$(dirname "$0")/.."

CONFIG="${1:-phpunit.pgsql.xml}"
shift || true
IMAGE="${DISPOSABLE_PG_IMAGE:-pgvector/pgvector:pg16}"
DB="orderpilot_concurrency_test"
USER_NAME="orderpilot_test"
NAME="op-disposable-pg-$$"

rand_hex() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }
PASSWORD="$(rand_hex 16)"
TOKEN="$(rand_hex 16)"

# Pick a free port in the reserved range; never 5432.
PORT=""
for _ in $(seq 1 50); do
  candidate=$((55000 + RANDOM % 1000))
  if ! (echo > "/dev/tcp/127.0.0.1/${candidate}") 2>/dev/null; then PORT="$candidate"; break; fi
done
[ -n "$PORT" ] || { echo "No free port in 55000-55999" >&2; exit 2; }

CHILD=""
cleanup() {
  trap - EXIT INT TERM HUP
  # A --exec child gets the signal first and is waited for, so it can stop what IT started before the container goes away.
  if [ -n "$CHILD" ]; then kill "$CHILD" 2>/dev/null || true; wait "$CHILD" 2>/dev/null || true; fi
  docker rm -f "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

docker run -d --name "$NAME" -p "127.0.0.1:${PORT}:5432" \
  -e POSTGRES_DB="$DB" -e POSTGRES_USER="$USER_NAME" -e POSTGRES_PASSWORD="$PASSWORD" "$IMAGE" >/dev/null

for _ in $(seq 1 60); do
  if docker exec "$NAME" pg_isready -U "$USER_NAME" -d "$DB" >/dev/null 2>&1; then ready=1; break; fi
  sleep 1
done
[ "${ready:-0}" = "1" ] || { echo "Container did not become ready" >&2; exit 3; }
sleep 2 # the entrypoint restarts the server once after initialisation

docker exec "$NAME" psql -v ON_ERROR_STOP=1 -q -U "$USER_NAME" -d "$DB" \
  -c "CREATE EXTENSION IF NOT EXISTS vector" \
  -c "COMMENT ON DATABASE ${DB} IS 'orderpilot-disposable-test-db:${TOKEN}'"

# A cached configuration would ignore the variables below and could point anywhere: refuse it.
if [ -f bootstrap/cache/config.php ]; then
  echo "bootstrap/cache/config.php exists (cached configuration). Run 'php artisan config:clear' first." >&2
  exit 4
fi

# These real environment variables take precedence over every .env file. DB_URL / DATABASE_URL are set to EMPTY (not merely
# unset) so that neither the caller's shell nor a .env file can supply a URL that overrides host, port, database or user.
export DB_URL="" DATABASE_URL=""
export APP_ENV="pgsql.testing" DB_CONNECTION="pgsql" DB_HOST="127.0.0.1" DB_PORT="$PORT" DB_DATABASE="$DB" \
  DB_USERNAME="$USER_NAME" DB_PASSWORD="$PASSWORD" DISPOSABLE_PG_TOKEN="$TOKEN" \
  BAILEYS_GATEWAY_URL="${BAILEYS_GATEWAY_URL:-http://localhost:3001}" APP_URL="${APP_URL:-http://localhost}"

echo "Disposable PostgreSQL on 127.0.0.1:${PORT} (container ${NAME})"
# The guard is also installed as a command listener, so this migrate:fresh is refused unless the target verifies.
php artisan migrate:fresh --force --no-ansi >/dev/null
if [ "$CONFIG" = "--exec" ]; then
  # Run an arbitrary command (e.g. the seeded browser E2E) against the SAME verified container and environment.
  "$@" &
  CHILD=$!
  status=0
  wait "$CHILD" || status=$?
  CHILD=""
  exit "$status"
else
  php artisan test -c "$CONFIG" "$@"
fi

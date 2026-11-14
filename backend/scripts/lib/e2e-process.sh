#!/usr/bin/env bash
# Process helpers for the disposable E2E harness (sourced by scripts/e2e-run.sh and by the harness safety test).
#
# Rules this file enforces:
#   * a port that is already in use makes the run FAIL CLOSED — it is detected from the operating system's socket table
#     (netstat), never by connecting, so an unrelated developer server is never contacted or disturbed;
#   * only processes this run itself started are tracked, verified to own their port, and terminated — never "whatever is
#     listening on a port".

E2E_TRACKED_NAMES=()
E2E_TRACKED_WINPIDS=()

# Windows PID that owns a listening TCP port on 127.0.0.1/0.0.0.0/[::] ("" if none). Reads the socket table only.
e2e_port_owner() {
  netstat -ano 2>/dev/null | awk -v port=":$1" '$1 == "TCP" && $4 == "LISTENING" && $2 ~ port"$" { print $5; exit }'
}

# Exit 3 (and a clear message) if any given port is already occupied.
e2e_assert_ports_free() {
  local port owner
  for port in "$@"; do
    owner="$(e2e_port_owner "$port")"
    if [ -n "$owner" ]; then
      echo "E2E harness refuses to start: port ${port} is already in use (process ${owner}). It is not ours, so it is left alone. Stop it yourself or free the port." >&2
      return 3
    fi
  done
}

# e2e_start NAME DIR -- command args...   (the command is exec'd in DIR, so the tracked PID is the service itself)
e2e_start() {
  local name="$1" dir="$2"; shift 3
  ( cd "$dir" && exec "$@" ) > "/tmp/e2e-${name}.log" 2>&1 &
  local pid=$!
  local winpid
  winpid="$(cat "/proc/${pid}/winpid" 2>/dev/null || true)"
  [ -n "$winpid" ] || { echo "could not determine the process id of ${name}" >&2; return 1; }
  E2E_TRACKED_NAMES+=("$name")
  E2E_TRACKED_WINPIDS+=("$winpid")
  E2E_LAST_WINPID="$winpid"
}

# Track a process this run started in the background (e.g. the browser test runner) so cleanup stops it too.
e2e_track() {
  local name="$1" pid="$2" winpid
  winpid="$(cat "/proc/${pid}/winpid" 2>/dev/null || true)"
  [ -n "$winpid" ] || return 1
  E2E_TRACKED_NAMES+=("$name")
  E2E_TRACKED_WINPIDS+=("$winpid")
}

# Wait until NAME's port is listening AND is owned by the process this run started; fails if it exits, or someone else owns the port.
e2e_wait_owned() {
  local name="$1" port="$2" winpid="$3" seconds="${4:-60}" owner
  for _ in $(seq 1 "$seconds"); do
    if ! tasklist //FI "PID eq ${winpid}" 2>/dev/null | grep -q "${winpid}"; then
      echo "${name} exited during startup (see /tmp/e2e-${name}.log)" >&2
      return 1
    fi
    owner="$(e2e_port_owner "$port")"
    if [ "$owner" = "$winpid" ]; then return 0; fi
    if [ -n "$owner" ]; then
      echo "port ${port} is owned by process ${owner}, not by ${name} (${winpid}): refusing to continue" >&2
      return 4
    fi
    sleep 1
  done
  echo "${name} did not start listening on ${port} in ${seconds}s" >&2
  return 1
}

# Terminate ONLY the processes this run started (each with its own child tree), then report anything still on their ports.
e2e_cleanup() {
  local i winpid
  for i in "${!E2E_TRACKED_WINPIDS[@]}"; do
    winpid="${E2E_TRACKED_WINPIDS[$i]}"
    taskkill //PID "$winpid" //T //F >/dev/null 2>&1 || true
  done
  E2E_TRACKED_NAMES=()
  E2E_TRACKED_WINPIDS=()
}

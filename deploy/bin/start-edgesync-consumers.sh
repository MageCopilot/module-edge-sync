#!/usr/bin/env bash
# MageCopilot EdgeSync - Idempotent Consumer Liveness & Memory-Leak Protection Wrapper
#
# Usage:
#   start-edgesync-consumers.sh [ensure|status|stop]
#
# Environment overrides:
#   MAGENTO_ROOT       Magento root directory (auto-detected via bin/magento)
#   PHP_BIN            PHP CLI binary path (defaults to `command -v php`)
#   MEMORY_LIMIT       PHP CLI memory_limit per worker cycle (default: 256M)
#   MAX_MESSAGES       Messages processed before clean exit 0 recycle (default: 5000)
#   RESTART_DELAY_SEC  Delay in seconds before watchdog restarts worker (default: 1)

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

resolve_magento_root() {
    local dir="$SCRIPT_DIR"
    while [ "$dir" != "/" ]; do
        if [ -f "$dir/bin/magento" ]; then
            printf '%s' "$dir"
            return 0
        fi
        dir="$(dirname "$dir")"
    done
    return 1
}

DEFAULT_ROOT="$(resolve_magento_root || true)"
MAGENTO_ROOT="${MAGENTO_ROOT:-$DEFAULT_ROOT}"

if [ -z "$MAGENTO_ROOT" ] || [ ! -f "$MAGENTO_ROOT/bin/magento" ]; then
    echo "[EdgeSync] ERROR: bin/magento not found under MAGENTO_ROOT=${MAGENTO_ROOT:-<unset>}" >&2
    exit 1
fi

PHP_BIN="${PHP_BIN:-$(command -v php || true)}"
if [ -z "$PHP_BIN" ] || [ ! -x "$PHP_BIN" ]; then
    echo "[EdgeSync] ERROR: php binary not found in PATH." >&2
    exit 1
fi

MEMORY_LIMIT="${MEMORY_LIMIT:-256M}"
MAX_MESSAGES="${MAX_MESSAGES:-5000}"
RESTART_DELAY_SEC="${RESTART_DELAY_SEC:-1}"

RUN_DIR="$MAGENTO_ROOT/var/run/edgesync"
LOG_DIR="$MAGENTO_ROOT/var/log"
CONSUMERS=(
    "magecopilot_typesense_product_sync"
    "magecopilot_typesense_stock_sync"
)

mkdir -p "$RUN_DIR" "$LOG_DIR"

pid_file_for() {
    printf '%s/watchdog-%s.pid' "$RUN_DIR" "$1"
}

log_file_for() {
    printf '%s/edgesync-%s.log' "$LOG_DIR" "$1"
}

is_watchdog_alive() {
    local consumer="$1"
    local pid_file
    pid_file="$(pid_file_for "$consumer")"

    if [ ! -f "$pid_file" ]; then
        return 1
    fi

    local pid
    pid="$(tr -d '[:space:]' < "$pid_file" 2>/dev/null || true)"
    if [ -z "$pid" ] || ! kill -0 "$pid" 2>/dev/null; then
        rm -f "$pid_file"
        return 1
    fi

    local args
    args="$(ps -p "$pid" -o args= 2>/dev/null || true)"
    if [[ "$args" == *"_watchdog $consumer"* ]]; then
        return 0
    fi

    rm -f "$pid_file"
    return 1
}

find_worker_pids() {
    local consumer="$1"
    ps -eo pid=,args= 2>/dev/null | awk -v c="$consumer" '
        index($0, "queue:consumers:start") > 0 && index($0, c) > 0 && index($0, "awk") == 0 { print $1 }
    '
}

run_watchdog() {
    local consumer="$1"
    local pid_file
    pid_file="$(pid_file_for "$consumer")"
    echo "$$" > "$pid_file"

    local stop_requested=0
    local worker_pid=""

    handle_signal() {
        stop_requested=1
        printf '[%s] [EdgeSync Watchdog] Stop signal received for %s.\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$consumer"
        if [ -n "$worker_pid" ] && kill -0 "$worker_pid" 2>/dev/null; then
            kill -TERM "$worker_pid" 2>/dev/null || true
            local waited=0
            while kill -0 "$worker_pid" 2>/dev/null && [ "$waited" -lt 25 ]; do
                sleep 1
                waited=$((waited + 1))
            done
            if kill -0 "$worker_pid" 2>/dev/null; then
                kill -KILL "$worker_pid" 2>/dev/null || true
            fi
        fi
    }

    trap handle_signal TERM INT

    while [ "$stop_requested" -eq 0 ]; do
        printf '[%s] [EdgeSync Watchdog] Starting %s (memory_limit=%s, max_messages=%s).\n' \
            "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$consumer" "$MEMORY_LIMIT" "$MAX_MESSAGES"

        "$PHP_BIN" -d "memory_limit=$MEMORY_LIMIT" "$MAGENTO_ROOT/bin/magento" \
            queue:consumers:start "$consumer" \
            --max-messages="$MAX_MESSAGES" \
            --single-thread &
        worker_pid=$!

        set +e
        wait "$worker_pid"
        local exit_code=$?
        set -e
        worker_pid=""

        if [ "$stop_requested" -ne 0 ]; then
            break
        fi

        printf '[%s] [EdgeSync Watchdog] Worker %s exited with code %d; restarting in %ss.\n' \
            "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$consumer" "$exit_code" "$RESTART_DELAY_SEC"
        sleep "$RESTART_DELAY_SEC"
    done

    rm -f "$pid_file"
}

ensure_consumers() {
    for consumer in "${CONSUMERS[@]}"; do
        if is_watchdog_alive "$consumer"; then
            local wpid
            wpid="$(tr -d '[:space:]' < "$(pid_file_for "$consumer")")"
            echo "[EdgeSync] $consumer watchdog already running (PID $wpid)."
            continue
        fi

        local external_pids
        external_pids="$(find_worker_pids "$consumer" | tr '\n' ' ' | sed 's/[[:space:]]*$//' || true)"
        if [ -n "$external_pids" ]; then
            echo "[EdgeSync] WARNING: $consumer already running outside watchdog (PIDs: $external_pids). Run 'stop' before 'ensure' to migrate under watchdog."
            continue
        fi

        local log_file
        log_file="$(log_file_for "$consumer")"
        nohup "$SCRIPT_DIR/$(basename "$0")" _watchdog "$consumer" >> "$log_file" 2>&1 < /dev/null &
        sleep 1

        if is_watchdog_alive "$consumer"; then
            local started_pid
            started_pid="$(tr -d '[:space:]' < "$(pid_file_for "$consumer")")"
            echo "[EdgeSync] Started $consumer watchdog (PID $started_pid, memory_limit=$MEMORY_LIMIT, max_messages=$MAX_MESSAGES)."
        else
            echo "[EdgeSync] ERROR: Failed to start watchdog for $consumer. Check $log_file." >&2
            return 1
        fi
    done
}

status_consumers() {
    local all_ok=0
    for consumer in "${CONSUMERS[@]}"; do
        local watchdog_state="STOPPED"
        if is_watchdog_alive "$consumer"; then
            watchdog_state="RUNNING (PID $(tr -d '[:space:]' < "$(pid_file_for "$consumer")"))"
        else
            all_ok=1
        fi

        local worker_pids
        worker_pids="$(find_worker_pids "$consumer" | tr '\n' ' ' | sed 's/[[:space:]]*$//' || true)"
        if [ -z "$worker_pids" ]; then
            worker_pids="none"
            all_ok=1
        fi

        printf '%-36s watchdog=%-24s worker_pids=%s\n' "$consumer" "$watchdog_state" "$worker_pids"
    done
    return "$all_ok"
}

stop_consumers() {
    for consumer in "${CONSUMERS[@]}"; do
        local pid_file
        pid_file="$(pid_file_for "$consumer")"
        if is_watchdog_alive "$consumer"; then
            local wpid
            wpid="$(tr -d '[:space:]' < "$pid_file")"
            kill -TERM "$wpid" 2>/dev/null || true
            local waited=0
            while kill -0 "$wpid" 2>/dev/null && [ "$waited" -lt 15 ]; do
                sleep 1
                waited=$((waited + 1))
            done
            if kill -0 "$wpid" 2>/dev/null; then
                kill -KILL "$wpid" 2>/dev/null || true
            fi
            rm -f "$pid_file"
            echo "[EdgeSync] Stopped $consumer watchdog (PID $wpid)."
        fi

        local leftover_pids
        leftover_pids="$(find_worker_pids "$consumer" || true)"
        if [ -n "$leftover_pids" ]; then
            for lpid in $leftover_pids; do
                kill -TERM "$lpid" 2>/dev/null || true
            done
            sleep 1
            for lpid in $leftover_pids; do
                if kill -0 "$lpid" 2>/dev/null; then
                    kill -KILL "$lpid" 2>/dev/null || true
                fi
            done
            echo "[EdgeSync] Stopped worker process(es) for $consumer: $(echo "$leftover_pids" | tr '\n' ' ')"
        fi
    done
}

ACTION="${1:-ensure}"
case "$ACTION" in
    ensure)
        ensure_consumers
        ;;
    status)
        status_consumers
        ;;
    stop)
        stop_consumers
        ;;
    _watchdog)
        if [ -z "${2:-}" ]; then
            echo "[EdgeSync] ERROR: Missing consumer name for _watchdog." >&2
            exit 1
        fi
        run_watchdog "$2"
        ;;
    *)
        echo "Usage: $0 [ensure|status|stop]" >&2
        exit 1
        ;;
esac

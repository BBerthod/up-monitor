#!/usr/bin/env bash
# Fake docker CLI for tests/agent/run.sh. Returns frozen output that mirrors
# tests/Fixtures/containers/snapshot.json (placeholder names only).
#
# It refuses (exit 1) any --format that reads a field the agent must never
# collect, so a regression in the agent fails the test run.
#
# FAKE_DOCKER_WEIRD=1 adds one container whose name contains a double quote
# and a backslash, to check JSON escaping.
set -euo pipefail

T=$'\t'
# Built at run time: a literal 48+ hex run looks like a secret to the public mirror's scanner.
PAD=$(printf 'f%.0s' {1..52})   # 52 chars: 12-char id + pad = 64
DIGEST=$(printf '0123456789abcdef%.0s' 1 2 3 4)   # 64-char sha256 placeholder

for arg in "$@"; do
  case "$arg" in
    *.Labels* | *.Config.Env* | *.Mounts* | *.Args* | *.Config.Cmd* | *.State.Health.Log*)
      echo "fake-docker: forbidden format field in: ${arg}" >&2
      exit 1
      ;;
  esac
done

row() { local IFS="$T"; printf '%s\n' "$*"; }

cmd="${1:-}"
case "$cmd" in
  ps)
    row a00000000001 app-example.1.task-example-running registry/app-example:latest running app-example task-example-running "" ""
    row a00000000002 app-replicas.1.task-replicas-one registry/app-example:latest running app-replicas task-replicas-one "" ""
    row a00000000003 app-replicas.2.task-replicas-two registry/app-example:latest running app-replicas task-replicas-two "" ""
    row a00000000004 mysql-example.1.task-mysql-running mysql:8.4 running mysql-example task-mysql-running "" ""
    row b00000000001 shop-example-db-1 postgres:16 running "" "" shop-example db
    row b00000000002 shop-example-web-1 registry/app-example:latest running "" "" shop-example web
    row b00000000003 shop-example-cron-1 registry/app-example:latest exited "" "" shop-example cron
    row c00000000001 tool-example registry/tool-example:latest running "" "" "" ""
    row a00000000005 app-example.1.task-example-shutdown registry/app-example:latest exited app-example task-example-shutdown "" ""
    row a00000000006 app-example.1.task-example-oom-one registry/app-example:latest dead app-example task-example-oom-one "" ""
    row c00000000002 dead-example registry/tool-example:latest dead "" "" "" ""
    row c00000000003 "" registry/tool-example:latest dead "" "" "" ""
    row e00000000001 digest-example example.com/app-example:1.2@sha256:${DIGEST} running app-example task-digest "" ""
    if [[ "${FAKE_DOCKER_WEIRD:-}" == "1" ]]; then
      row d00000000001 'we"ird\name' registry/tool-example:latest running "" "" "" ""
    fi
    ;;
  inspect)
    shift
    if [[ "${1:-}" == "--type" && "${2:-}" == "task" ]]; then
      shift 2
      [[ "${1:-}" == "--format" ]] || exit 1
      shift 2
      inspect_rc=0
      for id in "$@"; do
        case "$id" in
          task-example-running | task-replicas-one) row "$id" 2026-11-09T14:00:00Z ;;
          task-example-shutdown) row "$id" 0001-01-01T00:00:00Z ;;
          task-example-oom-one) row "$id" 2026-10-26T15:59:50Z ;;
          task-mysql-running) row "$id" "" ;;
          *)
            echo "error: no such task: ${id}" >&2
            inspect_rc=1
            ;;
        esac
      done
      exit "$inspect_rc"
    fi
    [[ "${1:-}" == "--format" ]] || exit 1
    format="${2:-}"
    shift 2
    inspect_rc=0
    inspect_row() {
      local id="$1" health="$2"
      shift 2
      if [[ "$format" == *".State.Health"* && "$health" == "none" ]]; then
        echo 'template parsing error: template: :1:19: executing "" at <.State.Health>: map has no entry for key "Health"' >&2
        inspect_rc=1
      elif [[ "$format" == *".State.Health"* ]]; then
        if [[ "$format" == *".State.ExitCode"* ]]; then
          row "$id" "$health" "$@"
        else
          row "$id" "$health"
        fi
      else
        row "$id" "$@"
      fi
    }
    for id in "$@"; do
      case "${id:0:12}" in
        a00000000001) inspect_row "a00000000001${PAD}" healthy 0 false 0 2026-11-09T15:59:55.123456789Z 0001-01-01T00:00:00Z 536870912 ;;
        a00000000002) inspect_row "a00000000002${PAD}" healthy 0 false 0 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 536870912 ;;
        a00000000003) inspect_row "a00000000003${PAD}" healthy 0 false 0 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 536870912 ;;
        a00000000004) inspect_row "a00000000004${PAD}" healthy 0 false 0 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 0 ;;
        b00000000001) inspect_row "b00000000001${PAD}" healthy 0 false 0 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 1073741824 ;;
        b00000000002) inspect_row "b00000000002${PAD}" none 0 false 2 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 536870912 ;;
        b00000000003) inspect_row "b00000000003${PAD}" none 1 false 0 2026-11-09T14:00:00Z 2026-11-09T15:50:00Z 536870912 ;;
        c00000000001) inspect_row "c00000000001${PAD}" none 0 false 0 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 134217728 ;;
        a00000000005) inspect_row "a00000000005${PAD}" none 143 false 0 2026-11-09T12:00:00Z 2026-11-09T13:00:00Z 536870912 ;;
        a00000000006) inspect_row "a00000000006${PAD}" none 137 true 0 2026-11-09T14:00:00Z 2026-11-09T15:59:50Z 536870912 ;;
        e00000000001) inspect_row "e00000000001${PAD}" none 0 false 0 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 536870912 ;;
        d00000000001) inspect_row "d00000000001${PAD}" none 0 false invalid 2026-11-09T14:00:00Z 0001-01-01T00:00:00Z 0 ;;
        *) # Includes dead-example and the nameless leftover, listed by ps but un-inspectable.
          echo "error: no such object: ${id}" >&2
          inspect_rc=1
          ;;
      esac
    done
    exit "$inspect_rc"
    ;;
  stats)
    # id cpu mem-usage / limit (mixed units on purpose: MiB, KiB, MB, GiB)
    row a00000000001 0.40% "222MiB / 512MiB"
    row a00000000002 0.30% "128MiB / 512MiB"
    row a00000000003 0.50% "196608KiB / 536.9MB"
    row a00000000004 0.40% "640MiB / 157GiB"
    row b00000000001 0.40% "897MiB / 1GiB"
    row b00000000002 0.40% "128MiB / 512MiB"
    row c00000000001 0.40% "32MiB / 128MiB"
    if [[ "${FAKE_DOCKER_WEIRD:-}" == "1" ]]; then
      row d00000000001 0.00% "1.5MiB / 157GiB"
    fi
    ;;
  image)
    row registry/app-example:latest 1677.72MB
    row registry/tool-example:latest 1677.72MB
    row mysql:8.4 1677.72MB
    row postgres:16 1677.72MB
    row example.com/app-example:1.2 256MiB
    ;;
  service)
    sub="${2:-}"
    case "$sub" in
      ls)
        row app-example replicated "1/1"
        row app-replicas replicated "2/2"
        row mysql-example replicated "1/1 (max 1 per node)"
        ;;
      inspect)
        for svc in app-example app-replicas mysql-example; do
          row "$svc" 2026-11-09T14:00:00Z completed
        done
        ;;
      ps)
        svc="${*: -1}"
        case "$svc" in
          app-example)
            row task-example-running running "Running 2 hours ago" ""
            row task-example-shutdown shutdown "Shutdown 3 hours ago" ""
            row task-example-oom-one shutdown "Failed 5 seconds ago" "task: non-zero exit (137)"
            ;;
          app-replicas)
            row task-replicas-one running "Running 2 hours ago" ""
            row task-replicas-two running "Running 2 hours ago" ""
            ;;
          mysql-example)
            row task-mysql-running running "Running 2 hours ago" ""
            ;;
        esac
        ;;
      *) echo "fake-docker: unsupported: service ${sub}" >&2; exit 1 ;;
    esac
    ;;
  *)
    echo "fake-docker: unsupported command: ${cmd}" >&2
    exit 1
    ;;
esac

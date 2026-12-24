#!/usr/bin/env bash
# Runs the containers agent in --dry-run against fake-docker.sh and checks the
# JSON contract. Needs bash, awk and python3 (used only here, never by the agent).
#   bash tests/agent/run.sh
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "${HERE}/../.." && pwd)"
AGENT="${ROOT}/infra/server-agent/up-containers-agent.sh"
FAKE="${HERE}/fake-docker.sh"

fail() { echo "FAIL: $*" >&2; exit 1; }

[[ -f "$AGENT" ]] || fail "agent not found: ${AGENT}"
command -v python3 >/dev/null 2>&1 || fail "python3 is required by this test"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# 160820 MiB host, so a 157GiB docker "limit" reads as "no limit".
printf 'MemTotal:       164679900 kB\n' > "${WORK}/meminfo"

run_agent() {
  SECRET_SENTINEL="do-not-leak-42" UP_DOCKER_BIN="$FAKE" UP_PROC_MEMINFO="${WORK}/meminfo" \
    UP_CGROUP_ROOT="${CGROUP_ROOT:-${WORK}/no-cgroup}" bash "$AGENT" --dry-run
}

export SECRET_SENTINEL="do-not-leak-42"

# 1. The fake refuses forbidden format fields (guards the fake itself).
if bash "$FAKE" inspect --format '{{.Config.Env}}' x >/dev/null 2>&1; then
  fail "fake-docker accepted a forbidden format"
fi

# 2. Main run.
OUT="${WORK}/out.json"
ERR="${WORK}/out.err"
run_agent > "$OUT" 2> "$ERR" || fail "agent --dry-run exited non-zero"
python3 -m json.tool "$OUT" >/dev/null || fail "output is not valid JSON"

if grep -q "do-not-leak-42" "$OUT"; then fail "sentinel leaked into the payload"; fi

python3 -I - "$OUT" <<'PY' || exit 1
import json, sys
d = json.load(open(sys.argv[1]))
def fail(m):
    print("FAIL: " + m, file=sys.stderr); sys.exit(1)
for k in ("captured_at", "agent_version", "host", "containers", "services", "tasks"):
    if k not in d: fail("missing key " + k)
if len(d["containers"]) < 7: fail("expected >= 7 containers, got %d" % len(d["containers"]))
if d["host"].get("mem_total_mb") != 160820: fail("host.mem_total_mb = %r" % d["host"].get("mem_total_mb"))
if not isinstance(d["host"].get("nproc"), int): fail("host.nproc is not an integer")
if len(d["services"]) != 3: fail("expected 3 services")
if len(d["tasks"]) != 6: fail("expected 6 tasks")
if any(c["name"] is None or c["name"] == "" for c in d["containers"]): fail("container name must not be null or empty")
if any(c["id"] == "c00000000003" for c in d["containers"]): fail("nameless leftover must be absent")
if len(d["containers"]) != 12: fail("expected 12 named containers")
by = {c["name"]: c for c in d["containers"]}
if "dead-example" not in by: fail("named dead container must stay present")
for c in d["containers"]:
    if type(c["restart_count"]) is not int or c["restart_count"] < 0: fail("restart_count must be a non-negative integer: " + c["name"])
web = by["shop-example-web-1"]
if web["state"] != "running" or web["health"] != "none": fail("running container without healthcheck")
if web["restart_count"] != 2 or web["started_at"] != "2026-11-09T14:00:00Z" or web["exit_code"] != 0: fail("inspect fields lost without healthcheck")
if by["app-example.1.task-example-running"]["health"] != "healthy": fail("healthcheck status lost")
dead = by["dead-example"]
if dead["state"] != "dead" or dead["restart_count"] != 0 or dead["health"] != "none" or dead["started_at"] is not None: fail("un-inspectable dead container defaults")
mysql = by["mysql-example.1.task-mysql-running"]
if mysql["mem_limit_mb"] != 0: fail("mysql-example mem_limit_mb should be 0")
if mysql["mem_used_mb"] != 640: fail("mysql mem_used_mb")
if by["shop-example-db-1"]["mem_limit_mb"] != 1024: fail("1GiB should be 1024")
if by["app-replicas.2.task-replicas-two"]["mem_used_mb"] != 192: fail("196608KiB should be 192")
if by["app-replicas.2.task-replicas-two"]["mem_limit_mb"] != 512: fail("536.9MB should be 512")
if by["app-example.1.task-example-running"]["started_at"] != "2026-11-09T15:59:55Z": fail("fraction not stripped")
oom = by["app-example.1.task-example-oom-one"]
if oom["oom_killed"] is not True or oom["finished_at"] != "2026-11-09T15:59:50Z": fail("oom container")
if by["shop-example-web-1"]["restart_count"] != 2: fail("restart_count")
if by["shop-example-cron-1"]["exit_code"] != 1: fail("exit_code")
tool = by["tool-example"]
for f in ("swarm_service", "swarm_task_id", "compose_project", "compose_service", "finished_at"):
    if tool[f] is not None: fail("tool-example.%s should be null" % f)
if by["shop-example-db-1"]["compose_project"] != "shop-example": fail("compose_project")
if by["app-example.1.task-example-running"]["image_size_mb"] != 1600: fail("image_size_mb")
digest = by["digest-example"]
if digest["image_size_mb"] is None: fail("digest image_size_mb should be set")
if digest["image_size_mb"] != 256: fail("digest image_size_mb = %r" % digest["image_size_mb"])
tasks = {t["id"]: t for t in d["tasks"]}
if any("timestamp" not in t for t in d["tasks"]): fail("every task must have a timestamp key")
if tasks["task-example-oom-one"]["timestamp"] != "2026-10-26T15:59:50Z": fail("task timestamp")
if tasks["task-replicas-two"]["timestamp"] is not None: fail("unknown task timestamp should be null")
if tasks["task-example-shutdown"]["timestamp"] is not None: fail("zero task timestamp should be null")
if tasks["task-mysql-running"]["timestamp"] is not None: fail("empty task timestamp should be null")
if tasks["task-example-oom-one"]["state"] != "failed": fail("task state")
if tasks["task-example-oom-one"]["error"] != "task: non-zero exit (137)": fail("task error")
if tasks["task-example-running"]["error"] is not None: fail("empty error should be null")
s = {x["name"]: x for x in d["services"]}
if s["mysql-example"]["replicas_desired"] != 1 or s["app-replicas"]["replicas_running"] != 2: fail("replicas")
if s["app-example"]["update_state"] != "completed": fail("update_state")
PY

[[ "$(grep -c '^WARN:' "$ERR")" == "1" ]] || fail "expected exactly one WARN line"
grep -Fxq 'WARN: skipped 1 container(s) without a name (dead leftovers)' "$ERR" || fail "missing nameless-container warning"

# 3. Escaping of a name containing a double quote and a backslash.
WEIRD="${WORK}/weird.json"
FAKE_DOCKER_WEIRD=1 run_agent > "$WEIRD" 2>/dev/null || fail "agent --dry-run (weird name) exited non-zero"
python3 -m json.tool "$WEIRD" >/dev/null || fail "weird-name output is not valid JSON"
python3 -I - "$WEIRD" <<'PY' || exit 1
import json, sys
d = json.load(open(sys.argv[1]))
names = [c["name"] for c in d["containers"]]
for c in d["containers"]:
    if c["name"] == 'we"ird\\name' and c["restart_count"] != 0:
        print("FAIL: invalid restart_count should default to 0", file=sys.stderr); sys.exit(1)
if 'we"ird\\name' not in names:
    print("FAIL: name with quote and backslash not preserved: %r" % names, file=sys.stderr); sys.exit(1)
PY

# 3b. cgroup v2: memory used excludes the page cache, keeps shmem.
PAD=$(printf 'f%.0s' {1..52})
CG="${WORK}/cgroup"
mkdir -p "${CG}/system.slice/docker-b00000000001${PAD}.scope" "${CG}/docker/a00000000002${PAD}"
: > "${CG}/cgroup.controllers"
MiB=1048576
# Meilisearch-like: 1000 MiB charged, 950 MiB of it is file cache (mmap of the index).
printf '%s\n' $((1000 * MiB)) > "${CG}/system.slice/docker-b00000000001${PAD}.scope/memory.current"
printf 'anon %s\nfile %s\nactive_file %s\nshmem 0\n' $((40 * MiB)) $((950 * MiB)) $((900 * MiB)) \
  > "${CG}/system.slice/docker-b00000000001${PAD}.scope/memory.stat"
# Application filling its limit (cgroupfs layout): 470 MiB anon + 8 MiB shmem, little cache.
printf '%s\n' $((500 * MiB)) > "${CG}/docker/a00000000002${PAD}/memory.current"
printf 'anon %s\nfile %s\nshmem %s\n' $((470 * MiB)) $((28 * MiB)) $((8 * MiB)) \
  > "${CG}/docker/a00000000002${PAD}/memory.stat"
CGOUT="${WORK}/cg.json"
CGERR="${WORK}/cg.err"
CGROUP_ROOT="$CG" run_agent > "$CGOUT" 2> "$CGERR" || fail "agent --dry-run (cgroup) exited non-zero"
python3 -I - "$CGOUT" <<'PY' || exit 1
import json, sys
by = {c["name"]: c for c in json.load(open(sys.argv[1]))["containers"]}
def fail(m):
    print("FAIL: " + m, file=sys.stderr); sys.exit(1)
db = by["shop-example-db-1"]
# docker stats says 897MiB / 1GiB (88 %); the cache must not count.
if db["mem_used_mb"] != 50: fail("page cache counted as used: %r" % db["mem_used_mb"])
full = by["app-replicas.1.task-replicas-one"]
if full["mem_used_mb"] != 480 or full["mem_limit_mb"] != 512: fail("application memory lost: %r" % full["mem_used_mb"])
if 100 * full["mem_used_mb"] / full["mem_limit_mb"] < 90: fail("a full container must stay above the 90 % rule")
if by["shop-example-web-1"]["mem_used_mb"] != 128: fail("container without cgroup files must keep docker stats")
PY
grep -Eq '^WARN: no cgroup memory files for 5 running container\(s\)' "$CGERR" \
  || fail "missing cgroup fallback warning: $(cat "$CGERR")"

# 4. Non-HTTPS URL is refused unless UP_ALLOW_HTTP=1.
HTTP_ERR="${WORK}/http.err"
set +e
UP_CONTAINERS_URL="http://example.test/api/servers/containers" \
  UP_SERVER_TOKEN="tok" \
  UP_DOCKER_BIN="$FAKE" UP_PROC_MEMINFO="${WORK}/meminfo" \
  bash "$AGENT" >/dev/null 2>"$HTTP_ERR"
HTTP_RC=$?
set -e
[[ "$HTTP_RC" -ne 0 ]] || fail "agent accepted a non-HTTPS URL"
grep -q "https://" "$HTTP_ERR" || fail "HTTP refusal should mention https:// (stderr: $(cat "$HTTP_ERR"))"

# 5. Bearer token must not appear on curl's argv. Fake curl records arguments.
BIN="${WORK}/bin"
mkdir -p "$BIN"
cat > "${BIN}/curl" <<EOF
#!/usr/bin/env bash
printf '%s\\n' "\$@" > "${WORK}/curl-args.txt"
printf '200'
EOF
chmod +x "${BIN}/curl"

SEND_TOKEN="tok-9f3c2e1b-secret"
PATH="${BIN}:${PATH}" \
  UP_CONTAINERS_URL="https://example.test/api/servers/containers" \
  UP_SERVER_TOKEN="$SEND_TOKEN" \
  UP_DOCKER_BIN="$FAKE" UP_PROC_MEMINFO="${WORK}/meminfo" \
  bash "$AGENT" >/dev/null || fail "agent send (fake curl) exited non-zero"

[[ -s "${WORK}/curl-args.txt" ]] || fail "fake curl was not invoked"
if grep -F -q -- "$SEND_TOKEN" "${WORK}/curl-args.txt"; then
  fail "token appeared in curl argv: $(cat "${WORK}/curl-args.txt")"
fi
if ! grep -q '^@' "${WORK}/curl-args.txt" && ! grep -q '^-H@' "${WORK}/curl-args.txt"; then
  fail "expected curl -H @file, got: $(cat "${WORK}/curl-args.txt")"
fi

echo "OK: containers agent contract verified"

# 6. Metrics agent (up-server-agent.sh): multi-mount disk, send retry loop.
# The agent reads /proc/stat, so this section only runs on Linux.
METRICS_AGENT="${ROOT}/infra/server-agent/up-server-agent.sh"
if [[ ! -r /proc/stat ]]; then
  echo "SKIP: metrics agent cases need /proc/stat (Linux only)"
  exit 0
fi

MBIN="${WORK}/mbin"
mkdir -p "$MBIN"
# Fake df: "<pcent> <used> <size>" per mount, from the table below.
cat > "${MBIN}/df" <<'EOF'
#!/usr/bin/env bash
mount="${!#}"
echo "Use% Used 1G-blocks"
case "$mount" in
  /)    echo " 40%  40G 100G" ;;
  /var) echo " 85%  17G  20G" ;;
  *)    exit 1 ;;
esac
EOF
cat > "${MBIN}/free" <<'EOF'
#!/usr/bin/env bash
echo "              total        used        free"
echo "Mem:           8000        2000        6000"
EOF
printf '#!/usr/bin/env bash\nexit 0\n' > "${MBIN}/sleep"
# Fake curl: logs argv per call, answers with the next code from codes.txt.
cat > "${MBIN}/curl" <<EOF
#!/usr/bin/env bash
printf '%s\\n' "\$@" >> "${WORK}/m-curl-args.txt"
code=\$(head -n 1 "${WORK}/m-codes.txt")
sed '1d' "${WORK}/m-codes.txt" > "${WORK}/m-codes.next" && mv "${WORK}/m-codes.next" "${WORK}/m-codes.txt"
printf '%s' "\$code"
EOF
chmod +x "${MBIN}/df" "${MBIN}/free" "${MBIN}/sleep" "${MBIN}/curl"

M_TOKEN="tok-metrics-secret-77"
metrics_send() { # args: codes... ; sets M_RC, M_OUT, M_ERR
  : > "${WORK}/m-curl-args.txt"
  printf '%s\n' "$@" > "${WORK}/m-codes.txt"
  set +e
  PATH="${MBIN}:${PATH}" UP_METRICS_URL="https://up.example.com/api/servers/metrics" \
    UP_SERVER_TOKEN="$M_TOKEN" UP_DISK_MOUNTS="/ /var" \
    bash "$METRICS_AGENT" >"${WORK}/m.out" 2>"${WORK}/m.err"
  M_RC=$?
  set -e
  M_OUT="$(cat "${WORK}/m.out")"
  M_ERR="$(cat "${WORK}/m.err")"
}

# 6a. Fullest mount wins (dry-run names it, payload carries its figures).
DRY="$(PATH="${MBIN}:${PATH}" UP_DISK_MOUNTS="/ /var" bash "$METRICS_AGENT" --dry-run)" \
  || fail "metrics agent --dry-run exited non-zero"
grep -Fq 'worst mount: /var' <<<"$DRY" || fail "dry-run should name /var: $DRY"
grep -Fq '"disk_percent":85.00' <<<"$DRY" || fail "payload should carry /var percent: $DRY"
# Legacy single-mount variable still works.
DRY1="$(PATH="${MBIN}:${PATH}" UP_DISK_MOUNT="/" bash "$METRICS_AGENT" --dry-run)" \
  || fail "metrics agent --dry-run (UP_DISK_MOUNT) exited non-zero"
grep -Fq 'worst mount: /' <<<"$DRY1" || fail "UP_DISK_MOUNT fallback broken: $DRY1"

# 6b. 503 then 200: replayed once, succeeds.
metrics_send 503 200
[[ "$M_RC" -eq 0 ]] || fail "503 then 200 should exit 0, got ${M_RC}: ${M_ERR}"
grep -Fq 'attempt 2' <<<"$M_OUT" || fail "expected success on attempt 2: ${M_OUT}"
grep -Fq 'disk=/var' <<<"$M_OUT" || fail "OK message should name the mount: ${M_OUT}"
[[ "$(grep -c '^-X$' "${WORK}/m-curl-args.txt")" == "2" ]] || fail "expected 2 curl calls"

# 6c. 401: no replay, exit 2 with the code in the message.
metrics_send 401 200
[[ "$M_RC" -eq 2 ]] || fail "401 should exit 2, got ${M_RC}"
grep -Fq 'HTTP 401' <<<"$M_ERR" || fail "error should carry HTTP 401: ${M_ERR}"
[[ "$(grep -c '^-X$' "${WORK}/m-curl-args.txt")" == "1" ]] || fail "401 must not be replayed"

# 6d. Persistent 503: three attempts, then exit 2.
metrics_send 503 503 503 200
[[ "$M_RC" -eq 2 ]] || fail "persistent 503 should exit 2, got ${M_RC}"
grep -Fq 'HTTP 503' <<<"$M_ERR" || fail "error should carry HTTP 503: ${M_ERR}"
[[ "$(grep -c '^-X$' "${WORK}/m-curl-args.txt")" == "3" ]] || fail "expected exactly 3 attempts"

# 6e. Token never on curl's argv; header comes from a file.
if grep -F -q -- "$M_TOKEN" "${WORK}/m-curl-args.txt"; then
  fail "token appeared in metrics curl argv"
fi
grep -q '^@' "${WORK}/m-curl-args.txt" || fail "expected curl -H @file for the metrics agent"

echo "OK: metrics agent disk and send behaviour verified"

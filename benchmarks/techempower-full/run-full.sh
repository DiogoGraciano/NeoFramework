#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BENCH_ROOT="$ROOT_DIR/benchmarks"
FULL_DIR="$BENCH_ROOT/techempower-full"
RESULTS_DIR="$FULL_DIR/results"
mkdir -p "$RESULTS_DIR"

THREADS="${WRK_THREADS:-4}"
DURATION="${WRK_DURATION:-5s}"
WARMUP="${WRK_WARMUP:-2s}"
CONCURRENCIES=(${WRK_CONCURRENCIES:-64 256})

ALL_TARGETS=(
  "laravel-rust"
  "laravel-go"
  "webman"
  "hyperf"
  "neoframework-workerman"
  "neoframework-swoole"
  "neoframework-frankenphp"
  "neoframework-neoorm"
  "slim-frankenphp"
  "symfony-frankenphp"
  "laravel-frankenphp"
  "codeigniter-frankenphp"
  "codeigniter-fpm"
)

TESTS=(
  "json|/json"
  "plaintext|/plaintext"
  "db|/db"
  "queries|/queries?queries=20"
  "fortunes|/fortunes"
  "updates|/updates?queries=20"
  "cached|/cached-queries?count=20"
)

MODE="all"
FILTER=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --build-only) MODE="build"; shift ;;
    --run-only) MODE="run"; shift ;;
    --only) FILTER="$2"; shift 2 ;;
    *) echo "Unknown arg: $1" >&2; exit 1 ;;
  esac
done

start_postgres() {
  docker rm -f bench-tfb-postgres >/dev/null 2>&1 || true
  echo "==> Starting PostgreSQL 17 (TechEmpower schema)..."
  docker run -d --name bench-tfb-postgres \
    --network host \
    -e POSTGRES_USER=benchmarkdbuser \
    -e POSTGRES_PASSWORD=benchmarkdbpass \
    -e POSTGRES_DB=hello_world \
    -v "$FULL_DIR/postgres/init.sql:/docker-entrypoint-initdb.d/init.sql:ro" \
    postgres:17 \
    -c max_connections=400 \
    -c shared_buffers=256MB \
    -c synchronous_commit=off \
    -c log_statement=none >/dev/null

  for _ in $(seq 1 60); do
    if docker exec bench-tfb-postgres pg_isready -U benchmarkdbuser -d hello_world >/dev/null 2>&1; then
      # Ensure init.sql finished seeding 10000 world rows
      local cnt
      cnt="$(docker exec bench-tfb-postgres psql -U benchmarkdbuser -d hello_world -tAc 'SELECT count(*) FROM world;' 2>/dev/null || echo 0)"
      if [[ "$cnt" == "10000" ]]; then
        echo "PostgreSQL 17 ready (world=10000, fortune=12)."
        return 0
      fi
    fi
    sleep 0.5
  done
  echo "ERROR: PostgreSQL failed to initialize." >&2
  docker logs bench-tfb-postgres | tail -n 30 >&2
  return 1
}

stop_postgres() {
  docker rm -f bench-tfb-postgres >/dev/null 2>&1 || true
}

build_target() {
  local name="$1"
  echo "==> Building full-$name..."
  case "$name" in
    neoframework-workerman)
      docker build -q -t full-neoframework-workerman:latest -f "$FULL_DIR/neoframework-workerman/Dockerfile" "$ROOT_DIR"
      ;;
    neoframework-frankenphp)
      docker build -q -t full-neoframework-frankenphp:latest -f "$FULL_DIR/neoframework/Dockerfile.frankenphp" "$ROOT_DIR"
      ;;
    neoframework-swoole)
      docker build -q -t full-neoframework-swoole:latest -f "$FULL_DIR/neoframework/Dockerfile.swoole" "$ROOT_DIR"
      ;;
    neoframework-neoorm)
      docker build -q -t full-neoframework-neoorm:latest -f "$FULL_DIR/neoframework-neoorm/Dockerfile.frankenphp" "$ROOT_DIR"
      ;;
    webman)
      docker build -q -t full-webman:latest -f "$FULL_DIR/webman/Dockerfile" "$BENCH_ROOT"
      ;;
    hyperf)
      docker build -q -t full-hyperf:latest -f "$FULL_DIR/hyperf/Dockerfile" "$BENCH_ROOT"
      ;;
    laravel-go)
      docker build -q -t full-laravel-go:latest -f "$FULL_DIR/laravel-go/Dockerfile" "$BENCH_ROOT"
      ;;
    laravel-rust)
      docker build -q -t full-laravel-rust:latest -f "$FULL_DIR/laravel-rust/Dockerfile" "$BENCH_ROOT"
      ;;
    slim-frankenphp)
      docker build -q -t full-slim-frankenphp:latest -f "$FULL_DIR/slim/Dockerfile" "$BENCH_ROOT"
      ;;
    symfony-frankenphp)
      docker build -q -t full-symfony-frankenphp:latest -f "$FULL_DIR/symfony/Dockerfile" "$BENCH_ROOT"
      ;;
    laravel-frankenphp)
      docker build -q -t full-laravel-frankenphp:latest -f "$FULL_DIR/laravel/Dockerfile" "$BENCH_ROOT"
      ;;
    codeigniter-frankenphp)
      docker build -q -t full-codeigniter-frankenphp:latest -f "$FULL_DIR/codeigniter/Dockerfile.frankenphp" "$BENCH_ROOT"
      ;;
    codeigniter-fpm)
      docker build -q -t full-codeigniter-fpm:latest -f "$FULL_DIR/codeigniter/Dockerfile.fpm" "$BENCH_ROOT"
      ;;
    *)
      echo "Unknown target: $name" >&2; exit 1 ;;
  esac
}

validate_all_endpoints() {
  local name="$1"
  local body ct

  # 1. plaintext
  body="$(curl -fsS http://127.0.0.1:8080/plaintext)"
  [[ "$body" == "Hello, World!" ]] || { echo "FAIL $name /plaintext: '$body'" >&2; return 1; }

  # 2. db
  body="$(curl -fsS http://127.0.0.1:8080/db)"
  echo "$body" | grep -Eq '^\{"id":[0-9]+,"randomNumber":[0-9]+\}$' || { echo "FAIL $name /db: '$body'" >&2; return 1; }

  # 3. queries=20
  body="$(curl -fsS 'http://127.0.0.1:8080/queries?queries=20')"
  local qlen
  qlen="$(python3 -c 'import json,sys; d=json.loads(sys.stdin.read()); assert isinstance(d,list) and len(d)==20 and "randomNumber" in d[0]; print(len(d))' <<< "$body")"
  [[ "$qlen" == "20" ]] || { echo "FAIL $name /queries" >&2; return 1; }

  # 4. fortunes
  body="$(curl -fsS http://127.0.0.1:8080/fortunes)"
  echo "$body" | grep -q 'Additional fortune added at request time.' || { echo "FAIL $name /fortunes missing additional" >&2; return 1; }
  echo "$body" | grep -q '&lt;script&gt;alert(&quot;This should not be displayed' || { echo "FAIL $name /fortunes XSS not escaped!" >&2; return 1; }
  echo "$body" | grep -q 'フレームワークのベンチマーク' || { echo "FAIL $name /fortunes UTF-8 broken!" >&2; return 1; }

  # 5. updates=20
  body="$(curl -fsS 'http://127.0.0.1:8080/updates?queries=20')"
  qlen="$(python3 -c 'import json,sys; d=json.loads(sys.stdin.read()); assert isinstance(d,list) and len(d)==20 and "randomNumber" in d[0]; print(len(d))' <<< "$body")"
  [[ "$qlen" == "20" ]] || { echo "FAIL $name /updates" >&2; return 1; }

  # 6. cached-queries=20
  body="$(curl -fsS 'http://127.0.0.1:8080/cached-queries?count=20')"
  qlen="$(python3 -c 'import json,sys; d=json.loads(sys.stdin.read()); assert isinstance(d,list) and len(d)==20 and "randomNumber" in d[0]; print(len(d))' <<< "$body")"
  [[ "$qlen" == "20" ]] || { echo "FAIL $name /cached-queries" >&2; return 1; }

  echo "Validation OK for $name (all 6 endpoints verified: plaintext, db, queries=20, fortunes+XSS+UTF8, updates=20, cached=20)."
}

run_target() {
  local name="$1"
  local container="full-run-$name"
  local out_file="$RESULTS_DIR/$name.txt"

  docker rm -f "$container" >/dev/null 2>&1 || true

  echo ""
  echo "============================================================"
  echo "BENCHMARKING (FULL TFB R23): $name"
  echo "============================================================"

  docker run -d --name "$container" \
    --network host \
    --ulimit nofile=65535:65535 \
    --tmpfs /tmp:rw,size=512m \
    "full-$name:latest" >/dev/null

  local ready=0
  for _ in $(seq 1 50); do
    if curl -fsS --max-time 2 http://127.0.0.1:8080/plaintext >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 0.5
  done

  if [[ "$ready" -ne 1 ]]; then
    echo "ERROR: $name failed to become ready" >&2
    docker logs "$container" 2>&1 | tail -n 40 >&2 || true
    docker rm -f "$container" >/dev/null 2>&1 || true
    return 1
  fi

  validate_all_endpoints "$name"

  : > "$out_file"
  sleep 1
  python3 "$FULL_DIR/sample-stats.py" "$container" --once | tee -a "$out_file"

  for entry in "${TESTS[@]}"; do
    local tname="${entry%%|*}"
    local tpath="${entry#*|}"
    echo "--- [$name] Test: $tname ($tpath) ---"
    docker run --rm --network host --ulimit nofile=65535:65535 bench-wrk:latest -t"$THREADS" -c64 -d"$WARMUP" "http://127.0.0.1:8080$tpath" >/dev/null

    for c in "${CONCURRENCIES[@]}"; do
      local stats_tmp
      stats_tmp="$(mktemp)"
      python3 "$FULL_DIR/sample-stats.py" "$container" --test "$tname" --concurrency "$c" > "$stats_tmp" 2>/dev/null &
      local stats_pid=$!

      {
        echo "=== TEST $tname CONCURRENCY $c ==="
        docker run --rm --network host --ulimit nofile=65535:65535 bench-wrk:latest -t"$THREADS" -c"$c" -d"$DURATION" --latency "http://127.0.0.1:8080$tpath"
      } | tee -a "$out_file" | grep -E "^===|Requests/sec:|Latency|Socket errors:|Non-2xx"

      kill -TERM "$stats_pid" 2>/dev/null || true
      wait "$stats_pid" 2>/dev/null || true
      cat "$stats_tmp" | tee -a "$out_file"
      rm -f "$stats_tmp"
    done
    sleep 1
  done

  docker rm -f "$container" >/dev/null 2>&1 || true
  sleep 2
}

if [[ "$MODE" == "all" || "$MODE" == "build" ]]; then
  if [[ -n "$FILTER" ]]; then
    if [[ "$FILTER" == neoframework-* && "$FILTER" != "neoframework-frankenphp" ]]; then
      build_target neoframework-frankenphp
    fi
    build_target "$FILTER"
  else
    build_target neoframework-frankenphp
    for t in "${ALL_TARGETS[@]}"; do
      [[ "$t" == "neoframework-frankenphp" ]] && continue
      build_target "$t"
    done
  fi
fi

if [[ "$MODE" == "all" || "$MODE" == "run" ]]; then
  trap stop_postgres EXIT
  start_postgres
  if [[ -n "$FILTER" ]]; then
    IFS=',' read -ra FILTER_LIST <<< "$FILTER"
    for t in "${FILTER_LIST[@]}"; do
      run_target "$t"
    done
  else
    for t in "${ALL_TARGETS[@]}"; do
      run_target "$t"
    done
  fi
  python3 "$FULL_DIR/parse-results.py"
fi

echo ""
echo "FULL TFB R23 DONE! Results in $RESULTS_DIR"

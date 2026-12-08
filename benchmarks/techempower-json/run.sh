#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BENCH_DIR="$ROOT_DIR/benchmarks/techempower-json"
RESULTS_DIR="$BENCH_DIR/results"
mkdir -p "$RESULTS_DIR"

THREADS="${WRK_THREADS:-4}"
DURATION="${WRK_DURATION:-10s}"
WARMUP="${WRK_WARMUP:-3s}"
CONCURRENCIES=(${WRK_CONCURRENCIES:-16 64 256 512})

ALL_TARGETS=(
  "php-raw-frankenphp"
  "webman"
  "slim-frankenphp"
  "neoframework-swoole"
  "neoframework-frankenphp-stateless"
  "neoframework-frankenphp"
  "neoframework-roadrunner"
  "symfony-frankenphp"
  "laravel-frankenphp"
  "slim-fpm"
  "neoframework-fpm"
  "symfony-fpm"
  "laravel-fpm"
)

MODE="all"
FILTER=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --build-only) MODE="build"; shift ;;
    --run-only) MODE="run"; shift ;;
    --only) FILTER="$2"; shift 2 ;;
    *) echo "Unknown argument: $1" >&2; exit 1 ;;
  esac
done

build_target() {
  local name="$1"
  echo "==> Building bench-$name..."
  case "$name" in
    wrk)
      docker build -q -t bench-wrk:latest "$BENCH_DIR/wrk"
      ;;
    php-raw-frankenphp)
      docker build -q -t bench-php-raw-frankenphp:latest -f "$BENCH_DIR/php-raw-frankenphp/Dockerfile" "$BENCH_DIR"
      ;;
    webman)
      docker build -q -t bench-webman:latest -f "$BENCH_DIR/webman/Dockerfile" "$BENCH_DIR"
      ;;
    slim-frankenphp)
      docker build -q -t bench-slim-frankenphp:latest -f "$BENCH_DIR/slim/Dockerfile.frankenphp" "$BENCH_DIR"
      ;;
    slim-fpm)
      docker build -q -t bench-slim-fpm:latest -f "$BENCH_DIR/slim/Dockerfile.fpm" "$BENCH_DIR"
      ;;
    symfony-frankenphp)
      docker build -q -t bench-symfony-frankenphp:latest -f "$BENCH_DIR/symfony/Dockerfile.frankenphp" "$BENCH_DIR"
      ;;
    symfony-fpm)
      docker build -q -t bench-symfony-fpm:latest -f "$BENCH_DIR/symfony/Dockerfile.fpm" "$BENCH_DIR"
      ;;
    laravel-frankenphp)
      docker build -q -t bench-laravel-frankenphp:latest -f "$BENCH_DIR/laravel/Dockerfile.frankenphp" "$BENCH_DIR"
      ;;
    laravel-fpm)
      docker build -q -t bench-laravel-fpm:latest -f "$BENCH_DIR/laravel/Dockerfile.fpm" "$BENCH_DIR"
      ;;
    neoframework-frankenphp)
      docker build -q -t bench-neoframework-frankenphp:latest -f "$BENCH_DIR/neoframework/Dockerfile.frankenphp" "$ROOT_DIR"
      ;;
    neoframework-frankenphp-stateless)
      docker build -q -t bench-neoframework-frankenphp-stateless:latest -f "$BENCH_DIR/neoframework/Dockerfile.frankenphp-stateless" "$ROOT_DIR"
      ;;
    neoframework-fpm)
      docker build -q -t bench-neoframework-fpm:latest -f "$BENCH_DIR/neoframework/Dockerfile.fpm" "$ROOT_DIR"
      ;;
    neoframework-roadrunner)
      docker build -q -t bench-neoframework-roadrunner:latest -f "$BENCH_DIR/neoframework/Dockerfile.roadrunner" "$ROOT_DIR"
      ;;
    neoframework-swoole)
      docker build -q -t bench-neoframework-swoole:latest -f "$BENCH_DIR/neoframework/Dockerfile.swoole" "$ROOT_DIR"
      ;;
    *)
      echo "Unknown target: $name" >&2
      exit 1
      ;;
  esac
}

run_target() {
  local name="$1"
  local container="bench-run-$name"
  local out_file="$RESULTS_DIR/$name.txt"
  local json_file="$RESULTS_DIR/$name.json"

  docker rm -f "$container" >/dev/null 2>&1 || true

  echo ""
  echo "============================================================"
  echo "BENCHMARKING: $name"
  echo "============================================================"

  docker run -d --name "$container" --network host --ulimit nofile=65535:65535 --tmpfs /tmp:rw,size=512m "bench-$name:latest" >/dev/null

  # Wait for readiness (max 25s)
  local ready=0
  for _ in $(seq 1 50); do
    if curl -fsS --max-time 2 http://127.0.0.1:8080/json >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 0.5
  done

  if [[ "$ready" -ne 1 ]]; then
    echo "ERROR: $name failed to become ready on :8080/json" >&2
    docker logs "$container" 2>&1 | tail -n 30 >&2 || true
    docker rm -f "$container" >/dev/null 2>&1 || true
    return 1
  fi

  # Verify TechEmpower Round 23 JSON spec compliance
  local headers_file="$RESULTS_DIR/$name.headers.txt"
  local body
  body="$(curl -sS -D "$headers_file" http://127.0.0.1:8080/json)"
  local status_line
  status_line="$(head -n 1 "$headers_file" | tr -d '\r')"
  local content_type
  content_type="$(grep -i '^content-type:' "$headers_file" | head -n 1 | tr -d '\r')"

  echo "Validation: $status_line | $content_type | Body: $body"
  if [[ "$body" != '{"message":"Hello, World!"}' ]]; then
    echo "ERROR: Body mismatch for $name: got '$body'" >&2
    docker rm -f "$container" >/dev/null 2>&1 || true
    return 1
  fi
  if ! echo "$content_type" | grep -qi 'application/json'; then
    echo "ERROR: Missing application/json Content-Type for $name" >&2
    docker rm -f "$container" >/dev/null 2>&1 || true
    return 1
  fi

  # Warmup
  echo "Warmup (-t$THREADS -c64 -d$WARMUP)..."
  docker run --rm --network host --ulimit nofile=65535:65535 bench-wrk:latest -t"$THREADS" -c64 -d"$WARMUP" http://127.0.0.1:8080/json >/dev/null

  : > "$out_file"
  {
    echo "# Target: $name"
    echo "# Status: $status_line"
    echo "# Content-Type: $content_type"
    echo "# Body: $body"
    echo "# Headers:"
    cat "$headers_file"
    echo "---"
  } >> "$out_file"

  for c in "${CONCURRENCIES[@]}"; do
    echo "Running wrk -t$THREADS -c$c -d$DURATION --latency http://127.0.0.1:8080/json"
    {
      echo "=== CONCURRENCY $c ==="
      docker run --rm --network host --ulimit nofile=65535:65535 bench-wrk:latest -t"$THREADS" -c"$c" -d"$DURATION" --latency http://127.0.0.1:8080/json
    } | tee -a "$out_file"
    sleep 1
  done

  docker rm -f "$container" >/dev/null 2>&1 || true
  sleep 2
}

if [[ "$MODE" == "all" || "$MODE" == "build" ]]; then
  build_target wrk
  if [[ -n "$FILTER" ]]; then
    if [[ "$FILTER" == neoframework-* && "$FILTER" != "neoframework-frankenphp" ]]; then
      build_target neoframework-frankenphp
    fi
    build_target "$FILTER"
  else
    # Build neoframework-frankenphp first since other neoframework images COPY --from it
    build_target neoframework-frankenphp
    for t in "${ALL_TARGETS[@]}"; do
      [[ "$t" == "neoframework-frankenphp" ]] && continue
      build_target "$t"
    done
  fi
fi

if [[ "$MODE" == "all" || "$MODE" == "run" ]]; then
  if [[ -n "$FILTER" ]]; then
    run_target "$FILTER"
  else
    for t in "${ALL_TARGETS[@]}"; do
      run_target "$t"
    done
  fi
fi

echo ""
echo "Done! Results stored in $RESULTS_DIR"

#!/usr/bin/env python3
"""
Parse TechEmpower Round 23 wrk + cgroup v2 resource outputs into summary-full.json.
"""
import json
import re
from pathlib import Path

RESULTS_DIR = Path(__file__).resolve().parent / "results"
OUT_FILE = RESULTS_DIR / "summary-full.json"

TARGETS = [
    "laravel-rust",
    "laravel-go",
    "webman",
    "neoframework-workerman",
    "neoframework-swoole",
    "hyperf",
    "neoframework-frankenphp",
    "neoframework-neoorm",
    "slim-frankenphp",
    "symfony-frankenphp",
    "laravel-frankenphp",
    "codeigniter-frankenphp",
    "codeigniter-fpm",
]

TEST_RE = re.compile(r"^=== TEST (\S+) CONCURRENCY (\d+) ===$")
IDLE_RE = re.compile(
    r"^=== IDLE_STATS mem_idle_mib=([\d.]+) mem_anon_mib=([\d.]+) ===$"
)
RES_RE = re.compile(
    r"^=== RESOURCE (\S+) CONCURRENCY (\d+) "
    r"cpu_avg=([\d.]+) cpu_peak=([\d.]+) "
    r"mem_avg_mib=([\d.]+) mem_peak_mib=([\d.]+) samples=(\d+) ===$"
)
RPS_RE = re.compile(r"Requests/sec:\s+([\d.]+)")
LAT_AVG_RE = re.compile(r"^\s*Latency\s+([\d.]+)(us|ms|s)\b")
LAT_P99_RE = re.compile(r"^\s*99%\s+([\d.]+)(us|ms|s)\b")
NON2XX_RE = re.compile(r"Non-2xx or 3xx responses:\s+(\d+)")
SOCK_ERR_RE = re.compile(r"Socket errors:\s+(.+)")


def to_ms(value: float, unit: str) -> float:
    if unit == "us":
        return round(value / 1000.0, 3)
    if unit == "s":
        return round(value * 1000.0, 3)
    return round(value, 3)


def parse_file(path: Path) -> dict:
    text = path.read_text(encoding="utf-8", errors="replace")
    idle_mem_mib = None
    idle_anon_mib = None
    tests: dict[str, dict] = {}
    cur_test = None
    cur_conc = None

    for line in text.splitlines():
        line_s = line.strip()
        m = IDLE_RE.match(line_s)
        if m:
            idle_mem_mib = round(float(m.group(1)), 2)
            idle_anon_mib = round(float(m.group(2)), 2)
            continue

        m = TEST_RE.match(line_s)
        if m:
            cur_test = m.group(1)
            cur_conc = m.group(2)
            tests.setdefault(cur_test, {})[cur_conc] = {
                "rps": 0.0,
                "latency_avg_ms": None,
                "latency_p99_ms": None,
                "errors": 0,
            }
            continue

        m = RES_RE.match(line_s)
        if m:
            tname, conc = m.group(1), m.group(2)
            entry = tests.setdefault(tname, {}).setdefault(conc, {})
            entry["cpu_avg_pct"] = round(float(m.group(3)), 1)
            entry["cpu_peak_pct"] = round(float(m.group(4)), 1)
            entry["mem_avg_mib"] = round(float(m.group(5)), 2)
            entry["mem_peak_mib"] = round(float(m.group(6)), 2)
            continue

        if cur_test and cur_conc:
            entry = tests[cur_test][cur_conc]
            m = RPS_RE.search(line)
            if m:
                entry["rps"] = round(float(m.group(1)), 2)
            m = LAT_AVG_RE.match(line)
            if m:
                entry["latency_avg_ms"] = to_ms(float(m.group(1)), m.group(2))
            m = LAT_P99_RE.match(line)
            if m:
                entry["latency_p99_ms"] = to_ms(float(m.group(1)), m.group(2))
            m = NON2XX_RE.search(line)
            if m:
                entry["errors"] = entry.get("errors", 0) + int(m.group(1))
            m = SOCK_ERR_RE.search(line)
            if m:
                entry["socket_errors"] = m.group(1).strip()

    # Best concurrency per test (highest RPS) + aggregated CPU/RAM metrics
    best: dict[str, dict] = {}
    all_cpu_avg: list[float] = []
    all_cpu_peak: list[float] = []
    all_mem_avg: list[float] = []
    all_mem_peak: list[float] = []

    for tname, concs in tests.items():
        best_conc = max(concs.items(), key=lambda kv: kv[1].get("rps", 0.0))
        conc_key, data = best_conc
        best[tname] = {
            "concurrency": int(conc_key),
            **data,
        }
        if "cpu_avg_pct" in data:
            all_cpu_avg.append(data["cpu_avg_pct"])
            all_cpu_peak.append(data["cpu_peak_pct"])
            all_mem_avg.append(data["mem_avg_mib"])
            all_mem_peak.append(data["mem_peak_mib"])

    # Compute CPU-only tests (plaintext + json) vs DB tests CPU averages
    cpu_bound_cpu = [
        best[t]["cpu_avg_pct"]
        for t in ("plaintext", "json")
        if t in best and "cpu_avg_pct" in best[t]
    ]
    db_bound_cpu = [
        best[t]["cpu_avg_pct"]
        for t in ("db", "fortunes", "queries", "updates")
        if t in best and "cpu_avg_pct" in best[t]
    ]

    resources = {}
    if idle_mem_mib is not None:
        resources["mem_idle_mib"] = idle_mem_mib
        resources["mem_anon_idle_mib"] = idle_anon_mib
    if all_mem_avg:
        resources["mem_avg_mib"] = round(sum(all_mem_avg) / len(all_mem_avg), 2)
        resources["mem_peak_mib"] = round(max(all_mem_peak), 2)
    if all_cpu_avg:
        resources["cpu_avg_pct"] = round(sum(all_cpu_avg) / len(all_cpu_avg), 1)
        resources["cpu_peak_pct"] = round(max(all_cpu_peak), 1)
    if cpu_bound_cpu:
        resources["cpu_http_avg_pct"] = round(sum(cpu_bound_cpu) / len(cpu_bound_cpu), 1)
    if db_bound_cpu:
        resources["cpu_db_avg_pct"] = round(sum(db_bound_cpu) / len(db_bound_cpu), 1)

    return {
        "best": best,
        "resources": resources,
        "raw": tests,
    }


def main() -> None:
    existing = {}
    if OUT_FILE.is_file():
        try:
            existing = json.loads(OUT_FILE.read_text(encoding="utf-8"))
        except Exception:
            existing = {}

    summary: dict[str, dict] = {}
    for target in TARGETS:
        txt = RESULTS_DIR / f"{target}.txt"
        if txt.is_file() and txt.stat().st_size > 0:
            summary[target] = parse_file(txt)
        elif target in existing:
            summary[target] = existing[target]

    OUT_FILE.write_text(json.dumps(summary, indent=2) + "\n", encoding="utf-8")
    print(f"Wrote {OUT_FILE} ({len(summary)} targets).")


if __name__ == "__main__":
    main()

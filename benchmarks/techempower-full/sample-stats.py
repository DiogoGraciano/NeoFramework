#!/usr/bin/env python3
"""
Low-overhead cgroup v2 CPU & Memory sampler for Docker benchmark containers.
Uses Linux cgroup2fs directly (<0.1% overhead, 250ms resolution) and computes
working-set memory (memory.current - inactive_file) matching `docker stats`.
"""
import argparse
import os
import signal
import subprocess
import sys
import time
from pathlib import Path


def resolve_cgroup_dir(container: str) -> Path:
    cid = subprocess.check_output(
        ["docker", "inspect", "--format", "{{.Id}}", container],
        text=True,
    ).strip()
    candidates = [
        Path(f"/sys/fs/cgroup/system.slice/docker-{cid}.scope"),
        Path(f"/sys/fs/cgroup/docker/{cid}"),
    ]
    for path in candidates:
        if (path / "cpu.stat").is_file() and (path / "memory.current").is_file():
            return path
    raise FileNotFoundError(f"Could not locate cgroup v2 directory for {container} ({cid})")


def read_cpu_usage_usec(cg: Path) -> int:
    for line in (cg / "cpu.stat").read_text().splitlines():
        if line.startswith("usage_usec "):
            return int(line.split()[1])
    return 0


def read_memory_mib(cg: Path) -> tuple[float, float]:
    current = int((cg / "memory.current").read_text().strip())
    inactive_file = 0
    anon = 0
    stat_file = cg / "memory.stat"
    if stat_file.is_file():
        for line in stat_file.read_text().splitlines():
            parts = line.split()
            if len(parts) == 2:
                if parts[0] == "inactive_file":
                    inactive_file = int(parts[1])
                elif parts[0] == "anon":
                    anon = int(parts[1])
    working_set = max(0, current - inactive_file)
    return working_set / (1024.0 * 1024.0), anon / (1024.0 * 1024.0)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("container")
    parser.add_argument("--once", action="store_true")
    parser.add_argument("--test", default="")
    parser.add_argument("--concurrency", default="")
    parser.add_argument("--interval", type=float, default=0.25)
    args = parser.parse_args()

    cg = resolve_cgroup_dir(args.container)

    if args.once:
        ws_mib, anon_mib = read_memory_mib(cg)
        print(
            f"=== IDLE_STATS mem_idle_mib={ws_mib:.2f} mem_anon_mib={anon_mib:.2f} ===",
            flush=True,
        )
        return 0

    stop = False

    def handle_stop(_signum, _frame):
        nonlocal stop
        stop = True

    signal.signal(signal.SIGTERM, handle_stop)
    signal.signal(signal.SIGINT, handle_stop)

    t0 = time.monotonic()
    u0 = read_cpu_usage_usec(cg)
    prev_t, prev_u = t0, u0

    cpu_peaks: list[float] = []
    mem_samples: list[float] = []

    ws0, _ = read_memory_mib(cg)
    mem_samples.append(ws0)

    while not stop:
        time.sleep(args.interval)
        now_t = time.monotonic()
        now_u = read_cpu_usage_usec(cg)
        dt = now_t - prev_t
        if dt > 0.05:
            du = max(0, now_u - prev_u)
            cpu_peaks.append((du / (dt * 1_000_000.0)) * 100.0)
        ws, _ = read_memory_mib(cg)
        mem_samples.append(ws)
        prev_t, prev_u = now_t, now_u

    t1 = time.monotonic()
    u1 = read_cpu_usage_usec(cg)
    total_dt = max(t1 - t0, 1e-6)
    cpu_avg = (max(0, u1 - u0) / (total_dt * 1_000_000.0)) * 100.0
    cpu_peak = max(cpu_peaks) if cpu_peaks else cpu_avg
    mem_avg = sum(mem_samples) / len(mem_samples)
    mem_peak = max(mem_samples)

    print(
        f"=== RESOURCE {args.test} CONCURRENCY {args.concurrency} "
        f"cpu_avg={cpu_avg:.2f} cpu_peak={cpu_peak:.2f} "
        f"mem_avg_mib={mem_avg:.2f} mem_peak_mib={mem_peak:.2f} "
        f"samples={len(mem_samples)} ===",
        flush=True,
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())

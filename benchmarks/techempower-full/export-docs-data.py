#!/usr/bin/env python3
"""
Export TechEmpower Round 23 summary-full.json into docs/.vitepress/data/benchmarks.json
with framework display metadata and supplementary runtime / coroutine datasets.
"""
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SUMMARY = Path(__file__).resolve().parent / "results" / "summary-full.json"
OUT = ROOT / "docs" / ".vitepress" / "data" / "benchmarks.json"

META = {
    "laravel-rust": {
        "name": "Laravel Rust",
        "shortName": "Laravel Rust",
        "runtime": "Tokio + Axum · mimalloc · PostgreSQL pool",
        "language": "Rust 1.99",
        "category": "compiled",
        "persistent": True,
        "isNeo": False,
        "color": "#f97316",
    },
    "laravel-go": {
        "name": "Laravel Go",
        "shortName": "Laravel Go",
        "runtime": "net/http · pgx v5 pool",
        "language": "Go 1.27",
        "category": "compiled",
        "persistent": True,
        "isNeo": False,
        "color": "#00add8",
    },
    "webman": {
        "name": "Webman 2",
        "shortName": "Webman 2",
        "runtime": "Workerman + libevent · PDO",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": True,
        "isNeo": False,
        "color": "#8b5cf6",
    },
    "neoframework-workerman": {
        "name": "NeoFramework (Workerman)",
        "shortName": "Neo · Workerman",
        "runtime": "WorkermanWorker + libevent · PSR-7/15 · PDO",
        "language": "PHP 8.4",
        "category": "neo",
        "persistent": True,
        "isNeo": True,
        "color": "#38bdf8",
    },
    "neoframework-swoole": {
        "name": "NeoFramework (Swoole)",
        "shortName": "Neo · Swoole",
        "runtime": "SwooleWorker (SWOOLE_BASE) · PSR-7/15 · PDO",
        "language": "PHP 8.4",
        "category": "neo",
        "persistent": True,
        "isNeo": True,
        "color": "#0ea5e9",
    },
    "hyperf": {
        "name": "Hyperf 3.2",
        "shortName": "Hyperf 3.2",
        "runtime": "Swoole Coroutines · DI + AOP · Pool",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": True,
        "isNeo": False,
        "color": "#a855f7",
    },
    "neoframework-frankenphp": {
        "name": "NeoFramework (FrankenPHP)",
        "shortName": "Neo · FrankenPHP",
        "runtime": "FrankenPhpWorker · PSR-7/15 · PDO",
        "language": "PHP 8.4",
        "category": "neo",
        "persistent": True,
        "isNeo": True,
        "color": "#0284c7",
    },
    "neoframework-neoorm": {
        "name": "NeoFramework + NeoORM 2",
        "shortName": "Neo · NeoORM 2",
        "runtime": "FrankenPhpWorker · NeoORM 2 tipada",
        "language": "PHP 8.4",
        "category": "neo",
        "persistent": True,
        "isNeo": True,
        "color": "#06b6d4",
    },
    "slim-frankenphp": {
        "name": "Slim 4",
        "shortName": "Slim 4",
        "runtime": "FrankenPHP Worker · PDO",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": True,
        "isNeo": False,
        "color": "#10b981",
    },
    "symfony-frankenphp": {
        "name": "Symfony 7.4",
        "shortName": "Symfony 7.4",
        "runtime": "FrankenPHP Worker · PDO",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": True,
        "isNeo": False,
        "color": "#64748b",
    },
    "laravel-frankenphp": {
        "name": "Laravel 13 (PHP)",
        "shortName": "Laravel 13 PHP",
        "runtime": "Octane FrankenPHP · Eloquent",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": True,
        "isNeo": False,
        "color": "#ef4444",
    },
    "codeigniter-frankenphp": {
        "name": "CodeIgniter 4 (FrankenPHP)",
        "shortName": "CI4 · FrankenPHP",
        "runtime": "FrankenPHP clássico · PDO + APCu",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": False,
        "isNeo": False,
        "color": "#d97706",
    },
    "codeigniter-fpm": {
        "name": "CodeIgniter 4 (FPM)",
        "shortName": "CI4 · FPM",
        "runtime": "Nginx + PHP-FPM · PDO + APCu",
        "language": "PHP 8.4",
        "category": "php",
        "persistent": False,
        "isNeo": False,
        "color": "#b45309",
    },
}


def main() -> None:
    raw = json.loads(SUMMARY.read_text(encoding="utf-8"))
    entries = []
    for key, meta in META.items():
        if key not in raw:
            continue
        item = raw[key]
        entries.append(
            {
                "id": key,
                **meta,
                "tests": item.get("best", {}),
                "resources": item.get("resources", {}),
            }
        )

    payload = {
        "environment": {
            "cpu": "AMD Ryzen 7 5700X3D (8 cores / 16 threads)",
            "threads": 16,
            "ram": "31 GiB",
            "php": "PHP 8.4.28 (OPcache + JIT tracing)",
            "go": "Go 1.27 (go.laravel.com v0.3.0)",
            "rust": "Rust 1.99 (laravel-rust v0.3.0 · mimalloc)",
            "postgres": "PostgreSQL 17",
            "wrk": "wrk 4.2.0 (-t4 -c64/-c256 -d5s --latency)",
            "metricsSource": "Linux cgroup v2 (cpu.stat + memory.current - inactive_file, 250ms)",
        },
        "entries": entries,
        "coroutineIo": {
            "workload": "5 ms I/O simulado (concorrência c256, 16 workers Swoole 6.3.1, c_stack_size=512 KiB)",
            "syncRps": 3114.2,
            "coroutineRps": 45442.6,
            "speedup": 14.6,
            "isolationCheck": "100/100 requisições concorrentes intercaladas com 0 vazamentos de sessão ou RequestScope",
        },
    }

    OUT.parent.mkdir(parents=True, exist_ok=True)
    OUT.write_text(json.dumps(payload, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"Exported {OUT} ({len(entries)} entries).")


if __name__ == "__main__":
    main()

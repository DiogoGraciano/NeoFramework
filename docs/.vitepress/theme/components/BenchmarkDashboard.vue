<script setup lang="ts">
import { computed, ref } from 'vue'
import benchData from '../../data/benchmarks.json'

type TestKey = 'plaintext' | 'json' | 'cached' | 'db' | 'fortunes' | 'queries' | 'updates'
type MetricKey = 'rps' | 'p99' | 'mem_peak' | 'cpu_avg' | 'rps_per_mib' | 'rps_per_vcpu'
type ScopeKey = 'all' | 'php_vs_compiled' | 'php' | 'persistent'
type ResourceChartMode = 'memory' | 'cpu'
type SortKey = TestKey | 'mem_idle' | 'mem_peak' | 'cpu_avg' | 'cpu_peak'

interface TestResult {
  concurrency?: number
  rps: number
  latency_avg_ms: number | null
  latency_p99_ms: number | null
  errors?: number
  cpu_avg_pct?: number
  cpu_peak_pct?: number
  mem_avg_mib?: number
  mem_peak_mib?: number
}

interface Resources {
  mem_idle_mib?: number
  mem_anon_idle_mib?: number
  mem_avg_mib?: number
  mem_peak_mib?: number
  cpu_avg_pct?: number
  cpu_peak_pct?: number
  cpu_http_avg_pct?: number
  cpu_db_avg_pct?: number
}

interface Entry {
  id: string
  name: string
  shortName: string
  runtime: string
  language: string
  category: 'neo' | 'php' | 'compiled'
  persistent: boolean
  isNeo: boolean
  color: string
  tests: Record<TestKey, TestResult>
  resources: Resources
}

const entries = benchData.entries as Entry[]
const env = benchData.environment
const coroutineIo = benchData.coroutineIo

const tests: { key: TestKey; label: string; desc: string }[] = [
  { key: 'plaintext', label: 'Plaintext', desc: 'HTTP puro ("Hello, World!")' },
  { key: 'json', label: 'JSON', desc: 'Serialização JSON' },
  { key: 'cached', label: 'Cached (20)', desc: '20 itens do cache em memória' },
  { key: 'db', label: 'DB (1)', desc: '1 SELECT aleatório no PostgreSQL 17' },
  { key: 'fortunes', label: 'Fortunes', desc: 'SELECT + sort + escape XSS/UTF-8 + HTML' },
  { key: 'queries', label: 'Queries (20)', desc: '20 SELECTs sequenciais no PostgreSQL 17' },
  { key: 'updates', label: 'Updates (20)', desc: '20 SELECTs + 20 UPDATEs em transação' },
]

const metrics: { key: MetricKey; label: string; lowerIsBetter: boolean; unit: string }[] = [
  { key: 'rps', label: 'Throughput (req/s)', lowerIsBetter: false, unit: 'req/s' },
  { key: 'p99', label: 'Latência p99 (ms)', lowerIsBetter: true, unit: 'ms' },
  { key: 'mem_peak', label: 'Memória Pico (MiB)', lowerIsBetter: true, unit: 'MiB' },
  { key: 'cpu_avg', label: 'CPU Médio (%)', lowerIsBetter: true, unit: '%' },
  { key: 'rps_per_mib', label: 'req/s por MiB', lowerIsBetter: false, unit: 'req/s·MiB' },
  { key: 'rps_per_vcpu', label: 'req/s por vCPU', lowerIsBetter: false, unit: 'req/s·vCPU' },
]

const scopes: { key: ScopeKey; label: string }[] = [
  { key: 'all', label: 'Todos' },
  { key: 'php_vs_compiled', label: 'Top PHP vs Go / Rust' },
  { key: 'php', label: 'Apenas PHP' },
  { key: 'persistent', label: 'Runtimes Persistentes' },
]

const activeTest = ref<TestKey>('plaintext')
const activeMetric = ref<MetricKey>('rps')
const activeScope = ref<ScopeKey>('all')
const resourceMode = ref<ResourceChartMode>('memory')
const hoveredId = ref<string | null>(null)
const sortKey = ref<SortKey>('plaintext')
const sortDir = ref<'desc' | 'asc'>('desc')

const byId = computed(() => {
  const map: Record<string, Entry> = {}
  for (const e of entries) map[e.id] = e
  return map
})

const activeMetricMeta = computed(() => metrics.find((m) => m.key === activeMetric.value)!)
const activeTestMeta = computed(() => tests.find((t) => t.key === activeTest.value)!)

const filteredEntries = computed(() => {
  if (activeScope.value === 'php') return entries.filter((e) => e.category !== 'compiled')
  if (activeScope.value === 'persistent') return entries.filter((e) => e.persistent)
  if (activeScope.value === 'php_vs_compiled') {
    const keep = new Set([
      'laravel-rust',
      'laravel-go',
      'webman',
      'neoframework-workerman',
      'neoframework-swoole',
      'hyperf',
      'neoframework-frankenphp',
      'laravel-frankenphp',
    ])
    return entries.filter((e) => keep.has(e.id))
  }
  return entries
})

function metricValue(entry: Entry, testKey: TestKey, metric: MetricKey): number {
  const t = entry.tests[testKey]
  if (!t) return 0
  switch (metric) {
    case 'rps':
      return t.rps ?? 0
    case 'p99':
      return t.latency_p99_ms ?? 0
    case 'mem_peak':
      return t.mem_peak_mib ?? entry.resources.mem_peak_mib ?? 0
    case 'cpu_avg':
      return t.cpu_avg_pct ?? entry.resources.cpu_avg_pct ?? 0
    case 'rps_per_mib': {
      const mem = t.mem_peak_mib ?? entry.resources.mem_peak_mib ?? 0
      return mem > 0 ? t.rps / mem : 0
    }
    case 'rps_per_vcpu': {
      const cpu = t.cpu_avg_pct ?? entry.resources.cpu_avg_pct ?? 0
      return cpu > 0 ? t.rps / (cpu / 100) : 0
    }
  }
}

const rankedRows = computed(() => {
  const lower = activeMetricMeta.value.lowerIsBetter
  const rows = filteredEntries.value
    .map((entry) => ({
      entry,
      value: metricValue(entry, activeTest.value, activeMetric.value),
      test: entry.tests[activeTest.value],
    }))
    .filter((r) => r.value > 0)

  rows.sort((a, b) => (lower ? a.value - b.value : b.value - a.value))
  const maxVal = Math.max(...rows.map((r) => r.value), 1)
  const bestVal = rows[0]?.value ?? 1

  return rows.map((row, idx) => ({
    ...row,
    rank: idx + 1,
    barPct: Math.max(4, Math.min(100, (row.value / maxVal) * 100)),
    relPct: lower
      ? bestVal > 0
        ? (row.value / bestVal) * 100
        : 100
      : bestVal > 0
        ? (row.value / bestVal) * 100
        : 100,
  }))
})

// Scatter plot: X = Memory Peak (MiB), Y = Throughput (req/s) for activeTest
const scatterWidth = 560
const scatterHeight = 320
const pad = { top: 24, right: 28, bottom: 44, left: 66 }

const scatterPoints = computed(() => {
  const list = filteredEntries.value
    .map((e) => {
      const t = e.tests[activeTest.value]
      const mem = t?.mem_peak_mib ?? e.resources.mem_peak_mib ?? 0
      const rps = t?.rps ?? 0
      return { entry: e, mem, rps, test: t }
    })
    .filter((p) => p.mem > 0 && p.rps > 0)

  const maxMem = Math.max(...list.map((p) => p.mem), 100) * 1.12
  const maxRps = Math.max(...list.map((p) => p.rps), 1000) * 1.12
  const plotW = scatterWidth - pad.left - pad.right
  const plotH = scatterHeight - pad.top - pad.bottom

  const rawPoints = list.map((p) => ({
    ...p,
    cx: pad.left + (p.mem / maxMem) * plotW,
    cy: pad.top + plotH - (p.rps / maxRps) * plotH,
    labelDy: 4,
  }))

  // Simple collision avoidance for scatter point labels (sort top-to-bottom)
  const ordered = [...rawPoints].sort((a, b) => a.cy - b.cy)
  for (let i = 1; i < ordered.length; i++) {
    for (let j = 0; j < i; j++) {
      const a = ordered[j]
      const b = ordered[i]
      const dx = Math.abs(a.cx - b.cx)
      const dy = Math.abs((a.cy + a.labelDy) - (b.cy + b.labelDy))
      if (dx < 96 && dy < 13) {
        b.labelDy += 13 - dy
      }
    }
  }

  return {
    maxMem,
    maxRps,
    plotW,
    plotH,
    points: rawPoints,
  }
})

const inspectedEntry = computed(() => {
  if (hoveredId.value && byId.value[hoveredId.value]) {
    return byId.value[hoveredId.value]
  }
  return byId.value['neoframework-workerman'] ?? entries[0]
})

const resourceRows = computed(() => {
  const list = [...filteredEntries.value]
  if (resourceMode.value === 'memory') {
    list.sort((a, b) => (a.resources.mem_peak_mib ?? 99999) - (b.resources.mem_peak_mib ?? 99999))
    const maxPeak = Math.max(...list.map((e) => e.resources.mem_peak_mib ?? 0), 1)
    return list.map((entry) => ({
      entry,
      primary: entry.resources.mem_peak_mib ?? 0,
      secondary: entry.resources.mem_idle_mib ?? 0,
      primaryPct: Math.max(3, ((entry.resources.mem_peak_mib ?? 0) / maxPeak) * 100),
      secondaryPct: Math.max(2, ((entry.resources.mem_idle_mib ?? 0) / maxPeak) * 100),
    }))
  } else {
    list.sort((a, b) => (b.resources.cpu_avg_pct ?? 0) - (a.resources.cpu_avg_pct ?? 0))
    const maxCpu = Math.max(
      ...list.map((e) => Math.max(e.resources.cpu_http_avg_pct ?? 0, e.resources.cpu_db_avg_pct ?? 0, e.resources.cpu_avg_pct ?? 0)),
      100,
    )
    return list.map((entry) => ({
      entry,
      primary: entry.resources.cpu_http_avg_pct ?? entry.resources.cpu_avg_pct ?? 0,
      secondary: entry.resources.cpu_db_avg_pct ?? 0,
      primaryPct: Math.max(3, ((entry.resources.cpu_http_avg_pct ?? entry.resources.cpu_avg_pct ?? 0) / maxCpu) * 100),
      secondaryPct: Math.max(3, ((entry.resources.cpu_db_avg_pct ?? 0) / maxCpu) * 100),
    }))
  }
})

function toggleSort(key: SortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'desc' ? 'asc' : 'desc'
  } else {
    sortKey.value = key
    sortDir.value = key === 'mem_idle' || key === 'mem_peak' ? 'asc' : 'desc'
  }
}

function tableCellVal(e: Entry, key: SortKey): number {
  if (key === 'mem_idle') return e.resources.mem_idle_mib ?? 0
  if (key === 'mem_peak') return e.resources.mem_peak_mib ?? 0
  if (key === 'cpu_avg') return e.resources.cpu_avg_pct ?? 0
  if (key === 'cpu_peak') return e.resources.cpu_peak_pct ?? 0
  return e.tests[key]?.rps ?? 0
}

const sortedTableEntries = computed(() => {
  const list = [...entries]
  list.sort((a, b) => {
    const av = tableCellVal(a, sortKey.value)
    const bv = tableCellVal(b, sortKey.value)
    return sortDir.value === 'desc' ? bv - av : av - bv
  })
  return list
})

const bestPerColumn = computed(() => {
  const best: Record<string, number> = {}
  for (const t of tests) {
    best[t.key] = Math.max(...entries.map((e) => e.tests[t.key]?.rps ?? 0))
  }
  best.mem_idle = Math.min(...entries.map((e) => e.resources.mem_idle_mib ?? Infinity))
  best.mem_peak = Math.min(...entries.map((e) => e.resources.mem_peak_mib ?? Infinity))
  return best
})

// Dynamic KPIs
const kpi = computed(() => {
  const neoW = byId.value['neoframework-workerman']
  const webman = byId.value['webman']
  const hyperf = byId.value['hyperf']
  const lRust = byId.value['laravel-rust']
  const lGo = byId.value['laravel-go']
  const lPhp = byId.value['laravel-frankenphp']

  const neoPlain = neoW?.tests.plaintext?.rps ?? 0
  const webmanPlain = webman?.tests.plaintext?.rps ?? 1
  const hyperfPlain = hyperf?.tests.plaintext?.rps ?? 1
  const rustPlain = lRust?.tests.plaintext?.rps ?? 0
  const goPlain = lGo?.tests.plaintext?.rps ?? 0
  const phpLaravelPlain = lPhp?.tests.plaintext?.rps ?? 1

  return {
    neoPlain,
    neoJson: neoW?.tests.json?.rps ?? 0,
    neoPctWebman: ((neoPlain / webmanPlain) * 100).toFixed(1),
    neoVsHyperf: (neoPlain / hyperfPlain).toFixed(2),
    neoVsLaravelPhp: (neoPlain / phpLaravelPlain).toFixed(1),
    rustPlain,
    goPlain,
    neoPctGo: goPlain > 0 ? ((neoPlain / goPlain) * 100).toFixed(0) : '—',
    neoPctRust: rustPlain > 0 ? ((neoPlain / rustPlain) * 100).toFixed(0) : '—',
    neoMemPeak: neoW?.resources.mem_peak_mib ?? 0,
    rustMemPeak: lRust?.resources.mem_peak_mib ?? 0,
    goMemPeak: lGo?.resources.mem_peak_mib ?? 0,
    laravelPhpMemPeak: lPhp?.resources.mem_peak_mib ?? 0,
  }
})

function fmtInt(n: number | null | undefined): string {
  if (n == null || Number.isNaN(n)) return '—'
  return Math.round(n).toLocaleString('pt-BR')
}

function fmtCompact(n: number): string {
  if (n >= 1_000_000) return `${(n / 1_000_000).toFixed(2).replace('.', ',')}M`
  if (n >= 10_000) return `${(n / 1_000).toFixed(1).replace('.', ',')}k`
  return Math.round(n).toLocaleString('pt-BR')
}

function fmtMetric(val: number, metric: MetricKey): string {
  if (metric === 'rps' || metric === 'rps_per_mib' || metric === 'rps_per_vcpu') {
    return `${fmtInt(val)}`
  }
  if (metric === 'p99') return `${val.toFixed(2).replace('.', ',')} ms`
  if (metric === 'mem_peak') return `${val.toFixed(1).replace('.', ',')} MiB`
  if (metric === 'cpu_avg') return `${val.toFixed(0)}%`
  return String(val)
}

function langClass(lang: string): string {
  if (lang.startsWith('Rust')) return 'pill-rust'
  if (lang.startsWith('Go')) return 'pill-go'
  return 'pill-php'
}
</script>

<template>
  <div class="bench-root">
    <!-- KPI Cards -->
    <div class="kpi-grid">
      <div class="kpi-card kpi-highlight">
        <div class="kpi-label">NeoFramework · Workerman</div>
        <div class="kpi-value">{{ fmtCompact(kpi.neoPlain) }} <span class="kpi-unit">req/s</span></div>
        <div class="kpi-sub">
          <strong>{{ kpi.neoPctWebman }}%</strong> do Webman 2 · <strong>{{ kpi.neoVsHyperf }}×</strong> Hyperf 3.2 · <strong>{{ kpi.neoVsLaravelPhp }}×</strong> Laravel 13 PHP
        </div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">PHP vs Compilados (Plaintext)</div>
        <div class="kpi-value">
          <span class="kpi-rust">{{ fmtCompact(kpi.rustPlain) }}</span>
          <span class="kpi-sep">/</span>
          <span class="kpi-go">{{ fmtCompact(kpi.goPlain) }}</span>
        </div>
        <div class="kpi-sub">
          Laravel Rust / Laravel Go · NeoFramework atinge <strong>{{ kpi.neoPctGo }}%</strong> do Go e <strong>{{ kpi.neoPctRust }}%</strong> do Rust
        </div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">Memória Pico sob Carga</div>
        <div class="kpi-value">{{ kpi.neoMemPeak.toFixed(0) }} <span class="kpi-unit">MiB</span></div>
        <div class="kpi-sub">
          Neo Workerman (16 workers) · Rust: <strong>{{ kpi.rustMemPeak.toFixed(0) }} MiB</strong> · Go: <strong>{{ kpi.goMemPeak.toFixed(0) }} MiB</strong> · Laravel PHP: <strong>{{ kpi.laravelPhpMemPeak.toFixed(0) }} MiB</strong>
        </div>
      </div>

      <div class="kpi-card">
        <div class="kpi-label">Swoole Coroutines (5 ms I/O)</div>
        <div class="kpi-value">{{ fmtCompact(coroutineIo.coroutineRps) }} <span class="kpi-unit">req/s</span></div>
        <div class="kpi-sub">
          <strong>{{ coroutineIo.speedup }}×</strong> sobre o modo síncrono ({{ fmtCompact(coroutineIo.syncRps) }} req/s) · 0 vazamentos de escopo/sessão
        </div>
      </div>
    </div>

    <!-- Interactive Bar Ranking -->
    <section class="panel">
      <div class="panel-header">
        <div>
          <h3 class="panel-title">Comparativo Interativo — {{ activeTestMeta.label }}</h3>
          <p class="panel-desc">{{ activeTestMeta.desc }} · {{ activeMetricMeta.label }} ({{ activeMetricMeta.lowerIsBetter ? 'menor é melhor' : 'maior é melhor' }})</p>
        </div>
        <div class="scope-pills">
          <button
            v-for="s in scopes"
            :key="s.key"
            type="button"
            class="chip"
            :class="{ active: activeScope === s.key }"
            @click="activeScope = s.key"
          >
            {{ s.label }}
          </button>
        </div>
      </div>

      <div class="controls-row">
        <div class="tab-group" role="tablist" aria-label="Selecionar teste TechEmpower">
          <button
            v-for="t in tests"
            :key="t.key"
            type="button"
            role="tab"
            :aria-selected="activeTest === t.key"
            class="tab-btn"
            :class="{ active: activeTest === t.key }"
            @click="activeTest = t.key"
          >
            {{ t.label }}
          </button>
        </div>

        <div class="metric-group" role="tablist" aria-label="Selecionar métrica">
          <button
            v-for="m in metrics"
            :key="m.key"
            type="button"
            class="metric-btn"
            :class="{ active: activeMetric === m.key }"
            @click="activeMetric = m.key"
          >
            {{ m.label }}
          </button>
        </div>
      </div>

      <div class="bars-list">
        <div
          v-for="row in rankedRows"
          :key="row.entry.id"
          class="bar-row"
          :class="{ 'is-neo': row.entry.isNeo }"
          @mouseenter="hoveredId = row.entry.id"
        >
          <div class="bar-meta">
            <span class="bar-rank">#{{ row.rank }}</span>
            <div class="bar-identity">
              <div class="bar-name-line">
                <span class="bar-name">{{ row.entry.name }}</span>
                <span class="lang-pill" :class="langClass(row.entry.language)">{{ row.entry.language }}</span>
              </div>
              <div class="bar-runtime">{{ row.entry.runtime }}</div>
            </div>
          </div>

          <div class="bar-track-wrap">
            <div class="bar-track">
              <div
                class="bar-fill"
                :style="{
                  width: `${row.barPct}%`,
                  background: row.entry.isNeo
                    ? 'linear-gradient(90deg, #0ea5e9 0%, #4fd1ff 100%)'
                    : row.entry.color,
                }"
              />
            </div>
            <div class="bar-subtelemetry">
              <span v-if="row.test?.latency_p99_ms != null">p99: <strong>{{ row.test.latency_p99_ms.toFixed(2) }} ms</strong></span>
              <span v-if="row.test?.mem_peak_mib != null">RAM: <strong>{{ row.test.mem_peak_mib.toFixed(1) }} MiB</strong></span>
              <span v-if="row.test?.cpu_avg_pct != null">CPU: <strong>{{ row.test.cpu_avg_pct.toFixed(0) }}%</strong> ({{ (row.test.cpu_avg_pct / env.threads).toFixed(0) }}% host)</span>
            </div>
          </div>

          <div class="bar-val-col">
            <div class="bar-val">{{ fmtMetric(row.value, activeMetric) }}</div>
            <div class="bar-rel">
              <template v-if="row.rank === 1">Líder</template>
              <template v-else-if="activeMetricMeta.lowerIsBetter">{{ (row.relPct / 100).toFixed(2) }}× do líder</template>
              <template v-else>{{ row.relPct.toFixed(1) }}% do líder</template>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- Visual Analytics Grid: Scatter + Resource Profile -->
    <div class="analytics-grid">
      <!-- Scatter Quadrant: Throughput vs Memory -->
      <section class="panel">
        <div class="panel-header compact">
          <div>
            <h3 class="panel-title">Eficiência: Throughput × Memória Pico</h3>
            <p class="panel-desc">Teste <strong>{{ activeTestMeta.label }}</strong> · Topo-esquerda = mais rápido usando menos RAM</p>
          </div>
        </div>

        <div class="scatter-wrap">
          <svg
            :viewBox="`0 0 ${scatterWidth} ${scatterHeight}`"
            class="scatter-svg"
            role="img"
            aria-label="Gráfico de dispersão Throughput versus Memória Pico em MiB"
          >
            <!-- Quadrant highlight (top-left = sweet spot) -->
            <rect
              :x="pad.left"
              :y="pad.top"
              :width="scatterPoints.plotW * 0.45"
              :height="scatterPoints.plotH * 0.5"
              class="quadrant-sweet"
              rx="6"
            />
            <text
              :x="pad.left + 10"
              :y="pad.top + 18"
              class="quadrant-label"
            >
              Alta performance · Baixa RAM
            </text>

            <!-- Horizontal gridlines -->
            <g v-for="i in 4" :key="`h-${i}`">
              <line
                :x1="pad.left"
                :x2="scatterWidth - pad.right"
                :y1="pad.top + (scatterPoints.plotH * i) / 4"
                :y2="pad.top + (scatterPoints.plotH * i) / 4"
                class="grid-line"
              />
              <text
                :x="pad.left - 8"
                :y="pad.top + (scatterPoints.plotH * (4 - i)) / 4 + 4"
                text-anchor="end"
                class="axis-tick"
              >
                {{ fmtCompact((scatterPoints.maxRps * i) / 4) }}
              </text>
            </g>

            <!-- Vertical gridlines -->
            <g v-for="i in 4" :key="`v-${i}`">
              <line
                :x1="pad.left + (scatterPoints.plotW * i) / 4"
                :x2="pad.left + (scatterPoints.plotW * i) / 4"
                :y1="pad.top"
                :y2="pad.top + scatterPoints.plotH"
                class="grid-line"
              />
              <text
                :x="pad.left + (scatterPoints.plotW * i) / 4"
                :y="scatterHeight - 20"
                text-anchor="middle"
                class="axis-tick"
              >
                {{ Math.round((scatterPoints.maxMem * i) / 4) }} MiB
              </text>
            </g>

            <!-- Axes -->
            <line
              :x1="pad.left"
              :x2="scatterWidth - pad.right"
              :y1="pad.top + scatterPoints.plotH"
              :y2="pad.top + scatterPoints.plotH"
              class="axis-line"
            />
            <line
              :x1="pad.left"
              :x2="pad.left"
              :y1="pad.top"
              :y2="pad.top + scatterPoints.plotH"
              class="axis-line"
            />

            <text
              :x="pad.left + scatterPoints.plotW / 2"
              :y="scatterHeight - 4"
              text-anchor="middle"
              class="axis-title"
            >
              Memória Pico sob Carga (MiB) — menor é mais leve →
            </text>

            <!-- Points -->
            <g
              v-for="pt in scatterPoints.points"
              :key="pt.entry.id"
              class="scatter-point"
              @mouseenter="hoveredId = pt.entry.id"
              @click="hoveredId = pt.entry.id"
            >
              <circle
                v-if="pt.entry.isNeo || hoveredId === pt.entry.id"
                :cx="pt.cx"
                :cy="pt.cy"
                :r="hoveredId === pt.entry.id ? 13 : 10"
                :fill="pt.entry.color"
                fill-opacity="0.22"
              />
              <circle
                :cx="pt.cx"
                :cy="pt.cy"
                :r="pt.entry.isNeo ? 6.5 : 5.5"
                :fill="pt.entry.color"
                stroke="var(--vp-c-bg-elv)"
                stroke-width="2"
              />
              <text
                :x="pt.cx + (pt.cx > scatterWidth - 130 ? -9 : 9)"
                :y="pt.cy + pt.labelDy"
                :text-anchor="pt.cx > scatterWidth - 130 ? 'end' : 'start'"
                class="point-label"
                :class="{ 'point-label-neo': pt.entry.isNeo || hoveredId === pt.entry.id }"
              >
                {{ pt.entry.shortName }}
              </text>
            </g>
          </svg>
        </div>

        <!-- Live Telemetry Inspector -->
        <div v-if="inspectedEntry" class="inspector-box">
          <div class="inspector-head">
            <span class="dot" :style="{ background: inspectedEntry.color }" />
            <strong>{{ inspectedEntry.name }}</strong>
            <span class="lang-pill" :class="langClass(inspectedEntry.language)">{{ inspectedEntry.language }}</span>
          </div>
          <div class="inspector-stats">
            <div>
              <span>{{ activeTestMeta.label }}</span>
              <strong>{{ fmtInt(inspectedEntry.tests[activeTest]?.rps) }} req/s</strong>
            </div>
            <div>
              <span>p99</span>
              <strong>{{ inspectedEntry.tests[activeTest]?.latency_p99_ms?.toFixed(2) ?? '—' }} ms</strong>
            </div>
            <div>
              <span>RAM Idle / Pico</span>
              <strong>{{ inspectedEntry.resources.mem_idle_mib?.toFixed(0) ?? '—' }} / {{ inspectedEntry.resources.mem_peak_mib?.toFixed(0) ?? '—' }} MiB</strong>
            </div>
            <div>
              <span>CPU Médio / Pico</span>
              <strong>{{ inspectedEntry.resources.cpu_avg_pct?.toFixed(0) ?? '—' }}% / {{ inspectedEntry.resources.cpu_peak_pct?.toFixed(0) ?? '—' }}%</strong>
            </div>
          </div>
        </div>
      </section>

      <!-- Resource Profile: Memory & CPU Dual Bars -->
      <section class="panel">
        <div class="panel-header compact">
          <div>
            <h3 class="panel-title">Consumo de CPU &amp; Memória</h3>
            <p class="panel-desc">Medido via Linux cgroup v2 (100% = 1 vCPU · host 16 threads = 1600%)</p>
          </div>
          <div class="scope-pills">
            <button
              type="button"
              class="chip"
              :class="{ active: resourceMode === 'memory' }"
              @click="resourceMode = 'memory'"
            >
              Memória (MiB)
            </button>
            <button
              type="button"
              class="chip"
              :class="{ active: resourceMode === 'cpu' }"
              @click="resourceMode = 'cpu'"
            >
              CPU (%)
            </button>
          </div>
        </div>

        <div class="legend-row">
          <template v-if="resourceMode === 'memory'">
            <span class="legend-item"><i class="swatch swatch-idle" /> RAM Idle (após warmup)</span>
            <span class="legend-item"><i class="swatch swatch-peak" /> RAM Pico (sob carga wrk)</span>
          </template>
          <template v-else>
            <span class="legend-item"><i class="swatch swatch-http" /> CPU Médio HTTP (Plaintext/JSON)</span>
            <span class="legend-item"><i class="swatch swatch-db" /> CPU Médio Banco (PostgreSQL 17)</span>
          </template>
        </div>

        <div class="res-list">
          <div
            v-for="r in resourceRows"
            :key="r.entry.id"
            class="res-row"
            :class="{ 'is-neo': r.entry.isNeo }"
            @mouseenter="hoveredId = r.entry.id"
          >
            <div class="res-label">
              <span class="res-name">{{ r.entry.shortName }}</span>
              <span class="res-val">
                <template v-if="resourceMode === 'memory'">
                  {{ r.secondary.toFixed(0) }} → <strong>{{ r.primary.toFixed(0) }} MiB</strong>
                </template>
                <template v-else>
                  <strong>{{ r.primary.toFixed(0) }}%</strong> / {{ r.secondary.toFixed(0) }}%
                </template>
              </span>
            </div>

            <div v-if="resourceMode === 'memory'" class="dual-track">
              <div
                class="dual-peak"
                :style="{ width: `${r.primaryPct}%`, background: r.entry.isNeo ? '#38bdf8' : r.entry.color }"
              />
              <div class="dual-idle" :style="{ width: `${r.secondaryPct}%` }" />
            </div>
            <div v-else class="stacked-tracks">
              <div class="mini-track">
                <div
                  class="mini-fill"
                  :style="{ width: `${r.primaryPct}%`, background: r.entry.isNeo ? '#38bdf8' : r.entry.color }"
                />
              </div>
              <div class="mini-track">
                <div
                  class="mini-fill mini-fill-db"
                  :style="{ width: `${r.secondaryPct}%` }"
                />
              </div>
            </div>
          </div>
        </div>
      </section>
    </div>

    <!-- Full Sortable Matrix Table -->
    <section class="panel">
      <div class="panel-header compact">
        <div>
          <h3 class="panel-title">Matriz Completa — 7 Testes TechEmpower R23 + CPU &amp; Memória</h3>
          <p class="panel-desc">Clique no cabeçalho de qualquer coluna para ordenar</p>
        </div>
      </div>

      <div class="table-scroll">
        <table class="matrix-table">
          <thead>
            <tr>
              <th class="col-fw">Framework / Runtime</th>
              <th
                v-for="t in tests"
                :key="t.key"
                class="col-num sortable"
                :class="{ sorted: sortKey === t.key }"
                @click="toggleSort(t.key)"
              >
                {{ t.label }}
                <span v-if="sortKey === t.key" class="sort-arrow">{{ sortDir === 'desc' ? '↓' : '↑' }}</span>
              </th>
              <th class="col-num sortable" :class="{ sorted: sortKey === 'mem_idle' }" @click="toggleSort('mem_idle')">
                RAM Idle
                <span v-if="sortKey === 'mem_idle'" class="sort-arrow">{{ sortDir === 'desc' ? '↓' : '↑' }}</span>
              </th>
              <th class="col-num sortable" :class="{ sorted: sortKey === 'mem_peak' }" @click="toggleSort('mem_peak')">
                RAM Pico
                <span v-if="sortKey === 'mem_peak'" class="sort-arrow">{{ sortDir === 'desc' ? '↓' : '↑' }}</span>
              </th>
              <th class="col-num sortable" :class="{ sorted: sortKey === 'cpu_avg' }" @click="toggleSort('cpu_avg')">
                CPU Méd.
                <span v-if="sortKey === 'cpu_avg'" class="sort-arrow">{{ sortDir === 'desc' ? '↓' : '↑' }}</span>
              </th>
              <th class="col-num sortable" :class="{ sorted: sortKey === 'cpu_peak' }" @click="toggleSort('cpu_peak')">
                CPU Pico
                <span v-if="sortKey === 'cpu_peak'" class="sort-arrow">{{ sortDir === 'desc' ? '↓' : '↑' }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="e in sortedTableEntries"
              :key="e.id"
              :class="{ 'row-neo': e.isNeo }"
            >
              <td class="col-fw">
                <div class="td-fw-name">
                  <span class="dot" :style="{ background: e.color }" />
                  <strong>{{ e.name }}</strong>
                  <span class="lang-pill" :class="langClass(e.language)">{{ e.language }}</span>
                </div>
                <div class="td-fw-sub">{{ e.runtime }}</div>
              </td>
              <td
                v-for="t in tests"
                :key="t.key"
                class="col-num mono"
                :class="{ 'cell-best': (e.tests[t.key]?.rps ?? 0) === bestPerColumn[t.key] }"
              >
                {{ fmtInt(e.tests[t.key]?.rps) }}
              </td>
              <td
                class="col-num mono"
                :class="{ 'cell-best': (e.resources.mem_idle_mib ?? 0) === bestPerColumn.mem_idle }"
              >
                {{ e.resources.mem_idle_mib != null ? `${e.resources.mem_idle_mib.toFixed(1)} MiB` : '—' }}
              </td>
              <td
                class="col-num mono"
                :class="{ 'cell-best': (e.resources.mem_peak_mib ?? 0) === bestPerColumn.mem_peak }"
              >
                {{ e.resources.mem_peak_mib != null ? `${e.resources.mem_peak_mib.toFixed(1)} MiB` : '—' }}
              </td>
              <td class="col-num mono">
                {{ e.resources.cpu_avg_pct != null ? `${e.resources.cpu_avg_pct.toFixed(0)}%` : '—' }}
              </td>
              <td class="col-num mono">
                {{ e.resources.cpu_peak_pct != null ? `${e.resources.cpu_peak_pct.toFixed(0)}%` : '—' }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>

<style scoped>
.bench-root {
  display: flex;
  flex-direction: column;
  gap: 20px;
  margin: 20px 0 28px;
}

/* KPI Grid */
.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.kpi-card {
  background: var(--vp-c-bg-elv);
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.kpi-card.kpi-highlight {
  border-color: color-mix(in srgb, var(--vp-c-brand-1) 50%, var(--vp-c-divider));
  background: color-mix(in srgb, var(--vp-c-bg-elv) 88%, var(--vp-c-brand-soft));
}

.kpi-label {
  font-size: 0.76rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--vp-c-text-2);
}

.kpi-value {
  font-family: var(--vp-font-family-mono);
  font-size: 1.55rem;
  font-weight: 700;
  line-height: 1.15;
  color: var(--vp-c-text-1);
}

.kpi-unit {
  font-size: 0.82rem;
  font-weight: 500;
  color: var(--vp-c-text-2);
}

.kpi-rust { color: #f97316; }
.kpi-go { color: #00add8; }
.kpi-sep { color: var(--vp-c-text-2); margin: 0 3px; font-weight: 400; }

.kpi-sub {
  font-size: 0.78rem;
  line-height: 1.45;
  color: var(--vp-c-text-2);
}

/* Panels */
.panel {
  background: var(--vp-c-bg-elv);
  border: 1px solid var(--vp-c-divider);
  border-radius: 14px;
  padding: 18px 20px;
}

.panel-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  margin-bottom: 14px;
}

.panel-header.compact {
  margin-bottom: 12px;
}

.panel-title {
  margin: 0 !important;
  padding: 0 !important;
  border: 0 !important;
  font-size: 1.05rem;
  font-weight: 800;
  color: var(--vp-c-text-1);
}

.panel-desc {
  margin: 4px 0 0 !important;
  font-size: 0.82rem;
  color: var(--vp-c-text-2);
}

/* Controls */
.controls-row {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-bottom: 16px;
}

.tab-group,
.metric-group,
.scope-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.tab-btn,
.metric-btn,
.chip {
  font-family: var(--vp-font-family-base);
  font-size: 0.78rem;
  font-weight: 600;
  padding: 5px 11px;
  border-radius: 8px;
  border: 1px solid var(--vp-c-divider);
  background: var(--vp-c-bg-alt);
  color: var(--vp-c-text-2);
  cursor: pointer;
  transition: all 0.15s ease;
}

.tab-btn:hover,
.metric-btn:hover,
.chip:hover {
  color: var(--vp-c-text-1);
  border-color: var(--vp-c-brand-2);
}

.tab-btn.active {
  background: var(--vp-c-brand-2);
  border-color: var(--vp-c-brand-2);
  color: #fff;
}

.metric-btn.active,
.chip.active {
  background: color-mix(in srgb, var(--vp-c-brand-1) 18%, var(--vp-c-bg-alt));
  border-color: var(--vp-c-brand-1);
  color: var(--vp-c-text-1);
}

/* Horizontal Bars */
.bars-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.bar-row {
  display: grid;
  grid-template-columns: minmax(210px, 240px) 1fr 122px;
  align-items: center;
  gap: 14px;
  padding: 9px 12px;
  border-radius: 10px;
  border: 1px solid transparent;
  background: color-mix(in srgb, var(--vp-c-bg-alt) 55%, transparent);
  transition: border-color 0.15s ease, background 0.15s ease;
}

.bar-row:hover {
  border-color: var(--vp-c-divider);
}

.bar-row.is-neo {
  background: color-mix(in srgb, var(--vp-c-brand-1) 10%, var(--vp-c-bg-alt));
  border-color: color-mix(in srgb, var(--vp-c-brand-1) 36%, transparent);
}

.bar-meta {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.bar-rank {
  font-family: var(--vp-font-family-mono);
  font-size: 0.74rem;
  font-weight: 700;
  color: var(--vp-c-text-2);
  width: 24px;
  flex-shrink: 0;
}

.bar-identity {
  min-width: 0;
}

.bar-name-line {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.bar-name {
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--vp-c-text-1);
}

.bar-runtime {
  font-size: 0.71rem;
  color: var(--vp-c-text-2);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.lang-pill {
  font-family: var(--vp-font-family-mono);
  font-size: 0.65rem;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 999px;
  line-height: 1.4;
}

.pill-rust { background: rgba(249, 115, 22, 0.16); color: #f97316; }
.pill-go { background: rgba(0, 173, 216, 0.16); color: #00add8; }
.pill-php { background: rgba(139, 92, 246, 0.14); color: #8b5cf6; }

.bar-track-wrap {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.bar-track {
  height: 12px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--vp-c-divider) 55%, transparent);
  overflow: hidden;
}

.bar-fill {
  height: 100%;
  border-radius: 999px;
  transition: width 0.32s cubic-bezier(0.22, 1, 0.36, 1);
}

.bar-subtelemetry {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  font-size: 0.7rem;
  color: var(--vp-c-text-2);
  font-family: var(--vp-font-family-mono);
}

.bar-subtelemetry strong {
  color: var(--vp-c-text-1);
  font-weight: 600;
}

.bar-val-col {
  text-align: right;
  font-family: var(--vp-font-family-mono);
}

.bar-val {
  font-size: 0.92rem;
  font-weight: 700;
  color: var(--vp-c-text-1);
}

.bar-rel {
  font-size: 0.7rem;
  color: var(--vp-c-text-2);
}

/* Two-Column Visual Analytics */
.analytics-grid {
  display: grid;
  grid-template-columns: 1.15fr 1fr;
  gap: 16px;
}

.scatter-wrap {
  width: 100%;
  overflow: hidden;
}

.scatter-svg {
  width: 100%;
  height: auto;
  display: block;
}

.quadrant-sweet {
  fill: color-mix(in srgb, var(--vp-c-brand-1) 9%, transparent);
}

.quadrant-label {
  font-size: 10px;
  font-weight: 700;
  fill: var(--vp-c-brand-2);
}

.grid-line {
  stroke: var(--vp-c-divider);
  stroke-dasharray: 3 3;
  stroke-width: 1;
}

.axis-line {
  stroke: var(--vp-c-text-2);
  stroke-opacity: 0.4;
  stroke-width: 1.2;
}

.axis-tick {
  font-family: var(--vp-font-family-mono);
  font-size: 10px;
  fill: var(--vp-c-text-2);
}

.axis-title {
  font-size: 10.5px;
  font-weight: 600;
  fill: var(--vp-c-text-2);
}

.scatter-point {
  cursor: pointer;
}

.point-label {
  font-size: 10px;
  font-weight: 600;
  fill: var(--vp-c-text-2);
}

.point-label-neo {
  fill: var(--vp-c-text-1);
  font-weight: 800;
}

.inspector-box {
  margin-top: 10px;
  padding: 10px 12px;
  border-radius: 10px;
  background: var(--vp-c-bg-alt);
  border: 1px solid var(--vp-c-divider);
}

.inspector-head {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.84rem;
  margin-bottom: 8px;
}

.inspector-stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 8px;
  font-size: 0.72rem;
  color: var(--vp-c-text-2);
}

.inspector-stats div {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.inspector-stats strong {
  font-family: var(--vp-font-family-mono);
  font-size: 0.8rem;
  color: var(--vp-c-text-1);
}

.dot {
  width: 9px;
  height: 9px;
  border-radius: 999px;
  display: inline-block;
  flex-shrink: 0;
}

/* Resource dual bars */
.legend-row {
  display: flex;
  flex-wrap: wrap;
  gap: 14px;
  margin-bottom: 12px;
  font-size: 0.74rem;
  color: var(--vp-c-text-2);
}

.legend-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.swatch {
  width: 10px;
  height: 10px;
  border-radius: 3px;
  display: inline-block;
}

.swatch-idle { background: rgba(148, 163, 184, 0.75); }
.swatch-peak { background: #38bdf8; }
.swatch-http { background: #38bdf8; }
.swatch-db { background: #a855f7; }

.res-list {
  display: flex;
  flex-direction: column;
  gap: 9px;
}

.res-row {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 5px 8px;
  border-radius: 8px;
}

.res-row.is-neo {
  background: color-mix(in srgb, var(--vp-c-brand-1) 9%, transparent);
}

.res-label {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  font-size: 0.78rem;
}

.res-name {
  font-weight: 700;
  color: var(--vp-c-text-1);
}

.res-val {
  font-family: var(--vp-font-family-mono);
  font-size: 0.74rem;
  color: var(--vp-c-text-2);
}

.res-val strong {
  color: var(--vp-c-text-1);
}

.dual-track {
  position: relative;
  height: 10px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--vp-c-divider) 55%, transparent);
  overflow: hidden;
}

.dual-peak {
  position: absolute;
  inset: 0 auto 0 0;
  border-radius: 999px;
  opacity: 0.85;
  transition: width 0.3s ease;
}

.dual-idle {
  position: absolute;
  inset: 0 auto 0 0;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.35);
  border-right: 2px solid var(--vp-c-bg-elv);
  transition: width 0.3s ease;
}

.stacked-tracks {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.mini-track {
  height: 6px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--vp-c-divider) 50%, transparent);
  overflow: hidden;
}

.mini-fill {
  height: 100%;
  border-radius: 999px;
  transition: width 0.3s ease;
}

.mini-fill-db {
  background: #a855f7;
}

/* Matrix Table */
.table-scroll {
  overflow-x: auto;
  margin: 0 -4px;
}

.matrix-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.78rem;
  margin: 0 !important;
  display: table !important;
}

.matrix-table th,
.matrix-table td {
  padding: 9px 8px;
  border-bottom: 1px solid var(--vp-c-divider);
  white-space: nowrap;
}

.matrix-table th {
  text-align: left;
  font-size: 0.71rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: var(--vp-c-text-2);
  background: var(--vp-c-bg-alt);
}

.matrix-table th.col-num,
.matrix-table td.col-num {
  text-align: right;
}

.matrix-table th.sortable {
  cursor: pointer;
  user-select: none;
}

.matrix-table th.sortable:hover,
.matrix-table th.sorted {
  color: var(--vp-c-brand-2);
}

.sort-arrow {
  margin-left: 2px;
}

.matrix-table tr.row-neo {
  background: color-mix(in srgb, var(--vp-c-brand-1) 8%, transparent);
}

.td-fw-name {
  display: flex;
  align-items: center;
  gap: 6px;
}

.td-fw-sub {
  font-size: 0.69rem;
  color: var(--vp-c-text-2);
  margin-top: 2px;
  padding-left: 15px;
}

.mono {
  font-family: var(--vp-font-family-mono);
}

.cell-best {
  color: var(--vp-c-brand-2);
  font-weight: 700;
}

.dark .cell-best {
  color: var(--vp-c-brand-1);
}

@media (max-width: 1024px) {
  .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .analytics-grid { grid-template-columns: 1fr; }
}

@media (max-width: 720px) {
  .kpi-grid { grid-template-columns: 1fr; }
  .bar-row { grid-template-columns: 1fr; gap: 8px; }
  .bar-val-col { text-align: left; display: flex; align-items: baseline; gap: 8px; }
  .inspector-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>

{{--
    Kerangka bersama dashboard analitik (admin & petugas): judul, pemberitahuan DW, satu baris filter,
    navigasi bagian, dan helper JavaScript. View turunan mengisi:
      @section('intro')    paragraf penjelasan di bawah judul
      @section('toc')      tautan navigasi ke tiap bagian
      @section('sections') isi bagian-bagian dashboard
      @push('dashboard-script') yang mendefinisikan window.renderDashboard(data, D)
--}}
@extends('layouts.app')
@section('title', 'Dashboard Analitik')
@push('head')
    <script src="{{ asset('assets/vendor/gpt-vis.min.js') }}" defer></script>
    <script src="{{ asset('assets/chart-filters.js') }}?v={{ filemtime(public_path('assets/chart-filters.js')) }}" defer></script>
@endpush
@section('content')
@php
    $dwName = config('database.connections.dw.database');
    $coverage = $meta['coverage'] ?? null;
    $fmtDate = fn ($date) => \Carbon\Carbon::parse($date)->translatedFormat('d M Y');
    $isPublic = $isPublic ?? false;
@endphp
<div class="page-title">
    <div>
        @hasSection('eyebrow')<p class="eyebrow">@yield('eyebrow')</p>@endif
        <h1>@hasSection('heading')@yield('heading')@else Dashboard analitik @endif</h1>
        <p>@yield('intro') @unless ($isPublic) Data dibaca dari data warehouse <code>{{ $dwName }}</code> yang diperbarui oleh proses ETL.@endunless</p>
    </div>
    @if ($coverage && $coverage['total'] > 0 && ! $isPublic)
        <span class="count">{{ number_format($coverage['total'], 0, ',', '.') }} antrean · {{ $fmtDate($coverage['awal']) }} – {{ $fmtDate($coverage['akhir']) }}</span>
    @endif
</div>

@if ($isPublic && ($dwError || ! $coverage || $coverage['total'] === 0))
    <section class="panel analytics-notice">
        <h2>Dashboard belum tersedia</h2>
        <p>Data keramaian puskesmas sedang disiapkan. Silakan coba lagi nanti, atau lihat jadwal di halaman <a href="{{ route('home') }}#peta-surabaya">daftar puskesmas</a>.</p>
    </section>
@elseif ($dwError)
    <section class="panel analytics-notice">
        <h2>Data warehouse belum dapat dibaca</h2>
        <p>Pastikan database <code>{{ $dwName }}</code> ada di server MySQL yang sama, lalu jalankan ETL dari terminal proyek:</p>
        <pre><code>php artisan dw:etl --full</code></pre>
        <p class="analytics-muted">Detail teknis: {{ \Illuminate\Support\Str::limit($dwError, 240) }}</p>
    </section>
@elseif (! $coverage || $coverage['total'] === 0)
    <section class="panel analytics-notice">
        <h2>Data warehouse masih kosong</h2>
        <p>{{ $isOfficer ? 'Belum ada fakta antrean untuk puskesmas ini.' : 'Tabel sudah tersedia, tetapi belum ada fakta antrean.' }} Jalankan ETL untuk memuat data dari database aplikasi:</p>
        <pre><code>php artisan dw:etl --full</code></pre>
    </section>
@else
    <form class="panel analytics-filter" data-analytics-filter action="{{ url()->current() }}" method="get" aria-label="Filter dashboard">
        @hasSection('filters')
            @yield('filters')
        @else
        <label>Tahun<select name="tahun"><option value="">Semua tahun</option>@foreach ($meta['options']['tahun'] as $year)<option value="{{ $year }}" @selected((string) ($initialFilters['tahun'] ?? '') === (string) $year)>{{ $year }}</option>@endforeach</select></label>
        <label>Bulan<select name="bulan"><option value="">Semua bulan</option>@foreach ($meta['options']['bulan'] as $month)<option value="{{ $month['value'] }}" @selected((string) ($initialFilters['bulan'] ?? '') === (string) $month['value'])>{{ $month['label'] }}</option>@endforeach</select></label>
        @unless ($isOfficer)
            <label>Kecamatan<select name="kecamatan"><option value="">Semua kecamatan</option>@foreach ($meta['options']['kecamatan'] as $name)<option value="{{ $name }}" @selected(($initialFilters['kecamatan'] ?? '') === $name)>{{ $name }}</option>@endforeach</select></label>
        @endunless
        <label>Layanan<select name="layanan"><option value="">Semua layanan</option>@foreach ($meta['options']['layanan'] as $service)<option value="{{ $service['value'] }}" @selected((string) ($initialFilters['layanan'] ?? '') === (string) $service['value'])>{{ $service['label'] }}</option>@endforeach</select></label>
        @endif
        <div class="analytics-filter-actions">
            <button class="button primary" type="submit">Terapkan</button>
            <button class="button ghost" type="button" data-analytics-reset>Reset</button>
        </div>
        <p class="analytics-muted analytics-filter-note" data-analytics-status aria-live="polite"></p>
    </form>

    <nav class="dash-toc" aria-label="Bagian dashboard">@yield('toc')</nav>

    <div data-analytics-body>
        @yield('sections')
    </div>

    <script>
        // Helper bersama. Palet tervalidasi (dataviz validate_palette.js): 2 warna seri + ramp sekuensial 5 tingkat.
        window.Dashboard = (() => {
            const SERIES = ['#009690', '#d4661a'];
            const RAMP = ['#78c3bb', '#4fa9a2', '#2a8c86', '#146d6a', '#084c4e'];
            const theme = {
                id: 'puskesmasku',
                label: 'PuskesmasKu',
                tokens: { colorDefault: SERIES[0], colorText: '#021225', colorTextSecondary: '#526667', colorBackground: '#ffffff', fontFamily: "'DM Sans', Arial, sans-serif" },
            };
            const instances = {};
            let reload = () => {};

            const fmt = (value) => Number(value).toLocaleString('id-ID');
            const pct = (value) => Number(value).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
            const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const setKpi = (name, text) => { const el = document.querySelector(`[data-kpi="${name}"]`); if (el) el.textContent = text; };

            function draw(name, config) {
                const el = document.querySelector(`[data-chart="${name}"]`);
                if (!el || !window.GPTVis) return;
                instances[name]?.destroy();
                el.innerHTML = '';
                instances[name] = new window.GPTVis.GPTVis({ container: el, theme });
                instances[name].render(config);
            }

            // Tren selesai/dibatalkan; seri "Aktif" hanya digambar bila ada isinya agar warna seri lain tidak bergeser.
            function drawTrend(trend) {
                const hasActive = trend.data.some((row) => row.group === 'Aktif' && row.value > 0);
                const label = document.querySelector('[data-trend-granularity]');
                if (label) label.textContent = `per ${trend.granularity}`;
                draw('trend', {
                    type: 'line',
                    data: trend.data.filter((row) => hasActive || row.group !== 'Aktif'),
                    axisXTitle: { hari: 'Tanggal', minggu: 'Minggu (diawali hari Senin)', bulan: 'Bulan' }[trend.granularity],
                    axisYTitle: 'Jumlah antrean',
                    style: { palette: hasActive ? [...SERIES, '#526667'] : SERIES, lineWidth: 2 },
                });
            }

            // Sel heatmap: tingkat 0–4 pada RAMP; teks putih hanya di dua tingkat tergelap (kontras ≥ 4,5:1).
            const heatCell = (level, text, title) =>
                `<td class="num heat heat-${level}" style="background:${RAMP[level]}" title="${esc(title)}">${esc(text)}</td>`;
            const emptyCell = (text, title) => `<td class="num heat heat-empty" title="${esc(title)}">${esc(text)}</td>`;

            function heatTable(columns, rows, rowLabel, cellFor) {
                const head = `<thead><tr><th scope="col">${esc(rowLabel)}</th>${columns.map((c) => `<th scope="col" class="num">${esc(c)}</th>`).join('')}</tr></thead>`;
                const bodyRows = rows.map((row) => `<tr><th scope="row">${esc(row)}</th>${columns.map((c) => cellFor(row, c)).join('')}</tr>`).join('');
                return `<table class="analytics-table analytics-heatmap">${head}<tbody>${bodyRows}</tbody></table>`;
            }

            function legend(el, labels) {
                if (el) el.innerHTML = labels.map((label, i) => `<span><i style="background:${RAMP[i]}"></i>${esc(label)}</span>`).join('');
            }

            // Label status selalu ikon + teks, tidak hanya warna.
            function statusBadge(utilisasi) {
                if (utilisasi < 30) return '<span class="status-badge status-low"><span aria-hidden="true">▼</span> Sepi</span>';
                if (utilisasi > 85) return '<span class="status-badge status-high"><span aria-hidden="true">▲</span> Padat</span>';
                return '';
            }

            const meter = (utilisasi) =>
                `<div class="meter-track" role="presentation"><div class="meter-fill" style="width:${Math.min(100, utilisasi)}%"></div></div>`;

            // render: isi bagian yang selalu ikut filter atas (KPI). sections: grafik yang punya filter khusus.
            function start(render, sections = {}) {
                const form = document.querySelector('[data-analytics-filter]');
                const statusLine = document.querySelector('[data-analytics-status]');
                const body = document.querySelector('[data-analytics-body]');
                const chartsArea = document.querySelector('[data-analytics-charts]');
                const emptyNotice = document.querySelector('[data-analytics-empty]');
                const defaultStatus = statusLine.innerHTML;
                const dataUrl = @json($dataUrl);
                const currentFilters = () => Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== ''));
                const chartFilters = window.ChartFilters.create({ form, dataUrl, sections });

                async function load() {
                    const params = new URLSearchParams(currentFilters());
                    history.replaceState(null, '', (params.toString() ? `?${params}` : location.pathname) + location.hash);
                    body.classList.add('is-loading');
                    statusLine.textContent = 'Memuat data dari data warehouse…';
                    try {
                        const response = await fetch(`${dataUrl}?${params}`, { headers: { Accept: 'application/json' } });
                        const payload = await response.json();
                        if (!response.ok) throw new Error(payload.message || 'Gagal memuat data.');
                        const empty = payload.kpi.total === 0;
                        emptyNotice.hidden = !empty;
                        chartsArea.hidden = empty;
                        render(payload, { empty });
                        chartFilters.renderAll(payload, { globalEmpty: empty });
                        statusLine.innerHTML = defaultStatus;
                    } catch (error) {
                        statusLine.textContent = error.message;
                    } finally {
                        body.classList.remove('is-loading');
                    }
                }
                reload = load;

                form.addEventListener('submit', (event) => { event.preventDefault(); load(); });
                form.querySelectorAll('select').forEach((select) => select.addEventListener('change', load));
                document.querySelector('[data-analytics-reset]').addEventListener('click', () => {
                    chartFilters.resetAll();
                    [...form.elements].forEach((el) => { if (el.tagName === 'SELECT') el.value = ''; });
                    load();
                });

                if (!window.GPTVis) {
                    statusLine.textContent = 'Pustaka grafik GPT-Vis gagal dimuat.';
                    return;
                }
                load();
            }

            function setFilter(name, value) {
                const field = document.querySelector('[data-analytics-filter]').elements[name];
                if (field) field.value = value ?? '';
                reload();
            }

            return { SERIES, RAMP, fmt, pct, esc, setKpi, draw, drawTrend, heatCell, emptyCell, heatTable, legend, statusBadge, meter, start, setFilter };
        })();
    </script>
    @stack('dashboard-script')
    <script>
        document.addEventListener('DOMContentLoaded', () => window.Dashboard.start(window.renderDashboard, window.dashboardSections));
    </script>
@endif
@endsection

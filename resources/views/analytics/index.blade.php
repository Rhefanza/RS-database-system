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
@endphp
<div class="page-title">
    <div>
        <h1>Dashboard analitik</h1>
    </div>
    @if ($coverage && $coverage['total'] > 0)
        <span class="count">{{ number_format($coverage['total'], 0, ',', '.') }} antrean · {{ $fmtDate($coverage['awal']) }} – {{ $fmtDate($coverage['akhir']) }}</span>
    @endif
</div>

@if ($dwError)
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
    <form class="panel analytics-filter" data-analytics-filter action="{{ url()->current() }}" method="get" aria-label="Filter analitik">
        <label>Tahun<select name="tahun"><option value="">Semua tahun</option>@foreach ($meta['options']['tahun'] as $year)<option value="{{ $year }}" @selected((string) ($initialFilters['tahun'] ?? '') === (string) $year)>{{ $year }}</option>@endforeach</select></label>
        <label>Bulan<select name="bulan"><option value="">Semua bulan</option>@foreach ($meta['options']['bulan'] as $month)<option value="{{ $month['value'] }}" @selected((string) ($initialFilters['bulan'] ?? '') === (string) $month['value'])>{{ $month['label'] }}</option>@endforeach</select></label>
        @unless ($isOfficer)
            <label>Kecamatan<select name="kecamatan"><option value="">Semua kecamatan</option>@foreach ($meta['options']['kecamatan'] as $name)<option value="{{ $name }}" @selected(($initialFilters['kecamatan'] ?? '') === $name)>{{ $name }}</option>@endforeach</select></label>
        @endunless
        <label>Layanan<select name="layanan"><option value="">Semua layanan</option>@foreach ($meta['options']['layanan'] as $service)<option value="{{ $service['value'] }}" @selected((string) ($initialFilters['layanan'] ?? '') === (string) $service['value'])>{{ $service['label'] }}</option>@endforeach</select></label>
        <div class="analytics-filter-actions">
            <button class="button primary" type="submit">Terapkan</button>
            <button class="button ghost" type="button" data-analytics-reset>Reset</button>
        </div>
        <p class="analytics-muted analytics-filter-note" data-analytics-status aria-live="polite"></p>
    </form>

    <div data-analytics-body>
        <section class="analytics-kpis" aria-label="Ringkasan">
            <article class="analytics-kpi"><span>Total antrean</span><strong data-kpi="total">–</strong></article>
            <article class="analytics-kpi"><span>Jumlah pasien</span><strong data-kpi="pasien">–</strong></article>
            <article class="analytics-kpi"><span>Selesai dilayani</span><strong data-kpi="persen_selesai">–</strong></article>
            <article class="analytics-kpi"><span>Dibatalkan</span><strong data-kpi="persen_batal">–</strong></article>
            <article class="analytics-kpi"><span>Kuota terisi</span><strong data-kpi="persen_utilisasi">–</strong><small data-kpi="kuota_detail"></small></article>
        </section>

        <section class="panel analytics-notice" data-analytics-empty hidden><h2>Tidak ada data untuk filter ini</h2><p>Ubah tahun, bulan, atau dimensi yang dipilih.</p></section>

        <div data-analytics-charts>
            <section class="panel analytics-card analytics-wide" data-chart-card="trend">
                <header><div><p class="eyebrow">Rekap <span data-trend-granularity>per hari</span></p><h2>Tren antrean per status</h2></div></header>
                <div class="analytics-chart analytics-chart-tall" data-chart="trend"></div>
            </section>

            @unless ($isOfficer)
                <section class="panel analytics-card analytics-wide" data-chart-card="region">
                    <header>
                        <div>
                            <p class="eyebrow" data-region-level>Rincian per kecamatan</p>
                            <h2 data-region-title>Antrean per kecamatan</h2>
                            <p class="analytics-muted" data-region-hint>Klik batang kecamatan untuk melihat detail puskesmasnya.</p>
                        </div>
                        <button class="button ghost" type="button" data-region-up hidden>← Semua kecamatan</button>
                    </header>
                    <ol class="bar-list" data-region-bars aria-label="Jumlah antrean per wilayah"></ol>
                    <div class="pk-detail" data-region-detail aria-live="polite" hidden></div>
                </section>
            @endunless

            <div class="analytics-grid">
                <section class="panel analytics-card analytics-card-fill" data-chart-card="services">
                    <header><div><p class="eyebrow">Grafik layanan</p><h2>Antrean per layanan</h2><p class="analytics-muted">Klik layanan untuk melihat daftar pasiennya.</p></div></header>
                    <ol class="bar-list" data-services aria-label="Jumlah antrean per layanan"></ol>
                    <div class="bar-legend" aria-hidden="true"><span><i class="bar-swatch is-filled"></i>Selesai</span><span><i class="bar-swatch is-cancel"></i>Dibatalkan</span></div>
                </section>
                <section class="panel analytics-card" data-chart-card="utilization">
                    <header><div><p class="eyebrow">Kapasitas</p><h2>Kuota terisi per layanan</h2></div></header>
                    <ul class="bar-list" data-utilization aria-label="Kuota terisi per layanan"></ul>
                    <div class="bar-legend" aria-hidden="true"><span><i class="bar-swatch is-filled"></i>Terisi</span><span><i class="bar-swatch"></i>Sisa kuota</span></div>
                </section>
            </div>

            {{-- Muncul saat batang "Antrean per layanan" diklik. --}}
            <section class="panel analytics-card analytics-wide service-panel" data-service-panel hidden aria-live="polite">
                <header>
                    <div>
                        <p class="eyebrow">Daftar pasien</p>
                        <h2 data-service-title>Pasien layanan</h2>
                        <p class="analytics-muted" data-service-note></p>
                    </div>
                    <button class="button ghost" type="button" data-service-close>Tutup</button>
                </header>
                <div data-service-body></div>
            </section>

            <section class="panel analytics-card analytics-wide" data-chart-card="hourly">
                <header><div><p class="eyebrow">Heatmap kepadatan</p><h2>Jam paling padat setiap hari</h2><p class="analytics-muted">Rata-rata antrean yang diambil per jam pada tiap harinya</p></div></header>
                <div class="analytics-table-wrap" data-hourly></div>
            </section>

            <section class="panel analytics-card analytics-wide" data-chart-card="rankHigh">
                <header><div><p class="eyebrow">Peringkat</p><h2>{{ $isOfficer ? 'Jadwal' : 'Puskesmas' }} dengan kuota terisi tertinggi</h2></div></header>
                <div class="analytics-table-wrap" data-ranking="high"></div>
            </section>
            <section class="panel analytics-card analytics-wide" data-chart-card="rankLow">
                <header><div><p class="eyebrow">Peringkat</p><h2>{{ $isOfficer ? 'Jadwal' : 'Puskesmas' }} dengan kuota terisi terendah</h2></div></header>
                <div class="analytics-table-wrap" data-ranking="low"></div>
            </section>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const dataUrl = @json($dataUrl);
            const form = document.querySelector('[data-analytics-filter]');
            const statusLine = document.querySelector('[data-analytics-status]');
            const body = document.querySelector('[data-analytics-body]');
            const chartsArea = document.querySelector('[data-analytics-charts]');
            const emptyNotice = document.querySelector('[data-analytics-empty]');
            const defaultStatus = statusLine.innerHTML;
            const instances = {};

            const theme = {
                id: 'puskesmasku',
                label: 'PuskesmasKu',
                tokens: { colorDefault: '#238689', colorText: '#021225', colorTextSecondary: '#526667', colorBackground: '#ffffff', fontFamily: "'DM Sans', Arial, sans-serif" },
            };
            const palettes = {
                status: ['#238689', '#b42318'],
            };
            const esc = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
            const fmt = (value) => Number(value).toLocaleString('id-ID');
            const pct = (value) => Number(value).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';

            function draw(name, config) {
                const el = document.querySelector(`[data-chart="${name}"]`);
                if (!el || !window.GPTVis) return;
                instances[name]?.destroy();
                el.innerHTML = '';
                instances[name] = new window.GPTVis.GPTVis({ container: el, theme });
                instances[name].render(config);
            }

            function currentFilters() {
                return Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== ''));
            }

            function setFilter(name, value) {
                const field = form.elements[name];
                if (field) field.value = value ?? '';
                load();
            }

            async function load() {
                const params = new URLSearchParams(currentFilters());
                history.replaceState(null, '', params.toString() ? `?${params}` : location.pathname);
                body.classList.add('is-loading');
                statusLine.textContent = 'Memuat data dari data warehouse…';
                try {
                    const response = await fetch(`${dataUrl}?${params}`, { headers: { Accept: 'application/json' } });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Gagal memuat data.');
                    render(payload);
                    statusLine.innerHTML = defaultStatus;
                } catch (error) {
                    statusLine.textContent = error.message;
                } finally {
                    body.classList.remove('is-loading');
                }
            }

            function render(data) {
                const kpi = data.kpi;
                document.querySelector('[data-kpi="total"]').textContent = fmt(kpi.total);
                document.querySelector('[data-kpi="pasien"]').textContent = fmt(kpi.pasien);
                document.querySelector('[data-kpi="persen_batal"]').textContent = pct(kpi.persen_batal);
                document.querySelector('[data-kpi="persen_utilisasi"]').textContent = pct(kpi.persen_utilisasi);
                document.querySelector('[data-kpi="kuota_detail"]').textContent = `${fmt(kpi.terisi)} dari ${fmt(kpi.kapasitas)} kuota`;
                document.querySelector('[data-kpi="persen_selesai"]').textContent = pct(kpi.persen_selesai);

                const empty = kpi.total === 0;
                emptyNotice.hidden = !empty;
                chartsArea.hidden = empty;

                // KPI selalu ikut filter atas; tiap grafik boleh punya filter khusus (lihat chartFilters).
                chartFilters.renderAll(data, { globalEmpty: empty });
            }

            const allFields = ['tahun', 'bulan', 'kecamatan', 'layanan'];
            const chartFilters = window.ChartFilters.create({
                form,
                dataUrl,
                sections: {
                    trend: {
                        fields: allFields,
                        render: (data) => {
                            document.querySelector('[data-trend-granularity]').textContent = `per ${data.trend.granularity}`;
                            draw('trend', { type: 'line', data: data.trend.data, axisXTitle: { hari: 'Tanggal', minggu: 'Minggu (diawali hari Senin)', bulan: 'Bulan' }[data.trend.granularity], axisYTitle: 'Jumlah antrean', style: { palette: palettes.status } });
                        },
                    },
                    // Kecamatan di grafik ini dipilih lewat klik batang (drill-down), jadi tidak ada di filter khususnya.
                    region: { fields: ['tahun', 'bulan', 'layanan'], render: (data, ctx) => { if (data.region) renderRegion(data.region, ctx.filters); } },
                    services: {
                        fields: allFields,
                        render: (data, ctx) => renderServices(data.services, ctx.filters),
                    },
                    utilization: { fields: allFields, render: (data) => renderUtilization(data.utilization) },
                    hourly: { fields: allFields, render: (data) => renderHourly(data.hourly) },
                    rankHigh: { fields: allFields, render: (data) => renderRanking('high', data.ranking.highest) },
                    rankLow: { fields: allFields, render: (data) => renderRanking('low', data.ranking.lowest) },
                },
            });

            // Drill-down: kecamatan → puskesmas → detail puskesmas. Batang adalah tombol, jadi bisa diklik (juga lewat keyboard).
            // Satu kecamatan di Surabaya umumnya hanya punya satu puskesmas, jadi detailnya langsung dibuka.
            function renderRegion(region, filters) {
                const isDistrict = region.level === 'kecamatan';
                const single = !isDistrict && region.data.length === 1;
                const list = document.querySelector('[data-region-bars]');
                document.querySelector('[data-region-level]').textContent = isDistrict ? 'Rincian per kecamatan' : (single ? `Detail puskesmas · Kec. ${region.kecamatan}` : `Puskesmas di Kec. ${region.kecamatan}`);
                document.querySelector('[data-region-title]').textContent = isDistrict ? 'Antrean per kecamatan' : (single ? region.data[0].category : `Puskesmas di ${region.kecamatan}`);
                const hint = document.querySelector('[data-region-hint]');
                hint.hidden = single;
                hint.textContent = isDistrict ? 'Klik batang kecamatan untuk melihat detail puskesmasnya.' : 'Klik puskesmas untuk melihat detailnya.';
                document.querySelector('[data-region-up]').hidden = isDistrict;
                list.hidden = single;
                detailBox.hidden = true;

                const max = Math.max(1, ...region.data.map((row) => row.value));
                list.innerHTML = region.data.map((row) => {
                    const extra = isDistrict ? '' : `<small class="bar-meta">selesai ${pct(row.persen_selesai)} · batal ${pct(row.persen_batal)} · kuota terisi ${pct(row.persen_utilisasi)}</small>`;
                    const bar = `<span class="bar-name">${esc(row.category)}${extra}</span>
                        <span class="bar-track is-plain"><span class="bar-fill" style="width:${(row.value / max) * 100}%"></span></span>
                        <span class="bar-value">${fmt(row.value)}</span>`;
                    return isDistrict
                        ? `<li><button type="button" class="bar-row is-clickable" data-kecamatan="${esc(row.category)}" title="Lihat detail puskesmas di ${esc(row.category)}">${bar}</button></li>`
                        : `<li><button type="button" class="bar-row is-clickable" data-puskesmas="${row.id}" title="Lihat detail ${esc(row.category)}">${bar}</button></li>`;
                }).join('');
                list.querySelectorAll('[data-kecamatan]').forEach((button) =>
                    button.addEventListener('click', () => setFilter('kecamatan', button.dataset.kecamatan)));
                list.querySelectorAll('[data-puskesmas]').forEach((button) =>
                    button.addEventListener('click', () => {
                        list.querySelectorAll('[data-puskesmas]').forEach((b) => b.classList.toggle('is-selected', b === button));
                        loadDetail(button.dataset.puskesmas, filters);
                    }));
                if (single) loadDetail(region.data[0].id, filters);
            }

            // Detail satu puskesmas: profil, KPI, puncak kepadatan, dan 15 antrean terakhir (fact_antrean).
            const detailBox = document.querySelector('[data-region-detail]');
            const detailUrl = @json($detailUrl ?? null);

            // Antrean per layanan: batang bertumpuk (selesai + dibatalkan) yang bisa diklik.
            const serviceUrl = @json($serviceUrl);
            const servicePanel = document.querySelector('[data-service-panel]');
            let serviceToken = 0;

            function renderServices(rows, filters) {
                const list = document.querySelector('[data-services]');
                const max = Math.max(1, ...rows.map((row) => row.total));
                list.innerHTML = rows.map((row) => `<li><button type="button" class="bar-row is-clickable" data-layanan="${row.key}" title="Lihat daftar pasien ${esc(row.layanan)}">
                        <span class="bar-name">${esc(row.layanan)}<small class="bar-meta">dibatalkan ${pct(row.persen_batal)}</small></span>
                        <span class="bar-track is-plain is-stacked" title="${fmt(row.selesai)} selesai, ${fmt(row.batal)} dibatalkan">
                            <span class="bar-fill" style="width:${(row.selesai / max) * 100}%"></span><span class="bar-fill is-cancel" style="width:${(row.batal / max) * 100}%"></span>
                        </span>
                        <span class="bar-value">${fmt(row.total)}</span>
                    </button></li>`).join('') || '<li class="analytics-muted">Tidak ada antrean untuk filter ini.</li>';
                list.querySelectorAll('[data-layanan]').forEach((button) => button.addEventListener('click', () => {
                    list.querySelectorAll('[data-layanan]').forEach((b) => b.classList.toggle('is-selected', b === button));
                    loadServiceList(button.dataset.layanan, button.querySelector('.bar-name').firstChild.textContent, filters);
                }));
                servicePanel.hidden = true;
            }

            async function loadServiceList(key, name, filters) {
                const token = ++serviceToken;
                const params = new URLSearchParams(Object.entries(filters).filter(([field]) => field !== 'layanan'));
                const body = servicePanel.querySelector('[data-service-body]');
                servicePanel.hidden = false;
                servicePanel.querySelector('[data-service-title]').textContent = `Pasien ${name}`;
                servicePanel.querySelector('[data-service-note]').textContent = 'Memuat daftar pasien…';
                servicePanel.classList.add('is-loading');
                servicePanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                try {
                    const response = await fetch(`${serviceUrl.replace(/0$/, key)}?${params}`, { headers: { Accept: 'application/json' } });
                    const data = await response.json();
                    if (!response.ok) throw new Error(data.message || 'Gagal memuat daftar pasien.');
                    if (token === serviceToken) renderServiceList(data);
                } catch (error) {
                    if (token === serviceToken) {
                        servicePanel.querySelector('[data-service-note]').textContent = '';
                        body.innerHTML = `<p class="analytics-muted">${esc(error.message)}</p>`;
                    }
                } finally {
                    if (token === serviceToken) servicePanel.classList.remove('is-loading');
                }
            }

            function renderServiceList(data) {
                const { jumlah, ditampilkan, baris } = data;
                const shown = ditampilkan.selesai + ditampilkan.batal;
                servicePanel.querySelector('[data-service-note]').textContent = jumlah.total
                    ? `Dari ${fmt(jumlah.total)} antrean, ${pct(jumlah.persen_batal)} dibatalkan. Ditampilkan ${fmt(shown)} antrean terbaru dengan proporsi yang sama: ${fmt(ditampilkan.selesai)} selesai dan ${fmt(ditampilkan.batal)} dibatalkan.`
                    : '';
                servicePanel.querySelector('[data-service-body]').innerHTML = baris.length ? `<div class="analytics-table-wrap"><table class="analytics-table pk-table">
                    <thead><tr><th scope="col">Tanggal</th><th scope="col">NIK</th><th scope="col">Nama pasien</th><th scope="col">Puskesmas</th><th scope="col" class="num">No.</th><th scope="col">Status</th><th scope="col">Diselesaikan/dibatalkan oleh</th></tr></thead>
                    <tbody>${baris.map((row) => `<tr>
                        <td>${fmtDate(row.tanggal)}</td><td class="nik">${esc(row.nik ?? '–')}</td><td>${esc(row.nama ?? '–')}</td><td>${esc(row.puskesmas)}</td>
                        <td class="num">${esc(row.nomor ?? '–')}</td>
                        <td><span class="status ${row.status === 'Selesai' ? 'completed' : 'cancelled'}">${esc(row.status)}</span></td>
                        <td>${row.oleh ? `${esc(row.oleh)}<small class="pk-role">${esc(row.peran_oleh)}</small>` : '<span class="analytics-muted">Tidak tercatat</span>'}</td>
                    </tr>`).join('')}</tbody></table></div>` : '<p class="analytics-muted">Belum ada antrean untuk filter ini.</p>';
            }

            servicePanel.querySelector('[data-service-close]').addEventListener('click', () => {
                servicePanel.hidden = true;
                document.querySelectorAll('[data-layanan].is-selected').forEach((b) => b.classList.remove('is-selected'));
            });
            let detailToken = 0;
            const fmtDate = (value) => new Date(`${value}T00:00:00`).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });

            async function loadDetail(id, filters) {
                if (!detailBox || !detailUrl) return;
                const token = ++detailToken;
                const params = new URLSearchParams(Object.entries(filters).filter(([name]) => name !== 'kecamatan'));
                detailBox.hidden = false;
                detailBox.classList.add('is-loading');
                if (!detailBox.innerHTML.trim()) detailBox.innerHTML = '<p class="analytics-muted">Memuat detail puskesmas…</p>';
                try {
                    const response = await fetch(`${detailUrl.replace(/0$/, id)}?${params}`, { headers: { Accept: 'application/json' } });
                    const data = await response.json();
                    if (!response.ok) throw new Error(data.message || 'Gagal memuat detail puskesmas.');
                    if (token === detailToken) renderDetail(data);
                } catch (error) {
                    if (token === detailToken) detailBox.innerHTML = `<p class="analytics-muted">${esc(error.message)}</p>`;
                } finally {
                    if (token === detailToken) detailBox.classList.remove('is-loading');
                }
            }

            function renderDetail(data) {
                const { puskesmas: pk, kpi, puncak, terakhir } = data;
                const stat = (label, value, note = '') => `<div class="pk-stat"><span>${label}</span><strong>${value}</strong>${note ? `<small>${note}</small>` : ''}</div>`;
                const peak = (label, value, note) => `<div class="pk-peak"><span>${label}</span><strong>${value ? esc(value) : '–'}</strong>${value && note ? `<small>${note}</small>` : ''}</div>`;
                const rows = terakhir.map((row) => `<tr>
                        <td>${fmtDate(row.tanggal)}</td><td>${esc(row.jam ?? '–')}</td><td class="num">${esc(row.nomor ?? '–')}</td>
                        <td>${esc(row.layanan)}</td><td>${esc(row.jadwal)}</td><td>${esc(row.dokter)}</td>
                        <td><span class="status ${row.status === 'Selesai' ? 'completed' : 'cancelled'}">${esc(row.status)}</span></td>
                    </tr>`).join('');
                detailBox.innerHTML = `
                    ${pk.alamat ? `<p class="pk-address">${esc(pk.alamat)}</p>` : ''}
                    <div class="pk-stats">
                        ${stat('Total antrean', fmt(kpi.total))}
                        ${stat('Jumlah pasien', fmt(kpi.pasien))}
                        ${stat('Selesai dilayani', pct(kpi.persen_selesai))}
                        ${stat('Dibatalkan', pct(kpi.persen_batal))}
                        ${stat('Kuota terisi', pct(kpi.persen_utilisasi), `${fmt(kpi.terisi)} dari ${fmt(kpi.kapasitas)} kuota`)}
                    </div>
                    <div class="pk-peaks">
                        ${peak('Hari terpadat', puncak.hari?.nama, puncak.hari && `rata-rata ${puncak.hari.rata.toLocaleString('id-ID')} antrean per hari`)}
                        ${peak('Jam ambil antrean terpadat', puncak.jam?.label, puncak.jam && `${fmt(puncak.jam.jumlah)} antrean`)}
                        ${peak('Layanan terbanyak', puncak.layanan?.nama, puncak.layanan && `${fmt(puncak.layanan.jumlah)} antrean`)}
                    </div>
                    <h3 class="pk-table-title">15 antrean terakhir</h3>
                    <p class="analytics-muted pk-table-note">Diurutkan dari tanggal dan jam ambil terbaru, sesuai filter yang berlaku. Nama pasien tidak ditampilkan.</p>
                    ${rows ? `<div class="analytics-table-wrap"><table class="analytics-table pk-table">
                        <thead><tr><th scope="col">Tanggal</th><th scope="col">Jam ambil</th><th scope="col" class="num">No.</th><th scope="col">Layanan</th><th scope="col">Jadwal</th><th scope="col">Dokter</th><th scope="col">Status</th></tr></thead>
                        <tbody>${rows}</tbody></table></div>` : '<p class="analytics-muted">Belum ada antrean untuk filter ini.</p>'}`;
            }

            function renderUtilization(rows) {
                document.querySelector('[data-utilization]').innerHTML = rows.map((row) => `
                    <li class="bar-row">
                        <span class="bar-name">${esc(row.layanan)}</span>
                        <span class="bar-track" title="${fmt(row.terisi)} terisi dari ${fmt(row.kapasitas)} kuota"><span class="bar-fill" style="width:${Math.min(100, row.utilisasi)}%"></span></span>
                        <span class="bar-value"><strong>${pct(row.utilisasi)}</strong><small>${fmt(row.terisi)} / ${fmt(row.kapasitas)}</small></span>
                    </li>`).join('') || '<li class="analytics-muted">Tidak ada jadwal aktif untuk filter ini.</li>';
            }

            // Tabel peringkat memakai tabel HTML selebar kartu, kolom angka rata kanan.
            function renderRanking(key, rows) {
                const wrap = document.querySelector(`[data-ranking="${key}"]`);
                if (!rows.length) { wrap.innerHTML = '<p class="analytics-muted">Tidak ada data untuk filter ini.</p>'; return; }
                const columns = Object.keys(rows[0]);
                const isNum = (col) => typeof rows[0][col] === 'number';
                const cell = (col, value) => isNum(col) ? (col.includes('%') ? pct(value) : fmt(value)) : esc(value);
                wrap.innerHTML = `<table class="analytics-table ranking-table"><thead><tr>${
                    columns.map((col) => `<th scope="col"${isNum(col) ? ' class="num"' : ''}>${esc(col)}</th>`).join('')
                }</tr></thead><tbody>${
                    rows.map((row) => `<tr>${columns.map((col) => `<td${isNum(col) ? ' class="num"' : ''}>${cell(col, row[col])}</td>`).join('')}</tr>`).join('')
                }</tbody></table>`;
            }

            function renderHourly(hourly) {
                const wrap = document.querySelector('[data-hourly]');
                if (!hourly.cells.length) { wrap.innerHTML = '<p class="analytics-muted">Belum ada data jam ambil antrean.</p>'; return; }
                const byKey = Object.fromEntries(hourly.cells.map((cell) => [`${cell.day}|${cell.jam}`, cell]));
                const max = Math.max(1, ...hourly.cells.map((cell) => cell.rata));
                const hourLabel = (h) => `${String(h).padStart(2, '0')}.00`;
                wrap.innerHTML = `<table class="hour-heat"><thead><tr><th scope="col">Hari</th>${hourly.hours.map((h) => `<th scope="col">${hourLabel(h)}</th>`).join('')}</tr></thead><tbody>${
                    hourly.days.map((day) => `<tr><th scope="row">${esc(day)}</th>${hourly.hours.map((h) => {
                        const cell = byKey[`${day}|${h}`];
                        if (!cell) return '<td class="heat-0" title="Tidak ada antrean">–</td>';
                        const level = Math.min(4, Math.floor((cell.rata / max) * 5));
                        return `<td class="heat-${level + 1}" title="${esc(day)} ${hourLabel(h)}: rata-rata ${cell.rata.toLocaleString('id-ID')} antrean">${cell.rata.toLocaleString('id-ID', { maximumFractionDigits: 1 })}</td>`;
                    }).join('')}</tr>`).join('')
                }</tbody></table>`;
            }

            form.addEventListener('submit', (event) => { event.preventDefault(); load(); });
            form.querySelectorAll('select').forEach((select) => select.addEventListener('change', load));
            document.querySelector('[data-analytics-reset]').addEventListener('click', () => { chartFilters.resetAll(); form.reset(); [...form.elements].forEach((el) => { if (el.tagName === 'SELECT') el.value = ''; }); load(); });
            document.querySelector('[data-region-up]')?.addEventListener('click', () => setFilter('kecamatan', ''));

            if (!window.GPTVis) {
                statusLine.textContent = 'Pustaka grafik GPT-Vis gagal dimuat.';
                return;
            }
            load();
        });
    </script>
@endif
@endsection

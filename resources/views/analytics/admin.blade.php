@extends('analytics.layout')

@section('intro', 'Kondisi antrean, kapasitas, cakupan layanan, dan pasien di seluruh Surabaya.')

@section('toc')
    <a href="#ringkasan">Ringkasan</a><a href="#tren">Tren</a><a href="#wilayah">Wilayah</a><a href="#kapasitas">Kapasitas</a><a href="#cakupan">Cakupan layanan</a><a href="#pasien">Pasien</a>
@endsection

@section('sections')
    {{-- 1. RINGKASAN --}}
    <section class="dash-section" id="ringkasan" aria-labelledby="ringkasan-title">
        <header class="dash-section-head"><p class="eyebrow">Bagian 1</p><h2 id="ringkasan-title">Ringkasan</h2></header>
        <div class="analytics-kpis">
            <article class="analytics-kpi"><span>Total antrean</span><strong data-kpi="total">–</strong></article>
            <article class="analytics-kpi"><span>Selesai dilayani</span><strong data-kpi="persen_selesai">–</strong></article>
            <article class="analytics-kpi"><span>Dibatalkan</span><strong data-kpi="persen_batal">–</strong></article>
            <article class="analytics-kpi"><span>Utilisasi kapasitas</span><strong data-kpi="persen_utilisasi">–</strong></article>
            <article class="analytics-kpi"><span>Cakupan layanan</span><strong data-kpi="cakupan">–</strong><small data-kpi="cakupan_detail"></small></article>
        </div>
    </section>

    <section class="panel analytics-notice" data-analytics-empty hidden><h2>Tidak ada antrean untuk filter ini</h2><p>Ubah tahun, bulan, atau dimensi yang dipilih.</p></section>

    <div data-analytics-charts>
        {{-- 2. TREN --}}
        <section class="dash-section" id="tren" aria-labelledby="tren-title">
            <header class="dash-section-head"><p class="eyebrow">Bagian 2</p><h2 id="tren-title">Tren antrean</h2></header>
            <div class="panel analytics-card">
                <header><div><h3>Antrean selesai dan dibatalkan <span data-trend-granularity>per hari</span></h3><p class="analytics-muted">Arahkan kursor ke garis untuk melihat angka per titik.</p></div></header>
                <div class="analytics-chart analytics-chart-tall" data-chart="trend"></div>
            </div>
        </section>

        {{-- 3. WILAYAH --}}
        <section class="dash-section" id="wilayah" aria-labelledby="wilayah-title">
            <header class="dash-section-head"><p class="eyebrow">Bagian 3</p><h2 id="wilayah-title">Per wilayah</h2></header>
            <div class="panel analytics-card">
                <header>
                    <div>
                        <h3 data-region-title>Antrean per kecamatan</h3>
                        <p class="analytics-muted" data-region-hint>Pilih kecamatan di bawah grafik untuk melihat puskesmas di dalamnya.</p>
                    </div>
                    <button class="button ghost" type="button" data-region-up hidden>← Semua kecamatan</button>
                </header>
                <div class="analytics-chart" data-chart="region"></div>
                <div class="analytics-drill" data-region-drill aria-label="Drill-down kecamatan"></div>
            </div>
        </section>

        {{-- 4. KAPASITAS --}}
        <section class="dash-section" id="kapasitas" aria-labelledby="kapasitas-title">
            <header class="dash-section-head"><p class="eyebrow">Bagian 4</p><h2 id="kapasitas-title">Kapasitas &amp; hari sibuk</h2></header>
            <div class="analytics-grid dash-grid-wide-left">
                <div class="panel analytics-card">
                    <header><div><h3>Utilisasi per hari × layanan</h3><p class="analytics-muted">% slot terisi (tanpa yang dibatalkan). Makin gelap makin padat; “–” berarti tidak ada jadwal.</p></div></header>
                    <div class="analytics-table-wrap" data-heatmap="dayService"></div>
                    <div class="heat-legend" data-legend="util"></div>
                </div>
                <div class="panel analytics-card">
                    <header><div><h3>Utilisasi per layanan</h3><p class="analytics-muted">Label <em>Sepi</em> &lt; 30%, <em>Padat</em> &gt; 85%.</p></div></header>
                    <ul class="meter-list" data-meters="services"></ul>
                </div>
            </div>
        </section>

        {{-- 5. CAKUPAN LAYANAN --}}
        <section class="dash-section" id="cakupan" aria-labelledby="cakupan-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 5</p><h2 id="cakupan-title">Cakupan layanan</h2>
                <p class="analytics-muted">Berdasarkan jadwal aktif saat ETL terakhir; filter tahun dan bulan tidak berlaku di bagian ini.</p>
            </header>
            <div class="analytics-grid dash-grid-wide-left">
                <div class="panel analytics-card">
                    <header><div><h3 data-coverage-title>Hari layanan tersedia per minggu</h3><p class="analytics-muted">Angka = jumlah hari dalam seminggu layanan itu buka. Sel 0 = layanan tidak tersedia.</p></div></header>
                    <div class="analytics-table-wrap heat-scroll" data-heatmap="coverage"></div>
                    <div class="heat-legend" data-legend="days"></div>
                </div>
                <div class="panel analytics-card">
                    <header><div><h3>Gap layanan</h3><p class="analytics-muted" data-gap-summary></p></div></header>
                    <div class="analytics-table-wrap gap-scroll" data-table="gaps"></div>
                </div>
            </div>
        </section>

        {{-- 6. PASIEN --}}
        <section class="dash-section" id="pasien" aria-labelledby="pasien-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 6</p><h2 id="pasien-title">Pasien</h2>
                <p class="analytics-muted">Filter layanan tidak berlaku; kecamatan mengikuti puskesmas yang paling sering dikunjungi pasien.</p>
            </header>
            <div class="analytics-kpis analytics-kpis-3">
                <article class="analytics-kpi"><span>Pasien aktif</span><strong data-kpi="pasien">–</strong></article>
                <article class="analytics-kpi"><span>Pasien baru</span><strong data-kpi="pasien_baru">–</strong></article>
                <article class="analytics-kpi"><span>Kunjungan per pasien</span><strong data-kpi="kunjungan_per_pasien">–</strong></article>
            </div>
            <div class="panel analytics-card">
                <header><div><h3>Pasien aktif dan pasien baru per bulan</h3></div></header>
                <div class="analytics-chart" data-chart="patients"></div>
            </div>
        </section>

        <section class="panel analytics-card analytics-notes">
            <h2>Catatan membaca data</h2>
            <ul>
                <li>Utilisasi = antrean yang tidak dibatalkan ÷ kapasitas semua slot jadwal × tanggal, termasuk slot tanpa pendaftar.</li>
                <li>Kapasitas memakai kapasitas jadwal saat ETL dijalankan; riwayat perubahan kapasitas tidak tersimpan.</li>
                <li>Data warehouse hanya menyimpan status akhir antrean, sehingga tidak ada metrik waktu tunggu.</li>
            </ul>
        </section>
    </div>
@endsection

@push('dashboard-script')
<script>
    window.renderDashboard = (data, { empty }) => {
        const D = window.Dashboard;
        const { fmt, pct, esc } = D;

        D.setKpi('total', fmt(data.kpi.total));
        D.setKpi('persen_selesai', pct(data.kpi.persen_selesai));
        D.setKpi('persen_batal', pct(data.kpi.persen_batal));
        D.setKpi('persen_utilisasi', pct(data.kpi.persen_utilisasi));
        D.setKpi('cakupan', pct(data.coverage.persen));
        D.setKpi('cakupan_detail', `${fmt(data.coverage.tersedia)} dari ${fmt(data.coverage.total)} pasangan puskesmas × layanan`);
        if (empty) return;

        D.drawTrend(data.trend);

        // Bagian 3: drill-down memakai tombol per kecamatan karena GPT-Vis tidak menyediakan event klik.
        const region = data.region;
        const isDistrict = region.level === 'kecamatan';
        document.querySelector('[data-chart="region"]').style.height = `${Math.max(240, region.data.length * 24 + 60)}px`;
        document.querySelector('[data-region-title]').textContent = isDistrict ? 'Antrean per kecamatan' : `Puskesmas di ${region.kecamatan}`;
        document.querySelector('[data-region-hint]').hidden = !isDistrict;
        document.querySelector('[data-region-up]').hidden = isDistrict;
        document.querySelector('[data-region-up]').onclick = () => D.setFilter('kecamatan', '');
        D.draw('region', { type: 'bar', data: region.data, label: false, axisXTitle: isDistrict ? 'Kecamatan' : 'Puskesmas', axisYTitle: 'Jumlah antrean' });
        const drill = document.querySelector('[data-region-drill]');
        drill.innerHTML = '';
        drill.hidden = !isDistrict;
        if (isDistrict) {
            region.data.forEach((row) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'analytics-chip';
                button.innerHTML = `<span></span><small>${fmt(row.value)}</small>`;
                button.querySelector('span').textContent = row.category;
                button.addEventListener('click', () => D.setFilter('kecamatan', row.category));
                drill.appendChild(button);
            });
        }

        // Bagian 4: bin tetap 20% agar arti warna tidak berubah antarfilter.
        const heat = data.dayService;
        const byDay = Object.fromEntries(heat.cells.map((c) => [`${c.service}|${c.day}`, c]));
        document.querySelector('[data-heatmap="dayService"]').innerHTML = D.heatTable(heat.days, heat.services, 'Layanan', (service, day) => {
            const cell = byDay[`${service}|${day}`];
            if (!cell || cell.kapasitas === 0) return D.emptyCell('–', `${service}, ${day}: tidak ada jadwal`);
            return D.heatCell(Math.min(4, Math.floor(cell.utilisasi / 20)), pct(cell.utilisasi), `${service}, ${day}: ${fmt(cell.terisi)} terisi dari ${fmt(cell.kapasitas)} kapasitas`);
        });
        D.legend(document.querySelector('[data-legend="util"]'), ['0–19%', '20–39%', '40–59%', '60–79%', '≥ 80%']);

        document.querySelector('[data-meters="services"]').innerHTML = data.serviceUtilization.map((row) => `
            <li title="${esc(`${fmt(row.terisi)} terisi dari ${fmt(row.kapasitas)} kapasitas (${fmt(row.slot)} slot)`)}">
                <div class="meter-head"><span class="meter-name">${esc(row.layanan)}</span>${D.statusBadge(row.utilisasi)}<strong>${pct(row.utilisasi)}</strong></div>
                ${D.meter(row.utilisasi)}
            </li>`).join('') || '<li class="analytics-muted">Tidak ada jadwal untuk filter ini.</li>';

        // Bagian 5
        const coverage = data.coverage;
        const byRegion = Object.fromEntries(coverage.cells.map((c) => [`${c.region}|${c.service}`, c.hari]));
        const coverageByDistrict = coverage.level === 'kecamatan';
        document.querySelector('[data-coverage-title]').textContent = `Hari layanan tersedia per minggu, per ${coverageByDistrict ? 'kecamatan' : 'puskesmas'}`;
        document.querySelector('[data-heatmap="coverage"]').innerHTML = D.heatTable(coverage.services, coverage.regions, coverageByDistrict ? 'Kecamatan' : 'Puskesmas', (name, service) => {
            const days = byRegion[`${name}|${service}`] ?? 0;
            if (days === 0) return D.emptyCell('0', `${name}, ${service}: tidak tersedia`);
            return D.heatCell(Math.min(4, days - 1), String(days), `${name}, ${service}: ${days} hari per minggu`);
        });
        D.legend(document.querySelector('[data-legend="days"]'), ['1 hari', '2 hari', '3 hari', '4 hari', '≥ 5 hari']);
        document.querySelector('[data-gap-summary]').textContent = coverage.gaps.length
            ? `${fmt(coverage.gaps.length)} pasangan puskesmas × layanan belum punya jadwal aktif.`
            : 'Semua puskesmas sudah punya jadwal untuk setiap layanan.';
        document.querySelector('[data-table="gaps"]').innerHTML = coverage.gaps.length
            ? `<table class="analytics-table"><thead><tr><th scope="col">Puskesmas</th><th scope="col">Kecamatan</th><th scope="col">Layanan belum tersedia</th></tr></thead><tbody>${
                coverage.gaps.map((g) => `<tr><td>${esc(g.puskesmas)}</td><td>${esc(g.kecamatan)}</td><td>${esc(g.layanan)}</td></tr>`).join('')
            }</tbody></table>`
            : '';

        // Bagian 6
        D.setKpi('pasien', fmt(data.patients.pasien));
        D.setKpi('pasien_baru', fmt(data.patients.baru));
        D.setKpi('kunjungan_per_pasien', Number(data.patients.kunjungan_per_pasien).toLocaleString('id-ID', { maximumFractionDigits: 1 }));
        D.draw('patients', { type: 'line', data: data.patients.series, axisXTitle: 'Bulan', axisYTitle: 'Jumlah pasien', style: { palette: D.SERIES, lineWidth: 2 } });
    };
</script>
@endpush

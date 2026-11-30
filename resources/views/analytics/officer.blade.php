@extends('analytics.layout')

@section('intro', 'Antrean, jadwal, cakupan layanan, dan pasien khusus puskesmas tempat Anda bertugas.')

@section('toc')
    <a href="#ringkasan">Ringkasan</a><a href="#tren">Tren</a><a href="#jadwal">Jadwal &amp; utilisasi</a><a href="#cakupan">Cakupan layanan</a><a href="#pasien">Pasien perlu perhatian</a>
@endsection

@section('sections')
    {{-- 1. RINGKASAN --}}
    <section class="dash-section" id="ringkasan" aria-labelledby="ringkasan-title">
        <header class="dash-section-head"><p class="eyebrow">Bagian 1</p><h2 id="ringkasan-title">Ringkasan</h2></header>
        <div class="analytics-kpis analytics-kpis-4">
            <article class="analytics-kpi"><span>Total antrean</span><strong data-kpi="total">–</strong><small data-kpi="persen_selesai_detail"></small></article>
            <article class="analytics-kpi"><span>Utilisasi kapasitas</span><strong data-kpi="persen_utilisasi">–</strong></article>
            <article class="analytics-kpi"><span>Dibatalkan</span><strong data-kpi="persen_batal">–</strong></article>
            <article class="analytics-kpi"><span>Slot layanan per minggu</span><strong data-kpi="slot">–</strong><small data-kpi="slot_detail"></small></article>
        </div>
    </section>

    <section class="panel analytics-notice" data-analytics-empty hidden><h2>Tidak ada antrean untuk filter ini</h2><p>Ubah tahun, bulan, atau layanan yang dipilih.</p></section>

    <div data-analytics-charts>
        {{-- 2. TREN --}}
        <section class="dash-section" id="tren" aria-labelledby="tren-title">
            <header class="dash-section-head"><p class="eyebrow">Bagian 2</p><h2 id="tren-title">Tren antrean</h2></header>
            <div class="panel analytics-card">
                <header><div><h3>Antrean selesai dan dibatalkan <span data-trend-granularity>per hari</span></h3><p class="analytics-muted">Arahkan kursor ke garis untuk melihat angka per titik.</p></div></header>
                <div class="analytics-chart analytics-chart-tall" data-chart="trend"></div>
            </div>
        </section>

        {{-- 3. JADWAL & UTILISASI --}}
        <section class="dash-section" id="jadwal" aria-labelledby="jadwal-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 3</p><h2 id="jadwal-title">Jadwal &amp; utilisasi</h2>
                <p class="analytics-muted">Dasar untuk menaikkan atau menurunkan kapasitas jadwal. Klik judul kolom untuk mengurutkan.</p>
            </header>
            <div class="panel analytics-card">
                <div class="analytics-table-wrap" data-table="schedules"></div>
            </div>
        </section>

        {{-- 4. CAKUPAN LAYANAN --}}
        <section class="dash-section" id="cakupan" aria-labelledby="cakupan-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 4</p><h2 id="cakupan-title">Cakupan layanan per hari</h2>
                <p class="analytics-muted">Berdasarkan jadwal aktif saat ETL terakhir; filter tahun dan bulan tidak berlaku di bagian ini.</p>
            </header>
            <div class="panel analytics-card">
                <header><div><h3>Layanan × hari</h3><p class="analytics-muted">Angka = total kapasitas hari itu. Sel kosong (“–”) = layanan belum buka pada hari tersebut.</p></div></header>
                <div class="analytics-table-wrap" data-heatmap="coverage"></div>
                <p class="analytics-muted" data-coverage-note></p>
            </div>
        </section>

        {{-- 5. PASIEN PERLU PERHATIAN --}}
        <section class="dash-section" id="pasien" aria-labelledby="pasien-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 5</p><h2 id="pasien-title">Pasien perlu perhatian</h2>
                <p class="analytics-muted" data-patients-note>Pasien yang paling sering berobat di puskesmas ini, diurutkan dari rasio pembatalan tertinggi. Filter layanan tidak berlaku.</p>
            </header>
            <div class="panel analytics-card">
                <div class="analytics-table-wrap" data-table="patients"></div>
            </div>
        </section>

        <section class="panel analytics-card analytics-notes">
            <h2>Catatan membaca data</h2>
            <ul>
                <li>Utilisasi = antrean yang tidak dibatalkan ÷ kapasitas semua slot jadwal × tanggal, termasuk hari buka tanpa pendaftar.</li>
                <li>Label <em>Sepi</em> berarti utilisasi di bawah 30%, <em>Padat</em> di atas 85%.</li>
                <li>Kapasitas memakai kapasitas jadwal saat ETL dijalankan; riwayat perubahan kapasitas tidak tersimpan.</li>
            </ul>
        </section>
    </div>
@endsection

@push('dashboard-script')
<script>
    (() => {
        const columns = [
            { key: 'urutan_hari', label: 'Hari', render: (row, D) => D.esc(row.hari) },
            { key: 'layanan', label: 'Layanan', render: (row, D) => D.esc(row.layanan) },
            { key: 'dokter', label: 'Dokter', render: (row, D) => D.esc(row.dokter) },
            { key: 'kapasitas', label: 'Kapasitas', num: true, render: (row, D) => D.fmt(row.kapasitas) },
            { key: 'rata_terisi', label: 'Rata-rata terisi', num: true, render: (row, D) => row.rata_terisi.toLocaleString('id-ID', { maximumFractionDigits: 1 }) },
            { key: 'persen_batal', label: 'Batal', num: true, render: (row, D) => D.pct(row.persen_batal) },
            { key: 'utilisasi', label: 'Utilisasi', render: (row, D) =>
                `<div class="meter-cell"><div class="meter-head"><strong>${D.pct(row.utilisasi)}</strong>${D.statusBadge(row.utilisasi)}</div>${D.meter(row.utilisasi)}</div>` },
        ];
        let schedules = [];
        let sort = { key: 'urutan_hari', dir: 1 };

        function renderSchedules() {
            const D = window.Dashboard;
            const el = document.querySelector('[data-table="schedules"]');
            if (!schedules.length) {
                el.innerHTML = '<p class="analytics-muted">Tidak ada jadwal untuk filter ini.</p>';
                return;
            }
            const rows = [...schedules].sort((a, b) => {
                const x = a[sort.key], y = b[sort.key];
                return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), 'id')) * sort.dir;
            });
            const head = columns.map((c) => {
                const active = sort.key === c.key;
                const aria = active ? (sort.dir === 1 ? 'ascending' : 'descending') : 'none';
                return `<th scope="col" class="${c.num ? 'num' : ''}" aria-sort="${aria}"><button type="button" class="sort-button" data-sort="${c.key}">${D.esc(c.label)}<span aria-hidden="true">${active ? (sort.dir === 1 ? ' ▲' : ' ▼') : ''}</span></button></th>`;
            }).join('');
            const body = rows.map((row) => `<tr>${columns.map((c) => `<td class="${c.num ? 'num' : ''}">${c.render(row, D)}</td>`).join('')}</tr>`).join('');
            el.innerHTML = `<table class="analytics-table schedule-table"><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table>`;
            el.querySelectorAll('[data-sort]').forEach((button) => button.addEventListener('click', () => {
                const key = button.dataset.sort;
                sort = sort.key === key ? { key, dir: -sort.dir } : { key, dir: key === 'utilisasi' || key === 'persen_batal' ? -1 : 1 };
                renderSchedules();
            }));
        }

        window.renderDashboard = (data, { empty }) => {
            const D = window.Dashboard;
            const { fmt, pct, esc } = D;
            const coverage = data.coverage;

            D.setKpi('total', fmt(data.kpi.total));
            D.setKpi('persen_selesai_detail', `${pct(data.kpi.persen_selesai)} selesai dilayani`);
            D.setKpi('persen_utilisasi', pct(data.kpi.persen_utilisasi));
            D.setKpi('persen_batal', pct(data.kpi.persen_batal));
            D.setKpi('slot', fmt(coverage.slot_per_minggu));
            D.setKpi('slot_detail', `layanan × hari, total kapasitas ${fmt(coverage.kapasitas_per_minggu)} per minggu`);
            if (empty) return;

            D.drawTrend(data.trend);

            schedules = data.schedules;
            renderSchedules();

            // Bagian 4: warna = total kapasitas hari itu (bin tetap per 25 slot).
            const byKey = Object.fromEntries(coverage.cells.map((c) => [`${c.service}|${c.day}`, c]));
            document.querySelector('[data-heatmap="coverage"]').innerHTML = D.heatTable(coverage.days, coverage.services, 'Layanan', (service, day) => {
                const cell = byKey[`${service}|${day}`];
                if (!cell) return D.emptyCell('–', `${service}, ${day}: belum buka`);
                const doctors = cell.dokter ? `, ${cell.dokter} dokter` : '';
                return D.heatCell(Math.min(4, Math.floor(cell.kapasitas / 25)), fmt(cell.kapasitas), `${service}, ${day}: kapasitas ${fmt(cell.kapasitas)}${doctors}`);
            });
            document.querySelector('[data-coverage-note]').textContent = coverage.layanan_tanpa_jadwal.length
                ? `Belum punya jadwal sama sekali: ${coverage.layanan_tanpa_jadwal.join(', ')}.`
                : '';

            // Bagian 5
            const patients = data.patients;
            document.querySelector('[data-patients-note]').textContent =
                `${fmt(patients.pasien)} pasien paling sering berobat di puskesmas ini. Ditampilkan 10 dengan rasio pembatalan tertinggi (minimal ${patients.min_kunjungan} kunjungan). Filter layanan tidak berlaku.`;
            document.querySelector('[data-table="patients"]').innerHTML = patients.rows.length
                ? `<table class="analytics-table"><thead><tr><th scope="col">Pasien</th><th scope="col" class="num">Kunjungan</th><th scope="col" class="num">Dibatalkan</th><th scope="col" class="num">Rasio batal</th></tr></thead><tbody>${
                    patients.rows.map((p) => `<tr><td>${esc(p.nama)}</td><td class="num">${fmt(p.kunjungan)}</td><td class="num">${fmt(p.batal)}</td><td class="num">${pct(p.rasio_batal)}</td></tr>`).join('')
                }</tbody></table>`
                : '<p class="analytics-muted">Belum ada pasien dengan kunjungan yang cukup untuk dinilai.</p>';
        };
    })();
</script>
@endpush

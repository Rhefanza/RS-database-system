@extends('analytics.layout')

@section('title', 'Dashboard Puskesmas')
@section('eyebrow', 'Dashboard untuk masyarakat')
@section('heading', 'Kapan puskesmas sepi?')
@section('intro', 'Lihat tingkat keramaian per hari, jadwal layanan, dan puskesmas yang lebih sepi berdasarkan antrean 4 minggu terakhir.')

@section('filters')
    <label>Puskesmas
        <select name="puskesmas">
            <option value="">Seluruh Surabaya</option>
            @foreach ($meta['puskesmas'] ?? [] as $district => $options)
                <optgroup label="{{ $district }}">
                    @foreach ($options as $option)
                        <option value="{{ $option['value'] }}" @selected((string) ($initialFilters['puskesmas'] ?? '') === (string) $option['value'])>{{ $option['label'] }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
    </label>
    <label>Layanan<select name="layanan"><option value="">Semua layanan</option>@foreach ($meta['layanan'] ?? [] as $service)<option value="{{ $service['value'] }}" @selected((string) ($initialFilters['layanan'] ?? '') === (string) $service['value'])>{{ $service['label'] }}</option>@endforeach</select></label>
@endsection

@section('toc')
    <a href="#ringkasan">Ringkasan</a><a href="#hari">Kapan sebaiknya datang</a><a href="#jadwal">Jadwal layanan</a><a href="#alternatif">Puskesmas lebih sepi</a><a href="#riwayat">Riwayat saya</a>
@endsection

@section('sections')
    {{-- 1. RINGKASAN --}}
    <section class="dash-section" id="ringkasan" aria-labelledby="ringkasan-title">
        <header class="dash-section-head">
            <p class="eyebrow">Bagian 1</p><h2 id="ringkasan-title">Ringkasan</h2>
            <p class="analytics-muted" data-window></p>
        </header>
        <div class="analytics-kpis analytics-kpis-3">
            <article class="analytics-kpi"><span>Tingkat keramaian</span><strong data-kpi="keramaian">–</strong><small data-kpi="utilisasi"></small></article>
            <article class="analytics-kpi"><span>Hari paling sepi</span><strong data-kpi="hari_tersepi">–</strong><small>dari hari-hari yang buka</small></article>
            <article class="analytics-kpi"><span>Jadwal layanan per minggu</span><strong data-kpi="jadwal">–</strong><small data-kpi="jadwal_detail"></small></article>
        </div>
    </section>

    <section class="panel analytics-notice" data-analytics-empty hidden><h2 data-empty-title>Belum ada data untuk pilihan ini</h2><p data-empty-text>Coba pilih puskesmas atau layanan lain.</p></section>

    <div data-analytics-charts>
        {{-- 2. KAPAN SEBAIKNYA DATANG --}}
        <section class="dash-section" id="hari" aria-labelledby="hari-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 2</p><h2 id="hari-title">Kapan sebaiknya datang</h2>
                <p class="analytics-muted">Persentase kuota antrean yang terisi per hari. <em>Sepi</em> &lt; 30%, <em>Sedang</em> 30–70%, <em>Ramai</em> &gt; 70%.</p>
            </header>
            <div class="panel analytics-card">
                <ul class="meter-list day-list" data-meters="days"></ul>
            </div>
        </section>

        {{-- 3. JADWAL LAYANAN --}}
        <section class="dash-section" id="jadwal" aria-labelledby="jadwal-title">
            <header class="dash-section-head">
                <p class="eyebrow">Bagian 3</p><h2 id="jadwal-title">Jadwal layanan per hari</h2>
                <p class="analytics-muted" data-schedule-note></p>
            </header>
            <div class="panel analytics-card">
                <div class="analytics-table-wrap" data-heatmap="schedule"></div>
                <div class="heat-legend" data-legend="schedule"></div>
            </div>
        </section>
    </div>

    {{-- 4. PUSKESMAS LEBIH SEPI: tetap tampil saat pilihan kosong, karena saat itulah alternatif paling dibutuhkan. --}}
    <section class="dash-section" id="alternatif" aria-labelledby="alternatif-title">
        <header class="dash-section-head">
            <p class="eyebrow">Bagian 4</p><h2 id="alternatif-title">Puskesmas yang lebih sepi</h2>
            <p class="analytics-muted" data-alternatives-note></p>
        </header>
        <ol class="alt-list" data-list="alternatives"></ol>
    </section>

    {{-- 5. RIWAYAT SAYA --}}
    <section class="dash-section" id="riwayat" aria-labelledby="riwayat-title">
        <header class="dash-section-head">
            <p class="eyebrow">Bagian 5</p><h2 id="riwayat-title">Riwayat saya</h2>
            <p class="analytics-muted">Hanya terlihat oleh Anda.</p>
        </header>
        @if ($isCitizen)
            <div data-personal>
                <div class="analytics-kpis analytics-kpis-3">
                    <article class="analytics-kpi"><span>Total kunjungan</span><strong data-kpi="p_kunjungan">–</strong></article>
                    <article class="analytics-kpi"><span>Selesai dilayani</span><strong data-kpi="p_selesai">–</strong></article>
                    <article class="analytics-kpi"><span>Dibatalkan</span><strong data-kpi="p_batal">–</strong></article>
                </div>
                <div class="analytics-grid">
                    <div class="panel analytics-card">
                        <header><div><h3>Kunjungan per bulan</h3></div></header>
                        <div class="analytics-chart" data-chart="personalMonths"></div>
                    </div>
                    <div class="panel analytics-card">
                        <header><div><h3>Layanan yang sering saya pakai</h3></div></header>
                        <ul class="meter-list" data-meters="personalServices"></ul>
                    </div>
                </div>
                <p class="personal-actions">
                    <button class="button ghost" type="button" data-personal-home hidden></button>
                    <a class="button ghost" href="{{ route('my-queues.index') }}">Lihat antrean aktif saya</a>
                </p>
            </div>
            <div class="panel analytics-notice" data-personal-empty hidden>
                <p>Riwayat kunjungan Anda belum tercatat. Riwayat muncul sehari setelah Anda pertama kali mengambil antrean.</p>
            </div>
        @else
            <div class="panel analytics-notice">
                <p>@auth Bagian ini hanya tersedia untuk akun masyarakat. @else <a href="{{ route('login') }}">Masuk</a> untuk melihat riwayat kunjungan dan layanan yang sering Anda pakai. @endauth</p>
            </div>
        @endif
    </section>
@endsection

@push('dashboard-script')
<script>
    (() => {
        const CROWD = {
            Sepi: '<span class="crowd-badge crowd-sepi"><span aria-hidden="true">▼</span> Sepi</span>',
            Sedang: '<span class="crowd-badge crowd-sedang"><span aria-hidden="true">■</span> Sedang</span>',
            Ramai: '<span class="crowd-badge crowd-ramai"><span aria-hidden="true">▲</span> Ramai</span>',
        };
        const dateLabel = (value) => new Date(`${value}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

        window.renderDashboard = (data, { empty }) => {
            const D = window.Dashboard;
            const { fmt, pct, esc } = D;
            const form = document.querySelector('[data-analytics-filter]');
            const selected = (name) => form.elements[name].selectedOptions[0];
            const placeName = form.elements.puskesmas.value ? selected('puskesmas').textContent.trim() : 'seluruh Surabaya';
            const serviceName = form.elements.layanan.value ? selected('layanan').textContent.trim() : null;

            document.querySelector('[data-window]').textContent =
                `${placeName}${serviceName ? `, layanan ${serviceName}` : ''} · antrean ${dateLabel(data.window.awal)} – ${dateLabel(data.window.akhir)}`;
            // Tanpa jadwal sama sekali, keramaian tidak bermakna: tampilkan "–", bukan "Sepi 0%".
            const closed = data.kpi.jadwal_per_minggu === 0;
            D.setKpi('keramaian', closed ? '–' : data.kpi.keramaian);
            D.setKpi('utilisasi', closed ? 'tidak ada jadwal' : `${pct(data.kpi.utilisasi)} kuota terisi`);
            D.setKpi('hari_tersepi', data.kpi.hari_tersepi ?? '–');
            D.setKpi('jadwal', fmt(data.kpi.jadwal_per_minggu));
            D.setKpi('jadwal_detail', data.schedule.mode === 'puskesmas' ? 'layanan × hari buka' : 'layanan × hari di semua puskesmas');
            document.querySelector('[data-empty-title]').textContent = closed && serviceName
                ? `${serviceName} belum buka di ${placeName}`
                : 'Belum ada antrean untuk pilihan ini';
            document.querySelector('[data-empty-text]').textContent = closed && serviceName
                ? 'Lihat puskesmas lain yang membuka layanan ini di bagian “Puskesmas yang lebih sepi” di bawah.'
                : 'Coba pilih puskesmas atau layanan lain.';

            renderPersonal(data.personal, D);
            renderAlternatives(data, D, placeName, serviceName);
            if (empty) return;

            // Bagian 2: satu bar per hari (satu warna), label keramaian dengan ikon + teks.
            document.querySelector('[data-meters="days"]').innerHTML = data.days.map((day) => day.buka
                ? `<li><div class="meter-head"><span class="meter-name">${esc(day.hari)}</span>${CROWD[day.keramaian]}<strong>${pct(day.utilisasi)}</strong></div>
                       ${D.meter(day.utilisasi)}
                       <small class="analytics-muted">rata-rata ${day.rata_antrean.toLocaleString('id-ID')} antrean per hari${form.elements.puskesmas.value ? '' : ' (total semua puskesmas)'}</small></li>`
                : `<li class="day-closed"><div class="meter-head"><span class="meter-name">${esc(day.hari)}</span><span class="analytics-muted">Tidak ada jadwal</span></div></li>`
            ).join('');

            // Bagian 3
            const schedule = data.schedule;
            const byKey = Object.fromEntries(schedule.cells.map((c) => [`${c.service}|${c.day}`, c]));
            const single = schedule.mode === 'puskesmas';
            document.querySelector('[data-schedule-note]').textContent = single
                ? 'Angka = kuota antrean layanan pada hari itu. “–” = layanan tidak buka. Berdasarkan jadwal aktif terbaru.'
                : `Angka = jumlah puskesmas (dari ${fmt(schedule.total_puskesmas)}) yang membuka layanan pada hari itu. Pilih satu puskesmas untuk melihat jadwalnya.`;
            const total = Math.max(1, schedule.total_puskesmas);
            document.querySelector('[data-heatmap="schedule"]').innerHTML = D.heatTable(schedule.days, schedule.services, 'Layanan', (service, day) => {
                const cell = byKey[`${service}|${day}`];
                if (!cell) return D.emptyCell('–', `${service}, ${day}: tidak buka`);
                if (single) return D.heatCell(Math.min(4, Math.floor(cell.kapasitas / 25)), fmt(cell.kapasitas), `${service}, ${day}: kuota ${fmt(cell.kapasitas)}`);
                return D.heatCell(Math.min(4, Math.floor((cell.puskesmas / total) * 5)), fmt(cell.puskesmas), `${service}, ${day}: ${fmt(cell.puskesmas)} puskesmas buka`);
            });
            D.legend(document.querySelector('[data-legend="schedule"]'), single
                ? ['< 25 kuota', '25–49', '50–74', '75–99', '≥ 100']
                : ['< 20% puskesmas', '20–39%', '40–59%', '60–79%', '≥ 80%']);

        };

        function renderAlternatives(data, D, placeName, serviceName) {
            const hasPlace = !!document.querySelector('[data-analytics-filter]').elements.puskesmas.value;
            document.querySelector('[data-alternatives-note]').textContent =
                `Lima puskesmas dengan kuota terisi paling rendah${serviceName ? ` untuk layanan ${serviceName}` : ''}${hasPlace ? `, selain ${placeName}` : ''}.`;
            document.querySelector('[data-list="alternatives"]').innerHTML = data.alternatives.map((alt) => `
                <li class="panel alt-card">
                    <div><a href="${D.esc(alt.url)}">${D.esc(alt.nama)}</a><small>Kec. ${D.esc(alt.kecamatan)}</small></div>
                    <div class="alt-meter"><div class="meter-head">${CROWD[alt.keramaian]}<strong>${D.pct(alt.utilisasi)}</strong></div>${D.meter(alt.utilisasi)}</div>
                </li>`).join('') || '<li class="analytics-muted">Belum ada puskesmas lain dengan layanan ini.</li>';
        }

        function renderPersonal(personal, D) {
            const box = document.querySelector('[data-personal]');
            if (!box) return;
            const empty = !personal;
            box.hidden = empty;
            document.querySelector('[data-personal-empty]').hidden = !empty;
            if (empty) return;

            D.setKpi('p_kunjungan', D.fmt(personal.kunjungan));
            D.setKpi('p_selesai', D.fmt(personal.selesai));
            D.setKpi('p_batal', D.fmt(personal.batal));
            D.draw('personalMonths', { type: 'column', data: personal.bulanan, axisXTitle: 'Bulan', axisYTitle: 'Kunjungan', style: { palette: [D.SERIES[0]] } });

            const max = Math.max(1, ...personal.layanan.map((s) => s.jumlah));
            document.querySelector('[data-meters="personalServices"]').innerHTML = personal.layanan.map((s) => `
                <li><div class="meter-head"><span class="meter-name">${D.esc(s.layanan)}</span><strong>${D.fmt(s.jumlah)}×</strong></div>${D.meter((s.jumlah / max) * 100)}</li>`).join('');

            const home = document.querySelector('[data-personal-home]');
            home.hidden = !personal.puskesmas_utama;
            if (personal.puskesmas_utama) {
                home.textContent = `Lihat keramaian ${personal.puskesmas_utama.nama}`;
                home.onclick = () => { D.setFilter('puskesmas', personal.puskesmas_utama.id); document.querySelector('#ringkasan').scrollIntoView(); };
            }
        }
    })();
</script>
@endpush

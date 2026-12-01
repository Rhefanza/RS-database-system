<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard publik (tanpa login) dan bagian "Riwayat saya" untuk masyarakat yang login.
 *
 * Bagian umum membaca fact turunan untuk 4 minggu terakhir yang ada di data warehouse:
 * - fact_utilisasi_jadwal_harian → tingkat keramaian per hari dan puskesmas yang lebih sepi
 * - fact_cakupan_layanan         → jadwal layanan per hari (kondisi jadwal aktif saat ETL)
 * Bagian pribadi membaca fact_aktivitas_pasien_bulanan, dim_pasien, dan fact_antrean milik akun itu saja.
 *
 * Tidak ada data pasien lain yang dikirim ke halaman publik.
 */
class PublicDashboard
{
    /** Rentang "keramaian terkini" dihitung mundur dari tanggal terakhir di data warehouse. */
    public const WINDOW_DAYS = 28;

    /** Batas label keramaian untuk pengunjung (berbeda dari label kapasitas untuk petugas). */
    public const QUIET_BELOW = 30;

    public const BUSY_ABOVE = 70;

    private const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    private const MONTHS = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    private const CACHE_TTL_SECONDS = 86400;

    private Connection $dw;

    /** @param  array{puskesmas?: int|string|null, layanan?: int|string|null}  $filters  puskesmas = ID puskesmas aplikasi */
    public function __construct(private array $filters = [])
    {
        $this->dw = DB::connection('dw');
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return $this->remember('meta', function () {
            $coverage = $this->dw->selectOne(
                'SELECT MIN(w.tanggal) AS awal, MAX(w.tanggal) AS akhir, COALESCE(SUM(f.jumlah_daftar), 0) AS total
                 FROM fact_utilisasi_jadwal_harian f JOIN dim_waktu w ON w.waktu_key = f.waktu_key'
            );

            return [
                'coverage' => ['awal' => $coverage->awal, 'akhir' => $coverage->akhir, 'total' => (int) $coverage->total],
                'puskesmas' => $this->dw->table('dim_puskesmas')->orderBy('kecamatan')->orderBy('nama_puskesmas')
                    ->get(['puskesmas_id', 'nama_puskesmas', 'kecamatan'])
                    ->groupBy('kecamatan')
                    ->map(fn ($rows) => $rows->map(fn ($row) => ['value' => (int) $row->puskesmas_id, 'label' => $row->nama_puskesmas])->values())
                    ->all(),
                'layanan' => $this->dw->table('dim_layanan')->orderBy('nama_layanan')->get(['layanan_key', 'nama_layanan'])
                    ->map(fn ($row) => ['value' => (int) $row->layanan_key, 'label' => $row->nama_layanan])->all(),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->remember('payload', fn () => $this->buildPayload());
    }

    /** @return array<string, mixed> */
    private function buildPayload(): array
    {
        $last = $this->dw->selectOne('SELECT MAX(w.tanggal) AS akhir FROM fact_utilisasi_jadwal_harian f JOIN dim_waktu w ON w.waktu_key = f.waktu_key')->akhir;
        $end = $last ? Carbon::parse($last) : Carbon::today();
        $start = $end->copy()->subDays(self::WINDOW_DAYS - 1);

        [$where, $bindings] = $this->where($start, $end);
        $from = "FROM fact_utilisasi_jadwal_harian f
                 JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
                 JOIN dim_jadwal j    ON j.jadwal_key    = f.jadwal_key
                 JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
                 {$where}";

        $total = $this->dw->selectOne(
            "SELECT COALESCE(SUM(f.jumlah_daftar), 0) AS daftar, COALESCE(SUM(f.jumlah_terisi), 0) AS terisi, COALESCE(SUM(f.kapasitas), 0) AS kapasitas {$from}",
            $bindings
        );
        $days = $this->days($from, $bindings);
        $schedule = $this->schedule();
        $openDays = array_values(array_filter($days, fn ($day) => $day['buka']));
        $quietest = $openDays ? collect($openDays)->sortBy('utilisasi')->first() : null;

        return [
            'window' => ['awal' => $start->toDateString(), 'akhir' => $end->toDateString(), 'hari' => self::WINDOW_DAYS],
            'kpi' => [
                'total' => (int) $total->daftar,
                'utilisasi' => $this->percent($total->terisi, $total->kapasitas),
                'keramaian' => $this->crowd($this->percent($total->terisi, $total->kapasitas)),
                'hari_tersepi' => $quietest['hari'] ?? null,
                'jadwal_per_minggu' => $schedule['slot_per_minggu'],
            ],
            'days' => $days,
            'schedule' => $schedule,
            'alternatives' => $this->alternatives($start, $end),
        ];
    }

    /** Filter umum: rentang 4 minggu, puskesmas (opsional), layanan (opsional). */
    private function where(Carbon $start, Carbon $end, bool $withPuskesmas = true): array
    {
        $conditions = ['w.tanggal BETWEEN ? AND ?'];
        $bindings = [$start->toDateString(), $end->toDateString()];
        if ($withPuskesmas && ! empty($this->filters['puskesmas'])) {
            $conditions[] = 'p.puskesmas_id = ?';
            $bindings[] = (int) $this->filters['puskesmas'];
        }
        if (! empty($this->filters['layanan'])) {
            $conditions[] = 'f.layanan_key = ?';
            $bindings[] = (int) $this->filters['layanan'];
        }

        return ['WHERE '.implode(' AND ', $conditions), $bindings];
    }

    /** Keramaian per hari (Senin–Minggu). Hari tanpa jadwal ditandai tutup. */
    private function days(string $from, array $bindings): array
    {
        $rows = collect($this->dw->select(
            "SELECT j.hari, SUM(f.jumlah_terisi) AS terisi, SUM(f.kapasitas) AS kapasitas, COUNT(DISTINCT f.waktu_key) AS tanggal,
                    SUM(f.jumlah_daftar) AS daftar
             {$from} GROUP BY j.hari",
            $bindings
        ))->keyBy(fn ($row) => strtoupper((string) $row->hari));

        $days = [];
        foreach (self::DAYS as $day) {
            $row = $rows[strtoupper($day)] ?? null;
            $open = $row && (int) $row->kapasitas > 0;
            $utilisasi = $open ? $this->percent($row->terisi, $row->kapasitas) : 0.0;
            $days[] = [
                'hari' => $day,
                'buka' => $open,
                'utilisasi' => $utilisasi,
                'keramaian' => $open ? $this->crowd($utilisasi) : null,
                'rata_antrean' => $open && (int) $row->tanggal > 0 ? round((int) $row->daftar / (int) $row->tanggal, 1) : 0.0,
            ];
        }

        return $days;
    }

    /**
     * Jadwal layanan per hari dari fact_cakupan_layanan.
     * - Satu puskesmas dipilih: sel = total kapasitas layanan pada hari itu (0 = tutup).
     * - Seluruh kota: sel = jumlah puskesmas yang membuka layanan pada hari itu.
     */
    private function schedule(): array
    {
        $conditions = [];
        $bindings = [];
        $single = ! empty($this->filters['puskesmas']);
        if ($single) {
            $conditions[] = 'p.puskesmas_id = ?';
            $bindings[] = (int) $this->filters['puskesmas'];
        }
        if (! empty($this->filters['layanan'])) {
            $conditions[] = 'c.layanan_key = ?';
            $bindings[] = (int) $this->filters['layanan'];
        }
        $where = $conditions ? 'WHERE '.implode(' AND ', $conditions) : '';

        $rows = $this->dw->select(
            "SELECT l.nama_layanan, c.urutan_hari,
                    SUM(c.is_tersedia) AS puskesmas_buka, SUM(c.total_kapasitas) AS kapasitas
             FROM fact_cakupan_layanan c
             JOIN dim_puskesmas p ON p.puskesmas_key = c.puskesmas_key
             JOIN dim_layanan l   ON l.layanan_key   = c.layanan_key
             {$where}
             GROUP BY l.nama_layanan, c.urutan_hari",
            $bindings
        );
        $services = array_values(array_unique(array_map(fn ($row) => $row->nama_layanan, $rows)));
        sort($services);
        $totalPuskesmas = (int) $this->dw->selectOne(
            'SELECT COUNT(DISTINCT c.puskesmas_key) AS jumlah FROM fact_cakupan_layanan c JOIN dim_puskesmas p ON p.puskesmas_key = c.puskesmas_key '.($single ? 'WHERE p.puskesmas_id = ?' : ''),
            $single ? [(int) $this->filters['puskesmas']] : []
        )->jumlah;

        return [
            'mode' => $single ? 'puskesmas' : 'kota',
            'days' => array_values(self::DAYS),
            'services' => $services,
            'total_puskesmas' => $totalPuskesmas,
            'cells' => array_map(fn ($row) => [
                'service' => $row->nama_layanan,
                'day' => self::DAYS[(int) $row->urutan_hari] ?? '',
                'puskesmas' => (int) $row->puskesmas_buka,
                'kapasitas' => (int) $row->kapasitas,
            ], array_values(array_filter($rows, fn ($row) => (int) $row->puskesmas_buka > 0))),
            'slot_per_minggu' => array_sum(array_map(fn ($row) => (int) $row->puskesmas_buka, $rows)),
        ];
    }

    /** Lima puskesmas dengan keramaian terendah (untuk layanan terpilih), selain puskesmas yang sedang dilihat. */
    private function alternatives(Carbon $start, Carbon $end): array
    {
        [$where, $bindings] = $this->where($start, $end, false);
        // Puskesmas yang sedang dilihat tidak ikut disarankan sebagai alternatif.
        $exclude = '';
        if (! empty($this->filters['puskesmas'])) {
            $exclude = ' AND p.puskesmas_id <> ?';
            $bindings[] = (int) $this->filters['puskesmas'];
        }
        $rows = $this->dw->select(
            "SELECT p.puskesmas_id, p.nama_puskesmas, p.kecamatan, SUM(f.jumlah_terisi) AS terisi, SUM(f.kapasitas) AS kapasitas
             FROM fact_utilisasi_jadwal_harian f
             JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
             JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
             {$where}{$exclude}
             GROUP BY p.puskesmas_id, p.nama_puskesmas, p.kecamatan
             HAVING SUM(f.kapasitas) > 0",
            $bindings
        );

        return collect($rows)
            ->map(fn ($row) => [
                'id' => (int) $row->puskesmas_id,
                'nama' => $row->nama_puskesmas,
                'kecamatan' => $row->kecamatan,
                'utilisasi' => $this->percent($row->terisi, $row->kapasitas),
                'keramaian' => $this->crowd($this->percent($row->terisi, $row->kapasitas)),
                'url' => route('puskesmas.show', (int) $row->puskesmas_id),
            ])
            ->sortBy([['utilisasi', 'asc'], ['nama', 'asc']])
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * Riwayat pribadi masyarakat yang login. Hanya data akun ini; di-cache per akun.
     *
     * @return array<string, mixed>|null  null bila akun belum punya riwayat di data warehouse
     */
    public function personal(int $akunId): ?array
    {
        $data = $this->remember('personal:'.$akunId, function () use ($akunId) {
            $patient = $this->dw->selectOne(
                'SELECT ps.pasien_key, p.puskesmas_id, p.nama_puskesmas
                 FROM dim_pasien ps LEFT JOIN dim_puskesmas p ON p.puskesmas_key = ps.puskesmas_utama_key
                 WHERE ps.akun_id = ?',
                [$akunId]
            );
            if (! $patient) {
                return ['ada' => false];
            }

            $months = $this->dw->select(
                'SELECT tahun, bulan, jumlah_kunjungan, jumlah_selesai, jumlah_batal
                 FROM fact_aktivitas_pasien_bulanan WHERE pasien_key = ? ORDER BY tahun, bulan',
                [$patient->pasien_key]
            );
            $services = $this->dw->select(
                'SELECT l.nama_layanan, COUNT(*) AS jumlah
                 FROM fact_antrean f JOIN dim_layanan l ON l.layanan_key = f.layanan_key
                 WHERE f.akun_id = ? GROUP BY l.nama_layanan ORDER BY jumlah DESC, l.nama_layanan',
                [$akunId]
            );

            return [
                'ada' => true,
                'kunjungan' => array_sum(array_map(fn ($row) => (int) $row->jumlah_kunjungan, $months)),
                'selesai' => array_sum(array_map(fn ($row) => (int) $row->jumlah_selesai, $months)),
                'batal' => array_sum(array_map(fn ($row) => (int) $row->jumlah_batal, $months)),
                'puskesmas_utama' => $patient->puskesmas_id ? ['id' => (int) $patient->puskesmas_id, 'nama' => $patient->nama_puskesmas] : null,
                'bulanan' => array_map(fn ($row) => [
                    'category' => self::MONTHS[(int) $row->bulan].' '.$row->tahun,
                    'value' => (int) $row->jumlah_kunjungan,
                ], $months),
                'layanan' => array_map(fn ($row) => ['layanan' => $row->nama_layanan, 'jumlah' => (int) $row->jumlah], $services),
            ];
        }, withFilters: false);

        return ($data['ada'] ?? false) ? $data : null;
    }

    private function crowd(float $utilisasi): string
    {
        return $utilisasi < self::QUIET_BELOW ? 'Sepi' : ($utilisasi > self::BUSY_ABOVE ? 'Ramai' : 'Sedang');
    }

    private function percent(mixed $part, mixed $whole): float
    {
        return (float) $whole > 0 ? round(100 * (float) $part / (float) $whole, 1) : 0.0;
    }

    /** Cache per filter; versinya ikut WarehouseAnalytics sehingga kosong setiap ETL selesai. */
    private function remember(string $kind, \Closure $callback, bool $withFilters = true): array
    {
        $filters = $withFilters ? [(string) ($this->filters['puskesmas'] ?? ''), (string) ($this->filters['layanan'] ?? '')] : [];
        $key = 'dw-public:'.WarehouseAnalytics::cacheVersion().':'.$kind.':'.md5(json_encode($filters));

        return Cache::remember($key, self::CACHE_TTL_SECONDS, $callback);
    }
}

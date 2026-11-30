<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Query OLAP ke data warehouse (koneksi "dw") untuk dashboard analitik.
 *
 * Hasilnya sudah berbentuk data chart GPT-Vis (category/value/group, time/value/group, dll.)
 * sehingga Blade cukup meneruskannya ke gptVis.render().
 *
 * Catatan ukuran:
 * - kapasitas_jadwal berulang di setiap baris antrean pada jadwal & tanggal yang sama, sehingga
 *   kapasitas selalu diambil MAX per (jadwal, tanggal) lalu dijumlahkan, tidak pernah di-SUM per baris.
 * - Utilisasi = antrean yang tidak dibatalkan / kapasitas semua slot jadwal × tanggal
 *   (fact_utilisasi_jadwal_harian, termasuk slot tanpa pendaftar).
 * - DW hanya menyimpan status akhir antrean, sehingga tidak ada metrik waktu tunggu.
 *
 * Kinerja:
 * - Ringkasan, tren, dan wilayah membaca agg_antrean_harian (fakta yang sudah dijumlahkan per tanggal × jadwal × status);
 *   kapasitas, jadwal, cakupan, dan pasien membaca fact_utilisasi_jadwal_harian, fact_cakupan_layanan, dan
 *   fact_aktivitas_pasien_bulanan. Hanya "pasien unik" (COUNT DISTINCT akun_id) yang membaca fact_antrean.
 * - Hasil di-cache per kombinasi filter dan dikosongkan setiap kali ETL selesai (flushCache()).
 */
class WarehouseAnalytics
{
    public const STATUS_GROUPS = ['Selesai', 'Dibatalkan', 'Aktif'];

    /** Pasien perlu perhatian (dashboard petugas): minimal kunjungan agar rasio batal bermakna. */
    private const ATTENTION_MIN_VISITS = 5;

    private const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    private const MONTHS = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** Tren harian sampai 31 tanggal, mingguan sampai ±6 bulan, selebihnya bulanan. */
    private const MAX_DAILY_DATES = 31;

    private const MAX_WEEKLY_DATES = 180;

    private const STATUS_GROUP_SQL = "CASE f.status_antrean WHEN 'COMPLETED' THEN 'Selesai' WHEN 'CANCELLED' THEN 'Dibatalkan' ELSE 'Aktif' END";

    private const CACHE_VERSION_KEY = 'dw-analytics:version';

    private const CACHE_TTL_SECONDS = 86400;

    private Connection $dw;

    /** Dipanggil setelah ETL: mengganti versi cache sehingga semua hasil lama diabaikan. */
    public static function flushCache(): void
    {
        Cache::forever(self::CACHE_VERSION_KEY, (string) microtime(true));
    }

    /** Versi cache saat ini; dipakai juga oleh PublicDashboard agar ikut kosong setelah ETL. */
    public static function cacheVersion(): string
    {
        return (string) Cache::get(self::CACHE_VERSION_KEY, '0');
    }

    /**
     * @param  array{tahun?: int|string|null, bulan?: int|string|null, kecamatan?: string|null, layanan?: int|string|null}  $filters
     * @param  int|null  $puskesmasId  ID puskesmas asal (dari tabel aplikasi) untuk dashboard petugas.
     */
    public function __construct(private array $filters = [], private ?int $puskesmasId = null)
    {
        $this->dw = DB::connection('dw');
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->remember('payload', fn () => $this->buildPayload());
    }

    /** @return array<string, mixed> */
    private function buildPayload(): array
    {
        [$where, $bindings] = $this->where();
        // Alias "f" menunjuk tabel agregat; kolomnya sejalan dengan fact_antrean.
        $from = "FROM agg_antrean_harian f
                 JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
                 JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
                 JOIN dim_layanan l   ON l.layanan_key   = f.layanan_key
                 JOIN dim_jadwal j    ON j.jadwal_key    = f.jadwal_key
                 {$where}";

        $common = [
            'kpi' => $this->kpi($from, $bindings, $where),
            'trend' => $this->trend($from, $bindings),
        ];

        $slotFrom = $this->slotFrom($where);

        // Petugas: Ringkasan, Tren, Jadwal & utilisasi, Cakupan layanan per hari, Pasien perlu perhatian.
        if ($this->puskesmasId) {
            return $common + [
                'region' => null,
                'schedules' => $this->schedules($slotFrom, $bindings),
                'coverage' => $this->puskesmasCoverage(),
                'patients' => $this->attentionPatients(),
            ];
        }

        // Admin: Ringkasan, Tren, Wilayah, Kapasitas, Cakupan, dan Pasien.

        return $common + [
            'region' => $this->region($from, $bindings),
            'dayService' => $this->dayService($slotFrom, $bindings),
            'serviceUtilization' => $this->serviceUtilization($slotFrom, $bindings),
            'coverage' => $this->coverage(),
            'patients' => $this->patients(),
        ];
    }

    /**
     * fact_utilisasi_jadwal_harian (alias "f") dengan dimensi yang sama seperti agregat,
     * sehingga klausa WHERE dari where() dapat dipakai ulang. Satu baris = satu slot jadwal × tanggal,
     * termasuk slot tanpa pendaftar, jadi kapasitas aman dijumlahkan.
     */
    private function slotFrom(string $where): string
    {
        return "FROM fact_utilisasi_jadwal_harian f
                JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
                JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
                JOIN dim_layanan l   ON l.layanan_key   = f.layanan_key
                JOIN dim_jadwal j    ON j.jadwal_key    = f.jadwal_key
                {$where}";
    }

    /** Heatmap hari × layanan: rata-rata utilisasi slot (terisi ÷ kapasitas). */
    private function dayService(string $slotFrom, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT j.hari, l.nama_layanan, SUM(f.jumlah_terisi) AS terisi, SUM(f.kapasitas) AS kapasitas
             {$slotFrom} GROUP BY j.hari, l.nama_layanan",
            $bindings
        );

        $dayNames = array_combine(array_map('strtoupper', self::DAYS), self::DAYS);
        $services = [];
        $cells = [];
        foreach ($rows as $row) {
            $day = $dayNames[strtoupper((string) $row->hari)] ?? null;
            if (! $day) {
                continue;
            }
            $services[$row->nama_layanan] = true;
            $cells[] = [
                'day' => $day,
                'service' => $row->nama_layanan,
                'utilisasi' => $this->percent($row->terisi, $row->kapasitas),
                'terisi' => (int) $row->terisi,
                'kapasitas' => (int) $row->kapasitas,
            ];
        }
        $services = array_keys($services);
        sort($services);

        return ['days' => array_values(self::DAYS), 'services' => $services, 'cells' => $cells];
    }

    /** Meter list: utilisasi per layanan, tertinggi lebih dulu. */
    private function serviceUtilization(string $slotFrom, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT l.nama_layanan, SUM(f.jumlah_terisi) AS terisi, SUM(f.kapasitas) AS kapasitas, COUNT(*) AS slot
             {$slotFrom} GROUP BY l.nama_layanan",
            $bindings
        );

        return collect($rows)
            ->map(fn ($row) => [
                'layanan' => $row->nama_layanan,
                'utilisasi' => $this->percent($row->terisi, $row->kapasitas),
                'terisi' => (int) $row->terisi,
                'kapasitas' => (int) $row->kapasitas,
                'slot' => (int) $row->slot,
            ])
            ->sortByDesc('utilisasi')
            ->values()
            ->all();
    }

    /**
     * Cakupan layanan dari fact_cakupan_layanan (kondisi jadwal aktif saat ETL, tidak terikat tahun/bulan).
     * Baris = kecamatan, atau puskesmas jika satu kecamatan dipilih. Nilai sel = jumlah hari per minggu
     * layanan itu tersedia di wilayah tersebut (0–7).
     */
    private function coverage(): array
    {
        $conditions = [];
        $bindings = [];
        $byPuskesmas = ! empty($this->filters['kecamatan']);
        if ($byPuskesmas) {
            $conditions[] = 'p.kecamatan = ?';
            $bindings[] = $this->filters['kecamatan'];
        }
        if (! empty($this->filters['layanan'])) {
            $conditions[] = 'c.layanan_key = ?';
            $bindings[] = (int) $this->filters['layanan'];
        }
        $where = $conditions ? 'WHERE '.implode(' AND ', $conditions) : '';
        $from = "FROM fact_cakupan_layanan c
                 JOIN dim_puskesmas p ON p.puskesmas_key = c.puskesmas_key
                 JOIN dim_layanan l   ON l.layanan_key   = c.layanan_key
                 {$where}";
        $level = $byPuskesmas ? 'p.nama_puskesmas' : 'p.kecamatan';

        $rows = $this->dw->select(
            "SELECT {$level} AS wilayah, l.nama_layanan,
                    COUNT(DISTINCT CASE WHEN c.is_tersedia = 1 THEN c.urutan_hari END) AS hari
             {$from} GROUP BY {$level}, l.nama_layanan",
            $bindings
        );
        $regions = array_values(array_unique(array_map(fn ($row) => $row->wilayah, $rows)));
        $services = array_values(array_unique(array_map(fn ($row) => $row->nama_layanan, $rows)));
        sort($regions);
        sort($services);

        // Pasangan puskesmas × layanan yang tidak punya jadwal aktif sama sekali.
        $pairs = $this->dw->select(
            "SELECT p.nama_puskesmas, p.kecamatan, l.nama_layanan, SUM(c.is_tersedia) AS slot
             {$from} GROUP BY p.puskesmas_key, p.nama_puskesmas, p.kecamatan, l.nama_layanan
             ORDER BY p.kecamatan, p.nama_puskesmas, l.nama_layanan",
            $bindings
        );
        $gaps = array_values(array_filter($pairs, fn ($row) => (int) $row->slot === 0));
        $available = count($pairs) - count($gaps);

        return [
            'level' => $byPuskesmas ? 'puskesmas' : 'kecamatan',
            'regions' => $regions,
            'services' => $services,
            'cells' => array_map(fn ($row) => ['region' => $row->wilayah, 'service' => $row->nama_layanan, 'hari' => (int) $row->hari], $rows),
            'gaps' => array_map(fn ($row) => ['puskesmas' => $row->nama_puskesmas, 'kecamatan' => $row->kecamatan, 'layanan' => $row->nama_layanan], $gaps),
            'tersedia' => $available,
            'total' => count($pairs),
            'persen' => $this->percent($available, count($pairs)),
        ];
    }

    /** Petugas: satu baris per jadwal di puskesmasnya, dengan utilisasi dan rata-rata terisi per hari buka. */
    private function schedules(string $slotFrom, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT f.jadwal_key, j.hari, l.nama_layanan, j.nama_dokter, MAX(f.kapasitas) AS kapasitas, COUNT(*) AS slot,
                    SUM(f.jumlah_daftar) AS daftar, SUM(f.jumlah_terisi) AS terisi, SUM(f.jumlah_batal) AS batal,
                    SUM(f.kapasitas) AS total_kapasitas
             {$slotFrom} GROUP BY f.jadwal_key, j.hari, l.nama_layanan, j.nama_dokter",
            $bindings
        );
        $dayOrder = array_flip(array_map('strtoupper', self::DAYS));

        return collect($rows)
            ->map(fn ($row) => [
                'hari' => self::DAYS[($dayOrder[strtoupper((string) $row->hari)] ?? 0)] ?? ucfirst(strtolower((string) $row->hari)),
                'urutan_hari' => $dayOrder[strtoupper((string) $row->hari)] ?? 8,
                'layanan' => $row->nama_layanan,
                'dokter' => $row->nama_dokter ?: '-',
                'kapasitas' => (int) $row->kapasitas,
                'hari_buka' => (int) $row->slot,
                'rata_terisi' => (int) $row->slot > 0 ? round((int) $row->terisi / (int) $row->slot, 1) : 0.0,
                'utilisasi' => $this->percent($row->terisi, $row->total_kapasitas),
                'persen_batal' => $this->percent($row->batal, $row->daftar),
            ])
            ->sortBy([['urutan_hari', 'asc'], ['layanan', 'asc']])
            ->values()
            ->all();
    }

    /** Petugas: grid layanan × hari di puskesmasnya (kondisi jadwal aktif saat ETL, tanpa filter waktu). */
    private function puskesmasCoverage(): array
    {
        $conditions = ['p.puskesmas_id = ?'];
        $bindings = [$this->puskesmasId];
        if (! empty($this->filters['layanan'])) {
            $conditions[] = 'c.layanan_key = ?';
            $bindings[] = (int) $this->filters['layanan'];
        }
        $rows = $this->dw->select(
            'SELECT l.nama_layanan, c.urutan_hari, c.is_tersedia, c.jumlah_dokter, c.total_kapasitas
             FROM fact_cakupan_layanan c
             JOIN dim_puskesmas p ON p.puskesmas_key = c.puskesmas_key
             JOIN dim_layanan l   ON l.layanan_key   = c.layanan_key
             WHERE '.implode(' AND ', $conditions),
            $bindings
        );

        $services = array_values(array_unique(array_map(fn ($row) => $row->nama_layanan, $rows)));
        sort($services);
        $open = array_values(array_filter($rows, fn ($row) => (int) $row->is_tersedia === 1));
        $openServices = array_unique(array_map(fn ($row) => $row->nama_layanan, $open));

        return [
            'days' => array_values(self::DAYS),
            'services' => $services,
            'cells' => array_map(fn ($row) => [
                'service' => $row->nama_layanan,
                'day' => self::DAYS[(int) $row->urutan_hari] ?? '',
                'kapasitas' => (int) $row->total_kapasitas,
                'dokter' => (int) $row->jumlah_dokter,
            ], $open),
            'slot_per_minggu' => count($open),
            'kapasitas_per_minggu' => array_sum(array_map(fn ($row) => (int) $row->total_kapasitas, $open)),
            'layanan_tanpa_jadwal' => array_values(array_diff($services, $openServices)),
        ];
    }

    /**
     * Petugas: pasien yang puskesmas utamanya puskesmas ini, diurutkan dari rasio batal tertinggi.
     * Hanya pasien dengan cukup banyak kunjungan agar rasio tidak menyesatkan.
     */
    private function attentionPatients(): array
    {
        $conditions = ['p.puskesmas_id = ?'];
        $bindings = [$this->puskesmasId];
        foreach (['tahun', 'bulan'] as $key) {
            if (! empty($this->filters[$key])) {
                $conditions[] = "a.{$key} = ?";
                $bindings[] = (int) $this->filters[$key];
            }
        }
        $from = 'FROM fact_aktivitas_pasien_bulanan a
                 JOIN dim_pasien ps    ON ps.pasien_key   = a.pasien_key
                 JOIN dim_puskesmas p  ON p.puskesmas_key = a.puskesmas_utama_key
                 WHERE '.implode(' AND ', $conditions);

        $total = $this->dw->selectOne("SELECT COUNT(DISTINCT a.pasien_key) AS pasien {$from}", $bindings);
        $rows = $this->dw->select(
            "SELECT ps.nama_lengkap, SUM(a.jumlah_kunjungan) AS kunjungan, SUM(a.jumlah_batal) AS batal
             {$from}
             GROUP BY a.pasien_key, ps.nama_lengkap
             HAVING SUM(a.jumlah_kunjungan) >= ".self::ATTENTION_MIN_VISITS.'
             ORDER BY SUM(a.jumlah_batal) * 1.0 / SUM(a.jumlah_kunjungan) DESC, SUM(a.jumlah_batal) DESC
             LIMIT 10',
            $bindings
        );

        return [
            'pasien' => (int) $total->pasien,
            'min_kunjungan' => self::ATTENTION_MIN_VISITS,
            'rows' => array_map(fn ($row) => [
                'nama' => $row->nama_lengkap,
                'kunjungan' => (int) $row->kunjungan,
                'batal' => (int) $row->batal,
                'rasio_batal' => $this->percent($row->batal, $row->kunjungan),
            ], $rows),
        ];
    }

    /**
     * Aktivitas pasien dari fact_aktivitas_pasien_bulanan. Fakta ini per pasien × bulan (bukan per layanan),
     * jadi filter layanan tidak berlaku; filter kecamatan memakai kecamatan puskesmas utama pasien.
     */
    private function patients(): array
    {
        $conditions = [];
        $bindings = [];
        foreach (['tahun', 'bulan'] as $key) {
            if (! empty($this->filters[$key])) {
                $conditions[] = "a.{$key} = ?";
                $bindings[] = (int) $this->filters[$key];
            }
        }
        if (! empty($this->filters['kecamatan'])) {
            $conditions[] = 'p.kecamatan = ?';
            $bindings[] = $this->filters['kecamatan'];
        }
        $from = 'FROM fact_aktivitas_pasien_bulanan a
                 LEFT JOIN dim_puskesmas p ON p.puskesmas_key = a.puskesmas_utama_key
                 '.($conditions ? 'WHERE '.implode(' AND ', $conditions) : '');

        $total = $this->dw->selectOne(
            "SELECT COUNT(DISTINCT a.pasien_key) AS pasien, COALESCE(SUM(a.is_pasien_baru), 0) AS baru,
                    COALESCE(SUM(a.jumlah_kunjungan), 0) AS kunjungan
             {$from}",
            $bindings
        );
        $months = $this->dw->select(
            "SELECT a.tahun, a.bulan, COUNT(*) AS aktif, SUM(a.is_pasien_baru) AS baru
             {$from} GROUP BY a.tahun, a.bulan ORDER BY a.tahun, a.bulan",
            $bindings
        );

        $series = [];
        foreach ($months as $row) {
            $label = self::MONTHS[(int) $row->bulan].' '.$row->tahun;
            $series[] = ['time' => $label, 'value' => (int) $row->aktif, 'group' => 'Pasien aktif'];
            $series[] = ['time' => $label, 'value' => (int) $row->baru, 'group' => 'Pasien baru'];
        }

        return [
            'pasien' => (int) $total->pasien,
            'baru' => (int) $total->baru,
            'kunjungan_per_pasien' => (int) $total->pasien > 0 ? round((int) $total->kunjungan / (int) $total->pasien, 1) : 0.0,
            'series' => $series,
        ];
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return $this->remember('meta', fn () => $this->buildMeta());
    }

    /** @return array<string, mixed> */
    private function buildMeta(): array
    {
        $scope = $this->puskesmasId ? 'WHERE p.puskesmas_id = ?' : '';
        $bindings = $this->puskesmasId ? [$this->puskesmasId] : [];
        $coverage = $this->dw->selectOne(
            "SELECT MIN(w.tanggal) AS awal, MAX(w.tanggal) AS akhir, COALESCE(SUM(f.jumlah_antrean), 0) AS total
             FROM agg_antrean_harian f
             JOIN dim_waktu w ON w.waktu_key = f.waktu_key
             JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key {$scope}",
            $bindings
        );

        return [
            'coverage' => ['awal' => $coverage->awal, 'akhir' => $coverage->akhir, 'total' => (int) $coverage->total],
            'puskesmas' => $this->puskesmasId
                ? $this->dw->table('dim_puskesmas')->where('puskesmas_id', $this->puskesmasId)->value('nama_puskesmas')
                : null,
            'options' => [
                'tahun' => $this->dw->table('dim_waktu')->distinct()->orderByDesc('tahun')->pluck('tahun')->map(fn ($year) => (int) $year)->values(),
                'bulan' => collect(self::MONTHS)->map(fn ($name, $number) => ['value' => $number, 'label' => $name])->values(),
                'kecamatan' => $this->puskesmasId ? [] : $this->dw->table('dim_puskesmas')->whereNotNull('kecamatan')->distinct()->orderBy('kecamatan')->pluck('kecamatan'),
                'layanan' => $this->dw->table('dim_layanan')->orderBy('nama_layanan')->get(['layanan_key', 'nama_layanan'])
                    ->map(fn ($row) => ['value' => (int) $row->layanan_key, 'label' => $row->nama_layanan]),
            ],
        ];
    }

    /** SLICE & DICE: setiap filter mengunci satu dimensi; petugas selalu dikunci ke puskesmasnya. */
    private function where(): array
    {
        $conditions = [];
        $bindings = [];
        if ($this->puskesmasId) {
            $conditions[] = 'p.puskesmas_id = ?';
            $bindings[] = $this->puskesmasId;
        }
        if (! empty($this->filters['tahun'])) {
            $conditions[] = 'w.tahun = ?';
            $bindings[] = (int) $this->filters['tahun'];
        }
        if (! empty($this->filters['bulan'])) {
            $conditions[] = 'w.bulan = ?';
            $bindings[] = (int) $this->filters['bulan'];
        }
        if (! $this->puskesmasId && ! empty($this->filters['kecamatan'])) {
            $conditions[] = 'p.kecamatan = ?';
            $bindings[] = $this->filters['kecamatan'];
        }
        if (! empty($this->filters['layanan'])) {
            $conditions[] = 'f.layanan_key = ?';
            $bindings[] = (int) $this->filters['layanan'];
        }

        return [$conditions ? 'WHERE '.implode(' AND ', $conditions) : '', $bindings];
    }

    /** Satu baris per slot (jadwal × tanggal): kapasitas diambil sekali, bukan dijumlah per antrean. */
    private function slots(string $from, string $extraColumns = '', string $extraGroup = ''): string
    {
        return "SELECT f.jadwal_key, f.waktu_key{$extraColumns},
                       SUM(f.jumlah_antrean) AS jumlah,
                       SUM(f.jumlah_antrean) - SUM(f.jumlah_batal) AS terisi,
                       SUM(f.jumlah_selesai) AS selesai,
                       SUM(f.jumlah_batal) AS batal,
                       MAX(f.kapasitas_jadwal) AS kapasitas
                {$from}
                GROUP BY f.jadwal_key, f.waktu_key{$extraGroup}";
    }

    private function kpi(string $from, array $bindings, string $where): array
    {
        $row = $this->dw->selectOne(
            'SELECT COALESCE(SUM(x.jumlah), 0) AS total, COALESCE(SUM(x.terisi), 0) AS terisi,
                    COALESCE(SUM(x.selesai), 0) AS selesai, COALESCE(SUM(x.batal), 0) AS batal,
                    COALESCE(SUM(x.kapasitas), 0) AS kapasitas
             FROM ('.$this->slots($from).') x',
            $bindings
        );
        // Pasien unik tidak dapat dijumlahkan dari agregat, jadi dihitung dari fakta dengan join seperlunya saja.
        $joins = (str_contains($where, 'w.') ? ' JOIN dim_waktu w ON w.waktu_key = f.waktu_key' : '')
            .(str_contains($where, 'p.') ? ' JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key' : '');
        $pasien = $this->dw->selectOne("SELECT COUNT(DISTINCT f.akun_id) AS jumlah FROM fact_antrean f{$joins} {$where}", $bindings);
        // Utilisasi dari fact_utilisasi_jadwal_harian: slot tanpa pendaftar ikut dihitung sebagai kapasitas kosong.
        $slots = $this->dw->selectOne(
            'SELECT COALESCE(SUM(f.jumlah_terisi), 0) AS terisi, COALESCE(SUM(f.kapasitas), 0) AS kapasitas '.$this->slotFrom($where),
            $bindings
        );

        return [
            'total' => (int) $row->total,
            'pasien' => (int) $pasien->jumlah,
            'persen_selesai' => $this->percent($row->selesai, $row->total),
            'persen_batal' => $this->percent($row->batal, $row->total),
            'persen_utilisasi' => $this->percent($slots->terisi, $slots->kapasitas),
        ];
    }

    /** ROLL-UP: tanggal → minggu → bulan sesuai panjang rentang, dipecah per kelompok status (line, group = status). */
    private function trend(string $from, array $bindings): array
    {
        $group = self::STATUS_GROUP_SQL;
        $rows = $this->dw->select(
            "SELECT w.tanggal, {$group} AS kelompok, SUM(f.jumlah_antrean) AS total
             {$from} GROUP BY w.tanggal, {$group} ORDER BY w.tanggal",
            $bindings
        );

        $dates = count(array_unique(array_map(fn ($row) => $row->tanggal, $rows)));
        $granularity = $dates > self::MAX_WEEKLY_DATES ? 'bulan' : ($dates > self::MAX_DAILY_DATES ? 'minggu' : 'hari');

        // Agregasi periode dilakukan di PHP agar query tetap portabel; titik kosong diisi 0.
        $values = [];
        foreach ($rows as $row) {
            $date = Carbon::parse($row->tanggal);
            $label = match ($granularity) {
                'bulan' => self::MONTHS[$date->month].' '.$date->year,
                'minggu' => 'Mg '.$date->copy()->startOfWeek()->format('d/m/y'),
                default => $date->format('d/m'),
            };
            $values[$label][$row->kelompok] = ($values[$label][$row->kelompok] ?? 0) + (int) $row->total;
        }

        $data = [];
        foreach ($values as $label => $statuses) {
            foreach (self::STATUS_GROUPS as $status) {
                $data[] = ['time' => $label, 'value' => $statuses[$status] ?? 0, 'group' => $status];
            }
        }

        return ['granularity' => $granularity, 'data' => $data];
    }

    /** DRILL-DOWN: kecamatan → puskesmas di kecamatan terpilih. */
    private function region(string $from, array $bindings): array
    {
        $level = empty($this->filters['kecamatan']) ? 'p.kecamatan' : 'p.nama_puskesmas';
        $rows = $this->dw->select("SELECT {$level} AS nama, SUM(f.jumlah_antrean) AS total {$from} GROUP BY {$level} ORDER BY total DESC", $bindings);

        return [
            'level' => empty($this->filters['kecamatan']) ? 'kecamatan' : 'puskesmas',
            'kecamatan' => $this->filters['kecamatan'] ?? null,
            'data' => array_map(fn ($row) => ['category' => $row->nama, 'value' => (int) $row->total], $rows),
        ];
    }

    /** Cache per jenis data, filter, dan cakupan petugas; versinya berganti setiap ETL selesai. */
    private function remember(string $kind, \Closure $callback): array
    {
        $filters = collect(['tahun', 'bulan', 'kecamatan', 'layanan'])
            ->mapWithKeys(fn ($key) => [$key => (string) ($this->filters[$key] ?? '')])
            ->all();
        $version = Cache::get(self::CACHE_VERSION_KEY, '0');
        $key = 'dw-analytics:'.$version.':'.$kind.':'.md5(json_encode([$filters, $this->puskesmasId]));

        return Cache::remember($key, self::CACHE_TTL_SECONDS, $callback);
    }

    private function percent(mixed $part, mixed $whole): float
    {
        return (float) $whole > 0 ? round(100 * (float) $part / (float) $whole, 1) : 0.0;
    }
}

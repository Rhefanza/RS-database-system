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
 * - Utilisasi = Σ terisi ÷ Σ kapasitas dari fact_utilisasi_jadwal_harian: satu baris per jadwal AKTIF × tanggal,
 *   termasuk slot tanpa pendaftar (kapasitas kosong ikut dihitung). Terisi = daftar − batal − antrean kedaluwarsa.
 *   Karena dijumlah dulu baru dibagi, hasilnya rasio seluruh kuota (berbobot kapasitas), bukan rata-rata persen.
 * - DW hanya menyimpan status akhir antrean, sehingga status sementara (menunggu, dipanggil, dilayani)
 *   tidak dianalisis dan tidak ada metrik waktu tunggu.
 *
 * Kinerja:
 * - Total, tren, dan wilayah membaca agg_antrean_harian; kapasitas membaca fact_utilisasi_jadwal_harian.
 *   Hanya jumlah pasien (COUNT DISTINCT akun_id) dan pola jam yang membaca fact_antrean.
 * - Hasil di-cache per kombinasi filter dan dikosongkan setiap kali ETL selesai (flushCache()).
 */
class WarehouseAnalytics
{
    /** Fakta hanya berisi status akhir (lihat ETL), jadi kelompok status hanya Selesai dan Dibatalkan. */
    public const STATUS_GROUPS = ['Selesai', 'Dibatalkan'];

    private const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    private const MONTHS = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** Tren harian sampai 31 tanggal, mingguan sampai ±6 bulan, selebihnya bulanan. */
    private const MAX_DAILY_DATES = 31;

    private const MAX_WEEKLY_DATES = 180;

    private const STATUS_GROUP_SQL = "CASE f.status_antrean WHEN 'COMPLETED' THEN 'Selesai' ELSE 'Dibatalkan' END";

    private const CACHE_VERSION_KEY = 'dw-analytics:version';

    private const CACHE_TTL_SECONDS = 86400;

    private Connection $dw;

    /** Dipanggil setelah ETL: mengganti versi cache sehingga semua hasil lama diabaikan. */
    public static function flushCache(): void
    {
        Cache::forever(self::CACHE_VERSION_KEY, (string) microtime(true));
    }

    /** Versi cache saat ini; dipakai juga oleh dashboard publik agar ikut kosong setiap ETL selesai. */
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
        $from = $this->aggFrom($where);
        $slotFrom = $this->slotFrom($where);

        return [
            'kpi' => $this->kpi($from, $bindings, $where),
            'trend' => $this->trend($from, $bindings),
            'region' => $this->puskesmasId ? null : $this->region($from, $slotFrom, $bindings),
            'services' => $this->services($from, $bindings),
            'utilization' => $this->utilization($slotFrom, $bindings),
            'hourly' => $this->hourly($where, $bindings),
            'ranking' => $this->puskesmasId ? $this->scheduleRanking($slotFrom, $bindings) : $this->puskesmasRanking($slotFrom, $bindings),
        ];
    }

    /** agg_antrean_harian (alias "f", kolomnya sejalan dengan fact_antrean) beserta dimensinya. */
    private function aggFrom(string $where): string
    {
        return "FROM agg_antrean_harian f
                JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
                JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
                JOIN dim_layanan l   ON l.layanan_key   = f.layanan_key
                JOIN dim_jadwal j    ON j.jadwal_key    = f.jadwal_key
                {$where}";
    }

    /**
     * fact_utilisasi_jadwal_harian (alias "f") dengan dimensi yang sama seperti agregat, sehingga klausa WHERE
     * dari where() dapat dipakai ulang. Satu baris = satu slot jadwal × tanggal, jadi kapasitas aman dijumlahkan.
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
                // Hanya bulan yang memiliki data, supaya filter tidak menawarkan bulan yang pasti kosong.
                'bulan' => $this->dw->table('dim_waktu')->distinct()->orderBy('bulan')->pluck('bulan')
                    ->map(fn ($number) => ['value' => (int) $number, 'label' => self::MONTHS[(int) $number]])->values(),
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

    private function kpi(string $from, array $bindings, string $where): array
    {
        $row = $this->dw->selectOne(
            "SELECT COALESCE(SUM(f.jumlah_antrean), 0) AS total, COALESCE(SUM(f.jumlah_selesai), 0) AS selesai,
                    COALESCE(SUM(f.jumlah_batal), 0) AS batal {$from}",
            $bindings
        );
        // Utilisasi dari fact_utilisasi_jadwal_harian: slot jadwal aktif tanpa pendaftar ikut dihitung sebagai kuota kosong.
        $slots = $this->dw->selectOne(
            'SELECT COALESCE(SUM(f.jumlah_terisi), 0) AS terisi, COALESCE(SUM(f.kapasitas), 0) AS kapasitas '.$this->slotFrom($where),
            $bindings
        );
        // Jumlah pasien = akun berbeda (1 orang dihitung sekali walau antre berkali-kali). Tidak dapat dijumlahkan
        // dari agregat, jadi dihitung dari fakta dengan join seperlunya saja.
        $joins = (str_contains($where, 'w.') ? ' JOIN dim_waktu w ON w.waktu_key = f.waktu_key' : '')
            .(str_contains($where, 'p.') ? ' JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key' : '');
        $pasien = $this->dw->selectOne("SELECT COUNT(DISTINCT f.akun_id) AS jumlah FROM fact_antrean f{$joins} {$where}", $bindings);

        return [
            'total' => (int) $row->total,
            'pasien' => (int) $pasien->jumlah,
            'persen_selesai' => $this->percent($row->selesai, $row->total),
            'persen_batal' => $this->percent($row->batal, $row->total),
            'persen_utilisasi' => $this->percent($slots->terisi, $slots->kapasitas),
            'terisi' => (int) $slots->terisi,
            'kapasitas' => (int) $slots->kapasitas,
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
            $label = $this->trendLabel($granularity, Carbon::parse($row->tanggal));
            $values[$label][$row->kelompok] = ($values[$label][$row->kelompok] ?? 0) + (int) $row->total;
        }

        // Minggu atau bulan di tepi rentang data warehouse hanya berisi sebagian hari, sehingga nilainya tampak
        // anjlok. Daftar titik seperti itu dikembalikan di "partial" (saat ini tidak ditampilkan).
        $partial = [];
        if ($granularity !== 'hari' && $rows) {
            $range = $this->dw->selectOne('SELECT MIN(tanggal) AS awal, MAX(tanggal) AS akhir FROM dim_waktu');
            $first = Carbon::parse($range->awal);
            $last = Carbon::parse($range->akhir);
            foreach ($rows as $row) {
                $date = Carbon::parse($row->tanggal);
                [$start, $end] = $granularity === 'bulan'
                    ? [$date->copy()->startOfMonth(), $date->copy()->endOfMonth()->startOfDay()]
                    : [$date->copy()->startOfWeek(), $date->copy()->startOfWeek()->addDays(5)];
                if ($end->isSunday()) {
                    $end->subDay(); // Minggu tidak ada jadwal layanan.
                }
                if ($start->lt($first) || $end->gt($last)) {
                    $partial[$this->trendLabel($granularity, $date)] = true;
                }
            }
        }

        $data = [];
        foreach ($values as $label => $statuses) {
            $time = $label;
            foreach (self::STATUS_GROUPS as $status) {
                $data[] = ['time' => $time, 'value' => $statuses[$status] ?? 0, 'group' => $status];
            }
        }

        return ['granularity' => $granularity, 'data' => $data, 'partial' => array_keys($partial)];
    }

    private function trendLabel(string $granularity, Carbon $date): string
    {
        return match ($granularity) {
            'bulan' => self::MONTHS[$date->month].' '.$date->year,
            'minggu' => 'Mg '.$date->copy()->startOfWeek()->format('d/m/y'),
            default => $date->format('d/m'),
        };
    }

    /**
     * DRILL-DOWN: kecamatan → puskesmas di kecamatan terpilih → detail satu puskesmas (puskesmasDetail()).
     * Di tingkat puskesmas setiap baris membawa ID dan rasio selesai/batal/kuota agar daftarnya informatif.
     */
    private function region(string $from, string $slotFrom, array $bindings): array
    {
        if (empty($this->filters['kecamatan'])) {
            $rows = $this->dw->select("SELECT p.kecamatan AS nama, SUM(f.jumlah_antrean) AS total {$from} GROUP BY p.kecamatan ORDER BY total DESC", $bindings);

            return [
                'level' => 'kecamatan',
                'kecamatan' => null,
                'data' => array_map(fn ($row) => ['category' => $row->nama, 'value' => (int) $row->total], $rows),
            ];
        }

        $rows = $this->dw->select(
            "SELECT p.puskesmas_id, p.nama_puskesmas AS nama, SUM(f.jumlah_antrean) AS total, SUM(f.jumlah_selesai) AS selesai, SUM(f.jumlah_batal) AS batal
             {$from} GROUP BY p.puskesmas_id, p.nama_puskesmas ORDER BY total DESC",
            $bindings
        );
        $slots = collect($this->dw->select(
            "SELECT p.puskesmas_id, SUM(f.jumlah_terisi) AS terisi, SUM(f.kapasitas) AS kapasitas {$slotFrom} GROUP BY p.puskesmas_id",
            $bindings
        ))->keyBy('puskesmas_id');

        return [
            'level' => 'puskesmas',
            'kecamatan' => $this->filters['kecamatan'],
            'data' => array_map(fn ($row) => [
                'id' => (int) $row->puskesmas_id,
                'category' => $row->nama,
                'value' => (int) $row->total,
                'persen_selesai' => $this->percent($row->selesai, $row->total),
                'persen_batal' => $this->percent($row->batal, $row->total),
                'persen_utilisasi' => $this->percent($slots[$row->puskesmas_id]->terisi ?? 0, $slots[$row->puskesmas_id]->kapasitas ?? 0),
            ], $rows),
        ];
    }

    /**
     * Detail satu puskesmas ($puskesmasId wajib diisi): profil, KPI, hari/jam/layanan terpadat, dan 15 antrean
     * terakhir dari fact_antrean. Filter tahun, bulan, dan layanan tetap berlaku. Nama pasien tidak ditampilkan.
     *
     * @return array<string, mixed> kosong bila puskesmas tidak ada di dim_puskesmas
     */
    public function puskesmasDetail(): array
    {
        return $this->remember('detail', function () {
            $profile = $this->dw->selectOne(
                'SELECT puskesmas_id, nama_puskesmas, kecamatan, alamat, status FROM dim_puskesmas WHERE puskesmas_id = ? ORDER BY puskesmas_key DESC LIMIT 1',
                [$this->puskesmasId]
            );
            if (! $profile) {
                return [];
            }

            [$where, $bindings] = $this->where();
            $from = $this->aggFrom($where);
            $factFrom = "FROM fact_antrean f
                         JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
                         JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
                         JOIN dim_layanan l   ON l.layanan_key   = f.layanan_key
                         JOIN dim_jadwal j    ON j.jadwal_key    = f.jadwal_key
                         LEFT JOIN dim_jam jm ON jm.jam_key      = f.jam_key
                         {$where}";

            // Hari terpadat = rata-rata antrean per tanggal, agar hari yang lebih sering muncul tidak menang otomatis.
            $day = $this->dw->selectOne(
                "SELECT w.nama_hari, SUM(f.jumlah_antrean) / COUNT(DISTINCT w.tanggal) AS rata {$from} GROUP BY w.nama_hari ORDER BY rata DESC LIMIT 1",
                $bindings
            );
            $hour = $this->dw->selectOne(
                "SELECT jm.label_jam, COUNT(*) AS jumlah {$factFrom} AND f.jam_key IS NOT NULL GROUP BY jm.jam_key, jm.label_jam ORDER BY jumlah DESC LIMIT 1",
                $bindings
            );
            $service = $this->dw->selectOne(
                "SELECT l.nama_layanan, SUM(f.jumlah_antrean) AS total {$from} GROUP BY l.nama_layanan ORDER BY total DESC LIMIT 1",
                $bindings
            );
            $latest = $this->dw->select(
                "SELECT f.antrean_id, w.tanggal, jm.label_jam, f.nomor_antrean, l.nama_layanan, j.hari, j.sesi, j.nama_dokter, f.status_antrean
                 {$factFrom} ORDER BY w.tanggal DESC, f.jam_key DESC, f.antrean_id DESC LIMIT 15",
                $bindings
            );

            return [
                'puskesmas' => [
                    'id' => (int) $profile->puskesmas_id,
                    'nama' => $profile->nama_puskesmas,
                    'kecamatan' => $profile->kecamatan,
                    'alamat' => $profile->alamat,
                ],
                'kpi' => $this->kpi($from, $bindings, $where),
                'puncak' => [
                    'hari' => $day ? ['nama' => $day->nama_hari, 'rata' => round((float) $day->rata, 1)] : null,
                    'jam' => $hour ? ['label' => $hour->label_jam, 'jumlah' => (int) $hour->jumlah] : null,
                    'layanan' => $service ? ['nama' => $service->nama_layanan, 'jumlah' => (int) $service->total] : null,
                ],
                'terakhir' => array_map(fn ($row) => [
                    'id' => (int) $row->antrean_id,
                    'tanggal' => $row->tanggal,
                    'jam' => $row->label_jam,
                    'nomor' => $row->nomor_antrean,
                    'layanan' => $row->nama_layanan,
                    'jadwal' => ucfirst(strtolower((string) $row->hari)).' · '.ucfirst(strtolower((string) $row->sesi)),
                    'dokter' => $row->nama_dokter ?: '-',
                    'status' => $row->status_antrean === 'COMPLETED' ? 'Selesai' : 'Dibatalkan',
                ], $latest),
            ];
        });
    }

    /** Layanan × status akhir (batang bertumpuk yang bisa diklik). Diurutkan dari total terbanyak. */
    private function services(string $from, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT l.layanan_key, l.nama_layanan, SUM(f.jumlah_antrean) AS total,
                    SUM(f.jumlah_selesai) AS selesai, SUM(f.jumlah_batal) AS batal
             {$from} GROUP BY l.layanan_key, l.nama_layanan ORDER BY total DESC",
            $bindings
        );

        return array_map(fn ($row) => [
            'key' => (int) $row->layanan_key,
            'layanan' => $row->nama_layanan,
            'total' => (int) $row->total,
            'selesai' => (int) $row->selesai,
            'batal' => (int) $row->batal,
            'persen_batal' => $this->percent($row->batal, $row->total),
        ], $rows);
    }

    /**
     * Daftar pasien untuk satu layanan (filter "layanan" wajib terisi), dibatasi $limit baris dengan proporsi
     * status yang sama seperti datanya: bila 20% antrean dibatalkan, 50 baris = 10 dibatalkan + 40 selesai.
     * Tiap status diambil dari antrean terbaru. NIK dari dim_pasien, pengubah status dari dim_petugas.
     */
    public function serviceSample(int $limit = 50): array
    {
        return $this->remember('sample', function () use ($limit) {
            [$where, $bindings] = $this->where();
            $from = "FROM fact_antrean f
                     JOIN dim_waktu w     ON w.waktu_key     = f.waktu_key
                     JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key
                     {$where}";
            $count = $this->dw->selectOne(
                "SELECT COUNT(*) AS total, COALESCE(SUM(f.is_completed), 0) AS selesai, COALESCE(SUM(f.is_cancelled), 0) AS batal {$from}",
                $bindings
            );
            $total = (int) $count->total;
            $takeBatal = $total > 0 ? min((int) $count->batal, (int) round($limit * $count->batal / $total)) : 0;
            $takeSelesai = min((int) $count->selesai, $limit - $takeBatal);

            $pick = fn (string $flag, int $take) => $take <= 0 ? [] : $this->dw->select(
                "SELECT w.tanggal, f.antrean_id, f.nomor_antrean, f.status_antrean, ps.nik, ps.nama_lengkap,
                        p.nama_puskesmas, l.nama_layanan, pt.nama_lengkap AS pengubah, pt.peran AS peran_pengubah
                 FROM fact_antrean f
                 JOIN dim_waktu w        ON w.waktu_key     = f.waktu_key
                 JOIN dim_puskesmas p    ON p.puskesmas_key = f.puskesmas_key
                 JOIN dim_layanan l      ON l.layanan_key   = f.layanan_key
                 LEFT JOIN dim_pasien ps ON ps.akun_id      = f.akun_id
                 LEFT JOIN dim_petugas pt ON pt.petugas_key = f.petugas_key
                 {$where} AND f.{$flag} = 1
                 ORDER BY f.waktu_key DESC, f.antrean_id DESC LIMIT {$take}",
                $bindings
            );
            $rows = collect([...$pick('is_cancelled', $takeBatal), ...$pick('is_completed', $takeSelesai)])
                ->sortBy([['tanggal', 'desc'], ['antrean_id', 'desc']])->values();

            return [
                'jumlah' => ['total' => $total, 'selesai' => (int) $count->selesai, 'batal' => (int) $count->batal,
                    'persen_batal' => $this->percent($count->batal, $total)],
                'ditampilkan' => ['selesai' => $takeSelesai, 'batal' => $takeBatal],
                'baris' => $rows->map(fn ($row) => [
                    'tanggal' => $row->tanggal,
                    'nik' => $row->nik,
                    'nama' => $row->nama_lengkap,
                    'puskesmas' => $row->nama_puskesmas,
                    'nomor' => $row->nomor_antrean,
                    'status' => $row->status_antrean === 'COMPLETED' ? 'Selesai' : 'Dibatalkan',
                    'oleh' => $row->pengubah,
                    'peran_oleh' => $row->peran_pengubah === 'ADMIN' ? 'Admin' : ($row->peran_pengubah ? 'Petugas' : null),
                ])->all(),
            ];
        });
    }

    /** Kuota terisi vs sisa kuota per layanan (satu skala: jumlah kuota). */
    private function utilization(string $slotFrom, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT l.nama_layanan, SUM(f.jumlah_terisi) AS terisi, SUM(f.kapasitas) AS kapasitas
             {$slotFrom} GROUP BY l.nama_layanan HAVING SUM(f.kapasitas) > 0",
            $bindings
        );

        return collect($rows)
            ->map(fn ($row) => [
                'layanan' => $row->nama_layanan,
                'terisi' => (int) $row->terisi,
                'kapasitas' => (int) $row->kapasitas,
                'sisa' => max(0, (int) $row->kapasitas - (int) $row->terisi),
                'utilisasi' => $this->percent($row->terisi, $row->kapasitas),
            ])
            ->sortByDesc('utilisasi')
            ->values()
            ->all();
    }

    /**
     * Pola jam: hari × jam ambil antrean (fact_antrean.jam_key → dim_jam). Nilai = rata-rata antrean per tanggal
     * pada hari itu, supaya hari yang lebih sering muncul dalam rentang tidak terlihat lebih padat.
     */
    private function hourly(string $where, array $bindings): array
    {
        $joins = ' JOIN dim_waktu w ON w.waktu_key = f.waktu_key JOIN dim_jam jm ON jm.jam_key = f.jam_key'
            .(str_contains($where, 'p.') ? ' JOIN dim_puskesmas p ON p.puskesmas_key = f.puskesmas_key' : '');
        // Hari dihitung di PHP dari tanggal agar query tidak bergantung pada fungsi tanggal khusus MySQL.
        $rows = $this->dw->select(
            "SELECT w.tanggal, jm.jam_key AS jam, jm.label_jam, SUM(f.jumlah_antrean) AS total
             FROM fact_antrean f{$joins} {$where}
             GROUP BY w.tanggal, jm.jam_key, jm.label_jam",
            $bindings
        );

        $totals = [];
        $labels = [];
        $dates = [];
        foreach ($rows as $row) {
            $day = Carbon::parse($row->tanggal)->dayOfWeekIso;
            $totals[$day][(int) $row->jam] = ($totals[$day][(int) $row->jam] ?? 0) + (int) $row->total;
            $labels[(int) $row->jam] = $row->label_jam;
            $dates[$day][$row->tanggal] = true;
        }
        ksort($totals);

        $cells = [];
        $peaks = [];
        foreach ($totals as $day => $hours) {
            ksort($hours);
            foreach ($hours as $hour => $total) {
                $average = round($total / count($dates[$day]), 1);
                $cells[] = ['day' => self::DAYS[$day], 'jam' => $hour, 'rata' => $average, 'total' => $total];
                if (! isset($peaks[$day]) || $average > $peaks[$day]['rata']) {
                    $peaks[$day] = ['day' => self::DAYS[$day], 'jam' => $hour, 'label' => $labels[$hour], 'rata' => $average];
                }
            }
        }
        $hours = array_values(array_unique(array_map(fn ($cell) => $cell['jam'], $cells)));
        sort($hours);

        return [
            'days' => array_values(array_intersect_key(self::DAYS, $totals)),
            'hours' => $hours,
            'cells' => $cells,
            'peaks' => array_values($peaks),
        ];
    }

    /** Admin: puskesmas dengan kuota terisi tertinggi dan terendah. */
    private function puskesmasRanking(string $slotFrom, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT p.nama_puskesmas, p.kecamatan, SUM(f.jumlah_daftar) AS jumlah, SUM(f.jumlah_terisi) AS terisi,
                    SUM(f.jumlah_batal) AS batal, SUM(f.kapasitas) AS kapasitas
             {$slotFrom} GROUP BY p.puskesmas_key, p.nama_puskesmas, p.kecamatan HAVING SUM(f.kapasitas) > 0",
            $bindings
        );

        $ranked = collect($rows)->map(fn ($row) => [
            'Puskesmas' => $row->nama_puskesmas,
            'Kecamatan' => $row->kecamatan,
            'Antrean' => (int) $row->jumlah,
            'Kuota' => (int) $row->kapasitas,
            'Kuota terisi (%)' => $this->percent($row->terisi, $row->kapasitas),
            'Batal (%)' => $this->percent($row->batal, $row->jumlah),
        ])->sortByDesc('Kuota terisi (%)')->values();

        return [
            'title' => 'Utilisasi puskesmas',
            'highest' => $ranked->take(10)->values()->all(),
            'lowest' => $ranked->sortBy('Kuota terisi (%)')->take(10)->values()->all(),
        ];
    }

    /** Petugas: utilisasi per jadwal di puskesmasnya. */
    private function scheduleRanking(string $slotFrom, array $bindings): array
    {
        $rows = $this->dw->select(
            "SELECT l.nama_layanan, j.hari, j.sesi, j.nama_dokter, SUM(f.jumlah_daftar) AS jumlah, SUM(f.jumlah_terisi) AS terisi,
                    SUM(f.jumlah_batal) AS batal, SUM(f.kapasitas) AS kapasitas
             {$slotFrom} GROUP BY f.jadwal_key, l.nama_layanan, j.hari, j.sesi, j.nama_dokter HAVING SUM(f.kapasitas) > 0",
            $bindings
        );

        $ranked = collect($rows)->map(fn ($row) => [
            'Layanan' => $row->nama_layanan,
            'Jadwal' => ucfirst(strtolower((string) $row->hari)).' · '.ucfirst(strtolower((string) $row->sesi)),
            'Dokter' => $row->nama_dokter ?: '-',
            'Antrean' => (int) $row->jumlah,
            'Kuota terisi (%)' => $this->percent($row->terisi, $row->kapasitas),
            'Batal (%)' => $this->percent($row->batal, $row->jumlah),
        ])->sortByDesc('Kuota terisi (%)')->values();

        return [
            'title' => 'Utilisasi jadwal',
            'highest' => $ranked->take(10)->values()->all(),
            'lowest' => $ranked->sortBy('Kuota terisi (%)')->take(10)->values()->all(),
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

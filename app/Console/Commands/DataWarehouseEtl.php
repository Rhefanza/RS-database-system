<?php

namespace App\Console\Commands;

use App\Support\WarehouseAnalytics;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ETL dari database aplikasi (enam tabel bisnis) ke data warehouse star schema.
 *
 * Extract  : membaca kecamatan, puskesmas, layanan, jadwal, dan antrean dari database aplikasi.
 * Transform: menggabungkan kecamatan ke puskesmas, memecah tanggal, menentukan sesi, mengubah status menjadi flag.
 * Load     : upsert ke dim_waktu, dim_puskesmas, dim_layanan, dim_jadwal, dim_petugas, dan fact_antrean,
 *            lalu bangun ulang agg_antrean_harian, dim_pasien, fact_utilisasi_jadwal_harian,
 *            fact_aktivitas_pasien_bulanan, dan fact_cakupan_layanan.
 *
 * Database aplikasi dan data warehouse harus berada pada server MySQL yang sama.
 */
class DataWarehouseEtl extends Command
{
    protected $signature = 'dw:etl {--full : Muat ulang seluruh antrean, bukan hanya yang baru atau berubah}';

    protected $description = 'Jalankan ETL dari database aplikasi ke data warehouse (puskesmasku_dw)';

    /** Antrean yang berubah dalam rentang ini dimuat ulang pada mode inkremental. */
    private const INCREMENTAL_DAYS = 2;

    public function handle(): int
    {
        $source = config('database.connections.'.config('database.default').'.database');
        $target = config('database.connections.dw.database');

        if (! in_array(config('database.connections.'.config('database.default').'.driver'), ['mysql', 'mariadb'], true)) {
            $this->error('ETL data warehouse hanya mendukung database aplikasi MySQL/MariaDB.');

            return self::FAILURE;
        }

        try {
            DB::connection()->statement('CREATE DATABASE IF NOT EXISTS '.$this->quote($target));
            $dw = DB::connection('dw');
            $this->createSchema($dw);
            $started = microtime(true);
            $counts = $this->load($dw, $this->quote($source));
        } catch (Throwable $exception) {
            $this->error('ETL gagal: '.$exception->getMessage());

            return self::FAILURE;
        }

        // Perbarui statistik indeks. Tanpa ini MySQL menganggap waktu_key hanya punya satu nilai berbeda setelah
        // pemuatan besar, lalu memilih rencana eksekusi yang memindai ratusan ribu baris per tanggal
        // (query heatmap dengan filter bulan + kecamatan + layanan bisa memakan >15 detik).
        try {
            $dw->select('ANALYZE TABLE dim_waktu, dim_puskesmas, dim_layanan, dim_jadwal, dim_pasien, dim_petugas, fact_antrean,
                agg_antrean_harian, fact_utilisasi_jadwal_harian, fact_aktivitas_pasien_bulanan, fact_cakupan_layanan');
        } catch (Throwable $exception) {
            $this->warn('Statistik indeks gagal diperbarui: '.$exception->getMessage());
        }

        // Data warehouse berubah: cache dashboard lama tidak dipakai lagi.
        WarehouseAnalytics::flushCache();
        // Isi ulang cache tampilan awal dashboard admin agar pembukaan pertama setelah ETL tidak lambat.
        try {
            $analytics = new WarehouseAnalytics();
            $analytics->meta();
            $analytics->payload();
        } catch (Throwable $exception) {
            $this->warn('ETL berhasil, tetapi cache dashboard gagal diisi ulang: '.$exception->getMessage());
        }

        $this->table(['Tabel', 'Jumlah baris'], collect($counts)->map(fn ($count, $table) => [$table, $count])->values());
        $this->info(sprintf('ETL %s selesai dalam %.2f detik.', $this->option('full') ? 'penuh' : 'inkremental', microtime(true) - $started));

        return self::SUCCESS;
    }

    private function createSchema(Connection $dw): void
    {
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_waktu (
              waktu_key      INT PRIMARY KEY,
              tanggal        DATE NOT NULL,
              nama_hari      VARCHAR(10),
              minggu_ke      TINYINT,
              bulan          TINYINT,
              nama_bulan     VARCHAR(15),
              kuartal        TINYINT,
              tahun          SMALLINT,
              is_akhir_pekan BOOLEAN
            )
        SQL);
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_puskesmas (
              puskesmas_key  INT AUTO_INCREMENT PRIMARY KEY,
              puskesmas_id   INT UNSIGNED NOT NULL,
              nama_puskesmas VARCHAR(255),
              kecamatan      VARCHAR(255),
              alamat         TEXT,
              latitude       DECIMAL(10,7),
              longitude      DECIMAL(10,7),
              status         VARCHAR(20),
              UNIQUE KEY uq_puskesmas_id (puskesmas_id)
            )
        SQL);
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_layanan (
              layanan_key    INT AUTO_INCREMENT PRIMARY KEY,
              layanan_id     INT UNSIGNED NOT NULL,
              nama_layanan   VARCHAR(255),
              status         VARCHAR(20),
              UNIQUE KEY uq_layanan_id (layanan_id)
            )
        SQL);
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_jadwal (
              jadwal_key     INT AUTO_INCREMENT PRIMARY KEY,
              jadwal_id      INT UNSIGNED NOT NULL,
              hari           VARCHAR(10),
              jam_buka       TIME,
              jam_tutup      TIME,
              sesi           VARCHAR(10),
              nama_dokter    TEXT,
              spesialisasi   TEXT,
              kapasitas      INT,
              status         VARCHAR(20),
              tanggal_mulai  DATE,
              UNIQUE KEY uq_jadwal_id (jadwal_id)
            )
        SQL);
        // Dimensi jam (0–23): memungkinkan analisis jam ambil antrean, misalnya "Senin paling padat jam 08.00".
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_jam (
              jam_key     TINYINT PRIMARY KEY,
              label_jam   VARCHAR(15) NOT NULL,
              bagian_hari VARCHAR(10) NOT NULL
            )
        SQL);
        // Dimensi petugas: akun PETUGAS/ADMIN yang mengubah status antrean (menyelesaikan/membatalkan).
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_petugas (
              petugas_key   INT AUTO_INCREMENT PRIMARY KEY,
              akun_id       INT UNSIGNED NOT NULL,
              nama_lengkap  VARCHAR(255),
              peran         VARCHAR(20),
              puskesmas_key INT NULL,
              UNIQUE KEY uq_petugas_akun (akun_id),
              CONSTRAINT fk_petugas_puskesmas FOREIGN KEY (puskesmas_key) REFERENCES dim_puskesmas (puskesmas_key)
            )
        SQL);
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fact_antrean (
              antrean_key      INT AUTO_INCREMENT PRIMARY KEY,
              waktu_key        INT NOT NULL,
              jam_key          TINYINT NULL,
              puskesmas_key    INT NOT NULL,
              layanan_key      INT NOT NULL,
              jadwal_key       INT NOT NULL,
              antrean_id       INT UNSIGNED NOT NULL,
              akun_id          INT UNSIGNED NOT NULL,
              nomor_antrean    INT,
              status_antrean   VARCHAR(10),
              jumlah_antrean   TINYINT DEFAULT 1,
              is_completed     TINYINT,
              is_cancelled     TINYINT,
              kapasitas_jadwal INT,
              petugas_key      INT NULL,
              UNIQUE (antrean_id),
              FOREIGN KEY (petugas_key)   REFERENCES dim_petugas(petugas_key),
              FOREIGN KEY (waktu_key)     REFERENCES dim_waktu(waktu_key),
              FOREIGN KEY (jam_key)       REFERENCES dim_jam(jam_key),
              FOREIGN KEY (puskesmas_key) REFERENCES dim_puskesmas(puskesmas_key),
              FOREIGN KEY (layanan_key)   REFERENCES dim_layanan(layanan_key),
              FOREIGN KEY (jadwal_key)    REFERENCES dim_jadwal(jadwal_key)
            )
        SQL);

        // Tabel agregat (summary fact): fact_antrean yang sudah dijumlahkan per tanggal × jadwal × status.
        // Dashboard membaca tabel ini agar tidak memindai seluruh fakta pada setiap permintaan.
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS agg_antrean_harian (
              waktu_key        INT NOT NULL,
              puskesmas_key    INT NOT NULL,
              layanan_key      INT NOT NULL,
              jadwal_key       INT NOT NULL,
              status_antrean   VARCHAR(10) NOT NULL,
              jumlah_antrean   INT NOT NULL,
              jumlah_selesai   INT NOT NULL,
              jumlah_batal     INT NOT NULL,
              kapasitas_jadwal INT,
              PRIMARY KEY (waktu_key, jadwal_key, status_antrean),
              KEY idx_agg_puskesmas (puskesmas_key),
              KEY idx_agg_layanan (layanan_key)
            )
        SQL);

        // Dimensi pasien (SCD tipe 1), hanya akun MASYARAKAT. NIK dibawa untuk daftar pasien per layanan di dashboard
        // admin/petugas; email, telepon, dan alamat tidak dibawa ke DW.
        // Akun masyarakat tidak menyimpan domisili, jadi wilayah pasien = puskesmas yang paling sering dikunjungi.
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dim_pasien (
              pasien_key          INT AUTO_INCREMENT PRIMARY KEY,
              akun_id             INT UNSIGNED NOT NULL,
              nik                 VARCHAR(16),
              nama_lengkap        VARCHAR(255),
              status_akun         VARCHAR(20),
              tanggal_registrasi  DATE,
              puskesmas_utama_key INT NULL,
              kecamatan_utama     VARCHAR(255),
              UNIQUE KEY uq_pasien_akun (akun_id),
              KEY idx_pasien_puskesmas_utama (puskesmas_utama_key),
              CONSTRAINT fk_pasien_puskesmas_utama FOREIGN KEY (puskesmas_utama_key) REFERENCES dim_puskesmas (puskesmas_key)
            )
        SQL);

        // F1 (periodic snapshot): 1 jadwal × 1 tanggal. Hari tanpa pendaftar tetap ada dengan nilai 0,
        // dan kapasitas hanya muncul sekali per baris sehingga aman di-SUM.
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fact_utilisasi_jadwal_harian (
              waktu_key            INT NOT NULL,
              jadwal_key           INT NOT NULL,
              puskesmas_key        INT NOT NULL,
              layanan_key          INT NOT NULL,
              kapasitas            INT NOT NULL,
              jumlah_daftar        INT NOT NULL DEFAULT 0,
              jumlah_selesai       INT NOT NULL DEFAULT 0,
              jumlah_batal         INT NOT NULL DEFAULT 0,
              jumlah_terisi        INT NOT NULL DEFAULT 0,
              sisa_kuota           INT NOT NULL DEFAULT 0,
              kelebihan_permintaan INT NOT NULL DEFAULT 0,
              persen_utilisasi     DECIMAL(6,2) NOT NULL DEFAULT 0,
              is_penuh             TINYINT(1) NOT NULL DEFAULT 0,
              PRIMARY KEY (waktu_key, jadwal_key),
              KEY idx_util_puskesmas (puskesmas_key, waktu_key),
              KEY idx_util_layanan (layanan_key, waktu_key),
              KEY idx_util_jadwal (jadwal_key),
              CONSTRAINT fk_util_waktu     FOREIGN KEY (waktu_key)     REFERENCES dim_waktu (waktu_key),
              CONSTRAINT fk_util_jadwal    FOREIGN KEY (jadwal_key)    REFERENCES dim_jadwal (jadwal_key),
              CONSTRAINT fk_util_puskesmas FOREIGN KEY (puskesmas_key) REFERENCES dim_puskesmas (puskesmas_key),
              CONSTRAINT fk_util_layanan   FOREIGN KEY (layanan_key)   REFERENCES dim_layanan (layanan_key)
            )
        SQL);

        // F2 (periodic snapshot): 1 pasien × 1 bulan (bulan_key = YYYYMM).
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fact_aktivitas_pasien_bulanan (
              pasien_key               INT NOT NULL,
              bulan_key                INT NOT NULL,
              tahun                    SMALLINT NOT NULL,
              bulan                    TINYINT NOT NULL,
              puskesmas_utama_key      INT NULL,
              jumlah_kunjungan         INT NOT NULL,
              jumlah_selesai           INT NOT NULL,
              jumlah_batal             INT NOT NULL,
              rasio_batal              DECIMAL(5,2) NOT NULL,
              jumlah_puskesmas_berbeda INT NOT NULL,
              jumlah_layanan_berbeda   INT NOT NULL,
              kunjungan_luar_wilayah   INT NOT NULL,
              is_pasien_baru           TINYINT(1) NOT NULL,
              PRIMARY KEY (pasien_key, bulan_key),
              KEY idx_aktivitas_bulan (bulan_key),
              KEY idx_aktivitas_puskesmas (puskesmas_utama_key, bulan_key),
              CONSTRAINT fk_aktivitas_pasien    FOREIGN KEY (pasien_key)          REFERENCES dim_pasien (pasien_key),
              CONSTRAINT fk_aktivitas_puskesmas FOREIGN KEY (puskesmas_utama_key) REFERENCES dim_puskesmas (puskesmas_key)
            )
        SQL);

        // F3 (coverage fact): 1 puskesmas × 1 layanan × 1 hari. Semua kombinasi dimuat;
        // is_tersedia = 0 menandai gap layanan.
        $dw->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fact_cakupan_layanan (
              puskesmas_key    INT NOT NULL,
              layanan_key      INT NOT NULL,
              hari             VARCHAR(10) NOT NULL,
              urutan_hari      TINYINT NOT NULL,
              is_tersedia      TINYINT(1) NOT NULL,
              jumlah_jadwal    INT NOT NULL DEFAULT 0,
              jumlah_dokter    INT NOT NULL DEFAULT 0,
              total_kapasitas  INT NOT NULL DEFAULT 0,
              jam_buka_awal    TIME NULL,
              jam_tutup_akhir  TIME NULL,
              tanggal_snapshot DATE NOT NULL,
              PRIMARY KEY (puskesmas_key, layanan_key, urutan_hari),
              KEY idx_cakupan_layanan (layanan_key, urutan_hari),
              CONSTRAINT fk_cakupan_puskesmas FOREIGN KEY (puskesmas_key) REFERENCES dim_puskesmas (puskesmas_key),
              CONSTRAINT fk_cakupan_layanan   FOREIGN KEY (layanan_key)   REFERENCES dim_layanan (layanan_key)
            )
        SQL);

        // Data warehouse lama: tambahkan kolom baru tanpa membuat ulang tabel.
        $this->addColumnIfMissing($dw, 'dim_jadwal', 'status', 'VARCHAR(20) NULL');
        $this->addColumnIfMissing($dw, 'dim_jadwal', 'tanggal_mulai', 'DATE NULL');
        if ($this->addColumnIfMissing($dw, 'fact_antrean', 'jam_key', 'TINYINT NULL AFTER waktu_key')) {
            $dw->statement('ALTER TABLE fact_antrean ADD KEY idx_fact_jam (jam_key), ADD CONSTRAINT fk_fact_jam FOREIGN KEY (jam_key) REFERENCES dim_jam (jam_key)');
        }

        $this->addColumnIfMissing($dw, 'dim_pasien', 'nik', 'VARCHAR(16) NULL AFTER akun_id');
        if ($this->addColumnIfMissing($dw, 'fact_antrean', 'petugas_key', 'INT NULL AFTER kapasitas_jadwal')) {
            $dw->statement('ALTER TABLE fact_antrean ADD KEY idx_fact_petugas (petugas_key), ADD CONSTRAINT fk_fact_petugas FOREIGN KEY (petugas_key) REFERENCES dim_petugas (petugas_key)');
        }

        // Tabel yang dibuat manual dari DDL laporan mungkin belum memiliki kunci unik ID asal.
        foreach (['dim_puskesmas' => 'puskesmas_id', 'dim_layanan' => 'layanan_id', 'dim_jadwal' => 'jadwal_id'] as $table => $column) {
            $hasUnique = $dw->selectOne(
                'SELECT COUNT(*) AS jumlah FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? AND non_unique = 0',
                [$table, $column]
            )->jumlah > 0;
            if (! $hasUnique) {
                $dw->statement("ALTER TABLE {$table} ADD UNIQUE uq_{$column} ({$column})");
            }
        }
    }

    /** @return array<string, int> */
    private function load(Connection $dw, string $source): array
    {
        $dw->statement("SET lc_time_names = 'id_ID'");

        $dw->transaction(function () use ($dw, $source) {
            // Dimensi berukuran kecil sehingga selalu dimuat penuh.
            $dw->statement(<<<SQL
                INSERT INTO dim_puskesmas (puskesmas_id, nama_puskesmas, kecamatan, alamat, latitude, longitude, status)
                SELECT * FROM (
                  SELECT p.puskesmas_id, p.nama_puskesmas, k.nama_kecamatan AS kecamatan,
                         p.alamat, p.latitude, p.longitude, p.status
                  FROM {$source}.puskesmas p
                  LEFT JOIN {$source}.kecamatan k ON k.kecamatan_id = p.kecamatan_id
                ) AS src
                ON DUPLICATE KEY UPDATE
                  nama_puskesmas = src.nama_puskesmas, kecamatan = src.kecamatan, alamat = src.alamat,
                  latitude = src.latitude, longitude = src.longitude, status = src.status
            SQL);

            $dw->statement(<<<SQL
                INSERT INTO dim_layanan (layanan_id, nama_layanan, status)
                SELECT * FROM (
                  SELECT l.layanan_id, l.nama_layanan, l.status FROM {$source}.layanan l
                ) AS src
                ON DUPLICATE KEY UPDATE nama_layanan = src.nama_layanan, status = src.status
            SQL);

            $dw->statement(<<<SQL
                INSERT INTO dim_jadwal (jadwal_id, hari, jam_buka, jam_tutup, sesi, nama_dokter, spesialisasi, kapasitas, status, tanggal_mulai)
                SELECT * FROM (
                  SELECT j.jadwal_id, j.hari, j.jam_buka, j.jam_tutup,
                         -- Pelayanan pagi sampai 14.30, sesi sore 14.30–17.30 (jam pelayanan puskesmas Surabaya).
                         CASE WHEN j.jam_buka < '14:30:00' THEN 'PAGI' ELSE 'SORE' END AS sesi,
                         j.nama_dokter, j.spesialisasi, j.kapasitas, j.status, DATE(j.created_at) AS tanggal_mulai
                  FROM {$source}.jadwal j
                ) AS src
                ON DUPLICATE KEY UPDATE
                  hari = src.hari, jam_buka = src.jam_buka, jam_tutup = src.jam_tutup, sesi = src.sesi,
                  nama_dokter = src.nama_dokter, spesialisasi = src.spesialisasi, kapasitas = src.kapasitas,
                  status = src.status, tanggal_mulai = src.tanggal_mulai
            SQL);

            $dw->statement(<<<SQL
                INSERT INTO dim_petugas (akun_id, nama_lengkap, peran, puskesmas_key)
                SELECT * FROM (
                  SELECT ak.akun_id, ak.nama_lengkap, ak.role AS peran, dp.puskesmas_key
                  FROM {$source}.akun ak
                  LEFT JOIN dim_puskesmas dp ON dp.puskesmas_id = ak.puskesmas_id
                  WHERE ak.role IN ('PETUGAS', 'ADMIN')
                ) AS src
                ON DUPLICATE KEY UPDATE nama_lengkap = src.nama_lengkap, peran = src.peran, puskesmas_key = src.puskesmas_key
            SQL);

            // dim_jam statis: 24 baris, label dan bagian hari.
            $dw->statement(<<<'SQL'
                INSERT IGNORE INTO dim_jam (jam_key, label_jam, bagian_hari)
                WITH RECURSIVE jam (h) AS (SELECT 0 UNION ALL SELECT h + 1 FROM jam WHERE h < 23)
                SELECT h, CONCAT(LPAD(h, 2, '0'), '.00–', LPAD(h, 2, '0'), '.59'),
                       CASE WHEN h < 11 THEN 'Pagi' WHEN h < 15 THEN 'Siang' WHEN h < 18 THEN 'Sore' ELSE 'Malam' END
                FROM jam
            SQL);

            // Fakta hanya memuat antrean berstatus AKHIR (COMPLETED/CANCELLED). Status menunggu, dipanggil,
            // dan dilayani berubah dari menit ke menit, sedangkan ETL berjalan sekali sehari, jadi status itu
            // hanya potret sesaat dan tidak dianalisis. Antrean aktif akan masuk setelah statusnya final.
            // Mode inkremental: antrean baru (ID lebih besar dari yang sudah ada) dan antrean yang berubah
            // dalam beberapa hari terakhir (termasuk yang baru saja menjadi final).
            $filter = "WHERE a.status_antrean IN ('COMPLETED', 'CANCELLED')";
            $bindings = [];
            if (! $this->option('full')) {
                $filter .= ' AND (a.antrean_id > ? OR a.updated_at >= ?)';
                $bindings = [
                    (int) $dw->table('fact_antrean')->max('antrean_id'),
                    now()->subDays(self::INCREMENTAL_DAYS)->toDateTimeString(),
                ];
            }

            $dw->statement(<<<SQL
                INSERT INTO dim_waktu (waktu_key, tanggal, nama_hari, minggu_ke, bulan, nama_bulan, kuartal, tahun, is_akhir_pekan)
                SELECT * FROM (
                  SELECT DISTINCT
                    DATE_FORMAT(a.tanggal_daftar, '%Y%m%d') + 0 AS waktu_key,
                    a.tanggal_daftar AS tanggal,
                    DAYNAME(a.tanggal_daftar) AS nama_hari,
                    WEEK(a.tanggal_daftar, 1) AS minggu_ke,
                    MONTH(a.tanggal_daftar) AS bulan,
                    MONTHNAME(a.tanggal_daftar) AS nama_bulan,
                    QUARTER(a.tanggal_daftar) AS kuartal,
                    YEAR(a.tanggal_daftar) AS tahun,
                    DAYOFWEEK(a.tanggal_daftar) IN (1, 7) AS is_akhir_pekan
                  FROM {$source}.antrean a
                  {$filter}
                ) AS src
                ON DUPLICATE KEY UPDATE tanggal = src.tanggal
            SQL, $bindings);

            $dw->statement(<<<SQL
                INSERT INTO fact_antrean
                  (waktu_key, jam_key, puskesmas_key, layanan_key, jadwal_key, antrean_id, akun_id,
                   nomor_antrean, status_antrean, jumlah_antrean, is_completed, is_cancelled, kapasitas_jadwal, petugas_key)
                SELECT * FROM (
                  SELECT
                    DATE_FORMAT(a.tanggal_daftar, '%Y%m%d') + 0 AS waktu_key,
                    HOUR(a.created_at) AS jam_key,
                    dp.puskesmas_key, dl.layanan_key, dj.jadwal_key,
                    a.antrean_id, a.akun_id, a.nomor_antrean, a.status_antrean,
                    1 AS jumlah_antrean,
                    a.status_antrean = 'COMPLETED' AS is_completed,
                    a.status_antrean = 'CANCELLED' AS is_cancelled,
                    j.kapasitas AS kapasitas_jadwal,
                    dpt.petugas_key
                  FROM {$source}.antrean a
                  JOIN {$source}.jadwal j ON j.jadwal_id = a.jadwal_id
                  JOIN dim_puskesmas dp ON dp.puskesmas_id = j.puskesmas_id
                  JOIN dim_layanan dl   ON dl.layanan_id   = j.layanan_id
                  JOIN dim_jadwal dj    ON dj.jadwal_id    = j.jadwal_id
                  LEFT JOIN dim_petugas dpt ON dpt.akun_id = a.diubah_oleh
                  {$filter}
                ) AS src
                -- kapasitas_jadwal sengaja tidak diperbarui: nilainya adalah kapasitas saat antrean pertama
                -- dimuat, sehingga perubahan kuota oleh petugas tidak mengubah angka bulan-bulan sebelumnya.
                ON DUPLICATE KEY UPDATE
                  status_antrean = src.status_antrean, is_completed = src.is_completed,
                  is_cancelled = src.is_cancelled, jam_key = src.jam_key, petugas_key = src.petugas_key
            SQL, $bindings);

            // Buang fakta yang antrean sumbernya sudah dihapus: antrean aktif yang kedaluwarsa (dihapus aplikasi
            // 24 jam setelah jadwal selesai) dan data dummy yang dibangun ulang. Upsert saja tidak menghapus baris
            // lama, sehingga antrean kedaluwarsa tetap terhitung "terisi" dan angka bisa terhitung ganda.
            $dw->statement(<<<SQL
                DELETE f FROM fact_antrean f
                LEFT JOIN {$source}.antrean a ON a.antrean_id = f.antrean_id
                WHERE a.antrean_id IS NULL
            SQL);
            // Fakta berstatus aktif dari ETL versi lama: dibuang, karena fakta hanya menyimpan status akhir.
            $dw->statement('DELETE FROM fact_antrean WHERE is_completed = 0 AND is_cancelled = 0');

            // Agregat selalu dibangun ulang dari fakta agar konsisten dengan perubahan status antrean lama.
            $dw->statement('DELETE FROM agg_antrean_harian');
            $dw->statement(<<<'SQL'
                INSERT INTO agg_antrean_harian
                  (waktu_key, puskesmas_key, layanan_key, jadwal_key, status_antrean,
                   jumlah_antrean, jumlah_selesai, jumlah_batal, kapasitas_jadwal)
                SELECT waktu_key, MAX(puskesmas_key), MAX(layanan_key), jadwal_key, status_antrean,
                       SUM(jumlah_antrean), SUM(is_completed), SUM(is_cancelled), MAX(kapasitas_jadwal)
                FROM fact_antrean
                GROUP BY waktu_key, jadwal_key, status_antrean
            SQL);

            $this->loadAdditionalFacts($dw, $source);
        });

        return collect([
            'dim_waktu', 'dim_jam', 'dim_puskesmas', 'dim_layanan', 'dim_jadwal', 'dim_pasien', 'dim_petugas',
            'fact_antrean', 'agg_antrean_harian',
            'fact_utilisasi_jadwal_harian', 'fact_aktivitas_pasien_bulanan', 'fact_cakupan_layanan',
        ])
            ->mapWithKeys(fn ($table) => [$table => $dw->table($table)->count()])
            ->all();
    }

    /**
     * dim_pasien dan tiga fact turunan. Fact selalu dibangun ulang penuh (dari fact_antrean dan jadwal)
     * agar konsisten dengan perubahan status antrean lama; dim_pasien di-upsert supaya pasien_key stabil.
     */
    private function loadAdditionalFacts(Connection $dw, string $source): void
    {
        $dw->statement('DELETE FROM fact_aktivitas_pasien_bulanan');
        $dw->statement('DELETE FROM fact_utilisasi_jadwal_harian');
        $dw->statement('DELETE FROM fact_cakupan_layanan');

        // Mode penuh: setelah fact turunan kosong, buang baris dimensi yatim (tanggal tanpa antrean,
        // jadwal dan pasien yang sudah tidak ada di sumber). Tanpa ini F1 tetap membuat kerangka
        // untuk tanggal dan jadwal lama, dan dim_pasien menyimpan akun yang sudah dihapus.
        if ($this->option('full')) {
            $dw->statement(<<<'SQL'
                DELETE w FROM dim_waktu w
                WHERE NOT EXISTS (SELECT 1 FROM fact_antrean f WHERE f.waktu_key = w.waktu_key)
            SQL);
            $dw->statement(<<<SQL
                DELETE dj FROM dim_jadwal dj
                LEFT JOIN {$source}.jadwal j ON j.jadwal_id = dj.jadwal_id
                WHERE j.jadwal_id IS NULL
                  AND NOT EXISTS (SELECT 1 FROM fact_antrean f WHERE f.jadwal_key = dj.jadwal_key)
            SQL);
            $dw->statement(<<<SQL
                DELETE ps FROM dim_pasien ps
                LEFT JOIN {$source}.akun ak ON ak.akun_id = ps.akun_id
                WHERE ak.akun_id IS NULL
            SQL);
        }

        // Puskesmas utama = paling sering dikunjungi; seri => kunjungan terakhir paling baru.
        $dw->statement(<<<SQL
            INSERT INTO dim_pasien (akun_id, nik, nama_lengkap, status_akun, tanggal_registrasi, puskesmas_utama_key, kecamatan_utama)
            SELECT * FROM (
              SELECT ak.akun_id, ak.nik, ak.nama_lengkap, ak.status_akun, DATE(ak.created_at) AS tanggal_registrasi,
                     utama.puskesmas_key AS puskesmas_utama_key, dp.kecamatan AS kecamatan_utama
              FROM {$source}.akun ak
              LEFT JOIN (
                SELECT akun_id, puskesmas_key
                FROM (
                  SELECT akun_id, puskesmas_key,
                         ROW_NUMBER() OVER (PARTITION BY akun_id
                                            ORDER BY COUNT(*) DESC, MAX(waktu_key) DESC, puskesmas_key) AS rn
                  FROM fact_antrean
                  GROUP BY akun_id, puskesmas_key
                ) ranked
                WHERE rn = 1
              ) utama ON utama.akun_id = ak.akun_id
              LEFT JOIN dim_puskesmas dp ON dp.puskesmas_key = utama.puskesmas_key
              WHERE ak.role = 'MASYARAKAT'
            ) AS src
            ON DUPLICATE KEY UPDATE
              nik = src.nik, nama_lengkap = src.nama_lengkap, status_akun = src.status_akun,
              tanggal_registrasi = src.tanggal_registrasi, puskesmas_utama_key = src.puskesmas_utama_key,
              kecamatan_utama = src.kecamatan_utama
        SQL);

        // F1: kerangka = jadwal AKTIF × tanggal yang harinya cocok (sejak jadwal dibuat), ditambah kombinasi
        // yang benar-benar punya antrean. Jadwal NONAKTIF tidak menambah kapasitas kosong.
        // Kapasitas memakai kapasitas saat antrean dimuat (fact_antrean.kapasitas_jadwal) bila ada,
        // terisi = daftar − batal (fakta hanya berisi status akhir; pengurang antrean aktif yang kedaluwarsa
        // tetap ada sebagai pengaman bila data lama masih memuat status aktif).
        $dw->statement(<<<SQL
            INSERT INTO fact_utilisasi_jadwal_harian
              (waktu_key, jadwal_key, puskesmas_key, layanan_key, kapasitas,
               jumlah_daftar, jumlah_selesai, jumlah_batal, jumlah_terisi,
               sisa_kuota, kelebihan_permintaan, persen_utilisasi, is_penuh)
            SELECT x.waktu_key, x.jadwal_key, x.puskesmas_key, x.layanan_key, x.kapasitas,
                   x.jumlah_daftar, x.jumlah_selesai, x.jumlah_batal, x.jumlah_terisi,
                   GREATEST(x.kapasitas - x.jumlah_terisi, 0),
                   GREATEST(x.jumlah_terisi - x.kapasitas, 0),
                   IF(x.kapasitas > 0, ROUND(x.jumlah_terisi / x.kapasitas * 100, 2), 0),
                   (x.kapasitas > 0 AND x.jumlah_terisi >= x.kapasitas)
            FROM (
              SELECT s.waktu_key, s.jadwal_key, dp.puskesmas_key, dl.layanan_key,
                     COALESCE(a.kapasitas_saat_daftar, dj.kapasitas, 0) AS kapasitas,
                     COALESCE(a.jumlah_daftar, 0) AS jumlah_daftar,
                     COALESCE(a.jumlah_selesai, 0) AS jumlah_selesai,
                     COALESCE(a.jumlah_batal, 0) AS jumlah_batal,
                     COALESCE(a.jumlah_daftar, 0) - COALESCE(a.jumlah_batal, 0) - COALESCE(a.jumlah_kedaluwarsa, 0) AS jumlah_terisi
              FROM (
                SELECT w.waktu_key, dj.jadwal_key
                FROM dim_waktu w
                JOIN dim_jadwal dj
                  ON dj.hari = ELT(DAYOFWEEK(w.tanggal), 'MINGGU','SENIN','SELASA','RABU','KAMIS','JUMAT','SABTU')
                 AND dj.status = 'AKTIF'
                 AND (dj.tanggal_mulai IS NULL OR w.tanggal >= dj.tanggal_mulai)
                UNION
                SELECT DISTINCT waktu_key, jadwal_key FROM fact_antrean
              ) s
              JOIN dim_jadwal dj           ON dj.jadwal_key   = s.jadwal_key
              JOIN {$source}.jadwal j      ON j.jadwal_id     = dj.jadwal_id
              JOIN dim_puskesmas dp        ON dp.puskesmas_id = j.puskesmas_id
              JOIN dim_layanan dl          ON dl.layanan_id   = j.layanan_id
              LEFT JOIN (
                SELECT fa.waktu_key, fa.jadwal_key, COUNT(*) AS jumlah_daftar,
                       SUM(fa.is_completed) AS jumlah_selesai, SUM(fa.is_cancelled) AS jumlah_batal,
                       SUM(fa.is_completed = 0 AND fa.is_cancelled = 0 AND wa.tanggal < CURRENT_DATE) AS jumlah_kedaluwarsa,
                       MAX(fa.kapasitas_jadwal) AS kapasitas_saat_daftar
                FROM fact_antrean fa
                JOIN dim_waktu wa ON wa.waktu_key = fa.waktu_key
                GROUP BY fa.waktu_key, fa.jadwal_key
              ) a ON a.waktu_key = s.waktu_key AND a.jadwal_key = s.jadwal_key
            ) x
        SQL);

        // F2: agregat fact_antrean per pasien per bulan.
        $dw->statement(<<<'SQL'
            INSERT INTO fact_aktivitas_pasien_bulanan
              (pasien_key, bulan_key, tahun, bulan, puskesmas_utama_key,
               jumlah_kunjungan, jumlah_selesai, jumlah_batal, rasio_batal,
               jumlah_puskesmas_berbeda, jumlah_layanan_berbeda, kunjungan_luar_wilayah, is_pasien_baru)
            SELECT ps.pasien_key, w.tahun * 100 + w.bulan, w.tahun, w.bulan, ps.puskesmas_utama_key,
                   COUNT(*), SUM(f.is_completed), SUM(f.is_cancelled),
                   ROUND(SUM(f.is_cancelled) / COUNT(*) * 100, 2),
                   COUNT(DISTINCT f.puskesmas_key), COUNT(DISTINCT f.layanan_key),
                   SUM(COALESCE(dv.kecamatan <> ps.kecamatan_utama, 0)),
                   (w.tahun * 100 + w.bulan) = MIN(pertama.bulan_pertama)
            FROM fact_antrean f
            JOIN dim_waktu w      ON w.waktu_key      = f.waktu_key
            JOIN dim_pasien ps    ON ps.akun_id       = f.akun_id
            JOIN dim_puskesmas dv ON dv.puskesmas_key = f.puskesmas_key
            JOIN (
              SELECT f2.akun_id, MIN(w2.tahun * 100 + w2.bulan) AS bulan_pertama
              FROM fact_antrean f2
              JOIN dim_waktu w2 ON w2.waktu_key = f2.waktu_key
              GROUP BY f2.akun_id
            ) pertama ON pertama.akun_id = f.akun_id
            GROUP BY ps.pasien_key, w.tahun, w.bulan, ps.puskesmas_utama_key
        SQL);

        // F3: semua kombinasi puskesmas × layanan × 7 hari, di-LEFT JOIN ke jadwal AKTIF.
        $dw->statement(<<<SQL
            INSERT INTO fact_cakupan_layanan
              (puskesmas_key, layanan_key, hari, urutan_hari, is_tersedia, jumlah_jadwal,
               jumlah_dokter, total_kapasitas, jam_buka_awal, jam_tutup_akhir, tanggal_snapshot)
            SELECT dp.puskesmas_key, dl.layanan_key, h.hari, h.urutan_hari,
                   COALESCE(j.jumlah_jadwal, 0) > 0, COALESCE(j.jumlah_jadwal, 0),
                   COALESCE(j.jumlah_dokter, 0), COALESCE(j.total_kapasitas, 0),
                   j.jam_buka_awal, j.jam_tutup_akhir, CURRENT_DATE
            FROM dim_puskesmas dp
            CROSS JOIN dim_layanan dl
            CROSS JOIN (
              SELECT 'SENIN' AS hari, 1 AS urutan_hari UNION ALL SELECT 'SELASA', 2 UNION ALL
              SELECT 'RABU', 3 UNION ALL SELECT 'KAMIS', 4 UNION ALL SELECT 'JUMAT', 5 UNION ALL
              SELECT 'SABTU', 6 UNION ALL SELECT 'MINGGU', 7
            ) h
            LEFT JOIN (
              SELECT jd.puskesmas_id, jd.layanan_id, jd.hari, COUNT(*) AS jumlah_jadwal,
                     COUNT(DISTINCT NULLIF(TRIM(jd.nama_dokter), '')) AS jumlah_dokter,
                     SUM(jd.kapasitas) AS total_kapasitas,
                     MIN(jd.jam_buka) AS jam_buka_awal, MAX(jd.jam_tutup) AS jam_tutup_akhir
              FROM {$source}.jadwal jd
              WHERE jd.status = 'AKTIF'
              GROUP BY jd.puskesmas_id, jd.layanan_id, jd.hari
            ) j ON j.puskesmas_id = dp.puskesmas_id AND j.layanan_id = dl.layanan_id AND j.hari = h.hari
        SQL);
    }

    /** @return bool true bila kolom baru ditambahkan. */
    private function addColumnIfMissing(Connection $dw, string $table, string $column, string $definition): bool
    {
        $exists = $dw->selectOne(
            'SELECT COUNT(*) AS jumlah FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        )->jumlah > 0;
        if (! $exists) {
            $dw->statement("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }

        return ! $exists;
    }

    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}

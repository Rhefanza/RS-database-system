<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generator data dummy historis untuk data warehouse.
 *
 * queue:simulate hanya membuat jadwal dan antrean untuk HARI INI, sehingga riwayatnya
 * tidak seimbang (hari tertentu nyaris kosong, kapasitas seragam, pasien sedikit tapi
 * datang ribuan kali). Command ini membangun ulang jadwal dan antrean beberapa bulan
 * ke belakang dengan variasi yang disengaja:
 *
 *  - Jadwal: Poli Umum Senin–Sabtu, layanan lain 1–4 hari per minggu, dan tidak semua
 *    puskesmas punya semua layanan (agar F3 menunjukkan gap). Kapasitas 15–60.
 *  - Permintaan: stabil dari bulan ke bulan seperti kunjungan puskesmas pada umumnya, dengan
 *    faktor per puskesmas (sepi s.d. padat), per hari (Senin terpadat, Sabtu tersepi), per layanan,
 *    musim (kunjungan Poli Umum dan laboratorium naik perlahan saat musim hujan Nov–Jan),
 *    libur nasional (puskesmas tutup, hari kerja berikutnya lebih padat), dan variasi harian kecil.
 *    Antrean yang terisi dibatasi kapasitas, sehingga jadwal padat benar-benar penuh.
 *  - Jadwal: dengan --pakai-jadwal, jadwal yang sudah ada di database dipakai apa adanya (hari, jam,
 *    kapasitas, status) dan antrean hanya dibuat mulai tanggal jadwal itu dibuat.
 *  - Pasien: sebagian besar sudah terdaftar sejak awal, sisanya bergabung bertahap (created_at tersebar),
 *    masing-masing punya puskesmas rumah, frekuensi kunjungan, dan kecenderungan membatalkan.
 *
 * Hasilnya hanya berisi status akhir (COMPLETED / CANCELLED) untuk tanggal sebelum hari ini.
 */
class GenerateHistoricalData extends Command
{
    protected $signature = 'dummy:riwayat
        {--bulan=6 : Jumlah bulan riwayat ke belakang}
        {--seed=2026 : Seed acak agar hasil bisa diulang persis}
        {--sampai= : Tanggal akhir riwayat (YYYY-MM-DD). Kosong = kemarin. Isi agar data sama di semua komputer}
        {--pakai-jadwal : Pakai jadwal yang sudah ada di database, tanpa menghapus dan membuat ulang jadwal}
        {--force : Jalankan tanpa konfirmasi}';

    protected $description = 'Bangun ulang jadwal dan antrean dummy historis yang bervariasi untuk data warehouse';

    private const HARI = ['SENIN', 'SELASA', 'RABU', 'KAMIS', 'JUMAT', 'SABTU'];

    /** Faktor permintaan per hari: awal pekan padat, akhir pekan sepi. */
    private const FAKTOR_HARI = [
        'SENIN' => 1.30, 'SELASA' => 1.10, 'RABU' => 1.00, 'KAMIS' => 0.95, 'JUMAT' => 0.75, 'SABTU' => 0.60,
    ];

    /**
     * Jam pelayanan puskesmas Kota Surabaya, mengikuti standar pelayanan resmi Dinkes Surabaya
     * (contoh: Penetapan Kepala UPTD Puskesmas Benowo No. 400.7.3/100.1.3/436.7.2.3.7/2025):
     *   pagi  Senin–Kamis 07.30–14.30, Jumat 07.30–11.30, Sabtu 07.30–13.00;
     *   sore  Senin–Jumat 14.30–17.30 (Sabtu tidak ada sesi sore).
     * Jam ditetapkan per hari, bukan per poli: semua layanan berjalan di dalam sesi ini.
     * Sesi sore disimpan sebagai baris jadwal terpisah (unique puskesmas_id, layanan_id, hari, jam_buka).
     */
    private const JAM_PAGI = [
        'SENIN' => ['07:30', '14:30'], 'SELASA' => ['07:30', '14:30'], 'RABU' => ['07:30', '14:30'],
        'KAMIS' => ['07:30', '14:30'], 'JUMAT' => ['07:30', '11:30'], 'SABTU' => ['07:30', '13:00'],
    ];

    private const JAM_SORE = ['14:30', '17:30'];

    /**
     * Libur nasional (SKB 3 Menteri tentang Hari Libur Nasional dan Cuti Bersama 2026). Pelayanan rawat jalan
     * puskesmas tutup, sehingga tidak ada antrean; hari buka berikutnya lebih padat karena pasien yang tertunda.
     */
    private const LIBUR = [
        '2026-01-01' => 'Tahun Baru Masehi',
        '2026-08-17' => 'Hari Kemerdekaan RI',
        '2026-08-25' => 'Maulid Nabi Muhammad SAW',
        '2026-12-25' => 'Hari Raya Natal',
    ];

    /** Lonjakan permintaan pada hari buka pertama sesudah libur. */
    private const FAKTOR_SESUDAH_LIBUR = 1.15;

    /**
     * Indeks musiman bulanan (nilai di pertengahan bulan, diinterpolasi per hari agar tidak ada lompatan
     * antarbulan): kunjungan naik pada musim hujan (ISPA, diare, demam berdarah) dan turun pada kemarau.
     */
    private const INDEKS_MUSIM = [
        1 => 1.11, 2 => 1.10, 3 => 1.06, 4 => 1.02, 5 => 0.98, 6 => 0.96,
        7 => 0.95, 8 => 0.95, 9 => 0.97, 10 => 1.01, 11 => 1.06, 12 => 1.10,
    ];

    /** Permintaan sesi sore relatif terhadap kuotanya: lebih sepi daripada pagi. */
    private const FAKTOR_SORE = 0.60;

    /** Lama sesi pagi Senin–Kamis (jam); kapasitas sesi lain disesuaikan dengan lamanya. */
    private const JAM_SESI_PENUH = 7.0;

    /**
     * Profil layanan:
     * - peluang  : peluang puskesmas punya layanan ini (standar ILP: semua puskesmas menyediakan layanan inti);
     * - hari     : rentang hari buka per minggu (layanan inti setiap hari kerja; imunisasi & gizi hanya hari tertentu);
     * - kapasitas: kuota untuk sesi pagi penuh (7 jam), dibagi proporsional untuk Jumat dan Sabtu;
     * - sore     : [peluang puskesmas membuka sesi sore Senin–Jumat, rentang kuota sesi sore] atau null;
     * - permintaan: faktor permintaan relatif terhadap kuota;
     * - musim    : kepekaan terhadap indeks musiman (1 = penuh, 0 = tidak terpengaruh).
     */
    private const PROFIL_LAYANAN = [
        'Poli Umum' => ['peluang' => 1.00, 'hari' => [6, 6], 'kapasitas' => [50, 80], 'sore' => [0.80, [15, 30]], 'permintaan' => 1.05, 'musim' => 1.0],
        'KIA' => ['peluang' => 1.00, 'hari' => [6, 6], 'kapasitas' => [25, 40], 'sore' => [0.30, [8, 15]], 'permintaan' => 0.85, 'musim' => 0.3],
        'Poli Gigi' => ['peluang' => 0.95, 'hari' => [5, 6], 'kapasitas' => [15, 25], 'sore' => null, 'permintaan' => 1.00, 'musim' => 0.0],
        'Imunisasi' => ['peluang' => 1.00, 'hari' => [1, 2], 'kapasitas' => [30, 50], 'sore' => null, 'permintaan' => 0.80, 'musim' => 0.0],
        'Laboratorium' => ['peluang' => 0.90, 'hari' => [5, 6], 'kapasitas' => [25, 40], 'sore' => null, 'permintaan' => 0.70, 'musim' => 0.7],
        'Poli Gizi' => ['peluang' => 0.90, 'hari' => [2, 3], 'kapasitas' => [10, 20], 'sore' => null, 'permintaan' => 0.55, 'musim' => 0.0],
    ];


    private const DOKTER = [
        'dr. Nara Pratama', 'dr. Alya Maheswari', 'dr. Bima Santosa', 'dr. Citra Lestari',
        'dr. Damar Wicaksono', 'dr. Elina Putri', 'dr. Farhan Nugraha', 'dr. Gita Anindya',
        'dr. Hadi Kurniawan', 'dr. Intan Permata', 'dr. Jati Raharjo', 'dr. Kirana Dewi',
        'dr. Laras Ayuningtyas', 'dr. Mahesa Putra', 'dr. Nadia Rahmawati', 'dr. Oki Firmansyah',
    ];

    /**
     * Pembagi untuk menentukan jumlah pasien dari perkiraan kunjungan bulanan. Nilai 1,0 menghasilkan
     * sekitar 1,5 kunjungan per pasien aktif per bulan, karena tidak semua pasien sudah bergabung.
     */
    private const KUNJUNGAN_PER_PASIEN_BULAN = 1.0;

    private const NIK_PREFIX = '3578029';

    public function handle(): int
    {
        $bulan = max(1, (int) $this->option('bulan'));
        mt_srand((int) $this->option('seed'));

        $puskesmas = DB::table('puskesmas')->where('status', 'AKTIF')->orderBy('puskesmas_id')->get(['puskesmas_id', 'nama_puskesmas']);
        $layanan = DB::table('layanan')->where('status', 'AKTIF')->pluck('layanan_id', 'nama_layanan');
        if ($puskesmas->isEmpty() || $layanan->isEmpty()) {
            $this->error('Puskesmas atau layanan belum ada. Jalankan php artisan db:seed terlebih dahulu.');

            return self::FAILURE;
        }

        // Tanpa --sampai, riwayat berakhir kemarin sehingga hasilnya bergantung pada hari perintah dijalankan.
        // Dengan --sampai, rentang tanggal tetap dan seed yang sama menghasilkan data yang identik di komputer mana pun.
        $sampai = $this->option('sampai');
        if ($sampai !== null) {
            try {
                $akhir = CarbonImmutable::createFromFormat('!Y-m-d', (string) $sampai);
            } catch (\Throwable) {
                $akhir = false;
            }
            if (! $akhir || $akhir->format('Y-m-d') !== $sampai) {
                $this->error('Format --sampai harus YYYY-MM-DD, misalnya --sampai=2026-12-08.');

                return self::FAILURE;
            }
            if ($akhir->greaterThanOrEqualTo(CarbonImmutable::today())) {
                $this->error('--sampai harus sebelum hari ini, karena riwayat hanya berisi antrean berstatus akhir.');

                return self::FAILURE;
            }
        } else {
            $akhir = CarbonImmutable::yesterday();
        }
        // Mulai di tanggal 1 supaya tidak ada bulan pertama yang hanya berisi beberapa hari.
        $awal = $akhir->startOfMonth()->subMonthsNoOverflow($bulan - 1);

        $this->warn($this->option('pakai-jadwal')
            ? 'Semua data di tabel antrean akan DIHAPUS lalu dibangun ulang. Jadwal yang ada tetap dipakai.'
            : 'Semua data di tabel antrean dan jadwal akan DIHAPUS lalu dibangun ulang.');
        $this->line(sprintf('  antrean saat ini: %d baris, jadwal saat ini: %d baris', DB::table('antrean')->count(), DB::table('jadwal')->count()));
        $this->line("  rentang riwayat baru: {$awal->toDateString()} s.d. {$akhir->toDateString()}");
        if (! $this->option('force') && ! $this->confirm('Lanjutkan?')) {
            return self::FAILURE;
        }

        $pakaiJadwal = (bool) $this->option('pakai-jadwal');
        if ($pakaiJadwal && ! DB::table('jadwal')->where('status', 'AKTIF')->exists()) {
            $this->error('Tidak ada jadwal aktif di database. Jalankan tanpa --pakai-jadwal untuk membuat jadwal.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($puskesmas, $layanan, $awal, $akhir, $pakaiJadwal) {
            DB::table('antrean')->delete();
            if (! $pakaiJadwal) {
                DB::table('jadwal')->delete();
            }
            DB::table('akun')->where('role', 'MASYARAKAT')->where('nik', 'like', self::NIK_PREFIX.'%')->delete();

            $faktorPuskesmas = $this->buatFaktorPuskesmas($puskesmas);
            $jadwal = $pakaiJadwal ? $this->muatJadwal($awal) : $this->buatJadwal($puskesmas, $layanan, $awal);
            $this->info(sprintf('Jadwal dibuat: %d (%d aktif)', count($jadwal), count(array_filter($jadwal, fn ($j) => $j['status'] === 'AKTIF'))));

            $pasien = $this->buatPasien($puskesmas, $jadwal, $faktorPuskesmas, $awal, $akhir);
            $this->info('Pasien tersedia: '.count($pasien['semua']));

            $total = $this->buatAntrean($jadwal, $pasien, $faktorPuskesmas, $awal, $akhir);
            $this->info("Antrean dibuat: {$total}");

            // Selesai/dibatalkan oleh petugas puskesmasnya. Lewat SQL, bukan generator acak,
            // supaya jumlah dan status antrean tetap sama dengan angka acuan tim.
            $this->info('Pencatat status diisi: '.\App\Models\Queue::fillMissingChangerWithOfficer());
        });

        $this->newLine();
        $this->info('Selesai. Lanjutkan dengan: php artisan dw:etl --full');

        return self::SUCCESS;
    }

    /**
     * Faktor permintaan per puskesmas: sebagian kecil sangat padat, sebagian kecil sepi.
     *
     * @return array<int, float>
     */
    private function buatFaktorPuskesmas($puskesmas): array
    {
        $faktor = [];
        foreach ($puskesmas as $p) {
            $r = $this->acak();
            $faktor[$p->puskesmas_id] = match (true) {
                $r < 0.15 => $this->rentang(0.20, 0.40),  // sepi
                $r < 0.80 => $this->rentang(0.50, 0.85),  // normal
                default => $this->rentang(0.95, 1.30),    // padat, sering penuh
            };
        }

        return $faktor;
    }

    /** @return array<int, array{jadwal_id:int, puskesmas_id:int, nama_layanan:string, hari:string, kapasitas:int, status:string, jam_buka:string, jam_tutup:string, permintaan:float}> */
    private function buatJadwal($puskesmas, $layanan, CarbonImmutable $awal): array
    {
        $jadwal = [];
        $sekarang = now();
        foreach ($puskesmas as $indexPuskesmas => $p) {
            foreach (self::PROFIL_LAYANAN as $nama => $profil) {
                if (! isset($layanan[$nama]) || $this->acak() > $profil['peluang']) {
                    continue;
                }
                $jumlahHari = mt_rand($profil['hari'][0], $profil['hari'][1]);
                $hariDipilih = $this->ambilAcak(self::HARI, $jumlahHari);
                // Kapasitas sama untuk satu layanan di satu puskesmas, beda antarpuskesmas.
                $kapasitasDasar = mt_rand($profil['kapasitas'][0], $profil['kapasitas'][1]);
                $dokter = self::DOKTER[($indexPuskesmas * 3 + crc32($nama)) % count(self::DOKTER)];

                $bukaSore = $profil['sore'] !== null && $this->acak() < $profil['sore'][0];
                $kapasitasSore = $bukaSore ? mt_rand($profil['sore'][1][0], $profil['sore'][1][1]) : 0;

                foreach ($hariDipilih as $hari) {
                    [$jamBuka, $jamTutup] = self::JAM_PAGI[$hari];
                    // Kuota pagi sebanding dengan lama sesi: Jumat (4 jam) dan Sabtu (5,5 jam) lebih kecil.
                    $sesi = [[$jamBuka, $jamTutup, max(5, (int) round($kapasitasDasar * $this->lamaJam($jamBuka, $jamTutup) / self::JAM_SESI_PENUH)), $profil['permintaan']]];
                    if ($bukaSore && $hari !== 'SABTU') {
                        $sesi[] = [self::JAM_SORE[0], self::JAM_SORE[1], $kapasitasSore, $profil['permintaan'] * self::FAKTOR_SORE];
                    }
                    foreach ($sesi as [$jamBuka, $jamTutup, $kapasitas, $permintaan]) {
                        $status = $this->acak() < 0.04 ? 'NONAKTIF' : 'AKTIF';
                        $id = DB::table('jadwal')->insertGetId([
                            'puskesmas_id' => $p->puskesmas_id,
                            'layanan_id' => $layanan[$nama],
                            'nama_dokter' => $dokter,
                            'spesialisasi' => $nama === 'Poli Gigi' ? 'Dokter Gigi' : 'Dokter Umum',
                            'hari' => $hari,
                            'jam_buka' => $jamBuka,
                            'jam_tutup' => $jamTutup,
                            'kapasitas' => $kapasitas,
                            'status' => $status,
                            'created_at' => $awal->subDays(14),
                            'updated_at' => $sekarang,
                        ], 'jadwal_id');
                        $jadwal[$id] = [
                            'jadwal_id' => $id, 'puskesmas_id' => $p->puskesmas_id, 'nama_layanan' => $nama,
                            'hari' => $hari, 'kapasitas' => $kapasitas, 'status' => $status,
                            'jam_buka' => $jamBuka, 'jam_tutup' => $jamTutup, 'permintaan' => $permintaan,
                            'musim' => $profil['musim'], 'mulai' => 0,
                        ];
                    }
                }
            }
        }

        return $jadwal;
    }

    /**
     * Jadwal yang sudah ada di database, diurutkan menurut atributnya (bukan ID) supaya urutan acak tetap sama.
     * Jadwal yang dibuat di tengah rentang hanya mendapat antrean mulai tanggal pembuatannya.
     *
     * @return array<int, array<string, mixed>>
     */
    private function muatJadwal(CarbonImmutable $awal): array
    {
        $rows = DB::table('jadwal as j')
            ->join('layanan as l', 'l.layanan_id', '=', 'j.layanan_id')
            ->join('puskesmas as p', 'p.puskesmas_id', '=', 'j.puskesmas_id')
            ->where('p.status', 'AKTIF')
            ->orderBy('j.puskesmas_id')->orderBy('l.nama_layanan')
            ->orderByRaw("FIELD(j.hari, 'SENIN', 'SELASA', 'RABU', 'KAMIS', 'JUMAT', 'SABTU', 'MINGGU')")
            ->orderBy('j.jam_buka')->orderBy('j.jadwal_id')
            ->get(['j.jadwal_id', 'j.puskesmas_id', 'l.nama_layanan', 'j.hari', 'j.kapasitas', 'j.status', 'j.jam_buka', 'j.jam_tutup', 'j.created_at']);

        $jadwal = [];
        foreach ($rows as $r) {
            $profil = self::PROFIL_LAYANAN[$r->nama_layanan] ?? ['permintaan' => 0.80, 'musim' => 0.0];
            $jamBuka = substr($r->jam_buka, 0, 5);
            $dibuat = $r->created_at ? CarbonImmutable::parse($r->created_at)->startOfDay() : $awal;
            $jadwal[$r->jadwal_id] = [
                'jadwal_id' => (int) $r->jadwal_id, 'puskesmas_id' => (int) $r->puskesmas_id, 'nama_layanan' => $r->nama_layanan,
                'hari' => $r->hari, 'kapasitas' => (int) $r->kapasitas, 'status' => $r->status,
                'jam_buka' => $jamBuka, 'jam_tutup' => substr($r->jam_tutup, 0, 5),
                'permintaan' => $profil['permintaan'] * ($jamBuka >= self::JAM_SORE[0] ? self::FAKTOR_SORE : 1.0),
                'musim' => $profil['musim'],
                'mulai' => max(0, (int) $awal->diffInDays($dibuat, false)),
            ];
        }

        return $jadwal;
    }

    /**
     * Jumlah pasien diturunkan dari perkiraan kunjungan per bulan, supaya rata-rata
     * kunjungan per pasien realistis (~1–2 kali per bulan).
     */
    private function buatPasien($puskesmas, array $jadwal, array $faktorPuskesmas, CarbonImmutable $awal, CarbonImmutable $akhir): array
    {
        // Perkiraan kunjungan per bulan per puskesmas (jadwal aktif × ~4,3 pekan × kapasitas × faktor),
        // ditimbang dengan bagian rentang saat jadwal sudah berjalan.
        $perkiraan = array_fill_keys($puskesmas->pluck('puskesmas_id')->all(), 0.0);
        $hariTotal = $awal->diffInDays($akhir) + 1;
        foreach ($jadwal as $j) {
            if ($j['status'] === 'AKTIF' && isset(self::FAKTOR_HARI[$j['hari']]) && isset($perkiraan[$j['puskesmas_id']])) {
                $perkiraan[$j['puskesmas_id']] += 4.3 * $j['kapasitas'] * $faktorPuskesmas[$j['puskesmas_id']]
                    * self::FAKTOR_HARI[$j['hari']] * $j['permintaan'] * 0.85
                    * max(0.0, 1 - $j['mulai'] / $hariTotal);
            }
        }

        // Akun masyarakat lama (dari DatabaseSeeder) ikut dipakai, dibagi rata ke puskesmas.
        $lama = DB::table('akun')->where('role', 'MASYARAKAT')->orderBy('akun_id')->pluck('akun_id')->all();
        $idPuskesmas = array_keys($perkiraan);
        $hariRentang = $awal->diffInDays($akhir) + 1;

        $perPuskesmas = array_fill_keys($idPuskesmas, []);
        $semua = [];
        $tambahPasien = function (int $akunId, int $puskesmasId, int $hariGabung) use (&$perPuskesmas, &$semua) {
            $pasien = [
                'akun_id' => $akunId,
                'gabung' => $hariGabung,
                // Bobot kunjungan: mayoritas jarang datang, sebagian kecil rutin (penyakit kronis, ibu hamil).
                'bobot' => $this->acak() < 0.15 ? $this->rentang(2.5, 4.0) : $this->rentang(0.6, 1.4),
                'batal' => $this->acak() < 0.10 ? $this->rentang(0.25, 0.45) : $this->rentang(0.02, 0.10),
            ];
            $perPuskesmas[$puskesmasId][] = $pasien;
            $semua[] = $pasien;
        };

        foreach ($lama as $i => $akunId) {
            $tambahPasien($akunId, $idPuskesmas[$i % count($idPuskesmas)], 0);
        }

        $nomor = 0;
        $baris = [];
        $sekarang = now();
        foreach ($perkiraan as $puskesmasId => $kunjunganBulanan) {
            $jumlah = max(20, (int) round($kunjunganBulanan / self::KUNJUNGAN_PER_PASIEN_BULAN));
            for ($i = 0; $i < $jumlah; $i++) {
                $nomor++;
                // 75% pasien sudah terdaftar sejak awal; sisanya pasien baru yang datang merata sepanjang rentang.
                $hariGabung = $this->acak() < 0.75 ? 0 : mt_rand(0, $hariRentang - 1);
                $tanggalGabung = $awal->addDays($hariGabung);
                $nik = self::NIK_PREFIX.str_pad((string) $nomor, 9, '0', STR_PAD_LEFT);
                $baris[] = [
                    'nik' => $nik,
                    'nama_lengkap' => 'Pasien Sintetis '.str_pad((string) $nomor, 5, '0', STR_PAD_LEFT),
                    'role' => 'MASYARAKAT',
                    'status_akun' => 'NONAKTIF',
                    'email' => null,
                    'password_hash' => null,
                    'nomor_telepon' => null,
                    'alamat' => null,
                    'status_data' => 'AKTIF',
                    'created_at' => $tanggalGabung->setTime(mt_rand(7, 20), mt_rand(0, 59)),
                    'updated_at' => $sekarang,
                    '_puskesmas' => $puskesmasId,
                    '_gabung' => $hariGabung,
                ];
            }
        }

        foreach (array_chunk($baris, 1000) as $chunk) {
            DB::table('akun')->insert(array_map(fn ($b) => array_diff_key($b, ['_puskesmas' => 1, '_gabung' => 1]), $chunk));
        }
        $idPerNik = DB::table('akun')->where('nik', 'like', self::NIK_PREFIX.'%')->pluck('akun_id', 'nik');
        foreach ($baris as $b) {
            $tambahPasien($idPerNik[$b['nik']], $b['_puskesmas'], $b['_gabung']);
        }

        // Urutkan per tanggal gabung agar "pasien yang sudah bergabung" = prefix array.
        foreach ($perPuskesmas as &$daftar) {
            usort($daftar, fn ($a, $b) => $a['gabung'] <=> $b['gabung']);
        }
        unset($daftar);
        usort($semua, fn ($a, $b) => $a['gabung'] <=> $b['gabung']);

        return ['per_puskesmas' => $perPuskesmas, 'semua' => $semua];
    }

    private function buatAntrean(array $jadwal, array $pasien, array $faktorPuskesmas, CarbonImmutable $awal, CarbonImmutable $akhir): int
    {
        $namaHari = [1 => 'SENIN', 2 => 'SELASA', 3 => 'RABU', 4 => 'KAMIS', 5 => 'JUMAT', 6 => 'SABTU', 7 => 'MINGGU'];
        $jadwalPerHari = [];
        foreach ($jadwal as $j) {
            if ($j['status'] === 'AKTIF') {
                $jadwalPerHari[$j['hari']][] = $j;
            }
        }

        $total = 0;
        $sesudahLibur = false;
        $buffer = [];
        $hariRentang = $awal->diffInDays($akhir) + 1;

        for ($hariKe = 0; $hariKe < $hariRentang; $hariKe++) {
            $tanggal = $awal->addDays($hariKe);
            $hari = $namaHari[$tanggal->dayOfWeekIso];
            if (isset(self::LIBUR[$tanggal->toDateString()])) {
                $sesudahLibur = true;   // puskesmas tutup; pasien menunda ke hari buka berikutnya

                continue;
            }
            if (! isset($jadwalPerHari[$hari], self::FAKTOR_HARI[$hari])) {
                continue;   // termasuk hari Minggu: puskesmas tidak membuka rawat jalan
            }

            $musim = $this->indeksMusim($tanggal);
            // Variasi harian seluruh kota yang kecil (cuaca, kegiatan warga), bukan lonjakan acak.
            $faktorHarian = $this->rentang(0.95, 1.05) * ($sesudahLibur ? self::FAKTOR_SESUDAH_LIBUR : 1.0);
            $sesudahLibur = false;
            $sudahDatang = [];

            foreach ($jadwalPerHari[$hari] as $j) {
                if ($hariKe < $j['mulai'] || ! isset($faktorPuskesmas[$j['puskesmas_id']])) {
                    continue;   // jadwal belum dibuka pada tanggal ini
                }
                $harapan = $j['kapasitas'] * $faktorPuskesmas[$j['puskesmas_id']] * self::FAKTOR_HARI[$hari]
                    * $j['permintaan'] * (1 + $j['musim'] * ($musim - 1)) * $faktorHarian
                    * $this->rentang(0.90, 1.10);
                $permintaan = $this->poisson($harapan);

                $nomor = 0;
                $terisi = 0;
                // Jam ambil antrean: mulai 30 menit sebelum sesi buka sampai loket tutup, yaitu 1 jam sebelum
                // sesi berakhir; paling ramai di awal (banyak pasien datang pagi). Nomor kecil selalu lebih awal.
                $mulai = $tanggal->setTimeFromTimeString($j['jam_buka'])->subMinutes(30);
                $rentangMenit = max(60, $mulai->diffInMinutes($tanggal->setTimeFromTimeString($j['jam_tutup'])->subMinutes(60)));
                $perkiraanAntrean = max(1, min($permintaan, $j['kapasitas']));
                for ($k = 0; $k < $permintaan && $terisi < $j['kapasitas']; $k++) {
                    $p = $this->pilihPasien($pasien, $j['puskesmas_id'], $hariKe, $sudahDatang);
                    if ($p === null) {
                        break;
                    }
                    $sudahDatang[$p['akun_id']] = true;
                    $batal = $this->acak() < $p['batal'];
                    if (! $batal) {
                        $terisi++;
                    }
                    $nomor++;
                    // Jitter dari hash, bukan dari generator acak bersama, supaya dengan seed yang sama
                    // jumlah, pasien, dan status antrean tetap persis seperti sebelumnya; hanya jamnya yang berubah.
                    // Kuncinya memakai atribut jadwal, bukan jadwal_id: ID auto increment berbeda di setiap
                    // komputer dan setiap kali dibangun ulang, sehingga jam ambil antrean ikut berbeda.
                    $jitter = (crc32("{$j['puskesmas_id']}|{$j['nama_layanan']}|{$j['hari']}|{$j['jam_buka']}|{$tanggal->toDateString()}|{$nomor}") % 1000) / 1000;
                    $posisi = min(1.0, ($nomor - $jitter) / $perkiraanAntrean);
                    $waktu = $mulai->addMinutes((int) round($rentangMenit * $posisi ** 1.5));
                    $buffer[] = [
                        'akun_id' => $p['akun_id'],
                        'jadwal_id' => $j['jadwal_id'],
                        'nomor_antrean' => $nomor,
                        'tanggal_daftar' => $tanggal->toDateString(),
                        'status_antrean' => $batal ? 'CANCELLED' : 'COMPLETED',
                        'created_at' => $waktu,
                        'updated_at' => $waktu->addHours(mt_rand(1, 4)),
                    ];
                }
            }

            if (count($buffer) >= 2000) {
                $total += $this->simpan($buffer);
            }
        }

        return $total + $this->simpan($buffer);
    }

    /** Pilih pasien yang sudah bergabung, ditimbang bobot kunjungannya; ~10% dari luar wilayah. */
    private function pilihPasien(array $pasien, int $puskesmasId, int $hariKe, array $sudahDatang): ?array
    {
        $daftar = $this->acak() < 0.10 ? $pasien['semua'] : $pasien['per_puskesmas'][$puskesmasId];
        $batas = $this->jumlahSudahGabung($daftar, $hariKe);
        if ($batas === 0) {
            $daftar = $pasien['semua'];
            $batas = $this->jumlahSudahGabung($daftar, $hariKe);
        }
        for ($coba = 0; $coba < 25 && $batas > 0; $coba++) {
            $p = $daftar[mt_rand(0, $batas - 1)];
            // Rejection sampling: peluang diterima sebanding bobot (maks 4).
            if (! isset($sudahDatang[$p['akun_id']]) && $this->acak() * 4.0 < $p['bobot']) {
                return $p;
            }
        }

        return null;
    }

    /** Jumlah pasien (prefix) yang tanggal gabungnya <= hariKe; daftar sudah terurut. */
    private function jumlahSudahGabung(array $daftar, int $hariKe): int
    {
        $lo = 0;
        $hi = count($daftar);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($daftar[$mid]['gabung'] <= $hariKe) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }

    private function simpan(array &$buffer): int
    {
        $n = count($buffer);
        foreach (array_chunk($buffer, 1000) as $chunk) {
            DB::table('antrean')->insert($chunk);
        }
        $buffer = [];

        return $n;
    }

    /** Indeks musiman harian: interpolasi linear antara nilai pertengahan bulan. */
    private function indeksMusim(CarbonImmutable $tanggal): float
    {
        $tengah = $tanggal->startOfMonth()->addDays(14);
        $tetangga = $tanggal->lessThan($tengah) ? $tengah->subMonthNoOverflow() : $tengah->addMonthNoOverflow();
        $tetangga = $tetangga->startOfMonth()->addDays(14);
        $bobot = abs($tengah->diffInDays($tanggal)) / max(1, abs($tengah->diffInDays($tetangga)));

        return self::INDEKS_MUSIM[$tengah->month] * (1 - $bobot) + self::INDEKS_MUSIM[$tetangga->month] * $bobot;
    }

    private function lamaJam(string $buka, string $tutup): float
    {
        [$jb, $mb] = array_map('intval', explode(':', $buka));
        [$jt, $mt] = array_map('intval', explode(':', $tutup));

        return (($jt * 60 + $mt) - ($jb * 60 + $mb)) / 60;
    }

    private function acak(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    private function rentang(float $min, float $max): float
    {
        return $min + $this->acak() * ($max - $min);
    }

    /** Ambil $n elemen acak tanpa pengulangan, urutan asli dipertahankan. */
    private function ambilAcak(array $items, int $n): array
    {
        $kunci = array_keys($items);
        for ($i = count($kunci) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$kunci[$i], $kunci[$j]] = [$kunci[$j], $kunci[$i]];
        }
        $dipilih = array_slice($kunci, 0, $n);
        sort($dipilih);

        return array_map(fn ($k) => $items[$k], $dipilih);
    }

    /** Sampel Poisson (Knuth untuk lambda kecil, pendekatan normal untuk lambda besar). */
    private function poisson(float $lambda): int
    {
        if ($lambda <= 0) {
            return 0;
        }
        if ($lambda > 30) {
            $u1 = max($this->acak(), 1e-12);
            $u2 = $this->acak();
            $z = sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);

            return max(0, (int) round($lambda + $z * sqrt($lambda)));
        }
        $l = exp(-$lambda);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $this->acak();
        } while ($p > $l);

        return $k - 1;
    }
}

<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Puskesmas;
use App\Models\Queue;
use App\Models\Schedule;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Dashboard masyarakat (/dashboard), dipindahkan dari commit 6f3b4e1. */
class PublicDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_open_public_dashboard_without_personal_data(): void
    {
        $this->useWarehouse();

        $this->get(route('public.dashboard'))
            ->assertOk()
            ->assertSee('Kapan puskesmas sepi?')
            ->assertSee('Puskesmas dengan tingkat keramaian terendah')
            ->assertDontSee('Riwayat saya')
            ->assertDontSee('Data warehouse');

        $this->getJson(route('public.dashboard.data'))
            ->assertOk()
            // 4 antrean pada 3 slot berkapasitas 10, 3 terisi → 10% (Sepi).
            ->assertJsonPath('kpi.total', 4)
            ->assertJsonPath('kpi.utilisasi', 10)
            ->assertJsonPath('kpi.keramaian', 'Sepi')
            ->assertJsonPath('kpi.hari_tersepi', 'Senin')
            ->assertJsonPath('window.akhir', '2026-10-06')
            ->assertJsonPath('days.0', ['hari' => 'Senin', 'buka' => true, 'utilisasi' => 10, 'keramaian' => 'Sepi', 'rata_antrean' => 2, 'jam_terpadat' => '08.00–08.59'])
            ->assertJsonPath('days.1.buka', false)
            // Seluruh kota: sel = jumlah puskesmas yang buka.
            ->assertJsonPath('schedule.mode', 'kota')
            ->assertJsonPath('schedule.total_puskesmas', 2)
            ->assertJsonPath('schedule.slot_per_minggu', 4)
            ->assertJsonCount(3, 'schedule.cells')
            ->assertJsonPath('alternatives.0.nama', 'Puskesmas Uji Dua')
            ->assertJsonPath('alternatives.0.url', route('puskesmas.show', 2))
            // Peringkat relatif, jadi tidak diberi label Sepi/Sedang/Ramai.
            ->assertJsonMissingPath('alternatives.0.keramaian')
            ->assertJsonMissingPath('personal');
    }

    public function test_public_dashboard_filters_one_puskesmas_and_suggests_others(): void
    {
        $this->useWarehouse();

        $this->getJson(route('public.dashboard.data', ['puskesmas' => 1]))
            ->assertOk()
            ->assertJsonPath('kpi.total', 3)
            ->assertJsonPath('schedule.mode', 'puskesmas')
            ->assertJsonPath('schedule.slot_per_minggu', 3)
            ->assertJsonPath('kpi.jadwal_per_minggu', 3)
            // Puskesmas yang sedang dilihat tidak ikut disarankan.
            ->assertJsonCount(1, 'alternatives')
            ->assertJsonPath('alternatives.0.nama', 'Puskesmas Uji Dua');

        $this->getJson(route('public.dashboard.data', ['puskesmas' => 'abc']))->assertUnprocessable();
    }

    public function test_citizen_history_page_shows_only_their_own_visits_from_the_application_database(): void
    {
        $district = District::create(['nama_kecamatan' => 'Kecamatan A']);
        $puskesmas = Puskesmas::create(['kecamatan_id' => $district->kecamatan_id, 'nama_puskesmas' => 'Puskesmas Riwayat', 'alamat' => 'Jl. Uji', 'status' => 'AKTIF']);
        $service = Service::create(['nama_layanan' => 'Poli Riwayat', 'status' => 'AKTIF']);
        $schedule = Schedule::create(['puskesmas_id' => $puskesmas->puskesmas_id, 'layanan_id' => $service->layanan_id, 'nama_dokter' => 'dr. Riwayat',
            'hari' => 'SENIN', 'jam_buka' => '08:00', 'jam_tutup' => '12:00', 'kapasitas' => 10, 'status' => 'AKTIF']);
        $citizen = $this->account(['role' => 'MASYARAKAT', 'email' => 'warga-riwayat@example.test']);
        $other = $this->account(['role' => 'MASYARAKAT', 'email' => 'warga-lain@example.test']);
        $queue = fn ($akun, $date, $number, $status) => Queue::create(['akun_id' => $akun->akun_id, 'jadwal_id' => $schedule->jadwal_id,
            'nomor_antrean' => $number, 'tanggal_daftar' => $date, 'status_antrean' => $status]);
        $queue($citizen, '2026-10-05', 1, 'COMPLETED');
        $queue($citizen, '2026-10-12', 2, 'CANCELLED');
        $queue($other, '2026-10-19', 7, 'COMPLETED');

        // Langsung dari database aplikasi: tidak perlu menunggu ETL data warehouse.
        $this->actingAs($citizen)->get(route('my-queues.history'))
            ->assertOk()
            ->assertSee('Riwayat kunjungan')
            ->assertSee('05 Okt 2026')
            ->assertSee('12 Okt 2026')
            ->assertDontSee('Keterangan')
            ->assertSee('dr. Riwayat')
            ->assertDontSee('19 Okt 2026');
        $this->actingAs($citizen)->get(route('my-queues.history', ['status' => 'CANCELLED']))
            // Ringkasan tetap menghitung semua kunjungan; tabelnya saja yang tersaring.
            ->assertOk()->assertSee('<td><strong>12 Okt 2026', false)->assertDontSee('<td><strong>05 Okt 2026', false);

        // Hanya masyarakat yang dapat membuka halaman ini.
        $this->actingAs($this->account(['role' => 'ADMIN']))->get(route('my-queues.history'))->assertForbidden();
        auth()->logout();
        $this->get(route('my-queues.history'))->assertRedirect(route('login'));
    }

    public function test_login_page_offers_demo_roles_that_fill_the_form(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Coba dengan akun demo')
            ->assertSeeInOrder(['Admin / Dinkes', 'Petugas', 'Masyarakat'])
            ->assertSee('data-demo-email="admin@puskesmas.test"', false)
            ->assertSee('data-demo-email="petugas_asemrowo@test"', false)
            ->assertSee('data-demo-email="masyarakat1@puskesmas.test"', false)
            // Kata sandi tidak ditulis sebagai teks yang terlihat; fitur tampilkan kata sandi sudah dihapus.
            ->assertDontSee('admin@puskesmas.test / password')
            ->assertDontSee('data-demo-toggle', false);
    }

    public function test_public_dashboard_shows_friendly_notice_when_warehouse_is_unavailable(): void
    {
        config(['database.connections.dw' => ['driver' => 'sqlite', 'database' => storage_path('framework/testing/tidak-ada/dw.sqlite'), 'prefix' => '']]);
        DB::purge('dw');

        $this->get(route('public.dashboard'))
            ->assertOk()
            ->assertSee('Dashboard belum tersedia')
            ->assertDontSee('php artisan');
        $this->getJson(route('public.dashboard.data'))->assertStatus(503);
    }

    private function useWarehouse(): void
    {
        config(['database.connections.dw' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('dw');
        $schema = Schema::connection('dw');

        $schema->create('dim_waktu', function (Blueprint $table) {
            $table->integer('waktu_key')->primary();
            $table->date('tanggal');
            $table->string('nama_hari')->nullable();
            $table->integer('bulan');
            $table->integer('tahun');
        });
        $schema->create('dim_puskesmas', function (Blueprint $table) {
            $table->increments('puskesmas_key');
            $table->unsignedInteger('puskesmas_id');
            $table->string('nama_puskesmas');
            $table->string('kecamatan');
        });
        $schema->create('dim_layanan', function (Blueprint $table) {
            $table->increments('layanan_key');
            $table->unsignedInteger('layanan_id');
            $table->string('nama_layanan');
        });
        $schema->create('dim_jadwal', function (Blueprint $table) {
            $table->increments('jadwal_key');
            $table->unsignedInteger('jadwal_id');
            $table->string('hari');
            $table->string('sesi');
            $table->text('nama_dokter')->nullable();
        });
        $schema->create('dim_jam', function (Blueprint $table) {
            $table->integer('jam_key')->primary();
            $table->string('label_jam');
            $table->string('bagian_hari');
        });
        $schema->create('fact_antrean', function (Blueprint $table) {
            $table->increments('antrean_key');
            foreach (['waktu_key', 'jam_key', 'puskesmas_key', 'layanan_key', 'jadwal_key', 'antrean_id', 'akun_id', 'jumlah_antrean', 'is_completed', 'is_cancelled', 'kapasitas_jadwal'] as $column) {
                $table->integer($column);
            }
            $table->string('status_antrean');
        });

        $dw = DB::connection('dw');
        $dw->table('dim_waktu')->insert([
            ['waktu_key' => 20261005, 'tanggal' => '2026-10-05', 'nama_hari' => 'Senin', 'bulan' => 10, 'tahun' => 2026],
            ['waktu_key' => 20261006, 'tanggal' => '2026-10-06', 'nama_hari' => 'Selasa', 'bulan' => 10, 'tahun' => 2026],
        ]);
        $dw->table('dim_puskesmas')->insert([
            ['puskesmas_id' => 1, 'nama_puskesmas' => 'Puskesmas Uji Satu', 'kecamatan' => 'Kecamatan A'],
            ['puskesmas_id' => 2, 'nama_puskesmas' => 'Puskesmas Uji Dua', 'kecamatan' => 'Kecamatan B'],
        ]);
        $dw->table('dim_layanan')->insert([['layanan_id' => 1, 'nama_layanan' => 'Poli Umum']]);
        $dw->table('dim_jadwal')->insert([
            ['jadwal_id' => 1, 'hari' => 'SENIN', 'sesi' => 'PAGI', 'nama_dokter' => 'dr. Uji'],
            ['jadwal_id' => 2, 'hari' => 'SENIN', 'sesi' => 'SORE', 'nama_dokter' => null],
        ]);

        $dw->table('dim_jam')->insert(array_map(
            fn ($h) => ['jam_key' => $h, 'label_jam' => sprintf('%02d.00–%02d.59', $h, $h), 'bagian_hari' => $h < 11 ? 'Pagi' : 'Siang'],
            range(0, 23)
        ));
        $fact = fn ($id, $waktu, $jam, $puskesmas, $jadwal, $akun, $status) => [
            'waktu_key' => $waktu, 'jam_key' => $jam, 'puskesmas_key' => $puskesmas, 'layanan_key' => 1, 'jadwal_key' => $jadwal,
            'antrean_id' => $id, 'akun_id' => $akun, 'status_antrean' => $status, 'jumlah_antrean' => 1,
            'is_completed' => (int) ($status === 'COMPLETED'), 'is_cancelled' => (int) ($status === 'CANCELLED'), 'kapasitas_jadwal' => 10,
        ];
        // Hanya status akhir (ETL tidak memuat antrean aktif).
        // 2026-10-05 = Senin (dua antrean jam 08, satu jam 13), 2026-10-06 = Selasa (satu antrean jam 09).
        $dw->table('fact_antrean')->insert([
            $fact(1, 20261005, 8, 1, 1, 101, 'COMPLETED'),
            $fact(2, 20261005, 8, 1, 1, 102, 'CANCELLED'),
            $fact(3, 20261006, 9, 1, 1, 101, 'COMPLETED'),
            $fact(4, 20261005, 13, 2, 2, 103, 'COMPLETED'),
        ]);

        // Tabel agregat dibangun dengan query yang sama seperti ETL.
        $schema->create('agg_antrean_harian', function (Blueprint $table) {
            foreach (['waktu_key', 'puskesmas_key', 'layanan_key', 'jadwal_key', 'jumlah_antrean', 'jumlah_selesai', 'jumlah_batal', 'kapasitas_jadwal'] as $column) {
                $table->integer($column);
            }
            $table->string('status_antrean');
        });
        $dw->statement(
            'INSERT INTO agg_antrean_harian
               (waktu_key, puskesmas_key, layanan_key, jadwal_key, status_antrean,
                jumlah_antrean, jumlah_selesai, jumlah_batal, kapasitas_jadwal)
             SELECT waktu_key, MAX(puskesmas_key), MAX(layanan_key), jadwal_key, status_antrean,
                    SUM(jumlah_antrean), SUM(is_completed), SUM(is_cancelled), MAX(kapasitas_jadwal)
             FROM fact_antrean
             GROUP BY waktu_key, jadwal_key, status_antrean'
        );

        // Fact turunan, diisi sesuai hasil ETL untuk data di atas.
        $schema->create('fact_utilisasi_jadwal_harian', function (Blueprint $table) {
            foreach (['waktu_key', 'jadwal_key', 'puskesmas_key', 'layanan_key', 'kapasitas', 'jumlah_daftar', 'jumlah_selesai', 'jumlah_batal', 'jumlah_terisi'] as $column) {
                $table->integer($column);
            }
            $table->decimal('persen_utilisasi', 6, 2);
        });
        $slot = fn ($waktu, $jadwal, $puskesmas, $daftar, $selesai, $batal) => [
            'waktu_key' => $waktu, 'jadwal_key' => $jadwal, 'puskesmas_key' => $puskesmas, 'layanan_key' => 1, 'kapasitas' => 10,
            'jumlah_daftar' => $daftar, 'jumlah_selesai' => $selesai, 'jumlah_batal' => $batal,
            'jumlah_terisi' => $daftar - $batal, 'persen_utilisasi' => ($daftar - $batal) * 10,
        ];
        $dw->table('fact_utilisasi_jadwal_harian')->insert([
            $slot(20261005, 1, 1, 2, 1, 1),
            $slot(20261006, 1, 1, 1, 1, 0),
            $slot(20261005, 2, 2, 1, 0, 0),
        ]);

        $dw->table('dim_layanan')->insert([['layanan_id' => 2, 'nama_layanan' => 'Poli Gigi']]);
        $schema->create('fact_cakupan_layanan', function (Blueprint $table) {
            foreach (['puskesmas_key', 'layanan_key', 'urutan_hari', 'is_tersedia', 'jumlah_dokter', 'total_kapasitas'] as $column) {
                $table->integer($column);
            }
            $table->string('hari');
        });
        // Tersedia: Poli Umum Senin di kedua puskesmas; Poli Gigi Senin & Kamis hanya di puskesmas 1.
        $open = [[1, 1, 1], [2, 1, 1], [1, 2, 1], [1, 2, 4]];
        $rows = [];
        foreach ([1, 2] as $puskesmas) {
            foreach ([1, 2] as $layanan) {
                foreach (['SENIN', 'SELASA', 'RABU', 'KAMIS', 'JUMAT', 'SABTU', 'MINGGU'] as $index => $hari) {
                    $isOpen = in_array([$puskesmas, $layanan, $index + 1], $open, true);
                    $rows[] = [
                        'puskesmas_key' => $puskesmas, 'layanan_key' => $layanan, 'hari' => $hari, 'urutan_hari' => $index + 1,
                        'is_tersedia' => (int) $isOpen, 'jumlah_dokter' => (int) $isOpen, 'total_kapasitas' => $isOpen ? 10 : 0,
                    ];
                }
            }
        }
        $dw->table('fact_cakupan_layanan')->insert($rows);

        $schema->create('fact_aktivitas_pasien_bulanan', function (Blueprint $table) {
            foreach (['pasien_key', 'bulan_key', 'tahun', 'bulan', 'puskesmas_utama_key', 'jumlah_kunjungan', 'jumlah_selesai', 'jumlah_batal', 'is_pasien_baru'] as $column) {
                $table->integer($column);
            }
        });
        // Pasien 1 & 2 cukup sering datang (≥ 5 kunjungan) untuk masuk daftar "pasien perlu perhatian".
        $dw->table('fact_aktivitas_pasien_bulanan')->insert([
            ['pasien_key' => 1, 'bulan_key' => 202610, 'tahun' => 2026, 'bulan' => 10, 'puskesmas_utama_key' => 1, 'jumlah_kunjungan' => 6, 'jumlah_selesai' => 4, 'jumlah_batal' => 2, 'is_pasien_baru' => 1],
            ['pasien_key' => 2, 'bulan_key' => 202610, 'tahun' => 2026, 'bulan' => 10, 'puskesmas_utama_key' => 1, 'jumlah_kunjungan' => 5, 'jumlah_selesai' => 4, 'jumlah_batal' => 1, 'is_pasien_baru' => 1],
            ['pasien_key' => 3, 'bulan_key' => 202610, 'tahun' => 2026, 'bulan' => 10, 'puskesmas_utama_key' => 2, 'jumlah_kunjungan' => 1, 'jumlah_selesai' => 0, 'jumlah_batal' => 0, 'is_pasien_baru' => 1],
        ]);
        $schema->create('dim_pasien', function (Blueprint $table) {
            $table->integer('pasien_key')->primary();
            $table->integer('akun_id');
            $table->string('nama_lengkap');
            $table->integer('puskesmas_utama_key')->nullable();
        });
        $dw->table('dim_pasien')->insert([
            ['pasien_key' => 1, 'akun_id' => 101, 'nama_lengkap' => 'Pasien Satu', 'puskesmas_utama_key' => 1],
            ['pasien_key' => 2, 'akun_id' => 102, 'nama_lengkap' => 'Pasien Dua', 'puskesmas_utama_key' => 1],
            ['pasien_key' => 3, 'akun_id' => 103, 'nama_lengkap' => 'Pasien Tiga', 'puskesmas_utama_key' => 2],
        ]);
    }

    private function account(array $attributes): User
    {
        return User::create(User::factory()->raw($attributes));
    }

    /** Petugas pada puskesmas aplikasi yang puskesmas_id-nya cocok dengan dim_puskesmas.puskesmas_id = 1. */
    private function officer(): User
    {
        $district = District::create(['nama_kecamatan' => 'Kecamatan A']);
        $puskesmas = Puskesmas::create(['kecamatan_id' => $district->kecamatan_id, 'nama_puskesmas' => 'Puskesmas Uji Satu', 'alamat' => 'Jl. Uji', 'status' => 'AKTIF']);
        $this->assertSame(1, (int) $puskesmas->puskesmas_id);

        return $this->account(['role' => 'PETUGAS', 'email' => 'petugas-dw@example.test', 'puskesmas_id' => $puskesmas->puskesmas_id]);
    }
}

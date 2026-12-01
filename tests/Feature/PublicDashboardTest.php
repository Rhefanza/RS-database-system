<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Puskesmas;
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
            ->assertSee('untuk melihat riwayat kunjungan')
            ->assertDontSee('Data warehouse');

        $this->getJson(route('public.dashboard.data'))
            ->assertOk()
            // 4 antrean pada 3 slot berkapasitas 10, 3 terisi → 10% (Sepi).
            ->assertJsonPath('kpi.total', 4)
            ->assertJsonPath('kpi.utilisasi', 10)
            ->assertJsonPath('kpi.keramaian', 'Sepi')
            ->assertJsonPath('kpi.hari_tersepi', 'Senin')
            ->assertJsonPath('window.akhir', '2026-10-06')
            ->assertJsonPath('days.0', ['hari' => 'Senin', 'buka' => true, 'utilisasi' => 10, 'keramaian' => 'Sepi', 'rata_antrean' => 2])
            ->assertJsonPath('days.1.buka', false)
            // Seluruh kota: sel = jumlah puskesmas yang buka.
            ->assertJsonPath('schedule.mode', 'kota')
            ->assertJsonPath('schedule.total_puskesmas', 2)
            ->assertJsonPath('schedule.slot_per_minggu', 4)
            ->assertJsonCount(3, 'schedule.cells')
            ->assertJsonPath('alternatives.0.nama', 'Puskesmas Uji Dua')
            ->assertJsonPath('alternatives.0.url', route('puskesmas.show', 2))
            ->assertJsonPath('personal', null);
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

    public function test_citizen_sees_only_their_own_history(): void
    {
        $this->useWarehouse();
        $citizen = $this->account(['role' => 'MASYARAKAT', 'email' => 'warga-riwayat@example.test']);
        $other = $this->account(['role' => 'MASYARAKAT', 'email' => 'warga-baru@example.test']);
        // Hubungkan pasien 1 di data warehouse dengan akun yang login.
        DB::connection('dw')->table('dim_pasien')->where('pasien_key', 1)->update(['akun_id' => $citizen->akun_id]);
        DB::connection('dw')->table('fact_antrean')->where('akun_id', 101)->update(['akun_id' => $citizen->akun_id]);

        $this->actingAs($citizen)->get(route('public.dashboard'))->assertOk()->assertSee('Lihat antrean aktif saya');
        $this->actingAs($citizen)->getJson(route('public.dashboard.data'))
            ->assertOk()
            ->assertJsonPath('personal.kunjungan', 6)
            ->assertJsonPath('personal.selesai', 4)
            ->assertJsonPath('personal.batal', 2)
            ->assertJsonPath('personal.bulanan', [['category' => 'Okt 2026', 'value' => 6]])
            ->assertJsonPath('personal.layanan', [['layanan' => 'Poli Umum', 'jumlah' => 2]])
            ->assertJsonPath('personal.puskesmas_utama', ['id' => 1, 'nama' => 'Puskesmas Uji Satu']);

        // Akun lain tanpa riwayat tidak mendapat data siapa pun; petugas dan admin tidak punya bagian pribadi.
        $this->actingAs($other)->getJson(route('public.dashboard.data'))->assertOk()->assertJsonPath('personal', null);
        $this->actingAs($this->account(['role' => 'ADMIN']))->getJson(route('public.dashboard.data'))->assertJsonPath('personal', null);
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
        $schema->create('fact_antrean', function (Blueprint $table) {
            $table->increments('antrean_key');
            foreach (['waktu_key', 'puskesmas_key', 'layanan_key', 'jadwal_key', 'antrean_id', 'akun_id', 'jumlah_antrean', 'is_completed', 'is_cancelled', 'kapasitas_jadwal'] as $column) {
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
            ['jadwal_id' => 2, 'hari' => 'SENIN', 'sesi' => 'SIANG', 'nama_dokter' => null],
        ]);

        $fact = fn ($id, $waktu, $puskesmas, $jadwal, $akun, $status) => [
            'waktu_key' => $waktu, 'puskesmas_key' => $puskesmas, 'layanan_key' => 1, 'jadwal_key' => $jadwal,
            'antrean_id' => $id, 'akun_id' => $akun, 'status_antrean' => $status, 'jumlah_antrean' => 1,
            'is_completed' => (int) ($status === 'COMPLETED'), 'is_cancelled' => (int) ($status === 'CANCELLED'), 'kapasitas_jadwal' => 10,
        ];
        $dw->table('fact_antrean')->insert([
            $fact(1, 20261005, 1, 1, 101, 'COMPLETED'),
            $fact(2, 20261005, 1, 1, 102, 'CANCELLED'),
            $fact(3, 20261006, 1, 1, 101, 'COMPLETED'),
            $fact(4, 20261005, 2, 2, 103, 'WAITING'),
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

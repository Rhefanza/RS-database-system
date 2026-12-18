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

class AnalyticsDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_officer_can_open_their_dashboards_only(): void
    {
        $this->useWarehouse();
        $admin = $this->account(['role' => 'ADMIN']);
        $officer = $this->officer();
        $citizen = $this->account(['role' => 'MASYARAKAT', 'email' => 'warga-dw@example.test']);

        $this->actingAs($admin)->get(route('admin.analytics.index'))->assertOk()->assertSee('Dashboard analitik')
            ->assertSee('aria-label="Jumlah antrean per wilayah"', false)
            ->assertSee('Jumlah pasien')->assertDontSee('Pasien unik')
            ->assertSee('Jam paling padat setiap hari')
            ->assertDontSee('Status antrean')->assertDontSee('Kapasitas vs utilisasi');
        $this->actingAs($admin)->get(route('officer.analytics.index'))->assertForbidden();
        $this->actingAs($officer)->get(route('officer.analytics.index'))->assertOk()->assertSee('Puskesmas Uji Satu')->assertDontSee('aria-label="Jumlah antrean per wilayah"', false);
        $this->actingAs($officer)->get(route('admin.analytics.data'))->assertForbidden();
        $this->actingAs($citizen)->get(route('admin.analytics.index'))->assertForbidden();
        $this->actingAs($citizen)->get(route('officer.analytics.data'))->assertForbidden();
    }

    public function test_admin_data_endpoint_returns_olap_views_and_does_not_sum_capacity_per_row(): void
    {
        $this->useWarehouse();
        $admin = $this->account(['role' => 'ADMIN']);

        $response = $this->actingAs($admin)->getJson(route('admin.analytics.data'))->assertOk();
        // 4 antrean, 1 batal. Utilisasi dari fact_utilisasi_jadwal_harian: 4 slot berkapasitas 10
        // (termasuk 1 slot tanpa pendaftar) → 3 terisi / 40 = 7,5%. Kapasitas tidak dijumlah per baris antrean.
        $response->assertJsonPath('kpi.total', 4)
            ->assertJsonPath('kpi.pasien', 3)
            ->assertJsonPath('kpi.persen_selesai', 75)
            ->assertJsonPath('kpi.persen_batal', 25)
            ->assertJsonPath('kpi.persen_utilisasi', 7.5)
            ->assertJsonPath('kpi.terisi', 3)
            ->assertJsonPath('kpi.kapasitas', 40)
            ->assertJsonPath('region.level', 'kecamatan')
            ->assertJsonPath('utilization.0', ['layanan' => 'Poli Umum', 'terisi' => 3, 'kapasitas' => 40, 'sisa' => 37, 'utilisasi' => 7.5])
            ->assertJsonPath('trend.granularity', 'hari')
            ->assertJsonCount(4, 'trend.data')
            // Tidak ada kelompok "Aktif": data warehouse hanya menyimpan status akhir.
            ->assertJsonPath('trend.data.*.group', ['Selesai', 'Dibatalkan', 'Selesai', 'Dibatalkan'])
            ->assertJsonMissingPath('statuses')
            ->assertJsonMissingPath('daySession')
            // Pola jam: Senin paling padat jam 08 (2 antrean), Selasa jam 09.
            ->assertJsonPath('hourly.days', ['Senin', 'Selasa'])
            ->assertJsonPath('hourly.hours', [8, 9, 13])
            ->assertJsonPath('hourly.peaks.0', ['day' => 'Senin', 'jam' => 8, 'label' => '08.00–08.59', 'rata' => 2])
            ->assertJsonPath('hourly.peaks.1.label', '09.00–09.59');

        // Drill-down ke satu kecamatan, lalu dice dengan bulan.
        $this->actingAs($admin)->getJson(route('admin.analytics.data', ['kecamatan' => 'Kecamatan A', 'tahun' => 2026, 'bulan' => 10]))
            ->assertOk()
            ->assertJsonPath('region.level', 'puskesmas')
            ->assertJsonPath('region.data.0.category', 'Puskesmas Uji Satu')
            ->assertJsonPath('kpi.total', 3);

        $this->actingAs($admin)->getJson(route('admin.analytics.data', ['bulan' => 11]))->assertOk()->assertJsonPath('kpi.total', 0);
        $this->actingAs($admin)->getJson(route('admin.analytics.data', ['bulan' => 13]))->assertUnprocessable();
    }

    public function test_officer_data_is_locked_to_assigned_puskesmas(): void
    {
        $this->useWarehouse();
        $officer = $this->officer();

        // Filter kecamatan lain diabaikan untuk petugas.
        $this->actingAs($officer)->getJson(route('officer.analytics.data', ['kecamatan' => 'Kecamatan B']))
            ->assertOk()
            ->assertJsonPath('kpi.total', 3)
            ->assertJsonPath('region', null)
            ->assertJsonPath('ranking.title', 'Utilisasi jadwal')
            ->assertJsonPath('ranking.highest.0.Layanan', 'Poli Umum');
    }

    public function test_dashboard_explains_how_to_run_etl_when_warehouse_is_unavailable(): void
    {
        config(['database.connections.dw' => ['driver' => 'sqlite', 'database' => storage_path('framework/testing/tidak-ada/dw.sqlite'), 'prefix' => '']]);
        DB::purge('dw');
        $admin = $this->account(['role' => 'ADMIN']);

        $this->actingAs($admin)->get(route('admin.analytics.index'))
            ->assertOk()
            ->assertSee('Data warehouse belum dapat dibaca')
            ->assertSee('php artisan dw:etl --full');
        $this->actingAs($admin)->getJson(route('admin.analytics.data'))->assertStatus(503);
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

        // Fact turunan F1: satu baris per slot jadwal × tanggal, termasuk slot tanpa pendaftar.
        $schema->create('fact_utilisasi_jadwal_harian', function (Blueprint $table) {
            foreach (['waktu_key', 'jadwal_key', 'puskesmas_key', 'layanan_key', 'kapasitas', 'jumlah_daftar', 'jumlah_selesai', 'jumlah_batal', 'jumlah_terisi'] as $column) {
                $table->integer($column);
            }
        });
        $slot = fn ($waktu, $jadwal, $puskesmas, $daftar, $batal) => [
            'waktu_key' => $waktu, 'jadwal_key' => $jadwal, 'puskesmas_key' => $puskesmas, 'layanan_key' => 1, 'kapasitas' => 10,
            'jumlah_daftar' => $daftar, 'jumlah_selesai' => $daftar - $batal, 'jumlah_batal' => $batal, 'jumlah_terisi' => $daftar - $batal,
        ];
        $dw->table('fact_utilisasi_jadwal_harian')->insert([
            $slot(20261005, 1, 1, 2, 1),
            $slot(20261006, 1, 1, 1, 0),
            $slot(20261005, 2, 2, 1, 0),
            $slot(20261006, 2, 2, 0, 0),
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
    }

    public function test_month_filter_only_offers_months_with_data(): void
    {
        $this->useWarehouse();
        $admin = $this->account(['role' => 'ADMIN']);

        $this->actingAs($admin)->get(route('admin.analytics.index'))->assertOk()
            ->assertSee('<option value="10" >Okt</option>', false)
            ->assertDontSee('>Jan</option>', false)
            ->assertDontSee('>Nov</option>', false);
    }

    public function test_weekly_trend_marks_incomplete_weeks_at_the_edges_of_the_data(): void
    {
        $this->useWarehouse();
        $dw = DB::connection('dw');
        // Data mulai Rabu 2026-07-01 dan berakhir Selasa 2026-10-06: minggu pertama dan terakhir tidak penuh.
        for ($date = \Carbon\Carbon::parse('2026-07-01'); $date->lt('2026-10-05'); $date->addDay()) {
            if ($date->isSunday()) {
                continue;
            }
            $key = (int) $date->format('Ymd');
            $dw->table('dim_waktu')->insert(['waktu_key' => $key, 'tanggal' => $date->toDateString(), 'bulan' => $date->month, 'tahun' => 2026]);
            $dw->table('agg_antrean_harian')->insert(['waktu_key' => $key, 'puskesmas_key' => 1, 'layanan_key' => 1, 'jadwal_key' => 1,
                'status_antrean' => 'COMPLETED', 'jumlah_antrean' => 1, 'jumlah_selesai' => 1, 'jumlah_batal' => 0, 'kapasitas_jadwal' => 10]);
        }

        $response = $this->actingAs($this->account(['role' => 'ADMIN']))->getJson(route('admin.analytics.data'))->assertOk()
            ->assertJsonPath('trend.granularity', 'minggu')
            ->assertJsonPath('trend.partial', ['Mg 29/06/26', 'Mg 05/10/26']);
        $times = collect($response->json('trend.data'))->pluck('time')->unique()->values();
        // Minggu tidak penuh hanya dilaporkan di "partial"; labelnya tidak lagi diberi tanda bintang.
        $this->assertSame('Mg 29/06/26', $times->first());
        $this->assertSame('Mg 05/10/26', $times->last());
        $this->assertContains('Mg 06/07/26', $times);
    }

    public function test_results_are_cached_until_etl_flushes_the_cache(): void
    {
        $this->useWarehouse();
        $admin = $this->account(['role' => 'ADMIN']);
        $this->actingAs($admin)->getJson(route('admin.analytics.data'))->assertJsonPath('kpi.total', 4);

        // Perubahan langsung di data warehouse belum terlihat karena hasil masih dari cache.
        DB::connection('dw')->table('agg_antrean_harian')->where('jadwal_key', 2)->update(['jumlah_antrean' => 5]);
        $this->actingAs($admin)->getJson(route('admin.analytics.data'))->assertJsonPath('kpi.total', 4);

        // Setelah ETL mengosongkan cache, angka baru terbaca.
        \App\Support\WarehouseAnalytics::flushCache();
        $this->actingAs($admin)->getJson(route('admin.analytics.data'))->assertJsonPath('kpi.total', 8);
    }

    public function test_service_list_shows_nik_and_changer_in_status_proportion(): void
    {
        $this->useWarehouse();
        $schema = Schema::connection('dw');
        $schema->table('fact_antrean', fn (Blueprint $table) => $table->integer('nomor_antrean')->nullable());
        $schema->table('fact_antrean', fn (Blueprint $table) => $table->integer('petugas_key')->nullable());
        $schema->create('dim_pasien', function (Blueprint $table) {
            $table->increments('pasien_key');
            $table->unsignedInteger('akun_id');
            $table->string('nik')->nullable();
            $table->string('nama_lengkap');
        });
        $schema->create('dim_petugas', function (Blueprint $table) {
            $table->increments('petugas_key');
            $table->unsignedInteger('akun_id');
            $table->string('nama_lengkap');
            $table->string('peran');
        });
        $dw = DB::connection('dw');
        $dw->table('dim_pasien')->insert([
            ['akun_id' => 101, 'nik' => '3578000000000101', 'nama_lengkap' => 'Pasien Satu'],
            ['akun_id' => 102, 'nik' => '3578000000000102', 'nama_lengkap' => 'Pasien Dua'],
            ['akun_id' => 103, 'nik' => '3578000000000103', 'nama_lengkap' => 'Pasien Tiga'],
        ]);
        $dw->table('dim_petugas')->insert(['akun_id' => 900, 'nama_lengkap' => 'Petugas Uji', 'peran' => 'PETUGAS']);
        $dw->table('fact_antrean')->update(['petugas_key' => 1]);

        // 4 antrean (25% batal). Batas 4 baris → 1 dibatalkan + 3 selesai, sama dengan proporsi datanya.
        $data = (new \App\Support\WarehouseAnalytics(['layanan' => 1]))->serviceSample(4);
        $this->assertSame(['total' => 4, 'selesai' => 3, 'batal' => 1, 'persen_batal' => 25.0], $data['jumlah']);
        $this->assertSame(['selesai' => 3, 'batal' => 1], $data['ditampilkan']);
        $this->assertCount(4, $data['baris']);
        $batal = collect($data['baris'])->firstWhere('status', 'Dibatalkan');
        $this->assertSame('3578000000000102', $batal['nik']);
        $this->assertSame('Petugas Uji', $batal['oleh']);
        $this->assertSame('Petugas', $batal['peran_oleh']);

        $admin = $this->account(['role' => 'ADMIN']);
        $this->actingAs($admin)->getJson(route('admin.analytics.service', ['layanan' => 1]))
            ->assertOk()->assertJsonPath('jumlah.total', 4)->assertJsonCount(4, 'baris');
        // Petugas hanya melihat antrean puskesmasnya sendiri (3 dari 4 antrean).
        $this->actingAs($this->officer())->getJson(route('officer.analytics.service', ['layanan' => 1]))
            ->assertOk()->assertJsonPath('jumlah.total', 3);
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

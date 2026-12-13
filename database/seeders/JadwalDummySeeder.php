<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Mengganti isi tabel jadwal dengan jadwal acuan tim (database/data/jadwal_dummy.json), supaya
 * `dummy:riwayat --pakai-jadwal` menghasilkan antrean yang identik di semua komputer.
 * Seluruh antrean ikut dihapus karena antrean merujuk ke jadwal.
 */
class JadwalDummySeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('data/jadwal_dummy.json');
        $rows = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $puskesmas = DB::table('puskesmas')->pluck('puskesmas_id')->flip();
        $layanan = DB::table('layanan')->pluck('layanan_id')->flip();
        foreach ($rows as $row) {
            if (! isset($puskesmas[$row['puskesmas_id']], $layanan[$row['layanan_id']])) {
                throw new RuntimeException("Jadwal {$row['jadwal_id']} merujuk puskesmas/layanan yang tidak ada. Jalankan php artisan migrate:fresh --seed terlebih dahulu.");
            }
        }

        DB::transaction(function () use ($rows) {
            DB::table('antrean')->delete();
            DB::table('jadwal')->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('jadwal')->insert(array_map(fn ($row) => $row + ['updated_at' => $row['created_at']], $chunk));
            }
        });

        $this->command?->info(count($rows).' jadwal acuan dimuat dari database/data/jadwal_dummy.json.');
    }
}

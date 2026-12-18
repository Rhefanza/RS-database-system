<?php

use App\Models\Queue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mencatat akun yang terakhir mengubah status antrean (petugas/admin yang memanggil, melayani,
 * menyelesaikan, atau membatalkan). Antrean berstatus akhir yang sudah ada diisi petugas puskesmasnya,
 * karena di aplikasi hanya petugas (atau admin) yang dapat menyelesaikan dan membatalkan antrean.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('antrean', function (Blueprint $table) {
            $table->unsignedInteger('diubah_oleh')->nullable()->after('status_antrean');
            $table->foreign('diubah_oleh')->references('akun_id')->on('akun')->nullOnDelete();
        });

        Queue::fillMissingChangerWithOfficer();
    }

    public function down(): void
    {
        Schema::table('antrean', function (Blueprint $table) {
            $table->dropForeign(['diubah_oleh']);
            $table->dropColumn('diubah_oleh');
        });
    }
};

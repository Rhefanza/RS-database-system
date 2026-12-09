<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satu layanan boleh punya lebih dari satu sesi pada hari yang sama (misalnya pagi 07.30–14.30 dan
 * sore 14.30–17.30, sesuai jam pelayanan puskesmas Surabaya). Kunci unik ditambah jam_buka;
 * larangan jam yang tumpang tindih dicek di aplikasi (Officer\ScheduleController), karena kunci unik
 * tidak dapat membandingkan rentang jam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jadwal', function (Blueprint $table) {
            // Kunci baru dibuat dulu: indeks yang diawali puskesmas_id tetap ada untuk foreign key.
            $table->unique(['puskesmas_id', 'layanan_id', 'hari', 'jam_buka'], 'jadwal_layanan_hari_jam_unique');
            $table->dropUnique(['puskesmas_id', 'layanan_id', 'hari']);
        });
    }

    public function down(): void
    {
        Schema::table('jadwal', function (Blueprint $table) {
            // Gagal bila sudah ada dua sesi pada hari yang sama; hapus sesi tambahan terlebih dahulu.
            $table->unique(['puskesmas_id', 'layanan_id', 'hari']);
            $table->dropUnique('jadwal_layanan_hari_jam_unique');
        });
    }
};

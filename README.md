# PuskesmasKu

Prototipe Laravel 12 untuk simulasi informasi dan pengambilan antrean puskesmas di Kota Surabaya. Seluruh fasilitas, akun, dokter, jadwal, dan transaksi antrean merupakan data dummy.

## Fitur publik dan masyarakat

- Beranda memuat pencarian langsung dan peta Surabaya berbasis Leaflet serta OpenStreetMap.
- Peta menampilkan 31 titik puskesmas dummy, satu pada setiap kecamatan, beserta antrean aktif dan jarak dari lokasi pengguna.
- Halaman rekomendasi mengambil 10 faskes terdekat lalu menampilkan lima dengan antrean aktif lebih sedikit.
- Detail rekomendasi memuat kecamatan, alamat, layanan, dokter dummy, jadwal, jarak, dan antrean aktif.
- Masyarakat tetap dapat mengaktifkan akun, mengambil nomor antrean, melihat antrean sendiri, dan membatalkannya.
- Sistem menolak pengambilan dua antrean aktif dengan jam yang bertabrakan serta mencegah kapasitas terlewati saat beberapa permintaan masuk bersamaan.

## Role

- `MASYARAKAT`: mengambil dan mengelola antrean milik sendiri.
- `PETUGAS`: ditetapkan admin pada tepat satu puskesmas dan hanya dapat mengelola jadwal serta antrean puskesmas tersebut. Petugas juga mendaftarkan dan mengelola data masyarakat (NIK) pada menu Data masyarakat.
- `ADMIN`: mengelola kecamatan, akun petugas, puskesmas, dan layanan. Petugas mengelola jadwal beserta keterangan dokter dan antrean puskesmasnya.

## Struktur database

Enam tabel bisnis digunakan: `kecamatan`, `akun`, `puskesmas`, `layanan`, `jadwal`, dan `antrean`. Data masyarakat berada di `akun`; layanan puskesmas dan keterangan dokter berada di `jadwal`. Detail relasi tersedia di `DATABASE.md`.

Tabel `migrations`, `sessions`, `cache`, dan `cache_locks` adalah tabel teknis Laravel dan tidak dihitung sebagai tabel bisnis.

## Menjalankan aplikasi

Aktifkan MySQL pada Laragon, buka terminal di folder proyek, lalu untuk database yang sudah berisi data jalankan:

```bash
php artisan optimize:clear
php artisan migrate
php artisan serve
```

`migrate` hanya menjalankan migrasi yang belum diterapkan. Bila migrasi penyederhanaan sudah berstatus `Ran`, hasilnya `Nothing to migrate` dan database tidak dibuat ulang. Hentikan simulator dengan Ctrl+C sebelum menjalankan migrasi yang mengubah struktur tabel. Cadangkan database melalui Export SQL HeidiSQL sebelum memigrasikan database lama.

Untuk instalasi baru saja: jalankan `composer install`, salin `.env.example` menjadi `.env`, isi koneksi database, lalu jalankan `php artisan key:generate`, `php artisan migrate`, dan `php artisan db:seed`. Seeder mengisi data simulasi dan dapat memperbarui akun/jadwal contoh; tidak perlu dijalankan lagi pada database yang sudah digunakan.

Pada terminal kedua, simulator opsional dapat dijalankan dengan:

```bash
php artisan queue:simulate --min=2 --max=9
```

Jangan gunakan `php artisan migrate:fresh --seed` untuk pembaruan database yang sudah berisi data: perintah tersebut menghapus seluruh tabel sebelum membuatnya ulang. Migrasi penggabungan tidak mendukung `migrate:rollback`; pemulihan struktur lama memakai cadangan SQL dan kode versi sebelumnya.

Buka `http://127.0.0.1:8000`.

## Akun demo

| Role | Email | Password |
|---|---|---|
| Admin | `admin@puskesmas.test` | `password` |
| Petugas Asemrowo | `petugas_asemrowo@test` | `password` |
| Masyarakat | `masyarakat1@puskesmas.test` | `password` |

NIK dummy yang belum diaktivasi: `3578010101900004`.

Pada instalasi baru, seeder membuat 31 kecamatan, 31 puskesmas, 112 akun (80 masyarakat, 31 petugas, 1 admin), 6 layanan, 93 jadwal hari ini dengan keterangan dokter, dan antrean dummy yang tersebar pada seluruh puskesmas.

## Peta

Semua gambar lokal berada di `public/images`, dibagi ke folder `logo`, `beranda`, `langkah`, `rekomendasi`, `layanan`, dan `arsip`. Panduan penggunaan tersedia di `public/images/README.md`. CSS dan JavaScript tetap berada di `public/assets`.

Antarmuka memakai Leaflet 1.9.4 dan tile standar OpenStreetMap. Atribusi OpenStreetMap selalu ditampilkan pada peta. Jarak dihitung dengan rumus Haversine di perangkat pengguna dan lokasi pengguna tidak disimpan ke database.

## Simulator antrean

```bash
php artisan queue:simulate --min=2 --max=9
```

Endpoint `GET /api/antrean-live` diperiksa halaman setiap lima detik. Hanya status `WAITING`, `CALLED`, dan `SERVING` yang ditampilkan dan dihitung sebagai antrean aktif. Data `COMPLETED` dan `CANCELLED` tetap tersimpan sebagai riwayat, tetapi tidak memakai kapasitas. Simulator memproses data dummy dan membatasi antrean dummy hari berjalan hingga 300 record agar data demonstrasi tidak tumbuh tanpa batas.

## Data warehouse dan dashboard analitik

Dashboard analitik membaca data warehouse `puskesmasku_dw`, bukan database aplikasi. Data warehouse memakai star schema: `fact_antrean` dengan dimensi `dim_waktu`, `dim_puskesmas` (termasuk kecamatan), `dim_layanan`, `dim_jadwal`, dan `dim_pasien`, ditambah tiga fact turunan: `fact_utilisasi_jadwal_harian`, `fact_aktivitas_pasien_bulanan`, dan `fact_cakupan_layanan`. Penjelasan lengkapnya ada di [FACT_DAN_DASHBOARD.md](FACT_DAN_DASHBOARD.md).

- **Admin** (`/admin/analitik`): seluruh kecamatan, dengan drill-down kecamatan → puskesmas (klik batang kecamatan).
- **Petugas** (`/pengelola/analitik`): otomatis dikunci ke puskesmas tempat petugas bertugas.
- **Masyarakat dan umum** (`/dashboard`, bisa dibuka tanpa login): keramaian per hari beserta jam paling padat, jadwal layanan per hari, dan peringkat puskesmas dengan tingkat keramaian terendah, berdasarkan antrean 4 minggu terakhir.
- **Riwayat kunjungan** (`/riwayat-kunjungan`): tab khusus untuk masyarakat yang login, berisi riwayat antrean akunnya sendiri.

Isi dashboard admin dan petugas: KPI (total antrean, jumlah pasien, % selesai, % batal, kuota terisi), tren per status, antrean per kecamatan, antrean per layanan, kuota terisi per layanan, heatmap jam paling padat per hari (`dim_jam`), serta tabel kuota terisi tertinggi dan terendah. Filter tahun, bulan, kecamatan, dan layanan dikirim ke endpoint JSON (`/admin/analitik/data`, `/pengelola/analitik/data`) sehingga grafik diperbarui tanpa memuat ulang halaman. Query OLAP berada di `app/Support/WarehouseAnalytics.php`.

Kuota terisi dihitung dari `fact_utilisasi_jadwal_harian`: antrean terpakai ÷ kapasitas semua slot jadwal aktif × tanggal, termasuk slot tanpa pendaftar. Data warehouse hanya menyimpan status akhir antrean (selesai atau dibatalkan), sehingga dashboard tidak menampilkan antrean aktif maupun waktu tunggu.

Agar dashboard tetap cepat, ETL juga membangun tabel agregat `agg_antrean_harian` (fakta yang sudah dijumlahkan per tanggal × jadwal × status). Hasil dashboard di-cache per kombinasi filter dan otomatis dikosongkan setiap kali `dw:etl` selesai.

Data warehouse harus berada di server MySQL yang sama dengan database aplikasi. Nama database diatur lewat `DW_DATABASE` di `.env` (bawaan `puskesmasku_dw`). Isi atau perbarui data warehouse dengan:

```bash
php artisan dw:etl --full
```

Untuk mengisi riwayat dummy beberapa bulan ke belakang, jalankan generator lalu ETL penuh. Polanya dibuat menyerupai kunjungan puskesmas: jumlah antrean stabil dari minggu ke minggu, Senin paling padat dan Sabtu paling sepi, kunjungan Poli Umum dan laboratorium naik perlahan menjelang musim hujan (November–Desember), puskesmas tutup pada libur nasional (17 dan 25 Agustus 2026) dengan hari buka sesudahnya lebih padat, dan antrean tidak pernah melebihi kapasitas jadwal. Generator **menghapus seluruh isi tabel `antrean`**, dan tanpa `--pakai-jadwal` juga menghapus lalu membuat ulang tabel `jadwal`, jadi jangan jalankan di database produksi:

```bash
php artisan dummy:riwayat --bulan=6 --seed=2026
php artisan dw:etl --full
```

Tanpa `--sampai`, riwayat berakhir kemarin, sehingga hasilnya berbeda bila perintah dijalankan pada hari yang berbeda. Isi `--sampai` agar data identik di semua komputer. Mode `--full` juga membuang fakta dan dimensi yang sumbernya sudah dihapus, sehingga ETL ulang setelah generator tidak menghitung data lama dua kali.

Perintah tersebut membuat database dan tabel bila belum ada, lalu memuat seluruh antrean. Tanpa `--full`, ETL hanya memuat antrean baru dan antrean yang berubah dalam dua hari terakhir. Scheduler menjalankan `dw:etl` sekali sehari pukul 00:05 WIB (aktif bila `php artisan schedule:work` berjalan). Pada jam tersebut seluruh antrean hari sebelumnya masih ada, karena aplikasi baru membersihkan antrean aktif 24 jam setelah jam tutup jadwal. Dashboard karena itu menampilkan data sampai hari kemarin; jalankan `php artisan dw:etl` secara manual bila perlu data terbaru, misalnya sebelum demo. Riwayat di data warehouse tetap tersimpan walaupun antrean sumbernya sudah terhapus.

Dengan `--pakai-jadwal`, jadwal yang sudah ada di database dipakai apa adanya: antrean hanya dibuat pada hari, jam, dan kapasitas jadwal aktif, dan jadwal yang dibuat di tengah rentang baru mendapat antrean sejak tanggal pembuatannya.

### Menyamakan data antaranggota tim

Database tidak ikut tersimpan di GitHub, jadi setiap anggota membangun datanya sendiri. Jadwal acuan tim (1.004 jadwal) disimpan di `database/data/jadwal_dummy.json` dan dimuat oleh `JadwalDummySeeder`. Angka di laporan hanya sama bila semua orang menjalankan langkah yang persis sama, dengan tanggal akhir yang tetap:

```bash
php artisan migrate:fresh --seed
php artisan db:seed --class=JadwalDummySeeder
php artisan dummy:riwayat --bulan=6 --seed=2026 --sampai=2026-12-12 --pakai-jadwal --force
php artisan dw:etl --full
```

`migrate:fresh` **menghapus seluruh isi database aplikasi**, termasuk data uji manual. Sebelum angka untuk laporan diambil, jangan jalankan `queue:simulate`, `schedule:work`, atau uji manual: ketiganya menambah, mengubah, atau menghapus antrean sehingga angka bergeser lagi.

Cocokkan hasilnya dengan angka acuan berikut:

```sql
SELECT COUNT(*) total, SUM(is_completed) selesai, SUM(is_cancelled) batal
FROM puskesmasku_dw.fact_antrean;                       -- 376380 | 342752 | 33628

SELECT MIN(tanggal), MAX(tanggal), COUNT(*)
FROM puskesmasku_dw.dim_waktu;                          -- 2026-07-01 | 2026-12-12 | 140

SELECT ROUND(100 * SUM(jumlah_terisi) / SUM(kapasitas), 1)
FROM puskesmasku_dw.fact_utilisasi_jadwal_harian;       -- 53.3
```

Hasil ETL penuh yang diharapkan: `dim_jadwal` 1004, `dim_pasien` 62434, `agg_antrean_harian` 34967, `fact_utilisasi_jadwal_harian` 21390, `fact_aktivitas_pasien_bulanan` 205496, `fact_cakupan_layanan` 1302. Bila angkanya berbeda, ulangi keempat perintah di atas. Bila jadwal acuan sengaja diubah, ekspor ulang tabel `jadwal` ke file JSON tersebut lalu perbarui angka acuan ini. Kalau tanggal akhir disepakati berubah, perbarui `--sampai` dan angka acuan ini bersama-sama.

Grafik memakai GPT-Vis 1.3.2 (`@antv/gpt-vis`, lisensi MIT) yang disimpan lokal di `public/assets/vendor` sehingga dashboard tidak bergantung pada CDN.

## Batas pengembangan saat ini

Versi ini belum mencakup estimasi waktu tunggu, loket, sesi antrean, riwayat snapshot, data medis, atau integrasi Mobile JKN. Nomor antrean hanya berlaku dalam lingkungan simulasi.

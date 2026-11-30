# Tabel Fact Tambahan dan Dashboard Analitik

Dokumen ini menjelaskan tiga tabel fact tambahan di data warehouse `puskesmasku_dw`, fungsinya masing-masing, dan chart yang dibangun dari tabel tersebut di dashboard analitik.

## Ringkasan

| Kode | Tabel | Grain (1 baris =) | Jenis fact | Pertanyaan yang dijawab |
|---|---|---|---|---|
| **F1** | `fact_utilisasi_jadwal_harian` | 1 jadwal × 1 tanggal | Periodic snapshot | Seberapa penuh jadwal dan layanan terisi? Hari apa yang padat atau sepi? |
| **F2** | `fact_aktivitas_pasien_bulanan` | 1 pasien × 1 bulan | Periodic snapshot | Berapa pasien yang aktif, berapa yang baru, dan seberapa sering mereka datang? |
| **F3** | `fact_cakupan_layanan` | 1 puskesmas × 1 layanan × 1 hari | Coverage (factless) | Layanan apa yang belum tersedia di wilayah mana, dan pada hari apa? |

Ketiga fact ini **melengkapi** `fact_antrean` (1 baris = 1 antrean) dan `agg_antrean_harian` yang sudah ada sebelumnya. Mereka tidak menggantikan keduanya.

```
                    dim_waktu
                        │
dim_jadwal ── F1 fact_utilisasi_jadwal_harian ── dim_puskesmas ── F3 fact_cakupan_layanan ── dim_layanan
                        │                              │
                   dim_layanan                         │
                                                  dim_pasien ── F2 fact_aktivitas_pasien_bulanan
```

---

## Dimensi baru: `dim_pasien`

Dipakai oleh F2. Isinya hanya akun dengan role `MASYARAKAT` dari `rujuk_uts.akun`, dengan perubahan ditimpa (SCD tipe 1).

| Kolom | Keterangan |
|---|---|
| `pasien_key` | Surrogate key |
| `akun_id` | ID akun asal (unik) |
| `nama_lengkap`, `status_akun`, `tanggal_registrasi` | Atribut pasien |
| `puskesmas_utama_key`, `kecamatan_utama` | Puskesmas yang **paling sering dikunjungi** pasien beserta kecamatannya |

**Catatan:**
- Akun masyarakat tidak menyimpan puskesmas atau kecamatan domisili, dan alamatnya berupa teks bebas. Karena itu "wilayah" pasien ditentukan dari puskesmas yang paling sering ia kunjungi.
- **NIK, email, nomor telepon, dan alamat sengaja tidak dibawa ke DW** karena termasuk data pribadi.

---

## F1. `fact_utilisasi_jadwal_harian`

### Grain dan sumber
- **1 baris = 1 jadwal pada 1 tanggal.** Tanggal diambil dari `dim_waktu` yang harinya cocok dengan hari jadwal.
- **Hari tanpa pendaftar tetap dicatat** dengan nilai 0. Tabel `fact_antrean` tidak bisa menunjukkan hal ini, karena hanya punya baris kalau ada antrean.
- Sumber: `fact_antrean` (jumlah antrean) dan `dim_jadwal` (kapasitas).

### Kolom
| Kolom | Arti |
|---|---|
| `waktu_key`, `jadwal_key`, `puskesmas_key`, `layanan_key` | Foreign key ke dimensi |
| `kapasitas` | Kapasitas jadwal |
| `jumlah_daftar` | Semua antrean (selesai + dibatalkan) |
| `jumlah_selesai`, `jumlah_batal` | Antrean per status akhir |
| `jumlah_terisi` | `jumlah_daftar − jumlah_batal` (slot yang benar-benar terpakai) |
| `sisa_kuota` | `MAX(kapasitas − terisi, 0)` |
| `kelebihan_permintaan` | `MAX(terisi − kapasitas, 0)` |
| `persen_utilisasi` | `terisi ÷ kapasitas × 100` |
| `is_penuh` | 1 kalau `terisi ≥ kapasitas` |

### Fungsi
- Mengukur **utilisasi kapasitas** per jadwal, layanan, hari, puskesmas, dan kecamatan.
- Menemukan jadwal atau hari yang **selalu padat** (perlu tambah kapasitas) atau **selalu sepi** (kapasitas berlebih).
- **Memperbaiki penghitungan kapasitas ganda** di `agg_antrean_harian`. Tabel itu memakai status sebagai bagian primary key, sehingga kapasitas yang sama muncul di beberapa baris dan ikut terjumlah lebih dari sekali kalau di-SUM. Di F1, kapasitas hanya muncul satu kali per baris sehingga aman dijumlahkan.

### Keterbatasan
Kapasitas yang dipakai adalah kapasitas jadwal saat ETL dijalankan, karena riwayat perubahan kapasitas tidak tersimpan di database aplikasi.

---

## F2. `fact_aktivitas_pasien_bulanan`

### Grain dan sumber
- **1 baris = 1 pasien pada 1 bulan**, hanya untuk bulan saat pasien punya antrean.
- `bulan_key` berformat `YYYYMM` (misalnya `202610`).
- Sumber: `fact_antrean`, `dim_waktu`, `dim_pasien`, dan `dim_puskesmas`.

### Kolom
| Kolom | Arti |
|---|---|
| `pasien_key`, `bulan_key`, `tahun`, `bulan` | Kunci |
| `puskesmas_utama_key` | Disalin dari `dim_pasien` supaya filter wilayah lebih cepat |
| `jumlah_kunjungan`, `jumlah_selesai`, `jumlah_batal` | Aktivitas pasien di bulan itu |
| `rasio_batal` | `batal ÷ kunjungan × 100` |
| `jumlah_puskesmas_berbeda`, `jumlah_layanan_berbeda` | Variasi tempat dan layanan yang dipakai |
| `kunjungan_luar_wilayah` | Kunjungan ke puskesmas di kecamatan selain kecamatan puskesmas utama |
| `is_pasien_baru` | 1 kalau bulan ini adalah bulan pertama pasien memakai layanan |

### Fungsi
- Menghitung **pasien aktif** dan **pasien baru** per bulan, sebagai gambaran adopsi aplikasi.
- Mengukur **frekuensi kunjungan** dan **rasio pembatalan** per pasien, misalnya untuk follow-up pasien yang sering membatalkan.
- Melihat **arus pasien lintas wilayah**, sesuai konsep "Rujuk".

### Keterbatasan
Fact ini dihitung per pasien, tidak per layanan, sehingga **filter layanan tidak berlaku**. Filter kecamatan memakai kecamatan puskesmas utama pasien.

---

## F3. `fact_cakupan_layanan`

### Grain dan sumber
- **1 baris = 1 puskesmas × 1 layanan × 1 hari** (Senin sampai Minggu).
- **Semua kombinasi dimuat**, termasuk yang tidak punya jadwal (`is_tersedia = 0`). Dengan begitu, kekosongan layanan bisa langsung di-query.
- Sumber: jadwal berstatus `AKTIF` di `rujuk_uts.jadwal`. Isinya adalah kondisi saat ETL dijalankan (`tanggal_snapshot`), bukan riwayat.

### Kolom
| Kolom | Arti |
|---|---|
| `puskesmas_key`, `layanan_key`, `hari`, `urutan_hari` | Kunci (`urutan_hari`: 1 = Senin, …, 7 = Minggu) |
| `is_tersedia` | 1 kalau ada jadwal aktif |
| `jumlah_jadwal`, `jumlah_dokter` | Jumlah jadwal dan dokter berbeda |
| `total_kapasitas` | Jumlah kapasitas semua jadwal di hari itu |
| `jam_buka_awal`, `jam_tutup_akhir` | Rentang jam layanan |
| `tanggal_snapshot` | Tanggal ETL dijalankan |

### Fungsi
- **Analisis gap layanan**: puskesmas atau kecamatan mana yang belum punya layanan tertentu, dan pada hari apa.
- Mengukur **cakupan layanan kota**, yaitu persentase pasangan puskesmas × layanan yang punya minimal satu jadwal aktif.
- Kalau digabung dengan F1, bisa dipakai untuk membandingkan ketersediaan layanan (supply) dengan permintaannya (demand).

### Keterbatasan
F3 adalah snapshot kondisi saat ini, jadi **filter tahun dan bulan tidak berlaku**.

---

## Proses ETL

Ketiga fact dan `dim_pasien` dibangun oleh command yang sama dengan ETL utama:

```bash
php artisan dw:etl --full   # muat ulang semua
php artisan dw:etl          # inkremental (dijadwalkan setiap hari pukul 00:05)
```

Urutan di dalam satu transaksi (`app/Console/Commands/DataWarehouseEtl.php`):

1. Dimensi `dim_puskesmas`, `dim_layanan`, `dim_jadwal`, dan `dim_waktu` di-upsert.
2. `fact_antrean` dimuat, lalu `agg_antrean_harian` dibangun ulang.
3. `dim_pasien` di-upsert, supaya `pasien_key` tetap sama dari satu ETL ke ETL berikutnya.
4. **F1, F2, dan F3 dihapus lalu dibangun ulang penuh** dari `fact_antrean` dan jadwal. Dengan cara ini, perubahan status antrean lama tetap ikut terhitung, dan ETL aman dijalankan berulang kali.

---

## Dashboard admin (`/admin/analitik`)

Dashboard admin berupa **satu halaman** yang dibagi menjadi 6 bagian berjudul, dengan navigasi cepat di bagian atas. Satu baris filter (tahun, bulan, kecamatan, layanan) berlaku untuk semua bagian, kecuali bagian yang diberi catatan.

| # | Bagian | Komponen | Bentuk | Sumber | Gunanya |
|---|---|---|---|---|---|
| 1 | **Ringkasan** | Total antrean, % selesai, % dibatalkan, utilisasi kapasitas, cakupan layanan | 5 stat tile | `agg_antrean_harian`, **F1**, **F3** | Kondisi kota dalam sekali lihat |
| 2 | **Tren antrean** | Antrean selesai dan dibatalkan per hari, minggu, atau bulan (menyesuaikan panjang rentang) | Line chart, 2 seri | `agg_antrean_harian` | Melihat lonjakan dan penurunan |
| 3 | **Per wilayah** | Antrean per kecamatan, bisa di-drill ke puskesmas | Bar horizontal + tombol drill-down | `agg_antrean_harian` | Wilayah dengan beban terbesar |
| 4 | **Kapasitas & hari sibuk** | Utilisasi per hari × layanan | Heatmap (tabel berwarna) | **F1** | Pola hari padat atau sepi per layanan |
| | | Utilisasi per layanan, dengan label *Sepi* (< 30%) atau *Padat* (> 85%) | Meter list | **F1** | Layanan mana yang kapasitasnya perlu diubah |
| 5 | **Cakupan layanan** | Jumlah hari buka per minggu, per kecamatan × layanan (per puskesmas kalau satu kecamatan dipilih) | Heatmap (tabel berwarna) | **F3** | Wilayah yang kekurangan layanan |
| | | Daftar puskesmas × layanan yang belum punya jadwal aktif | Tabel | **F3** | Daftar tindak lanjut |
| 6 | **Pasien** | Pasien aktif, pasien baru, kunjungan per pasien | 3 stat tile | **F2** | Adopsi aplikasi |
| | | Pasien aktif dan pasien baru per bulan | Line chart, 2 seri | **F2** | Pertumbuhan pengguna |

### Aturan visual yang dipakai
- **Warna seri** (selesai/dibatalkan, pasien aktif/baru): `#009690` dan `#d4661a`. Keduanya sudah lolos validasi palet, termasuk untuk pembaca buta warna. Teal bawaan aplikasi (`#238689`) tidak dipakai untuk seri karena terlalu pucat dan gagal cek chroma.
- **Heatmap** memakai satu warna dari terang ke gelap dalam 5 tingkat (`#78c3bb` → `#084c4e`) dengan **batas tetap**: utilisasi per 20%, dan cakupan 1 sampai ≥ 5 hari. Dengan batas tetap, arti sebuah warna tidak berubah saat filter diganti. Sel tanpa jadwal ditampilkan abu-abu dengan tanda "–".
- **Status** Sepi/Padat ditampilkan dengan ikon dan teks, tidak hanya warna.
- **Tidak ada chart dua sumbu Y.** Setiap heatmap dan meter list berbentuk tabel atau daftar HTML, sehingga angkanya tetap terbaca tanpa perlu tooltip.

### Yang dihapus dari dashboard lama
| Komponen lama | Alasan | Penggantinya |
|---|---|---|
| "Kapasitas vs utilisasi" (batang + garis, dua sumbu Y) | Dua skala yang disejajarkan sembarang bisa terlihat seperti ada korelasi | Meter list utilisasi per layanan |
| Liquid gauge "Selesai dilayani" | Sifatnya dekoratif | Stat tile % selesai |
| Donut "Status antrean" | Datanya hanya berisi 2 status | Stat tile % dibatalkan |
| "Hari dan sesi terpadat" | Semua jadwal bersesi pagi, jadi pengelompokan per sesi tidak menambah informasi | Heatmap hari × layanan |
| Dua tabel ranking (tertinggi dan terendah) | Isinya duplikat, dan utilisasi antarpuskesmas hampir sama | Heatmap dan meter list |

### Definisi utilisasi
**Utilisasi = antrean yang tidak dibatalkan ÷ kapasitas semua slot jadwal × tanggal (dari F1), termasuk slot tanpa pendaftar.** Definisi sebelumnya hanya menghitung slot yang punya antrean, sehingga angkanya lebih tinggi dari kenyataan. Definisi ini dipakai di dashboard admin maupun petugas.

---

## Dashboard petugas (`/pengelola/analitik`)

Dashboard petugas juga berupa **satu halaman** dengan 5 bagian berjudul. Semua data **otomatis dibatasi ke puskesmas tempat petugas bertugas**, dan filternya hanya tahun, bulan, dan layanan (tanpa kecamatan).

| # | Bagian | Komponen | Bentuk | Sumber | Gunanya |
|---|---|---|---|---|---|
| 1 | **Ringkasan** | Total antrean (+ % selesai), utilisasi kapasitas, % dibatalkan, slot layanan per minggu (+ total kapasitas mingguan) | 4 stat tile | `agg_antrean_harian`, **F1**, **F3** | Kondisi puskesmas dalam sekali lihat |
| 2 | **Tren antrean** | Antrean selesai dan dibatalkan per hari, minggu, atau bulan | Line chart, 2 seri | `agg_antrean_harian` | Pola harian puskesmas |
| 3 | **Jadwal & utilisasi** | Satu baris per jadwal: hari, layanan, dokter, kapasitas, rata-rata terisi per hari buka, % batal, dan **meter utilisasi** dengan label *Sepi*/*Padat*. Bisa diurutkan dengan klik judul kolom | Tabel + meter per baris | **F1** | Dasar menaikkan atau menurunkan kapasitas jadwal |
| 4 | **Cakupan layanan per hari** | Grid layanan × hari (Senin–Minggu). Sel berisi total kapasitas hari itu; sel “–” berarti belum buka. Di bawahnya tercantum layanan yang belum punya jadwal sama sekali | Heatmap (tabel berwarna, bin per 25 slot) | **F3** | Hari yang belum punya layanan tertentu |
| 5 | **Pasien perlu perhatian** | 10 pasien dengan rasio pembatalan tertinggi, dari pasien yang puskesmas utamanya puskesmas ini (minimal 5 kunjungan) | Tabel | **F2** + `dim_pasien` | Daftar follow-up pasien yang sering membatalkan |

Komponen lama yang diganti: liquid gauge, chart dua sumbu "Kapasitas vs utilisasi", donut status, chart hari × sesi, chart antrean per layanan, dan dua tabel ranking. Kedua tabel ranking digabung menjadi satu tabel jadwal yang bisa diurutkan.

## Struktur kode dashboard

| File | Isi |
|---|---|
| `app/Support/WarehouseAnalytics.php` | Query OLAP admin dan petugas. `payload()` mengembalikan data sesuai role |
| `app/Support/PublicDashboard.php` | Query dashboard publik (4 minggu terakhir) dan `personal()` untuk riwayat masyarakat |
| `app/Http/Controllers/AnalyticsDashboardController.php` | Memilih view `analytics.admin` atau `analytics.officer`, dan endpoint JSON `/…/analitik/data` |
| `app/Http/Controllers/PublicDashboardController.php` | Halaman `/dashboard` dan endpoint JSON `/dashboard/data` (tanpa login, dibatasi 60 permintaan per menit) |
| `resources/views/analytics/layout.blade.php` | Kerangka bersama: judul, pemberitahuan DW, baris filter, navigasi bagian, dan helper JavaScript (`window.Dashboard`) |
| `resources/views/analytics/admin.blade.php` | Bagian-bagian dashboard admin |
| `resources/views/analytics/officer.blade.php` | Bagian-bagian dashboard petugas |
| `resources/views/analytics/public.blade.php` | Bagian-bagian dashboard masyarakat dan umum |

Semua hasil query di-cache per kombinasi filter dan otomatis dikosongkan setiap kali `dw:etl` selesai. Riwayat pribadi di-cache per akun.

## Dashboard masyarakat dan umum (`/dashboard`)

Dashboard ini **bisa dibuka tanpa login** dan tersedia lewat menu **Dashboard** di navigasi tamu maupun masyarakat. Filternya: **puskesmas** (dikelompokkan per kecamatan) dan **layanan**. Keramaian dihitung dari antrean **4 minggu terakhir** yang ada di data warehouse.

| # | Bagian | Komponen | Bentuk | Sumber | Gunanya |
|---|---|---|---|---|---|
| 1 | **Ringkasan** | Tingkat keramaian (Sepi/Sedang/Ramai + % kuota terisi), hari paling sepi, jumlah jadwal layanan per minggu | 3 stat tile | **F1**, **F3** | Gambaran cepat sebelum berangkat |
| 2 | **Kapan sebaiknya datang** | Satu bar per hari (Senin–Minggu) berisi % kuota terisi, label keramaian, dan rata-rata antrean per hari. Hari tanpa jadwal ditandai "Tidak ada jadwal" | Meter list | **F1** | Memilih hari yang sepi |
| 3 | **Jadwal layanan per hari** | Grid layanan × hari. Kalau satu puskesmas dipilih, sel berisi kuota hari itu; kalau seluruh kota, sel berisi jumlah puskesmas yang buka | Heatmap (tabel berwarna) | **F3** | Mengetahui hari layanan dibuka |
| 4 | **Puskesmas yang lebih sepi** | 5 puskesmas dengan kuota terisi terendah (untuk layanan terpilih, selain puskesmas yang sedang dilihat), masing-masing dengan link ke halaman detail | Daftar kartu + meter | **F1** | Pindah ke puskesmas lain yang lebih sepi. **Tetap tampil** walau layanan tidak buka di puskesmas terpilih |
| 5 | **Riwayat saya** | Total kunjungan, selesai, dibatalkan · kunjungan per bulan · layanan yang sering dipakai · tombol "Lihat keramaian puskesmas utama saya" dan link ke antrean aktif | 3 stat tile + column chart + bar list | **F2**, `dim_pasien`, `fact_antrean` | Riwayat pribadi |

**Label keramaian** untuk pengunjung: *Sepi* < 30%, *Sedang* 30–70%, *Ramai* > 70% kuota terisi. Labelnya selalu memakai ikon dan teks. Batas ini sengaja berbeda dari label kapasitas petugas (*Sepi* < 30%, *Padat* > 85%), karena tujuannya juga berbeda: pengunjung mencari waktu datang, sedangkan petugas mengatur kapasitas.

**Privasi:**
- Bagian 1–4 hanya berisi angka agregat per puskesmas, layanan, dan hari. Tidak ada data pasien.
- Bagian 5 hanya dikirim untuk akun **MASYARAKAT** yang login, dan hanya berisi data akun itu sendiri (dicari lewat `dim_pasien.akun_id`). Tamu melihat ajakan untuk masuk, sedangkan admin dan petugas tidak mendapat bagian ini.
- Kalau data warehouse belum siap, pengunjung melihat pesan "Dashboard belum tersedia" tanpa detail teknis.

---

## Catatan tentang data saat ini

Data saat ini berasal dari generator dummy, sehingga beberapa chart terlihat datar:

- Utilisasi per puskesmas hanya berkisar **18,9%–20,3%**, dan **tidak ada jadwal yang pernah penuh**. Semua kapasitas jadwal bernilai 50.
- **Utilisasi hari Selasa sekitar 0,4%**, sedangkan hari lain sekitar 20%. Ini terlihat jelas di heatmap dan perlu dicek di generator data dummy.
- Hanya ada 1 jadwal di hari Rabu, dan tidak ada jadwal di akhir pekan.
- Data pasien hanya 80 orang dengan sekitar 2.000 kunjungan per pasien per bulan, dan semuanya tercatat sebagai pasien baru di bulan September.
- **Puskesmas Asemrowo menerima sekitar 8.900 antrean**, sedangkan puskesmas lain sekitar 5.400. Akibatnya, puskesmas utama **ke-80 pasien adalah Asemrowo**, sehingga bagian "Pasien perlu perhatian" hanya berisi data di dashboard petugas Asemrowo, dan bagian Pasien di dashboard admin bernilai 0 untuk kecamatan lain.
- **91 pasangan puskesmas × layanan belum punya jadwal aktif** (cakupan layanan 51%).

Supaya dashboard benar-benar menunjukkan perbedaan, generator data dummy sebaiknya dibuat lebih bervariasi: permintaan per puskesmas dan per hari yang berbeda-beda, kapasitas jadwal yang tidak seragam, serta lebih banyak pasien dengan kunjungan yang lebih jarang.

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

## Dimensi baru: `dim_jam`

Dipakai oleh `fact_antrean` (kolom `jam_key`) untuk melihat jam ramai.

| Kolom | Keterangan |
|---|---|
| `jam_key` | 0–23, jam saat antrean diambil (`HOUR(antrean.created_at)`) |
| `label_jam` | Contoh `07.00–07.59` |
| `bagian_hari` | Pagi (< 11), Siang (< 15), Sore (< 18), Malam |

`dim_jadwal` juga punya kolom `status`, `tanggal_mulai`, dan `sesi`. `sesi` bernilai PAGI atau SORE dengan batas 14.30, mengikuti jam pelayanan puskesmas Surabaya: pagi 07.30–14.30, sore 14.30–17.30.

> **Hanya status final.** Data warehouse tidak real time, jadi ETL hanya memuat antrean **COMPLETED** dan **CANCELLED**. Status sementara (WAITING, CALLED, SERVING) tidak dimuat.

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
- **1 baris = 1 jadwal pada 1 tanggal.** Tanggal diambil dari `dim_waktu` yang harinya cocok dengan hari jadwal. Hanya jadwal **AKTIF** yang dihitung, dan hanya mulai dari `tanggal_mulai` jadwal. Slot yang sudah punya antrean selalu ikut dihitung.
- **Hari tanpa pendaftar tetap dicatat** dengan nilai 0. Tabel `fact_antrean` tidak bisa menunjukkan hal ini, karena hanya punya baris kalau ada antrean.
- Sumber: `fact_antrean` (jumlah antrean) dan `dim_jadwal` (kapasitas).

### Kolom
| Kolom | Arti |
|---|---|
| `waktu_key`, `jadwal_key`, `puskesmas_key`, `layanan_key` | Foreign key ke dimensi |
| `kapasitas` | Kapasitas jadwal |
| `jumlah_daftar` | Semua antrean (selesai + dibatalkan) |
| `jumlah_selesai`, `jumlah_batal` | Antrean per status akhir |
| `jumlah_terisi` | `jumlah_daftar − jumlah_batal − jumlah_kedaluwarsa`, yaitu slot yang benar-benar terpakai. Kedaluwarsa adalah antrean belum final yang tanggalnya sudah lewat |
| `sisa_kuota` | `MAX(kapasitas − terisi, 0)` |
| `kelebihan_permintaan` | `MAX(terisi − kapasitas, 0)` |
| `persen_utilisasi` | `terisi ÷ kapasitas × 100` |
| `is_penuh` | 1 kalau `terisi ≥ kapasitas` |

### Fungsi
- Mengukur **utilisasi kapasitas** per jadwal, layanan, hari, puskesmas, dan kecamatan.
- Menemukan jadwal atau hari yang **selalu padat** (perlu tambah kapasitas) atau **selalu sepi** (kapasitas berlebih).
- **Memperbaiki penghitungan kapasitas ganda** di `agg_antrean_harian`. Tabel itu memakai status sebagai bagian primary key, sehingga kapasitas yang sama muncul di beberapa baris dan ikut terjumlah lebih dari sekali kalau di-SUM. Di F1, kapasitas hanya muncul satu kali per baris sehingga aman dijumlahkan.

### Kapasitas
Kapasitas diambil dari **kapasitas saat antrean didaftarkan** (`kapasitas_saat_daftar` di `fact_antrean`). Untuk slot tanpa antrean, dipakai kapasitas jadwal di `dim_jadwal`. Saat ETL diulang, nilai kapasitas yang sudah tersimpan tidak ditimpa, supaya perubahan kapasitas jadwal di kemudian hari tidak mengubah data lama.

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

## Dashboard admin dan petugas (`/admin/analitik`, `/pengelola/analitik`)

Admin dan petugas memakai halaman yang sama (`resources/views/analytics/index.blade.php`). Satu baris filter (tahun, bulan, kecamatan, layanan) berlaku untuk semua komponen. Untuk petugas, data **otomatis dibatasi ke puskesmas tempat ia bertugas**, filter kecamatan dan bagian wilayah disembunyikan, dan peringkatnya per jadwal, bukan per puskesmas.

| # | Komponen | Bentuk | Sumber | Gunanya |
|---|---|---|---|---|
| 1 | Total antrean, **Jumlah pasien** (1 orang dihitung sekali), % selesai, % dibatalkan, **Kuota terisi** ("X dari Y kuota") | 5 stat tile | `agg_antrean_harian`, `fact_antrean`, **F1** | Kondisi dalam sekali lihat |
| 2 | Tren antrean per status (Selesai, Dibatalkan) per hari, minggu, atau bulan | Line chart | `agg_antrean_harian` | Melihat lonjakan dan penurunan |
| 3 | Antrean per kecamatan, **klik batangnya** untuk drill-down ke puskesmas (admin saja) | Bar horizontal HTML | `agg_antrean_harian` | Wilayah dengan beban terbesar |
| 4 | Antrean per layanan, bertumpuk menurut status akhir | Bar bertumpuk | `agg_antrean_harian` | Layanan paling banyak dipakai |
| 5 | **Kuota terisi per layanan**: terisi dibanding sisa kuota | Bar HTML + legenda | **F1** | Layanan mana yang kuotanya perlu diubah |
| 6 | **Jam paling padat setiap hari**: rata-rata antrean per jam × hari, ditambah jam puncak tiap hari | Heatmap (tabel berwarna) | `fact_antrean` + `dim_jam` | Mengatur petugas loket di jam ramai |
| 7 | 10 puskesmas (petugas: 10 jadwal) dengan kuota terisi tertinggi dan terendah | 2 tabel | **F1** | Dasar menambah atau mengurangi kapasitas |

### Yang dihapus dari dashboard lama
| Komponen lama | Alasan | Penggantinya |
|---|---|---|
| "Kapasitas vs utilisasi" (batang + garis, dua sumbu Y) | Dua skala yang disejajarkan sembarang membingungkan | Kuota terisi per layanan |
| Donut "Status antrean" | Redundan dengan antrean per layanan, dan OLAP hanya berisi status final | – |
| "Hari dan sesi terpadat" | Kurang rinci | Heatmap jam × hari |
| Label status "Aktif" | Data warehouse tidak real time | Hanya Selesai dan Dibatalkan |

### Definisi kuota terisi (utilisasi)
**Kuota terisi = Σ `jumlah_terisi` ÷ Σ `kapasitas` dari F1.** Slot jadwal aktif tanpa pendaftar ikut dihitung sebagai kuota kosong, sedangkan jadwal NONAKTIF tidak dihitung.

---

## Dashboard masyarakat dan umum (`/dashboard`)

Dashboard ini **bisa dibuka tanpa login**, dengan filter **puskesmas** dan **layanan**. Keramaian dihitung dari antrean **4 minggu terakhir** di data warehouse.

| # | Bagian | Komponen | Bentuk | Sumber |
|---|---|---|---|---|
| 1 | **Ringkasan** | Tingkat keramaian (% kuota terisi), hari paling sepi, **slot layanan buka per minggu** (kombinasi layanan × hari) | 3 stat tile | **F1**, **F3** |
| 2 | **Kapan sebaiknya datang** | Satu bar per hari berisi % kuota terisi, rata-rata antrean, dan **jam paling padat** hari itu | Meter list | **F1**, `fact_antrean` + `dim_jam` |
| 3 | **Jadwal layanan per hari** | Grid layanan × hari (kuota atau jumlah puskesmas yang buka) | Heatmap | **F3** |
| 4 | **Puskesmas dengan tingkat keramaian terendah** | **Peringkat** (#1, #2, …) puskesmas dengan kuota terisi terendah, beserta link ke halaman detail | Daftar kartu + meter | **F1** |

Bagian 4 berupa urutan, bukan ambang tetap, jadi tidak ada label "Sepi". Riwayat pribadi tidak lagi ada di dashboard ini, tetapi dipindah ke tab **Riwayat kunjungan** (`/riwayat-kunjungan`) yang membaca database aplikasi dan hanya bisa dibuka oleh akun masyarakat itu sendiri.

---

## Struktur kode dashboard

| File | Isi |
|---|---|
| `app/Support/WarehouseAnalytics.php` | Query OLAP admin dan petugas (`payload()`) |
| `app/Support/PublicDashboard.php` | Query dashboard publik (4 minggu terakhir) |
| `app/Http/Controllers/AnalyticsDashboardController.php` | View `analytics.index` dan endpoint JSON `/…/analitik/data` |
| `app/Http/Controllers/PublicDashboardController.php` | Halaman `/dashboard` dan endpoint JSON `/dashboard/data` (tanpa login, dibatasi 60 permintaan per menit) |
| `resources/views/analytics/index.blade.php` | Dashboard admin dan petugas |
| `resources/views/analytics/layout.blade.php`, `public.blade.php` | Kerangka dan isi dashboard publik |

Semua hasil query di-cache per kombinasi filter dan otomatis dikosongkan setiap kali `dw:etl` selesai.

Rincian perubahan terakhir ada di [PERUBAHAN_9_DESEMBER.md](PERUBAHAN_9_DESEMBER.md).

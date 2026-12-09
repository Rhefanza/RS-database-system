# Perubahan 9 Desember 2026

Dokumen ini merangkum perubahan untuk menanggapi masukan dosen tentang dashboard,
gudang data (OLAP), riwayat kunjungan, dan jadwal layanan.

## Ringkasan

| No | Masukan | Perubahan |
|---|---|---|
| 1 | Kategori "puskesmas lebih sepi" memakai ambang 30/70 | Diganti menjadi **"Puskesmas dengan tingkat keramaian terendah"**: berupa peringkat (#1, #2, …) dengan persentase kuota terisi, tanpa label "Sepi". |
| 2 | Riwayat masyarakat kosong dan bercampur dengan dashboard | Riwayat dipindah ke **tab sendiri per pasien**: menu "Riwayat kunjungan". |
| 3 | Kata sandi akun dummy terlihat di halaman login | Kata sandi tidak lagi tertulis. Panel **"Coba dengan akun demo"** berisi tombol per peran yang mengisi email dan kata sandi otomatis. |
| 4 | Istilah "pasien unik" | Diganti menjadi **"Jumlah pasien"** (satu orang dihitung sekali). |
| 5 | Donut status antrean redundan dan berbahasa Inggris | Donut dihapus. Gudang data hanya memuat **status final** (Selesai, Dibatalkan). |
| 6 | Drill-down wilayah | Batang kecamatan bisa **diklik langsung** untuk melihat puskesmas di kecamatan itu. |
| 7 | Grafik hari & sesi kurang informatif | Diganti dengan **heatmap jam terpadat per hari**. Ditambah dimensi `dim_jam` dan kolom `jam_key` di `fact_antrean`. |
| 8 | Perhitungan utilisasi kurang tepat | Utilisasi dihitung dari `fact_utilisasi_jadwal_harian` (lihat bagian *Perhitungan*). |
| 9 | Grafik "Kapasitas vs utilisasi" dua sumbu membingungkan | Diganti dengan batang **"Kuota terisi per layanan"** (terisi dibanding sisa kuota). |
| 10 | Jam jadwal ditentukan sendiri | Jadwal dummy mengikuti **jam pelayanan resmi puskesmas Surabaya**, termasuk **sesi sore**. |

## 1. Dashboard

### Dashboard admin (`/admin/analitik`)
- **KPI**:
  - "Jumlah pasien": jumlah orang berbeda.
  - "Kuota terisi": dengan keterangan "X dari Y kuota".
  - Persentase selesai dan dibatalkan.
- **Antrean per wilayah**: batang HTML yang bisa diklik untuk drill-down ke puskesmas di kecamatan itu.
- **Kuota terisi per layanan**: menggantikan grafik dua sumbu kapasitas vs utilisasi.
- **Jam paling padat setiap hari**: heatmap rata-rata antrean per jam × hari, ditambah daftar jam puncak tiap hari.
- Dihapus: donut status antrean, grafik hari & sesi, dan status "Aktif".

### Dashboard publik (`/dashboard`)
- Bagian 4 diganti menjadi **"Puskesmas dengan tingkat keramaian terendah"**, berupa peringkat.
- KPI "Slot layanan buka per minggu" menghitung kombinasi layanan × hari yang buka.
- Daftar hari menampilkan **jam paling padat** pada hari tersebut.
- Bagian "Riwayat saya" dihapus dari dashboard dan dipindah ke tab tersendiri.

## 2. Riwayat kunjungan pasien (`/riwayat-kunjungan`)
- Hanya bisa dibuka oleh akun **MASYARAKAT**. Admin mendapat 403, tamu diarahkan ke halaman login.
- Kartu ringkasan: total kunjungan, selesai dilayani, dibatalkan, dan tanggal terakhir dilayani.
- Tab filter: Semua / Selesai / Dibatalkan / Masih aktif.
- Tabel berisi:
  - tanggal dan nama hari;
  - puskesmas;
  - layanan dan dokter;
  - jam layanan;
  - nomor antrean;
  - status dalam bahasa Indonesia;
  - keterangan (Hari ini / Sudah lewat / Akan datang).
- Hasilnya dibagi per halaman, 15 baris per halaman.

## 3. Halaman login
- Panel lipat **"Coba dengan akun demo"** berisi tombol **Admin / Dinkes**, **Petugas**, dan **Masyarakat**.
- Menekan salah satu tombol mengisi email dan kata sandi di form, menandai tombol itu (`aria-pressed`), lalu memindahkan fokus ke tombol **Masuk**. Form tidak terkirim otomatis.
- Kata sandi tidak ditampilkan sebagai teks. Fitur tampilkan/sembunyikan kata sandi dihapus.

## 4. Gudang data (ETL `dw:etl`)

### Struktur
- **`dim_jam`** (baru): `jam_key` 0–23, `label_jam` (misalnya `07.00–07.59`), dan `bagian_hari` (Pagi/Siang/Sore/Malam).
- **`fact_antrean`**: kolom baru `jam_key`, diambil dari jam antrean diambil (`HOUR(created_at)`).
- **`dim_jadwal`**:
  - kolom baru `status` dan `tanggal_mulai`;
  - `sesi` sekarang **PAGI/SORE** dengan batas 14.30. Sebelumnya PAGI/SIANG dengan batas 12.00.
- Tabel lama di-upgrade otomatis (`addColumnIfMissing`).

### Hanya status final
OLAP tidak real time, jadi status sementara (WAITING, CALLED, SERVING) tidak dimuat. ETL hanya memuat
antrean **COMPLETED** dan **CANCELLED**. Antrean yang belum final dihapus dari `fact_antrean`.

### Perhitungan
- **Kuota terisi (utilisasi)** = Σ terisi ÷ Σ kapasitas dari `fact_utilisasi_jadwal_harian`.
- **Slot** = jadwal **AKTIF** × tanggal yang harinya cocok, mulai dari `tanggal_mulai` jadwal. Slot yang sudah punya antrean juga ikut dihitung.
- **Kapasitas** diambil dari kapasitas saat antrean didaftarkan, supaya perubahan kapasitas jadwal di kemudian hari tidak mengubah data lama.
- **Terisi** = daftar − batal − kedaluwarsa. Kedaluwarsa adalah antrean belum final yang tanggalnya sudah lewat.
- Jadwal **NONAKTIF** tidak lagi menambah kapasitas.
- Query dibuat portabel untuk MySQL dan SQLite. Nama hari dihitung di PHP, bukan dengan fungsi `WEEKDAY()`.

## 5. Jadwal layanan yang realistis

### Dasar
Jam pelayanan mengikuti standar pelayanan resmi puskesmas Kota Surabaya.
Contohnya SK Kepala UPTD Puskesmas Benowo No. 400.7.3/100.1.3/436.7.2.3.7/2025:

| Hari | Pagi | Sore |
|---|---|---|
| Senin–Kamis | 07.30–14.30 | 14.30–17.30 |
| Jumat | 07.30–11.30 | 14.30–17.30 |
| Sabtu | 07.30–13.00 | – |

Jam ditetapkan **per hari, bukan per poli**: semua layanan (poli umum, gigi, KIA, imunisasi, gizi,
laboratorium) berjalan di dalam sesi tersebut. Loket pendaftaran tutup sekitar 1 jam sebelum
pelayanan selesai.

### Aturan baru: sesi pagi dan sore
- Unique key `jadwal` berubah dari `(puskesmas_id, layanan_id, hari)` menjadi
  `(puskesmas_id, layanan_id, hari, jam_buka)`. Migrasinya: `2026_12_09_000009_allow_morning_and_afternoon_schedule_sessions`.
- Form petugas tidak lagi menolak jadwal kedua di hari yang sama. Form sekarang **menolak jam yang bertabrakan**,
  dengan pesan seperti: *"Jam jadwal bertabrakan dengan jadwal Poli Umum hari Senin 07:30–14:30."*
  Sesi yang bersambung (pagi sampai 14.30, sore mulai 14.30) diperbolehkan.
- Model `Schedule` punya atribut `sesi` (Pagi/Sore). Labelnya tampil di:
  - halaman detail puskesmas ("Senin · Pagi", "Senin · Sore");
  - daftar jadwal petugas;
  - data peta.
- Antrean, nomor antrean, dan kuota sudah berjalan per jadwal, jadi pagi dan sore punya nomor antrean
  dan kuota sendiri. Pasien boleh mengambil sesi pagi dan sore di hari yang sama karena jamnya tidak bertabrakan.

### Data dummy (`php artisan dummy:riwayat --force`)

| Layanan | Hari buka | Kuota sesi pagi penuh | Sesi sore |
|---|---|---|---|
| Poli Umum | 6 hari | 50–80 | ±80% puskesmas, kuota 15–30 |
| KIA | 6 hari | 25–40 | ±30% puskesmas, kuota 8–15 |
| Poli Gigi | 5–6 hari | 15–25 | – |
| Laboratorium | 5–6 hari | 25–40 | – |
| Imunisasi | 1–2 hari | 30–50 | – |
| Poli Gizi | 2–3 hari | 10–20 | – |

- Kuota pagi sebanding dengan lama sesi: Jumat (4 jam) dan Sabtu (5,5 jam) lebih kecil daripada Senin–Kamis (7 jam).
- Jam ambil antrean dimulai 30 menit sebelum sesi buka sampai loket tutup, dan paling ramai di awal sesi.
- Permintaan di sesi sore sekitar 60% dari sesi pagi.
- *Asumsi*: hari khusus imunisasi/gizi dan besaran kuota tidak tercantum di sumber resmi.
- Seeder awal (`DatabaseSeeder`) juga memakai jam resmi: 07.30–14.30, Jumat 11.30, Sabtu 13.00.

### Hasil setelah data dibangun ulang
- 958 jadwal (175 di antaranya sesi sore), 297.791 antrean, dan 55.252 pasien.
- Kuota terisi 42,7%. Senin paling ramai (64,8%) dan Sabtu paling longgar (34,4%).
- Jam paling padat setiap hari adalah 07.00–07.59. Antrean menyebar sampai jam 16 karena ada sesi sore.

## Penggabungan dengan `main`
Di `main` ada commit `6f3b4e1` ("Add one-page dashboards for admin, officer, and public") yang
merombak dashboard admin dan petugas menjadi `admin.blade.php` dan `officer.blade.php`. Branch ini
sebelumnya (commit `b52d3c8`) sengaja hanya mengambil dashboard publik dari commit itu, dan semua
masukan dosen dikerjakan di atas dashboard admin/petugas yang lama (`analytics/index.blade.php`).

Saat `main` digabung ke branch ini:
- Dashboard admin dan petugas memakai **versi branch**. `admin.blade.php` dan `officer.blade.php` dari `main` tidak dipakai.
- `FACT_DAN_DASHBOARD.md` dari `main` dipertahankan, tetapi isinya disesuaikan:
  - ditambah `dim_jam` dan catatan bahwa gudang data hanya memuat status final;
  - definisi kuota terisi diperbarui;
  - tabel komponen dashboard disesuaikan dengan dashboard yang dipakai sekarang.
- `README.md` disesuaikan dengan cara yang sama.

## Cara menjalankan
```bash
php artisan migrate
php artisan dummy:riwayat --force   # bangun ulang jadwal & antrean dummy
php artisan dw:etl --full           # muat ulang gudang data (± 2–3 menit)
php artisan test
```

## Tes
42 tes lulus. Tes baru dan tes yang diubah:
- Halaman riwayat kunjungan: filter, akses ditolak untuk admin, dan tamu diarahkan ke login.
- Halaman login berisi tombol akun demo per peran dan tidak menampilkan kata sandi.
- Payload dashboard admin dan publik: KPI, heatmap jam, kuota terisi per layanan, dan tidak ada lagi status aktif/donut.
- Petugas bisa menambah sesi sore di hari yang sama, dan jadwal dengan jam bertabrakan ditolak.
- Pasien bisa mengambil antrean pagi dan sore di hari yang sama, dengan nomor antrean terpisah.

## Sumber
- [SK Jenis Pelayanan Puskesmas Benowo 2025 – Dinkes Surabaya](https://dinkes.surabaya.go.id/portal_dinkes/storage/app/dokumen/20260626_2.%20SP%20JENIS%20PELAYANAN%202025%20TERKENDALI.pdf)
- [SIPPN – Standar jenis pelayanan puskesmas (revisi 2024)](https://sippn.menpan.go.id/images/article/temp/SP%20JENIS%20PELAYANAN%20REVISI%202024-20240503150044.pdf)
- [Halodoc – Jam operasional puskesmas](https://www.halodoc.com/artikel/cek-jam-operasional-puskesmas-dan-jadwal-pelayanan-terbaru)
- [Detik – 63 puskesmas di Surabaya buka 24 jam](https://www.detik.com/jatim/berita/d-7020762/63-puskesmas-di-surabaya-kini-buka-24-jam)

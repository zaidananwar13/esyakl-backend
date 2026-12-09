# Laporan Keamanan & Upgrade api.arabic-go.com — 9 November 2026

**Status akhir:** `api.arabic-go.com` sudah berjalan di **Laravel 13.40 + PHP 8.4**. 16 celah keamanan ditutup, frontend tetap kompatibel, dan rollback bisa dilakukan dalam hitungan detik.

**Repo:** `github.com/zaidananwar13/esyakl-backend`, branch `upgrade/laravel-13` (belum di-merge ke `main`)
**Server:** Ubuntu 22.04 · nginx · PostgreSQL 14 · admin panel CodeIgniter 3.1.3 (PHP 8.1)

---

## 1. Ringkasan

| | Sebelum | Sesudah |
|---|---|---|
| Framework | Laravel 8.83 | **Laravel 13.40** |
| PHP (API) | 8.1 | **8.4** (8.1 tetap terpasang untuk admin panel) |
| Mode server | `APP_ENV=local`, `APP_DEBUG=true` | `production`, `false` |
| Data semua user | Bisa diunduh publik tanpa login | Ditutup |
| Kunci jawaban kuis | Bisa diambil publik | Ditutup |
| Hapus kelas/soal tanpa login | Bisa | Ditutup |
| Verifikasi pembayaran | Percaya klaim klien | Dicek langsung ke Midtrans |
| CORS | `*` (semua domain) | Hanya `arabic-go.com` & `www.arabic-go.com` |
| Test otomatis | 694 test | 715 test (+20 test keamanan & kontrak API) |

---

## 2. Kondisi awal yang ditemukan

- Kode di server (GitLab `mahrus/e-sykl`) **berbeda riwayat** dengan repo lokal (GitHub Zaidan, hasil refaktor). Dibandingkan per file: repo Zaidan sudah memuat semua perubahan terakhir di server.
- Admin panel `admin.arabic-go.com` adalah aplikasi **CodeIgniter 3.1.3** terpisah yang langsung memakai database `arabic_go` (tidak lewat API) dan login lewat tabel `user`.
- File dump database `esyakl_db.sql` ada di folder proyek dan **ter-commit di riwayat GitLab** (repo privat).
- Log nginx hanya tersimpan 14 hari.

---

## 3. Celah keamanan yang ditemukan & ditutup

| # | Tingkat | Celah | Dampak | Perbaikan |
|---|---|---|---|---|
| 1 | 🔴 Kritis | `GET /getusertoken` & `/v2/getusertoken` publik | Email, HP, alamat, tanggal lahir **720 user** bisa diunduh siapa pun | Diblokir nginx; dihapus dari kode |
| 2 | 🔴 Kritis | Admin Laravel lama di `/web/` tanpa login | `GET /web/kelas/delete/{id}` dkk. menghapus kelas, soal, silabus | Seluruh `/web/` diblokir nginx (kecuali link verifikasi email) |
| 3 | 🔴 Kritis | `GET /v2/quiz-key/{silabus}` publik | Semua soal + jawaban benar bocor | Diblokir nginx; di kode baru hanya admin |
| 4 | 🔴 Kritis | Upload foto profil (kode lama) menerima ekstensi apa pun | Upload `.php` → ambil alih server (jika folder bisa ditulis) | Kode baru: hanya jpg/png/gif/webp; nginx melarang `.php` di folder upload |
| 5 | 🟠 Tinggi | `GET /migrasi/{mode}` publik mengubah data | Orang asing bisa mengganggu alur login | Diblokir nginx; dimatikan di kode |
| 6 | 🟠 Tinggi | `GET /v2/option/{id}` mengirim `is_true` | Kunci jawaban per opsi bocor | Diblokir nginx; kolom tidak dikirim di kode baru |
| 7 | 🟠 Tinggi | 12 akun staf `api_token` kosong + bug query | Request token Bearer dijalankan sebagai akun staf | Token acak diisi (SQL); middleware diperbaiki |
| 8 | 🟠 Tinggi | Token login user 63 tertulis di repo GitHub (publik) | Siapa pun bisa login sebagai user itu | Token diganti; file dihapus dari repo |
| 9 | 🟠 Tinggi | `finish-payment` mempercayai data dari klien | Kelas premium tanpa bayar | Verifikasi server-to-server ke Midtrans (aktif di Laravel 13) |
| 10 | 🟠 Tinggi | `APP_DEBUG=true` di produksi | Error menampilkan detail internal | `APP_DEBUG=false`, `APP_ENV=production` |
| 11 | 🟡 Sedang | CKFinder: autentikasi selalu `true` | Upload/hapus file tanpa login (konektor tidak terpasang) | `/ckfinder/` diblokir nginx |
| 12 | 🟡 Sedang | Akun tabel `admin` dengan password = username | Login ke admin lama | Password diganti nilai tak valid |
| 13 | 🟡 Sedang | CORS `*` | Situs lain bisa memanggil API dari browser | Dibatasi lewat `CORS_ALLOWED_ORIGINS` |
| 14 | 🟡 Sedang | Security headers tidak aktif | Clickjacking, MIME sniffing | `X-Frame-Options: DENY`, `nosniff` aktif |
| 15 | 🟡 Sedang | Server key Midtrans produksi ditulis di kode (riwayat GitLab) | Kunci bisa dipakai pihak yang punya akses repo | Dipindah ke `.env` (**perlu dibuat ulang**, lihat to-do) |
| 16 | 🟢 Rendah | `esyakl_db.sql` di folder proyek (mode 644) | Bisa dibaca semua user server | Dipindah ke `/root/backup` (mode 600) |

### Forensik log (26 Okt – 9 Nov)
- `getusertoken` hanya diakses dari IP tim sendiri (pengujian 6 & 9 Nov). **Tidak ada tanda pihak asing.**
- Route hapus di `/web/` tidak pernah dipanggil.
- Sebelum 26 Okt **tidak bisa diketahui** (log sudah terhapus otomatis). Endpoint kemungkinan terbuka sejak 2025 → dicatat sebagai risiko yang diketahui.

---

## 4. Upgrade Laravel 13 + PHP 8.4

**Cara deploy (tanpa mengganggu situs lama):**
1. PHP 8.4 dipasang **berdampingan** dengan 8.1 (PPA ondrej). `php` default tetap 8.1 untuk admin panel.
2. Composer terbaru dipasang terpisah: `/usr/local/bin/composer2`.
3. Kode di-clone ke folder baru `/var/www/api.arabic-go.com-l13`; `.env` disalin dari folder lama + `MIDTRANS_SERVER_KEY`, `CORS_ALLOWED_ORIGINS`.
4. Folder upload (`user-profile`, `userfiles`, `image`, `js`, `storage/app/public`) di-**symlink** ke folder lama → versi lama & baru berbagi file yang sama.
5. Diuji dulu di vhost internal `127.0.0.1:8081`.
6. Pengalihan: 2 baris nginx (`root` dan `fastcgi_pass`) — downtime < 1 menit.

**Skema database tidak diubah** (aturan: jangan pernah `php artisan migrate`).

---

## 5. Bug kompatibilitas & fungsional yang diperbaiki

Kode refaktor Zaidan mengubah format respons API, sedangkan frontend `arabic-go.com` masih memakai format lama. Solusinya **format gabungan**: field lama dikembalikan di tingkat teratas, `data` versi baru tetap ada.

| Area | Masalah | Perbaikan |
|---|---|---|
| Login email | Token dipindah ke dalam `data` → login gagal | Field `api_token/name/email/img` di tingkat teratas |
| Login Google | Alur `?code=` baru belum didukung frontend | Saklar `OAUTH_LEGACY_REDIRECT` (default alur lama) |
| Halaman My Class kosong | `today_spent` berubah jadi teks | Dikembalikan ke angka |
| Semua tanggal | Carbon 3 memakai UTC (selisih 7 jam) | 8 pemanggilan memakai zona waktu aplikasi (WIB) |
| Submit kuis, masuk kelas, info checkout | Field dipindah ke `data` | Field lama di tingkat teratas |
| Daftar akun, cek kelas, kode promo | Kode HTTP berubah (409/403/410) | Kode HTTP & field `msg` lama |
| Komentar & like | Validasi menolak `blog`, `project_student`, `neutral` | Validasi disesuaikan data nyata |
| **Checkout kelas berbayar** | Kode baru hanya kerangka kosong | Dipindahkan dari kode lama (promo, pembelian, token Midtrans) |
| Lapor kelas | Fungsi & model hilang | Dikembalikan (`report`, `CourseReport`) |
| Data pengajar | `id_class_lecture` hilang (dipakai rating pengajar) | Dikembalikan |
| Blog | `id_bahasa`, `owner`, `status` hilang | Dikembalikan |
| Event kosong | 404 (dulu 200) | Respons 200 seperti dulu |
| Submit project | Argumen error tertukar → 500 | Diperbaiki |
| Lain-lain | `project_class` null, tanggal 1970, waktu diskusi, field `content` ulasan, tipe `code`/`id_class` | Disamakan dengan versi lama |

**Bonus:** endpoint yang di versi lama selalu error 500 sekarang berfungsi — pencarian & filter kelas, menyelesaikan kelas, lupa password, ikut event.

### Commit (branch `upgrade/laravel-13`)
| Commit | Isi |
|---|---|
| `7cddbee` | Upgrade Laravel 13 / PHP 8.4 + security hardening |
| `822494b` | Samakan respons blog & event |
| `d480da7` | Kompatibilitas respons API dengan frontend lama |
| `a084786` | Samakan tipe & nilai data (halaman My Class kosong) |

---

## 6. Pengujian

| Jenis | Hasil |
|---|---|
| Unit test | 715 test — 9 gagal (**sudah gagal sejak sebelum upgrade**, tidak ada yang baru) |
| Test kontrak API lama (`tests/Unit/Compat`) | 9/9 lulus |
| Perbandingan GET lama vs baru (struktur + tipe) | 43/44 sama |
| Perbandingan POST lama vs baru (56 skenario) | 54/56 sama |
| Perbandingan POST rute `v2/` | 56/56 sama |
| Tes manual produksi | Login email ✅ · My Class ✅ · sisanya sedang berjalan |

Perbedaan yang tersisa **disengaja**: (1) hapus komentar milik orang lain sekarang ditolak, (2) `auth/silabus` rusak di versi lama & baru karena tabel `silabus_checker` tidak ada di database, (3) `project/{id}` tanpa token sekarang 401.

---

## 7. Perubahan di server

| Lokasi | Perubahan |
|---|---|
| `/etc/nginx/sites-available/api.arabic-go.com` | Blok `HOTFIX` (baris 45–54), `root` → folder `-l13`, `fastcgi_pass` → `php8.4-fpm` |
| `/var/www/api.arabic-go.com-l13/` | Aplikasi baru (Laravel 13) |
| `/var/www/api.arabic-go.com/` | Aplikasi lama, **tidak diubah** (untuk rollback); `.env` → production/debug off |
| `public/user-profile` (folder lama) | Pemilik `www-data` (aman hanya selama versi baru aktif) |
| Database `arabic_go` | Token 12 akun staf + user 63 diganti; password 2 akun tabel `admin` dimatikan |
| `/root/backup/` | Dump DB, `.env` lama, semua versi konfigurasi nginx, `esyakl_db.sql` |

### Rollback (jika ada masalah serius)
```bash
cp ~/backup/nginx-api_2026-11-09_pre-l13.conf /etc/nginx/sites-available/api.arabic-go.com
chown root:root /var/www/api.arabic-go.com/public/user-profile   # WAJIB: kode lama menerima upload file apa pun
nginx -t && systemctl reload nginx
```

---

## 8. To-do berikutnya

### Segera
- [ ] Selesaikan tes manual: daftar kelas, kuis, profil + foto, checkout berbayar (sampai popup Midtrans), komentar/like, login Google, admin panel
- [ ] Matikan/ganti password akun tes `id_user 13`
- [ ] **PostgreSQL 14 EOL 12 Nov 2026** → upgrade ke PG 16/17 (dipakai API & admin panel)
- [ ] Reboot server untuk kernel baru (gabung dengan jendela upgrade PostgreSQL)
- [ ] Buat ulang server key Midtrans di dashboard → update `.env` folder `-l13`

### Minggu ini
- [ ] Hapus vhost uji coba `api-l13-test` (port 8081)
- [ ] Repo GitHub Zaidan dijadikan **privat**
- [ ] Merge `upgrade/laravel-13` ke `main` + siapkan deploy key untuk update berikutnya
- [ ] `LOG_LEVEL=warning` di `.env`

### Hardening server
- [ ] SSH: matikan login password untuk semua user, pasang `fail2ban`, hapus aturan ufw `22/tcp` (SSH di port 2023)
- [ ] Simpan log nginx 90 hari (sekarang 14 hari)
- [ ] Tambah swap 2 GB; nonaktifkan `apache2` yang tidak dipakai

### Lanjutan
- [ ] Audit admin panel CodeIgniter 3.1.3 (termasuk memastikan hanya akun staf yang bisa login)
- [ ] Setelah frontend mendukung `?code=` → set `OAUTH_LEGACY_REDIRECT=false`
- [ ] Masa berlaku & rotasi `api_token`
- [ ] Perbaiki 9 test lama yang gagal; tabel `silabus_checker` yang hilang
- [ ] Bersihkan dump DB dari riwayat GitLab
- [ ] Ubuntu 22.04 → 24.04 sebelum April 2027
- [ ] Hapus folder aplikasi lama setelah versi baru stabil beberapa minggu (PHP 8.1 tetap untuk admin panel)

---

## 9. Catatan penting untuk tim

- **Jangan pernah** `php artisan migrate`, `migrate:fresh`, atau `db:seed` — migrasi di repo berbeda dengan skema produksi, dan admin panel memakai tabel yang sama.
- **Jangan** mengganti PHP default sistem (`update-alternatives`) — admin panel butuh PHP 8.1.
- Format respons lama sekarang dikunci oleh test di `tests/Unit/Compat/LegacyApiContractTest.php`. Kalau test ini gagal, frontend kemungkinan besar ikut rusak.
- Runbook lama (`server_upgrade_runbook.md`) sudah tidak akurat; dokumen ini yang berlaku.

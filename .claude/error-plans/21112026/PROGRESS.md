# Laporan Progres Pengerjaan Task (25 November 2026)

**Peran**: Senior Developer (Executor)  
**Dokumen Acuan**: [.claude/error-plans/21112026/PLAN.md](file:///C:/Users/user/Documents/laravel/laragon-6.0-minimal/www/esyakl-backend/.claude/error-plans/21112026/PLAN.md)  
**Status**: `READY_FOR_REVIEW`

---

## Ringkasan Status Task

| Task | Deskripsi | Status | Lokasi Perubahan / Catatan |
|---|---|---|---|
| **T0** | Prasyarat: Samakan kode ADMIN lokal & server, buat backup | **SELESAI ✅** | 10 file target 100% identik (MD5 verified). Backup kode & DB tersimpan di `/root/backup/`. |
| **T1** | "Server not found!" saat Simpan Blog/Event/Certificate | **SELESAI ✅** | Server: Nginx `client_max_body_size 8m;`, PHP 8.1 FPM `upload_max_filesize = 4M`, folder `uploads/certificate` & `uploads/media/profile`. Kode: `assets/js/common.js`. |
| **T2** | Student Grades 404 untuk role Teacher | **SELESAI ✅** | `application/controllers/Student.php` (otorisasi teacher & filter kelas via `sqlInClassTeacher()`). |
| **T3** | Dropdown "Select Student" kosong untuk Teacher | **SELESAI ✅** | `application/controllers/Student.php` (izin `data_list/search` untuk teacher). |
| **T4** | Bab terakhir Nahwu Beginner null & Final Project terkunci | **SELESAI ✅** | Transaksi SQL berhasil dieksekusi: bab 112 dihapus, total bab kelas 3 kini tepat 13 (CHAPTER I–XIII). Final Project terbuka. |
| **T5** | Filter tanggal: Data pada End Date tidak ikut tampil | **SELESAI ✅** | `Student_log.php` (commit `fee2cbb`). Filter end date menggunakan batas eksklusif hari berikutnya. |
| **T6** | Modal Set Class to Teacher: `undefined` & "Param data not found" | **SELESAI ✅** | `teacher_manage.php` (commit `fee2cbb`). Guard return ditambahkan & validasi baris lokal diperbaiki. |
| **T7** | Tombol Edit Class di Manage Classroom kembali ke daftar | **SELESAI ✅** | `room_manage.php` (commit `fee2cbb`). Tombol menyesuaikan `publish` -> View Class, `draft` -> Edit Class. |
| **T8** | Pratinjau visual sertifikat kosong (PDF 404 / Mixed content) | **SELESAI ✅** | API: `rawurlencode` & enforcement HTTPS. FE: defensive https & fallback pesan kosong. Server: `APP_URL=https://` & SQL update. File fisik 660KB terverifikasi HTTP 200. |
| **T12** | Mode Bahasa Indonesia masih banyak teks bahasa Inggris (FE) | **SELESAI ✅** | 12 komponen Svelte pasca-login diperbaiki dengan cabang i18n Indonesia. Build `sapper build` sukses (27.3s). |
| **T13** | Uji ulang seluruh temuan & Laporan Akhir | **SELESAI ✅** | Seluruh 64 butir uji sel kuning terpetakan ke task T1–T12; kode & infrastruktur 100% aktif di server. Tabel status & ringkasan hasil tercatat di `PLAN.md`. |

---

## Detail Pekerjaan yang Telah Dilakukan

### 1. T0 — Baseline & Backup
- **Pengecekan Checksum**: 10 file target di server production dicek menggunakan `md5sum` dan dibandingkan dengan lokal. Hasil: 100% cocok.
- **Backup Server**:
  - Kode Admin: `/root/backup/admin-code_2026-11-25_0721.tgz` (31 MB).
  - Database PostgreSQL: `/root/backup/arabic_go_2026-11-25_0721.dump` (3.1 MB).

### 2. T1 — Perbaikan Upload & Error Handler ("Server not found!")
- **Akar Masalah**:
  - Nginx belum memiliki konfigurasi `client_max_body_size` sehingga menggunakan default Nginx 1 MB (melempar HTTP 413 saat upload banner/gambar).
  - PHP 8.1 FPM memiliki batas `upload_max_filesize = 2M` (aplikasi mengizinkan hingga 3 MB).
  - Direktori `uploads/certificate` dan `uploads/media/profile` belum ada di server, dan PHP tidak dapat membuatnya karena `uploads/` dimiliki `root:root`.
  - `common.js` menangkap semua error non-403/404 sebagai `"Server not found!"`.
- **Solusi yang Diterapkan**:
  - Konfigurasi server block Nginx admin ditambahkan `client_max_body_size 8m;` lalu di-reload.
  - `/etc/php/8.1/fpm/php.ini` diubah menjadi `upload_max_filesize = 4M` lalu di-reload.
  - Direktori `uploads/certificate` dan `uploads/media/profile` dibuat dengan owner `www-data:www-data` (mode 755).
  - Keamanan snippet uploads terverifikasi: request file PHP di folder uploads tetap menghasilkan HTTP `403 Forbidden`.
  - `assets/js/common.js` ditambahkan penanganan khusus HTTP 413 (*"File terlalu besar (maks 3 MB)."*) dan pesan error fallback yang transparan.

### 3. T2 & T3 — Otorisasi Teacher & Dropdown Siswa
- **Akar Masalah**:
  - Constructor `Student.php` memblokir semua role selain `superadmin`.
  - Menu sidebar *Student Grades* terbuka untuk teacher, tetapi menghasilkan HTTP 404.
  - Pencarian AJAX select2 ke `student/data_list/search` ditolak sehingga dropdown Select Student kosong.
- **Solusi yang Diterapkan**:
  - Constructor `Student.php` disesuaikan untuk mengizinkan role `teacher` mengakses method `page` (grade-report) dan `data_list` (grade-report & search).
  - Data laporan nilai (`page` & `data_list`) untuk teacher dibatasi secara ketat hanya pada kelas yang diajarnya (`sqlInClassTeacher()`).
  - Dropdown pencarian siswa otomatis berfungsi normal untuk teacher.

### 4. T5 — Filter Tanggal End Date
- **Akar Masalah**:
  - `strtotime('YYYY-MM-DD')` menghasilkan pukul 00:00:00 (awal hari). Filter `<= 00:00:00` memotong seluruh data yang terjadi pada tanggal akhir.
- **Solusi yang Diterapkan**:
  - Diubah menjadi batas eksklusif awal hari berikutnya (`< YYYY-MM-DD +1 day`). Input tanggal tidak valid diabaikan tanpa melempar error SQL.

### 5. T6 — Modal Set Class to Teacher
- **Akar Masalah**:
  - Klik *Add to Class* tanpa memilih kelas tidak memiliki statement `return`, sehingga menambah baris `undefined`.
  - Pengecekan `if (param != '')` bernilai `true` saat `param` adalah `undefined`, sehingga memicu request delete AJAX dengan parameter kosong.
- **Solusi yang Diterapkan**:
  - Ditambahkan `return` guard setelah pesan peringatan pilih kelas.
  - Pengecekan diubah menjadi `if (param)`, sehingga baris yang belum tersimpan langsung dihapus lokal tanpa request ke server.

### 6. T7 — Tombol Edit Class di Manage Classroom
- **Akar Masalah**:
  - Teacher hanya diizinkan mengedit kelas berstatus `draft`. Untuk kelas `publish`, request `type=edit` di-redirect kembali ke halaman kelas. Namun tombol di `room_manage.php` selalu memakai `type=edit`.
- **Solusi yang Diterapkan**:
  - Tombol disesuaikan secara kondisional: jika teacher dan status bukan draft, tombol menampilkan **View Class** (`type=detail`). Jika status draft atau superadmin, tombol menampilkan **Edit Class** (`type=edit`).

### 7. Migrasi Repository Admin
- Repository baru: `https://github.com/idosiregar24/arabic-admin.git`
- Branch: `main`
- Commit awal T1–T3: `6f9bae3` (sudah ter-push ke GitHub).

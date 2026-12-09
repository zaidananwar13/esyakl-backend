# Sub-Plan 08: Akun Uji Keamanan (Security Testing) untuk Tim Alumni

- **ID Plan**: SUB-08
- **Fokus**: Membuat 6 akun uji (2 Student, 2 Teacher, 2 Admin) di **server production** dan memverifikasinya di server
- **Estimasi Waktu**: ~1 jam (di luar durasi pengujian oleh tester)
- **Tingkat Risiko**: Sedang. Akunnya sendiri berisiko rendah, tetapi pengujian dilakukan di data production
- **Eksekusi**: Claude tidak punya akses SSH ke prod. Claude menyiapkan perintah/skrip, pengguna menjalankannya di server lalu menempelkan output-nya.

---

## 🎯 Permintaan
> Dari pihak alumni yang akan menguji keamanan sistem Arabic Go, diminta 2 akun untuk setiap hak akses:
> Student = 2 akun, Teacher = 2 akun, Admin = 2 akun.
> Pengecekan dilakukan **di server**.

Alasan 2 akun per role: tester perlu menguji **IDOR / horizontal privilege escalation** (akun A mencoba membaca/mengubah data akun B pada role yang sama), selain **vertical escalation** (student mencoba fitur teacher/admin).

---

## 🔎 Fakta Sistem (hasil cek lokal dari dump `arabic_go`, 2026-11-21)
1. Role disimpan di kolom `"user".type` (varchar, default `'student'`). Nilai yang ada di data: **`student` (707), `teacher` (5), `superadmin` (12)**. Tidak ada nilai `admin`. Artinya **"Admin" = `type = 'superadmin'`**. Kolom `sub_type` kosong di semua baris.
2. Login API (`AuthService::login`) mencocokkan email/username + `Hash::check`, dan menolak akun bila `email_verified_at` NULL. API login **tidak memeriksa role**.
3. `email_verified_at`, `created_at`, `updated_at` bertipe **integer (epoch)**. `api_token` UNIQUE, dibuat dengan `hash('sha256', Str::random(60))`. `email` UNIQUE.
4. Admin panel `admin.arabic-go.com` (CodeIgniter 3.1.3) login ke tabel `user` yang sama (`Login.php:123` `password_verify`). **Belum dipastikan** role mana yang boleh masuk admin panel, dan apakah teacher punya menu sendiri di sana. Ini dicek di SUB-08.2.
5. Relasi teacher ke kelas melalui tabel `class_lecture` (`id_user`, `id_class`, `type`, `status`). Kelas punya `status` `publish`/`draft`.
6. ⚠️ **Temuan terkait**: `QuizController::freekey` ([app/Http/Controllers/API/QuizController.php:91](../../app/Http/Controllers/API/QuizController.php#L91)) memeriksa `$user->type !== 'admin'`, padahal role admin di DB adalah `superadmin`. Endpoint quiz-key jadi tidak bisa dipakai siapa pun (aman, tapi salah). Jangan diperbaiki di SUB-08. Catat sebagai tiket terpisah bila perlu.

---

## 📋 Sub-Sub Langkah

Perintah ke agen: **"Kerjakan 8.1"**, **"Kerjakan 8.2"**, dst. Kerjakan berurutan. 8.3–8.5 boleh dikerjakan sekaligus setelah 8.1 & 8.2 selesai.

| Kode | Judul | Siapa | Status |
|---|---|---|---|
| **8.1** | Keputusan & persiapan (scope, email tester, jadwal, backup DB) | Pengguna + Claude | ⚪ Menunggu |
| **8.2** | Cek read-only di server: role, admin panel, email bentrok | Pengguna jalankan, Claude analisis | ⚪ Menunggu |
| **8.3** | Buat 2 akun Student (+ enroll ke 1 kelas gratis) | Claude siapkan skrip, pengguna jalankan | ⚪ Menunggu |
| **8.4** | Buat 2 akun Teacher (+ opsional tautkan ke kelas uji) | Claude siapkan skrip, pengguna jalankan | ⚪ Menunggu |
| **8.5** | Buat 2 akun Admin (`superadmin`) | Claude siapkan skrip, pengguna jalankan | ⚪ Menunggu |
| **8.6** | Verifikasi di server (SQL + login API + login admin panel) | Pengguna jalankan, Claude analisis | ⚪ Menunggu |
| **8.7** | Serah terima kredensial & Rules of Engagement ke tester | Pengguna | ⚪ Menunggu |
| **8.8** | Monitoring selama pengujian | Pengguna + Claude | ⚪ Menunggu |
| **8.9** | Cleanup: nonaktifkan akun & rapikan data uji | Claude siapkan skrip, pengguna jalankan | ⚪ Menunggu |

---

### 8.1 — Keputusan & Persiapan
**Tujuan**: menetapkan hal-hal yang harus diputuskan sebelum akun dibuat.

Keputusan yang harus dijawab pengguna:
- [ ] **Email akun**. Opsi A (disarankan): email milik tester dengan plus-addressing (mis. `tester+student1@gmail.com`), supaya alur *forgot password* & verifikasi email ikut bisa diuji. Opsi B: email dummy `sectest-<role><n>@mail.test`, mengikuti konvensi akun uji yang sudah ada (`test@mail.test`). Email dummy tidak bisa menerima reset password.
- [ ] **Jadwal pengujian** (tanggal mulai–selesai) dan **IP publik tester** (untuk monitoring di 8.8 dan untuk membedakan traffic tester dari serangan nyata).
- [ ] **Scope**: domain yang boleh diuji (`arabic-go.com`, `api.arabic-go.com`, `admin.arabic-go.com`?), dan yang **dilarang**: DoS/load test, brute force massal, social engineering, akses SSH/port 2023, menghapus/mengubah data milik user asli, transaksi Midtrans nyata.
- [ ] **Kelas untuk student**: kelas gratis `publish` mana yang di-enroll-kan (agar fitur classroom/quiz/project/diskusi bisa diuji).
- [ ] **Teacher & kelas**: tautkan ke kelas `draft` khusus uji (tidak tampil ke publik) atau tidak ditautkan sama sekali. Jangan tautkan ke kelas `publish` yang dipakai siswa asli, karena nama teacher uji akan tampil di daftar pengajar kelas itu.

Persiapan di server:
- [ ] Backup DB sebelum akun dibuat & sebelum pengujian dimulai:
  ```bash
  sudo -u postgres pg_dump -Fc arabic_go > /root/backup/arabic_go_pre-sectest_$(date +%F).dump && chmod 600 /root/backup/arabic_go_pre-sectest_*.dump && ls -lh /root/backup/
  ```
- [ ] Catat `max(id_user)` saat ini (batas untuk cleanup di 8.9).

**Selesai bila**: semua keputusan di atas terjawab dan file backup ada (ukuran ~3 MB seperti backup 2026-11-09).

---

### 8.2 — Cek Read-Only di Server
**Tujuan**: memastikan asumsi di bagian "Fakta Sistem" juga berlaku di DB & kode production. Tidak ada perubahan data.

Perintah (pengguna jalankan, tempel output-nya):
```bash
# 1. Distribusi role di prod
sudo -u postgres psql arabic_go -c "select type, sub_type, count(*) from \"user\" group by 1,2 order by 1;"

# 2. Pastikan email/username uji belum dipakai (sesuaikan pola dengan keputusan 8.1)
sudo -u postgres psql arabic_go -c "select id_user, email, username, type from \"user\" where email ilike '%sectest%' or username ilike 'sectest%';"

# 3. Role mana yang boleh login ke admin panel CodeIgniter
grep -n "type\|password_verify\|set_userdata" /var/www/admin.arabic-go.com/application/controllers/Login.php
grep -rn "superadmin\|'teacher'" /var/www/admin.arabic-go.com/application/controllers | head -40

# 4. Kode API yang live (folder l13) memang cocok dengan lokal untuk login & role
cd /var/www/api.arabic-go.com-l13 && git log --oneline -1 && grep -n "'admin'\|superadmin" app/Http/Controllers/API/QuizController.php
```

Yang dianalisis Claude:
- Nilai role sama (`student`/`teacher`/`superadmin`)?
- Admin panel: apakah `teacher` boleh login (dengan menu terbatas) atau hanya `superadmin`? Ini menentukan apa yang bisa diuji tester dengan akun teacher.
- Tidak ada akun `sectest` yang bentrok.

**Selesai bila**: role & aturan login admin panel terkonfirmasi, dan 8.3–8.5 disesuaikan bila ada perbedaan.

---

### 8.3 — Buat 2 Akun Student
**Spesifikasi akun**:

| Field | Student 1 | Student 2 |
|---|---|---|
| `name` | `SECTEST Student 1` | `SECTEST Student 2` |
| `username` | `sectest_student1` | `sectest_student2` |
| `email` | sesuai keputusan 8.1 | sesuai keputusan 8.1 |
| `type` | `student` | `student` |
| `email_verified_at` | epoch saat dibuat | epoch saat dibuat |
| `api_token` | `hash('sha256', Str::random(60))` | idem |
| `password` | acak 16+ karakter, bcrypt | idem |
| `about` | `SECURITY TEST ACCOUNT - nonaktifkan setelah <tanggal selesai>` | idem |

Tambahan: enroll kedua student ke kelas gratis yang dipilih di 8.1 (via logika `ClassService::enrollClass`, bukan insert manual, supaya `class_student` dan `expired_at` terisi benar).

**Skrip sudah dibuat (2026-11-21)**: [.claude/sectest/create_sectest_accounts.php](../sectest/create_sectest_accounts.php). Satu skrip untuk 8.3–8.5 sekaligus. Diuji di DB lokal: dry-run, apply dengan enroll ke kelas 3, login API 200, penolakan bila dijalankan dua kali. Akun uji lokal sudah dihapus lagi.
```bash
# upload file ke /root/sectest/ (SFTP MobaXterm), lalu di server:
php8.4 /root/sectest/create_sectest_accounts.php                    # dry run, tidak menulis apa pun
SECTEST_CLASS=3 php8.4 /root/sectest/create_sectest_accounts.php --apply   # buat akun + enroll student ke kelas 3
```

**Spesifikasi skrip**:
- Satu skrip PHP idempoten `/root/sectest/create_sectest_accounts.php` yang mem-bootstrap Laravel dari `/var/www/api.arabic-go.com-l13` dan dijalankan dengan `php8.4`. Skrip yang sama dipakai untuk 8.4 & 8.5 (parameter role).
- Password dibuat acak **di dalam skrip** dan dicetak **sekali** ke layar. Tidak ditulis di argumen command line (tidak masuk shell history) dan tidak disimpan di file.
- Skrip menolak jalan bila email/username sudah ada (tidak menimpa akun).
- Bungkus dalam `DB::transaction`.
- ⛔ Jangan pakai `artisan migrate` / `db:seed` (lihat aturan never-run-migrate).

**Selesai bila**: 2 baris `type='student'` baru ada dan terverifikasi, masing-masing ter-enroll ke kelas uji.

---

### 8.4 — Buat 2 Akun Teacher
Spesifikasi sama dengan 8.3, kecuali: `name` `SECTEST Teacher 1/2`, `username` `sectest_teacher1/2`, `type` `teacher`.

Tambahan (sesuai keputusan 8.1):
- Bila dipilih: insert `class_lecture` (`id_user` teacher uji, `id_class` kelas `draft` uji). Cek dulu nilai `type`/`status` yang dipakai baris `class_lecture` yang sudah ada di prod, lalu tiru.
- Teacher 1 & 2 sebaiknya ditautkan ke kelas yang **sama**, agar tester bisa menguji apakah teacher A bisa mengubah materi/nilai milik teacher B.

**Selesai bila**: 2 akun teacher ada. Bila ditautkan, `class_lecture` mengarah ke kelas uji (bukan kelas publik).

---

### 8.5 — Buat 2 Akun Admin (`superadmin`)
Spesifikasi sama dengan 8.3, kecuali: `name` `SECTEST Admin 1/2`, `username` `sectest_admin1/2`, `type` **`superadmin`**.

Catatan risiko:
- Akun `superadmin` punya akses penuh ke admin panel (hapus kelas, user, dsb.) di **data production**. Wajib ada backup 8.1 dan Rules of Engagement 8.7 sebelum akun ini diserahkan.
- Bila hasil 8.2 menunjukkan admin panel memakai mekanisme lain (mis. tabel `admin` legacy, yang sudah dinetralkan 2026-11-09), sesuaikan dulu. Jangan menghidupkan lagi tabel `admin` legacy.

**Selesai bila**: 2 akun `superadmin` ada dan bisa login ke admin panel (diuji di 8.6).

---

### 8.6 — Verifikasi di Server
**Tujuan**: membuktikan keenam akun bekerja, sesuai permintaan "cek di server".

```bash
# 1. Data akun
sudo -u postgres psql arabic_go -c "select id_user, name, username, email, type, email_verified_at is not null as verified, api_token is not null as has_token, left(password,4) as hash_prefix from \"user\" where username like 'sectest_%' order by type, username;"

# 2. Enrollment student & tautan teacher
sudo -u postgres psql arabic_go -c "select cs.id_user, u.username, cs.id_class, cs.expired_at from class_student cs join \"user\" u using(id_user) where u.username like 'sectest_%';"
sudo -u postgres psql arabic_go -c "select cl.id_user, u.username, cl.id_class, c.status from class_lecture cl join \"user\" u using(id_user) join class c using(id_class) where u.username like 'sectest_%';"

# 3. Login API per akun (password diketik saat prompt, tidak masuk history)
read -rp "username: " U; read -rsp "password: " PW; echo
curl -s -X POST https://api.arabic-go.com/login -H 'Accept: application/json' --data-urlencode "username=$U" --data-urlencode "password=$PW" | head -c 300; echo
unset PW
```
- [ ] Hasil 1: 6 baris, semua `verified = t`, `has_token = t`, `hash_prefix = $2y$`.
- [ ] Hasil 3: keenam akun mendapat HTTP 200 + `api_token`. Endpoint `POST /login` menerima `username` atau `email` ([LoginController.php:30](../../app/Http/Controllers/API/LoginController.php#L30)). Endpoint ini memakai `throttle:login`: bila muncul 429, tunggu satu menit lalu lanjutkan.
- [ ] Login manual ke `admin.arabic-go.com` dengan akun admin (dan teacher, bila 8.2 menyatakan teacher boleh login).
- [ ] Login manual ke `arabic-go.com` dengan akun student, lalu buka kelas uji.
- [ ] `tail -n 50 /var/www/api.arabic-go.com-l13/storage/logs/laravel.log`: tidak ada error baru.

**Selesai bila**: semua checklist hijau. Isi tabel ID akun di bagian "Catatan Eksekusi" di bawah.

---

### 8.7 — Serah Terima Kredensial & Rules of Engagement
- [ ] Kirim **username/email** dan **password** lewat kanal terpisah (mis. username via email, password via WhatsApp/password manager). Jangan kirim keduanya dalam satu pesan.
- [ ] Sertakan dokumen singkat Rules of Engagement: scope domain, jadwal, larangan (dari 8.1), kontak darurat bila tester menemukan celah kritis atau tidak sengaja merusak data, dan permintaan laporan temuan (endpoint, langkah reproduksi, dampak).
- [ ] Minta tester **tidak** mempublikasikan temuan sebelum diperbaiki.
- [ ] Minta IP publik tester bila belum ada.

---

### 8.8 — Monitoring Selama Pengujian
- [ ] Pantau `laravel.log` dan nginx access log berdasarkan IP tester:
  ```bash
  grep "<IP_TESTER>" /var/log/nginx/access.log | awk '{print $7}' | sort | uniq -c | sort -rn | head -30
  tail -f /var/www/api.arabic-go.com-l13/storage/logs/laravel.log
  ```
- [ ] Rotasi log nginx saat ini hanya 14 hari. Bila pengujian lebih lama, salin log harian ke `/root/backup/sectest-logs/` agar bukti tidak hilang.
- [ ] Bila ada lonjakan error 500 atau perubahan data mencurigakan pada user asli: hentikan pengujian, bandingkan dengan backup 8.1.

---

### 8.9 — Cleanup Setelah Pengujian
**Pendekatan**: **nonaktifkan, jangan hapus**. `DELETE` pada `user` berantai (`ON DELETE CASCADE`) ke banyak tabel, sementara `class_discussion` dan `discussion_view` tidak punya cascade dan akan memblokir penghapusan.

- [ ] Netralkan password (hash tidak valid) + rotasi `api_token` + `email_verified_at = NULL` untuk 6 akun `sectest_%`.
- [ ] Hapus `class_lecture` teacher uji dan, bila kelas uji dibuat khusus, set kelasnya tetap `draft`.
- [ ] Inventaris data yang dibuat tester (komentar, diskusi, upload proyek, avatar) dengan query berdasarkan `id_user` akun uji, lalu putuskan apakah dihapus.
- [ ] Cek file upload aneh dari tester di `public/user-profile`, `public/project_user`, `storage/app/public`.
- [ ] Verifikasi: login API keenam akun gagal (403).

**Selesai bila**: tidak ada akun uji yang bisa login dan data uji sudah diinventaris.

---

## ✅ Kriteria Keberhasilan (Acceptance Criteria)
1. Ada tepat 6 akun `sectest_*` di DB production: 2 `student`, 2 `teacher`, 2 `superadmin`, semuanya terverifikasi dan punya `api_token` unik.
2. Keenam akun bisa login di server (API + frontend/admin panel sesuai role), dibuktikan dengan output 8.6.
3. Backup DB sebelum pengujian tersedia di `/root/backup/`.
4. Kredensial diserahkan lewat kanal terpisah bersama Rules of Engagement.
5. Setelah pengujian, akun dinonaktifkan (8.9).

---

## 🗒️ Catatan Eksekusi
- 2026-11-21: backup `/root/backup/arabic_go_pre-sectest_2026-11-21.dump` (perlu dicek ukurannya), `max(id_user)` sebelum = **801**. Akun dibuat dengan `--apply`, id_user **802–807**, student ter-enroll ke kelas 3.
- 2026-11-21: keputusan pengguna, password keenam akun diganti manual menjadi **satu password yang sama** (≥12 karakter, tidak dicatat di sini). Risiko yang diterima: bila satu password bocor, akun admin uji ikut terbuka. Wajib dinetralkan di 8.9 setelah pengujian selesai.
- 2026-11-21: **bug ditemukan**: halaman profile (`/student/setting`) crash untuk akun uji karena skrip tidak mengisi `avatar_original` (NULL), sedangkan `Setting-content.svelte:591` memanggil `profile.includes("user.png")`. Di dump lokal ada 3 user asli yang juga NULL. Perbaikan: data diisi `user.png` lewat SQL di server; kode backend (`UserService::getUserProfile` + login `img` fallback ke `user.png`) dan frontend (null guard) sudah di-stage; skrip diperbarui agar mengisi `avatar_original = 'user.png'`.
- 2026-11-21: atas permintaan pengguna, role 2 akun pribadi Riska ditukar (di luar akun `sectest_*`, **tidak ikut cleanup 8.9**): id **796** `riskaanajani7319@gmail.com` superadmin → **teacher** (diverifikasi, nama → "Riska (Tester - Teacher)"); id **788** `riskaanjani1507@gmail.com` student → **superadmin**. Terverifikasi `UPDATE 1` ×2. Catatan: 796 akan tampil di halaman Mentor publik (filter hanya menyembunyikan `sectest_*`).
- 2026-11-21: **8.2 terjawab** dari source admin (disalin ke `www/admin.arabic-go.com`, commit `f3d4f8e`, `application/controllers/Login.php`): admin panel menerima role **`teacher` dan `superadmin`**. Ada dua cara login: (1) tombol Google, yang mencocokkan **email** akun Google dengan `user.email`; (2) form **username** + password (`password_verify`) + reCAPTCHA. Form ini **tidak menerima email**. Akun tanpa `username` (mis. 788) hanya bisa masuk lewat Google. Akun `sectest_*` login admin dengan username-nya.
- 2026-11-21: `UserService::getMentors()` sekarang menyembunyikan username `sectest_*` dari halaman Mentor (staged, belum deploy). Sampai deploy, SECTEST Teacher 1/2 masih tampil publik.

| Role | Username | id_user | Kelas / Tautan | Dibuat | Dinonaktifkan |
|---|---|---|---|---|---|
| student | sectest_student1 | 802 | kelas 3 | 2026-11-21 | – |
| student | sectest_student2 | 803 | kelas 3 | 2026-11-21 | – |
| teacher | sectest_teacher1 | 804 | – | 2026-11-21 | – |
| teacher | sectest_teacher2 | 805 | – | 2026-11-21 | – |
| superadmin | sectest_admin1 | 806 | – | 2026-11-21 | – |
| superadmin | sectest_admin2 | 807 | – | 2026-11-21 | – |

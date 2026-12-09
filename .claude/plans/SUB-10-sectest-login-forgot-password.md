# Sub-Plan 10: Perbaikan Temuan Tim Security Testing (Lupa Password & Login Admin)

- **ID Plan**: SUB-10
- **Sumber**: laporan tim security testing, 2026-12-08
- **Terkait**: [SUB-08](SUB-08-security-testing-accounts.md) (akun `sectest_*`, id 802–807)
- **Eksekusi**: perubahan kode dikerjakan lokal lalu di-stage. Pengguna commit & push sendiri. Langkah di server dijalankan pengguna. ⛔ Tanpa `artisan migrate` dan tanpa perubahan skema DB.
- **Status** (2026-12-08): ✅ A & B selesai dan **DEPLOY ke prod**: API `8cc8ccd`, admin `afe4bfb`. Verifikasi curl prod: email terdaftar & tidak terdaftar sama-sama HTTP 200 dengan body identik, tanpa error baru di laravel.log. Login admin via email dikonfirmasi berhasil oleh pengguna. Sisa: uji manual reset end-to-end di browser. **C selesai**: penyebab temuan 1 = tester login memakai email di form admin yang dulu hanya menerima username (teratasi oleh B).
  - A: `ForgotPasswordTest` 9/9; full suite 788 passed, 2 failed (`LegacyApiContractTest` Google OAuth callback, `Undefined array key "code"`, sudah gagal sebelum SUB-10 dan tidak terkait).
  - B: diuji di lokal (PHP built-in server + DB lokal, akun `tmp_sub10_*` sudah dihapus, override config sementara sudah dihapus): username, email, email KAPITAL → dashboard; password salah / email & username tak dikenal / email ambigu / input array / input aneh → pesan sama "Username/email atau password salah"; email student → "You do not have access to the system".

## Laporan
1. Tidak bisa login dengan akun **Admin** dan **Teacher** yang diberikan. (✅ Penyebab: login memakai email di form yang dulu hanya menerima username. Lihat bagian C.)
2. Fitur **Lupa Password** (akun Student) error.
3. `POST /forgot-password`: email **terdaftar → HTTP 500**, email **tidak terdaftar → HTTP 200**.

Permintaan tambahan pengguna (2026-12-08): **login admin panel bisa memakai email**, tidak hanya username.

---

## A. Lupa Password (temuan 2 & 3), repo `esyakl-backend`

### Akar masalah (terkonfirmasi dengan reproduksi lokal 2026-12-08)
```
test@mail.test        => 500  SQLSTATE[42703]: column "expired_at" of relation "forgot_password" does not exist
nobody-xyz@mail.test  => 200  "If this email exists, a password reset link will be sent."
```
- `UserService::generateForgotPasswordMail()` ([app/Services/UserService.php:666](../../app/Services/UserService.php#L666)) menulis kolom `expired_at`, dan `setNewPassword()` ([:707](../../app/Services/UserService.php#L707)) memfilternya. Kolom itu **tidak ada** di tabel prod `forgot_password` (`id_forgot_password, id_user, token, created_at, updated_at`). Unit test lama lolos karena memakai mock.
- Email tak terdaftar keluar lebih awal sebelum menyentuh tabel, sehingga hanya email terdaftar yang 500. Perbedaan ini = **user enumeration**.
- Temuan tambahan dari membaca kode: `ProfileController` meneruskan `$request->input()` apa adanya ke parameter bertipe `string`. Request tanpa `email`/`password` atau berisi array → `TypeError` → 500.

### Perubahan
| # | File | Perubahan |
|---|---|---|
| A1 | `app/Services/UserService.php` `generateForgotPasswordMail()` | Hapus penulisan `expired_at` (masa berlaku dihitung dari `created_at` yang terisi otomatis, epoch). Pencarian email: `trim`, cocok persis dulu; bila tidak ketemu, cocokkan tanpa peka huruf besar/kecil **hanya bila hasilnya tepat 1 akun** (ada 5 pasang email student kembar beda kapital, mis. `nisapku7@` / `Nisapku7@`, jadi token tidak boleh jatuh ke akun yang salah). Bungkus simpan-token dengan `try/catch`: error dicatat ke log, respons tetap 200 generik. Kirim email **setelah respons dikirim** (`dispatch(...)->afterResponse()`) agar waktu respons email terdaftar & tidak terdaftar sama. |
| A2 | `app/Services/UserService.php` `setNewPassword()` | Cek kedaluwarsa: `created_at > now − PASSWORD_RESET_EXPIRY` (default 30 menit). Ganti password + hapus token dalam satu transaksi DB. Pesan & kode respons tidak berubah (frontend tidak perlu diubah). |
| A3 | `app/Http/Controllers/API/ProfileController.php` | `POST /forgot-password`: `email` kosong / bukan string / format salah → 422 (tidak membocorkan terdaftar atau tidak). `POST /forgot-password/{token}`: `password` kosong / bukan string → 422. |
| A4 | `app/Models/ForgotPassword.php` | Hapus `expired_at` dari `$fillable`. |
| A5 | `tests/Feature/ForgotPasswordTest.php` (baru) | Memakai skema asli `arabic_go_test` (bukan mock), `DatabaseTransactions` + `Mail::fake`. Kasus: terdaftar → 200 + 1 token + 1 email; tak terdaftar → 200 dengan body **identik** + 0 email; email huruf besar dikenali; email kosong/array → 422; token valid → password berubah + token terhapus; token > 30 menit → 401; token dipakai ulang → 401; password kosong/< 8 karakter → 422. |
| A6 | — | Jalankan seluruh test suite (`APP_CONFIG_CACHE=bootstrap/cache/__none_config.php APP_ROUTES_CACHE=bootstrap/cache/__none_routes.php php artisan test`) dan laporkan hasilnya. Stage, tanpa commit. |

### Sudah diverifikasi sebelum implementasi (2026-12-08)
- `expired_at` hanya dipakai di 2 tempat di `UserService` (tidak ada kode lain/admin panel yang memakainya).
- Template `mail/forgot-password.blade.php` ter-render tanpa error (variabel `content`, `link`).
- `dispatch(closure)->afterResponse()` baru berjalan saat `terminate` (diuji lokal, `QUEUE_CONNECTION=sync`). Di php-fpm, Symfony `Response::send()` memanggil `fastcgi_finish_request()`, jadi email dikirim setelah respons sampai ke klien.
- Frontend (`Sign-in-content.svelte`) menganggap sukses bila `code == 200`. Respons 200 generik tetap menampilkan "cek email". Input kosong/tanpa `@` sudah ditahan di frontend sebelum request, jadi 422 baru hanya terlihat oleh pemanggil API langsung.
- Unit test lama `ProfileControllerTest` (mock service, termasuk cabang 404) tetap valid. Cabang 404 di controller dipertahankan walau service sekarang selalu sukses.
- Throttle `password-reset`: 3 request/menit per IP (bukan 3 per 5 menit). Tester bisa kena 429 bila mengulang cepat; ini perilaku yang benar.

### Hasil cek di server (2026-12-08)
- `laravel.log` prod: **36 error** `column "expired_at" of relation "forgot_password" does not exist` → akar masalah terkonfirmasi di prod.
- SMTP prod: `smtp.gmail.com:587` TLS, user & from `ido24si@mahasiswa.pcr.ac.id`. Satu-satunya error email di log: 2026-11-16 "An email must have a From header" (sebelum `MAIL_FROM` diisi). Sejak itu tidak ada error pengiriman, jadi SMTP dianggap berfungsi. Tidak perlu setup SMTP untuk SUB-10.
- Versi kode prod = lokal: API `8dd3622`, admin `b7e0046`.

### Di luar cakupan A, tapi perlu dicek
- Akun `sectest_*` memakai email `@mail.test` yang tidak bisa menerima email. Untuk uji end-to-end, tester butuh akun student dengan email asli.

### Deploy (pengguna)
```bash
cd /var/www/api.arabic-go.com-l13 && git pull && php8.4 artisan config:cache && php8.4 artisan route:cache && sudo systemctl reload php8.4-fpm
php8.4 artisan config:show mail.default
```
Verifikasi: `curl` ke `/forgot-password` dengan email terdaftar & tidak terdaftar → keduanya 200 dengan body sama; `laravel.log` bersih.

---

## B. Login admin panel dengan email, repo `admin.arabic-go.com`

### Kondisi sekarang
`Login::check()` ([application/controllers/Login.php](../../../admin.arabic-go.com/application/controllers/Login.php)) hanya mencari `username` (cocok persis). Form di `application/views/login.php` berlabel "Username". Akun staff tanpa username hanya bisa masuk lewat Google.

### Data (dump lokal 2026-12-08)
- Staff: teacher 5 (1 tanpa username, 3 tanpa password), superadmin 12 (4 tanpa username, 9 tanpa password). Akun tanpa password tetap hanya bisa lewat Google; `password_verify` gagal → pesan error generik.
- Ada 5 pasang email **kembar beda huruf besar/kecil** (mis. `nisapku7@` / `Nisapku7@`), semuanya **student**. Tidak ada username yang berisi `@`, dan tidak ada username yang sama dengan email user lain.
- Username kembar beda huruf besar/kecil: `asmarini` (teacher 781) vs `Asmarini` (student 193), `Fisioterapi` ×2. Karena itu pencarian **username tetap cocok persis** seperti sekarang.

### Perubahan
| # | File | Perubahan |
|---|---|---|
| B1 | `application/controllers/Login.php` `check()` | Input mengandung `@` → cari berdasarkan `LOWER(email) = LOWER(input)`. Login hanya diterima bila hasilnya **tepat 1 baris**; bila 0 atau >1 → gagal dengan pesan generik. Tanpa `@` → cari `username` persis (perilaku lama). Sisanya tetap: `password_verify`, hanya `teacher`/`superadmin`, data session sama. |
| B2 | `application/controllers/Login.php` `check()` | **Samakan pesan gagal**: "You don't have an account" dan "Password does not match" diganti satu pesan "Username/email atau password salah". Tanpa ini, fitur email membuka enumeration email staff di admin panel. |
| B3 | `application/controllers/Login.php` `check()` | Cek `is_array` pada input mentah **sebelum** `clean_post()`. Sekarang `clean_post()` memanggil `strip_tags()` lebih dulu, jadi input array → `TypeError` di PHP 8. |
| B4 | `application/views/login.php` | Placeholder "Username" → "Username atau Email"; pesan validasi JS "Username and password are required" → "Username/email and password are required". Nama field tetap `username` (tidak mengubah form/JS lain). |

Diverifikasi: CodeIgniter 3 tidak meng-escape kunci yang berisi tanda kurung (`DB_driver.php:1838`), jadi `where('LOWER(email)', strtolower($input))` aman: nilainya tetap di-escape. Pola yang sama sudah dipakai di `Md_user::getSearch()`. Repo admin lokal sinkron dengan `origin/main` (`b7e0046`).

Yang **tidak** diubah: login Google, reCAPTCHA, aturan role, `clean_post()` (catatan: helper ini juga menjalankan `strip_tags` pada password, sehingga password berisi `<...>` terpotong; ini perilaku lama, dicatat saja).

### Uji (manual di lokal `admin.arabic-go.com.test`, captcha di-bypass untuk domain `.test`)
1. Username teacher + password benar → masuk dashboard (regresi).
2. Email teacher (huruf asli) + password benar → masuk.
3. Email superadmin dengan HURUF BESAR + password benar → masuk.
4. Email benar + password salah, dan email tidak terdaftar → **pesan yang sama**.
5. Email student + password benar → "You do not have access to the system".
6. Email salah satu pasangan student kembar → ditolak (tidak ambigu).
7. Input `username[]=x` (array) → kembali ke halaman login, bukan 500.

### Deploy (pengguna)
```bash
cd /var/www/admin.arabic-go.com && git pull
```
(CI tidak punya cache config. Bila memakai OPcache dengan `validate_timestamps=0`, reload `php8.1-fpm`.) Lalu ulangi uji 2–4 di `https://admin.arabic-go.com`.

---

## C. Login Admin & Teacher gagal (temuan 1), ✅ SELESAI
**Penyebab terkonfirmasi (2026-12-08)**: tester login di admin panel memakai **email**, padahal form lama hanya menerima username ("You don't have an account"). Teratasi oleh B (deploy `afe4bfb`); login dengan email dikonfirmasi berhasil.

Catatan awal (sebelum konfirmasi), kemungkinan penyebab dari kode: tester mengisi email di form admin (B1 di atas mengatasi ini), tester memakai tombol Google dengan email `@mail.test`, reCAPTCHA gagal karena lewat proxy/Burp, login di arabic-go.com (bukan admin panel), atau password/akun berubah. Butuh dari tester: URL, identifier, pesan error persis. Cek DB read-only:
```bash
sudo -u postgres psql arabic_go -c "select id_user, username, email, type, email_verified_at is not null as verified, left(password,4) as hash, length(password) as len from \"user\" where username like 'sectest_%' order by id_user;"
```

## D. Temuan sampingan (dicatat, bukan blocker)
- `admin.arabic-go.com/application/config/database.php` menyimpan **password DB production** (`esyakl_dba`) di repo. Pindahkan ke env lalu ganti password DB.
- `admin.arabic-go.com/application/config/recaptcha.php` dan fallback di `Googlefunction.php` menyimpan **secret key** di repo. Pindahkan ke env lalu rotasi setelah pengujian.

## Urutan kerja (setelah disetujui)
1. A1–A6 (backend) → stage.
2. B1–B4 (admin panel) → uji lokal → stage.
3. Pengguna commit & push kedua repo, deploy, verifikasi di prod, lalu kabari tester.

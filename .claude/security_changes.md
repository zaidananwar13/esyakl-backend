# Perubahan Keamanan — E-Syakl Backend

Tanggal: 2026-11-06 · Branch: `upgrade/laravel-13` (belum di-commit)

Dokumen ini menjelaskan setiap celah keamanan yang ditemukan, bukti temuannya, perbaikan yang
diterapkan, dan cara memverifikasinya. Semua temuan diuji langsung dengan request HTTP ke salinan
lokal database produksi (`arabic_go`) dan dibandingkan dengan kode Laravel 8 asli (`main`).

Daftar lengkap semua file yang berubah (termasuk upgrade): [file_changes.md](file_changes.md).
Langkah deploy ke server: [server_upgrade_runbook.md](server_upgrade_runbook.md).

---

## Ringkasan

| # | Tingkat | Celah | File utama |
| :-: | :--- | :--- | :--- |
| S1 | 🔴 Kritis | Data pribadi semua user bisa diambil tanpa login | `routes/api.php` |
| S2 | 🔴 Kritis | Kelas premium bisa didapat tanpa membayar | `app/Services/PaymentService.php` |
| S3 | 🟠 Tinggi | Request dengan token Bearer dijalankan sebagai akun staf | `app/Http/Middleware/CheckApiToken.php` |
| S4 | 🟠 Tinggi | Kunci jawaban kuis bocor lewat endpoint publik | `app/Services/QuizService.php` |
| S5 | 🟠 Tinggi | Pengecekan admin `freekey` bisa lolos tanpa token | `app/Http/Controllers/API/QuizController.php` |
| S6 | 🟡 Sedang | CORS terbuka untuk semua domain (`*`) | `public/index.php`, `config/cors.php` |
| S7 | 🟡 Sedang | Security headers tidak pernah aktif | `app/Http/Kernel.php` |
| S8 | 🟢 Rendah | Endpoint publik yang memantulkan input dan selalu error | `routes/api.php` |
| S9 | 🟢 Rendah | Test bisa menghapus/menyentuh database asli | `phpunit.xml` |

Hasil akhir: semua endpoint yang bocor ditutup, 11 test regresi keamanan baru lulus, `composer audit`
tidak menemukan kerentanan pada dependensi.

---

## S1 — Data pribadi semua user bisa diambil tanpa login 🔴

**Masalah.** `GET /getusertoken` dan `GET /v2/getusertoken` berada di luar middleware autentikasi
dan memanggil `UserController@index` → `UserService::getAllUsers()` → `User::all()->toArray()`.

**Dampak.** Siapa pun bisa mengunduh data **720 user**: email, nomor HP, alamat, kota, region,
tanggal lahir, kode pos, pekerjaan. (`api_token` dan `password` tidak ikut karena ada di
`User::$hidden`.) Ini termasuk data pribadi menurut UU PDP.

**Bukti (sebelum).** `curl http://esyakl-backend.test/getusertoken` → HTTP 200, 720 objek user.

**Perbaikan.** Kedua rute dihapus dari [routes/api.php](../routes/api.php) (diganti komentar
penjelasan). `UserController@index` tidak lagi bisa diakses lewat HTTP.

**Verifikasi.** Kedua URL → HTTP 404. Test: `user_dump_and_debug_routes_are_not_registered`.

**Tindak lanjut di server.** Periksa access log nginx apakah endpoint ini pernah diakses pihak luar
(perintah ada di runbook bagian 8).

---

## S2 — Kelas premium bisa didapat tanpa membayar 🔴

**Masalah.** `POST /v2/finish-payment` → `PaymentService::handlePayment()` menerima `order_id`,
`gross_amount`, `payment_type`, dan `transaction_time` dari klien, langsung meng-update
`user_purchase`, lalu `KelasController::authPremiumKelas()` mendaftarkan user ke kelas premium.
**Tidak ada pengecekan ke Midtrans sama sekali.** (Roadmap lama menyebut ada `verifySignature`
SHA-512 — fungsi itu tidak pernah ada di kode.)

**Dampak.** User yang login bisa mengirim klaim "sudah bayar" palsu dan mendapat akses kelas
berbayar; nominal pembayaran yang tercatat juga dari klien.

**Perbaikan** di [app/Services/PaymentService.php](../app/Services/PaymentService.php):

1. `order_id` wajib berformat `<angka>$<angka>` (`ctype_digit`), selain itu ditolak (400).
2. Satu `order_id` hanya boleh membuka satu pembelian — jika sudah dipakai user/kelas lain, ditolak (409).
3. Metode baru `verifyTransaction()` menanyakan status transaksi **langsung ke Midtrans**
   (`Midtrans\Transaction::status`, server-to-server). Dianggap lunas hanya jika:
   - `transaction_status = settlement`, atau
   - `transaction_status = capture` **dan** `fraud_status = accept`,
   - dan `order_id` dari Midtrans sama persis dengan yang diminta.
4. `payment_method`, `value`, dan waktu transaksi diambil dari **respons Midtrans**, bukan dari klien.
5. Jika `MIDTRANS_SERVER_KEY` kosong → ditolak (503). Jika Midtrans tidak bisa dihubungi → ditolak (402)
   dan error dicatat lewat `report()`. Gagal = aman (fail-closed).
6. Pemanggilan Midtrans dipisah ke `fetchTransactionStatus()` agar bisa di-stub di test.

Ringkas alurnya:

```php
// handlePayment()
validasi format order_id         -> 400
order_id sudah dipakai?          -> 409
$this->verifyTransaction($id)    -> 402 / 503 jika belum lunas / gagal
update user_purchase dengan data dari Midtrans
```

**Kompatibilitas.** Frontend tidak perlu diubah — tetap mengirim `order_id` setelah Snap sukses.
Server **wajib** mengisi `MIDTRANS_SERVER_KEY` di `.env`.

**Verifikasi.** Klaim palsu ke `/v2/finish-payment` ditolak. 8 test di
`tests/Unit/Security/SecurityRegressionTest.php` (pending, fraud challenge, order berbeda,
Midtrans tidak terjangkau, gateway tidak dikonfigurasi, format order_id ilegal, settlement diterima,
klaim palsu tidak sampai ke update DB).

**Catatan.** Di DB produksi baru ada 1 transaksi dan kelas berbayar hanya "Test Class" &
"Untitled Class 1" (Rp1.000), jadi dampak historisnya kecil — tetapi celah ini harus tertutup
sebelum fitur berbayar dipakai.

---

## S3 — Request dengan token Bearer dijalankan sebagai akun staf 🟠

**Masalah.** Middleware `CheckApiToken` menerima token dari header `Authorization: Bearer ...`
**atau** dari input `api_token`. Tetapi 59 tempat di controller/service mencari user lagi dengan:

```php
User::where('api_token', $request->input('api_token'))->first();
```

Jika klien hanya mengirim header Bearer, `input('api_token')` bernilai `null`, dan Eloquent
mengubah `where('api_token', null)` menjadi `WHERE api_token IS NULL`. Di DB produksi ada
**12 akun staf** (4 teacher, 8 superadmin) dengan `api_token` NULL — query mengembalikan salah satunya.

**Dampak.** Request user biasa dieksekusi atas nama akun staf. Terbukti pada kode Laravel 8 asli:
dengan header Bearer, `progress` dan `class/checkout-info` mengembalikan 200 untuk akun yang salah,
sementara `profile`, `my-class`, `certificate` gagal 401/403.

**Perbaikan** di [app/Http/Middleware/CheckApiToken.php](../app/Http/Middleware/CheckApiToken.php):
setelah token terverifikasi, middleware menyuntikkan token itu ke request sehingga semua controller
di belakangnya selalu melihat token yang benar:

```php
$request->merge([
    'api_token' => $token,          // token yang sudah diverifikasi
    'authenticated_user' => $user,
]);
```

Satu perubahan ini menutup semua rute yang berada di grup `checkapitoken` tanpa mengubah 59 lokasi.

**Pertahanan berlapis (dijalankan di server).** SQL di runbook bagian 5 mengisi `api_token` acak
untuk 12 akun staf sehingga `IS NULL` tidak lagi cocok dengan siapa pun.

**Verifikasi.** `/v2/profile` dengan header Bearer saja → mengembalikan user yang benar.
Test: `bearer_only_request_exposes_the_verified_token_to_controllers`.

---

## S4 — Kunci jawaban kuis bocor lewat endpoint publik 🟠

**Masalah.** `GET /v2/option/{id}` (publik) → `QuizService::getOptionById()` mengembalikan seluruh
kolom tabel `option`, termasuk `is_true`.

**Dampak.** Dengan enumerasi id 1–3357, siapa pun mendapat semua jawaban benar (1.303 opsi
`is_true = 1`) untuk kuis dan sertifikasi.

**Perbaikan** di [app/Services/QuizService.php](../app/Services/QuizService.php): query memilih kolom
secara eksplisit tanpa `is_true`:

```php
->select('id_option', 'id_question', 'option', 'image', 'order_number', 'created_at', 'updated_at')
```

**Kompatibilitas.** Jika frontend memakai `is_true` dari endpoint ini, tampilan itu akan berubah —
penilaian tetap dilakukan di server (`quiz/submit`).

**Verifikasi.** `/v2/option/570` tidak lagi berisi `is_true`. Test:
`public_option_endpoint_does_not_expose_the_answer_key`.

---

## S5 — Pengecekan admin `freekey` bisa lolos tanpa token 🟠

**Masalah.** `GET /v2/quiz-key` (publik) mengecek admin dengan
`User::where('api_token', $request->input('api_token'))` — tanpa token, ini menjadi `IS NULL`
dan mengembalikan akun staf. Saat ini tidak tereksploitasi hanya karena pengecekannya
`type !== 'admin'` sementara tipe di DB adalah `superadmin`. Jika suatu saat diubah ke `superadmin`,
siapa pun tanpa token akan lolos sebagai superadmin.

**Perbaikan** di [app/Http/Controllers/API/QuizController.php](../app/Http/Controllers/API/QuizController.php):
token diambil dari Bearer atau input, dan query hanya dijalankan jika token berupa string tidak kosong.

---

## S6 — CORS terbuka untuk semua domain 🟡

**Masalah.**
- [public/index.php](../public/index.php) mengirim `Access-Control-Allow-Origin: *` secara manual
  di baris pertama — API bisa dipanggil dari website mana pun.
- [config/cors.php](../config/cors.php) hanya berlaku untuk path `api/*`, padahal rute API tidak
  memakai prefix `/api`, sehingga CORS bawaan Laravel tidak pernah aktif.

**Perbaikan.**
- Header manual di `public/index.php` dihapus.
- `config/cors.php`: `paths => ['*']`, dan `allowed_origins` dibaca dari ENV `CORS_ALLOWED_ORIGINS`
  (dipisah koma). Default: `https://arabic-go.com`, `https://www.arabic-go.com`,
  `https://admin.arabic-go.com`, `http://localhost:3000`.
- CORS ditangani `Illuminate\Http\Middleware\HandleCors` (pengganti `fruitcake/laravel-cors`).
- Variabel ditambahkan ke [.env.example](../.env.example).

**Verifikasi.** Origin `https://arabic-go.com` → tepat satu header `Access-Control-Allow-Origin`.
Origin `https://evil.example` → tidak ada header (diblokir browser).

**Di server.** Hapus header `Access-Control-*` di konfigurasi nginx jika ada; kalau dobel, browser
menolak respons. Tambahkan origin lain (staging, aplikasi mobile) ke `CORS_ALLOWED_ORIGINS`.

---

## S7 — Security headers tidak pernah aktif 🟡

**Masalah.** `App\Http\Middleware\SecurityHeaders` sudah ada tetapi hanya didaftarkan sebagai alias
`security.headers` dan tidak dipakai di rute mana pun.

**Perbaikan** di [app/Http/Kernel.php](../app/Http/Kernel.php): middleware ditambahkan ke grup `api`.
Semua respons kini membawa `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
`Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, dan HSTS untuk request HTTPS.

---

## S8 — Endpoint publik yang memantulkan input 🟢

**Masalah.** `POST /notification/handle` (closure di `routes/api.php`) tanpa autentikasi, menulis
seluruh input ke tabel `notification_log` dan mengembalikan input itu apa adanya. Tabel
`notification_log` tidak ada di DB produksi, jadi setiap panggilan berakhir HTTP 500.

**Perbaikan.** Rute dihapus. Verifikasi pembayaran kini dilakukan server-to-server (S2). Bonus:
tanpa closure, `php artisan route:cache` bisa dipakai di produksi.

---

## S9 — Test bisa menyentuh database asli 🟢

**Masalah.** Di [phpunit.xml](../phpunit.xml) baris `DB_CONNECTION=sqlite` dikomentari, sehingga test
memakai DB dari `.env` (database asli). Test yang memakai `RefreshDatabase` akan menjalankan
`migrate:fresh` — **menghapus semua tabel**.

**Perbaikan.** Test dipaksa (`force="true"`) memakai database terpisah `arabic_go_test` yang hanya
berisi skema (tanpa data). Test baru juga membungkus setiap kasus dalam transaksi yang di-rollback.

---

## Bug fungsional yang berdampak pada keamanan/ketersediaan

| Masalah | Perbaikan | File |
| :--- | :--- | :--- |
| Login email & Google selalu 500: `auth()->attempt($user->toArray())` mencocokkan tanggal ISO ke kolom integer | Pemanggilan dihapus (API berbasis token, session-auth tidak dipakai) | `app/Http/Controllers/API/LoginController.php` |
| Halaman profil selalu 500: `password` (hidden) dibaca setelah `toArray()` | Dibaca dari model sebelum serialisasi | `app/Services/UserService.php` |
| `GET /project/{class}` tanpa token → TypeError 500 | Kembalikan 401; dukung Bearer | `app/Http/Controllers/API/ProjectController.php` |

---

## Test regresi keamanan

File baru: [tests/Unit/Security/SecurityRegressionTest.php](../tests/Unit/Security/SecurityRegressionTest.php) — 11 test, 22 assertion, semua lulus.

```bash
php vendor/bin/phpunit --testdox tests/Unit/Security
```

## Yang belum ditangani

- `api_token` statis, tanpa kedaluwarsa dan tanpa rotasi saat logout/ganti password.
- Rate limiter `api` memakai `->id` (kolom sebenarnya `id_user`), jadi selalu membatasi per IP.
  Jika server berada di belakang Cloudflare/proxy, atur `TrustProxies` agar IP asli terbaca.
- Endpoint publik lain yang perlu ditinjau bersama tim frontend: `v2/sample-quiz`, `project`,
  `certificate/{token}`, `register`/`registerPost` (form uji `test.register`).

# Roadmap, Audit Keamanan & Status (E-Syakl Backend)

> Diperbarui 2026-11-06. Versi sebelumnya dokumen ini mengklaim Laravel 11, 698/698 test lulus,
> verifikasi signature Midtrans, dan CORS via ENV. **Klaim itu tidak sesuai kode**: commit `init`
> masih Laravel 8, `verifySignature`/webhook tidak ada, dan CORS terbuka `*` lewat `public/index.php`.
> Status di bawah ini hasil verifikasi langsung (test + request HTTP ke salinan DB produksi).

Runbook server: [server_upgrade_runbook.md](server_upgrade_runbook.md) ·
Detail keamanan: [security_changes.md](security_changes.md) ·
Daftar perubahan per file: [file_changes.md](file_changes.md)

## 1. Status

| Komponen | Sebelum (`main`) | Sekarang (`upgrade/laravel-13`) |
| :--- | :--- | :--- |
| Laravel | 8.83.29 | **13.40.0** |
| PHP minimum | ^7.3 | **^8.4** (Symfony 8 butuh 8.4) |
| PHPUnit | 9.6 | 12.5 (304 anotasi `@test` → `#[Test]`) |
| Test | 694 test, 9 gagal | 705 test (+11 test keamanan), 9 gagal yang sama |
| `composer audit` | — | 0 advisory |
| Respons API di PHP 8.4 | penuh pesan *Deprecated* | JSON bersih |

Ke-9 test yang gagal sudah gagal sejak sebelum upgrade (ekspektasi test tidak cocok dengan kode).

## 2. Lingkungan lokal

- PostgreSQL 14.24 portable: `laragon-6.0-minimal/bin/postgresql/postgresql-14.24`, data di `laragon-6.0-minimal/data/postgresql`
  - start: `bin\pg_ctl.exe -D ..\..\..\data\postgresql -l ..\..\..\data\postgresql\postgresql.log start`
- DB `arabic_go` (restore dari `arabic_go_backup.sql`), owner `esyakl_dba`
- DB `arabic_go_test` = skema saja; `phpunit.xml` dipaksa ke DB ini agar test tidak pernah menyentuh data nyata
- `pdo_pgsql`/`pgsql` diaktifkan di kedua php.ini (backup: `php.ini.bak-before-pgsql`)
- **Jangan `php artisan migrate`**: 65 file migrasi di repo vs 51 tercatat di DB, dengan nama berbeda → 38 "Pending" yang akan membuat ulang tabel.

## 3. Temuan keamanan & perbaikan

| # | Tingkat | Temuan | Status |
| :--- | :--- | :--- | :--- |
| 1 | Kritis | `GET /getusertoken` & `/v2/getusertoken` publik: email, HP, alamat, tgl lahir 720 user | Rute dihapus |
| 2 | Kritis | `POST /v2/finish-payment` mempercayai klaim klien → kelas premium tanpa bayar | Verifikasi server-to-server `Transaction::status`, order tidak bisa dipakai ulang, nominal dari Midtrans |
| 3 | Tinggi | Token via header Bearer → controller query `api_token IS NULL` → dieksekusi sebagai akun staf (12 akun token NULL) | `CheckApiToken` menyuntikkan token terverifikasi; `freekey` menolak token kosong; SQL pengisian token di runbook |
| 4 | Tinggi | `GET /v2/option/{id}` publik membocorkan kunci jawaban (`is_true`) | Kolom tidak lagi dipilih |
| 5 | Sedang | CORS `*` hardcode di `public/index.php`; config CORS Laravel tidak pernah aktif (`api/*`) | Diatur Laravel, origin dari `CORS_ALLOWED_ORIGINS` |
| 6 | Sedang | `SecurityHeaders` hanya alias, tidak terpasang | Dipasang di grup `api` |
| 7 | Rendah | `POST /notification/handle` tanpa auth, memantulkan input, tabel tidak ada | Rute dihapus |
| 8 | Rendah | `api_token` statis tanpa kedaluwarsa/rotasi | Belum — rencana lanjutan |

Bug fungsional yang ikut diperbaiki: login email & Google selalu 500 (`auth()->attempt($user->toArray())`
mencocokkan tanggal ISO ke kolom integer), profil selalu 500 (`password` tersembunyi dibaca setelah
`toArray()`), pencarian kelas 500 (`desc` tidak di-quote), `project/{class}` TypeError tanpa token,
`diffInDays/Seconds` Carbon 3 (negatif & pecahan → status project selalu "alert").

## 4. Masalah yang sudah ada & belum diperbaiki (sama persis di L8)

Kode memakai tabel/kolom yang tidak ada di DB produksi:

- `GET /v2/silabus/{id}` → tabel `kelas_history` tidak ada
- `GET /v2/silabus/materi/{id}` → tabel `silabus_checker` tidak ada
- `POST /v2/quiz/is-clear` → kolom `id_user` tidak ada
- `GET /payment-test` → method `snapPay` tidak ada
- `PaymentController::createSnapPayment` tidak punya rute; tidak ada kode yang membuat baris `user_purchase`

Ini sinyal kuat bahwa repo lokal **berbeda** dari kode yang berjalan di server — cek langkah 0 di runbook.

## 5. Perubahan perilaku yang perlu diketahui frontend/admin

- `/getusertoken` dan `/notification/handle` → 404
- `/v2/option/{id}` tidak lagi mengirim `is_true`
- `finish-payment` butuh `MIDTRANS_SERVER_KEY` dan status `settlement`/`capture+accept` dari Midtrans
- Origin yang tidak ada di `CORS_ALLOWED_ORIGINS` diblokir browser

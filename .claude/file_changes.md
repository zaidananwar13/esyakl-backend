# Daftar Perubahan per File — E-Syakl Backend

Tanggal: 2026-11-06 · Branch: `upgrade/laravel-13` (dari `main` / commit `65275ca init`, belum di-commit)

Kategori: 🔒 keamanan · ⬆️ upgrade Laravel 8 → 13 · 🐛 perbaikan bug · 🧪 test · ⚙️ konfigurasi.
Detail tiap celah keamanan (S1–S9): [security_changes.md](security_changes.md).

Total di luar test: 17 file diubah (+176 / −70 baris, tanpa `composer.lock`), 1 file baru tidak
terlacak git. Test: 24 file diubah, 1 file baru.

---

## Kode aplikasi

| File | Kategori | Perubahan |
| :--- | :-: | :--- |
| [app/Http/Kernel.php](../app/Http/Kernel.php) | ⬆️🔒 | `\Fruitcake\Cors\HandleCors` → `\Illuminate\Http\Middleware\HandleCors`; `$routeMiddleware` → `$middlewareAliases`; `SecurityHeaders` ditambahkan ke grup `api` (S7) |
| [app/Http/Middleware/CheckApiToken.php](../app/Http/Middleware/CheckApiToken.php) | 🔒 | Token terverifikasi disuntikkan ke `api_token` request agar controller tidak pernah query `IS NULL` (S3) |
| [app/Http/Controllers/API/QuizController.php](../app/Http/Controllers/API/QuizController.php) | 🔒 | `freekey`: token dari Bearer/input, query hanya jika token tidak kosong (S5) |
| [app/Http/Controllers/API/LoginController.php](../app/Http/Controllers/API/LoginController.php) | 🐛 | Hapus `auth()->attempt($user->toArray())` di `login()` dan callback Google OAuth — penyebab login 500 |
| [app/Http/Controllers/API/ProjectController.php](../app/Http/Controllers/API/ProjectController.php) | 🐛🔒 | `projectClass`: tanpa token → 401 (sebelumnya TypeError 500); dukung header Bearer |
| [app/Services/PaymentService.php](../app/Services/PaymentService.php) | 🔒 | `handlePayment` divalidasi & diverifikasi ke Midtrans; metode baru `verifyTransaction()` dan `fetchTransactionStatus()`; import `Midtrans\Transaction`; `addDay(1)` → `addDays(1)` (S2) |
| [app/Services/QuizService.php](../app/Services/QuizService.php) | 🔒 | `getOptionById` tidak lagi memilih `is_true` (S4) |
| [app/Services/UserService.php](../app/Services/UserService.php) | 🐛⬆️ | `getUserProfile`: baca `password` sebelum `toArray()` (profil 500); 3× `diffInDays/diffInSeconds` dibuat absolut & integer (Carbon 3) — baris 170, 771, 803 |
| [app/Services/MyClassService.php](../app/Services/MyClassService.php) | ⬆️🐛 | 3× `diffInDays/diffInSeconds` dibuat absolut & integer — baris 254, 312, 348. Tanpa ini Carbon 3 menghasilkan nilai negatif/pecahan dan status project selalu "alert" |
| [app/Services/ClassService.php](../app/Services/ClassService.php) | 🐛 | Pencarian kelas: `LOWER(desc)` → `LOWER("desc")` (kata kunci SQL di PostgreSQL), `CAST(... AS CHAR)` → `AS TEXT` — baris 409–410, 432 |

## Rute & entry point

| File | Kategori | Perubahan |
| :--- | :-: | :--- |
| [routes/api.php](../routes/api.php) | 🔒 | Hapus `GET getusertoken` dan `GET v2/getusertoken` (S1); hapus closure `POST notification/handle` (S8) |
| [public/index.php](../public/index.php) | 🔒 | Hapus 3 baris `header('Access-Control-*')` yang membuka CORS untuk semua domain (S6) |

## Konfigurasi

| File | Kategori | Perubahan |
| :--- | :-: | :--- |
| [composer.json](../composer.json) | ⬆️ | `php ^8.4`, `laravel/framework ^13.0`, `laravel/sanctum ^4.0`, `barryvdh/laravel-dompdf ^3.1`, `laravel/socialite ^5.16`, `laravel/tinker ^2.10\|^3.0`, `guzzlehttp/guzzle ^7.8`, `symfony/http-client` & `symfony/mailgun-mailer ^7.4\|^8.0`; hapus `fruitcake/laravel-cors`, `facade/ignition`; dev: `phpunit ^11.5\|^12.0`, `nunomaduro/collision ^8.1`, `mockery ^1.6`, `faker ^1.23`, `sail ^1.26` |
| [composer.lock](../composer.lock) | ⬆️ | Terkunci ke Laravel 13.40.0, Sanctum 4.3.3, DomPDF 3.1.2, PHPUnit 12.5.43, Symfony 8.1 |
| [config/cors.php](../config/cors.php) | 🔒 | `paths => ['*']`; `allowed_origins` dari ENV `CORS_ALLOWED_ORIGINS` (S6) |
| [config/database.php](../config/database.php) | ⬆️ | pgsql: `'schema'` → `'search_path'` (nama opsi sejak Laravel 9) |
| `config/session.php` | 🐛 | **Dibuat** (versi standar Laravel 8). Tanpa file ini semua request API error karena rate limiter memanggil `$request->user()`. File ini ada di `.gitignore`, jadi **tidak ikut git** — pastikan ada di server |
| [phpunit.xml](../phpunit.xml) | 🔒⬆️ | Test dipaksa ke DB `arabic_go_test` (S9); `<coverage processUncoveredFiles>` → `<source>` (skema PHPUnit 12) |
| [.env.example](../.env.example) | 🔒 | Tambah `CORS_ALLOWED_ORIGINS` |
| `.env` (lokal, tidak di git) | ⚙️ | `DB_CONNECTION=pgsql`, port 5432, DB `arabic_go`, user `esyakl_dba` |

## Test

| File | Kategori | Perubahan |
| :--- | :-: | :--- |
| [tests/Unit/Security/SecurityRegressionTest.php](../tests/Unit/Security/SecurityRegressionTest.php) | 🧪🔒 | **Baru.** 11 test untuk S1–S4 (pembayaran, token Bearer, kunci jawaban, rute yang dihapus) |
| 24 file test lain di `tests/Unit/**` | 🧪⬆️ | 304 anotasi `/** @test */` → atribut `#[Test]` + `use PHPUnit\Framework\Attributes\Test;` (PHPUnit 12 tidak membaca anotasi docblock). Tidak ada perubahan logika test |

File test yang dikonversi: `Contracts/UserRepositoryInterfaceTest`, `Controllers/{Kelas,Login,Profile,User}ControllerTest`,
`Helpers/HelperTest`, `Models/{Blog,ClassStudent,Discussion,Event,Kelas,Quiz,User}ModelTest`,
`Repositories/{Class,Quiz,User}RepositoryTest`, `Services/{Auth,Blog,Class,Discussion,Event,Quiz,User}ServiceTest`,
`Traits/ApiResponseTraitTest`.

Hasil: 705 test, 1332 assertion, 9 gagal — kesembilannya sudah gagal sebelum upgrade (sama persis
dengan baseline Laravel 8).

## Dokumentasi (`.claude/`)

| File | Isi |
| :--- | :--- |
| [project_roadmap_and_security_plan.md](project_roadmap_and_security_plan.md) | Ditulis ulang: status sebenarnya (klaim lama tidak sesuai kode), temuan, masalah tersisa |
| [server_upgrade_runbook.md](server_upgrade_runbook.md) | **Baru.** Langkah deploy ke server Ubuntu: backup, PHP 8.4, deploy, nginx, verifikasi, rollback |
| [security_changes.md](security_changes.md) | **Baru.** Detail tiap perubahan keamanan |
| [file_changes.md](file_changes.md) | **Baru.** Dokumen ini |

---

## Perubahan di luar repo (hanya mesin lokal)

Tidak ikut git, tidak perlu diterapkan di server.

| Lokasi | Perubahan |
| :--- | :--- |
| `laragon-6.0-minimal/bin/postgresql/postgresql-14.24/` | PostgreSQL 14.24 portable (binary EDB) |
| `laragon-6.0-minimal/data/postgresql/` | Cluster data; DB `arabic_go` (restore dump) dan `arabic_go_test` (skema saja); role `esyakl_dba` |
| `laragon-6.0-minimal/bin/php/php-8.4.12-nts-Win32-vs17-x64/php.ini` | Aktifkan `pdo_pgsql`, `pgsql` (backup: `php.ini.bak-before-pgsql`) |
| `instal-laravel/laragon-6.0-minimal/bin/php/php-8.4.12-nts-Win32-vs17-x64/php.ini` | Sama — php.ini untuk PHP CLI di PATH |
| `vendor/` | Diinstal ulang dari `composer.lock` baru |
| git | Branch baru `upgrade/laravel-13` |

## Yang sengaja tidak diubah

- **Migrasi database** — tidak dijalankan dan file migrasi tidak disentuh.
- Endpoint yang memakai tabel/kolom yang tidak ada di DB produksi (`v2/silabus/{id}`,
  `v2/silabus/materi/{id}`, `v2/quiz/is-clear`, `payment-test`) — sudah error sejak Laravel 8,
  perlu keputusan tim apakah kode atau skema yang benar.
- Struktur aplikasi gaya Laravel 8 (`app/Http/Kernel.php`, providers) — masih didukung Laravel 13.

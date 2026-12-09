# Arabic-Go / E-Syakl — Panduan Proyek & Infrastruktur (3 Repo)

Dokumen ini menjadi orientasi utama untuk pengelolaan kode, Git, dan infrastruktur server ketiga repo **Arabic-Go / E-Syakl**:

| Repo Lokal (`www/`) | Remote Git | Domain | Stack | PHP / Runtime |
|---|---|---|---|---|
| `esyakl-backend` | `zaidananwar13/esyakl-backend.git` | `api.arabic-go.com` | Laravel 13 | PHP 8.4 (`php8.4-fpm.sock`), PostgreSQL 14 |
| `arabic-go.com` | `idosiregar24/arabic-frontend.git` | `arabic-go.com` | Sapper / Svelte + Polka | Node `v22.16.0`, PM2 cluster port `3000` |
| `admin.arabic-go.com` | `idosiregar24/arabic-admin.git` | `admin.arabic-go.com` | CodeIgniter 3 | PHP 8.1 (`php8.1-fpm.sock`), PostgreSQL 14 |

Dokumen terkait di `.claude/`:
- Standar Git & rilis: [`rules/git-standards.md`](rules/git-standards.md)
- Master plan perapian server & adopsi fitur infra `daiku-interior`: [`plans/SERVER-TIDY-AND-DEPLOY-PLAN.md`](plans/SERVER-TIDY-AND-DEPLOY-PLAN.md)
- Audit keamanan & status Laravel 13 backend: [`project_roadmap_and_security_plan.md`](project_roadmap_and_security_plan.md)
- Runbook upgrade L13 sebelumnya: [`server_upgrade_runbook.md`](server_upgrade_runbook.md)
- Master plan optimasi aplikasi: [`plans/README.md`](plans/README.md)

---

## 1. Kondisi VPS Produksi (Hasil Audit 2026-12-09)

- **OS & Jaringan:** Tetap menggunakan Ubuntu yang ada di VPS (tidak ganti OS/VPS baru). Menggunakan **Nginx + Certbot SSL/TLS langsung** pada port `80` & `443` (UFW membuka `22/tcp`, `80`, `443`, `Nginx Full`; **tidak** menggunakan Cloudflare Tunnel/`cloudflared` dan **tidak** memakai `real_ip_header CF-Connecting-IP`).
- **Database:** PostgreSQL 14 (`postgresql@14-main`), database `arabic_go`, user `esyakl_dba` (dipakai bersama oleh `esyakl-backend` dan `admin.arabic-go.com`).
- **PHP-FPM:** Dua pool berjalan berdampingan:
  - `php8.4-fpm` → `api.arabic-go.com`
  - `php8.1-fpm` → `admin.arabic-go.com` (CodeIgniter 3 tetap di PHP 8.1)
- **Frontend Node/PM2:** `arabic-go.com` berjalan di Node `v22.16.0` (PM2 v6.0.6, app `Arabic-Go`, `__sapper__/build/index.js`, port `3000`). Target perapian: pindahkan PM2 dari `root` ke user `deploy`.
- **Folder Aktif Saat Audit:**
  - `api.arabic-go.com` sudah dilayani dari `/var/www/api.arabic-go.com-l13/public` (`upgrade/laravel-13`, `2040e4a`). Folder lama `/var/www/api.arabic-go.com` (Laravel 8) masih menyimpan target symlink upload (`public/user-profile/`, `public/userfiles/`, `public/image/`, `storage/`).
  - `arabic-go.com` berjalan di `/var/www/arabic-go.com` (`dev/update-system`, `b6b2107`); ada folder sisa `arabic-go.com-backup` dan `arabic-go.com-old`.
  - `admin.arabic-go.com` berjalan di `/var/www/admin.arabic-go.com` (`main`, `9409167`) dengan `uploads/` (~37 MB).
  - Vhost uji `api-l13-test` (`127.0.0.1:8081`) dan rule UFW port `2023` perlu dibersihkan/diverifikasi saat perapian.

---

## 2. Ketergantungan Lintas-Repo (Wajib Dijaga)

1. **Shared Project Uploads (`esyakl-backend` ↔ `admin.arabic-go.com`):**
   - `esyakl-backend/config/filesystems.php` disk `'project'` menunjuk ke `/var/www/admin.arabic-go.com/uploads/project/`.
   - `esyakl-backend/config/app-settings.php` memakai `MEDIA_BASE_URL=https://admin.arabic-go.com/` (`uploads/media/`, `uploads/certificate/`).
   - Pada struktur `releases/` + `shared/`, `/var/www/admin.arabic-go.com/uploads` wajib menunjuk ke `/var/www/admin.arabic-go.com/shared/uploads` (baik di dalam `current/uploads` maupun symlink tingkat atas `/var/www/admin.arabic-go.com/uploads`), dan disk `'project'` di `esyakl-backend` sebaiknya configurable via `env('PROJECT_UPLOAD_PATH', ...)`.
2. **File Non-Git yang Harus Masuk `shared/`:**
   - `esyakl-backend`: `.env`, `config/session.php` (ada di `.gitignore`), `storage/`, `public/user-profile/`, `public/image/`, `public/userfiles/`, `public/media/` (pastikan isi asli dari `/var/www/api.arabic-go.com` dan `/var/www/api.arabic-go.com-l13` disalin sebelum folder lama dihapus).
   - `arabic-go.com`: `.env` (jika ada), `logs/` (PM2 `out.log`/`err.log`).
   - `admin.arabic-go.com`: `uploads/`, `application/logs/`, `application/cache/`, `application/config/database.php`.

---

## 3. Aturan Emas Operasional & Keamanan

1. **DILARANG `php artisan migrate` di `esyakl-backend`:** Repo memiliki 65 file migrasi sedangkan DB produksi mencatat 51 dengan nama berbeda (`project_roadmap_and_security_plan.md` §2). Skrip deploy **tidak boleh** menjalankan `migrate`.
2. **DILARANG `push` sembarangan ke `admin.arabic-go.com` sebelum `deploy.yml` dimatikan:** `.github/workflows/deploy.yml` di repo admin masih memakai `on: [push]` + `appleboy/scp-action` ke `/var/www/admin.arabic-go.com`. Matikan/hapus workflow tersebut lebih dulu.
3. **Kredensial DB di `admin.arabic-go.com`:** `application/config/database.php` saat ini masih memuat password `esyakl_dba` secara plaintext. Wajib dipindahkan ke `shared/` (di luar Git) dan password `esyakl_dba` di-rotate serentak di PostgreSQL, backend `.env`, dan admin `database.php`.
4. **Backup & Monitoring (Adopsi `daiku-interior`):**
   - `esyakl-backend` memakai PostgreSQL (`pg_dump -Fc`), **bukan** `mysqldump` — setiap utilitas backup harus memakai `pg_dump` + gzip + enkripsi AES-256-GCM + `rclone crypt` off-site ke Google Drive.
   - Monitoring 2 lapis: `health-check` + `ExceptionReporter` Telegram (tanpa membocorkan SQL bindings, email, nomor HP, query string, token, atau password) + Healthchecks.io ping.
5. **Deploy Manual Tanpa GitHub Actions (Sementara):**
   - Semua repo disatukan ke branch `main` (mengutamakan branch QA: `upgrade/laravel-13`, `dev/update-system`, `main`).
   - Deploy dijalankan manual di server via 1 perintah skrip (`releases/` + `shared/` + `current` + healthcheck + `--rollback`), bukan edit langsung atau `git pull` di folder aktif.

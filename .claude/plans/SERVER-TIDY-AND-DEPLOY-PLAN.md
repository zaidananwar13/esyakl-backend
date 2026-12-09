# Master Plan: Perapian Struktur Server & Adopsi Fitur Infra (`daiku-interior` → E-Syakl)

> Status: **Final / Siap Eksekusi Bertahap** (berdasarkan audit VPS read-only tanggal 2026-12-09).  
> Referensi pola infra: `../daiku-interior/deploy/DEPLOY-VPS.md`, `deploy/deploy-native.sh`, `config/monitoring.php`, `app/Console/Commands/DatabaseBackup.php`.

---

## 1. Keputusan Arsitektur yang Sudah Dikunci

1. **OS & Jaringan:** Tetap memakai **Ubuntu saat ini** dan **Nginx + Certbot SSL/TLS langsung (port 80/443)**. **Tidak menggunakan Cloudflare Tunnel (`cloudflared`)** → UFW tetap membuka `22/tcp`, `80`, `443` (`Nginx Full`), Nginx **tidak** memakai `real_ip_header CF-Connecting-IP`, dan `MONITOR_SERVICES` tidak menyertakan `cloudflared`.
2. **Branch Produksi:** Ketiga repo disatukan ke **`main`** dengan mengutamakan branch yang sudah dicek QA:
   - `esyakl-backend`: `upgrade/laravel-13` (`2040e4a`) → `main` (commit dokumen `.md` & Postman di `.claude/`; abaikan `.zip`, `.sql`, `*.log`, `*.bat`).
   - `arabic-go.com`: `dev/update-system` (`b6b2107`) → `main`.
   - `admin.arabic-go.com`: tetap di `main` (`9409167`).
3. **Mekanisme Deploy:** **Tanpa GitHub Actions** dulu. Deploy di server dijalankan manual dengan 1 perintah skrip per aplikasi (plus wrapper `deploy-esyakl <api|fe|admin|all> [--rollback]`), memakai layout `releases/` + `shared/` + `current`.
4. **Keamanan `admin.arabic-go.com`:** Nonaktifkan/hapus `.github/workflows/deploy.yml` (`scp-action` lama), keluarkan `application/config/database.php` ke `shared/`, dan **rotate password `esyakl_dba`** serentak di PostgreSQL, `.env` backend, dan `shared/database.php` admin.
5. **Semua 4 Modul `daiku-interior` Diterapkan:**
   - Struktur zero-downtime `releases/` + `shared/` + `current` + `--rollback`.
   - Isolasi user (`ops`, `deploy`, `www-data` + `setfacl`) + hardening SSH (`00-*.conf`), UFW, Fail2ban.
   - Backup PostgreSQL terenkripsi (`pg_dump -Fc` + gzip + AES-256-GCM) + off-site Google Drive (`rclone crypt`, retensi 90 hari).
   - Monitoring Telegram + `ExceptionReporter` (scrubbing PII/SQL) + Healthchecks.io (`scheduler`, `db_backup`, `backup_offsite`).

---

## 2. Temuan Kritis Audit Server (2026-12-09)

- **API Live:** Nginx `api.arabic-go.com` sudah menunjuk ke `/var/www/api.arabic-go.com-l13/public` (`php8.4-fpm.sock`). Folder lama `/var/www/api.arabic-go.com` (Laravel 8) masih menyimpan file upload aktif (`storage` 5.2 MB, `public/image` 11 MB, `public/user-profile` 252 KB), dan di `-l13` folder `public/user-profile` & `public/userfiles` berupa symlink. **Wajib salin seluruh isi asli ke `shared/` sebelum folder lama disentuh.**
- **Admin PHP 8.1:** `admin.arabic-go.com` memakai `php8.1-fpm.sock` (`uploads` 37 MB). Jangan dipaksa ke PHP 8.4 sebelum CodeIgniter 3 diaudit kompatibilitasnya.
- **Frontend Node 22 + PM2:** `arabic-go.com` berjalan di Node `v22.16.0` dengan PM2 v6.0.6 (`Arabic-Go`, `__sapper__/build/index.js`, port `3000`) sebagai user `root`. Harus dipindahkan agar PM2 berjalan sebagai user `deploy`.
- **Komponen Belum Ada:** User `ops` & `deploy`, `fail2ban`, `rclone`, skrip backup/monitoring, dan cron scheduler Laravel. Port `2023` & vhost `api-l13-test` (`127.0.0.1:8081`) masih aktif/sisa uji.

---

## 3. Target Struktur `/var/www/`

```text
/var/www/
├── api.arabic-go.com/
│   ├── releases/<YYYYmmdd-HHMMSS>/
│   ├── shared/
│   │   ├── .env
│   │   ├── config/session.php
│   │   ├── storage/              # app/, logs/, framework/, app/backups/
│   │   └── public/               # user-profile/, image/, userfiles/, media/
│   ├── current -> releases/<aktif>
│   └── deploy.env                # REPO_URL, opsi HC_*
├── arabic-go.com/
│   ├── releases/<YYYYmmdd-HHMMSS>/
│   ├── shared/
│   │   ├── .env                  # (jika dipakai)
│   │   └── logs/                 # PM2 out.log / err.log
│   ├── current -> releases/<aktif>
│   └── deploy.env
└── admin.arabic-go.com/
    ├── releases/<YYYYmmdd-HHMMSS>/
    ├── shared/
    │   ├── uploads/              # media/, project/, log/
    │   ├── application/logs/
    │   ├── application/cache/
    │   └── application/config/database.php
    ├── uploads -> /var/www/admin.arabic-go.com/shared/uploads  # menjaga path disk 'project' esyakl-backend
    ├── current -> releases/<aktif>
    └── deploy.env
```

---

## 4. Rencana Implementasi Bertahap

### Tahap 1 — Penyatuan Branch ke `main` (Di Laptop)
1. **`admin.arabic-go.com`:** Hapus/nonaktifkan `.github/workflows/deploy.yml` lebih dulu sebelum melakukan push apa pun agar `scp-action` tidak menimpa server.
2. **`esyakl-backend`:** Rapikan `.gitignore` (`run_serve.bat`, `serve.log`, `.claude/*.zip`, `*.sql`), commit dokumen `.md` & Postman collection di `.claude/`, lalu fast-forward `upgrade/laravel-13` → `main`. Arsipkan/abaikan `upgrade-laravel-11`.
3. **`arabic-go.com`:** Restore `src/node_modules/@sapper/internal/manifest-*.mjs`, tambahkan `err.log`, `out.log`, `*.bat` ke `.gitignore`, buat branch `main` dari `dev/update-system` (`b6b2107`), jadikan default branch di GitHub.

### Tahap 2 — Penyiapan Skrip & Fitur Infra di Ketiga Repo
1. **`esyakl-backend`:**
   - Endpoint healthcheck (`/up` yang memeriksa app & koneksi PostgreSQL).
   - `config/filesystems.php` disk `'project'` memakai `env('PROJECT_UPLOAD_PATH', '/var/www/admin.arabic-go.com/uploads/project/')`.
   - `deploy/deploy-api.sh`: lock `flock`, preflight `.env`, `git clone --depth 1 --branch main`, symlink `shared/` (`.env`, `config/session.php`, `storage/`, `public/user-profile/`, `public/image/`, `public/userfiles/`), `composer install --no-dev --optimize-autoloader`, `php8.4 artisan optimize` (**tanpa `migrate`**), backup `pg_dump -Fc`, switch `current` atomik, `sudo -n systemctl reload php8.4-fpm`, healthcheck lokal + auto-rollback, sisakan 5 rilis.
   - Adaptasi backup PostgreSQL (`app/Console/Commands/DatabaseBackup.php`, `DatabaseBackupDecrypt.php`, `BackupCipher`, `config/backup.php`) menggunakan `pg_dump -Fc` + `gzip` + AES-256-GCM.
   - Adaptasi monitoring (`config/monitoring.php`, `HealthCheckService`, `MonitorHealthCheck`, `ExceptionReporter` Telegram + scrubbing PII/SQL) + `deploy/vps/backup-offsite.sh` (`rclone crypt` untuk backup DB + `shared/storage` + `shared/public` + `admin.arabic-go.com/shared/uploads`).
2. **`arabic-go.com`:**
   - `deploy/deploy-fe.sh`: lock `flock`, `git clone --depth 1 --branch main`, symlink `shared/.env` & `shared/logs/`, `npm ci && npm run build` (Node 22), switch `current` atomik, `pm2 startOrReload` sebagai user `deploy`, healthcheck `http://127.0.0.1:3000/` + auto-rollback, sisakan 5 rilis.
3. **`admin.arabic-go.com`:**
   - Sediakan `application/config/database.example.php`, keluarkan `database.php` produksi dari Git (masukkan `.gitignore` / baca dari `shared/`).
   - `deploy/deploy-admin.sh`: lock `flock`, `git clone --depth 1 --branch main`, symlink `shared/uploads`, `shared/application/logs`, `shared/application/cache`, `shared/application/config/database.php`, switch `current` atomik, `sudo -n systemctl reload php8.1-fpm`, healthcheck lokal + auto-rollback, sisakan 5 rilis.
4. **Wrapper server:** `deploy-esyakl <api|fe|admin|all> [--rollback]`.

### Tahap 3 — Backup Penuh & Hardening OS di VPS
1. Backup penuh manual ke `~/backup/` (`chmod 600`): `pg_dump -Fc arabic_go`, arsip `.tgz` dari `/var/www/api.arabic-go.com`, `api.arabic-go.com-l13`, `arabic-go.com`, `admin.arabic-go.com`, `/etc/nginx`, `/etc/php`, dan dump PM2.
2. Buat user `ops` (sudo, SSH key-only) dan `deploy` (non-sudo, SSH key-only + sudoers khusus reload `php8.4-fpm` & `php8.1-fpm`).
3. Terapkan `sshd` hardening (`00-esyakl.conf`: `PermitRootLogin no`, `PasswordAuthentication no`, `AllowUsers ops deploy`), pasang `fail2ban`, rapikan UFW (evaluasi port `2023`), dan atur `php.ini` (`expose_php = Off`, `session.upload_progress.enabled = 0`, `opcache.validate_timestamps = 0`).
4. Siapkan folder baru `/var/www/{api,admin,arabic-go.com}/{releases,shared}` dan salin data upload asli + `.env` + `config/session.php` + `database.php` dengan `chown deploy:www-data` dan `setfacl` yang tepat (tanpa mengganggu folder yang sedang dilayani Nginx/PM2).

### Tahap 4 — Cutover Bertahap & Rotate Password DB
Urutan cutover paling aman:
1. **`admin.arabic-go.com`:** jalankan `deploy-admin.sh main` → arahkan Nginx `root` ke `/var/www/admin.arabic-go.com/current` + `$realpath_root` + blokir dotfiles → reload Nginx → cek halaman admin, login, upload gambar → tes `--rollback`.
2. **`api.arabic-go.com`:** jalankan `deploy-api.sh main` → arahkan Nginx `root` ke `/var/www/api.arabic-go.com/current/public` + `$realpath_root` + blokir dotfiles/`*.sql` → reload Nginx → cek `/up`, login email & Google, profil avatar, upload project, Midtrans → tes `--rollback`.
3. **`arabic-go.com`:** jalankan `deploy-fe.sh main` → hentikan PM2 `root`, jalankan PM2 sebagai `deploy` dari `/var/www/arabic-go.com/current/ecosystem.config.js` (simpan `pm2 save` + `pm2 startup` untuk `deploy`) → cek `https://arabic-go.com` & `127.0.0.1:3000` → tes `--rollback`.
4. **Rotate password DB `esyakl_dba`** serentak di PostgreSQL, `/var/www/api.arabic-go.com/shared/.env`, dan `/var/www/admin.arabic-go.com/shared/application/config/database.php` → clear/re-cache config Laravel → uji kedua app.
5. Setelah stabil ±1–2 hari, arsipkan/bersihkan folder lama (`api.arabic-go.com-l13`, `arabic-go.com-backup`, `arabic-go.com-old`, vhost `api-l13-test`).

### Tahap 5 — Off-Site Backup, Monitoring & Verifikasi Akhir
1. Konfigurasi `rclone` (`gdrive-crypt`) ke akun Gmail backup + aktifkan cron `schedule:run` (`www-data`) dan `backup-offsite.sh` (`deploy`).
2. Isi token bot Telegram & chat ID + 3 URL Healthchecks.io di `shared/.env` & `deploy.env` → jalankan `php8.4 artisan esyakl:health-check --test`.
3. **Uji restore PostgreSQL** dari file terenkripsi (`.dump.gz.enc` / `.sql.gz.enc`) ke DB sementara `arabic_go_restore_test`, lalu hapus DB test.
4. Cek keamanan akhir: `ss -tlnp`, `ufw status`, `fail2ban-client status sshd`, `curl` ke `/.env`, `/.git/config`, `/esyakl_db.sql` (wajib 403/404), serta security headers.

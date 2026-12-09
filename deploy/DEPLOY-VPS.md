# Runbook Perapian & Deploy VPS — Arabic-Go / E-Syakl (3 Repo)

Panduan menata ulang VPS Ubuntu yang sudah berjalan (tanpa ganti OS, tanpa `cloudflared`, tanpa GitHub Actions) menjadi struktur zero-downtime `releases/` + `shared/` + `current` dengan user isolation, backup PostgreSQL terenkripsi, `rclone crypt`, dan monitoring Telegram.

> **Kunci utama:** Tahap A–B bisa dilakukan kapan saja tanpa mengganggu user. Tahap C–E (cutover final, pindah PM2 `root` → `deploy`, dan rotate password DB) dilakukan saat trafik sepi.

---

## Tahap A — Penyatuan Branch ke `main` (Di Laptop)

1. **`admin.arabic-go.com`**: pastikan `.github/workflows/deploy.yml` sudah terhapus dari repo dan matikan GitHub Actions sementara bila perlu, lalu push perubahan pemisahan `database.php` + `deploy/deploy-admin.sh` ke `main`.
2. **`esyakl-backend`**: commit dokumen `.claude/` & fitur deploy/backup/monitoring di `upgrade/laravel-13`, fast-forward ke `main`, lalu `git push origin main`.
3. **`arabic-go.com`**: kembalikan 2 file `manifest-*.mjs` hasil `sapper dev`, commit `.gitignore` + `deploy/deploy-fe.sh`, buat branch `main` dari `dev/update-system`, `git push -u origin main`, dan ubah default branch GitHub ke `main`.

---

## Tahap B — Backup Penuh & Persiapan User di Server (0% Downtime)

Login sebagai `root` (terakhir kali sebelum hardening SSH):

### 1. Backup penuh sebelum menyentuh apa pun
```bash
mkdir -p /root/backup/pre-tidy-$(date +%F) && cd /root/backup/pre-tidy-$(date +%F)
sudo -u postgres pg_dump -Fc arabic_go > arabic_go.dump
tar czf var-www-backup.tgz -C /var/www api.arabic-go.com api.arabic-go.com-l13 arabic-go.com admin.arabic-go.com
tar czf etc-nginx-php.tgz /etc/nginx /etc/php
chmod 600 *
```

### 2. Buat user `ops` (admin) dan `deploy` (pemilik aplikasi)
```bash
adduser --gecos "" ops
usermod -aG sudo ops
install -d -m 700 -o ops -g ops /home/ops/.ssh
# Salin authorized_keys SSH kamu ke /home/ops/.ssh/authorized_keys (chmod 600, chown ops:ops)

adduser --disabled-password --gecos "" deploy
usermod -aG www-data deploy
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
# Pasang SSH deploy key read-only milik `deploy` ke GitHub (3 repo) atau HTTPS token read-only
```

Uji `ssh ops@<IP_VPS>` di **terminal baru** dan pastikan `sudo whoami` → `root`.

### 3. Siapkan struktur `/var/www/*.new` secara paralel (tanpa mengganggu trafik live)
```bash
sudo apt update && sudo apt install -y acl fail2ban rclone

# Buat folder shared untuk ketiga app sementara di staging path `/var/www/staging-*` atau langsung siapkan di folder target setelah rename nanti.
# Contoh paling rapi: bangun dulu di `/var/www/_new/<domain>` lalu tukar saat malam cutover!
sudo mkdir -p /var/www/_new/api.arabic-go.com/{releases,shared/config,shared/storage/app/{public,private,backups},shared/storage/framework/{cache/data,sessions,views},shared/storage/logs,shared/public}
sudo mkdir -p /var/www/_new/arabic-go.com/{releases,shared/logs}
sudo mkdir -p /var/www/_new/admin.arabic-go.com/{releases,shared/uploads,shared/application/logs,shared/application/cache,shared/application/config}

# Salin config & file upload ASLI (ikuti symlink dengan -L untuk user-profile & userfiles!):
sudo cp -a /var/www/api.arabic-go.com-l13/.env /var/www/_new/api.arabic-go.com/shared/.env
sudo cp -a /var/www/api.arabic-go.com-l13/config/session.php /var/www/_new/api.arabic-go.com/shared/config/session.php
sudo rsync -a /var/www/api.arabic-go.com/storage/ /var/www/_new/api.arabic-go.com/shared/storage/
sudo rsync -a /var/www/api.arabic-go.com-l13/storage/ /var/www/_new/api.arabic-go.com/shared/storage/
sudo rsync -aL /var/www/api.arabic-go.com/public/user-profile/ /var/www/_new/api.arabic-go.com/shared/public/user-profile/
sudo rsync -aL /var/www/api.arabic-go.com/public/image/ /var/www/_new/api.arabic-go.com/shared/public/image/
if [ -d /var/www/api.arabic-go.com/public/userfiles ]; then
  sudo rsync -aL /var/www/api.arabic-go.com/public/userfiles/ /var/www/_new/api.arabic-go.com/shared/public/userfiles/
fi

sudo rsync -a /var/www/admin.arabic-go.com/uploads/ /var/www/_new/admin.arabic-go.com/shared/uploads/
# Buat /var/www/_new/admin.arabic-go.com/shared/application/config/database.local.php dari database.local.example.php

sudo chown -R deploy:www-data /var/www/_new
sudo chmod 640 /var/www/_new/api.arabic-go.com/shared/.env /var/www/_new/admin.arabic-go.com/shared/application/config/database.local.php
sudo setfacl -R  -m u:www-data:rwX -m u:deploy:rwX -m o::--- /var/www/_new/api.arabic-go.com/shared/storage /var/www/_new/api.arabic-go.com/shared/public /var/www/_new/admin.arabic-go.com/shared/uploads /var/www/_new/admin.arabic-go.com/shared/application/logs /var/www/_new/admin.arabic-go.com/shared/application/cache
sudo setfacl -dR -m u:www-data:rwX -m u:deploy:rwX -m o::--- /var/www/_new/api.arabic-go.com/shared/storage /var/www/_new/api.arabic-go.com/shared/public /var/www/_new/admin.arabic-go.com/shared/uploads /var/www/_new/admin.arabic-go.com/shared/application/logs /var/www/_new/admin.arabic-go.com/shared/application/cache
```

---

## Tahap C — Cutover Malam Hari (Trafik Sepi)

### 1. Sync final upload & tukar folder `/var/www/<domain>`
```bash
# Sync ulang upload terbaru sejak Tahap B:
sudo rsync -aL /var/www/api.arabic-go.com/public/user-profile/ /var/www/_new/api.arabic-go.com/shared/public/user-profile/
sudo rsync -a /var/www/admin.arabic-go.com/uploads/ /var/www/_new/admin.arabic-go.com/shared/uploads/

# Pasang sudoers, php.ini, fail2ban:
sudo install -m 440 /var/www/api.arabic-go.com-l13/deploy/vps/sudoers-esyakl-deploy /etc/sudoers.d/esyakl-deploy
sudo visudo -cf /etc/sudoers.d/esyakl-deploy
```

### 2. Cutover berurutan (`admin` → `api` → `arabic-go.com`)
1. **Admin:** pindahkan `/var/www/admin.arabic-go.com` → `/var/www/_archive/admin.arabic-go.com`, pindahkan `/var/www/_new/admin.arabic-go.com` → `/var/www/admin.arabic-go.com`, buat `deploy.env` (`REPO_URL=...`), jalankan `sudo -iu deploy bash -c 'git clone --depth 1 --branch main <REPO_ADMIN> /tmp/adm && bash /tmp/adm/deploy/deploy-admin.sh main && rm -rf /tmp/adm'`, arahkan vhost Nginx ke `/var/www/admin.arabic-go.com/current` + `$realpath_root`, `sudo nginx -t && sudo systemctl reload nginx`.
2. **API:** arsipkan `/var/www/api.arabic-go.com` dan `api.arabic-go.com-l13` ke `/var/www/_archive/`, pindahkan `/var/www/_new/api.arabic-go.com` → `/var/www/api.arabic-go.com`, isi `deploy.env` (`REPO_URL=...`), clone & jalankan `deploy-api.sh main`, arahkan vhost Nginx ke `/var/www/api.arabic-go.com/current/public` + `$realpath_root`, `sudo nginx -t && sudo systemctl reload nginx`.
3. **Frontend (downtime ±2–5 detik saat pindah PM2):**
   - Pindahkan `/var/www/arabic-go.com` → `/var/www/_archive/arabic-go.com`, pindahkan `/var/www/_new/arabic-go.com` → `/var/www/arabic-go.com`, isi `deploy.env`.
   - Jalankan build pertama di `releases/` via `deploy-fe.sh main` (berhenti sebelum switch atau matikan PM2 `root` tepat sebelum switch):
     ```bash
     sudo pm2 delete Arabic-Go || true
     sudo -iu deploy bash -c 'git clone --depth 1 --branch main <REPO_FE> /tmp/fe && bash /tmp/fe/deploy/deploy-fe.sh main && rm -rf /tmp/fe'
     sudo -iu deploy pm2 save
     # Ikuti output `sudo -iu deploy pm2 startup systemd -u deploy --hp /home/deploy` agar PM2 otomatis hidup saat reboot
     ```
4. Pasang wrapper 1 perintah:
   ```bash
   sudo install -m 755 /var/www/api.arabic-go.com/current/deploy/vps/deploy-esyakl /usr/local/bin/deploy-esyakl
   ```

### 3. Rotate Password DB `esyakl_dba`
1. Generate password kuat baru, jalankan `ALTER USER esyakl_dba WITH PASSWORD '...';` di PostgreSQL.
2. Update serentak di `/var/www/api.arabic-go.com/shared/.env` dan `/var/www/admin.arabic-go.com/shared/application/config/database.local.php`.
3. Jalankan `sudo -iu deploy php8.4 /var/www/api.arabic-go.com/current/artisan optimize` lalu reload `php8.4-fpm` dan `php8.1-fpm`.

---

## Tahap D — Hardening, Backup Off-site (`rclone`) & Monitoring

1. **SSH & Firewall:**
   - Pasang `deploy/vps/sshd-esyakl.conf` ke `/etc/ssh/sshd_config.d/00-esyakl.conf`, `sudo sshd -t && sudo systemctl restart ssh`, uji login `ssh ops@<IP_VPS>` di terminal baru, dan pastikan `ssh root@<IP_VPS>` ditolak.
   - Pasang `deploy/vps/fail2ban-jail.local` dan evaluasi rule UFW port `2023` (tutup bila tidak dipakai) serta nonaktifkan `api-l13-test`.
2. **PHP Overrides:**
   - Pasang `php-esyakl-api.ini` ke `/etc/php/8.4/fpm/conf.d/99-esyakl.ini` dan `php-esyakl-admin.ini` ke `/etc/php/8.1/fpm/conf.d/99-esyakl.ini`.
3. **Backup DB + Google Drive (`rclone crypt`):**
   - Generate `BACKUP_ENCRYPTION_KEY=$(openssl rand -base64 32)` → simpan di password manager & `shared/.env`.
   - Konfigurasi `rclone` sebagai user `deploy` (`gdrive` → `gdrive-crypt`), tes `php8.4 artisan db:backup` dan `bash .../backup-offsite.sh`.
4. **Telegram + Healthchecks.io:**
   - Isi `MONITOR_*` di `shared/.env` (`MONITOR_SERVICES=nginx,php8.4-fpm,php8.1-fpm,postgresql@14-main`, `MONITOR_FRONTEND_URL=http://127.0.0.1:3000/`, `MONITOR_CHECK_BACKUP=true`) dan `HC_BACKUP_URL` di `deploy.env`.
   - Pasang `/etc/cron.d/esyakl` (`deploy/vps/cron-esyakl`).
   - Uji: `sudo -u www-data php8.4 /var/www/api.arabic-go.com/current/artisan esyakl:health-check --test`.

---

## Tahap E — Uji Restore & Verifikasi Akhir

```bash
# 1. Uji dekripsi & restore ke DB sementara
mkdir -p /tmp/restore && cd /tmp/restore
sudo -iu deploy rclone copy gdrive-crypt:db . --max-age 48h
sudo -u www-data php8.4 /var/www/api.arabic-go.com/current/artisan db:backup-decrypt /tmp/restore/<file>.dump.enc --output=/tmp/restore/test.dump
sudo -u postgres createdb arabic_go_restore_test
sudo -u postgres pg_restore --no-owner --no-privileges -d arabic_go_restore_test /tmp/restore/test.dump
sudo -u postgres psql -d arabic_go_restore_test -c 'SELECT COUNT(*) FROM "user";'
sudo -u postgres dropdb arabic_go_restore_test
rm -rf /tmp/restore

# 2. Uji blokir file sensitif (harus 403/404)
curl -sI https://api.arabic-go.com/.env | head -n1
curl -sI https://api.arabic-go.com/.git/config | head -n1
curl -sI https://admin.arabic-go.com/application/config/database.php | head -n1
```

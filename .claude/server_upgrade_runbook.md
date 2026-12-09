# Runbook Server — Upgrade api.arabic-go.com ke Laravel 13 + PHP 8.4

Target: Ubuntu 22.04, PHP 8.1.2 → **PHP 8.4** (berdampingan), PostgreSQL 14 (tidak diubah).
Branch kode: `upgrade/laravel-13`. **Jangan pernah menjalankan `php artisan migrate`.**

Upgrade ini **tidak mengubah skema database**, jadi rollback cukup dengan kode + PHP-FPM.

---

## 0. Cek go/no-go (lakukan dulu, sebelum ada yang diubah)

```bash
cd /var/www/api.arabic-go.com

# a) Pastikan kode server = kode yang di-upgrade di lokal.
git status
git log --oneline -3
git diff --stat                        # perubahan lokal (composer.lock, storage/, bootstrap/cache/)
git diff > ~/server-local-changes.diff # simpan untuk dibandingkan

# b) Sinyal penting: kode lokal memakai tabel yang TIDAK ada di DB produksi.
grep -rn "kelas_history\|silabus_checker" app/ | head
#   - Ada hasilnya  -> server memakai kode yang sama (endpoint silabus memang sudah rusak di prod).
#   - Tidak ada     -> kode server BERBEDA dari repo lokal. STOP: samakan dulu sebelum deploy.

# c) File sensitif yang tidak boleh bisa diunduh publik (harus 403/404):
curl -sI https://api.arabic-go.com/esyakl_db.sql | head -1
curl -sI https://api.arabic-go.com/.env          | head -1
curl -sI https://api.arabic-go.com/.git/config   | head -1

# d) Panel admin pakai PHP? (kalau ya, JANGAN ganti PHP default sistem)
grep -rn "fastcgi_pass\|php" /etc/nginx/sites-enabled/ | grep -v "#"
```

## 1. Backup

```bash
mkdir -p ~/backup && cd ~/backup
DB=$(grep ^DB_DATABASE= /var/www/api.arabic-go.com/.env | cut -d= -f2)
sudo -u postgres pg_dump -Fc "$DB" > "esyakl_$(date +%F).dump"
sudo tar czf "api_$(date +%F).tgz" -C /var/www api.arabic-go.com   # termasuk vendor/, .env, config/session.php
cp /etc/nginx/sites-available/api.arabic-go.com "nginx-api_$(date +%F).conf"

# Pindahkan dump SQL keluar dari folder web, kunci aksesnya
sudo mv /var/www/api.arabic-go.com/esyakl_db.sql ~/backup/
chmod 600 ~/backup/*.sql ~/backup/*.dump /home/esyakl/db/*.sql
```

## 2. Pasang PHP 8.4 berdampingan dengan 8.1

```bash
sudo add-apt-repository ppa:ondrej/php -y
sudo apt update
sudo apt install -y php8.4-fpm php8.4-cli php8.4-pgsql php8.4-mbstring php8.4-xml \
  php8.4-curl php8.4-zip php8.4-gd php8.4-intl php8.4-bcmath php8.4-opcache php8.4-readline
php8.4 -m | grep -Ei "pdo_pgsql|mbstring|gd|intl|zip|curl|dom|opcache"
```

- **Jangan** jalankan `update-alternatives --set php ...` — biarkan `php` default 8.1 supaya panel admin/cron lain tidak ikut berubah. Untuk API selalu panggil `php8.4` secara eksplisit.
- Samakan setelan dari 8.1 ke 8.4:
  - `/etc/php/8.1/fpm/pool.d/www.conf` → `/etc/php/8.4/fpm/pool.d/www.conf` (`pm.max_children`, `user/group`, dll.)
  - `upload_max_filesize`, `post_max_size`, `memory_limit` di `/etc/php/8.4/fpm/php.ini`
  - Pastikan `display_errors = Off` dan `expose_php = Off`.
- `sudo systemctl enable --now php8.4-fpm`

## 3. Deploy kode (jendela maintenance ±10 menit)

```bash
cd /var/www/api.arabic-go.com
php artisan down                       # masih PHP 8.1 + kode lama

git fetch origin
git checkout upgrade/laravel-13        # atau master setelah di-merge
php8.4 $(command -v composer) install --no-dev --optimize-autoloader --no-interaction

ls config/session.php                  # WAJIB ada (file ini di-.gitignore, jadi tidak ikut git)
```

Edit `.env`:

```ini
APP_ENV=production
APP_DEBUG=false
CORS_ALLOWED_ORIGINS=https://arabic-go.com,https://www.arabic-go.com,https://admin.arabic-go.com
MIDTRANS_SERVER_KEY=...                # wajib terisi, kalau kosong finish-payment menolak (503)
MIDTRANS_IS_PRODUCTION=true
```

```bash
php8.4 artisan optimize:clear
php8.4 artisan config:cache
php8.4 artisan route:cache
php8.4 artisan view:cache
sudo chown -R www-data:www-data storage bootstrap/cache
# JANGAN: php artisan migrate / migrate:fresh / db:seed / test
```

## 4. Arahkan vhost API ke PHP 8.4

Di `/etc/nginx/sites-available/api.arabic-go.com`:

```nginx
fastcgi_pass unix:/run/php/php8.4-fpm.sock;   # sebelumnya php8.1-fpm.sock
```

Hapus header CORS manual jika ada (sekarang ditangani Laravel; kalau dobel, browser menolak):

```bash
grep -rn "Access-Control" /etc/nginx/
```

```bash
sudo nginx -t && sudo systemctl reload nginx
php8.4 artisan up
```

## 5. Hardening data (sekali jalan, opsional tapi disarankan)

12 akun teacher/superadmin punya `api_token` NULL. Isi dengan token acak yang tidak diketahui siapa pun
(pertahanan berlapis terhadap bug `WHERE api_token IS NULL`):

```sql
BEGIN;
UPDATE public."user"
   SET api_token = md5(random()::text || clock_timestamp()::text) || md5(random()::text || id_user::text)
 WHERE api_token IS NULL;
-- cek jumlah baris (harus 12), lalu:
COMMIT;
```

## 6. Verifikasi setelah deploy

```bash
API=https://api.arabic-go.com
curl -s $API/faq | head -c 150; echo                           # JSON bersih, tanpa "Deprecated"
curl -s -o /dev/null -w "%{http_code}\n" $API/getusertoken     # harus 404
curl -s -o /dev/null -w "%{http_code}\n" $API/v2/getusertoken  # harus 404
curl -s $API/v2/option/570 | grep -c is_true                   # harus 0
curl -sI -H "Origin: https://arabic-go.com" $API/faq | grep -i "access-control-allow-origin"   # tepat 1 baris
curl -sI -H "Origin: https://evil.example"  $API/faq | grep -ci "access-control-allow-origin"  # 0
curl -sI $API/faq | grep -Ei "x-frame-options|x-content-type-options"
tail -n 50 storage/logs/laravel.log
sudo tail -n 50 /var/log/nginx/error.log
```

Lalu uji manual di browser: login email, login Google, halaman kelas, profil, my-class, kuis, sertifikat,
dan panel admin.

## 7. Rollback (jika ada masalah)

```bash
cd /var/www/api.arabic-go.com && php8.4 artisan down
# selamatkan file yang diunggah user setelah backup dibuat
sudo rsync -a public/user-profile/ ~/backup/user-profile-latest/
sudo rsync -a storage/app/ ~/backup/storage-app-latest/
cd /var/www && sudo mv api.arabic-go.com api.arabic-go.com.failed && sudo tar xzf ~/backup/api_<tanggal>.tgz -C /var/www
sudo rsync -a ~/backup/user-profile-latest/ /var/www/api.arabic-go.com/public/user-profile/
sudo rsync -a ~/backup/storage-app-latest/  /var/www/api.arabic-go.com/storage/app/
sudo cp ~/backup/nginx-api_<tanggal>.conf /etc/nginx/sites-available/api.arabic-go.com
sudo nginx -t && sudo systemctl reload nginx
cd /var/www/api.arabic-go.com && php artisan up
```

Database tidak perlu di-restore (tidak ada perubahan skema).

## 8. Tindak lanjut keamanan di server

- **Cek apakah kebocoran data pernah dieksploitasi** (endpoint publik yang membuang PII 720 user):
  ```bash
  sudo zgrep -h "getusertoken" /var/log/nginx/access.log* | awk '{print $1}' | sort | uniq -c | sort -rn | head
  sudo zgrep -h "/v2/option/"  /var/log/nginx/access.log* | wc -l
  sudo zgrep -h "finish-payment" /var/log/nginx/access.log* | tail
  ```
  Jika `getusertoken` diakses pihak luar, ini insiden data pribadi (UU PDP) — dokumentasikan dan
  pertimbangkan notifikasi ke pengguna.
- PostgreSQL hanya listen di localhost: `sudo ss -tlnp | grep 5432` (harus `127.0.0.1`).
- Firewall: `sudo ufw status` → hanya 22, 80, 443.
- **PostgreSQL 14 EOL 12 Nov 2026** dan **Ubuntu 22.04 standard support berakhir Apr 2027** —
  rencanakan upgrade terpisah (PG 16/17 via `pg_upgradecluster`, lalu Ubuntu 24.04).
- Setelah panel admin dipastikan tidak butuh PHP 8.1, hapus: `sudo apt purge 'php8.1-*'`.

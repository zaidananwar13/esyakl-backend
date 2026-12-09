# Sub-Plan 12: Temuan Security Testing Batch 2 (Stored XSS, Host Header Injection, Enumeration /register)

- **ID Plan**: SUB-12
- **Sumber**: "Daily Report - Arabicgo.pdf" dari tim security testing (diterima 2026-12-08, evidence 2026-12-07). Dicatat di Notion database "Daftar Temuan" dengan status **Belum**.
- **Terkait**: [SUB-08](SUB-08-security-testing-accounts.md) (akun `sectest_*` 802–807), [SUB-10](SUB-10-sectest-login-forgot-password.md) (pola respons seragam forgot-password), SUB-11 (secret admin, belum dibuat).
- **Status**: 🔄 2026-12-08 batch 1 dikerjakan worker Antigravity (Claude review): backend A1+A2, C1–C3+C5, B3 (`ctx_b715c40eac97`) dan admin B1+B4 audit (`ctx_b6c3b6e2cefc`). Fase 0 (data prod) dan A3 (frontend) belum.
- **Server 2026-12-08**: ketiga repo sudah di-push. Backup `/root/backup/arabic_go_pre-sub12_2026-12-08.dump` (3.2M). Fase 0 ✅: komentar XSS `id_comment 96` (sectest_student2, blog 5) dihapus (DELETE 1), satu-satunya payload; tabel `class_discussion` bersih. Token keenam akun `sectest_*` (802–807) dirotasi (UPDATE 6). nginx: tidak ada `default_server` untuk 443, jadi Host asing jatuh ke vhost admin (urutan alfabetis) → B2 = catch-all `000-catchall` `return 444`. `OAUTH_LEGACY_REDIRECT` belum ada di `.env` (default true). **DEPLOYED 2026-12-08**: API `36079f1`, admin `9409167`, frontend (build 5m49s, PM2 online, CSP enforce aktif). B2 catch-all `/etc/nginx/sites-enabled/000-catchall` (cert arabic-go.com, `return 444`, backup `/root/backup/nginx-sites-available_pre-sub12_2026-12-08`). Verifikasi prod: normal 200/404/200, Host palsu 000 di ketiga domain, registerPost 404, blog 5 `onerror`=0, laravel.log bersih. Notion 3 temuan → **Butuh Retest**. Hotfix pasca-deploy: service worker mem-fetch ulang gambar lintas domain (admin uploads, lh3.googleusercontent.com) sehingga terblokir `connect-src` → thumbnail & avatar Google tidak tampil. Perbaikan: SW hanya menangani same-origin, `connect-src` malah diperketat (7 host CDN dihapus); di-deploy ulang 2026-12-08 (build 6m01s, PM2 online, header `Content-Security-Policy` enforce). Sisa console: source map bootstrap (hanya saat DevTools terbuka) dan peringatan player YouTube, tidak berbahaya. `OAUTH_LEGACY_REDIRECT=false` ditambahkan ke `.env` API + config:cache (2026-12-08); menunggu uji login Google. Follow-up perf: header `X-Auth-Mode` memicu preflight di setiap panggilan API dan `max_age` 0 → `config/cors.php` `max_age = env('CORS_MAX_AGE', 7200)` + test; DEPLOYED API `4ae7b12` 2026-12-08, prod preflight mengembalikan `Access-Control-Max-Age: 7200` (suite 809 passed + 2 failure lama). Celah lama yang terlihat saat verifikasi: `api_token` statis tanpa rotasi/expiry, logout tidak mencabut token di server → kandidat plan berikutnya. Sisa: uji browser pengguna (login/cookie, materi, checkout Midtrans, Google login), lalu `OAUTH_LEGACY_REDIRECT=false`; hapus vhost `api-l13-test`; audit `npm audit` frontend (7 vuln, tugas terpisah).
- **Batch 2 selesai & direview (2026-12-08)**: backend A6 ✅ (31 file staged total, 808 passed + 2 failure lama); frontend A3+A4+A5+A6 ✅ (28 file staged, `npm run build` OK, headless Chrome 13 halaman 0 pelanggaran CSP mode enforce, XSS tidak tereksekusi, YouTube & teks Arab tetap tampil, migrasi token & logout terbukti). Catatan deploy frontend: `dompurify` ada di `dependencies` dan bundle server Sapper me-`require` dependency saat runtime, jadi `npm ci` wajib di folder live juga. Browser lama tanpa ES module (mis. IE11) tidak didukung CSP ketat (butuh `blob:`).
- **Review Claude (2026-12-08)**: batch 1 + hapus registerPost ✅. Backend 24 file staged, full suite 800 passed + 2 failure lama (Google OAuth). Admin 1 file staged (`config.php`), fuzz 11 variasi Host lulus. Belum commit/deploy. Sisa: Fase 0, A3, A4, A5, A6, B2.
- **Keputusan pengguna (2026-12-08)**: sanitizer `symfony/html-sanitizer` (paling aman, berbasis allowlist); register selalu HTTP 200 (tanpa 503); tag `img` tidak boleh di komentar/diskusi; pelaksana Antigravity + review Claude; batch 1 = backend + admin.
- **Aturan**: ⛔ tanpa `artisan migrate`/perubahan skema. Kode dikerjakan lokal lalu di-stage, pengguna commit & push sendiri. Perintah server dijalankan pengguna. Setiap fase yang live → update Notion (Penyebab, Perbaikan, Tanggal Diperbaiki, Status **Butuh Retest**).

---

## Ringkasan temuan (hasil cek kode 2026-12-08)

| # | Temuan | Tingkat | Akar masalah yang terkonfirmasi di kode |
|---|---|---|---|
| 1 | Stored XSS komentar blog | Tinggi | API `POST /comment` (`DiscussionController::commentDiscussion`) hanya validasi `required|string|max:5000`, HTML disimpan apa adanya ke tabel `comment.content`. Frontend merender dengan `{@html comment.content}` (`Comment-Item.svelte:103`). Komentar & diskusi memang memakai **CKEditor 5** (output HTML), jadi tidak bisa sekadar escape semua tag. |
| 2 | Host Header Injection admin | Sedang | `admin.arabic-go.com/application/config/config.php:39-41`: `base_url = $protocol . $_SERVER['HTTP_HOST'] . $dirname`. |
| 3 | User enumeration `/register` | Sedang | `AuthService::register` mengecek email terdaftar **lebih dulu** lalu mengembalikan JSON `"email sudah ada"`, sedangkan akun baru mendapat plain text `check your email :)`. Frontend `Sign-up-content.svelte:210/230` bergantung pada kedua string itu. |

### Temuan tambahan saat investigasi (belum dilaporkan tester)
- **XSS lebih luas dari laporan**: pola `{@html ...}` untuk konten buatan **student** juga ada di `Discussion-main.svelte` (586, 626, 1020, 1117, 1243, 1296: konten diskusi & jawaban). Konten buatan **teacher/admin** (deskripsi kelas, materi, kuis, event, blog, FAQ, instruksi project, catatan dosen) juga dirender `{@html}`; risikonya lebih rendah tapi akun teacher bisa menyisipkan script ke halaman student.
- **Host header juga di API**: `AuthService.php:188` membuat link verifikasi email dengan `URL::to(...)`, dan `UserService.php:446/450` menyimpan `avatar_original` dengan `URL::to(...)`. Keduanya mengikuti header Host request. Middleware `TrustHosts` dimatikan (`app/Http/Kernel.php:17`). Perlu dicek di server apakah nginx meneruskan Host asing ke Laravel.
- **Endpoint pendaftaran lama (ditemukan saat review 2026-12-08)**: `POST /registerPost`, `/user-registerPost` (v1 & v2) → `UserService::registerUser` membuat akun **langsung terverifikasi**, password 1 karakter diterima, tanpa throttle (terbukti di transaksi lokal yang di-rollback). Pengguna setuju dihapus; diserahkan ke worker backend (`ctx_f72e60475fd5`) beserta route `GET register`/`user-register` (form uji `test.register`).
- **Token di localStorage**: token API dibaca frontend dari localStorage, sehingga XSS = account takeover. Pemindahan ke cookie httpOnly adalah perubahan besar (semua request frontend + CORS), di luar cakupan SUB-12.

---

## Fase 0 — Tindakan segera (data production, pengguna jalankan)

**Tujuan**: menghentikan payload tester yang masih aktif di production dan mencabut token yang bocor di PDF.

- [ ] 0.1 Backup: `sudo -u postgres pg_dump -Fc arabic_go > /root/backup/arabic_go_pre-sub12_$(date +%F).dump && chmod 600 /root/backup/arabic_go_pre-sub12_*.dump`
- [ ] 0.2 Lihat (read-only) komentar/diskusi berisi pola script, **dari semua user** (untuk tahu apakah ada payload selain milik tester):
  ```sql
  select c.id_comment, c.commented, c.id_commented, u.username, left(c.content,120)
  from comment c join "user" u on u.id_user = c.owner
  where c.content ~* '(<script|on[a-z]+\s*=|javascript:|<iframe|<svg|<object|<embed)'
  order by c.id_comment;
  ```
  (query serupa untuk tabel diskusi, nama tabel/kolom dipastikan dulu dari `\d`).
- [ ] 0.3 Hapus hanya baris milik akun uji (`owner between 802 and 807`) yang muncul di 0.2, setelah pengguna konfirmasi daftar id-nya. Baris milik user asli (bila ada) **tidak dihapus otomatis**, dilaporkan dulu.
- [ ] 0.4 Rotasi `api_token` akun `sectest_student2` (id 803), dan sebaiknya keenam akun `sectest_*`, dengan `hash('sha256', Str::random(60))` (format sama dengan SUB-08). Tester cukup login ulang untuk mendapat token baru.
- [ ] 0.5 Verifikasi: query 0.2 tidak lagi menampilkan baris akun uji; login API akun uji tetap 200 dengan token baru.

**Selesai bila**: tidak ada payload tester tersisa di DB production dan token lama 803 tidak berlaku.

---

## Fase A — Stored XSS (Temuan #1, Tinggi)

| # | Perubahan | Repo / file | Catatan |
|---|---|---|---|
| A1 | **Sanitasi HTML di server saat simpan** untuk konten buatan user: komentar (`commentDiscussion`), diskusi (`createDiscussion`/update bila ada), jawaban. Allowlist sesuai output CKEditor 5: `p, br, strong, b, em, i, u, s, a[href: http/https/mailto], ul, ol, li, blockquote, h2–h4, code, pre`. Semua atribut `on*`, `style`, `script`, `iframe`, `img` (kecuali diputuskan lain), dan URL `javascript:` dibuang. | `esyakl-backend`: service sanitizer baru + `DiscussionService` | Rekomendasi library: `symfony/html-sanitizer` (dukung PHP 8.4, dirawat aktif). **Menambah dependency composer** → di server perlu `composer2 install --no-dev` saat deploy. |
| A2 | **Sanitasi saat baca** (output API) untuk field yang sama, supaya data lama yang sudah tersimpan ikut netral tanpa migrasi data. | `esyakl-backend`: `DiscussionService` (format komentar/diskusi), `BlogService` (komentar blog) | Bisa dilepas nanti setelah data lama dibersihkan. |
| A3 | **Frontend**: bungkus `{@html}` untuk konten buatan user dengan DOMPurify (`Comment-Item.svelte:103`, `Discussion-main.svelte` 586/626/1020/1117/1243/1296). | `arabic-go.com` | Lapis kedua. Build frontend ±5 menit, deploy via rsync + `pm2 reload Arabic-Go`. |
| A4 | (Opsional, fase berikutnya) DOMPurify juga untuk konten buatan teacher/admin (`deskripsi_kelas`, materi, kuis, event, blog, FAQ, instruksi). | `arabic-go.com` | Perlu dicek tidak merusak format materi (tabel, gambar, teks Arab). |
| A5 | (Ditunda) Content-Security-Policy. Mulai `Content-Security-Policy-Report-Only` di nginx `arabic-go.com`. | nginx | Sapper memakai inline script untuk hydration dan memuat CKEditor/Chart.js/Midtrans/Google dari CDN, jadi CSP ketat butuh hash/nonce. Dikerjakan terpisah. |
| A6 | (Di luar SUB-12) Pindah token ke cookie `httpOnly`+`Secure`. | backend + frontend | Perlu plan sendiri. |

**Uji A**: feature test sanitizer memakai payload dari laporan (`<img src=x onerror=...>`, `<script>`, `<a href="javascript:...">`, `<svg onload=...>`) → tersimpan tanpa script; format CKEditor biasa (bold, list, link https) tetap utuh. Uji manual: kirim payload via `POST /comment` lalu buka `blog-detail?id=5` dengan akun lain → tidak ada alert.

---

## Fase B — Host Header Injection (Temuan #2, Sedang)

| # | Perubahan | Repo / file |
|---|---|---|
| B1 | `base_url` admin tidak lagi diambil mentah dari `HTTP_HOST`: hanya host dalam allowlist (`admin.arabic-go.com`, `admin.arabic-go.com.test`, `localhost`) yang dipakai; selain itu jatuh ke `https://admin.arabic-go.com/`. Lokal dev tetap jalan. | `admin.arabic-go.com/application/config/config.php` |
| B2 | nginx: tolak Host yang tidak dikenal (`return 444`) di server block admin, API, dan frontend. Server memakai nginx 1.18 (belum ada `ssl_reject_handshake`), jadi pakai cek `$host` per server block atau satu `default_server` catch-all. | nginx (pengguna, di server) |
| B3 | API Laravel: aktifkan `TrustHosts` (`api.arabic-go.com`) dan/atau `URL::forceRootUrl(config('app.url'))` + pastikan `APP_URL=https://api.arabic-go.com` di `.env` prod, supaya link verifikasi email dan URL avatar tidak mengikuti Host. | `esyakl-backend`: `app/Http/Kernel.php`, `AppServiceProvider` |
| B4 | Audit `base_url()/site_url()` di email notifikasi admin (bila ada). | `admin.arabic-go.com` |

**Cek awal di server (read-only)** sebelum B2/B3:
```bash
curl -sk -o /dev/null -w "%{http_code}\n" -H "Host: evil-test.example" https://api.arabic-go.com/faq
curl -sk -H "Host: evil-test.example" https://admin.arabic-go.com/ | grep -o 'https://evil-test[^"]*' | head -3
grep -n "APP_URL" /var/www/api.arabic-go.com-l13/.env
grep -Rn "default_server\|server_name" /etc/nginx/sites-enabled/
```

**Uji B**: ulangi PoC tester (`Host: evil-attacker.com` ke `/` dan `POST /login/check`) → 444/koneksi ditolak, atau URL tetap `https://admin.arabic-go.com/`. Login admin normal tetap jalan.

---

## Fase C — User enumeration `/register` (Temuan #3, Sedang)

| # | Perubahan | Repo / file |
|---|---|---|
| C1 | Urutan validasi dibalik: format email, panjang password, dan "password ga sama" dicek **sebelum** cek email terdaftar. | `esyakl-backend`: `AuthService::register` |
| C2 | Bila email sudah terdaftar: respons **identik** dengan pendaftaran baru (HTTP 200, plain text `check your email :)`). Sebagai gantinya, kirim email ke pemilik akun: "Ada percobaan pendaftaran dengan email Anda. Bila lupa password, gunakan Lupa Password." Template mail baru. | `AuthService`, `app/Mail/*`, `resources/views/mail/*` |
| C3 | Pengiriman email (verifikasi akun baru maupun notifikasi C2) dilakukan **setelah respons** (`afterResponse`, pola SUB-10) agar waktu respons setara. | `AuthService` |
| C4 | Frontend tidak wajib diubah: cabang `"email sudah ada"` di `Sign-up-content.svelte:230` menjadi tidak terpakai. Opsional dirapikan saat deploy frontend Fase A3. | `arabic-go.com` |
| C5 | Feature test: email terdaftar vs baru → status, header Content-Type, dan body identik; akun baru tetap tercipta + email verifikasi; akun lama tidak berubah + email notifikasi terkirim. | `tests/Feature` |

**Keputusan yang dibutuhkan (C3)**: sekarang bila email verifikasi gagal terkirim, akun baru dihapus dan API membalas 503. Respons 503 itu hanya muncul untuk email baru, jadi tetap membocorkan status. Opsi: (a) selalu balas 200 + kirim setelah respons, log bila gagal (user bisa daftar ulang / pakai Lupa Password); (b) biarkan 503 (kebocoran kecil, hanya saat SMTP error). Rekomendasi: (a).

**Uji C**: PoC tester (email `sectest.student1@mail.test` vs email acak) → respons identik.

---

## Batch 2 (2026-12-08, pengguna: "barengan saja semua", push & deploy ketiga repo bersamaan)
- Backend A6 (cookie httpOnly `ag_token`) → worker `ctx_14d09f518f8b`. Kontrak bersama: scratchpad `contract-a6.md` (sentinel `cookie` di localStorage, header `X-Auth-Mode: cookie`, POST `auth/session` untuk migrasi, POST `logout`, CORS credentials).
- Frontend A3 + A4 (DOMPurify semua `{@html}`), A5 (CSP nonce di `server.js`, `CSP_MODE=enforce|report|off` sebagai saklar rollback), A6 sisi frontend → worker `ctx_f143c43db084`.
- B2 nginx + Fase 0: dijalankan pengguna di server saat deploy (lihat runbook di bawah).

### Runbook server (pengguna) untuk batch 2
1. Read-only, sebelum deploy:
   ```bash
   grep -Rn "server_name\|listen\|default_server" /etc/nginx/sites-enabled/
   ```
2. Fase 0 (kapan saja): backup → query 0.2 → hapus baris akun uji → rotasi token `sectest_*` (perintah lengkap disiapkan Claude setelah output 0.2).
3. B2: di tiap server block 443 tambahkan cek host (contoh API):
   ```nginx
   if ($host !~* ^api\.arabic-go\.com$) { return 444; }
   ```
   admin: `^admin\.arabic-go\.com$`, frontend: `^(www\.)?arabic-go\.com$`. Backup conf dulu, `nginx -t`, lalu `systemctl reload nginx`. Detail final disesuaikan dengan output langkah 1.
4. Deploy ketiga repo: API (`git pull`, `php8.4 /usr/local/bin/composer2 install --no-dev -o`, config/route/view cache, reload php8.4-fpm), admin (`git pull`), frontend (build di /tmp lalu rsync + `pm2 reload Arabic-Go`, seperti deploy 2026-12-03).
5. Rollback CSP cepat: `CSP_MODE=report pm2 reload Arabic-Go --update-env`.

## Urutan kerja yang disarankan

1. **Fase 0** (hari ini, data saja, tanpa deploy kode).
2. **A1 + A2** (backend, menutup XSS untuk data baru dan lama) → deploy API.
3. **C1–C3, C5** (backend, kecil) → bisa satu deploy dengan langkah 2.
4. **B1** (admin) + **B3** (API) → deploy, lalu **B2** nginx oleh pengguna.
5. **A3** (+ C4 opsional) frontend → build & deploy frontend.
6. A4, A5 menyusul; A6 plan terpisah.

Setiap langkah yang live: Notion → isi Penyebab, Perbaikan, Tanggal Diperbaiki, Status **Butuh Retest**; tambah baris di bagian "Perilaku endpoint" dan "Hasil verifikasi pengembang".

## Keputusan yang perlu dari pengguna
1. Library sanitizer: `symfony/html-sanitizer` (menambah dependency composer) — setuju?
2. Opsi C3: (a) selalu 200 atau (b) tetap 503 saat SMTP gagal.
3. Apakah `img` boleh di komentar/diskusi (CKEditor bisa menyisipkan gambar via URL)? Rekomendasi: tidak, kecuali memang dipakai.
4. Pelaksana: dikerjakan Claude langsung, atau diserahkan ke Antigravity lalu Claude review (seperti SUB-10).

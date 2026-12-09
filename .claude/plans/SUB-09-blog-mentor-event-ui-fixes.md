# Sub-Plan 09: Perbaikan Temuan Uji Fungsional (Blog, Profil Pengajar, Event)

- **ID Plan**: SUB-09
- **Fokus**: 7 temuan uji fungsional pada halaman Blog, Mentor, dan Event
- **Estimasi Waktu**: ~2–3 jam (di luar waktu input data oleh admin)
- **Tingkat Risiko**: Rendah. Sebagian besar perbaikan ada di frontend dan data, bukan di logika backend.
- **Scope**: Frontend (`arabic-go.com`), backend (`esyakl-backend`), server (`admin.arabic-go.com` untuk file media)

---

## 🧾 Daftar Temuan (dari laporan uji)
| No | Temuan | Halaman | Ditangani di |
|---|---|---|---|
| 1 | Judul artikel bisa diklik dan halaman baca terbuka lengkap, tetapi **thumbnail header artikel tidak muncul** | `/blog-detail` | **9.1** |
| 2 | Ikon **LinkedIn** di profil pengajar tidak aktif / tidak bisa diklik | `/mentors` | **9.2** |
| 3 | Ikon **Facebook** di profil pengajar tidak aktif / tidak bisa diklik | `/mentors` | **9.2** |
| 4 | Ikon **Instagram** di profil pengajar tidak aktif / tidak bisa diklik | `/mentors` | **9.2** |
| 5 | Bagian **Lokasi Event** kosong, tanpa daftar lokasi atau kotak centang | `/events` | **9.3 + 9.4** |
| 6 | Item event tidak bisa diklik karena **data event kosong** | `/events` | **9.3 + 9.4** |
| 7 | Tombol di detail event tidak bisa diklik karena halaman detail event tidak bisa diakses (data kosong) | `/event-detail` | **9.3** (diuji ulang di 9.5) |

---

## 🔎 Hasil Investigasi (2026-11-21, GET ke API production + kode lokal)

### Temuan 1: thumbnail blog 404, dan masalahnya lebih luas dari blog
- API `GET https://api.arabic-go.com/blog/3` mengembalikan `image: https://admin.arabic-go.com/uploads/media/blog_20231116161449.jpg`. Format URL-nya benar dan **sama persis dengan kode server lama** (`esyakl-server/app/Http/Controllers/API/BlogController.php:36`). Ini **bukan regresi dari upgrade L13**.
- Keempat gambar blog (`blog_20231116161449.jpg`, `blog_20231116162411.jpg`, `blog_20231116161543.jpg`, `blog_20231116162613.png`) mengembalikan **HTTP 404**.
- ⚠️ **Thumbnail kelas** di path yang sama (`kelas_20230123135815.jpg`, `kelas_20231116160306.png`, dst.) juga **404**. Halaman katalog kelas kemungkinan juga tanpa gambar.
- Respons 404 itu memasang cookie session CodeIgniter. Artinya nginx tidak menemukan file statis lalu meneruskan request ke `index.php` CI. Dugaan: **folder `uploads/media` di `/var/www/admin.arabic-go.com` hilang, kosong, atau pindah lokasi.** Ini harus dipastikan di server (9.1).
- Frontend: [Blog-detail.svelte:110](../../../arabic-go.com/src/components/Blog-detail.svelte#L110) `<img src={blogData.image}>` tanpa fallback, jadi gambar yang 404 tampil sebagai ruang kosong atau ikon gambar rusak.

### Temuan 2–4: ikon sosial media pengajar
- Ini **perilaku yang disengaja di kode**, karena data link-nya kosong. [Mentor-list.svelte:72-105](../../../arabic-go.com/src/components/Mentor-list.svelte#L72-L105) hanya membuat `<a href>` bila link terisi. Bila kosong, ikon ditampilkan redup (`opacity-50`) tanpa link.
- Data `GET /mentor` di production (6 pengajar):
  - 3 pengajar `social_media: null`, 2 pengajar semua link `""`.
  - Hanya 1 yang terisi: Salman, `instagram: "@salmanananda.ms"`. Nilainya **handle, bukan URL**, sehingga bila diklik `href="@salmanananda.ms"` menjadi link relatif ke `arabic-go.com/@salmanananda.ms` (rusak).
- Masalah kualitas data tambahan: satu pengajar bernama `riskaanjani1507@gmail.com` (nama diisi email, sehingga email pribadi tampil publik di halaman Mentor), dan 3 pengajar tanpa foto/jabatan.
- Backend [UserService.php:298-303](../../app/Services/UserService.php#L298-L303) hanya `json_decode` kolom `social_media`, tanpa normalisasi.

### Temuan 5–7: event kosong
- `GET https://api.arabic-go.com/event` mengembalikan `{"code":200,"message":"Not Found, You have nothing achieved yet."}` **tanpa field `data`**.
- Tabel `event` di dump lokal (backup 2026-11-05) **kosong (0 baris)**. Backend [EventService.php:58](../../app/Services/EventService.php#L58) hanya menampilkan event yang `end >= sekarang`, sama seperti kode lama.
- Filter "Lokasi Event" **tidak punya daftar sendiri**. Isinya dibentuk dari `event.place` setiap event ([Event-list.svelte:95-104](../../../arabic-go.com/src/components/Event-list.svelte#L95-L104)). Tanpa event, filter otomatis kosong.
- Jadi temuan 5, 6, dan 7 punya **satu akar masalah: tidak ada event aktif.** Yang kurang dari sisi UI: tidak ada pesan "Belum ada event" dan filter lokasi tampil sebagai kotak kosong.

---

## 📋 Sub-Sub Langkah

Perintah ke agen: **"Kerjakan 9.1"**, **"Kerjakan 9.2"**, dst. Urutan bebas, kecuali 9.5 yang dikerjakan paling akhir.

| Kode | Judul | Temuan | Siapa | Status |
|---|---|---|---|---|
| **9.1** | Pulihkan file media `admin.arabic-go.com/uploads/media` + fallback gambar di frontend | 1 (+ thumbnail kelas) | Pengguna di server, Claude siapkan perintah & patch frontend | 🟡 C selesai di lokal; A/B (file di server) menunggu |
| **9.2** | Ikon sosial media pengajar: normalisasi link + perbaikan tampilan + data | 2, 3, 4 | Claude (kode), admin (data) | 🟡 A & B selesai di lokal; C (data pengajar) menunggu |
| **9.3** | Pastikan data event di server, lalu buat event aktif | 5, 6, 7 | Pengguna/admin | ⚪ Menunggu (perlu admin panel) |
| **9.4** | Empty state halaman Event (pesan kosong + filter lokasi) | 5, 6 | Claude (kode frontend) | 🟢 Selesai di lokal |

### Progres 2026-11-21 (belum di-commit, belum di-deploy)
**Backend `esyakl-backend`** (778 tests OK, termasuk 21 test baru):
- Baru: [app/Helpers/SocialMediaHelper.php](../../app/Helpers/SocialMediaHelper.php). Handle/URL dinormalisasi menjadi URL `https://` di domain platform, nilai lain menjadi `null`. `javascript:`, `data:`, dan domain asing ditolak.
- [app/Services/UserService.php](../../app/Services/UserService.php) `getMentors()` memakai helper itu. `social_media` sekarang selalu `{linkedin, facebook, instagram}` (sebelumnya bisa `null`). Dicek di lokal: Instagram Salman menjadi `https://www.instagram.com/salmanananda.ms`.
- Baru: [tests/Unit/Helpers/SocialMediaHelperTest.php](../../tests/Unit/Helpers/SocialMediaHelperTest.php).

**Frontend `arabic-go.com`** (kelima komponen ter-compile dengan svelte 3.59.2, DOM + SSR):
- `Mentor-list.svelte`: hanya ikon dengan link `http(s)` yang dirender, yang kosong disembunyikan. Tinggi baris ikon tetap 24px agar kartu seragam. Ditambah `aria-label` dan `rel="noopener noreferrer"`.
- `Blog-detail.svelte`, `Blog-list.svelte`: gambar disembunyikan bila kosong atau gagal dimuat (`on:error`). **Bug ikut diperbaiki**: di daftar blog tanpa `?lang=`, `src` dirangkai menjadi `` `${activeUrl}}image/${blog.image}` `` (ada `}` berlebih, dan `image` sudah URL penuh). Sekarang langsung `blog.image`.
- `Event-list.svelte`: filter Lokasi menampilkan "Belum ada lokasi event" saat kosong. Pencarian tidak lagi crash (`undefined.filter`) saat data event kosong. **Bug ikut diperbaiki**: `id` checkbox lokasi (`learningPath_{i+1}`) tidak cocok dengan `for` label (`learningPath_{i}`), sehingga klik label mencentang lokasi yang salah.
- `Event-detail.svelte`: ID event yang tidak ada (API membalas HTTP 404) dulu membuat halaman macet di "Loading Event". Sekarang tampil pesan "Event tidak ditemukan" + tombol kembali ke daftar event.

**Deploy backend: SELESAI 2026-11-21**, server di `e368f47` (`git pull`, `composer2 dump-autoload -o` dengan `COMPOSER_ALLOW_SUPERUSER=1`, config/route/view cache, reload php8.4-fpm). Terverifikasi: `/mentor` tanpa SECTEST, Instagram Salman berupa URL penuh, `/faq` 200, tidak ada error baru di `laravel.log`. **Deploy frontend: SELESAI 2026-11-21** (pm2 `Arabic-Go`, port 3000, `/var/www/arabic-go.com` branch `dev/update-system`): `git pull`, `npm run build` (4m34s), `pm2 reload Arabic-Go`. Backup build lama di `/root/backup/frontend-build_<tanggal_jam>`. Terverifikasi: semua halaman 200, bundle baru `client.84876478.js` memuat teks/markup baru (events, event-detail, mentors). Sisa: 9.1-A (file media 404), 9.3 (buat event), 9.5 (uji ulang di browser).

**9.1-A hasil investigasi server (2026-11-21)**:
- `uploads/media` **tidak ada**. `uploads/` dibuat ulang 2026-11-16 (root:root, hanya berisi `project/`). Kode admin bertanggal 2025-06-02, dan `.gitignore` admin mengabaikan `uploads/*`, jadi gambar kemungkinan sudah hilang sejak redeploy admin Juni 2025. Tidak ditemukan di `assets/media` mana pun maupun di `arabic-go.com-backup-2026-11-17.tar.gz` (isinya hanya frontend; izin diubah ke 600).
- Data terdampak: **4 blog, 11 kelas** (event 0).
- Akar masalah upload gagal diam-diam: controller admin memanggil `mkdir('./uploads/media')`, tetapi `uploads/` milik root sedangkan PHP berjalan sebagai www-data, sehingga `upload_file()` gagal dan record tersimpan tanpa gambar. Aturan upload: `jpg|jpeg|png|svg`, maks 3000 KB, nama file diganti otomatis.
- **DONE**: `uploads/media` dibuat (www-data:www-data 755). nginx admin mendapat `include snippets/admin-uploads.conf` (di atas `location ~ \.php$`): `location ^~ /uploads/` menolak `.php/.phtml/.phar` (403), memasang `nosniff` dan CSP `sandbox` (mitigasi stored XSS lewat SVG). Backup conf: `/root/backup/nginx-admin_2026-11-21.conf`. Terverifikasi: php 403, png 200, home 200.
- **Sisa**: upload ulang gambar 4 blog + 11 kelas lewat admin panel (sumber gambar asli: tim/Zaidan/snapshot VPS).

Catatan lama: backend perlu `git pull` + `php8.4 artisan config:cache route:cache` di `/var/www/api.arabic-go.com-l13`. Frontend perlu build ulang di server (`npm run build` / proses yang biasa dipakai).
| **9.5** | Uji ulang 7 temuan di production & laporan | 1–7 | Claude (browser) + pengguna | ⚪ Menunggu |

---

### 9.1 — File Media 404 (Thumbnail Blog & Kelas)
**A. Cek di server (read-only, pengguna jalankan, tempel output-nya):**
```bash
ls -ld /var/www/admin.arabic-go.com/uploads /var/www/admin.arabic-go.com/uploads/media
ls /var/www/admin.arabic-go.com/uploads/media | wc -l
find / -name 'blog_20231116161449.jpg' -not -path '/proc/*' 2>/dev/null
grep -n "root\|location" /etc/nginx/sites-enabled/admin* | head -30
```
**B. Perbaikan, tergantung hasil A:**
- File ada di lokasi lain → pindahkan/symlink ke `uploads/media` (atau sesuaikan `root` nginx admin).
- File hilang → pulihkan dari backup (`/root/api-src.tgz` tidak berisi file admin, jadi cek backup admin panel, repo admin, atau minta file asli ke tim). Bila tidak ada backup, admin upload ulang gambar blog & kelas lewat admin panel.
- Folder ada tapi permission salah → `chmod`/`chown` agar nginx (`www-data`) bisa membaca.
- ⛔ Jangan menambahkan eksekusi PHP di folder upload (lihat aturan deny `.php` yang sudah ada di vhost API).

**C. Frontend (defensif):** di [Blog-detail.svelte:110](../../../arabic-go.com/src/components/Blog-detail.svelte#L110) dan kartu di `Blog-list.svelte`, tambahkan fallback `on:error` ke gambar placeholder, dan sembunyikan elemen gambar bila `image` kosong. Terapkan pola yang sama di kartu kelas bila 9.1-A menunjukkan thumbnail kelas juga hilang.

**Selesai bila**: `curl -o /dev/null -w '%{http_code}' https://admin.arabic-go.com/uploads/media/blog_20231116161449.jpg` = `200`, dan halaman blog detail menampilkan thumbnail.

---

### 9.2 — Ikon Sosial Media Pengajar
**A. Backend** ([UserService.php:298-303](../../app/Services/UserService.php#L298-L303)): normalisasi `social_media` di endpoint `/mentor`:
- Handle `@nama` atau `nama` → URL penuh (`https://instagram.com/nama`, `https://facebook.com/nama`, `https://www.linkedin.com/in/nama`).
- Hanya izinkan skema `https://`. Tolak `javascript:` dan sejenisnya (cegah XSS lewat `href`).
- Selalu kembalikan objek `{linkedin, facebook, instagram}` (bukan `null`), dengan nilai `null` bila kosong. Kontrak lama tetap aman karena frontend sudah memeriksa `null`/`""`.
- Tambah unit test untuk normalisasi dan penolakan skema berbahaya.

**B. Frontend** ([Mentor-list.svelte:72-105](../../../arabic-go.com/src/components/Mentor-list.svelte#L72-L105)):
- ✅ **Keputusan pengguna (2026-11-21): ikon yang link-nya kosong DISEMBUNYIKAN.**
  - Hapus cabang `{:else}` yang merender ikon redup (`opacity-50`), termasuk blok ketika `social_media == null` (baris 103-105).
  - Bila ketiga link kosong, sembunyikan seluruh baris ikon (jangan sisakan `div` kosong yang memakan ruang). Pastikan tinggi kartu mentor tetap seragam.
  - Ikon yang tampil selalu berupa `<a target="_blank" rel="noopener noreferrer">` dengan URL hasil normalisasi 9.2-A.
- Tambahkan `aria-label` pada link agar aksesibel (mis. `aria-label="Instagram {mentor.name}"`).

**C. Data (admin/pengajar):** minta pengajar mengisi link sosial media di profil, dan perbaiki nama pengajar yang berisi email (`riskaanjani1507@gmail.com`). Email pribadi itu saat ini tampil publik.

**Selesai bila**: tidak ada ikon yang tampak bisa diklik tetapi tidak berfungsi, dan link Instagram Salman membuka `https://instagram.com/salmanananda.ms`.

---

### 9.3 — Data Event
**A. Cek di server (read-only):**
```bash
sudo -u postgres psql arabic_go -c "select count(*) total, count(*) filter (where \"end\" >= extract(epoch from now())) aktif from event;"
sudo -u postgres psql arabic_go -c "select id_event, title, place, status, to_timestamp(start)::date mulai, to_timestamp(\"end\")::date selesai from event order by \"end\" desc limit 10;"
```
**B. Tindakan:**
- `total = 0` → admin membuat minimal 1 event aktif lewat admin panel (`admin.arabic-go.com`), lengkap dengan `place`, gambar, dan tanggal selesai di masa depan. Jangan insert manual lewat SQL kecuali disepakati, supaya data sesuai format admin panel.
- `total > 0` tapi `aktif = 0` → semua event sudah lewat. Ini perilaku normal, cukup buat event baru.
- Bila hanya butuh untuk pengujian: buat event uji yang jelas penandanya (mis. judul `[UJI] ...`) dan hapus setelah 9.5.

**Selesai bila**: `GET /event` mengembalikan `data` berisi ≥1 event, filter Lokasi Event menampilkan checkbox, dan halaman detail event terbuka.

---

### 9.4 — Empty State Halaman Event (Frontend)
- [Event-list.svelte](../../../arabic-go.com/src/components/Event-list.svelte): bila `eventData` kosong/`undefined`, tampilkan pesan *"Belum ada event saat ini"* / *"No events available yet"* sesuai bahasa, alih-alih area kosong.
- Bagian **Lokasi Event**: bila `tempEventLocationFilter` kosong, tampilkan teks *"Belum ada lokasi"* atau sembunyikan seluruh bagian filter.
- Pastikan halaman `/event-detail?id=<tidak ada>` menampilkan pesan "Event tidak ditemukan" dan tombol kembali, bukan halaman rusak.
- Tidak ada perubahan backend. Kontrak `/event` (HTTP 200 tanpa `data` saat kosong) tetap dipertahankan demi kompatibilitas.

**Selesai bila**: dengan data event kosong (lokal), halaman Event menampilkan pesan kosong yang jelas tanpa error di console.

---

### 9.5 — Uji Ulang & Laporan
- Uji ulang ketujuh temuan di `https://arabic-go.com` (Claude bisa memakai browser Chrome bila diizinkan), lengkap dengan screenshot sebelum/sesudah.
- Tandai status setiap temuan di tabel "Daftar Temuan": ✅ Fixed / 🟡 Butuh data / ❌ Masih gagal.
- Jalankan test suite backend bila 9.2-A diubah (baseline 757 tests).
- Hapus event uji `[UJI]` bila dibuat di 9.3.

---

## ✅ Kriteria Keberhasilan (Acceptance Criteria)
1. Thumbnail di halaman baca artikel tampil (HTTP 200 dari `admin.arabic-go.com/uploads/media/`), dan thumbnail kelas juga ikut pulih.
2. Ikon sosial media pengajar: yang punya link bisa diklik dan membuka URL benar, yang kosong tidak tampak seperti tombol rusak.
3. Halaman Event menampilkan event aktif dengan filter lokasi berisi. Saat data kosong, muncul pesan "Belum ada event".
4. Detail event terbuka dan tombolnya bisa diklik (bila ada event).
5. Tidak ada regresi di test suite backend.

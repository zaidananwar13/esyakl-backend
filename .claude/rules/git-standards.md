# Git Standards — Commit, Branch & Rilis (3 Repo Arabic-Go / E-Syakl)

Ketiga repo produksi memakai **`main`** sebagai satu-satunya branch sumber rilis server:

| Repo | Branch QA Prioritas (Disatukan ke `main`) | Target di VPS |
|---|---|---|
| `esyakl-backend` | `upgrade/laravel-13` → `main` | `/var/www/api.arabic-go.com` |
| `arabic-go.com` | `dev/update-system` → `main` | `/var/www/arabic-go.com` |
| `admin.arabic-go.com` | `main` | `/var/www/admin.arabic-go.com` |

> **Status CI/CD:** GitHub Actions untuk auto-deploy **belum dipakai** dulu. Rilis ke server dijalankan manual lewat skrip deploy (`releases/` + `shared/` + `current`).
> **Peringatan `admin.arabic-go.com`:** Jangan push perubahan ke `admin.arabic-go.com` sebelum `.github/workflows/deploy.yml` (`appleboy/scp-action`) dinonaktifkan/dihapus agar push tidak menimpa `/var/www/admin.arabic-go.com` secara otomatis.

---

## 1. Sebelum Commit — Cek di Laptop

1. Cek perubahan dan status:
   ```powershell
   git status
   git diff
   ```
2. Verifikasi sesuai repo:
   - **`esyakl-backend`:** `php artisan test` (pastikan tidak menambah kegagalan di luar daftar test lama yang diketahui) dan `composer audit`.
   - **`arabic-go.com`:** `npm run build` lulus.
   - **`admin.arabic-go.com`:** cek sintaks PHP (`php -l` pada file berubah).
   - Perubahan dokumen saja (`*.md`, `.claude/`) boleh tanpa build/test.

**Jangan pernah ter-commit:**
- `.env`, `.env.*` selain `.env.example`, `deploy.env`, kunci SSH, token API, password, URL ping Healthchecks, token bot Telegram, konfigurasi `rclone`.
- `admin.arabic-go.com/application/config/database.php` yang berisi kredensial produksi (harus di `shared/`).
- `esyakl-backend/config/session.php` (sudah di `.gitignore`).
- Dump database (`*.sql`, `*.sql.gz`, `*.dump`), arsip zip (`*.zip`), log lokal (`*.log`), script batch lokal (`*.bat`), dan unggahan user (`storage/app/`, `public/user-profile/`, `uploads/`).
- `vendor/`, `node_modules/`, `__sapper__/`, `public/hot`, `public/storage`.

Jika rahasia terlanjur ter-commit → **rotate rahasianya lebih dulu**, baru bersihkan riwayat Git.

---

## 2. Format Pesan Commit

Gunakan [Conventional Commits](https://www.conventionalcommits.org/) dalam **Bahasa Indonesia**:

```text
<tipe>(<modul>): <ringkasan singkat, huruf kecil, tanpa titik>

<badan opsional: KENAPA berubah — bukan daftar file>
```

| Tipe | Untuk |
|---|---|
| `feat` | Fitur / perilaku baru |
| `fix` | Perbaikan bug / celah keamanan |
| `refactor` | Ubah struktur kode tanpa ubah perilaku |
| `perf` | Optimasi query / performa |
| `test` | Penambahan atau perbaikan test |
| `docs` | Dokumentasi (`.claude/`, `deploy/*.md`) |
| `chore` | Dependensi, `.gitignore`, konfigurasi |
| `deploy` | Skrip deploy & konfigurasi server (`deploy/`) |

Aturan:
- Satu commit = satu perubahan yang utuh.
- Ringkasan ≤ ±72 karakter; jangan tulis password, token, atau data pribadi user di pesan commit.
- Di PowerShell Windows, pakai **kutip tunggal** dan satu `-m` per paragraf (tanpa heredoc/`EOF`; tanda kutip tunggal di dalam teks ditulis dua kali `''`):
  ```powershell
  git add deploy/deploy-api.sh
  git commit -m 'deploy(api): tambah skrip deploy zero-downtime' -m 'Menyatukan rilis ke struktur releases/shared/current tanpa menyentuh migrate.'
  ```

---

## 3. Aturan Branch & Rilis Server

| Branch | Fungsi | Catatan |
|---|---|---|
| `main` | Kode siap produksi untuk di-deploy skrip server | Hanya terima perubahan yang sudah diuji |
| `develop` | Integrasi / uji fitur | Opsional untuk pekerjaan paralel |
| `fitur/…`, `fix/…` | Pekerjaan baru atau perbaikan bug | Diuji lokal sebelum masuk `main` |

Aturan wajib rilis:
1. **Jangan jalankan `php artisan migrate` di `esyakl-backend`** selama file migrasi vs tabel produksi belum direkonsiliasi. Jika suatu saat skema diubah, ikuti pola *expand → contract* (tambah kolom nullable/default dulu; hapus/rename kolom di rilis berikutnya setelah kode lama tidak membacanya).
2. **Jangan deploy Jumat sore, malam, atau menjelang libur** kecuali perbaikan darurat.
3. Setelah skrip deploy selesai, selalu cek endpoint produksi dan simpan kemampuan `--rollback` (minimal 5 rilis terakhir).

---

## 4. Yang Dilarang

- `git push --force` / `--force-with-lease` ke `main`.
- Mengedit file kode PHP/JS langsung di `/var/www/.../current/` (hilang saat rilis berikutnya dan merusak konsistensi rilis).
- Menjalankan `git commit` atau `git push` otomatis oleh agen AI tanpa permintaan/persetujuan eksplisit user untuk setiap eksekusi.

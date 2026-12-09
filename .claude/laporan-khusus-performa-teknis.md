# Laporan Teknis Khusus: Optimasi Performa Full-Stack Sistem Arabic-Go

**Repositori Terkait:** `esyakl-backend` (`45c92a3`), `arabic-go.com` (`ae494a2`, `94c083e`, `315b5ee`), `admin.arabic-go.com` (`1a2f4b2`)  
**Periode Sprint:** 26 November – 3 Desember 2026  
**Target:** Eliminasi *N+1 queries*, pengurangan *write amplification* & *render-blocking assets*, serta percepatan query PostgreSQL (*zero-downtime*).

---

## 1. Ringkasan Metrik Teknis (Before vs After)

| Lapisan | Metrik / Modul | Sebelum Optimasi | Sesudah Optimasi | Mekanisme Teknis |
|---|---|---|---|---|
| **Backend API** | Query `POST /my-class/classroom` | **16.298 query** per request | **34 query** per request (**-99,79%**) | Batch-load relasi via `whereIn()`, `groupBy()`, `keyBy()`, & chunking |
| **Backend API** | Cakupan Optimasi N+1 | Loop query di 9 service | **9 service** teroptimasi | `Classroom`, `Class`, `MyClass`, `Overview`, `Discussion`, `Blog`, `Event`, `Kategori`, `Quiz` |
| **Backend API** | Penulisan `user_log` (`CheckApiToken`) | 1 `INSERT` di setiap request API | Maks **1 `INSERT` / 60 detik / user** | `Helper::touchUserActivity()` memakai `Cache::add()` (*atomic lock window*) |
| **Backend API** | Kalkulasi `today_spent` & `monthly_spent` | Load seluruh baris `user_log` ke PHP | Agregasi langsung di **SQL** | Filter timestamp & sum di level query builder (`MyClassService`, `UserService`) |
| **Backend API** | Endpoint Publik `overview-1..5` | Query ulang ke DB tiap request | **Cache 120 detik** | `Cache::remember()` via config `PUBLIC_CACHE_SECONDS` |
| **Backend API** | Generate PDF Sertifikat (`class/complete`) | Sinkronus (menahan HTTP response) | **Deferred (`app()->terminating`)** | Row DB disimpan dulu; DomPDF dirender pasca-response (`fastcgi_finish_request`) |
| **PostgreSQL** | Index Relasi & Partial Index | *Sequential Scan* tanpa index relasi | **31 Index `CONCURRENTLY`** di **25 tabel** | Single-column B-Tree (jaga heap/TID order) + 2 partial index `user_log` |
| **Frontend Web** | Script *Render-Blocking* (`template.html`) | **~700 KB** (`CKEditor` ~0,5 MB + `Chart.js` ~0,2 MB) | **0 KB** saat initial load | Dynamic *on-demand loader* (`src/lib/loadScript.js`) dengan promise deduplication |
| **Frontend Web** | Request Duplikat & Paralel | `classroom` (2 req), `Learning Path` (2 req) | **1 req** masing-masing (**-50%**) | In-flight sharing (`src/lib/classroomRequest.js`) & `Promise.all` silabus |
| **Frontend Web** | Preload, Prefetch & UI Loading | Blocking `preload()`, layar kosong | **Non-blocking**, `sapper:prefetch`, **25+ Skeleton** | `src/components/Skeleton.svelte`, `loading="lazy"`, `decoding="async"` |
| **Admin Panel** | DataTables, Dashboard & Builder | *Client-side* penuh; `KTBlockUI`; N+1 | **6 DataTables Server-Side** & `COUNT(*)` | `Datatables::server_side_options()` (`ILIKE` + `fast_count`), `skeleton.css` |

---

## 2. Rincian Arsitektur Perbaikan per Lapisan

### A. Backend API (`esyakl-backend` — Commit `45c92a3`, 15 files, +971 / -432 lines)
1. **Batch Loading & Eliminasi N+1 (`app/Services/`):**
   - **`ClassroomService`:** Memuat seluruh `Syllabus`, `ClassLecture`, agregasi `LectureRating` (`AVG(rating) GROUP BY id_lecture`), `QuizSection`, `Question`, `Option`, dan `QuizAnswer` dengan `whereIn()` (+ chunking untuk `id_question` dan `id_quiz_student`), memangkas `POST /my-class/classroom` dari **16.298 query → 34 query**.
   - **`OverviewService`:** Menghitung jumlah silabus (`COUNT(*) GROUP BY id_class`) dan rating kelas (`COUNT(*)`, `SUM(star)`) dalam query agregasi tunggal serta batch-load reviewer (`User::whereIn()`).
   - **`ClassService`, `MyClassService`, `DiscussionService`, `BlogService`, `EventService`, `KategoriService`, `QuizService`:** Mengganti pemanggilan relasi di dalam `foreach` menjadi pre-fetch map (`keyBy`/`groupBy`), plus penguncian `ORDER BY id` eksplisit pada riwayat kuis dan testimoni agar deterministik.
2. **Throttling Write Log & Konfigurasi (`config/app-settings.php`):**
   - `CheckApiToken` memanggil `Helper::touchUserActivity($id)` dengan `Cache::add('user_log:activity:' . $id, 1, 60)` (dapat diatur lewat ENV `ACTIVITY_LOG_THROTTLE_SECONDS`, `0` untuk menonaktifkan).
   - `PUBLIC_CACHE_SECONDS=120` untuk cache `overview-1..5`.
   - `DEFER_CERTIFICATE_PDF=true` untuk menunda rendering DomPDF di `CertificateService` ke fase `app()->terminating()`.

### B. Database PostgreSQL (`database/sql/2026_12_03_performance_indexes.sql`)
- Terdiri dari **31 index** pada **25 tabel** inti menggunakan `CREATE INDEX CONCURRENTLY IF NOT EXISTS` (wajib dijalankan **di luar transaksi** dan **setelah deploy kode** agar tidak mengunci operasi tulis):
  - **2 Partial Index `user_log`:** `user_log_activity_idx (id_user, id_user_log) WHERE status = false` dan `user_log_login_idx (id_user, id_user_log) WHERE status = true`.
  - **29 Single-Column B-Tree Index:** `class_student` (`id_user`, `id_class`), `syllabus` (`id_class`), `syllabus_student` (`id_class_student`, `id_syllabus`), `quiz` (`id_syllabus`), `quiz_section` (`id_quiz`), `question` (`id_quiz_section`), `option` (`id_question`), `quiz_student` (`id_class_student`), `quiz_answer` (`id_quiz_student`), `class_review` (`id_class_student`), `comment` (`id_commented`), `like_dislike` (`id_likeable`), `discussion_view` (`id_discussion`), `class_discussion` (`id_class`), `class_lecture` (`id_class`), `lecture_rating` (`id_lecture`), `event_participant` (`id_event`, `participant`), `project` (`id_class`), `project_student` (`id_class_student`, `id_user`), `project_result` (`id_project_student`), `learning_path_class` (`id_class`, `id_learning_path`), `point_student` (`id_user`), `class_certificate` (`id_class_student`), `user_purchase` (`id_user`).
  - Diakhiri perintah `ANALYZE` pada ke-25 tabel serta menyertakan skrip rollback `DROP INDEX CONCURRENTLY IF EXISTS`.

### C. Web Frontend (`arabic-go.com` — Commits `ae494a2`, `94c083e`, `315b5ee`)
- **On-Demand Script Loader (`src/lib/loadScript.js`):** Menghapus script tag blocking `CKEditor` (~0,5 MB) & `Chart.js` (~0,2 MB) dari `src/template.html`, diganti pemuatan asinkron saat komponen editor/grafik dibuka (dengan *pending promise cache* dan *error retry*).
- **Request Deduplication (`src/lib/classroomRequest.js`):** Membagikan satu promise *in-flight* `POST my-class/classroom` per pasangan `(apiToken, classId)` antara `Navbar-dashboard.svelte` dan `Materials-content.svelte`, lalu membersihkan map saat selesai agar data berikutnya tetap segar.
- **Non-Blocking Navigation & Skeleton UI:** Preload rute `index`, `classes`, `class`, `testimonials` tidak memblokir transisi halaman; `sapper:prefetch` aktif di komponen navigasi; `src/components/Skeleton.svelte` dipakai di 25+ komponen/halaman; seluruh gambar utama memakai `loading="lazy"` dan `decoding="async"`; perbaikan bug key render gambar blog pada halaman 2.

### D. Admin Panel (`admin.arabic-go.com` — Commit `1a2f4b2`, 24 files, +518 / -52 lines)
- **Opt-In Server-Side DataTables (`application/libraries/Datatables.php`):** Menambahkan `server_side_options()` dengan pencarian `CAST(expr AS TEXT) ILIKE ... ESCAPE '!'`, *safe sort mapping*, dan `fast_count` (`COUNT(*)`) diaktifkan pada 6 modul: `Student`, `Teacher`, `Review`, `Discussion`, `Class_report`, dan `Event` (*Participants*), sementara export Excel/CSV/PDF tetap mengunduh seluruh baris.
- **Dashboard & Admin N+1:** Statistik `Dashboard.php` memakai `COUNT(*)`; `Teacher.php`, `Discussion.php`, dan `Quiz.php` melakukan batch query relasi; indikator blokir `KTBlockUI` diganti `assets/css/skeleton.css` global dan skeleton detail AJAX di `assets/js/common.js`.

---

## 3. Verifikasi & Langkah Operasional Server

```bash
# Jalankan setelah kode backend 45c92a3 aktif di server produksi (tanpa transaction wrapper):
sudo -u postgres psql -d arabic_go -v ON_ERROR_STOP=1 -f /var/www/api.arabic-go.com-l13/database/sql/2026_12_03_performance_indexes.sql
```
*(Idempoten & non-blocking berkat `CONCURRENTLY IF NOT EXISTS`; `ANALYZE` dijalankan otomatis di akhir skrip.)*

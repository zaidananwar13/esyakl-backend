# Laporan Progres Pengembangan & Optimasi Sistem Arabic-Go

> **Periode:** 16 November – 7 Desember 2026 | **Cakupan:** Server Sistem (API), Website Utama, & Panel Admin

---

## 1. Fitur Baru AI & Penyelesaian 64 Temuan Uji Coba Sistem

| Fitur / Bagian | Kendala Awal | Perbaikan yang Sudah Dilakukan | Status |
|---|---|---|---|
| **Fitur AI Pemberi Harakat & Nahwu** | Fitur lama tidak berfungsi karena layanan sebelumnya sudah mati | Dibangun ulang dengan sistem AI otomatis (didukung cadangan beberapa penyedia AI + penyimpanan hasil sementara agar cepat & hemat) | 🟢 Selesai |
| **Unggah Gambar di Panel Admin** | Muncul pesan error saat menyimpan gambar Blog, Event, & Sertifikat | Batas ukuran unggahan di server diperbesar, folder penyimpanan disiapkan, & pesan error dibuat jelas | 🟢 Selesai |
| **Akses Nilai & Pencarian Siswa untuk Pengajar** | Halaman nilai siswa error & daftar pilihan nama siswa kosong untuk akun Pengajar | Akses dibuka khusus untuk kelas yang diajar masing-masing Pengajar beserta fitur pencariannya | 🟢 Selesai |
| **Kelas Nahwu Pemula & Proyek Akhir** | Ada bab kosong tambahan yang membuat Proyek Akhir terkunci dan tidak bisa dikerjakan | Bab kosong dibersihkan sehingga total materi kembali tepat 13 bab dan Proyek Akhir terbuka | 🟢 Selesai |
| **Filter Tanggal & Kelola Kelas Admin** | Data pada tanggal akhir tidak muncul, tambah kelas ke pengajar error, & tombol edit terpental | Filter tanggal diperbaiki agar data hari terakhir ikut tampil, validasi pilihan diperbaiki, & tombol akses disesuaikan | 🟢 Selesai |
| **Sertifikat Digital Siswa** | Pembuatan sertifikat gagal dan tampilan pratinjau sertifikat di halaman siswa kosong | Sistem pembuat sertifikat diperbaiki, desain resmi dipasang kembali, & tautan file diamankan agar tampil normal | 🟢 Selesai |
| **Tampilan Bahasa Indonesia** | Saat mode Bahasa Indonesia dipilih, masih banyak teks yang berbahasa Inggris | Terjemahan Bahasa Indonesia dilengkapi pada **12 bagian** halaman belajar siswa | 🟢 Selesai |
| **Kelengkapan Gambar & Data Konten** | Gambar beberapa blog/kelas hilang, tautan media sosial pengajar kosong, & gambar event belum ada | Sistem unggah dan tampilan cadangan sudah siap; tinggal pengisian ulang gambar & data melalui Panel Admin | 🟡 Menunggu Data |

---

## 2. Pembaruan Pendaftaran, Email Verifikasi, & Login Google

> **Update 6–7 Desember 2026** — Pengaktifan verifikasi email saat daftar, pencegahan akun gagal masuk, & penyempurnaan Login Google.

| Bagian | Kondisi Sebelumnya | Kondisi Sekarang | Status |
|---|---|---|---|
| **Verifikasi Email Pendaftaran** | Akun baru langsung aktif tanpa cek email karena layanan pengirim email belum tersedia | Pendaftar baru wajib klik tautan aktivasi di email; jika pengiriman gagal, pendaftaran dibatalkan otomatis agar akun tidak tersangkut | 🟢 Aktif |
| **Tampilan Email & Anti-Spam** | Pengirim email belum aktif, logo di email rusak/tidak muncul, & ada tautan mati | Pengirim email aktif, **logo resmi Arabic-Go** tampil langsung di email, & elemen pemicu spam dibersihkan | 🟢 Aktif |
| **Peringatan Cek Folder Spam** | Setelah daftar, pengguna langsung diarahkan masuk tanpa petunjuk cek email | Muncul pesan & catatan di halaman daftar agar pengguna mengecek **Kotak Masuk atau folder Spam/Junk** | 🟢 Aktif |
| **Login Google di Website & Admin** | Pengaturan alamat tujuan tidak fleksibel, kadang error saat login batal, & halaman admin masih memakai kunci lama | Login Google lebih aman (pakai pertukaran kode sementara), tidak error jika dibatalkan, & pengaturan kunci dipindah ke konfigurasi server | 🟢 Selesai |
| **Halaman Kebijakan Privasi & Syarat** | Tautan Kebijakan Privasi & Syarat Ketentuan belum memiliki halaman isi | Tersedia halaman resmi **Kebijakan Privasi** & **Syarat & Ketentuan** (Indonesia & Inggris) di bagian bawah web & halaman Login | 🟢 Selesai |

---

## 3. Perbandingan Performa: Sebelum vs Sesudah Update

> **Ringkasan Dampak:** Beban akses database saat membuka kelas turun dari **16.298 kali menjadi 34 kali** | **31 indeks percepatan database** | **25+ tampilan kerangka muat (*Skeleton*)** | **6 tabel besar Admin dipercepat**

| Bagian Sistem | Area yang Diperbaiki | Sebelum Update Performa | Sesudah Update Performa |
|---|---|---|---|
| **Server & Database** | Pengambilan data di halaman kelas & 9 layanan utama | Satu halaman kelas melakukan **16.298 kali permintaan** berulang ke database | Diringkas menjadi **34 kali permintaan** sekali jalan (lebih ringan **99,8%**) |
| **Server & Database** | Pencatatan aktivitas & hitung durasi belajar | Mencatat ke database di setiap klik & mengolah seluruh riwayat secara manual | Pencatatan dibatasi **maksimal 1× per menit** & perhitungan durasi langsung oleh database |
| **Server & Database** | Halaman depan & pembuatan PDF sertifikat | Mengambil ulang data dari database tiap kunjungan; pembuatan PDF menahan waktu muat | Data halaman depan disimpan sementara (**2 menit**); pembuatan PDF berjalan di latar belakang |
| **Database** | Struktur pencarian data | Pencarian harus membaca tabel dari awal sampai akhir | Ditambahkan **31 indeks percepatan** tanpa mengganggu sistem yang sedang berjalan |
| **Website Utama** | Komponen berat & gambar | File editor & grafik dimuat paksa di awal; semua gambar langsung diunduh sekaligus | Komponen berat & gambar hanya dimuat **saat dibutuhkan** ketika halaman dibuka/digulir |
| **Website Utama** | Perpindahan halaman & tampilan tunggu | Layar kosong/berputar lama & ada permintaan data ganda yang sama | Tampil **kerangka muat (*Skeleton*)** instan, halaman disiapkan lebih awal, & tidak ada permintaan ganda |
| **Panel Admin** | 6 tabel data besar, ringkasan, & pembuat kuis | Semua data ribuan baris dimuat sekaligus ke browser; tampilan terkunci saat memuat | Data dimuat **per halaman dari server** (pencarian & ekspor tetap lengkap) + tampilan kerangka muat |

---

## 4. Ide & Rencana Peningkatan Berikutnya

| Area | Rencana & Ide Pengembangan | Manfaat yang Diharapkan | Prioritas |
|---|---|---|---|
| **Email Resmi Domain Sendiri** | Meminta penyedia jasa VPS menyiapkan akun email resmi `noreply@arabic-go.com` beserta pengaturan pengirim, pembukaan jalur pengiriman email, validasi identitas server & domain agar IP bersih | Email verifikasi & lupa kata sandi masuk ke **Kotak Masuk utama** (tidak masuk folder Spam) | 🔴 Tinggi |
| **Aktivasi Penuh Login Google Aman** | Mengisi kunci resmi Google di server produksi & mengaktifkan mode pertukaran kode aman sepenuhnya | Seluruh proses masuk lewat Google memakai sistem keamanan terbaru tanpa menampilkan kode akses di alamat web | 🔴 Tinggi |
| **Pembaruan Versi Database** | Memperbarui versi database utama ke versi terbaru yang masih mendapat dukungan keamanan + memastikan seluruh 31 indeks percepatan sudah aktif di server | Keamanan sistem jangka panjang terjaga & kecepatan akses data tetap stabil saat pengguna bertambah | 🔴 Tinggi |
| **Kenyamanan Tampilan HP** | Merapikan kode formulir Login, Daftar, & Pengaturan agar mengikuti sistem bawaan halaman modern | Pengetikan dan klik tombol di browser HP lebih halus dan responsif | 🔵 Menengah |
| **Pindah Halaman Instan** | Menyimpan sementara data yang jarang berubah (Katalog Kelas, FAQ, Blog) di browser selama beberapa menit | Berpindah antar halaman terasa instan tanpa menunggu ikon muat berulang | 🔵 Menengah |
| **Keamanan Sesi & Aksesibilitas** | Menambahkan masa berlaku akses login, pembaruan kunci pembayaran berkala, & merapikan catatan aksesibilitas halaman | Perlindungan akun pengguna lebih kuat & ramah bagi berbagai perangkat pembaca layar | 🟡 Lanjutan |

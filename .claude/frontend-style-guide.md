# Frontend Style Guide & UI Architecture Knowledge (Arabic-Go / E-Syakl)

> Knowledge base untuk Agent sebelum melakukan update UI, responsive layout, atau migrasi ke style guide Figma baru.
> Sumber: analisis langsung codebase `arabic-go.com`, `esyakl-backend`, dan Figma Style Guideline (`Arabic - Go Reviews.zip`: Colors, Typography, Grid, Buttons, Text Field, Icons, Section).

---

## 1. Peta Workspace & Stack UI

Project ini terdiri dari 3 folder dalam `ArabicGo-frontend-backend.code-workspace`:

| Folder | Stack | Peran UI |
|---|---|---|
| `../arabic-go.com` | **Sapper 0.28 + Svelte 3 + Bootstrap 5.1.3 + `static/global.css`** | **Frontend utama** (landing, katalog kelas, auth, blog, mentor, event, giving harakat, checkout, student dashboard, classroom, quiz, sertifikat). |
| `esyakl-backend` | **Laravel + Blade (API-only di `routes/web.php`)** | API backend. Hanya menyimpan view minimal (email di `resources/views/mail/`, PDF sertifikat di `resources/views/pdf/cert.blade.php`, dan file template/legacy di `resources/views/template/`). |
| `../admin.arabic-go.com` | **CodeIgniter** | Admin panel terpisah. |

### Cara Style Dimuat di `arabic-go.com`
Urutan load di `arabic-go.com/src/template.html`:
1. **Bootstrap 5.1.3 CSS** (CDN `cdn.jsdelivr.net`)
2. **OwlCarousel 2.3.4 CSS** (CDN `cdnjs.cloudflare.com`)
3. **Google Fonts**: `Inter` (`400;500;600;700`) & `Mirza` (`400;500;600;700`)
4. **`static/global.css`** (9.031 baris — pusat seluruh design token, class utility, layout shell, dan media queries)
5. **Svelte `<style>` scoped** per komponen (mis. `Main/NewButton.svelte`, `Main/Modal.svelte`, `Skeleton.svelte`, `LegalPage.svelte`, `routes/_layout.svelte`)
6. Script legacy: jQuery 3.6.0, OwlCarousel, Masonry, FontAwesome Kit (CKEditor 5 & Chart.js di-load on-demand via `src/lib/loadScript.js`).

---

## 2. Design Tokens Saat Ini (`arabic-go.com/static/global.css` `:root`)

### A. Color Palette

| Kategori | Token | Hex / Value | Catatan Penggunaan |
|---|---|---|---|
| **Primary** | `--primary-main` | `#185951` | Brand utama (deep teal), CTA, active state, theme-color |
| | `--primary-surface` | `#e5ebea` | Background tint lembut (secondary button, sidebar active, badge) |
| | `--primary-border` | `#b2c8c5` | Focus outline / border soft |
| | `--primary-focus` | `#cad7d5` | Focus ring & disabled primary bg |
| | `--primary-hover` | `#144a44` | Hover state button primary/secondary/quaternary |
| | `--primary-pressed` | `#0c2d29` | Active/pressed state button |
| **Neutral** | `--neutral-primary` | `#172426` | Teks utama / heading |
| | `--neutral-secondary` | `#3f4e50` | Teks deskripsi / paragraf |
| | `--neutral-disabled` | `#718284` | Muted text, label, placeholder, inactive icon |
| | `--neutral-border` | `#e5e5e5` | Border card, divider, navbar/sidebar border |
| | `--neutral-surface` | `#f4f5f6` | Surface card netral, input background, skeleton base |
| | `--neutral-white` | `#ffffff` | Pure white |
| | `--neutral-btn-bg` | `#f5f6f7` | Background tombol netral (juga dipakai di `.card-mentor` `#f5f6f7`) |
| | `--neutral-btn-text` | `#3f4e50` | Teks tombol netral |
| **Success** | `--success-main` | `#02c58f` | Surface: `#e6f9f4`, Border: `#abecda`, Hover: `#02a477`, Pressed: `#016348`, Focus: `rgba(2, 197, 143, 0.2)` |
| **Info** | `--info-main` | `#31bfde` | Surface: `#eaf9fc`, Border: `#baeaf4`, Hover: `#299fb9`, Pressed: `#19606f`, Focus: `rgba(49, 191, 222, 0.2)` |
| **Warning** | `--warning-main` | `#fed345` | Surface: `#fffbec`, Border: `#fff0c1`, Hover: `#d4b03a`, Pressed: `#7f6a23`, Focus: `rgba(254, 211, 69, 0.2)` |
| **Danger** | `--danger-main` | `#ff5963` | Surface: `#ffeeef`, Border: `#ffc8cb`, Hover: `#d44a53`, Pressed: `#802d32`, Focus: `rgba(255, 89, 99, 0.2)` |
| **Accent** | `--yellow-main` | `#f6d06d` | Surface: `#faf7f4` (`--yellow-surface`) |
| | `--green-main` | `#84a17d` | Surface: `#e2ecdf` (`--green-surface`, dipakai di `#banner`) |

### B. Typography (Figma Spec & `global.css`)

- **UI Font**: `"Inter", sans-serif` (`.font-main`) — weights: `Bold (700)`, `SemiBold (600)`, `Medium (500)`, `Regular (400)`
- **Arabic Font**: `"Mirza"` (dipakai untuk teks/kartu Arab di `global.css`)
- **Scale, Letter-Spacing & Line-Height (Figma `Typography.svg` vs `global.css`)**:
  - `H1 / Headline 1` (`--h1: 56px`): Inter Bold `700`, letter-spacing `0.5px`, line-height `64px`
  - `H2 / Headline 2` (`--h2: 48px`): Inter Bold `700`, letter-spacing `0.5px`, line-height `58px`
  - `H3 / Headline 3` (`--h3: 40px`): Inter Bold `700`, letter-spacing `0.5px`, line-height `48px`
  - `H4 / Headline 4` (`--h4: 32px`): Inter Bold `700`, letter-spacing `0.15px`, line-height `40px`
  - `H5 / Headline 5` (`--h5: 24px`): Inter SemiBold `600`, letter-spacing `0`, line-height `32px`
  - `Body Super Large` (`--body-super-large: 20px`): SemiBold (`0 / 24px`), Regular (`0 / 32px`)
  - `Body Large` (`--body-large: 18px`): SemiBold (`0 / 22px`), Regular (`0 / 26px`)
  - `Body Medium` (`--body-medium: 16px`): Bold/SemiBold/Medium (`0 / 24px`), Regular (`0 / 22px`)
  - `Body Small` (`--body-small: 14px`): Bold/SemiBold/Medium (`0 / 20px`), Regular (`0 / 18px`)
  - `Caption` (`--caption: 12px`): SemiBold (`0.2px / 18px`), Regular (`0.2px / 16px`)

### C. Grid, Spacing, Radius, Shadow & Motion

- **Figma Desktop Grid (`Grid.svg`)**:
  - Frame Desktop: `1440px`
  - Container Width: **`1160px`** (`140px` margin kiri & kanan di `1440px`)
  - Kolom & Gutter: **12 columns**, **`40px` gutter**
  - *(Catatan gap dengan kode lama)*: `global.css` saat ini memakai `--p-content: 100px` dan `--p-grid: 10px` (bukan `max-width: 1160px` + `40px` gutter). Saat merapikan halaman baru sesuai Figma, gunakan `max-width: 1160px; margin: 0 auto;` (plus horizontal padding responsif di tablet/mobile).
- **Content Padding di `global.css`**:
  - `--p-content`: `100px` (legacy desktop horizontal padding)
  - `--p-mobile-content`: `32px` (mobile `0–480px`), di-override menjadi `64px` pada tablet (`481px–768px`)
  - `--p-grid`: `10px`
- **Flex Gap Utilities** (`global.css` lines 375–401):
  - `.flex-gap-small`: `7.5px`
  - `.flex-gap-semi-small`: `11.25px`
  - `.flex-gap-regular`: `15px`
  - `.flex-gap-semi-large`: `22.5px`
  - `.flex-gap-large`: `30px`
  - `.flex-gap-extra-large`: `37.5px`
  - `.flex-gap-extra-large-double`: `45px`
- **Border Radius**: Mayoritas komponen memakai `8px` (button, card, input, modal `0.5rem`), `6px` untuk toggle/pill kecil (`.switch-toggle`, `.card-drop-nav-2`).
- **Shadow**:
  - Card/tooltip mengambang: `0px 4px 32px 4px rgba(23, 36, 38, 0.08)` (`.advert`) atau `0 0 25px rgba(0, 0, 0, 0.1)` (`.shadow-m`)
  - Active toggle / hover kecil: `0 2px 4px rgba(0, 0, 0, 0.08)`
  - Modal container: `0 0.25rem 1rem rgba(0, 0, 0, 0.25)`
- **Transition**: `--transition-main`: `0.6s cubic-bezier(0.075, 0.9, 0.1, 1)`
- **SVG Color Filters**: `--neutral-disabled-filter`, `--primary-main-filter`, `--white-filter`, `--white-filter-2` (untuk mewarnai `<img src="*.svg">`).

---

## 3. Breakpoints & Pola Responsive Saat Ini

### A. Breakpoint yang Dipakai Codebase
Berbeda dari default Bootstrap 5 (`576/768/992/1200/1400`), `global.css` dan komponen Svelte saat ini memakai breakpoint berikut:

| Range | Media Query | Perilaku Utama |
|---|---|---|
| **Mobile Only** | `0px` – `480px` (`max-width: 480px`) | `--p-mobile-content: 32px`, `main { overflow-x: hidden }`, tampilkan `#*-mobile`, sembunyikan desktop |
| **Tablet Only** | `481px` – `768px` (`min-width: 481px and max-width: 768px`) | `--p-mobile-content: 64px`, padding section `1.5rem 3rem`, `.tablet-hide`, `.tablet-flex-full` |
| **Mobile + Tablet** | `<= 768px` (`max-width: 768px`) | Batas utama layout mobile vs desktop (`Navbar-mobile`, `Sidebar-mobile`, `#content-main:first-of-type { margin-top: calc(66px + 56px); }`) |
| **Compact Desktop** | `769px` – `1280px` | Di `Navbar.svelte`: link menu diringkas jadi dropdown `"Menu"` |
| **Desktop** | `>= 769px` (sebagian `>= 768px`) | Sembunyikan `#*-mobile`, tampilkan sidebar `250px` / navbar `100px` |
| **Laptop Query** | `<= 1024px` | `.class-premium { flex-direction: column; }` |

### B. Layout Shell & Z-Index
- **Public Navbar Desktop** (`#navbar`): `height: 100px`
- **Public Navbar Mobile** (`#navbar-mobile` -> `.mobile-nav-menu.bl`): `position: fixed; height: 66px; width: 100%;`
- **Student Dashboard Desktop**:
  - `#sidebar`: `min-width: 250px; max-width: 250px; border-right: 1px solid var(--neutral-border); z-index: 998;`
  - `#navbar-dashboard`: `min-height: 75px; padding: 16px 30px; z-index: 998;`
  - `#content-wrap`: `width: 100%; min-height: 100vh;`
- **Student Dashboard Mobile** (`<= 768px`):
  - `#navbar-dashboard-mobile`: `z-index: 999;` (tinggi `66px`)
  - `#sidebar-mobile` (`.mobile-nav-menu`): `position: sticky; height: 56px; z-index: 10;`
  - `#content-main:first-of-type`: `margin-top: calc(66px + 56px);` (122px kompensasi header fixed)
- **Z-Index Layers**:
  - `5` / `10`: `.mobile-nav-menus-wrapper` / `.mobile-nav-menu`
  - `998`: `#sidebar`, `#sidebar-mobile`, `#navbar-dashboard`
  - `999`: `#navbar-dashboard-mobile`, `Modal.svelte` `.modal__backdrop`
  - `1000`: `#loading-screen` (`_layout.svelte`), `Modal.svelte` `.modal__wrapper`
  - `1001`: `Modal.svelte` `.modal__container`
  - `9999`: `.card-drop-nav-2`

---

## 4. Inventaris Komponen UI Reusable (`arabic-go.com/src/components/`)

| Komponen | Lokasi | API / Varian | Catatan |
|---|---|---|---|
| **NewButton** | `Main/NewButton.svelte` | Variant: `primary` (default), `secondary`, `tertiary`, `quaternary`. Size: `md` (48px), `sm` (40px), `xs` (32px). Props: `full`, `disabled`, `textSm`, `href`. | **Standar baru** untuk semua tombol & link-button. |
| **Button (Legacy)** | `Button.svelte` | `classButton`, `textButton` (`@html` sanitized). | Legacy; hindari untuk komponen baru. |
| **Modal** | `Main/Modal.svelte` | Props: `show`, `selectedLang`. Slots: `title`, `sub`, `content`, `footer`, `buttons`, `button-tooltip`. | Width `min(calc(100svw - 2rem), 768px)`, `max-height: 85svh`. |
| **Accordion** | `Main/Accordion.svelte` | Props: `isOpen`, `titleClass`, `contentClass`. Slots: `title`, `content`. | Smooth CSS grid `0fr` → `1fr`. |
| **BackNavbar** | `Main/BackNavbar.svelte` | Props: `pageQuery`. Event: `back`. | Bilingual Back/Kembali. |
| **Skeleton** | `Skeleton.svelte` | Variant: `text`, `title`, `avatar`, `button`, `card`, `list-item`, `table-row`, `chart`, `block`. Props: `grid`, `minWidth`, `count`, `lines`, `width`, `height`, `radius`. | Mendukung `prefers-reduced-motion`. |
| **MediaQuery** | `Media-query.svelte` / `SvelteMediaQuery.svelte` | Props: `query`, slot prop `let:matches`. | Client-side `window.matchMedia` (lihat catatan SSR di bawah). |
| **Switch Toggle** | `global.css` (`.switch-container` / `.switch-toggle`) | `[aria-selected="true"]` | Tab/segmented control dengan overflow-x scroll otomatis. |
| **Form Input** | `global.css` (`.input-column`) & Figma `Text Field.svg` | Default (plain, leading icon, trailing icon), Price (`$`), Search, Phone (`+62` + country search). States: `Default`, `Focus`, `Filled`, `Error` (`#FF5963`). | Surface `#f4f5f6`/`#f5f6f7`, radius `8px`, error border `#ff5963` + error text `#ff5963`. |
| **Icons** | `arabic-go.com/static/*.svg` | **Coolicons** (`https://coolicons.cool/`): Arrow, Menu, Warning, File, Interface, Media, Edit, Navigation, Communication, System, User, Live, Calendar. | Banyak SVG Coolicons sudah tersedia di `static/`. Cek `static/` sebelum minta export SVG baru. |
| **Section Shells** | `Banner.svelte`, `Navbar.svelte`, `Footer.svelte` | Figma `Section.svg`: Banner (`#E2ECDF`), Navbar (Light `#FFFFFF` & Primary `#185951`), Footer (Light & Primary `#185951`, 4 kolom: Explore, Community, Company, Office). | |

---

## 5. Temuan Penting & Anti-Pattern yang Harus Dihindari Saat Refactor UI

1. **Duplikasi Tree Desktop vs Mobile (`#foo` & `#foo-mobile`)**:
   - Banyak komponen lama merender 2 markup terpisah menggunakan `<MediaQuery>` atau di-toggle `display: none` di `global.css` baris 8632–9029 (contoh: `#landing` vs `#landing-mobile`, `#navbar` vs `#navbar-mobile`).
   - **Aturan**: Saat memperbarui halaman sesuai Figma baru, usahakan **satu markup semantik yang responsive via CSS Grid/Flexbox + media query**, bukan menambah duplikasi ID `-mobile`.
2. **SSR Flash pada `<MediaQuery>`**:
   - `Media-query.svelte` menginisialisasi `matches = false` sampai `onMount`, sehingga di mobile bisa sempat merender branch desktop saat initial hydration. CSS media query lebih aman untuk layout shell.
3. **Konflik Grid Custom `.col-*` vs Bootstrap 5**:
   - `global.css` (baris 112–158) mendefinisikan `.col-1` s/d `.col-12` dengan `width: X%` tanpa breakpoint, yang bisa menimpa atau bentrok dengan `.row` / `.col-md-*` Bootstrap 5.1.3. Gunakan CSS Grid / Flexbox modern (`display: grid`, `display: flex`, `gap`) di scoped `<style>` komponen baru agar terisolasi.
4. **Over-specific & Hardcoded Styles di `global.css`**:
   - `global.css` panjangnya 9.031 baris dan banyak selector mengandalkan `!important` serta ukuran `px` fixed. Untuk komponen yang di-refactor, lebih aman menulis CSS ter-scope di `<style>` komponen Svelte menggunakan **CSS Custom Properties (`var(--...)`)** daripada menumpuk class baru di `global.css`, kecuali token global di `:root`.
5. **Ketergantungan jQuery Legacy (`window.$`)**:
   - Beberapa komponen (mis. `Navbar.svelte`, `Sidebar.svelte`, `Landing.svelte`, `Classroom-content.svelte`) memakai `window.$(document).ready(...)` hanya untuk baca `localStorage`. Saat menyentuh komponen tersebut, cukup baca `localStorage` langsung di `onMount` (selaras dengan `SUB-04`).
6. **Bilingual & RTL Arabic**:
   - Seluruh halaman publik dan student mendukung `English` dan `Bahasa Indonesia` (`selectedLang` via `localStorage.getItem("lang")` / `pageQuery.lang`). Pastikan update UI tidak menghapus teks bilingual atau memutus tampilan teks Arab (`Mirza` / RTL) di classroom/harakat.
7. **Build & Verifikasi**:
   - Frontend `arabic-go.com` memakai Sapper (`npm run dev` / `npm run build`). Setelah edit komponen/CSS, pastikan build sukses dan cek viewport minimal: **375px** (mobile), **480px**, **768px** (tablet), **1024px**, dan **1280px+** (desktop).

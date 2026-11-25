"""Pemindai kasar teks UI berbahasa Inggris di komponen Svelte (untuk TASK T11).

Pemakaian (jalankan dari folder src/components frontend):
    python -I scan_i18n.py . Sidebar.svelte Classroom-content.svelte ...

Menampilkan teks literal berhuruf kapital di markup. Baris yang memuat kata
"English"/"Indonesia" dilewati. HASILNYA HANYA KANDIDAT: teks yang sudah punya
pasangan {#if selectedLang == "English"} ... {:else} ... {/if} juga ikut tampil.
Periksa manual: yang perlu diperbaiki hanya teks yang TIDAK punya cabang Indonesia.
"""
import os
import re
import sys

WORD = re.compile(r">\s*([A-Z][A-Za-z'’,!?.\- ]{3,})\s*<")
ATTR = re.compile(r'(placeholder|textButton|title)="([A-Z][A-Za-z\'’,!?.\- ]{3,})"')
BARE = re.compile(r"[A-Z][A-Za-z'’,!?.\- ]{3,}")


def scan(path):
    hits, seen = [], set()
    with open(path, encoding="utf-8") as fh:
        for i, line in enumerate(fh, 1):
            if "English" in line or "Indonesia" in line:
                continue
            found = [m.group(1) for m in WORD.finditer(line)]
            found += [m.group(2) for m in ATTR.finditer(line)]
            if BARE.fullmatch(line.strip()):
                found.append(line.strip())
            for text in found:
                text = text.strip()
                if text not in seen:
                    seen.add(text)
                    hits.append((i, text))
    return hits


def main(root, files):
    for name in files:
        hits = scan(os.path.join(root, name))
        if hits:
            print(f"== {name} ({len(hits)})")
            for line_no, text in hits:
                print(f"  L{line_no}: {text}")


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2:])

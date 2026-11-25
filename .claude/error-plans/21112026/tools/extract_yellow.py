"""Ekstrak baris berlatar KUNING (FFFFFF00) dari semua .xlsx di folder laporan uji.

Pemakaian:
    python -I extract_yellow.py "<folder berisi .xlsx>"

Output: satu baris per item kuning -> [file|sheet|R<baris>] Y=<kolom kuning> :: {kolom: nilai}
Kolom: A=Kelas Uji, B=Butir Uji, C=Tingkat, D=Jenis, E=Hasil diharapkan, F=Hasil aktual,
       G=Kesimpulan (Sesuai/Tidak Sesuai), H=Keterangan.
"""
import glob
import json
import os
import sys

import openpyxl
from openpyxl.utils import get_column_letter

YELLOW = "FFFFFF00"


def is_yellow(cell):
    fill = cell.fill
    return (
        fill is not None
        and fill.fill_type == "solid"
        and fill.fgColor is not None
        and fill.fgColor.type == "rgb"
        and fill.fgColor.rgb == YELLOW
    )


def main(folder):
    for path in sorted(glob.glob(os.path.join(folder, "*.xlsx"))):
        wb = openpyxl.load_workbook(path, data_only=True)
        for ws in wb.worksheets:
            last_a = ""
            for row in ws.iter_rows():
                a = row[0].value
                if a:
                    last_a = str(a).strip()
                ycols = [get_column_letter(c.column) for c in row if is_yellow(c)]
                if not ycols:
                    continue
                vals = {
                    get_column_letter(c.column): str(c.value).strip()
                    for c in row
                    if c.value is not None and str(c.value).strip()
                }
                vals.setdefault("A", f"(merge) {last_a}")
                print(
                    f"[{os.path.basename(path)}|{ws.title}|R{row[0].row}] "
                    f"Y={''.join(ycols)} :: {json.dumps(vals, ensure_ascii=False)}"
                )


if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else ".")

<?php

namespace App\Services;

use App\Models\Kategori;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class KategoriService
{
        public function getAllKategori(): Collection
    {
        $kategori = Kategori::select('id_class_level as id', 'level as judul')->get();

        // 2 queries in total instead of 3 per category.
        $classes = $kategori->isEmpty() ? collect() : DB::table('class')
            ->whereIn('id_class_level', $kategori->pluck('id')->all())
            ->get();

        $studentCounts = $classes->isEmpty() ? collect() : DB::table('class_student')
            ->selectRaw('id_class, COUNT(*) AS total')
            ->whereIn('id_class', $classes->pluck('id_class')->all())
            ->groupBy('id_class')
            ->pluck('total', 'id_class');

        $classesByLevel = $classes->groupBy('id_class_level');

        foreach ($kategori as $k) {
            $kelas = $classesByLevel->get($k->id, collect())->values();

            $k->jumlah_kelas = $kelas->count();

            $k->jumlah_user = (int) $kelas->sum(fn($c) => (int) ($studentCounts[$c->id_class] ?? 0));

            $k->kelas = $kelas;
        }

        return $kategori;
    }
}

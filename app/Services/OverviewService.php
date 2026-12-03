<?php

namespace App\Services;

use App\Helpers\MediaHelper;
use App\Models\Bahasa;
use App\Models\ClassReview;
use App\Models\Faq;
use App\Models\Kategori_Silabus;
use App\Models\Kelas;
use App\Models\Overview;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OverviewService
{
        public function getOverviewBySlide(int $slideNumber, string $lang = 'English'): mixed
    {
        $ttl = (int) config('app-settings.performance.public_cache_seconds', 120);

        if ($ttl > 0 && $slideNumber >= 1 && $slideNumber <= 5) {
            // Public, non-critical landing data: short TTL instead of explicit invalidation,
            // because the admin panel writes to the same tables directly (outside Laravel).
            // Output only depends on whether $lang is 'English'.
            $key = 'overview:' . $slideNumber . ':' . ($lang === 'English' ? 'en' : 'id');

            try {
                return \Illuminate\Support\Facades\Cache::remember(
                    $key,
                    $ttl,
                    fn() => $this->buildOverview($slideNumber, $lang)
                );
            } catch (\Throwable $e) {
                // Cache store unavailable: serve uncached.
            }
        }

        return $this->buildOverview($slideNumber, $lang);
    }

        private function buildOverview(int $slideNumber, string $lang): mixed
    {
        switch ($slideNumber) {
            case 1:
                return $this->getOverviewOne($lang);
            case 2:
                return $this->getOverviewTwo($lang);
            case 3:
                return $this->getOverviewThree($lang);
            case 4:
                return $this->getOverviewFour($lang);
            case 5:
                return $this->getOverviewFive($lang);
            default:
                return "unknown request";
        }
    }

        public function getFaq(string $lang = 'English'): Collection
    {
        $langModel = Bahasa::select('id_bahasa')
            ->where('bahasa', $lang)
            ->first();

        if (!$langModel) {
            return collect([]);
        }

        return Faq::select('question as title', 'answere as content')
            ->where('id_bahasa', $langModel->id_bahasa)
            ->get();
    }

        private function getOverviewOne(string $lang): object
    {
        $langId = ($lang === 'English') ? 1 : 2;

        $overview = Overview::select("title", "desc")
            ->where("id_bahasa", $langId)
            ->where("id_overview", 1)
            ->first();

        if (!$overview) {
            return (object)['error' => 'Overview not found'];
        }

        // Aggregate in SQL instead of loading every review row.
        $agg = ClassReview::toBase()->selectRaw('COUNT(*) AS total_count, COALESCE(SUM(star), 0) AS total_star')->first();

        $totalRating = (int) $agg->total_star;
        $reviewCount = (int) $agg->total_count;

        $overview->rating = ($reviewCount > 0)
            ? number_format(($totalRating / $reviewCount), 1, ".", "") . "/5"
            : 0;
        $overview->votes = $reviewCount;
        $overview->students = User::where("type", "student")->count();

        return $overview;
    }

        private function getOverviewTwo(string $lang): object
    {
        $langId = ($lang === 'English') ? 1 : 2;

        $overview = Overview::select("title", "desc")
            ->where("id_bahasa", $langId)
            ->where("id_overview", 2)
            ->first();

        if (!$overview) {
            return (object)['error' => 'Overview not found'];
        }

        $publishedClassCount = Kelas::where('status', 'publish')->count();
        $alumniCount = DB::table('class_student')->whereNotNull('completed_at')->count();

        if ($lang === 'English') {
            $overview->items = [
                [
                    "title" => "100%",
                    "subTitle" => "COMPLETION RATE",
                    "desc" => "For context, typical online courses have a 12.6% completion rate. We're proud to have a 100% completion rate.",
                    "image" => "Sports medal.svg",
                ],
                [
                    "title" => $publishedClassCount,
                    "subTitle" => "CERTIFIED ARABIC CLASSES",
                    "desc" => "Each learning path consists of various levels of classes starting from beginner, intermediate, and advanced.",
                    "image" => "Money with wings.svg",
                ],
                [
                    "title" => $alumniCount,
                    "subTitle" => "OUR ALUMNI",
                    "desc" => "We have taught over 500 students online and our awesome alumni have gone on to work Google and more.",
                    "image" => "student.svg",
                ],
            ];
        } else {
            $overview->items = [
                [
                    "title" => "100%",
                    "subTitle" => "Rating Penyelesaian",
                    "desc" => "Rata-rata tingkat penyelesaian kursus online sebesar 12,6%. Kami bangga memiliki tingkat penyelesaian 100%.",
                    "image" => "Sports medal.svg",
                ],
                [
                    "title" => $publishedClassCount,
                    "subTitle" => "Kelas Arabic Tersertifikasi",
                    "desc" => "Setiap learning path terdiri dari berbagai tingkatan kelas dimulai dari beginner, intermediate, dan advanced.",
                    "image" => "Money with wings.svg",
                ],
                [
                    "title" => $alumniCount,
                    "subTitle" => "Alumni Kami",
                    "desc" => "Kami telah mengajar lebih dari 500 siswa secara online dan akan terus bertambah seiring waktu.",
                    "image" => "student.svg",
                ],
            ];
        }

        return $overview;
    }

        private function getOverviewThree(string $lang): object
    {
        $langId = ($lang === 'English') ? 1 : 2;

        $overview = Overview::select("title", "desc")
            ->where("id_bahasa", $langId)
            ->where("id_overview", 3)
            ->first();

        if (!$overview) {
            return (object)['error' => 'Overview not found'];
        }

        $kelas = Kelas::select('id_class as id_kelas', 'title as judul', 'thumb as gambar', 'id_class_level as level')
            ->where('status', 'publish')
            ->get();

        $classIds = $kelas->pluck('id_kelas')->all();

        // One grouped query each instead of 1 count + 1 review list + 1 user per review per class.
        // (Reviewer names were looked up before but never returned.)
        $langkah = empty($classIds) ? collect() : Kategori_Silabus::selectRaw('id_class, COUNT(*) AS total')
            ->whereIn('id_class', $classIds)
            ->groupBy('id_class')
            ->toBase()
            ->pluck('total', 'id_class');

        $ratingAgg = empty($classIds) ? collect() : DB::table('class_review')
            ->join('class_student', 'class_student.id_class_student', '=', 'class_review.id_class_student')
            ->selectRaw('class_student.id_class, COUNT(*) AS total_count, SUM(class_review.star) AS total_star')
            ->whereIn('class_student.id_class', $classIds)
            ->groupBy('class_student.id_class')
            ->get()
            ->keyBy('id_class');

        foreach ($kelas as $kel) {
            $kel->gambar = MediaHelper::getMediaUrl($kel->gambar);
            $kel->link = "/class?id=" . $kel->id_kelas;
            $kel->langkah = (int) ($langkah[$kel->id_kelas] ?? 0);

            $agg = $ratingAgg->get($kel->id_kelas);
            $ratingCount = $agg ? (int) $agg->total_count : 0;
            $totalRating = $agg ? (int) $agg->total_star : 0;

            $kel->rating = ($ratingCount > 0)
                ? (float) number_format($totalRating / $ratingCount, 2)
                : 0;

            unset($kel->id_kelas);
        }

        $overview->items = $kelas;

        return $overview;
    }

        private function getOverviewFour(string $lang): object
    {
        $langId = ($lang === 'English') ? 1 : 2;

        $overview = Overview::select("title", "desc")
            ->where("id_bahasa", $langId)
            ->where("id_overview", 4)
            ->first();

        if (!$overview) {
            return (object)['error' => 'Overview not found'];
        }

        $review = DB::table('class_review')
            ->join('class_student', 'class_student.id_class_student', '=', 'class_review.id_class_student')
            ->join('class', 'class.id_class', '=', 'class_student.id_class')
            ->select('id_class_review', 'id_user', 'star', 'content')
            // Explicit order: "first" used to depend on the query plan (oldest review in practice).
            ->orderBy('class_review.id_class_review', 'asc')
            ->first();

        $user = $review ? User::where('id_user', '=', $review->id_user)->first() : null;

        $commentData = [
            "name" => $user ? $user->name : '',
            "comment" => $review ? $review->content : '',
            "img" => $user ? $user->avatar_original : '',
        ];

        if ($lang === 'English') {
            $overview->items = [
                "title" => "Learning is easier with the giving harakat featured",
                "desc" => "Confused in reading arabic without harakat? No worries, we'll do it for you! Introducing, our giving harakat feature.",
                "link" => "https://e-syakl.org/",
                "comments" => $commentData,
            ];
        } else {
            $overview->items = [
                "title" => "Belajar jadi lebih mudah dengan fitur pemberian harakat",
                "desc" => "Bingung membaca bahasa arab tanpa harakat? Jangan khawatir, kami akan melakukannya untuk Anda! Perkenalkan, fitur pemberian harakat kami.",
                "link" => "https://e-syakl.org/",
                "comments" => $commentData,
            ];
        }

        return $overview;
    }

        private function getOverviewFive(string $lang): object
    {
        $langId = ($lang === 'English') ? 1 : 2;

        $overview = Overview::select("title", "desc")
            ->where("id_bahasa", $langId)
            ->where("id_overview", 5)
            ->first();

        if (!$overview) {
            return (object)['error' => 'Overview not found'];
        }

        $reviews = DB::table('class_review')
            ->join('class_student', 'class_student.id_class_student', '=', 'class_review.id_class_student')
            ->join('class', 'class.id_class', '=', 'class_student.id_class')
            ->select('id_class_review', 'id_user', 'star', 'content', 'class_review.created_at')
            // Explicit order (oldest first); the old query had none, so the order depended on the plan.
            ->orderBy('class_review.id_class_review', 'asc')
            ->get();

        // All reviewers in one query (was one query per review).
        $users = $reviews->isEmpty() ? collect() : User::select('id_user', 'name', 'avatar_original')
            ->whereIn('id_user', $reviews->pluck('id_user')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id_user');

        foreach ($reviews as $review) {
            $date = Carbon::parse($review->created_at);

            $review->time = $date->format('g:i A');
            $review->date = $date->format('M d, Y');

            $review->comment = $review->content;
            unset($review->content);
            unset($review->created_at);

            $review->rating = $review->star;
            unset($review->star);

            $user = $users->get($review->id_user);
            $review->name = $user ? $user->name : '';
            $review->img = $user ? $user->avatar_original : '';
        }

        $overview->items = $reviews;

        return $overview;
    }
}

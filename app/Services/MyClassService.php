<?php

namespace App\Services;

use App\Helper;
use App\Models\ClassStudent;
use App\Models\Kelas;
use App\Models\PointStudent;
use App\Models\Project;
use App\Models\ProjectUser;
use App\Models\Syllabus;
use App\Models\UserLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MyClassService
{
        public function getUserDashboard(int $userId, string $userName, string $userEmail, string $createdAt): array
    {
        $classProgress = ClassStudent::select('id_class_student', 'id_class as id_kelas', 'status_class')
            ->where('expired_at', '>=', Carbon::now()->format('U'))
            ->where('id_user', $userId)
            ->whereNull('completed_at')
            ->get();

        $classCompleted = ClassStudent::select('id_class as id_kelas')
            ->where('id_user', $userId)
            ->whereNotNull('completed_at')
            ->get();

        $progressClasses = $this->processProgressClasses($classProgress, $userId);
        $completedClasses = $this->processCompletedClasses($classCompleted, $userId);
        $expiredClasses = $this->processExpiredClasses($userId);
        $projects = $this->extractProjects($progressClasses['projects']);

        return [
            'name' => $userName,
            'email' => $userEmail,
            'joined' => 'Joined since ' . Helper::time_elapsed_string($createdAt),
            'class_on_progress' => count($classProgress),
            'completed_classes' => count($classCompleted),
            'class_progress' => $progressClasses['classes'],
            'class_completed' => $completedClasses,
            'class_expired' => $expiredClasses,
            'project' => $projects,
            'event_today' => [],
        ];
    }

        public function getUserProgress(int $userId): array
    {
        $todaySpent = $this->calculateTodaySpent($userId);
        $monthlySpent = $this->calculateMonthlySpent($userId);

        $completedClass = ClassStudent::where('id_user', $userId)
            ->whereNotNull('completed_at')
            ->count();

        $progressClass = ClassStudent::where('id_user', $userId)
            ->whereNull('completed_at')
            ->count();

        $score = PointStudent::where('status', 1)
            ->where('id_user', $userId)
            ->sum('points');

        return [
            'today_spent' => $todaySpent,
            'certificates' => $completedClass,
            'score' => $score,
            'total_courses' => $progressClass + $completedClass,
            'course' => [
                'in_progress' => $progressClass,
                'completed' => $completedClass,
                'yet_to_start' => 0,
            ],
            'monthly_spent' => $monthlySpent
        ];
    }

        public function processProgressClasses($classProgress, int $userId): array
    {
        $classes = [];
        $projects = [];

        if (count($classProgress) === 0) {
            return ['classes' => $classes, 'projects' => $projects];
        }

        // Batch-load what used to be queried per enrolled class (N+1).
        $classIds = collect($classProgress)->pluck('id_kelas')->unique()->values()->all();
        $classStudentIds = collect($classProgress)->pluck('id_class_student')->all();

        $kelas = Kelas::select('id_class as id_kelas', 'image as gambar', 'title as judul')
            ->whereIn('id_class', $classIds)
            ->get()
            ->keyBy('id_kelas');

        // syllabus_student <-> class_student is 1:1; keep the first row per enrollment.
        $historyRows = [];
        foreach (DB::table('syllabus_student')
            ->join('class_student', 'class_student.id_class_student', '=', 'syllabus_student.id_class_student')
            ->whereIn('syllabus_student.id_class_student', $classStudentIds)
            ->select('class_student.id_class', 'class_student.id_class_student', 'id_syllabus', 'class_student.expired_at')
            ->get() as $row) {
            $historyRows[$row->id_class_student] ??= $row;
        }

        $historySyllabusIds = array_values(array_unique(array_map(fn($h) => $h->id_syllabus, $historyRows)));
        $syllabusOrder = empty($historySyllabusIds) ? collect() : Syllabus::whereIn('id_syllabus', $historySyllabusIds)
            ->toBase()
            ->pluck('order_number', 'id_syllabus');

        // Highest order_number per class (DESC = NULLS FIRST in PostgreSQL, like the old ORDER BY ... DESC LIMIT 1).
        $historyClassIds = array_values(array_unique(array_map(fn($h) => $h->id_class, $historyRows)));
        $lastOrder = [];
        if (!empty($historyClassIds)) {
            foreach (DB::table('syllabus')
                ->selectRaw('DISTINCT ON (id_class) id_class, order_number')
                ->whereIn('id_class', $historyClassIds)
                ->whereNotNull('title')
                ->where('title', '!=', '')
                ->orderBy('id_class')
                ->orderBy('order_number', 'DESC')
                ->get() as $row) {
                $lastOrder[$row->id_class] = $row->order_number;
            }
        }

        $projectContext = $this->loadProjectContext($classIds, $classStudentIds);

        foreach ($classProgress as $class) {
            $classData = $kelas->get($class['id_kelas']);

            if (!$classData) {
                continue;
            }

            $classTemp = $classData->toArray();
            $classTemp['status_class'] = $class->status_class ?? 'On';

            $history = $historyRows[$class['id_class_student']] ?? null;

            $classTemp['last_material'] = "You haven't taken a syllabus yet";

            if ($history) {
                $classTemp['last_material'] = $syllabusOrder->has($history->id_syllabus)
                    ? $syllabusOrder[$history->id_syllabus]
                    : 0;
            }

            $projectData = $this->getProjectStatus($class['id_kelas'], $class['id_class_student'], $projectContext);
            $classTemp['project_class'] = $projectData['project_class'];
            if ($projectData['project']) {
                $projects[] = $projectData['project'];
            }

            if ($history) {
                $classTemp['progress_class'] = [
                    $syllabusOrder->has($history->id_syllabus) ? $syllabusOrder[$history->id_syllabus] : 0,
                    array_key_exists($history->id_class, $lastOrder) ? $lastOrder[$history->id_class] : 0,
                ];

                $classTemp['expired'] = Carbon::createFromTimestamp($history->expired_at, config('app.timezone'))->format('d M Y');
            } else {
                $classTemp['progress_class'] = [0, 0];
                $classTemp['expired'] = 'N/A';
            }

            $classes[] = $classTemp;
        }

        return ['classes' => $classes, 'projects' => $projects];
    }

        public function processCompletedClasses($classCompleted, int $userId): array
    {
        $classes = [];

        if (count($classCompleted) === 0) {
            return $classes;
        }

        $classIds = collect($classCompleted)->pluck('id_kelas')->unique()->values()->all();

        // First completed enrollment per class (same row the old per-class ->first() returned).
        $completions = [];
        foreach (ClassStudent::select('id_class', 'completed_at')
            ->whereIn('id_class', $classIds)
            ->where('id_user', $userId)
            ->whereNotNull('completed_at')
            ->toBase()
            ->get() as $row) {
            $completions[$row->id_class] ??= $row;
        }

        $kelas = Kelas::select('id_class', 'image as gambar', 'title as judul')
            ->whereIn('id_class', $classIds)
            ->get()
            ->keyBy('id_class');

        foreach ($classCompleted as $class) {
            $completion = $completions[$class['id_kelas']] ?? null;
            $classData = $kelas->get($class['id_kelas']);

            if ($classData && $completion) {
                $classTemp = $classData->toArray();
                $classTemp['date'] = Helper::time_elapsed_string($completion->completed_at);
                $classes[] = $classTemp;
            }
        }

        return $classes;
    }

        public function processExpiredClasses(int $userId): array
    {
        $classes = [];

        // completed_at/id_class come from the same row the old code re-queried per enrollment.
        $expiredEnrollments = ClassStudent::select('id_class_student', 'expired_at', 'id_class', 'completed_at')
            ->where('expired_at', '<=', Carbon::now()->format('U'))
            ->where('id_user', $userId)
            ->get();

        $notCompleted = $expiredEnrollments->filter(fn($e) => $e->completed_at === null);

        if ($notCompleted->isEmpty()) {
            return $classes;
        }

        $kelas = Kelas::select('id_class', 'image as gambar', 'title as judul')
            ->whereIn('id_class', $notCompleted->pluck('id_class')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id_class');

        foreach ($notCompleted as $enrollment) {
            $classData = $kelas->get($enrollment->id_class);

            if ($classData) {
                $classTemp = $classData->toArray();
                // Legacy data has placeholder expiries (e.g. expired_at = 1). The Laravel 8 API
                // showed today's date for those, never 1970-01-01.
                $classTemp['date'] = ((int) $enrollment->expired_at) > 31536000
                    ? Carbon::createFromTimestamp($enrollment->expired_at, config('app.timezone'))->format('Y-m-d')
                    : Carbon::now()->format('Y-m-d');
                $classes[] = $classTemp;
            }
        }

        return $classes;
    }

    /**
     * Projects of the given classes + the student's project rows, for getProjectStatus().
     */
    private function loadProjectContext(array $classIds, array $classStudentIds): array
    {
        $projects = [];
        foreach (Project::select('id_project', 'id_class', 'title', 'pass_poin')
            ->whereIn('id_class', $classIds)
            ->toBase()
            ->get() as $row) {
            $projects[$row->id_class] ??= $row;
        }

        $projectUsers = [];
        if (!empty($projects)) {
            foreach (ProjectUser::select('id_project', 'id_class_student', 'expired', 'poin')
                ->whereIn('id_project', array_map(fn($p) => $p->id_project, array_values($projects)))
                ->whereIn('id_class_student', $classStudentIds)
                ->toBase()
                ->get() as $row) {
                $projectUsers[$row->id_project . ':' . $row->id_class_student] ??= $row;
            }
        }

        return ['projects' => $projects, 'project_users' => $projectUsers];
    }

        public function getProjectStatus(int $classId, int $classStudentId, ?array $context = null): array
    {
        $context ??= $this->loadProjectContext([$classId], [$classStudentId]);

        $project = $context['projects'][$classId] ?? null;

        if (!$project) {
            return ['project_class' => 'No Project Yet', 'project' => null];
        }

        $projectUser = $context['project_users'][$project->id_project . ':' . $classStudentId] ?? null;

        // Same as the Laravel 8 API: a class whose project the student has not started is
        // "No Project Yet" (a string the dashboard renders), not null.
        if (!$projectUser) {
            return ['project_class' => 'No Project Yet', 'project' => null];
        }

        // project.pass_poin / title of the same project row (was 2 extra queries).
        $passPoin = $project->pass_poin;
        $projectInfo = $project;

        $projectExpired = Carbon::createFromTimestamp($projectUser->expired, config('app.timezone'));
        $present = Carbon::now();

        $projectClass = [
            'id_class' => $classId,
            'id_project' => $projectUser->id_project,
            'title' => $projectInfo ? $projectInfo->title : 'Project',
            'status' => '',
            'due' => '',
        ];

        if ($projectExpired->toDateString() > $present->toDateString()) {
            $diff = (int) $projectExpired->diffInDays($present, true);

            $projectClass['status'] = 'on-progress';
            $projectClass['due'] = "$diff days";

            if ($projectUser->poin !== null) {
                $projectClass['status'] = $projectUser->poin >= $passPoin ? 'Complete' : 'failed';
            }

            if ($diff <= 7) {
                $projectClass['status'] = 'alert';
            } elseif ($diff == 1) {
                $projectClass['status'] = 'today';
                $projectClass['due'] = 'Today';
            }
        } else {
            $projectClass['status'] = 'expired';
            $projectClass['due'] = 'expired';
        }

        $projectClass['expired'] = $projectExpired->format('d F Y');

        return ['project_class' => $projectClass, 'project' => $projectClass];
    }

        public function extractProjects(array $projects): mixed
    {
        return count($projects) > 0 ? $projects : "You haven't taken a project yet";
    }

        // float, not string: the Laravel 8 API returned a JSON number (e.g. 0.9) and the
        // dashboard does arithmetic/formatting on it.
        public function calculateTodaySpent(int $userId): float
    {
        // Earliest login (lowest id) whose UTC calendar date equals today's app-timezone date.
        // Same rule as the old PHP loop (Carbon::parse(int) is UTC), filtered in SQL instead of
        // loading every login row of the user.
        $userLogin = Carbon::now();
        $firstLoginToday = UserLog::where('id_user', $userId)
            ->where('status', true)
            ->whereBetween('time', self::utcDayRange(Carbon::now()->format('Y-m-d')))
            ->orderBy('id_user_log', 'ASC')
            ->value('time');

        if ($firstLoginToday !== null) {
            $userLogin = Carbon::parse((int) $firstLoginToday);
        }

        $userLog = UserLog::where('id_user', $userId)
            ->where('status', false)
            ->orderBy('id_user_log', 'DESC')
            ->first();

        $userLog = $userLog ? Carbon::parse($userLog->time) : Carbon::now();

        return Helper::secToHour((int) $userLogin->diffInSeconds($userLog, true));
    }

        /**
     * [start, end] unix range of the UTC calendar day named by $date (Y-m-d).
     */
    public static function utcDayRange(string $date): array
    {
        $start = Carbon::createFromFormat('Y-m-d H:i:s', $date . ' 00:00:00', 'UTC')->getTimestamp();

        return [$start, $start + 86399];
    }

        public function calculateMonthlySpent(int $userId): array
    {
        // Only the time column is needed; skip model hydration for every login row.
        $logins = UserLog::where('id_user', $userId)
            ->where('status', true)
            ->orderBy('id_user_log', 'asc')
            ->toBase()
            ->pluck('time');

        $months = [];
        $times = [];
        $temp = [];

        foreach ($logins as $time) {
            $time = (int) $time;
            $month = Carbon::parse($time)->format('M');
            if (!in_array($month, $months)) {
                if (!empty($temp)) {
                    $times[] = $temp;
                }
                $temp = [];
                $months[] = $month;
            }
            $temp[] = $time;
        }
        if (!empty($temp)) {
            $times[] = $temp;
        }

        $timeValues = [];
        foreach ($times as $waktu) {
            if (count($waktu) < 1) {
                $timeValues[] = 0;
            } else {
                $first = Carbon::parse($waktu[0]);
                $last = Carbon::parse($waktu[count($waktu) - 1]);
                $timeValues[] = Helper::secToHour((int) $first->diffInSeconds($last, true)) / 10;
            }
        }

        $perBulan = [];
        for ($i = 0; $i < count($months); $i++) {
            $perBulan[$months[$i]] = $timeValues[$i] ?? 0;
        }

        $defaultMonths = ['Okt', 'Nov', 'Des'];
        foreach ($defaultMonths as $month) {
            if (!isset($perBulan[$month])) {
                $perBulan[$month] = 0;
            }
        }

        return $perBulan;
    }
}

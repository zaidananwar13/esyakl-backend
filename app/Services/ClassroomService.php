<?php

namespace App\Services;

use App\Models\CertificateStudent;
use App\Models\ClassLecture;
use App\Models\ClassReview;
use App\Models\ClassStudent;
use App\Models\Comment;
use App\Models\Kelas;
use App\Models\LearningPathClass;
use App\Models\LectureRating;
use App\Models\Project;
use App\Models\ProjectUser;
use App\Models\Syllabus;
use App\Models\SyllabusStudent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ClassroomService
{
        public function getClassroomData(User $user, ClassStudent $classStudent, int $classId, string $token): array
    {
        $projectUser = ProjectUser::where('id_class_student', $classStudent->id_class_student)
            ->select('expired', 'id_project')
            ->first();

        $present = Carbon::now()->format('U');
        $projectPassPoin = config('app-settings.grading.project_pass_score', 80);

        // Check if project access is expired
        if ($projectUser) {
            if ($projectUser->expired < $present && $classStudent->completed_at === null) {
                return [
                    'expired' => true,
                    'status' => 'expired',
                    'id_class' => $classStudent->id_class
                ];
            }

            $project = Project::select('pass_poin')
                ->where('id_project', $projectUser->id_project)
                ->first();
            $projectPassPoin = $project ? $project->pass_poin : $projectPassPoin;
        }

        $class = Kelas::select('id_class', 'title', 'id_class_level', 'duration')
            ->where('id_class', $classId)
            ->first();

        if (!$class) {
            return ['error' => 'class_not_found'];
        }

        $teachers = $this->getClassTeachers($class->id_class);
        $quizHistories = $this->getQuizHistories($classStudent, $classId, $projectPassPoin);
        $progressData = $this->getClassProgress($classStudent);
        $certificate = $this->getCertificateStatus($classStudent->id_class_student);
        $materials = $this->getMaterialsWithQuizzes($classStudent, $projectPassPoin);
        $project = $this->getProjectData($class, $classStudent, $token);

        $learningPath = LearningPathClass::select('id_learning_path')
            ->where('id_class', $class->id_class)
            ->first();

        $statusClass = 'on-progress';
        $classProgress = $progressData['progress'];

        if ($classProgress === 'completed') {
            if (!is_array($certificate)) {
                $statusClass = 'completed';
            } else {
                $classProgress = $progressData['progress_temp'];
            }
        }

        $review = ClassReview::select('star', 'content')
            ->where('id_class_student', $classStudent->id_class_student)
            ->first();

        return [
            'status' => $statusClass,
            'class' => $class->title,
            'id_class' => $class->id_class,
            'learning_path' => $learningPath ? $learningPath->id_learning_path : '-',
            'teachers' => $teachers,
            'class_progress' => $classProgress,
            'certificate' => $certificate,
            'quiz_history' => $quizHistories,
            'project' => $project,
            'last_material' => $progressData['status'] === 'completed' ? 'completed' : $progressData['last_material'],
            'material' => $materials,
            'review' => $review,
        ];
    }

        public function getClassTeachers(int $classId): array
    {
        $teachers = ClassLecture::where('id_class', $classId)->get();

        if ($teachers->isEmpty()) {
            return [];
        }

        // Batch-load the mentors and their average rating (was 2 queries per mentor).
        $users = User::select('id_user', 'name as nama', 'avatar_original as foto', 'email', 'phone_number', 'social_media')
            ->whereIn('id_user', $teachers->pluck('id_user')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id_user');

        $ratings = LectureRating::selectRaw('id_lecture, AVG(rating) AS avg_rating')
            ->whereIn('id_lecture', $teachers->pluck('id_class_lecture')->all())
            ->groupBy('id_lecture')
            ->toBase()
            ->pluck('avg_rating', 'id_lecture');

        $result = [];

        foreach ($teachers as $teacher) {
            $userData = $users->get($teacher->id_user);

            if (!$userData) {
                continue;
            }

            $rating = round($ratings[$teacher->id_class_lecture] ?? 0, 1);

            // Keep the class_lecture fields the Laravel 8 API returned (minus id_user):
            // the frontend rates a teacher with post_id = id_class_lecture.
            $result[] = [
                'id_class_lecture' => $teacher->id_class_lecture,
                'id_class' => $teacher->id_class,
                'type' => $teacher->type,
                'status' => $teacher->status,
                // Serialized like the Laravel 8 model was (ISO date string).
                'created_at' => $teacher->toArray()['created_at'] ?? null,
                'updated_at' => $teacher->toArray()['updated_at'] ?? null,
                'id_teacher' => $teacher->id_user,
                'nama' => $userData->nama,
                'foto' => $userData->foto,
                'rating' => $rating ?: 0,
                'email' => $userData->email,
                'phone' => $userData->phone_number,
                'social_media' => json_decode($userData->social_media),
            ];
        }

        return $result;
    }

        public function getQuizHistories(ClassStudent $classStudent, int $classId, int $projectPassPoin)
    {
        $quizHistories = DB::table('quiz_student')
            ->join('quiz', 'quiz_student.id_quiz', 'quiz.id_quiz')
            ->join('class_student', 'class_student.id_class_student', 'quiz_student.id_class_student')
            ->select(
                'quiz.id_quiz',
                'class_student.id_class',
                'quiz.id_syllabus',
                'quiz_student.id_quiz_student',
                'quiz_student.created_at',
                'quiz_student.grade'
            )
            ->where('quiz_student.id_class_student', $classStudent->id_class_student)
            ->where('class_student.id_class', $classId)
            // Explicit order: the old query had none and relied on heap (insertion) order,
            // which index-based plans no longer guarantee.
            ->orderBy('quiz_student.id_quiz_student', 'ASC')
            ->get();

        // One query for all syllabus titles (was one per history row).
        $syllabusTitles = $quizHistories->isEmpty() ? collect() : Syllabus::whereIn(
            'id_syllabus',
            $quizHistories->pluck('id_syllabus')->filter()->unique()->values()->all()
        )->toBase()->pluck('title', 'id_syllabus');

        foreach ($quizHistories as $history) {
            $history->quiz_title = $syllabusTitles->has($history->id_syllabus)
                ? $syllabusTitles[$history->id_syllabus]
                : '';
            $history->date = Carbon::parse($history->created_at)->format('d F Y');
            $history->score = number_format($history->grade, 1, '.', '');
            $history->status = $history->score >= $projectPassPoin ? 'Pass' : 'Not Pass';

            unset($history->created_at);
            unset($history->grade);
            unset($history->id_quiz);
            unset($history->id_quiz_student);
        }

        return $quizHistories;
    }

        public function getClassProgress(ClassStudent $classStudent): array
    {
        $lastSyllabus = Syllabus::select('id_syllabus', 'order_number')
            ->where('id_class', $classStudent->id_class)
            ->whereNotNull('title')
            ->where('title', '!=', '')
            ->orderBy('order_number', 'DESC')
            ->first();

        $mySyllabusStudent = SyllabusStudent::select('id_syllabus')
            ->where('id_class_student', $classStudent->id_class_student)
            ->first();

        if (!$mySyllabusStudent || !$lastSyllabus) {
            return [
                'progress' => [0, 0],
                'progress_temp' => [0, 0],
                'last_material' => 0,
                'status' => 'on-progress'
            ];
        }

        $mySyllabus = Syllabus::select('id_syllabus', 'order_number')
            ->where('id_syllabus', $mySyllabusStudent->id_syllabus)
            ->first();

        $progressArray = [$mySyllabus->order_number, $lastSyllabus->order_number];
        $status = 'on-progress';

        $progress = $progressArray;
        if ($mySyllabus->order_number / $lastSyllabus->order_number == 1) {
            $lastQuiz = DB::table('quiz')
                ->select('id_quiz')
                ->where('id_syllabus', $lastSyllabus->id_syllabus)
                ->first();

            $grade = DB::table('quiz_student')
                ->select('grade')
                ->where('id_class_student', $classStudent->id_class_student)
                ->where('id_quiz', $lastQuiz ? $lastQuiz->id_quiz : 0)
                ->first();

            if ($grade && $grade->grade > 79) {
                $status = 'completed';
                $progress = 'completed';
            }
        }

        return [
            'progress' => $progress,
            'progress_temp' => $progressArray,
            'last_material' => $mySyllabus->order_number,
            'status' => $status
        ];
    }

        public function getCertificateStatus(int $classStudentId): array
    {
        $certificate = CertificateStudent::select('id_class_certificate', 'created_at')
            ->where('id_class_student', $classStudentId)
            ->first();

        if (!$certificate) {
            return [
                'status' => 'on-progress',
                'message' => "You haven't finish this class yet"
            ];
        }

        $validityYears = config('app-settings.certificate.validity_years', 2);
        $expired = Carbon::createFromFormat('Y-m-d H:i:s', $certificate->created_at)
            ->addYears($validityYears);
        $expiredFormatted = $expired->format('d F Y');
        $expiredTimestamp = $expired->format('U');

        $isExpired = $expiredTimestamp < Carbon::now()->format('U');

        return [
            'id_class_certificate' => $certificate->id_class_certificate,
            'status' => $isExpired ? 'expired' : 'available',
            'message' => $isExpired
                ? "Expired at $expiredFormatted"
                : "Available until $expiredFormatted",
        ];
    }

        public function getMaterialsWithQuizzes(ClassStudent $classStudent, int $projectPassPoin): array
    {
        $syllabi = Syllabus::select('id_syllabus', 'title', 'content')
            ->where('id_class', $classStudent->id_class)
            ->whereNotNull('title')
            ->where('title', '!=', '')
            ->orderBy('order_number', 'ASC')
            ->get();

        if ($syllabi->isEmpty()) {
            return [];
        }

        $syllabusIds = $syllabi->pluck('id_syllabus')->all();

        // Quizzes of every material in one query (was one query per material).
        $quizzesBySyllabus = DB::table('quiz')
            ->whereIn('id_syllabus', $syllabusIds)
            ->get()
            ->groupBy('id_syllabus');

        // Every attempt of this student, loaded once (was re-loaded for every material,
        // followed by one quiz lookup per attempt per material).
        $attempts = DB::table('quiz_student')
            ->where('id_class_student', $classStudent->id_class_student)
            ->orderBy('created_at', 'ASC')
            ->get();

        $attemptQuizIds = $attempts->pluck('id_quiz')->filter()->unique()->values()->all();
        $attemptQuizzes = empty($attemptQuizIds)
            ? collect()
            : DB::table('quiz')->whereIn('id_quiz', $attemptQuizIds)->get()->keyBy('id_quiz');

        $syllabusLookup = array_flip($syllabusIds);
        $relevantAttempts = $attempts->filter(function ($attempt) use ($attemptQuizzes, $syllabusLookup) {
            $quiz = $attemptQuizzes->get($attempt->id_quiz);
            return $quiz && isset($syllabusLookup[$quiz->id_syllabus]);
        });

        $review = $this->loadQuizReviewData(
            $relevantAttempts->pluck('id_quiz')->unique()->values()->all(),
            $relevantAttempts->pluck('id_quiz_student')->all()
        );

        $result = [];

        foreach ($syllabi as $syllabus) {
            $quizHistories = [];

            foreach ($relevantAttempts as $history) {
                $quizInfo = $attemptQuizzes->get($history->id_quiz);

                if ((int) $quizInfo->id_syllabus !== (int) $syllabus->id_syllabus) {
                    continue;
                }

                $historyData = (object)[
                    'id_quiz' => $quizInfo->id_quiz,
                    'id_syllabus' => $quizInfo->id_syllabus,
                    'id_quiz_student' => $history->id_quiz_student,
                    'date' => Carbon::parse($history->created_at)->format('d F Y'),
                    'score' => number_format($history->grade, 1, '.', ''),
                    'status' => $history->grade >= $projectPassPoin ? 'Pass' : 'Not Pass',
                ];

                [$historyData->detail, $historyData->information] =
                    $this->buildQuizReview($review, (int) $history->id_quiz, (int) $history->id_quiz_student);

                unset($historyData->id_quiz);

                $quizHistories[] = $historyData;
            }

            $quizData = [
                'title' => $syllabus->title,
                'description' => '',
                'quizzes' => $quizzesBySyllabus->get($syllabus->id_syllabus, collect()),
                'history' => $quizHistories,
            ];

            $result[] = [$syllabus, $quizData];
        }

        return $result;
    }

    /**
     * Batch-load sections, questions, options and answers for the given quizzes/attempts.
     * Row order inside each group matches the old per-row queries.
     */
    private function loadQuizReviewData(array $quizIds, array $quizStudentIds): array
    {
        $data = ['sections' => collect(), 'questions' => collect(), 'options' => collect(), 'answers' => []];

        if (empty($quizIds)) {
            return $data;
        }

        $sections = DB::table('quiz_section')
            ->select('id_quiz_section', 'id_quiz', 'title', 'desc', 'image', 'video')
            ->whereIn('id_quiz', $quizIds)
            ->orderBy('id_quiz_section', 'ASC')
            ->get();
        $data['sections'] = $sections->groupBy('id_quiz');

        $sectionIds = $sections->pluck('id_quiz_section')->all();
        $questions = empty($sectionIds) ? collect() : DB::table('question')
            ->select('id_question', 'id_quiz_section', 'question', 'type', 'text_answere')
            ->whereIn('id_quiz_section', $sectionIds)
            ->orderBy('id_question', 'ASC')
            ->get();
        $data['questions'] = $questions->groupBy('id_quiz_section');

        $questionIds = $questions->pluck('id_question')->all();
        $options = collect();
        foreach (array_chunk($questionIds, 5000) as $chunk) {
            $options = $options->concat(DB::table('option')
                ->select('id_option', 'id_question', 'option', 'is_true')
                ->whereIn('id_question', $chunk)
                ->get());
        }
        $data['options'] = $options->groupBy('id_question');

        // answers[id_quiz_student][id_option] = first matching row (same as ->first()).
        foreach (array_chunk($quizStudentIds, 5000) as $chunk) {
            $rows = DB::table('quiz_answer')
                ->select('id_quiz_student', 'id_option', 'answer')
                ->whereIn('id_quiz_student', $chunk)
                ->get();
            foreach ($rows as $row) {
                if (!isset($data['answers'][$row->id_quiz_student][$row->id_option])) {
                    $data['answers'][$row->id_quiz_student][$row->id_option] = $row;
                }
            }
        }

        return $data;
    }

    /**
     * Detail + information of one attempt in a single pass over preloaded data.
     * Output is identical to the former buildQuizDetail() / calculateQuizInformation().
     */
    private function buildQuizReview(array $review, int $quizId, int $quizStudentId): array
    {
        $answers = $review['answers'][$quizStudentId] ?? [];
        $detail = [];
        $totalQuestions = 0;
        $correctAnswers = 0;

        foreach ($review['sections']->get($quizId, collect()) as $section) {
            $questions = $review['questions']->get($section->id_quiz_section, collect());
            $totalQuestions += $questions->count();

            $questionDetails = [];
            $nomor = 1;

            foreach ($questions as $question) {
                $options = $review['options']->get($question->id_question, collect());

                $questionDetails[] = [
                    'nomor_soal' => $nomor++,
                    'soal' => $question->question,
                    'answer' => $this->buildQuestionAnswer($question, $options, $answers),
                ];

                // Information counters (MC and short answer only, as before).
                // NOTE: quiz_answer.id_option holds the question id for these types.
                $userAnswer = $answers[$question->id_question] ?? null;
                if ($question->type === 'multiple_choice') {
                    foreach ($options as $option) {
                        if ($option->is_true == 1 && $userAnswer
                            && strtolower($option->option) === strtolower($userAnswer->answer)) {
                            $correctAnswers++;
                        }
                    }
                } elseif ($question->type === 'short_answer' && $userAnswer) {
                    $givenAnswer = strtolower(explode('#', $userAnswer->answer)[1] ?? '');
                    if ($givenAnswer === strtolower($question->text_answere)) {
                        $correctAnswers++;
                    }
                }
            }

            $detail[] = [
                'hint' => $section->title,
                'questions' => $questionDetails,
            ];
        }

        return [$detail, [
            'correct' => $correctAnswers,
            'incorrect' => $totalQuestions - $correctAnswers,
            'total_question' => $totalQuestions,
        ]];
    }

        private function buildQuestionAnswer(object $question, $options, array $answers): array
    {
        if ($question->type === 'multiple_choice') {
            return $this->buildMultipleChoiceAnswer($question, $options, $answers);
        } elseif ($question->type === 'short_answer') {
            return $this->buildShortAnswer($question, $answers);
        } else {
            return $this->buildMatchAnswer($options, $answers);
        }
    }

        private function buildMultipleChoiceAnswer(object $question, $options, array $answers): array
    {
        $userAnswer = $answers[$question->id_question] ?? null;

        $result = [];
        foreach ($options as $option) {
            $status = 'not-answer';

            if ($userAnswer) {
                if (strtolower($option->option) === strtolower($userAnswer->answer)) {
                    $status = $option->is_true ? 'correct' : 'incorrect';
                }
            }

            $result[] = [$option->option, $status];
        }

        return $result;
    }

        private function buildShortAnswer(object $question, array $answers): array
    {
        $userAnswer = $answers[$question->id_question] ?? null;

        $correctAnswer = strtolower($question->text_answere);
        $givenAnswer = $userAnswer ? strtolower(explode('#', $userAnswer->answer)[1] ?? '') : '';
        $status = $correctAnswer === $givenAnswer ? 'correct' : 'incorrect';

        // `?? ''`: an answer stored without "#" used to throw "Undefined array key 1" (HTTP 500).
        return [
            [$question->question . ' => ' . ($userAnswer ? (explode('#', $userAnswer->answer)[1] ?? '') : ''), $status]
        ];
    }

        private function buildMatchAnswer($options, array $answers): array
    {
        $result = [];
        foreach ($options as $option) {
            $userAnswer = $answers[$option->id_option] ?? null;

            $correctPair = explode('#', $option->option)[1] ?? '';
            $givenPair = $userAnswer ? (explode('#', $userAnswer->answer)[1] ?? '') : '';
            $status = $correctPair === $givenPair ? 'correct' : 'incorrect';

            $result[] = [explode('#', $option->option)[0] . ' => ' . $correctPair, $status];
        }

        return $result;
    }

        public function getProjectData(Kelas $class, ClassStudent $classStudent, string $token)
    {
        $project = Project::where('id_class', $class->id_class)->first();

        if (!$project) {
            return ['data' => 'No Project Yet.'];
        }

        unset($project->is_submition);

        $project->expired = new Carbon($classStudent->created_at);
        $project->created_at = new Carbon($classStudent->created_at);
        $project->updated_at = new Carbon($classStudent->updated_at);

        $user = User::where('api_token', $token)->first();

        if (!$user) {
            return ['data' => 'No Project Yet.'];
        }

        $projectUser = ProjectUser::where('id_class_student', $classStudent->id_class_student)
            ->where('id_project', $project->id_project)
            ->first();

        $duration = $class->duration ?? config('app-settings.class.default_expiry_days', 60);
        $project->expired = $project->expired->addDays($duration);

        $idProjectResult = null;

        if ($projectUser) {
            $presult = DB::table('project_result')
                ->where('id_project_student', $projectUser->id_project_student)
                ->first();

            $idProjectResult = $projectUser->id_project_student;

            if ($presult) {
                $project->status = 'Turned in';

                if ($projectUser->poin !== null) {
                    $passPoin = $project->pass_poin ?: config('app-settings.grading.project_pass_score', 80);

                    $projectComment = Comment::where('id_commented', $projectUser->id_project_student)
                        ->where('commented', 'project_student')
                        ->orderBy('id_comment', 'desc')
                        ->first();

                    $project->lectureNote = [
                        'grade' => (int)$projectUser->poin,
                        'status' => (int)$projectUser->poin >= (int)$passPoin ? 'Approved' : 'Disapproved',
                        'note' => $projectComment ? $projectComment->content : 'No comment was given.',
                        'noted_at' => $projectUser->updated_at,
                    ];
                } else {
                    $project->lectureNote = ['status' => 'Waiting to be graded.'];
                }
            } else {
                $project->status = 'No File Attached';
                $project->lectureNote = ['status' => 'Empty, No File Submitted Yet.'];
            }
        } else {
            $project->status = 'No File Attached';
            $project->lectureNote = ['status' => 'Empty, No File Submitted Yet.'];
        }

        $project->expired = $project->expired->format('d M Y');
        unset($project->updated_at);

        $now = Carbon::now()->format('d M Y');
        $isActive = $project->expired > $now;

        $project->project_title = $project->title;
        $project->date = $project->expired;

        $project->history = 'No project upload history found.';

        if ($idProjectResult) {
            $projectResults = DB::table('project_result')
                ->where('id_project_student', $idProjectResult)
                ->orderBy('created_at', 'asc')
                ->get();

            $history = [];
            foreach ($projectResults as $result) {
                $status = 'Waiting to be Graded';
                if ($result->status !== null) {
                    $status = $result->status == 2 ? 'Approved' : 'Disapproved';
                }

                $history[] = [
                    'title' => $project->title,
                    'date' => Carbon::parse($result->created_at)->format('d F Y'),
                    'status' => $status,
                ];
            }

            $project->history = $history;
        }

        return $project;
    }
}

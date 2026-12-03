<?php

namespace App\Services;

use App\Helpers\DateHelper;
use App\Helper;
use App\Models\ClassStudent;
use App\Models\QuizAnswer;
use App\Models\QuizProgress;
use App\Models\QuizStudent;
use App\Models\Syllabus;
use App\Models\SyllabusStudent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuizService
{
    protected int $passScore;

    public function __construct()
    {
        $this->passScore = config('app-settings.grading.pass_score', 78);
    }

    public function getQuizForSyllabus(int $syllabusId, int $userId): ?array
    {
        $syllabus = Syllabus::select('title as judul', 'id_syllabus')
            ->where('id_syllabus', $syllabusId)
            ->first();

        if (!$syllabus) {
            return null;
        }

        $quiz = DB::table('quiz')
            ->where('id_syllabus', $syllabusId)
            ->first();

        if (!$quiz) {
            return null;
        }

        return [
            'title' => $syllabus->judul,
            'quizzes' => $this->getQuizSections($quiz->id_quiz),
            'history' => $this->getQuizHistory($userId, $syllabusId)
        ];
    }

    public function getQuizSections(int $quizId): array
    {
        $sections = DB::table('quiz_section')
            ->where('id_quiz', $quizId)
            ->select(
                'id_quiz_section',
                'id_quiz',
                'title as question',
                'desc as description',
                'image',
                'video'
            )
            ->orderBy('order_number', 'asc')
            ->get();

        if ($sections->isEmpty()) {
            return [];
        }

        // Batch-load questions and options of every section (was 1 query per section and
        // 1 per question). Same ORDER BY as before, grouped per parent afterwards.
        $questionRows = DB::table('question')
            ->select('id_question', 'id_quiz_section', 'question as soal', 'type as tipe_soal', 'desc', 'image')
            ->whereIn('id_quiz_section', $sections->pluck('id_quiz_section')->all())
            ->orderBy('order_number', 'ASC')
            ->get();

        $optionRows = $this->loadOptionsByQuestion($questionRows->pluck('id_question')->all());

        $questionsBySection = [];
        foreach ($questionRows as $row) {
            $sectionId = $row->id_quiz_section;
            unset($row->id_quiz_section);
            $questionsBySection[$sectionId][] = $row;
        }

        $result = [];
        $orderNumber = 1;

        foreach ($sections as $section) {
            $questions = $this->buildQuestions(
                collect($questionsBySection[$section->id_quiz_section] ?? []),
                $optionRows,
                $orderNumber
            );
            $section->quiz = $questions['questions'];
            $orderNumber = $questions['next_order'];
            $result[] = $section;
        }

        return $result;
    }

    public function getQuestions(int $sectionId, int $startOrder = 1): array
    {
        $questions = DB::table('question')
            ->select('id_question', 'question as soal', 'type as tipe_soal', 'desc', 'image')
            ->where('id_quiz_section', $sectionId)
            ->orderBy('order_number', 'ASC')
            ->get();

        return $this->buildQuestions(
            $questions,
            $this->loadOptionsByQuestion($questions->pluck('id_question')->all()),
            $startOrder
        );
    }

    /**
     * @return array<int, \Illuminate\Support\Collection> options (id_option, option, image) per question id
     */
    private function loadOptionsByQuestion(array $questionIds): array
    {
        $grouped = [];

        foreach (array_chunk($questionIds, 5000) as $chunk) {
            $rows = DB::table('option')
                ->select('id_option', 'id_question', 'option', 'image')
                ->whereIn('id_question', $chunk)
                ->orderBy('order_number', 'ASC')
                ->get();

            foreach ($rows as $row) {
                $questionId = $row->id_question;
                unset($row->id_question);
                $grouped[$questionId] ??= collect();
                $grouped[$questionId]->push($row);
            }
        }

        return $grouped;
    }

    private function buildQuestions($questions, array $optionsByQuestion, int $startOrder): array
    {
        $orderNumber = $startOrder;
        $result = [];

        foreach ($questions as $question) {
            $options = $optionsByQuestion[$question->id_question] ?? collect();

            if ($question->tipe_soal === 'match_option') {
                $matchOptions = [];
                foreach ($options as $option) {
                    $option->order_number = $orderNumber++;
                    $optionParts = explode('#', $option->option);
                    $option->match = $optionParts[0] ?? '';
                    $option->pair = $optionParts[1] ?? '';
                    unset($option->option);
                    $matchOptions[] = $option;
                }
                $question->option = $matchOptions;
            } else {
                $question->order_number = $orderNumber++;
                $question->option = $options;
            }

            $result[] = $question;
        }

        return [
            'questions' => $result,
            'next_order' => $orderNumber
        ];
    }

    public function getOptions(int $questionId)
    {
        return DB::table('option')
            ->select('id_option', 'option', 'image')
            ->where('id_question', $questionId)
            ->orderBy('order_number', 'ASC')
            ->get();
    }

    public function getQuizHistory(int $userId, ?int $syllabusId = null)
    {
        $query = DB::table('quiz_student')
            ->select('quiz_student.created_at', 'quiz_student.grade')
            ->orderBy('id_quiz_student', 'desc');

        $history = $query->paginate(5);

        foreach ($history as $item) {
            $item->date = Carbon::parse($item->created_at)->format('d F Y');
            $item->score = number_format($item->grade, 1, '.', '');
            $item->status = $item->grade > $this->passScore ? 'Pass' : 'Not Pass';
            unset($item->created_at);
            unset($item->grade);
        }

        return $history;
    }

    public function submitQuiz(int $userId, int $syllabusId, array $answers): array
    {
        $class = DB::table('syllabus')
            ->select('id_class')
            ->where('id_syllabus', $syllabusId)
            ->first();

        if (!$class) {
            return [
                'success' => false,
                'code' => 404,
                'message' => 'Syllabus not found'
            ];
        }

        $classStudent = DB::table('class_student')
            ->where('id_user', $userId)
            ->where('id_class', $class->id_class)
            ->orderBy('id_class_student', 'DESC')
            ->first();

        if (!$classStudent) {
            return [
                'success' => false,
                'code' => 403,
                'message' => 'Error! Students are not registered in the class!'
            ];
        }

        $quizzes = Helper::generateQuiz($answers);

        if (empty($quizzes)) {
            return [
                'success' => false,
                'code' => 500,
                'message' => 'Sorry, something went wrong :('
            ];
        }

        $scoreResult = $this->calculateScore($quizzes);
        $grade = $scoreResult['grade'];
        $rightChoice = $scoreResult['correct'];
        $counter = $scoreResult['total'];

        $quiz = DB::table('quiz')
            ->select('id_quiz')
            ->where('id_syllabus', $syllabusId)
            ->first();

        $this->saveQuizAttempt($quiz->id_quiz, $classStudent->id_class_student, $grade, $quizzes);

        return [
            'success' => true,
            'code' => 200,
            'message' => "Congrats, you answer precisely $rightChoice out of $counter!",
            'correct' => $rightChoice,
            'question' => $counter,
            'grade' => $grade,
            'status' => $grade > $this->passScore ? 'Pass' : 'Not Pass'
        ];
    }

    public function calculateScore(array $quizzes): array
    {
        $counter = count($quizzes);
        $rightChoice = 0;

        // Batch-load the options/questions every answer refers to (was 2-3 queries per answer).
        // `id_quiz` holds an option id (match) or a question id (short answer / multiple choice).
        $ids = array_values(array_unique(array_map(fn($q) => $q['id_quiz'], $quizzes)));

        $optionById = collect();
        $questionById = collect();
        $optionsByQuestion = collect();
        if (!empty($ids)) {
            $optionById = DB::table('option')->select('id_option', 'option')->whereIn('id_option', $ids)->get()->keyBy('id_option');
            $questionById = DB::table('question')->select('id_question', 'text_answere')->whereIn('id_question', $ids)->get()->keyBy('id_question');
            $optionsByQuestion = DB::table('option')->select('id_question', 'is_true', 'option')->whereIn('id_question', $ids)->get()->groupBy('id_question');
        }

        foreach ($quizzes as $quiz) {
            $key = is_numeric($quiz['id_quiz']) ? (int) $quiz['id_quiz'] : $quiz['id_quiz'];
            $answer = $optionById->get($key);

            $typeAnswer = explode('#', $quiz['pilihan'])[0];

            if ($typeAnswer === 'short_answer') {
                $ans = $questionById->get($key);

                if ($ans && strtolower($ans->text_answere) === strtolower(explode('#', $quiz['pilihan'])[1])) {
                    $rightChoice++;
                }
            } elseif ($typeAnswer === 'match') {
                if ($answer && explode('#', $quiz['pilihan'])[1] === explode('#', $answer->option)[1]) {
                    $rightChoice++;
                }
            } else {
                $answerOptions = $optionsByQuestion->get($key, collect());

                foreach ($answerOptions as $ans) {
                    if ($ans->option === $quiz['pilihan'] && $ans->is_true == 1) {
                        $rightChoice++;
                    }
                }
            }
        }

        $grade = $counter > 0 ? ($rightChoice / $counter) * 100 : 0;

        return [
            'grade' => $grade,
            'correct' => $rightChoice,
            'total' => $counter
        ];
    }

    public function saveQuizAttempt(int $quizId, int $classStudentId, float $grade, array $quizzes): QuizStudent
    {
        $quizStudent = new QuizStudent();
        $quizStudent->id_quiz = $quizId;
        $quizStudent->id_class_student = $classStudentId;
        $quizStudent->grade = $grade;
        $quizStudent->save();

        $ids = array_values(array_unique(array_map(fn($q) => $q['id_quiz'], $quizzes)));
        $optionById = empty($ids) ? collect() : DB::table('option')
            ->select('id_question', 'id_option')
            ->whereIn('id_option', $ids)
            ->get()
            ->keyBy('id_option');

        foreach ($quizzes as $quiz) {
            $answer = $optionById->get(is_numeric($quiz['id_quiz']) ? (int) $quiz['id_quiz'] : $quiz['id_quiz']);

            if ($answer) {
                $quizAnswer = new QuizAnswer();
                $quizAnswer->id_quiz_student = $quizStudent->id_quiz_student;
                $quizAnswer->id_question = $answer->id_question;
                $quizAnswer->id_option = $answer->id_option;
                $quizAnswer->answer = $quiz['pilihan'];
                $quizAnswer->save();
            }
        }

        return $quizStudent;
    }

        public function getQuizKey(?int $syllabusId = null): array
    {
        if ($syllabusId === null) {
            return [];
        }

        $quizContainer = DB::table('quiz')
            ->select('id_quiz')
            ->where('id_syllabus', $syllabusId)
            ->get();

        $arrayTemp = [];
        foreach ($quizContainer as $container) {
            $sections = DB::table("quiz_section")
                ->select("id_quiz_section", "title as question", "image", "video")
                ->where('id_quiz', $container->id_quiz)
                ->get();

            $arrayTemp = $sections;
        }
        $quizContainer = $arrayTemp;

        $result = [];
        $number = 0;

        foreach ($quizContainer as $container) {
            $questions = DB::table('question')
                ->select('id_question', 'question as soal', 'type as tipe_soal', 'desc', 'image')
                ->where('id_quiz_section', $container->id_quiz_section)
                ->orderBy('order_number', 'ASC')
                ->get();

            foreach ($questions as $question) {
                $number++;
                $question->nomor = $number;
                $question->option = DB::table('option')
                    ->select('id_option', 'option', 'is_true')
                    ->where('id_question', $question->id_question)
                    ->orderBy('order_number', 'ASC')
                    ->get();
            }

            $result[] = $questions;
        }

        return $result;
    }

        public function getSampleQuiz(): array
    {
        $quiz = DB::table('quiz')
            ->where('id_syllabus', 2)
            ->first();

        if (!$quiz) {
            return ['quiz' => []];
        }

        $quizContainer = DB::table('quiz_section')
            ->where('id_quiz', $quiz->id_quiz)
            ->select("quiz_section.id_quiz_section", "quiz_section.id_quiz", "quiz_section.title as question", "quiz_section.image", "quiz_section.video")
            ->orderBy('order_number', 'asc')
            ->get();

        $result = [];
        foreach ($quizContainer as $container) {
            $questions = DB::table('question')
                ->select('id_question', 'question as soal', 'type as tipe_soal', 'desc', 'image')
                ->where('id_quiz_section', $container->id_quiz_section)
                ->orderBy('order_number', 'ASC')
                ->get();

            foreach ($questions as $question) {
                $options = DB::table('option')
                    ->select('id_option', 'option', 'image', 'order_number')
                    ->where('id_question', $question->id_question)
                    ->orderBy('order_number', 'ASC')
                    ->get();

                if ($question->tipe_soal === 'match_option') {
                    $matchTmp = [];
                    $pairTmp = [];

                    foreach ($options as $matchPair) {
                        $optionParts = explode('#', $matchPair->option);
                        $matchPair->match = $optionParts[0] ?? '';
                        $pairTmp[] = $optionParts[1] ?? '';
                        unset($matchPair->option);
                        $matchTmp[] = $matchPair;
                    }

                    $question->option = [
                        'draggable' => $matchTmp,
                        'pairs' => $pairTmp,
                    ];
                } else {
                    $question->option = $options;
                }
            }

            $container->quiz = $questions;
            $result[] = $container;
        }

        return [
            'quiz' => [
                [
                    "id_question" => 1321,
                    "soal" => "<p>Tarikla</p>",
                    "tipe_soal" => "match_option",
                    "desc" => null,
                    "image" => null,
                    "option" => [
                        [
                            'dragable' => [
                                ["id_option" => 3465, "image" => null, "match" => "خَاشِعٌ"],
                                ["id_option" => 3466, "image" => null, "match" => "a"],
                                ["id_option" => 3467, "image" => null, "match" => "b"],
                                ["id_option" => 3468, "image" => null, "match" => "s"],
                                ["id_option" => 3469, "image" => null, "match" => "e"],
                            ],
                            'pairs' => ["خَاشِعٌ", "a", "b", "s", "e"]
                        ],
                    ],
                ]
            ]
        ];
    }

        public function getOptionById(int $optionId)
    {
        // SECURITY: public endpoint - never expose the answer key (is_true).
        return DB::table('option')
            ->select('id_option', 'id_question', 'option', 'image', 'order_number', 'created_at', 'updated_at')
            ->where('id_option', $optionId)
            ->get();
    }

        public function getQuizProgress(int $userId)
    {
        return QuizProgress::select("id_kategori_silabus", "grade", "updated_at")
            ->where("id_user", $userId)
            ->get();
    }

        public function isQuizCompleted(int $userId, int $kategoriSilabusId): bool
    {
        return QuizProgress::where("id_user", $userId)
            ->where("id_kategori_silabus", $kategoriSilabusId)
            ->count() > 0;
    }
}

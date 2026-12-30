<?php

declare(strict_types=1);

namespace App\Http\Controllers\Student;

use App\Application\Quiz\Services\QuizService;
use App\Application\User\Services\ParentStudentLinkService;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use App\Notifications\GenericDatabaseNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class QuizController extends Controller
{
    public function __construct(
        private readonly QuizService $quizService,
        private readonly ParentStudentLinkService $parentStudentLinks,
    ) {}

    /**
     * Deliberately renders outside the exam's window too: a student who arrives
     * early should read "متاح من …" rather than be shown a 403.
     */
    public function show(\Illuminate\Http\Request $request, int $quizId): Response
    {
        /** @var User $user */
        $user = auth()->user();
        $quiz = Quiz::with('unit:id,teaching_assignment_id')
            ->withCount('questions')
            ->where('is_active', true)
            ->findOrFail($quizId);

        $this->authorizeAccess($user, $quiz);

        $attempts          = $this->quizService->getAttempts($user, $quiz);
        $remainingAttempts = $this->quizService->getRemainingAttempts($user, $quiz);

        return Inertia::render('Student/Quiz', [
            'quiz' => [
                'id'                 => $quiz->id,
                'title'              => $quiz->title,
                'time_limit_minutes' => $quiz->time_limit_minutes,
                'passing_score'      => $quiz->passing_score,
                'questions_count'    => (int) $quiz->questions_count,
                'total_points'       => (int) $quiz->questions()->sum('points'),
                'is_open'            => $quiz->isOpen(),
                'opens_at'           => $quiz->available_from?->toIso8601String(),
                'closes_at'          => $quiz->available_until?->toIso8601String(),
                'window_label'       => $quiz->windowLabel(),
            ],
            // Question text is deliberately withheld until `start` has checked
            // the availability window and created the student's attempt.
            'questions'         => [],
            'attempts'          => $attempts,
            'remainingAttempts' => $remainingAttempts,
            // Lesson/class context the student came from, so result/back
            // returns to the same lesson instead of my-assessments.
            'returnTo' => $request->integer('from_group') >= 1 ? [
                'group_id' => $request->integer('from_group'),
                'lesson_id' => $request->integer('lesson') >= 1 ? $request->integer('lesson') : null,
                'url' => route('student.learn', ['groupId' => $request->integer('from_group')])
                    . ($request->integer('lesson') >= 1 ? '?lesson=' . $request->integer('lesson') : ''),
            ] : null,
        ]);
    }

    public function start(int $quizId): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        $quiz = Quiz::with([
            'unit:id,teaching_assignment_id',
            'questions.options:id,question_id,option_text',
        ])->findOrFail($quizId);

        $this->authorizeAccess($user, $quiz);

        // "متاح من / إلى" is the teacher's own gate on the exam.
        abort_unless($quiz->isOpen(), 403, 'هذا الاختبار غير متاح حالياً.');
        abort_if($quiz->questions->isEmpty(), 422, 'الاختبار لا يحتوي على أسئلة.');

        try {
            $attempt = $this->quizService->startAttempt($user, $quiz);

            return response()->json([
                'attempt_id' => $attempt->id,
                'started_at' => $attempt->started_at->toIso8601String(),
                // `is_correct` was not selected by the relationship above and
                // is never serialized to the browser.
                'questions'  => $this->presentQuestions($quiz, $attempt->id),
                'options' => [
                    'allow_navigation' => $quiz->allow_navigation ?? true,
                    'allow_review' => $quiz->allow_review ?? true,
                    'instant_feedback' => (bool) $quiz->instant_feedback,
                    'show_correct_answer' => $quiz->show_correct_answer ?? true,
                ],
            ]);
        } catch (LogicException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Submit quiz answers — graded 100% server-side.
     * Client sends: { attempt_id, answers: { question_id: [option_id, ...] } }
     */
    public function submit(Request $request, int $quizId): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        $quiz = Quiz::with('unit:id,teaching_assignment_id')->findOrFail($quizId);

        $this->authorizeAccess($user, $quiz);

        $validated = $request->validate([
            'attempt_id' => ['required', 'integer', 'min:1'],
            'answers'    => ['required', 'array', 'max:200'],
            'answers.*.text' => ['nullable', 'string', 'max:20000'],
            'answers.*.file_path' => ['nullable', 'string', 'max:500'],
            'answers.*.file_name' => ['nullable', 'string', 'max:255'],
        ]);

        $attempt = \App\Domain\Quiz\Models\QuizAttempt::where('id', $validated['attempt_id'])
            ->where('user_id', $user->id)
            ->where('quiz_id', $quiz->id)
            ->firstOrFail();

        // validated() drops `answers` entries that are plain option-id lists
        // (only answers.*.text/file_* subkeys have rules), so read the raw
        // array — it was still validated above for shape/size.
        $answers = $request->input('answers');
        $answers = is_array($answers) ? $answers : [];

        try {
            $result = $this->quizService->submitAttempt($attempt, $answers);

            if ($result->needsGrading()) {
                $this->parentStudentLinks->notifyLinkedParents(
                    $user,
                    new GenericDatabaseNotification([
                        'title' => 'تسليم اختبار جديد 📝',
                        'message' => "ابنكم الطالب {$user->name} سلم اختبار '{$quiz->title}' وبانتظار تصحيح الأسئلة المقالية من المعلم.",
                        'link' => route('parent.dashboard', ['student_id' => $user->id]),
                    ]),
                );
            } else {
                $this->parentStudentLinks->notifyLinkedParents(
                    $user,
                    new GenericDatabaseNotification([
                        'title' => 'نتيجة اختبار جديدة',
                        'message' => "ابنكم الطالب {$user->name} حصل على {$result->score}% في اختبار '{$quiz->title}' ({$result->earned_points}/{$result->total_points}).",
                        'link' => route('parent.dashboard', ['student_id' => $user->id]),
                    ]),
                );
            }

            return response()->json([
                'score'         => $result->score,
                'passed'        => $result->passed,
                'passing_score' => $attempt->quiz->passing_score,
                'earned_points' => $result->earned_points,
                'total_points'  => $result->total_points,
                'status'        => $result->status,
                'needs_grading' => $result->needsGrading(),
                'display' => [
                    'question' => $quiz->result_show_question ?? true, 'answer' => $quiz->result_show_answer ?? true,
                    'correct' => $quiz->show_correct_answer ?? true, 'score' => $quiz->result_show_score ?? true,
                    'feedback' => $quiz->result_show_feedback ?? true,
                ],
                'review' => ($quiz->allow_review ?? true) ? $quiz->questions()->with('options')->get()->map(function ($q) use ($result) {
                    $raw = ($result->answers ?? [])[$q->id] ?? [];
                    $selected = array_map('intval', (array) ($raw['selected_options'] ?? []));
                    return ['id' => $q->id, 'question_text' => $q->question_text, 'points' => $q->points,
                        'earned_points' => $raw['earned_points'] ?? null, 'is_correct' => $raw['is_correct'] ?? null,
                        'student_text' => $raw['text'] ?? null, 'feedback' => $raw['feedback'] ?? null,
                        'options' => $q->options->map(fn ($o) => ['id' => $o->id, 'text' => $o->option_text, 'is_correct' => (bool) $o->is_correct, 'selected' => in_array($o->id, $selected, true)])->values()];
                })->values() : [],
            ]);
        } catch (LogicException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function uploadEssayFile(Request $request, int $quizId): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        $quiz = Quiz::with('unit:id,teaching_assignment_id')->findOrFail($quizId);
        $this->authorizeAccess($user, $quiz);

        $validated = $request->validate([
            'attempt_id'  => ['required', 'integer', 'min:1'],
            'question_id' => ['required', 'integer', 'min:1'],
            'file'        => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $attempt = \App\Domain\Quiz\Models\QuizAttempt::where('id', $validated['attempt_id'])
            ->where('user_id', $user->id)
            ->where('quiz_id', $quiz->id)
            ->firstOrFail();

        abort_if($attempt->isSubmitted(), 422, 'تم تسليم الاختبار مسبقاً.');

        $question = $quiz->questions()->whereKey($validated['question_id'])->firstOrFail();
        abort_unless($question->allow_file_upload, 422, 'هذا السؤال لا يقبل رفع ملفات.');

        $file = $request->file('file');
        $path = app(\App\Services\PrivateBlobStorage::class)->storePrivate($file, "quiz_essays/{$attempt->id}/q{$question->id}");

        return response()->json([
            'file_path' => $path,
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $file->getSize(),
        ]);
    }

    public function downloadEssayFile(int $attemptId, int $questionId): \Symfony\Component\HttpFoundation\Response
    {
        /** @var User $user */
        $user = auth()->user();
        $attempt = \App\Domain\Quiz\Models\QuizAttempt::with(['quiz.unit.assignment', 'user'])->findOrFail($attemptId);

        $isStudent = $attempt->user_id === $user->id;
        $isTeacher = $attempt->quiz?->unit?->assignment?->teacher_id === $user->id;
        $isAdmin = $user->isAdmin();
        $isParent = \App\Domain\User\Models\ParentStudentLink::query()
            ->where('parent_user_id', $user->id)
            ->where('student_user_id', $attempt->user_id)
            ->whereNotNull('verified_at')
            ->exists();

        abort_unless($isStudent || $isTeacher || $isAdmin || $isParent, 403, 'غير مصرح لك بعرض هذا الملف.');

        $answers = $attempt->answers ?? [];
        $questionAnswer = $answers[$questionId] ?? null;
        $storedPath = is_array($questionAnswer) ? ($questionAnswer['file_path'] ?? null) : null;

        abort_unless(is_string($storedPath) && filled($storedPath), 404, 'الملف غير موجود.');

        // H3: the stored path must belong to this attempt+question, and is
        // served through the containment-checked responder / signed Blob URL.
        $expectedPrefix = "quiz_essays/{$attempt->id}/q{$questionId}/";

        if (str_starts_with($storedPath, 'https://')) {
            $pathname = rawurldecode(ltrim((string) parse_url($storedPath, PHP_URL_PATH), '/'));
            abort_unless(str_starts_with($pathname, $expectedPrefix), 404, 'الملف غير موجود.');
            abort_if(str_contains(substr($pathname, strlen($expectedPrefix)), '/'), 404, 'الملف غير موجود.');

            return redirect(app(\App\Services\CurriculumBlobUpload::class)->downloadUrlFor($storedPath, (int) $user->id));
        }

        abort_unless(str_starts_with($storedPath, 'private://'.$expectedPrefix), 404, 'الملف غير موجود.');
        $relativePath = substr($storedPath, strlen('private://'));
        abort_if(str_contains(substr($relativePath, strlen($expectedPrefix)), '/'), 404, 'الملف غير موجود.');

        return app(\App\Services\SecureStoredFileResponse::class)->fromLocal($relativePath);
    }

    public function recordViolation(Request $request, int $quizId): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        $quiz = Quiz::with('unit:id,teaching_assignment_id')->findOrFail($quizId);

        $this->authorizeAccess($user, $quiz);

        $validated = $request->validate([
            'attempt_id' => ['required', 'integer', 'min:1'],
        ]);

        $attempt = \App\Domain\Quiz\Models\QuizAttempt::where('id', $validated['attempt_id'])
            ->where('user_id', $user->id)
            ->where('quiz_id', $quiz->id)
            ->firstOrFail();

        $attempt->increment('violations');

        return response()->json([
            'violations' => $attempt->violations,
        ]);
    }

    /**
     * Quizzes belong to a unit of the syllabus; a live subscription to that
     * teacher's subject unlocks them, whether the student sits in a group or
     * takes private lessons.
     */
    private function authorizeAccess(User $user, Quiz $quiz): void
    {
        abort_if($quiz->lesson && ! $quiz->lesson->isVisibleToStudents(), 403, 'هذا الدرس لم يُنشر للطلاب بعد.');
        $assignmentId = $quiz->unit?->teaching_assignment_id;

        abort_unless(
            $assignmentId && $user->hasActiveSubscriptionToAssignment($assignmentId),
            403,
            'يجب أن يكون لديك اشتراك فعّال في هذه المجموعة.',
        );
    }

    /**
     * Questions are disclosed only after the attempt has started. The query in
     * `start` selects no answer-key column, so even accidental serialization of
     * an option cannot reveal whether it is correct.
     *
     * @return array<int, array<string, mixed>>
     */
    private function presentQuestions(Quiz $quiz, int $attemptId): array
    {
        $questions = $quiz->shuffle_questions ? $quiz->questions->shuffle() : $quiz->questions;
        $shuffleChoices = (bool) ($quiz->shuffle_choices ?? false);
        return $questions->map(function ($question) use ($shuffleChoices, $attemptId): array {
            $options = $question->options;
            // MCQ choices only; seeded by attempt+question so the order is
            // stable within an attempt (refresh-safe) yet differs per attempt.
            // Grading is by option id, so correctness is unaffected.
            if (($question->shuffle_choices ?? $shuffleChoices) && in_array($question->type, ['single', 'multiple'], true)) {
                $options = $options->sortBy(fn ($option): string => hash('sha256', "{$attemptId}:{$question->id}:{$option->id}"));
            }
            return [
                'id'                => $question->id,
                'text'              => $question->question_text,
                'type'              => $question->type,
                'points'            => max(1, (int) $question->points),
                'allow_file_upload' => (bool) $question->allow_file_upload,
                'options'           => $options->map(fn ($option): array => [
                    'id'   => $option->id,
                    'text' => $option->option_text,
                ])->values()->all(),
            ];
        })->values()->all();
    }
}

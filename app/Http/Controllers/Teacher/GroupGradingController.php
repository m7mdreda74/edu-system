<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Domain\Learning\Models\Worksheet;
use App\Domain\Learning\Models\WorksheetSubmission;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Quiz\Models\QuizAttempt;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Http\Controllers\Controller;
use App\Notifications\GenericDatabaseNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Grading inside the group workspace (تفاصيل المجموعة) — the teacher never
 * leaves the group: assessments list → submissions → per-student grading
 * screen with prev/next and results history, Qatar qeducation style.
 */
class GroupGradingController extends Controller
{
    private function group(int $groupId): TeachingGroup
    {
        return TeachingGroup::query()
            ->whereKey($groupId)
            ->whereHas('assignment', fn ($q) => $q->where('teacher_id', Auth::id()))
            ->firstOrFail();
    }

    /**
     * Server-side publish gate: grading (submissions list, grading screen,
     * saving a grade) is only available once the assessment is published
     * (is_active) — mirrors the UI, which hides the grading button and
     * shows «انشر عشان تصحح» until then. The list and the settings/publish
     * endpoints stay open so the teacher can publish.
     */
    private function ensurePublished(bool $isActive): void
    {
        abort_unless($isActive, 403, 'انشر التقييم أولًا عشان تقدر تصححه.');
    }

    /** Assessments of this group with submission/grading counts. */
    public function index(int $groupId): JsonResponse
    {
        $group = $this->group($groupId);

        $quizzes = $group->quizzes()
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('quizzes', 'teaching_group_id'),
                fn ($q) => $q->where(fn ($w) => $w->where('teaching_group_id', $group->id)->orWhereNull('teaching_group_id')))
            ->withCount([
                'questions',
                'attempts as submissions_count' => fn ($q) => $q->whereNotNull('submitted_at'),
                'attempts as pending_count' => fn ($q) => $q->whereNotNull('submitted_at')->where('status', 'needs_grading'),
                'attempts as graded_count' => fn ($q) => $q->whereNotNull('submitted_at')->where('status', 'graded'),
            ])
            ->with(['questions:id,quiz_id,points','attempts:id,quiz_id,score,submitted_at'])->latest('id')->limit(100)->get()
            ->map(fn (Quiz $quiz): array => [
                'kind' => 'quiz', 'id' => $quiz->id, 'title' => $quiz->title,
                'type_label' => 'اختبار إلكتروني', 'category_label' => Quiz::CATEGORIES[$quiz->category ?? 'formative'] ?? 'تقييم بنائي',
                'questions_count' => $quiz->questions_count,
                'available_from' => $quiz->available_from?->toIso8601String(),
                'available_until' => $quiz->available_until?->toIso8601String(),
                'max_score' => (int) $quiz->questions->sum(fn ($q) => max(1, (int) $q->points)),
                'avg_percent' => $quiz->attempts->whereNotNull('submitted_at')->avg('score') !== null ? (int) round($quiz->attempts->whereNotNull('submitted_at')->avg('score')) : null,
                'status_label' => $quiz->isOpen() ? 'منشور' : 'غير منشور', 'is_active' => (bool) $quiz->is_active,
                'settings' => ['title'=>$quiz->title,'is_active'=>(bool)$quiz->is_active,'available_from'=>$quiz->available_from?->format('Y-m-d\TH:i'),'available_until'=>$quiz->available_until?->format('Y-m-d\TH:i'),'max_attempts'=>$quiz->max_attempts,'allow_late_submission'=>(bool)$quiz->allow_late_submission,'category'=>$quiz->category ?? 'formative','grade_release'=>$quiz->grade_release ?? 'instant','aggregation'=>$quiz->aggregation ?? 'last','time_limit_minutes'=>$quiz->time_limit_minutes,'passing_score'=>$quiz->passing_score,'shuffle_questions'=>(bool)$quiz->shuffle_questions,'shuffle_choices'=>(bool)($quiz->shuffle_choices ?? false),'allow_review'=>$quiz->allow_review ?? true,'allow_navigation'=>$quiz->allow_navigation ?? true,'show_correct_answer'=>$quiz->show_correct_answer ?? true,'instant_feedback'=>(bool)$quiz->instant_feedback,'skip_correct_on_retry'=>(bool)$quiz->skip_correct_on_retry],
                'submissions_count' => $quiz->submissions_count,
                'pending_count' => $quiz->pending_count,
                'graded_count' => $quiz->graded_count,
            ])->values();

        $worksheets = $group->worksheets()
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('worksheets', 'teaching_group_id'),
                fn ($q) => $q->where(fn ($w) => $w->where('teaching_group_id', $group->id)->orWhereNull('teaching_group_id')))
            ->where('requires_submission', true)
            ->withCount([
                'submissions as submissions_count',
                'submissions as pending_count' => fn ($q) => $q->whereNull('graded_at'),
                'submissions as graded_count' => fn ($q) => $q->whereNotNull('graded_at'),
            ])
            ->with('submissions:id,worksheet_id,score')->latest('id')->limit(100)->get()
            ->map(fn (Worksheet $sheet): array => [
                'kind' => 'worksheet', 'id' => $sheet->id, 'title' => $sheet->title,
                'type_label' => $sheet->type === Worksheet::TYPE_PAPER_EXAM ? 'تقييم ورقي' : 'تقييم دوري', 'category_label' => Quiz::CATEGORIES[$sheet->category ?? 'formative'] ?? 'تقييم بنائي',
                'max_score' => $sheet->max_score ?? 100,
                'available_from' => $sheet->available_from?->toIso8601String(),
                'available_until' => $sheet->due_date?->toIso8601String(),
                'avg_percent' => $sheet->submissions->whereNotNull('score')->avg('score') !== null && ($sheet->max_score ?? 100) > 0 ? (int) round($sheet->submissions->whereNotNull('score')->avg('score') / ($sheet->max_score ?? 100) * 100) : null,
                'status_label' => ($sheet->is_active ?? true) ? 'منشور' : 'غير منشور', 'is_active' => (bool) ($sheet->is_active ?? true),
                'settings' => ['title'=>$sheet->title,'is_active'=>(bool)($sheet->is_active ?? true),'available_from'=>$sheet->available_from?->format('Y-m-d\TH:i'),'available_until'=>$sheet->due_date?->format('Y-m-d'),'max_attempts'=>$sheet->max_attempts,'allow_late_submission'=>(bool)$sheet->allow_late_submission,'category'=>$sheet->category ?? 'formative','max_score'=>$sheet->max_score ?? 100],
                'submissions_count' => $sheet->submissions_count,
                'pending_count' => $sheet->pending_count,
                'graded_count' => $sheet->graded_count,
            ])->values();

        return response()->json(['assessments' => $quizzes->concat($worksheets)->values()]);
    }

    /** Submissions list + per-student results history for one assessment. */
    public function submissions(int $groupId, string $kind, int $assessmentId): JsonResponse
    {
        $group = $this->group($groupId);

        if ($kind === 'quiz') {
            $quiz = $this->quizInGroup($group, $assessmentId);
            $this->ensurePublished((bool) $quiz->is_active);
            $attempts = QuizAttempt::query()
                ->where('quiz_id', $quiz->id)->whereNotNull('submitted_at')
                ->with('user:id,name,email')
                ->orderBy('submitted_at')->get();

            $counters = [];
            $rows = $attempts->map(function (QuizAttempt $a) use (&$counters): array {
                $counters[$a->user_id] = ($counters[$a->user_id] ?? 0) + 1;
                return [
                    'id' => $a->id, 'student_id' => $a->user_id,
                    'student_name' => $a->user?->name ?? 'طالب',
                    'attempt_number' => $counters[$a->user_id],
                    'submitted_at' => $a->submitted_at?->toIso8601String(),
                    'status' => $a->status ?? 'graded',
                    'earned' => $a->earned_points, 'maximum' => $a->total_points,
                    'score_percent' => $a->score,
                ];
            })->values();

            return response()->json([
                'assessment' => ['kind' => 'quiz', 'id' => $quiz->id, 'title' => $quiz->title],
                'submissions' => $rows,
            ]);
        }

        abort_unless($kind === 'worksheet', 404);
        $sheet = $this->worksheetInGroup($group, $assessmentId);
        $this->ensurePublished((bool) ($sheet->is_active ?? true));
        $subs = WorksheetSubmission::query()
            ->where('worksheet_id', $sheet->id)
            ->with('student:id,name,email')
            ->orderBy('submitted_at')->get();

        $counters = [];
        $rows = $subs->map(function (WorksheetSubmission $s) use (&$counters): array {
            $counters[$s->student_id] = ($counters[$s->student_id] ?? 0) + 1;
            return [
                'id' => $s->id, 'student_id' => $s->student_id,
                'student_name' => $s->student?->name ?? 'طالب',
                'attempt_number' => $counters[$s->student_id],
                'submitted_at' => $s->submitted_at?->toIso8601String(),
                'status' => $s->graded_at ? 'graded' : 'needs_grading',
                'earned' => $s->score, 'maximum' => $sheet->max_score ?? 100,
                'is_late' => (bool) $s->is_late,
            ];
        })->values();

        return response()->json([
            'assessment' => ['kind' => 'worksheet', 'id' => $sheet->id, 'title' => $sheet->title, 'max_score' => $sheet->max_score ?? 100],
            'submissions' => $rows,
        ]);
    }

    /** Grading screen payload for one quiz attempt (+ prev/next + history). */
    public function attempt(int $groupId, int $attemptId): JsonResponse
    {
        $group = $this->group($groupId);
        $attempt = QuizAttempt::query()
            ->with(['quiz.questions.options', 'user:id,name,email'])
            ->whereNotNull('submitted_at')->findOrFail($attemptId);
        $quiz = $this->quizInGroup($group, (int) $attempt->quiz_id);
        $this->ensurePublished((bool) $quiz->is_active);

        $answers = $attempt->answers ?? [];
        $questions = $attempt->quiz->questions->map(function ($question) use ($answers, $attempt): array {
            $raw = $answers[$question->id] ?? null;
            $selected = is_array($raw) ? ($raw['selected_options'] ?? []) : [];
            return [
                'id' => $question->id, 'order' => $question->order,
                'question_text' => $question->question_text, 'type' => $question->type,
                'points' => max(1, (int) $question->points),
                'model_answer' => $question->model_answer,
                'options' => $question->options->map(fn ($o) => [
                    'id' => $o->id, 'text' => $o->option_text,
                    'is_correct' => (bool) $o->is_correct,
                    'selected' => in_array($o->id, array_map('intval', (array) $selected), true),
                ])->values(),
                'student_text' => is_array($raw) ? ($raw['text'] ?? null) : null,
                'file_download_url' => $question->type === 'essay' && is_array($raw) && filled($raw['file_path'] ?? null)
                    ? route('quizzes.attempts.essay-file', ['attemptId' => $attempt->id, 'questionId' => $question->id]) : null,
                'earned_points' => is_array($raw) ? ($raw['earned_points'] ?? null) : null,
                'feedback' => is_array($raw) ? ($raw['feedback'] ?? null) : null,
                'is_correct' => is_array($raw) ? ($raw['is_correct'] ?? null) : null,
            ];
        })->values();

        return response()->json([
            'kind' => 'quiz',
            'assessment' => ['id' => $attempt->quiz_id, 'title' => $attempt->quiz?->title],
            'submission' => [
                'id' => $attempt->id, 'student_name' => $attempt->user?->name,
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'status' => $attempt->status ?? 'graded',
                'earned' => $attempt->earned_points, 'maximum' => $attempt->total_points,
                'teacher_feedback' => $attempt->teacher_feedback,
            ],
            'questions' => $questions,
            'navigation' => $this->navigation(
                QuizAttempt::query()->where('quiz_id', $attempt->quiz_id)->whereNotNull('submitted_at')
                    ->orderBy('submitted_at')->pluck('id')->all(), $attempt->id),
            'history' => $this->quizHistory($attempt),
        ]);
    }

    public function gradeAttempt(Request $request, int $groupId, int $attemptId): JsonResponse
    {
        $group = $this->group($groupId);
        $attempt = QuizAttempt::query()
            ->with(['quiz.questions.options', 'user.parentLinks.parent'])
            ->whereNotNull('submitted_at')->findOrFail($attemptId);
        $quiz = $this->quizInGroup($group, (int) $attempt->quiz_id);
        $this->ensurePublished((bool) $quiz->is_active);

        $validated = $request->validate([
            'scores' => ['required', 'array'],
            'scores.*' => ['required', 'numeric', 'min:0'],
            'teacher_feedback' => ['nullable', 'string', 'max:1000'],
            'question_feedback' => ['nullable', 'array'],
            'question_feedback.*' => ['nullable', 'string', 'max:500'],
        ]);

        $answers = $attempt->answers ?? [];
        $totalEarned = 0.0;
        $totalMax = 0;
        foreach ($attempt->quiz->questions as $question) {
            $max = max(1, (int) $question->points);
            $totalMax += $max;
            $existing = is_array($answers[$question->id] ?? null) ? $answers[$question->id] : ['type' => $question->type];
            // A missing score keeps the auto-graded points instead of wiping them.
            $awarded = min($max, max(0.0, round((float) ($validated['scores'][$question->id] ?? $existing['earned_points'] ?? 0), 2)));
            $existing['earned_points'] = $awarded;
            $existing['max_points'] = $max;
            $existing['feedback'] = trim((string) ($validated['question_feedback'][$question->id] ?? '')) ?: null;
            $answers[$question->id] = $existing;
            $totalEarned += $awarded;
        }

        $percent = (int) round(($totalEarned / max(1, $totalMax)) * 100);
        $feedback = trim((string) ($validated['teacher_feedback'] ?? '')) ?: null;
        $attempt->update([
            'score' => $percent, 'earned_points' => (int) round($totalEarned),
            'total_points' => $totalMax, 'passed' => $percent >= (int) $attempt->quiz->passing_score,
            'status' => 'graded', 'graded_at' => now(),
            'teacher_feedback' => $feedback, 'answers' => $answers,
        ]);

        $this->notify($attempt->user, $attempt->quiz->title,
            "تم تصحيح اختبار '{$attempt->quiz->title}' وحصلت على {$attempt->earned_points}/{$totalMax} ({$percent}%)."
            . ($feedback ? " ملاحظة المعلم: {$feedback}" : ''));

        return response()->json(['ok' => true, 'earned' => $attempt->earned_points, 'maximum' => $totalMax, 'score_percent' => $percent]);
    }

    /** Grading screen payload for one worksheet submission. */
    public function submission(int $groupId, int $submissionId): JsonResponse
    {
        $group = $this->group($groupId);
        $sub = WorksheetSubmission::query()->with(['worksheet', 'student:id,name,email'])->findOrFail($submissionId);
        $sheet = $this->worksheetInGroup($group, (int) $sub->worksheet_id);
        $this->ensurePublished((bool) ($sheet->is_active ?? true));

        $history = WorksheetSubmission::query()
            ->where('worksheet_id', $sheet->id)->where('student_id', $sub->student_id)
            ->orderBy('submitted_at')->get()
            ->map(fn (WorksheetSubmission $s, int $i): array => [
                'id' => $s->id, 'attempt_number' => $i + 1,
                'submitted_at' => $s->submitted_at?->toIso8601String(),
                'earned' => $s->score, 'maximum' => $sheet->max_score ?? 100,
                'status' => $s->graded_at ? 'graded' : 'needs_grading',
            ])->values();

        return response()->json([
            'kind' => 'worksheet',
            'assessment' => ['id' => $sheet->id, 'title' => $sheet->title, 'max_score' => $sheet->max_score ?? 100,
                'file_url' => filled($sheet->file_path) && $sheet->file_path !== 'private://placeholder'
                    ? route('learning.worksheet.download', $sheet->id) : null],
            'submission' => [
                'id' => $sub->id, 'student_name' => $sub->student?->name,
                'submitted_at' => $sub->submitted_at?->toIso8601String(),
                'status' => $sub->graded_at ? 'graded' : 'needs_grading',
                'earned' => $sub->score, 'maximum' => $sheet->max_score ?? 100,
                'teacher_feedback' => $sub->teacher_feedback,
                'file_url' => filled($sub->submitted_file_path) ? route('learning.submission.download', $sub->id) : null,
            ],
            'navigation' => $this->navigation(
                WorksheetSubmission::query()->where('worksheet_id', $sheet->id)
                    ->orderBy('submitted_at')->pluck('id')->all(), $sub->id),
            'history' => $history,
        ]);
    }

    public function gradeSubmission(Request $request, int $groupId, int $submissionId): JsonResponse
    {
        $group = $this->group($groupId);
        $sub = WorksheetSubmission::query()->with(['worksheet', 'student.parentLinks.parent'])->findOrFail($submissionId);
        $sheet = $this->worksheetInGroup($group, (int) $sub->worksheet_id);
        $this->ensurePublished((bool) ($sheet->is_active ?? true));
        $max = $sheet->max_score ?? 100;

        $validated = $request->validate([
            'score' => ['required', 'integer', 'min:0', 'max:'.$max],
            'teacher_feedback' => ['nullable', 'string', 'max:1000'],
        ]);
        $feedback = trim((string) ($validated['teacher_feedback'] ?? '')) ?: null;
        $sub->update(['score' => $validated['score'], 'teacher_feedback' => $feedback, 'graded_at' => now()]);

        $this->notify($sub->student, $sheet->title,
            "تم تقييم إجابتك في '{$sheet->title}' بدرجة {$validated['score']}/{$max}."
            . ($feedback ? " ملاحظات المعلم: {$feedback}" : ''));

        return response()->json(['ok' => true, 'earned' => $validated['score'], 'maximum' => $max]);
    }

    /** Publish toggle + details/settings edit from the assessments tab. */
    public function updateSettings(Request $request, int $groupId, string $kind, int $assessmentId): JsonResponse
    {
        $group = $this->group($groupId);
        $data = $request->validate([
            'title' => ['sometimes','string','min:3','max:255'],
            'is_active' => ['sometimes','boolean'],
            'available_from' => ['nullable','date'], 'available_until' => ['nullable','date'],
            'max_attempts' => ['nullable','integer','min:1','max:20'],
            'allow_late_submission' => ['sometimes','boolean'],
            'category' => ['sometimes','in:formative,unit_test,short'],
            'grade_release' => ['sometimes','in:instant,manual'], 'aggregation' => ['sometimes','in:last,best'],
            'time_limit_minutes' => ['nullable','integer','min:1','max:600'],
            'passing_score' => ['sometimes','integer','min:0','max:100'],
            'max_score' => ['sometimes','integer','min:1','max:1000'],
            'shuffle_questions' => ['sometimes','boolean'], 'shuffle_choices' => ['sometimes','boolean'], 'allow_review' => ['sometimes','boolean'],
            'allow_navigation' => ['sometimes','boolean'], 'show_correct_answer' => ['sometimes','boolean'],
            'instant_feedback' => ['sometimes','boolean'], 'skip_correct_on_retry' => ['sometimes','boolean'],
        ]);
        if ($kind === 'quiz') {
            if (! \Illuminate\Support\Facades\Schema::hasColumn('quizzes', 'shuffle_choices')) unset($data['shuffle_choices']);
            $quiz = $this->quizInGroup($group, $assessmentId);
            $quiz->update(collect($data)->except('max_score')->all());
            return response()->json(['ok'=>true,'is_active'=>(bool)$quiz->is_active]);
        }
        abort_unless($kind === 'worksheet', 404);
        $sheet = $this->worksheetInGroup($group, $assessmentId);
        $update = collect($data)->only(['title','is_active','available_from','max_attempts','allow_late_submission','category','max_score'])->all();
        if (array_key_exists('available_until', $data)) $update['due_date'] = $data['available_until'];
        $sheet->update($update);
        return response()->json(['ok'=>true,'is_active'=>(bool)($sheet->is_active ?? true)]);
    }


    /** Groups the teacher can copy this quiz into: same grade + same subject. */
    private function copyTargetGroups(TeachingGroup $source): \Illuminate\Database\Eloquent\Collection
    {
        $source->loadMissing('assignment');
        return TeachingGroup::query()
            ->whereKeyNot($source->id)
            ->whereHas('assignment', fn ($q) => $q
                ->where('teacher_id', Auth::id())
                ->where('grade_level_id', $source->assignment->grade_level_id)
                ->where('subject_id', $source->assignment->subject_id))
            ->with('assignment:id,grade_level_id,subject_id')
            ->orderBy('name')->get();
    }

    public function copyTargets(int $groupId, int $assessmentId): JsonResponse
    {
        $group = $this->group($groupId);
        $quiz = $this->quizInGroup($group, $assessmentId);
        $targets = $this->copyTargetGroups($group)->map(fn (TeachingGroup $g): array => [
            'id' => $g->id, 'name' => $g->name,
            'already_has' => Quiz::query()->where('teaching_group_id', $g->id)->where('title', $quiz->title)->exists(),
        ])->values();
        return response()->json(['groups' => $targets]);
    }

    /**
     * Duplicate a quiz (settings + questions + options) into other groups of
     * the same grade+subject, as an unpublished draft in each target.
     * Body: {mode: all|selected, group_ids: []}
     */
    public function copyQuiz(Request $request, int $groupId, int $assessmentId): JsonResponse
    {
        $group = $this->group($groupId);
        $quiz = $this->quizInGroup($group, $assessmentId)->load('questions.options', 'unit');
        $data = $request->validate([
            'mode' => ['required', 'in:all,selected'],
            'group_ids' => ['nullable', 'array', 'max:100'],
            'group_ids.*' => ['integer', 'min:1'],
        ]);
        $eligible = $this->copyTargetGroups($group);
        $targets = $data['mode'] === 'all'
            ? $eligible
            : $eligible->whereIn('id', array_map('intval', $data['group_ids'] ?? []))->values();
        abort_if($targets->isEmpty(), 422, 'اختر مجموعة واحدة على الأقل للنسخ إليها.');

        $results = [];
        foreach ($targets as $target) {
            if (Quiz::query()->where('teaching_group_id', $target->id)->where('title', $quiz->title)->exists()) {
                $results[] = ['group_id' => $target->id, 'group_name' => $target->name, 'status' => 'already_exists', 'message' => 'يوجد اختبار بنفس العنوان في هذه المجموعة — تم التخطي.'];
                continue;
            }
            // Same assignment: same unit. Different assignment (same grade+
            // subject): the unit with the same title there, else skip.
            $unitId = $target->teaching_assignment_id === $group->teaching_assignment_id
                ? $quiz->curriculum_unit_id
                : \App\Domain\Academic\Models\CurriculumUnit::query()
                    ->where('teaching_assignment_id', $target->teaching_assignment_id)
                    ->where('title', $quiz->unit?->title)->value('id');
            if (! $unitId) {
                $results[] = ['group_id' => $target->id, 'group_name' => $target->name, 'status' => 'skipped', 'message' => 'لا توجد وحدة بنفس الاسم في هذه المجموعة — تم التخطي.'];
                continue;
            }
            $copy = \Illuminate\Support\Facades\DB::transaction(function () use ($quiz, $target, $unitId): Quiz {
                $copy = $quiz->replicate();
                $copy->curriculum_unit_id = $unitId;
                $copy->teaching_group_id = $target->id;
                $copy->lesson_id = null;
                $copy->is_active = false; // draft until the teacher publishes it there
                if (! \Illuminate\Support\Facades\Schema::hasColumn('quizzes', 'shuffle_choices')) unset($copy->shuffle_choices);
                $copy->save();
                foreach ($quiz->questions as $question) {
                    $newQuestion = $question->replicate();
                    $newQuestion->quiz_id = $copy->id;
                    $newQuestion->save();
                    foreach ($question->options as $option) {
                        $newOption = $option->replicate();
                        $newOption->question_id = $newQuestion->id;
                        $newOption->save();
                    }
                }
                return $copy;
            });
            $results[] = ['group_id' => $target->id, 'group_name' => $target->name, 'status' => 'copied', 'quiz_id' => $copy->id, 'message' => 'تم النسخ كمسودة غير منشورة.'];
        }
        return response()->json(['results' => $results]);
    }

    private function quizInGroup(TeachingGroup $group, int $quizId): Quiz
    {
        return $group->quizzes()->whereKey($quizId)->firstOrFail();
    }

    private function worksheetInGroup(TeachingGroup $group, int $sheetId): Worksheet
    {
        return $group->worksheets()->whereKey($sheetId)->firstOrFail();
    }

    /** @param array<int,int> $ids */
    private function navigation(array $ids, int $current): array
    {
        $pos = array_search($current, $ids, true);
        return [
            'position' => $pos === false ? null : $pos + 1,
            'total' => count($ids),
            'prev_id' => $pos !== false && $pos > 0 ? $ids[$pos - 1] : null,
            'next_id' => $pos !== false && $pos < count($ids) - 1 ? $ids[$pos + 1] : null,
        ];
    }

    private function quizHistory(QuizAttempt $attempt): array
    {
        return QuizAttempt::query()
            ->where('quiz_id', $attempt->quiz_id)->where('user_id', $attempt->user_id)
            ->whereNotNull('submitted_at')->orderBy('submitted_at')->get()
            ->map(fn (QuizAttempt $a, int $i): array => [
                'id' => $a->id, 'attempt_number' => $i + 1,
                'submitted_at' => $a->submitted_at?->toIso8601String(),
                'earned' => $a->earned_points, 'maximum' => $a->total_points,
                'status' => $a->status ?? 'graded',
            ])->values()->all();
    }

    private function notify($student, string $title, string $message): void
    {
        if (! $student) {
            return;
        }
        $student->notify(new GenericDatabaseNotification([
            'title' => 'تم التصحيح ورصد الدرجة 📝', 'message' => $message,
            'link' => route('student.assessments'),
        ]));
        foreach ($student->parentLinks ?? [] as $link) {
            if ($link->verified_at && $link->parent) {
                $link->parent->notify(new GenericDatabaseNotification([
                    'title' => 'تقييم دراسي جديد للطالب', 'message' => $message,
                    'link' => route('parent.dashboard', ['student_id' => $student->id]),
                ]));
            }
        }
    }
}

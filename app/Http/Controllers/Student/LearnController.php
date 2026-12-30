<?php

declare(strict_types=1);

namespace App\Http\Controllers\Student;

use App\Application\Certificate\Services\CertificateService;
use App\Application\Learning\Services\LearningOutcomeProgressService;
use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Learning\Models\LessonProgress;
use App\Domain\Learning\Models\Worksheet;
use App\Domain\Learning\Models\WorksheetSubmission;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Quiz\Models\QuizAttempt;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The study room: the syllabus of one teaching group, term by term, as the
 * student sees it — units, the lessons inside them, and the two unit exams.
 *
 * The syllabus hangs off the assignment rather than the slot, so the tree the
 * student reads here is the one the teacher wrote once in the curriculum
 * builder. Only this student's own progress, submissions and attempts are
 * folded into it.
 */
class LearnController extends Controller
{
    public function __construct(
        private readonly CertificateService $certificates,
        private readonly LearningOutcomeProgressService $outcomeProgress,
    ) {}

    public function show(Request $request, int $groupId): Response
    {
        /** @var User $user */
        $user = Auth::user();
        $group = TeachingGroup::with(['assignment.teacher:id,name', 'assignment.subject:id,name,icon'])
            ->findOrFail($groupId);

        $this->authorizeAccess($user, $group);

        $terms = $this->terms($group);
        $activeTermId = $this->activeTermId($request, $group, $terms);
        $progress = $this->certificates->progressSummary($user, $group);
        $units = $this->presentUnits($user, $group, $activeTermId);
        $initialLessonId = $this->initialLessonId($units, $request->integer('worksheet'), $request->integer('lesson'));

        return Inertia::render('Student/Learn', [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'teaching_assignment_id' => (int) $group->teaching_assignment_id,
                'subject' => $group->assignment?->subject?->only(['id', 'name', 'icon']),
                'teacher' => $group->assignment?->teacher?->only(['id', 'name']),
            ],
            'terms' => $terms->all(),
            'activeTermId' => $activeTermId,
            'units' => $units,
            'initialLessonId' => $initialLessonId,
            'showProgressModal' => $request->boolean('progress') || $request->has('progress'),
            'progress' => [
                'percent' => $progress['percent'],
                'certificate_ready' => $progress['certificate_ready'],
            ],
            'directUploads' => [
                'enabled' => app(\App\Services\CurriculumBlobUpload::class)->enabled(),
                'handle_url' => (string) config('services.vercel_blob.handle_url', '/api/blob-upload'),
                'max_bytes' => \App\Services\CurriculumBlobUpload::MAX_ASSESSMENT_BYTES,
            ],
        ]);
    }

    /**
     * Resolve an assignment deep-link only inside the already authorized,
     * published tree. A forged worksheet id therefore falls back to the
     * normal Continue Learning target rather than exposing another lesson.
     *
     * @param  array<int, array<string, mixed>>  $units
     */
    private function initialLessonId(array $units, ?int $worksheetId, ?int $lessonId = null): ?int
    {
        foreach ($units as $unit) {
            foreach ($unit['lessons'] ?? [] as $lesson) {
                if ($lessonId !== null && $lessonId >= 1 && (int) $lesson['id'] === $lessonId) {
                    return (int) $lesson['id'];
                }
                if ($worksheetId !== null && $worksheetId >= 1 && ($lesson['homework']['id'] ?? null) === $worksheetId) {
                    return (int) $lesson['id'];
                }
            }
        }

        return null;
    }

    /**
     * AJAX endpoint: update how far the student has watched.
     * Completion is decided server-side from the lesson's own duration —
     * the client never sends a "done" flag.
     */
    public function updateProgress(Request $request, int $groupId, int $materialId): JsonResponse
    {
        $validated = $request->validate([
            'watched_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $group = TeachingGroup::findOrFail($groupId);

        if (! $this->hasAccess($user, $group)) {
            return response()->json(['error' => 'اشتراكك في هذه المجموعة غير فعّال.'], 403);
        }

        $material = $group->materials()->findOrFail($materialId);

        $existing = LessonProgress::where('student_id', $user->id)
            ->where('lesson_id', $material->id)
            ->first();

        $isCompleted = $material->duration_seconds > 0
            && $validated['watched_seconds'] >= (int) floor($material->duration_seconds * self::COMPLETION_RATIO);

        $wasCompleted = (bool) ($existing->is_completed ?? false);
        $nowCompleted = $isCompleted || $wasCompleted;
        $watchedSeconds = max($validated['watched_seconds'], $existing->watched_seconds ?? 0);

        LessonProgress::updateOrCreate(
            ['student_id' => $user->id, 'lesson_id' => $material->id],
            [
                // Never walk progress backwards if a stale ping arrives late.
                'watched_seconds' => $watchedSeconds,
                'is_completed' => $nowCompleted,
            ],
        );

        // Delta response: this endpoint is pinged while watching, so it must
        // not rebuild/return the whole unit tree every time. The tree only
        // changes when completion flips (unlocking the next lesson/unit), so
        // `units` is included only then and is null otherwise. Frontend:
        // update progress_percent/certificate_ready/lesson_completed always;
        // replace the units tree only when `units` is non-null.
        $completionFlipped = $nowCompleted && ! $wasCompleted;
        $progress = $this->certificates->progressSummary($user, $group);

        return response()->json([
            'progress_percent' => $progress['percent'],
            'certificate_ready' => $progress['certificate_ready'],
            'lesson_id' => $material->id,
            'lesson_completed' => $nowCompleted,
            'completion_flipped' => $completionFlipped,
            'watched_seconds' => $watchedSeconds,
            'units' => $completionFlipped
                ? $this->presentUnits($user, $group, $material->unit?->academic_term_id)
                : null,
        ]);
    }

    /** Handles both "التقييم" and the answers to a unit's paper exam. */
    public function submitHomework(Request $request, int $groupId, int $worksheetId): RedirectResponse
    {
        $validated = $request->validate([
            'submitted_file' => ['nullable', 'required_without:blob_url', 'file', 'mimes:pdf,docx,png,jpg,jpeg', 'max:10240'],
            'blob_url' => ['nullable', 'required_without:submitted_file', 'string', 'max:2048'],
            'blob_pathname' => ['nullable', 'required_with:blob_url', 'string', 'max:950'],
        ], [
            'submitted_file.max' => 'حجم الملف يجب ألا يتجاوز 10 ميجابايت.',
            'submitted_file.mimes' => 'صيغة الملف غير مسموحة. الصيغ المسموحة: PDF أو Word أو صورة.',
        ]);

        /** @var User $user */
        $user = Auth::user();
        $group = TeachingGroup::findOrFail($groupId);

        $this->authorizeAccess($user, $group);

        $worksheet = $group->worksheets()->findOrFail($worksheetId);

        $lessonMaterial = $worksheet->lesson_id ? GroupMaterial::find($worksheet->lesson_id) : null;
        abort_if($lessonMaterial && ! $lessonMaterial->isVisibleToStudents(), 403, 'هذا الدرس لم يُنشر للطلاب بعد.');
        abort_if(! $worksheet->requires_submission, 403, 'هذا الشيت لا يتطلب تسليماً.');

        $isLate = $worksheet->due_date !== null && now()->startOfDay()->isAfter($worksheet->due_date);

        if ($isLate && ! ($worksheet->allow_late_submission ?? true)) {
            abort(403, 'عفواً، انتهى موعد التسليم المحدد ولا يُسمح بالتسليم المتأخر لهذا التقييم.');
        }

        $existing = WorksheetSubmission::where('worksheet_id', $worksheet->id)
            ->where('student_id', $user->id)
            ->first();

        $maxAttempts = (int) ($worksheet->max_attempts > 0 ? $worksheet->max_attempts : 1);
        if ($existing && $existing->isGraded() && $maxAttempts <= 1) {
            abort(403, 'تم تصحيح إجابتك بالفعل ولا يمكن إعادة التسليم وفقاً لإعدادات المعلم.');
        }

        if (! empty($validated['blob_url'])) {
            try {
                $path = app(\App\Services\CurriculumBlobUpload::class)->validateCompletedAssessment(
                    (string) $validated['blob_url'],
                    (string) ($validated['blob_pathname'] ?? ''),
                    (int) $user->id,
                    \App\Services\CurriculumBlobUpload::KIND_STUDENT_SUBMISSION,
                    (int) $worksheet->id,
                );
            } catch (\Throwable) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'submitted_file' => 'تعذر التحقق من الملف المرفوع. حاول مرة أخرى.',
                ]);
            }
        } else {
            $path = app(\App\Services\PrivateBlobStorage::class)->storePrivate($request->file('submitted_file'), 'submissions');
        }

        WorksheetSubmission::updateOrCreate(
            ['worksheet_id' => $worksheet->id, 'student_id' => $user->id],
            [
                'submitted_file_path' => $path,
                'submitted_at' => now(),
                'is_late' => $isLate,
                // Resubmitting clears the previous grade.
                'score' => null,
                'teacher_feedback' => null,
                'graded_at' => null,
            ],
        );

        $typeLabel = $worksheet->type === Worksheet::TYPE_PAPER_EXAM ? 'إجابة الاختبار' : 'التقييم';
        $message = $isLate
            ? "تم تسليم {$typeLabel} بنجاح (ملاحظة: تم التسليم متأخراً بعد انتهاء الموعد المحدد)."
            : "تم تسليم {$typeLabel} بنجاح.";

        return back()->with('success', $message);
    }

    // ─── Access ───────────────────────────────────────────────────

    /**
     * The syllabus belongs to the assignment, so any live subscription under it
     * opens the room — including a private student's, who has no group.
     * The group's own teacher and admins can always preview it.
     */
    private function hasAccess(User $user, TeachingGroup $group): bool
    {
        $group->loadMissing('assignment.gradeLevel');

        if ($user->isStudent() && filled($user->grade_level) && $group->assignment?->gradeLevel?->key !== $user->grade_level) {
            return false;
        }

        return $user->isAdmin()
            || $user->id === $group->assignment?->teacher_id
            || $user->hasActiveSubscriptionToAssignment((int) $group->teaching_assignment_id);
    }

    private function authorizeAccess(User $user, TeachingGroup $group): void
    {
        abort_unless($this->hasAccess($user, $group), 403, 'يجب أن يكون لديك اشتراك فعّال في هذه المجموعة.');
    }

    // ─── Terms ────────────────────────────────────────────────────

    /**
     * Only the semesters this assignment actually has a syllabus for — a tab
     * that leads to an empty page is worse than no tab.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function terms(TeachingGroup $group): Collection
    {
        $counts = CurriculumUnit::where('teaching_assignment_id', $group->teaching_assignment_id)
            ->where(function ($q) {
                $q->where('is_published', true)->orWhereNull('is_published');
            })
            ->groupBy('academic_term_id')
            ->selectRaw('academic_term_id, count(*) as total')
            ->pluck('total', 'academic_term_id');

        return AcademicTerm::orderBy('starts_on')
            ->get()
            ->map(fn (AcademicTerm $term) => [
                'id' => $term->id,
                'name' => $term->name,
                'year_label' => $term->year_label,
                'term_number' => $term->term_number,
                'full_name' => $term->fullName(),
                'is_current' => (bool) $term->isCurrent(),
                'units_count' => (int) ($counts[$term->id] ?? 0),
            ]);
    }

    /** @param  Collection<int, array<string, mixed>>  $terms */
    private function activeTermId(Request $request, TeachingGroup $group, Collection $terms): ?int
    {
        $available = $terms->pluck('id');
        $requested = $request->integer('term');

        // 1. If explicit term requested and exists, respect user choice
        if ($requested && $available->contains($requested)) {
            return $requested;
        }

        // 2. Candidate from group if it has content
        if ($group->academic_term_id) {
            $groupTerm = $terms->firstWhere('id', (int) $group->academic_term_id);
            if ($groupTerm && ($groupTerm['units_count'] ?? 0) > 0) {
                return (int) $group->academic_term_id;
            }
        }

        // 3. Current term if it has content
        $current = AcademicTerm::currentOrNext()?->id;
        if ($current) {
            $currentTerm = $terms->firstWhere('id', (int) $current);
            if ($currentTerm && ($currentTerm['units_count'] ?? 0) > 0) {
                return (int) $current;
            }
        }

        // 4. Any term that actually has units!
        $termWithUnits = $terms->first(fn ($t) => ($t['units_count'] ?? 0) > 0);
        if ($termWithUnits) {
            return (int) $termWithUnits['id'];
        }

        // 5. Fallback to current term or first term in calendar
        return (int) ($current ?? $terms->first()['id'] ?? null);
    }

    // ─── Presentation ─────────────────────────────────────────────

    /**
     * The unit tree of one term with this student's history folded in. Shared
     * by the page and by the progress ping, which redraws it after a lesson is
     * finished.
     *
     * @return array<int, array<string, mixed>>
     */
    private function presentUnits(User $user, TeachingGroup $group, ?int $termId): array
    {
        // No academic calendar, or nothing published yet — nothing to walk.
        if ($termId === null) {
            return [];
        }

        $units = CurriculumUnit::where('teaching_assignment_id', $group->teaching_assignment_id)
            ->where('academic_term_id', $termId)
            ->where(function ($q) {
                $q->where('is_published', true)->orWhereNull('is_published');
            })
            ->with([
                'lessons' => fn ($query) => $query->visibleToStudents(),
                'lessons.homework',
                'lessons.activeLessonVideo',
                'lessons.quiz' => fn ($query) => $query->where('is_active', true)->withCount('questions'),
                // A draft exam — no questions, switched off — does not exist
                // for the student until the teacher activates it.
                'electronicExam' => fn ($query) => $query->where('is_active', true)->withCount('questions'),
                'paperExam',
                'learningOutcomes' => fn ($query) => $query
                    ->where('is_published', true)
                    ->with(['lesson:id,title', 'quiz:id,title']),
            ])
            ->orderBy('order')
            ->get();

        $lessons = $units->flatMap(fn (CurriculumUnit $unit) => $unit->lessons);
        $progress = $this->progressMap($user, $lessons);
        $submissions = $this->submissionMap($user, $units, $lessons);
        $attempts = $this->attemptMap($user, $units);
        $outcomeStatuses = $this->outcomeProgress->statuses($user, $units->flatMap(
            fn (CurriculumUnit $unit) => $unit->learningOutcomes,
        ));

        $previousCleared = true; // the first unit is never gated
        $tree = [];

        foreach ($units as $unit) {
            $isLocked = ! $previousCleared;
            $unitLessons = $this->presentLessons($unit, $progress, $submissions, $attempts, $isLocked);
            $done = count(array_filter($unitLessons, fn (array $lesson) => $lesson['is_completed']));

            $tree[] = [
                'id' => $unit->id,
                'order' => $unit->order,
                'title' => $unit->title,
                'description' => $unit->description,
                'learning_outcomes' => $unit->learningOutcomes->map(fn ($outcome): array => [
                    'id' => $outcome->id,
                    'title' => $outcome->title,
                    'description' => $outcome->description,
                    'target_type' => $outcome->group_material_id !== null ? 'lesson' : ($outcome->quiz_id !== null ? 'quiz' : 'unit'),
                    'target_title' => $outcome->lesson?->title ?? $outcome->quiz?->title,
                    'status' => $outcomeStatuses->get($outcome->id, ['key' => 'not_started', 'percent' => 0]),
                ])->values()->all(),
                'is_locked' => $isLocked,
                'is_completed' => $unitLessons !== [] && $done === count($unitLessons),
                'lessons_count' => count($unitLessons),
                'completed_lessons_count' => $done,
                'lessons' => $unitLessons,
                'electronic_exam' => $this->presentExam($unit->electronicExam, $attempts),
                'paper_exam' => $this->presentSheet($unit->paperExam, $submissions),
            ];

            // A unit with no lessons in it yet clears itself, so an empty
            // chapter never wedges the rest of the term shut.
            $previousCleared = $done === count($unitLessons);
        }

        return $tree;
    }

    /**
     * Lessons unlock in order: one is locked while its predecessor is
     * unfinished, and every lesson of a locked unit is locked with it. A free
     * preview is always open — it is the sample the platform sells with.
     *
     * @param  Collection<int, LessonProgress>  $progress
     * @param  Collection<int, WorksheetSubmission>  $submissions
     * @param  Collection<int, Collection<int, QuizAttempt>>  $attempts
     * @return array<int, array<string, mixed>>
     */
    private function presentLessons(
        CurriculumUnit $unit,
        Collection $progress,
        Collection $submissions,
        Collection $attempts,
        bool $unitLocked,
    ): array {
        $previousDone = true;
        $lessons = [];

        foreach ($unit->lessons as $lesson) {
            $seen = $progress->get($lesson->id);
            $isCompleted = (bool) ($seen->is_completed ?? false);

            $lessons[] = [
                'id' => $lesson->id,
                'order' => $lesson->order,
                'title' => $lesson->title,
                'description' => $lesson->description,
                'duration_seconds' => $lesson->duration_seconds,
                'is_free_preview' => $lesson->is_free_preview,
                // The URL itself is never shipped — the player asks for a
                // signed one — so the page only needs to know there is a video.
                'has_video' => $lesson->activeLessonVideo?->isReady() || filled($lesson->video_url) || filled($lesson->video_path),
                'video_status' => $lesson->activeLessonVideo?->status
                    ?? $lesson->latestLessonVideo?->status,
                'booklet_path' => filled($lesson->attachment_path)
                    ? route('learning.material.download', $lesson->id)
                    : null,
                'is_completed' => $isCompleted,
                'watched_seconds' => (int) ($seen->watched_seconds ?? 0),
                'is_locked' => ! $lesson->is_free_preview && ($unitLocked || ! $previousDone),
                'homework' => $this->presentSheet($lesson->homework, $submissions),
                'quiz' => $this->presentExam($lesson->quiz, $attempts),
            ];

            $previousDone = $isCompleted;
        }

        return $lessons;
    }

    /**
     * A homework sheet or a paper exam, with this student's own submission.
     *
     * @param  Collection<int, WorksheetSubmission>  $submissions
     * @return array<string, mixed>|null
     */
    private function presentSheet(?Worksheet $sheet, Collection $submissions): ?array
    {
        if (! $sheet) {
            return null;
        }

        $submission = $submissions->get($sheet->id);
        $isOverdue = $sheet->due_date !== null && $sheet->due_date->isBefore(today());
        $isLate = $submission?->isLate() ?? false;
        $allowLate = (bool) ($sheet->allow_late_submission ?? true);
        $maxAttempts = (int) ($sheet->max_attempts > 0 ? $sheet->max_attempts : 1);
        $canSubmit = (! $isOverdue || $allowLate) && ($submission === null || ! $submission->isGraded() || $maxAttempts > 1);

        return [
            'id' => $sheet->id,
            'title' => $sheet->title,
            'file_path' => filled($sheet->file_path)
                ? route('learning.worksheet.download', $sheet->id)
                : null,
            'due_date' => $sheet->due_date?->format('Y-m-d'),
            'max_score' => $sheet->max_score,
            'requires_submission' => $sheet->requires_submission,
            'allow_late_submission' => $allowLate,
            'max_attempts' => $maxAttempts,
            'can_submit' => $canSubmit,
            'is_overdue' => $isOverdue,
            'submission' => $submission === null ? null : [
                'id' => $submission->id,
                'file_path' => filled($submission->submitted_file_path)
                    ? route('learning.submission.download', $submission->id)
                    : null,
                'submitted_at' => $submission->submitted_at?->toIso8601String(),
                'score' => $submission->score,
                'teacher_feedback' => $submission->teacher_feedback,
                'graded_at' => $submission->graded_at?->toIso8601String(),
                'is_graded' => $submission->isGraded(),
                'is_late' => $isLate,
            ],
        ];
    }

    /**
     * "اختبار الوحدة — النموذج الإلكتروني", with its window and the best mark
     * the student has managed so far.
     *
     * @param  Collection<int, Collection<int, QuizAttempt>>  $attempts
     * @return array<string, mixed>|null
     */
    private function presentExam(?Quiz $quiz, Collection $attempts): ?array
    {
        if (! $quiz) {
            return null;
        }

        $mine = $attempts->get($quiz->id) ?? new Collection;
        $best = $mine->whereNotNull('submitted_at')->sortByDesc('score')->first();
        $used = $mine->count();
        $questions = (int) ($quiz->questions_count ?? 0);
        $maxAttempts = (int) ($quiz->max_attempts > 0 ? $quiz->max_attempts : Quiz::MAX_QUIZ_ATTEMPTS);

        return [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'questions_count' => $questions,
            'time_limit_minutes' => $quiz->time_limit_minutes,
            'passing_score' => $quiz->passing_score,
            'is_open' => $quiz->isOpen(),
            'is_late_window' => $quiz->isLateWindow(),
            'allow_late_submission' => (bool) ($quiz->allow_late_submission ?? false),
            'max_attempts' => $maxAttempts,
            'opens_at' => $quiz->available_from?->toIso8601String(),
            'closes_at' => $quiz->available_until?->toIso8601String(),
            'window_label' => $quiz->windowLabel(),
            'attempts_count' => $used,
            'attempts_left' => max(0, $maxAttempts - $used),
            'best_attempt' => $best === null ? null : [
                'id' => $best->id,
                'score' => $best->score,
                'passed' => $best->passed,
                'teacher_feedback' => $best->teacher_feedback,
                'submitted_at' => $best->submitted_at?->toIso8601String(),
            ],
            // An exam with no questions in it cannot be sat, however open it is.
            'can_start' => $quiz->isOpen() && $questions > 0 && $used < $maxAttempts,
        ];
    }

    // ─── Lookups ──────────────────────────────────────────────────

    /**
     * @param  Collection<int, GroupMaterial>  $lessons
     * @return Collection<int, LessonProgress>
     */
    private function progressMap(User $user, Collection $lessons): Collection
    {
        return LessonProgress::where('student_id', $user->id)
            ->whereIn('lesson_id', $lessons->pluck('id')->all())
            ->get()
            ->keyBy('lesson_id');
    }

    /**
     * @param  Collection<int, CurriculumUnit>  $units
     * @param  Collection<int, GroupMaterial>  $lessons
     * @return Collection<int, WorksheetSubmission>
     */
    private function submissionMap(User $user, Collection $units, Collection $lessons): Collection
    {
        $sheetIds = $lessons->map(fn (GroupMaterial $lesson) => $lesson->homework?->id)
            ->merge($units->map(fn (CurriculumUnit $unit) => $unit->paperExam?->id))
            ->filter()
            ->all();

        return WorksheetSubmission::where('student_id', $user->id)
            ->whereIn('worksheet_id', $sheetIds)
            ->get()
            ->keyBy('worksheet_id');
    }

    /**
     * @param  Collection<int, CurriculumUnit>  $units
     * @return Collection<int, Collection<int, QuizAttempt>>
     */
    private function attemptMap(User $user, Collection $units): Collection
    {
        $quizIds = $units->map(fn (CurriculumUnit $unit) => $unit->electronicExam?->id)
            ->merge($units->flatMap(fn (CurriculumUnit $unit) => $unit->lessons->map(fn ($l) => $l->quiz?->id)))
            ->filter()
            ->all();

        return QuizAttempt::where('user_id', $user->id)
            ->whereIn('quiz_id', $quizIds)
            ->get()
            ->groupBy('quiz_id');
    }
}

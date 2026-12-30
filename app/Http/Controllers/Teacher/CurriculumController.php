<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Academic\Models\LearningOutcome;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Learning\Models\Worksheet;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\ReorderCurriculumUnitRequest;
use App\Http\Requests\Teacher\StoreCurriculumLessonRequest;
use App\Http\Requests\Teacher\StoreCurriculumSkeletonRequest;
use App\Http\Requests\Teacher\StoreCurriculumUnitRequest;
use App\Http\Requests\Teacher\UpdateCurriculumLessonRequest;
use App\Http\Requests\Teacher\UpdateCurriculumUnitRequest;
use App\Http\Requests\Teacher\UploadBookletRequest;
use App\Http\Requests\Teacher\UploadHomeworkRequest;
use App\Http\Requests\Teacher\UploadLessonVideoRequest;
use App\Http\Requests\Teacher\UploadPaperExamRequest;
use App\Services\CurriculumBlobUpload;
use App\Services\LessonVideoService;
use App\Support\ArabicOrdinal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The screen where a teacher lays out a whole term: units, the lessons inside
 * them, the explanation video and booklet on each lesson, the homework, and the
 * unit's paper exam.
 *
 * The syllabus hangs off the teaching assignment — teacher × subject × grade —
 * not off a group. A group is a timetable slot and the syllabus is the same
 * whichever slot a student sits in, so the teacher writes it once and both the
 * groups and the private students read from it.
 */
class CurriculumController extends Controller
{
    /** Legacy paths are still removable; new curriculum files are private. */
    private const PUBLIC_PREFIX = '/storage/';

    private const PRIVATE_PREFIX = 'private://';

    public function __construct(
        private readonly CurriculumBlobUpload $blobUploads,
        private readonly LessonVideoService $lessonVideos,
    ) {}

    public function curriculumPayloadForAssignment(TeachingAssignment $assignment, ?int $requestedTermId = null): array
    {
        $terms = AcademicTerm::orderBy('starts_on')->get();

        $unitCounts = CurriculumUnit::where('teaching_assignment_id', $assignment->id)
            ->groupBy('academic_term_id')
            ->selectRaw('academic_term_id, count(*) as total')
            ->pluck('total', 'academic_term_id');

        $activeTermId = $terms->firstWhere('id', $requestedTermId)?->id
            ?? AcademicTerm::currentOrNext()?->id
            ?? $terms->first()?->id;

        $units = $this->unitsFor($assignment, $activeTermId)
            ->map(fn (CurriculumUnit $unit) => $this->presentUnit($unit));

        return [
            'terms' => $terms->map(fn (AcademicTerm $term) => [
                'id' => $term->id,
                'name' => $term->name,
                'year_label' => $term->year_label,
                'term_number' => $term->term_number,
                'full_name' => $term->fullName(),
                'is_current' => (bool) $term->isCurrent(),
                'units_count' => (int) ($unitCounts[$term->id] ?? 0),
            ])->all(),
            'activeTermId' => $activeTermId,
            'units' => $units->all(),
            'stats' => $this->stats($units),
            'directUploads' => [
                'enabled' => $this->blobUploads->enabled(),
                'serverless' => (bool) config('services.vercel_blob.serverless', false),
                'authorize_url' => route('teacher.curriculum-uploads.authorize'),
                'handle_url' => (string) config('services.vercel_blob.handle_url', '/api/blob-upload'),
                'max_bytes' => CurriculumBlobUpload::MAX_BYTES,
                'video_max_bytes' => CurriculumBlobUpload::MAX_VIDEO_BYTES,
            ],
            'videoStreaming' => [
                'enabled' => $this->lessonVideos->enabled(),
                'provider' => $this->lessonVideos->providerName(),
                'max_bytes' => (int) config('services.video_streaming.max_bytes', CurriculumBlobUpload::MAX_VIDEO_BYTES),
                'max_duration_seconds' => (int) config('services.cloudflare_stream.max_duration_seconds', 14400),
                'authorize_url' => route('teacher.lesson-videos.authorize'),
            ],
        ];
    }

    public function landing(Request $request): RedirectResponse
    {
        $teacherId = (int) Auth::id();
        $assignmentId = $request->integer('assignment');

        if ($assignmentId > 0) {
            $assignment = TeachingAssignment::where('id', $assignmentId)
                ->where('teacher_id', $teacherId)
                ->first();
            if ($assignment) {
                return redirect()->route('teacher.curriculum', [
                    'assignment' => $assignment->id,
                    'term' => $request->integer('term') ?: null,
                ]);
            }
        }

        $firstAssignment = TeachingAssignment::where('teacher_id', $teacherId)
            ->where('is_active', true)
            ->latest('id')
            ->first();

        if ($firstAssignment) {
            return redirect()->route('teacher.curriculum', [
                'assignment' => $firstAssignment->id,
                'term' => $request->integer('term') ?: null,
            ]);
        }

        return redirect()->route('teacher.dashboard')->with('info', 'يرجى التواصل مع الإدارة لإسناد مادة دراسية لك أولاً لتتمكن من إنشاء الخطة الأكاديمية.');
    }

    public function index(Request $request, int $assignmentId): Response
    {
        $assignment = $this->ownedAssignment($assignmentId);
        $assignment->load(['subject:id,name', 'gradeLevel:id,key,name,stage,track', 'teacher:id,name']);

        $stageLabels = [
            'primary'     => 'ابتدائي',
            'preparatory' => 'إعدادي',
            'secondary'   => 'ثانوي',
        ];

        $extractBaseGrade = static function (?\App\Domain\Academic\Models\GradeLevel $gl): array {
            if (! $gl) {
                return ['key' => '', 'name' => ''];
            }
            $key  = (string) $gl->key;
            $name = (string) $gl->name;

            if (preg_match('/^grade_(11|12)(?:_.+)?$/', $key, $m)) {
                return [
                    'key'  => 'grade_' . $m[1],
                    'name' => $m[1] === '11' ? 'الصف الحادي عشر' : 'الصف الثاني عشر',
                ];
            }

            if ($gl->track) {
                $baseKey  = (string) preg_replace('/_(science|arts|technology|literary)$/', '', $key);
                $baseName = trim(explode('—', $name)[0]);

                return [
                    'key'  => $baseKey ?: $key,
                    'name' => $baseName ?: $name,
                ];
            }

            return ['key' => $key, 'name' => $name];
        };

        $trackLabels = [
            'science'    => 'المسار العلمي',
            'arts'       => 'المسار الأدبي',
            'technology' => 'المسار التكنولوجي',
        ];

        $teacherId = (int) Auth::id();
        $rawAssignments = TeachingAssignment::with(['subject:id,name', 'gradeLevel:id,key,name,stage,track'])
            ->where('teacher_id', $teacherId)
            ->where('is_active', true)
            ->get();

        // Sibling secondary tracks (grade 11/12 science/arts/technology) must
        // appear in the selector whenever a teacher is assigned to one track,
        // excluding Arts for science-only subjects. The assignment rows are
        // created lazily here because assignment creation lives in the admin
        // user flow; to keep this GET cheap and effectively read-only in the
        // steady state we (a) skip the grade lookup entirely when the teacher
        // has no grade 11/12 secondary assignment, (b) check existence
        // (including inactive rows) in one query, and (c) only write for
        // genuinely missing tracks, appending them in memory instead of
        // re-querying all assignments.
        $scienceOnlySubjects = ['الفيزياء', 'الكيمياء', 'الأحياء'];
        $trackedAssignments = $rawAssignments->filter(function (TeachingAssignment $a) use ($extractBaseGrade): bool {
            $gl = $a->gradeLevel;

            return $gl
                && $gl->stage === 'secondary'
                && in_array($extractBaseGrade($gl)['key'], ['grade_11', 'grade_12'], true);
        });

        if ($trackedAssignments->isNotEmpty()) {
            $secondaryTrackedGrades = \App\Domain\Academic\Models\GradeLevel::query()
                ->where('stage', 'secondary')
                ->whereIn('track', ['science', 'arts', 'technology'])
                ->where('is_active', true)
                ->get();

            // Candidate (subject, sibling grade) pairs implied by current assignments.
            $candidates = [];
            foreach ($trackedAssignments as $existingAssignment) {
                $base = $extractBaseGrade($existingAssignment->gradeLevel);
                $subjectName = trim((string) ($existingAssignment->subject?->name ?? ''));
                $isScienceOnly = in_array($subjectName, $scienceOnlySubjects, true);

                foreach ($secondaryTrackedGrades as $siblingGrade) {
                    if (! str_starts_with((string) $siblingGrade->key, $base['key'] . '_')) {
                        continue;
                    }
                    if ($isScienceOnly && $siblingGrade->track === 'arts') {
                        continue;
                    }
                    $candidates[(int) $existingAssignment->subject_id . ':' . (int) $siblingGrade->id] = [
                        'source' => $existingAssignment,
                        'grade' => $siblingGrade,
                    ];
                }
            }

            $missing = array_filter($candidates, function (array $candidate) use ($rawAssignments): bool {
                return ! $rawAssignments->contains(
                    fn (TeachingAssignment $a) => (int) $a->subject_id === (int) $candidate['source']->subject_id
                        && (int) $a->grade_level_id === (int) $candidate['grade']->id
                );
            });

            if ($missing !== []) {
                // One existence check covering inactive rows too, so a
                // deactivated sibling is reactivated instead of duplicated.
                $existingRows = TeachingAssignment::query()
                    ->where('teacher_id', $teacherId)
                    ->whereIn('subject_id', collect($missing)->map(fn ($c) => (int) $c['source']->subject_id)->unique())
                    ->whereIn('grade_level_id', collect($missing)->map(fn ($c) => (int) $c['grade']->id)->unique())
                    ->get()
                    ->keyBy(fn (TeachingAssignment $a): string => (int) $a->subject_id . ':' . (int) $a->grade_level_id);

                foreach ($missing as $key => $candidate) {
                    $source = $candidate['source'];
                    $siblingGrade = $candidate['grade'];
                    $ta = $existingRows->get($key) ?? TeachingAssignment::create([
                        'teacher_id' => $teacherId,
                        'subject_id' => $source->subject_id,
                        'grade_level_id' => $siblingGrade->id,
                        'private_monthly_price' => $source->private_monthly_price ?? 0,
                        'accepts_private' => (bool) $source->accepts_private,
                        'currency' => $source->currency ?? 'QAR',
                        'is_active' => true,
                    ]);
                    if (! $ta->is_active) {
                        $ta->update(['is_active' => true]);
                    }
                    $ta->setRelation('subject', $source->subject);
                    $ta->setRelation('gradeLevel', $siblingGrade);
                    $rawAssignments->push($ta);
                }
            }
        }

        $allAssignments = $rawAssignments
            ->reject(function (TeachingAssignment $a) use ($scienceOnlySubjects): bool {
                $subjectName = trim((string) ($a->subject?->name ?? ''));
                return in_array($subjectName, $scienceOnlySubjects, true)
                    && $a->gradeLevel?->track === 'arts';
            })
            ->map(function (TeachingAssignment $a) use ($stageLabels, $trackLabels, $extractBaseGrade) {
                $stageKey  = $a->gradeLevel?->stage ?? '';
                $baseGrade = $extractBaseGrade($a->gradeLevel);
                $trackKey  = $a->gradeLevel?->track;

                return [
                    'id'              => $a->id,
                    'subject_id'      => $a->subject_id,
                    'subject_name'    => $a->subject?->name,
                    'stage_key'       => $stageKey,
                    'stage_name'      => $stageLabels[$stageKey] ?? $stageKey,
                    'grade_id'        => $a->grade_level_id,
                    'grade_key'       => $a->gradeLevel?->key,
                    'grade_name'      => $a->gradeLevel?->name,
                    'base_grade_key'  => $baseGrade['key'],
                    'base_grade_name' => $baseGrade['name'],
                    'track_key'       => $trackKey,
                    'track_name'      => ($trackKey && isset($trackLabels[$trackKey]))
                        ? $trackLabels[$trackKey]
                        : $a->gradeLevel?->trackLabel(),
                    'label'           => ($a->subject?->name ?? 'مادة') . ' — ' . ($a->gradeLevel?->name ?? 'الصف'),
                ];
            })
            ->values()
            ->all();

        $terms = AcademicTerm::orderBy('starts_on')->get();

        // Drives the "this term has content" hint on the tabs, so a teacher who
        // built term two does not open term one and think their work is gone.
        $unitCounts = CurriculumUnit::where('teaching_assignment_id', $assignment->id)
            ->groupBy('academic_term_id')
            ->selectRaw('academic_term_id, count(*) as total')
            ->pluck('total', 'academic_term_id');

        $activeTermId = $terms->firstWhere('id', $request->integer('term'))?->id
            ?? AcademicTerm::currentOrNext()?->id
            ?? $terms->first()?->id;

        $units = $this->unitsFor($assignment, $activeTermId)
            ->map(fn (CurriculumUnit $unit) => $this->presentUnit($unit));

        $currentBaseGrade = $extractBaseGrade($assignment->gradeLevel);

        return Inertia::render('Teacher/Curriculum', [
            'assignment' => [
                'id'      => $assignment->id,
                'subject' => $assignment->subject?->only(['id', 'name']),
                'grade'   => $assignment->gradeLevel ? [
                    'id'              => $assignment->gradeLevel->id,
                    'key'             => $assignment->gradeLevel->key,
                    'name'            => $assignment->gradeLevel->name,
                    'stage'           => $assignment->gradeLevel->stage,
                    'track'           => $assignment->gradeLevel->track,
                    'track_label'     => $assignment->gradeLevel->trackLabel(),
                    'base_grade_key'  => $currentBaseGrade['key'],
                    'base_grade_name' => $currentBaseGrade['name'],
                ] : null,
                'teacher' => $assignment->teacher?->only(['id', 'name']),
            ],
            'isSelected' => $request->boolean('selected'),
            'allAssignments' => $allAssignments,
            'terms' => $terms->map(fn (AcademicTerm $term) => [
                'id' => $term->id,
                'name' => $term->name,
                'year_label' => $term->year_label,
                'term_number' => $term->term_number,
                'full_name' => $term->fullName(),
                'is_current' => (bool) $term->isCurrent(),
                'units_count' => (int) ($unitCounts[$term->id] ?? 0),
            ])->all(),
            'activeTermId' => $activeTermId,
            'units' => $units->all(),
            'stats' => $this->stats($units),
            'directUploads' => [
                'enabled' => $this->blobUploads->enabled(),
                'serverless' => (bool) config('services.vercel_blob.serverless', false),
                'authorize_url' => route('teacher.curriculum-uploads.authorize'),
                'handle_url' => (string) config('services.vercel_blob.handle_url', '/api/blob-upload'),
                'max_bytes' => CurriculumBlobUpload::MAX_BYTES,
                'video_max_bytes' => CurriculumBlobUpload::MAX_VIDEO_BYTES,
            ],
            'videoStreaming' => [
                'enabled' => $this->lessonVideos->enabled(),
                'provider' => $this->lessonVideos->providerName(),
                'max_bytes' => (int) config('services.video_streaming.max_bytes', CurriculumBlobUpload::MAX_VIDEO_BYTES),
                'max_duration_seconds' => (int) config('services.cloudflare_stream.max_duration_seconds', 14400),
                'authorize_url' => route('teacher.lesson-videos.authorize'),
            ],
        ]);
    }

    public function authorizeVideoUpload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lesson_id' => ['required', 'integer', 'min:1'],
            'file_size' => ['required', 'integer', 'min:1', 'max:'.(int) config('services.video_streaming.max_bytes', CurriculumBlobUpload::MAX_VIDEO_BYTES)],
            'file_name' => ['required', 'string', 'max:255'],
            'mime_type' => ['required', 'string', 'in:video/mp4,video/webm,video/quicktime,video/x-m4v'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);

        $lesson = $this->ownedLesson((int) $data['lesson_id']);
        abort_if($lesson->liveSession, 403, 'تسجيلات الحصص محمية ولا يمكن استبدالها من هنا.');

        return response()->json($this->lessonVideos->beginUpload(
            $lesson,
            (int) Auth::id(),
            $data,
        ));
    }

    public function videoStatus(int $lessonId, int $videoId): JsonResponse
    {
        $lesson = $this->ownedLesson($lessonId);
        $video = $lesson->lessonVideos()->findOrFail($videoId);

        $video = $this->lessonVideos->reconcile($video);

        return response()->json($this->lessonVideos->statusPayload($video));
    }

    public function cancelVideo(int $lessonId, int $videoId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);
        $video = $lesson->lessonVideos()->findOrFail($videoId);

        abort_if($lesson->liveSession, 403, 'تسجيلات الحصص محمية ولا يمكن إلغاؤها من هنا.');
        $this->lessonVideos->cancel($video);

        return back()->with('success', 'تم إلغاء رفع الفيديو.');
    }

    /**
     * Authorize a direct browser-to-Blob upload after checking the teacher owns
     * the curriculum target. The returned token is opaque to the browser and
     * is verified by api/blob-upload.js with APP_KEY.
     */
    public function authorizeBlobUpload(Request $request): JsonResponse
    {
        if (! $this->blobUploads->enabled()) {
            return response()->json([
                'message' => 'اربط Vercel Blob وأضف BLOB_STORE_ID ثم أعد النشر قبل رفع الملفات على الإنتاج.',
            ], 503);
        }

        $data = $request->validate([
            'kind' => ['required', 'in:booklet,homework,exam,video'],
            'target_id' => ['required', 'integer', 'min:1'],
            'pathname' => ['required', 'string', 'max:950'],
            'file_size' => ['required', 'integer', 'min:1', 'max:'.CurriculumBlobUpload::MAX_VIDEO_BYTES],
        ]);

        $kind = (string) $data['kind'];
        $targetId = (int) $data['target_id'];
        $teacher = Auth::id();

        if ((int) $data['file_size'] > $this->blobUploads->maxBytesFor($kind)) {
            throw ValidationException::withMessages([
                'file_size' => $kind === CurriculumBlobUpload::KIND_VIDEO
                    ? 'حجم الفيديو يجب ألا يتجاوز 512 ميجابايت.'
                    : 'حجم الملف يجب ألا يتجاوز 25 ميجابايت.',
            ]);
        }

        $this->assertUploadTargetOwned($kind, $targetId);

        return response()->json($this->blobUploads->issueAuthorization(
            (int) $teacher,
            $kind,
            $targetId,
            (string) $data['pathname'],
        ));
    }

    /**
     * "المدرس يقدر يحدد عدد وحدات الفصل وعدد الدروس" — generate the shell of a
     * term in one go. It appends: numbering continues from the highest unit
     * already in the term, so running it twice never overwrites existing work.
     */
    public function skeleton(StoreCurriculumSkeletonRequest $request, int $assignmentId): RedirectResponse
    {
        $assignment = $this->ownedAssignment($assignmentId);
        $termId = $request->integer('academic_term_id');
        $unitsCount = $request->integer('units_count');
        $defaultLessonsPerUnit = $request->filled('lessons_per_unit') ? $request->integer('lessons_per_unit') : 0;
        $unitLessons = is_array($request->input('unit_lessons')) ? array_values($request->input('unit_lessons')) : [];

        $totalCreatedLessons = 0;

        DB::transaction(function () use ($assignment, $termId, $unitsCount, $defaultLessonsPerUnit, $unitLessons, &$totalCreatedLessons): void {
            $order = $this->lastUnitOrder($assignment->id, $termId);
            $now = now();
            $lessons = [];

            for ($u = 1; $u <= $unitsCount; $u++) {
                $order++;
                $rawLessonsCount = array_key_exists($u - 1, $unitLessons)
                    ? (int) $unitLessons[$u - 1]
                    : $defaultLessonsPerUnit;
                $lessonsCountForUnit = max(0, min(20, $rawLessonsCount));
                $totalCreatedLessons += $lessonsCountForUnit;

                $unit = CurriculumUnit::create([
                    'teaching_assignment_id' => $assignment->id,
                    'academic_term_id' => $termId,
                    'order' => $order,
                    'title' => 'الوحدة '.ArabicOrdinal::feminine($order),
                    'is_published' => true,
                ]);

                for ($l = 1; $l <= $lessonsCountForUnit; $l++) {
                    $lessons[] = [
                        'curriculum_unit_id' => $unit->id,
                        'academic_term_id' => $termId,
                        'title' => 'الدرس '.ArabicOrdinal::masculine($l),
                        'order' => $l,
                        'duration_seconds' => 0,
                        'is_free_preview' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                // Born inactive: an exam with no questions must not be sittable.
                // The teacher switches it on from the quiz builder.
                Quiz::create([
                    'curriculum_unit_id' => $unit->id,
                    'title' => 'اختبار '.$unit->title,
                    'passing_score' => 60,
                    'is_active' => false,
                ]);
            }

            if (! empty($lessons)) {
                GroupMaterial::insert($lessons);
            }
        });

        $msg = $totalCreatedLessons > 0
            ? "تمت إضافة {$unitsCount} وحدة بإجمالي {$totalCreatedLessons} درس."
            : "تمت إضافة {$unitsCount} وحدة بنجاح. يمكنك الآن تحديد وإضافة عدد الدروس داخل كل وحدة.";

        return back()->with('success', $msg);
    }

    // ─── Units ────────────────────────────────────────────────────

    public function storeUnit(StoreCurriculumUnitRequest $request, int $assignmentId): RedirectResponse
    {
        $assignment = $this->ownedAssignment($assignmentId);
        $termId = $request->integer('academic_term_id');

        CurriculumUnit::create([
            'teaching_assignment_id' => $assignment->id,
            'academic_term_id' => $termId,
            'order' => $this->lastUnitOrder($assignment->id, $termId) + 1,
            'title' => trim((string) $request->input('title')),
            'description' => $request->input('description'),
            'is_published' => $request->boolean('is_published', true),
        ]);

        return back()->with('success', 'تمت إضافة الوحدة.');
    }

    public function updateUnit(UpdateCurriculumUnitRequest $request, int $unitId): RedirectResponse
    {
        $unit = $this->ownedUnit($unitId);
        $data = $request->validated();

        if (isset($data['title'])) {
            $data['title'] = trim($data['title']);
        }

        $unit->update($data);

        return back()->with('success', 'تم حفظ بيانات الوحدة.');
    }

    public function storeOutcome(Request $request, int $unitId): RedirectResponse
    {
        $unit = $this->ownedUnit($unitId);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'group_material_id' => ['nullable', 'integer'],
            'quiz_id' => ['nullable', 'integer'],
        ]);

        $lessonId = $data['group_material_id'] ?? null;
        $quizId = $data['quiz_id'] ?? null;

        abort_if($lessonId !== null && ! $unit->lessons()->whereKey($lessonId)->exists(), 422, 'الدرس لا ينتمي إلى هذه الوحدة.');
        abort_if($quizId !== null && ! $unit->quizzes()->whereKey($quizId)->exists(), 422, 'الاختبار لا ينتمي إلى هذه الوحدة.');
        abort_if($lessonId !== null && $quizId !== null, 422, 'اربط الناتج بدرس أو اختبار واحد فقط.');

        LearningOutcome::create([
            'teaching_assignment_id' => $unit->teaching_assignment_id,
            'curriculum_unit_id' => $unit->id,
            'group_material_id' => $lessonId,
            'quiz_id' => $quizId,
            'title' => trim((string) $data['title']),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'order' => ((int) $unit->learningOutcomes()->max('order')) + 1,
            'is_published' => true,
        ]);

        return back()->with('success', 'تمت إضافة ناتج التعلم.');
    }

    public function updateOutcome(Request $request, int $outcomeId): RedirectResponse
    {
        $outcome = $this->ownedOutcome($outcomeId);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        $outcome->update([
            ...$data,
            'title' => trim((string) $data['title']),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
        ]);

        return back()->with('success', 'تم حفظ ناتج التعلم.');
    }

    public function destroyOutcome(int $outcomeId): RedirectResponse
    {
        $this->ownedOutcome($outcomeId)->delete();

        return back()->with('success', 'تم حذف ناتج التعلم.');
    }

    public function destroyUnit(int $unitId): RedirectResponse
    {
        $unit = $this->ownedUnit($unitId);

        abort_if(
            GroupMaterial::where('curriculum_unit_id', $unit->id)->whereHas('liveSession')->exists(),
            403,
            'لا يمكن حذف وحدة تحتوي على تسجيل حصة؛ مدير المنصة فقط يمكنه حذف التسجيل أولًا.',
        );

        DB::transaction(function () use ($unit): void {
            // The foreign keys cascade the rows away; they cannot reach the
            // uploaded files, so those are collected before the unit goes.
            GroupMaterial::withTrashed()
                ->where('curriculum_unit_id', $unit->id)
                ->pluck('attachment_path')
                ->each(fn (?string $path) => $this->forgetUpload($path));

            Worksheet::where('curriculum_unit_id', $unit->id)
                ->pluck('file_path')
                ->each(fn (?string $path) => $this->forgetUpload($path));

            $unit->delete();
        });

        return back()->with('success', 'تم حذف الوحدة وكل ما بداخلها.');
    }

    /** Swap a unit with its neighbour in the same term. */
    public function reorderUnit(ReorderCurriculumUnitRequest $request, int $unitId): RedirectResponse
    {
        $unit = $this->ownedUnit($unitId);
        $up = $request->input('direction') === 'up';

        $neighbour = CurriculumUnit::where('teaching_assignment_id', $unit->teaching_assignment_id)
            ->where('academic_term_id', $unit->academic_term_id)
            ->where('order', $up ? '<' : '>', $unit->order)
            ->orderBy('order', $up ? 'desc' : 'asc')
            ->first();

        if (! $neighbour) {
            return back();
        }

        DB::transaction(function () use ($unit, $neighbour): void {
            $theirs = $neighbour->order;
            $neighbour->update(['order' => $unit->order]);
            $unit->update(['order' => $theirs]);
        });

        return back()->with('success', 'تم تغيير ترتيب الوحدة.');
    }

    // ─── Lessons ──────────────────────────────────────────────────

    public function storeQuickLesson(Request $request, int $assignmentId): RedirectResponse
    {
        $assignment = $this->ownedAssignment($assignmentId);

        $data = $request->validate([
            'unit_id' => ['nullable', 'integer'],
            'new_unit_title' => ['nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'video_url' => ['nullable', 'url', 'max:1000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_free_preview' => ['nullable', 'boolean'],
            'booklet' => ['nullable', 'file', 'mimes:pdf', 'max:25600'],
            'homework' => ['nullable', 'file', 'mimes:pdf,doc,docx,odt,png,jpg,jpeg', 'max:25600'],
            'academic_term_id' => ['nullable', 'integer'],
        ]);

        $termId = ! empty($data['academic_term_id'])
            ? (int) $data['academic_term_id']
            : (AcademicTerm::currentOrNext()?->id ?? AcademicTerm::first()?->id);

        DB::transaction(function () use ($assignment, $termId, $data, $request): void {
            if (! empty($data['unit_id'])) {
                $unit = CurriculumUnit::where('teaching_assignment_id', $assignment->id)->findOrFail($data['unit_id']);
            } elseif (! empty($data['new_unit_title'])) {
                $order = $this->lastUnitOrder($assignment->id, $termId) + 1;
                $unit = CurriculumUnit::create([
                    'teaching_assignment_id' => $assignment->id,
                    'academic_term_id' => $termId,
                    'order' => $order,
                    'title' => trim($data['new_unit_title']),
                    'is_published' => true,
                ]);
            } else {
                $unit = CurriculumUnit::where('teaching_assignment_id', $assignment->id)
                    ->where('academic_term_id', $termId)
                    ->orderBy('order')
                    ->first();

                if (! $unit) {
                    $unit = CurriculumUnit::create([
                        'teaching_assignment_id' => $assignment->id,
                        'academic_term_id' => $termId,
                        'order' => 1,
                        'title' => 'الوحدة الأولى',
                        'is_published' => true,
                    ]);
                }
            }

            $lesson = GroupMaterial::create([
                'curriculum_unit_id' => $unit->id,
                'academic_term_id' => $unit->academic_term_id ?? $termId,
                'order' => $this->lastLessonOrder($unit->id) + 1,
                'title' => trim($data['title']),
                'video_url' => $data['video_url'] ?? null,
                'description' => $data['description'] ?? null,
                'is_free_preview' => (bool) ($data['is_free_preview'] ?? false),
            ]);

            if ($request->hasFile('booklet')) {
                $path = $this->storeUploadFromRequest(
                    $request,
                    'booklet',
                    'booklets',
                    CurriculumBlobUpload::KIND_BOOKLET,
                    $lesson->id,
                );
                if ($path) {
                    $lesson->update(['attachment_path' => $path]);
                }
            }

            if ($request->hasFile('homework')) {
                $path = $this->storeUploadFromRequest(
                    $request,
                    'homework',
                    'homework',
                    CurriculumBlobUpload::KIND_HOMEWORK,
                    $lesson->id,
                );
                if ($path) {
                    Worksheet::create([
                        'curriculum_unit_id' => $unit->id,
                        'lesson_id' => $lesson->id,
                        'type' => Worksheet::TYPE_HOMEWORK,
                        'title' => "تقييم {$lesson->title}",
                        'file_path' => $path,
                    ]);
                }
            }
        });

        return back()->with('success', 'تمت إضافة ونشر الدرس بنجاح وبكل بساطة!');
    }

    public function storeLesson(StoreCurriculumLessonRequest $request, int $unitId): RedirectResponse
    {
        $unit = $this->ownedUnit($unitId);

        if ($request->filled('lessons_count')) {
            $count = max(1, min(20, $request->integer('lessons_count')));
            $startOrder = $this->lastLessonOrder($unit->id);
            $now = now();
            $rows = [];

            for ($i = 1; $i <= $count; $i++) {
                $order = $startOrder + $i;
                $rows[] = [
                    'curriculum_unit_id' => $unit->id,
                    'academic_term_id' => $unit->academic_term_id,
                    'order' => $order,
                    'title' => 'الدرس '.ArabicOrdinal::masculine($order),
                    'video_url' => null,
                    'duration_seconds' => 0,
                    'description' => null,
                    'is_free_preview' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            GroupMaterial::insert($rows);

            return back()->with('success', "تمت إضافة {$count} دروس إلى {$unit->title}.");
        }

        GroupMaterial::create([
            'curriculum_unit_id' => $unit->id,
            'academic_term_id' => $unit->academic_term_id,
            'order' => $this->lastLessonOrder($unit->id) + 1,
            'title' => trim((string) $request->input('title')),
            'video_url' => $request->input('video_url'),
            'duration_seconds' => $request->integer('duration_seconds'),
            'description' => $request->input('description'),
            'is_free_preview' => $request->boolean('is_free_preview'),
        ] + (Schema::hasColumn('group_materials','is_published') ? ['is_published' => false] : []));

        return back()->with('success', 'تمت إضافة الدرس.');
    }

    public function updateLesson(UpdateCurriculumLessonRequest $request, int $lessonId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);
        $data = $request->validated();
        $oldVideoPath = $lesson->video_path;

        if ($lesson->liveSession && array_key_exists('video_url', $data)
            && $data['video_url'] !== $lesson->video_url) {
            abort(403, 'تسجيل الحصة محمي ولا يمكن للمدرس تغييره أو إزالته.');
        }

        if (isset($data['title'])) {
            $data['title'] = trim($data['title']);
        }

        // Saving or clearing a link replaces an uploaded video file. Do not
        // leave an old private object attached to the lesson.
        if (array_key_exists('video_url', $data)
            && ($data['video_url'] !== $lesson->video_url || filled($lesson->video_path))) {
            $data['video_path'] = null;
        }

        $lesson->update($data);
        $this->forgetUpload($oldVideoPath, $lesson->video_path);

        return back()->with('success', 'تم حفظ بيانات الدرس.');
    }

    public function publishLesson(Request $request, int $lessonId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);
        $data = $request->validate([
            'mode' => ['required', 'in:now,schedule,unpublish'],
            'publish_at' => ['nullable', 'required_if:mode,schedule', 'date', 'after:now'],
        ]);
        abort_unless(Schema::hasColumn('group_materials', 'is_published'), 503, 'نشر الدروس غير متاح بعد. حاول بعد اكتمال تحديث قاعدة البيانات.');
        $lesson->update(match ($data['mode']) {
            'now' => ['is_published' => true, 'publish_at' => now()],
            'schedule' => ['is_published' => true, 'publish_at' => $data['publish_at']],
            default => ['is_published' => false, 'publish_at' => null],
        });
        return back()->with('success', match ($data['mode']) {
            'now' => 'تم نشر الدرس للطلاب.',
            'schedule' => 'تمت جدولة نشر الدرس للطلاب.',
            default => 'تم إخفاء الدرس عن الطلاب.',
        });
    }

    public function destroyLesson(int $lessonId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);

        abort_if($lesson->liveSession, 403, 'تسجيلات الحصص لا يحذفها إلا مدير المنصة.');

        // Soft delete: the row keeps its booklet and homework so a mistaken
        // delete can be undone in the database. Removing the unit sweeps both.
        $lesson->delete();

        return back()->with('success', 'تم حذف الدرس.');
    }

    /** "ملزمة شرح الدرس" — any format, up to 25 MB. */
    public function storeBooklet(UploadBookletRequest $request, int $lessonId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);

        $oldPath = $lesson->attachment_path;
        $newPath = $this->storeUploadFromRequest(
            $request,
            'booklet',
            'booklets',
            CurriculumBlobUpload::KIND_BOOKLET,
            $lesson->id,
        );

        $lesson->update([
            'attachment_path' => $newPath,
        ]);
        $this->forgetUpload($oldPath);

        return back()->with('success', 'تم رفع ملزمة الدرس.');
    }

    /** A private explanation video — a link remains supported through updateLesson. */
    public function storeVideo(UploadLessonVideoRequest $request, int $lessonId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);

        abort_if($lesson->liveSession, 403, 'تسجيلات الحصص محمية ولا يمكن استبدالها من هنا.');

        $oldPath = $lesson->video_path;
        $newPath = $this->storeUploadFromRequest(
            $request,
            'video',
            'videos',
            CurriculumBlobUpload::KIND_VIDEO,
            $lesson->id,
        );

        $lesson->update([
            'video_url' => null,
            'video_path' => $newPath,
        ]);
        $this->forgetUpload($oldPath, $newPath);

        return back()->with('success', 'تم رفع فيديو الشرح وحفظه.');
    }

    /** "التقييم" — one per lesson; posting again replaces the file in place. */
    public function storeHomework(UploadHomeworkRequest $request, int $lessonId): RedirectResponse
    {
        $lesson = $this->ownedLesson($lessonId);
        $homework = $lesson->homework()->first();
        $oldPath = $homework?->file_path;

        $data = [
            'curriculum_unit_id' => $lesson->curriculum_unit_id,
            'lesson_id' => $lesson->id,
            'type' => Worksheet::TYPE_HOMEWORK,
            ...$this->sheetAttributes($request, $homework, "تقييم {$lesson->title}"),
        ];

        $newPath = $this->storeUploadFromRequest(
            $request,
            'file',
            'homework',
            CurriculumBlobUpload::KIND_HOMEWORK,
            $lesson->id,
        );

        if ($newPath !== null) {
            $data['file_path'] = $newPath;
        }

        $homework ? $homework->update($data) : Worksheet::create($data);
        if ($newPath !== null) {
            $this->forgetUpload($oldPath, $newPath);
        }

        return back()->with('success', 'تم حفظ تقييم الدرس.');
    }

    // ─── Unit exams ───────────────────────────────────────────────

    /**
     * "اختبار الوحدة — النموذج الورقي". The electronic form lives in the quiz
     * builder; this side is a single file the student prints and answers.
     */
    public function storePaperExam(UploadPaperExamRequest $request, int $unitId): RedirectResponse
    {
        $unit = $this->ownedUnit($unitId);
        $exam = $unit->paperExam()->first();
        $oldPath = $exam?->file_path;

        $data = [
            'curriculum_unit_id' => $unit->id,
            'lesson_id' => null,
            'type' => Worksheet::TYPE_PAPER_EXAM,
            ...$this->sheetAttributes($request, $exam, "اختبار {$unit->title} — النموذج الورقي"),
        ];

        $newPath = $this->storeUploadFromRequest(
            $request,
            'file',
            'exams',
            CurriculumBlobUpload::KIND_EXAM,
            $unit->id,
        );

        if ($newPath !== null) {
            $data['file_path'] = $newPath;
        }

        $exam ? $exam->update($data) : Worksheet::create($data);
        if ($newPath !== null) {
            $this->forgetUpload($oldPath, $newPath);
        }

        return back()->with('success', 'تم حفظ النموذج الورقي لاختبار الوحدة.');
    }

    // ─── Presentation ─────────────────────────────────────────────

    /** @return Collection<int, CurriculumUnit> */
    private function unitsFor(TeachingAssignment $assignment, ?int $termId): Collection
    {
        // No academic calendar seeded yet — nothing can hang off a term.
        if ($termId === null) {
            return (new CurriculumUnit)->newCollection();
        }

        return CurriculumUnit::where('teaching_assignment_id', $assignment->id)
            ->where('academic_term_id', $termId)
            ->with([
                'lessons.homework' => fn ($query) => $query->withCount('submissions'),
                'lessons.quiz' => fn ($query) => $query->withCount('questions'),
                'lessons.liveSession:id,lesson_id',
                'lessons.activeLessonVideo',
                'lessons.latestLessonVideo',
                'electronicExam' => fn ($query) => $query->withCount('questions'),
                'paperExam' => fn ($query) => $query->withCount('submissions'),
                'learningOutcomes' => fn ($query) => $query
                    ->select(['id', 'teaching_assignment_id', 'curriculum_unit_id', 'group_material_id', 'quiz_id', 'title', 'description', 'order', 'is_published'])
                    ->with(['lesson:id,title', 'quiz:id,title']),
            ])
            ->orderBy('order')
            ->get();
    }

    private function presentUnit(CurriculumUnit $unit): array
    {
        $lessons = $unit->lessons->map(fn (GroupMaterial $lesson) => $this->presentLesson($lesson));

        return [
            'id' => $unit->id,
            'order' => $unit->order,
            'title' => $unit->title,
            'description' => $unit->description,
            'is_published' => $unit->is_published,
            'academic_term_id' => (int) $unit->academic_term_id,
            'learning_outcomes' => $unit->learningOutcomes->map(fn (LearningOutcome $outcome): array => [
                'id' => $outcome->id,
                'title' => $outcome->title,
                'description' => $outcome->description,
                'is_published' => $outcome->is_published,
                'target_type' => $outcome->group_material_id !== null ? 'lesson' : ($outcome->quiz_id !== null ? 'quiz' : 'unit'),
                'target_title' => $outcome->lesson?->title ?? $outcome->quiz?->title,
            ])->values()->all(),
            'lessons' => $lessons->all(),
            'lessons_count' => $lessons->count(),
            'electronic_exam' => $this->presentQuiz($unit->electronicExam),
            'paper_exam' => $this->presentWorksheet($unit->paperExam),
            // The chips on the collapsed row: a slot is green only when every
            // lesson in the unit has it, so an empty unit is grey across.
            'readiness' => [
                'video' => $lessons->isNotEmpty() && $lessons->every(fn (array $lesson) => $lesson['has_video']),
                'booklet' => $lessons->isNotEmpty() && $lessons->every(fn (array $lesson) => $lesson['has_booklet']),
                'homework' => $lessons->isNotEmpty() && $lessons->every(fn (array $lesson) => $lesson['homework'] !== null),
                'electronic_exam' => $unit->electronicExam !== null,
                'paper_exam' => $unit->paperExam !== null,
            ],
        ];
    }

    private function presentLesson(GroupMaterial $lesson): array
    {
        return [
            'id' => $lesson->id,
            'order' => $lesson->order,
            'title' => $lesson->title,
            'description' => $lesson->description,
            'video_url' => $lesson->video_url,
            'has_uploaded_video' => filled($lesson->video_path),
            'video_file_name' => filled($lesson->video_path)
                ? $this->storedFileName($lesson->video_path)
                : null,
            'duration_seconds' => $lesson->duration_seconds,
            'is_free_preview' => $lesson->is_free_preview,
            'is_published' => (bool) ($lesson->is_published ?? true),
            'publish_at' => $lesson->publish_at?->toIso8601String(),
            'is_visible_to_students' => $lesson->isVisibleToStudents(),
            'booklet_path' => filled($lesson->attachment_path)
                ? route('learning.material.download', $lesson->id)
                : null,
            'has_video' => $lesson->activeLessonVideo?->isReady() || filled($lesson->video_url) || filled($lesson->video_path),
            'video_status' => $lesson->latestLessonVideo?->status,
            'video_provider' => $lesson->activeLessonVideo?->provider,
            'video_replacing' => $lesson->latestLessonVideo !== null
                && (int) $lesson->latestLessonVideo->id !== (int) $lesson->activeLessonVideo?->id
                && ! in_array($lesson->latestLessonVideo->status, ['failed', 'cancelled'], true),
            'has_booklet' => filled($lesson->attachment_path),
            'is_live_recording' => $lesson->liveSession !== null,
            'homework' => $this->presentWorksheet($lesson->homework),
            'quiz' => $this->presentQuiz($lesson->quiz),
        ];
    }

    private function presentQuiz(?Quiz $quiz): ?array
    {
        if (! $quiz) {
            return null;
        }

        $questions = (int) ($quiz->questions_count ?? 0);

        return [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'lesson_id' => $quiz->lesson_id,
            'questions_count' => $questions,
            'time_limit_minutes' => $quiz->time_limit_minutes,
            'passing_score' => $quiz->passing_score,
            'allow_late_submission' => (bool) ($quiz->allow_late_submission ?? false),
            'max_attempts' => (int) ($quiz->max_attempts ?? 3),
            'is_active' => $quiz->is_active,
            'available_from' => $quiz->available_from?->toIso8601String(),
            'available_until' => $quiz->available_until?->toIso8601String(),
            'window_label' => $quiz->windowLabel(),
            'is_open' => $quiz->isOpen(),
            // A skeleton exam exists but has nothing in it yet.
            'is_ready' => $quiz->is_active && $questions > 0,
        ];
    }

    private function presentWorksheet(?Worksheet $sheet): ?array
    {
        if (! $sheet) {
            return null;
        }

        return [
            'id' => $sheet->id,
            'title' => $sheet->title,
            'file_path' => filled($sheet->file_path)
                ? route('learning.worksheet.download', $sheet->id)
                : null,
            'due_date' => $sheet->due_date?->format('Y-m-d'),
            'max_score' => $sheet->max_score,
            'requires_submission' => $sheet->requires_submission,
            'allow_late_submission' => (bool) ($sheet->allow_late_submission ?? true),
            'max_attempts' => (int) ($sheet->max_attempts ?? 1),
            'submissions_count' => (int) ($sheet->submissions_count ?? 0),
        ];
    }

    /** @param  Collection<int, array>  $units */
    private function stats(Collection $units): array
    {
        $lessons = $units->flatMap(fn (array $unit) => $unit['lessons']);

        return [
            'units' => $units->count(),
            'lessons' => $lessons->count(),
            'complete_lessons' => $lessons
                ->filter(fn (array $lesson) => $lesson['has_video'] && $lesson['has_booklet'] && $lesson['homework'] !== null)
                ->count(),
            'ready_exams' => $units
                ->filter(fn (array $unit) => $unit['electronic_exam']['is_ready'] ?? false)
                ->count()
                + $units->filter(fn (array $unit) => $unit['paper_exam'] !== null)->count(),
        ];
    }

    // ─── Internals ────────────────────────────────────────────────

    private function ownedAssignment(int $assignmentId): TeachingAssignment
    {
        $assignment = TeachingAssignment::findOrFail($assignmentId);

        $this->assertOwns($assignment);

        return $assignment;
    }

    private function ownedUnit(int $unitId): CurriculumUnit
    {
        $unit = CurriculumUnit::with('assignment')->findOrFail($unitId);

        $this->assertOwns($unit->assignment);

        return $unit;
    }

    /** Lesson → unit → assignment: ownership always lives at the top. */
    private function ownedLesson(int $lessonId): GroupMaterial
    {
        $lesson = GroupMaterial::with(['unit.assignment', 'liveSession'])->findOrFail($lessonId);

        $this->assertOwns($lesson->unit?->assignment);

        return $lesson;
    }

    private function ownedOutcome(int $outcomeId): LearningOutcome
    {
        $outcome = LearningOutcome::with('unit.assignment')->findOrFail($outcomeId);

        $this->assertOwns($outcome->unit?->assignment);

        return $outcome;
    }

    private function assertOwns(?TeachingAssignment $assignment): void
    {
        abort_unless(
            $assignment && $assignment->teacher_id === Auth::id(),
            403,
            'هذا التكليف ليس ضمن جدولك.',
        );
    }

    /** Trashed lessons still hold their number, or a new one would collide. */
    private function lastLessonOrder(int $unitId): int
    {
        return (int) GroupMaterial::withTrashed()->where('curriculum_unit_id', $unitId)->max('order');
    }

    private function lastUnitOrder(int $assignmentId, int $termId): int
    {
        return (int) CurriculumUnit::where('teaching_assignment_id', $assignmentId)
            ->where('academic_term_id', $termId)
            ->max('order');
    }

    private function storeUploadFromRequest(
        Request $request,
        string $fileField,
        string $folder,
        string $kind,
        int $targetId,
    ): ?string {
        if ($request->hasFile($fileField)) {
            if ((bool) config('services.vercel_blob.serverless', false)) {
                throw ValidationException::withMessages([
                    $fileField => 'ارفع الملف من زر الرفع مرة أخرى بعد تفعيل التخزين الدائم.',
                ]);
            }

            $stored = $request->file($fileField)->store($folder, 'local');

            if (! is_string($stored) || $stored === '') {
                throw ValidationException::withMessages([
                    $fileField => 'تعذر حفظ الملف المرفوع.',
                ]);
            }

            return self::PRIVATE_PREFIX.$stored;
        }

        if (! $request->filled('blob_url')) {
            return null;
        }

        try {
            return $this->blobUploads->validateCompleted(
                (string) $request->input('blob_url'),
                (string) $request->input('blob_pathname'),
                (int) Auth::id(),
                $kind,
                $targetId,
            );
        } catch (\Throwable $exception) {
            error_log('Blob upload validateCompleted failed: '.$exception->getMessage().' [URL: '.$request->input('blob_url').'] [PATH: '.$request->input('blob_pathname').']');

            Log::warning('Blob upload validateCompleted failed: '.$exception->getMessage(), [
                'blob_url' => $request->input('blob_url'),
                'blob_pathname' => $request->input('blob_pathname'),
                'teacher_id' => Auth::id(),
                'kind' => $kind,
                'target_id' => $targetId,
            ]);

            throw ValidationException::withMessages([
                'blob_url' => 'تعذر التحقق من الملف المرفوع. حاول مرة أخرى.',
            ]);
        }
    }

    private function forgetUpload(?string $publicPath, ?string $replacement = null): void
    {
        if (
            $publicPath === null
            || $publicPath === $replacement
        ) {
            return;
        }

        if (str_starts_with($publicPath, self::PRIVATE_PREFIX)) {
            Storage::disk('local')->delete(substr($publicPath, strlen(self::PRIVATE_PREFIX)));

            return;
        }

        if (! str_starts_with($publicPath, self::PUBLIC_PREFIX)) {
            return;
        }

        Storage::disk('public')->delete(substr($publicPath, strlen(self::PUBLIC_PREFIX)));
    }

    private function assertUploadTargetOwned(string $kind, int $targetId): void
    {
        match ($kind) {
            CurriculumBlobUpload::KIND_BOOKLET,
            CurriculumBlobUpload::KIND_HOMEWORK,
            CurriculumBlobUpload::KIND_VIDEO => $this->ownedLesson($targetId),
            CurriculumBlobUpload::KIND_EXAM => $this->ownedUnit($targetId),
            default => throw ValidationException::withMessages([
                'kind' => 'نوع الرفع غير صالح.',
            ]),
        };
    }

    private function titleOr(?string $given, string $fallback): string
    {
        return trim((string) $given) ?: $fallback;
    }

    private function storedFileName(string $path): string
    {
        $parsedPath = parse_url($path, PHP_URL_PATH);
        $name = basename(is_string($parsedPath) ? $parsedPath : $path);

        return urldecode($name) ?: 'video';
    }

    /**
     * Shared shape of a homework sheet and a paper exam.
     *
     * Each slot on the page posts only the field it owns, so a key that is not
     * in the request must leave the stored value alone — moving a due date must
     * not wipe the score that was set from another control.
     */
    private function sheetAttributes(Request $request, ?Worksheet $existing, string $defaultTitle): array
    {
        $data = [];

        if ($existing === null || $request->has('title')) {
            $data['title'] = $this->titleOr($request->input('title'), $existing?->title ?: $defaultTitle);
        }

        if ($existing === null || $request->has('due_date')) {
            $data['due_date'] = $request->input('due_date');
        }

        if ($existing === null || $request->has('max_score')) {
            $data['max_score'] = $request->filled('max_score') ? $request->integer('max_score') : null;
        }

        if ($existing === null || $request->has('requires_submission')) {
            $data['requires_submission'] = $request->boolean('requires_submission', true);
        }

        if ($existing === null || $request->has('allow_late_submission')) {
            $data['allow_late_submission'] = $request->boolean('allow_late_submission', true);
        }

        if ($existing === null || $request->has('max_attempts')) {
            $data['max_attempts'] = $request->filled('max_attempts') ? $request->integer('max_attempts') : 1;
        }

        return $data;
    }
}

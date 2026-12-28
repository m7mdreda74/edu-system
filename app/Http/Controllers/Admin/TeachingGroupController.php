<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Scheduling\Models\TeachingGroupSchedule;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administrative ownership of teaching assignments, groups, capacity and
 * pricing. Teachers own schedules, academic content, tests and live classes.
 */
class TeachingGroupController extends Controller
{
    private const DAY_NAMES = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:active,inactive,full'],
            'term' => ['nullable', 'integer', 'min:1', 'exists:academic_terms,id'],
        ]);

        $groups = TeachingGroup::with([
            'assignment.teacher:id,name,avatar',
            'assignment.subject:id,name',
            'assignment.gradeLevel:id,key,name,track',
            'schedules',
            'term:id,year_label,name',
            'creator:id,name,email',
        ])
            ->withCount('activeBookings')
            ->when(! empty($filters['search']), fn ($query) => $query->where(function ($nested) use ($filters): void {
                $nested->where('name', 'like', '%'.$filters['search'].'%')
                    ->orWhereHas('assignment.teacher', fn ($teacher) => $teacher->where('name', 'like', '%'.$filters['search'].'%'));
            }))
            ->when(($filters['status'] ?? '') === 'active', fn ($query) => $query->where('is_active', true))
            ->when(($filters['status'] ?? '') === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when(($filters['status'] ?? '') === 'full', fn ($query) => $query
                ->whereRaw('capacity <= (select count(*) from session_bookings where session_bookings.teaching_group_id = teaching_groups.id and status = ?)', ['confirmed']))
            ->when(! empty($filters['term']), fn ($query) => $query->where('academic_term_id', $filters['term']))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $materialCounts = GroupMaterial::countsByAssignment(
            collect($groups->items())->pluck('teaching_assignment_id'),
        );

        $groups->through(fn (TeachingGroup $group) => [
            'id' => $group->id,
            'assignment_id' => $group->teaching_assignment_id,
            'academic_term_id' => $group->academic_term_id,
            'name' => $group->name,
            'teacher' => $group->assignment?->teacher?->only(['id', 'name', 'avatar']),
            'subject' => $group->assignment?->subject?->name,
            'grade' => $group->assignment?->gradeLevel?->name,
            'term' => trim(($group->term?->name ?? '').' '.($group->term?->year_label ?? '')),
            'monthly_price' => $group->monthly_price,
            'capacity' => $group->capacity,
            'students_count' => $group->active_bookings_count,
            'materials_count' => $materialCounts[$group->teaching_assignment_id] ?? 0,
            'is_active' => $group->is_active,
            'is_full' => $group->active_bookings_count >= $group->capacity,
            'creator' => $group->creator?->only(['id', 'name', 'email']),
            'schedule' => $group->schedules
                ->map(function ($schedule) {
                    $day = self::DAY_NAMES[(int) $schedule->day_of_week] ?? '';
                    $start = TeachingGroupSchedule::formatTime12($schedule->start_time);
                    $end = TeachingGroupSchedule::formatTime12($schedule->end_time);
                    return $end ? "{$day} ({$start} إلى {$end})" : "{$day} {$start}";
                })
                ->implode('، '),
        ]);

        $assignments = TeachingAssignment::select([
            'id', 'teacher_id', 'subject_id', 'grade_level_id',
            'private_monthly_price', 'accepts_private', 'is_active', 'created_at',
        ])->with([
            'teacher:id,name,subject_id',
            'subject:id,name',
            'gradeLevel:id,key,name',
        ])
            ->withCount('groups')
            ->latest()
            ->get()
            ->map(fn (TeachingAssignment $assignment) => [
                'id' => $assignment->id,
                'teacher' => $assignment->teacher?->only(['id', 'name']),
                'subject' => $assignment->subject?->only(['id', 'name']),
                'grade' => $assignment->gradeLevel?->only(['id', 'key', 'name']),
                'private_monthly_price' => $assignment->private_monthly_price,
                'accepts_private' => $assignment->accepts_private,
                'is_active' => $assignment->is_active,
                'groups_count' => $assignment->groups_count,
            ])
            ->values();

        // Reference lists for the create/edit modals change rarely but were
        // four fresh queries on every page load and search keystroke.
        $reference = Cache::remember('admin.teaching_groups_reference_data', now()->addHour(), fn (): array => [
            'teachers' => User::role('teacher')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'subject_id'])->toArray(),
            'subjects' => Subject::where('is_active', true)->orderBy('name')->get(['id', 'name'])->toArray(),
            'gradeLevels' => GradeLevel::where('is_active', true)->where('key', '!=', 'all')->orderBy('id')->get(['id', 'key', 'name', 'stage'])->toArray(),
            'terms' => AcademicTerm::orderByDesc('starts_on')->get(['id', 'year_label', 'name'])->toArray(),
        ]);

        // One aggregate instead of four separate count queries. Boolean
        // literals differ per driver, so bind them as parameters.
        $stats = TeachingGroup::query()
            ->selectRaw(
                'count(*) as total, '
                .'sum(case when is_active = ? then 1 else 0 end) as active, '
                .'sum(case when is_active = ? then 1 else 0 end) as inactive',
                [true, false],
            )
            ->first();

        return Inertia::render('Admin/TeachingGroups', [
            'groups' => $groups,
            'assignments' => $assignments,
            ...$reference,
            'filters' => $filters,
            'stats' => [
                'total' => (int) ($stats->total ?? 0),
                'active' => (int) ($stats->active ?? 0),
                'inactive' => (int) ($stats->inactive ?? 0),
                'empty' => TeachingGroup::doesntHave('activeBookings')->count(),
            ],
        ]);
    }

    public function storeAssignment(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'teacher_id' => ['required', 'integer', 'min:1', 'exists:users,id'],
            'subject_id' => ['nullable', 'integer', 'min:1', 'exists:subjects,id'],
            'subject_ids' => ['nullable', 'array', 'min:1'],
            'subject_ids.*' => ['integer', 'min:1', 'distinct', 'exists:subjects,id'],
            'grade_level_id' => ['nullable', 'integer', 'min:1', 'exists:grade_levels,id'],
            'grade_level_ids' => ['nullable', 'array', 'min:1'],
            'grade_level_ids.*' => ['integer', 'min:1', 'distinct', 'exists:grade_levels,id'],
            'accepts_private' => ['nullable', 'boolean'],
            'private_monthly_price_qar' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
        ]);

        $subjectIds = ! empty($data['subject_ids'])
            ? array_values(array_unique(array_map('intval', $data['subject_ids'])))
            : (! empty($data['subject_id']) ? [(int) $data['subject_id']] : []);

        if (empty($subjectIds)) {
            throw ValidationException::withMessages([
                'subject_id' => 'يرجى اختيار مادة دراسية واحدة على الأقل.',
            ]);
        }

        $gradeIds = ! empty($data['grade_level_ids'])
            ? array_values(array_unique(array_map('intval', $data['grade_level_ids'])))
            : (! empty($data['grade_level_id']) ? [(int) $data['grade_level_id']] : []);

        if (empty($gradeIds)) {
            throw ValidationException::withMessages([
                'grade_level_ids' => 'يرجى اختيار صف دراسي واحد على الأقل.',
            ]);
        }

        $teacher = User::findOrFail($data['teacher_id']);
        abort_unless($teacher->hasRole('teacher'), 422, 'المستخدم المختار ليس معلماً.');

        // Keep legacy single-grade duplicate message when only 1 active subject+grade is submitted
        if (count($subjectIds) === 1 && count($gradeIds) === 1 && ! empty($data['grade_level_id']) && TeachingAssignment::where([
            'teacher_id' => $teacher->id,
            'subject_id' => $subjectIds[0],
            'grade_level_id' => $gradeIds[0],
            'is_active' => true,
        ])->exists()) {
            throw ValidationException::withMessages([
                'grade_level_id' => 'هذا الإسناد موجود بالفعل.',
            ]);
        }

        $acceptsPrivate = (bool) ($data['accepts_private'] ?? false);
        $price = $this->priceInMinorUnits($data['private_monthly_price_qar'] ?? 0);
        $this->assertPrivatePrice($acceptsPrivate, $price);

        DB::transaction(function () use ($teacher, $subjectIds, $gradeIds, $acceptsPrivate, $price): void {
            if (! $teacher->subject_id) {
                $teacher->update(['subject_id' => $subjectIds[0]]);
            }

            foreach ($subjectIds as $subjectId) {
                Subject::find((int) $subjectId)?->gradeLevels()->syncWithoutDetaching($gradeIds);

                foreach ($gradeIds as $gradeId) {
                    $existing = TeachingAssignment::where([
                        'teacher_id' => $teacher->id,
                        'subject_id' => $subjectId,
                        'grade_level_id' => $gradeId,
                    ])->first();

                    if ($existing) {
                        $existing->update([
                            'private_monthly_price' => $price > 0 ? $price : $existing->private_monthly_price,
                            'accepts_private' => $acceptsPrivate ?: $existing->accepts_private,
                            'is_active' => true,
                        ]);
                    } else {
                        TeachingAssignment::create([
                            'teacher_id' => $teacher->id,
                            'subject_id' => $subjectId,
                            'grade_level_id' => $gradeId,
                            'private_monthly_price' => $price,
                            'accepts_private' => $acceptsPrivate,
                            'currency' => 'QAR',
                            'is_active' => true,
                        ]);
                    }
                }
            }
        });

        return back()->with('success', 'تم إسناد المادة والصفوف المختارة للمعلم بنجاح.');
    }

    public function updateAssignment(Request $request, int $id): RedirectResponse
    {
        $assignment = TeachingAssignment::findOrFail($id);
        $data = $request->validate([
            'grade_level_id' => ['nullable', 'integer', 'min:1', 'exists:grade_levels,id'],
            'accepts_private' => ['required', 'boolean'],
            'private_monthly_price_qar' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'is_active' => ['required', 'boolean'],
        ]);

        $newGradeId = ! empty($data['grade_level_id']) ? (int) $data['grade_level_id'] : (int) $assignment->grade_level_id;
        if ($newGradeId !== (int) $assignment->grade_level_id) {
            $duplicate = TeachingAssignment::where('teacher_id', $assignment->teacher_id)
                ->where('subject_id', $assignment->subject_id)
                ->where('grade_level_id', $newGradeId)
                ->where('id', '!=', $assignment->id)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'grade_level_id' => 'هذا الصف مسند بالفعل لهذا المعلم.',
                ]);
            }

            Subject::find((int) $assignment->subject_id)?->gradeLevels()->syncWithoutDetaching([$newGradeId]);
        }

        $price = $this->priceInMinorUnits($data['private_monthly_price_qar'] ?? 0);
        $this->assertPrivatePrice((bool) $data['accepts_private'], $price, $assignment);

        $assignment->update([
            'grade_level_id' => $newGradeId,
            'accepts_private' => (bool) $data['accepts_private'],
            'private_monthly_price' => $price,
            'is_active' => (bool) $data['is_active'],
        ]);

        return back()->with('success', 'تم تحديث بيانات الصف وسعر البرايفيت وحالة الإسناد.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'teaching_assignment_id' => ['required', 'integer', 'min:1', 'exists:teaching_assignments,id'],
            'academic_term_id' => ['nullable', 'integer', 'min:1', 'exists:academic_terms,id'],
            'name' => ['required', 'string', 'max:100'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'monthly_price_qar' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'timezone' => ['nullable', 'timezone'],
        ]);

        $assignment = TeachingAssignment::with('teacher')->where('is_active', true)->findOrFail($data['teaching_assignment_id']);
        // Default monthly price is 150 QAR so a new group is payable
        // immediately; the admin can still set any explicit price.
        $groupPrice = isset($data['monthly_price_qar']) && $data['monthly_price_qar'] !== ''
            ? $this->priceInMinorUnits($data['monthly_price_qar'])
            : TeachingGroup::DEFAULT_MONTHLY_PRICE;

        if ($assignment->offersPrivate() && $groupPrice >= $assignment->private_monthly_price) {
            throw ValidationException::withMessages([
                'monthly_price_qar' => 'سعر المجموعة يجب أن يكون أقل من سعر البرايفت.',
            ]);
        }

        $group = TeachingGroup::create([
            'teaching_assignment_id' => $assignment->id,
            'academic_term_id' => $data['academic_term_id'] ?? null,
            'name' => $data['name'],
            'capacity' => $data['capacity'] ?? 5,
            'monthly_price' => $groupPrice,
            'currency' => 'QAR',
            // Administrative shell only. The teacher publishes the real
            // schedule from their academic timetable.
            'day_of_week' => 0,
            'start_time' => '00:00',
            'end_time' => '00:00',
            'duration_minutes' => 0,
            'timezone' => $data['timezone'] ?? 'Asia/Qatar',
            'is_active' => true,
            'created_by' => auth()->id(),
        ]);

        AuditLogger::record('admin.group.created', $group, [
            'name' => $group->name,
            'teacher_name' => $assignment->teacher?->name,
            'admin_name' => auth()->user()?->name,
        ]);

        return back()->with('success', 'تم إنشاء المجموعة وتسعيرها. يحدد المدرس مواعيدها من جدوله.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $group = TeachingGroup::withCount('activeBookings')->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'capacity' => ['required', 'integer', 'min:1', 'max:1000'],
            'monthly_price_qar' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'academic_term_id' => ['nullable', 'integer', 'min:1', 'exists:academic_terms,id'],
            'is_active' => ['required', 'boolean'],
        ]);

        if ((int) $data['capacity'] < $group->active_bookings_count) {
            throw ValidationException::withMessages([
                'capacity' => 'السعة لا يمكن أن تقل عن عدد الطلاب المحجوزين حاليًا.',
            ]);
        }

        $groupPrice = $this->priceInMinorUnits($data['monthly_price_qar']);
        $group->loadMissing('assignment');

        if ($group->assignment?->offersPrivate() && $groupPrice >= $group->assignment->private_monthly_price) {
            throw ValidationException::withMessages([
                'monthly_price_qar' => 'سعر المجموعة يجب أن يكون أقل من سعر البرايفت.',
            ]);
        }

        $group->update([
            'name' => $data['name'],
            'capacity' => $data['capacity'],
            'monthly_price' => $groupPrice,
            'academic_term_id' => $data['academic_term_id'] ?? null,
            'is_active' => (bool) $data['is_active'],
        ]);

        return back()->with('success', 'تم تحديث بيانات المجموعة وسعرها.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $group = TeachingGroup::findOrFail($id);

        if ($group->activeBookings()->exists()) {
            return back()->with('error', 'لا يمكن حذف مجموعة عليها حجوزات مؤكدة. أوقفها بدلاً من ذلك.');
        }

        $group->delete();

        return back()->with('success', 'تم حذف المجموعة.');
    }

    public function toggle(int $id): RedirectResponse
    {
        $group = TeachingGroup::findOrFail($id);
        $group->update(['is_active' => ! $group->is_active]);

        return back()->with('success', $group->is_active
            ? 'تم تفعيل المجموعة وأصبحت متاحة للحجز.'
            : 'تم إيقاف المجموعة — لن تظهر للطلاب الجدد.');
    }

    public function show(int $id): Response
    {
        $group = TeachingGroup::with([
            'assignment.teacher:id,name,email,avatar',
            'assignment.subject:id,name',
            'assignment.gradeLevel:id,name',
            'schedules',
        ])->findOrFail($id);

        $subscriptions = Subscription::with('student:id,name,email,avatar')
            ->where('teaching_group_id', $group->id)
            ->orderByRaw("CASE status WHEN 'active' THEN 1 WHEN 'pending' THEN 2 ELSE 3 END")
            ->get()
            ->map(fn (Subscription $subscription) => [
                'id' => $subscription->id,
                'student' => $subscription->student?->only(['id', 'name', 'email', 'avatar']),
                'status' => $subscription->status,
                'monthly_price' => $subscription->monthly_price,
                'period_end' => $subscription->period_end?->toDateString(),
                'days_remaining' => $subscription->daysRemaining(),
            ]);

        return Inertia::render('Admin/TeachingGroupShow', [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'teacher' => $group->assignment?->teacher?->only(['id', 'name', 'email', 'avatar']),
                'subject' => $group->assignment?->subject?->name,
                'grade' => $group->assignment?->gradeLevel?->name,
                'monthly_price' => $group->monthly_price,
                'capacity' => $group->capacity,
                'seats_left' => $group->seatsLeft(),
                'is_active' => $group->is_active,
                'schedule' => $group->schedules->map(fn ($schedule) => [
                    'day' => self::DAY_NAMES[(int) $schedule->day_of_week] ?? '',
                    'start' => TeachingGroupSchedule::formatTime12($schedule->start_time),
                    'end' => TeachingGroupSchedule::formatTime12($schedule->end_time),
                ])->values(),
                'materials' => $group->materials()->with('liveSession:id,lesson_id')->get()->map(fn (GroupMaterial $material) => [
                    'id' => $material->id,
                    'title' => $material->title,
                    'order' => $material->order,
                    'is_free_preview' => $material->is_free_preview,
                    'recording_session_id' => $material->liveSession?->id,
                ])->values(),
            ],
            'subscriptions' => $subscriptions,
        ]);
    }

    private function priceInMinorUnits(int|float|string $price): int
    {
        return (int) round((float) $price * 100);
    }

    private function assertPrivatePrice(
        bool $acceptsPrivate,
        int $price,
        ?TeachingAssignment $assignment = null,
    ): void {
        if ($acceptsPrivate && $price <= 0) {
            throw ValidationException::withMessages([
                'private_monthly_price_qar' => 'حدد سعرًا أكبر من صفر عند تفعيل الحصص الخاصة.',
            ]);
        }

        $highestGroupPrice = $assignment?->groups()->max('monthly_price');

        if ($acceptsPrivate && $highestGroupPrice !== null && $price <= (int) $highestGroupPrice) {
            throw ValidationException::withMessages([
                'private_monthly_price_qar' => 'سعر البرايفت يجب أن يكون أعلى من سعر كل المجموعات.',
            ]);
        }
    }
}

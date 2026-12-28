<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Application\Scheduling\Services\AutoScheduleLiveSessions;
use App\Application\Scheduling\Services\TeacherPrivateSlotsForGroups;
use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Learning\Models\GroupMaterial;
use App\Application\Learning\Services\TeacherGradebookService;
use App\Domain\Learning\Models\LiveSession;
use App\Domain\Learning\Models\Worksheet;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TeacherGroupController extends Controller
{
    public function index(): Response
    {
        $teacherId = (int) Auth::id();

        $assignments = TeachingAssignment::with([
            'subject:id,name',
            'gradeLevel:id,key,name,stage,track',
        ])
            ->where('teacher_id', $teacherId)
            ->where('is_active', true)
            ->get();

        $assignmentIds = $assignments->pluck('id');
        $assignedGrades = $assignments
            ->pluck('gradeLevel')
            ->filter()
            ->unique('id')
            ->values()
            ->map(fn ($grade): array => $grade->only(['id', 'key', 'name', 'stage', 'track']));
        $assignedSubjects = $assignments
            ->pluck('subject')
            ->filter()
            ->unique('id')
            ->values()
            ->map(fn ($subject): array => $subject->only(['id', 'name']));

        $materialsCounts = GroupMaterial::countsByAssignment($assignmentIds);
        $worksheetsCounts = Worksheet::query()
            ->join('curriculum_units', 'worksheets.curriculum_unit_id', '=', 'curriculum_units.id')
            ->whereIn('curriculum_units.teaching_assignment_id', $assignmentIds)
            ->groupBy('curriculum_units.teaching_assignment_id')
            ->selectRaw('curriculum_units.teaching_assignment_id, count(*) as count')
            ->pluck('count', 'teaching_assignment_id');

        $groupIds = TeachingGroup::query()
            ->whereIn('teaching_assignment_id', $assignmentIds)
            ->pluck('id');
        $rosterRows = $this->rosterRows($groupIds);
        $rosterCounts = DB::query()
            ->fromSub($rosterRows, 'roster')
            ->select('teaching_group_id')
            ->selectRaw('COUNT(DISTINCT student_id) as total')
            ->groupBy('teaching_group_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->teaching_group_id => (int) $row->total]);
        $totalStudents = (int) (clone DB::query()->fromSub($rosterRows, 'roster'))
            ->distinct()
            ->count('student_id');

        $groups = TeachingGroup::with([
            'assignment.subject:id,name',
            'assignment.gradeLevel:id,key,name,stage,track',
            'term:id,name',
            'schedules',
        ])
            ->whereIn('teaching_assignment_id', $assignmentIds)
            ->withCount(['activeBookings', 'lessons'])
            ->latest()
            ->get()
            ->map(function (TeachingGroup $group) use ($materialsCounts, $worksheetsCounts, $rosterCounts): array {
                $materialsCount = (int) ($materialsCounts[$group->teaching_assignment_id] ?? 0);
                $worksheetsCount = (int) ($worksheetsCounts[$group->teaching_assignment_id] ?? 0);

                return [
                    'id' => $group->id,
                    'source' => 'group',
                    'assignment_id' => $group->teaching_assignment_id,
                    'name' => $group->name,
                    'is_private' => $group->isPrivate(),
                    'capacity' => $group->capacity,
                    'monthly_price' => $group->monthly_price,
                    'is_active' => $group->is_active,
                    'term' => $group->term?->name,
                    'subject' => $group->assignment?->subject?->only(['id', 'name']),
                    'grade' => $group->assignment?->gradeLevel?->only(['id', 'key', 'name', 'stage', 'track']),
                    'schedules' => $group->schedules->map(fn ($s) => [
                        'id' => $s->id,
                        'day_of_week' => $s->day_of_week,
                        'start_time' => $s->start_time,
                        'end_time' => $s->end_time,
                    ]),
                    'students_count' => (int) ($rosterCounts[$group->id] ?? 0),
                    'lessons_count' => $group->lessons_count,
                    'materials_count' => $materialsCount,
                    'worksheets_count' => $worksheetsCount,
                ];
            });

        $privateSlots = app(TeacherPrivateSlotsForGroups::class)->forTeacher($teacherId);

        $regularGroups = $groups->filter(fn (array $g): bool => ! $g['is_private'])->values();
        $privateGroups = $groups->filter(fn (array $g): bool => $g['is_private'])->values();

        $formattedAssignments = $assignments->map(fn (TeachingAssignment $assignment): array => [
            'id' => $assignment->id,
            'subject' => $assignment->subject?->only(['id', 'name']),
            'grade' => $assignment->gradeLevel?->only(['id', 'key', 'name', 'stage', 'track']),
            'accepts_private' => (bool) $assignment->accepts_private,
            'private_monthly_price' => (int) $assignment->private_monthly_price,
        ])->values();

        return Inertia::render('Teacher/Groups', [
            'groups' => $groups,
            'privateSlots' => $privateSlots,
            'assignments' => $formattedAssignments,
            'terms' => AcademicTerm::orderByDesc('starts_on')->get(['id', 'year_label', 'name']),
            'assignedGrades' => $assignedGrades,
            'assignedSubjects' => $assignedSubjects,
            'stats' => [
                'total_groups' => $groups->count(),
                'active_groups' => $groups->where('is_active', true)->count(),
                'total_students' => $totalStudents,
                'total_capacity' => (int) $groups->sum('capacity'),
                // Dedicated group-only and private-only metrics for the dual stats strips
                'regular_groups_total' => $regularGroups->count(),
                'regular_groups_active' => $regularGroups->where('is_active', true)->count(),
                'regular_groups_students' => (int) $regularGroups->sum('students_count'),
                'regular_groups_capacity' => (int) $regularGroups->sum('capacity'),
                'private_total' => $privateGroups->count() + $privateSlots->count(),
                'private_active' => $privateGroups->where('is_active', true)->count() + $privateSlots->count(),
                'private_students' => (int) $privateGroups->sum('students_count') + (int) $privateSlots->sum('students_count'),
                'private_capacity' => (int) $privateGroups->sum('capacity') + (int) $privateSlots->sum('capacity'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'teaching_assignment_id' => ['required', 'integer', 'min:1', 'exists:teaching_assignments,id'],
            'academic_term_id' => ['nullable', 'integer', 'min:1', 'exists:academic_terms,id'],
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'type' => ['nullable', 'string', 'in:group,private'],
            'timezone' => ['nullable', 'timezone'],
            'slots' => ['nullable', 'array', 'max:21'],
            'slots.*.day_of_week' => ['required_with:slots', 'integer', 'between:0,6'],
            'slots.*.start_time' => ['required_with:slots', 'date_format:H:i'],
            'slots.*.end_time' => ['required_with:slots', 'date_format:H:i'],
        ], [
            'teaching_assignment_id.required' => 'يرجى اختيار المادة والمرحلة والصف أولاً.',
            'name.required' => 'يرجى كتابة اسم المجموعة.',
            'name.min' => 'يرجى كتابة اسم المجموعة.',
        ]);

        $assignment = TeachingAssignment::query()
            ->where('teacher_id', Auth::id())
            ->where('is_active', true)
            ->findOrFail((int) $data['teaching_assignment_id']);

        $isPrivate = ($data['type'] ?? 'group') === 'private';
        $termId = ! empty($data['academic_term_id'])
            ? (int) $data['academic_term_id']
            : AcademicTerm::currentOrNext()?->id;

        $normalizedSlots = [];
        if (! empty($data['slots'])) {
            $scheduleController = app(TeachingScheduleController::class);
            foreach ($data['slots'] as $rawSlot) {
                $day = (int) $rawSlot['day_of_week'];
                $start = \Carbon\Carbon::createFromFormat('H:i', $rawSlot['start_time']);
                $end = \Carbon\Carbon::createFromFormat('H:i', $rawSlot['end_time']);
                if ($end->lte($start)) {
                    return back()->withErrors(['slots' => 'وقت انتهاء الموعد يجب أن يكون بعد وقت البدء.']);
                }
                $startStr = $start->format('H:i');
                $endStr = $end->format('H:i');

                if ($conflictMsg = $scheduleController->findScheduleConflict((int) Auth::id(), $day, $startStr, $endStr)) {
                    return back()->withErrors(['slots' => $conflictMsg]);
                }

                $normalizedSlots[] = [
                    'day_of_week' => $day,
                    'start_time' => $startStr,
                    'end_time' => $endStr,
                    'duration_minutes' => (int) $start->diffInMinutes($end),
                ];
            }
        }

        $firstSlot = $normalizedSlots[0] ?? null;

        $createdGroup = DB::transaction(function () use ($assignment, $termId, $data, $isPrivate, $normalizedSlots, $firstSlot): TeachingGroup {
            $group = TeachingGroup::create([
                'teaching_assignment_id' => $assignment->id,
                'academic_term_id' => $termId,
                'name' => trim($data['name']),
                'capacity' => $isPrivate ? 1 : 5,
                'is_private' => $isPrivate,
                'monthly_price' => $isPrivate && (int) $assignment->private_monthly_price > 0
                    ? (int) $assignment->private_monthly_price
                    : TeachingGroup::DEFAULT_MONTHLY_PRICE,
                'currency' => $assignment->currency ?? 'QAR',
                'day_of_week' => $firstSlot['day_of_week'] ?? 0,
                'start_time' => $firstSlot['start_time'] ?? '00:00',
                'end_time' => $firstSlot['end_time'] ?? '00:00',
                'duration_minutes' => $firstSlot['duration_minutes'] ?? 0,
                'timezone' => $data['timezone'] ?? 'Asia/Qatar',
                'is_active' => true,
                'created_by' => Auth::id(),
            ]);

            foreach ($normalizedSlots as $slot) {
                $group->schedules()->create($slot);
            }

            return $group;
        });

        if (! empty($normalizedSlots)) {
            app(AutoScheduleLiveSessions::class)->ensureForGroup($createdGroup);
        }

        $label = $isPrivate ? 'البرايفت' : 'المجموعة';

        if (! empty($normalizedSlots)) {
            $count = count($normalizedSlots);
            return back()->with('success', "تم إنشاء {$label} «{$data['name']}» وتأكيد مواعيدها بنجاح ({$count} موعد).");
        }

        return back()->with('success', "تم إنشاء {$label} «{$data['name']}» بنجاح. يمكنك الآن تحديد مواعيدها، وتتحكم الإدارة في السعة والأسعار.");
    }

    public function workspace(Request $request, int $groupId): Response
    {
        $teacherId = (int) Auth::id();

        $group = TeachingGroup::query()
            ->with([
                'assignment.subject:id,name',
                'assignment.gradeLevel:id,key,name,stage,track',
                'schedules',
            ])
            ->whereKey($groupId)
            ->whereHas('assignment', fn ($query) => $query->where('teacher_id', $teacherId))
            ->firstOrFail();

        // Build all teacher appointments (other groups + private/free slots) so the
        // inline color-coded weekly timetable grid in GroupWorkspace prevents conflicts.
        $teacherAssignments = TeachingAssignment::query()
            ->where('teacher_id', $teacherId)
            ->with([
                'subject:id,name',
                'gradeLevel:id,key,name',
                'groups.schedules',
                'privateSlots' => fn ($q) => $q->where('status', '!=', 'cancelled'),
            ])
            ->get();

        $allTeacherAppointments = [];
        foreach ($teacherAssignments as $ta) {
            foreach ($ta->groups as $g) {
                $isPrivate = $g->isPrivate();
                $allTeacherAppointments[] = [
                    'uid' => 'group-' . $g->id,
                    'entityType' => 'group',
                    'id' => $g->id,
                    'type' => $isPrivate ? 'private' : 'group',
                    'name' => $g->name,
                    'subjectName' => $ta->subject?->name ?? 'مادة',
                    'gradeName' => $ta->gradeLevel?->name ?? '',
                    'schedules' => $g->schedules->map(fn ($s) => [
                        'id' => $s->id,
                        'day_of_week' => (int) $s->day_of_week,
                        'start_time' => substr((string) $s->start_time, 0, 5),
                        'end_time' => substr((string) $s->end_time, 0, 5),
                    ])->values()->all(),
                ];
            }

            foreach ($ta->privateSlots as $slot) {
                $isFree = (bool) $slot->is_free_intro;
                $allTeacherAppointments[] = [
                    'uid' => 'slot-' . $slot->id,
                    'entityType' => 'slot',
                    'id' => $slot->id,
                    'type' => $isFree ? 'free' : 'private',
                    'name' => $isFree
                        ? ('حصة مجانية — ' . ($ta->subject?->name ?? ''))
                        : ('حصة برايفت — ' . ($ta->subject?->name ?? '')),
                    'subjectName' => $ta->subject?->name ?? 'مادة',
                    'gradeName' => $ta->gradeLevel?->name ?? '',
                    'schedules' => [[
                        'id' => $slot->id,
                        'day_of_week' => (int) ($slot->day_of_week ?? 0),
                        'start_time' => substr((string) $slot->start_time, 0, 5),
                        'end_time' => substr((string) $slot->end_time, 0, 5),
                    ]],
                ];
            }
        }

        $curriculumPayload = $group->assignment
            ? app(CurriculumController::class)->curriculumPayloadForAssignment(
                $group->assignment,
                $request->integer('term') ?: null
            )
            : [
                'terms' => [],
                'activeTermId' => null,
                'units' => [],
                'stats' => ['units' => 0, 'lessons' => 0, 'complete_lessons' => 0, 'ready_exams' => 0],
                'directUploads' => ['enabled' => false, 'serverless' => false, 'authorize_url' => null, 'handle_url' => '/api/blob-upload', 'max_bytes' => 25 * 1024 * 1024, 'video_max_bytes' => 512 * 1024 * 1024],
                'videoStreaming' => ['enabled' => false, 'provider' => null, 'max_bytes' => 512 * 1024 * 1024, 'max_duration_seconds' => 14400, 'authorize_url' => null],
            ];

        return Inertia::render('Teacher/GroupWorkspace', [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'is_private' => $group->isPrivate(),
                'capacity' => $group->capacity,
                'is_active' => $group->is_active,
                'assignment_id' => $group->teaching_assignment_id,
                'teacher_id' => $teacherId,
                'subject' => $group->assignment?->subject?->only(['id', 'name']),
                'grade' => $group->assignment?->gradeLevel?->only(['id', 'key', 'name']),
                'schedules' => $group->schedules->map(fn ($schedule) => [
                    'id' => $schedule->id,
                    'day_of_week' => (int) $schedule->day_of_week,
                    'start_time' => substr((string) $schedule->start_time, 0, 5),
                    'end_time' => substr((string) $schedule->end_time, 0, 5),
                ])->values(),
            ],
            'studentsCount' => $this->rosterRows(collect([$group->id]))->distinct()->count('student_id'),
            'groupPanels' => $this->groupPanels($group),
            'allTeacherAppointments' => $allTeacherAppointments,
            'curriculum' => $curriculumPayload,
        ]);
    }

    /**
     * Client request: every group-details tab shows only the opened group,
     * inside the details page — no navigation out to general tabs.
     *
     * @return array<string, mixed>
     */
    private function groupPanels(TeachingGroup $group): array
    {
        $studentIds = $this->rosterRows(collect([$group->id]))
            ->pluck('student_id')
            ->unique()
            ->values();

        $students = User::query()
            ->whereIn('id', $studentIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'avatar'])
            ->map(fn (User $student): array => $student->only(['id', 'name', 'email', 'avatar']))
            ->values();

        $gradebookRows = collect();
        if ($group->assignment) {
            $result = app(TeacherGradebookService::class)->forTeacher(Auth::user(), (int) $group->teaching_assignment_id);
            $gradebookRows = collect($result['rows'] ?? [])
                ->filter(fn (array $row): bool => $studentIds->contains($row['student']['id'] ?? null))
                ->take(100)
                ->values();
        }

        $liveSessions = $group->liveSessions()
            ->orderBy('scheduled_at')
            ->get()
            ->map(fn (LiveSession $session): array => [
                'id' => $session->id,
                'title' => $session->title,
                'status' => $session->status,
                'scheduled_at' => $session->scheduled_at?->toIso8601String(),
                'can_enter' => in_array($session->status, [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE], true)
                    && $session->entryWindowOpen(),
                'entry_state' => $session->scheduled_at !== null && now()->lessThan($session->scheduled_at)
                    ? 'before'
                    : ($session->entryWindowOpen() ? 'open' : 'closed'),
            ])
            ->values();

        return [
            'students' => $students,
            'gradebook' => $gradebookRows,
            'liveSessions' => $liveSessions,
            'announcements' => $group->announcements()
                ->latest('published_at')
                ->limit(20)
                ->get()
                ->map(fn ($announcement): array => [
                    'id' => $announcement->id,
                    'title' => $announcement->title,
                    'body' => $announcement->body,
                    'published_at' => $announcement->published_at?->toIso8601String(),
                ])
                ->values(),
            'assessments' => $group->quizzes()
                ->when(
                    \Illuminate\Support\Facades\Schema::hasColumn('quizzes', 'teaching_group_id'),
                    fn ($query) => $query->where(fn ($q) => $q->where('teaching_group_id', $group->id)->orWhereNull('teaching_group_id')),
                )
                ->latest('id')
                ->limit(50)
                ->get(['id', 'title'])
                ->map(fn ($quiz): array => ['id' => $quiz->id, 'title' => $quiz->title])
                ->values(),
            'worksheets' => $group->worksheets()
                ->when(
                    \Illuminate\Support\Facades\Schema::hasColumn('worksheets', 'teaching_group_id'),
                    fn ($query) => $query->where(fn ($q) => $q->where('teaching_group_id', $group->id)->orWhereNull('teaching_group_id')),
                )
                ->latest('id')
                ->limit(50)
                ->get(['id', 'title', 'type'])
                ->map(fn ($sheet): array => ['id' => $sheet->id, 'title' => $sheet->title, 'type' => $sheet->type])
                ->values(),
            'analytics' => [
                'students' => $students->count(),
                'live_sessions' => $liveSessions->count(),
                'gradebook_rows' => $gradebookRows->count(),
                'graded' => $gradebookRows->where('status', 'graded')->count(),
                'needs_grading' => $gradebookRows->where('status', 'needs_grading')->count(),
            ],
        ];
    }

    public function rosterPage(int $groupId): Response
    {
        $group = TeachingGroup::query()
            ->with([
                'assignment.subject:id,name',
                'assignment.gradeLevel:id,key,name',
            ])
            ->whereKey($groupId)
            ->whereHas('assignment', fn ($query) => $query->where('teacher_id', Auth::id()))
            ->firstOrFail();

        return Inertia::render('Teacher/GroupRoster', [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'capacity' => $group->capacity,
                'subject' => $group->assignment?->subject?->only(['id', 'name']),
                'grade' => $group->assignment?->gradeLevel?->only(['id', 'key', 'name']),
            ],
            'studentsCount' => $this->rosterRows(collect([$group->id]))->distinct()->count('student_id'),
        ]);
    }

    public function roster(Request $request, int $groupId): JsonResponse
    {
        $group = TeachingGroup::query()
            ->whereKey($groupId)
            ->whereHas('assignment', fn ($query) => $query->where('teacher_id', Auth::id()))
            ->firstOrFail();

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $students = User::query()
            ->role('student')
            ->where(function ($query) use ($group): void {
                $query->whereHas('bookings', fn ($booking) => $booking
                    ->where('teaching_group_id', $group->id)
                    ->where('status', 'confirmed'))
                    ->orWhereHas('subscriptions', fn ($subscription) => $subscription
                        ->where('teaching_group_id', $group->id)
                        ->where('status', 'active')
                        ->where('period_end', '>=', today()->toDateString()));
            })
            ->when($validated['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($searchQuery) use ($search): void {
                    $like = '%' . addcslashes($search, '%_\\') . '%';
                    $searchQuery->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->orderBy('name')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'data' => $students->getCollection()->map(fn (User $student): array => [
                'id' => $student->id,
                'name' => $student->name,
                'email' => $student->email,
                'avatar' => $student->avatar,
            ])->values(),
            'meta' => [
                'current_page' => $students->currentPage(),
                'last_page' => $students->lastPage(),
                'per_page' => $students->perPage(),
                'total' => $students->total(),
            ],
        ]);
    }

    private function rosterRows($groupIds)
    {
        $bookings = DB::table('session_bookings')
            ->select(['teaching_group_id', 'student_id'])
            ->whereIn('teaching_group_id', $groupIds)
            ->where('status', 'confirmed');
        $subscriptions = DB::table('subscriptions')
            ->select(['teaching_group_id', 'student_id'])
            ->whereIn('teaching_group_id', $groupIds)
            ->where('status', 'active')
            ->where('period_end', '>=', today()->toDateString());

        return $bookings->union($subscriptions);
    }
}

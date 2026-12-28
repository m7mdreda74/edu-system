<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Application\Scheduling\Services\AutoScheduleLiveSessions;
use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Learning\Models\LiveSession;
use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Scheduling\Models\TeachingGroupLesson;
use App\Domain\Scheduling\Models\TeachingGroupSchedule;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TeachingScheduleController extends Controller
{
    public function index(): Response
    {
        // Pure read: overdue cancellation runs on the missed-live-sessions cron.

        $assignments = TeachingAssignment::with([
            'subject:id,name,name_en',
            'gradeLevel:id,key,name,name_en,stage,track',
            'groups' => fn ($query) => $query
                ->with([
                    'schedules',
                    'lessons.liveSession:id,scheduled_at,status',
                    'activeBookings.student:id,name,email,avatar',
                    'subscriptions' => fn ($q) => $q->where('status', 'active')->with('student:id,name,email,avatar'),
                ])
                ->withCount('activeBookings')
                ->orderBy('day_of_week')
                ->orderBy('start_time'),
            'privateSlots' => fn ($query) => $query
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '>=', now())
                ->with('booking.student:id,name')
                ->orderBy('starts_at'),
        ])
            ->where('teacher_id', Auth::id())
            ->where('is_active', true)
            ->latest()
            ->get();

        $assignments->each(function (TeachingAssignment $assignment): void {
            $assignment->groups->each(function (TeachingGroup $group): void {
                $students = $group->activeBookings
                    ->map(fn ($b) => $b->student)
                    ->merge($group->subscriptions->where('status', 'active')->map(fn ($s) => $s->student))
                    ->filter()
                    ->unique('id')
                    ->values()
                    ->map(fn ($student) => [
                        'id' => $student->id,
                        'name' => $student->name,
                        'email' => $student->email,
                        'avatar' => $student->avatar,
                    ]);

                $group->setAttribute('students', $students);
                $group->setAttribute('students_count', $students->count() ?: $group->active_bookings_count);
            });

            $assignment->privateSlots->each(function (PrivateSessionSlot $slot): void {
                $tz = $slot->timezone ?: 'Asia/Qatar';
                $start = Carbon::parse($slot->starts_at)->timezone($tz);
                $end = Carbon::parse($slot->ends_at)->timezone($tz);
                $slot->setAttribute('day_of_week', (int) $start->dayOfWeek);
                $slot->setAttribute('start_time', $start->format('H:i'));
                $slot->setAttribute('end_time', $end->format('H:i'));
            });
        });

        return Inertia::render('Teacher/TeachingSchedule', [
            'assignments' => $assignments,
            'terms' => AcademicTerm::orderByDesc('starts_on')->get(['id', 'year_label', 'name']),
        ]);
    }

    public function storeGroupLesson(Request $request, int $id): RedirectResponse
    {
        $group = TeachingGroup::with('assignment')->findOrFail($id);
        abort_if($group->assignment->teacher_id !== Auth::id(), 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $position = ((int) $group->lessons()->max('position')) + 1;
        $lesson = $group->lessons()->create([...$data, 'position' => $position, 'status' => 'pending']);

        // Auto-sync into the assignment's curriculum (CurriculumUnit + GroupMaterial)
        // so that the academic plan immediately reflects for students!
        try {
            $termId = $group->academic_term_id ?? (AcademicTerm::currentOrNext()?->id ?? AcademicTerm::first()?->id);
            if ($termId) {
                $unit = CurriculumUnit::firstOrCreate(
                    [
                        'teaching_assignment_id' => $group->teaching_assignment_id,
                        'academic_term_id' => $termId,
                    ],
                    [
                        'order' => 1,
                        'title' => 'الوحدة الأولى',
                        'is_published' => true,
                    ]
                );

                GroupMaterial::firstOrCreate(
                    [
                        'curriculum_unit_id' => $unit->id,
                        'title' => $lesson->title,
                    ],
                    [
                        'academic_term_id' => $termId,
                        'order' => ((int) $unit->lessons()->max('order')) + 1,
                        'description' => $lesson->description,
                    ]
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to auto-sync group lesson to curriculum: ' . $e->getMessage());
        }

        // Auto-schedule immediately if group has schedules!
        $group->loadMissing('schedules');
        if ($group->schedules->isNotEmpty()) {
            $nextDate = $this->nextGroupOccurrence($group);
            if ($nextDate) {
                $session = LiveSession::create([
                    'teacher_id' => Auth::id(),
                    'teaching_group_id' => $group->id,
                    'title' => $lesson->title,
                    'description' => $lesson->description,
                    'scheduled_at' => $nextDate,
                    'status' => LiveSession::STATUS_SCHEDULED,
                ]);

                $lesson->update(['live_session_id' => $session->id, 'status' => 'scheduled']);

                return back()->with('success', 'تمت إضافة الحصة وجدولتها تلقائياً في موعد المجموعة التالي.');
            }
        }

        return back()->with('success', 'تمت إضافة الحصة إلى خطة المجموعة.');
    }

    public function storeGroupSchedule(Request $request, int $id): RedirectResponse
    {
        $group = TeachingGroup::with(['assignment', 'schedules'])->findOrFail($id);
        abort_if($group->assignment->teacher_id !== Auth::id(), 403);

        $data = $request->validate([
            'days' => ['nullable', 'array'],
            'days.*' => ['integer', 'between:0,6'],
            'day_of_week' => ['nullable', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
            'duration_minutes' => ['nullable', 'integer', 'between:15,480'],
            'auto_schedule' => ['nullable', 'boolean'],
        ]);

        $days = !empty($data['days'])
            ? array_unique(array_map('intval', $data['days']))
            : (isset($data['day_of_week']) ? [(int) $data['day_of_week']] : []);

        if (empty($days)) {
            return back()->withErrors(['day_of_week' => 'يرجى اختيار يوم واحد على الأقل للمجموعة.']);
        }

        $startTime = Carbon::createFromFormat('H:i', $data['start_time']);

        if (!empty($data['end_time'])) {
            $endTime = Carbon::createFromFormat('H:i', $data['end_time']);
            $duration = (int) $startTime->diffInMinutes($endTime);
        } elseif (!empty($data['duration_minutes'])) {
            $duration = (int) $data['duration_minutes'];
            $endTime = $startTime->copy()->addMinutes($duration);
        } else {
            $duration = 60;
            $endTime = $startTime->copy()->addMinutes(60);
        }

        if ($duration < 15 || $duration > 480) {
            return back()->withErrors(['end_time' => 'مدة الموعد يجب أن تكون بين 15 دقيقة و8 ساعات.']);
        }

        $startTimeStr = $startTime->format('H:i');
        $endTimeStr = $endTime->format('H:i');
        $dayNames = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
        $createdCount = 0;

        foreach ($days as $day) {
            if ($conflictMsg = $this->findScheduleConflict((int) Auth::id(), $day, $startTimeStr, $endTimeStr, $group->id)) {
                return back()->withErrors(['start_time' => $conflictMsg]);
            }

            $existing = $group->schedules->firstWhere('day_of_week', $day);
            if ($existing) {
                $existing->update([
                    'start_time' => $startTimeStr,
                    'end_time' => $endTimeStr,
                    'duration_minutes' => $duration,
                ]);
            } else {
                $group->schedules()->create([
                    'day_of_week' => $day,
                    'start_time' => $startTimeStr,
                    'end_time' => $endTimeStr,
                    'duration_minutes' => $duration,
                ]);
            }
            $createdCount++;
        }

        $firstSchedule = $group->schedules()->orderBy('day_of_week')->first();
        if ($firstSchedule) {
            $group->update([
                'day_of_week' => $firstSchedule->day_of_week,
                'start_time' => $firstSchedule->start_time,
                'end_time' => $firstSchedule->end_time,
                'duration_minutes' => $firstSchedule->duration_minutes,
            ]);
        }

        // Auto schedule pending lessons and ensure recurring live sessions exist!
        $autoScheduledCount = $this->autoSchedulePendingLessons($group);
        app(AutoScheduleLiveSessions::class)->resyncForGroup($group);

        $msg = "تم حفظ مواعيد المجموعة بنجاح ({$createdCount} أيام).";
        if ($autoScheduledCount > 0) {
            $msg .= " وتمت جدولة {$autoScheduledCount} حصة تلقائياً في المواعيد الجديدة!";
        }

        return back()->with('success', $msg);
    }

    /**
     * Sync exact weekly (day_of_week, start_time, end_time) slots for a group or private group
     * from the color-coded weekly timetable grid (supports both create-add and full edit modes).
     */
    public function syncGroupSchedules(Request $request, int $id): RedirectResponse
    {
        $group = TeachingGroup::with(['assignment', 'schedules'])->findOrFail($id);
        abort_if($group->assignment->teacher_id !== Auth::id(), 403);

        $data = $request->validate([
            'slots' => ['required', 'array', 'min:1', 'max:21'],
            'slots.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'slots.*.start_time' => ['required', 'date_format:H:i'],
            'slots.*.end_time' => ['required', 'date_format:H:i'],
            'replace' => ['nullable', 'boolean'],
        ], [
            'slots.required' => 'يرجى اختيار موعد واحد على الأقل من الجدول.',
            'slots.min' => 'يرجى اختيار موعد واحد على الأقل من الجدول.',
        ]);

        $replace = (bool) ($data['replace'] ?? false);
        $teacherId = (int) Auth::id();
        $normalizedSlots = [];

        foreach ($data['slots'] as $rawSlot) {
            $day = (int) $rawSlot['day_of_week'];
            $start = Carbon::createFromFormat('H:i', $rawSlot['start_time']);
            $end = Carbon::createFromFormat('H:i', $rawSlot['end_time']);

            if ($end->lte($start)) {
                return back()->withErrors(['slots' => 'وقت انتهاء الموعد يجب أن يكون بعد وقت البدء.']);
            }

            $duration = (int) $start->diffInMinutes($end);
            if ($duration < 15 || $duration > 480) {
                return back()->withErrors(['slots' => 'مدة الموعد يجب أن تكون بين 15 دقيقة و8 ساعات.']);
            }

            $startStr = $start->format('H:i');
            $endStr = $end->format('H:i');

            // Check conflict against ALL other teacher schedules (groups, private, free)
            if ($conflictMsg = $this->findScheduleConflict($teacherId, $day, $startStr, $endStr, $group->id)) {
                return back()->withErrors(['slots' => $conflictMsg]);
            }

            // If not replacing, also check against this group's own existing schedules to avoid duplicate overlaps
            if (! $replace) {
                $selfOverlap = $group->schedules->contains(
                    fn ($s) => (int) $s->day_of_week === $day
                        && substr((string) $s->start_time, 0, 5) < $endStr
                        && substr((string) $s->end_time, 0, 5) > $startStr
                );
                if ($selfOverlap) {
                    continue;
                }
            }

            $normalizedSlots[] = [
                'day_of_week' => $day,
                'start_time' => $startStr,
                'end_time' => $endStr,
                'duration_minutes' => $duration,
            ];
        }

        DB::transaction(function () use ($group, $normalizedSlots, $replace): void {
            if ($replace) {
                $group->schedules()->delete();
            }

            foreach ($normalizedSlots as $slot) {
                $group->schedules()->create($slot);
            }

            $firstSchedule = $group->schedules()->orderBy('day_of_week')->orderBy('start_time')->first();
            if ($firstSchedule) {
                $group->update([
                    'day_of_week' => $firstSchedule->day_of_week,
                    'start_time' => $firstSchedule->start_time,
                    'end_time' => $firstSchedule->end_time,
                    'duration_minutes' => $firstSchedule->duration_minutes,
                ]);
            }
        });

        $autoScheduledCount = $this->autoSchedulePendingLessons($group);
        $autoCreatedSessions = app(AutoScheduleLiveSessions::class)->resyncForGroup($group);
        $count = count($normalizedSlots);
        $msg = $replace
            ? "تم تحديث مواعيد «{$group->name}» بنجاح ({$count} موعد)."
            : "تم تأكيد وحفظ مواعيد «{$group->name}» بنجاح ({$count} موعد).";

        if ($autoScheduledCount > 0 || $autoCreatedSessions > 0) {
            $msg .= ' وتمت جدولة الحصص المباشرة القادمة وتجهيز روابطها تلقائياً!';
        }

        return back()->with('success', $msg);
    }

    /**
     * Checks whether a weekly (day_of_week, start_time..end_time) slot conflicts with ANY
     * other group schedule, private group schedule, or active free/private slot of the teacher.
     */
    public function findScheduleConflict(
        int $teacherId,
        int $dayOfWeek,
        string $startTimeStr,
        string $endTimeStr,
        ?int $ignoreGroupId = null,
        ?int $ignoreSlotId = null,
    ): ?string {
        $dayNames = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
        $dayLabel = $dayNames[$dayOfWeek] ?? "يوم {$dayOfWeek}";

        $groupConflict = TeachingGroupSchedule::with('group:id,name,is_private,capacity')
            ->whereHas('group.assignment', fn ($q) => $q->where('teacher_id', $teacherId))
            ->when($ignoreGroupId !== null, fn ($q) => $q->where('teaching_group_id', '!=', $ignoreGroupId))
            ->where('day_of_week', $dayOfWeek)
            ->where('start_time', '<', $endTimeStr)
            ->where('end_time', '>', $startTimeStr)
            ->first();

        if ($groupConflict) {
            $kind = ($groupConflict->group?->is_private || $groupConflict->group?->capacity === 1) ? 'برايفت' : 'مجموعة';
            $name = $groupConflict->group?->name ?? $kind;
            return "الموعد في ({$dayLabel} · {$startTimeStr}) يتعارض مع {$kind} «{$name}» في جدولك.";
        }

        $activeSlots = PrivateSessionSlot::query()
            ->whereHas('assignment', fn ($q) => $q->where('teacher_id', $teacherId))
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', now())
            ->when($ignoreSlotId !== null, fn ($q) => $q->where('id', '!=', $ignoreSlotId))
            ->get();

        foreach ($activeSlots as $slot) {
            $tz = $slot->timezone ?: 'Asia/Qatar';
            $slotStart = Carbon::parse($slot->starts_at)->timezone($tz);
            $slotEnd = Carbon::parse($slot->ends_at)->timezone($tz);

            if ((int) $slotStart->dayOfWeek !== $dayOfWeek) {
                continue;
            }

            $slotStartStr = $slotStart->format('H:i');
            $slotEndStr = $slotEnd->format('H:i');

            if ($slotStartStr < $endTimeStr && $slotEndStr > $startTimeStr) {
                $kind = $slot->is_free_intro ? 'حصة مجانية' : 'حصة برايفت';
                return "الموعد في ({$dayLabel} · {$startTimeStr}) يتعارض مع {$kind} مسجلة مسبقاً في جدولك.";
            }
        }

        return null;
    }

    public function autoScheduleGroupLessons(int $id): RedirectResponse
    {
        $group = TeachingGroup::with(['assignment', 'schedules'])->findOrFail($id);
        abort_if($group->assignment->teacher_id !== Auth::id(), 403);

        if ($group->schedules->isEmpty()) {
            return back()->withErrors(['schedules' => 'يرجى تحديد مواعيد للمجموعة أولاً قبل جدولة الحصص.']);
        }

        $count = $this->autoSchedulePendingLessons($group);

        if ($count === 0) {
            return back()->with('info', 'لا توجد حصص جديدة قيد الانتظار بحاجة إلى جدولة.');
        }

        return back()->with('success', "تمت جدولة {$count} حصة تلقائياً بنجاح وفق مواعيد المجموعة!");
    }

    public function destroyGroupSchedule(int $id): RedirectResponse
    {
        $schedule = TeachingGroupSchedule::with('group.assignment')->findOrFail($id);
        abort_if($schedule->group?->assignment?->teacher_id !== Auth::id(), 403);

        $group = $schedule->group;
        $schedule->delete();

        $first = $group->schedules()->first();
        $group->update($first ? [
            'day_of_week' => $first->day_of_week,
            'start_time' => $first->start_time,
            'end_time' => $first->end_time,
            'duration_minutes' => $first->duration_minutes,
        ] : [
            'day_of_week' => 0,
            'start_time' => '00:00',
            'end_time' => '00:00',
            'duration_minutes' => 0,
        ]);

        app(AutoScheduleLiveSessions::class)->resyncForGroup($group);

        return back()->with('success', 'تم حذف موعد المجموعة.');
    }

    public function scheduleGroupLesson(int $id): RedirectResponse
    {
        return DB::transaction(function () use ($id): RedirectResponse {
            $lesson = TeachingGroupLesson::with(['group.assignment.gradeLevel', 'group.schedules'])
                ->lockForUpdate()
                ->findOrFail($id);
            $group = $lesson->group;

            abort_if($group->assignment->teacher_id !== Auth::id(), 403);
            abort_if($lesson->status !== 'pending', 422, 'هذه الحصة مجدولة بالفعل.');

            $nextLesson = $group->lessons()->where('status', 'pending')->orderBy('position')->first();
            abort_if(! $nextLesson || $nextLesson->id !== $lesson->id, 422, 'يجب جدولة الحصة الموجودة عليها الدور أولاً.');
            abort_if($group->schedules->isEmpty(), 422, 'لا يوجد موعد للمجموعة. أضف موعدًا من جدولك أولًا.');

            $session = LiveSession::create([
                'teacher_id' => Auth::id(),
                'teaching_group_id' => $group->id,
                'title' => $lesson->title,
                'description' => $lesson->description,
                'scheduled_at' => $this->nextGroupOccurrence($group),
                'status' => LiveSession::STATUS_SCHEDULED,
            ]);

            $lesson->update(['live_session_id' => $session->id, 'status' => 'scheduled']);

            return back()->with('success', 'تمت جدولة الحصة المباشرة تلقائيًا في موعد المجموعة التالي.');
        });
    }

    public function redirectGroupLessonSchedule(int $id): RedirectResponse
    {
        $lesson = TeachingGroupLesson::with('group.assignment')->findOrFail($id);
        abort_if($lesson->group->assignment->teacher_id !== Auth::id(), 403);

        return redirect()->route('teacher.teaching-schedule')
            ->with('error', 'الجدولة عملية تأكيد. اضغط «جدولة حصة مباشرة» من خطة المجموعة.');
    }

    public function autoSchedulePendingLessons(TeachingGroup $group): int
    {
        $group->load(['schedules', 'assignment']);
        if ($group->schedules->isEmpty()) {
            return 0;
        }

        $pendingLessons = $group->lessons()
            ->where('status', 'pending')
            ->orderBy('position')
            ->get();

        $count = 0;

        foreach ($pendingLessons as $lesson) {
            $nextDate = $this->nextGroupOccurrence($group);
            if (! $nextDate) {
                break;
            }

            $session = LiveSession::create([
                'teacher_id' => $group->assignment->teacher_id,
                'teaching_group_id' => $group->id,
                'title' => $lesson->title,
                'description' => $lesson->description,
                'scheduled_at' => $nextDate,
                'status' => LiveSession::STATUS_SCHEDULED,
            ]);

            $lesson->update([
                'live_session_id' => $session->id,
                'status' => 'scheduled',
            ]);

            $count++;
        }

        return $count;
    }

    private function nextGroupOccurrence(TeachingGroup $group): ?Carbon
    {
        $group->load(['schedules', 'assignment']);
        if ($group->schedules->isEmpty()) {
            return null;
        }

        $tz = 'Asia/Qatar';
        $latest = LiveSession::where('teaching_group_id', $group->id)
            ->whereIn('status', [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE, LiveSession::STATUS_ENDED])
            ->max('scheduled_at');

        $cursor = $latest
            ? Carbon::parse($latest, 'UTC')->timezone($tz)->addMinute()
            : Carbon::now($tz);
        $candidate = null;

        for ($offset = 0; $offset <= 90; $offset++) {
            $date = $cursor->copy()->startOfDay()->addDays($offset);

            foreach ($group->schedules as $schedule) {
                if ($date->dayOfWeek !== $schedule->day_of_week) {
                    continue;
                }

                $slot = $date->copy()->setTimeFromTimeString($schedule->start_time);

                if (! $slot->greaterThan($cursor)) {
                    continue;
                }

                $hasConflict = LiveSession::query()
                    ->where('teacher_id', $group->assignment->teacher_id)
                    ->whereIn('status', [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE])
                    ->where('scheduled_at', $slot->copy()->utc())
                    ->exists();

                if (! $hasConflict && (! $candidate || $slot->lessThan($candidate))) {
                    $candidate = $slot;
                }
            }

            if ($candidate) {
                break;
            }
        }

        // QA-M5: never schedule beyond the group's academic term.
        $termEnd = $group->term?->ends_on;
        if ($candidate && $termEnd && $candidate->toDateString() > $termEnd->toDateString()) {
            return null;
        }

        return $candidate?->utc();
    }

    public function storePrivateGroup(Request $request, ?int $assignmentId = null): RedirectResponse
    {
        $targetAssignmentId = $assignmentId ?? (int) $request->input('teaching_assignment_id');

        $data = $request->validate([
            'teaching_assignment_id' => ['nullable', 'integer', 'exists:teaching_assignments,id'],
            'days' => ['nullable', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:0,6'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'duration_minutes' => ['nullable', 'integer', 'between:15,480'],
            'slots' => ['nullable', 'array', 'min:1', 'max:21'],
            'slots.*.day_of_week' => ['required_with:slots', 'integer', 'between:0,6'],
            'slots.*.start_time' => ['required_with:slots', 'date_format:H:i'],
            'slots.*.end_time' => ['required_with:slots', 'date_format:H:i'],
            'name' => ['nullable', 'string', 'max:100'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);

        $assignment = TeachingAssignment::where('teacher_id', Auth::id())
            ->where('is_active', true)
            ->findOrFail($targetAssignmentId);

        $dayNames = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
        $slotList = [];

        if (! empty($data['slots'])) {
            foreach ($data['slots'] as $rawSlot) {
                $start = Carbon::createFromFormat('H:i', $rawSlot['start_time']);
                $end = Carbon::createFromFormat('H:i', $rawSlot['end_time']);
                if ($end->lte($start)) {
                    return back()->withErrors(['slots' => 'وقت انتهاء الموعد يجب أن يكون بعد وقت البدء.']);
                }
                $slotList[] = [
                    'day_of_week' => (int) $rawSlot['day_of_week'],
                    'start_time' => $start->format('H:i'),
                    'end_time' => $end->format('H:i'),
                    'duration_minutes' => (int) $start->diffInMinutes($end),
                ];
            }
        } else {
            if (empty($data['days']) || empty($data['start_time'])) {
                return back()->withErrors(['days' => 'يرجى تحديد الأيام والوقت لموعد البرايفيت.']);
            }
            $days = array_values(array_unique(array_map('intval', $data['days'])));
            $startTime = Carbon::createFromFormat('H:i', $data['start_time']);
            $duration = (int) ($data['duration_minutes'] ?? 60);
            $endTime = $startTime->copy()->addMinutes($duration);

            foreach ($days as $day) {
                $slotList[] = [
                    'day_of_week' => $day,
                    'start_time' => $startTime->format('H:i'),
                    'end_time' => $endTime->format('H:i'),
                    'duration_minutes' => $duration,
                ];
            }
        }

        // Check conflicts for teacher across ALL types (groups, private, free)
        foreach ($slotList as $slot) {
            if ($conflictMsg = $this->findScheduleConflict((int) Auth::id(), $slot['day_of_week'], $slot['start_time'], $slot['end_time'])) {
                return back()->withErrors(['start_time' => $conflictMsg]);
            }
        }

        $uniqueDays = array_values(array_unique(array_column($slotList, 'day_of_week')));
        $daysLabels = array_map(fn ($d) => $dayNames[$d] ?? "يوم {$d}", $uniqueDays);
        $defaultName = 'برايفت (' . implode(' و ', $daysLabels) . ')';
        $name = ! empty(trim((string) ($data['name'] ?? ''))) ? trim((string) $data['name']) : $defaultName;

        $term = AcademicTerm::currentOrNext();
        $first = $slotList[0];

        $group = TeachingGroup::create([
            'teaching_assignment_id' => $assignment->id,
            'academic_term_id' => $term?->id,
            'name' => $name,
            'capacity' => 1,
            'is_private' => true,
            'monthly_price' => (int) $assignment->private_monthly_price > 0
                ? (int) $assignment->private_monthly_price
                : TeachingGroup::DEFAULT_MONTHLY_PRICE,
            'currency' => $assignment->currency ?? 'QAR',
            'day_of_week' => $first['day_of_week'],
            'start_time' => $first['start_time'],
            'end_time' => $first['end_time'],
            'duration_minutes' => $first['duration_minutes'],
            'timezone' => $data['timezone'] ?? 'Asia/Qatar',
            'is_active' => true,
            'created_by' => Auth::id(),
        ]);

        foreach ($slotList as $slot) {
            $group->schedules()->create($slot);
        }

        app(AutoScheduleLiveSessions::class)->ensureForGroup($group);

        return back()->with('success', 'تم حفظ ونشر موعد البرايفيت بنجاح (' . implode(' و ', $daysLabels) . ').');
    }

    public function destroyPrivateGroup(int $id): RedirectResponse
    {
        $group = TeachingGroup::with('assignment')->findOrFail($id);
        abort_if($group->assignment->teacher_id !== Auth::id(), 403);
        abort_if(! $group->is_private && $group->capacity > 1, 403);

        if ($group->activeBookings()->exists() || $group->subscriptions()->where('status', 'active')->exists()) {
            return back()->with('error', 'لا يمكن حذف موعد البرايفيت بعد اشتراك طالب فيه.');
        }

        $group->schedules()->delete();
        $group->delete();

        return back()->with('success', 'تم إلغاء موعد البرايفيت بنجاح.');
    }
}

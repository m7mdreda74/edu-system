<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Application\Scheduling\Services\AutoScheduleLiveSessions;
use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Communication\Models\GroupAnnouncement;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Learning\Models\LiveSession;
use App\Domain\Learning\Models\WorksheetSubmission;
use App\Domain\Quiz\Models\QuizAttempt;
use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\SessionBooking;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Scheduling\Models\TeachingGroupSchedule;
use App\Domain\Subscription\Models\Subscription;
use App\Http\Controllers\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const STAGE_NAMES = [
        'primary' => 'المرحلة الابتدائية',
        'preparatory' => 'المرحلة الإعدادية',
        'secondary' => 'المرحلة الثانوية',
    ];

    private const DAY_NAMES = [
        'الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'
    ];

    public function index(): Response
    {
        $teacher = Auth::user();
        $teacherId = (int) $teacher->id;

        // Pure read: recurring sessions are generated at group/schedule
        // creation time and topped up by the auto-schedule cron.

        $assignments = TeachingAssignment::with([
            'subject:id,name,icon',
            'gradeLevel:id,key,name,stage',
            'units:id,teaching_assignment_id,title,order',
            'privateSlots' => fn ($q) => $q->where('status', '!=', 'cancelled')->latest('starts_at')->limit(10),
            'privateSlots.booking.student:id,name,avatar',
            // Counts only: the dashboard cards show numbers, not rosters.
            // (Roster lists live on the groups/students pages.)
            'groups' => fn ($q) => $q->withCount([
                'activeBookings',
                'lessons',
                'lessons as pending_lessons_count' => fn ($l) => $l->where('status', 'pending'),
                'lessons as scheduled_lessons_count' => fn ($l) => $l->where('status', 'scheduled'),
            ])->latest(),
            'groups.schedules' => fn ($q) => $q->orderBy('day_of_week')->orderBy('start_time'),
        ])
            ->where('teacher_id', $teacherId)
            ->where('is_active', true)
            ->get();

        $assignmentIds = $assignments->pluck('id');
        $materialCounts = GroupMaterial::countsByAssignment($assignmentIds);

        // Distinct student ids per group in two queries total, replacing the
        // per-group roster collections (bookings + subscriptions students).
        $allGroupIds = $assignments->flatMap(fn (TeachingAssignment $a) => $a->groups->pluck('id'))->values();
        $studentIdsByGroup = collect();
        if ($allGroupIds->isNotEmpty()) {
            $bookingStudentIds = SessionBooking::query()
                ->where('status', 'confirmed')
                ->whereIn('teaching_group_id', $allGroupIds)
                ->get(['teaching_group_id', 'student_id'])
                ->groupBy('teaching_group_id')
                ->map(fn ($rows) => $rows->pluck('student_id'));
            $subscriptionStudentIds = Subscription::query()
                ->where('status', 'active')
                ->whereIn('teaching_group_id', $allGroupIds)
                ->get(['teaching_group_id', 'student_id'])
                ->groupBy('teaching_group_id')
                ->map(fn ($rows) => $rows->pluck('student_id'));

            foreach ($allGroupIds as $groupId) {
                $studentIdsByGroup->put($groupId, $bookingStudentIds->get($groupId, collect())
                    ->merge($subscriptionStudentIds->get($groupId, collect()))
                    ->filter()
                    ->unique()
                    ->values());
            }
        }
        $pendingGradingCount = WorksheetSubmission::query()
            ->whereNull('graded_at')
            ->whereHas('worksheet.unit.assignment', fn ($query) => $query->where('teacher_id', $teacherId))
            ->count();

        $formattedAssignments = $assignments->map(function (TeachingAssignment $assignment) use ($materialCounts, $studentIdsByGroup) {
            $stageKey = (string) ($assignment->gradeLevel?->stage ?? '');
            $stageName = self::STAGE_NAMES[$stageKey] ?? 'مرحلة دراسية';

            $groups = $assignment->groups->map(function (TeachingGroup $group) use ($materialCounts, $studentIdsByGroup) {
                $studentIds = $studentIdsByGroup->get($group->id, collect());

                $schedules = $group->schedules->map(fn (TeachingGroupSchedule $s) => [
                    'id' => $s->id,
                    'day_of_week' => (int) $s->day_of_week,
                    'day_name' => self::DAY_NAMES[(int) $s->day_of_week] ?? '',
                    'start_time' => (string) $s->start_time,
                    'end_time' => (string) $s->end_time,
                    'start_time_12' => TeachingGroupSchedule::formatTime12($s->start_time),
                    'end_time_12' => TeachingGroupSchedule::formatTime12($s->end_time),
                    'duration_minutes' => (int) $s->duration_minutes,
                ])->values();

                return [
                    'id' => $group->id,
                    'assignment_id' => $group->teaching_assignment_id,
                    'name' => $group->name,
                    'capacity' => (int) $group->capacity,
                    // Same value seatsLeft() computes, from the withCount
                    // aggregate instead of a query per group.
                    'seats_left' => max(0, (int) $group->capacity - (int) $group->active_bookings_count),
                    'monthly_price' => (int) $group->monthly_price,
                    'students_count' => $studentIds->count() ?: (int) $group->active_bookings_count,
                    'student_ids' => $studentIds,
                    // Roster not shipped on the dashboard (not rendered);
                    // kept as an empty list for prop-shape compatibility.
                    'students' => [],
                    'materials_count' => (int) ($materialCounts[$group->teaching_assignment_id] ?? 0),
                    'is_active' => (bool) $group->is_active,
                    'is_private' => (bool) ($group->is_private || $group->capacity === 1),
                    'schedules' => $schedules,
                    'lessons_count' => (int) $group->lessons_count,
                    'pending_lessons_count' => (int) $group->pending_lessons_count,
                    'scheduled_lessons_count' => (int) $group->scheduled_lessons_count,
                ];
            })->values();

            $privateSlots = $assignment->privateSlots->map(function ($slot) {
                $tz = $slot->timezone ?: 'Asia/Qatar';
                $localStart = Carbon::parse($slot->starts_at)->timezone($tz);
                return [
                    'id' => $slot->id,
                    'starts_at' => (string) $slot->starts_at,
                    'ends_at' => (string) $slot->ends_at,
                    'starts_at_formatted' => $localStart->copy()->locale('ar')->translatedFormat('D d M') . ' · ' . TeachingGroupSchedule::formatTime12($localStart->format('H:i')),
                    'is_free_intro' => (bool) $slot->is_free_intro,
                    'status' => (string) $slot->status,
                    'student_name' => $slot->booking?->student?->name,
                ];
            })->values();

            $regularGroupsCount = $groups->where('is_private', false)->count();
            $privateGroupsCount = $groups->where('is_private', true)->count();
            $bookedPrivateSlotsCount = $assignment->privateSlots
                ->filter(fn ($slot) => $slot->status === 'booked' || $slot->booking !== null)
                ->count();

            return [
                'id' => $assignment->id,
                'subject' => [
                    'id' => $assignment->subject?->id,
                    'name' => $assignment->subject?->name ?? 'مادة دراسية',
                    'icon' => $assignment->subject?->icon,
                ],
                'grade' => [
                    'id' => $assignment->gradeLevel?->id,
                    'key' => $assignment->gradeLevel?->key,
                    'name' => $assignment->gradeLevel?->name ?? 'الصف الدراسي',
                ],
                'stage' => [
                    'key' => $stageKey,
                    'name' => $stageName,
                ],
                'accepts_private' => (bool) $assignment->accepts_private,
                'private_monthly_price' => (int) $assignment->private_monthly_price,
                'groups' => $groups,
                'groups_count' => $regularGroupsCount,
                'private_count' => $privateGroupsCount + $bookedPrivateSlotsCount,
                'units' => $assignment->units->map(fn ($u) => [
                    'id' => $u->id,
                    'title' => $u->title,
                    'order' => $u->order,
                ])->values(),
                'units_count' => $assignment->units->count(),
                'lessons_count' => (int) ($materialCounts[$assignment->id] ?? 0),
                'private_slots' => $privateSlots,
            ];
        })->values();

        // Next upcoming live sessions for the teacher (formatted accurately in Asia/Qatar)
        $upcomingSessions = LiveSession::with([
            'teachingGroup.assignment.subject:id,name',
            'teachingGroup.assignment.gradeLevel:id,name',
            'privateSessionSlot.assignment.subject:id,name',
            'privateSessionSlot.assignment.gradeLevel:id,name',
            'privateSessionSlot.booking.student:id,name',
        ])
            ->where('teacher_id', $teacherId)
            ->whereIn('status', [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE])
            ->where('scheduled_at', '>=', Carbon::now()->subHours(2))
            ->orderBy('scheduled_at')
            ->limit(6)
            ->get()
            ->map(function (LiveSession $session): array {
                $group = $session->teachingGroup;
                $slot = $session->privateSessionSlot;
                $assignment = $group?->assignment ?? $slot?->assignment;
                $tz = $group?->timezone ?: $slot?->timezone ?: 'Asia/Qatar';
                $localAt = Carbon::parse($session->scheduled_at)->timezone($tz);

                $isFree = (bool) ($session->is_free || $slot?->is_free_intro);
                $isPrivate = (bool) ($slot !== null || $group?->is_private || $group?->capacity === 1);
                $typeLabel = $isFree ? 'مجانية' : ($isPrivate ? 'برايفت' : 'مجموعة');

                $groupLabel = $group?->name
                    ?? ($slot?->booking?->student?->name ? 'برايفت — ' . $slot->booking->student->name : ($isFree ? 'حصة مجانية' : 'حصة خاصة'));

                $subjectName = $assignment?->subject?->name ?? 'مادة دراسية';
                $gradeName = $assignment?->gradeLevel?->name ?? '';
                $dateFormatted = $localAt->copy()->locale('ar')->translatedFormat('l j F Y');
                $timeFormatted = TeachingGroupSchedule::formatTime12($localAt->format('H:i'));

                return [
                    'id' => $session->id,
                    'title' => $session->title,
                    'scheduled_at' => $session->scheduled_at?->toIso8601String(),
                    'date_formatted' => $dateFormatted,
                    'time_formatted' => $timeFormatted,
                    'scheduled_at_formatted' => "{$dateFormatted} · {$timeFormatted}",
                    'group_name' => $groupLabel,
                    'subject_name' => $subjectName,
                    'grade_name' => $gradeName,
                    'type_label' => $typeLabel,
                    'is_auto' => $session->description === AutoScheduleLiveSessions::AUTO_DESCRIPTION,
                    'status' => $session->status,
                    'room_url' => route('live-sessions.room', $session->id),
                    'can_enter' => $session->entryWindowOpen(),
                ];
            });

        $allGroups = $formattedAssignments->flatMap(fn ($a) => $a['groups'])->values();

        // 5 recent pending submissions awaiting grading
        $pendingSubmissions = WorksheetSubmission::with([
            'student:id,name,email,avatar',
            'worksheet:id,title,type,curriculum_unit_id,max_score',
            'worksheet.unit.assignment.subject:id,name',
            'worksheet.unit.assignment.groups:id,teaching_assignment_id',
        ])
            ->whereNull('graded_at')
            ->whereHas('worksheet.unit.assignment', fn ($query) => $query->where('teacher_id', $teacherId))
            ->latest('submitted_at')
            ->limit(5)
            ->get()
            ->map(function ($s) {
                $group = $s->worksheet?->unit?->assignment?->groups?->first();
                return [
                    'id' => $s->id,
                    'worksheet_id' => $s->worksheet_id,
                    'worksheet_title' => $s->worksheet?->title ?? 'تقييم دراسي',
                    'subject_name' => $s->worksheet?->unit?->assignment?->subject?->name ?? 'مادة',
                    'group_id' => $group?->id,
                    'student_id' => $s->student_id,
                    'student_name' => $s->student?->name ?? 'طالب',
                    'student_avatar' => $s->student?->avatar,
                    'is_late' => (bool) ($s->is_late || $s->isLate()),
                    'submitted_at_formatted' => $s->submitted_at ? Carbon::parse($s->submitted_at)->locale('ar')->diffForHumans() : 'مؤخراً',
                ];
            });

        // Students needing attention (e.g. scored < 50 on recent quizzes)
        $atRiskStudents = QuizAttempt::with([
            'user:id,name,email,avatar',
            'quiz.unit.assignment.subject:id,name',
        ])
            ->whereHas('quiz.unit.assignment', fn ($q) => $q->where('teacher_id', $teacherId))
            ->whereNotNull('submitted_at')
            ->where('score', '<', 50)
            ->latest('submitted_at')
            ->limit(5)
            ->get()
            ->map(fn ($attempt) => [
                'id' => $attempt->id,
                'student_id' => $attempt->user_id,
                'student_name' => $attempt->user?->name ?? 'طالب',
                'student_avatar' => $attempt->user?->avatar,
                'quiz_title' => $attempt->quiz?->title ?? 'اختبار',
                'subject_name' => $attempt->quiz?->unit?->assignment?->subject?->name ?? '',
                'score' => (int) $attempt->score,
                'submitted_at_formatted' => $attempt->submitted_at ? Carbon::parse($attempt->submitted_at)->locale('ar')->diffForHumans() : '',
            ]);

        // Recent student subscriptions & session bookings for this teacher
        $recentSubscriptions = Subscription::with([
            'student:id,name,email,avatar',
            'assignment.subject:id,name',
            'assignment.gradeLevel:id,key,name',
            'teachingGroup.schedules',
            'teachingGroup.assignment.subject:id,name',
            'teachingGroup.assignment.gradeLevel:id,key,name',
        ])
            ->where(function ($query) use ($assignmentIds) {
                $query->whereIn('teaching_assignment_id', $assignmentIds)
                    ->orWhereHas('teachingGroup', fn ($q) => $q->whereIn('teaching_assignment_id', $assignmentIds));
            })
            ->where('status', Subscription::STATUS_ACTIVE)
            ->latest('updated_at')
            ->limit(10)
            ->get();

        $recentBookings = SessionBooking::with([
            'student:id,name,email,avatar',
            'group.schedules',
            'group.assignment.subject:id,name',
            'group.assignment.gradeLevel:id,key,name',
            'privateSlot.assignment.subject:id,name',
            'privateSlot.assignment.gradeLevel:id,key,name',
        ])
            ->where(function ($query) use ($assignmentIds) {
                $query->whereHas('group', fn ($q) => $q->whereIn('teaching_assignment_id', $assignmentIds))
                    ->orWhereHas('privateSlot', fn ($q) => $q->whereIn('teaching_assignment_id', $assignmentIds));
            })
            ->where('status', 'confirmed')
            ->latest('created_at')
            ->limit(10)
            ->get();

        $unifiedEnrollments = collect();

        foreach ($recentSubscriptions as $sub) {
            if (! $sub->student) {
                continue;
            }
            $group = $sub->teachingGroup;
            $isPrivate = (bool) ($sub->type === Subscription::TYPE_PRIVATE || $group?->is_private || $group?->capacity === 1);
            $subjectName = $sub->assignment?->subject?->name ?? $group?->assignment?->subject?->name ?? 'مادة دراسية';
            $gradeName = $sub->assignment?->gradeLevel?->name ?? $group?->assignment?->gradeLevel?->name ?? '';

            $scheduleText = $group ? $group->formattedSchedule() : '';

            $unifiedEnrollments->push([
                'id' => 'sub-' . $sub->id,
                'student_id' => $sub->student->id,
                'student_name' => $sub->student->name,
                'student_email' => $sub->student->email,
                'student_avatar' => $sub->student->avatar,
                'is_private' => $isPrivate,
                'type_label' => $isPrivate ? 'حصة خاصة (برايفت)' : 'مجموعة دراسية',
                'subject_name' => $subjectName,
                'grade_name' => $gradeName,
                'group_name' => $group?->name ?? ($isPrivate ? 'حصة خاصة' : 'مجموعة'),
                'schedule_text' => $scheduleText,
                'enrolled_at' => $sub->updated_at,
                'enrolled_at_formatted' => Carbon::parse($sub->updated_at)->locale('ar')->diffForHumans(),
                'status' => 'نشط ومؤكد',
            ]);
        }

        foreach ($recentBookings as $b) {
            if (! $b->student) {
                continue;
            }
            $group = $b->group;
            $slot = $b->privateSlot;
            $isPrivate = (bool) ($slot !== null || $group?->is_private || $group?->capacity === 1);
            $subjectName = $group?->assignment?->subject?->name ?? $slot?->assignment?->subject?->name ?? 'مادة دراسية';
            $gradeName = $group?->assignment?->gradeLevel?->name ?? $slot?->assignment?->gradeLevel?->name ?? '';

            $scheduleText = '';
            if ($group) {
                $scheduleText = $group->formattedSchedule();
            } elseif ($slot) {
                $slotTz = $slot->timezone ?: 'Asia/Qatar';
                $localSlot = Carbon::parse($slot->starts_at)->timezone($slotTz);
                $scheduleText = $localSlot->copy()->locale('ar')->translatedFormat('l d M') . ' · ' . TeachingGroupSchedule::formatTime12($localSlot->format('H:i'));
            }

            $exists = $unifiedEnrollments->contains(fn ($item) => $item['student_id'] === $b->student_id && $item['group_name'] === ($group?->name ?? 'جلسة خاصة'));
            if ($exists) {
                continue;
            }

            $unifiedEnrollments->push([
                'id' => 'booking-' . $b->id,
                'student_id' => $b->student->id,
                'student_name' => $b->student->name,
                'student_email' => $b->student->email,
                'student_avatar' => $b->student->avatar,
                'is_private' => $isPrivate,
                'type_label' => $slot?->is_free_intro ? 'حصة تجريبية مجانية' : ($isPrivate ? 'حصة خاصة (برايفت)' : 'مجموعة دراسية'),
                'subject_name' => $subjectName,
                'grade_name' => $gradeName,
                'group_name' => $group?->name ?? ($slot?->is_free_intro ? 'تجريبية مجانية' : 'جلسة خاصة'),
                'schedule_text' => $scheduleText,
                'enrolled_at' => $b->created_at,
                'enrolled_at_formatted' => Carbon::parse($b->created_at)->locale('ar')->diffForHumans(),
                'status' => 'مؤكد',
            ]);
        }

        $recentEnrollments = $unifiedEnrollments
            ->sortByDesc('enrolled_at')
            ->values()
            ->take(6);

        // Total group students vs private students for the two enrollment summary cards
        $groupStudentIds = $allGroups
            ->where('is_private', false)
            ->flatMap(fn ($g) => collect($g['student_ids'] ?? []))
            ->filter()
            ->unique();

        $privateGroupStudentIds = $allGroups
            ->where('is_private', true)
            ->flatMap(fn ($g) => collect($g['student_ids'] ?? []));

        $privateSlotIds = $assignmentIds->isNotEmpty()
            ? PrivateSessionSlot::whereIn('teaching_assignment_id', $assignmentIds)->pluck('id')
            : collect();

        $privateBookingStudentIds = $privateSlotIds->isNotEmpty()
            ? SessionBooking::whereIn('private_session_slot_id', $privateSlotIds)
                ->where('status', 'confirmed')
                ->pluck('student_id')
            : collect();

        $privateSubStudentIds = $assignmentIds->isNotEmpty()
            ? Subscription::whereIn('teaching_assignment_id', $assignmentIds)
                ->where('type', Subscription::TYPE_PRIVATE)
                ->where('status', Subscription::STATUS_ACTIVE)
                ->pluck('student_id')
            : collect();

        $privateStudentIds = $privateGroupStudentIds
            ->merge($privateBookingStudentIds)
            ->merge($privateSubStudentIds)
            ->filter()
            ->unique();

        // Latest 5 announcements published by the teacher
        $recentAnnouncements = GroupAnnouncement::query()
            ->where('teacher_id', $teacherId)
            ->with([
                'group:id,name,teaching_assignment_id',
                'group.assignment.subject:id,name',
                'group.assignment.gradeLevel:id,name',
            ])
            ->latest('published_at')
            ->limit(5)
            ->get()
            ->map(fn (GroupAnnouncement $announcement): array => [
                'id' => $announcement->id,
                'title' => $announcement->title,
                'body' => $announcement->body,
                'group_name' => $announcement->group?->name,
                'subject_name' => $announcement->group?->assignment?->subject?->name,
                'grade_name' => $announcement->group?->assignment?->gradeLevel?->name,
                'published_at' => $announcement->published_at?->toIso8601String(),
                'published_at_formatted' => $announcement->published_at
                    ? Carbon::parse($announcement->published_at)->locale('ar')->diffForHumans()
                    : '',
            ])
            ->values();

        return Inertia::render('Teacher/Dashboard', [
            'stats' => [
                'assignments' => $assignments->count(),
                'total_groups' => $allGroups->count(),
                'active_students' => $teacher->activeStudentsCount(),
                'group_students_count' => $groupStudentIds->count(),
                'private_students_count' => $privateStudentIds->count(),
                'lessons' => collect($materialCounts)->sum(),
                'upcoming_sessions_count' => $upcomingSessions->count(),
                'pending_grading' => $pendingGradingCount,
            ],
            'assignments' => $formattedAssignments,
            'groups' => $allGroups,
            'recent_enrollments' => $recentEnrollments,
            'recent_announcements' => $recentAnnouncements,
            'upcoming_sessions' => $upcomingSessions,
            'pending_submissions' => $pendingSubmissions,
            'at_risk_students' => $atRiskStudents,
            'terms' => AcademicTerm::orderBy('starts_on')->get(['id', 'name', 'year_label'])->values(),
        ]);
    }
}

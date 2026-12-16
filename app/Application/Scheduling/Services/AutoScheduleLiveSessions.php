<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Domain\Learning\Models\LiveSession;
use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Scheduling\Models\TeachingGroupSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Automatically ensures upcoming LiveSession records (and therefore live Jitsi
 * room URLs) exist for every active fixed weekly group/private schedule and
 * booked private/free slot — so teachers never have to manually schedule
 * recurring fixed-time classes week after week.
 */
class AutoScheduleLiveSessions
{
    public const DEFAULT_HORIZON_DAYS = 14;

    public const DEFAULT_TIMEZONE = 'Asia/Qatar';

    public const AUTO_DESCRIPTION = 'حصة مجدولة تلقائياً وفق الموعد الأسبوعي الثابت.';

    /**
     * Ensure upcoming sessions exist for all active groups and booked slots of a teacher.
     */
    public function ensureForTeacher(int $teacherId, int $horizonDays = self::DEFAULT_HORIZON_DAYS): int
    {
        $created = 0;

        $groups = TeachingGroup::query()
            ->where('is_active', true)
            ->whereHas('assignment', fn ($q) => $q->where('teacher_id', $teacherId)->where('is_active', true))
            ->with([
                'assignment.subject:id,name',
                'assignment.gradeLevel:id,name',
                'schedules',
            ])
            ->get();

        foreach ($groups as $group) {
            $created += $this->ensureForGroup($group, $horizonDays);
        }

        $bookedSlots = PrivateSessionSlot::query()
            ->where('status', 'booked')
            ->where('starts_at', '>=', now()->subMinutes(15))
            ->whereHas('assignment', fn ($q) => $q->where('teacher_id', $teacherId)->where('is_active', true))
            ->with([
                'assignment.subject:id,name',
                'assignment.gradeLevel:id,name',
                'booking.student:id,name',
            ])
            ->get();

        foreach ($bookedSlots as $slot) {
            if ($this->ensureForBookedSlot($slot)) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Cron top-up: ensure upcoming sessions for every teacher with an active
     * assignment. Replaces the old write-on-read calls in GET controllers;
     * generation at group/schedule creation time remains unchanged.
     */
    public function ensureForAllTeachers(int $horizonDays = self::DEFAULT_HORIZON_DAYS): int
    {
        $teacherIds = DB::table('teaching_assignments')
            ->where('is_active', true)
            ->distinct()
            ->pluck('teacher_id');

        $created = 0;
        foreach ($teacherIds as $teacherId) {
            $created += $this->ensureForTeacher((int) $teacherId, $horizonDays);
        }

        return $created;
    }

    /**
     * Ensure upcoming sessions exist for all active groups a student is enrolled in.
     */
    public function ensureForStudent(int $studentId, int $horizonDays = self::DEFAULT_HORIZON_DAYS): int
    {
        $created = 0;

        $groups = TeachingGroup::query()
            ->where('is_active', true)
            ->where(function ($query) use ($studentId): void {
                $query->whereHas('activeBookings', fn ($q) => $q->where('student_id', $studentId))
                    ->orWhereHas('subscriptions', fn ($q) => $q->where('student_id', $studentId)->active());
            })
            ->with([
                'assignment.subject:id,name',
                'assignment.gradeLevel:id,name',
                'schedules',
            ])
            ->get();

        foreach ($groups as $group) {
            $created += $this->ensureForGroup($group, $horizonDays);
        }

        return $created;
    }

    /**
     * Remove future unstarted auto-scheduled sessions for a group that no longer
     * match its updated weekly schedules, then regenerate upcoming sessions.
     */
    public function resyncForGroup(TeachingGroup $group, int $horizonDays = self::DEFAULT_HORIZON_DAYS): int
    {
        $group->load(['schedules', 'assignment.subject:id,name', 'assignment.gradeLevel:id,name']);
        $tz = $group->timezone ?: self::DEFAULT_TIMEZONE;

        $validKeys = $group->schedules
            ->map(fn (TeachingGroupSchedule $s): string => ((int) $s->day_of_week) . '-' . substr((string) $s->start_time, 0, 5))
            ->all();

        $futureAutoSessions = LiveSession::query()
            ->where('teaching_group_id', $group->id)
            ->where('status', LiveSession::STATUS_SCHEDULED)
            ->whereNull('started_at')
            ->where('scheduled_at', '>', now())
            ->where('description', self::AUTO_DESCRIPTION)
            ->get();

        foreach ($futureAutoSessions as $session) {
            $local = Carbon::parse($session->scheduled_at)->timezone($tz);
            $key = ((int) $local->dayOfWeek) . '-' . $local->format('H:i');
            if (! in_array($key, $validKeys, true)) {
                $session->delete();
            }
        }

        return $this->ensureForGroup($group, $horizonDays);
    }

    /**
     * Idempotently create upcoming LiveSession rows for a single group's fixed schedules.
     */
    public function ensureForGroup(TeachingGroup $group, int $horizonDays = self::DEFAULT_HORIZON_DAYS): int
    {
        if (! $group->is_active) {
            return 0;
        }

        $group->loadMissing(['schedules', 'term', 'assignment.subject:id,name', 'assignment.gradeLevel:id,name']);

        if (! $group->assignment || $group->schedules->isEmpty()) {
            return 0;
        }

        $teacherId = (int) $group->assignment->teacher_id;
        $tz = $group->timezone ?: self::DEFAULT_TIMEZONE;
        $nowTz = Carbon::now($tz);
        $cutoffTz = $nowTz->copy()->subMinutes(15);

        $windowStartUtc = $nowTz->copy()->startOfDay()->utc();
        $windowEndUtc = $nowTz->copy()->startOfDay()->addDays($horizonDays + 1)->utc();

        // Preload existing sessions for this group (any status, so cancelled/ended ones aren't recreated)
        $existingGroupTimestamps = LiveSession::query()
            ->where('teaching_group_id', $group->id)
            ->whereBetween('scheduled_at', [$windowStartUtc, $windowEndUtc])
            ->pluck('scheduled_at')
            ->map(fn ($dt): int => Carbon::parse($dt)->getTimestamp())
            ->flip()
            ->all();

        // Preload active sessions for this teacher to avoid double-booking the exact same minute
        $existingTeacherTimestamps = LiveSession::query()
            ->where('teacher_id', $teacherId)
            ->whereIn('status', [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE])
            ->whereBetween('scheduled_at', [$windowStartUtc, $windowEndUtc])
            ->pluck('scheduled_at')
            ->map(fn ($dt): int => Carbon::parse($dt)->getTimestamp())
            ->flip()
            ->all();

        $created = 0;
        $title = $this->buildGroupSessionTitle($group);

        for ($offset = 0; $offset <= $horizonDays; $offset++) {
            $date = $nowTz->copy()->startOfDay()->addDays($offset);

            foreach ($group->schedules as $schedule) {
                if ((int) $schedule->day_of_week !== (int) $date->dayOfWeek) {
                    continue;
                }

                $startTime = substr((string) $schedule->start_time, 0, 5);
                if (! preg_match('/^\d{2}:\d{2}$/', $startTime)) {
                    continue;
                }
                if ($startTime === '00:00' && (int) ($schedule->duration_minutes ?? 0) === 0) {
                    continue;
                }

                $slotTz = $date->copy()->setTimeFromTimeString($startTime);
                if ($slotTz->lessThanOrEqualTo($cutoffTz)) {
                    continue;
                }
                // QA-M5: never schedule beyond the group's academic term.
                if ($group->term?->ends_on && $date->toDateString() > $group->term->ends_on->toDateString()) {
                    continue;
                }

                $scheduledAtUtc = $slotTz->copy()->utc();
                $ts = $scheduledAtUtc->getTimestamp();

                if (isset($existingGroupTimestamps[$ts]) || isset($existingTeacherTimestamps[$ts])) {
                    continue;
                }

                LiveSession::create([
                    'teacher_id' => $teacherId,
                    'teaching_group_id' => $group->id,
                    'title' => $title,
                    'description' => self::AUTO_DESCRIPTION,
                    'scheduled_at' => $scheduledAtUtc,
                    'status' => LiveSession::STATUS_SCHEDULED,
                    'is_free' => false,
                ]);

                $existingGroupTimestamps[$ts] = true;
                $existingTeacherTimestamps[$ts] = true;
                $created++;
            }
        }

        return $created;
    }

    private function ensureForBookedSlot(PrivateSessionSlot $slot): bool
    {
        if (! $slot->assignment || ! $slot->starts_at) {
            return false;
        }

        $exists = LiveSession::query()
            ->where('private_session_slot_id', $slot->id)
            ->exists();

        if ($exists) {
            return false;
        }

        $subjectName = $slot->assignment->subject?->name ?? 'المادة';
        $studentName = $slot->booking?->student?->name;
        $prefix = $slot->is_free_intro ? 'حصة مجانية' : 'حصة برايفت';
        $title = $studentName
            ? "{$prefix} ({$subjectName}) — {$studentName}"
            : "{$prefix} — {$subjectName}";

        LiveSession::create([
            'teacher_id' => (int) $slot->assignment->teacher_id,
            'private_session_slot_id' => $slot->id,
            'title' => $title,
            'description' => self::AUTO_DESCRIPTION,
            'scheduled_at' => Carbon::parse($slot->starts_at)->utc(),
            'status' => LiveSession::STATUS_SCHEDULED,
            'is_free' => (bool) $slot->is_free_intro,
        ]);

        return true;
    }

    private function buildGroupSessionTitle(TeachingGroup $group): string
    {
        $subjectName = $group->assignment?->subject?->name;
        $prefix = $group->isPrivate() ? 'حصة برايفت' : 'حصة مباشرة';

        return $subjectName
            ? "{$prefix}: {$subjectName} — {$group->name}"
            : "{$prefix} — {$group->name}";
    }
}

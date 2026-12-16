<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Domain\Communication\Notifications\AdminSessionBookingNotification;
use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\SessionBooking;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use App\Notifications\GenericDatabaseNotification;
use App\Support\Notifications\AdminRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;

class SessionBookingService
{
    public function bookGroup(User $student, int $groupId, ?string $notes = null): SessionBooking
    {
        $booking = DB::transaction(function () use ($student, $groupId, $notes): SessionBooking {
            $group = TeachingGroup::with('assignment')->lockForUpdate()->findOrFail($groupId);

            if (! $group->is_active || ! $group->assignment->is_active) {
                throw new LogicException('هذه المجموعة غير متاحة للحجز حاليًا.');
            }

            if (SessionBooking::where('student_id', $student->id)
                ->where('teaching_group_id', $group->id)
                ->where('status', 'confirmed')
                ->exists()) {
                throw new LogicException('أنت محجوز بالفعل في هذه المجموعة.');
            }

            if (! $group->hasCapacity()) {
                throw new LogicException('اكتمل عدد طلاب هذه المجموعة.');
            }

            $overlap = SessionBooking::where('student_id', $student->id)
                ->where('status', 'confirmed')
                ->whereHas('group', function ($query) use ($group) {
                    $query->where('day_of_week', $group->day_of_week)
                        ->where('start_time', '<', $group->end_time)
                        ->where('end_time', '>', $group->start_time);
                })->exists();

            if ($overlap) {
                throw new LogicException('الموعد يتعارض مع مجموعة أخرى محجوزة لك.');
            }

            $group->loadMissing('schedules');
            foreach ($group->schedules as $schedule) {
                $scheduleOverlap = SessionBooking::where('student_id', $student->id)
                    ->where('status', 'confirmed')
                    ->whereHas('group.schedules', function ($query) use ($schedule) {
                        $query->where('day_of_week', $schedule->day_of_week)
                            ->where('start_time', '<', $schedule->end_time)
                            ->where('end_time', '>', $schedule->start_time);
                    })->exists();
                if ($scheduleOverlap) {
                    throw new LogicException('أحد مواعيد المجموعة يتعارض مع مجموعة أخرى محجوزة لك.');
                }
            }

            return SessionBooking::create([
                'student_id' => $student->id,
                'teaching_group_id' => $group->id,
                'status' => 'confirmed',
                'notes' => $notes,
            ]);
        });

        $booking->load([
            'student:id,name',
            'group.assignment.subject:id,name',
            'group.assignment.teacher:id,name',
            'group.schedules',
        ]);
        $this->notifyAdmins($booking);

        $groupTeacher = $booking->group?->assignment?->teacher;
        if ($groupTeacher) {
            $scheduleText = $booking->group->formattedSchedule();
            $subjectName = $booking->group->assignment?->subject?->name ?? 'المادة';
            $isPrivate = $booking->group->is_private || $booking->group->capacity === 1;
            $typeStr = $isPrivate ? 'حصة خاصة (برايفت 1-on-1)' : "مجموعة '{$booking->group->name}'";
            $titleStr = $isPrivate ? 'حجز حصة خاصة (برايفت) 🎯' : 'اشتراك وحجز مقعد في المجموعة 👥';

            $groupTeacher->notifyNow(new GenericDatabaseNotification([
                'title' => $titleStr,
                'message' => "اشترك وحجز معك الطالب '{$student->name}' في {$typeStr} لمادة {$subjectName}" . ($scheduleText ? " - موعد {$scheduleText}" : '') . '.',
                'link' => route('teacher.dashboard'),
            ]));
        }

        return $booking;
    }

    public function bookPrivate(User $student, int $slotId, ?string $notes = null): SessionBooking
    {
        $booking = DB::transaction(function () use ($student, $slotId, $notes): SessionBooking {
            $slot = PrivateSessionSlot::with('assignment')->lockForUpdate()->findOrFail($slotId);

            if (! $slot->isAvailable() || ! $slot->assignment->is_active) {
                throw new LogicException('هذا الموعد الخاص لم يعد متاحًا.');
            }

            $overlap = SessionBooking::where('student_id', $student->id)
                ->where('status', 'confirmed')
                ->whereHas('privateSlot', function ($query) use ($slot) {
                    $query->where('starts_at', '<', $slot->ends_at)
                        ->where('ends_at', '>', $slot->starts_at);
                })->exists();

            if ($overlap) {
                throw new LogicException('الموعد يتعارض مع حجز برايفيت آخر.');
            }

            $booking = SessionBooking::create([
                'student_id' => $student->id,
                'private_session_slot_id' => $slot->id,
                'status' => 'confirmed',
                'notes' => $notes,
            ]);

            $slot->update(['status' => 'booked']);

            return $booking;
        });

        $booking->load([
            'student:id,name',
            'privateSlot.assignment.subject:id,name',
            'privateSlot.assignment.teacher:id,name',
        ]);
        $this->notifyAdmins($booking);

        $privateTeacher = $booking->privateSlot?->assignment?->teacher;
        if ($privateTeacher && $booking->privateSlot) {
            $slotTime = \Illuminate\Support\Carbon::parse($booking->privateSlot->starts_at)->locale('ar')->translatedFormat('l d F · h:i A');
            $subjectName = $booking->privateSlot->assignment?->subject?->name ?? 'المادة';
            $privateTeacher->notifyNow(new GenericDatabaseNotification([
                'title' => 'حجز جلسة خاصة (برايفت) 🎯',
                'message' => "حجز معك الطالب '{$student->name}' جلسة خاصة (برايفت) لمادة {$subjectName} - موعد {$slotTime}.",
                'link' => route('teacher.dashboard'),
            ]));
        }

        return $booking;
    }

    public function bookFreeIntro(User $student, int $slotId): SessionBooking
    {
        $booking = DB::transaction(function () use ($student, $slotId): SessionBooking {
            $slot = PrivateSessionSlot::with([
                'assignment.teacher:id,name,is_active',
                'assignment.gradeLevel:id,key',
            ])->lockForUpdate()->findOrFail($slotId);

            if (
                ! $slot->is_free_intro
                || ! $slot->isAvailable()
                || ! $slot->assignment?->is_active
                || ! $slot->assignment?->teacher?->is_active
            ) {
                throw new LogicException('موعد الحصة المجانية لم يعد متاحًا.');
            }

            if (
                $student->grade_level
                && $slot->assignment->gradeLevel?->key !== $student->grade_level
            ) {
                throw new LogicException('هذه الحصة المجانية ليست مخصصة لصفك الدراسي.');
            }

            $alreadyUsed = SessionBooking::where('student_id', $student->id)
                ->where('status', 'confirmed')
                ->whereHas('privateSlot', fn ($query) => $query->where('is_free_intro', true)
                    ->whereHas('assignment', fn ($assignment) => $assignment
                        ->where('teacher_id', $slot->assignment->teacher_id)))
                ->exists();

            if ($alreadyUsed) {
                throw new LogicException('يمكنك حجز حصة تجريبية مجانية واحدة فقط مع كل مدرس.');
            }

            $booking = SessionBooking::create([
                'student_id' => $student->id,
                'private_session_slot_id' => $slot->id,
                'status' => 'confirmed',
                'booked_at' => now(),
            ]);

            $slot->update(['status' => 'booked']);

            return $booking;
        });

        $booking->load([
            'privateSlot.assignment.subject:id,name',
            'privateSlot.assignment.teacher:id,name',
        ]);

        $slotTime = \Illuminate\Support\Carbon::parse($booking->privateSlot?->starts_at)->locale('ar')->translatedFormat('l d F · h:i A');
        $subjectName = $booking->privateSlot?->assignment?->subject?->name ?? 'المادة';
        $booking->privateSlot?->assignment?->teacher?->notifyNow(new GenericDatabaseNotification([
            'title' => 'حجز حصة تجريبية مجانية 🎁',
            'message' => "حجز معك الطالب '{$student->name}' الحصة التجريبية المجانية لمادة {$subjectName}" . ($slotTime ? " - موعد {$slotTime}" : '') . '.',
            'link' => route('teacher.dashboard'),
        ]));

        return $booking;
    }

    public function cancel(User $student, int $bookingId): void
    {
        DB::transaction(function () use ($student, $bookingId): void {
            $booking = SessionBooking::with('privateSlot')
                ->where('student_id', $student->id)
                ->where('status', 'confirmed')
                ->lockForUpdate()
                ->findOrFail($bookingId);

            $booking->update(['status' => 'cancelled']);
            if ($booking->privateSlot) {
                $booking->privateSlot->update(['status' => 'available']);
            }
        });
    }

    private function notifyAdmins(SessionBooking $booking): void
    {
        // Cached admin list + batched sendNow (no queue worker on serverless).
        Notification::sendNow(AdminRecipients::get(), new AdminSessionBookingNotification($booking));
    }
}

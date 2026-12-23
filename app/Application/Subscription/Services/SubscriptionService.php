<?php

declare(strict_types=1);

namespace App\Application\Subscription\Services;

use App\Domain\Communication\Notifications\AdminSessionBookingNotification;
use App\Domain\Communication\Notifications\StudentSubscribedNotification;
use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\SessionBooking;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\User;
use Illuminate\Support\Carbon;
use App\Support\Notifications\AdminRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;

/**
 * SubscriptionService — Application Layer
 *
 * Owns the rules around a student's monthly access: opening a subscription,
 * activating it once paid, renewing it, and closing it. Knows nothing about
 * HTTP — controllers and the payment service call in.
 */
class SubscriptionService
{
    /**
     * Open a pending subscription to a weekly group.
     *
     * Pending means "seat held, awaiting payment". The seat is only really
     * reserved once payment lands, so capacity is re-checked at activation.
     *
     * @throws LogicException
     */
    public function openForGroup(User $student, TeachingGroup $group, ?Carbon $startsOn = null): Subscription
    {
        return DB::transaction(function () use ($student, $group, $startsOn): Subscription {
            $group->loadMissing('assignment');

            if (! $group->is_active || ! $group->assignment->is_active) {
                throw new LogicException('هذه المجموعة غير متاحة للاشتراك حاليًا.');
            }

            $group->assignment->loadMissing('gradeLevel');
            $this->assertStudentGradeMatchesAssignment($student, $group->assignment);

            if ($student->hasActiveSubscriptionTo($group)) {
                throw new LogicException('أنت مشترك بالفعل في هذه المجموعة.');
            }

            // QA-M5: a zero-capacity or zero-price group is not subscribable.
            if ((int) $group->capacity <= 0 || (int) $group->monthly_price <= 0) {
                throw new LogicException('هذه المجموعة غير متاحة للاشتراك حاليًا.');
            }

            if (! $group->hasCapacity()) {
                throw new LogicException('اكتمل عدد طلاب هذه المجموعة.');
            }

            [$periodStart, $periodEnd] = $this->resolvePeriod($startsOn);

            $existing = Subscription::where('student_id', $student->id)
                ->where('teaching_group_id', $group->id)
                ->whereDate('period_start', $periodStart->toDateString())
                ->first();

            if ($existing) {
                return $existing; // Re-entering checkout for the same month.
            }

            return Subscription::create([
                'student_id' => $student->id,
                'type' => Subscription::TYPE_GROUP,
                'teaching_assignment_id' => $group->teaching_assignment_id,
                'teaching_group_id' => $group->id,
                'monthly_price' => $group->monthly_price,
                'currency' => $group->currency ?? 'QAR',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'status' => Subscription::STATUS_PENDING,
            ]);
        });
    }

    /**
     * Open a pending subscription to a teacher's private tuition.
     *
     * Private slots are scheduled individually but sold monthly, so the
     * subscription hangs off the assignment, not off one slot.
     *
     * @throws LogicException
     */
    public function openForPrivate(User $student, TeachingAssignment $assignment, ?Carbon $startsOn = null): Subscription
    {
        return DB::transaction(function () use ($student, $assignment, $startsOn): Subscription {
            if (! $assignment->is_active || ! $assignment->offersPrivate()) {
                throw new LogicException('الحصص الخاصة غير متاحة مع هذا المعلم حاليًا.');
            }

            $assignment->loadMissing('gradeLevel');
            $this->assertStudentGradeMatchesAssignment($student, $assignment);

            $alreadyActive = Subscription::active()
                ->where('student_id', $student->id)
                ->where('teaching_assignment_id', $assignment->id)
                ->where('type', Subscription::TYPE_PRIVATE)
                ->exists();

            if ($alreadyActive) {
                throw new LogicException('لديك اشتراك حصص خاصة نشط بالفعل مع هذا المعلم.');
            }

            [$periodStart, $periodEnd] = $this->resolvePeriod($startsOn);

            $existing = Subscription::where('student_id', $student->id)
                ->where('teaching_assignment_id', $assignment->id)
                ->where('type', Subscription::TYPE_PRIVATE)
                ->whereDate('period_start', $periodStart->toDateString())
                ->whereIn('status', [Subscription::STATUS_PENDING, Subscription::STATUS_ACTIVE])
                ->first();

            if ($existing) {
                return $existing;
            }

            return Subscription::create([
                'student_id' => $student->id,
                'type' => Subscription::TYPE_PRIVATE,
                'teaching_assignment_id' => $assignment->id,
                'teaching_group_id' => null,
                'monthly_price' => $assignment->private_monthly_price,
                'currency' => $assignment->currency ?? 'QAR',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'status' => Subscription::STATUS_PENDING,
            ]);
        });
    }

    /**
     * Mark a subscription paid and reserve the student's seat.
     * Idempotent — safe to call from a webhook that fires twice.
     */
    public function activate(Subscription $subscription): Subscription
    {
        if ($subscription->status === Subscription::STATUS_ACTIVE) {
            return $subscription;
        }

        $activated = DB::transaction(function () use ($subscription): Subscription {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $locked->loadMissing(['student', 'assignment.gradeLevel']);
            if ($locked->student && $locked->assignment) {
                $this->assertStudentGradeMatchesAssignment($locked->student, $locked->assignment);
            }

            if ($locked->status === Subscription::STATUS_ACTIVE) {
                return $locked;
            }

            if ($locked->teaching_group_id) {
                $group = TeachingGroup::query()->lockForUpdate()->findOrFail($locked->teaching_group_id);
                $alreadyReserved = SessionBooking::where('student_id', $locked->student_id)
                    ->where('teaching_group_id', $group->id)
                    ->where('status', 'confirmed')
                    ->exists();

                if (! $alreadyReserved && ! $group->hasCapacity()) {
                    throw new LogicException('اكتمل عدد طلاب هذه المجموعة قبل تأكيد الدفع.');
                }
            }

            $locked->update([
                'status' => Subscription::STATUS_ACTIVE,
                'cancelled_at' => null,
            ]);

            if ($locked->teaching_group_id) {
                $this->reserveSeat($locked);
            }

            return $locked->fresh();
        });

        if ($activated->teaching_group_id) {
            $booking = SessionBooking::with([
                'student:id,name',
                'group.assignment.subject:id,name',
                'group.assignment.teacher:id,name',
            ])
                ->where('student_id', $activated->student_id)
                ->where('teaching_group_id', $activated->teaching_group_id)
                ->where('status', 'confirmed')
                ->first();

            if ($booking) {
                Notification::sendNow(AdminRecipients::get(), new AdminSessionBookingNotification($booking));
            }
        }

        // Notify the teacher about student enrollment and schedule
        $activated->loadMissing([
            'student',
            'assignment.teacher',
            'assignment.subject',
            'teachingGroup.schedules',
            'teachingGroup.assignment.teacher',
            'teachingGroup.assignment.subject',
        ]);

        $teacher = $activated->assignment?->teacher ?? $activated->teachingGroup?->assignment?->teacher;
        $student = $activated->student;

        if ($teacher && $student) {
            $teacher->notifyNow(new StudentSubscribedNotification($activated, $student));
        }

        return $activated;
    }

    private function assertStudentGradeMatchesAssignment(User $student, TeachingAssignment $assignment): void
    {
        if ($student->isStudent()
            && filled($student->grade_level)
            && $assignment->gradeLevel?->key !== $student->grade_level) {
            throw new LogicException('لا يمكنك الاشتراك إلا في مجموعات صفك الدراسي.');
        }
    }

    /**
     * Extend an active subscription by one month from where it currently ends,
     * so renewing early does not cost the student any days.
     */
    public function renew(Subscription $subscription): Subscription
    {
        return DB::transaction(function () use ($subscription): Subscription {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $locked->loadMissing(['student', 'assignment.gradeLevel']);
            if ($locked->student && $locked->assignment) {
                $this->assertStudentGradeMatchesAssignment($locked->student, $locked->assignment);
            }
            $existing = $this->findExistingRenewal($locked);

            if ($existing) {
                return $existing;
            }

            $currentEnd = $locked->period_end ?? now();
            $newStart = $currentEnd->isFuture() ? $currentEnd->copy() : now()->startOfDay();

            return Subscription::create([
                'student_id' => $locked->student_id,
                'type' => $locked->type,
                'teaching_assignment_id' => $locked->teaching_assignment_id,
                'teaching_group_id' => $locked->teaching_group_id,
                'monthly_price' => $this->currentPriceFor($locked),
                'currency' => $locked->currency,
                'period_start' => $newStart,
                'period_end' => $newStart->copy()->addMonth(),
                'status' => Subscription::STATUS_PENDING,
                'auto_renew' => $locked->auto_renew,
            ]);
        });
    }

    /**
     * Re-opening a notification or double-clicking the renew button must lead
     * to the same checkout rather than creating duplicate billing periods.
     */
    public function findExistingRenewal(Subscription $subscription): ?Subscription
    {
        $currentEnd = $subscription->period_end ?? now();
        $newStart = $currentEnd->isFuture() ? $currentEnd->copy() : now()->startOfDay();

        return Subscription::query()
            ->whereKeyNot($subscription->id)
            ->where('student_id', $subscription->student_id)
            ->where('type', $subscription->type)
            ->where('teaching_assignment_id', $subscription->teaching_assignment_id)
            ->when(
                $subscription->teaching_group_id,
                fn ($query, $groupId) => $query->where('teaching_group_id', $groupId),
                fn ($query) => $query->whereNull('teaching_group_id'),
            )
            ->whereDate('period_start', $newStart->toDateString())
            ->whereIn('status', [Subscription::STATUS_PENDING, Subscription::STATUS_ACTIVE])
            ->oldest('id')
            ->first();
    }

    /** End a subscription early and release its group seat or private slots. */
    public function cancel(Subscription $subscription): void
    {
        DB::transaction(function () use ($subscription): void {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $locked->update([
                'status' => Subscription::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);

            if ($locked->teaching_group_id) {
                SessionBooking::where('student_id', $locked->student_id)
                    ->where('teaching_group_id', $locked->teaching_group_id)
                    ->where('status', 'confirmed')
                    ->update(['status' => 'cancelled']);
            } elseif ($locked->type === Subscription::TYPE_PRIVATE) {
                $this->releasePrivateBookings($locked);
            }
        });
    }

    /**
     * Flip lapsed subscriptions to expired and free their seats.
     * Called from the scheduler.
     */
    public function expireLapsed(): int
    {
        $lapsed = Subscription::where('status', Subscription::STATUS_ACTIVE)
            ->whereDate('period_end', '<', now()->toDateString())
            ->get();

        foreach ($lapsed as $subscription) {
            DB::transaction(function () use ($subscription): void {
                $locked = Subscription::query()->lockForUpdate()->find($subscription->id);

                if (! $locked || $locked->status !== Subscription::STATUS_ACTIVE) {
                    return;
                }

                $locked->update(['status' => Subscription::STATUS_EXPIRED]);

                if ($locked->teaching_group_id) {
                    SessionBooking::where('student_id', $locked->student_id)
                        ->where('teaching_group_id', $locked->teaching_group_id)
                        ->where('status', 'confirmed')
                        ->update(['status' => 'cancelled']);
                } elseif ($locked->type === Subscription::TYPE_PRIVATE) {
                    $this->releasePrivateBookings($locked);
                }
            });
        }

        return $lapsed->count();
    }

    /** Slots a private student can still claim this month. */
    public function availablePrivateSlots(TeachingAssignment $assignment)
    {
        return PrivateSessionSlot::where('teaching_assignment_id', $assignment->id)
            ->where('status', 'available')
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->get();
    }

    // ─── Internals ────────────────────────────────────────────────

    /** @return array{0: Carbon, 1: Carbon} */
    private function resolvePeriod(?Carbon $startsOn): array
    {
        $start = ($startsOn ?? now())->copy()->startOfDay();

        return [$start, $start->copy()->addMonth()];
    }

    /** Prices can change between months; always bill the current one. */
    private function currentPriceFor(Subscription $subscription): int
    {
        if ($subscription->teaching_group_id) {
            return (int) (TeachingGroup::where('id', $subscription->teaching_group_id)->value('monthly_price')
                ?? $subscription->monthly_price);
        }

        return (int) (TeachingAssignment::where('id', $subscription->teaching_assignment_id)->value('private_monthly_price')
            ?? $subscription->monthly_price);
    }

    /** A confirmed booking is what holds the seat in the group. */
    private function reserveSeat(Subscription $subscription): void
    {
        SessionBooking::updateOrCreate(
            [
                'student_id' => $subscription->student_id,
                'teaching_group_id' => $subscription->teaching_group_id,
            ],
            [
                'status' => 'confirmed',
                'booked_at' => now(),
            ],
        );
    }

    /** Release future private appointments when private access ends. */
    private function releasePrivateBookings(Subscription $subscription): void
    {
        $bookings = SessionBooking::query()
            ->where('student_id', $subscription->student_id)
            ->where('status', 'confirmed')
            ->whereNotNull('private_session_slot_id')
            ->whereHas('privateSlot', fn ($query) => $query
                ->where('teaching_assignment_id', $subscription->teaching_assignment_id)
                ->where('is_free_intro', false)
                ->where('starts_at', '>=', now()))
            ->lockForUpdate()
            ->get();

        foreach ($bookings as $booking) {
            $slot = PrivateSessionSlot::query()->lockForUpdate()->find($booking->private_session_slot_id);

            $booking->update(['status' => 'cancelled']);

            if ($slot?->status === 'booked') {
                $slot->update(['status' => 'available']);
            }
        }
    }
}

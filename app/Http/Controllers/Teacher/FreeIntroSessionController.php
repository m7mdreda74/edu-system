<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class FreeIntroSessionController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $timezone = (string) ($request->input('timezone') ?: 'Asia/Qatar');

        // Weekly day+time mode (days & hours only, no dates required from teacher)
        if ($request->has('slots') || $request->has('day_of_week')) {
            $data = $request->validate([
                'teaching_assignment_id' => ['required', 'integer', 'min:1', 'exists:teaching_assignments,id'],
                'slots' => ['nullable', 'array', 'min:1', 'max:21'],
                'slots.*.day_of_week' => ['required_with:slots', 'integer', 'between:0,6'],
                'slots.*.start_time' => ['required_with:slots', 'date_format:H:i'],
                'slots.*.end_time' => ['required_with:slots', 'date_format:H:i'],
                'day_of_week' => ['nullable', 'integer', 'between:0,6'],
                'start_time' => ['nullable', 'date_format:H:i'],
                'end_time' => ['nullable', 'date_format:H:i'],
                'timezone' => ['nullable', 'string', 'timezone'],
            ]);

            $assignment = TeachingAssignment::where('teacher_id', Auth::id())
                ->where('is_active', true)
                ->findOrFail($data['teaching_assignment_id']);

            $rawSlots = ! empty($data['slots'])
                ? $data['slots']
                : [[
                    'day_of_week' => (int) $data['day_of_week'],
                    'start_time' => (string) $data['start_time'],
                    'end_time' => (string) $data['end_time'],
                ]];

            $scheduleController = app(TeachingScheduleController::class);
            $toCreate = [];

            foreach ($rawSlots as $slot) {
                $day = (int) $slot['day_of_week'];
                $startStr = substr((string) $slot['start_time'], 0, 5);
                $endStr = substr((string) $slot['end_time'], 0, 5);

                if ($endStr <= $startStr) {
                    throw ValidationException::withMessages([
                        'slots' => 'وقت انتهاء الحصة يجب أن يكون بعد وقت البدء.',
                    ]);
                }

                if ($conflictMsg = $scheduleController->findScheduleConflict((int) Auth::id(), $day, $startStr, $endStr)) {
                    throw ValidationException::withMessages(['slots' => $conflictMsg]);
                }

                [$startsAtUtc, $endsAtUtc] = $this->nextOccurrenceForDayAndTime($day, $startStr, $endStr, $timezone);
                $toCreate[] = [$startsAtUtc, $endsAtUtc];
            }

            foreach ($toCreate as [$startsAtUtc, $endsAtUtc]) {
                PrivateSessionSlot::create([
                    'teaching_assignment_id' => $assignment->id,
                    'starts_at' => $startsAtUtc,
                    'ends_at' => $endsAtUtc,
                    'timezone' => $timezone,
                    'is_free_intro' => true,
                    'status' => 'available',
                ]);
            }

            $count = count($toCreate);
            return back()->with('success', "تم نشر مواعيد الحصص المجانية بنجاح ({$count} موعد).");
        }

        // Legacy datetime-local mode (backward compatible)
        $data = $request->validate([
            'teaching_assignment_id' => ['required', 'integer', 'min:1', 'exists:teaching_assignments,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);

        $assignment = TeachingAssignment::where('teacher_id', Auth::id())
            ->where('is_active', true)
            ->findOrFail($data['teaching_assignment_id']);

        $startsAt = Carbon::parse($data['starts_at'], $timezone)->utc();
        $endsAt = Carbon::parse($data['ends_at'], $timezone)->utc();

        if ($startsAt->isPast()) {
            throw ValidationException::withMessages([
                'starts_at' => 'موعد الحصة التجريبية يجب أن يكون في المستقبل.',
            ]);
        }

        if ($endsAt->lte($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'وقت انتهاء الحصة يجب أن يكون بعد وقت البدء.',
            ]);
        }

        $duration = $startsAt->diffInMinutes($endsAt);

        if ($duration < 15 || $duration > 180) {
            throw ValidationException::withMessages([
                'ends_at' => 'مدة الحصة المجانية يجب أن تكون بين 15 دقيقة و3 ساعات.',
            ]);
        }

        $localStart = $startsAt->copy()->timezone($timezone);
        $localEnd = $endsAt->copy()->timezone($timezone);
        if ($conflictMsg = app(TeachingScheduleController::class)->findScheduleConflict(
            (int) Auth::id(),
            (int) $localStart->dayOfWeek,
            $localStart->format('H:i'),
            $localEnd->format('H:i'),
        )) {
            throw ValidationException::withMessages([
                'starts_at' => $conflictMsg,
            ]);
        }

        PrivateSessionSlot::create([
            'teaching_assignment_id' => $assignment->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => $timezone,
            'is_free_intro' => true,
            'status' => 'available',
        ]);

        return back()->with('success', 'تم نشر موعد الحصة التجريبية المجانية للطلاب.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $slot = PrivateSessionSlot::with(['assignment', 'booking'])->findOrFail($id);

        abort_unless(
            $slot->is_free_intro && $slot->assignment?->teacher_id === Auth::id(),
            403,
        );

        if ($slot->booking?->status === 'confirmed') {
            return back()->with('error', 'لا يمكن تعديل موعد الحصة المجانية بعد حجزها.');
        }

        $data = $request->validate([
            'day_of_week' => ['required', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);

        $day = (int) $data['day_of_week'];
        $startStr = substr($data['start_time'], 0, 5);
        $endStr = substr($data['end_time'], 0, 5);

        if ($endStr <= $startStr) {
            throw ValidationException::withMessages([
                'end_time' => 'وقت انتهاء الحصة يجب أن يكون بعد وقت البدء.',
            ]);
        }

        if ($conflictMsg = app(TeachingScheduleController::class)->findScheduleConflict(
            (int) Auth::id(),
            $day,
            $startStr,
            $endStr,
            null,
            $slot->id,
        )) {
            throw ValidationException::withMessages(['start_time' => $conflictMsg]);
        }

        $timezone = $data['timezone'] ?? ($slot->timezone ?: 'Asia/Qatar');
        [$startsAtUtc, $endsAtUtc] = $this->nextOccurrenceForDayAndTime($day, $startStr, $endStr, $timezone);

        $slot->update([
            'starts_at' => $startsAtUtc,
            'ends_at' => $endsAtUtc,
            'timezone' => $timezone,
        ]);

        return back()->with('success', 'تم تعديل موعد الحصة المجانية بنجاح.');
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function nextOccurrenceForDayAndTime(int $dayOfWeek, string $startTime, string $endTime, string $timezone): array
    {
        $now = Carbon::now($timezone);
        $candidate = $now->copy()->startOfDay()->setTimeFromTimeString($startTime);

        $daysAhead = ($dayOfWeek - (int) $now->dayOfWeek + 7) % 7;
        $candidate->addDays($daysAhead);

        if ($candidate->lessThanOrEqualTo($now)) {
            $candidate->addWeek();
        }

        $endCandidate = $candidate->copy()->setTimeFromTimeString($endTime);

        return [$candidate->utc(), $endCandidate->utc()];
    }

    public function destroy(int $id): RedirectResponse
    {
        $slot = PrivateSessionSlot::with(['assignment', 'booking'])->findOrFail($id);

        abort_unless(
            $slot->is_free_intro && $slot->assignment?->teacher_id === Auth::id(),
            403,
        );

        if ($slot->booking?->status === 'confirmed') {
            return back()->with('error', 'لا يمكن إلغاء الحصة المجانية بعد حجزها. تواصل مع الطالب وحدد حصة تعويضية.');
        }

        $slot->update(['status' => 'cancelled']);

        return back()->with('success', 'تم إلغاء الموعد المجاني.');
    }

    public function storePrivate(Request $request): RedirectResponse
    {
        if ($request->has('days')) {
            return app(\App\Http\Controllers\Teacher\TeachingScheduleController::class)->storePrivateGroup($request);
        }

        $data = $this->validatedSlot($request);
        $assignment = TeachingAssignment::where('teacher_id', Auth::id())
            ->where('is_active', true)
            ->findOrFail($data['teaching_assignment_id']);

        abort_unless($assignment->offersPrivate(), 422, 'الحصص البرايفيت غير مفعلة لهذا الصف.');

        [$startsAt, $endsAt] = $this->slotTimes($data, 'مدة حصة البرايفيت يجب أن تكون بين 15 دقيقة و8 ساعات.', 480);
        $this->assertNoOverlap($startsAt, $endsAt);

        $timezone = $data['timezone'] ?? 'Asia/Qatar';

        PrivateSessionSlot::create([
            'teaching_assignment_id' => $assignment->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => $timezone,
            'is_free_intro' => false,
            'status' => 'available',
        ]);

        return back()->with('success', 'تم نشر موعد البرايفيت وأصبح متاحًا لطالب واحد فقط.');
    }

    public function destroyPrivate(int $id): RedirectResponse
    {
        $slot = PrivateSessionSlot::with(['assignment', 'booking'])->findOrFail($id);

        abort_unless(! $slot->is_free_intro && $slot->assignment?->teacher_id === Auth::id(), 403);

        if ($slot->booking?->status === 'confirmed') {
            return back()->with('error', 'لا يمكن إلغاء موعد برايفيت بعد حجزه.');
        }

        $slot->update(['status' => 'cancelled']);

        return back()->with('success', 'تم إلغاء موعد البرايفيت.');
    }

    /** @return array<string, mixed> */
    private function validatedSlot(Request $request): array
    {
        return $request->validate([
            'teaching_assignment_id' => ['required', 'integer', 'min:1', 'exists:teaching_assignments,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'timezone' => ['nullable', 'string', 'timezone'],
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function slotTimes(array $data, string $message, int $maximumMinutes): array
    {
        $timezone = $data['timezone'] ?? 'Asia/Qatar';
        $startsAt = Carbon::parse($data['starts_at'], $timezone)->utc();
        $endsAt = Carbon::parse($data['ends_at'], $timezone)->utc();

        if ($startsAt->isPast()) {
            throw ValidationException::withMessages([
                'starts_at' => 'موعد الحصة يجب أن يكون في المستقبل.',
            ]);
        }

        if ($endsAt->lte($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'وقت انتهاء الحصة يجب أن يكون بعد وقت البدء.',
            ]);
        }

        $duration = $startsAt->diffInMinutes($endsAt);

        if ($duration < 15 || $duration > $maximumMinutes) {
            throw ValidationException::withMessages(['ends_at' => $message]);
        }

        return [$startsAt, $endsAt];
    }

    private function assertNoOverlap(Carbon $startsAt, Carbon $endsAt): void
    {
        $overlap = PrivateSessionSlot::whereHas(
            'assignment',
            fn ($query) => $query->where('teacher_id', Auth::id()),
        )
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages([
                'starts_at' => 'هذا الموعد يتعارض مع حصة فردية أخرى في جدولك.',
            ]);
        }
    }
}

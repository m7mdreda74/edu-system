<?php

declare(strict_types=1);

namespace App\Application\Learning\Services;

use App\Application\User\Services\ParentStudentLinkService;
use App\Domain\Communication\Notifications\LiveSessionReminderNotification;
use App\Domain\Learning\Models\LiveSession;
use App\Domain\Scheduling\Models\SessionBooking;
use App\Domain\User\Models\ParentStudentLink;
use App\Domain\User\Models\User;
use App\Support\Notifications\NotificationAlertKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class LiveSessionReminderService
{
    public function __construct(
        private readonly ?ParentStudentLinkService $parentStudentLinks = null,
    ) {}

    /** Notify every confirmed student once when their class enters the next 24 hours. */
    public function sendDueReminders(?Carbon $now = null): int
    {
        $now ??= now();
        $sent = 0;

        LiveSession::query()
            ->with([
                'teachingGroup.assignment.subject:id,name',
                'privateSessionSlot.assignment.subject:id,name',
            ])
            ->where('status', LiveSession::STATUS_SCHEDULED)
            ->where('scheduled_at', '>', $now)
            ->where('scheduled_at', '<=', $now->copy()->addHours(24))
            ->orderBy('id')
            ->chunkById(100, function ($sessions) use (&$sent, $now): void {
                $studentIdsBySession = $this->eligibleStudentIdsBySession($sessions);
                $allStudentIds = $studentIdsBySession->flatten()->unique()->values();
                $students = User::query()->whereIn('id', $allStudentIds)->get()->keyBy('id');

                // One batched dedupe lookup for AcademicAlertService's
                // upcoming-class alerts instead of a JSON query per student.
                $alertKeys = [];
                foreach ($sessions as $session) {
                    foreach ($studentIdsBySession->get($session->id, collect()) as $studentId) {
                        $alertKeys[] = AcademicAlertService::upcomingClassAlertKey($session->id, (int) $studentId);
                    }
                }
                $alreadyAlerted = $this->existingAlertKeys($alertKeys);

                foreach ($sessions as $session) {
                    foreach ($studentIdsBySession->get($session->id, collect()) as $studentId) {
                        $student = $students->get($studentId);
                        if ($student && $this->notifyOnce($session, $student, $now, $alreadyAlerted)) {
                            $sent++;
                        }
                    }
                }
            });

        return $sent;
    }

    /**
     * Send 30-minute advance reminders to teacher, students, and parents.
     *
     * Batched per chunk: eligible students, linked parents, and already-sent
     * alert keys are each loaded once per 100 sessions instead of per
     * recipient. Delivery is sendNow because queued notifications never
     * arrive without a queue worker (serverless) and these are time-critical.
     */
    public function sendThirtyMinuteReminders(?Carbon $now = null): int
    {
        $now ??= now();
        $sent = 0;

        LiveSession::query()
            ->with([
                'teacher:id,name,email',
                'teachingGroup.assignment.subject:id,name',
                'privateSessionSlot.assignment.subject:id,name',
            ])
            ->where('status', LiveSession::STATUS_SCHEDULED)
            ->where('scheduled_at', '>', $now)
            ->where('scheduled_at', '<=', $now->copy()->addMinutes(30))
            ->orderBy('id')
            ->chunkById(100, function ($sessions) use (&$sent): void {
                $studentIdsBySession = $this->eligibleStudentIdsBySession($sessions);
                $allStudentIds = $studentIdsBySession->flatten()->unique()->values();
                $students = User::query()->whereIn('id', $allStudentIds)->get()->keyBy('id');

                $parentsByStudent = ParentStudentLink::query()
                    ->with('parent:id,name')
                    ->whereIn('student_user_id', $allStudentIds)
                    ->whereNotNull('verified_at')
                    ->get()
                    ->groupBy('student_user_id')
                    ->map(fn ($links) => $links->pluck('parent')->filter()->unique('id')->values());

                // Candidate alert keys for every recipient in this chunk.
                $candidateKeys = [];
                foreach ($sessions as $session) {
                    if ($session->teacher) {
                        $candidateKeys[] = 'live_session_30m:teacher:'.$session->id.':'.$session->teacher->id;
                    }
                    foreach ($studentIdsBySession->get($session->id, collect()) as $studentId) {
                        $candidateKeys[] = 'live_session_30m:student:'.$session->id.':'.$studentId;
                        foreach ($parentsByStudent->get($studentId, collect()) as $parent) {
                            $candidateKeys[] = 'live_session_30m:parent:'.$session->id.':'.$parent->id.':'.$studentId;
                        }
                    }
                }
                $alreadySent = $this->existingAlertKeys($candidateKeys);

                // Cache::add remains the cross-run race guard; the batched
                // notification lookup covers cache flushes.
                $claim = function (string $key) use ($alreadySent): bool {
                    return ! $alreadySent->has($key) && Cache::add($key, 1, 86400);
                };

                foreach ($sessions as $session) {
                    if ($session->teacher
                        && $claim('live_session_30m:teacher:'.$session->id.':'.$session->teacher->id)) {
                        $session->teacher->notifyNow(new LiveSessionReminderNotification(
                            $session,
                            'teacher',
                            null,
                            30,
                        ));
                        $sent++;
                    }

                    foreach ($studentIdsBySession->get($session->id, collect()) as $studentId) {
                        $student = $students->get($studentId);
                        if (! $student) {
                            continue;
                        }

                        if ($claim('live_session_30m:student:'.$session->id.':'.$student->id)) {
                            $student->notifyNow(new LiveSessionReminderNotification(
                                $session,
                                'student',
                                $student,
                                30,
                            ));
                            $sent++;
                        }

                        foreach ($parentsByStudent->get($student->id, collect()) as $parent) {
                            if ($claim('live_session_30m:parent:'.$session->id.':'.$parent->id.':'.$student->id)) {
                                $parent->notifyNow(new LiveSessionReminderNotification(
                                    $session,
                                    'parent',
                                    $student,
                                    30,
                                ));
                                $sent++;
                            }
                        }
                    }
                }
            });

        return $sent;
    }

    /**
     * Eligible (confirmed-booking) student ids for a chunk of sessions in
     * one query, keyed by session id.
     *
     * @param  \Illuminate\Support\Collection<int, LiveSession>  $sessions
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, int>>
     */
    private function eligibleStudentIdsBySession($sessions)
    {
        $groupIds = $sessions->pluck('teaching_group_id')->filter()->unique()->values();
        $slotIds = $sessions->pluck('private_session_slot_id')->filter()->unique()->values();

        $bookings = SessionBooking::query()
            ->where('status', 'confirmed')
            ->where(function ($query) use ($groupIds, $slotIds): void {
                $query->whereIn('teaching_group_id', $groupIds)
                    ->orWhereIn('private_session_slot_id', $slotIds);
            })
            ->get(['teaching_group_id', 'private_session_slot_id', 'student_id']);

        $byGroup = $bookings->whereNotNull('teaching_group_id')
            ->groupBy('teaching_group_id')
            ->map(fn ($rows) => $rows->pluck('student_id')->unique()->values());
        $bySlot = $bookings->whereNotNull('private_session_slot_id')
            ->groupBy('private_session_slot_id')
            ->map(fn ($rows) => $rows->pluck('student_id')->unique()->values());

        return $sessions->mapWithKeys(function (LiveSession $session) use ($byGroup, $bySlot): array {
            $ids = collect();
            if ($session->teaching_group_id) {
                $ids = $ids->merge($byGroup->get($session->teaching_group_id, collect()));
            }
            if ($session->private_session_slot_id) {
                $ids = $ids->merge($bySlot->get($session->private_session_slot_id, collect()));
            }

            return [$session->id => $ids->unique()->values()];
        });
    }

    /**
     * Which of these alert keys already exist as notifications, in one
     * query. (The live_session_reminders table only covers the 24h student
     * reminder, so 30m teacher/parent dedupe still checks notifications,
     * but batched instead of one JSON query per recipient.)
     *
     * @param  array<int, string>  $keys
     * @return \Illuminate\Support\Collection<string, int> flipped set
     */
    private function existingAlertKeys(array $keys)
    {
        if ($keys === []) {
            return collect();
        }

        return NotificationAlertKey::whereIn(DB::table('notifications'), $keys)
            ->pluck('data')
            ->map(fn ($data) => json_decode((string) $data, true)['alert_key'] ?? null)
            ->filter()
            ->flip();
    }

    /** @param  \Illuminate\Support\Collection<string, int>  $alreadyAlerted  flipped alert_key set */
    private function notifyOnce(LiveSession $session, User $student, Carbon $now, $alreadyAlerted): bool
    {
        return DB::transaction(function () use ($session, $student, $now, $alreadyAlerted): bool {
            $inserted = DB::table('live_session_reminders')->insertOrIgnore([
                'live_session_id' => $session->id,
                'student_id' => $student->id,
                'sent_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted !== 1) {
                return false;
            }

            // AcademicAlertService may have delivered the same class alert to
            // this student already. Keep the durable reminder marker, but do
            // not create a second database notification.
            if ($alreadyAlerted->has(AcademicAlertService::upcomingClassAlertKey($session->id, $student->id))) {
                return false;
            }

            $student->notifyNow(new LiveSessionReminderNotification($session));

            return true;
        });
    }
}

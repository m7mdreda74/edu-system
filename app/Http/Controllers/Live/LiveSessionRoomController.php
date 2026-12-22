<?php

declare(strict_types=1);

namespace App\Http\Controllers\Live;

use App\Application\Learning\Services\JitsiMeetingTokenService;
use App\Application\Learning\Services\MissedLiveSessionService;
use App\Application\User\Services\ParentStudentLinkService;
use App\Domain\Communication\Notifications\StudentLiveSessionActivityNotification;
use App\Domain\Learning\Models\LiveSession;
use App\Domain\Learning\Models\LiveSessionAttendee;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LiveSessionRoomController extends Controller
{
    public function __construct(
        private readonly JitsiMeetingTokenService $jitsiTokens,
        private readonly ParentStudentLinkService $parentStudentLinks,
    ) {}

    public function show(int $id): Response
    {
        $session = LiveSession::with([
            'teacher:id,name',
            'teachingGroup',
            'teachingGroup.assignment.subject:id,name',
            'privateSessionSlot',
        ])->findOrFail($id);

        /** @var User $user */
        $user = Auth::user();
        $isTeacher = $this->authorizeRoom($session, $user);
        $roomName = $this->roomName($session);
        if (strtolower(trim((string) config('services.jitsi.domain'))) === '8x8.vc') {
            $roomName = trim((string) config('services.jitsi.app_id')).'/'.$roomName;
        }
        $domain = $this->jitsiDomain();
        $host = strtolower(rtrim(explode(':', $domain, 2)[0], '.'));
        $whiteboard = $this->whiteboardConfig($domain);

        // H8: fail closed in production — a public anonymous deployment
        // (or require_auth=false misconfiguration) must never serve minors'
        // classes. Local/testing keeps the anonymous convenience.
        $publicHosts = ['meet.jit.si', 'meet.element.io', ''];
        if (app()->environment('production')) {
            abort_unless(
                (bool) config('services.jitsi.require_auth', false)
                    && ! in_array($host, $publicHosts, true)
                    && $this->jitsiTokens->isConfigured(),
                503,
                'خدمة الحصص المباشرة غير مهيأة بشكل آمن حالياً. تواصل مع الإدارة.',
            );
        } else {
            abort_unless(
                ! (bool) config('services.jitsi.require_auth', false)
                    || (! in_array($host, $publicHosts, true) && $this->jitsiTokens->isConfigured()),
                503,
                'Jitsi must use a private token-authenticated deployment.',
            );
        }

        return Inertia::render('Live/LiveSessionRoom', [
            'session' => $session,
            'startedAt' => $session->started_at?->toIso8601String(),
            'roomName' => $roomName,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'isTeacher' => $isTeacher,
            ],
            'jitsi' => [
                'domain' => $domain,
                // JaaS rooms live under the tenant: 8x8.vc/<appId>/<room>,
                // and its external_api.js is served from the tenant path.
                'script_url' => $host === '8x8.vc'
                    ? 'https://8x8.vc/'.trim((string) config('services.jitsi.app_id')).'/external_api.js'
                    : null,
                'jwt' => $this->jitsiTokens->issue($user, $isTeacher, $roomName, $domain),
                'whiteboard' => $whiteboard,
                'recording' => [
                    'enabled' => (bool) config('services.jitsi.recording.enabled', true),
                    'mode' => 'file',
                    // Every teacher-led room records server-side automatically;
                    // the browser only receives the finished hosted link.
                    'auto_start' => (bool) config('services.jitsi.recording.auto_start', true),
                ],
            ],
        ]);
    }

    public function joinAttendance(int $id): JsonResponse
    {
        $session = LiveSession::with([
            'teachingGroup',
            'privateSessionSlot',
        ])->findOrFail($id);

        /** @var User $user */
        $user = Auth::user();
        $this->authorizeStudentAttendance($session, $user, true);

        $attendee = LiveSessionAttendee::query()
            ->where('live_session_id', $session->id)
            ->where('user_id', $user->id)
            ->whereNull('left_at')
            ->latest('joined_at')
            ->first();

        if (! $attendee) {
            $attendee = LiveSessionAttendee::create([
                'live_session_id'   => $session->id,
                'user_id'           => $user->id,
                'joined_at'         => now(),
                'last_heartbeat_at' => now(),
            ]);

            $this->parentStudentLinks->notifyLinkedParents(
                $user,
                new StudentLiveSessionActivityNotification(
                    $session,
                    $user,
                    StudentLiveSessionActivityNotification::ACTIVITY_JOINED,
                ),
            );
        } else {
            $attendee->update(['last_heartbeat_at' => now()]);
        }

        return response()->json([
            'joined' => true,
            'attendee_id' => $attendee->id,
        ]);
    }

    public function heartbeatAttendance(int $id): JsonResponse
    {
        $session = LiveSession::with([
            'teachingGroup',
            'privateSessionSlot',
        ])->findOrFail($id);

        /** @var User $user */
        $user = Auth::user();
        $this->authorizeStudentAttendance($session, $user, true);

        $attendee = LiveSessionAttendee::query()
            ->where('live_session_id', $session->id)
            ->where('user_id', $user->id)
            ->whereNull('left_at')
            ->latest('joined_at')
            ->first();

        if ($attendee) {
            $attendee->update(['last_heartbeat_at' => now()]);
        }

        return response()->json(['alive' => true]);
    }

    public function leaveAttendance(int $id): JsonResponse
    {
        $session = LiveSession::with([
            'teachingGroup',
            'privateSessionSlot',
        ])->findOrFail($id);

        /** @var User $user */
        $user = Auth::user();
        $this->authorizeStudentAttendance($session, $user, false);

        $attendee = LiveSessionAttendee::query()
            ->where('live_session_id', $session->id)
            ->where('user_id', $user->id)
            ->whereNull('left_at')
            ->latest('joined_at')
            ->first();

        if ($attendee) {
            $now = now();
            $attendee->update([
                'left_at'           => $now,
                'last_heartbeat_at' => $now,
            ]);

            $this->parentStudentLinks->notifyLinkedParents(
                $user,
                new StudentLiveSessionActivityNotification(
                    $session,
                    $user,
                    StudentLiveSessionActivityNotification::ACTIVITY_LEFT,
                ),
            );
        }

        return response()->json(['left' => true]);
    }

    /**
     * Jitsi needs a collaboration backend in addition to the feature flag.
     * The public meet.jit.si deployment exposes that backend on its own host;
     * self-hosted deployments must provide their public proxy URL explicitly.
     *
     * @return array{enabled: bool, collabServerBaseUrl: string|null, userLimit: int}
     */
    private function whiteboardConfig(string $domain): array
    {
        $collabServerBaseUrl = trim((string) config('services.jitsi.whiteboard.collab_server_base_url'));
        $host = strtolower(rtrim(explode(':', $domain, 2)[0], '.'));

        if ($collabServerBaseUrl === '' && $host === 'meet.jit.si') {
            $collabServerBaseUrl = 'https://meet.jit.si';
        }

        return [
            'enabled' => (bool) config('services.jitsi.whiteboard.enabled', true)
                && $collabServerBaseUrl !== '',
            'collabServerBaseUrl' => $collabServerBaseUrl !== ''
                ? rtrim($collabServerBaseUrl, '/')
                : null,
            'userLimit' => max(1, (int) config('services.jitsi.whiteboard.user_limit', 30)),
        ];
    }

    /**
     * @return bool True when the current user is the session teacher.
     */
    private function authorizeRoom(LiveSession $session, User $user): bool
    {
        if ($session->isOverdueUnstarted()) {
            app(MissedLiveSessionService::class)->cancelIfOverdue($session);
            $session->refresh();
        }

        abort_if($session->status === LiveSession::STATUS_CANCELLED, 403, 'تم إلغاء هذه الحصة.');

        $isTeacher = $session->teacher_id === $user->id;

        abort_unless(
            in_array($session->status, [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE], true),
            403,
            'لا يمكن فتح حصة انتهت.',
        );
        $this->assertEntryWindowOpen($session);

        if ($isTeacher) {
            return true;
        }

        abort_unless($this->studentMayJoin($session, $user), 403, 'غير مصرح لك بدخول هذه الحصة.');

        return false;
    }

    private function assertEntryWindowOpen(LiveSession $session): void
    {
        if ($session->entryWindowOpen()) {
            return;
        }

        abort_if(
            $session->scheduled_at !== null && now()->lessThan($session->scheduled_at),
            403,
            'لم يحن موعد الحصة بعد. يُفتح الدخول في موعد الحصة.',
        );

        abort(403, 'انتهت نافذة دخول هذه الحصة. لا يُفتح الدخول إلا بحصة تعويضية جديدة.');
    }

    private function authorizeStudentAttendance(LiveSession $session, User $user, bool $joining): void
    {
        if ($session->isOverdueUnstarted()) {
            app(MissedLiveSessionService::class)->cancelIfOverdue($session);
            $session->refresh();
        }

        abort_if($session->teacher_id === $user->id || ! $user->hasRole('student'), 403, 'غير مصرح لك بتسجيل حضور هذه الحصة.');
        abort_if($session->status === LiveSession::STATUS_CANCELLED, 403, 'تم إلغاء هذه الحصة.');
        if ($joining) {
            abort_unless(
                in_array($session->status, [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE], true),
                403,
                'لا يمكن دخول حصة انتهت.',
            );
            $this->assertEntryWindowOpen($session);
        } else {
            abort_unless(
                in_array($session->status, [LiveSession::STATUS_SCHEDULED, LiveSession::STATUS_LIVE, LiveSession::STATUS_ENDED], true),
                403,
                'لا يمكن تسجيل الخروج من هذه الحصة الآن.',
            );
        }
        abort_unless($this->studentMayJoin($session, $user), 403, 'غير مصرح لك بهذه الحصة.');
    }

    /**
     * Entry requires a confirmed booking for the session's group or private
     * slot — or an active subscription covering the group.
     */
    private function studentMayJoin(LiveSession $session, User $user): bool
    {
        if ($session->is_free && $user->hasRole('student')) {
            if ($session->private_session_slot_id) {
                return $session->privateSessionSlot?->booking()
                    ->where('student_id', $user->id)
                    ->where('status', 'confirmed')
                    ->exists() ?? false;
            }

            return true;
        }

        if ($session->teaching_group_id) {
            $group = $session->teachingGroup;
            if (! $group) {
                return false;
            }

            $hasActiveSubToGroup = $user->hasActiveSubscriptionTo($group);

            // Active subscription covering this specific group grants entry.
            if ($hasActiveSubToGroup) {
                return true;
            }

            // Confirmed booking for this group grants entry, provided the student
            // does not actively belong exclusively to a different group.
            $hasSeat = $group->activeBookings()
                ->where('student_id', $user->id)
                ->exists();

            if ($hasSeat) {
                $hasOtherActiveGroupSub = $user->subscriptions()
                    ->active()
                    ->whereNotNull('teaching_group_id')
                    ->where('teaching_group_id', '!=', $group->id)
                    ->exists();

                if ($hasOtherActiveGroupSub && ! $hasActiveSubToGroup) {
                    return false;
                }

                return true;
            }

            return false;
        }

        if ($session->private_session_slot_id) {
            return $session->privateSessionSlot?->booking()
                ->where('student_id', $user->id)
                ->where('status', 'confirmed')
                ->exists() ?? false;
        }

        return false;
    }

    private function roomName(LiveSession $session): string
    {
        $fingerprint = substr(hash_hmac('sha256', (string) $session->id, (string) config('app.key')), 0, 24);

        return "altafawwuq-{$session->id}-{$fingerprint}";
    }

    private function jitsiDomain(): string
    {
        $domain = trim((string) config('services.jitsi.domain', 'meet.jit.si'));
        $domain = preg_replace('#^https?://#i', '', $domain) ?? '';
        $domain = trim($domain, '/');

        abort_unless(
            preg_match('/^[a-z0-9.-]+(?::[0-9]+)?$/i', $domain) === 1,
            500,
            'إعداد Jitsi غير صالح.',
        );

        return $domain;
    }
}

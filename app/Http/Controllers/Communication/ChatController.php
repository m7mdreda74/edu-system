<?php

declare(strict_types=1);

namespace App\Http\Controllers\Communication;

use App\Domain\Communication\Models\ChatMessage;
use App\Domain\Communication\Models\Conversation;
use App\Domain\Communication\Notifications\NewChatMessageNotification;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\PrivateLessonRequest;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\ParentStudentLink;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Threads are scoped to a teaching assignment — one conversation per
 * student ↔ teacher ↔ subject.
 */
class ChatController extends Controller
{
    private const THREAD_RELATIONS = [
        'assignment:id,subject_id,teacher_id',
        'assignment.subject:id,name',
        'contextStudent:id,name',
        'participants:id,name,avatar',
    ];

    public function index(Request $request): Response
    {
        $user = Auth::user();

        $conversations = Conversation::with([
            ...self::THREAD_RELATIONS,
            'student:id,name,avatar',
            'teacher:id,name,avatar',
        ])
            ->where(function ($query) use ($user) {
                $query->whereHas('participants', fn ($q) => $q->where('users.id', $user->id))
                    ->orWhere('student_id', $user->id)
                    ->orWhere('teacher_id', $user->id);
            })
            ->orderByDesc('last_message_at')
            ->limit(50)
            ->get()
            ->each(fn (Conversation $conversation) => $this->decorateConversation($conversation, $user));

        $activeConversation = null;
        $messages           = [];
        $hasMoreMessages    = false;

        if ($request->has('conversation')) {
            $activeConversation = Conversation::with([
                ...self::THREAD_RELATIONS,
                'student:id,name,avatar',
                'teacher:id,name,avatar',
            ])
                ->where('id', $request->query('conversation'))
                ->where(function ($query) use ($user) {
                    $query->whereHas('participants', fn ($q) => $q->where('users.id', $user->id))
                        ->orWhere('student_id', $user->id)
                        ->orWhere('teacher_id', $user->id);
                })
                ->firstOrFail();
            $this->decorateConversation($activeConversation, $user);

            // Latest 50 messages (ascending for display); older history is
            // available via fetchMessages?before_id=<oldest loaded id>.
            $messages = ChatMessage::with('sender:id,name,avatar')
                ->where('conversation_id', $activeConversation->id)
                ->orderByDesc('id')
                ->limit(51)
                ->get();
            $hasMoreMessages = $messages->count() > 50;
            $messages = $messages->take(50)->sortBy('id')->values();
            $this->decorateMessages($messages);

            ChatMessage::where('conversation_id', $activeConversation->id)
                ->where('sender_id', '!=', $user->id)
                ->where('is_read', false)
                ->update(['is_read' => true]);
        }

        return Inertia::render('Chat/Index', [
            'conversations'      => $conversations,
            'activeConversation' => $activeConversation,
            'messages'           => $messages,
            'hasMoreMessages'    => $hasMoreMessages,
            'contacts'           => $this->contactsFor($user),
        ]);
    }

    public function startConversation(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'kind'                   => ['nullable', 'string', 'in:academic,support'],
            'teaching_assignment_id' => ['nullable', 'integer', 'min:1'],
            'teacher_id'             => ['nullable', 'integer', 'min:1'],
            'student_id'             => ['nullable', 'integer', 'min:1'],
            'recipient_id'           => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var \App\Domain\User\Models\User $user */
        $user       = Auth::user();
        $kind       = $validated['kind'] ?? 'academic';

        if ($kind === 'support') {
            abort_unless($user->hasRole('parent'), 403);

            $studentId = isset($validated['student_id']) ? (int) $validated['student_id'] : null;
            if ($studentId) {
                $this->assertLinkedParent($user, $studentId);
            }

            $admin = isset($validated['recipient_id'])
                ? User::role('admin')->where('is_active', true)->findOrFail($validated['recipient_id'])
                : User::role('admin')->where('is_active', true)->orderBy('id')->firstOrFail();

            $conversation = Conversation::where('kind', 'support')
                ->where('context_student_id', $studentId)
                ->whereHas('participants', fn ($query) => $query->where('users.id', $user->id))
                ->whereHas('participants', fn ($query) => $query->where('users.id', $admin->id))
                ->first();

            if (! $conversation) {
                $conversation = Conversation::create([
                    'kind' => 'support',
                    'context_student_id' => $studentId,
                    'subject' => $studentId ? 'متابعة إدارية ومالية للطالب' : 'تواصل مع إدارة المنصة',
                    'last_message_at' => now(),
                ]);
            }

            $this->attachParticipant($conversation, $user, 'parent');
            $this->attachParticipant($conversation, $admin, 'admin');

            return redirect()->route('chat.index', ['conversation' => $conversation->id]);
        }

        $assignmentId = $validated['teaching_assignment_id'] ?? null;

        if (! $assignmentId && ! empty($validated['teacher_id'])) {
            $teacherIdInput = (int) $validated['teacher_id'];
            if ($user->hasRole('student')) {
                // Find an assignment where the student has an active subscription with this teacher
                $sub = Subscription::active()
                    ->where('student_id', $user->id)
                    ->whereHas('assignment', fn ($q) => $q->where('teacher_id', $teacherIdInput))
                    ->first();
                $assignmentId = $sub?->teaching_assignment_id;
            }
            if (! $assignmentId) {
                $assignmentId = TeachingAssignment::where('teacher_id', $teacherIdInput)->value('id');
            }
        }

        abort_if(! $assignmentId, 422, 'يجب تحديد المادة أو المعلم لبدء المحادثة.');

        $assignment = TeachingAssignment::findOrFail($assignmentId);

        if ($user->hasRole('teacher')) {
            abort_if($assignment->teacher_id !== $user->id, 403, 'هذه المجموعة ليست ضمن جدولك.');

            $studentId = $validated['student_id'] ?? null;
            abort_if(! $studentId, 400, 'يجب تحديد الطالب لبدء المحادثة.');
            abort_unless(
                Subscription::active()
                    ->where('student_id', $studentId)
                    ->where('teaching_assignment_id', $assignment->id)
                    ->exists(),
                403,
                'يمكنك مراسلة الطلاب المشتركين في هذا التكليف فقط.',
            );

            $teacherId = $user->id;
        } elseif ($user->hasRole('parent')) {
            $studentId = (int) ($validated['student_id'] ?? 0);
            abort_if(! $studentId, 422, 'اختر الطالب المرتبط بالمحادثة.');
            $this->assertLinkedParent($user, $studentId);

            $canContactTeacher = Subscription::active()
                ->where('student_id', $studentId)
                ->where('teaching_assignment_id', $assignment->id)
                ->exists()
                || PrivateLessonRequest::where('student_id', $studentId)
                    ->where('teaching_assignment_id', $assignment->id)
                    ->where('status', PrivateLessonRequest::STATUS_PENDING)
                    ->exists();

            abort_unless($canContactTeacher, 403, 'يمكنك مراسلة المدرس بعد الاشتراك أو تقديم طلب برايفت للطالب.');
            $teacherId = $assignment->teacher_id;
        } else {
            $studentId = $user->id;
            $teacherId = $assignment->teacher_id;

            // A student may message a teacher if they have an active subscription with that teacher or assignment
            $canContact = $user->hasActiveSubscriptionToAssignment($assignment->id)
                || Subscription::active()
                    ->where('student_id', $user->id)
                    ->where(function ($q) use ($assignment) {
                        $q->where('teaching_assignment_id', $assignment->id)
                            ->orWhereHas('assignment', fn ($subQ) => $subQ->where('teacher_id', $assignment->teacher_id));
                    })
                    ->exists();

            abort_unless(
                $canContact,
                403,
                'يمكنك مراسلة المعلم بعد الاشتراك معه.',
            );
        }

        $conversation = Conversation::firstOrCreate(
            [
                'teaching_assignment_id' => $assignment->id,
                'student_id'             => $studentId,
                'teacher_id'             => $teacherId,
            ],
            ['last_message_at' => now()],
        );

        if ($student = User::find($studentId)) {
            $this->attachParticipant($conversation, $student, 'student');
        }
        if ($teacher = User::find($teacherId)) {
            $this->attachParticipant($conversation, $teacher, 'teacher');
        }

        if ($user->hasRole('parent')) {
            $this->attachParticipant($conversation, $user, 'parent');
        }

        return redirect()->route('chat.index', ['conversation' => $conversation->id]);
    }

    public function sendMessage(Request $request): RedirectResponse
    {
        // Sanitize: If attachment is string "null", empty string, or not a valid uploaded file, normalize it to null
        if (! $request->hasFile('attachment') || $request->input('attachment') === 'null' || $request->input('attachment') === '') {
            $request->offsetUnset('attachment');
            $request->files->remove('attachment');
            $request->merge(['attachment' => null]);
        }

        // Clean message text if provided
        if ($request->has('message') && is_string($request->input('message'))) {
            $trimmed = trim($request->input('message'));
            $request->merge(['message' => filled($trimmed) ? $trimmed : null]);
        }

        $validated = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1', 'exists:conversations,id'],
            'message'         => ['nullable', 'required_without:attachment', 'string', 'min:1', 'max:5000'],
            'attachment'      => [
                'nullable',
                'required_without:message',
                'file',
                'mimes:pdf,doc,docx,ppt,pptx,zip,png,jpg,jpeg',
                'mimetypes:application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,application/zip,image/png,image/jpeg',
                'max:10240',
            ],
        ], [
            'message.required_without' => 'يرجى كتابة رسالة أو إرفاق ملف.',
            'attachment.file'          => 'يجب أن يكون المرفق ملفاً صالحاً.',
            'attachment.max'           => 'الحد الأقصى لحجم الملف هو 10 ميجابايت.',
        ]);

        $user         = Auth::user();
        $conversation = Conversation::findOrFail($validated['conversation_id']);

        abort_unless($this->isParticipant($conversation, $user), 403);

        $attachmentPath = $request->hasFile('attachment')
            ? app(\App\Services\PrivateBlobStorage::class)->storePrivate($request->file('attachment'), 'chat_attachments')
            : null;

        $message = ChatMessage::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $user->id,
            'message'         => $validated['message'] ?? null,
            'attachment_path' => $attachmentPath,
        ]);

        $conversation->update(['last_message_at' => now()]);

        // Ensure user is attached as participant if not yet attached
        if (! $conversation->participants()->where('users.id', $user->id)->exists()) {
            $role = $user->id === $conversation->teacher_id ? 'teacher' : ($user->id === $conversation->student_id ? 'student' : 'participant');
            $this->attachParticipant($conversation, $user, $role);
        }

        // sendNow: notifications are ShouldQueue but there is no queue
        // worker on serverless, so queued delivery would never arrive.
        // Database-channel inserts are cheap and must be immediate here.
        Notification::sendNow(
            $conversation->participants()->where('users.id', '!=', $user->id)->get(),
            new NewChatMessageNotification($message, $user->name),
        );

        return back();
    }

    public function fetchMessages(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1', 'exists:conversations,id'],
            'last_message_id' => ['nullable', 'integer', 'min:1'],
            // Cursor for loading older history (messages before this id).
            'before_id'       => ['nullable', 'integer', 'min:1'],
        ]);

        $user         = Auth::user();
        $conversation = Conversation::findOrFail($validated['conversation_id']);

        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['error' => 'غير مصرح لك بالوصول إلى هذه المحادثة.'], 403);
        }

        $query = ChatMessage::with('sender:id,name,avatar')
            ->where('conversation_id', $conversation->id);

        $hasMore = false;
        if ($validated['before_id'] ?? null) {
            // Older-history page: 50 messages before the cursor, ascending.
            $messages = $query->where('id', '<', $validated['before_id'])
                ->orderByDesc('id')
                ->limit(51)
                ->get();
            $hasMore = $messages->count() > 50;
            $messages = $messages->take(50)->sortBy('id')->values();
        } elseif ($validated['last_message_id'] ?? null) {
            // Incremental poll: only messages newer than the client's cursor.
            $messages = $query->where('id', '>', $validated['last_message_id'])
                ->orderBy('id')
                ->limit(100)
                ->get();
        } else {
            // No cursor: latest 50, ascending for display.
            $messages = $query->orderByDesc('id')->limit(51)->get();
            $hasMore = $messages->count() > 50;
            $messages = $messages->take(50)->sortBy('id')->values();
        }
        $this->decorateMessages($messages);

        // Read-only poll when nothing new arrived (or only own messages):
        // skip the mark-read UPDATE entirely.
        $unreadIds = $messages
            ->where('sender_id', '!=', $user->id)
            ->where('is_read', false)
            ->pluck('id');
        if ($unreadIds->isNotEmpty()) {
            ChatMessage::whereIn('id', $unreadIds)->update(['is_read' => true]);
        }

        return response()->json(['messages' => $messages, 'has_more' => $hasMore]);
    }

    // ─── Internals ────────────────────────────────────────────────

    /**
     * Who this user can start a new thread with: for a teacher, their current
     * subscribers; for a student, the teachers they are subscribed to.
     *
     * @return array<int, array<string, mixed>>
     */
    private function contactsFor(User $user): array
    {
        if ($user->hasRole('parent')) {
            $studentIds = ParentStudentLink::where('parent_user_id', $user->id)
                ->whereNotNull('verified_at')
                ->pluck('student_user_id');

            return Subscription::active()
                ->whereIn('student_id', $studentIds)
                ->with(['student:id,name', 'assignment.subject:id,name', 'assignment.teacher:id,name,avatar'])
                ->limit(200)
                ->get()
                ->map(fn (Subscription $subscription) => [
                    'id' => $subscription->assignment?->teacher?->id,
                    'name' => $subscription->assignment?->teacher?->name,
                    'avatar' => $subscription->assignment?->teacher?->avatar,
                    'teaching_assignment_id' => $subscription->teaching_assignment_id,
                    'student_id' => $subscription->student_id,
                    'student_name' => $subscription->student?->name,
                    'subject' => $subscription->assignment?->subject?->name,
                    'kind' => 'academic',
                ])
                ->filter(fn (array $contact) => ! empty($contact['id']))
                ->unique(fn (array $contact) => $contact['student_id'].'-'.$contact['teaching_assignment_id'])
                ->values()
                ->all();
        }

        if ($user->hasRole('admin')) {
            return [];
        }

        $subscriptions = Subscription::active()
            ->with(['student:id,name,avatar', 'assignment.subject:id,name', 'assignment.teacher:id,name,avatar'])
            ->when(
                $user->hasRole('teacher'),
                fn ($q) => $q->whereIn('teaching_assignment_id', TeachingAssignment::where('teacher_id', $user->id)->select('id')),
                fn ($q) => $q->where('student_id', $user->id),
            )
            ->limit(200)
            ->get();

        return $subscriptions
            ->map(function (Subscription $subscription) use ($user) {
                $counterpart = $user->hasRole('teacher')
                    ? $subscription->student
                    : $subscription->assignment?->teacher;

                if (! $counterpart) {
                    return null;
                }

                return [
                    'id'                     => $counterpart->id,
                    'name'                   => $counterpart->name,
                    'avatar'                 => $counterpart->avatar,
                    'teaching_assignment_id' => $subscription->teaching_assignment_id,
                    'subject'                => $subscription->assignment?->subject?->name,
                ];
            })
            ->filter()
            ->unique(fn (array $c) => $c['id'] . '-' . $c['teaching_assignment_id'])
            ->values()
            ->all();
    }

    private function isParticipant(Conversation $conversation, User $user): bool
    {
        if ($conversation->student_id === $user->id || $conversation->teacher_id === $user->id) {
            return true;
        }

        return $conversation->participants()->where('users.id', $user->id)->exists();
    }

    private function decorateMessages(\Illuminate\Database\Eloquent\Collection $messages): void
    {
        $messages->each(function (ChatMessage $message): void {
            $storedPath = $message->attachment_path;
            $extension = strtolower((string) pathinfo((string) $storedPath, PATHINFO_EXTENSION));

            $message->setAttribute('attachment_name', $storedPath ? basename((string) $storedPath) : null);
            $message->setAttribute('attachment_is_image', in_array($extension, ['jpg', 'jpeg', 'png'], true));
            $message->setAttribute(
                'attachment_path',
                filled($storedPath)
                    ? route('chat.attachment.download', $message->id)
                    : null,
            );
        });
    }

    private function attachParticipant(Conversation $conversation, User $user, string $role): void
    {
        $conversation->participants()->syncWithoutDetaching([
            $user->id => ['participant_role' => $role],
        ]);
    }

    private function assertLinkedParent(User $parent, int $studentId): void
    {
        abort_unless(
            ParentStudentLink::where('parent_user_id', $parent->id)
                ->where('student_user_id', $studentId)
                ->whereNotNull('verified_at')
                ->exists(),
            403,
            'هذا الطالب غير مرتبط بحسابك.',
        );
    }

    private function decorateConversation(Conversation $conversation, User $viewer): void
    {
        $counterpart = null;

        if ($viewer->hasRole('teacher') && $conversation->student) {
            $counterpart = $conversation->student;
        } elseif ($viewer->hasRole('parent') && $conversation->teacher) {
            $counterpart = $conversation->teacher;
        } elseif ($conversation->student_id === $viewer->id && $conversation->teacher) {
            $counterpart = $conversation->teacher;
        } elseif ($conversation->teacher_id === $viewer->id && $conversation->student) {
            $counterpart = $conversation->student;
        } else {
            $counterpart = $conversation->participants->firstWhere('id', '!=', $viewer->id);
        }

        $conversation->setAttribute('counterpart', $counterpart?->only(['id', 'name', 'avatar']));
    }
}

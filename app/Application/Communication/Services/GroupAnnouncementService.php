<?php

declare(strict_types=1);

namespace App\Application\Communication\Services;

use App\Domain\Communication\Models\GroupAnnouncement;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\ParentStudentLink;
use App\Domain\User\Models\User;
use App\Notifications\GenericDatabaseNotification;
use App\Support\HtmlSanitizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class GroupAnnouncementService
{
    public function publish(User $teacher, int $groupId, string $title, string $body): GroupAnnouncement
    {
        return DB::transaction(function () use ($teacher, $groupId, $title, $body): GroupAnnouncement {
            $group = TeachingGroup::query()
                ->whereKey($groupId)
                ->where('is_active', true)
                ->whereHas('assignment', fn ($query) => $query->where('teacher_id', $teacher->id))
                ->with(['assignment.subject:id,name'])
                ->firstOrFail();

            $announcement = GroupAnnouncement::create([
                'teacher_id' => $teacher->id,
                'teaching_group_id' => $group->id,
                'title' => $title,
                'body' => HtmlSanitizer::clean($body),
                'published_at' => now(),
            ]);

            $studentIds = Subscription::active()
                ->where('teaching_group_id', $group->id)
                ->pluck('student_id')
                ->unique()
                ->values();

            $subjectName = $group->assignment?->subject?->name ?? 'المادة';
            $notification = fn (string $link): GenericDatabaseNotification => new GenericDatabaseNotification([
                'title' => 'إعلان جديد من المعلم ' . $teacher->name,
                'message' => "المعلم: {$teacher->name} · مادة: {$subjectName} · مجموعة: {$group->name} — {$title}",
                'link' => $link,
            ]);

            // sendNow batch: ShouldQueue notifications never deliver without
            // a queue worker (serverless); database inserts are cheap.
            Notification::sendNow(
                User::query()->whereIn('id', $studentIds)->get(),
                $notification(route('student.learn', ['groupId' => $group->id])),
            );

            // One notification per parent, linking to their first linked
            // student in this group (same as before, batched per link target).
            ParentStudentLink::query()
                ->whereIn('student_user_id', $studentIds)
                ->whereNotNull('verified_at')
                ->with('parent')
                ->get()
                ->groupBy('parent_user_id')
                ->groupBy(fn (Collection $links) => $links->first()?->student_user_id)
                ->each(function (Collection $parentLinks, $studentId) use ($notification): void {
                    $parents = $parentLinks
                        ->map(fn (Collection $links) => $links->first()?->parent)
                        ->filter()
                        ->values();
                    if ($parents->isNotEmpty()) {
                        Notification::sendNow($parents, $notification(route('parent.dashboard', [
                            'student_id' => $studentId,
                        ])));
                    }
                });

            return $announcement;
        });
    }

    public function update(User $teacher, GroupAnnouncement $announcement, string $title, string $body): GroupAnnouncement
    {
        $this->authorizeOwner($teacher, $announcement);

        $announcement->update([
            'title' => $title,
            'body' => HtmlSanitizer::clean($body),
        ]);

        return $announcement->refresh();
    }

    public function delete(User $teacher, GroupAnnouncement $announcement): void
    {
        $this->authorizeOwner($teacher, $announcement);
        $announcement->delete();
    }

    /** @return Collection<int, GroupAnnouncement> */
    public function forTeacher(User $teacher): Collection
    {
        return GroupAnnouncement::query()
            ->where('teacher_id', $teacher->id)
            ->with('group:id,name')
            ->latest('published_at')
            ->latest('id')
            ->get();
    }

    /**
     * Return only announcements from groups the student currently pays for.
     * The notification is a convenience; this query remains the source of
     * truth if a notification is opened after access has expired.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function forStudent(User $student): Collection
    {
        $groupIds = Subscription::active()
            ->where('student_id', $student->id)
            ->ownGrade($student->grade_level)
            ->whereNotNull('teaching_group_id')
            ->pluck('teaching_group_id');

        return GroupAnnouncement::query()
            ->whereIn('teaching_group_id', $groupIds)
            ->whereNotNull('published_at')
            ->with([
                'teacher:id,name,avatar',
                'group:id,name,teaching_assignment_id',
                'group.assignment.subject:id,name,icon',
                'group.assignment.teacher:id,name,avatar',
            ])
            ->latest('published_at')
            ->limit(20)
            ->get()
            ->map(fn (GroupAnnouncement $announcement): array => $this->present($announcement))
            ->values();
    }

    /** @return array<string, mixed> */
    private function present(GroupAnnouncement $announcement): array
    {
        $teacher = $announcement->teacher ?? $announcement->group?->assignment?->teacher;
        $subject = $announcement->group?->assignment?->subject;

        return [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'body' => $announcement->body,
            'teacher' => $teacher ? [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'avatar' => $teacher->avatar,
            ] : null,
            'subject' => $subject ? [
                'id' => $subject->id,
                'name' => $subject->name,
                'icon' => $subject->icon,
            ] : null,
            'group' => $announcement->group ? [
                'id' => $announcement->group->id,
                'name' => $announcement->group->name,
            ] : null,
            'published_at' => $announcement->published_at?->toIso8601String(),
        ];
    }

    private function authorizeOwner(User $teacher, GroupAnnouncement $announcement): void
    {
        abort_unless((int) $announcement->teacher_id === (int) $teacher->id, 404);
    }
}

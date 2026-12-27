<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Learning\Models\Worksheet;
use App\Domain\Learning\Models\WorksheetSubmission;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Subscription\Models\Subscription;
use App\Http\Controllers\Controller;
use App\Notifications\GenericDatabaseNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Study sheets and homework, published per teaching group and graded here.
 */
class WorksheetController extends Controller
{
    public function index(int $groupId): Response
    {
        $group = $this->ownedGroupOrFail($groupId);

        $worksheets = $group->worksheets()
            ->with(['material:id,title'])
            ->withCount('submissions')
            ->get()
            ->each(fn (Worksheet $worksheet) => $worksheet->setAttribute(
                'file_path',
                filled($worksheet->file_path)
                    ? route('learning.worksheet.download', $worksheet->id)
                    : null,
            ));

        $submissions = WorksheetSubmission::whereIn('worksheet_id', $worksheets->pluck('id'))
            ->with(['worksheet:id,title,max_score,due_date', 'student:id,name,email'])
            ->latest('submitted_at')
            ->get()
            ->each(function (WorksheetSubmission $submission): void {
                $submission->setAttribute(
                    'submitted_file_path',
                    filled($submission->submitted_file_path)
                        ? route('learning.submission.download', $submission->id)
                        : null,
                );
                $submission->setAttribute('is_late', (bool) ($submission->is_late || $submission->isLate()));
            });

        return Inertia::render('Teacher/Worksheets', [
            'group' => [
                'id'      => $group->id,
                'name'    => $group->name,
                'subject' => $group->assignment?->subject?->only(['id', 'name']),
            ],
            'worksheets'  => $worksheets,
            'materials'   => $group->materials()->get(['id', 'title']),
            'lessons'     => $group->materials()->get(['id', 'title']),
            'directUploads' => [
                'enabled' => app(\App\Services\CurriculumBlobUpload::class)->enabled(),
                'handle_url' => (string) config('services.vercel_blob.handle_url', '/api/blob-upload'),
                'max_bytes' => \App\Services\CurriculumBlobUpload::MAX_ASSESSMENT_BYTES,
            ],
            'submissions' => $submissions,
        ]);
    }

    public function store(Request $request, int $groupId): RedirectResponse
    {
        $group = $this->ownedGroupOrFail($groupId);

        $validated = $request->validate([
            'lesson_id'           => ['nullable', 'integer', 'min:1', 'exists:group_materials,id'],
            'title'               => ['required', 'string', 'min:3', 'max:255'],
            'file'                => ['nullable', 'file', 'mimes:pdf,doc,docx,odt,ppt,pptx,zip,png,jpg,jpeg', 'max:10240'],
            'blob_url'            => ['nullable', 'required_without:file', 'string', 'max:2048'],
            'blob_pathname'       => ['nullable', 'required_with:blob_url', 'string', 'max:950'],
            'type'                => ['required', 'string', 'in:study,homework'],
            'requires_submission' => ['required', 'boolean'],
            'due_date'            => ['nullable', 'date'],
            'max_score'           => ['nullable', 'integer', 'min:1', 'max:1000'],
            'allow_late_submission' => ['nullable', 'boolean'],
            'max_attempts'        => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $validated['allow_late_submission'] = (bool) ($request->boolean('allow_late_submission'));
        $validated['max_attempts'] = (int) ($request->input('max_attempts', 1) ?: 1);
        // Production uploads go browser -> Blob directly (serverless has no
        // Blob write token under OIDC); multipart stays for local dev.
        if (! empty($validated['blob_url'])) {
            try {
                $validated['file_path'] = app(\App\Services\CurriculumBlobUpload::class)->validateCompletedAssessment(
                    (string) $validated['blob_url'],
                    (string) ($validated['blob_pathname'] ?? ''),
                    (int) Auth::id(),
                    \App\Services\CurriculumBlobUpload::KIND_TEACHER_ASSESSMENT,
                    null,
                );
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'file' => 'تعذر التحقق من الملف المرفوع. حاول مرة أخرى.',
                ]);
            }
        } else {
            $validated['file_path'] = app(\App\Services\PrivateBlobStorage::class)->storePrivate($request->file('file'), 'worksheets');
        }

        // Homework inherits its lesson's unit; reject a lesson belonging to a
        // different teacher before using its unit ID.
        $lessonUnitId = null;
        if (! empty($validated['lesson_id'])) {
            $lesson = GroupMaterial::with('unit')->findOrFail($validated['lesson_id']);
            abort_unless(
                $lesson->unit?->teaching_assignment_id === $group->teaching_assignment_id,
                403,
                'هذا الدرس لا ينتمي إلى جدولك.',
            );
            $lessonUnitId = $lesson->curriculum_unit_id;
        }

        // A loose study sheet falls back to the assignment's first unit.

        $validated['curriculum_unit_id'] = $lessonUnitId ?? CurriculumUnit::firstFor($group)->id;

        unset($validated['file'], $validated['blob_url'], $validated['blob_pathname']);

        Worksheet::create($validated);

        return back()->with('success', 'تم رفع ملف الشيت/التقييم بنجاح.');
    }

    public function gradeSubmission(Request $request, int $submissionId): RedirectResponse
    {
        $submission = WorksheetSubmission::with([
            'worksheet.unit.assignment',
            'student.parentLinks.parent',
        ])->findOrFail($submissionId);

        $this->assertOwnsAssignment($submission->worksheet?->unit?->assignment);

        $validated = $request->validate([
            'score'            => ['required', 'integer', 'min:0', 'max:' . ($submission->worksheet->max_score ?? 100)],
            'teacher_feedback' => ['nullable', 'string', 'max:1000'],
        ]);

        $submission->update([
            'score'            => $validated['score'],
            'teacher_feedback' => $validated['teacher_feedback'] ?? null,
            'graded_at'        => now(),
        ]);

        $isPaperExam = $submission->worksheet->type === Worksheet::TYPE_PAPER_EXAM;
        $assessment = $isPaperExam ? 'الاختبار الورقي' : 'التقييم';
        $message = "تم تقييم {$assessment} '{$submission->worksheet->title}' بدرجة {$validated['score']}/{$submission->worksheet->max_score}.";

        if (! empty($validated['teacher_feedback'])) {
            $message .= " تقييم المدرس: {$validated['teacher_feedback']}";
        }

        $submission->student?->notify(new GenericDatabaseNotification([
            'title'   => $isPaperExam ? 'تم تقييم الاختبار الورقي 📝' : 'تم تصحيح التقييم 📝',
            'message' => $message,
            'link'    => $this->learnLink($submission),
        ]));

        foreach ($submission->student?->parentLinks ?? [] as $link) {
            if ($link->verified_at && $link->parent) {
                $link->parent->notify(new GenericDatabaseNotification([
                    'title' => $isPaperExam ? 'تقييم اختبار ورقي جديد' : 'تصحيح تقييم جديد',
                    'message' => "ابنكم الطالب {$submission->student->name} حصل على {$validated['score']}/{$submission->worksheet->max_score} في '{$submission->worksheet->title}'."
                        .(! empty($validated['teacher_feedback']) ? " تقييم المدرس: {$validated['teacher_feedback']}" : ''),
                    'link' => route('parent.dashboard', ['student_id' => $submission->student_id]),
                ]));
            }
        }

        return back()->with('success', 'تم حفظ الدرجة والتقييم بنجاح.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $worksheet = Worksheet::with('unit.assignment')->findOrFail($id);

        $this->assertOwnsAssignment($worksheet->unit?->assignment);

        $worksheet->delete();

        return back()->with('success', 'تم حذف ملف الشيت/التقييم بنجاح.');
    }

    // ─── Internals ────────────────────────────────────────────────

    private function ownedGroupOrFail(int $groupId): TeachingGroup
    {
        $group = TeachingGroup::with('assignment.subject:id,name')->findOrFail($groupId);

        $this->assertOwns($group);

        return $group;
    }

    private function assertOwns(?TeachingGroup $group): void
    {
        $this->assertOwnsAssignment($group?->assignment);
    }

    /** Sheets hang off the assignment now, so ownership is checked there. */
    private function assertOwnsAssignment(?TeachingAssignment $assignment): void
    {
        abort_unless(
            $assignment && $assignment->teacher_id === Auth::id(),
            403,
            'هذه المجموعة ليست ضمن جدولك.',
        );
    }

    /**
     * The study room is still addressed by group, so send the student to the
     * slot they hold under this assignment — private students have none, and
     * land on their class list instead.
     */
    private function learnLink(WorksheetSubmission $submission): string
    {
        $groupId = Subscription::where('student_id', $submission->student_id)
            ->where('teaching_assignment_id', $submission->worksheet?->unit?->teaching_assignment_id)
            ->whereNotNull('teaching_group_id')
            ->value('teaching_group_id');

        return $groupId ? route('student.learn', $groupId) : route('student.my-classes');
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Student;

use App\Application\Learning\Services\StudentAssignmentService;
use App\Application\Quiz\Services\StudentAssessmentService;
use App\Domain\Learning\Models\Worksheet;
use App\Domain\Learning\Models\WorksheetSubmission;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use App\Services\CurriculumBlobUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssessmentController extends Controller
{
    public function index(Request $request, StudentAssessmentService $assessments, StudentAssignmentService $assignments): Response
    {
        /** @var User $user */
        $user = Auth::user();
        $assessmentData = $assessments->forStudent($user);
        $assignmentData = $assignments->forStudent($user);

        return Inertia::render('Student/Assessments', [
            'items' => $assessmentData['items'],
            'summary' => $assessmentData['summary'],
            'assignments' => $assignmentData['items'],
            'assignmentSummary' => $assignmentData['summary'],
            'initialTab' => $request->query('tab', 'all'),
            'directUploads' => [
                'enabled' => app(CurriculumBlobUpload::class)->enabled(),
                'handle_url' => (string) config('services.vercel_blob.handle_url', '/api/blob-upload'),
                'max_bytes' => CurriculumBlobUpload::MAX_ASSESSMENT_BYTES,
            ],
        ]);
    }

    /**
     * Authorize a direct browser-to-Blob upload of the student's solution so
     * files up to 10MB are not capped by the serverless request body limit.
     * The same submission guards as submitPaperExam() run before issuing.
     */
    public function authorizeUpload(Request $request, int $worksheetId, CurriculumBlobUpload $blobUploads): JsonResponse
    {
        abort_unless($blobUploads->enabled(), 503, 'رفع الملفات غير متاح حاليًا.');

        /** @var User $user */
        $user = Auth::user();
        $worksheet = Worksheet::with('unit')->findOrFail($worksheetId);
        $this->assertCanSubmit($user, $worksheet);

        $data = $request->validate([
            'extension' => ['required', 'string', 'in:pdf,docx,png,jpg,jpeg'],
            'content_type' => ['required', 'string', 'max:120'],
            'file_size' => ['required', 'integer', 'min:1', 'max:'.CurriculumBlobUpload::MAX_ASSESSMENT_BYTES],
        ], [
            'file_size.max' => 'حجم الملف يجب ألا يتجاوز 10 ميجابايت.',
            'extension.in' => 'صيغة الملف غير مسموحة.',
        ]);

        try {
            return response()->json($blobUploads->issueAssessmentAuthorization(
                (int) $user->id,
                CurriculumBlobUpload::KIND_STUDENT_SUBMISSION,
                (int) $worksheet->id,
                (string) $data['extension'],
                (string) $data['content_type'],
                (int) $data['file_size'],
            ));
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'submitted_file' => 'صيغة الملف غير مسموحة أو حجمه يتجاوز 10 ميجابايت.',
            ]);
        }
    }

    /**
     * Submit or re-submit a student's handwritten / PDF solution for a paper/essay exam.
     */
    public function submitPaperExam(Request $request, int $worksheetId): RedirectResponse
    {
        $validated = $request->validate([
            'submitted_file' => ['nullable', 'required_without:blob_url', 'file', 'mimes:pdf,docx,png,jpg,jpeg', 'max:10240'],
            'blob_url' => ['nullable', 'required_without:submitted_file', 'string', 'max:2048'],
            'blob_pathname' => ['nullable', 'required_with:blob_url', 'string', 'max:950'],
        ], [
            'submitted_file.max' => 'حجم الملف يجب ألا يتجاوز 10 ميجابايت.',
            'submitted_file.mimes' => 'صيغة الملف غير مسموحة. الصيغ المسموحة: PDF أو Word أو صورة.',
        ]);

        /** @var User $user */
        $user = Auth::user();

        $worksheet = Worksheet::with('unit')->findOrFail($worksheetId);
        $isLate = $this->assertCanSubmit($user, $worksheet);

        if (! empty($validated['blob_url'])) {
            try {
                $path = app(CurriculumBlobUpload::class)->validateCompletedAssessment(
                    (string) $validated['blob_url'],
                    (string) ($validated['blob_pathname'] ?? ''),
                    (int) $user->id,
                    CurriculumBlobUpload::KIND_STUDENT_SUBMISSION,
                    (int) $worksheet->id,
                );
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'submitted_file' => 'تعذر التحقق من الملف المرفوع. حاول مرة أخرى.',
                ]);
            }
        } else {
            $path = app(\App\Services\PrivateBlobStorage::class)->storePrivate($request->file('submitted_file'), 'submissions');
        }

        WorksheetSubmission::updateOrCreate(
            ['worksheet_id' => $worksheet->id, 'student_id' => $user->id],
            [
                'submitted_file_path' => $path,
                'submitted_at' => now(),
                'is_late' => $isLate,
                'score' => null,
                'teacher_feedback' => null,
                'graded_at' => null,
            ],
        );

        $message = $isLate
            ? 'تم التسليم بنجاح (ملاحظة: تم التسليم بعد الموعد المحدد).'
            : 'تم التسليم بنجاح.';

        return back()->with('success', $message);
    }

    /** Submission guards shared by authorize + finalize. Returns is-late. */
    private function assertCanSubmit(User $user, Worksheet $worksheet): bool
    {
        $assignmentId = $worksheet->unit?->teaching_assignment_id;

        abort_if(
            ! $assignmentId || ! $user->hasActiveSubscriptionToAssignment((int) $assignmentId),
            403,
            'غير مصرح لك بتسليم هذا التقييم.'
        );

        abort_if(! $worksheet->requires_submission, 403, 'هذا التقييم لا يتطلب تسليماً.');
        abort_if($worksheet->is_active === false, 403, 'هذا التقييم معلق حالياً.');

        if ($worksheet->available_from !== null && now()->isBefore($worksheet->available_from)) {
            abort(403, 'عفواً، لم يحن موعد بدء هذا التقييم بعد (يبدأ في ' . $worksheet->available_from->format('Y-m-d H:i') . ').');
        }

        $isLate = $worksheet->due_date !== null && now()->startOfDay()->isAfter($worksheet->due_date);

        if ($isLate && ! ($worksheet->allow_late_submission ?? true)) {
            abort(403, 'عفواً، انتهى موعد التسليم المحدد ولا يُسمح بالتسليم بعد انتهاء الوقت.');
        }

        $existing = WorksheetSubmission::where('worksheet_id', $worksheet->id)
            ->where('student_id', $user->id)
            ->first();

        $maxAttempts = (int) ($worksheet->max_attempts > 0 ? $worksheet->max_attempts : 1);
        if ($existing && $existing->isGraded() && $maxAttempts <= 1) {
            abort(403, 'تم رصد وتصحيح درجتك بالفعل ولا يمكن إعادة التسليم وفقاً لإعدادات المعلم.');
        }

        return $isLate;
    }
}

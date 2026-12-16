<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Application\Payment\Services\PaymentService;
use App\Application\User\Services\ParentStudentLinkService;
use App\Domain\Payment\Models\Payment;
use App\Http\Controllers\Controller;
use App\Notifications\PaymentRejectedNotification;
use App\Services\AuditLogger;
use App\Services\CurriculumBlobUpload;
use App\Services\SecureStoredFileResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,pending_verification,paid,failed,refunded'],
        ]);

        $payments = Payment::with([
            'user:id,name,email',
            'subscription.assignment.subject:id,name',
            'subscription.assignment.teacher:id,name',
            'subscription.group:id,name',
            'reviewer:id,name,email',
        ])
            ->when($filters['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $payments->getCollection()->transform(function (Payment $payment): Payment {
            // Payment review still needs a recognizable transfer identifier,
            // but the full sender number is not required by the table.
            $payment->setAttribute('sender_phone', self::maskPhone($payment->sender_phone));
            $payment->setAttribute('gateway_ref', null);

            return $payment;
        });

        return Inertia::render('Admin/Payments', [
            'payments' => $payments,
            'filters' => $filters,
        ]);
    }

    public function approve(Request $request, Payment $payment, PaymentService $paymentService)
    {
        $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        try {
            $approved = DB::transaction(function () use ($payment, $paymentService, $request): bool {
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if (! $lockedPayment->requiresReceiptReview() || $lockedPayment->status !== Payment::STATUS_PENDING_VERIFICATION) {
                return false;
            }

            $lockedPayment->update([
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'review_notes' => $request->input('note'),
            ]);

            $paymentService->completeSuccessfulPayment($lockedPayment);

                return true;
            });
        } catch (\LogicException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $approved) {
            return back()->with('error', 'هذه العملية غير معلقة للتحقق.');
        }

        AuditLogger::record('admin.payment.approved', $payment->fresh(), [
            'note_hash' => AuditLogger::hashValue($request->input('note')),
            'student_name' => $payment->user?->name,
            'admin_name' => Auth::user()?->name,
            'amount_formatted' => $payment->getAmountInMainUnit() . ' ' . $payment->currency,
        ]);

        return back()->with('success', 'تم تأكيد الدفع وتفعيل الاشتراك للطالب بنجاح.');
    }

    public function reject(Request $request, Payment $payment, ParentStudentLinkService $parentStudentLinks)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:1', 'max:1000']]);

        $rejected = DB::transaction(function () use ($payment, $validated): bool {
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if (! $lockedPayment->requiresReceiptReview() || $lockedPayment->status !== Payment::STATUS_PENDING_VERIFICATION) {
                return false;
            }

            $lockedPayment->update([
                'status' => Payment::STATUS_FAILED,
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'review_notes' => $validated['reason'],
            ]);

            return true;
        });

        if (! $rejected) {
            return back()->with('error', 'هذه العملية غير معلقة للتحقق.');
        }

        $rejectedPayment = $payment->fresh(['user', 'subscription']);

        if ($rejectedPayment?->user) {
            $rejectedPayment->user->notify(new PaymentRejectedNotification(
                $rejectedPayment,
                $validated['reason'],
            ));

            $parentStudentLinks->notifyLinkedParents(
                $rejectedPayment->user,
                new PaymentRejectedNotification($rejectedPayment, $validated['reason']),
            );
        }

        AuditLogger::record('admin.payment.rejected', $rejectedPayment ?? $payment->fresh(), [
            'reason_hash' => AuditLogger::hashValue($validated['reason']),
            'student_name' => $payment->user?->name,
            'admin_name' => Auth::user()?->name,
            'amount_formatted' => $payment->getAmountInMainUnit() . ' ' . $payment->currency,
        ]);

        return back()->with('success', 'تم رفض إيصال التحويل بنجاح.');
    }

    public function receipt(
        Payment $payment,
        SecureStoredFileResponse $files,
        CurriculumBlobUpload $blobUploads,
    ) {
        abort_unless($payment->receipt_path, 404);
        AuditLogger::record('admin.payment.receipt_accessed', $payment);

        if (str_starts_with($payment->receipt_path, 'https://')) {
            return redirect($blobUploads->downloadUrlFor($payment->receipt_path, (int) Auth::id()));
        }

        if (str_starts_with($payment->receipt_path, '/storage/')) {
            return $files->fromPublicStoragePath($payment->receipt_path);
        }

        return $files->fromLocal($payment->receipt_path);
    }

    private static function maskPhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }

        $normalized = preg_replace('/\D+/', '', $phone);

        if (! is_string($normalized) || strlen($normalized) <= 4) {
            return '****';
        }

        return str_repeat('*', strlen($normalized) - 4).substr($normalized, -4);
    }
}

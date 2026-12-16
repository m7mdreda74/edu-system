<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Payment\Models\Payment;
use Illuminate\Console\Command;

/**
 * Extracted verbatim from routes/console.php (FINAL_REPORT section 3, M15).
 * Signature/purpose unchanged; read-only.
 */
class PaymentReconciliationCommand extends Command
{
    protected $signature = 'audit:payment-reconciliation';

    protected $description = 'Read-only reconciliation of paid payment snapshots, splits, and invoices';

    public function handle(): int
    {
        $issues = [];
        $paidCount = 0;
        $grossAmount = 0;
        $teacherEarnings = 0;
        $platformCommission = 0;

        $recordIssue = static function (string $check, int $paymentId) use (&$issues): void {
            $issues[$check]['count'] = ($issues[$check]['count'] ?? 0) + 1;
            $issues[$check]['sample_ids'] ??= [];

            if (count($issues[$check]['sample_ids']) < 10) {
                $issues[$check]['sample_ids'][] = $paymentId;
            }
        };

        try {
            Payment::query()
                ->with('invoice:id,payment_id')
                ->where('status', Payment::STATUS_PAID)
                ->orderBy('id')
                ->chunkById(500, function ($payments) use (
                    &$paidCount,
                    &$grossAmount,
                    &$teacherEarnings,
                    &$platformCommission,
                    $recordIssue,
                ): void {
                    foreach ($payments as $payment) {
                        $paidCount++;
                        $amount = (int) $payment->amount;
                        $grossAmount += $amount;

                        if ($payment->teacher_id === null) {
                            $recordIssue('missing teacher snapshot', (int) $payment->id);
                        }

                        if ($payment->commission_percent === null) {
                            $recordIssue('missing commission snapshot', (int) $payment->id);
                        }

                        if ($payment->platform_commission_amount === null || $payment->teacher_earnings === null) {
                            $recordIssue('missing payment split', (int) $payment->id);
                            continue;
                        }

                        $platformAmount = (int) $payment->platform_commission_amount;
                        $earnings = (int) $payment->teacher_earnings;
                        $platformCommission += $platformAmount;
                        $teacherEarnings += $earnings;

                        if ($platformAmount < 0 || $earnings < 0 || $platformAmount + $earnings !== $amount) {
                            $recordIssue('unbalanced payment split', (int) $payment->id);
                        }

                        if (! $payment->invoice) {
                            $recordIssue('missing invoice', (int) $payment->id);
                        }
                    }
                });
        } catch (\Throwable $exception) {
            $this->error('Payment reconciliation could not inspect the configured database.');

            return 1;
        }

        $this->table(
            ['Metric', 'Value'],
            [
                ['Paid payments', $paidCount],
                ['Gross amount', $grossAmount],
                ['Teacher earnings', $teacherEarnings],
                ['Platform commission', $platformCommission],
                ['Total issues', array_sum(array_column($issues, 'count'))],
            ],
        );

        if ($issues !== []) {
            $rows = [];

            foreach ($issues as $check => $issue) {
                $rows[] = [$check, $issue['count'], implode(', ', $issue['sample_ids'])];
            }

            $this->table(['Check', 'Count', 'Sample payment IDs'], $rows);
            $this->error('Payment reconciliation failed; review the report before releasing payouts.');

            return 1;
        }

        $this->info('Payment reconciliation passed for all paid payments.');

        return 0;
    }
}

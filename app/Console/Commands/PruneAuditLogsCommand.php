<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditEvent;
use Illuminate\Console\Command;

/**
 * Extracted verbatim from routes/console.php (FINAL_REPORT section 3, M15).
 * Signature/purpose unchanged.
 */
class PruneAuditLogsCommand extends Command
{
    protected $signature = 'audit:prune-old-logs {--days=365 : Number of days of audit logs to keep}';

    protected $description = 'Safely prune obsolete audit logs older than the retention window';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $retentionDays = max(30, $days);
        $cutoff = now()->subDays($retentionDays);

        $deleted = AuditEvent::where('created_at', '<', $cutoff)->delete();

        $this->info("Pruned {$deleted} audit event(s) older than {$retentionDays} days.");

        return 0;
    }
}

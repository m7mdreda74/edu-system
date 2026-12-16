<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Extracted verbatim from routes/console.php (FINAL_REPORT section 3, M15).
 * Signature/purpose unchanged. Matters again now that production uses the
 * database session driver (vercel.json SESSION_DRIVER=database).
 */
class PruneExpiredSessionsCommand extends Command
{
    protected $signature = 'sessions:prune-expired';

    protected $description = 'Prune expired database sessions to prevent database session table bloat';

    public function handle(): int
    {
        if (config('session.driver') === 'database') {
            $lifetime = (int) config('session.lifetime', 120);
            $cutoff = now()->subMinutes($lifetime * 2)->timestamp;
            $deleted = DB::table(config('session.table', 'sessions'))
                ->where('last_activity', '<', $cutoff)
                ->delete();
            $this->info("Pruned {$deleted} expired session(s).");
        }

        return 0;
    }
}

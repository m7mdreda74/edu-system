<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Missing uniqueness guarantees (FINAL_REPORT section 3: H5, H6, H7, M2).
 *
 * Safety on existing data:
 * - invoices / live_session_attendees: exact-key duplicates are removed
 *   keeping the earliest row (lowest id) before the unique index is added.
 * - teacher_payouts: only rows that are exact duplicates (same teacher,
 *   period, amount, currency, status and commission) are removed. If two
 *   payouts for one period differ in amount/status, this migration FAILS
 *   on purpose instead of deleting financial history -- reconcile manually,
 *   then re-run.
 * - payments: no rows are ever deleted. Empty-string gateway_ref values and
 *   manual-payment refs are normalized to NULL (manual payments have no
 *   gateway reference; legacy rows all stored the shared recipient number,
 *   which would otherwise collide), and MySQL/SQLite unique indexes allow
 *   multiple NULLs, so manual payments are unaffected. Genuinely duplicated
 *   (gateway, gateway_ref) pairs for real gateways make this migration fail
 *   for manual reconciliation rather than silently dropping a payment.
 *
 * down() only drops the indexes; deduplicated rows are not restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One invoice per payment (H5).
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'payment_id')) {
            $this->dedupeKeepingEarliest('invoices', ['payment_id']);
            $this->addUniqueIfMissing('invoices', ['payment_id'], 'invoices_payment_id_unique');
        }

        // One credit per gateway transaction (H6).
        if (Schema::hasTable('payments')
            && Schema::hasColumn('payments', 'gateway')
            && Schema::hasColumn('payments', 'gateway_ref')) {
            DB::table('payments')->where('gateway_ref', '')->update(['gateway_ref' => null]);
            DB::table('payments')
                ->whereIn('gateway', ['vodafone_cash', 'manual'])
                ->update(['gateway_ref' => null]);
            $this->addUniqueIfMissing(
                'payments',
                ['gateway', 'gateway_ref'],
                'payments_gateway_gateway_ref_unique',
            );
            // Drop the duplicate single-column index if both copies exist;
            // the original payments_gateway_ref_index stays for ref-only lookups.
            if ($this->hasIndex('payments', 'payments_gateway_ref_index')
                && $this->hasIndex('payments', 'idx_payments_gateway_ref')) {
                Schema::table('payments', fn (Blueprint $table) => $table->dropIndex('idx_payments_gateway_ref'));
            }
        }

        // One attendance row per student per live session (H7).
        if (Schema::hasTable('live_session_attendees')
            && Schema::hasColumn('live_session_attendees', 'live_session_id')
            && Schema::hasColumn('live_session_attendees', 'user_id')) {
            $this->dedupeKeepingEarliest('live_session_attendees', ['live_session_id', 'user_id']);
            $this->addUniqueIfMissing(
                'live_session_attendees',
                ['live_session_id', 'user_id'],
                'live_session_attendees_session_user_unique',
            );
            // The plain index on the same columns is now redundant.
            if ($this->hasIndex('live_session_attendees', 'live_session_attendees_live_session_id_user_id_index')) {
                Schema::table(
                    'live_session_attendees',
                    fn (Blueprint $table) => $table->dropIndex('live_session_attendees_live_session_id_user_id_index'),
                );
            }
        }

        // One payout per teacher per period (M2), exact duplicates only.
        if (Schema::hasTable('teacher_payouts')
            && Schema::hasColumn('teacher_payouts', 'teacher_id')
            && Schema::hasColumn('teacher_payouts', 'period_start')
            && Schema::hasColumn('teacher_payouts', 'period_end')) {
            $exactColumns = array_values(array_filter(
                ['teacher_id', 'period_start', 'period_end', 'amount', 'currency', 'status', 'platform_commission'],
                fn (string $column): bool => Schema::hasColumn('teacher_payouts', $column),
            ));
            $this->dedupeKeepingEarliest('teacher_payouts', $exactColumns);
            $this->addUniqueIfMissing(
                'teacher_payouts',
                ['teacher_id', 'period_start', 'period_end'],
                'teacher_payouts_teacher_period_unique',
            );
        }
    }

    public function down(): void
    {
        $this->dropIndexIfExists('teacher_payouts', 'teacher_payouts_teacher_period_unique');
        $this->dropIndexIfExists('live_session_attendees', 'live_session_attendees_session_user_unique');
        $this->dropIndexIfExists('payments', 'payments_gateway_gateway_ref_unique');
        $this->dropIndexIfExists('invoices', 'invoices_payment_id_unique');

        // Restore the plain indexes dropped in up() (guarded, best-effort).
        if (Schema::hasTable('live_session_attendees')
            && ! $this->hasIndex('live_session_attendees', 'live_session_attendees_live_session_id_user_id_index')) {
            Schema::table(
                'live_session_attendees',
                fn (Blueprint $table) => $table->index(
                    ['live_session_id', 'user_id'],
                    'live_session_attendees_live_session_id_user_id_index',
                ),
            );
        }
        if (Schema::hasTable('payments') && ! $this->hasIndex('payments', 'idx_payments_gateway_ref')) {
            Schema::table(
                'payments',
                fn (Blueprint $table) => $table->index('gateway_ref', 'idx_payments_gateway_ref'),
            );
        }
    }

    /**
     * Delete rows whose $columns exactly duplicate an earlier row,
     * keeping the lowest id per group. Portable across MySQL/SQLite.
     *
     * @param  list<string>  $columns
     */
    private function dedupeKeepingEarliest(string $table, array $columns): void
    {
        $groups = DB::table($table)
            ->select($columns)
            ->selectRaw('MIN(id) AS keep_id')
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $query = DB::table($table)->where('id', '!=', $group->keep_id);
            foreach ($columns as $column) {
                $value = $group->{$column};
                $value === null
                    ? $query->whereNull($column)
                    : $query->where($column, $value);
            }
            $query->delete();
        }
    }

    /** @param list<string> $columns */
    private function addUniqueIfMissing(string $table, array $columns, string $name): void
    {
        if ($this->hasIndex($table, $name) || $this->hasUniqueOn($table, $columns)) {
            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $name));
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        if (Schema::hasTable($table) && $this->hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === $name);
    }

    /** @param list<string> $columns */
    private function hasUniqueOn(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            fn (array $index): bool => ($index['unique'] ?? false)
                && array_values($index['columns'] ?? []) === $columns,
        );
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two data cleanups before client delivery:
 *
 * 1. Seeded demo Vodafone Cash numbers (01090000001… per grade, plus the
 *    01012345678 demo value) were shown to students at checkout as if they
 *    were real receiving wallets. Clear exactly those known demo values so
 *    checkout stays blocked until the admin enters the real number per
 *    grade. Any other number an admin configured is untouched.
 *
 * 2. Assessment titles/notifications created before the «الواجب» →
 *    «التقييم» rename still carry the old word. Rename it in stored
 *    worksheet/quiz titles and notification payloads.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('grade_levels', 'vodafone_cash_number')) {
            DB::table('grade_levels')
                ->whereNotNull('vodafone_cash_number')
                ->orderBy('id')
                ->each(function (object $grade): void {
                    $number = (string) $grade->vodafone_cash_number;
                    $isDemo = $number === '01012345678'
                        || preg_match('/^010900000\d{2}$/', $number) === 1;

                    if ($isDemo) {
                        DB::table('grade_levels')
                            ->where('id', $grade->id)
                            ->update(['vodafone_cash_number' => null]);
                    }
                });
        }

        foreach (['worksheets', 'quizzes'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'title')) {
                continue;
            }

            DB::table($table)
                ->where('title', 'like', '%واجب%')
                ->orderBy('id')
                ->each(function (object $row) use ($table): void {
                    DB::table($table)
                        ->where('id', $row->id)
                        ->update(['title' => $this->rename((string) $row->title)]);
                });
        }

        if (Schema::hasTable('notifications') && Schema::hasColumn('notifications', 'data')) {
            DB::table('notifications')
                ->where('data', 'like', '%واجب%')
                ->orderBy('id')
                ->each(function (object $row): void {
                    DB::table('notifications')
                        ->where('id', $row->id)
                        ->update(['data' => $this->rename((string) $row->data)]);
                });
        }
    }

    public function down(): void
    {
        // Data cleanup only; demo numbers and the old wording are not restored.
    }

    private function rename(string $text): string
    {
        return str_replace(
            ['الواجبات', 'واجبات', 'الواجب', 'واجب'],
            ['التقييمات', 'تقييمات', 'التقييم', 'تقييم'],
            $text,
        );
    }
};

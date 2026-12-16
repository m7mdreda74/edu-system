<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Numeric-domain CHECK constraints + small index hygiene
 * (FINAL_REPORT section 3: H8, M1, M9).
 *
 * Safety on existing data:
 * - No row is modified or deleted. If production already contains an
 *   out-of-domain value (e.g. discount_percent = 0 or 150, rating = 6,
 *   day_of_week = 7), adding the CHECK fails on purpose so the bad rows
 *   can be reviewed and fixed manually instead of silently clamped.
 * - SQLite cannot add CHECK constraints to an existing table, so checks
 *   are skipped there (tests keep validating at the application layer);
 *   MySQL 8.0.16+ / MariaDB / PostgreSQL enforce them.
 *
 * down() drops the constraints/indexes added here and restores the
 * redundant plain indexes dropped in up().
 */
return new class extends Migration
{
    /** @var list<array{table: string, column: string, name: string, expression: string}> */
    private array $checks = [
        [
            'table' => 'coupons',
            'column' => 'discount_percent',
            'name' => 'chk_coupons_discount_percent',
            'expression' => 'discount_percent BETWEEN 1 AND 100',
        ],
        [
            'table' => 'teaching_groups',
            'column' => 'day_of_week',
            'name' => 'chk_teaching_groups_day_of_week',
            'expression' => 'day_of_week BETWEEN 0 AND 6',
        ],
        [
            'table' => 'teaching_group_schedules',
            'column' => 'day_of_week',
            'name' => 'chk_teaching_group_schedules_day_of_week',
            'expression' => 'day_of_week BETWEEN 0 AND 6',
        ],
        [
            'table' => 'teaching_groups',
            'column' => 'capacity',
            'name' => 'chk_teaching_groups_capacity',
            'expression' => 'capacity >= 0',
        ],
        [
            'table' => 'reviews',
            'column' => 'rating',
            'name' => 'chk_reviews_rating',
            'expression' => 'rating BETWEEN 1 AND 5',
        ],
    ];

    /** Redundant `->unique()->index()` plain indexes (unique already indexes). */
    private array $redundantIndexes = [
        'courses' => 'courses_slug_index',
        'coupons' => 'coupons_code_index',
        'grade_levels' => 'grade_levels_key_index',
    ];

    public function up(): void
    {
        foreach ($this->checks as $check) {
            $this->addCheckIfMissing($check['table'], $check['column'], $check['name'], $check['expression']);
        }

        if (Schema::hasTable('parent_student_links')
            && Schema::hasColumn('parent_student_links', 'status')
            && ! $this->hasIndex('parent_student_links', 'idx_parent_student_links_status')) {
            Schema::table(
                'parent_student_links',
                fn (Blueprint $table) => $table->index('status', 'idx_parent_student_links_status'),
            );
        }

        foreach ($this->redundantIndexes as $table => $index) {
            if (Schema::hasTable($table) && $this->hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->checks) as $check) {
            $this->dropCheckIfExists($check['table'], $check['name']);
        }

        if (Schema::hasTable('parent_student_links')
            && $this->hasIndex('parent_student_links', 'idx_parent_student_links_status')) {
            Schema::table(
                'parent_student_links',
                fn (Blueprint $table) => $table->dropIndex('idx_parent_student_links_status'),
            );
        }

        $restore = [
            'courses' => ['slug', 'courses_slug_index'],
            'coupons' => ['code', 'coupons_code_index'],
            'grade_levels' => ['key', 'grade_levels_key_index'],
        ];
        foreach ($restore as $table => [$column, $index]) {
            if (Schema::hasTable($table)
                && Schema::hasColumn($table, $column)
                && ! $this->hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column, $index));
            }
        }
    }

    private function addCheckIfMissing(string $table, string $column, string $name, string $expression): void
    {
        if (! $this->supportsChecks()
            || ! Schema::hasTable($table)
            || ! Schema::hasColumn($table, $column)
            || $this->hasCheck($table, $name)) {
            return;
        }

        $q = $this->quoteChar();
        DB::statement("ALTER TABLE {$q}{$table}{$q} ADD CONSTRAINT {$q}{$name}{$q} CHECK ({$expression})");
    }

    private function dropCheckIfExists(string $table, string $name): void
    {
        if (! $this->supportsChecks() || ! Schema::hasTable($table) || ! $this->hasCheck($table, $name)) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        $verb = $driver === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';
        $q = $this->quoteChar();
        DB::statement("ALTER TABLE {$q}{$table}{$q} {$verb} {$q}{$name}{$q}");
    }

    private function quoteChar(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? '"' : '`';
    }

    private function supportsChecks(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true);
    }

    private function hasCheck(string $table, string $name): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            return DB::table('pg_constraint')
                ->where('conname', $name)
                ->exists();
        }

        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === $name);
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Default monthly group price is 150 QAR (15000 minor units), not zero:
 * a zero-price group cannot be subscribed to or paid for, which forced the
 * admin to fix every new group by hand. Existing active zero-price groups
 * get the default too; groups with a price already set are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('teaching_groups', 'monthly_price')) {
            return;
        }

        Schema::table('teaching_groups', function (Blueprint $table): void {
            $table->unsignedBigInteger('monthly_price')->default(15_000)->change();
        });

        DB::table('teaching_groups')
            ->where('is_active', true)
            ->where('monthly_price', 0)
            ->update(['monthly_price' => 15_000]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('teaching_groups', 'monthly_price')) {
            return;
        }

        Schema::table('teaching_groups', function (Blueprint $table): void {
            $table->unsignedBigInteger('monthly_price')->default(0)->change();
        });

        // Prices already set to the default are not reverted to zero.
    }
};

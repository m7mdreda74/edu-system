<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        // ترتيب الاختيارات عشوائيًا للأسئلة الاختيارية — default off.
        if (! Schema::hasColumn('quizzes', 'shuffle_choices')) {
            Schema::table('quizzes', fn (Blueprint $t) => $t->boolean('shuffle_choices')->default(false));
        }
    }
    public function down(): void {
        if (Schema::hasColumn('quizzes', 'shuffle_choices')) {
            Schema::table('quizzes', fn (Blueprint $t) => $t->dropColumn('shuffle_choices'));
        }
    }
};

<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        // Categories: formative (بنائي) | unit_test (اختبار وحدة) | short (تقييمات قصيرة)
        Schema::table('quizzes', function (Blueprint $t): void {
            $t->string('category', 30)->default('formative');
            $t->string('grade_release', 20)->default('instant'); // instant|manual
            $t->string('aggregation', 20)->default('last'); // last|best
            $t->boolean('instant_feedback')->default(false);
            $t->boolean('shuffle_questions')->default(false);
            $t->boolean('allow_review')->default(true);
            $t->boolean('allow_navigation')->default(true);
            $t->boolean('show_correct_answer')->default(true);
            $t->boolean('skip_correct_on_retry')->default(false);
        });
        Schema::table('worksheets', function (Blueprint $t): void {
            $t->string('category', 30)->default('formative');
        });
    }
    public function down(): void {
        Schema::table('quizzes', fn (Blueprint $t) => $t->dropColumn(['category','grade_release','aggregation','instant_feedback','shuffle_questions','allow_review','allow_navigation','show_correct_answer','skip_correct_on_retry']));
        Schema::table('worksheets', fn (Blueprint $t) => $t->dropColumn('category'));
    }
};

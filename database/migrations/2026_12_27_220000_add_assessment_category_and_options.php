<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        // Categories: formative (بنائي) | unit_test (اختبار وحدة) | short (تقييمات قصيرة)
        // Idempotent: production may apply this after a partial manual run.
        $quizColumns = [
            'category' => fn (Blueprint $t) => $t->string('category', 30)->default('formative'),
            'grade_release' => fn (Blueprint $t) => $t->string('grade_release', 20)->default('instant'),
            'aggregation' => fn (Blueprint $t) => $t->string('aggregation', 20)->default('last'),
            'instant_feedback' => fn (Blueprint $t) => $t->boolean('instant_feedback')->default(false),
            'shuffle_questions' => fn (Blueprint $t) => $t->boolean('shuffle_questions')->default(false),
            'allow_review' => fn (Blueprint $t) => $t->boolean('allow_review')->default(true),
            'allow_navigation' => fn (Blueprint $t) => $t->boolean('allow_navigation')->default(true),
            'show_correct_answer' => fn (Blueprint $t) => $t->boolean('show_correct_answer')->default(true),
            'skip_correct_on_retry' => fn (Blueprint $t) => $t->boolean('skip_correct_on_retry')->default(false),
        ];
        foreach ($quizColumns as $column => $add) {
            if (! Schema::hasColumn('quizzes', $column)) {
                Schema::table('quizzes', $add);
            }
        }
        if (! Schema::hasColumn('worksheets', 'category')) {
            Schema::table('worksheets', function (Blueprint $t): void {
                $t->string('category', 30)->default('formative');
            });
        }
    }
    public function down(): void {
        Schema::table('quizzes', fn (Blueprint $t) => $t->dropColumn(['category','grade_release','aggregation','instant_feedback','shuffle_questions','allow_review','allow_navigation','show_correct_answer','skip_correct_on_retry']));
        Schema::table('worksheets', fn (Blueprint $t) => $t->dropColumn('category'));
    }
};

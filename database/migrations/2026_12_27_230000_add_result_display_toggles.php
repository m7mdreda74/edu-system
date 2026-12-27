<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  foreach (['result_show_question','result_show_answer','result_show_score','result_show_feedback'] as $column) {
   if (! Schema::hasColumn('quizzes', $column)) {
    Schema::table('quizzes', fn (Blueprint $t) => $t->boolean($column)->default(true));
   }
  }
 }
 public function down(): void { Schema::table('quizzes', fn (Blueprint $t) => $t->dropColumn(['result_show_question','result_show_answer','result_show_score','result_show_feedback'])); }
};

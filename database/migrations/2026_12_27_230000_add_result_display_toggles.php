<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::table('quizzes', function (Blueprint $t) {
  $t->boolean('result_show_question')->default(true);
  $t->boolean('result_show_answer')->default(true);
  $t->boolean('result_show_score')->default(true);
  $t->boolean('result_show_feedback')->default(true);
 }); }
 public function down(): void { Schema::table('quizzes', fn (Blueprint $t) => $t->dropColumn(['result_show_question','result_show_answer','result_show_score','result_show_feedback'])); }
};

<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('quiz_questions', function(Blueprint $t){
   if (!Schema::hasColumn('quiz_questions','feedback_enabled')) $t->boolean('feedback_enabled')->default(true);
   if (!Schema::hasColumn('quiz_questions','difficulty')) $t->string('difficulty')->nullable();
   if (!Schema::hasColumn('quiz_questions','grade_level')) $t->string('grade_level')->nullable();
   if (!Schema::hasColumn('quiz_questions','subject_name')) $t->string('subject_name')->nullable();
  });
 }
 public function down(): void {
  foreach (['feedback_enabled','difficulty','grade_level','subject_name'] as $c)
   if (Schema::hasColumn('quiz_questions',$c)) Schema::table('quiz_questions', fn(Blueprint $t)=>$t->dropColumn($c));
 }
};

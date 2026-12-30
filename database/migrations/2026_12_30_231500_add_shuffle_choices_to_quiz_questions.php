<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasColumn('quiz_questions','shuffle_choices')) {
   Schema::table('quiz_questions', function(Blueprint $t){ $t->boolean('shuffle_choices')->nullable(); });
  }
 }
 public function down(): void {
  if (Schema::hasColumn('quiz_questions','shuffle_choices')) Schema::table('quiz_questions', fn(Blueprint $t)=>$t->dropColumn('shuffle_choices'));
 }
};

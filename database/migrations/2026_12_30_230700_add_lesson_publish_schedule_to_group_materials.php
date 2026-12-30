<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasColumn('group_materials','is_published')) {
   Schema::table('group_materials', function(Blueprint $t){ $t->boolean('is_published')->default(true); });
  }
  if (!Schema::hasColumn('group_materials','publish_at')) {
   Schema::table('group_materials', function(Blueprint $t){ $t->timestamp('publish_at')->nullable(); });
  }
 }
 public function down(): void {
  foreach (['publish_at','is_published'] as $c) if (Schema::hasColumn('group_materials',$c)) Schema::table('group_materials', fn(Blueprint $t)=>$t->dropColumn($c));
 }
};

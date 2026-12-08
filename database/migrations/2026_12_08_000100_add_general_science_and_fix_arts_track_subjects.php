<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Add "العلوم العامة" (General Science) for Grade 10 and Grade 11/12 Arts & Humanities,
 * and remove Physics, Chemistry, and Biology from Grade 11/12 Arts & Humanities.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // 1. Ensure "العلوم العامة" exists and is active
        $generalScience = DB::table('subjects')->where('name', 'العلوم العامة')->first();
        if ($generalScience) {
            DB::table('subjects')->where('id', $generalScience->id)->update([
                'name_en'    => 'General Science',
                'icon'       => 'atom',
                'is_active'  => true,
                'updated_at' => $now,
            ]);
            $generalScienceId = (int) $generalScience->id;
        } else {
            $generalScienceId = (int) DB::table('subjects')->insertGetId([
                'name'       => 'العلوم العامة',
                'name_en'    => 'General Science',
                'icon'       => 'atom',
                'is_active'  => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 2. Link "العلوم العامة" to grade_10, grade_11_arts, grade_12_arts
        $generalScienceGradeIds = DB::table('grade_levels')
            ->whereIn('key', ['grade_10', 'grade_11_arts', 'grade_12_arts'])
            ->pluck('id');

        foreach ($generalScienceGradeIds as $gradeId) {
            DB::table('grade_level_subject')->updateOrInsert(
                [
                    'grade_level_id' => (int) $gradeId,
                    'subject_id'     => $generalScienceId,
                ],
                [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // 3. Remove Physics, Chemistry, Biology from grade_11_arts & grade_12_arts
        $artsGradeIds = DB::table('grade_levels')
            ->whereIn('key', ['grade_11_arts', 'grade_12_arts'])
            ->pluck('id');

        $scienceOnlySubjectIds = DB::table('subjects')
            ->whereIn('name', ['الفيزياء', 'الكيمياء', 'الأحياء'])
            ->pluck('id');

        if ($artsGradeIds->isNotEmpty() && $scienceOnlySubjectIds->isNotEmpty()) {
            DB::table('grade_level_subject')
                ->whereIn('grade_level_id', $artsGradeIds)
                ->whereIn('subject_id', $scienceOnlySubjectIds)
                ->delete();

            // Clean up any auto-created empty teaching_assignments for these subjects on arts track
            $candidateAssignmentIds = DB::table('teaching_assignments')
                ->whereIn('grade_level_id', $artsGradeIds)
                ->whereIn('subject_id', $scienceOnlySubjectIds)
                ->pluck('id');

            foreach ($candidateAssignmentIds as $assignmentId) {
                $hasGroups = DB::table('teaching_groups')->where('teaching_assignment_id', $assignmentId)->exists();
                $hasUnits = DB::table('curriculum_units')->where('teaching_assignment_id', $assignmentId)->exists();
                $hasSubs = DB::table('subscriptions')->where('teaching_assignment_id', $assignmentId)->exists();
                $hasSlots = DB::table('private_session_slots')->where('teaching_assignment_id', $assignmentId)->exists();

                if (! $hasGroups && ! $hasUnits && ! $hasSubs && ! $hasSlots) {
                    DB::table('teaching_assignments')->where('id', $assignmentId)->delete();
                } else {
                    DB::table('teaching_assignments')->where('id', $assignmentId)->update(['is_active' => false]);
                }
            }
        }

        Cache::forget('home.grades');
        Cache::forget('shared.active_grade_levels.v2');
        Cache::forget('platform_settings');
    }

    public function down(): void
    {
        $artsGradeIds = DB::table('grade_levels')
            ->whereIn('key', ['grade_10', 'grade_11_arts', 'grade_12_arts'])
            ->pluck('id');

        $generalScienceId = DB::table('subjects')->where('name', 'العلوم العامة')->value('id');
        if ($generalScienceId && $artsGradeIds->isNotEmpty()) {
            DB::table('grade_level_subject')
                ->whereIn('grade_level_id', $artsGradeIds)
                ->where('subject_id', $generalScienceId)
                ->delete();
        }
    }
};

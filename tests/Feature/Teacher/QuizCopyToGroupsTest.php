<?php
declare(strict_types=1);
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
uses(TestCase::class, RefreshDatabase::class);

it('copies a quiz as unpublished draft to selected same grade+subject groups and skips duplicates', function (): void {
    Role::findOrCreate('teacher', 'web');
    $teacher = User::factory()->create(['email_verified_at' => now()]); $teacher->assignRole('teacher');
    $assignment = TeachingAssignment::factory()->create(['teacher_id' => $teacher->id, 'grade_level_id' => GradeLevel::query()->firstOrFail()->id, 'subject_id' => Subject::query()->firstOrFail()->id]);
    $unit = CurriculumUnit::factory()->create(['teaching_assignment_id' => $assignment->id, 'is_published' => true]);
    $source = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id, 'name' => 'مجموعة أ']);
    $target = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id, 'name' => 'مجموعة ب']);
    $other = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id, 'name' => 'مجموعة ج']);
    $quiz = Quiz::factory()->withQuestions(2)->create(['curriculum_unit_id' => $unit->id, 'teaching_group_id' => $source->id, 'title' => 'كويز النسخ', 'is_active' => true]);

    $res = $this->actingAs($teacher)->postJson(route('teacher.groups.grading.copy', ['groupId' => $source->id, 'assessmentId' => $quiz->id]), ['mode' => 'selected', 'group_ids' => [$target->id]])
        ->assertOk();
    expect($res->json('results.0.status'))->toBe('copied');
    $copy = Quiz::query()->where('teaching_group_id', $target->id)->where('title', 'كويز النسخ')->firstOrFail();
    expect($copy->is_active)->toBeFalse()
        ->and($copy->questions()->count())->toBe(2)
        ->and($copy->questions->first()->options()->count())->toBe(4)
        ->and(Quiz::query()->where('teaching_group_id', $other->id)->exists())->toBeFalse();

    // Second copy to same target is skipped as duplicate; all-mode reaches the rest.
    $res2 = $this->actingAs($teacher)->postJson(route('teacher.groups.grading.copy', ['groupId' => $source->id, 'assessmentId' => $quiz->id]), ['mode' => 'all'])->assertOk();
    $statuses = collect($res2->json('results'))->keyBy('group_id');
    expect($statuses[$target->id]['status'])->toBe('already_exists')
        ->and($statuses[$other->id]['status'])->toBe('copied');
});

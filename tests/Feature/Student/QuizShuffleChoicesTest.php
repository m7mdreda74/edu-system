<?php
declare(strict_types=1);
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
uses(TestCase::class, RefreshDatabase::class);

it('shuffles MCQ choices per attempt when enabled and grading by option id still works', function (): void {
    Role::findOrCreate('student', 'web');
    $student = User::factory()->create(['email_verified_at' => now()]); $student->assignRole('student');
    $assignment = TeachingAssignment::factory()->create(['grade_level_id' => GradeLevel::query()->firstOrFail()->id, 'subject_id' => Subject::query()->firstOrFail()->id]);
    $unit = CurriculumUnit::factory()->create(['teaching_assignment_id' => $assignment->id, 'is_published' => true]);
    $group = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id]);
    Subscription::factory()->active()->create(['student_id' => $student->id, 'teaching_assignment_id' => $assignment->id, 'teaching_group_id' => $group->id]);
    $quiz = Quiz::factory()->withQuestions(3)->create(['curriculum_unit_id' => $unit->id, 'shuffle_choices' => true, 'max_attempts' => 5]);

    $orders = [];
    foreach (range(1, 3) as $i) {
        $res = $this->actingAs($student)->postJson(route('student.quiz.start', $quiz->id))->assertOk();
        $questions = $res->json('questions');
        expect($questions)->toHaveCount(3);
        foreach ($questions as $q) {
            $ids = array_column($q['options'], 'id');
            expect($ids)->toHaveCount(4);
            $sorted = $ids; sort($sorted);
            $expected = $quiz->questions->firstWhere('id', $q['id'])->options->pluck('id')->sort()->values()->all();
            expect($sorted)->toBe($expected); // same options, only order may differ
        }
        $orders[] = array_map(fn ($q) => array_column($q['options'], 'id'), $questions);
        // Answer everything correctly by id and submit: full score proves grading intact.
        $answers = [];
        foreach ($quiz->questions()->with('correctOptions')->get() as $q) $answers[$q->id] = $q->correctOptions->pluck('id')->all();
        $this->actingAs($student)->postJson(route('student.quiz.submit', $quiz->id), ['attempt_id' => $res->json('attempt_id'), 'answers' => $answers])
            ->assertOk()->assertJsonPath('score', 100);
    }
    // At least one attempt's order differs from the stored order (12 options shuffled).
    $stored = $quiz->questions->map(fn ($q) => $q->options->pluck('id')->all())->all();
    expect(collect($orders)->contains(fn ($o) => $o !== $stored))->toBeTrue();
});

it('keeps stored choice order when shuffle_choices is off', function (): void {
    Role::findOrCreate('student', 'web');
    $student = User::factory()->create(['email_verified_at' => now()]); $student->assignRole('student');
    $assignment = TeachingAssignment::factory()->create(['grade_level_id' => GradeLevel::query()->firstOrFail()->id, 'subject_id' => Subject::query()->firstOrFail()->id]);
    $unit = CurriculumUnit::factory()->create(['teaching_assignment_id' => $assignment->id, 'is_published' => true]);
    $group = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id]);
    Subscription::factory()->active()->create(['student_id' => $student->id, 'teaching_assignment_id' => $assignment->id, 'teaching_group_id' => $group->id]);
    $quiz = Quiz::factory()->withQuestions(2)->create(['curriculum_unit_id' => $unit->id]);
    expect((bool) $quiz->fresh()->shuffle_choices)->toBeFalse();
    $res = $this->actingAs($student)->postJson(route('student.quiz.start', $quiz->id))->assertOk();
    foreach ($res->json('questions') as $q) {
        expect(array_column($q['options'], 'id'))->toBe($quiz->questions->firstWhere('id', $q['id'])->options->pluck('id')->all());
    }
});

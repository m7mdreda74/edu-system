<?php

declare(strict_types=1);

use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Learning\Models\Worksheet;
use App\Domain\Learning\Models\WorksheetSubmission;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Quiz\Models\QuizAttempt;
use App\Domain\Quiz\Models\QuizQuestion;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function gradingFixture(): array
{
    Role::findOrCreate('teacher', 'web');
    $teacher = User::factory()->create(['email_verified_at' => now()]);
    $teacher->assignRole('teacher');
    $student = User::factory()->create();
    $assignment = TeachingAssignment::factory()->create([
        'teacher_id' => $teacher->id,
        'grade_level_id' => GradeLevel::query()->firstOrFail()->id,
    ]);
    $group = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id]);
    $unit = CurriculumUnit::factory()->create([
        'teaching_assignment_id' => $assignment->id,
        'academic_term_id' => AcademicTerm::currentOrNext()?->id,
    ]);

    return [$teacher, $student, $group, $unit];
}

it('lists group assessments with pending counts and grades a quiz attempt per question inside the group', function (): void {
    [$teacher, $student, $group, $unit] = gradingFixture();

    $quiz = Quiz::create(['curriculum_unit_id' => $unit->id, 'title' => 'تقييم ختامي', 'passing_score' => 50, 'is_active' => true]);
    $essay = QuizQuestion::create([
        'quiz_id' => $quiz->id, 'question_text' => 'اكتب أمر الطباعة', 'type' => 'essay',
        'points' => 2, 'order' => 1, 'model_answer' => 'Print("I am from Qatar")',
    ]);
    $attempt = QuizAttempt::factory()->create([
        'quiz_id' => $quiz->id, 'user_id' => $student->id, 'status' => 'needs_grading',
        'submitted_at' => now(), 'earned_points' => 0, 'total_points' => 2,
        'answers' => [$essay->id => ['type' => 'essay', 'text' => 'print("I am from Qatar")', 'earned_points' => null]],
    ]);
    QuizAttempt::factory()->create([
        'quiz_id' => $quiz->id, 'user_id' => $student->id, 'status' => 'graded',
        'submitted_at' => now()->subDay(), 'earned_points' => 1, 'total_points' => 2, 'score' => 50,
    ]);

    $this->actingAs($teacher)
        ->getJson(route('teacher.groups.grading.index', $group->id))
        ->assertOk()
        ->assertJsonPath('assessments.0.title', 'تقييم ختامي')
        ->assertJsonPath('assessments.0.pending_count', 1)
        ->assertJsonStructure(['assessments' => [['available_from','available_until','max_score','avg_percent','status_label']]]);

    $this->actingAs($teacher)
        ->getJson(route('teacher.groups.grading.submissions', ['groupId' => $group->id, 'kind' => 'quiz', 'assessmentId' => $quiz->id]))
        ->assertOk()
        ->assertJsonCount(2, 'submissions')
        ->assertJsonPath('submissions.1.attempt_number', 2);

    $this->actingAs($teacher)
        ->getJson(route('teacher.groups.grading.attempt', ['groupId' => $group->id, 'attemptId' => $attempt->id]))
        ->assertOk()
        ->assertJsonPath('questions.0.model_answer', 'Print("I am from Qatar")')
        ->assertJsonPath('navigation.position', 2)
        ->assertJsonCount(2, 'history');

    $this->actingAs($teacher)
        ->postJson(route('teacher.groups.grading.attempt.grade', ['groupId' => $group->id, 'attemptId' => $attempt->id]), [
            'scores' => [$essay->id => 2],
            'question_feedback' => [$essay->id => 'ممتاز'],
            'teacher_feedback' => 'أحسنت',
        ])
        ->assertOk()
        ->assertJsonPath('earned', 2);

    $attempt->refresh();
    expect($attempt->status)->toBe('graded')
        ->and($attempt->answers[$essay->id]['feedback'])->toBe('ممتاز')
        ->and($attempt->teacher_feedback)->toBe('أحسنت');
});

it('grades a worksheet submission inside the group and blocks other teachers', function (): void {
    [$teacher, $student, $group, $unit] = gradingFixture();

    $sheet = Worksheet::create([
        'curriculum_unit_id' => $unit->id, 'file_path' => 'private://worksheets/hw.pdf',
        'title' => 'تقييم تجريبي', 'type' => Worksheet::TYPE_HOMEWORK,
        'requires_submission' => true, 'max_score' => 10,
    ]);
    $sub = WorksheetSubmission::create([
        'worksheet_id' => $sheet->id, 'student_id' => $student->id,
        'submitted_file_path' => 'private://submissions/hw.pdf', 'submitted_at' => now(),
    ]);

    $this->actingAs($teacher)
        ->getJson(route('teacher.groups.grading.submission', ['groupId' => $group->id, 'submissionId' => $sub->id]))
        ->assertOk()
        ->assertJsonPath('submission.status', 'needs_grading')
        ->assertJsonCount(1, 'history');

    $this->actingAs($teacher)
        ->postJson(route('teacher.groups.grading.submission.grade', ['groupId' => $group->id, 'submissionId' => $sub->id]), [
            'score' => 7, 'teacher_feedback' => 'جيد',
        ])
        ->assertOk()->assertJsonPath('earned', 7);

    expect($sub->refresh()->score)->toBe(7);

    $other = User::factory()->create(['email_verified_at' => now()]);
    $other->assignRole('teacher');
    $this->actingAs($other)
        ->getJson(route('teacher.groups.grading.index', $group->id))
        ->assertNotFound();
});

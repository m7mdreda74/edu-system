<?php

declare(strict_types=1);

use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Scheduling\Models\PrivateLessonRequest;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function gradeScopeSetup(): array
{
    foreach (['admin', 'teacher', 'student', 'parent'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    $otherGrade = GradeLevel::where('key', 'grade_11_science')->firstOrFail();
    $subject = Subject::where('name', 'الرياضيات')->firstOrFail();

    $teacher = User::factory()->create(['is_active' => true]);
    $teacher->assignRole('teacher');

    $otherAssignment = TeachingAssignment::factory()->create([
        'teacher_id' => $teacher->id,
        'subject_id' => $subject->id,
        'grade_level_id' => $otherGrade->id,
        'is_active' => true,
        'private_monthly_price' => 50_000,
    ]);
    $otherGroup = TeachingGroup::factory()->create([
        'teaching_assignment_id' => $otherAssignment->id,
        'monthly_price' => 50_000,
        'capacity' => 10,
    ]);

    $student = User::factory()->create([
        'grade_level' => 'grade_10',
        'email_verified_at' => now(),
    ]);
    $student->assignRole('student');

    return compact('subject', 'otherAssignment', 'otherGroup', 'student');
}

it('shows a student only their own grade on home and grades pages', function () {
    ['student' => $student] = gradeScopeSetup();

    $this->actingAs($student)->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => expect(collect($page->toArray()['props']['grades'])->pluck('key')->all())
            ->toBe(['grade_10']));

    $this->actingAs($student)->get(route('grades.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => expect(collect($page->toArray()['props']['grades'])->pluck('key')->all())
            ->toBe(['grade_10']));
});

it('redirects a student away from another grade browse pages', function () {
    ['student' => $student, 'subject' => $subject] = gradeScopeSetup();

    $this->actingAs($student)
        ->get(route('grades.show', 'grade_11_science'))
        ->assertRedirect(route('student.my-grade'));

    $this->actingAs($student)
        ->get(route('subjects.teachers', ['gradeKey' => 'grade_11_science', 'subject' => $subject->id]))
        ->assertRedirect(route('student.my-grade'));
});

it('blocks a private lesson request for another grade', function () {
    ['student' => $student, 'otherAssignment' => $otherAssignment] = gradeScopeSetup();

    $this->actingAs($student)
        ->post(route('student.private-lesson-requests.store', $otherAssignment->id))
        ->assertSessionHas('error');

    expect(PrivateLessonRequest::count())->toBe(0);
});

it('blocks subscribing to another grade', function () {
    ['student' => $student, 'otherGroup' => $otherGroup] = gradeScopeSetup();

    $this->actingAs($student)
        ->post(route('student.subscribe.group', $otherGroup->id))
        ->assertSessionHas('error');
});

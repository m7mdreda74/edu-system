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

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['admin', 'teacher', 'student', 'parent'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    $this->ownGrade = GradeLevel::where('key', 'grade_10')->firstOrFail();
    $this->otherGrade = GradeLevel::where('key', 'grade_11_science')->firstOrFail();
    $this->subject = Subject::where('name', 'الرياضيات')->firstOrFail();

    $this->teacher = User::factory()->create(['is_active' => true]);
    $this->teacher->assignRole('teacher');

    $this->otherAssignment = TeachingAssignment::factory()->create([
        'teacher_id' => $this->teacher->id,
        'subject_id' => $this->subject->id,
        'grade_level_id' => $this->otherGrade->id,
        'is_active' => true,
        'private_monthly_price' => 50_000,
    ]);
    $this->otherGroup = TeachingGroup::factory()->create([
        'teaching_assignment_id' => $this->otherAssignment->id,
        'monthly_price' => 50_000,
        'capacity' => 10,
    ]);

    $this->student = User::factory()->create([
        'grade_level' => 'grade_10',
        'email_verified_at' => now(),
    ]);
    $this->student->assignRole('student');
});

it('shows a student only their own grade on home and grades pages', function () {
    $this->actingAs($this->student)->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => expect(collect($page->toArray()['props']['grades'])->pluck('key')->all())
            ->toBe(['grade_10']));

    $this->actingAs($this->student)->get(route('grades.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => expect(collect($page->toArray()['props']['grades'])->pluck('key')->all())
            ->toBe(['grade_10']));
});

it('redirects a student away from another grade browse pages', function () {
    $this->actingAs($this->student)
        ->get(route('grades.show', 'grade_11_science'))
        ->assertRedirect(route('student.my-grade'));

    $this->actingAs($this->student)
        ->get(route('subjects.teachers', ['gradeKey' => 'grade_11_science', 'subject' => $this->subject->id]))
        ->assertRedirect(route('student.my-grade'));
});

it('blocks a private lesson request for another grade', function () {
    $this->actingAs($this->student)
        ->post(route('student.private-lesson-requests.store', $this->otherAssignment->id))
        ->assertSessionHas('error');

    expect(PrivateLessonRequest::count())->toBe(0);
});

it('blocks subscribing to another grade and for a student with no grade', function () {
    $this->actingAs($this->student)
        ->post(route('student.subscribe.group', $this->otherGroup->id))
        ->assertSessionHas('error');

    $noGrade = User::factory()->create(['grade_level' => null, 'email_verified_at' => now()]);
    $noGrade->assignRole('student');

    $this->actingAs($noGrade)
        ->post(route('student.subscribe.group', $this->otherGroup->id))
        ->assertSessionHas('error');
});

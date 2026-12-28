<?php

declare(strict_types=1);

use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Learning\Models\LiveSession;
use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    foreach (['admin', 'teacher', 'student', 'parent'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    $this->teacher = User::factory()->create(['email_verified_at' => now()]);
    $this->teacher->assignRole('teacher');

    $this->assignment = TeachingAssignment::factory()->create([
        'teacher_id' => $this->teacher->id,
        'subject_id' => Subject::query()->firstOrFail()->id,
        'grade_level_id' => GradeLevel::query()->firstOrFail()->id,
        'accepts_private' => true,
        'private_monthly_price' => 30000,
    ]);
});

it('lets a teacher create a group and a private group with default capacity', function () {
    $this->actingAs($this->teacher)
        ->post(route('teacher.groups.store'), [
            'teaching_assignment_id' => $this->assignment->id,
            'name' => 'مجموعة السابع أ',
            'type' => 'group',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('teaching_groups', [
        'teaching_assignment_id' => $this->assignment->id,
        'name' => 'مجموعة السابع أ',
        'is_private' => false,
        'capacity' => 5,
        'monthly_price' => TeachingGroup::DEFAULT_MONTHLY_PRICE,
    ]);

    $this->actingAs($this->teacher)
        ->post(route('teacher.groups.store'), [
            'teaching_assignment_id' => $this->assignment->id,
            'name' => 'برايفت مسائي',
            'type' => 'private',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('teaching_groups', [
        'teaching_assignment_id' => $this->assignment->id,
        'name' => 'برايفت مسائي',
        'is_private' => true,
        'capacity' => 1,
        'monthly_price' => 30000,
    ]);
});

it('syncs weekly slots on the grid and blocks conflicts across group, private, and free sessions', function () {
    $groupA = TeachingGroup::factory()->create([
        'teaching_assignment_id' => $this->assignment->id,
        'name' => 'المجموعة أ',
        'capacity' => 10,
    ]);
    $groupB = TeachingGroup::factory()->create([
        'teaching_assignment_id' => $this->assignment->id,
        'name' => 'المجموعة ب',
        'capacity' => 10,
    ]);

    // 1. Confirm slots for Group A: Saturday 18:00-19:00
    $this->actingAs($this->teacher)
        ->post(route('teacher.teaching-schedule.groups.schedules.sync', $groupA->id), [
            'slots' => [
                ['day_of_week' => 6, 'start_time' => '18:00', 'end_time' => '19:00'],
            ],
            'replace' => false,
        ])
        ->assertSessionHasNoErrors();

    // 2. Group B cannot book Saturday 18:00-19:00 (conflict with Group A)
    $this->actingAs($this->teacher)
        ->post(route('teacher.teaching-schedule.groups.schedules.sync', $groupB->id), [
            'slots' => [
                ['day_of_week' => 6, 'start_time' => '18:00', 'end_time' => '19:00'],
            ],
        ])
        ->assertSessionHasErrors('slots');

    // 3. Free intro slot (day+hour only, no date) cannot conflict with Group A
    $this->actingAs($this->teacher)
        ->post(route('teacher.free-intro-sessions.store'), [
            'teaching_assignment_id' => $this->assignment->id,
            'slots' => [
                ['day_of_week' => 6, 'start_time' => '18:00', 'end_time' => '19:00'],
            ],
        ])
        ->assertSessionHasErrors('slots');

    // 4. Free intro slot on Sunday 16:00-17:00 succeeds without requiring a date
    $this->actingAs($this->teacher)
        ->post(route('teacher.free-intro-sessions.store'), [
            'teaching_assignment_id' => $this->assignment->id,
            'slots' => [
                ['day_of_week' => 0, 'start_time' => '16:00', 'end_time' => '17:00'],
            ],
        ])
        ->assertSessionHasNoErrors();

    $slot = PrivateSessionSlot::where('teaching_assignment_id', $this->assignment->id)
        ->where('is_free_intro', true)
        ->first();
    expect($slot)->not->toBeNull();

    // 5. Private group cannot conflict with the free intro slot on Sunday 16:00-17:00
    $this->actingAs($this->teacher)
        ->post(route('teacher.teaching-schedule.private-groups.store', $this->assignment->id), [
            'slots' => [
                ['day_of_week' => 0, 'start_time' => '16:00', 'end_time' => '17:00'],
            ],
        ])
        ->assertSessionHasErrors('start_time');

    // 6. Teacher can edit the free intro slot to Monday 17:00-18:00
    $this->actingAs($this->teacher)
        ->put(route('teacher.free-intro-sessions.update', $slot->id), [
            'day_of_week' => 1,
            'start_time' => '17:00',
            'end_time' => '18:00',
        ])
        ->assertSessionHasNoErrors();
});

it('links general science to grade 10 and arts track and removes physics/chemistry/biology from arts track', function () {
    $generalScience = Subject::where('name', 'العلوم العامة')->first();
    expect($generalScience)->not->toBeNull();

    $expectedGrades = GradeLevel::whereIn('key', ['grade_10', 'grade_11_arts', 'grade_12_arts'])->pluck('id');
    foreach ($expectedGrades as $gradeId) {
        expect(
            DB::table('grade_level_subject')
                ->where('grade_level_id', $gradeId)
                ->where('subject_id', $generalScience->id)
                ->exists()
        )->toBeTrue();
    }

    $artsGrades = GradeLevel::whereIn('key', ['grade_11_arts', 'grade_12_arts'])->pluck('id');
    $scienceOnly = Subject::whereIn('name', ['الفيزياء', 'الكيمياء', 'الأحياء'])->pluck('id');

    expect(
        DB::table('grade_level_subject')
            ->whereIn('grade_level_id', $artsGrades)
            ->whereIn('subject_id', $scienceOnly)
            ->exists()
    )->toBeFalse();
});

it('auto-schedules upcoming live sessions for fixed weekly schedules and displays exact Qatar time and full details on teacher dashboard', function () {
    $physics = Subject::where('name', 'الفيزياء')->first() ?? Subject::firstOrFail();
    $grade10 = GradeLevel::where('key', 'grade_10')->first() ?? GradeLevel::firstOrFail();

    $assignment = TeachingAssignment::factory()->create([
        'teacher_id' => $this->teacher->id,
        'subject_id' => $physics->id,
        'grade_level_id' => $grade10->id,
    ]);

    $group = TeachingGroup::factory()->create([
        'teaching_assignment_id' => $assignment->id,
        'name' => 'المجموعة الرابعة',
        'timezone' => 'Asia/Qatar',
        'is_active' => true,
    ]);

    // Fixed weekly schedule: Monday (1) & Thursday (4) at 20:00 (8:00 PM Qatar time)
    $this->actingAs($this->teacher)
        ->post(route('teacher.teaching-schedule.groups.schedules.sync', $group->id), [
            'slots' => [
                ['day_of_week' => 1, 'start_time' => '20:00', 'end_time' => '21:00'],
                ['day_of_week' => 4, 'start_time' => '20:00', 'end_time' => '21:00'],
            ],
            'replace' => true,
        ])
        ->assertSessionHasNoErrors();

    // Auto-created upcoming sessions must exist immediately without manual scheduling
    $sessions = LiveSession::where('teaching_group_id', $group->id)->orderBy('scheduled_at')->get();
    expect($sessions->count())->toBeGreaterThanOrEqual(2);

    // Every auto-scheduled session must land at 20:00 Asia/Qatar (NOT 17:00!)
    foreach ($sessions as $session) {
        $local = Carbon::parse($session->scheduled_at)->timezone('Asia/Qatar');
        expect($local->format('H:i'))->toBe('20:00');
        expect(in_array($local->dayOfWeek, [1, 4], true))->toBeTrue();
    }

    // Teacher Dashboard must show exact 8 مساءً (NOT 5 مساءً!) and full Grade + Subject + Group info
    $this->actingAs($this->teacher)
        ->get(route('teacher.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Teacher/Dashboard')
            ->has('upcoming_sessions', fn (AssertableInertia $list) => $list
                ->first(fn (AssertableInertia $item) => $item
                    ->where('group_name', 'المجموعة الرابعة')
                    ->where('subject_name', $physics->name)
                    ->where('grade_name', $grade10->name)
                    ->where('time_formatted', '8 مساءً')
                    ->where('is_auto', true)
                    ->where('room_url', route('live-sessions.room', $sessions->first()->id))
                    ->etc()
                )
                ->etc()
            )
        );
});

it('allows manual extra live session scheduling for ad-hoc classes without fixed schedules', function () {
    $tomorrow = Carbon::now('Asia/Qatar')->addDays(2)->format('Y-m-d');

    $this->actingAs($this->teacher)
        ->post(route('teacher.live-sessions.store'), [
            'source_type' => 'extra',
            'is_free' => true,
            'scheduled_date' => $tomorrow,
            'scheduled_time' => '20:00',
            'title' => 'حصة مراجعة إضافية مجانية',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $session = LiveSession::where('teacher_id', $this->teacher->id)
        ->where('title', 'حصة مراجعة إضافية مجانية')
        ->first();

    expect($session)->not->toBeNull();
    expect(Carbon::parse($session->scheduled_at)->timezone('Asia/Qatar')->format('H:i'))->toBe('20:00');
});

<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Academic\Models\GradeLevel;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TeacherCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_teacher_clears_public_teacher_caches(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');
        GradeLevel::query()->firstOrCreate(['key' => 'grade_10'], ['name' => 'الصف العاشر']);

        foreach (['home.featured_teachers', 'public.teacher_directory', 'home.featured_teachers.grade_10', 'public.teacher_directory.grade_10'] as $key) {
            Cache::put($key, ['stale'], 900);
        }

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.users.destroy', $teacher->id))
            ->assertRedirect();

        foreach (['home.featured_teachers', 'public.teacher_directory', 'home.featured_teachers.grade_10', 'public.teacher_directory.grade_10'] as $key) {
            $this->assertNull(Cache::get($key), $key);
        }
    }
}

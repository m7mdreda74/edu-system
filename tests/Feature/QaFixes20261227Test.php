<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Learning\Models\Worksheet;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Regression coverage for the 2026-12-27 QA audit fixes (H1-H3 + medium/low). */
class QaFixes20261227Test extends TestCase
{
    use RefreshDatabase;

    public function test_subjects_redirects_to_grades_browse(): void
    {
        $this->get('/subjects')->assertRedirect('/grades');
    }

    public function test_unknown_page_is_branded_arabic_404(): void
    {
        $this->get('/this-page-does-not-exist-qa')
            ->assertNotFound()
            ->assertSee('الصفحة غير موجودة')
            ->assertSee('بوابة المجد التعليمية')
            ->assertSee('العودة للرئيسية');
    }

    public function test_electronic_gateway_return_urls_never_500(): void
    {
        // Manual Vodafone Cash stays the only live path and gateway return
        // routes stay unregistered, but drivers building return URLs must
        // not throw RouteNotFoundException if PAYMENT_GATEWAY is flipped.
        foreach (['checkout.success', 'checkout.cancel', 'checkout.mock_gateway'] as $name) {
            $this->assertFalse(Route::has($name), "Unexpected route {$name}");
        }

        $this->assertStringContainsString('/checkout/success?payment_id=7',
            \App\Infrastructure\Payment\Gateways\GatewayReturnUrl::success(7));
        $this->assertStringContainsString('/checkout/cancel',
            \App\Infrastructure\Payment\Gateways\GatewayReturnUrl::cancel());
        $this->assertStringContainsString('/checkout/mock-gateway?ref=abc',
            \App\Infrastructure\Payment\Gateways\GatewayReturnUrl::mock('abc'));
    }

    public function test_teacher_can_authorize_direct_assessment_upload(): void
    {
        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.vercel_blob.enabled' => true,
            'services.vercel_blob.store_id' => 'teststore123',
        ]);
        Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');

        $this->actingAs($teacher)
            ->postJson(route('teacher.assessments.authorize-upload'), [
                'extension' => 'pdf',
                'content_type' => 'application/pdf',
                'file_size' => 6 * 1024 * 1024,
            ])
            ->assertOk()
            ->assertJsonStructure(['authorization', 'pathname', 'max_bytes'])
            ->assertJsonPath('max_bytes', 10 * 1024 * 1024);

        // Over the 10MB promise is rejected with an Arabic message.
        $this->actingAs($teacher)
            ->postJson(route('teacher.assessments.authorize-upload'), [
                'extension' => 'pdf',
                'content_type' => 'application/pdf',
                'file_size' => 11 * 1024 * 1024,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file_size');
    }

    public function test_student_without_subscription_cannot_authorize_submission_upload(): void
    {
        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.vercel_blob.enabled' => true,
            'services.vercel_blob.store_id' => 'teststore123',
        ]);
        Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
        $student = User::factory()->create();
        $student->assignRole('student');

        $worksheet = Worksheet::create([
            'curriculum_unit_id' => null,
            'title' => 'تقييم تجريبي',
            'file_path' => 'private://placeholder',
            'type' => 'paper_exam',
            'requires_submission' => true,
            'is_active' => true,
        ]);

        $this->actingAs($student)
            ->postJson(route('student.assessments.authorize-upload', ['worksheetId' => $worksheet->id]), [
                'extension' => 'pdf',
                'content_type' => 'application/pdf',
                'file_size' => 1024,
            ])
            ->assertForbidden();
    }

    public function test_placeholder_worksheet_download_is_arabic_404(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $worksheet = Worksheet::create([
            'curriculum_unit_id' => null,
            'title' => 'تقييم بدون ملف',
            'file_path' => 'private://placeholder',
            'type' => 'paper_exam',
            'requires_submission' => true,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('learning.worksheet.download', $worksheet->id))
            ->assertNotFound()
            ->assertSee('لا يوجد ملف مرفق');
    }

    public function test_teacher_homework_dialog_finalizes_direct_blob_upload(): void
    {
        // Regression: «إدارة الواجبات» dialog posted multipart to server-side
        // PrivateBlobStorage, which fails in production under OIDC
        // («تعذر رفع الملف إلى التخزين الدائم»). It must accept a completed
        // direct-to-Blob upload like the paper-assessment route.
        foreach (['teacher'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $teacher = User::factory()->create(['email_verified_at' => now()]);
        $teacher->assignRole('teacher');
        $assignment = \App\Domain\Scheduling\Models\TeachingAssignment::factory()->create([
            'teacher_id' => $teacher->id,
            'subject_id' => \App\Domain\Academic\Models\Subject::factory()->create()->id,
            'grade_level_id' => \App\Domain\Academic\Models\GradeLevel::query()->firstOrFail()->id,
        ]);
        $group = \App\Domain\Scheduling\Models\TeachingGroup::factory()->create([
            'teaching_assignment_id' => $assignment->id,
        ]);
        \App\Domain\Academic\Models\CurriculumUnit::factory()->create([
            'teaching_assignment_id' => $assignment->id,
            'academic_term_id' => \App\Domain\Academic\Models\AcademicTerm::query()->firstOrFail()->id,
        ]);

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.vercel_blob.enabled' => true,
            'services.vercel_blob.store_id' => '1sxstfwepd7zn41q',
        ]);
        $blobUrl = 'https://1sxstfwepd7zn41q.private.blob.vercel-storage.com/worksheets/'.$teacher->id.'/homework.pdf';

        $this->actingAs($teacher)
            ->post(route('teacher.worksheets.store', ['groupId' => $group->id]), [
                'title' => 'واجب منزلي تجريبي',
                'type' => 'homework',
                'requires_submission' => true,
                'blob_url' => $blobUrl,
                'blob_pathname' => 'worksheets/'.$teacher->id.'/homework.pdf',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('worksheets', [
            'title' => 'واجب منزلي تجريبي',
            'type' => 'homework',
            'file_path' => $blobUrl,
        ]);
    }
}

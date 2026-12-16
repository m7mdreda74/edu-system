<?php

declare(strict_types=1);

use App\Application\Payment\Services\PaymentService;
use App\Domain\Payment\Models\Coupon;
use App\Domain\Payment\Models\Payment;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\User;
use App\Support\HtmlSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['admin', 'teacher', 'student', 'parent'] as $role) {
        Role::findOrCreate($role, 'web');
    }
});

it('never returns the OTP code and caps verify attempts per phone', function (): void {
    $parent = User::factory()->create(['phone' => '+97450000011']);
    $parent->assignRole('parent');

    $this->postJson(route('otp.send'), ['phone' => '50000011'])
        ->assertOk()
        ->assertJsonMissingPath('dev_code');

    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('otp.verify'), ['phone' => '50000011', 'code' => '000000'])
            ->assertStatus(422);
    }

    // Even the correct (testing) code is refused after the attempt cap.
    $this->postJson(route('otp.verify'), ['phone' => '50000011', 'code' => '123456'])
        ->assertStatus(422);
    $this->assertGuest();
});

it('refuses OTP login for admin accounts', function (): void {
    $admin = User::factory()->create(['phone' => '+97450000012']);
    $admin->assignRole('admin');

    $this->postJson(route('otp.send'), ['phone' => '50000012'])->assertOk();
    $this->postJson(route('otp.verify'), ['phone' => '50000012', 'code' => '123456'])
        ->assertStatus(403);
    $this->assertGuest();
});

it('logs out via GET and rotates the remember token', function (): void {
    $user = User::factory()->create();
    $user->assignRole('student');
    $oldToken = $user->remember_token;

    $this->actingAs($user)->get('/logout')->assertRedirect('/');
    $this->assertGuest();
    expect($user->fresh()->remember_token)->not->toBe($oldToken);
});

it('blocks a teacher from creating an assessment in another teacher group', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('teacher');
    $intruder = User::factory()->create();
    $intruder->assignRole('teacher');

    $assignment = TeachingAssignment::factory()->create(['teacher_id' => $owner->id]);
    $group = TeachingGroup::factory()->create(['teaching_assignment_id' => $assignment->id]);

    $this->actingAs($intruder)
        ->post(route('teacher.assessments.store'), [
            'title' => 'تقييم دخيل',
            'type' => 'homework',
            'teaching_group_id' => $group->id,
        ])
        ->assertForbidden();
});

it('treats pending receipts as coupon reservations and rechecks at approval', function (): void {
    $student = User::factory()->create();
    $student->assignRole('student');
    $subscription = Subscription::factory()->create([
        'student_id' => $student->id,
        'monthly_price' => 10000,
    ]);
    $coupon = Coupon::factory()->create([
        'code' => 'ONEUSE',
        'usage_limit' => 1,
        'used_count' => 0,
        'is_active' => true,
    ]);
    Payment::factory()->create([
        'user_id' => $student->id,
        'subscription_id' => $subscription->id,
        'coupon_id' => $coupon->id,
        'status' => Payment::STATUS_PENDING_VERIFICATION,
        'gateway' => Payment::GATEWAY_VODAFONE_CASH,
    ]);

    // The single use is already reserved by the pending receipt.
    $this->actingAs($student)
        ->postJson(route('checkout.coupon.check'), [
            'coupon_code' => 'ONEUSE',
            'subscription_id' => $subscription->id,
        ])
        ->assertStatus(422);

    // Approval beyond the limit is refused and leaves the payment pending.
    $coupon->update(['used_count' => 1]);
    $payment = Payment::firstOrFail();
    expect(fn () => app(PaymentService::class)->completeSuccessfulPayment($payment))
        ->toThrow(LogicException::class);
    expect($payment->fresh()->status)->toBe(Payment::STATUS_PENDING_VERIFICATION);
});

it('sanitizes stored rich text', function (): void {
    $clean = HtmlSanitizer::clean('<p onclick="x()">مرحبا <script>alert(1)</script><a href="javascript:alert(1)">رابط</a> <strong>مهم</strong></p>');

    expect($clean)->toContain('<strong>مهم</strong>')
        ->not->toContain('script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:');
});

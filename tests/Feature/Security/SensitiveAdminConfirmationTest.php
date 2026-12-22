<?php

declare(strict_types=1);

use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Payment\Models\Payment;
use App\Domain\Settings\Models\PlatformSetting;
use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('requires recent password confirmation for production admin mutations', function (): void {
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    config(['app.env' => 'production']);
    $originalValue = PlatformSetting::where('key', 'platform_name')->value('value');

    $this->actingAs($admin)
        ->post(route('admin.settings.update'), [
            'settings' => [[
                'key' => 'platform_name',
                'value' => 'blocked until confirmation',
                'type' => 'string',
            ]],
        ])
        ->assertRedirect(route('password.confirm'));

    expect(PlatformSetting::where('key', 'platform_name')->value('value'))
        ->toBe($originalValue);

    $this->actingAs($admin)
        ->postJson(route('admin.settings.update'), [
            'settings' => [[
                'key' => 'platform_name',
                'value' => 'blocked until confirmation',
                'type' => 'string',
            ]],
        ])
        ->assertStatus(423)
        ->assertJsonPath('message', 'يجب تأكيد كلمة المرور قبل تنفيذ هذا الإجراء الإداري.')
        ->assertJsonPath('redirect', route('password.confirm'));

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => now()->timestamp])
        ->post(route('admin.settings.update'), [
            'settings' => [[
                'key' => 'platform_name',
                'value' => 'confirmed admin change',
                'type' => 'string',
            ]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PlatformSetting::where('key', 'platform_name')->value('value'))
        ->toBe('confirmed admin change');
});

it('answers Inertia admin mutations with 423 instead of a redirect that loses the operation', function (): void {
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    config(['app.env' => 'production']);

    $this->actingAs($admin)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post(route('admin.academic-terms.store'), [
            'year_label' => '2031/2032',
            'term_number' => 1,
            'name' => 'الفصل الأول',
            'starts_on' => '2031-09-01',
            'ends_on' => '2032-01-15',
        ])
        ->assertStatus(423)
        ->assertJsonPath('redirect', route('password.confirm'));

    expect(AcademicTerm::where('year_label', '2031/2032')->count())->toBe(0);
});

it('executes the held admin operation after one correct password confirmation and never on a wrong one', function (): void {
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    config(['app.env' => 'production']);

    $payment = Payment::create([
        'user_id' => User::factory()->create()->id,
        'amount' => 10000,
        'currency' => 'EGP',
        'gateway' => Payment::GATEWAY_VODAFONE_CASH,
        'status' => Payment::STATUS_PENDING_VERIFICATION,
        'sender_phone' => '01000000000',
    ]);

    // Wrong password: confirmation fails and nothing executes.
    $this->actingAs($admin)
        ->postJson(route('password.confirm'), ['password' => 'wrong-password'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    $this->actingAs($admin)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post(route('admin.payments.reject', $payment), ['reason' => 'الإيصال غير واضح.'])
        ->assertStatus(423);

    expect($payment->fresh()->status)->toBe(Payment::STATUS_PENDING_VERIFICATION)
        ->and($payment->fresh()->reviewed_by)->toBeNull();

    // Correct password confirmed in place (JSON), then the original
    // operations run on the first replay: an addition and a receipt reject.
    $this->actingAs($admin)
        ->postJson(route('password.confirm'), ['password' => 'password'])
        ->assertOk()
        ->assertJsonPath('message', 'تم تأكيد كلمة المرور.')
        ->assertJson(fn ($json) => $json->whereType('confirmed_until', 'integer')->etc());

    $this->actingAs($admin)
        ->post(route('admin.academic-terms.store'), [
            'year_label' => '2031/2032',
            'term_number' => 1,
            'name' => 'الفصل الأول',
            'starts_on' => '2031-09-01',
            'ends_on' => '2032-01-15',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(AcademicTerm::where('year_label', '2031/2032')->count())->toBe(1);

    $this->actingAs($admin)
        ->post(route('admin.payments.reject', $payment), ['reason' => 'الإيصال غير واضح.'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($payment->fresh()->status)->toBe(Payment::STATUS_FAILED)
        ->and($payment->fresh()->reviewed_by)->toBe($admin->id);

    // A second replay cannot execute the decision again.
    $this->actingAs($admin)
        ->post(route('admin.payments.reject', $payment), ['reason' => 'محاولة مكررة.'])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect($payment->fresh()->review_notes)->toBe('الإيصال غير واضح.');
});

<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Domain\Payment\Models\Payment;
use App\Domain\User\Models\User;
use App\Infrastructure\Payment\Gateways\SkipCashGateway;
use App\Infrastructure\Payment\PaymentGatewayInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ElectronicReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_gateway_is_the_default_and_fails_closed(): void
    {
        // Manual (Vodafone Cash review) is the default and has no gateway
        // object; resolving one must fail closed instead of silently
        // falling back to a real gateway.
        config()->set('services.payment.gateway', 'manual');
        app()->forgetInstance(PaymentGatewayInterface::class);

        try {
            app(PaymentGatewayInterface::class);
            $this->fail('Expected InvalidArgumentException for the manual gateway.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('manual', $e->getMessage());
        }
    }

    public function test_resolves_skipcash_gateway_when_explicitly_configured(): void
    {
        config()->set('services.payment.gateway', 'skipcash');
        app()->forgetInstance(PaymentGatewayInterface::class);

        $gateway = app(PaymentGatewayInterface::class);

        $this->assertInstanceOf(SkipCashGateway::class, $gateway);
        $this->assertSame('skipcash', $gateway->getGatewayName());
    }

    public function test_student_can_view_their_electronic_receipt(): void
    {
        $student = User::factory()->create([
            'phone' => '97455556666',
        ]);

        $payment = Payment::create([
            'user_id'         => $student->id,
            'amount'          => 45000,
            'original_amount' => 45000,
            'currency'        => 'QAR',
            'gateway'         => 'skipcash',
            'gateway_ref'     => 'SKP-TEST-12345',
            'status'          => Payment::STATUS_PAID,
            'paid_at'         => now(),
        ]);

        $response = $this->actingAs($student)->get(route('payments.invoice', $payment->id));

        $response->assertOk();
    }
    public function test_pending_payment_has_no_official_invoice_and_is_private(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();
        $payment = Payment::create([
            'user_id' => $student->id,
            'amount' => 45000,
            'original_amount' => 45000,
            'currency' => 'QAR',
            'gateway' => Payment::GATEWAY_VODAFONE_CASH,
            'status' => Payment::STATUS_PENDING_VERIFICATION,
            'paid_at' => null,
        ]);

        // No official invoice is issued for an unpaid/pending payment, and
        // viewing it must not create one as a side effect.
        $this->actingAs($student)->get(route('payments.invoice', $payment))
            ->assertStatus(422);
        $this->assertDatabaseMissing('invoices', ['payment_id' => $payment->id]);

        $this->actingAs($other)->get(route('payments.invoice', $payment))->assertForbidden();
    }

}

<?php

declare(strict_types=1);

namespace Database\Factories\Domain\Payment;

use App\Domain\Subscription\Models\Subscription;
use App\Domain\Payment\Models\Payment;
use App\Domain\User\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'user_id'         => User::factory(),
            'subscription_id' => Subscription::factory(),
            'coupon_id'       => null,
            'amount'          => 50_000,
            'original_amount' => 50_000,
            'currency'        => 'QAR',
            'gateway'         => Payment::GATEWAY_VODAFONE_CASH,
            // Manual payments have no gateway reference; a fixed string
            // collided with the unique (gateway, gateway_ref) index.
            'gateway_ref'     => null,
            'sender_phone'    => '01000000001',
            'status'          => Payment::STATUS_PENDING_VERIFICATION,
            'receipt_path'    => 'receipts/test-receipt.jpg',
            'paid_at'         => null,
        ];
    }

    public function paid(): static
    {
        return $this->state([
            'status'  => Payment::STATUS_PAID,
            'paid_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(['status' => Payment::STATUS_FAILED]);
    }

    public function refunded(): static
    {
        return $this->state(['status' => Payment::STATUS_REFUNDED]);
    }
}

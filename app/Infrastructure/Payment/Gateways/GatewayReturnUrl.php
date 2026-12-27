<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Gateways;

use Illuminate\Support\Facades\Route;

/**
 * Return URLs for electronic gateways.
 *
 * Manual Vodafone Cash review is the only live payment path and the
 * checkout.success/cancel/mock_gateway routes are intentionally not
 * registered. Drivers must still be able to build return URLs without a
 * RouteNotFoundException 500 if PAYMENT_GATEWAY is flipped, so fall back
 * to the plain path (branded 404) until those routes + verified webhooks
 * are implemented and registered.
 */
final class GatewayReturnUrl
{
    public static function success(int|string $paymentId): string
    {
        return Route::has('checkout.success')
            ? route('checkout.success', ['payment_id' => $paymentId])
            : url('/checkout/success?payment_id='.urlencode((string) $paymentId));
    }

    public static function cancel(): string
    {
        return Route::has('checkout.cancel')
            ? route('checkout.cancel')
            : url('/checkout/cancel');
    }

    public static function mock(string $ref): string
    {
        return Route::has('checkout.mock_gateway')
            ? route('checkout.mock_gateway', ['ref' => $ref])
            : url('/checkout/mock-gateway?ref='.urlencode($ref));
    }
}

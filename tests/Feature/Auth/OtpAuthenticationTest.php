<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OtpAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_an_otp_to_a_valid_phone_number(): void
    {
        $response = $this->postJson(route('otp.send'), [
            'phone' => '55556666',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonMissingPath('dev_code');

        $this->assertTrue(Cache::has('otp_code_97455556666'));

        // Only a hash is stored — never the plaintext code.
        $payload = Cache::get('otp_code_97455556666');
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('hash', $payload);
        $this->assertNotSame('123456', $payload['hash']);
    }

    public function test_verifies_otp_and_logs_in_an_existing_user(): void
    {
        $user = User::factory()->create([
            'phone'     => '97455556666',
            'is_active' => true,
        ]);

        // End-to-end through the real send endpoint: in testing the code is
        // the fixed '123456', stored hashed by the controller.
        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertOk()
            ->assertJsonMissingPath('dev_code');

        $response = $this->postJson(route('otp.verify'), [
            'phone' => '55556666',
            'code'  => '123456',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertAuthenticatedAs($user);

        // Single-use: the code cannot be replayed.
        $this->assertFalse(Cache::has('otp_code_97455556666'));
    }

    public function test_rejects_an_incorrect_otp_code(): void
    {
        $this->postJson(route('otp.send'), ['phone' => '55556666'])->assertOk();

        $response = $this->postJson(route('otp.verify'), [
            'phone' => '55556666',
            'code'  => '999999',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertGuest();
    }

    public function test_otp_fails_closed_in_production_without_a_delivery_webhook(): void
    {
        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        config()->set('services.otp.webhook_url', null);

        $this->postJson(route('otp.send'), ['phone' => '1234'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'رقم الجوال يجب أن يكون 8 أرقام.']);

        // No delivery channel configured: fail closed, and the code is
        // never disclosed in the response.
        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertStatus(503)
            ->assertJson(['success' => false])
            ->assertJsonMissingPath('dev_code');

        $this->assertFalse(Cache::has('otp_code_97455556666'));
    }

    public function test_otp_in_production_delivers_via_webhook_without_disclosing_the_code(): void
    {
        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        config()->set('services.otp.webhook_url', 'https://otp.example.test/deliver');

        $deliveredCode = null;
        Http::fake(function (Request $request) use (&$deliveredCode) {
            $deliveredCode = $request['code'];

            return Http::response(['ok' => true], 200);
        });

        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonMissingPath('dev_code');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://otp.example.test/deliver'
            && $request['phone'] === '+97455556666'
            && is_string($request['code'])
            && strlen($request['code']) === 6);
        $this->assertNotEmpty($deliveredCode);

        $this->postJson(route('otp.verify'), ['phone' => '55556666', 'code' => $deliveredCode])
            ->assertOk()
            ->assertJson(['success' => true]);
    }
}

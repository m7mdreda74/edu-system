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

    private function useProductionOtp(): void
    {
        $this->app['env'] = 'production';
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }

    private function configureWhatsAppOtp(array $overrides = []): void
    {
        config()->set('services.whatsapp_otp', array_merge([
            'enabled' => true,
            'access_token' => 'test-token',
            'phone_number_id' => '1234567890',
            'template_name' => 'otp_login',
            'template_language' => 'ar',
            'graph_version' => 'v21.0',
        ], $overrides));
    }

    public function test_otp_in_production_delivers_via_whatsapp_authentication_template(): void
    {
        $this->useProductionOtp();
        $this->configureWhatsAppOtp();
        config()->set('services.otp.webhook_url', null);

        $deliveredCode = null;
        Http::fake(function (Request $request) use (&$deliveredCode) {
            $deliveredCode = $request['template']['components'][0]['parameters'][0]['text'];

            return Http::response(['messages' => [['id' => 'wamid.test']]], 200);
        });

        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonMissingPath('dev_code');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://graph.facebook.com/v21.0/1234567890/messages'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request['messaging_product'] === 'whatsapp'
                && $request['to'] === '97455556666'
                && $request['type'] === 'template'
                && $request['template']['name'] === 'otp_login'
                && $request['template']['language']['code'] === 'ar'
                && $request['template']['components'][1]['sub_type'] === 'url'
                && $request['template']['components'][1]['parameters'][0]['text']
                    === $request['template']['components'][0]['parameters'][0]['text'];
        });
        $this->assertNotEmpty($deliveredCode);

        $this->postJson(route('otp.verify'), ['phone' => '55556666', 'code' => $deliveredCode])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_whatsapp_otp_disabled_falls_back_to_webhook(): void
    {
        $this->useProductionOtp();
        $this->configureWhatsAppOtp(['enabled' => false]);
        config()->set('services.otp.webhook_url', 'https://otp.example.test/deliver');

        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://otp.example.test/deliver');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_whatsapp_otp_enabled_but_incomplete_fails_closed(): void
    {
        $this->useProductionOtp();
        $this->configureWhatsAppOtp(['access_token' => '']);
        config()->set('services.otp.webhook_url', null);

        Http::fake();

        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertStatus(503)
            ->assertJson(['success' => false])
            ->assertJsonMissingPath('dev_code');

        Http::assertNothingSent();
        $this->assertFalse(Cache::has('otp_code_97455556666'));
    }

    public function test_whatsapp_otp_meta_error_fails_closed_without_storing_code(): void
    {
        $this->useProductionOtp();
        $this->configureWhatsAppOtp();
        config()->set('services.otp.webhook_url', null);

        Http::fake(['graph.facebook.com/*' => Http::response([
            'error' => ['code' => 132001, 'error_subcode' => 0, 'message' => 'Template does not exist'],
        ], 400)]);

        $this->postJson(route('otp.send'), ['phone' => '55556666'])
            ->assertStatus(503)
            ->assertJson(['success' => false])
            ->assertJsonMissingPath('dev_code');

        $this->assertFalse(Cache::has('otp_code_97455556666'));
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Official WhatsApp Cloud API (Meta) delivery for OTP codes.
 *
 * Disabled by default (WHATSAPP_OTP_ENABLED=false). When enabled it sends
 * the code through a Meta-approved Authentication template; Meta fixes the
 * template text and requires the code in the body parameter and in the
 * copy-code button parameter. All settings come from env only — no token
 * is ever stored in code or in the database.
 */
class WhatsAppOtpService
{
    public function enabled(): bool
    {
        return (bool) config('services.whatsapp_otp.enabled', false);
    }

    public function configured(): bool
    {
        return $this->enabled()
            && $this->accessToken() !== ''
            && $this->phoneNumberId() !== ''
            && $this->templateName() !== '';
    }

    public function send(string $phone, string $code): bool
    {
        if (! $this->configured()) {
            return false;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return false;
        }

        $url = 'https://graph.facebook.com/' . $this->graphVersion()
            . '/' . $this->phoneNumberId() . '/messages';

        try {
            $response = Http::timeout(8)
                ->connectTimeout(3)
                ->acceptJson()
                ->withToken($this->accessToken())
                ->post($url, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $digits,
                    'type' => 'template',
                    'template' => [
                        'name' => $this->templateName(),
                        'language' => ['code' => $this->templateLanguage()],
                        'components' => [
                            [
                                'type' => 'body',
                                'parameters' => [
                                    ['type' => 'text', 'text' => $code],
                                ],
                            ],
                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => '0',
                                'parameters' => [
                                    ['type' => 'text', 'text' => $code],
                                ],
                            ],
                        ],
                    ],
                ]);

            if ($response->successful()) {
                return true;
            }

            // Log Meta's error code only — never the token or the OTP code.
            Log::warning('WhatsApp OTP delivery failed.', [
                'status' => $response->status(),
                'error_code' => $response->json('error.code'),
                'error_subcode' => $response->json('error.error_subcode'),
            ]);

            return false;
        } catch (Throwable $e) {
            Log::warning('WhatsApp OTP delivery exception.', [
                'exception' => $e::class,
            ]);

            return false;
        }
    }

    private function accessToken(): string
    {
        return trim((string) config('services.whatsapp_otp.access_token', ''));
    }

    private function phoneNumberId(): string
    {
        return trim((string) config('services.whatsapp_otp.phone_number_id', ''));
    }

    private function templateName(): string
    {
        return trim((string) config('services.whatsapp_otp.template_name', ''));
    }

    private function templateLanguage(): string
    {
        $language = trim((string) config('services.whatsapp_otp.template_language', 'ar'));

        return $language !== '' ? $language : 'ar';
    }

    private function graphVersion(): string
    {
        $version = trim((string) config('services.whatsapp_otp.graph_version', 'v21.0'));

        return preg_match('/^v\d+\.\d+$/', $version) === 1 ? $version : 'v21.0';
    }
}

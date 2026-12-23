<?php

use App\Domain\Settings\Models\PlatformSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Encrypt payment-gateway credentials already stored in platform_settings.
 * Rows written before PlatformSetting started encrypting secret keys hold
 * plaintext; this rewrites them as ciphertext with the application key.
 * Idempotent: values that already decrypt are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (PlatformSetting::SECRET_KEYS as $key) {
            $row = DB::table('platform_settings')->where('key', $key)->first();

            if (! $row || $row->value === null || $row->value === '') {
                continue;
            }

            try {
                Crypt::decryptString($row->value);
                continue; // Already encrypted.
            } catch (DecryptException) {
                // Plaintext legacy value: encrypt it in place.
            }

            DB::table('platform_settings')
                ->where('id', $row->id)
                ->update(['value' => Crypt::encryptString($row->value)]);
        }
    }

    public function down(): void
    {
        foreach (PlatformSetting::SECRET_KEYS as $key) {
            $row = DB::table('platform_settings')->where('key', $key)->first();

            if (! $row || $row->value === null || $row->value === '') {
                continue;
            }

            try {
                $plain = Crypt::decryptString($row->value);
            } catch (DecryptException) {
                continue;
            }

            DB::table('platform_settings')
                ->where('id', $row->id)
                ->update(['value' => $plain]);
        }
    }
};

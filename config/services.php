<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'fatora' => [
        'api_key' => env('FATORA_API_KEY'),
    ],

    'skipcash' => [
        'client_id'  => env('SKIPCASH_CLIENT_ID'),
        'key_id'     => env('SKIPCASH_KEY_ID'),
        'secret_key' => env('SKIPCASH_SECRET_KEY'),
        'live'       => env('SKIPCASH_LIVE', false),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'tap' => [
        'secret_key' => env('TAP_SECRET_KEY'),
        'publishable_key' => env('TAP_PUBLISHABLE_KEY'),
    ],

    'payment' => [
        // Manual receipt review is the live payment path; a gateway must be
        // opted into explicitly via PAYMENT_GATEWAY (skipcash|fatora|stripe|tap).
        // Gateway secrets are read from env only -- never store them in the
        // platform_settings table (see FINAL_REPORT section 3, H2).
        'gateway' => env('PAYMENT_GATEWAY', 'manual'),
    ],

    'vercel_blob' => [
        'enabled' => filter_var(env('VERCEL', false), FILTER_VALIDATE_BOOLEAN)
            && (
                trim((string) env('BLOB_STORE_ID', '')) !== ''
                || trim((string) env('BLOB_READ_WRITE_TOKEN', '')) !== ''
            ),
        'store_id' => env('BLOB_STORE_ID'),
        'token' => env('BLOB_READ_WRITE_TOKEN'),
        'oidc_token' => env('VERCEL_OIDC_TOKEN'),
        'handle_url' => env('BLOB_UPLOAD_HANDLE_URL', '/api/blob-upload'),
        'download_handle_url' => env('BLOB_DOWNLOAD_HANDLE_URL', '/api/blob-download'),
        // Server-to-server Node handlers used when the Blob store is
        // OIDC-only (no BLOB_READ_WRITE_TOKEN): PHP signs a short-lived
        // APP_KEY token and the Node function uses Vercel OIDC credentials.
        'put_handle_url' => env('BLOB_PUT_HANDLE_URL', '/api/blob-put'),
        'verify_handle_url' => env('BLOB_VERIFY_HANDLE_URL', '/api/blob-verify'),
        'serverless' => filter_var(env('VERCEL', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'video_streaming' => [
        'provider' => env('VIDEO_STREAMING_PROVIDER', 'cloudflare_stream'),
        'playback_ttl' => (int) env('VIDEO_PLAYBACK_TTL', 900),
    ],

    'cloudflare_stream' => [
        'account_id' => env('CLOUDFLARE_STREAM_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_STREAM_API_TOKEN'),
        'api_base_url' => env('CLOUDFLARE_STREAM_API_BASE_URL', 'https://api.cloudflare.com/client/v4/accounts/'.env('CLOUDFLARE_STREAM_ACCOUNT_ID')),
        'playback_host' => env('CLOUDFLARE_STREAM_PLAYBACK_HOST'),
        'webhook_secret' => env('CLOUDFLARE_STREAM_WEBHOOK_SECRET'),
        'webhook_tolerance' => (int) env('CLOUDFLARE_STREAM_WEBHOOK_TOLERANCE', 300),
        'upload_ttl' => (int) env('CLOUDFLARE_STREAM_UPLOAD_TTL', 3600),
        'max_duration_seconds' => (int) env('VIDEO_MAX_DURATION_SECONDS', 14400),
        'timeout' => (int) env('CLOUDFLARE_STREAM_TIMEOUT', 20),
    ],

    'vercel' => [
        'cron_secret' => env('CRON_SECRET'),
    ],

    'turnstile' => [
        'enabled' => filter_var(env('TURNSTILE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'siteverify_url' => env(
            'TURNSTILE_SITEVERIFY_URL',
            'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        ),
        'timeout' => (int) env('TURNSTILE_TIMEOUT', 5),
    ],

    'otp' => [
        // Legacy generic delivery webhook; WhatsApp below is preferred when
        // enabled. Secrets come from env only.
        'webhook_url' => env('OTP_DELIVERY_WEBHOOK_URL'),
        'webhook_token' => env('OTP_DELIVERY_WEBHOOK_TOKEN'),
    ],

    'whatsapp_otp' => [
        // Official WhatsApp Cloud API (Meta) Authentication template.
        // Disabled by default: nothing is sent until WHATSAPP_OTP_ENABLED
        // is true AND the token, phone number id and approved template
        // name are set in the Vercel Dashboard (Production), followed by
        // a redeploy so the build-time config cache picks them up.
        'enabled' => filter_var(env('WHATSAPP_OTP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'template_name' => env('WHATSAPP_OTP_TEMPLATE_NAME'),
        'template_language' => env('WHATSAPP_OTP_TEMPLATE_LANGUAGE', 'ar'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
    ],

    'jitsi' => [
        // Use a self-hosted/private Jitsi domain in production. There is no
        // public-deployment fallback in production: an unset JITSI_DOMAIN
        // leaves this empty and the room controller fails closed.
        // `meet.jit.si` remains the local/testing convenience default only.
        // `?:` so an empty JITSI_DOMAIN= in .env counts as unset (env()
        // would otherwise return '' and defeat the local/testing default).
        'domain' => env('JITSI_DOMAIN') ?: (env('APP_ENV') === 'production' ? '' : 'meet.jit.si'),
        // Leave these blank for an anonymous deployment. Configure both when
        // the Jitsi server uses JWT/token authentication.
        'app_id' => env('JITSI_APP_ID'),
        'app_secret' => env('JITSI_APP_SECRET'),
        // JaaS (8x8) RS256: private key PEM + key id from the JaaS console.
        'private_key' => env('JITSI_PRIVATE_KEY'),
        'kid' => env('JITSI_KID'),
        // Fail closed in production: JWT auth is required unless an operator
        // explicitly sets JITSI_REQUIRE_AUTH=false (local anonymous testing
        // only). Configure JITSI_APP_ID/JITSI_APP_SECRET with the private host.
        'require_auth' => filter_var(
            env('JITSI_REQUIRE_AUTH', env('APP_ENV') === 'production'),
            FILTER_VALIDATE_BOOLEAN
        ),
        'token_ttl' => (int) env('JITSI_TOKEN_TTL', 21600),
        'whiteboard' => [
            'enabled' => filter_var(env('JITSI_WHITEBOARD_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'collab_server_base_url' => env('JITSI_WHITEBOARD_COLLAB_SERVER'),
            'user_limit' => (int) env('JITSI_WHITEBOARD_USER_LIMIT', 30),
        ],
        'recording' => [
            // This is Jitsi's server-side file recording, not browser-local recording.
            'enabled' => filter_var(env('JITSI_FILE_RECORDINGS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            // Start recording as soon as the teacher joins a live room. The
            // Jitsi file-recording service must be configured separately.
            'auto_start' => filter_var(env('JITSI_FILE_RECORDINGS_AUTO_START', true), FILTER_VALIDATE_BOOLEAN),
            'allowed_hosts' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('JITSI_RECORDING_ALLOWED_HOSTS', '')),
            ))),
        ],
    ],

];

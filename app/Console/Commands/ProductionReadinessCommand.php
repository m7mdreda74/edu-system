<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Extracted verbatim from routes/console.php (FINAL_REPORT section 3, M15)
 * so the readiness gate is unit-testable. Signature/purpose unchanged.
 *
 * Two deliberate corrections while extracting:
 * - CRON_SECRET is read from services.vercel.cron_secret (the key the
 *   VerifyCronSecret middleware actually uses); the closure read the
 *   non-existent services.cron.secret, so it always reported FAIL.
 * - QUEUE_CONNECTION=sync is accepted: with no worker on Vercel, sync is
 *   the configuration that actually delivers queued notifications inline.
 *   A durable backend still requires a confirmed external worker.
 */
class ProductionReadinessCommand extends Command
{
    protected $signature = 'audit:production-readiness';

    protected $description = 'Check production security, Jitsi, artifact, and migration readiness without printing secrets';

    public function handle(): int
    {
        $checks = [];
        $check = function (string $name, bool $passed, string $detail) use (&$checks): void {
            $checks[] = [$passed ? 'PASS' : 'FAIL', $name, $detail];
        };

        $check('APP_ENV', config('app.env') === 'production', 'must be production');
        $check('APP_DEBUG', config('app.debug') === false, 'must be false');
        $check('APP_KEY', filled(config('app.key')), 'configured without displaying its value');
        $check('CRON_SECRET', filled(config('services.vercel.cron_secret')), 'configured without displaying its value');

        if (config('app.env') === 'production') {
            $queueDriver = (string) config('queue.default');
            $durableQueue = ! in_array($queueDriver, ['sync', 'null'], true);
            $check(
                'Queue connection',
                $queueDriver === 'sync' || $durableQueue,
                'sync (inline delivery, no worker) or a durable queue backend; never null',
            );
            $check(
                'Queue worker',
                $queueDriver === 'sync' || ($durableQueue && (bool) config('queue.worker_confirmed')),
                'not needed with sync; a durable backend needs an external worker confirmed with a staging job',
            );

            $cacheStore = (string) config('cache.default');
            $sharedCacheStores = ['database', 'dynamodb', 'memcached', 'redis'];
            $check(
                'Shared cache',
                in_array($cacheStore, $sharedCacheStores, true),
                'file/array cache is not safe for serverless locks and rate limits',
            );
            $check('GD image processing', extension_loaded('gd'), 'PHP GD is required for image upload conversion');

            if ((bool) config('services.vercel_blob.serverless')) {
                $blobStoreId = trim((string) config('services.vercel_blob.store_id', ''));
                $blobCredential = filled(config('services.vercel_blob.oidc_token'))
                    || filled(config('services.vercel_blob.token'));

                $check('Vercel Blob store', $blobStoreId !== '', 'BLOB_STORE_ID is required for serverless private storage');
                $check(
                    'Vercel Blob credentials',
                    $blobCredential,
                    'VERCEL_OIDC_TOKEN or BLOB_READ_WRITE_TOKEN is required for private storage',
                );
            }
        }

        $jitsiDomain = strtolower(trim((string) config('services.jitsi.domain')));
        $jitsiPrivate = (bool) config('services.jitsi.require_auth');
        $check('Jitsi domain', $jitsiDomain !== '' && $jitsiDomain !== 'meet.jit.si', 'use the approved production Jitsi host');
        $check('Jitsi authentication', $jitsiPrivate && filled(config('services.jitsi.app_id')) && filled(config('services.jitsi.app_secret')), 'JWT authentication and credentials are required');
        $check('Jitsi file recordings', (bool) config('services.jitsi.recording.enabled'), 'server-side recording must be enabled');
        $check('Jitsi automatic recording', (bool) config('services.jitsi.recording.auto_start'), 'automatic recording must be enabled');
        $check('Recording allowed hosts', count(config('services.jitsi.recording.allowed_hosts', [])) > 0, 'configure HTTPS recording hosts');

        if ($jitsiDomain !== '' && $jitsiDomain !== 'meet.jit.si') {
            $check('Jitsi whiteboard backend', filled(config('services.jitsi.whiteboard.collab_server_base_url')), 'configure the collaboration backend');
        }

        if (config('services.turnstile.enabled')) {
            $check('Turnstile', filled(config('services.turnstile.site_key')) && filled(config('services.turnstile.secret_key')), 'site and secret keys are required when enabled');
        }

        $artifactPaths = [
            base_path('.env'),
        ];

        foreach (glob(base_path('.env.*')) ?: [] as $artifactPath) {
            if (basename($artifactPath) !== '.env.example') {
                $artifactPaths[] = $artifactPath;
            }
        }

        foreach (glob(base_path('*.zip')) ?: [] as $artifactPath) {
            $artifactPaths[] = $artifactPath;
        }

        foreach (glob(base_path('database/*.sqlite*')) ?: [] as $artifactPath) {
            $artifactPaths[] = $artifactPath;
        }

        foreach (glob(base_path('storage/logs/*.log*')) ?: [] as $artifactPath) {
            $artifactPaths[] = $artifactPath;
        }

        foreach (array_unique($artifactPaths) as $artifactPath) {
            $artifact = ltrim(str_replace('\\', '/', str_replace(base_path(), '', $artifactPath)), '/');
            $check("Artifact {$artifact}", ! is_file($artifactPath), 'must not be present in the deployment workspace');
        }

        try {
            $check('audit_events table', Schema::hasTable('audit_events'), 'migration must be applied');
            $check('payments receipt hash', Schema::hasColumn('payments', 'receipt_sha256'), 'payment integrity migration must be applied');
            $check('payments teacher snapshot', Schema::hasColumn('payments', 'teacher_id'), 'payment integrity migration must be applied');
            $check('payments idempotency key', Schema::hasColumn('payments', 'idempotency_key'), 'payment idempotency migration must be applied');
            $paymentIndexes = collect(Schema::getIndexes('payments'))->pluck('name');
            $requiredPaymentIndexes = collect([
                'idx_payments_status_created',
                'idx_payments_user_status_created',
                'idx_payments_teacher_payout_date',
            ]);
            $check(
                'payments query indexes',
                $requiredPaymentIndexes->diff($paymentIndexes)->isEmpty(),
                'payment query index migration must be applied',
            );
        } catch (\Throwable) {
            $check('database connection', false, 'could not inspect the configured database');
        }

        $this->table(['Status', 'Check', 'Requirement'], $checks);
        $failures = collect($checks)->where('0', 'FAIL')->count();

        if ($failures > 0) {
            $this->error("Production readiness failed: {$failures} check(s) need attention.");

            return 1;
        }

        $this->info('Production readiness checks passed.');

        return 0;
    }
}

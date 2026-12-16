<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\User\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Revokes remember-me and database sessions after a credential change (H7). */
final class SessionRevoker
{
    public static function revokeAll(User $user, ?string $exceptSessionId = null): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->save();

        try {
            if (Schema::hasTable('sessions')) {
                $query = DB::table('sessions')->where('user_id', $user->id);
                if ($exceptSessionId) {
                    $query->where('id', '!=', $exceptSessionId);
                }
                $query->delete();
            }
        } catch (Throwable) {
            // Cookie sessions cannot be revoked server-side; remember_token
            // rotation above still kills remember-me resurrection.
        }
    }
}

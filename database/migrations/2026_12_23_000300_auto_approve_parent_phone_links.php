<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Linking by phone is automatic now: approve parent-initiated
        // requests still waiting on student approval.
        DB::table('parent_student_links')
            ->where('status', 'pending')
            ->whereColumn('requested_by_user_id', 'parent_user_id')
            ->update([
                'status' => 'approved',
                'verified_at' => now(),
                'expires_at' => null,
                'responded_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Approved links stay approved.
    }
};

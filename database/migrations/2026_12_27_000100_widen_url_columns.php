<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * URL/path columns were varchar(255) while validation allows up to 2048
 * characters (and private Blob URLs can exceed 255), so a long-but-valid
 * URL 500'd on Postgres. Widen every URL/path column that stores external
 * URLs or Blob URLs to text.
 */
return new class extends Migration
{
    /** @var array<string, array<string, bool>> table => column => nullable */
    private array $columns = [
        'group_materials' => [
            'video_url' => true,
            'attachment_path' => true,
        ],
        'live_sessions' => [
            'recording_url' => true,
        ],
        'users' => [
            'intro_video_url' => true,
            'intro_video_thumbnail' => true,
            'avatar' => true,
            'profile_cover' => true,
        ],
        'courses' => [
            'thumbnail' => true,
        ],
        'worksheets' => [
            'file_path' => false,
        ],
        'worksheet_submissions' => [
            'submitted_file_path' => false,
        ],
        'payments' => [
            'receipt_path' => true,
        ],
        'teacher_payouts' => [
            'receipt_path' => true,
        ],
        'chat_messages' => [
            'attachment_path' => true,
        ],
        'invoices' => [
            'pdf_path' => true,
        ],
    ];

    public function up(): void
    {
        foreach ($this->columns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column => $nullable) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($column, $nullable): void {
                    $definition = $blueprint->text($column);
                    if ($nullable) {
                        $definition->nullable();
                    }
                    $definition->change();
                });
            }
        }
    }

    public function down(): void
    {
        // Narrowing back to varchar(255) can fail/truncate when longer URLs
        // were stored meanwhile; only run where data is known to fit.
        foreach ($this->columns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column => $nullable) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($column, $nullable): void {
                    $definition = $blueprint->string($column);
                    if ($nullable) {
                        $definition->nullable();
                    }
                    $definition->change();
                });
            }
        }
    }
};

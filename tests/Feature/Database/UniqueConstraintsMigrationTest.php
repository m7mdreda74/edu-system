<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('creates the missing unique indexes and the parent link status index', function (): void {
    $indexNames = fn (string $table): array => collect(Schema::getIndexes($table))->pluck('name')->all();

    expect($indexNames('invoices'))->toContain('invoices_payment_id_unique')
        ->and($indexNames('payments'))->toContain('payments_gateway_gateway_ref_unique')
        ->and($indexNames('live_session_attendees'))->toContain('live_session_attendees_session_user_unique')
        ->and($indexNames('teacher_payouts'))->toContain('teacher_payouts_teacher_period_unique')
        ->and($indexNames('parent_student_links'))->toContain('idx_parent_student_links_status');
});

it('marks those indexes as unique', function (): void {
    $uniqueNames = fn (string $table): array => collect(Schema::getIndexes($table))
        ->filter(fn (array $index): bool => (bool) ($index['unique'] ?? false))
        ->pluck('name')
        ->all();

    expect($uniqueNames('invoices'))->toContain('invoices_payment_id_unique')
        ->and($uniqueNames('payments'))->toContain('payments_gateway_gateway_ref_unique')
        ->and($uniqueNames('live_session_attendees'))->toContain('live_session_attendees_session_user_unique')
        ->and($uniqueNames('teacher_payouts'))->toContain('teacher_payouts_teacher_period_unique');
});

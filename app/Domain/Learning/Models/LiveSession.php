<?php

declare(strict_types=1);

namespace App\Domain\Learning\Models;

use App\Domain\Scheduling\Models\PrivateSessionSlot;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\User\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A live Jitsi classroom. It belongs either to a weekly group or to a booked
 * private slot — never to both.
 */
class LiveSession extends Model
{
    /** A live room is stale after the longest supported class plus a buffer. */
    private const LIVE_WINDOW_HOURS = 12;

    /** Client rule: room entry opens at the scheduled time and locks one hour later. */
    public const ENTRY_WINDOW_MINUTES = 60;

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_LIVE = 'live';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'teacher_id',
        'teaching_group_id',
        'private_session_slot_id',
        'title',
        'description',
        'scheduled_at',
        'started_at',
        'ended_at',
        'status',
        'recording_url',
        'is_published_as_lesson',
        'lesson_id',
        'is_free',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_published_as_lesson' => 'boolean',
            'is_free' => 'boolean',
        ];
    }

    // ─── Relationships ────────────────────────────────────────────

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function teachingGroup(): BelongsTo
    {
        return $this->belongsTo(TeachingGroup::class, 'teaching_group_id');
    }

    public function group(): BelongsTo
    {
        return $this->teachingGroup();
    }

    public function privateSessionSlot(): BelongsTo
    {
        return $this->belongsTo(PrivateSessionSlot::class, 'private_session_slot_id');
    }

    /** The recording, once published as material. */
    public function material(): BelongsTo
    {
        return $this->belongsTo(GroupMaterial::class, 'lesson_id');
    }

    /** Permanent attendance rows used by the teacher's post-class report. */
    public function attendees(): HasMany
    {
        return $this->hasMany(LiveSessionAttendee::class, 'live_session_id');
    }

    public function apology(): HasOne
    {
        return $this->hasOne(LiveSessionApology::class, 'live_session_id');
    }

    // ─── Domain Helpers ────────────────────────────────────────────

    public function isLive(): bool
    {
        return $this->status === self::STATUS_LIVE
            && $this->started_at !== null
            && $this->started_at->greaterThanOrEqualTo(now()->subHours(self::LIVE_WINDOW_HOURS));
    }

    public function entryWindowOpen(): bool
    {
        if ($this->scheduled_at === null) {
            return false;
        }

        $now = now();

        return $now->greaterThanOrEqualTo($this->scheduled_at)
            && $now->lessThanOrEqualTo($this->scheduled_at->copy()->addMinutes(self::ENTRY_WINDOW_MINUTES));
    }

    public function isPrivate(): bool
    {
        return $this->private_session_slot_id !== null;
    }

    public function isOverdueUnstarted(int $bufferHours = 2): bool
    {
        return $this->status === self::STATUS_SCHEDULED
            && $this->started_at === null
            && $this->scheduled_at !== null
            && $this->scheduled_at->lessThanOrEqualTo(now()->subHours($bufferHours));
    }

    public function scopeForStudent(Builder $query, int $studentId): Builder
    {
        // A student has exactly one grade: sessions of any other grade never
        // surface, even via a stale booking/subscription.
        $gradeKey = \App\Domain\User\Models\User::whereKey($studentId)->value('grade_level');

        return $query->when(filled($gradeKey), fn (Builder $q) => $q->where(function (Builder $query) use ($gradeKey): void {
            $query->whereHas('teachingGroup.assignment.gradeLevel', fn (Builder $g) => $g->where('key', $gradeKey))
                ->orWhereHas('privateSessionSlot.assignment.gradeLevel', fn (Builder $g) => $g->where('key', $gradeKey));
        }))->where(function (Builder $query) use ($studentId): void {
            $query->whereHas(
                'teachingGroup.activeBookings',
                fn (Builder $bookings) => $bookings->where('student_id', $studentId),
            )->orWhereHas(
                'teachingGroup.subscriptions',
                fn (Builder $subscriptions) => $subscriptions
                    ->where('student_id', $studentId)
                    ->active(),
            )->orWhereHas(
                'privateSessionSlot.booking',
                fn (Builder $booking) => $booking
                    ->where('student_id', $studentId)
                    ->where('status', 'confirmed'),
            );
        });
    }

    /** Scheduled future classes plus any class that is currently live. */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where(function (Builder $live): void {
                $live->where('status', self::STATUS_LIVE)
                    ->whereNotNull('started_at')
                    ->where('started_at', '>=', now()->subHours(self::LIVE_WINDOW_HOURS));
            })
                ->orWhere(function (Builder $scheduled): void {
                    $scheduled->where('status', self::STATUS_SCHEDULED)
                        ->where('scheduled_at', '>=', now());
                });
        });
    }
}

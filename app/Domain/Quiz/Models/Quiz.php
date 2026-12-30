<?php

declare(strict_types=1);

namespace App\Domain\Quiz\Models;

use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Learning\Models\GroupMaterial;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quiz extends Model
{
    use HasFactory;

    protected static function newFactory(): \Database\Factories\Domain\Quiz\QuizFactory
    {
        return new \Database\Factories\Domain\Quiz\QuizFactory();
    }

    const MAX_QUIZ_ATTEMPTS = 3;

    protected $fillable = [
        'curriculum_unit_id',
        'lesson_id',
        'teaching_group_id',
        'title',
        'passing_score',
        'time_limit_minutes',
        'available_from',
        'available_until',
        'allow_late_submission',
        'max_attempts',
        'is_active',
        'category', 'grade_release', 'aggregation', 'instant_feedback',
        'shuffle_questions', 'shuffle_choices', 'allow_review', 'allow_navigation',
        'show_correct_answer', 'skip_correct_on_retry', 'result_show_question', 'result_show_answer', 'result_show_score', 'result_show_feedback',
    ];

    public const CATEGORIES = ['formative' => 'تقييم بنائي', 'unit_test' => 'اختبار وحدة', 'short' => 'تقييم قصير'];

    protected function casts(): array
    {
        return [
            'passing_score'         => 'integer',
            'time_limit_minutes'    => 'integer',
            'available_from'        => 'datetime',
            'available_until'       => 'datetime',
            'allow_late_submission' => 'boolean',
            'max_attempts'          => 'integer',
            'is_active'             => 'boolean',
            'instant_feedback' => 'boolean', 'shuffle_questions' => 'boolean', 'shuffle_choices' => 'boolean',
            'allow_review' => 'boolean', 'allow_navigation' => 'boolean',
            'show_correct_answer' => 'boolean', 'skip_correct_on_retry' => 'boolean', 'result_show_question' => 'boolean', 'result_show_answer' => 'boolean', 'result_show_score' => 'boolean', 'result_show_feedback' => 'boolean',
            'teaching_group_id'     => 'integer',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(CurriculumUnit::class, 'curriculum_unit_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Scheduling\Models\TeachingGroup::class, 'teaching_group_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(GroupMaterial::class, 'lesson_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(QuizQuestion::class)->orderBy('order');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class);
    }

    public function hasTimeLimit(): bool
    {
        return $this->time_limit_minutes !== null;
    }

    /** Sitting the exam is allowed now. If late submissions are enabled, allow after available_until. */
    public function isOpen(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->available_from !== null && $this->available_from->isFuture()) {
            return false;
        }

        if ($this->available_until !== null && $this->available_until->isPast()) {
            return (bool) $this->allow_late_submission;
        }

        return true;
    }

    public function isLateWindow(): bool
    {
        return $this->available_until !== null && $this->available_until->isPast() && (bool) $this->allow_late_submission;
    }

    /** "متاح من 2026-01-12 08:00 إلى 2026-01-20 20:00" */
    public function windowLabel(): string
    {
        $from  = $this->available_from?->format('Y-m-d H:i');
        $until = $this->available_until?->format('Y-m-d H:i');

        return match (true) {
            $from !== null && $until !== null => "متاح من {$from} إلى {$until}",
            $from !== null                    => "متاح من {$from}",
            $until !== null                   => "متاح حتى {$until}",
            default                           => 'متاح في أي وقت',
        };
    }
}

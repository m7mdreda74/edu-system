<?php

declare(strict_types=1);

namespace App\Domain\Learning\Models;

use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Quiz\Models\Quiz;
use Database\Factories\Domain\Learning\GroupMaterialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * "الدرس" — one lesson of a unit: the explanation video, the booklet the
 * teacher uploads, and the homework hanging off it. Subscribed students see it;
 * everyone else only sees the ones flagged as a free preview.
 */
class GroupMaterial extends Model
{
    use HasFactory, SoftDeletes;

    protected static function newFactory(): GroupMaterialFactory
    {
        return new GroupMaterialFactory;
    }

    protected $table = 'group_materials';

    protected $fillable = [
        'curriculum_unit_id',
        'academic_term_id',
        'title',
        'video_url',
        'video_path',
        'active_lesson_video_id',
        'duration_seconds',
        'order',
        'is_free_preview',
        'attachment_path',
        'description',
        'is_published',
        'publish_at',
    ];

    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'order' => 'integer',
            'is_free_preview' => 'boolean',
            'is_published' => 'boolean',
            'publish_at' => 'datetime',
        ];
    }

    public function isVisibleToStudents(): bool
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'is_published')) return true;
        return ($this->is_published === null || (bool) $this->is_published) && ($this->publish_at === null || $this->publish_at->lte(now()));
    }
    public function scopeVisibleToStudents($query)
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'is_published')) return $query;
        return $query->where('is_published', true)->where(fn($q)=>$q->whereNull('publish_at')->orWhere('publish_at','<=',now()));
    }

    // ─── Relationships ────────────────────────────────────────────

    public function unit(): BelongsTo
    {
        return $this->belongsTo(CurriculumUnit::class, 'curriculum_unit_id');
    }

    public function progress(): HasMany
    {
        return $this->hasMany(LessonProgress::class, 'lesson_id');
    }

    public function worksheets(): HasMany
    {
        return $this->hasMany(Worksheet::class, 'lesson_id');
    }

    /** "التقييم" — a lesson carries at most one. */
    public function homework(): HasOne
    {
        return $this->hasOne(Worksheet::class, 'lesson_id')
            ->where('type', Worksheet::TYPE_HOMEWORK);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(LessonQuestion::class, 'lesson_id');
    }

    public function quizzes(): HasMany
    {
        return $this->hasMany(Quiz::class, 'lesson_id');
    }

    /** "كويز الدرس" — a lesson carries at most one primary drill quiz. */
    public function quiz(): HasOne
    {
        return $this->hasOne(Quiz::class, 'lesson_id');
    }

    /** The live class that published this protected recording, if any. */
    public function liveSession(): HasOne
    {
        return $this->hasOne(LiveSession::class, 'lesson_id');
    }

    public function lessonVideos(): HasMany
    {
        return $this->hasMany(LessonVideo::class, 'group_material_id');
    }

    public function activeLessonVideo(): BelongsTo
    {
        return $this->belongsTo(LessonVideo::class, 'active_lesson_video_id');
    }

    public function latestLessonVideo(): HasOne
    {
        return $this->hasOne(LessonVideo::class, 'group_material_id')->latestOfMany('generation');
    }

    public function getIsLiveRecordingAttribute(): bool
    {
        return $this->relationLoaded('liveSession')
            ? $this->liveSession !== null
            : $this->liveSession()->exists();
    }

    // ─── Domain Helpers ────────────────────────────────────────────

    /**
     * Lesson counts keyed by teaching assignment. A group can no longer
     * `withCount('materials')` — the lessons hang off the assignment's units —
     * so screens that list groups resolve the number in one query here.
     *
     * @param  iterable<int>  $assignmentIds
     * @return Collection<int, int>
     */
    public static function countsByAssignment(iterable $assignmentIds): Collection
    {
        return self::query()
            ->join('curriculum_units', 'curriculum_units.id', '=', 'group_materials.curriculum_unit_id')
            ->whereIn('curriculum_units.teaching_assignment_id', Collection::wrap($assignmentIds)->all())
            ->groupBy('curriculum_units.teaching_assignment_id')
            ->selectRaw('curriculum_units.teaching_assignment_id as assignment_id, count(*) as total')
            ->pluck('total', 'assignment_id')
            ->mapWithKeys(fn ($total, $assignmentId) => [(int) $assignmentId => (int) $total]);
    }
}

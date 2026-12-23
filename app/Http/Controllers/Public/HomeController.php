<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The front door. A visitor picks their grade, which opens the subjects, which
 * opens the teachers who teach them.
 *
 * Controller: 5 responsibilities only
 *   1. Validate (no input here)
 *   2. Authorize (public — no auth needed)
 *   3. Call Repository/Service
 *   4. Return Response
 *   5. Handle Exceptions (via Laravel's global handler)
 */
class HomeController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $studentGrade = ($user?->isStudent() && filled($user->grade_level)) ? $user->grade_level : null;
        $grades = $this->activeGrades()
            ->when(($user?->isStudent() && filled($user->grade_level)), fn ($g) => $g->where('key', $studentGrade)->values());

        $featuredTeachers = Cache::remember(
            ($user?->isStudent() && filled($user->grade_level)) ? 'home.featured_teachers.' . ($studentGrade ?? 'none') : 'home.featured_teachers',
            900,
            function () use ($studentGrade, $user) {
            return User::role('teacher')
                ->where('is_active', true)
                ->when(($user?->isStudent() && filled($user->grade_level)), fn ($q) => $q->whereHas(
                    'teachingAssignments',
                    fn ($a) => $a->where('is_active', true)
                        ->whereHas('gradeLevel', fn ($g) => $g->where('key', $studentGrade)),
                ))
                ->orderByDesc('is_featured')
                ->take(8)
                ->withAvg([
                    'reviewsReceived as approved_rating' => fn ($query) => $query->where('is_approved', true),
                ], 'rating')
                ->with([
                    'subject:id,name,name_en,icon,image',
                    'teachingAssignments' => fn ($query) => $query
                        ->where('is_active', true)
                        ->when(($user?->isStudent() && filled($user->grade_level)), fn ($a) => $a->whereHas(
                            'gradeLevel',
                            fn ($g) => $g->where('key', $studentGrade),
                        ))
                        ->with('subject:id,name,name_en,icon,image'),
                ])
                ->get(['id', 'name', 'subject_id', 'bio', 'headline', 'avatar', 'intro_video_url', 'intro_video_thumbnail', 'years_experience'])
                ->map(function (User $teacher) {
                    $subject = $teacher->subject ?? $teacher->teachingAssignments->first()?->subject;

                    return [
                        'id' => $teacher->id,
                        'name' => $teacher->name,
                        'headline' => $teacher->headline,
                        'bio' => $teacher->bio,
                        'avatar' => $teacher->avatar,
                        'intro_video_url' => $teacher->intro_video_url,
                        'intro_video_thumbnail' => $teacher->intro_video_thumbnail,
                        'years_experience' => $teacher->years_experience,
                        'rating' => round((float) ($teacher->approved_rating ?? 0), 1),
                        'subject' => $subject ? [
                            'id' => $subject->id,
                            'name' => $subject->name,
                            'name_en' => $subject->name_en,
                            'icon' => $subject->icon,
                            'image' => $subject->image,
                        ] : null,
                        'subjects' => $teacher->teachingAssignments
                            ->pluck('subject.name')
                            ->filter()
                            ->unique()
                            ->values(),
                    ];
                })
                ->values();
            });

        $term = AcademicTerm::currentOrNext();

        return Inertia::render('Public/Home', [
            'term' => $term ? [
                'name' => $term->fullName(),
                'starts_on' => $term->starts_on?->toDateString(),
                'ends_on' => $term->ends_on?->toDateString(),
                'is_current' => $term->isCurrent(),
                'provisional' => $term->is_provisional,
            ] : null,
            'grades' => $grades,
            'featuredTeachers' => $featuredTeachers,
        ]);
    }

    public function grades(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Public/Grades', [
            'grades' => $this->activeGrades()
                ->when(($user?->isStudent() && filled($user->grade_level)), fn ($g) => $g->where('key', $user->grade_level)->values()),
        ]);
    }

    private function activeGrades(): Collection
    {
        return Cache::remember('home.grades', 1800, function () {
            $subjectCounts = GradeLevel::where('is_active', true)
                ->withCount('subjects')
                ->pluck('subjects_count', 'id');

            $teacherCounts = TeachingAssignment::where('is_active', true)
                ->get(['grade_level_id', 'teacher_id'])
                ->groupBy('grade_level_id')
                ->map(fn ($assignments) => $assignments->pluck('teacher_id')->unique()->count());

            $hasCurriculumCol = \Illuminate\Support\Facades\Schema::hasColumn('grade_levels', 'curriculum');
            $columns = ['id', 'key', 'name', 'name_en', 'stage', 'track'];
            if ($hasCurriculumCol) {
                $columns[] = 'curriculum';
            }

            return GradeLevel::where('is_active', true)
                ->orderBy('id')
                ->get($columns)
                ->map(fn (GradeLevel $grade) => [
                    'id' => $grade->id,
                    'key' => $grade->key,
                    'name' => $grade->name,
                    'name_en' => $grade->name_en,
                    'stage' => $grade->stage,
                    'stage_label' => $grade->stageLabel(),
                    'track' => $grade->track,
                    'track_label' => $grade->trackLabel(),
                    'curriculum' => $grade->curriculum ?? 'qatari',
                    'curriculum_label' => $grade->curriculumLabel(),
                    'subjects_count' => (int) ($subjectCounts[$grade->id] ?? 0),
                    'teachers_count' => (int) ($teacherCounts->get($grade->id, 0)),
                ])
                ->values();
        });
    }

    public function about(): Response
    {
        return Inertia::render('Public/About');
    }

    public function contact(): Response
    {
        $turnstileSiteKey = config('services.turnstile.enabled')
            ? trim((string) config('services.turnstile.site_key'))
            : '';

        return Inertia::render('Public/Contact', [
            'turnstileSiteKey' => $turnstileSiteKey,
        ]);
    }

    public function ourApps(): Response
    {
        return Inertia::render('Public/OurApps');
    }

    public function studentsResults(): Response
    {
        return Inertia::render('Public/StudentsResults');
    }
}

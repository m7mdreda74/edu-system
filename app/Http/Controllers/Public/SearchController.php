<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Domain\Academic\Models\Subject;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Navbar autocomplete. Searches the two things a visitor actually looks for:
 * a teacher by name, or a subject to find teachers in.
 */
class SearchController extends Controller
{
    private const LIMIT = 6;

    public function autocomplete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $query = trim((string) ($validated['q'] ?? ''));

        if (mb_strlen($query) < 2) {
            return response()->json([]);
        }

        $like = '%' . addcslashes($query, '%_\\') . '%';

        $user = $request->user();
        $studentGrade = ($user?->isStudent() && filled($user->grade_level)) ? $user->grade_level : null;

        $teachers = User::role('teacher')
            ->where('is_active', true)
            ->when(($user?->isStudent() && filled($user->grade_level)), fn ($q) => $q->whereHas(
                'teachingAssignments',
                fn ($a) => $a->where('is_active', true)
                    ->whereHas('gradeLevel', fn ($g) => $g->where('key', $studentGrade)),
            ))
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('headline', 'like', $like))
            ->take(self::LIMIT)
            ->get(['id', 'name', 'headline', 'avatar'])
            ->map(fn (User $teacher) => [
                'type'     => 'teacher',
                'id'       => $teacher->id,
                'title'    => $teacher->name,
                'subtitle' => $teacher->headline ?? 'معلم',
                'url'      => route('teachers.show', $teacher->id),
            ]);

        // A subject is only useful to a visitor when a teacher covers it.
        $subjects = Subject::where('is_active', true)
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('name_en', 'like', $like))
            ->whereHas('teachingAssignments', fn ($q) => $q
                ->where('is_active', true)
                ->whereHas('gradeLevel', fn ($grade) => $grade->where('is_active', true)
                    ->when(($user?->isStudent() && filled($user->grade_level)), fn ($g) => $g->where('key', $studentGrade))))
            ->with([
                'teachingAssignments' => fn ($q) => $q
                    ->where('is_active', true)
                    ->whereHas('gradeLevel', fn ($grade) => $grade->where('is_active', true)
                        ->when(($user?->isStudent() && filled($user->grade_level)), fn ($g) => $g->where('key', $studentGrade)))
                    ->with('gradeLevel:id,key')
                    ->orderBy('id'),
            ])
            ->take(self::LIMIT)
            ->get(['id', 'name'])
            ->map(function (Subject $subject) {
                $assignment = $subject->teachingAssignments->first();

                if (! $assignment?->gradeLevel) {
                    return null;
                }

                return [
                    'type'     => 'subject',
                    'id'       => $subject->id,
                    'title'    => $subject->name,
                    'subtitle' => 'مادة دراسية',
                    'url'      => route('subjects.teachers', [
                        'gradeKey' => $assignment->gradeLevel->key,
                        'subject'  => $subject->id,
                    ]),
                ];
            })
            ->filter()
            ->values();

        return response()->json($teachers->concat($subjects)->take(self::LIMIT * 2)->values());
    }
}

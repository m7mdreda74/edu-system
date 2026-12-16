<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\Scheduling\Models\TeachingGroup;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class GradeLevelController extends Controller
{
    public function index(): Response
    {
        // One aggregate query instead of 4 count queries per grade level.
        $gradeLevels = GradeLevel::query()
            ->withCount('students')
            ->select('grade_levels.*')
            ->selectSub(
                TeachingAssignment::query()
                    ->selectRaw('COUNT(DISTINCT teacher_id)')
                    ->whereColumn('teaching_assignments.grade_level_id', 'grade_levels.id'),
                'teachers_count',
            )
            ->selectSub(
                TeachingAssignment::query()
                    ->selectRaw('COUNT(DISTINCT subject_id)')
                    ->whereColumn('teaching_assignments.grade_level_id', 'grade_levels.id'),
                'subjects_count',
            )
            ->selectSub(
                TeachingGroup::query()
                    ->selectRaw('COUNT(*)')
                    ->whereIn('teaching_assignment_id', TeachingAssignment::query()
                        ->select('id')
                        ->whereColumn('teaching_assignments.grade_level_id', 'grade_levels.id')),
                'groups_count',
            )
            ->get()
            ->each(function (GradeLevel $gl): void {
                $gl->teachers_count = (int) $gl->teachers_count;
                $gl->subjects_count = (int) $gl->subjects_count;
                $gl->groups_count = (int) $gl->groups_count;
                $gl->students_count = (int) $gl->students_count;
            });

        return Inertia::render('Admin/GradeLevels', [
            'gradeLevels' => $gradeLevels,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'key'       => ['required', 'string', 'max:20', 'unique:grade_levels,key', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'name'      => ['required', 'string', 'max:255'],
            'name_en'   => ['nullable', 'string', 'max:255'],
            'stage'     => ['required', 'string', 'in:primary,preparatory,secondary,all'],
            'track'     => ['nullable', 'string', 'in:science,arts,technology'],
            'is_active' => ['sometimes', 'boolean'],
            'vodafone_cash_number' => ['nullable', 'string', 'max:20', 'regex:/^(?:\+20|0020|0)1\d{9}$/'],
        ], [
            'key.regex' => 'يجب أن يحتوي رمز المرحلة على أحرف إنجليزية وأرقام وعلامة شرطة فقط بدون مسافات.',
            'vodafone_cash_number.regex' => 'أدخل رقم فودافون كاش مصرياً صحيحاً مثل 01012345678.',
        ]);

        // Only secondary grades have tracks
        if (($validated['stage'] ?? '') !== 'secondary') {
            $validated['track'] = null;
        }

        GradeLevel::create($validated);
        $this->clearGradeLevelCaches();

        return back()->with('success', 'تم إضافة المرحلة الدراسية بنجاح.');
    }

    public function show(int $id): Response
    {
        $gl = GradeLevel::findOrFail($id);

        $assignments = TeachingAssignment::with([
            'teacher:id,name,email,avatar',
            'subject:id,name',
            'groups' => fn ($q) => $q->withCount('activeBookings'),
        ])
            ->where('grade_level_id', $gl->id)
            ->get();

        return Inertia::render('Admin/GradeLevelShow', [
            'gradeLevel'  => $gl,
            'subjects'    => $gl->subjects()->get(['subjects.id', 'name', 'name_en', 'icon', 'is_active']),
            'assignments' => $assignments->map(fn (TeachingAssignment $assignment) => [
                'id'            => $assignment->id,
                'teacher'       => $assignment->teacher?->only(['id', 'name', 'email', 'avatar']),
                'subject'       => $assignment->subject?->only(['id', 'name']),
                'is_active'     => $assignment->is_active,
                'groups'        => $assignment->groups->map(fn (TeachingGroup $group) => [
                    'id'             => $group->id,
                    'name'           => $group->name,
                    'monthly_price'  => $group->monthly_price,
                    'capacity'       => $group->capacity,
                    'students_count' => $group->active_bookings_count,
                    'is_active'      => $group->is_active,
                ])->values(),
            ])->values(),
            'students'    => $gl->students()->get(['id', 'name', 'email', 'phone', 'is_active']),
            'teachers'    => User::whereIn('id', $assignments->pluck('teacher_id')->unique())
                ->get(['id', 'name', 'email', 'avatar']),
            'stats'       => [
                'active_subscriptions' => Subscription::active()
                    ->whereIn('teaching_assignment_id', $assignments->pluck('id'))
                    ->count(),
            ],
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $gl = GradeLevel::findOrFail($id);

        $validated = $request->validate([
            'key'       => ['required', 'string', 'max:20', 'unique:grade_levels,key,' . $gl->id, 'regex:/^[a-zA-Z0-9_-]+$/'],
            'name'      => ['required', 'string', 'max:255'],
            'name_en'   => ['nullable', 'string', 'max:255'],
            'stage'     => ['required', 'string', 'in:primary,preparatory,secondary,all'],
            'track'     => ['nullable', 'string', 'in:science,arts,technology'],
            'is_active' => ['sometimes', 'boolean'],
            'vodafone_cash_number' => ['nullable', 'string', 'max:20', 'regex:/^(?:\+20|0020|0)1\d{9}$/'],
        ], [
            'vodafone_cash_number.regex' => 'أدخل رقم فودافون كاش مصرياً صحيحاً مثل 01012345678.',
        ]);

        if (($validated['stage'] ?? '') !== 'secondary') {
            $validated['track'] = null;
        }

        $gl->update($validated);
        $this->clearGradeLevelCaches();

        return back()->with('success', 'تم تحديث المرحلة الدراسية بنجاح.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $gl = GradeLevel::findOrFail($id);

        if (TeachingAssignment::where('grade_level_id', $gl->id)->exists()) {
            return back()->with('error', 'لا يمكن حذف المرحلة لأن هناك معلمين مسندين إليها.');
        }

        $gl->delete();
        $this->clearGradeLevelCaches();

        return back()->with('success', 'تم حذف المرحلة الدراسية بنجاح.');
    }

    private function clearGradeLevelCaches(): void
    {
        Cache::forget('shared.active_grade_levels.v2');
        Cache::forget('home.grades');
    }
}

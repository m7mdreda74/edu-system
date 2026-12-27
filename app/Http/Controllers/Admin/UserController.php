<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Application\User\Services\ParentStudentLinkService;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use App\Rules\PlatformEmail;
use App\Rules\PhoneNumber;
use App\Services\AuditLogger;
use App\Services\ImageUploadService;
use App\Support\PhoneNumber as PhoneNumberValue;
use App\Models\AuditEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function __construct(
        private readonly ParentStudentLinkService $parentStudentLinks,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role'   => ['nullable', 'string', 'in:admin,teacher,student,parent'],
        ]);

        // Only the columns the table/modals render; select * shipped every
        // user column (bio, headline, phones…) for each of the 10 rows.
        $users = User::select([
            'id', 'name', 'email', 'avatar', 'profile_cover', 'intro_video_url',
            'intro_video_thumbnail', 'grade_level', 'subject_id',
            'commission_percent', 'is_active', 'created_by', 'created_at',
        ])->with([
            'roles:name',
            'creator:id,name,email',
            'subject:id,name',
            'teachingAssignments' => fn ($q) => $q
                ->select(['id', 'teacher_id', 'subject_id', 'grade_level_id', 'is_active'])
                ->with(['gradeLevel:id,key,name,stage', 'subject:id,name'])
                ->orderBy('grade_level_id'),
        ])
            ->when(! empty($filters['search']), function ($q) use ($filters): void {
                $search = '%' . addcslashes((string) $filters['search'], '%_\\') . '%';

                $q->where(function ($searchQuery) use ($search): void {
                    $searchQuery
                        ->where('name', 'like', $search)
                        ->orWhere('email', 'like', $search);
                });
            })
            ->when(! empty($filters['role']), fn ($q) =>
                $q->role($filters['role'])
            )
            ->withCount('subscriptions')
            ->latest()
            ->paginate(10)
            ->withQueryString();

        // Reference data changes rarely but was re-queried on every page
        // load and search keystroke; cache 1 hour.
        $reference = Cache::remember('admin.users_reference_data', now()->addHour(), fn (): array => [
            'subjects' => Subject::where('is_active', true)->orderBy('name')->get(['id', 'name'])->toArray(),
            'allGradeLevels' => GradeLevel::where('is_active', true)
                ->where('key', '!=', 'all')
                ->orderBy('id')
                ->get(['id', 'key', 'name', 'stage', 'track'])
                ->toArray(),
            'defaultCommission' => (int) (\App\Domain\Settings\Models\PlatformSetting::where('key', 'commission_percent')->value('value') ?? 20),
        ]);

        return Inertia::render('Admin/Users', [
            'users'   => $users,
            'filters' => $filters,
            ...$reference,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => PlatformEmail::normalize($request->input('email')),
            'phone' => PhoneNumberValue::normalize($request->input('phone')),
            'parent_phone' => PhoneNumberValue::normalize($request->input('parent_phone')),
        ]);

        $validated = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'email'       => ['required', 'string', 'lowercase', 'email', 'max:255', new PlatformEmail(), 'unique:users'],
            'phone'       => ['required', 'string', 'min:7', 'max:20', new PhoneNumber(), 'unique:users'],
            'parent_phone' => ['exclude_unless:role,student', 'required', 'string', 'min:7', 'max:20', new PhoneNumber(), 'different:phone'],
            'password'    => ['required', 'string', 'min:8', 'max:255'],
            'role'        => ['required', 'string', 'in:admin,teacher,student,parent'],
            'grade_level' => [
                'required_if:role,student',
                'exclude_unless:role,student',
                'required',
                Rule::exists('grade_levels', 'key')
                    ->where(fn ($query) => $query
                        ->where('is_active', true)
                        ->where('key', '!=', 'all')),
            ],
            'subject_id' => [
                'exclude_unless:role,teacher',
                'nullable',
                'integer',
                Rule::exists('subjects', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'subject_ids' => [
                'exclude_unless:role,teacher',
                'nullable',
                'array',
            ],
            'subject_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('subjects', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'grade_level_ids' => [
                'exclude_unless:role,teacher',
                'nullable',
                'array',
            ],
            'grade_level_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('grade_levels', 'id')
                    ->where(fn ($q) => $q->where('is_active', true)->where('key', '!=', 'all')),
            ],
        ], [
            'grade_level.required_if' => 'اختر المرحلة والصف الدراسي للطالب.',
            'grade_level.exists' => 'الصف الدراسي المختار غير متاح حالياً.',
            'subject_id.exists' => 'المادة الدراسية المختارة غير متاحة حالياً.',
            'subject_ids.*.exists' => 'المادة الدراسية المختارة غير متاحة حالياً.',
        ]);

        $teacherSubjectIds = ($validated['role'] ?? '') === 'teacher'
            ? (! empty($validated['subject_ids'])
                ? array_values(array_unique(array_map('intval', $validated['subject_ids'])))
                : (! empty($validated['subject_id']) ? [(int) $validated['subject_id']] : []))
            : [];

        if (($validated['role'] ?? '') === 'teacher' && ! empty($validated['grade_level_ids']) && empty($teacherSubjectIds)) {
            throw ValidationException::withMessages([
                'subject_id' => 'اختر المادة الدراسية أولاً لإسناد الصفوف للمعلم.',
            ]);
        }

        $user = DB::transaction(function () use ($validated, $teacherSubjectIds): User {
            $teacherSubjectId = $teacherSubjectIds[0] ?? null;

            $user = User::create([
                'name'        => $validated['name'],
                'email'       => $validated['email'],
                'phone'       => $validated['phone'],
                'password'    => $validated['password'], // hashed by cast
                'grade_level' => ($validated['role'] === 'student') ? ($validated['grade_level'] ?? null) : null,
                'subject_id'  => $teacherSubjectId,
                'is_active'   => true,
                'commission_percent' => $validated['role'] === 'teacher'
                    ? (int) (\App\Domain\Settings\Models\PlatformSetting::where('key', 'commission_percent')->value('value') ?? 20)
                    : null,
                'created_by'  => Auth::id(),
            ]);

            $user->assignRole($validated['role']);

            if ($validated['role'] === 'student') {
                $this->parentStudentLinks->linkExistingParent($user, $validated['parent_phone']);
            }

            if ($validated['role'] === 'teacher' && ! empty($teacherSubjectIds) && ! empty($validated['grade_level_ids'])) {
                $gradeIds = array_values(array_unique(array_map('intval', $validated['grade_level_ids'])));
                foreach ($teacherSubjectIds as $subjectId) {
                    Subject::find($subjectId)?->gradeLevels()->syncWithoutDetaching($gradeIds);

                    foreach ($gradeIds as $gradeId) {
                        TeachingAssignment::create([
                            'teacher_id' => $user->id,
                            'subject_id' => $subjectId,
                            'grade_level_id' => $gradeId,
                            'private_monthly_price' => 0,
                            'accepts_private' => false,
                            'currency' => 'QAR',
                            'is_active' => true,
                        ]);
                    }
                }
            }

            return $user;
        });

        if ($validated['role'] === 'teacher' && ! empty($validated['grade_level_ids'])) {
            $this->forgetTeacherCaches();
        }

        AuditLogger::record('admin.user.created', $user, [
            'role' => $validated['role'],
            'user_name' => $user->name,
            'user_email' => $user->email,
            'admin_name' => Auth::user()?->name,
        ]);

        return back()->with('success', "تم إضافة المستخدم {$user->name} بنجاح.");
    }

    public function resetPassword(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', Password::defaults()->max(255), 'confirmed'],
        ]);

        $user = User::findOrFail($id);
        $user->update(['password' => Hash::make($validated['password'])]);
        // H7/L8: revoke sessions/remember-me; audit admin-on-admin resets.
        \App\Support\SessionRevoker::revokeAll($user);
        AuditLogger::record('admin.user.password_reset', $user, [
            'target_is_admin' => $user->hasRole('admin'),
            'actor_id' => Auth::id(),
        ]);

        return back()->with('success', "تم تعيين كلمة مرور جديدة للمستخدم {$user->name}. لا يتم عرض كلمات المرور الحالية.");
    }

    public function toggleActive(int $id): RedirectResponse
    {
        $user = User::findOrFail($id);

        // Prevent admin from deactivating themselves
        abort_if($user->id === Auth::id(), 403, 'لا يمكنك تعطيل حسابك الخاص.');
        // L8: never deactivate the last active admin.
        if ($user->is_active && $user->hasRole('admin')) {
            abort_if($this->activeAdminCount() <= 1, 422, 'لا يمكن تعطيل آخر مدير نشط في المنصة.');
        }

        $user->update(['is_active' => ! $user->is_active]);
        AuditLogger::record('admin.user.status_changed', $user, [
            'is_active' => $user->is_active,
        ]);

        $status = $user->is_active ? 'تفعيل' : 'تعطيل';

        return back()->with('success', "تم {$status} حساب {$user->name}.");
    }

    public function updateRole(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'string', 'in:admin,teacher,student,parent'],
        ]);

        $user = User::findOrFail($id);

        // Prevent admin from changing their own role
        abort_if($user->id === Auth::id(), 403, 'لا يمكنك تغيير دورك الخاص.');
        // L8: never demote the last active admin.
        if ($validated['role'] !== 'admin' && $user->is_active && $user->hasRole('admin')) {
            abort_if($this->activeAdminCount() <= 1, 422, 'لا يمكن تغيير دور آخر مدير نشط في المنصة.');
        }

        $oldRole = $user->getRoleNames()->first();
        $user->syncRoles([$validated['role']]);
        if ($validated['role'] === 'teacher' && $user->commission_percent === null) {
            $user->update(['commission_percent' => (int) (\App\Domain\Settings\Models\PlatformSetting::where('key', 'commission_percent')->value('value') ?? 20)]);
        }

        AuditLogger::record('admin.user.role_changed', $user, [
            'old_role' => $oldRole,
            'new_role' => $validated['role'],
        ]);

        return back()->with('success', "تم تحديث دور {$user->name} بنجاح.");
    }

    public function updateGrade(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'grade_level' => [
                'required',
                'string',
                Rule::exists('grade_levels', 'key')
                    ->where(fn ($query) => $query
                        ->where('is_active', true)
                        ->where('key', '!=', 'all')),
            ],
        ], [
            'grade_level.exists' => 'الصف الدراسي المختار غير متاح حالياً.',
        ]);

        $user = User::findOrFail($id);
        abort_unless($user->hasRole('student'), 422, 'الصف الدراسي يخص حسابات الطلاب فقط.');

        $oldGrade = $user->grade_level;
        $user->update(['grade_level' => $validated['grade_level']]);

        AuditLogger::record('admin.user.grade_changed', $user, [
            'old_grade' => $oldGrade,
            'new_grade' => $validated['grade_level'],
        ]);

        return back()->with('success', "تم تحديث الصف الدراسي للطالب {$user->name}.");
    }

    public function updateTeacherGrades(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'subject_id' => [
                'nullable',
                'integer',
                Rule::exists('subjects', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'subject_ids' => [
                'nullable',
                'array',
                'min:1',
            ],
            'subject_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('subjects', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'grade_level_ids' => ['required', 'array', 'min:1', 'max:100'],
            'grade_level_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('grade_levels', 'id')
                    ->where(fn ($q) => $q->where('is_active', true)->where('key', '!=', 'all')),
            ],
        ], [
            'subject_id.exists' => 'المادة الدراسية المختارة غير متاحة.',
            'subject_ids.*.exists' => 'المادة الدراسية المختارة غير متاحة.',
            'grade_level_ids.required' => 'يرجى اختيار صف دراسي واحد على الأقل للمعلم.',
            'grade_level_ids.min' => 'يرجى اختيار صف دراسي واحد على الأقل للمعلم.',
        ]);

        $subjectIds = ! empty($validated['subject_ids'])
            ? array_values(array_unique(array_map('intval', $validated['subject_ids'])))
            : (! empty($validated['subject_id']) ? [(int) $validated['subject_id']] : []);

        if (empty($subjectIds)) {
            throw ValidationException::withMessages([
                'subject_id' => 'يرجى اختيار المادة الدراسية للمعلم.',
            ]);
        }

        $user = User::findOrFail($id);
        abort_unless($user->hasRole('teacher'), 422, 'إسناد الصفوف الدراسية يخص حسابات المعلمين فقط.');

        $gradeIds = array_values(array_unique(array_map('intval', $validated['grade_level_ids'])));

        DB::transaction(function () use ($user, $subjectIds, $gradeIds): void {
            $user->update(['subject_id' => $subjectIds[0]]);

            $allExisting = TeachingAssignment::where('teacher_id', $user->id)
                ->withCount(['groups', 'units', 'subscriptions', 'privateSlots'])
                ->get();

            $existingByPair = $allExisting->keyBy(
                fn (TeachingAssignment $a): string => "{$a->subject_id}_{$a->grade_level_id}"
            );

            $desiredPairs = [];
            foreach ($subjectIds as $subjectId) {
                Subject::find($subjectId)?->gradeLevels()->syncWithoutDetaching($gradeIds);

                foreach ($gradeIds as $gradeId) {
                    $pairKey = "{$subjectId}_{$gradeId}";
                    $desiredPairs[$pairKey] = true;

                    if ($existingByPair->has($pairKey)) {
                        $assignment = $existingByPair->get($pairKey);
                        if (! $assignment->is_active) {
                            $assignment->update(['is_active' => true]);
                        }
                    } else {
                        TeachingAssignment::create([
                            'teacher_id' => $user->id,
                            'subject_id' => $subjectId,
                            'grade_level_id' => $gradeId,
                            'private_monthly_price' => 0,
                            'accepts_private' => false,
                            'currency' => 'QAR',
                            'is_active' => true,
                        ]);
                    }
                }
            }

            // Deactivate or clean up unselected (subject, grade) pairs
            foreach ($allExisting as $assignment) {
                $pairKey = "{$assignment->subject_id}_{$assignment->grade_level_id}";
                if (! isset($desiredPairs[$pairKey])) {
                    $hasData = $assignment->groups_count > 0
                        || $assignment->units_count > 0
                        || $assignment->subscriptions_count > 0
                        || $assignment->private_slots_count > 0;

                    if ($hasData) {
                        $assignment->update(['is_active' => false]);
                    } else {
                        $assignment->delete();
                    }
                }
            }
        });

        AuditLogger::record('admin.user.teacher_grades_updated', $user, [
            'teacher_name' => $user->name,
            'subject_id' => $subjectIds[0],
            'subject_ids' => $subjectIds,
            'grade_level_ids' => $gradeIds,
        ]);

        $this->forgetTeacherCaches();
        Cache::forget('shared.active_grade_levels.v2');
        Cache::forget('home.grades');

        return back()->with('success', "تم تحديث المواد والصفوف الدراسية للمعلم {$user->name} بنجاح.");
    }

    public function updateCommission(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'commission_percent' => ['required', 'integer', 'min:0', 'max:100'],
        ]);
        $user = User::findOrFail($id);
        abort_unless($user->hasRole('teacher'), 422, 'نسبة العمولة تُحدد للمدرسين فقط.');
        $oldCommission = $user->commission_percent;
        $user->update(['commission_percent' => $validated['commission_percent']]);
        AuditLogger::record('admin.user.commission_changed', $user, [
            'old_percent' => $oldCommission,
            'new_percent' => $validated['commission_percent'],
        ]);

        return back()->with('success', "تم تحديث نسبة عمولة المدرس {$user->name}.");
    }

    /**
     * Set a teacher's photo.
     *
     * Teachers cannot set their own: the photo is what a visitor judges on the
     * browse pages, so the platform keeps it consistent and on-brand.
     */
    public function updateAvatar(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], [
            'avatar.max' => 'حجم الصورة يجب ألا يتجاوز 4 ميجابايت.',
        ]);

        $user = User::findOrFail($id);

        abort_unless($user->hasRole('teacher'), 422, 'تُدار الصور من هنا للمعلمين فقط.');

        $previous = $user->avatar;

        try {
            $user->update([
                'avatar' => ImageUploadService::uploadAndConvertToWebp($request->file('avatar'), 'avatars'),
            ]);
        } catch (\Throwable $e) {
            return back()->with('error', 'تعذّرت معالجة الصورة. تأكد أن الملف صورة صالحة.');
        }

        $this->deleteStoredImage($previous);
        $this->forgetTeacherCaches();

        return back()->with('success', "تم تحديث صورة المعلم {$user->name}.");
    }

    public function deleteAvatar(int $id): RedirectResponse
    {
        $user = User::findOrFail($id);

        abort_unless($user->hasRole('teacher'), 422, 'تُدار الصور من هنا للمعلمين فقط.');

        $this->deleteStoredImage($user->avatar);
        $user->update(['avatar' => null]);
        $this->forgetTeacherCaches();

        return back()->with('success', "تم حذف صورة المعلم {$user->name}.");
    }

    /** Set the optional profile cover shown on the public teacher profile. */
    public function updateCover(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'profile_cover' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], [
            'profile_cover.max' => 'حجم الكافر يجب ألا يتجاوز 8 ميجابايت.',
        ]);

        $user = User::findOrFail($id);

        abort_unless($user->hasRole('teacher'), 422, 'تُدار كافرات البروفايل للمعلمين فقط.');

        $previous = $user->profile_cover;

        try {
            $user->update([
                'profile_cover' => ImageUploadService::uploadAndConvertToWebp(
                    $request->file('profile_cover'),
                    'teacher-covers',
                ),
            ]);
        } catch (\Throwable $e) {
            return back()->with('error', 'تعذّرت معالجة الكافر. تأكد أن الملف صورة صالحة.');
        }

        $this->deleteStoredImage($previous);

        return back()->with('success', "تم تحديث كافر بروفايل المعلم {$user->name}.");
    }

    public function deleteCover(int $id): RedirectResponse
    {
        $user = User::findOrFail($id);

        abort_unless($user->hasRole('teacher'), 422, 'تُدار كافرات البروفايل للمعلمين فقط.');

        $this->deleteStoredImage($user->profile_cover);
        $user->update(['profile_cover' => null]);

        return back()->with('success', "تم حذف كافر بروفايل المعلم {$user->name}.");
    }

    public function updateIntroVideo(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'intro_video_file' => ['nullable', 'file', 'mimetypes:video/mp4,video/webm,video/ogg,video/quicktime', 'max:102400'],
            'intro_video_url' => ['nullable', 'string', 'max:2048', 'regex:#^(https?://|/storage/)#i'],
            'intro_video_thumbnail_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'intro_video_thumbnail' => ['nullable', 'string', 'max:2048', 'regex:#^(https?://|/storage/)#i'],
            'delete_video' => ['nullable', 'boolean'],
            'delete_thumbnail' => ['nullable', 'boolean'],
        ], [
            'intro_video_file.mimetypes' => 'صيغة الفيديو يجب أن تكون MP4 أو WebM أو MOV.',
            'intro_video_file.max' => 'الحد الأقصى لحجم ملف الفيديو هو 100 ميجابايت.',
            'intro_video_thumbnail_file.image' => 'يجب أن يكون ملف الصورة المصغرة صورة صالحة.',
            'intro_video_thumbnail_file.max' => 'الحد الأقصى لحجم صورة الغلاف هو 8 ميجابايت.',
        ]);

        $user = User::findOrFail($id);
        abort_unless($user->hasRole('teacher'), 422, 'يُدار الفيديو التعريفي للمعلمين فقط.');

        $updates = [];

        // 1. Direct video file upload
        if ($request->hasFile('intro_video_file')) {
            $file = $request->file('intro_video_file');
            // M3: extension from validated MIME allowlist, never client name.
            $extension = [
                'video/mp4' => 'mp4',
                'video/webm' => 'webm',
                'video/ogg' => 'ogv',
                'video/quicktime' => 'mov',
            ][$file->getMimeType()] ?? abort(422, 'صيغة الفيديو غير مسموحة.');
            $filename = 'intro_video_' . \Illuminate\Support\Str::random(32) . '.' . $extension;
            $blob = app(\App\Services\PrivateBlobStorage::class);

            if ($blob->blobEnabled()) {
                $blob->putBytes(
                    (string) file_get_contents($file->getRealPath()),
                    'images/teacher-intro-videos/'.$filename,
                    (string) $file->getMimeType(),
                );
                $storedPath = 'teacher-intro-videos/'.$filename;
            } elseif (filter_var(config('services.vercel_blob.serverless', false), FILTER_VALIDATE_BOOLEAN)) {
                abort(422, 'التخزين الدائم غير مفعّل على الخادم.');
            } else {
                $storedPath = Storage::disk('public')->putFileAs('teacher-intro-videos', $file, $filename);
            }

            // Clean previous stored video if locally uploaded
            $this->deleteStoredImage($user->intro_video_url);

            $updates['intro_video_url'] = '/storage/' . $storedPath;
        } elseif ($request->filled('intro_video_url')) {
            $url = trim((string) $request->input('intro_video_url'));
            if ($user->intro_video_url !== $url) {
                $this->deleteStoredImage($user->intro_video_url);
            }
            $updates['intro_video_url'] = $url;
        } elseif ($request->boolean('delete_video')) {
            $this->deleteStoredImage($user->intro_video_url);
            $updates['intro_video_url'] = null;
        }

        // 2. Thumbnail image upload or URL
        if ($request->hasFile('intro_video_thumbnail_file')) {
            try {
                $thumbnailPath = ImageUploadService::uploadAndConvertToWebp(
                    $request->file('intro_video_thumbnail_file'),
                    'teacher-intro-thumbnails'
                );
                $this->deleteStoredImage($user->intro_video_thumbnail);
                $updates['intro_video_thumbnail'] = $thumbnailPath;
            } catch (\Throwable $e) {
                return back()->with('error', 'تعذّرت معالجة صورة الفيديو المصغرة. تأكد من سلامة صيغة الصورة.');
            }
        } elseif ($request->filled('intro_video_thumbnail')) {
            $updates['intro_video_thumbnail'] = trim((string) $request->input('intro_video_thumbnail'));
        } elseif ($request->boolean('delete_thumbnail')) {
            $this->deleteStoredImage($user->intro_video_thumbnail);
            $updates['intro_video_thumbnail'] = null;
        }

        if (! empty($updates)) {
            $user->update($updates);

            AuditLogger::record('admin.user.intro_video_updated', $user, [
                'intro_video_url' => $user->intro_video_url,
                'intro_video_thumbnail' => $user->intro_video_thumbnail,
            ]);

            $this->forgetTeacherCaches();
        }

        return back()->with('success', "تم تحديث ورفع الفيديو التعريفي للمعلم {$user->name} بنجاح.");
    }

    public function deleteIntroVideo(int $id): RedirectResponse
    {
        $user = User::findOrFail($id);
        abort_unless($user->hasRole('teacher'), 422, 'يُدار الفيديو التعريفي للمعلمين فقط.');

        $this->deleteStoredImage($user->intro_video_url);
        $this->deleteStoredImage($user->intro_video_thumbnail);

        $user->update([
            'intro_video_url' => null,
            'intro_video_thumbnail' => null,
        ]);

        AuditLogger::record('admin.user.intro_video_deleted', $user);

        $this->forgetTeacherCaches();

        return back()->with('success', "تم حذف الفيديو التعريفي للمعلم {$user->name}.");
    }

    /** User images are stored on the public disk under a /storage/ prefix. */
    private function deleteStoredImage(?string $path): void
    {
        if (! $path || ! str_starts_with($path, '/storage/')) {
            return;
        }

        Storage::disk('public')->delete(substr($path, strlen('/storage/')));
    }

    /** Teacher photos are baked into the cached home-page cards. */
    private function forgetTeacherCaches(): void
    {
        Cache::forget('home.featured_teachers');
        Cache::forget('public.teacher_directory');
        foreach (\App\Domain\Academic\Models\GradeLevel::query()->pluck('key') as $gradeKey) {
            Cache::forget('home.featured_teachers.' . $gradeKey);
            Cache::forget('public.teacher_directory.' . $gradeKey);
        }
    }

    /** QA-M13: soft-delete a user (recoverable; related records retained). */
    public function destroy(int $id): RedirectResponse
    {
        $user = User::findOrFail($id);
        abort_if($user->id === Auth::id(), 403, 'لا يمكنك حذف حسابك الخاص.');
        if ($user->is_active && $user->hasRole('admin')) {
            abort_if($this->activeAdminCount() <= 1, 422, 'لا يمكن حذف آخر مدير نشط في المنصة.');
        }

        \App\Support\SessionRevoker::revokeAll($user);
        $user->update(['is_active' => false]);
        $user->delete();
        AuditLogger::record('admin.user.deleted', $user, ['actor_id' => Auth::id()]);
        $this->forgetTeacherCaches();

        return back()->with('success', "تم حذف حساب {$user->name}.");
    }

    private function activeAdminCount(): int
    {
        return User::role('admin')->where('is_active', true)->count();
    }

    public function auditLogs(int $id): JsonResponse
    {
        $user = User::with('creator:id,name,email')->findOrFail($id);

        $events = AuditEvent::with('actor:id,name,email')
            ->where(function ($query) use ($user): void {
                $query->where(function ($q) use ($user): void {
                    $q->where('auditable_type', $user->getMorphClass())
                        ->where('auditable_id', $user->id);
                })->orWhere(function ($q) use ($user): void {
                    $q->where('action', 'like', 'admin.user.%')
                        ->where('metadata->target_id', $user->id);
                });
            })
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AuditEvent $e): array => [
                'id' => $e->id,
                'action' => $e->action,
                'description' => AuditLogger::humanDescription($e),
                'admin_name' => $e->metadata['admin_name'] ?? $e->actor?->name ?? 'مسؤول',
                'admin_email' => $e->metadata['admin_email'] ?? $e->actor?->email ?? null,
                'created_at' => $e->created_at?->toIso8601String(),
                'ip_address' => $e->ip_address,
                'metadata' => $e->metadata,
            ]);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'creator' => $user->creator ? [
                    'id' => $user->creator->id,
                    'name' => $user->creator->name,
                    'email' => $user->creator->email,
                ] : null,
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'events' => $events,
        ]);
    }
}


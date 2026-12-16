<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\PlatformEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! ($this->user()?->hasRole('student') ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => PlatformEmail::normalize($this->input('email')),
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isTeacher = $this->user()?->hasRole('teacher') ?? false;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                new PlatformEmail(allowLegacy: true),
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            // A teacher's photo appears on the public browse pages, so the
            // platform owns it — an admin sets it from the users screen.
                'avatar' => $isTeacher
                ? ['prohibited']
                : ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'], // Max 2MB
        ];

        // A teacher's public profile is the platform's shop window: students
        // pick who to study with from the intro video and background.
        if ($isTeacher) {
            $rules += [
                'headline'              => ['nullable', 'string', 'max:255'],
                'bio'                   => ['nullable', 'string', 'max:2000'],
                'intro_video_url'       => ['nullable', 'url:http,https', 'max:2048'],
                'intro_video_thumbnail' => ['nullable', 'url:http,https', 'max:2048'],
                'years_experience'      => ['nullable', 'integer', 'min:0', 'max:70'],
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'يرجى إدخال الاسم.',
            'email.required' => 'يرجى إدخال البريد الإلكتروني.',
            'email.email' => 'يرجى إدخال بريد إلكتروني صحيح.',
            'email.unique' => 'هذا البريد الإلكتروني مستخدم بالفعل.',
            'avatar.prohibited' => 'الصورة الشخصية للمعلم تُحدَّد من قبل إدارة المنصة.',
        ];
    }
}

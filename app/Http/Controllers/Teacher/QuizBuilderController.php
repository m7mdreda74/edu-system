<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teacher;

use App\Application\Quiz\Services\QuestionBankService;
use App\Domain\Academic\Models\CurriculumUnit;
use App\Domain\Quiz\Models\Quiz;
use App\Domain\Quiz\Models\QuizOption;
use App\Domain\Quiz\Models\QuizQuestion;
use App\Domain\Scheduling\Models\TeachingAssignment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\QuizQuestionRequest;
use App\Http\Requests\Teacher\QuizSettingsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "المدرس يقدر يعمل كويزات إلكترونية ويحدد مدتها ومتاح من/إلى، ويضيف الأسئلة
 * وإجاباتها كاختيار من متعدد" — the electronic form of the unit exam.
 *
 * A question and its options travel in one request and are written in one
 * transaction, so the answer key is never half-saved. Editing rewrites the
 * options wholesale instead of diffing them: an attempt records a score, never
 * the option a student ticked, so no row outlives the question it belongs to.
 */
class QuizBuilderController extends Controller
{
    public function edit(int $quizId, QuestionBankService $questionBank): Response
    {
        $quiz = $this->ownedQuizOrFail($quizId, [
            'questions.options',
            'material:id,title',
            'unit.term:id,name,term_number',
            'unit.assignment.subject:id,name',
            'unit.assignment.gradeLevel:id,key,name',
        ]);

        $unit = $quiz->unit;
        $assignment = $unit->assignment;

        return Inertia::render('Teacher/QuizBuilder', [
            'quiz' => [
                'id' => $quiz->id,
                'title' => $quiz->title,
                'time_limit_minutes' => $quiz->time_limit_minutes,
                'passing_score' => $quiz->passing_score,
                'is_active' => $quiz->is_active,
                // Shaped for <input type="datetime-local">, which refuses anything else.
                'available_from' => $quiz->available_from?->format('Y-m-d\TH:i'),
                'available_until' => $quiz->available_until?->format('Y-m-d\TH:i'),
                'window_label' => $quiz->windowLabel(),
                'is_open' => $quiz->isOpen(),
                'allow_late_submission' => (bool) $quiz->allow_late_submission,
                'max_attempts' => (int) ($quiz->max_attempts ?: 3),
                'is_unit_exam' => $quiz->lesson_id === null,
                'lesson_id' => $quiz->lesson_id,
                'lesson' => $quiz->material?->only(['id', 'title']),
                'attempts_count' => $quiz->attempts()->count(),
                'category' => $quiz->category ?? 'formative',
                'grade_release' => $quiz->grade_release ?? 'instant',
                'aggregation' => $quiz->aggregation ?? 'last',
                'instant_feedback' => (bool) $quiz->instant_feedback,
                'shuffle_questions' => (bool) $quiz->shuffle_questions,
                'shuffle_choices' => (bool) ($quiz->shuffle_choices ?? false),
                'allow_review' => $quiz->allow_review ?? true,
                'allow_navigation' => $quiz->allow_navigation ?? true,
                'show_correct_answer' => $quiz->show_correct_answer ?? true,
                'skip_correct_on_retry' => (bool) $quiz->skip_correct_on_retry,
                'result_show_question' => $quiz->result_show_question ?? true, 'result_show_answer' => $quiz->result_show_answer ?? true,
                'result_show_score' => $quiz->result_show_score ?? true, 'result_show_feedback' => $quiz->result_show_feedback ?? true,
            ],
            'unit' => [
                'id' => $unit->id,
                'order' => $unit->order,
                'title' => $unit->title,
                'term_id' => $unit->academic_term_id,
                'term' => $unit->term?->only(['id', 'name']),
            ],
            'lessons' => $unit->lessons()->orderBy('order')->get(['id', 'title']),
            'assignment' => [
                'id' => $assignment->id,
                'subject' => $assignment->subject?->only(['id', 'name']),
                'grade' => $assignment->gradeLevel?->only(['key', 'name']),
            ],
            'questions' => $quiz->questions->map(fn (QuizQuestion $question): array => [
                'id' => $question->id,
                'question_bank_question_id' => $question->question_bank_question_id,
                'question_text' => $question->question_text,
                'type' => $question->type,
                'points' => $question->points,
                'order' => $question->order,
                'allow_file_upload' => (bool) $question->allow_file_upload,
                'model_answer' => $question->model_answer,
                'shuffle_choices' => $question->shuffle_choices,
                'feedback_enabled' => (bool) ($question->feedback_enabled ?? true),
                'difficulty' => $question->difficulty,
                'grade_level' => $question->grade_level,
                'subject_name' => $question->subject_name,
                'options' => $question->options->map(fn (QuizOption $option): array => [
                    'id' => $option->id,
                    'option_text' => $option->option_text,
                    'is_correct' => $option->is_correct,
                ])->values(),
            ])->values(),
            'bank_questions' => $questionBank->forQuiz(Auth::user(), $quiz),
        ]);
    }

    /** Teacher simulation: exactly the student presentation, no attempt/grade rows. */
    public function preview(int $quizId): Response
    {
        $quiz = $this->ownedQuizOrFail($quizId, ['questions.options']);
        $questions = $quiz->shuffle_questions ? $quiz->questions->shuffle() : $quiz->questions;
        $seed = random_int(1, PHP_INT_MAX);
        return Inertia::render('Teacher/QuizPreview', [
            'quiz' => ['id' => $quiz->id, 'title' => $quiz->title, 'time_limit_minutes' => $quiz->time_limit_minutes, 'instant_feedback' => (bool) $quiz->instant_feedback],
            'questions' => $questions->map(function (QuizQuestion $q) use ($quiz, $seed): array {
                $options = $q->options;
                $shuffle = $q->shuffle_choices ?? (bool) ($quiz->shuffle_choices ?? false);
                if ($shuffle && in_array($q->type, ['single','multiple'], true)) {
                    $options = $options->sortBy(fn (QuizOption $o): string => hash('sha256', "{$seed}:{$q->id}:{$o->id}"));
                }
                return ['id'=>$q->id,'text'=>$q->question_text,'type'=>$q->type,'points'=>max(1,(int)$q->points),
                    'options'=>$options->map(fn (QuizOption $o): array => ['id'=>$o->id,'text'=>$o->option_text,'is_correct'=>(bool)$o->is_correct])->values()->all()];
            })->values()->all(),
        ]);
    }

    public function store(QuizSettingsRequest $request, int $unitId): RedirectResponse
    {
        $unit = CurriculumUnit::with('assignment')->findOrFail($unitId);

        $this->assertOwns($unit->assignment);

        $lessonId = $request->integer('lesson_id') ?: null;

        if ($lessonId !== null && ! $unit->lessons()->whereKey($lessonId)->exists()) {
            return back()->with('error', 'هذا الدرس لا ينتمي إلى هذه الوحدة.');
        }

        // The unit exam is the quiz standing on its own, and the unit can only
        // point at one of them; a second would silently hide the first.
        if ($lessonId === null && $unit->electronicExam()->exists()) {
            return back()->with('error', 'هذه الوحدة لديها نموذج إلكتروني بالفعل.');
        }

        $quiz = Quiz::create([
            ...$request->settings(),
            'curriculum_unit_id' => $unit->id,
            'lesson_id' => $lessonId,
        ]);

        return redirect()
            ->route('teacher.quizzes.edit', array_filter(['quiz' => $quiz->id, 'from_group' => $request->integer('from_group') ?: null]))
            ->with('success', 'تم إنشاء الاختبار. أضف الأسئلة الآن.');
    }

    public function update(QuizSettingsRequest $request, int $quizId): RedirectResponse
    {
        $quiz = $this->ownedQuizOrFail($quizId);

        $quiz->update($request->settings());

        return back()->with('success', 'تم حفظ إعدادات الاختبار.');
    }

    public function destroy(int $quizId): RedirectResponse
    {
        $quiz = $this->ownedQuizOrFail($quizId);
        $unit = $quiz->unit;

        $quiz->delete();

        // The builder page dies with the quiz, so land on the syllabus instead
        // of bouncing back to a page that no longer resolves.
        return redirect()
            ->route('teacher.curriculum', [$unit->teaching_assignment_id, 'term' => $unit->academic_term_id])
            ->with('success', 'تم حذف الاختبار.');
    }

    public function storeQuestion(QuizQuestionRequest $request, int $quizId): RedirectResponse
    {
        $quiz = $this->ownedQuizOrFail($quizId);
        $isEssay = $request->validated('type') === 'essay';

        DB::transaction(function () use ($quiz, $request, $isEssay): void {
            $question = $quiz->questions()->create([
                'question_text' => $request->validated('question_text'),
                'type' => $request->validated('type'),
                'points' => $request->integer('points', 1),
                'order' => $request->integer('order') ?: (int) $quiz->questions()->max('order') + 1,
                'allow_file_upload' => $request->boolean('allow_file_upload'),
                'model_answer' => $request->validated('model_answer'),
            ] + (Schema::hasColumn('quiz_questions','shuffle_choices') ? [
                'shuffle_choices' => $request->input('shuffle_choices') === null ? null : $request->boolean('shuffle_choices'),
                'feedback_enabled' => $request->boolean('feedback_enabled', true),
                'difficulty' => $request->validated('difficulty'),
                'grade_level' => $request->validated('grade_level'),
                'subject_name' => $request->validated('subject_name'),
            ] : []));

            if (! $isEssay) {
                $this->replaceOptions($question, $request->validated('options', []));
            }
        });

        return back()->with('success', 'تمت إضافة السؤال بنجاح.');
    }

    public function updateQuestion(QuizQuestionRequest $request, int $questionId): RedirectResponse
    {
        $question = $this->ownedQuestionOrFail($questionId);
        $isEssay = $request->validated('type') === 'essay';

        DB::transaction(function () use ($question, $request, $isEssay): void {
            $question->update([
                'question_text' => $request->validated('question_text'),
                'type' => $request->validated('type'),
                'points' => $request->integer('points', 1),
                'order' => $request->integer('order') ?: $question->order,
                'allow_file_upload' => $request->boolean('allow_file_upload'),
                'model_answer' => $request->validated('model_answer'),
            ] + (Schema::hasColumn('quiz_questions','shuffle_choices') ? [
                'shuffle_choices' => $request->input('shuffle_choices') === null ? null : $request->boolean('shuffle_choices'),
                'feedback_enabled' => $request->boolean('feedback_enabled', true),
                'difficulty' => $request->validated('difficulty'),
                'grade_level' => $request->validated('grade_level'),
                'subject_name' => $request->validated('subject_name'),
            ] : []));

            if (! $isEssay) {
                $this->replaceOptions($question, $request->validated('options', []));
            } else {
                $question->options()->delete();
            }
        });

        return back()->with('success', 'تم حفظ السؤال بنجاح.');
    }

    public function destroyQuestion(int $questionId): RedirectResponse
    {
        $question = $this->ownedQuestionOrFail($questionId);

        $question->delete();

        return back()->with('success', 'تم حذف السؤال بنجاح.');
    }

    // ─── Internals ────────────────────────────────────────────────

    /**
     * @param  array<int, array{option_text: string, is_correct: bool|int|string}>  $options
     */
    private function replaceOptions(QuizQuestion $question, array $options): void
    {
        $question->options()->delete();

        $question->options()->createMany(array_map(
            static fn (array $option): array => [
                'option_text' => $option['option_text'],
                'is_correct' => (bool) $option['is_correct'],
            ],
            array_values($options),
        ));
    }

    /** @param array<int, string> $with */
    private function ownedQuizOrFail(int $quizId, array $with = []): Quiz
    {
        $quiz = Quiz::with(['unit.assignment', ...$with])->findOrFail($quizId);

        $this->assertOwns($quiz->unit?->assignment);

        return $quiz;
    }

    private function ownedQuestionOrFail(int $questionId): QuizQuestion
    {
        $question = QuizQuestion::with('quiz.unit.assignment')->findOrFail($questionId);

        $this->assertOwns($question->quiz?->unit?->assignment);

        return $question;
    }

    /** A quiz hangs off a unit of the syllabus, so ownership is the assignment's. */
    private function assertOwns(?TeachingAssignment $assignment): void
    {
        abort_unless(
            $assignment && $assignment->teacher_id === Auth::id(),
            403,
            'هذا التكليف ليس ضمن جدولك.',
        );
    }
}

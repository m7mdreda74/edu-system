<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import Icon from '@/Components/Icon.vue';
import RichTextEditor from '@/Components/RichTextEditor.vue';
import SafeHtml from '@/Components/SafeHtml.vue';
import { useConfirm } from '@/composables/useConfirm';
import { useTeacherGroupReturn } from '@/composables/useTeacherGroupReturn';

const { backHref, backLabel } = useTeacherGroupReturn({
    defaultHref: () => route('teacher.assessments.index'),
    defaultLabel: 'العودة للتقييمات والاختبارات',
    tab: 'assessments',
    groupLabel: 'العودة للمجموعة — التقييمات والاختبارات',
});

const props = defineProps({
    quiz:           { type: Object, required: true },
    unit:           { type: Object, required: true },
    assignment:     { type: Object, required: true },
    lessons:        { type: Array, default: () => [] },
    questions:      { type: Array, default: () => [] },
    bank_questions: { type: Array, default: () => [] },
});

const MIN_OPTIONS = 2;
const MAX_OPTIONS = 12;
const { confirm } = useConfirm();

const OPTION_LABELS = ['الأولى','الثانية','الثالثة','الرابعة','الخامسة','السادسة','السابعة','الثامنة','التاسعة','العاشرة','الحادية عشرة','الثانية عشرة'];

// ── Quiz settings ─────────────────────────────────────────────────

const settings = useForm({
    title:                 props.quiz.title,
    time_limit_minutes:    props.quiz.time_limit_minutes,
    available_from:        props.quiz.available_from,
    available_until:       props.quiz.available_until,
    passing_score:         props.quiz.passing_score,
    allow_late_submission: Boolean(props.quiz.allow_late_submission),
    max_attempts:          props.quiz.max_attempts ?? 3,
    lesson_id:             props.quiz.lesson_id ?? null,
    is_active:             props.quiz.is_active,
    category:              props.quiz.category ?? 'formative',
    grade_release:         props.quiz.grade_release ?? 'instant',
    aggregation:           props.quiz.aggregation ?? 'last',
    instant_feedback:      Boolean(props.quiz.instant_feedback),
    shuffle_questions:     Boolean(props.quiz.shuffle_questions),
    shuffle_choices:       Boolean(props.quiz.shuffle_choices),
    allow_review:          props.quiz.allow_review ?? true,
    allow_navigation:      props.quiz.allow_navigation ?? true,
    show_correct_answer:   props.quiz.show_correct_answer ?? true,
    skip_correct_on_retry: Boolean(props.quiz.skip_correct_on_retry),
    result_show_question:  props.quiz.result_show_question ?? true,
    result_show_answer:    props.quiz.result_show_answer ?? true,
    result_show_score:     props.quiz.result_show_score ?? true,
    result_show_feedback:  props.quiz.result_show_feedback ?? true,
});

const availableUntilMin = computed(() => settings.available_from || undefined);

const settingsOpen = ref(true);

function saveSettings() {
    settings.put(route('teacher.quizzes.update', props.quiz.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => { settingsOpen.value = false; },
    });
}

async function destroyQuiz() {
    const ok = await confirm({
        title: 'حذف الاختبار',
        message: 'سيتم حذف الاختبار بكل أسئلته. لا يمكن التراجع عن هذا الإجراء.',
        confirmLabel: 'حذف نهائياً',
        variant: 'danger',
    });
    if (ok) router.delete(route('teacher.quizzes.destroy', props.quiz.id));
}

// ── Question drafts ───────────────────────────────────────────────
// The server replaces a question's options wholesale, so every save posts the
// whole question. Each row therefore edits against a local draft and only
// travels when the teacher presses حفظ.

let draftSeq = 0;

function makeOption(text = '', isCorrect = false) {
    return { option_text: text, is_correct: isCorrect };
}

function makeDraft(question = null) {
    return {
        key:               question ? `q${question.id}` : `new-${++draftSeq}`,
        id:                question?.id ?? null,
        question_text:     question?.question_text ?? '',
        type:              question?.type ?? 'single',
        points:            question?.points ?? 1,
        order:             question?.order ?? null,
        allow_file_upload: Boolean(question?.allow_file_upload),
        model_answer:      question?.model_answer ?? '',
        shuffle_choices:   question?.shuffle_choices ?? null,
        feedback_enabled:  question?.feedback_enabled ?? true,
        difficulty:        question?.difficulty ?? '',
        grade_level:       question?.grade_level ?? '',
        subject_name:      question?.subject_name ?? '',
        options:           question?.options?.length
            ? question.options.map((option) => makeOption(option.option_text, !!option.is_correct))
            : [makeOption(), makeOption()],
        dirty:  question === null,
        saving: false,
        errors: {},
    };
}

const drafts = ref([]);
const attachingBankId = ref(null);

/**
 * Rebuild from the server payload without throwing away work in progress:
 * a draft that is dirty or mid-flight keeps its local copy, and questions the
 * teacher has added but not yet saved stay pinned to the end of the list.
 */
function syncDrafts() {
    const pending = drafts.value.filter((draft) => draft.id === null);
    const kept = new Map(
        drafts.value
            .filter((draft) => draft.id !== null && (draft.dirty || draft.saving))
            .map((draft) => [draft.id, draft]),
    );

    drafts.value = [
        ...props.questions.map((question) => kept.get(question.id) ?? makeDraft(question)),
        ...pending,
    ];
}

watch(() => props.questions, syncDrafts, { immediate: true });

const savedDrafts = computed(() => drafts.value.filter((draft) => draft.id !== null));
const pendingCount = computed(() => drafts.value.length - savedDrafts.value.length);
const totalPoints = computed(() => drafts.value.reduce((total, draft) => total + Number(draft.points || 0), 0));

// Collapsing is keyed by question id rather than kept on the draft, so a
// reload from the server does not silently unfold the whole list again.
const collapsedIds = ref([]);

function isOpen(draft) {
    return draft.id === null || ! collapsedIds.value.includes(draft.id);
}

function toggleOpen(draft) {
    if (draft.id === null) return;

    const index = collapsedIds.value.indexOf(draft.id);

    if (index === -1) {
        collapsedIds.value.push(draft.id);
    } else {
        collapsedIds.value.splice(index, 1);
    }
}

function collapseAll() {
    collapsedIds.value = props.questions.map((question) => question.id);
}

function expandAll() {
    collapsedIds.value = [];
}

const allCollapsed = computed(
    () => savedDrafts.value.length > 0 && savedDrafts.value.every((draft) => ! isOpen(draft)),
);

function positionOf(draft) {
    return savedDrafts.value.indexOf(draft) + 1;
}

function correctCount(draft) {
    return draft.options.filter((option) => option.is_correct).length;
}

// ── Editing ───────────────────────────────────────────────────────

function addQuestion(type = 'single') {
    const draft = makeDraft();
    draft.type = type;
    if (type === 'essay') draft.options = [];
    if (type === 'true_false') draft.options = [makeOption('صح', true), makeOption('خطأ', false)];
    drafts.value.push(draft);
}

function attachBankQuestion(question) {
    if (question.attached || attachingBankId.value !== null) return;

    attachingBankId.value = question.id;
    router.post(route('teacher.quizzes.questions.from-bank', {
        quiz: props.quiz.id,
        bankQuestion: question.id,
    }), {}, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => { attachingBankId.value = null; },
    });
}

function addOption(draft) {
    if (draft.options.length >= MAX_OPTIONS) return;

    draft.options.push(makeOption());
    draft.dirty = true;
}

function removeOption(draft, index) {
    if (draft.options.length <= MIN_OPTIONS) return;

    draft.options.splice(index, 1);
    draft.dirty = true;
}

function markCorrect(draft, index) {
    draft.options.forEach((option, i) => { option.is_correct = i === index; });
    draft.dirty = true;
}

function toggleCorrect(draft, index) {
    draft.options[index].is_correct = ! draft.options[index].is_correct;
    draft.dirty = true;
}

function changeType(draft, type) {
    draft.type = type;

    if (type === 'essay') {
        draft.options = [];
    } else if (type === 'true_false') {
        draft.options = [
            makeOption('صواب', true),
            makeOption('خطأ', false),
        ];
    } else if (type === 'single') {
        if (! draft.options.length) {
            draft.options = [makeOption(), makeOption()];
        }
        let taken = false;

        draft.options.forEach((option) => {
            if (option.is_correct && ! taken) {
                taken = true;
            } else {
                option.is_correct = false;
            }
        });
        if (! taken && draft.options.length) {
            draft.options[0].is_correct = true;
        }
    } else if (type === 'multiple' && ! draft.options.length) {
        draft.options = [makeOption(), makeOption()];
    }

    draft.dirty = true;
}

/**
 * The same answer-key rules the server enforces, said out loud before the
 * teacher spends a round trip on them.
 */
function problemOf(draft) {
    const textPlain = draft.question_text.replace(/<[^>]+>/g, '').trim();
    if (! textPlain && ! draft.question_text.trim()) {
        return 'اكتب نص السؤال أولاً.';
    }

    if (Number(draft.points) < 1) {
        return 'حدد نقطة واحدة على الأقل للسؤال.';
    }

    if (draft.type === 'essay') {
        return null;
    }

    if (draft.options.length < MIN_OPTIONS) {
        return 'يجب أن يحتوي السؤال على إجابتين على الأقل.';
    }

    if (draft.options.some((option) => ! option.option_text.trim())) {
        return 'اكتب نص كل إجابة قبل الحفظ.';
    }

    const correct = correctCount(draft);

    if (correct === 0) {
        return 'حدد الإجابة الصحيحة أولاً.';
    }

    if ((draft.type === 'single' || draft.type === 'true_false') && correct > 1) {
        return 'هذا السؤال يقبل إجابة صحيحة واحدة فقط.';
    }

    return null;
}

function questionPayload(draft, order = null) {
    return {
        question_text:     draft.question_text,
        type:              draft.type,
        points:            draft.points,
        order:             order ?? draft.order,
        allow_file_upload: draft.allow_file_upload,
        model_answer:      draft.model_answer,
        shuffle_choices:   draft.shuffle_choices,
        feedback_enabled:  draft.feedback_enabled,
        difficulty:        draft.difficulty || null,
        grade_level:       draft.grade_level || null,
        subject_name:      draft.subject_name || null,
        options:           draft.type === 'essay' ? [] : draft.options.map((option) => ({
            option_text: option.option_text,
            is_correct:  option.is_correct,
        })),
    };
}

function saveQuestion(draft, after = null) {
    if (problemOf(draft) || draft.saving) return;

    draft.saving = true;
    draft.errors = {};

    const options = {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => { draft.errors = errors; },
        onFinish: () => { draft.saving = false; },
    };

    if (draft.id === null) {
        router.post(route('teacher.quizzes.questions.store', props.quiz.id), questionPayload(draft), {
            ...options,
            onSuccess: () => {
                drafts.value = drafts.value.filter((row) => row !== draft);
                syncDrafts();
                if (after === 'same') addQuestion(draft.type);
                if (after === 'other') addQuestion(draft.type === 'essay' ? 'single' : 'essay');
                if (after === 'bank') router.visit(route('teacher.question-bank'));
            },
        });

        return;
    }

    router.put(route('teacher.questions.update', draft.id), questionPayload(draft), {
        ...options,
        onSuccess: () => {
            draft.dirty = false;
            syncDrafts();
            if (after === 'same') addQuestion(draft.type);
            if (after === 'other') addQuestion(draft.type === 'essay' ? 'single' : 'essay');
            if (after === 'bank') router.visit(route('teacher.question-bank'));
        },
    });
}

async function destroyQuestion(draft) {
    if (draft.id === null) {
        drafts.value = drafts.value.filter((row) => row !== draft);
        return;
    }

    const ok = await confirm({
        title: 'حذف السؤال',
        message: 'سيتم حذف هذا السؤال وكل إجاباته.',
        confirmLabel: 'حذف',
        variant: 'danger',
    });
    if (!ok) return;

    router.delete(route('teacher.questions.destroy', draft.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: syncDrafts,
    });
}

function canMove(draft, delta) {
    const index = savedDrafts.value.indexOf(draft);

    return index !== -1 && index + delta >= 0 && index + delta < savedDrafts.value.length;
}

/**
 * A pair trades places by rewriting both `order` values from their positions in
 * the list — legacy rows can share an order number and would otherwise sit
 * still. The second save waits for the first so Inertia does not cancel it.
 */
function moveQuestion(draft, delta) {
    if (! canMove(draft, delta) || draft.saving) return;

    const from  = savedDrafts.value.indexOf(draft);
    const other = savedDrafts.value[from + delta];

    // Marked dirty so a reload landing mid-swap keeps both rows alive.
    draft.dirty = other.dirty = true;
    draft.saving = other.saving = true;

    const release = () => { draft.saving = other.saving = false; };

    router.put(route('teacher.questions.update', other.id), questionPayload(other, from + 1), {
        preserveScroll: true,
        preserveState: true,
        onError: release,
        onSuccess: () => {
            router.put(route('teacher.questions.update', draft.id), questionPayload(draft, from + delta + 1), {
                preserveScroll: true,
                preserveState: true,
                onFinish: release,
                onSuccess: () => {
                    draft.dirty = other.dirty = false;
                    syncDrafts();
                },
            });
        },
    });
}

// ── Display helpers ───────────────────────────────────────────────

function durationLabel(minutes) {
    return minutes ? `${minutes} دقيقة` : 'بلا حد';
}

function optionError(draft, index) {
    return draft.errors[`options.${index}.option_text`];
}
</script>

<template>
    <Head :title="`اختبار ${quiz.title}`" />

    <DashboardLayout>
        <div class="space-y-6">
            <!-- Header -->
            <header class="flex items-start justify-between gap-4 flex-wrap">
                <div class="min-w-0 space-y-2">
                    <div>
                        <Link :href="backHref" class="btn-back-orange">
                            <span>→</span>
                            <span>{{ backLabel }}</span>
                        </Link>
                    </div>

                    <h1 class="text-2xl font-black text-surface-900 dark:text-white flex items-center gap-2 flex-wrap">
                        <span>{{ quiz.title }}</span>
                        <span :class="quiz.is_active ? 'badge-green' : 'badge-gray'" class="text-[10px]">
                            {{ quiz.is_active ? 'مفعّل' : 'مسودة' }}
                        </span>
                    </h1>

                    <p class="text-sm text-surface-500 dark:text-surface-400">
                        {{ assignment.subject?.name }}
                        <span v-if="assignment.grade">— {{ assignment.grade.name }}</span>
                        <span v-if="unit.term">— {{ unit.term.name }}</span>
                        <span>— {{ quiz.is_unit_exam ? 'النموذج الإلكتروني لاختبار الوحدة' : `اختبار الدرس: ${quiz.lesson?.title}` }}</span>
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <Link :href="route('teacher.quizzes.preview', quiz.id)" class="btn-primary btn-sm">محاكاة كطالب</Link>
                    <button type="button" class="btn-ghost btn-sm text-red-400" @click="destroyQuiz">
                        <Icon name="trash" class="w-4 h-4" />
                        <span class="ms-1">حذف الاختبار</span>
                    </button>
                </div>
            </header>

            <!-- Live counters -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                <div class="card p-4">
                    <div class="text-[11px] text-surface-400 mb-1">عدد الأسئلة</div>
                    <div class="text-2xl font-black text-surface-900 dark:text-white">{{ questions.length }}</div>
                    <div v-if="pendingCount" class="text-[11px] text-accent-600 dark:text-accent-400 mt-0.5">
                        + {{ pendingCount }} غير محفوظ
                    </div>
                </div>

                <div class="card p-4">
                    <div class="text-[11px] text-surface-400 mb-1">إجمالي نقاط الاختبار</div>
                    <div class="text-2xl font-black text-surface-900 dark:text-white">{{ totalPoints }}</div>
                </div>

                <div class="card p-4">
                    <div class="text-[11px] text-surface-400 mb-1">مدة الاختبار</div>
                    <div class="text-2xl font-black text-surface-900 dark:text-white">{{ durationLabel(quiz.time_limit_minutes) }}</div>
                </div>

                <div class="card p-4">
                    <div class="text-[11px] text-surface-400 mb-1">الإتاحة</div>
                    <div class="text-sm font-bold text-surface-900 dark:text-white leading-snug">{{ quiz.window_label }}</div>
                    <span :class="quiz.is_open ? 'badge-green' : 'badge-gray'" class="text-[10px] mt-1">
                        {{ quiz.is_open ? 'مفتوح الآن' : 'مغلق الآن' }}
                    </span>
                </div>
            </div>

            <p v-if="quiz.attempts_count" class="alert-warn text-sm">
                <Icon name="info" class="w-5 h-5 shrink-0" />
                <span>
                    جلس {{ quiz.attempts_count }} طالباً على هذا الاختبار بالفعل. تعديل الأسئلة أو الإجابات الصحيحة
                    لن يعيد تصحيح المحاولات السابقة.
                </span>
            </p>

            <p v-else-if="quiz.is_active && questions.length === 0" class="alert-warn text-sm">
                <Icon name="error" class="w-5 h-5 shrink-0" />
                <span>الاختبار مفعّل لكنه بلا أسئلة، ولن يستطيع الطالب دخوله حتى تضيف سؤالاً واحداً على الأقل.</span>
            </p>

            <p v-else-if="! quiz.is_active" class="alert-info text-sm">
                <Icon name="info" class="w-5 h-5 shrink-0" />
                <span>الاختبار مسودة ولا يظهر للطلاب. فعّله من إعدادات الاختبار بالأسفل بعد إضافة الأسئلة.</span>
            </p>

            <!-- Settings -->
            <form class="card p-5 space-y-4" @submit.prevent="saveSettings">
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <Icon name="settings" class="w-5 h-5 text-primary-500" />
                        <h2 class="font-bold text-surface-900 dark:text-white">إعدادات الاختبار</h2>
                    </div>
                    <button type="button" class="btn-ghost btn-sm px-2 text-surface-400 hover:text-surface-600 dark:hover:text-surface-200"
                            :aria-expanded="settingsOpen" aria-controls="quiz-settings-body"
                            :title="settingsOpen ? 'طيّ الإعدادات' : 'فرد الإعدادات'"
                            :aria-label="settingsOpen ? 'طيّ الإعدادات' : 'فرد الإعدادات'"
                            @click="settingsOpen = ! settingsOpen">
                        <svg class="w-4 h-4 transition-transform duration-300" :class="settingsOpen ? 'rotate-180' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </button>
                </div>

                <div id="quiz-settings-body" class="grid transition-all duration-300 ease-in-out" :class="settingsOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'">
                <div class="overflow-hidden space-y-4">

                <div class="grid sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2">
                        <label for="quiz-title" class="input-label">عنوان الاختبار</label>
                        <input id="quiz-title" v-model="settings.title" type="text" minlength="3" maxlength="255" class="input"
                               :class="{ 'input-error': settings.errors.title }" required />
                        <p v-if="settings.errors.title" class="error-msg">{{ settings.errors.title }}</p>
                    </div>

                    <div>
                        <label for="quiz-duration" class="input-label">مدة الاختبار (بالدقائق)</label>
                        <input id="quiz-duration" v-model="settings.time_limit_minutes" type="number" min="1" max="600"
                               class="input" :class="{ 'input-error': settings.errors.time_limit_minutes }"
                               placeholder="بلا حد" />
                        <p class="input-hint">اتركه فارغاً ليحل الطالب بلا مؤقت.</p>
                        <p v-if="settings.errors.time_limit_minutes" class="error-msg">{{ settings.errors.time_limit_minutes }}</p>
                    </div>

                    <div>
                        <label for="quiz-passing" class="input-label">درجة النجاح (%)</label>
                        <input id="quiz-passing" v-model="settings.passing_score" type="number" min="0" max="100"
                               class="input" :class="{ 'input-error': settings.errors.passing_score }" required />
                        <p v-if="settings.errors.passing_score" class="error-msg">{{ settings.errors.passing_score }}</p>
                    </div>

                    <div>
                        <label for="quiz-from" class="input-label">متاح من</label>
                        <input id="quiz-from" v-model="settings.available_from" type="datetime-local" dir="ltr"
                               class="input" :class="{ 'input-error': settings.errors.available_from }" />
                        <p v-if="settings.errors.available_from" class="error-msg">{{ settings.errors.available_from }}</p>
                    </div>

                    <div>
                        <label for="quiz-until" class="input-label">متاح إلى</label>
                        <input id="quiz-until" v-model="settings.available_until" type="datetime-local" dir="ltr" :min="availableUntilMin"
                               class="input" :class="{ 'input-error': settings.errors.available_until }" />
                        <p class="input-hint">اترك الحقلين فارغين ليبقى الاختبار متاحاً في أي وقت.</p>
                        <p v-if="settings.errors.available_until" class="error-msg">{{ settings.errors.available_until }}</p>
                    </div>

                    <div>
                        <label for="quiz-attempts" class="input-label">عدد المحاولات المسموح بها للطالب</label>
                        <input id="quiz-attempts" v-model="settings.max_attempts" type="number" min="1" max="20"
                               class="input" :class="{ 'input-error': settings.errors.max_attempts }"
                               placeholder="3" required />
                        <p class="input-hint">عدد مرات دخول وحل الاختبار لكل طالب (مثلاً 1 للامتحانات الرسمية، أو 3 للتجريبية).</p>
                        <p v-if="settings.errors.max_attempts" class="error-msg">{{ settings.errors.max_attempts }}</p>
                    </div>

                    <div>
                        <label for="quiz-lesson" class="input-label">الارتباط بالدروس (نطاق الاختبار)</label>
                        <select id="quiz-lesson" v-model="settings.lesson_id" class="input"
                                :class="{ 'input-error': settings.errors.lesson_id }">
                            <option :value="null">اختبار شامل للوحدة بأكملها (اختبار الوحدة)</option>
                            <option v-for="les in lessons" :key="les.id" :value="les.id">
                                كويز خاص بدرس: {{ les.title }}
                            </option>
                        </select>
                        <p class="input-hint">اربط الاختبار بدرس محدد أو اجعله اختباراً للوحدة ككل.</p>
                        <p v-if="settings.errors.lesson_id" class="error-msg">{{ settings.errors.lesson_id }}</p>
                    </div>

                    <div class="sm:col-span-2 space-y-1 rounded-xl bg-surface-50 dark:bg-surface-800/40 p-3.5 border border-surface-200 dark:border-surface-700/50">
                        <label class="flex items-center gap-2 text-sm text-surface-800 dark:text-surface-100 font-bold cursor-pointer">
                            <input v-model="settings.allow_late_submission" type="checkbox" class="rounded text-primary-600 focus:ring-primary-500" />
                            <span>السماح للمتأخرين بحل الاختبار بعد انتهاء الوقت (متاح إلى)</span>
                        </label>
                        <p class="text-xs text-surface-500 dark:text-surface-400 ms-6">
                            عند التفعيل، يمكن للطلاب بدء وحل الاختبار حتى بعد انتهاء نافذة الإتاحة، وسيتم وسم محاولتهم بـ "تسليم متأخر".
                        </p>
                    </div>

                    <div>
                        <label class="input-label">تصنيف التقييم</label>
                        <select v-model="settings.category" class="input">
                            <option value="formative">تقييم بنائي</option>
                            <option value="unit_test">اختبار وحدة</option>
                            <option value="short">تقييم قصير</option>
                        </select>
                    </div>
                    <div>
                        <label class="input-label">إصدار الدرجات</label>
                        <select v-model="settings.grade_release" class="input">
                            <option value="instant">فوري (ذاتي التصحيح)</option>
                            <option value="manual">يدوي (بعد تصحيح المعلم)</option>
                        </select>
                    </div>
                    <div>
                        <label class="input-label">احتساب الدرجة عند تعدد المحاولات</label>
                        <select v-model="settings.aggregation" class="input">
                            <option value="last">آخر محاولة</option>
                            <option value="best">أفضل درجة</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2 grid sm:grid-cols-2 gap-2 text-sm font-bold text-surface-800 dark:text-surface-100">
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.shuffle_questions" type="checkbox" class="rounded text-primary-600" /> ترتيب الأسئلة عشوائيًا</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.shuffle_choices" type="checkbox" class="rounded text-primary-600" /> ترتيب الاختيارات عشوائيًا</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.allow_navigation" type="checkbox" class="rounded text-primary-600" /> السماح بالتنقل بين الأسئلة</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.allow_review" type="checkbox" class="rounded text-primary-600" /> السماح بمراجعة الإجابات</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.show_correct_answer" type="checkbox" class="rounded text-primary-600" /> إظهار الإجابة الصحيحة في النتيجة</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.instant_feedback" type="checkbox" class="rounded text-primary-600" /> التصحيح الفوري للسؤال</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.skip_correct_on_retry" type="checkbox" class="rounded text-primary-600" /> تخطي الأسئلة الصحيحة عند إعادة المحاولة</label>
                        <span class="sm:col-span-2 text-xs text-surface-400 font-black">ما يظهر للطالب في النتيجة:</span>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.result_show_question" type="checkbox" class="rounded text-primary-600" /> السؤال</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.result_show_answer" type="checkbox" class="rounded text-primary-600" /> إجابة الطالب</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.result_show_score" type="checkbox" class="rounded text-primary-600" /> الدرجة</label>
                        <label class="flex items-center gap-2 cursor-pointer"><input v-model="settings.result_show_feedback" type="checkbox" class="rounded text-primary-600" /> التغذية الراجعة</label>
                    </div>

                    <label class="sm:col-span-2 flex items-center gap-2 text-sm text-surface-600 dark:text-surface-300">
                        <input v-model="settings.is_active" type="checkbox" class="rounded" />
                        <span>تفعيل الاختبار (يظهر للطلاب ضمن الوحدة والدروس)</span>
                    </label>
                </div>

                <div class="flex justify-end">
                    <button type="submit" class="btn-primary btn-sm" :disabled="settings.processing">
                        {{ settings.processing ? 'جارٍ الحفظ...' : 'حفظ الإعدادات' }}
                    </button>
                </div>
                </div>
                </div>
            </form>

            <!-- Questions -->
            <div class="flex items-center justify-between gap-3 flex-wrap">
                <h2 class="font-bold text-surface-900 dark:text-white flex items-center gap-2">
                    <Icon name="courses" class="w-5 h-5 text-primary-500" />
                    <span>الأسئلة</span>
                    <span class="badge-gray text-[10px]">{{ drafts.length }}</span>
                </h2>

                <div class="flex items-center gap-2">
                    <button v-if="savedDrafts.length > 1" type="button" class="btn-ghost btn-sm"
                            @click="allCollapsed ? expandAll() : collapseAll()">
                        {{ allCollapsed ? 'توسيع الكل' : 'طيّ الكل' }}
                    </button>
                    <button type="button" class="btn-primary btn-sm" @click="addQuestion">
                        <Icon name="plus" class="w-4 h-4" />
                        <span class="ms-1">إضافة سؤال</span>
                    </button>
                </div>
            </div>

            <section class="card space-y-4 border-primary-100 p-4 dark:border-primary-950">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h3 class="font-black text-surface-900 dark:text-white">إضافة من بنك الأسئلة</h3>
                        <p class="mt-1 text-xs text-surface-400">يتم نسخ السؤال وإجاباته داخل هذا الاختبار، وتبقى نسخته مستقلة عن البنك.</p>
                    </div>
                    <Link :href="route('teacher.question-bank')" class="btn-ghost btn-sm">إدارة بنك الأسئلة</Link>
                </div>

                <div v-if="bank_questions.length" class="grid gap-3 md:grid-cols-2">
                    <div v-for="bankQuestion in bank_questions" :key="bankQuestion.id" class="rounded-xl border border-surface-100 p-3 dark:border-surface-800">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="line-clamp-2 text-sm font-bold text-surface-800 dark:text-surface-100">{{ bankQuestion.question_text }}</p>
                                <p class="mt-1 text-[11px] text-surface-400">
                                    {{ bankQuestion.topic || 'بدون موضوع' }} · {{ bankQuestion.points }} نقطة · {{ bankQuestion.teacher?.name }}
                                </p>
                            </div>
                            <button
                                type="button"
                                class="btn-primary btn-sm shrink-0"
                                :disabled="bankQuestion.attached || attachingBankId !== null"
                                @click="attachBankQuestion(bankQuestion)"
                            >
                                {{ bankQuestion.attached ? 'مضاف' : (attachingBankId === bankQuestion.id ? 'جارٍ النسخ...' : 'إضافة') }}
                            </button>
                        </div>
                    </div>
                </div>
                <p v-else class="text-sm text-surface-400">لا توجد أسئلة محفوظة مناسبة لمادة هذا الاختبار. يمكنك إنشاء سؤال من بنك الأسئلة.</p>
            </section>

            <div v-if="drafts.length" class="space-y-4">
                <div v-for="draft in drafts" :key="draft.key" class="card p-4 sm:p-5 space-y-4">
                    <!-- Question header -->
                    <div class="flex items-start gap-3">
                        <div class="w-9 h-9 rounded-lg bg-primary-50 dark:bg-primary-950 flex items-center justify-center text-primary-600 font-black text-xs shrink-0">
                            {{ draft.id === null ? '+' : positionOf(draft) }}
                        </div>

                        <button type="button" class="flex-1 min-w-0 text-start" @click="toggleOpen(draft)">
                            <div class="font-bold text-sm text-surface-900 dark:text-white line-clamp-2">
                                <SafeHtml v-if="draft.question_text.trim()" tag="span" :html="draft.question_text" />
                                <span v-else>سؤال جديد</span>
                            </div>
                            <div class="text-[11px] text-surface-400 flex items-center gap-2 mt-0.5 flex-wrap">
                                <span>{{ draft.type === 'single' ? 'اختيار واحد' : (draft.type === 'true_false' ? 'صواب / خطأ' : (draft.type === 'essay' ? 'سؤال مقالي' : 'اختيار متعدد')) }}</span>
                                <span>· {{ draft.points }} نقطة</span>
                                <span v-if="draft.type === 'essay'">· {{ draft.allow_file_upload ? 'يقبل حل ورقي' : 'حل كتابي' }}</span>
                                <template v-else>
                                    <span>· {{ draft.options.length }} إجابات</span>
                                    <span>· {{ correctCount(draft) }} صحيحة</span>
                                </template>
                                <span v-if="draft.dirty" class="text-accent-600 dark:text-accent-400 font-bold">· غير محفوظ</span>
                            </div>
                        </button>

                        <div class="flex items-center gap-1 shrink-0">
                            <button v-if="draft.id !== null" type="button" class="btn-ghost btn-sm px-2"
                                    :disabled="! canMove(draft, -1) || draft.saving" title="تحريك لأعلى" aria-label="تحريك لأعلى"
                                    @click="moveQuestion(draft, -1)">
                                <Icon name="arrowRight" class="w-4 h-4 -rotate-90" />
                            </button>
                            <button v-if="draft.id !== null" type="button" class="btn-ghost btn-sm px-2"
                                    :disabled="! canMove(draft, 1) || draft.saving" title="تحريك لأسفل" aria-label="تحريك لأسفل"
                                    @click="moveQuestion(draft, 1)">
                                <Icon name="arrowRight" class="w-4 h-4 rotate-90" />
                            </button>
                            <button v-if="draft.id !== null" type="button" class="btn-ghost btn-sm px-2"
                                    :title="isOpen(draft) ? 'طيّ السؤال' : 'تعديل السؤال'" aria-label="isOpen(draft) ? 'طيّ السؤال' : 'تعديل السؤال'" @click="toggleOpen(draft)">
                                <Icon :name="isOpen(draft) ? 'close' : 'edit'" class="w-4 h-4" />
                            </button>
                            <button type="button" class="btn-ghost btn-sm px-2 text-red-500" title="حذف السؤال" aria-label="حذف السؤال"
                                    @click="destroyQuestion(draft)">
                                <Icon name="trash" class="w-4 h-4" />
                            </button>
                        </div>
                    </div>

                    <!-- Question editor -->
                    <div v-show="isOpen(draft)" class="space-y-4">
                        <div>
                            <RichTextEditor
                                v-model="draft.question_text"
                                label="نص السؤال (محرر نصي متقدم بتنسيقات Word)"
                                placeholder="اكتب السؤال ونسقه بالخطوط، الألوان، التظليل، الجداول، والقوائم..."
                                @update:modelValue="draft.dirty = true"
                            />
                            <p v-if="draft.errors.question_text" class="error-msg">{{ draft.errors.question_text }}</p>
                        </div>

                        <div class="grid sm:grid-cols-[1fr_140px] gap-4">
                            <div>
                                <label class="input-label">نوع السؤال</label>
                                <div class="flex flex-wrap gap-2">
                                <button type="button" class="btn btn-sm border"
                                        :class="draft.type === 'single'
                                            ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-950 dark:text-primary-200 font-bold'
                                            : 'border-surface-200 dark:border-surface-700 text-surface-500'"
                                        @click="changeType(draft, 'single')">
                                    إجابة صحيحة واحدة
                                </button>
                                <button type="button" class="btn btn-sm border"
                                        :class="draft.type === 'multiple'
                                            ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-950 dark:text-primary-200 font-bold'
                                            : 'border-surface-200 dark:border-surface-700 text-surface-500'"
                                        @click="changeType(draft, 'multiple')">
                                    أكثر من إجابة صحيحة
                                </button>
                                <button type="button" class="btn btn-sm border"
                                        :class="draft.type === 'true_false'
                                            ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-950 dark:text-primary-200 font-bold'
                                            : 'border-surface-200 dark:border-surface-700 text-surface-500'"
                                        @click="changeType(draft, 'true_false')">
                                    صواب / خطأ
                                </button>
                                <button type="button" class="btn btn-sm border"
                                        :class="draft.type === 'essay'
                                            ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-950 dark:text-primary-200 font-bold'
                                            : 'border-surface-200 dark:border-surface-700 text-surface-500'"
                                        @click="changeType(draft, 'essay')">
                                    سؤال مقالي / تحريري 📝
                                </button>
                                </div>
                            </div>
                            <div>
                                <label class="input-label">نقاط السؤال</label>
                                <input
                                    v-model.number="draft.points"
                                    type="number"
                                    min="1"
                                    max="100"
                                    class="input"
                                    :class="{ 'input-error': draft.errors.points }"
                                    @input="draft.dirty = true"
                                />
                                <p v-if="draft.errors.points" class="error-msg">{{ draft.errors.points }}</p>
                            </div>
                        </div>

                        <!-- Essay Question Setup -->
                        <div v-if="draft.type === 'essay'" class="space-y-4 rounded-xl border border-primary-200 bg-primary-50/20 p-4 dark:border-primary-900/50 dark:bg-primary-950/10">
                            <div class="flex items-center gap-3">
                                <input :id="`allow-file-upload-${draft.key}`" v-model="draft.allow_file_upload" type="checkbox"
                                       class="h-4 w-4 rounded text-primary-600 focus:ring-primary-500"
                                       @change="draft.dirty = true" />
                                <label :for="`allow-file-upload-${draft.key}`" class="text-sm font-bold text-surface-800 dark:text-surface-100 cursor-pointer">
                                    إتاحة رفع ملف إجابة ورقية مصورة من الطالب (صور حلول دفترية أو PDF) 📎
                                </label>
                            </div>
                            <p class="text-xs text-surface-400 ms-7">
                                يتيح للطالب تصوير ورقة إجابته ورفعها أثناء الاختبار ليقوم المعلم بتصحيحها ورصد الدرجة لاحقاً.
                            </p>

                            <div class="flex items-start gap-2.5 p-3 rounded-xl bg-emerald-50/80 dark:bg-emerald-950/30 border border-emerald-200 dark:border-emerald-800/60 text-xs text-emerald-900 dark:text-emerald-200">
                                <span class="text-base flex-shrink-0">🖼️</span>
                                <div>
                                    <strong class="block text-emerald-950 dark:text-emerald-100 font-bold mb-0.5">إدراج الصور والرسومات الهندسية والبيانية:</strong>
                                    <span>يمكنك إدراج صور توضيحية أو مسائل مصورة في نص السؤال المقالي أو في نموذج الإجابة عبر زر «صورة 🖼️» في شريط أدوات المحرر أو بلصقها مباشرة من الحافظة (Ctrl+V).</span>
                                </div>
                            </div>

                            <div class="mt-4">
                                <RichTextEditor
                                    v-model="draft.model_answer"
                                    label="نموذج الإجابة الاسترشادي ودليل التصحيح (للمعلم)"
                                    placeholder="اكتب عناصر الإجابة والدرجات المستحقة لكل عنصر لتسهيل التصحيح السريع لاحقاً..."
                                    @update:modelValue="draft.dirty = true"
                                />
                            </div>
                        </div>

                        <!-- Objective Questions Options -->
                        <div v-else>
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 mb-3">
                                <span class="input-label mb-0">ترتيب الاختيارات:</span>
                                <label class="flex items-center gap-1.5 cursor-pointer text-sm"><input type="radio" :name="`choice-order-${draft.key}`" :checked="draft.shuffle_choices === true" @change="draft.shuffle_choices = true; draft.dirty = true" /> عشوائي</label>
                                <label class="flex items-center gap-1.5 cursor-pointer text-sm"><input type="radio" :name="`choice-order-${draft.key}`" :checked="draft.shuffle_choices === false" @change="draft.shuffle_choices = false; draft.dirty = true" /> أصلي</label>
                                <label class="flex items-center gap-1.5 cursor-pointer text-sm"><input type="radio" :name="`choice-order-${draft.key}`" :checked="draft.shuffle_choices === null" @change="draft.shuffle_choices = null; draft.dirty = true" /> حسب إعداد الاختبار</label>
                            </div>
                            <div class="flex items-center justify-between gap-2 mb-2">
                                <label class="input-label mb-0">الإجابات</label>
                                <span class="text-[11px] text-surface-400">
                                    {{ draft.type === 'multiple' ? 'علّم كل إجابة صحيحة' : 'اختر الدائرة أمام الإجابة الصحيحة' }}
                                </span>
                            </div>

                            <div class="space-y-2">
                                <div v-for="(option, index) in draft.options" :key="index"
                                     class="flex items-start gap-2 rounded-xl border p-2 transition-colors"
                                     :class="option.is_correct
                                         ? 'border-green-300 bg-green-50 dark:border-green-800 dark:bg-green-950/20'
                                         : 'border-transparent'">
                                    <label class="flex items-center h-10 shrink-0 px-1 cursor-pointer">
                                        <input v-if="draft.type === 'single' || draft.type === 'true_false'" type="radio"
                                               :name="`correct-${draft.key}`" :checked="option.is_correct"
                                               class="w-4 h-4 text-primary-600 border-surface-300 focus:ring-accent-500"
                                               @change="markCorrect(draft, index)" />
                                        <input v-else type="checkbox" :checked="option.is_correct"
                                               class="w-4 h-4 rounded text-primary-600 border-surface-300 focus:ring-accent-500"
                                               @change="toggleCorrect(draft, index)" />
                                    </label>

                                    <div class="flex-1 min-w-0">
                                        <input v-model="option.option_text" type="text" minlength="1" maxlength="500" class="input"
                                               :class="{ 'input-error': optionError(draft, index) }"
                                               :placeholder="`الإجابة ${OPTION_LABELS[index] ?? index + 1}`"
                                               @input="draft.dirty = true" />
                                        <p v-if="optionError(draft, index)" class="error-msg">{{ optionError(draft, index) }}</p>
                                    </div>

                                    <button type="button" class="btn-ghost btn-sm px-2 h-10 shrink-0 text-red-500"
                                            :disabled="draft.type === 'true_false' || draft.options.length <= MIN_OPTIONS"
                                            :title="draft.options.length <= MIN_OPTIONS ? 'الحد الأدنى إجابتان' : 'حذف الإجابة'"
                                            :aria-label="draft.options.length <= MIN_OPTIONS ? 'الحد الأدنى إجابتان' : 'حذف الإجابة'"
                                            @click="removeOption(draft, index)">
                                        <Icon name="close" class="w-4 h-4" />
                                    </button>
                                </div>
                            </div>

                            <p v-if="draft.errors.options" class="error-msg">{{ draft.errors.options }}</p>

                            <button v-if="draft.type !== 'true_false'" type="button" class="btn-ghost btn-sm mt-2"
                                    :disabled="draft.options.length >= MAX_OPTIONS"
                                    :title="draft.options.length >= MAX_OPTIONS ? 'الحد الأقصى ست إجابات' : ''"
                                    @click="addOption(draft)">
                                <Icon name="plus" class="w-4 h-4" />
                                <span class="ms-1">إضافة إجابة</span>
                            </button>
                        </div>

                        <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 border-t border-surface-100 dark:border-surface-800 pt-3">
                            <label class="text-xs font-bold">التغذية الراجعة
                                <select v-model="draft.feedback_enabled" class="input mt-1" @change="draft.dirty = true">
                                    <option :value="true">نعم</option><option :value="false">لا</option>
                                </select></label>
                            <label class="text-xs font-bold">مستوى الصعوبة
                                <select v-model="draft.difficulty" class="input mt-1" @change="draft.dirty = true">
                                    <option value="">غير محدد</option><option value="easy">سهل</option><option value="medium">متوسط</option><option value="hard">صعب</option>
                                </select></label>
                            <label class="text-xs font-bold">المستوى الدراسي
                                <input v-model="draft.grade_level" class="input mt-1" placeholder="مثال: الصف الثاني" @input="draft.dirty = true" /></label>
                            <label class="text-xs font-bold">مواد أخرى
                                <input v-model="draft.subject_name" class="input mt-1" placeholder="اسم المادة" @input="draft.dirty = true" /></label>
                        </div>
                        <div class="flex items-center justify-end gap-3 flex-wrap border-t border-surface-100 dark:border-surface-800 pt-3">
                            <p v-if="problemOf(draft)" class="error-msg flex-1 min-w-0">
                                <Icon name="error" class="w-4 h-4 shrink-0" />
                                <span>{{ problemOf(draft) }}</span>
                            </p>
                            <p v-else-if="draft.dirty" class="text-xs text-surface-400 flex-1 min-w-0">
                                لم تُحفظ التعديلات بعد.
                            </p>

                            <button type="button" class="btn-outline btn-sm" :disabled="!! problemOf(draft) || draft.saving" @click="saveQuestion(draft, 'bank')">حفظ والعودة إلى بنك الأسئلة</button>
                            <button type="button" class="btn-outline btn-sm" :disabled="!! problemOf(draft) || draft.saving" @click="saveQuestion(draft, 'same')">حفظ وإضافة سؤال آخر من نفس النوع</button>
                            <button type="button" class="btn-outline btn-sm" :disabled="!! problemOf(draft) || draft.saving" @click="saveQuestion(draft, 'other')">حفظ وإضافة سؤال من نوع آخر</button>
                            <button type="button" class="btn-primary btn-sm"
                                    :disabled="!! problemOf(draft) || draft.saving"
                                    @click="saveQuestion(draft)">
                                {{ draft.saving ? 'جارٍ الحفظ...' : (draft.id === null ? 'حفظ السؤال' : 'حفظ التعديلات') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div v-else class="card p-12 text-center">
                <Icon name="courses" class="w-10 h-10 text-surface-300 mx-auto mb-3" />
                <h3 class="font-bold text-surface-700 dark:text-surface-200 mb-1">لا توجد أسئلة بعد</h3>
                <p class="text-sm text-surface-400 mb-4">أضف أول سؤال اختيار من متعدد ليصبح الاختبار جاهزاً للطلاب.</p>
                <button type="button" class="btn-primary btn-sm" @click="addQuestion">
                    <Icon name="plus" class="w-4 h-4" />
                    <span class="ms-1">إضافة سؤال</span>
                </button>
            </div>
        </div>
    </DashboardLayout>
</template>

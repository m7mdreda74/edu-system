<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import SafeHtml from '@/Components/SafeHtml.vue';

const props = defineProps({ quiz: { type: Object, required: true }, questions: { type: Array, default: () => [] } });
const idx = ref(0);
const answers = ref({});
const submitted = ref(false);
const current = computed(() => props.questions[idx.value]);
const total = computed(() => props.questions.reduce((s, q) => s + q.points, 0));
function isCorrect(q) {
    const picked = answers.value[q.id] ?? [];
    const correct = q.options.filter((o) => o.is_correct).map((o) => o.id);
    return q.type !== 'essay' && picked.length === correct.length && correct.every((id) => picked.includes(id));
}
const score = computed(() => props.questions.reduce((s, q) => s + (isCorrect(q) ? q.points : 0), 0));
function pick(q, optionId) {
    if (submitted.value) return;
    if (q.type === 'multiple') {
        const cur = answers.value[q.id] ?? [];
        answers.value[q.id] = cur.includes(optionId) ? cur.filter((id) => id !== optionId) : [...cur, optionId];
    } else answers.value[q.id] = [optionId];
}
</script>
<template>
    <Head :title="`معاينة كطالب — ${quiz.title}`" />
    <DashboardLayout>
        <div class="space-y-4">
            <div class="rounded-2xl bg-amber-50 dark:bg-amber-950/40 border border-amber-300 dark:border-amber-800 p-3 flex flex-wrap items-center justify-between gap-2">
                <strong class="text-amber-900 dark:text-amber-200 text-sm">محاكاة كطالب — معاينة فقط، لا تُحسب محاولة ولا درجة ولا تدخل في الإحصائيات</strong>
                <Link :href="route('teacher.quizzes.edit', quiz.id)" class="btn-outline btn-sm">خروج من المعاينة</Link>
            </div>
            <h1 class="text-xl font-black">{{ quiz.title }}</h1>
            <div v-if="!questions.length" class="card p-6 text-center text-surface-500">لا توجد أسئلة بعد.</div>
            <div v-else class="grid lg:grid-cols-[1fr_260px] gap-4 items-start">
                <div class="card p-5 space-y-4">
                    <div class="flex flex-wrap justify-between gap-2 text-sm font-bold">
                        <span>السؤال {{ idx + 1 }} من {{ questions.length }}</span>
                        <span>الدرجة: {{ current.points }}</span>
                        <span>الحالة: {{ submitted ? (isCorrect(current) ? `صحيح ${current.points} من ${current.points}` : 'غير صحيح') : ((answers[current.id]?.length) ? 'تمت الإجابة' : 'لم تتم الإجابة') }}</span>
                    </div>
                    <SafeHtml :html="current.text" class="prose max-w-none" />
                    <div class="space-y-2">
                        <label v-for="option in current.options" :key="option.id" class="flex items-center gap-2 rounded-xl border p-3 cursor-pointer"
                            :class="submitted && option.is_correct ? 'border-green-400 bg-green-50 dark:bg-green-950/30' : 'border-surface-200 dark:border-surface-700'">
                            <input :type="current.type === 'multiple' ? 'checkbox' : 'radio'" :name="`q-${current.id}`"
                                :checked="(answers[current.id] ?? []).includes(option.id)" :disabled="submitted" @change="pick(current, option.id)" />
                            <span>{{ option.text }}</span>
                            <span v-if="submitted && option.is_correct" class="badge-green text-[10px]">الإجابة الصحيحة</span>
                        </label>
                        <textarea v-if="current.type === 'essay'" class="input w-full" rows="4" placeholder="إجابة الطالب المقالية (معاينة)" :disabled="submitted"></textarea>
                    </div>
                    <p v-if="submitted" class="font-black">النتيجة في المحاكاة: {{ score }} من {{ total }}</p>
                    <div class="flex justify-between gap-2">
                        <button type="button" class="btn-outline btn-sm" :disabled="idx === 0" @click="idx--">السابق</button>
                        <button v-if="idx < questions.length - 1" type="button" class="btn-primary btn-sm" @click="idx++">استمرار</button>
                        <button v-else-if="!submitted" type="button" class="btn-primary btn-sm" @click="submitted = true">تسليم المحاكاة</button>
                        <button v-else type="button" class="btn-outline btn-sm" @click="submitted = false; answers = {}; idx = 0">إعادة المحاكاة</button>
                    </div>
                </div>
                <aside class="card p-4 space-y-3">
                    <h2 class="font-black text-sm">الأسئلة</h2>
                    <div class="flex flex-wrap gap-1.5">
                        <button v-for="(q, i) in questions" :key="q.id" type="button" class="w-9 h-9 rounded-lg border text-sm font-bold"
                            :class="i === idx ? 'bg-primary-600 text-white' : (answers[q.id]?.length ? 'bg-green-100 dark:bg-green-900' : 'bg-surface-50 dark:bg-surface-800')"
                            @click="idx = i">{{ i + 1 }}</button>
                    </div>
                    <p class="text-xs text-surface-500">أُجيب عن {{ Object.values(answers).filter((a) => a.length).length }} من {{ questions.length }}<span v-if="quiz.time_limit_minutes"> · الوقت: {{ quiz.time_limit_minutes }} دقيقة</span></p>
                </aside>
            </div>
        </div>
    </DashboardLayout>
</template>

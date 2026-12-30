<script setup>
import { computed, onMounted, ref } from 'vue';
import axios from 'axios';
import SafeHtml from '@/Components/SafeHtml.vue';

// تصحيح التقييمات جوا المجموعة — list → submissions → grading screen,
// without leaving تفاصيل المجموعة.
const props = defineProps({ groupId: { type: Number, required: true } });

const view = ref('list'); // list | submissions | grade
const loading = ref(false);
const error = ref('');
const assessments = ref([]);
const current = ref(null); // assessment
const submissions = ref([]);
const detail = ref(null); // grading payload
const scores = ref({});
const questionFeedback = ref({});
const overallFeedback = ref('');
const worksheetScore = ref('');
const saving = ref(false);
const settingsFor = ref(null); const settingsForm = ref({});
const savedMsg = ref('');
const copyFor = ref(null); const copyGroups = ref([]); const copyMode = ref('selected');
const copySelected = ref([]); const copyResults = ref([]); const copying = ref(false);
async function openCopy(a) {
    copyFor.value = a; copyResults.value = []; copySelected.value = []; copyMode.value = 'selected'; error.value = '';
    try { const { data } = await axios.get(route('teacher.groups.grading.copy-targets', { groupId: props.groupId, assessmentId: a.id })); copyGroups.value = data.groups ?? []; }
    catch { error.value = 'تعذر تحميل المجموعات.'; copyFor.value = null; }
}
async function doCopy() {
    if (copyMode.value === 'selected' && !copySelected.value.length) { error.value = 'اختر مجموعة واحدة على الأقل.'; return; }
    if (!confirm(copyMode.value === 'all' ? 'نسخ الاختبار لكل مجموعات نفس الصف والمادة كمسودة غير منشورة؟' : 'نسخ الاختبار للمجموعات المختارة كمسودة غير منشورة؟')) return;
    copying.value = true; error.value = '';
    try {
        const { data } = await axios.post(route('teacher.groups.grading.copy', { groupId: props.groupId, assessmentId: copyFor.value.id }), { mode: copyMode.value, group_ids: copySelected.value });
        copyResults.value = data.results ?? [];
    } catch (e) { error.value = e.response?.data?.message ?? 'تعذر نسخ الاختبار.'; }
    copying.value = false;
}

const fmt = (v) => v ? new Date(v).toLocaleString('ar-QA-u-nu-latn', { timeZone: 'Asia/Qatar', dateStyle: 'medium', timeStyle: 'short' }) : '—';
const totalEarned = computed(() => Object.values(scores.value).reduce((s, v) => s + (Number(v) || 0), 0));
const totalMax = computed(() => (detail.value?.questions ?? []).reduce((s, q) => s + q.points, 0));

async function loadList() {
    loading.value = true; error.value = '';
    try {
        const { data } = await axios.get(route('teacher.groups.grading.index', props.groupId));
        assessments.value = data.assessments ?? [];
        view.value = 'list';
    } catch { error.value = 'تعذر تحميل التقييمات.'; }
    loading.value = false;
}

async function openSubmissions(a) {
    loading.value = true; error.value = ''; current.value = a;
    try {
        const { data } = await axios.get(route('teacher.groups.grading.submissions', { groupId: props.groupId, kind: a.kind, assessmentId: a.id }));
        submissions.value = data.submissions ?? [];
        view.value = 'submissions';
    } catch { error.value = 'تعذر تحميل التسليمات.'; }
    loading.value = false;
}

async function openGrade(id) {
    loading.value = true; error.value = ''; savedMsg.value = '';
    const name = current.value.kind === 'quiz' ? 'teacher.groups.grading.attempt' : 'teacher.groups.grading.submission';
    const params = current.value.kind === 'quiz'
        ? { groupId: props.groupId, attemptId: id }
        : { groupId: props.groupId, submissionId: id };
    try {
        const { data } = await axios.get(route(name, params));
        detail.value = data;
        overallFeedback.value = data.submission.teacher_feedback ?? '';
        worksheetScore.value = data.submission.earned ?? '';
        scores.value = {}; questionFeedback.value = {};
        (data.questions ?? []).forEach((q) => {
            scores.value[q.id] = q.earned_points ?? '';
            questionFeedback.value[q.id] = q.feedback ?? '';
        });
        view.value = 'grade';
    } catch { error.value = 'تعذر فتح شاشة التصحيح.'; }
    loading.value = false;
}

async function save(next = false) {
    saving.value = true; error.value = ''; savedMsg.value = '';
    try {
        if (current.value.kind === 'quiz') {
            await axios.post(route('teacher.groups.grading.attempt.grade', { groupId: props.groupId, attemptId: detail.value.submission.id }), {
                scores: scores.value, question_feedback: questionFeedback.value,
                teacher_feedback: overallFeedback.value || null,
            });
        } else {
            await axios.post(route('teacher.groups.grading.submission.grade', { groupId: props.groupId, submissionId: detail.value.submission.id }), {
                score: Number(worksheetScore.value), teacher_feedback: overallFeedback.value || null,
            });
        }
        savedMsg.value = 'تم حفظ الدرجات بنجاح ✓';
        if (next && detail.value.navigation.next_id) await openGrade(detail.value.navigation.next_id);
        else await openGrade(detail.value.submission.id);
        savedMsg.value = 'تم حفظ الدرجات بنجاح ✓';
    } catch (e) {
        error.value = e.response?.data?.message ?? 'تعذر حفظ الدرجات. راجع الدرجات المدخلة.';
    }
    saving.value = false;
}

async function togglePublish(a) {
    try { await axios.patch(route('teacher.groups.grading.settings', { groupId: props.groupId, kind: a.kind, assessmentId: a.id }), { is_active: !a.is_active }); await loadList(); savedMsg.value = a.is_active ? 'تم إلغاء النشر' : 'تم النشر ✓'; }
    catch { error.value = 'تعذر تغيير حالة النشر.'; }
}
function openSettings(a) { settingsFor.value = a; settingsForm.value = { ...a.settings }; }
async function saveSettings() {
    saving.value = true;
    try { await axios.patch(route('teacher.groups.grading.settings', { groupId: props.groupId, kind: settingsFor.value.kind, assessmentId: settingsFor.value.id }), settingsForm.value); settingsFor.value = null; await loadList(); savedMsg.value = 'تم حفظ الإعدادات ✓'; }
    catch (e) { error.value = e.response?.data?.message ?? 'تعذر حفظ الإعدادات.'; }
    saving.value = false;
}
onMounted(loadList);
</script>

<template>
    <div class="space-y-4">
        <div v-if="error" class="rounded-xl bg-red-500/10 text-red-500 p-3 text-sm font-bold">{{ error }}</div>
        <div v-if="savedMsg" class="rounded-xl bg-emerald-500/10 text-emerald-600 p-3 text-sm font-bold">{{ savedMsg }}</div>
        <div v-if="loading" class="text-sm text-surface-400 py-8 text-center">جارٍ التحميل…</div>

        <!-- قائمة التقييمات -->
        <template v-else-if="view === 'list'">
            <div v-if="assessments.length" class="overflow-x-auto -mx-1 px-1">
                <table class="w-full min-w-[880px] text-sm">
                    <thead><tr class="text-surface-400 text-xs">
                        <th class="text-start p-2">التقييم</th><th class="text-start p-2">النوع</th><th class="text-start p-2">من</th><th class="text-start p-2">إلى</th><th class="text-start p-2">الدرجة القصوى</th><th class="text-start p-2">متوسط %</th><th class="text-start p-2">الحالة</th>
                        <th class="text-start p-2">التسليمات</th><th class="text-start p-2">بانتظار التصحيح</th>
                        <th class="text-start p-2">تم تصحيحه</th><th class="p-2"></th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="a in assessments" :key="a.kind + a.id" class="border-t border-surface-100 dark:border-surface-800">
                            <td class="p-2 font-bold text-surface-900 dark:text-white">{{ a.title }}</td>
                            <td class="p-2">{{ a.type_label }}<span v-if="a.category_label" class="block text-xs text-surface-400">{{ a.category_label }}</span></td>
                            <td class="p-2 text-xs">{{ fmt(a.available_from) }}</td><td class="p-2 text-xs">{{ fmt(a.available_until) }}</td>
                            <td class="p-2">{{ a.max_score ?? '—' }}</td><td class="p-2">{{ a.avg_percent !== null && a.avg_percent !== undefined ? a.avg_percent + '%' : '—' }}</td>
                            <td class="p-2">{{ a.status_label ?? '—' }}</td>
                            <td class="p-2">{{ a.submissions_count }}</td>
                            <td class="p-2"><span v-if="a.pending_count" class="text-amber-500 font-black">{{ a.pending_count }}</span><span v-else>0</span></td>
                            <td class="p-2">{{ a.graded_count }}</td>
                            <td class="p-2 text-end"><div class="flex flex-wrap gap-1.5 justify-end">
                                <button type="button" class="btn-outline btn-sm" @click="togglePublish(a)">{{ a.is_active ? 'إلغاء النشر' : 'نشر' }}</button>
                                <button type="button" class="btn-outline btn-sm" @click="openSettings(a)">⚙️ الإعدادات</button>
                                <button v-if="a.kind === 'quiz'" type="button" class="btn-outline btn-sm" @click="openCopy(a)">نسخ لمجموعات أخرى</button>
                                <button v-if="a.is_active" type="button" class="btn-primary btn-sm" @click="openSubmissions(a)">تصحيح</button><span v-else class="text-xs text-surface-400 font-bold self-center">انشر عشان تصحح</span></div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="text-sm text-surface-400">لا توجد تقييمات قابلة للتسليم في هذه المجموعة بعد.</p>
        </template>

        <!-- التسليمات + سجل النتائج -->
        <template v-else-if="view === 'submissions'">
            <div class="flex items-center justify-between gap-3">
                <h3 class="font-black text-surface-900 dark:text-white">{{ current.title }} — التسليمات</h3>
                <button type="button" class="btn-outline btn-sm" @click="loadList">← كل التقييمات</button>
            </div>
            <div v-if="submissions.length" class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-surface-400 text-xs">
                        <th class="text-start p-2">الطالب</th><th class="text-start p-2">المحاولة</th>
                        <th class="text-start p-2">وقت التسليم</th><th class="text-start p-2">الدرجة</th>
                        <th class="text-start p-2">الحالة</th><th class="p-2"></th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="s in submissions" :key="s.id" class="border-t border-surface-100 dark:border-surface-800">
                            <td class="p-2 font-bold text-surface-900 dark:text-white">{{ s.student_name }}</td>
                            <td class="p-2">{{ s.attempt_number }}</td>
                            <td class="p-2">{{ fmt(s.submitted_at) }}<span v-if="s.is_late" class="text-red-500 text-xs font-bold"> (متأخر)</span></td>
                            <td class="p-2">{{ s.earned ?? '—' }} / {{ s.maximum ?? '—' }}</td>
                            <td class="p-2">{{ s.status === 'graded' ? 'تم التصحيح' : 'بانتظار التصحيح' }}</td>
                            <td class="p-2 text-end"><button type="button" class="btn-primary btn-sm" @click="openGrade(s.id)">{{ s.status === 'graded' ? 'مراجعة' : 'تصحيح' }}</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="text-sm text-surface-400">لا توجد تسليمات بعد.</p>
        </template>

        <!-- شاشة التصحيح -->
        <template v-else-if="view === 'grade' && detail">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 class="font-black text-surface-900 dark:text-white">{{ detail.assessment.title }}</h3>
                    <p class="text-xs text-surface-400">{{ detail.submission.student_name }} · سُلّم {{ fmt(detail.submission.submitted_at) }} · الطالب {{ detail.navigation.position }} من {{ detail.navigation.total }}</p>
                </div>
                <div class="flex gap-2">
                    <button type="button" class="btn-outline btn-sm" :disabled="!detail.navigation.prev_id" @click="openGrade(detail.navigation.prev_id)">→ السابق</button>
                    <button type="button" class="btn-outline btn-sm" :disabled="!detail.navigation.next_id" @click="openGrade(detail.navigation.next_id)">التالي ←</button>
                    <button type="button" class="btn-outline btn-sm" @click="openSubmissions(current)">التسليمات</button>
                </div>
            </div>

            <!-- اختبار إلكتروني: سؤال سؤال -->
            <template v-if="detail.kind === 'quiz'">
                <article v-for="(q, i) in detail.questions" :key="q.id" class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4 space-y-3">
                    <div class="flex items-start justify-between gap-3">
                        <h4 class="font-black text-surface-900 dark:text-white">السؤال {{ i + 1 }} <span class="text-xs text-surface-400">({{ q.points }} درجة)</span></h4>
                        <span v-if="q.is_correct === true" class="text-emerald-500 text-xs font-black">✓ صحيحة</span>
                        <span v-else-if="q.is_correct === false" class="text-red-500 text-xs font-black">✗ خاطئة</span>
                    </div>
                    <SafeHtml :html="q.question_text" class="text-sm" />
                    <div v-if="q.options.length" class="space-y-1">
                        <div v-for="o in q.options" :key="o.id" class="rounded-lg px-3 py-2 text-sm"
                            :class="o.is_correct ? 'bg-emerald-500/10 font-bold' : o.selected ? 'bg-red-500/10' : 'bg-surface-50 dark:bg-surface-800'">
                            <span v-if="o.selected">⬤ </span><span v-else>○ </span>{{ o.text }}
                            <span v-if="o.is_correct" class="text-emerald-600 text-xs font-black"> — الإجابة الصحيحة</span>
                            <span v-if="o.selected" class="text-xs font-bold"> — إجابة الطالب</span>
                        </div>
                    </div>
                    <div v-if="q.student_text" class="rounded-lg bg-surface-50 dark:bg-surface-800 p-3 text-sm whitespace-pre-wrap"><span class="font-black block mb-1">إجابة الطالب:</span>{{ q.student_text }}</div>
                    <a v-if="q.file_download_url" :href="q.file_download_url" target="_blank" rel="noopener" class="btn-outline btn-sm inline-flex">فتح ملف الحل الورقي</a>
                    <div v-if="q.model_answer" class="rounded-lg bg-amber-500/10 p-3 text-sm whitespace-pre-wrap"><span class="font-black block mb-1">نموذج الإجابة:</span>{{ q.model_answer }}</div>
                    <div class="flex flex-wrap items-center gap-3">
                        <label class="text-sm font-bold">الدرجة
                            <input v-model="scores[q.id]" type="number" min="0" :max="q.points" step="0.5"
                                class="w-24 rounded-lg border border-surface-300 dark:border-surface-600 bg-transparent px-2 py-1 mx-1" />
                            / {{ q.points }}
                        </label>
                    </div>
                    <textarea v-model="questionFeedback[q.id]" rows="2" placeholder="تعليق المعلم على هذا السؤال (اختياري)"
                        class="w-full rounded-lg border border-surface-300 dark:border-surface-600 bg-transparent p-2 text-sm"></textarea>
                </article>
                <div class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4 space-y-3">
                    <div class="font-black text-lg">المجموع: {{ totalEarned }} / {{ totalMax }}</div>
                    <textarea v-model="overallFeedback" rows="2" placeholder="تعليق عام للطالب (اختياري)"
                        class="w-full rounded-lg border border-surface-300 dark:border-surface-600 bg-transparent p-2 text-sm"></textarea>
                </div>
            </template>

            <!-- تقييم / ورقي: ملف الطالب + درجة -->
            <template v-else>
                <div class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4 space-y-3">
                    <div class="flex flex-wrap gap-2">
                        <a v-if="detail.submission.file_url" :href="detail.submission.file_url" target="_blank" rel="noopener" class="btn-primary btn-sm">فتح ملف إجابة الطالب</a>
                        <a v-if="detail.assessment.file_url" :href="detail.assessment.file_url" target="_blank" rel="noopener" class="btn-outline btn-sm">فتح ملف التقييم</a>
                    </div>
                    <label class="text-sm font-bold block">الدرجة
                        <input v-model="worksheetScore" type="number" min="0" :max="detail.assessment.max_score"
                            class="w-24 rounded-lg border border-surface-300 dark:border-surface-600 bg-transparent px-2 py-1 mx-1" />
                        / {{ detail.assessment.max_score }}
                    </label>
                    <textarea v-model="overallFeedback" rows="3" placeholder="تعليق المعلم (اختياري)"
                        class="w-full rounded-lg border border-surface-300 dark:border-surface-600 bg-transparent p-2 text-sm"></textarea>
                </div>
            </template>

            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn-primary" :disabled="saving" @click="save(false)">حفظ الدرجات</button>
                <button v-if="detail.navigation.next_id" type="button" class="btn-outline" :disabled="saving" @click="save(true)">حفظ والطالب التالي ←</button>
            </div>

            <!-- سجل النتائج -->
            <section class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4">
                <h4 class="font-black mb-2 text-surface-900 dark:text-white">سجل النتائج — {{ detail.submission.student_name }}</h4>
                <table class="w-full text-sm">
                    <thead><tr class="text-surface-400 text-xs">
                        <th class="text-start p-2">المحاولة</th><th class="text-start p-2">التاريخ</th>
                        <th class="text-start p-2">الدرجة</th><th class="text-start p-2">الحالة</th><th class="p-2"></th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="h in detail.history" :key="h.id" class="border-t border-surface-100 dark:border-surface-800" :class="h.id === detail.submission.id ? 'font-black' : ''">
                            <td class="p-2">{{ h.attempt_number }}</td>
                            <td class="p-2">{{ fmt(h.submitted_at) }}</td>
                            <td class="p-2">{{ h.earned ?? '—' }} / {{ h.maximum ?? '—' }}</td>
                            <td class="p-2">{{ h.status === 'graded' ? 'تم التصحيح' : 'بانتظار التصحيح' }}</td>
                            <td class="p-2 text-end"><button v-if="h.id !== detail.submission.id" type="button" class="btn-outline btn-sm" @click="openGrade(h.id)">فتح</button></td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <!-- نسخ الاختبار لمجموعات نفس الصف والمادة -->
        <div v-if="copyFor" dir="rtl" class="fixed inset-0 z-[100] bg-black/60 flex items-start sm:items-center justify-center p-3 sm:p-6 overflow-y-auto" @click.self="copyFor = null">
            <div class="card p-5 sm:p-6 w-full max-w-lg my-auto max-h-[calc(100dvh-1.5rem)] overflow-y-auto space-y-4 text-start">
                <h3 class="font-black text-surface-900 dark:text-white">نسخ «{{ copyFor.title }}» لمجموعات أخرى</h3>
                <p class="text-xs text-surface-400 font-bold">هيتنسخ بالأسئلة والإعدادات كمسودة غير منشورة في كل مجموعة، وانت تنشره من هناك وقت ما تحب.</p>
                <label class="flex items-center gap-2 text-sm font-bold"><input v-model="copyMode" type="radio" value="all" class="rounded" /> كل مجموعات نفس الصف والمادة ({{ copyGroups.length }})</label>
                <label class="flex items-center gap-2 text-sm font-bold"><input v-model="copyMode" type="radio" value="selected" class="rounded" /> مجموعات محددة</label>
                <div v-if="copyMode === 'selected'" class="space-y-2 max-h-56 overflow-y-auto">
                    <label v-for="g in copyGroups" :key="g.id" class="flex items-center gap-2 text-sm font-bold">
                        <input v-model="copySelected" type="checkbox" :value="g.id" class="rounded" /> {{ g.name }}
                        <span v-if="g.already_has" class="text-xs text-amber-500">— يوجد اختبار بنفس العنوان (هيتخطى)</span>
                    </label>
                    <p v-if="!copyGroups.length" class="text-sm text-surface-400">لا توجد مجموعات أخرى لنفس الصف والمادة.</p>
                </div>
                <div v-if="copyResults.length" class="space-y-1 text-sm font-bold">
                    <p v-for="r in copyResults" :key="r.group_id" :class="r.status === 'copied' ? 'text-emerald-600' : 'text-amber-500'">{{ r.group_name }}: {{ r.message }}</p>
                </div>
                <div class="flex flex-wrap gap-2 justify-end">
                    <button type="button" class="btn-outline btn-sm" @click="copyFor = null">إغلاق</button>
                    <button type="button" class="btn-primary btn-sm" :disabled="copying || !copyGroups.length" @click="doCopy">{{ copying ? 'جارٍ النسخ…' : 'نسخ الاختبار' }}</button>
                </div>
            </div>
        </div>

        <!-- إعدادات التقييم: نشر + وقت + سماح + خيارات -->
        <div v-if="settingsFor" dir="rtl" class="fixed inset-0 z-[100] bg-black/60 flex items-start sm:items-center justify-center p-3 sm:p-6 overflow-y-auto" @click.self="settingsFor = null">
            <div class="card p-5 sm:p-6 w-full max-w-2xl my-auto max-h-[calc(100dvh-1.5rem)] sm:max-h-[calc(100dvh-3rem)] overflow-y-auto space-y-4 text-start">
                <h3 class="font-black text-surface-900 dark:text-white">إعدادات: {{ settingsFor.title }}</h3>
                <label class="block text-sm font-bold">العنوان<input v-model="settingsForm.title" class="input w-full mt-1" /></label>
                <label class="flex items-center gap-2 text-sm font-bold"><input v-model="settingsForm.is_active" type="checkbox" class="rounded" /> منشور للطلاب</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 [&_label]:min-w-0 [&_input]:min-w-0 [&_select]:min-w-0">
                    <label class="text-sm font-bold">متاح من<input v-model="settingsForm.available_from" type="datetime-local" dir="ltr" class="input w-full mt-1" /></label>
                    <label class="text-sm font-bold">متاح إلى / موعد التسليم<input v-model="settingsForm.available_until" :type="settingsFor.kind === 'quiz' ? 'datetime-local' : 'date'" dir="ltr" class="input w-full mt-1" /></label>
                    <label class="text-sm font-bold">عدد المحاولات<input v-model.number="settingsForm.max_attempts" type="number" min="1" max="20" class="input w-full mt-1" /></label>
                    <label class="text-sm font-bold">التصنيف<select v-model="settingsForm.category" class="input w-full mt-1"><option value="formative">تقييم بنائي</option><option value="unit_test">اختبار وحدة</option><option value="short">تقييم قصير</option></select></label>
                </div>
                <label class="flex items-center gap-2 text-sm font-bold"><input v-model="settingsForm.allow_late_submission" type="checkbox" class="rounded" /> السماح بالتسليم المتأخر</label>
                <template v-if="settingsFor.kind === 'quiz'">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 [&_label]:min-w-0 [&_input]:min-w-0 [&_select]:min-w-0">
                        <label class="text-sm font-bold">إصدار الدرجات<select v-model="settingsForm.grade_release" class="input w-full mt-1"><option value="instant">فوري</option><option value="manual">يدوي</option></select></label>
                        <label class="text-sm font-bold">احتساب الدرجة<select v-model="settingsForm.aggregation" class="input w-full mt-1"><option value="last">آخر محاولة</option><option value="best">أفضل درجة</option></select></label>
                        <label class="text-sm font-bold">مدة الاختبار (دقيقة)<input v-model.number="settingsForm.time_limit_minutes" type="number" min="1" max="600" class="input w-full mt-1" /></label>
                        <label class="text-sm font-bold">درجة النجاح %<input v-model.number="settingsForm.passing_score" type="number" min="0" max="100" class="input w-full mt-1" /></label>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-sm font-bold">
                        <label class="flex gap-2"><input v-model="settingsForm.shuffle_questions" type="checkbox" class="rounded" /> ترتيب الأسئلة عشوائيًا</label>
                        <label class="flex gap-2"><input v-model="settingsForm.shuffle_choices" type="checkbox" class="rounded" /> ترتيب الاختيارات عشوائيًا</label>
                        <label class="flex gap-2"><input v-model="settingsForm.allow_navigation" type="checkbox" class="rounded" /> تنقل بين الأسئلة</label>
                        <label class="flex gap-2"><input v-model="settingsForm.allow_review" type="checkbox" class="rounded" /> مراجعة الإجابات</label>
                        <label class="flex gap-2"><input v-model="settingsForm.show_correct_answer" type="checkbox" class="rounded" /> إظهار الإجابة الصحيحة</label>
                        <label class="flex gap-2"><input v-model="settingsForm.instant_feedback" type="checkbox" class="rounded" /> تصحيح فوري</label>
                        <label class="flex gap-2"><input v-model="settingsForm.skip_correct_on_retry" type="checkbox" class="rounded" /> تخطي الصحيح عند الإعادة</label>
                    </div>
                </template>
                <label v-else class="block text-sm font-bold">الدرجة القصوى<input v-model.number="settingsForm.max_score" type="number" min="1" max="1000" class="input w-full mt-1" /></label>
                <div class="flex flex-wrap gap-2 justify-end sticky bottom-0 bg-inherit pt-3 pb-1">
                    <button type="button" class="btn-outline btn-sm" @click="settingsFor = null">إلغاء</button>
                    <button type="button" class="btn-primary btn-sm" :disabled="saving" @click="saveSettings">حفظ الإعدادات</button>
                </div>
            </div>
        </div>
    </div>
</template>

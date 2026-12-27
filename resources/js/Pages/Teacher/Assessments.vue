<script setup>
import { computed, ref, watch } from 'vue';
import { Head, useForm, router, Link } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import Icon from '@/Components/Icon.vue';
import { useConfirm } from '@/composables/useConfirm';
import { useTeacherGroupReturn } from '@/composables/useTeacherGroupReturn';
import { uploadDirectToBlob, contentTypeForFile, fileExtension, directUploadErrorMessage } from '@/lib/directBlobUpload';

const props = defineProps({
    worksheets: { type: Array, default: () => [] },
    quizzes: { type: Array, default: () => [] },
    submissions: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    assignments: { type: Array, default: () => [] },
    units: { type: Array, default: () => [] },
    libraryResources: { type: Array, default: () => [] },
    selectedGroupId: { type: Number, default: null },
    initialTab: { type: String, default: 'assessments' }, // assessments | quizzes | submissions
    directUploads: {
        type: Object,
        default: () => ({ enabled: false, handle_url: '/api/blob-upload', max_bytes: 10 * 1024 * 1024 }),
    },
});

const { confirm } = useConfirm();
const { backHref, backLabel } = useTeacherGroupReturn({
    explicitGroupId: () => props.selectedGroupId,
    defaultHref: () => route('teacher.dashboard'),
    defaultLabel: 'العودة إلى لوحة المعلم',
});

const activeTab = ref(props.initialTab);
const activeGroupFilter = ref(props.selectedGroupId || 'all');
const assessmentStatusFilter = ref('all'); // all | published | suspended

// ── Cascading Classification Filters (المادة / المرحلة / الصف / المسار) for Paper & Electronic tabs ──
const STAGE_LABELS = { primary: 'ابتدائي', preparatory: 'إعدادي', secondary: 'ثانوي' };
const TRACK_LABELS = { science: 'المسار العلمي', arts: 'المسار الأدبي', technology: 'المسار التكنولوجي' };

function extractBaseGrade(grade) {
    if (!grade) return { key: '', name: '' };
    const key = String(grade.key || '');
    const name = String(grade.name || '');
    const m = key.match(/^grade_(11|12)(?:_.+)?$/);
    if (m) {
        return { key: `grade_${m[1]}`, name: m[1] === '11' ? 'الصف الحادي عشر' : 'الصف الثاني عشر' };
    }
    if (grade.track) {
        return { key: key.replace(/_(science|arts|technology|literary)$/, ''), name: name.split('—')[0].trim() || name };
    }
    return { key, name };
}

const normalizedMeta = computed(() => {
    const entries = [];
    for (const a of props.assignments || []) {
        const g = a.grade || {};
        const base = extractBaseGrade(g);
        entries.push({
            subject_id: a.subject?.id ?? null,
            subject_name: a.subject?.name ?? '',
            stage_key: g.stage ?? '',
            stage_name: STAGE_LABELS[g.stage] ?? g.stage ?? '',
            base_grade_key: base.key,
            base_grade_name: base.name,
            track_key: g.track ?? '',
            track_name: g.track ? (TRACK_LABELS[g.track] ?? g.track) : '',
        });
    }
    for (const item of [...props.worksheets, ...props.quizzes]) {
        const g = item.grade || {};
        const base = extractBaseGrade(g);
        if (item.subject?.id) {
            entries.push({
                subject_id: item.subject.id,
                subject_name: item.subject.name,
                stage_key: g.stage ?? '',
                stage_name: STAGE_LABELS[g.stage] ?? g.stage ?? '',
                base_grade_key: base.key,
                base_grade_name: base.name,
                track_key: g.track ?? '',
                track_name: g.track ? (TRACK_LABELS[g.track] ?? g.track) : '',
            });
        }
    }
    return entries;
});

function buildClassOptions(f) {
    const subjectsMap = new Map();
    for (const e of normalizedMeta.value) {
        if (e.subject_id && !subjectsMap.has(e.subject_id)) subjectsMap.set(e.subject_id, { id: e.subject_id, name: e.subject_name });
    }
    const bySubj = f.subject_id ? normalizedMeta.value.filter((e) => Number(e.subject_id) === Number(f.subject_id)) : normalizedMeta.value;
    const stagesMap = new Map();
    for (const e of bySubj) {
        if (e.stage_key && !stagesMap.has(e.stage_key)) stagesMap.set(e.stage_key, { key: e.stage_key, name: e.stage_name });
    }
    const byStage = f.stage ? bySubj.filter((e) => e.stage_key === f.stage) : bySubj;
    const gradesMap = new Map();
    for (const e of byStage) {
        if (e.base_grade_key && !gradesMap.has(e.base_grade_key)) gradesMap.set(e.base_grade_key, { key: e.base_grade_key, name: e.base_grade_name });
    }
    const byGrade = f.grade ? byStage.filter((e) => e.base_grade_key === f.grade) : byStage;
    const tracksMap = new Map();
    for (const e of byGrade) {
        if (e.track_key && !tracksMap.has(e.track_key)) tracksMap.set(e.track_key, { key: e.track_key, name: e.track_name });
    }
    return {
        subjects: Array.from(subjectsMap.values()),
        stages: Array.from(stagesMap.values()),
        grades: Array.from(gradesMap.values()),
        tracks: Array.from(tracksMap.values()),
    };
}

// Paper assessments filter
const paperFilter = ref({ subject_id: '', stage: '', grade: '', track: '' });
const appliedPaperFilter = ref({ ...paperFilter.value });
const paperOptions = computed(() => buildClassOptions(paperFilter.value));
const paperRequiresTrack = computed(() =>
    paperFilter.value.stage === 'secondary' &&
    (paperFilter.value.grade === 'grade_11' || paperFilter.value.grade === 'grade_12' || paperOptions.value.tracks.length > 0)
);
watch(() => paperFilter.value.subject_id, () => { paperFilter.value.stage = ''; paperFilter.value.grade = ''; paperFilter.value.track = ''; });
watch(() => paperFilter.value.stage, () => { paperFilter.value.grade = ''; paperFilter.value.track = ''; });
watch(() => paperFilter.value.grade, () => { paperFilter.value.track = ''; });
function applyPaperFilter() { appliedPaperFilter.value = { ...paperFilter.value }; }
function resetPaperFilter() { paperFilter.value = { subject_id: '', stage: '', grade: '', track: '' }; appliedPaperFilter.value = { ...paperFilter.value }; }

// Electronic exams filter
const quizFilter = ref({ subject_id: '', stage: '', grade: '', track: '' });
const appliedQuizFilter = ref({ ...quizFilter.value });
const quizOptions = computed(() => buildClassOptions(quizFilter.value));
const quizRequiresTrack = computed(() =>
    quizFilter.value.stage === 'secondary' &&
    (quizFilter.value.grade === 'grade_11' || quizFilter.value.grade === 'grade_12' || quizOptions.value.tracks.length > 0)
);
watch(() => quizFilter.value.subject_id, () => { quizFilter.value.stage = ''; quizFilter.value.grade = ''; quizFilter.value.track = ''; });
watch(() => quizFilter.value.stage, () => { quizFilter.value.grade = ''; quizFilter.value.track = ''; });
watch(() => quizFilter.value.grade, () => { quizFilter.value.track = ''; });
function applyQuizFilter() { appliedQuizFilter.value = { ...quizFilter.value }; }
function resetQuizFilter() { quizFilter.value = { subject_id: '', stage: '', grade: '', track: '' }; appliedQuizFilter.value = { ...quizFilter.value }; }

function matchesClassFilter(item, f) {
    if (f.subject_id && Number(item.subject?.id) !== Number(f.subject_id)) return false;
    const g = item.grade || {};
    if (f.stage && g.stage !== f.stage) return false;
    if (f.grade && extractBaseGrade(g).key !== f.grade) return false;
    if (f.track && g.track !== f.track) return false;
    return true;
}

// Filtered lists
const filteredWorksheets = computed(() => {
    return props.worksheets.filter((w) => {
        if (activeGroupFilter.value !== 'all' && w.teaching_group_id && w.teaching_group_id !== Number(activeGroupFilter.value)) {
            return false;
        }
        if (assessmentStatusFilter.value === 'published' && !w.is_active) return false;
        if (assessmentStatusFilter.value === 'suspended' && w.is_active) return false;
        return matchesClassFilter(w, appliedPaperFilter.value);
    });
});

const filteredQuizzes = computed(() => {
    return props.quizzes.filter((q) => {
        if (activeGroupFilter.value !== 'all' && q.teaching_group_id && q.teaching_group_id !== Number(activeGroupFilter.value)) {
            return false;
        }
        if (assessmentStatusFilter.value === 'published' && !q.is_active) return false;
        if (assessmentStatusFilter.value === 'suspended' && q.is_active) return false;
        return matchesClassFilter(q, appliedQuizFilter.value);
    });
});

const pendingSubmissions = computed(() => props.submissions.filter((s) => !s.is_graded));

// ── Assessment Form & Modal ──────────────────────────────────────────
const isAssessmentModalOpen = ref(false);
const editingAssessmentId = ref(null);

const assessmentForm = useForm({
    title: '',
    type: 'paper_exam', // paper_exam | homework | study
    teaching_group_id: '',
    curriculum_unit_id: '',
    lesson_id: '',
    file: null,
    blob_url: '',
    blob_pathname: '',
    resource_id: '',
    available_from: '',
    due_date: '',
    allow_late_submission: false,
    max_attempts: 1,
    max_score: 100,
    is_active: true,
});

const availableLessons = computed(() => {
    if (!assessmentForm.curriculum_unit_id) return [];
    const unit = props.units.find((u) => u.id === Number(assessmentForm.curriculum_unit_id));
    return unit?.lessons || [];
});

function openCreateAssessmentModal() {
    editingAssessmentId.value = null;
    assessmentForm.reset();
    assessmentForm.type = 'paper_exam';
    assessmentForm.max_score = 100;
    assessmentForm.max_attempts = 1;
    assessmentForm.allow_late_submission = false;
    assessmentForm.is_active = true;
    if (activeGroupFilter.value !== 'all') {
        assessmentForm.teaching_group_id = activeGroupFilter.value;
    }
    if (props.units.length > 0) {
        assessmentForm.curriculum_unit_id = props.units[0].id;
    }
    isAssessmentModalOpen.value = true;
}

function openEditAssessmentModal(item) {
    editingAssessmentId.value = item.id;
    assessmentForm.reset();
    assessmentForm.title = item.title;
    assessmentForm.type = item.type;
    assessmentForm.teaching_group_id = item.teaching_group_id || '';
    assessmentForm.curriculum_unit_id = item.unit?.id || '';
    assessmentForm.lesson_id = item.lesson?.id || '';
    assessmentForm.available_from = item.available_from ? item.available_from.substring(0, 16) : '';
    assessmentForm.due_date = item.due_date || '';
    assessmentForm.allow_late_submission = item.allow_late_submission;
    assessmentForm.max_attempts = item.max_attempts;
    assessmentForm.max_score = item.max_score;
    assessmentForm.is_active = item.is_active;
    isAssessmentModalOpen.value = true;
}

const ASSESSMENT_MIME_TYPES = {
    pdf: 'application/pdf',
    doc: 'application/msword',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    odt: 'application/vnd.oasis.opendocument.text',
    ppt: 'application/vnd.ms-powerpoint',
    pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    zip: 'application/zip',
    png: 'image/png',
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
};
const assessmentUploading = ref(false);

function handleFileUpload(e) {
    const file = e.target.files?.[0] || null;
    assessmentForm.clearErrors('file');
    if (file && file.size > props.directUploads.max_bytes) {
        assessmentForm.file = null;
        e.target.value = '';
        assessmentForm.setError('file', 'حجم الملف يجب ألا يتجاوز 10 ميجابايت.');
        return;
    }
    if (file && !ASSESSMENT_MIME_TYPES[fileExtension(file)]) {
        assessmentForm.file = null;
        e.target.value = '';
        assessmentForm.setError('file', 'صيغة الملف غير مسموحة. الصيغ المسموحة: PDF أو Word أو PowerPoint أو ZIP أو صورة.');
        return;
    }
    assessmentForm.file = file;
    assessmentForm.blob_url = '';
    assessmentForm.blob_pathname = '';
}

async function submitAssessmentForm() {
    // Direct-to-Blob in production so 10MB files are not capped by the
    // serverless request body limit; multipart stays for local dev.
    if (assessmentForm.file && props.directUploads.enabled) {
        assessmentUploading.value = true;
        assessmentForm.clearErrors('file');
        try {
            const blob = await uploadDirectToBlob({
                authorizeUrl: route('teacher.assessments.authorize-upload'),
                handleUrl: props.directUploads.handle_url,
                authorizePayload: {
                    extension: fileExtension(assessmentForm.file),
                    content_type: contentTypeForFile(assessmentForm.file, ASSESSMENT_MIME_TYPES),
                    file_size: assessmentForm.file.size,
                },
                file: assessmentForm.file,
            });
            assessmentForm.blob_url = blob.url;
            assessmentForm.blob_pathname = blob.pathname;
            assessmentForm.file = null;
        } catch (error) {
            assessmentForm.setError('file', directUploadErrorMessage(error));
            assessmentUploading.value = false;
            return;
        }
        assessmentUploading.value = false;
    }

    const options = {
        onSuccess: () => {
            isAssessmentModalOpen.value = false;
            assessmentForm.reset();
        },
    };
    if (editingAssessmentId.value) {
        assessmentForm.put(route('teacher.assessments.update', { worksheet: editingAssessmentId.value }), options);
    } else {
        assessmentForm.post(route('teacher.assessments.store'), options);
    }
}

async function toggleAssessmentStatus(item) {
    router.post(route('teacher.assessments.toggle-status', { worksheet: item.id }), {}, {
        preserveScroll: true,
    });
}

async function deleteAssessment(item) {
    const ok = await confirm({
        title: 'حذف التقييم',
        message: `هل أنت متأكد من حذف التقييم "${item.title}"؟ سيتم حذف جميع التسليمات المرتبطة به.`,
        confirmLabel: 'نعم، احذف',
        variant: 'danger',
    });
    if (ok) {
        router.delete(route('teacher.assessments.destroy', { worksheet: item.id }), {
            preserveScroll: true,
        });
    }
}

// ── Library Selection Modal ──────────────────────────────────────────
const isLibraryModalOpen = ref(false);
const selectedLibraryResource = ref(null);

function openLibraryModal() {
    selectedLibraryResource.value = null;
    isLibraryModalOpen.value = true;
}

function selectLibraryResource(res) {
    selectedLibraryResource.value = res;
    // Prefill assessment modal
    openCreateAssessmentModal();
    isLibraryModalOpen.value = false;
    assessmentForm.resource_id = res.id;
    assessmentForm.title = res.title;
    assessmentForm.type = 'paper_exam';
}

// ── Quizzes Controls ────────────────────────────────────────────────
async function toggleQuizStatus(quiz) {
    router.post(route('teacher.assessments.quizzes.toggle-status', { quiz: quiz.id }), {}, {
        preserveScroll: true,
    });
}

async function deleteQuiz(quiz) {
    const ok = await confirm({
        title: 'حذف الاختبار الإلكتروني',
        message: `هل أنت متأكد من حذف الاختبار "${quiz.title}"؟`,
        confirmLabel: 'نعم، احذف',
        variant: 'danger',
    });
    if (ok) {
        router.delete(route('teacher.quizzes.destroy', { quiz: quiz.id }), {
            preserveScroll: true,
        });
    }
}

// ── Grading Modal ───────────────────────────────────────────────────
const gradingModal = ref({
    isOpen: false,
    submission: null,
});

const gradeForm = useForm({
    score: '',
    teacher_feedback: '',
});

function openGradingModal(sub) {
    gradingModal.value.submission = sub;
    gradeForm.reset();
    gradeForm.score = sub.score !== null ? sub.score : '';
    gradeForm.teacher_feedback = sub.teacher_feedback || '';
    gradingModal.value.isOpen = true;
}

function closeGradingModal() {
    gradingModal.value.isOpen = false;
    gradingModal.value.submission = null;
    gradeForm.reset();
}

function submitGrading() {
    if (!gradingModal.value.submission) return;
    gradeForm.post(route('teacher.assessments.grade', { submission: gradingModal.value.submission.id }), {
        preserveScroll: true,
        onSuccess: () => {
            closeGradingModal();
        },
    });
}

function setPresetFeedback(text) {
    gradeForm.teacher_feedback = text;
}

function formatDate(val) {
    if (!val) return 'مفتوح بدون موعد';
    return new Date(val).toLocaleDateString('ar-QA-u-nu-latn', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

function formatDateTime(val) {
    if (!val) return 'غير محدد';
    return new Date(val).toLocaleString('ar-QA-u-nu-latn', {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}
</script>

<template>
    <Head title="التقييمات والاختبارات - لوحة المعلم" />

    <DashboardLayout>
        <div class="space-y-6">
            <!-- Header -->
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div class="space-y-2">
                    <div>
                        <Link :href="backHref" class="btn-back-orange">
                            <span>→</span>
                            <span>{{ backLabel }}</span>
                        </Link>
                    </div>
                    <h1 class="text-2xl sm:text-3xl font-black text-surface-900 dark:text-white flex items-center gap-2.5">
                        <span class="w-10 h-10 rounded-2xl bg-primary-500/10 text-primary-500 flex items-center justify-center">
                            <Icon name="assignment" class="w-6 h-6" />
                        </span>
                        <span>التقييمات والاختبارات</span>
                    </h1>
                    <p class="text-xs sm:text-sm text-surface-500">
                        إنشاء وإسناد التقييمات المقالية والورقية والاختبارات الإلكترونية، وجدولة المواعيد والتصحيح.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        @click="openLibraryModal"
                        class="btn-outline btn-sm flex items-center gap-1.5 font-bold"
                    >
                        <Icon name="book" class="w-4 h-4 text-primary-500" />
                        <span>إضافة تقييم من المكتبة</span>
                    </button>

                    <button
                        type="button"
                        @click="openCreateAssessmentModal"
                        class="btn-primary btn-sm flex items-center gap-1.5 font-bold shadow-sm"
                    >
                        <Icon name="plus" class="w-4 h-4" />
                        <span>إنشاء تقييم جديد</span>
                    </button>
                </div>
            </div>

            <!-- Metric Summary Cards -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                <div class="card p-4 flex items-center justify-between">
                    <div>
                        <span class="text-xs text-surface-400 font-bold">التقييمات المسندة</span>
                        <div class="text-2xl font-black text-surface-900 dark:text-white mt-1">{{ worksheets.length }}</div>
                        <span class="text-[10px] text-surface-400">مقالي ودوري</span>
                    </div>
                    <div class="w-10 h-10 rounded-2xl bg-primary-500/10 text-primary-500 flex items-center justify-center font-bold">
                        📑
                    </div>
                </div>

                <div class="card p-4 flex items-center justify-between">
                    <div>
                        <span class="text-xs text-surface-400 font-bold">الاختبارات الإلكترونية</span>
                        <div class="text-2xl font-black text-surface-900 dark:text-white mt-1">{{ quizzes.length }}</div>
                        <span class="text-[10px] text-surface-400">بنك الأسئلة</span>
                    </div>
                    <div class="w-10 h-10 rounded-2xl bg-purple-500/10 text-purple-500 flex items-center justify-center font-bold">
                        📝
                    </div>
                </div>

                <div class="card p-4 flex items-center justify-between">
                    <div>
                        <span class="text-xs text-surface-400 font-bold">تسليمات بانتظار التصحيح</span>
                        <div class="text-2xl font-black text-amber-500 mt-1">{{ pendingSubmissions.length }}</div>
                        <span class="text-[10px] text-amber-500/80">إجابات طلاب مقالية</span>
                    </div>
                    <div class="w-10 h-10 rounded-2xl bg-amber-500/10 text-amber-500 flex items-center justify-center font-bold">
                        ⏳
                    </div>
                </div>

                <div class="card p-4 flex items-center justify-between">
                    <div>
                        <span class="text-xs text-surface-400 font-bold">إجمالي التسليمات</span>
                        <div class="text-2xl font-black text-green-500 mt-1">{{ submissions.length }}</div>
                        <span class="text-[10px] text-green-500/80">تم استلامها</span>
                    </div>
                    <div class="w-10 h-10 rounded-2xl bg-green-500/10 text-green-500 flex items-center justify-center font-bold">
                        ✓
                    </div>
                </div>
            </div>

            <!-- Filters Bar & Tabs -->
            <div class="card p-4 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-surface-100 dark:border-surface-800 pb-3">
                    <!-- Navigation Tabs -->
                    <div class="flex items-center gap-2 overflow-x-auto">
                        <button
                            type="button"
                            @click="activeTab = 'assessments'"
                            class="px-4 py-2 rounded-xl text-xs sm:text-sm font-bold transition-all whitespace-nowrap flex items-center gap-2"
                            :class="activeTab === 'assessments' ? 'bg-primary-600 text-white shadow-sm' : 'bg-surface-100 dark:bg-surface-800 text-surface-600 dark:text-surface-300 hover:bg-surface-200'"
                        >
                            <span>📑 التقييمات المقالية والورقية</span>
                            <span class="px-1.5 py-0.5 rounded-full text-[10px]" :class="activeTab === 'assessments' ? 'bg-white/20' : 'bg-surface-200 dark:bg-surface-700'">{{ worksheets.length }}</span>
                        </button>

                        <button
                            type="button"
                            @click="activeTab = 'quizzes'"
                            class="px-4 py-2 rounded-xl text-xs sm:text-sm font-bold transition-all whitespace-nowrap flex items-center gap-2"
                            :class="activeTab === 'quizzes' ? 'bg-primary-600 text-white shadow-sm' : 'bg-surface-100 dark:bg-surface-800 text-surface-600 dark:text-surface-300 hover:bg-surface-200'"
                        >
                            <span>📝 الاختبارات الإلكترونية</span>
                            <span class="px-1.5 py-0.5 rounded-full text-[10px]" :class="activeTab === 'quizzes' ? 'bg-white/20' : 'bg-surface-200 dark:bg-surface-700'">{{ quizzes.length }}</span>
                        </button>

                        <button
                            type="button"
                            @click="activeTab = 'submissions'"
                            class="px-4 py-2 rounded-xl text-xs sm:text-sm font-bold transition-all whitespace-nowrap flex items-center gap-2"
                            :class="activeTab === 'submissions' ? 'bg-primary-600 text-white shadow-sm' : 'bg-surface-100 dark:bg-surface-800 text-surface-600 dark:text-surface-300 hover:bg-surface-200'"
                        >
                            <span>✍️ تصحيح ورصد إجابات الطلاب</span>
                            <span v-if="pendingSubmissions.length" class="px-1.5 py-0.5 rounded-full text-[10px] bg-amber-500 text-white font-bold animate-pulse">{{ pendingSubmissions.length }}</span>
                        </button>
                    </div>

                    <!-- Group Filter -->
                    <div class="flex items-center gap-2 shrink-0">
                        <label class="text-xs font-bold text-surface-400">المجموعة:</label>
                        <select
                            v-model="activeGroupFilter"
                            class="text-xs rounded-xl bg-surface-50 dark:bg-surface-900 border border-surface-200 dark:border-surface-700 px-3 py-1.5"
                        >
                            <option value="all">كل المجموعات</option>
                            <option v-for="g in groups" :key="g.id" :value="g.id">
                                {{ g.name }} ({{ g.assignment?.subject?.name }})
                            </option>
                        </select>
                    </div>
                </div>

                <!-- ── TAB 1: ASSESSMENTS LIST (Paper / Essay) ───────── -->
                <div v-if="activeTab === 'assessments'" class="space-y-4">
                    <!-- Cascading Filter Bar (المادة / المرحلة / الصف / المسار / بحث) per Image 5 -->
                    <div class="rounded-2xl border border-surface-700/80 bg-surface-900/50 p-3.5 flex flex-wrap items-end gap-3">
                        <div class="flex-1 min-w-[130px]">
                            <label class="input-label">المادة</label>
                            <select v-model="paperFilter.subject_id" class="input text-sm font-bold">
                                <option value="">كل المواد</option>
                                <option v-for="s in paperOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="flex-1 min-w-[120px]">
                            <label class="input-label">المرحلة</label>
                            <select v-model="paperFilter.stage" class="input text-sm font-bold">
                                <option value="">كل المراحل</option>
                                <option v-for="st in paperOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                            </select>
                        </div>
                        <div class="flex-1 min-w-[140px]">
                            <label class="input-label">الصف</label>
                            <select v-model="paperFilter.grade" class="input text-sm font-bold">
                                <option value="">كل الصفوف</option>
                                <option v-for="g in paperOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                            </select>
                        </div>
                        <div v-if="paperRequiresTrack" class="flex-1 min-w-[150px]">
                            <label class="input-label">المسار</label>
                            <select v-model="paperFilter.track" class="input text-sm font-bold">
                                <option value="">كل المسارات</option>
                                <option v-for="t in paperOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                            </select>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <button type="button" class="btn-primary h-[42px] px-5 font-black" @click="applyPaperFilter">بحث</button>
                            <button v-if="paperFilter.subject_id || paperFilter.stage || paperFilter.grade || paperFilter.track" type="button" class="btn-ghost h-[42px] px-3 text-xs" @click="resetPaperFilter">إلغاء</button>
                        </div>
                    </div>

                    <div v-if="filteredWorksheets.length" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <article
                            v-for="sheet in filteredWorksheets"
                            :key="sheet.id"
                            class="card p-4 border border-surface-200 dark:border-surface-700 space-y-3 hover:border-primary-500/40 transition-all flex flex-col justify-between"
                        >
                            <div class="space-y-2.5">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="badge-primary text-xs font-black">
                                        {{ sheet.type_label }}
                                    </span>
                                    <span
                                        class="text-xs px-2.5 py-0.5 rounded-full font-bold"
                                        :class="sheet.is_active ? 'badge-green' : 'badge-gray'"
                                    >
                                        {{ sheet.status_label }}
                                    </span>
                                </div>

                                <!-- Structured fields per Image 5 -->
                                <dl class="space-y-1.5 text-sm">
                                    <div class="flex items-start gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">العنوان:</dt>
                                        <dd class="font-black text-white leading-snug">{{ sheet.title }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">المادة:</dt>
                                        <dd class="font-bold text-white">{{ sheet.subject?.name || '—' }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">الصف:</dt>
                                        <dd class="font-bold text-white">{{ sheet.grade?.name || '—' }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">المجموعة:</dt>
                                        <dd class="font-bold text-accent-300">{{ sheet.group?.name || 'جميع المجموعات للمادة' }}</dd>
                                    </div>
                                </dl>

                                <!-- Metrics row -->
                                <div class="grid grid-cols-3 gap-2 text-center bg-surface-900/60 p-2.5 rounded-xl border border-surface-800">
                                    <div>
                                        <span class="text-xs text-surface-400 block">الدرجة</span>
                                        <strong class="text-sm font-black text-white">{{ sheet.max_score }}</strong>
                                    </div>
                                    <div>
                                        <span class="text-xs text-surface-400 block">الموعد النهائي</span>
                                        <strong class="text-xs font-black text-white">{{ formatDate(sheet.due_date) }}</strong>
                                    </div>
                                    <div>
                                        <span class="text-xs text-surface-400 block">المحاولات</span>
                                        <strong class="text-sm font-black text-white">{{ sheet.max_attempts }}</strong>
                                    </div>
                                </div>
                            </div>

                            <!-- Actions footer -->
                            <div class="pt-3 border-t border-surface-800 flex items-center justify-between gap-2 flex-wrap">
                                <div class="flex items-center gap-1.5">
                                    <button
                                        type="button"
                                        @click="toggleAssessmentStatus(sheet)"
                                        class="btn-xs font-black rounded-lg px-3 py-1.5"
                                        :class="sheet.is_active ? 'btn-outline text-amber-400 border-amber-500/40' : 'btn-primary'"
                                    >
                                        {{ sheet.is_active ? 'تعليق' : 'نشر' }}
                                    </button>

                                    <button
                                        type="button"
                                        @click="openEditAssessmentModal(sheet)"
                                        class="btn-outline btn-xs font-bold px-3 py-1.5"
                                    >
                                        تعديل
                                    </button>

                                    <button
                                        type="button"
                                        @click="deleteAssessment(sheet)"
                                        class="btn-ghost btn-xs text-red-400 hover:bg-red-500/10 font-bold"
                                    >
                                        حذف
                                    </button>
                                </div>

                                <div class="text-xs text-surface-300 flex items-center gap-1 font-bold">
                                    <span>التسليمات:</span>
                                    <span class="text-primary-400">{{ sheet.total_submissions }}</span>
                                    <span v-if="sheet.pending_submissions > 0" class="text-amber-400">({{ sheet.pending_submissions }} بانتظار التصحيح)</span>
                                </div>
                            </div>
                        </article>
                    </div>

                    <div v-else class="card p-12 text-center text-surface-400">
                        <Icon name="assignment" class="w-12 h-12 mx-auto mb-3 text-surface-400 opacity-40" />
                        <h3 class="text-base font-bold text-surface-700 dark:text-surface-200">لا توجد تقييمات مطابقة</h3>
                        <p class="text-xs text-surface-400 mt-1 mb-4">أنشئ تقييماً مقالياً أو ارفق ورقة أسئلة وأسندها لطلاب مجموعاتك.</p>
                        <button type="button" @click="openCreateAssessmentModal" class="btn-primary btn-sm">
                            + إنشاء أول تقييم
                        </button>
                    </div>
                </div>

                <!-- ── TAB 2: QUIZZES LIST (Electronic Exams) ────────── -->
                <div v-else-if="activeTab === 'quizzes'" class="space-y-4">
                    <!-- Cascading Filter Bar (المادة / المرحلة / الصف / المسار / بحث) per Image 5 -->
                    <div class="rounded-2xl border border-surface-700/80 bg-surface-900/50 p-3.5 flex flex-wrap items-end gap-3">
                        <div class="flex-1 min-w-[130px]">
                            <label class="input-label">المادة</label>
                            <select v-model="quizFilter.subject_id" class="input text-sm font-bold">
                                <option value="">كل المواد</option>
                                <option v-for="s in quizOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="flex-1 min-w-[120px]">
                            <label class="input-label">المرحلة</label>
                            <select v-model="quizFilter.stage" class="input text-sm font-bold">
                                <option value="">كل المراحل</option>
                                <option v-for="st in quizOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                            </select>
                        </div>
                        <div class="flex-1 min-w-[140px]">
                            <label class="input-label">الصف</label>
                            <select v-model="quizFilter.grade" class="input text-sm font-bold">
                                <option value="">كل الصفوف</option>
                                <option v-for="g in quizOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                            </select>
                        </div>
                        <div v-if="quizRequiresTrack" class="flex-1 min-w-[150px]">
                            <label class="input-label">المسار</label>
                            <select v-model="quizFilter.track" class="input text-sm font-bold">
                                <option value="">كل المسارات</option>
                                <option v-for="t in quizOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                            </select>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <button type="button" class="btn-primary h-[42px] px-5 font-black" @click="applyQuizFilter">بحث</button>
                            <button v-if="quizFilter.subject_id || quizFilter.stage || quizFilter.grade || quizFilter.track" type="button" class="btn-ghost h-[42px] px-3 text-xs" @click="resetQuizFilter">إلغاء</button>
                        </div>
                    </div>

                    <div v-if="filteredQuizzes.length" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <article
                            v-for="quiz in filteredQuizzes"
                            :key="quiz.id"
                            class="card p-4 border border-surface-200 dark:border-surface-700 space-y-3 hover:border-primary-500/40 transition-all flex flex-col justify-between"
                        >
                            <div class="space-y-2.5">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="badge-primary text-xs font-black">
                                        اختبار إلكتروني
                                    </span>
                                    <span
                                        class="text-xs px-2.5 py-0.5 rounded-full font-bold"
                                        :class="quiz.is_active ? 'badge-green' : 'badge-gray'"
                                    >
                                        {{ quiz.status_label }}
                                    </span>
                                </div>

                                <!-- Structured fields per Image 5 -->
                                <dl class="space-y-1.5 text-sm">
                                    <div class="flex items-start gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">العنوان:</dt>
                                        <dd class="font-black text-white leading-snug">{{ quiz.title }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">المادة:</dt>
                                        <dd class="font-bold text-white">{{ quiz.subject?.name || '—' }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">الصف:</dt>
                                        <dd class="font-bold text-white">{{ quiz.grade?.name || '—' }}</dd>
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        <dt class="text-surface-400 font-bold shrink-0">المجموعة:</dt>
                                        <dd class="font-bold text-accent-300">{{ quiz.group?.name || 'جميع المجموعات للمادة' }}</dd>
                                    </div>
                                </dl>

                                <div class="grid grid-cols-3 gap-2 text-center bg-surface-900/60 p-2.5 rounded-xl border border-surface-800">
                                    <div>
                                        <span class="text-xs text-surface-400 block">الأسئلة</span>
                                        <strong class="text-sm font-black text-white">{{ quiz.questions_count }}</strong>
                                    </div>
                                    <div>
                                        <span class="text-xs text-surface-400 block">المدة</span>
                                        <strong class="text-sm font-black text-white">{{ quiz.time_limit_minutes ? quiz.time_limit_minutes + ' دقيقة' : 'مفتوح' }}</strong>
                                    </div>
                                    <div>
                                        <span class="text-xs text-surface-400 block">المحاولات</span>
                                        <strong class="text-sm font-black text-white">{{ quiz.attempts_count }}</strong>
                                    </div>
                                </div>
                            </div>

                            <!-- Quiz Actions -->
                            <div class="pt-3 border-t border-surface-800 flex items-center justify-between gap-2 flex-wrap">
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        @click="toggleQuizStatus(quiz)"
                                        class="btn-xs font-black rounded-lg px-3 py-1.5"
                                        :class="quiz.is_active ? 'btn-outline text-amber-400 border-amber-500/40' : 'btn-primary'"
                                    >
                                        {{ quiz.is_active ? 'تعليق' : 'نشر' }}
                                    </button>

                                    <Link
                                        :href="quiz.edit_url"
                                        class="btn-primary btn-xs flex items-center gap-1 font-black px-3 py-1.5"
                                    >
                                        <span>بناء الأسئلة</span>
                                        <span>←</span>
                                    </Link>

                                    <button
                                        type="button"
                                        @click="deleteQuiz(quiz)"
                                        class="btn-ghost btn-xs text-red-400 hover:bg-red-500/10 font-bold"
                                    >
                                        حذف
                                    </button>
                                </div>
                            </div>
                        </article>
                    </div>

                    <div v-else class="card p-12 text-center text-surface-400">
                        <Icon name="courses" class="w-12 h-12 mx-auto mb-3 text-surface-400 opacity-40" />
                        <h3 class="text-base font-bold text-surface-700 dark:text-surface-200">لا توجد اختبارات إلكترونية مطابقة</h3>
                        <p class="text-xs text-surface-400 mt-1 mb-4">أنشئ اختبارات واضبط الأسئلة من داخل تفاصيل المجموعة.</p>
                    </div>
                </div>

                <!-- ── TAB 3: SUBMISSIONS & GRADING ──────────────────── -->
                <div v-else-if="activeTab === 'submissions'" class="space-y-3">
                    <div v-if="submissions.length" class="space-y-3">
                        <article
                            v-for="sub in submissions"
                            :key="sub.id"
                            class="card p-4 border border-surface-200 dark:border-surface-800 flex flex-col sm:flex-row sm:items-center justify-between gap-4"
                        >
                            <div class="space-y-1 min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <h4 class="font-bold text-sm text-surface-900 dark:text-white">
                                        {{ sub.student_name }}
                                    </h4>
                                    <span class="text-xs text-surface-400 font-normal">({{ sub.student_email }})</span>
                                    <span
                                        class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                        :class="sub.is_graded ? 'badge-green' : 'badge-amber'"
                                    >
                                        {{ sub.is_graded ? 'تم رصد الدرجة' : 'بانتظار التصحيح' }}
                                    </span>
                                    <span v-if="sub.is_late" class="badge-red text-[10px] font-bold">
                                        ⚠️ تسليم متأخر
                                    </span>
                                </div>

                                <div class="text-xs text-surface-500">
                                    التقييم: <strong class="text-surface-700 dark:text-surface-200">{{ sub.worksheet_title }}</strong>
                                    · تاريخ التسليم: {{ formatDateTime(sub.submitted_at) }}
                                </div>

                                <div v-if="sub.is_graded" class="text-xs text-surface-400 flex items-center gap-2 pt-1">
                                    <span>الدرجة: <strong class="text-primary-500 font-black">{{ sub.score }} / {{ sub.max_score }}</strong></span>
                                    <span v-if="sub.teacher_feedback" class="italic text-surface-500">ملاحظاتك: "{{ sub.teacher_feedback }}"</span>
                                </div>
                            </div>

                            <div class="flex items-center gap-2 shrink-0">
                                <a
                                    v-if="sub.file_url"
                                    :href="sub.file_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="btn-outline btn-xs flex items-center gap-1 font-bold text-primary-500 border-primary-500/30"
                                >
                                    <Icon name="download" class="w-3.5 h-3.5" />
                                    <span>تحميل إجابة الطالب</span>
                                </a>

                                <button
                                    type="button"
                                    @click="openGradingModal(sub)"
                                    class="btn-primary btn-xs font-bold"
                                >
                                    {{ sub.is_graded ? 'تعديل الدرجة' : 'تصحيح ورصد الدرجة' }}
                                </button>
                            </div>
                        </article>
                    </div>

                    <div v-else class="card p-12 text-center text-surface-400">
                        <Icon name="assignment" class="w-12 h-12 mx-auto mb-3 opacity-40" />
                        <h3 class="text-base font-bold text-surface-700 dark:text-surface-200">لا توجد تسليمات حتى الآن</h3>
                        <p class="text-xs text-surface-400 mt-1">ستظهر إجابات وملفات حلول الطلاب هنا بمجرد تسليمهم للتقييمات المقالية والورقية.</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── Modal: Create / Edit Assessment ────────────────────────── -->
        <div
            v-if="isAssessmentModalOpen"
            class="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto"
            @click.self="isAssessmentModalOpen = false"
        >
            <div class="bg-surface-900 border border-surface-700 rounded-3xl max-w-lg w-full p-6 shadow-2xl space-y-4 my-auto">
                <div class="flex items-center justify-between border-b border-surface-800 pb-3">
                    <h3 class="font-black text-lg text-white">
                        {{ editingAssessmentId ? 'تعديل التقييم' : 'إنشاء تقييم دراسي جديد' }}
                    </h3>
                    <button type="button" @click="isAssessmentModalOpen = false" class="text-surface-400 hover:text-white">
                        ✕
                    </button>
                </div>

                <form @submit.prevent="submitAssessmentForm" class="space-y-4 text-xs">
                    <!-- Title -->
                    <div>
                        <label class="block font-bold text-surface-300 mb-1">عنوان التقييم *</label>
                        <input
                            v-model="assessmentForm.title"
                            type="text"
                            required
                            placeholder="مثال: تقييم الوحدة الأولى في الجبر، تقييم الدرس الثاني"
                            class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                        />
                    </div>

                    <!-- Type -->
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-surface-300 mb-1">نوع التقييم *</label>
                            <select
                                v-model="assessmentForm.type"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            >
                                <option value="paper_exam">تقييم مقالي / ورقي</option>
                                <option value="homework">تقييم دوري</option>
                                <option value="study">ملزمة / شيت للمراجعة</option>
                            </select>
                        </div>

                        <div>
                            <label class="block font-bold text-surface-300 mb-1">إسناد لمجموعة</label>
                            <select
                                v-model="assessmentForm.teaching_group_id"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            >
                                <option value="">كافة المجموعات</option>
                                <option v-for="g in groups" :key="g.id" :value="g.id">
                                    {{ g.name }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <!-- Unit and Lesson binding -->
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-surface-300 mb-1">الوحدة الدراسية *</label>
                            <select
                                v-model="assessmentForm.curriculum_unit_id"
                                required
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            >
                                <option v-for="u in units" :key="u.id" :value="u.id">
                                    {{ u.title }} ({{ u.assignment?.subject?.name }})
                                </option>
                            </select>
                            <p v-if="units.length === 0" class="mt-2 rounded-xl border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-[11px] leading-relaxed text-amber-200">
                                لا توجد وحدات في خطتك الأكاديمية بعد، والتقييم يجب أن يرتبط بوحدة.
                                <Link :href="route('teacher.curriculum.index')" class="font-black underline underline-offset-2 hover:text-amber-100">أنشئ وحدات الخطة الأكاديمية أولًا</Link>
                                ثم ارجع هنا لإنشاء التقييم.
                            </p>
                        </div>

                        <div>
                            <label class="block font-bold text-surface-300 mb-1">ربط بدرس (اختياري)</label>
                            <select
                                v-model="assessmentForm.lesson_id"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            >
                                <option value="">بدون ربط بدرس محدد</option>
                                <option v-for="l in availableLessons" :key="l.id" :value="l.id">
                                    {{ l.title }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <!-- File Upload -->
                    <div>
                        <label class="block font-bold text-surface-300 mb-1">ملف الأسئلة / ورقة التقييم (PDF أو Word)</label>
                        <input
                            type="file"
                            accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg"
                            @change="handleFileUpload"
                            class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-surface-300"
                        />
                        <p class="text-[10px] text-surface-500 mt-1">بحد أقصى 10 ميجابايت.</p>
                        <p v-if="assessmentForm.errors.file" class="text-[11px] text-red-400 font-bold mt-1">
                            {{ assessmentForm.errors.file }}
                        </p>
                    </div>

                    <!-- Timing and Deadlines -->
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-surface-300 mb-1">موعد البدء (يفتح للطالب في)</label>
                            <input
                                v-model="assessmentForm.available_from"
                                type="datetime-local"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            />
                            <span class="text-[10px] text-surface-500">لن يتمكن الطالب من فتح التقييم قبل هذا الموعد.</span>
                        </div>

                        <div>
                            <label class="block font-bold text-surface-300 mb-1">الموعد النهائي للتسليم</label>
                            <input
                                v-model="assessmentForm.due_date"
                                type="date"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            />
                        </div>
                    </div>

                    <!-- Score and Attempts -->
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-surface-300 mb-1">الدرجة الكاملة</label>
                            <input
                                v-model="assessmentForm.max_score"
                                type="number"
                                min="1"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            />
                        </div>

                        <div>
                            <label class="block font-bold text-surface-300 mb-1">عدد المحاولات</label>
                            <input
                                v-model="assessmentForm.max_attempts"
                                type="number"
                                min="1"
                                max="10"
                                class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white"
                            />
                        </div>

                        <div class="flex items-center pt-5">
                            <label class="flex items-center gap-2 cursor-pointer font-bold text-surface-300">
                                <input
                                    v-model="assessmentForm.allow_late_submission"
                                    type="checkbox"
                                    class="rounded bg-surface-800 border-surface-700 text-primary-600"
                                />
                                <span>سماح بالتسليم المتأخر</span>
                            </label>
                        </div>
                    </div>

                    <!-- Active Toggle -->
                    <div class="flex items-center gap-2 pt-2 border-t border-surface-800">
                        <label class="flex items-center gap-2 cursor-pointer font-bold text-surface-300">
                            <input
                                v-model="assessmentForm.is_active"
                                type="checkbox"
                                class="rounded bg-surface-800 border-surface-700 text-primary-600"
                            />
                            <span>نشر التقييم فوراً ليظهر للطلاب المحددين</span>
                        </label>
                    </div>

                    <div
                        v-if="Object.keys(assessmentForm.errors).length"
                        class="rounded-xl border border-red-500/40 bg-red-500/10 px-3 py-2 text-[11px] leading-relaxed text-red-200"
                        role="alert"
                    >
                        <p v-for="(message, field) in assessmentForm.errors" :key="field">{{ message }}</p>
                    </div>

                    <div class="flex justify-end gap-2 pt-3">
                        <button
                            type="button"
                            @click="isAssessmentModalOpen = false"
                            class="btn-ghost btn-sm"
                        >
                            إلغاء
                        </button>
                        <button
                            type="submit"
                            :disabled="assessmentForm.processing || assessmentUploading"
                            class="btn-primary btn-sm font-bold"
                        >
                            {{ assessmentUploading ? 'جارٍ رفع الملف...' : (editingAssessmentId ? 'حفظ التعديلات' : 'إنشاء وإسناد التقييم') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ── Modal: Library Selector ───────────────────────────────── -->
        <div
            v-if="isLibraryModalOpen"
            class="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto"
            @click.self="isLibraryModalOpen = false"
        >
            <div class="bg-surface-900 border border-surface-700 rounded-3xl max-w-xl w-full p-6 shadow-2xl space-y-4 my-auto">
                <div class="flex items-center justify-between border-b border-surface-800 pb-3">
                    <h3 class="font-black text-lg text-white">اختر ملف التقييم من مكتبة الموارد</h3>
                    <button type="button" @click="isLibraryModalOpen = false" class="text-surface-400 hover:text-white">✕</button>
                </div>

                <div v-if="libraryResources.length" class="space-y-2 max-h-80 overflow-y-auto">
                    <div
                        v-for="res in libraryResources"
                        :key="res.id"
                        @click="selectLibraryResource(res)"
                        class="p-3 rounded-2xl bg-surface-800/60 hover:bg-primary-500/10 border border-surface-700 hover:border-primary-500/40 cursor-pointer flex items-center justify-between transition-all"
                    >
                        <div class="flex items-center gap-3">
                            <span class="text-xl">📄</span>
                            <div>
                                <h4 class="font-bold text-sm text-white">{{ res.title }}</h4>
                                <span class="text-[10px] text-surface-400">{{ res.type || 'ملف مورد تعليمي' }}</span>
                            </div>
                        </div>
                        <span class="btn-primary btn-xs font-bold">اختيار وإنشاء التقييم ←</span>
                    </div>
                </div>

                <div v-else class="p-8 text-center text-surface-400 text-xs">
                    لم تقم برفع موارد تعليمية في مكتبتك بعد. يمكنك رفع ملف مباشرة عند إنشاء التقييم.
                </div>
            </div>
        </div>

        <!-- ── Modal: Grading & Feedback ─────────────────────────────── -->
        <div
            v-if="gradingModal.isOpen"
            class="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto"
            @click.self="closeGradingModal"
        >
            <div class="bg-surface-900 border border-surface-700 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4 my-auto">
                <div class="flex items-center justify-between border-b border-surface-800 pb-3">
                    <div>
                        <h3 class="font-black text-base text-white">رصد وتصحيح التقييم</h3>
                        <p class="text-xs text-surface-400 mt-0.5">
                            الطالب: {{ gradingModal.submission?.student_name }}
                        </p>
                    </div>
                    <button type="button" @click="closeGradingModal" class="text-surface-400 hover:text-white">✕</button>
                </div>

                <form @submit.prevent="submitGrading" class="space-y-4 text-xs">
                    <!-- Student answer preview link -->
                    <div v-if="gradingModal.submission?.file_url" class="p-3 rounded-xl bg-surface-800/80 border border-surface-700 flex items-center justify-between">
                        <span class="text-surface-300">ملف إجابة الطالب المرفوع:</span>
                        <a
                            :href="gradingModal.submission.file_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="btn-primary btn-xs font-bold flex items-center gap-1"
                        >
                            <Icon name="download" class="w-3.5 h-3.5" />
                            <span>معاينة وتحميل</span>
                        </a>
                    </div>

                    <!-- Score Input -->
                    <div>
                        <label class="block font-bold text-surface-300 mb-1">
                            الدرجة المستحقة (من {{ gradingModal.submission?.max_score }}) *
                        </label>
                        <input
                            v-model="gradeForm.score"
                            type="number"
                            min="0"
                            :max="gradingModal.submission?.max_score || 1000"
                            required
                            placeholder="أدخل الدرجة"
                            class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white font-bold text-base"
                        />
                    </div>

                    <!-- Teacher Feedback -->
                    <div>
                        <label class="block font-bold text-surface-300 mb-1">ملاحظات وتقييم المعلم للطالب</label>
                        <textarea
                            v-model="gradeForm.teacher_feedback"
                            rows="3"
                            placeholder="اكتب ملاحظاتك التوجيهية وتصويب الإجابات المقالية هنا..."
                            class="w-full rounded-xl bg-surface-800 border border-surface-700 px-3 py-2 text-white leading-relaxed"
                        ></textarea>

                        <!-- Feedback Presets -->
                        <div class="flex flex-wrap gap-1.5 mt-2">
                            <button
                                type="button"
                                @click="setPresetFeedback('إجابة نموذجية وممتازة، بارك الله فيك!')"
                                class="px-2 py-0.5 rounded-lg bg-surface-800 text-[10px] text-surface-400 hover:text-white"
                            >
                                إجابة نموذجية
                            </button>
                            <button
                                type="button"
                                @click="setPresetFeedback('عمل رائع مع بعض الملاحظات البسيطة.')"
                                class="px-2 py-0.5 rounded-lg bg-surface-800 text-[10px] text-surface-400 hover:text-white"
                            >
                                عمل رائع
                            </button>
                            <button
                                type="button"
                                @click="setPresetFeedback('يرجى مراجعة شرح الدرس وإعادة قراءة الخطوات بتأنٍ.')"
                                class="px-2 py-0.5 rounded-lg bg-surface-800 text-[10px] text-surface-400 hover:text-white"
                            >
                                بحاجة لمراجعة
                            </button>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-surface-800">
                        <button type="button" @click="closeGradingModal" class="btn-ghost btn-sm">إلغاء</button>
                        <button type="submit" :disabled="gradeForm.processing" class="btn-primary btn-sm font-bold">
                            حفظ ورصد التقييم
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </DashboardLayout>
</template>

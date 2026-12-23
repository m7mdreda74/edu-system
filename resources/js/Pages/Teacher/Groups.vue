<script setup>
import { ref, computed, watch, onMounted, nextTick } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import Icon from '@/Components/Icon.vue';
import StatCard from '@/Components/StatCard.vue';
import ScheduleModal from '@/Components/Teacher/ScheduleModal.vue';
import { formatTime12 } from '@/lib/money';
import { filterTeacherGroups } from '@/lib/teacherGroupFilters';

const props = defineProps({
    groups: { type: Array, default: () => [] },
    privateSlots: { type: Array, default: () => [] },
    assignments: { type: Array, default: () => [] },
    terms: { type: Array, default: () => [] },
    assignedGrades: { type: Array, default: () => [] },
    assignedSubjects: { type: Array, default: () => [] },
    stats: { type: Object, default: () => ({}) },
});

const searchQuery = ref('');
const selectedStage = ref('');
const selectedType = ref('');
const selectedGrade = ref('');
const selectedTrack = ref('');
const selectedSubject = ref('');

const appliedFilters = ref({
    search: '',
    stage: '',
    type: '',
    grade: '',
    track: '',
    subject: '',
});

const selectedGroupForStudents = ref(null);
const studentSearchQuery = ref('');
const rosterStudents = ref([]);
const rosterMeta = ref({ current_page: 1, last_page: 1, total: 0 });
const rosterLoading = ref(false);
const rosterError = ref('');
let rosterRequestId = 0;

// Schedule editing modal (accessible directly from "تفاصيل المجموعة")
const showScheduleModal = ref(false);
const activeGroupForSchedule = ref(null);

function openScheduleEditor(group) {
    if (!group || group.source === 'private_slot') return;
    activeGroupForSchedule.value = group;
    showScheduleModal.value = true;
}

const days = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
const stageOrder = ['primary', 'preparatory', 'secondary'];
const stageLabels = { primary: 'ابتدائي', preparatory: 'إعدادي', secondary: 'ثانوي' };
const trackLabels = { science: 'المسار العلمي', arts: 'مسار الآداب والإنسانيات', technology: 'المسار التكنولوجي' };
const allGroups = computed(() => [...props.groups, ...props.privateSlots]);

// Display Days and Hours ONLY — NO DATES
function formatSchedule(schedule) {
    const dayName = days[Number(schedule.day_of_week)] ?? '';
    const start12 = formatTime12(schedule.start_time);
    const end12 = schedule.end_time ? formatTime12(schedule.end_time) : '';
    return end12 ? `${dayName} · ${start12} إلى ${end12}` : `${dayName} · ${start12}`;
}

function cleanGradeLabel(grade) {
    if (!grade) return '';
    return String(grade.name || '').replace(/\s*—\s*المسار\s*العلمي/gu, '').replace(/\s*-\s*العلمي/gu, '').trim() || grade.name;
}

function uniqueOptions(values, key = 'id') {
    return [...new Map(values.filter(Boolean).map(value => [value[key], value])).values()];
}

const grades = computed(() => uniqueOptions([
    ...props.assignedGrades,
    ...allGroups.value.map(group => group.grade),
]));

const availableGrades = computed(() => {
    if (!selectedStage.value) return grades.value;
    return grades.value.filter(grade => grade.stage === selectedStage.value);
});

watch(selectedStage, () => {
    if (selectedGrade.value && !availableGrades.value.some(g => String(g.id) === String(selectedGrade.value))) {
        selectedGrade.value = '';
    }
});

const stages = computed(() => {
    const present = new Set(grades.value.map(grade => grade.stage).filter(Boolean));
    const ordered = stageOrder.filter(stage => present.has(stage));
    return ordered.length ? ordered : stageOrder;
});

function applyFilters() {
    appliedFilters.value = {
        search: searchQuery.value,
        stage: selectedStage.value,
        type: selectedType.value,
        grade: selectedGrade.value,
        track: selectedTrack.value,
        subject: selectedSubject.value,
    };
}

function resetFilters() {
    searchQuery.value = '';
    selectedStage.value = '';
    selectedType.value = '';
    selectedGrade.value = '';
    selectedTrack.value = '';
    selectedSubject.value = '';
    applyFilters();
}

const hasActiveFilter = computed(() => Boolean(
    searchQuery.value || selectedStage.value || selectedType.value || selectedGrade.value ||
    appliedFilters.value.search || appliedFilters.value.stage || appliedFilters.value.type || appliedFilters.value.grade
));

const filteredGroups = computed(() => filterTeacherGroups(allGroups.value, appliedFilters.value));

// ─── Teacher Create Group / Private Bar & Name Modal ─────────────────────────
function extractBaseGrade(grade) {
    if (!grade) return { key: '', name: '' };
    const key = String(grade.key || '');
    const name = String(grade.name || '');
    const m = key.match(/^grade_(11|12)(?:_.+)?$/);
    if (m) {
        return {
            key: `grade_${m[1]}`,
            name: m[1] === '11' ? 'الصف الحادي عشر' : 'الصف الثاني عشر',
        };
    }
    if (grade.track) {
        return {
            key: key.replace(/_(science|arts|technology|literary)$/, ''),
            name: name.split('—')[0].trim() || name,
        };
    }
    return { key, name };
}

const normalizedAssignments = computed(() =>
    props.assignments.map((a) => {
        const g = a.grade || {};
        const base = extractBaseGrade(g);
        return {
            ...a,
            subject_id: a.subject?.id,
            subject_name: a.subject?.name ?? 'مادة',
            stage_key: g.stage ?? '',
            stage_name: stageLabels[g.stage] ?? g.stage ?? '',
            base_grade_key: base.key,
            base_grade_name: base.name,
            track_key: g.track ?? '',
            track_name: g.track ? (trackLabels[g.track] ?? g.track) : '',
        };
    })
);

const createBar = ref({
    subject_id: '',
    stage: '',
    grade: '',
    track: '',
    type: 'group', // 'group' | 'private'
});

const createSubjects = computed(() => {
    const map = new Map();
    for (const a of normalizedAssignments.value) {
        if (a.subject_id && !map.has(a.subject_id)) {
            map.set(a.subject_id, { id: a.subject_id, name: a.subject_name });
        }
    }
    return Array.from(map.values());
});

const createStages = computed(() => {
    if (!createBar.value.subject_id) return [];
    const map = new Map();
    for (const a of normalizedAssignments.value.filter(x => Number(x.subject_id) === Number(createBar.value.subject_id))) {
        if (a.stage_key && !map.has(a.stage_key)) {
            map.set(a.stage_key, { key: a.stage_key, name: a.stage_name });
        }
    }
    return Array.from(map.values());
});

const createGrades = computed(() => {
    if (!createBar.value.subject_id || !createBar.value.stage) return [];
    const map = new Map();
    for (const a of normalizedAssignments.value.filter(
        x => Number(x.subject_id) === Number(createBar.value.subject_id) && x.stage_key === createBar.value.stage
    )) {
        if (a.base_grade_key && !map.has(a.base_grade_key)) {
            map.set(a.base_grade_key, { key: a.base_grade_key, name: a.base_grade_name });
        }
    }
    return Array.from(map.values());
});

const createTracks = computed(() => {
    if (!createBar.value.subject_id || createBar.value.stage !== 'secondary' || !createBar.value.grade) return [];
    const map = new Map();
    for (const a of normalizedAssignments.value.filter(
        x => Number(x.subject_id) === Number(createBar.value.subject_id) &&
            x.stage_key === 'secondary' &&
            x.base_grade_key === createBar.value.grade &&
            Boolean(x.track_key)
    )) {
        if (a.track_key && !map.has(a.track_key)) {
            map.set(a.track_key, { key: a.track_key, name: a.track_name });
        }
    }
    return Array.from(map.values());
});

const createRequiresTrack = computed(() =>
    createBar.value.stage === 'secondary' &&
    (createBar.value.grade === 'grade_11' || createBar.value.grade === 'grade_12' || createTracks.value.length > 0)
);

watch(() => createBar.value.subject_id, () => {
    createBar.value.stage = '';
    createBar.value.grade = '';
    createBar.value.track = '';
});
watch(() => createBar.value.stage, () => {
    createBar.value.grade = '';
    createBar.value.track = '';
});
watch(() => createBar.value.grade, () => {
    createBar.value.track = '';
});

const matchedCreateAssignment = computed(() => {
    const f = createBar.value;
    if (!f.subject_id || !f.stage || !f.grade) return null;
    if (createRequiresTrack.value && !f.track) return null;
    return normalizedAssignments.value.find(
        (a) =>
            Number(a.subject_id) === Number(f.subject_id) &&
            a.stage_key === f.stage &&
            a.base_grade_key === f.grade &&
            (!createRequiresTrack.value || a.track_key === f.track)
    ) ?? null;
});

const createGroupModalOpen = ref(false);
const createGroupForm = useForm({
    teaching_assignment_id: '',
    academic_term_id: '',
    name: '',
    type: 'group',
});

function openCreateGroupModal() {
    if (!matchedCreateAssignment.value) return;
    createGroupForm.reset();
    createGroupForm.clearErrors();
    createGroupForm.teaching_assignment_id = matchedCreateAssignment.value.id;
    createGroupForm.type = createBar.value.type || 'group';
    createGroupForm.academic_term_id = props.terms[0]?.id ?? '';
    createGroupModalOpen.value = true;
}

// Preselect when the teacher has a single assignment so creation is one click.
onMounted(async () => {
    if (normalizedAssignments.value.length === 1) {
        const only = normalizedAssignments.value[0];
        createBar.value.subject_id = only.subject_id;
        await nextTick();
        createBar.value.stage = only.stage_key;
        await nextTick();
        createBar.value.grade = only.base_grade_key;
        await nextTick();
        createBar.value.track = only.track_key;
    }
});

function handleCreateGroupClick() {
    if (matchedCreateAssignment.value) {
        openCreateGroupModal();
        return;
    }
    document.getElementById('create-group-bar')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function submitCreateGroup() {
    createGroupForm.post(route('teacher.groups.store'), {
        preserveScroll: true,
        onSuccess: () => {
            createGroupModalOpen.value = false;
            createGroupForm.reset();
        },
    });
}

// Keep modal group object synced after Inertia reloads (e.g. after editing schedules)
watch(() => props.groups, (latestGroups) => {
    if (selectedGroupForStudents.value && selectedGroupForStudents.value.source === 'group') {
        const refreshed = latestGroups.find(g => g.id === selectedGroupForStudents.value.id);
        if (refreshed) {
            selectedGroupForStudents.value = refreshed;
        }
    }
});

async function openStudentsModal(group) {
    selectedGroupForStudents.value = group;
    studentSearchQuery.value = '';
    rosterStudents.value = [];
    rosterMeta.value = { current_page: 1, last_page: 1, total: 0 };
    await fetchRoster();
}

function closeStudentsModal() {
    rosterRequestId++;
    selectedGroupForStudents.value = null;
    studentSearchQuery.value = '';
    rosterStudents.value = [];
    rosterError.value = '';
    rosterLoading.value = false;
}

async function fetchRoster(page = 1) {
    if (!selectedGroupForStudents.value) return;
    const requestId = ++rosterRequestId;

    if (selectedGroupForStudents.value.source === 'private_slot') {
        const q = studentSearchQuery.value.trim().toLowerCase();
        rosterStudents.value = (selectedGroupForStudents.value.students ?? []).filter(student =>
            !q || student.name?.toLowerCase().includes(q) || student.email?.toLowerCase().includes(q)
        );
        rosterMeta.value = { current_page: 1, last_page: 1, total: rosterStudents.value.length };
        rosterError.value = '';
        rosterLoading.value = false;
        return;
    }

    rosterLoading.value = true;
    rosterError.value = '';

    try {
        const { data } = await axios.get(route('teacher.groups.roster', {
            groupId: selectedGroupForStudents.value.id,
            page,
            search: studentSearchQuery.value || undefined,
        }));
        if (requestId !== rosterRequestId) return;
        rosterStudents.value = data.data ?? [];
        rosterMeta.value = data.meta ?? rosterMeta.value;
    } catch (error) {
        if (requestId !== rosterRequestId) return;
        rosterError.value = error.response?.data?.message || 'تعذر تحميل قائمة الطلاب.';
    } finally {
        if (requestId === rosterRequestId) rosterLoading.value = false;
    }
}
</script>

<template>
    <DashboardLayout>
        <Head title="مجموعاتي التعليمية" />

        <div class="container-app px-4 py-8 space-y-6">
            <header class="flex flex-wrap items-center justify-between gap-4">
                <div class="space-y-2">
                    <div>
                        <Link :href="route('teacher.dashboard')" class="btn-back-orange">
                            <span>→</span>
                            <span>العودة إلى لوحة المعلم</span>
                        </Link>
                    </div>
                    <h1 class="text-3xl font-black text-surface-900 dark:text-white flex items-center gap-3">
                        <Icon name="courses" class="w-8 h-8 text-primary-500" />
                        <span>مجموعاتي التعليمية</span>
                    </h1>
                    <p class="text-surface-500 dark:text-surface-400">
                        إدارة مجموعاتك وحصص البرايفت، ومتابعة الطلاب المسجلين ومواعيد الحصص الأسبوعية.
                    </p>
                </div>
                <button
                    type="button"
                    class="btn-primary px-6 py-3 font-black flex items-center gap-2 w-full sm:w-auto justify-center"
                    @click="handleCreateGroupClick"
                >
                    <span aria-hidden="true">+</span>
                    <span>إنشاء مجموعة جديدة</span>
                </button>
            </header>

            <!-- ── Create Group / Private Bar ── -->
            <section id="create-group-bar" class="card p-4 space-y-3">
                <h2 class="text-base font-black text-surface-900 dark:text-white">إنشاء مجموعة أو برايفت جديد</h2>
                <div class="flex flex-wrap items-center gap-3">
                    <select v-model="createBar.subject_id" aria-label="المادة" class="input text-sm w-auto min-w-[160px]">
                        <option value="">اختر المادة</option>
                        <option v-for="subject in createSubjects" :key="subject.id" :value="subject.id">{{ subject.name }}</option>
                    </select>
                    <select v-model="createBar.stage" aria-label="المرحلة" class="input text-sm w-auto min-w-[150px]" :disabled="!createBar.subject_id">
                        <option value="">اختر المرحلة</option>
                        <option v-for="stage in createStages" :key="stage.key" :value="stage.key">{{ stage.name }}</option>
                    </select>
                    <select v-model="createBar.grade" aria-label="الصف" class="input text-sm w-auto min-w-[170px]" :disabled="!createBar.stage">
                        <option value="">اختر الصف</option>
                        <option v-for="grade in createGrades" :key="grade.key" :value="grade.key">{{ grade.name }}</option>
                    </select>
                    <select
                        v-if="createRequiresTrack || createTracks.length"
                        v-model="createBar.track"
                        aria-label="المسار"
                        class="input text-sm w-auto min-w-[170px]"
                        :disabled="!createBar.grade"
                    >
                        <option value="">اختر المسار</option>
                        <option v-for="track in createTracks" :key="track.key" :value="track.key">{{ track.name }}</option>
                    </select>
                    <select v-model="createBar.type" aria-label="النوع" class="input text-sm w-auto min-w-[130px]">
                        <option value="group">مجموعة</option>
                        <option value="private">برايفت</option>
                    </select>
                    <button
                        type="button"
                        class="btn-primary btn-sm px-5 font-black disabled:opacity-50"
                        :disabled="!matchedCreateAssignment"
                        @click="openCreateGroupModal"
                    >
                        إنشاء مجموعة جديدة
                    </button>
                </div>
                <p v-if="!assignments.length" class="text-xs font-bold text-amber-600 dark:text-amber-400">
                    لا توجد مواد وصفوف مسندة إليك بعد؛ تواصل مع الإدارة لإسناد مادة وصف قبل إنشاء مجموعة.
                </p>
                <p v-else-if="!matchedCreateAssignment" class="text-xs text-surface-500 font-bold">
                    اختر المادة والمرحلة والصف{{ createRequiresTrack ? ' والمسار' : '' }} لتفعيل زر الإنشاء.
                </p>
            </section>

            <!-- ── 1. Stats Grid: Groups + Private ── -->
            <section class="space-y-3">
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <StatCard label="إجمالي المجموعات" :value="stats.regular_groups_total ?? stats.total_groups ?? 0" icon="courses" tone="primary" />
                    <StatCard label="المجموعات النشطة" :value="stats.regular_groups_active ?? stats.active_groups ?? 0" icon="success" tone="green" />
                    <StatCard label="الطلاب المسجلون في المجموعات" :value="stats.regular_groups_students ?? stats.total_students ?? 0" icon="student" tone="accent" />
                    <StatCard label="السعة الإجمالية للمجموعات" :value="stats.regular_groups_capacity ?? stats.total_capacity ?? 0" icon="users" tone="primary" />
                </div>

                <!-- Private Stats Row -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <StatCard label="إجمالي البرايفت" :value="stats.private_total ?? 0" icon="courses" tone="accent" />
                    <StatCard label="البرايفت النشط" :value="stats.private_active ?? 0" icon="success" tone="green" />
                    <StatCard label="الطلاب المسجلون في البرايفت" :value="stats.private_students ?? 0" icon="student" tone="primary" />
                    <StatCard label="السعة الإجمالية للبرايفت" :value="stats.private_capacity ?? 0" icon="users" tone="accent" />
                </div>
            </section>

            <!-- ── 3. Search & Filter Bar (Clean Grade Labels without duplicate "العلمي") ── -->
            <div class="card p-4 space-y-3">
                <div class="flex flex-wrap items-center gap-3">
                    <select v-model="selectedStage" aria-label="المرحلة الدراسية" class="input text-sm w-auto min-w-[170px]">
                        <option value="">جميع المراحل</option>
                        <option v-for="stage in stages" :key="stage" :value="stage">{{ stageLabels[stage] || stage }}</option>
                    </select>

                    <select v-model="selectedType" aria-label="نوع المجموعة" class="input text-sm w-auto min-w-[170px]">
                        <option value="">جميع المجموعات</option>
                        <option value="group">مجموعة</option>
                        <option value="private">برايفت</option>
                    </select>

                    <select v-model="selectedGrade" aria-label="الصف الدراسي" class="input text-sm w-auto min-w-[190px]">
                        <option value="">جميع الصفوف</option>
                        <option v-for="grade in availableGrades" :key="grade.id" :value="String(grade.id)">
                            {{ cleanGradeLabel(grade) }}
                        </option>
                    </select>

                    <button type="button" class="btn-primary btn-sm px-5" @click="applyFilters">
                        تطبيق الفلتر
                    </button>

                    <button v-if="hasActiveFilter" type="button" class="btn-ghost btn-sm" @click="resetFilters">
                        إلغاء الفلتر
                    </button>

                    <span class="ms-auto text-xs text-surface-500 font-bold">
                        عرض {{ filteredGroups.length }} من {{ allGroups.length }} نتيجة
                    </span>
                </div>
            </div>

            <!-- ── 4. Groups Grid ── -->
            <section v-if="filteredGroups.length" class="grid md:grid-cols-2 gap-6">
                <article
                    v-for="group in filteredGroups"
                    :key="`${group.source}-${group.id}`"
                    class="card p-6 flex flex-col justify-between space-y-5 hover:border-primary-500/40 transition-colors"
                >
                    <div class="space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h2 class="text-xl font-black text-surface-900 dark:text-white">{{ group.name }}</h2>
                                <div class="flex flex-wrap items-center gap-2 mt-1 text-xs text-surface-500">
                                    <span class="font-bold" :class="group.is_private ? 'text-orange-500' : 'text-primary-500'">
                                        {{ group.is_private ? 'برايفت' : 'مجموعة' }}
                                    </span>
                                    <span>·</span>
                                    <span class="font-bold text-primary-600 dark:text-primary-400">{{ group.subject?.name }}</span>
                                    <span>·</span>
                                    <span>{{ group.grade?.name }}</span>
                                    <span v-if="group.term">· {{ group.term }}</span>
                                </div>
                            </div>
                            <span :class="group.is_active ? 'badge-green' : 'badge-gray'" class="text-xs">
                                {{ group.source === 'private_slot' ? 'محجوزة' : (group.is_active ? 'نشطة' : 'متوقفة') }}
                            </span>
                        </div>

                        <!-- Group Schedule Summary (Days & Hours ONLY — No Dates) -->
                        <div class="text-xs text-surface-600 dark:text-surface-300 flex items-center gap-1.5 flex-wrap">
                            <Icon name="clock" class="w-3.5 h-3.5 text-accent-500 shrink-0" />
                            <span v-if="group.schedules?.length" class="font-semibold">
                                {{ group.schedules.map(formatSchedule).join(' ، ') }}
                            </span>
                            <span v-else class="text-amber-600 dark:text-amber-400 font-semibold">
                                لم يتم تحديد مواعيد بعد
                            </span>
                        </div>
                    </div>

                    <!-- Actions (ONLY عرض تفاصيل المجموعة per client spec!) -->
                    <div class="pt-3 border-t border-surface-100 dark:border-surface-700/60 flex flex-wrap items-center justify-between gap-2">
                        <Link
                            v-if="group.source === 'group'"
                            :href="route('teacher.groups.workspace', { groupId: group.id })"
                            class="btn-primary btn-sm flex items-center gap-1.5 font-black"
                        >
                            <Icon name="courses" class="w-4 h-4" />
                            <span>عرض تفاصيل المجموعة</span>
                        </Link>

                        <button
                            v-else
                            type="button"
                            class="btn-primary btn-sm flex items-center gap-1.5 font-black"
                            @click="openStudentsModal(group)"
                        >
                            <Icon name="users" class="w-4 h-4" />
                            <span>عرض تفاصيل الحجز</span>
                        </button>
                    </div>
                </article>
            </section>

            <div v-else class="card p-12 text-center text-surface-400">
                <Icon name="courses" class="w-12 h-12 mx-auto mb-3 opacity-50" />
                <p class="text-base font-bold text-surface-700 dark:text-surface-300">لا توجد نتائج تطابق البحث والفلاتر.</p>
            </div>
        </div>

        <!-- ── Create Group Name Modal (opens immediately on clicking إنشاء) ── -->
        <div
            v-if="createGroupModalOpen"
            class="modal-overlay z-[75] bg-black/60 backdrop-blur-sm flex items-center justify-center p-4"
            role="dialog"
            aria-modal="true"
            aria-label="إنشاء مجموعة جديدة"
            @click.self="createGroupModalOpen = false"
        >
            <form
                class="card w-full max-w-md p-6 space-y-5 shadow-2xl"
                @submit.prevent="submitCreateGroup"
            >
                <div class="flex items-start justify-between gap-3 border-b border-surface-200 dark:border-surface-700 pb-3">
                    <div>
                        <h3 class="text-lg font-black text-surface-900 dark:text-white">
                            {{ createGroupForm.type === 'private' ? 'إنشاء برايفت جديد' : 'إنشاء مجموعة جديدة' }}
                        </h3>
                        <p class="text-xs text-surface-500 mt-1">
                            {{ matchedCreateAssignment?.subject_name }} · {{ matchedCreateAssignment?.stage_name }} · {{ matchedCreateAssignment?.grade?.name }}
                        </p>
                    </div>
                    <button type="button" class="text-surface-400 hover:text-surface-600 text-lg font-bold" @click="createGroupModalOpen = false">✕</button>
                </div>

                <div class="space-y-4">
                    <div>
                        <label for="teacher-new-group-name" class="input-label">
                            {{ createGroupForm.type === 'private' ? 'اسم البرايفت' : 'اسم المجموعة' }} <span class="text-red-500">*</span>
                        </label>
                        <input
                            id="teacher-new-group-name"
                            v-model="createGroupForm.name"
                            type="text"
                            maxlength="100"
                            class="input font-bold text-sm"
                            :placeholder="createGroupForm.type === 'private' ? 'مثال: برايفت رياضيات مسائي' : 'مثال: المجموعة الأولى - سابع رياضيات'"
                            required
                            autofocus
                        />
                        <p v-if="createGroupForm.errors.name" class="error-msg mt-1">{{ createGroupForm.errors.name }}</p>
                    </div>

                    <div v-if="terms.length">
                        <label for="teacher-new-group-term" class="input-label">الفصل الدراسي</label>
                        <select id="teacher-new-group-term" v-model="createGroupForm.academic_term_id" class="input text-sm font-bold">
                            <option value="">الفصل الدراسي الحالي</option>
                            <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.name }} {{ t.year_label }}</option>
                        </select>
                    </div>

                    <div class="rounded-xl bg-accent-500/10 border border-accent-500/25 p-3 text-xs text-surface-700 dark:text-surface-300 leading-relaxed">
                        بعد الإنشاء يمكنك تحديد وتعديل مواعيد المجموعة من «تفاصيل المجموعة» أو تبويب «تحديد المواعيد». يتم التحكم في <strong>عدد الطلاب بالمجموعة والأسعار</strong> من خلال لوحة الأدمن فقط.
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 pt-2 border-t border-surface-100 dark:border-surface-800">
                    <button type="button" class="btn-ghost btn-sm" @click="createGroupModalOpen = false">إلغاء</button>
                    <button
                        type="submit"
                        class="px-5 py-2 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50"
                        :disabled="createGroupForm.processing || !createGroupForm.name.trim()"
                    >
                        {{ createGroupForm.processing ? 'جارٍ الإنشاء...' : 'تأكيد الإنشاء' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- ── Group Details & Students Modal (with Edit Schedules button + Days/Hours ONLY) ── -->
        <div
            v-if="selectedGroupForStudents"
            class="modal-overlay z-[70] bg-black/60 flex items-center justify-center p-4"
            role="dialog"
            aria-modal="true"
            :aria-label="`طلاب ${selectedGroupForStudents.name}`"
            @click.self="closeStudentsModal"
        >
            <div class="card w-full max-w-2xl max-h-[85vh] flex flex-col p-6 space-y-4 shadow-2xl">
                <div class="flex items-start justify-between gap-3 border-b border-surface-200 dark:border-surface-700 pb-4">
                    <div>
                        <h2 class="text-xl font-black text-surface-900 dark:text-white flex items-center gap-2">
                            <Icon name="users" class="w-6 h-6 text-primary-500" />
                            <span>تفاصيل المجموعة: {{ selectedGroupForStudents.name }}</span>
                        </h2>
                        <p class="text-xs text-surface-500 mt-1">
                            {{ selectedGroupForStudents.students_count ?? 0 }} طالب مسجل · السعة {{ selectedGroupForStudents.capacity }} مقعد
                        </p>
                    </div>
                    <button type="button" class="text-surface-400 hover:text-surface-600 text-lg font-bold" @click="closeStudentsModal">✕</button>
                </div>

                <!-- Schedule Box (Days & Hours ONLY + Edit Button for Teacher) -->
                <div class="rounded-xl bg-surface-50 dark:bg-surface-800/60 border border-surface-200 dark:border-surface-700 p-3.5 flex flex-wrap items-center justify-between gap-3">
                    <div class="text-sm text-surface-700 dark:text-surface-300">
                        <span class="font-bold">المواعيد (الأيام والساعة): </span>
                        <span v-if="selectedGroupForStudents.schedules?.length" class="font-semibold text-primary-600 dark:text-primary-400">
                            {{ selectedGroupForStudents.schedules.map(formatSchedule).join(' ، ') }}
                        </span>
                        <span v-else class="text-amber-600 dark:text-amber-400 font-semibold">لم يتم تحديد مواعيد بعد.</span>
                    </div>

                    <button
                        v-if="selectedGroupForStudents.source === 'group'"
                        type="button"
                        class="btn-primary btn-xs px-3.5 py-1.5 font-bold flex items-center gap-1.5 shrink-0"
                        @click="openScheduleEditor(selectedGroupForStudents)"
                    >
                        <Icon name="edit" class="w-3.5 h-3.5" />
                        <span>تعديل مواعيد المجموعة</span>
                    </button>
                </div>

                <div class="flex items-center gap-2">
                    <input aria-label="ابحث بالاسم أو البريد الإلكتروني"
                        v-model="studentSearchQuery"
                        type="text"
                        class="input text-xs flex-1"
                        placeholder="ابحث بالاسم أو البريد الإلكتروني..."
                        @keyup.enter="fetchRoster()"
                    />
                    <button type="button" class="btn-outline btn-sm shrink-0" :disabled="rosterLoading" @click="fetchRoster()">
                        {{ rosterLoading ? 'جارٍ البحث...' : 'بحث' }}
                    </button>
                </div>

                <div class="overflow-y-auto no-scrollbar flex-1 space-y-2.5 py-1">
                    <div v-if="rosterLoading" class="py-12 text-center text-sm text-surface-400">جارٍ تحميل قائمة الطلاب...</div>
                    <div v-else-if="rosterError" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900/50 dark:bg-red-950/20 dark:text-red-300">
                        {{ rosterError }}
                    </div>
                    <template v-else>
                        <div
                            v-for="(student, sIdx) in rosterStudents"
                            :key="student.id"
                            class="flex items-center justify-between gap-3 p-3.5 rounded-xl border border-surface-200 dark:border-surface-700 bg-surface-50 dark:bg-surface-900/60 hover:bg-surface-100 dark:hover:bg-surface-800 transition-colors"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <span class="text-xs font-mono text-surface-400 w-5">{{ sIdx + 1 }}.</span>
                                <div class="w-10 h-10 rounded-full bg-primary-500/10 text-primary-600 flex items-center justify-center font-bold text-sm overflow-hidden shrink-0">
                                    <img loading="lazy" decoding="async" v-if="student.avatar" :src="student.avatar" :alt="student.name" class="w-full h-full object-cover" />
                                    <span v-else>{{ student.name?.charAt(0) }}</span>
                                </div>
                                <div class="min-w-0">
                                    <p class="font-bold text-sm text-surface-900 dark:text-white truncate">{{ student.name }}</p>
                                    <p class="text-xs text-surface-500 dark:text-surface-400 font-mono truncate">{{ student.email }}</p>
                                </div>
                            </div>

                            <div class="flex items-center gap-2 shrink-0">
                                <span class="badge-green text-xs">مشترك</span>
                                <Link :href="route('chat.index')" class="btn-ghost btn-sm text-primary-600">
                                    رسالة
                                </Link>
                            </div>
                        </div>
                    </template>

                    <div v-if="!rosterLoading && !rosterError && !rosterStudents.length" class="py-12 text-center text-surface-400 text-sm">
                        لا يوجد طلاب مسجلون في هذه المجموعة بعد.
                    </div>
                </div>

                <div class="pt-3 border-t border-surface-200 dark:border-surface-700 flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <button type="button" class="btn-ghost btn-sm" :disabled="rosterLoading || rosterMeta.current_page <= 1" @click="fetchRoster(rosterMeta.current_page - 1)">السابق</button>
                        <span class="text-xs text-surface-500">{{ rosterMeta.current_page }} / {{ rosterMeta.last_page }}</span>
                        <button type="button" class="btn-ghost btn-sm" :disabled="rosterLoading || rosterMeta.current_page >= rosterMeta.last_page" @click="fetchRoster(rosterMeta.current_page + 1)">التالي</button>
                    </div>
                    <button type="button" class="btn-outline btn-sm" @click="closeStudentsModal">إغلاق</button>
                </div>
            </div>
        </div>

        <!-- Schedule Modal (edit group schedules directly from مجموعاتي) -->
        <ScheduleModal
            v-model="showScheduleModal"
            :group="activeGroupForSchedule"
            @saved="activeGroupForSchedule = null"
        />
    </DashboardLayout>
</template>

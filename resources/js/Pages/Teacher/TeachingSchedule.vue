<script setup>
import { ref, computed, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import Icon from '@/Components/Icon.vue';
import { formatTime12 } from '@/lib/money';
import { useTeacherGroupReturn } from '@/composables/useTeacherGroupReturn';

const props = defineProps({
    assignments: { type: Array, default: () => [] },
    terms: { type: Array, default: () => [] },
});

const { backHref, backLabel } = useTeacherGroupReturn({
    defaultHref: () => route('teacher.dashboard'),
    defaultLabel: 'العودة إلى لوحة المعلم',
});

// ─── Constants (Days & Hours — NO DATES) ────────────────────────────────────
const DAYS_ORDER = [
    { value: 6, label: 'السبت' },
    { value: 0, label: 'الأحد' },
    { value: 1, label: 'الإثنين' },
    { value: 2, label: 'الثلاثاء' },
    { value: 3, label: 'الأربعاء' },
    { value: 4, label: 'الخميس' },
    { value: 5, label: 'الجمعة' },
];

const DAY_NAMES = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

const STAGE_LABELS = {
    primary: 'ابتدائي',
    preparatory: 'إعدادي',
    secondary: 'ثانوي',
};

const TRACK_LABELS = {
    science: 'المسار العلمي',
    arts: 'مسار الآداب والإنسانيات',
    technology: 'المسار التكنولوجي',
};

// Hours 08:00 to 23:00 (each column is a 1-hour slot)
const HOURS = Array.from({ length: 16 }, (_, idx) => {
    const h = idx + 8;
    const start = `${String(h).padStart(2, '0')}:00`;
    const end = `${String(h + 1).padStart(2, '0')}:00`;
    const hour12 = h % 12 === 0 ? 12 : h % 12;
    const period = h < 12 ? 'ص' : 'م';
    return {
        hour: h,
        start,
        end,
        shortLabel: `${hour12} ${period}`,
    };
});

// ─── Active Mode: 'search' | 'create' | 'edit' ──────────────────────────────
const activeMode = ref('search');

// ─── Normalized Assignment Helpers ──────────────────────────────────────────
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
        const gl = a.grade_level || {};
        const base = extractBaseGrade(gl);
        return {
            ...a,
            subject_id: a.subject_id ?? a.subject?.id,
            subject_name: a.subject?.name ?? 'مادة',
            stage_key: gl.stage ?? '',
            stage_name: STAGE_LABELS[gl.stage] ?? gl.stage ?? '',
            base_grade_key: base.key,
            base_grade_name: base.name,
            track_key: gl.track ?? '',
            track_name: gl.track ? (TRACK_LABELS[gl.track] ?? gl.track) : '',
        };
    })
);

function buildFilterOptions(subjectId, stageKey, baseGradeKey) {
    const subjectsMap = new Map();
    for (const a of normalizedAssignments.value) {
        if (a.subject_id && !subjectsMap.has(a.subject_id)) {
            subjectsMap.set(a.subject_id, { id: a.subject_id, name: a.subject_name });
        }
    }

    const stagesMap = new Map();
    const bySubj = subjectId
        ? normalizedAssignments.value.filter((a) => Number(a.subject_id) === Number(subjectId))
        : normalizedAssignments.value;
    for (const a of bySubj) {
        if (a.stage_key && !stagesMap.has(a.stage_key)) {
            stagesMap.set(a.stage_key, { key: a.stage_key, name: a.stage_name });
        }
    }

    const gradesMap = new Map();
    const byStage = stageKey ? bySubj.filter((a) => a.stage_key === stageKey) : bySubj;
    for (const a of byStage) {
        if (a.base_grade_key && !gradesMap.has(a.base_grade_key)) {
            gradesMap.set(a.base_grade_key, { key: a.base_grade_key, name: a.base_grade_name });
        }
    }

    const tracksMap = new Map();
    const byGrade = baseGradeKey ? byStage.filter((a) => a.base_grade_key === baseGradeKey) : byStage;
    for (const a of byGrade) {
        if (a.track_key && !tracksMap.has(a.track_key)) {
            tracksMap.set(a.track_key, { key: a.track_key, name: a.track_name });
        }
    }

    return {
        subjects: Array.from(subjectsMap.values()),
        stages: Array.from(stagesMap.values()),
        grades: Array.from(gradesMap.values()),
        tracks: Array.from(tracksMap.values()),
    };
}

// ─── Unified Flat List of ALL Teacher Appointments ──────────────────────────
const allAppointments = computed(() => {
    const items = [];

    for (const assignment of normalizedAssignments.value) {
        for (const group of assignment.groups || []) {
            const isPrivate = Boolean(group.is_private || Number(group.capacity) === 1);
            items.push({
                uid: `group-${group.id}`,
                entityType: 'group',
                id: group.id,
                type: isPrivate ? 'private' : 'group',
                typeLabel: isPrivate ? 'برايفت' : 'مجموعة',
                name: group.name,
                assignmentId: assignment.id,
                subjectId: assignment.subject_id,
                subjectName: assignment.subject_name,
                stageKey: assignment.stage_key,
                stageName: assignment.stage_name,
                baseGradeKey: assignment.base_grade_key,
                baseGradeName: assignment.base_grade_name,
                gradeName: assignment.grade_level?.name ?? assignment.base_grade_name,
                trackKey: assignment.track_key,
                trackName: assignment.track_name,
                capacity: group.capacity,
                studentsCount: group.students_count ?? group.active_bookings_count ?? 0,
                students: group.students || [],
                schedules: (group.schedules || []).map((s) => ({
                    id: s.id,
                    day_of_week: Number(s.day_of_week),
                    start_time: String(s.start_time || '').slice(0, 5),
                    end_time: String(s.end_time || '').slice(0, 5),
                })),
                raw: group,
            });
        }

        for (const slot of assignment.private_slots || []) {
            if (slot.status === 'cancelled') continue;
            const isFree = Boolean(slot.is_free_intro);
            items.push({
                uid: `slot-${slot.id}`,
                entityType: 'slot',
                id: slot.id,
                type: isFree ? 'free' : 'private',
                typeLabel: isFree ? 'مجاني' : 'برايفت',
                name: isFree ? `حصة مجانية — ${assignment.subject_name}` : `حصة برايفت — ${assignment.subject_name}`,
                assignmentId: assignment.id,
                subjectId: assignment.subject_id,
                subjectName: assignment.subject_name,
                stageKey: assignment.stage_key,
                stageName: assignment.stage_name,
                baseGradeKey: assignment.base_grade_key,
                baseGradeName: assignment.base_grade_name,
                gradeName: assignment.grade_level?.name ?? assignment.base_grade_name,
                trackKey: assignment.track_key,
                trackName: assignment.track_name,
                status: slot.status,
                studentName: slot.booking?.student?.name ?? null,
                schedules: [
                    {
                        id: slot.id,
                        day_of_week: Number(slot.day_of_week ?? 0),
                        start_time: String(slot.start_time || '').slice(0, 5),
                        end_time: String(slot.end_time || '').slice(0, 5),
                    },
                ],
                raw: slot,
            });
        }
    }

    return items;
});

function formatSlotDayTime(slot) {
    if (!slot || !slot.start_time) return '—';
    const dayName = DAY_NAMES[Number(slot.day_of_week)] ?? '';
    const start12 = formatTime12(slot.start_time);
    const end12 = slot.end_time ? formatTime12(slot.end_time) : '';
    return end12 ? `${dayName} · ${start12} إلى ${end12}` : `${dayName} · ${start12}`;
}

// ─── Weekly Occupancy Map (Zero-Conflict Grid) ──────────────────────────────
function getOccupiedCell(dayOfWeek, hourStart, hourEnd, ignoreUid = null) {
    for (const appt of allAppointments.value) {
        if (ignoreUid && appt.uid === ignoreUid) continue;
        for (const s of appt.schedules) {
            if (Number(s.day_of_week) !== Number(dayOfWeek)) continue;
            if (!s.start_time || !s.end_time) continue;
            if (s.start_time < hourEnd && s.end_time > hourStart) {
                return appt;
            }
        }
    }
    return null;
}

// ═══════════════════════════════════════════════════════════════════════════
// CREATE NEW GROUP / PRIVATE POPUP MODAL (Moved from Groups.vue into Schedule)
// ═══════════════════════════════════════════════════════════════════════════
const newGroupBar = ref({
    subject_id: '',
    stage: '',
    grade: '',
    track: '',
    type: 'group', // 'group' | 'private'
});

const newGroupOptions = computed(() =>
    buildFilterOptions(newGroupBar.value.subject_id, newGroupBar.value.stage, newGroupBar.value.grade)
);

const newGroupRequiresTrack = computed(() =>
    newGroupBar.value.stage === 'secondary' &&
    (newGroupBar.value.grade === 'grade_11' || newGroupBar.value.grade === 'grade_12' || newGroupOptions.value.tracks.length > 0)
);

function onNewGroupSubjectChange() {
    newGroupBar.value.stage = '';
    newGroupBar.value.grade = '';
    newGroupBar.value.track = '';
}
function onNewGroupStageChange() {
    newGroupBar.value.grade = '';
    newGroupBar.value.track = '';
}
function onNewGroupGradeChange() {
    newGroupBar.value.track = '';
}

const matchedNewGroupAssignment = computed(() => {
    const f = newGroupBar.value;
    if (!f.subject_id || !f.stage || !f.grade) return null;
    if (newGroupRequiresTrack.value && !f.track) return null;
    return (
        normalizedAssignments.value.find(
            (a) =>
                Number(a.subject_id) === Number(f.subject_id) &&
                a.stage_key === f.stage &&
                a.base_grade_key === f.grade &&
                (!newGroupRequiresTrack.value || a.track_key === f.track)
        ) ?? null
    );
});

const createGroupModalOpen = ref(false);
const createGroupForm = useForm({
    teaching_assignment_id: '',
    academic_term_id: '',
    name: '',
    type: 'group',
});

function openCreateGroupModalFromBar(prefillFromCreateFilter = false) {
    if (prefillFromCreateFilter && matchedCreateAssignment.value) {
        newGroupBar.value = {
            subject_id: createFilter.value.subject_id,
            stage: createFilter.value.stage,
            grade: createFilter.value.grade,
            track: createFilter.value.track,
            type: createFilter.value.type === 'private' ? 'private' : 'group',
        };
    }

    const targetAssignment = matchedNewGroupAssignment.value
        || matchedCreateAssignment.value
        || (normalizedAssignments.value.length === 1 ? normalizedAssignments.value[0] : null);

    createGroupForm.reset();
    createGroupForm.clearErrors();
    createGroupForm.teaching_assignment_id = targetAssignment?.id ?? '';
    createGroupForm.type = newGroupBar.value.type || 'group';
    createGroupForm.academic_term_id = props.terms[0]?.id ?? '';
    createGroupModalOpen.value = true;
}

function submitCreateGroup() {
    if (!createGroupForm.teaching_assignment_id && matchedNewGroupAssignment.value) {
        createGroupForm.teaching_assignment_id = matchedNewGroupAssignment.value.id;
    }
    const targetAssignmentId = Number(createGroupForm.teaching_assignment_id);
    const createdType = createGroupForm.type === 'private' ? 'private' : 'group';
    const existingIds = new Set(
        allAppointments.value.filter((a) => a.entityType === 'group').map((a) => a.id)
    );

    createGroupForm.post(route('teacher.groups.store'), {
        preserveScroll: true,
        onSuccess: () => {
            createGroupModalOpen.value = false;
            createGroupForm.reset('name');

            // Sync createFilter to the newly created group so the teacher can schedule it right away!
            const targetAssignment = normalizedAssignments.value.find((a) => Number(a.id) === targetAssignmentId);
            if (targetAssignment) {
                createFilter.value = {
                    subject_id: targetAssignment.subject_id,
                    stage: targetAssignment.stage_key,
                    grade: targetAssignment.base_grade_key,
                    track: targetAssignment.track_key || '',
                    type: createdType,
                };
                const createdGroup = (targetAssignment.groups || []).find((g) => !existingIds.has(g.id));
                if (createdGroup) {
                    selectedTargetGroupId.value = createdGroup.id;
                }
            }
            activeMode.value = 'create';
        },
    });
}

// ═══════════════════════════════════════════════════════════════════════════
// MODE 1: SEARCH APPOINTMENTS (بحث موعد — Cards ONLY, NO Grid, NO Extra Edit Button)
// ═══════════════════════════════════════════════════════════════════════════
const searchFilter = ref({
    subject_id: '',
    stage: '',
    grade: '',
    track: '',
    type: '', // '' | 'group' | 'private' | 'free'
});
const appliedSearch = ref({ ...searchFilter.value });

const searchOptions = computed(() =>
    buildFilterOptions(searchFilter.value.subject_id, searchFilter.value.stage, searchFilter.value.grade)
);

const searchRequiresTrack = computed(() =>
    searchFilter.value.stage === 'secondary' &&
    (searchFilter.value.grade === 'grade_11' || searchFilter.value.grade === 'grade_12' || searchOptions.value.tracks.length > 0)
);

watch(() => searchFilter.value.subject_id, () => {
    searchFilter.value.stage = '';
    searchFilter.value.grade = '';
    searchFilter.value.track = '';
});
watch(() => searchFilter.value.stage, () => {
    searchFilter.value.grade = '';
    searchFilter.value.track = '';
});
watch(() => searchFilter.value.grade, () => {
    searchFilter.value.track = '';
});

function runSearch() {
    appliedSearch.value = { ...searchFilter.value };
}

function resetSearch() {
    searchFilter.value = { subject_id: '', stage: '', grade: '', track: '', type: '' };
    appliedSearch.value = { ...searchFilter.value };
}

const filteredAppointments = computed(() => {
    const f = appliedSearch.value;
    return allAppointments.value.filter((appt) => {
        if (f.subject_id && Number(appt.subjectId) !== Number(f.subject_id)) return false;
        if (f.stage && appt.stageKey !== f.stage) return false;
        if (f.grade && appt.baseGradeKey !== f.grade) return false;
        if (f.track && appt.trackKey !== f.track) return false;
        if (f.type && appt.type !== f.type) return false;
        return true;
    });
});

// ═══════════════════════════════════════════════════════════════════════════
// MODE 2: CREATE APPOINTMENT (إنشاء موعد)
// ═══════════════════════════════════════════════════════════════════════════
const createFilter = ref({
    subject_id: '',
    stage: '',
    grade: '',
    track: '',
    type: '', // 'free' | 'private' | 'group'
});

watch(normalizedAssignments, (list) => {
    if (list.length === 1 && !createFilter.value.subject_id) {
        createFilter.value.subject_id = list[0].subject_id;
        createFilter.value.stage = list[0].stage_key;
        createFilter.value.grade = list[0].base_grade_key;
        createFilter.value.track = list[0].track_key || '';
    }
}, { immediate: true });

const createOptions = computed(() =>
    buildFilterOptions(createFilter.value.subject_id, createFilter.value.stage, createFilter.value.grade)
);

const createRequiresTrack = computed(() =>
    createFilter.value.stage === 'secondary' &&
    (createFilter.value.grade === 'grade_11' || createFilter.value.grade === 'grade_12' || createOptions.value.tracks.length > 0)
);

function onCreateSubjectChange() {
    createFilter.value.stage = '';
    createFilter.value.grade = '';
    createFilter.value.track = '';
    selectedTargetGroupId.value = '';
    selectedCreateSlots.value = [];
    createError.value = '';
}

function onCreateStageChange() {
    createFilter.value.grade = '';
    createFilter.value.track = '';
    selectedTargetGroupId.value = '';
    selectedCreateSlots.value = [];
    createError.value = '';
}

function onCreateGradeChange() {
    createFilter.value.track = '';
    selectedTargetGroupId.value = '';
    selectedCreateSlots.value = [];
    createError.value = '';
}

function onCreateTypeChange() {
    selectedTargetGroupId.value = '';
    selectedCreateSlots.value = [];
    createError.value = '';
}

const matchedCreateAssignment = computed(() => {
    const f = createFilter.value;
    if (!f.subject_id || !f.stage || !f.grade) return null;
    if (createRequiresTrack.value && !f.track) return null;

    return (
        normalizedAssignments.value.find(
            (a) =>
                Number(a.subject_id) === Number(f.subject_id) &&
                a.stage_key === f.stage &&
                a.base_grade_key === f.grade &&
                (!createRequiresTrack.value || a.track_key === f.track)
        ) ?? null
    );
});

const selectedCreateSlots = ref([]); // [{ key: '6-18:00', day_of_week: 6, start_time: '18:00', end_time: '19:00' }]
const selectedTargetGroupId = ref('');
const createSubmitting = ref(false);
const createError = ref('');

// CRITICAL REQUIREMENT (Image 2 note 2):
// Show ONLY groups/privates that do NOT have any schedules assigned yet!
const unscheduledGroupsForCreate = computed(() => {
    if (!matchedCreateAssignment.value) return [];
    if (createFilter.value.type !== 'group' && createFilter.value.type !== 'private') return [];
    const wantPrivate = createFilter.value.type === 'private';
    return (matchedCreateAssignment.value.groups || []).filter((g) => {
        const isPrivate = Boolean(g.is_private || Number(g.capacity) === 1);
        const hasSchedules = Array.isArray(g.schedules) && g.schedules.length > 0;
        return isPrivate === wantPrivate && !hasSchedules;
    });
});

// Show the Weekly Grid ONLY AFTER selecting the group (for group/private) or assignment (for free)
const showCreateTimetable = computed(() => {
    if (!matchedCreateAssignment.value || !createFilter.value.type) return false;
    if (createFilter.value.type === 'free') return true;
    return Boolean(selectedTargetGroupId.value);
});

const activeCreateGroup = computed(() =>
    unscheduledGroupsForCreate.value.find((g) => Number(g.id) === Number(selectedTargetGroupId.value)) ?? null
);

watch(() => matchedCreateAssignment.value?.id, (newId, oldId) => {
    if (newId !== oldId) {
        selectedTargetGroupId.value = '';
        selectedCreateSlots.value = [];
    }
});

watch(unscheduledGroupsForCreate, (list) => {
    if (selectedTargetGroupId.value && !list.some((g) => Number(g.id) === Number(selectedTargetGroupId.value))) {
        selectedTargetGroupId.value = '';
        selectedCreateSlots.value = [];
    }
});

function toggleCreateCell(dayValue, hourObj) {
    createError.value = '';
    if (getOccupiedCell(dayValue, hourObj.start, hourObj.end)) {
        return; // Conflict prevented
    }
    const key = `${dayValue}-${hourObj.start}`;
    const idx = selectedCreateSlots.value.findIndex((s) => s.key === key);
    if (idx >= 0) {
        selectedCreateSlots.value.splice(idx, 1);
    } else {
        selectedCreateSlots.value.push({
            key,
            day_of_week: dayValue,
            start_time: hourObj.start,
            end_time: hourObj.end,
        });
    }
}

function isCreateCellSelected(dayValue, hourObj) {
    return selectedCreateSlots.value.some((s) => s.key === `${dayValue}-${hourObj.start}`);
}

function confirmCreateSlots() {
    createError.value = '';
    if (!matchedCreateAssignment.value) {
        createError.value = 'يرجى اختيار المادة والمرحلة والصف (والمسار إن وجد) أولاً.';
        return;
    }
    if (!createFilter.value.type) {
        createError.value = 'يرجى اختيار «نوع الموعد» أولاً.';
        return;
    }
    if (!selectedCreateSlots.value.length) {
        createError.value = 'يرجى الضغط على المواعيد المتاحة (الخضراء) في الجدول أولاً.';
        return;
    }

    const slotsPayload = selectedCreateSlots.value.map((s) => ({
        day_of_week: s.day_of_week,
        start_time: s.start_time,
        end_time: s.end_time,
    }));

    const type = createFilter.value.type;

    if (type === 'group' || type === 'private') {
        if (!selectedTargetGroupId.value) {
            createError.value = 'يرجى اختيار اسم المجموعة من القائمة أعلاه أولاً.';
            return;
        }
        createSubmitting.value = true;
        router.post(
            route('teacher.teaching-schedule.groups.schedules.sync', selectedTargetGroupId.value),
            { slots: slotsPayload, replace: false },
            {
                preserveScroll: true,
                onSuccess: () => {
                    selectedCreateSlots.value = [];
                    selectedTargetGroupId.value = '';
                },
                onError: (errors) => {
                    createError.value = Object.values(errors)[0] || 'تعذر حفظ المواعيد، تأكد من عدم وجود تعارض.';
                },
                onFinish: () => {
                    createSubmitting.value = false;
                },
            }
        );
        return;
    }

    if (type === 'free') {
        createSubmitting.value = true;
        router.post(
            route('teacher.free-intro-sessions.store'),
            {
                teaching_assignment_id: matchedCreateAssignment.value.id,
                slots: slotsPayload,
                timezone: 'Asia/Qatar',
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    selectedCreateSlots.value = [];
                },
                onError: (errors) => {
                    createError.value = Object.values(errors)[0] || 'تعذر نشر الموعد المجاني.';
                },
                onFinish: () => {
                    createSubmitting.value = false;
                },
            }
        );
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// MODE 3: EDIT APPOINTMENT (تعديل موعد — Fast Cascading Filter per Image 3)
// ═══════════════════════════════════════════════════════════════════════════
const editFilter = ref({
    subject_id: '',
    stage: '',
    grade: '',
    track: '',
    type: '', // '' | 'group' | 'private' | 'free'
});
const selectedEditUid = ref('');
const editSlots = ref([]); // [{ key, day_of_week, start_time, end_time }]
const editSubmitting = ref(false);
const editError = ref('');

const editOptions = computed(() =>
    buildFilterOptions(editFilter.value.subject_id, editFilter.value.stage, editFilter.value.grade)
);

const editRequiresTrack = computed(() =>
    editFilter.value.stage === 'secondary' &&
    (editFilter.value.grade === 'grade_11' || editFilter.value.grade === 'grade_12' || editOptions.value.tracks.length > 0)
);

function onEditSubjectChange() {
    editFilter.value.stage = '';
    editFilter.value.grade = '';
    editFilter.value.track = '';
    selectedEditUid.value = '';
}
function onEditStageChange() {
    editFilter.value.grade = '';
    editFilter.value.track = '';
    selectedEditUid.value = '';
}
function onEditGradeChange() {
    editFilter.value.track = '';
    selectedEditUid.value = '';
}

const editableAppointments = computed(() => {
    const f = editFilter.value;
    return allAppointments.value.filter((appt) => {
        if (f.subject_id && Number(appt.subjectId) !== Number(f.subject_id)) return false;
        if (f.stage && appt.stageKey !== f.stage) return false;
        if (f.grade && appt.baseGradeKey !== f.grade) return false;
        if (f.track && appt.trackKey !== f.track) return false;
        if (f.type && appt.type !== f.type) return false;
        return true;
    });
});

const activeEditAppointment = computed(() =>
    allAppointments.value.find((appt) => appt.uid === selectedEditUid.value) ?? null
);

function loadAppointmentIntoEditor(appt) {
    if (!appt) return;
    editFilter.value = {
        subject_id: appt.subjectId || '',
        stage: appt.stageKey || '',
        grade: appt.baseGradeKey || '',
        track: appt.trackKey || '',
        type: appt.type || '',
    };
    selectedEditUid.value = appt.uid;
    editError.value = '';
    editSlots.value = appt.schedules
        .filter((s) => s.start_time && s.end_time)
        .map((s) => ({
            key: `${s.day_of_week}-${s.start_time}`,
            day_of_week: Number(s.day_of_week),
            start_time: s.start_time,
            end_time: s.end_time,
        }));
    activeMode.value = 'edit';
}

watch(selectedEditUid, (uid) => {
    const found = allAppointments.value.find((a) => a.uid === uid);
    if (found) {
        editError.value = '';
        editSlots.value = found.schedules
            .filter((s) => s.start_time && s.end_time)
            .map((s) => ({
                key: `${s.day_of_week}-${s.start_time}`,
                day_of_week: Number(s.day_of_week),
                start_time: s.start_time,
                end_time: s.end_time,
            }));
    } else {
        editSlots.value = [];
    }
});

function toggleEditCell(dayValue, hourObj) {
    editError.value = '';
    if (!activeEditAppointment.value) return;
    // Block if occupied by ANOTHER appointment
    if (getOccupiedCell(dayValue, hourObj.start, hourObj.end, activeEditAppointment.value.uid)) {
        return;
    }

    const key = `${dayValue}-${hourObj.start}`;

    // Free intro slots are single-slot records — replace selection on click
    if (activeEditAppointment.value.entityType === 'slot') {
        editSlots.value = [{
            key,
            day_of_week: dayValue,
            start_time: hourObj.start,
            end_time: hourObj.end,
        }];
        return;
    }

    const idx = editSlots.value.findIndex((s) => s.key === key);
    if (idx >= 0) {
        editSlots.value.splice(idx, 1);
    } else {
        editSlots.value.push({
            key,
            day_of_week: dayValue,
            start_time: hourObj.start,
            end_time: hourObj.end,
        });
    }
}

function isEditCellSelected(dayValue, hourObj) {
    return editSlots.value.some((s) => Number(s.day_of_week) === Number(dayValue) && s.start_time < hourObj.end && s.end_time > hourObj.start);
}

function saveEditedAppointment() {
    editError.value = '';
    const appt = activeEditAppointment.value;
    if (!appt) return;
    if (!editSlots.value.length) {
        editError.value = 'يرجى تحديد موعد واحد على الأقل من الجدول.';
        return;
    }

    editSubmitting.value = true;

    if (appt.entityType === 'group') {
        router.post(
            route('teacher.teaching-schedule.groups.schedules.sync', appt.id),
            {
                slots: editSlots.value.map((s) => ({
                    day_of_week: s.day_of_week,
                    start_time: s.start_time,
                    end_time: s.end_time,
                })),
                replace: true,
            },
            {
                preserveScroll: true,
                onError: (errors) => {
                    editError.value = Object.values(errors)[0] || 'تعذر حفظ التعديل، تحقق من عدم وجود تعارض.';
                },
                onFinish: () => {
                    editSubmitting.value = false;
                },
            }
        );
    } else {
        const chosen = editSlots.value[0];
        router.put(
            route('teacher.free-intro-sessions.update', appt.id),
            {
                day_of_week: chosen.day_of_week,
                start_time: chosen.start_time,
                end_time: chosen.end_time,
                timezone: 'Asia/Qatar',
            },
            {
                preserveScroll: true,
                onError: (errors) => {
                    editError.value = Object.values(errors)[0] || 'تعذر تعديل الموعد المجاني.';
                },
                onFinish: () => {
                    editSubmitting.value = false;
                },
            }
        );
    }
}

function deleteAppointment(appt) {
    if (appt.entityType === 'slot') {
        if (!confirm('هل أنت متأكد من إلغاء هذا الموعد المجاني؟')) return;
        const routeName = appt.type === 'free' ? 'teacher.free-intro-sessions.destroy' : 'teacher.private-slots.destroy';
        router.delete(route(routeName, appt.id), { preserveScroll: true });
        return;
    }
    if (appt.type === 'private') {
        if (!confirm('هل أنت متأكد من حذف موعد البرايفيت هذا؟')) return;
        router.delete(route('teacher.teaching-schedule.private-groups.destroy', appt.id), { preserveScroll: true });
    }
}

function removeSingleSchedule(scheduleId) {
    if (!confirm('حذف هذا الموعد من المجموعة؟')) return;
    router.delete(route('teacher.teaching-schedule.group-schedules.destroy', scheduleId), { preserveScroll: true });
}

// ─── Grid Cell Visual Helper ────────────────────────────────────────────────
function cellMeta(occupied, isSelected) {
    if (isSelected) {
        return {
            classes: 'bg-primary-600 text-white ring-2 ring-inset ring-accent-400 font-black cursor-pointer',
            text: '✓ محدد',
            tooltip: 'موعد محدد — اضغط لإلغاء التحديد',
        };
    }
    if (!occupied) {
        return {
            classes: 'bg-emerald-600/80 hover:bg-emerald-500 text-white font-bold cursor-pointer',
            text: 'متاح',
            tooltip: 'موعد متاح — اضغط للاختيار',
        };
    }
    if (occupied.type === 'free') {
        return {
            classes: 'bg-yellow-400 text-surface-950 font-black cursor-not-allowed',
            text: 'مجاني',
            tooltip: `${occupied.name} (${occupied.gradeName})`,
        };
    }
    if (occupied.type === 'private') {
        return {
            classes: 'bg-orange-500 text-white font-black cursor-not-allowed',
            text: 'برايفت',
            tooltip: `${occupied.name} (${occupied.gradeName})`,
        };
    }
    return {
        classes: 'bg-red-600 text-white font-black cursor-not-allowed',
        text: 'مجموعة',
        tooltip: `${occupied.name} (${occupied.subjectName} — ${occupied.gradeName})`,
    };
}
</script>

<template>
    <DashboardLayout>
        <Head title="تحديد المواعيد" />

        <div class="container-app px-4 py-7 pb-24 space-y-6">
            <!-- ── Header + Prominent Orange Back Button + Core Action Buttons ── -->
            <header class="flex flex-wrap items-center justify-between gap-4 border-b border-surface-200 dark:border-surface-800 pb-4">
                <div class="space-y-2">
                    <div>
                        <Link :href="backHref" class="btn-back-orange">
                            <span>→</span>
                            <span>{{ backLabel }}</span>
                        </Link>
                    </div>
                    <h1 class="text-2xl sm:text-3xl font-black text-surface-900 dark:text-white flex items-center gap-2.5">
                        <Icon name="calendar" class="w-7 h-7 text-accent-500" />
                        <span>تحديد المواعيد</span>
                    </h1>
                    <p class="text-xs sm:text-sm text-surface-500 dark:text-surface-400">
                        إدارة مواعيد المجموعات والبرايفت والمجانية بالأيام والساعات فقط — مع منع التعارض تلقائياً.
                    </p>
                </div>

                <!-- Mode Switch Buttons -->
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        class="px-4 py-2.5 rounded-xl text-sm font-black transition-all flex items-center gap-2 border"
                        :class="activeMode === 'search'
                            ? 'bg-accent-500 text-surface-950 border-accent-500 shadow-md'
                            : 'bg-white dark:bg-surface-900 text-surface-700 dark:text-surface-200 border-surface-200 dark:border-surface-700 hover:border-accent-500/60'"
                        @click="activeMode = 'search'"
                    >
                        <Icon name="search" class="w-4 h-4" />
                        <span>بحث موعد</span>
                    </button>

                    <button
                        type="button"
                        class="px-4 py-2.5 rounded-xl text-sm font-black transition-all flex items-center gap-2 border"
                        :class="activeMode === 'create'
                            ? 'bg-accent-500 text-surface-950 border-accent-500 shadow-md'
                            : 'bg-white dark:bg-surface-900 text-surface-700 dark:text-surface-200 border-surface-200 dark:border-surface-700 hover:border-accent-500/60'"
                        @click="activeMode = 'create'"
                    >
                        <Icon name="plus" class="w-4 h-4" />
                        <span>إنشاء موعد</span>
                    </button>

                    <button
                        type="button"
                        class="px-4 py-2.5 rounded-xl text-sm font-black transition-all flex items-center gap-2 border"
                        :class="activeMode === 'edit'
                            ? 'bg-accent-500 text-surface-950 border-accent-500 shadow-md'
                            : 'bg-white dark:bg-surface-900 text-surface-700 dark:text-surface-200 border-surface-200 dark:border-surface-700 hover:border-accent-500/60'"
                        @click="activeMode = 'edit'"
                    >
                        <Icon name="edit" class="w-4 h-4" />
                        <span>تعديل موعد</span>
                    </button>

                    <button
                        type="button"
                        class="px-4 py-2.5 rounded-xl text-sm font-black transition-all flex items-center gap-2 bg-primary-600 hover:bg-primary-700 text-white shadow-md"
                        @click="openCreateGroupModalFromBar(false)"
                    >
                        <Icon name="courses" class="w-4 h-4" />
                        <span>أنشئ مجموعة</span>
                    </button>
                </div>
            </header>

            <div v-if="!assignments.length" class="card p-12 text-center">
                <Icon name="book" class="w-12 h-12 text-surface-300 mx-auto mb-3" />
                <h2 class="font-bold text-surface-800 dark:text-white">لا توجد مواد مسندة إليك بعد</h2>
                <p class="text-sm text-surface-500 mt-2">تواصل مع الإدارة لإسناد المادة والصف الدراسي أولاً.</p>
            </div>

            <template v-else>
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <!-- MODE 1: بحث موعد (Filter + Filtered Group Cards ONLY — No Grid!)   -->
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <section v-if="activeMode === 'search'" class="space-y-5">
                    <div class="card p-5 space-y-4">
                        <h2 class="text-base font-black text-surface-900 dark:text-white">
                            فلتر البحث وعرض مواعيد المجموعات والبرايفت والمجانية
                        </h2>

                        <div class="flex flex-wrap items-end gap-3">
                            <div class="flex-1 min-w-[140px]">
                                <label class="input-label">المادة</label>
                                <select v-model="searchFilter.subject_id" class="input text-sm font-bold">
                                    <option value="">كل المواد</option>
                                    <option v-for="s in searchOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[130px]">
                                <label class="input-label">المرحلة</label>
                                <select v-model="searchFilter.stage" class="input text-sm font-bold">
                                    <option value="">كل المراحل</option>
                                    <option v-for="st in searchOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[150px]">
                                <label class="input-label">الصف</label>
                                <select v-model="searchFilter.grade" class="input text-sm font-bold">
                                    <option value="">كل الصفوف</option>
                                    <option v-for="g in searchOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                                </select>
                            </div>

                            <div v-if="searchRequiresTrack" class="flex-1 min-w-[160px]">
                                <label class="input-label">المسار</label>
                                <select v-model="searchFilter.track" class="input text-sm font-bold">
                                    <option value="">كل المسارات</option>
                                    <option v-for="t in searchOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[140px]">
                                <label class="input-label">نوع الموعد</label>
                                <select v-model="searchFilter.type" class="input text-sm font-bold">
                                    <option value="">جميع الأنواع</option>
                                    <option value="group">مجموعات</option>
                                    <option value="private">برايفت</option>
                                    <option value="free">مجانية</option>
                                </select>
                            </div>

                            <div class="flex items-center gap-2 shrink-0">
                                <button type="button" class="btn-primary h-[42px] px-6 font-black" @click="runSearch">
                                    بحث موعد
                                </button>
                                <button
                                    v-if="searchFilter.subject_id || searchFilter.stage || searchFilter.grade || searchFilter.track || searchFilter.type"
                                    type="button"
                                    class="btn-ghost h-[42px] px-3 text-xs"
                                    @click="resetSearch"
                                >
                                    إلغاء
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-surface-100 dark:border-surface-800 text-xs font-bold">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="text-surface-400">دليل الألوان:</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded bg-red-600"></span> مجموعة</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded bg-orange-500"></span> برايفت</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded bg-yellow-400"></span> مجاني</span>
                            </div>
                            <span class="text-surface-400">عدد النتائج: {{ filteredAppointments.length }}</span>
                        </div>
                    </div>

                    <!-- Results List ONLY (Each card has its own inline تعديل button) -->
                    <div v-if="filteredAppointments.length" class="grid md:grid-cols-2 gap-4">
                        <article
                            v-for="appt in filteredAppointments"
                            :key="appt.uid"
                            class="card p-5 space-y-3 border-r-4"
                            :class="{
                                'border-r-red-600': appt.type === 'group',
                                'border-r-orange-500': appt.type === 'private',
                                'border-r-yellow-400': appt.type === 'free',
                            }"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span
                                            class="px-2.5 py-0.5 rounded-full text-[11px] font-black"
                                            :class="{
                                                'bg-red-600 text-white': appt.type === 'group',
                                                'bg-orange-500 text-white': appt.type === 'private',
                                                'bg-yellow-400 text-surface-950': appt.type === 'free',
                                            }"
                                        >
                                            {{ appt.typeLabel }}
                                        </span>
                                        <h3 class="font-black text-surface-900 dark:text-white text-base">
                                            {{ appt.name }}
                                        </h3>
                                    </div>
                                    <p class="text-xs text-surface-500 dark:text-surface-400 mt-1">
                                        {{ appt.subjectName }} · {{ appt.stageName }} · {{ appt.gradeName }}
                                    </p>
                                </div>

                                <div class="flex items-center gap-1.5 shrink-0">
                                    <button
                                        type="button"
                                        class="btn-outline btn-xs px-3.5 py-1.5 font-black flex items-center gap-1"
                                        @click="loadAppointmentIntoEditor(appt)"
                                    >
                                        <Icon name="edit" class="w-3.5 h-3.5" />
                                        <span>تعديل</span>
                                    </button>
                                    <button
                                        v-if="appt.type !== 'group' && !appt.studentsCount && appt.status !== 'booked'"
                                        type="button"
                                        class="btn-ghost btn-xs text-red-400 px-2 py-1.5"
                                        @click="deleteAppointment(appt)"
                                    >
                                        حذف
                                    </button>
                                </div>
                            </div>

                            <!-- Day + Hour chips ONLY (No Dates) -->
                            <div class="flex flex-wrap gap-2 pt-2 border-t border-surface-100 dark:border-surface-800">
                                <span
                                    v-for="s in appt.schedules"
                                    :key="s.id"
                                    class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-bold bg-surface-100 dark:bg-surface-800 text-surface-800 dark:text-white"
                                >
                                    <Icon name="clock" class="w-3.5 h-3.5 text-accent-500" />
                                    <span>{{ formatSlotDayTime(s) }}</span>
                                    <button
                                        v-if="appt.entityType === 'group'"
                                        type="button"
                                        class="text-red-400 hover:text-red-300 font-black ms-1"
                                        title="حذف هذا الموعد" aria-label="حذف هذا الموعد"
                                        @click="removeSingleSchedule(s.id)"
                                    >
                                        ×
                                    </button>
                                </span>
                                <span v-if="!appt.schedules.length" class="text-xs text-amber-400 font-bold">
                                    لم يتم تحديد مواعيد بعد — اضغط «تعديل» أو انتقل إلى «إنشاء موعد» لإضافة المواعيد.
                                </span>
                            </div>
                        </article>
                    </div>

                    <div v-else class="card p-10 text-center space-y-2">
                        <Icon name="calendar" class="w-10 h-10 mx-auto opacity-60 text-surface-400" />
                        <p class="font-bold text-surface-700 dark:text-white">لا توجد مواعيد مطابقة للبحث الحالي.</p>
                        <button type="button" class="btn-primary btn-sm mt-2" @click="activeMode = 'create'">
                            + إنشاء موعد جديد
                        </button>
                    </div>
                </section>

                <!-- ═════════════════════════════════════════════════════════════════ -->
                <!-- MODE 2: إنشاء موعد (Image 2: Create Group Top + Unscheduled Only)  -->
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <section v-if="activeMode === 'create'" class="space-y-5">
                    <!-- 2A. Create New Group / Private Bar (Moved from Groups.vue per Image 2 #1) -->
                    <div class="card p-5 space-y-3 border border-accent-500/35">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-base font-black text-surface-900 dark:text-white flex items-center gap-2">
                                <Icon name="plus" class="w-5 h-5 text-accent-500" />
                                <span>إنشاء مجموعة أو برايفت جديد</span>
                            </h2>
                            <span class="text-xs text-surface-400 font-semibold">
                                أنشئ المجموعة أولاً ثم اخترها من القائمة أدناه لتحديد مواعيدها
                            </span>
                        </div>

                        <div class="flex flex-wrap items-end gap-3">
                            <div class="flex-1 min-w-[140px]">
                                <label class="input-label">المادة</label>
                                <select v-model="newGroupBar.subject_id" class="input text-sm font-bold" @change="onNewGroupSubjectChange">
                                    <option value="">اختر المادة...</option>
                                    <option v-for="s in newGroupOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[130px]">
                                <label class="input-label">المرحلة</label>
                                <select v-model="newGroupBar.stage" class="input text-sm font-bold" :disabled="!newGroupBar.subject_id" @change="onNewGroupStageChange">
                                    <option value="">اختر المرحلة...</option>
                                    <option v-for="st in newGroupOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[150px]">
                                <label class="input-label">الصف</label>
                                <select v-model="newGroupBar.grade" class="input text-sm font-bold" :disabled="!newGroupBar.stage" @change="onNewGroupGradeChange">
                                    <option value="">اختر الصف...</option>
                                    <option v-for="g in newGroupOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                                </select>
                            </div>

                            <div v-if="newGroupRequiresTrack" class="flex-1 min-w-[160px]">
                                <label class="input-label">المسار</label>
                                <select v-model="newGroupBar.track" class="input text-sm font-bold" :disabled="!newGroupBar.grade">
                                    <option value="">اختر المسار...</option>
                                    <option v-for="t in newGroupOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[130px]">
                                <label class="input-label">النوع</label>
                                <select v-model="newGroupBar.type" class="input text-sm font-bold">
                                    <option value="group">مجموعة</option>
                                    <option value="private">برايفت</option>
                                </select>
                            </div>

                            <div class="shrink-0">
                                <button
                                    type="button"
                                    class="h-[42px] px-6 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50 transition-colors"
                                    :disabled="!matchedNewGroupAssignment"
                                    @click="openCreateGroupModalFromBar(false)"
                                >
                                    أنشئ مجموعة
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- 2B. Select Classification, Type & Unscheduled Group Name (Image 2 #2) -->
                    <div class="card p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-base font-black text-surface-900 dark:text-white">
                                تحديد مواعيد مجموعة / برايفت / حصة مجانية
                            </h2>
                            <button
                                type="button"
                                class="btn-outline btn-xs px-3.5 py-2 font-black"
                                @click="openCreateGroupModalFromBar(true)"
                            >
                                + إنشاء مجموعة جديدة
                            </button>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            <div>
                                <label class="input-label">المادة</label>
                                <select v-model="createFilter.subject_id" class="input text-sm font-bold" @change="onCreateSubjectChange">
                                    <option value="">اختر المادة...</option>
                                    <option v-for="s in createOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </select>
                            </div>

                            <div>
                                <label class="input-label">المرحلة</label>
                                <select v-model="createFilter.stage" class="input text-sm font-bold" :disabled="!createFilter.subject_id" @change="onCreateStageChange">
                                    <option value="">اختر المرحلة...</option>
                                    <option v-for="st in createOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                                </select>
                            </div>

                            <div>
                                <label class="input-label">الصف</label>
                                <select v-model="createFilter.grade" class="input text-sm font-bold" :disabled="!createFilter.stage" @change="onCreateGradeChange">
                                    <option value="">اختر الصف...</option>
                                    <option v-for="g in createOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                                </select>
                            </div>

                            <div v-if="createRequiresTrack">
                                <label class="input-label">المسار</label>
                                <select v-model="createFilter.track" class="input text-sm font-bold" :disabled="!createFilter.grade" @change="selectedTargetGroupId = ''; selectedCreateSlots = []; createError = ''">
                                    <option value="">اختر المسار...</option>
                                    <option v-for="t in createOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                                </select>
                            </div>

                            <div>
                                <label class="input-label">نوع الموعد</label>
                                <select v-model="createFilter.type" class="input text-sm font-bold" @change="onCreateTypeChange">
                                    <option value="">اختر النوع...</option>
                                    <option value="group">مجموعة</option>
                                    <option value="private">برايفت</option>
                                    <option value="free">مجاني</option>
                                </select>
                            </div>

                            <!-- Group Name Dropdown (ONLY unscheduled groups appear here!) -->
                            <div v-if="createFilter.type === 'group' || createFilter.type === 'private'">
                                <label class="input-label">
                                    {{ createFilter.type === 'private' ? 'اسم البرايفت (بلا مواعيد)' : 'اسم المجموعة (بلا مواعيد)' }}
                                </label>
                                <select
                                    v-model="selectedTargetGroupId"
                                    class="input text-sm font-bold"
                                    :disabled="!matchedCreateAssignment"
                                    @change="selectedCreateSlots = []; createError = ''"
                                >
                                    <option value="">
                                        {{ unscheduledGroupsForCreate.length ? 'اختر المجموعة...' : 'لا توجد مجموعات بدون مواعيد' }}
                                    </option>
                                    <option v-for="g in unscheduledGroupsForCreate" :key="g.id" :value="g.id">
                                        {{ g.name }}
                                    </option>
                                </select>
                            </div>
                        </div>

                        <p
                            v-if="matchedCreateAssignment && (createFilter.type === 'group' || createFilter.type === 'private') && !unscheduledGroupsForCreate.length"
                            class="text-xs font-bold text-amber-300"
                        >
                            كل المجموعات الحالية لهذا الصف محدد لها مواعيد بالفعل (لتعديلها استخدم «تعديل موعد»)، أو أنشئ مجموعة جديدة من الأعلى.
                        </p>

                        <p v-if="createError" class="text-xs font-bold text-red-400">⚠️ {{ createError }}</p>
                    </div>

                    <!-- 2C. Weekly Color-Coded Grid (APPEARS ONLY AFTER selecting the group/type per Image 2) -->
                    <div v-if="showCreateTimetable" class="card p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="font-black text-base text-surface-900 dark:text-white">
                                    جدول المواعيد الأسبوعي
                                    <span v-if="activeCreateGroup" class="text-accent-400"> — {{ activeCreateGroup.name }}</span>
                                    <span v-else-if="createFilter.type === 'free'" class="text-yellow-300"> — حصة مجانية</span>
                                </h3>
                                <p class="text-xs text-surface-500 dark:text-surface-400 mt-0.5">
                                    اضغط على الخانات الخضراء (المتاحة) لتحديد الأيام والساعات — ثم اضغط «تأكيد المواعيد».
                                </p>
                            </div>

                            <!-- Color Legend -->
                            <div class="flex flex-wrap items-center gap-3 text-xs font-bold">
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-emerald-600"></span> أخضر: متاح</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-yellow-400"></span> أصفر: مجاني</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-orange-500"></span> برتقالي: برايفت</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-red-600"></span> أحمر: مجموعة</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-primary-600 ring-2 ring-accent-400"></span> محدد الآن</span>
                            </div>
                        </div>

                        <div class="overflow-x-auto pb-1">
                            <table class="w-full border-collapse text-center text-xs min-w-[960px] border border-surface-300 dark:border-surface-600 rounded-xl overflow-hidden">
                                <thead>
                                    <tr class="bg-surface-100 dark:bg-surface-800">
                                        <th class="sticky start-0 z-10 bg-surface-200 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white w-24">
                                            اليوم / الساعة
                                        </th>
                                        <th
                                            v-for="h in HOURS"
                                            :key="h.hour"
                                            class="border border-surface-300 dark:border-surface-600 px-1.5 py-2.5 font-black text-surface-800 dark:text-surface-100 whitespace-nowrap"
                                        >
                                            {{ h.shortLabel }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="day in DAYS_ORDER" :key="day.value">
                                        <td class="sticky start-0 z-10 bg-surface-100 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white whitespace-nowrap">
                                            {{ day.label }}
                                        </td>
                                        <td v-for="h in HOURS" :key="`${day.value}-${h.hour}`" class="p-0 border border-surface-300 dark:border-surface-600">
                                            <button
                                                type="button"
                                                class="w-full h-11 text-[11px] transition-all flex items-center justify-center px-1"
                                                :class="cellMeta(getOccupiedCell(day.value, h.start, h.end), isCreateCellSelected(day.value, h)).classes"
                                                :title="cellMeta(getOccupiedCell(day.value, h.start, h.end), isCreateCellSelected(day.value, h)).tooltip" aria-label="cellMeta(getOccupiedCell(day.value, h.start, h.end), isCreateCellSelected(day.value, h)).tooltip"
                                                :disabled="Boolean(getOccupiedCell(day.value, h.start, h.end))"
                                                @click="toggleCreateCell(day.value, h)"
                                            >
                                                {{ cellMeta(getOccupiedCell(day.value, h.start, h.end), isCreateCellSelected(day.value, h)).text }}
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Selected Slots Summary & Confirm Button (NO duplicate group selector!) -->
                        <div class="rounded-2xl border border-accent-500/40 bg-accent-500/5 p-4 space-y-4">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-black text-surface-900 dark:text-white">
                                    المواعيد المختارة ({{ selectedCreateSlots.length }}):
                                </span>
                                <button
                                    v-if="selectedCreateSlots.length"
                                    type="button"
                                    class="text-xs font-bold text-red-400 hover:underline"
                                    @click="selectedCreateSlots = []"
                                >
                                    مسح التحديد
                                </button>
                            </div>

                            <div v-if="selectedCreateSlots.length" class="flex flex-wrap gap-2">
                                <span
                                    v-for="s in selectedCreateSlots"
                                    :key="s.key"
                                    class="inline-flex items-center gap-2 rounded-xl bg-primary-600 text-white px-3 py-1.5 text-xs font-bold"
                                >
                                    <span>{{ formatSlotDayTime(s) }}</span>
                                    <button type="button" class="text-white/80 hover:text-white font-black" @click="selectedCreateSlots = selectedCreateSlots.filter(x => x.key !== s.key)">×</button>
                                </span>
                            </div>
                            <p v-else class="text-xs text-surface-400">
                                اضغط على أي خانة خضراء (متاحة) في الجدول أعلاه لتحديد الأيام والساعات، وسينشط زر «تأكيد المواعيد» تلقائياً.
                            </p>

                            <div v-if="createError" class="rounded-xl bg-red-500/15 border border-red-500/40 px-4 py-3 text-xs font-bold text-red-400">
                                ⚠️ {{ createError }}
                            </div>

                            <div class="flex flex-wrap items-center justify-start gap-3 pt-1">
                                <button
                                    type="button"
                                    class="px-7 py-2.5 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50 transition-colors"
                                    :disabled="createSubmitting || !selectedCreateSlots.length"
                                    @click="confirmCreateSlots"
                                >
                                    {{ createSubmitting ? 'جارٍ التأكيد والحفظ...' : 'تأكيد المواعيد' }}
                                </button>
                                <span class="text-xs text-surface-400 font-semibold">
                                    {{ matchedCreateAssignment?.subject_name }} · {{ matchedCreateAssignment?.grade_level?.name }}
                                    <template v-if="activeCreateGroup"> · {{ activeCreateGroup.name }}</template>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div v-else class="card p-8 text-center space-y-2 border border-dashed border-surface-700">
                        <Icon name="calendar" class="w-10 h-10 mx-auto text-accent-500 opacity-80" />
                        <p class="font-bold text-white">
                            اختر المادة والمرحلة والصف ونوع الموعد واسم المجموعة أعلاه ليظهر جدول المواعيد الأسبوعي.
                        </p>
                    </div>
                </section>

                <!-- ═════════════════════════════════════════════════════════════════ -->
                <!-- MODE 3: تعديل موعد (Fast Cascading Filter per Image 3 + Grid)      -->
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <section v-if="activeMode === 'edit'" class="space-y-5">
                    <div class="card p-5 space-y-4">
                        <h2 class="text-base font-black text-surface-900 dark:text-white">
                            تعديل موعد قائم (فلتر سريع لاختيار المجموعة أو الموعد)
                        </h2>

                        <div class="flex flex-wrap items-end gap-3">
                            <div class="flex-1 min-w-[130px]">
                                <label class="input-label">المادة</label>
                                <select v-model="editFilter.subject_id" class="input text-sm font-bold" @change="onEditSubjectChange">
                                    <option value="">كل المواد</option>
                                    <option v-for="s in editOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[120px]">
                                <label class="input-label">المرحلة</label>
                                <select v-model="editFilter.stage" class="input text-sm font-bold" @change="onEditStageChange">
                                    <option value="">كل المراحل</option>
                                    <option v-for="st in editOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[140px]">
                                <label class="input-label">الصف</label>
                                <select v-model="editFilter.grade" class="input text-sm font-bold" @change="onEditGradeChange">
                                    <option value="">كل الصفوف</option>
                                    <option v-for="g in editOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                                </select>
                            </div>

                            <div v-if="editRequiresTrack" class="flex-1 min-w-[150px]">
                                <label class="input-label">المسار</label>
                                <select v-model="editFilter.track" class="input text-sm font-bold" @change="selectedEditUid = ''">
                                    <option value="">كل المسارات</option>
                                    <option v-for="t in editOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[120px]">
                                <label class="input-label">النوع</label>
                                <select v-model="editFilter.type" class="input text-sm font-bold" @change="selectedEditUid = ''">
                                    <option value="">جميع الأنواع</option>
                                    <option value="group">مجموعة</option>
                                    <option value="private">برايفت</option>
                                    <option value="free">مجاني</option>
                                </select>
                            </div>

                            <div class="flex-[1.5] min-w-[210px]">
                                <label class="input-label">اختر المجموعة / الموعد المراد تعديله</label>
                                <select v-model="selectedEditUid" class="input text-sm font-bold">
                                    <option value="">اختر موعداً للتعديل...</option>
                                    <option v-for="appt in editableAppointments" :key="appt.uid" :value="appt.uid">
                                        [{{ appt.typeLabel }}] {{ appt.name }} — {{ appt.subjectName }} ({{ appt.gradeName }})
                                    </option>
                                </select>
                            </div>
                        </div>

                        <p v-if="editError" class="text-xs font-bold text-red-400">⚠️ {{ editError }}</p>
                    </div>

                    <div v-if="activeEditAppointment" class="card p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="font-black text-base text-surface-900 dark:text-white">
                                    تعديل مواعيد: {{ activeEditAppointment.name }}
                                </h3>
                                <p class="text-xs text-surface-500 mt-0.5">
                                    المواعيد الحالية مظللة بالأزرق — اضغط عليها لإلغائها أو اضغط على الخانات الخضراء المتاحة لإضافة مواعيد بديلة.
                                </p>
                            </div>
                            <span
                                class="px-3 py-1 rounded-full text-xs font-black"
                                :class="{
                                    'bg-red-600 text-white': activeEditAppointment.type === 'group',
                                    'bg-orange-500 text-white': activeEditAppointment.type === 'private',
                                    'bg-yellow-400 text-surface-950': activeEditAppointment.type === 'free',
                                }"
                            >
                                {{ activeEditAppointment.typeLabel }}
                            </span>
                        </div>

                        <div class="overflow-x-auto pb-1">
                            <table class="w-full border-collapse text-center text-xs min-w-[960px] border border-surface-300 dark:border-surface-600 rounded-xl overflow-hidden">
                                <thead>
                                    <tr class="bg-surface-100 dark:bg-surface-800">
                                        <th class="sticky start-0 z-10 bg-surface-200 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white w-24">
                                            اليوم / الساعة
                                        </th>
                                        <th
                                            v-for="h in HOURS"
                                            :key="h.hour"
                                            class="border border-surface-300 dark:border-surface-600 px-1.5 py-2.5 font-black text-surface-800 dark:text-surface-100 whitespace-nowrap"
                                        >
                                            {{ h.shortLabel }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="day in DAYS_ORDER" :key="day.value">
                                        <td class="sticky start-0 z-10 bg-surface-100 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white whitespace-nowrap">
                                            {{ day.label }}
                                        </td>
                                        <td v-for="h in HOURS" :key="`${day.value}-${h.hour}`" class="p-0 border border-surface-300 dark:border-surface-600">
                                            <button
                                                type="button"
                                                class="w-full h-11 text-[11px] transition-all flex items-center justify-center px-1"
                                                :class="cellMeta(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid), isEditCellSelected(day.value, h)).classes"
                                                :title="cellMeta(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid), isEditCellSelected(day.value, h)).tooltip" aria-label="cellMeta(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid), isEditCellSelected(day.value, h)).tooltip"
                                                :disabled="Boolean(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid))"
                                                @click="toggleEditCell(day.value, h)"
                                            >
                                                {{ cellMeta(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid), isEditCellSelected(day.value, h)).text }}
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="space-y-3 pt-3 border-t border-surface-100 dark:border-surface-800">
                            <div class="flex flex-wrap gap-2">
                                <span
                                    v-for="s in editSlots"
                                    :key="s.key"
                                    class="inline-flex items-center gap-1.5 rounded-xl bg-primary-600 text-white px-3 py-1.5 text-xs font-bold"
                                >
                                    <span>{{ formatSlotDayTime(s) }}</span>
                                </span>
                            </div>

                            <div v-if="editError" class="rounded-xl bg-red-500/15 border border-red-500/40 px-4 py-3 text-xs font-bold text-red-400">
                                ⚠️ {{ editError }}
                            </div>

                            <div class="flex justify-start">
                                <button
                                    type="button"
                                    class="px-7 py-2.5 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50"
                                    :disabled="editSubmitting || !editSlots.length"
                                    @click="saveEditedAppointment"
                                >
                                    {{ editSubmitting ? 'جارٍ الحفظ...' : 'حفظ تعديل المواعيد' }}
                                </button>
                            </div>
                        </div>
                    </div>
                </section>
            </template>
        </div>

        <!-- ── Create Group / Private Name Modal (Popup) ── -->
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
                        <p v-if="matchedNewGroupAssignment" class="text-xs text-surface-400 mt-1">
                            {{ matchedNewGroupAssignment.subject_name }} · {{ matchedNewGroupAssignment.stage_name }} · {{ matchedNewGroupAssignment.grade_level?.name }}
                        </p>
                    </div>
                    <button type="button" class="text-surface-400 hover:text-white text-lg font-bold" @click="createGroupModalOpen = false">✕</button>
                </div>

                <div class="space-y-4">
                    <div v-if="!matchedNewGroupAssignment">
                        <label class="input-label">المادة والصف <span class="text-red-500">*</span></label>
                        <select v-model="createGroupForm.teaching_assignment_id" class="input text-sm font-bold" required>
                            <option value="">اختر المادة والصف...</option>
                            <option v-for="a in normalizedAssignments" :key="a.id" :value="a.id">
                                {{ a.subject_name }} — {{ a.stage_name }} — {{ a.grade_level?.name }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="input-label">النوع</label>
                        <select v-model="createGroupForm.type" class="input text-sm font-bold">
                            <option value="group">مجموعة</option>
                            <option value="private">برايفت</option>
                        </select>
                    </div>

                    <div>
                        <label for="schedule-new-group-name" class="input-label">
                            {{ createGroupForm.type === 'private' ? 'اسم البرايفت' : 'اسم المجموعة' }} <span class="text-red-500">*</span>
                        </label>
                        <input
                            id="schedule-new-group-name"
                            v-model="createGroupForm.name"
                            type="text"
                            maxlength="100"
                            class="input font-bold text-sm"
                            :placeholder="createGroupForm.type === 'private' ? 'مثال: برايفت رياضيات مسائي' : 'مثال: المجموعة الأولى'"
                            required
                            autofocus
                        />
                        <p v-if="createGroupForm.errors.name" class="error-msg mt-1">{{ createGroupForm.errors.name }}</p>
                    </div>

                    <div v-if="terms.length">
                        <label for="schedule-new-group-term" class="input-label">الفصل الدراسي</label>
                        <select id="schedule-new-group-term" v-model="createGroupForm.academic_term_id" class="input text-sm font-bold">
                            <option value="">الفصل الدراسي الحالي</option>
                            <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.name }} {{ t.year_label }}</option>
                        </select>
                    </div>

                    <div class="rounded-xl bg-accent-500/10 border border-accent-500/25 p-3 text-xs text-surface-300 leading-relaxed">
                        بعد الإنشاء ستظهر المجموعة مباشرة في قائمة «اسم المجموعة» لتحديد أيامها وساعاتها على الجدول.
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 pt-2 border-t border-surface-100 dark:border-surface-800">
                    <button type="button" class="btn-ghost btn-sm" @click="createGroupModalOpen = false">إلغاء</button>
                    <button
                        type="submit"
                        class="px-5 py-2 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50"
                        :disabled="createGroupForm.processing || !createGroupForm.name.trim() || !createGroupForm.teaching_assignment_id"
                    >
                        {{ createGroupForm.processing ? 'جارٍ الإنشاء...' : 'تأكيد الإنشاء' }}
                    </button>
                </div>
            </form>
        </div>
    </DashboardLayout>
</template>

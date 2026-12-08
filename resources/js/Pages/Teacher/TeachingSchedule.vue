<script setup>
import { ref, computed, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import Icon from '@/Components/Icon.vue';
import { formatTime12 } from '@/lib/money';

const props = defineProps({
    assignments: { type: Array, default: () => [] },
    terms: { type: Array, default: () => [] },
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

// ─── Unified Flat List of ALL Teacher Appointments (for Grid + Search + Edit) ───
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

// ─── Weekly Occupancy Map (day-hour -> appointment) for Zero-Conflict Grid ──
function getOccupiedCell(dayOfWeek, hourStart, hourEnd, ignoreUid = null, sourceList = null) {
    const list = sourceList ?? allAppointments.value;
    for (const appt of list) {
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

function handleSearchCellClick(dayValue, hourObj) {
    const occupied = getOccupiedCell(dayValue, hourObj.start, hourObj.end, null, filteredAppointments.value)
        || getOccupiedCell(dayValue, hourObj.start, hourObj.end);
    if (occupied) {
        loadAppointmentIntoEditor(occupied);
        return;
    }
    // Pre-fill Create dropdowns from search filter (or teacher's first assignment) so confirm works immediately
    prefillCreateFilterFrom(searchFilter.value);
    selectedCreateSlots.value = [{
        key: `${dayValue}-${hourObj.start}`,
        day_of_week: dayValue,
        start_time: hourObj.start,
        end_time: hourObj.end,
    }];
    createError.value = '';
    activeMode.value = 'create';
}

// ═══════════════════════════════════════════════════════════════════════════
// MODE 1: SEARCH APPOINTMENTS (بحث موعد)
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

function prefillCreateFilterFrom(source = null) {
    const list = normalizedAssignments.value;
    if (!list.length) return;

    const candidate = (source && (source.subject_id || source.stage || source.grade))
        ? list.find((a) =>
            (!source.subject_id || Number(a.subject_id) === Number(source.subject_id)) &&
            (!source.stage || a.stage_key === source.stage) &&
            (!source.grade || a.base_grade_key === source.grade) &&
            (!source.track || a.track_key === source.track)
        ) || list[0]
        : (list.length === 1 ? list[0] : null);

    if (candidate && !createFilter.value.subject_id) {
        createFilter.value.subject_id = candidate.subject_id;
        createFilter.value.stage = candidate.stage_key;
        createFilter.value.grade = candidate.base_grade_key;
        createFilter.value.track = candidate.track_key || '';
    }
    if (source?.type && !createFilter.value.type) {
        createFilter.value.type = source.type;
    }
}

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
    createError.value = '';
}

function onCreateStageChange() {
    createFilter.value.grade = '';
    createFilter.value.track = '';
    createError.value = '';
}

function onCreateGradeChange() {
    createFilter.value.track = '';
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

const canOpenCreateGrid = computed(() => Boolean(matchedCreateAssignment.value && createFilter.value.type));
const createGridOpen = ref(false);
const selectedCreateSlots = ref([]); // [{ key: '6-18:00', day_of_week: 6, start_time: '18:00', end_time: '19:00' }]
const selectedTargetGroupId = ref('');
const newPrivateName = ref('');
const createSubmitting = ref(false);
const createError = ref('');

// Inline Quick Group Creation inside Create Mode (if teacher has no group yet or wants a new one)
const showQuickGroupForm = ref(false);
const quickGroupForm = useForm({
    teaching_assignment_id: '',
    name: '',
    type: 'group',
    academic_term_id: '',
});

const groupsForCreateAssignment = computed(() => {
    if (!matchedCreateAssignment.value) return [];
    const wantPrivate = createFilter.value.type === 'private';
    return (matchedCreateAssignment.value.groups || []).filter(
        (g) => Boolean(g.is_private || Number(g.capacity) === 1) === wantPrivate
    );
});

watch(() => matchedCreateAssignment.value?.id, (newId, oldId) => {
    if (newId !== oldId) {
        selectedTargetGroupId.value = '';
        showQuickGroupForm.value = false;
    }
});

watch(groupsForCreateAssignment, (list) => {
    if (!selectedTargetGroupId.value && list.length === 1) {
        selectedTargetGroupId.value = list[0].id;
    }
}, { immediate: true });

function startCreateFlow() {
    createError.value = '';
    if (!canOpenCreateGrid.value) {
        createError.value = 'يرجى اختيار المادة والمرحلة والصف (والمسار إن وجد) ونوع الموعد أولاً.';
        return;
    }
    createGridOpen.value = true;
}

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

function createQuickGroup() {
    createError.value = '';
    if (!matchedCreateAssignment.value || !quickGroupForm.name.trim()) return;
    const prevIds = new Set(groupsForCreateAssignment.value.map((g) => g.id));
    quickGroupForm.teaching_assignment_id = matchedCreateAssignment.value.id;
    quickGroupForm.type = createFilter.value.type === 'private' ? 'private' : 'group';
    quickGroupForm.post(route('teacher.groups.store'), {
        preserveScroll: true,
        onSuccess: () => {
            const newlyCreated = groupsForCreateAssignment.value.find((g) => !prevIds.has(g.id));
            if (newlyCreated) {
                selectedTargetGroupId.value = newlyCreated.id;
            }
            quickGroupForm.reset('name');
            showQuickGroupForm.value = false;
        },
        onError: (errors) => {
            createError.value = Object.values(errors)[0] || 'تعذر إنشاء المجموعة.';
        },
    });
}

function confirmCreateSlots() {
    createError.value = '';
    if (!matchedCreateAssignment.value) {
        createError.value = 'يرجى اختيار المادة والمرحلة والصف (والمسار إن وجد) من القوائم أعلاه أولاً.';
        return;
    }
    if (!createFilter.value.type) {
        createError.value = 'يرجى اختيار «نوع الموعد» (مجاني / برايفت / مجموعة) أولاً.';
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

    if (type === 'group') {
        // If teacher typed a new group name directly (without clicking "حفظ اسم المجموعة" first),
        // create the group AND save all selected schedules in ONE single click!
        if (!selectedTargetGroupId.value && quickGroupForm.name.trim()) {
            createSubmitting.value = true;
            router.post(
                route('teacher.groups.store'),
                {
                    teaching_assignment_id: matchedCreateAssignment.value.id,
                    academic_term_id: quickGroupForm.academic_term_id || undefined,
                    name: quickGroupForm.name.trim(),
                    type: 'group',
                    slots: slotsPayload,
                    timezone: 'Asia/Qatar',
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        selectedCreateSlots.value = [];
                        quickGroupForm.reset('name');
                        showQuickGroupForm.value = false;
                    },
                    onError: (errors) => {
                        createError.value = Object.values(errors)[0] || 'تعذر إنشاء المجموعة وحفظ مواعيدها.';
                    },
                    onFinish: () => {
                        createSubmitting.value = false;
                    },
                }
            );
            return;
        }

        if (!selectedTargetGroupId.value && groupsForCreateAssignment.value.length === 1) {
            selectedTargetGroupId.value = groupsForCreateAssignment.value[0].id;
        }
        if (!selectedTargetGroupId.value) {
            if (!groupsForCreateAssignment.value.length) {
                showQuickGroupForm.value = true;
                createError.value = 'لا توجد مجموعة لهذا الصف بعد — اكتب اسم المجموعة الجديدة أدناه ثم اضغط «تأكيد المواعيد».';
            } else {
                createError.value = 'يرجى اختيار المجموعة المحدد لها هذه المواعيد من القائمة أدناه (أو اكتب اسم مجموعة جديدة).';
            }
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

    if (type === 'private') {
        createSubmitting.value = true;
        if (selectedTargetGroupId.value) {
            router.post(
                route('teacher.teaching-schedule.groups.schedules.sync', selectedTargetGroupId.value),
                { slots: slotsPayload, replace: false },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        selectedCreateSlots.value = [];
                    },
                    onError: (errors) => {
                        createError.value = Object.values(errors)[0] || 'تعذر حفظ مواعيد البرايفت.';
                    },
                    onFinish: () => {
                        createSubmitting.value = false;
                    },
                }
            );
        } else {
            router.post(
                route('teacher.teaching-schedule.private-groups.store', matchedCreateAssignment.value.id),
                {
                    teaching_assignment_id: matchedCreateAssignment.value.id,
                    name: newPrivateName.value.trim() || undefined,
                    slots: slotsPayload,
                    timezone: 'Asia/Qatar',
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        selectedCreateSlots.value = [];
                        newPrivateName.value = '';
                    },
                    onError: (errors) => {
                        createError.value = Object.values(errors)[0] || 'تعذر إنشاء موعد البرايفت.';
                    },
                    onFinish: () => {
                        createSubmitting.value = false;
                    },
                }
            );
        }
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
// MODE 3: EDIT APPOINTMENT (تعديل موعد)
// ═══════════════════════════════════════════════════════════════════════════
const editTypeFilter = ref('');
const selectedEditUid = ref('');
const editSlots = ref([]); // [{ key, day_of_week, start_time, end_time }]
const editSubmitting = ref(false);
const editError = ref('');

const editableAppointments = computed(() =>
    allAppointments.value.filter((appt) => !editTypeFilter.value || appt.type === editTypeFilter.value)
);

const activeEditAppointment = computed(() =>
    allAppointments.value.find((appt) => appt.uid === selectedEditUid.value) ?? null
);

function loadAppointmentIntoEditor(appt) {
    if (!appt) return;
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
function cellMeta(occupied, isSelected, clickableOccupied = false) {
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
    const cursorClass = clickableOccupied ? 'cursor-pointer hover:brightness-110' : 'cursor-not-allowed';
    if (occupied.type === 'free') {
        return {
            classes: `bg-yellow-400 text-surface-950 font-black ${cursorClass}`,
            text: 'مجاني',
            tooltip: `${occupied.name} (${occupied.gradeName})`,
        };
    }
    if (occupied.type === 'private') {
        return {
            classes: `bg-orange-500 text-white font-black ${cursorClass}`,
            text: 'برايفت',
            tooltip: `${occupied.name} (${occupied.gradeName})`,
        };
    }
    return {
        classes: `bg-red-600 text-white font-black ${cursorClass}`,
        text: 'مجموعة',
        tooltip: `${occupied.name} (${occupied.subjectName} — ${occupied.gradeName})`,
    };
}
</script>

<template>
    <DashboardLayout>
        <Head title="تحديد المواعيد" />

        <div class="container-app px-4 py-7 pb-24 space-y-6">
            <!-- ── Header + 3 Core Action Buttons (بحث موعد | إنشاء موعد | تعديل موعد) ── -->
            <header class="flex flex-wrap items-center justify-between gap-4 border-b border-surface-200 dark:border-surface-800 pb-4">
                <div>
                    <h1 class="text-2xl sm:text-3xl font-black text-surface-900 dark:text-white flex items-center gap-2.5">
                        <Icon name="calendar" class="w-7 h-7 text-accent-500" />
                        <span>تحديد المواعيد</span>
                    </h1>
                    <p class="text-xs sm:text-sm text-surface-500 dark:text-surface-400 mt-1">
                        إدارة مواعيد المجموعات والبرايفت والمجانية بالأيام والساعات فقط — مع منع التعارض تلقائياً.
                    </p>
                </div>

                <!-- 3 Top Buttons -->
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
                </div>
            </header>

            <div v-if="!assignments.length" class="card p-12 text-center">
                <Icon name="book" class="w-12 h-12 text-surface-300 mx-auto mb-3" />
                <h2 class="font-bold text-surface-800 dark:text-white">لا توجد مواد مسندة إليك بعد</h2>
                <p class="text-sm text-surface-500 mt-2">تواصل مع الإدارة لإسناد المادة والصف الدراسي أولاً.</p>
            </div>

            <template v-else>
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <!-- MODE 1: بحث موعد (Search & Filter Appointments)                    -->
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
                                <button type="button" class="btn-primary h-[42px] px-5 font-black" @click="runSearch">
                                    بحث موعد
                                </button>
                                <button
                                    type="button"
                                    class="h-[42px] px-4 rounded-xl border border-accent-500/60 bg-accent-500/10 hover:bg-accent-500/20 text-accent-700 dark:text-accent-300 text-sm font-black transition-colors flex items-center gap-1.5"
                                    @click="activeMode = 'edit'"
                                >
                                    <Icon name="edit" class="w-4 h-4" />
                                    <span>تعديل موعد</span>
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
                    </div>

                    <!-- Weekly Color-Coded Timetable Grid (always visible in Search mode) -->
                    <div class="card p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="font-black text-base text-surface-900 dark:text-white">
                                    جدول مواعيدك الأسبوعي (الأيام والساعات)
                                </h3>
                                <p class="text-xs text-surface-500 dark:text-surface-400 mt-0.5">
                                    اضغط على أي خانة ملونة لتعديل موعدها مباشرة، أو اضغط على أي خانة خضراء (متاحة) لإضافة موعد جديد فيها.
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3 text-xs font-bold">
                                <span class="text-surface-500">دليل الألوان:</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-emerald-600"></span> أخضر: متاح</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-red-600"></span> أحمر: مجموعة</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-orange-500"></span> برتقالي: برايفت</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-yellow-400"></span> أصفر: مجاني</span>
                                <span class="text-surface-400 ms-2">عدد النتائج: {{ filteredAppointments.length }}</span>
                            </div>
                        </div>

                        <div class="overflow-x-auto pb-1">
                            <table class="w-full border-collapse text-center text-xs min-w-[960px] border border-surface-300 dark:border-surface-600 rounded-xl overflow-hidden">
                                <thead>
                                    <tr class="bg-surface-100 dark:bg-surface-800">
                                        <th class="sticky right-0 z-10 bg-surface-200 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white w-24">
                                            اليوم / الساعة
                                        </th>
                                        <th
                                            v-for="h in HOURS"
                                            :key="`search-h-${h.hour}`"
                                            class="border border-surface-300 dark:border-surface-600 px-1.5 py-2.5 font-black text-surface-800 dark:text-surface-100 whitespace-nowrap"
                                        >
                                            {{ h.shortLabel }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="day in DAYS_ORDER" :key="`search-d-${day.value}`">
                                        <td class="sticky right-0 z-10 bg-surface-100 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white whitespace-nowrap">
                                            {{ day.label }}
                                        </td>
                                        <td
                                            v-for="h in HOURS"
                                            :key="`search-${day.value}-${h.hour}`"
                                            class="p-0 border border-surface-300 dark:border-surface-600"
                                        >
                                            <button
                                                type="button"
                                                class="w-full h-11 text-[11px] transition-all flex items-center justify-center px-1"
                                                :class="cellMeta(getOccupiedCell(day.value, h.start, h.end, null, filteredAppointments), false, true).classes"
                                                :title="cellMeta(getOccupiedCell(day.value, h.start, h.end, null, filteredAppointments), false, true).tooltip"
                                                @click="handleSearchCellClick(day.value, h)"
                                            >
                                                {{ cellMeta(getOccupiedCell(day.value, h.start, h.end, null, filteredAppointments), false, true).text }}
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Results List (Days & Hours ONLY — No Dates) -->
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
                                        class="btn-outline btn-xs px-3 py-1.5 font-bold flex items-center gap-1"
                                        @click="loadAppointmentIntoEditor(appt)"
                                    >
                                        <Icon name="edit" class="w-3.5 h-3.5" />
                                        <span>تعديل</span>
                                    </button>
                                    <button
                                        v-if="appt.type !== 'group' && !appt.studentsCount && appt.status !== 'booked'"
                                        type="button"
                                        class="btn-ghost btn-xs text-red-500 px-2 py-1.5"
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
                                    class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-bold bg-surface-100 dark:bg-surface-800 text-surface-800 dark:text-surface-200"
                                >
                                    <Icon name="clock" class="w-3.5 h-3.5 text-accent-500" />
                                    <span>{{ formatSlotDayTime(s) }}</span>
                                    <button
                                        v-if="appt.entityType === 'group'"
                                        type="button"
                                        class="text-red-500 hover:text-red-700 font-black ms-1"
                                        title="حذف هذا الموعد"
                                        @click="removeSingleSchedule(s.id)"
                                    >
                                        ×
                                    </button>
                                </span>
                                <span v-if="!appt.schedules.length" class="text-xs text-amber-600 dark:text-amber-400 font-semibold">
                                    لم يتم تحديد مواعيد بعد — اضغط «تعديل» أو «إنشاء موعد» لإضافة المواعيد.
                                </span>
                            </div>
                        </article>
                    </div>

                    <div v-else class="card p-10 text-center text-surface-400 space-y-2">
                        <Icon name="calendar" class="w-10 h-10 mx-auto opacity-50" />
                        <p class="font-bold text-surface-700 dark:text-surface-300">لا توجد مواعيد مطابقة للبحث الحالي.</p>
                        <button type="button" class="btn-primary btn-sm mt-2" @click="activeMode = 'create'">
                            + إنشاء موعد جديد
                        </button>
                    </div>
                </section>

                <!-- ═════════════════════════════════════════════════════════════════ -->
                <!-- MODE 2: إنشاء موعد (Create Appointment + Color-Coded Weekly Grid)  -->
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <section v-if="activeMode === 'create'" class="space-y-5">
                    <div class="card p-5 space-y-4">
                        <div class="flex items-center justify-between flex-wrap gap-2">
                            <h2 class="text-base font-black text-surface-900 dark:text-white">
                                إنشاء موعد جديد (اختر التصنيف ونوع الموعد ثم حدد الأوقات المتاحة من الجدول)
                            </h2>
                        </div>

                        <div class="flex flex-wrap items-end gap-3">
                            <div class="flex-1 min-w-[140px]">
                                <label class="input-label">المادة</label>
                                <select v-model="createFilter.subject_id" class="input text-sm font-bold" @change="onCreateSubjectChange">
                                    <option value="">اختر المادة...</option>
                                    <option v-for="s in createOptions.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[130px]">
                                <label class="input-label">المرحلة</label>
                                <select v-model="createFilter.stage" class="input text-sm font-bold" :disabled="!createFilter.subject_id" @change="onCreateStageChange">
                                    <option value="">اختر المرحلة...</option>
                                    <option v-for="st in createOptions.stages" :key="st.key" :value="st.key">{{ st.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[150px]">
                                <label class="input-label">الصف</label>
                                <select v-model="createFilter.grade" class="input text-sm font-bold" :disabled="!createFilter.stage" @change="onCreateGradeChange">
                                    <option value="">اختر الصف...</option>
                                    <option v-for="g in createOptions.grades" :key="g.key" :value="g.key">{{ g.name }}</option>
                                </select>
                            </div>

                            <div v-if="createRequiresTrack" class="flex-1 min-w-[160px]">
                                <label class="input-label">المسار</label>
                                <select v-model="createFilter.track" class="input text-sm font-bold" :disabled="!createFilter.grade" @change="createError = ''">
                                    <option value="">اختر المسار...</option>
                                    <option v-for="t in createOptions.tracks" :key="t.key" :value="t.key">{{ t.name }}</option>
                                </select>
                            </div>

                            <div class="flex-1 min-w-[140px]">
                                <label class="input-label">نوع الموعد</label>
                                <select v-model="createFilter.type" class="input text-sm font-bold" @change="createError = ''">
                                    <option value="">اختر النوع...</option>
                                    <option value="free">مجاني</option>
                                    <option value="private">برايفت</option>
                                    <option value="group">مجموعة</option>
                                </select>
                            </div>

                            <div class="shrink-0">
                                <button
                                    type="button"
                                    class="btn-primary h-[42px] px-5 font-black disabled:opacity-50"
                                    :disabled="!canOpenCreateGrid"
                                    @click="startCreateFlow"
                                >
                                    إنشاء موعد
                                </button>
                            </div>
                        </div>

                        <p v-if="createError" class="text-xs font-bold text-red-500">{{ createError }}</p>
                    </div>

                    <!-- Color-Coded Weekly Timetable Grid (always visible in Create mode) -->
                    <div class="card p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="font-black text-base text-surface-900 dark:text-white">
                                    جدول المواعيد الأسبوعي (الأيام والساعات)
                                </h3>
                                <p class="text-xs text-surface-500 dark:text-surface-400 mt-0.5">
                                    اضغط على الخانات الخضراء (المتاحة) لاختيار المواعيد — الخانات الملونة محجوزة مسبقاً ولا يمكن التعارض معها.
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
                                        <th class="sticky right-0 z-10 bg-surface-200 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white w-24">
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
                                        <td class="sticky right-0 z-10 bg-surface-100 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white whitespace-nowrap">
                                            {{ day.label }}
                                        </td>
                                        <td v-for="h in HOURS" :key="`${day.value}-${h.hour}`" class="p-0 border border-surface-300 dark:border-surface-600">
                                            <button
                                                type="button"
                                                class="w-full h-11 text-[11px] transition-all flex items-center justify-center px-1"
                                                :class="cellMeta(getOccupiedCell(day.value, h.start, h.end), isCreateCellSelected(day.value, h)).classes"
                                                :title="cellMeta(getOccupiedCell(day.value, h.start, h.end), isCreateCellSelected(day.value, h)).tooltip"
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

                        <!-- Step 2: Confirm selected slots & pick Group / Private / Free -->
                        <div class="rounded-2xl border border-accent-500/40 bg-accent-500/5 p-4 space-y-4">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-black text-surface-900 dark:text-white">
                                    المواعيد المختارة ({{ selectedCreateSlots.length }}):
                                </span>
                                <button
                                    v-if="selectedCreateSlots.length"
                                    type="button"
                                    class="text-xs font-bold text-red-500 hover:underline"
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
                            <p v-else class="text-xs text-surface-500">
                                اضغط على أي خانة خضراء (متاحة) في الجدول أعلاه لإضافتها إلى قائمة المواعيد المختارة.
                            </p>

                            <!-- Group Selection Step (when type === 'group') -->
                            <div v-if="createFilter.type === 'group'" class="space-y-3 pt-2 border-t border-surface-200 dark:border-surface-800">
                                <div class="flex flex-wrap items-end gap-3">
                                    <div class="flex-1 min-w-[220px]">
                                        <label class="input-label">اختر المجموعة المحدد لها المواعيد</label>
                                        <select v-model="selectedTargetGroupId" class="input font-bold text-sm">
                                            <option value="">اختر المجموعة...</option>
                                            <option v-for="g in groupsForCreateAssignment" :key="g.id" :value="g.id">
                                                {{ g.name }}
                                            </option>
                                        </select>
                                    </div>
                                    <button
                                        type="button"
                                        class="btn-outline h-[42px] px-4 text-xs font-bold"
                                        @click="showQuickGroupForm = !showQuickGroupForm"
                                    >
                                        + إنشاء مجموعة جديدة
                                    </button>
                                </div>

                                <!-- Inline Quick Create Group -->
                                <form v-if="showQuickGroupForm" class="p-3.5 rounded-xl bg-white dark:bg-surface-900 border border-primary-500/30 flex flex-wrap items-end gap-3" @submit.prevent="createQuickGroup">
                                    <div class="flex-1 min-w-[200px]">
                                        <label class="input-label">اسم المجموعة الجديدة</label>
                                        <input v-model="quickGroupForm.name" type="text" maxlength="100" class="input text-sm font-bold" placeholder="مثال: المجموعة الأولى - سابع رياضيات" required />
                                    </div>
                                    <div class="min-w-[160px]">
                                        <label class="input-label">الفصل الدراسي (اختياري)</label>
                                        <select v-model="quickGroupForm.academic_term_id" class="input text-sm">
                                            <option value="">الفصل الحالي</option>
                                            <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.name }} {{ t.year_label }}</option>
                                        </select>
                                    </div>
                                    <button type="submit" class="btn-primary h-[42px] px-4 text-xs font-black" :disabled="quickGroupForm.processing">
                                        {{ quickGroupForm.processing ? 'جارٍ الإنشاء...' : 'حفظ اسم المجموعة' }}
                                    </button>
                                </form>
                            </div>

                            <!-- Private Selection Step (when type === 'private') -->
                            <div v-if="createFilter.type === 'private'" class="grid sm:grid-cols-2 gap-3 pt-2 border-t border-surface-200 dark:border-surface-800">
                                <div>
                                    <label class="input-label">اختر برايفت قائم (اختياري — أو اتركه فارغاً لإنشاء برايفت جديد)</label>
                                    <select v-model="selectedTargetGroupId" class="input text-sm font-bold">
                                        <option value="">إنشاء موعد برايفت جديد</option>
                                        <option v-for="g in groupsForCreateAssignment" :key="g.id" :value="g.id">{{ g.name }}</option>
                                    </select>
                                </div>
                                <div v-if="!selectedTargetGroupId">
                                    <label class="input-label">اسم موعد البرايفت (اختياري)</label>
                                    <input v-model="newPrivateName" type="text" maxlength="100" class="input text-sm font-bold" placeholder="مثال: برايفت رياضيات مسائي" />
                                </div>
                            </div>

                            <!-- Inline Type Selector if teacher hasn't picked type yet -->
                            <div v-if="!createFilter.type" class="pt-2 border-t border-surface-200 dark:border-surface-800">
                                <label class="input-label">اختر نوع الموعد قبل التأكيد <span class="text-red-500">*</span></label>
                                <div class="flex flex-wrap gap-2 mt-1">
                                    <button type="button" class="px-4 py-2 rounded-xl text-xs font-black bg-red-600/20 hover:bg-red-600 hover:text-white text-red-400 border border-red-600/40 transition-colors" @click="createFilter.type = 'group'; createError = ''">
                                        🔴 مجموعة
                                    </button>
                                    <button type="button" class="px-4 py-2 rounded-xl text-xs font-black bg-orange-500/20 hover:bg-orange-500 hover:text-white text-orange-400 border border-orange-500/40 transition-colors" @click="createFilter.type = 'private'; createError = ''">
                                        🟠 برايفت
                                    </button>
                                    <button type="button" class="px-4 py-2 rounded-xl text-xs font-black bg-yellow-400/20 hover:bg-yellow-400 hover:text-surface-950 text-yellow-300 border border-yellow-400/40 transition-colors" @click="createFilter.type = 'free'; createError = ''">
                                        🟡 مجاني
                                    </button>
                                </div>
                            </div>

                            <!-- Prominent Inline Error Banner right above Confirm button -->
                            <div v-if="createError" class="rounded-xl bg-red-500/15 border border-red-500/40 px-4 py-3 text-xs font-bold text-red-400">
                                ⚠️ {{ createError }}
                            </div>

                            <div class="flex flex-wrap items-center justify-start gap-3 pt-2">
                                <button
                                    type="button"
                                    class="px-7 py-2.5 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50 transition-colors"
                                    :disabled="createSubmitting || !selectedCreateSlots.length"
                                    @click="confirmCreateSlots"
                                >
                                    {{ createSubmitting ? 'جارٍ التأكيد والحفظ...' : 'تأكيد المواعيد' }}
                                </button>
                                <span v-if="matchedCreateAssignment && createFilter.type" class="text-xs text-surface-400 font-semibold">
                                    {{ matchedCreateAssignment.subject_name }} · {{ matchedCreateAssignment.grade_level?.name }}
                                </span>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- ═════════════════════════════════════════════════════════════════ -->
                <!-- MODE 3: تعديل موعد (Edit Existing Appointment on Weekly Grid)      -->
                <!-- ═════════════════════════════════════════════════════════════════ -->
                <section v-if="activeMode === 'edit'" class="space-y-5">
                    <div class="card p-5 space-y-4">
                        <h2 class="text-base font-black text-surface-900 dark:text-white">
                            تعديل موعد قائم (مجموعة / برايفت / مجاني)
                        </h2>

                        <div class="grid sm:grid-cols-3 gap-3">
                            <div>
                                <label class="input-label">تصفية حسب النوع</label>
                                <select v-model="editTypeFilter" class="input text-sm font-bold">
                                    <option value="">جميع الأنواع</option>
                                    <option value="group">مجموعة</option>
                                    <option value="private">برايفت</option>
                                    <option value="free">مجاني</option>
                                </select>
                            </div>

                            <div class="sm:col-span-2">
                                <label class="input-label">اختر المجموعة أو الموعد المراد تعديله</label>
                                <select v-model="selectedEditUid" class="input text-sm font-bold">
                                    <option value="">اختر موعداً للتعديل...</option>
                                    <option v-for="appt in editableAppointments" :key="appt.uid" :value="appt.uid">
                                        [{{ appt.typeLabel }}] {{ appt.name }} — {{ appt.subjectName }} ({{ appt.gradeName }})
                                    </option>
                                </select>
                            </div>
                        </div>

                        <p v-if="editError" class="text-xs font-bold text-red-500">{{ editError }}</p>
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
                                        <th class="sticky right-0 z-10 bg-surface-200 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white w-24">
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
                                        <td class="sticky right-0 z-10 bg-surface-100 dark:bg-surface-800 border border-surface-300 dark:border-surface-600 px-3 py-2.5 font-black text-surface-900 dark:text-white whitespace-nowrap">
                                            {{ day.label }}
                                        </td>
                                        <td v-for="h in HOURS" :key="`${day.value}-${h.hour}`" class="p-0 border border-surface-300 dark:border-surface-600">
                                            <button
                                                type="button"
                                                class="w-full h-11 text-[11px] transition-all flex items-center justify-center px-1"
                                                :class="cellMeta(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid), isEditCellSelected(day.value, h)).classes"
                                                :title="cellMeta(getOccupiedCell(day.value, h.start, h.end, activeEditAppointment.uid), isEditCellSelected(day.value, h)).tooltip"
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
    </DashboardLayout>
</template>

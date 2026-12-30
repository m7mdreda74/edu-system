<script setup>
import { ref, computed, watch, nextTick } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { Upload } from 'tus-js-client';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import StatCard from '@/Components/StatCard.vue';
import Icon from '@/Components/Icon.vue';
import { useConfirm } from '@/composables/useConfirm';
import { useTeacherGroupReturn } from '@/composables/useTeacherGroupReturn';
import { uploadDirectToBlob, directUploadErrorMessage } from '@/lib/directBlobUpload';

const { backHref, backLabel } = useTeacherGroupReturn({
    defaultHref: () => route('teacher.dashboard'),
    defaultLabel: 'العودة إلى لوحة المعلم',
});

const props = defineProps({
    assignment:   { type: Object, required: true },
    isSelected:   { type: Boolean, default: false },
    allAssignments: { type: Array, default: () => [] },
    terms:        { type: Array,  default: () => [] },
    activeTermId: { type: Number, default: null },
    units:        { type: Array,  default: () => [] },
    stats:        { type: Object, default: () => ({ units: 0, lessons: 0, complete_lessons: 0, ready_exams: 0 }) },
    directUploads: {
        type: Object,
        default: () => ({
            enabled: false,
            serverless: false,
            authorize_url: null,
            handle_url: '/api/blob-upload',
            max_bytes: 25 * 1024 * 1024,
            video_max_bytes: 512 * 1024 * 1024,
        }),
    },
    videoStreaming: {
        type: Object,
        default: () => ({
            enabled: false,
            provider: null,
            max_bytes: 512 * 1024 * 1024,
            max_duration_seconds: 14400,
            authorize_url: null,
        }),
    },
});

// ─── Shared visit options ────────────────────────────────────────────────────
// Every write is a `back()` redirect, so the page re-renders with fresh props.
// `preserveState` keeps the accordion open and the drafts alive across it.
const VISIT = { preserveScroll: true, preserveState: true };

const busy      = ref(null);   // key of the row currently saving
const rowErrors = ref({});     // key -> validation bag from the last failed save
const { confirm } = useConfirm();

function send(method, url, data, key, options = {}) {
    const visit = {
        ...VISIT,
        forceFormData: options.forceFormData ?? false,
        onError:   (errors) => { rowErrors.value[key] = errors; },
        onSuccess: () => { delete rowErrors.value[key]; options.onSuccess?.(); },
        onFinish:  () => { busy.value = null; },
    };

    busy.value = key;

    // `router.delete` takes no body — its second argument is already the options.
    method === 'delete' ? router.delete(url, visit) : router[method](url, data, visit);
}

/** One line under the slot is enough — the teacher fixes them one at a time. */
function firstError(key) {
    const bag = rowErrors.value[key];
    return bag ? Object.values(bag)[0] : null;
}

// ─── Local state ─────────────────────────────────────────────────────────────
const expanded     = ref({});    // unitId   -> open
const editingVideo = ref({});    // lessonId -> the url editor is showing
const unitDrafts   = ref({});
const lessonDrafts = ref({});
const unitBulkCount = ref({});   // unitId   -> number of lessons to add to this unit
const videoUploads = ref({});
const managedVideoFiles = ref({});
const uploadRequests = ref({});
const showSkeleton = ref(false);
const skeletonStep = ref(1);

let seenUnitIds = null;

// Declared before the units watcher so a term switch resets first and the new
// term's opening unit is the one that unfolds.
watch(() => props.activeTermId, () => {
    expanded.value = {};
    seenUnitIds    = null;
});

watch(() => props.units, (units) => {
    const nextUnits   = {};
    const nextLessons = {};

    units.forEach((unit) => {
        nextUnits[unit.id] = {
            title:              unit.title,
            description:        unit.description ?? '',
            paper_due_date:     unit.paper_exam?.due_date ?? '',
            paper_max_score:    unit.paper_exam?.max_score ?? '',
            paper_allow_late:   unit.paper_exam?.allow_late_submission ?? true,
            paper_max_attempts: unit.paper_exam?.max_attempts ?? 1,
        };

        unit.lessons.forEach((lesson) => {
            nextLessons[lesson.id] = {
                title:                 lesson.title,
                video_url:             lesson.video_url ?? '',
                duration_seconds:      lesson.duration_seconds ?? 0,
                due_date:              lesson.homework?.due_date ?? '',
                max_score:             lesson.homework?.max_score ?? '',
                allow_late_submission: lesson.homework?.allow_late_submission ?? true,
                max_attempts:          lesson.homework?.max_attempts ?? 1,
            };
        });
    });

    unitDrafts.value   = nextUnits;
    lessonDrafts.value = nextLessons;
    units.forEach((unit) => {
        unitBulkCount.value[unit.id] ??= 4;
    });

    const ids = units.map((unit) => unit.id);
    if (seenUnitIds === null) {
        if (ids.length) expanded.value[ids[0]] = true;
    } else {
        // Exactly one new unit means the teacher just created it — open it.
        const added = ids.filter((id) => !seenUnitIds.includes(id));
        if (added.length === 1) expanded.value[added[0]] = true;
    }
    seenUnitIds = ids;
}, { immediate: true });

// ─── Terms ───────────────────────────────────────────────────────────────────
function goToTerm(termId) {
    if (termId === props.activeTermId) return;

    router.get(route('teacher.curriculum', {
        assignment: props.assignment.id,
        term: termId,
        selected: isClassificationComplete.value ? 1 : undefined,
    }), {}, {
        ...VISIT,
        only: ['terms', 'activeTermId', 'units', 'stats'],
    });
}

function switchAssignment(assignmentId) {
    if (!assignmentId) return;
    if (Number(assignmentId) === Number(props.assignment.id)) return;
    router.get(route('teacher.curriculum', { assignment: assignmentId, selected: 1 }), {}, {
        preserveScroll: false,
    });
}

// ─── Classification Filters (المادة -> المرحلة -> الصف -> المسار للثانوي 11/12) ──
const STAGE_LABELS = {
    primary:     'ابتدائي',
    preparatory: 'إعدادي',
    secondary:   'ثانوي',
};

const selectedSubjectId    = ref(props.isSelected ? (props.assignment?.subject?.id ?? '') : '');
const selectedStageKey     = ref(props.isSelected ? (props.assignment?.grade?.stage ?? '') : '');
const selectedBaseGradeKey = ref(props.isSelected ? (props.assignment?.grade?.base_grade_key ?? props.assignment?.grade?.key ?? '') : '');
const selectedTrackKey     = ref(props.isSelected ? (props.assignment?.grade?.track ?? '') : '');

watch(() => [props.assignment, props.isSelected], ([newAssignment, selected]) => {
    if (selected && newAssignment) {
        selectedSubjectId.value    = newAssignment.subject?.id ?? '';
        selectedStageKey.value     = newAssignment.grade?.stage ?? '';
        selectedBaseGradeKey.value = newAssignment.grade?.base_grade_key ?? newAssignment.grade?.key ?? '';
        selectedTrackKey.value     = newAssignment.grade?.track ?? '';
    }
});

const subjectOptions = computed(() => {
    const map = new Map();
    for (const a of props.allAssignments) {
        if (a.subject_id && !map.has(a.subject_id)) {
            map.set(a.subject_id, { id: a.subject_id, name: a.subject_name });
        }
    }
    if (!map.size && props.assignment?.subject) {
        map.set(props.assignment.subject.id, {
            id: props.assignment.subject.id,
            name: props.assignment.subject.name,
        });
    }
    return Array.from(map.values());
});

const stageOptions = computed(() => {
    if (!selectedSubjectId.value) return [];
    const map = new Map();
    const filtered = props.allAssignments.filter(
        (a) => Number(a.subject_id) === Number(selectedSubjectId.value)
    );
    for (const a of filtered) {
        if (a.stage_key && !map.has(a.stage_key)) {
            map.set(a.stage_key, {
                key: a.stage_key,
                name: a.stage_name || STAGE_LABELS[a.stage_key] || a.stage_key,
            });
        }
    }
    return Array.from(map.values());
});

const gradeOptions = computed(() => {
    if (!selectedSubjectId.value || !selectedStageKey.value) return [];
    const map = new Map();
    const filtered = props.allAssignments.filter(
        (a) =>
            Number(a.subject_id) === Number(selectedSubjectId.value) &&
            a.stage_key === selectedStageKey.value
    );
    for (const a of filtered) {
        const bKey  = a.base_grade_key || a.grade_key || String(a.grade_id);
        const bName = a.base_grade_name || a.grade_name;
        if (bKey && !map.has(bKey)) {
            map.set(bKey, {
                key: bKey,
                name: bName,
            });
        }
    }
    return Array.from(map.values());
});

const trackOptions = computed(() => {
    if (!selectedSubjectId.value || selectedStageKey.value !== 'secondary' || !selectedBaseGradeKey.value) {
        return [];
    }
    const map = new Map();
    const filtered = props.allAssignments.filter(
        (a) =>
            Number(a.subject_id) === Number(selectedSubjectId.value) &&
            a.stage_key === 'secondary' &&
            (a.base_grade_key || a.grade_key) === selectedBaseGradeKey.value &&
            Boolean(a.track_key)
    );
    for (const a of filtered) {
        if (a.track_key && !map.has(a.track_key)) {
            map.set(a.track_key, {
                key: a.track_key,
                name: a.track_name || a.track_key,
            });
        }
    }
    return Array.from(map.values());
});

const requiresTrack = computed(() => {
    return (
        selectedStageKey.value === 'secondary' &&
        (selectedBaseGradeKey.value === 'grade_11' ||
            selectedBaseGradeKey.value === 'grade_12' ||
            trackOptions.value.length > 0)
    );
});

const matchedAssignment = computed(() => {
    if (!selectedSubjectId.value || !selectedStageKey.value || !selectedBaseGradeKey.value) {
        return null;
    }
    if (requiresTrack.value && !selectedTrackKey.value) {
        return null;
    }
    return (
        props.allAssignments.find((a) => {
            const matchSubject = Number(a.subject_id) === Number(selectedSubjectId.value);
            const matchStage   = a.stage_key === selectedStageKey.value;
            const matchGrade   = (a.base_grade_key || a.grade_key || String(a.grade_id)) === selectedBaseGradeKey.value;
            const matchTrack   = !requiresTrack.value || a.track_key === selectedTrackKey.value;
            return matchSubject && matchStage && matchGrade && matchTrack;
        }) ?? null
    );
});

const isClassificationComplete = computed(() => Boolean(matchedAssignment.value));

// props.units is scoped by the controller to the current assignment and the
// active term, so existing units mean this classification already has a
// skeleton for the term on screen — the create button disappears entirely
// (switching to an empty term brings it back for that term).
const hasExistingStructure = computed(() => props.units.length > 0);

function onSubjectChange() {
    selectedStageKey.value     = '';
    selectedBaseGradeKey.value = '';
    selectedTrackKey.value     = '';
    showSkeleton.value         = false;
}

function onStageChange() {
    selectedBaseGradeKey.value = '';
    selectedTrackKey.value     = '';
    showSkeleton.value         = false;
}

function onGradeChange() {
    selectedTrackKey.value = '';
    showSkeleton.value     = false;
    if (!requiresTrack.value && matchedAssignment.value) {
        switchAssignment(matchedAssignment.value.id);
    }
}

function onTrackChange() {
    showSkeleton.value = false;
    if (matchedAssignment.value) {
        switchAssignment(matchedAssignment.value.id);
    }
}

function toggleSkeleton() {
    if (!isClassificationComplete.value || hasExistingStructure.value) return;
    skeletonStep.value = 1;
    showSkeleton.value = !showSkeleton.value;
}

// ─── Skeleton generator ──────────────────────────────────────────────────────
const skeleton = useForm({
    academic_term_id: props.activeTermId,
    units_count:      4,
    unit_lessons:     [4, 4, 4, 4],
});

watch(() => props.activeTermId, (id) => { skeleton.academic_term_id = id; });

watch(() => skeleton.units_count, (val) => {
    const count = Math.max(1, Math.min(20, Number(val) || 1));
    const current = Array.isArray(skeleton.unit_lessons) ? [...skeleton.unit_lessons] : [];
    if (current.length < count) {
        while (current.length < count) {
            current.push(4);
        }
    } else if (current.length > count) {
        current.length = count;
    }
    skeleton.unit_lessons = current;
});

function generateUnitsOnly() {
    const target = skeleton.academic_term_id;
    const count = Math.max(1, Math.min(20, Number(skeleton.units_count) || 1));
    skeleton.unit_lessons = Array(count).fill(0);

    skeleton.post(route('teacher.curriculum.skeleton', props.assignment.id), {
        ...VISIT,
        onSuccess: () => {
            showSkeleton.value = false;
            skeletonStep.value = 1;
            skeleton.unit_lessons = Array(count).fill(4);
            goToTerm(target);
        },
    });
}

function generateSkeleton() {
    const target = skeleton.academic_term_id;

    skeleton.post(route('teacher.curriculum.skeleton', props.assignment.id), {
        ...VISIT,
        onSuccess: () => {
            showSkeleton.value = false;
            skeletonStep.value = 1;
            // Built into another term than the one on screen — follow the work.
            goToTerm(target);
        },
    });
}

// ─── Units ───────────────────────────────────────────────────────────────────
const newUnit = useForm({ academic_term_id: props.activeTermId, title: '', description: '' });

watch(() => props.activeTermId, (id) => { newUnit.academic_term_id = id; });

function addUnit() {
    newUnit.post(route('teacher.units.store', props.assignment.id), {
        ...VISIT,
        onSuccess: () => {
            newUnit.reset('title', 'description');
            newUnit.academic_term_id = props.activeTermId;
            showAddUnit.value = false;
        },
    });
}

function saveUnit(unit) {
    const draft = unitDrafts.value[unit.id];
    if (!draft) return;

    // Blurring an emptied field is a slip, not an edit — put the title back.
    if (!draft.title.trim()) {
        draft.title = unit.title;
        return;
    }

    if (draft.title.trim() === unit.title && draft.description === (unit.description ?? '')) return;

    send('put', route('teacher.units.update', unit.id), {
        title:       draft.title,
        description: draft.description,
    }, `unit:${unit.id}`);
}

function togglePublished(unit) {
    send('put', route('teacher.units.update', unit.id), { is_published: !unit.is_published }, `unit:${unit.id}`);
}

function moveUnit(unit, direction) {
    send('post', route('teacher.units.reorder', unit.id), { direction }, `unit:${unit.id}`);
}

async function removeUnit(unit) {
    const ok = await confirm({
        title: `حذف «${unit.title}»`,
        message: 'سيتم حذف الوحدة بكل دروسها واختباراتها. لا يمكن التراجع.',
        confirmLabel: 'حذف',
        variant: 'danger',
    });
    if (!ok) return;
    send('delete', route('teacher.units.destroy', unit.id), {}, `unit:${unit.id}`);
}

// ─── Lessons ─────────────────────────────────────────────────────────────────
const newLesson = ref({});   // unitId -> title being typed

function addLesson(unit) {
    const title = (newLesson.value[unit.id] ?? '').trim();
    if (!title) return;

    send('post', route('teacher.lessons.store', unit.id), { title }, `unit:${unit.id}:lesson`, {
        onSuccess: () => { newLesson.value[unit.id] = ''; },
    });
}

function addBulkLessons(unit) {
    const count = Math.max(1, Math.min(20, Number(unitBulkCount.value[unit.id]) || 1));

    send('post', route('teacher.lessons.store', unit.id), { lessons_count: count }, `unit:${unit.id}:lesson`);
}

function saveLessonTitle(lesson) {
    const draft = lessonDrafts.value[lesson.id];
    if (!draft) return;

    if (!draft.title.trim()) {
        draft.title = lesson.title;
        return;
    }

    if (draft.title.trim() === lesson.title) return;

    send('put', route('teacher.lessons.update', lesson.id), { title: draft.title }, `lesson:${lesson.id}`);
}

const publishAt = ref({});
function publishLesson(lesson, mode) {
    send('post', route('teacher.lessons.publish', lesson.id), { mode, publish_at: mode === 'schedule' ? publishAt.value[lesson.id] : null }, `lesson:${lesson.id}:publish`);
}
function togglePreview(lesson) {
    send('put', route('teacher.lessons.update', lesson.id), { is_free_preview: !lesson.is_free_preview }, `lesson:${lesson.id}`);
}

async function removeLesson(lesson) {
    const ok = await confirm({
        title: `حذف «${lesson.title}»`,
        message: 'سيتم حذف الدرس نهائياً.',
        confirmLabel: 'حذف',
        variant: 'danger',
    });
    if (!ok) return;
    send('delete', route('teacher.lessons.destroy', lesson.id), {}, `lesson:${lesson.id}`);
}

// ─── Lesson slot: فيديو الشرح ────────────────────────────────────────────────
function openVideo(lesson) {
    editingVideo.value[lesson.id] = true;
    nextTick(() => document.getElementById(`video-${lesson.id}`)?.focus());
}

function saveVideo(lesson) {
    const draft = lessonDrafts.value[lesson.id];

    send('put', route('teacher.lessons.update', lesson.id), {
        video_url:        draft.video_url,
        duration_seconds: draft.duration_seconds === '' ? 0 : draft.duration_seconds,
    }, `lesson:${lesson.id}:video`, {
        onSuccess: () => { editingVideo.value[lesson.id] = false; },
    });
}

async function uploadVideo(lesson, event) {
    const file = takeFile(event, `lesson:${lesson.id}:video`, props.directUploads.video_max_bytes, true);
    if (!file) return;

    managedVideoFiles.value[lesson.id] = file;

    if (props.videoStreaming.enabled) {
        await uploadManagedVideo(lesson, file);
        return;
    }

    if (props.directUploads.enabled) {
        await uploadDirect(
            'video',
            lesson.id,
            file,
            route('teacher.lessons.video', lesson.id),
            `lesson:${lesson.id}:video`,
            props.directUploads.video_max_bytes,
            () => { editingVideo.value[lesson.id] = false; },
        );
        return;
    }

    if (blockUnconfiguredServerlessUpload(`lesson:${lesson.id}:video`)) return;

    send('post', route('teacher.lessons.video', lesson.id), { video: file }, `lesson:${lesson.id}:video`, {
        forceFormData: true,
        onSuccess: () => { editingVideo.value[lesson.id] = false; },
    });
}

function newIdempotencyKey() {
    return globalThis.crypto?.randomUUID?.()
        ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

function updateVideoUpload(lessonId, payload) {
    videoUploads.value[lessonId] = {
        ...(videoUploads.value[lessonId] ?? {}),
        ...payload,
    };
}

async function uploadManagedVideo(lesson, file, retry = false) {
    const key = `lesson:${lesson.id}:video`;
    rowErrors.value[key] = {};
    busy.value = key;
    updateVideoUpload(lesson.id, { status: 'pending_upload', progress: 0, cancelled: false });

    let authorization;

    try {
        const response = await axios.post(props.videoStreaming.authorize_url, {
            lesson_id: lesson.id,
            file_size: file.size,
            file_name: file.name,
            mime_type: file.type || 'video/mp4',
            idempotency_key: retry ? newIdempotencyKey() : newIdempotencyKey(),
        });
        authorization = response.data;

        if (authorization.reused || !authorization.upload_url) {
            updateVideoUpload(lesson.id, { videoId: authorization.video_id, status: authorization.status });
            await pollManagedVideo(lesson, authorization.video_id);
            return;
        }

        updateVideoUpload(lesson.id, {
            videoId: authorization.video_id,
            status: 'uploading',
            progress: 0,
        });

        if (authorization.protocol === 'tus') {
            await uploadTusVideo(lesson, file, authorization.upload_url);
        } else {
            await uploadBasicVideo(lesson, file, authorization.upload_url);
        }

        updateVideoUpload(lesson.id, { status: 'processing', progress: 100 });
        await pollManagedVideo(lesson, authorization.video_id);
    } catch (error) {
        if (videoUploads.value[lesson.id]?.cancelled) return;

        rowErrors.value[key] = {
            upload: error.response?.data?.message ?? error.message ?? 'تعذر رفع الفيديو. حاول مرة أخرى.',
        };
        updateVideoUpload(lesson.id, { status: 'failed' });
        busy.value = null;
    }
}

function uploadBasicVideo(lesson, file, uploadUrl) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        uploadRequests.value[lesson.id] = xhr;
        xhr.open('POST', uploadUrl);
        xhr.upload.onprogress = (event) => {
            if (!event.lengthComputable) return;
            updateVideoUpload(lesson.id, { progress: Math.round((event.loaded / event.total) * 100) });
        };
        xhr.onload = () => {
            delete uploadRequests.value[lesson.id];
            if (xhr.status >= 200 && xhr.status < 300) resolve();
            else reject(new Error('فشل رفع الفيديو إلى خدمة الفيديو.'));
        };
        xhr.onerror = () => reject(new Error('انقطع الاتصال أثناء رفع الفيديو.'));
        xhr.onabort = () => reject(new Error('تم إلغاء رفع الفيديو.'));

        const body = new FormData();
        body.append('file', file, file.name);
        xhr.send(body);
    });
}

function uploadTusVideo(lesson, file, uploadUrl) {
    return new Promise((resolve, reject) => {
        const upload = new Upload(file, {
            uploadUrl,
            chunkSize: 50 * 1024 * 1024,
            retryDelays: [0, 1000, 3000, 5000, 10000],
            metadata: {
                filename: file.name,
                filetype: file.type || 'video/mp4',
            },
            onError: reject,
            onProgress: (uploaded, total) => {
                updateVideoUpload(lesson.id, { progress: Math.round((uploaded / total) * 100) });
            },
            onSuccess: resolve,
        });

        uploadRequests.value[lesson.id] = upload;
        upload.start();
    });
}

async function pollManagedVideo(lesson, videoId) {
    const startedAt = Date.now();

    while (Date.now() - startedAt < 15 * 60 * 1000) {
        const response = await axios.get(route('teacher.lesson-videos.status', {
            lesson: lesson.id,
            video: videoId,
        }));
        const status = response.data;
        updateVideoUpload(lesson.id, {
            videoId,
            status: status.status,
            progress: status.status === 'ready' ? 100 : videoUploads.value[lesson.id]?.progress ?? 0,
        });

        if (status.status === 'ready') {
            router.reload({ ...VISIT, only: ['units', 'stats'] });
            busy.value = null;
            return;
        }

        if (status.status === 'failed' || status.status === 'cancelled') {
            rowErrors.value[`lesson:${lesson.id}:video`] = {
                upload: status.failure_message ?? 'فشل تجهيز الفيديو. اختر الفيديو وحاول مرة أخرى.',
            };
            busy.value = null;
            return;
        }

        await new Promise((resolve) => setTimeout(resolve, 3000));
    }

    rowErrors.value[`lesson:${lesson.id}:video`] = {
        upload: 'استغرق تجهيز الفيديو وقتًا أطول من المتوقع. ستستمر المنصة في متابعة حالته.',
    };
    busy.value = null;
}

function cancelManagedVideo(lesson) {
    const upload = uploadRequests.value[lesson.id];
    videoUploads.value[lesson.id] = { ...(videoUploads.value[lesson.id] ?? {}), cancelled: true, status: 'cancelled' };
    upload?.abort?.();

    const videoId = videoUploads.value[lesson.id]?.videoId;
    if (videoId) {
        router.delete(route('teacher.lesson-videos.cancel', { lesson: lesson.id, video: videoId }), {
            preserveScroll: true,
            preserveState: true,
        });
    }

    busy.value = null;
}

function retryManagedVideo(lesson) {
    const file = managedVideoFiles.value[lesson.id];
    if (file) uploadManagedVideo(lesson, file, true);
    else openVideo(lesson);
}

async function clearVideo(lesson) {
    const ok = await confirm({
        title: 'إزالة الفيديو',
        message: 'سيتم إزالة رابط الفيديو من هذا الدرس.',
        confirmLabel: 'إزالة',
        variant: 'warning',
    });
    if (!ok) return;
    send('put', route('teacher.lessons.update', lesson.id), { video_url: '', duration_seconds: 0 }, `lesson:${lesson.id}:video`, {
        onSuccess: () => { editingVideo.value[lesson.id] = false; },
    });
}

// ─── Lesson slot: ملزمة الشرح ────────────────────────────────────────────────
async function uploadBooklet(lesson, event) {
    const file = takeFile(event, `lesson:${lesson.id}:booklet`);
    if (!file) return;

    if (props.directUploads.enabled) {
        await uploadDirect(
            'booklet',
            lesson.id,
            file,
            route('teacher.lessons.booklet', lesson.id),
            `lesson:${lesson.id}:booklet`,
        );
        return;
    }

    if (blockUnconfiguredServerlessUpload(`lesson:${lesson.id}:booklet`)) return;

    send('post', route('teacher.lessons.booklet', lesson.id), { booklet: file }, `lesson:${lesson.id}:booklet`, { forceFormData: true });
}

// ─── Lesson slot: التقييم ─────────────────────────────────────────────────────
// Each control posts only the field it owns; an absent key keeps its stored
// value, so moving the due date never wipes the score.
async function uploadHomework(lesson, event) {
    const file = takeFile(event, `lesson:${lesson.id}:homework`);
    if (!file) return;

    if (props.directUploads.enabled) {
        await uploadDirect(
            'homework',
            lesson.id,
            file,
            route('teacher.lessons.homework', lesson.id),
            `lesson:${lesson.id}:homework`,
        );
        return;
    }

    if (blockUnconfiguredServerlessUpload(`lesson:${lesson.id}:homework`)) return;

    send('post', route('teacher.lessons.homework', lesson.id), { file }, `lesson:${lesson.id}:homework`, { forceFormData: true });
}

function saveHomeworkField(lesson, payload) {
    send('post', route('teacher.lessons.homework', lesson.id), payload, `lesson:${lesson.id}:homework`);
}

// ─── Unit exams ──────────────────────────────────────────────────────────────
function createQuiz(unit) {
    // The settings endpoint is a full form — post the same defaults the skeleton
    // generator uses so the teacher lands straight in the question builder.
    router.post(route('teacher.quizzes.store', unit.id), {
        title:              `اختبار ${unit.title}`,
        time_limit_minutes: null,
        available_from:     null,
        available_until:    null,
        passing_score:      60,
        allow_late_submission: false,
        max_attempts:       3,
        is_active:          false,
    }, { preserveScroll: true });
}

function createLessonQuiz(unit, lesson) {
    router.post(route('teacher.quizzes.store', unit.id), {
        lesson_id:             lesson.id,
        title:                 `كويز ${lesson.title}`,
        time_limit_minutes:    null,
        available_from:        null,
        available_until:       null,
        passing_score:         60,
        allow_late_submission: false,
        max_attempts:          3,
        is_active:             false,
    }, { preserveScroll: true });
}

async function uploadPaperExam(unit, event) {
    const file = takeFile(event, `unit:${unit.id}:paper`);
    if (!file) return;

    if (props.directUploads.enabled) {
        await uploadDirect(
            'exam',
            unit.id,
            file,
            route('teacher.units.paper-exam', unit.id),
            `unit:${unit.id}:paper`,
        );
        return;
    }

    if (blockUnconfiguredServerlessUpload(`unit:${unit.id}:paper`)) return;

    send('post', route('teacher.units.paper-exam', unit.id), { file }, `unit:${unit.id}:paper`, { forceFormData: true });
}

function savePaperExamField(unit, payload) {
    send('post', route('teacher.units.paper-exam', unit.id), payload, `unit:${unit.id}:paper`);
}

async function removeSheet(sheet, message) {
    const ok = await confirm({
        title: 'حذف الملف',
        message,
        confirmLabel: 'حذف',
        variant: 'danger',
    });
    if (!ok) return;
    send('delete', route('teacher.worksheets.destroy', { id: sheet.id }), {}, `sheet:${sheet.id}`);
}

// ─── Presentation helpers ────────────────────────────────────────────────────
const CURRICULUM_ALLOWED_EXTENSIONS = new Set(['pdf', 'doc', 'docx', 'odt', 'ppt', 'pptx', 'zip', 'png', 'jpg', 'jpeg']);
const CURRICULUM_ALLOWED_TYPES = new Set([
    'application/pdf',
    'application/msword',
    'application/vnd.oasis.opendocument.text',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/zip',
    'image/png',
    'image/jpeg',
]);
const CURRICULUM_VIDEO_EXTENSIONS = new Set(['mp4', 'webm', 'mov', 'm4v']);
const CURRICULUM_VIDEO_TYPES = new Set(['video/mp4', 'video/webm', 'video/quicktime', 'video/x-m4v']);

function takeFile(event, key, maxBytes = props.directUploads.max_bytes, isVideo = false) {
    const file = event.target.files?.[0] ?? null;
    event.target.value = '';   // so picking the same file twice still fires

    if (!file) return null;

    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';
    const allowedTypes = isVideo ? CURRICULUM_VIDEO_TYPES : CURRICULUM_ALLOWED_TYPES;
    const allowedExtensions = isVideo ? CURRICULUM_VIDEO_EXTENSIONS : CURRICULUM_ALLOWED_EXTENSIONS;
    if (
        file.size > maxBytes
        || (!allowedTypes.has(file.type) && !allowedExtensions.has(extension))
    ) {
        rowErrors.value[key] = {
            file: isVideo
                ? 'صيغة الفيديو أو حجمه غير مسموح. الحد الأقصى 512 ميجابايت.'
                : 'نوع الملف أو حجمه غير مسموح. الحد الأقصى 25 ميجابايت.',
        };
        return null;
    }

    return file;
}

function blockUnconfiguredServerlessUpload(key) {
    if (!props.directUploads.serverless) return false;

    rowErrors.value[key] = {
        upload: 'اربط Vercel Blob وأضف BLOB_STORE_ID ثم أعد النشر قبل رفع الملفات على الإنتاج.',
    };

    return true;
}

async function uploadDirect(kind, targetId, file, finalizeUrl, key, maxBytes = props.directUploads.max_bytes, onSuccess = null) {
    rowErrors.value[key] = {};

    if (file.size > maxBytes) {
        rowErrors.value[key] = {
            file: kind === 'video'
                ? 'حجم الفيديو يجب ألا يتجاوز 512 ميجابايت.'
                : 'حجم الملف يجب ألا يتجاوز 25 ميجابايت.',
        };
        return;
    }

    busy.value = key;

    try {
        const pathname = directUploadPath(kind, targetId, file.name);
        const blob = await uploadDirectToBlob({
            authorizeUrl: props.directUploads.authorize_url,
            handleUrl: props.directUploads.handle_url,
            authorizePayload: {
                kind,
                target_id: targetId,
                pathname,
                file_size: file.size,
            },
            file,
        });

        send('post', finalizeUrl, {
            blob_url: blob.url,
            blob_pathname: blob.pathname,
        }, key, { onSuccess });
    } catch (error) {
        rowErrors.value[key] = {
            upload: directUploadErrorMessage(error),
        };
        busy.value = null;
    }
}

function directUploadPath(kind, targetId, originalName) {
    const extension = (originalName.split('.').pop() || 'bin').toLowerCase().replace(/[^a-z0-9]/g, '');
    const nameWithoutExt = originalName.substring(0, originalName.lastIndexOf('.')) || originalName;

    let cleanName = nameWithoutExt
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[^a-zA-Z0-9_-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(-80);

    if (!cleanName) {
        cleanName = `${kind}-${targetId}`;
    }

    const nonce = globalThis.crypto?.randomUUID?.()
        ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`;

    return `curriculum/${props.assignment.teacher.id}/${kind}/${targetId}/${nonce}-${cleanName}.${extension}`;
}

function fileName(path) {
    if (!path) return '';
    try {
        const raw = decodeURIComponent(path.split('/').pop());
        return raw.replace(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}-/i, '');
    } catch {
        return path.split('/').pop();
    }
}

function formatDuration(seconds) {
    if (!seconds) return 'المدة غير محددة';
    const minutes = Math.floor(seconds / 60);
    const hours   = Math.floor(minutes / 60);
    return hours > 0 ? `${hours}س ${minutes % 60}د` : `${minutes} دقيقة`;
}

const TONES = {
    ok:      'bg-green-100 text-green-700 ring-green-500/20 dark:bg-green-950/50 dark:text-green-300 dark:ring-green-500/25',
    partial: 'bg-accent-100 text-accent-800 ring-accent-500/25 dark:bg-accent-950/50 dark:text-accent-300 dark:ring-accent-500/25',
    off:     'bg-surface-100 text-surface-450 ring-surface-300/50 dark:bg-surface-800 dark:text-surface-500 dark:ring-surface-700/60',
};

/**
 * The five chips on the collapsed row. The electronic exam gets a middle state:
 * a skeleton quiz exists but is born inactive and empty, and a plain green chip
 * would tell the teacher it is done when no student can sit it.
 */
function chipsFor(unit) {
    const quiz = unit.electronic_exam;

    return [
        { key: 'video',    label: 'فيديو',    icon: 'video',      tone: unit.readiness.video ? 'ok' : 'off',    title: 'فيديو الشرح في كل درس' },
        { key: 'booklet',  label: 'ملزمة',    icon: 'book',       tone: unit.readiness.booklet ? 'ok' : 'off',  title: 'ملزمة الشرح في كل درس' },
        { key: 'homework', label: 'تقييم',    icon: 'attachment', tone: unit.readiness.homework ? 'ok' : 'off', title: 'تقييم لكل درس' },
        {
            key: 'quiz', label: 'إلكتروني', icon: 'calculator',
            tone:  quiz ? (quiz.is_ready ? 'ok' : 'partial') : 'off',
            title: quiz ? (quiz.is_ready ? 'النموذج الإلكتروني جاهز' : 'النموذج الإلكتروني بحاجة إلى أسئلة أو تفعيل') : 'لا يوجد نموذج إلكتروني',
        },
        { key: 'paper', label: 'ورقي', icon: 'file', tone: unit.readiness.paper_exam ? 'ok' : 'off', title: 'النموذج الورقي للاختبار' },
    ];
}

/** How much of the unit's upload work is done — video + ملزمة + تقييم per lesson. */
function unitProgress(unit) {
    if (!unit.lessons.length) return 0;
    const done = unit.lessons.filter((lesson) => lesson.has_video && lesson.has_booklet && lesson.homework).length;
    return Math.round((done / unit.lessons.length) * 100);
}

const SLOT_HEAD  = 'flex items-center gap-1.5 text-[11px] font-bold text-surface-500 dark:text-surface-400 mb-2';
const SLOT_BOX   = 'rounded-xl border border-surface-200 dark:border-surface-700/70 bg-surface-50/70 dark:bg-surface-900/40 p-3 min-w-0';
const SLOT_EMPTY = 'w-full rounded-xl border-2 border-dashed border-surface-300 dark:border-surface-700 p-3 min-h-[76px] flex flex-col items-center justify-center gap-1 text-center cursor-pointer transition-colors hover:border-accent-500 hover:bg-accent-50/50 dark:hover:border-accent-500/70 dark:hover:bg-accent-950/20';
</script>

<template>
    <DashboardLayout>
        <Head title="الخطة الأكاديمية" />

        <div class="space-y-6">
            <!-- ── Header ─────────────────────────────────────────────── -->
            <header class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0 space-y-2">
                    <div>
                        <Link :href="backHref" class="btn-back-orange">
                            <span>→</span>
                            <span>{{ backLabel }}</span>
                        </Link>
                    </div>
                    <div class="flex items-center gap-3 flex-wrap">
                        <h1 class="text-2xl sm:text-3xl font-black text-surface-900 dark:text-white flex items-center gap-2 flex-wrap">
                            <Icon name="book" class="w-7 h-7 text-primary-500 shrink-0" />
                            <span>الخطة الأكاديمية (فهرس المنهج)</span>
                        </h1>
                    </div>
                    <p class="text-sm text-surface-500 dark:text-surface-400">
                        بناء شجرة وفهرس المنهج فقط (الوحدات وعناوين الدروس واسم اختبار الوحدة) — ويتم رفع فيديوهات الشرح والملازم والتقييمات والكويزات من داخل «تفاصيل المجموعة».
                    </p>
                </div>
            </header>

            <!-- ── Classification Bar (اختر المادة / اختر المرحلة / اختر الصف / اختر المسار) + زر إنشاء هيكل الفصل بجانبهم ── -->
            <section class="card p-4 sm:p-5 space-y-3">
                <div class="flex flex-wrap items-end gap-3 sm:gap-4">
                    <div class="flex-1 min-w-[160px]">
                        <label for="filter-subject" class="input-label">اختر المادة</label>
                        <select
                            id="filter-subject"
                            v-model="selectedSubjectId"
                            class="input font-bold"
                            @change="onSubjectChange"
                        >
                            <option value="">اختر المادة...</option>
                            <option v-for="subj in subjectOptions" :key="subj.id" :value="subj.id">
                                {{ subj.name }}
                            </option>
                        </select>
                    </div>

                    <div class="flex-1 min-w-[160px]">
                        <label for="filter-stage" class="input-label">اختر المرحلة</label>
                        <select
                            id="filter-stage"
                            v-model="selectedStageKey"
                            class="input font-bold"
                            :disabled="!selectedSubjectId"
                            @change="onStageChange"
                        >
                            <option value="">اختر المرحلة...</option>
                            <option v-for="stg in stageOptions" :key="stg.key" :value="stg.key">
                                {{ stg.name }}
                            </option>
                        </select>
                    </div>

                    <div class="flex-1 min-w-[170px]">
                        <label for="filter-grade" class="input-label">اختر الصف</label>
                        <select
                            id="filter-grade"
                            v-model="selectedBaseGradeKey"
                            class="input font-bold"
                            :disabled="!selectedStageKey"
                            @change="onGradeChange"
                        >
                            <option value="">اختر الصف...</option>
                            <option v-for="grd in gradeOptions" :key="grd.key" :value="grd.key">
                                {{ grd.name }}
                            </option>
                        </select>
                    </div>

                    <div v-if="requiresTrack" class="flex-1 min-w-[180px]">
                        <label for="filter-track" class="input-label">اختر المسار</label>
                        <select
                            id="filter-track"
                            v-model="selectedTrackKey"
                            class="input font-bold"
                            :disabled="!selectedBaseGradeKey"
                            @change="onTrackChange"
                        >
                            <option value="">اختر المسار...</option>
                            <option v-for="trk in trackOptions" :key="trk.key" :value="trk.key">
                                {{ trk.name }}
                            </option>
                        </select>
                    </div>

                    <div v-if="terms.length && !hasExistingStructure" class="shrink-0">
                        <button
                            type="button"
                            class="btn-primary h-[42px] px-4 shrink-0 disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-1.5"
                            :disabled="!isClassificationComplete"
                            @click="toggleSkeleton"
                        >
                            <Icon name="plus" class="w-4 h-4" />
                            <span>{{ showSkeleton ? 'إغلاق مولّد الهيكل' : '+ إنشاء هيكل الفصل' }}</span>
                        </button>
                    </div>
                </div>

                <div class="text-xs text-surface-500 dark:text-surface-400 font-semibold flex items-center gap-2 flex-wrap">
                    <template v-if="isClassificationComplete">
                        <span>المقرر المختار حالياً:</span>
                        <span class="badge-primary text-xs">{{ assignment.subject?.name }} — {{ assignment.grade?.name }}</span>
                    </template>
                    <span v-else class="text-amber-600 dark:text-amber-400 font-bold">
                        يرجى اختيار المادة والمرحلة والصف {{ requiresTrack ? 'والمسار ' : '' }}أعلاه {{ hasExistingStructure ? 'لعرض الخطة الأكاديمية.' : 'لتفعيل زر إنشاء هيكل الفصل.' }}
                    </span>
                </div>
            </section>

            <!-- ── No academic calendar ───────────────────────────────── -->
            <div v-if="!terms.length" class="alert-warn">
                <Icon name="calendar" class="w-5 h-5 shrink-0" />
                <span>لا توجد فصول دراسية معرّفة على المنصة بعد. اطلب من إدارة المنصة إضافة الفصول الدراسية أولاً.</span>
            </div>

            <!-- ── Term tabs ──────────────────────────────────────────── -->
            <div v-else class="flex gap-2 overflow-x-auto no-scrollbar pb-1">
                <button
                    v-for="term in terms"
                    :key="term.id"
                    type="button"
                    class="shrink-0 rounded-xl border-2 px-4 py-2.5 text-start transition-all duration-200"
                    :class="term.id === activeTermId
                        ? 'border-accent-500 bg-accent-50 dark:bg-accent-950/30 shadow-glow-accent'
                        : 'border-surface-200 dark:border-surface-700 hover:border-accent-400/60 bg-white/60 dark:bg-surface-900/40'"
                    @click="goToTerm(term.id)"
                >
                    <span class="flex items-center gap-2">
                        <span class="text-sm font-bold text-surface-900 dark:text-white">{{ term.full_name }}</span>
                        <span v-if="term.is_current" class="badge-green text-[10px]">الحالي</span>
                    </span>
                    <span class="block text-[11px] mt-0.5" :class="term.units_count ? 'text-primary-600 dark:text-primary-400' : 'text-surface-400'">
                        {{ term.units_count ? `${term.units_count} وحدة` : 'لا توجد وحدات' }}
                    </span>
                </button>
            </div>

            <!-- ── Summary strip (Curriculum Index Only) ───────────────── -->
            <div class="grid grid-cols-2 gap-3 sm:gap-4">
                <StatCard label="إجمالي الوحدات" :value="stats.units" icon="courses" tone="primary" />
                <StatCard label="إجمالي الدروس" :value="stats.lessons" icon="book" tone="accent" />
            </div>

            <!-- ── Skeleton generator ─────────────────────────────────── -->
            <section v-if="showSkeleton && terms.length && !hasExistingStructure" class="card p-5 space-y-5 border-2 border-primary-500/30">
                <div>
                    <h2 class="font-bold text-lg text-surface-900 dark:text-white">إنشاء هيكل الفصل (وحدات ودروس)</h2>
                    <p class="input-hint">
                        حدد عدد الوحدات المراد إنشاؤها أولاً، ثم أضف عدد الدروس المطلوب داخل كل وحدة.
                    </p>
                </div>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label for="skeleton-term" class="input-label">الفصل الدراسي</label>
                        <select id="skeleton-term" v-model.number="skeleton.academic_term_id" class="input">
                            <option v-for="term in terms" :key="term.id" :value="term.id">{{ term.full_name }}</option>
                        </select>
                        <p v-if="skeleton.errors.academic_term_id" class="error-msg">{{ skeleton.errors.academic_term_id }}</p>
                    </div>

                    <div>
                        <label for="units-count" class="input-label">عدد الوحدات المراد إنشاؤها أولاً</label>
                        <input id="units-count" v-model.number="skeleton.units_count" type="number" min="1" max="20" class="input font-bold" />
                        <p v-if="skeleton.errors.units_count" class="error-msg">{{ skeleton.errors.units_count }}</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-surface-100 dark:border-surface-800">
                    <button type="button" class="btn-ghost btn-sm" @click="showSkeleton = false">إلغاء</button>
                    <button
                        type="button"
                        class="btn-sm px-5 py-2.5 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black shadow-md transition-colors disabled:opacity-50"
                        :disabled="skeleton.processing"
                        @click="generateUnitsOnly"
                    >
                        {{ skeleton.processing ? 'جارٍ الإنشاء...' : `إنشاء ${skeleton.units_count || 0} وحدات الآن وإضافة الدروس داخل كل وحدة` }}
                    </button>
                </div>
            </section>

            <!-- ── Units accordion ────────────────────────────────────── -->
            <div v-if="units.length" class="space-y-3">
                <section v-for="(unit, unitIndex) in units" :key="unit.id" class="card">
                    <!-- Collapsed row -->
                    <div class="p-4 flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            class="flex items-center gap-3 flex-1 min-w-0 text-start"
                            @click="expanded[unit.id] = !expanded[unit.id]"
                        >
                            <span class="w-10 h-10 rounded-xl bg-primary-50 dark:bg-primary-950/60 text-primary-600 dark:text-primary-300 font-black flex items-center justify-center shrink-0">
                                {{ unit.order }}
                            </span>

                            <span class="min-w-0 flex-1">
                                <span class="flex items-center gap-2 flex-wrap">
                                    <span class="font-bold text-surface-900 dark:text-white truncate">{{ unit.title }}</span>
                                    <span v-if="!unit.is_published" class="badge-gray text-[10px]">مخفية</span>
                                </span>
                                <span class="block text-xs text-surface-400 mt-0.5">
                                    {{ unit.lessons_count }} درس · اختبار الوحدة: {{ unit.electronic_exam?.title || `اختبار ${unit.title}` }}
                                </span>
                            </span>

                            <Icon
                                name="arrowRight"
                                class="w-4 h-4 text-surface-400 shrink-0 transition-transform duration-200"
                                :class="expanded[unit.id] ? '-rotate-90' : 'rotate-90'"
                            />
                        </button>
                    </div>

                    <!-- Expanded body -->
                    <div v-if="expanded[unit.id]" class="border-t border-surface-100 dark:border-surface-800 p-4 space-y-5">
                        <!-- Unit settings -->
                        <div class="grid md:grid-cols-2 gap-3">
                            <div>
                                <label :for="`unit-title-${unit.id}`" class="input-label">عنوان الوحدة</label>
                                <input
                                    :id="`unit-title-${unit.id}`"
                                    v-model="unitDrafts[unit.id].title"
                                    type="text"
                                    minlength="3"
                                    maxlength="255"
                                    class="input"
                                    @keyup.enter="saveUnit(unit)"
                                    @blur="saveUnit(unit)"
                                />
                            </div>
                            <div>
                                <label :for="`unit-desc-${unit.id}`" class="input-label">وصف مختصر (اختياري)</label>
                                <input
                                    :id="`unit-desc-${unit.id}`"
                                    v-model="unitDrafts[unit.id].description"
                                    type="text"
                                    maxlength="2000"
                                    class="input"
                                    placeholder="ما الذي تغطيه هذه الوحدة؟"
                                    @keyup.enter="saveUnit(unit)"
                                    @blur="saveUnit(unit)"
                                />
                            </div>
                        </div>
                        <p v-if="firstError(`unit:${unit.id}`)" class="error-msg">{{ firstError(`unit:${unit.id}`) }}</p>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="btn-sm rounded-lg font-semibold transition-colors"
                                :class="unit.is_published
                                    ? 'bg-green-100 text-green-700 hover:bg-green-200 dark:bg-green-950/50 dark:text-green-300'
                                    : 'bg-surface-100 text-surface-500 hover:bg-surface-200 dark:bg-surface-800 dark:text-surface-400'"
                                @click="togglePublished(unit)"
                            >
                                {{ unit.is_published ? 'منشورة للطلاب' : 'مخفية عن الطلاب' }}
                            </button>

                            <div class="flex items-center gap-1 ms-auto">
                                <button type="button" class="btn-ghost btn-sm" title="تحريك لأعلى" aria-label="تحريك الوحدة لأعلى" :disabled="unitIndex === 0" @click="moveUnit(unit, 'up')">
                                    <Icon name="arrowRight" class="w-4 h-4 -rotate-90" />
                                </button>
                                <button type="button" class="btn-ghost btn-sm" title="تحريك لأسفل" aria-label="تحريك الوحدة لأسفل" :disabled="unitIndex === units.length - 1" @click="moveUnit(unit, 'down')">
                                    <Icon name="arrowRight" class="w-4 h-4 rotate-90" />
                                </button>
                                <button type="button" class="btn-ghost btn-sm text-red-500 hover:bg-red-500/10" title="حذف الوحدة" aria-label="حذف الوحدة" @click="removeUnit(unit)">
                                    <Icon name="trash" class="w-4 h-4" />
                                </button>
                            </div>
                        </div>

                        <!-- ── Lessons ────────────────────────────────── -->
                        <div class="space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <h3 class="text-sm font-bold text-surface-700 dark:text-surface-200 flex items-center gap-2">
                                    <Icon name="video" class="w-4 h-4 text-primary-500" />
                                    <span>دروس الوحدة</span>
                                    <span class="badge-gray text-[10px]">{{ unit.lessons_count }}</span>
                                </h3>

                                <!-- تحديد/إضافة عدد دروس لهذه الوحدة مباشرة -->
                                <div class="flex items-center gap-2 bg-surface-50 dark:bg-surface-900/60 border border-surface-200 dark:border-surface-700/80 rounded-xl px-3 py-1.5">
                                    <label :for="`bulk-lessons-${unit.id}`" class="text-xs font-bold text-surface-600 dark:text-surface-300">
                                        عدد الدروس المراد إضافتها للوحدة:
                                    </label>
                                    <input
                                        :id="`bulk-lessons-${unit.id}`"
                                        v-model.number="unitBulkCount[unit.id]"
                                        type="number"
                                        min="1"
                                        max="20"
                                        class="input py-1 px-2 w-16 text-xs font-bold text-center"
                                    />
                                    <button
                                        type="button"
                                        class="btn-primary btn-sm text-xs py-1 px-3"
                                        :disabled="busy === `unit:${unit.id}:lesson`"
                                        @click="addBulkLessons(unit)"
                                    >
                                        <Icon name="plus" class="w-3.5 h-3.5" />
                                        <span>إضافة الدروس</span>
                                    </button>
                                </div>
                            </div>

                            <article
                                v-for="lesson in unit.lessons"
                                :key="lesson.id"
                                class="rounded-2xl border border-surface-200 dark:border-surface-700/70 p-3 sm:p-4 space-y-2"
                            >
                                <!-- Lesson Title ONLY (Curriculum Tree Index — Content Uploads live inside Group Workspace) -->
                                <div class="flex items-center gap-2">
                                    <span class="w-8 h-8 rounded-lg bg-surface-100 dark:bg-surface-800 text-surface-500 dark:text-white text-xs font-black flex items-center justify-center shrink-0">
                                        {{ lesson.order }}
                                    </span>
                                    <input
                                        v-model="lessonDrafts[lesson.id].title"
                                        type="text"
                                        minlength="3"
                                        maxlength="255"
                                        class="input py-1.5 text-sm font-bold flex-1 min-w-0"
                                        placeholder="عنوان الدرس"
                                        @keyup.enter="saveLessonTitle(lesson)"
                                        @blur="saveLessonTitle(lesson)"
                                    />
                                    <button v-if="!lesson.is_live_recording" type="button" class="btn-ghost btn-sm text-red-400 hover:bg-red-500/10 shrink-0" title="حذف الدرس" aria-label="حذف الدرس" @click="removeLesson(lesson)">
                                        <Icon name="trash" class="w-4 h-4" />
                                    </button>
                                </div>

                                <div class="flex flex-wrap items-center gap-2 pt-1">
                                    <span v-if="lesson.is_visible_to_students" class="badge-green text-[11px]">منشور للطلاب</span>
                                    <span v-else-if="lesson.is_published && lesson.publish_at" class="badge-amber text-[11px]">مجدول: {{ new Date(lesson.publish_at).toLocaleString('ar-EG') }}</span>
                                    <span v-else class="badge-gray text-[11px]">غير منشور للطلاب</span>
                                    <button type="button" class="btn-primary btn-sm text-xs" :disabled="busy === `lesson:${lesson.id}:publish`" @click="publishLesson(lesson, 'now')">نشر الدرس للطلاب</button>
                                    <input v-model="publishAt[lesson.id]" type="datetime-local" class="input py-1 px-2 text-xs w-auto" aria-label="موعد نشر الدرس" />
                                    <button type="button" class="btn-outline btn-sm text-xs" :disabled="!publishAt[lesson.id] || busy === `lesson:${lesson.id}:publish`" @click="publishLesson(lesson, 'schedule')">جدولة النشر</button>
                                    <button v-if="lesson.is_published" type="button" class="btn-ghost btn-sm text-xs text-red-500" :disabled="busy === `lesson:${lesson.id}:publish`" @click="publishLesson(lesson, 'unpublish')">إخفاء عن الطلاب</button>
                                </div>
                                <p v-if="firstError(`lesson:${lesson.id}`)" class="error-msg">{{ firstError(`lesson:${lesson.id}`) }}</p>
                            </article>

                            <!-- Add lesson -->
                            <div class="flex flex-wrap gap-2">
                                <input
                                    v-model="newLesson[unit.id]"
                                    type="text"
                                    minlength="3"
                                    maxlength="255"
                                    class="input flex-1 min-w-[200px] py-2 text-sm"
                                    placeholder="عنوان درس جديد"
                                    @keyup.enter="addLesson(unit)"
                                />
                                <button type="button" class="btn-outline btn-sm" :disabled="busy === `unit:${unit.id}:lesson`" @click="addLesson(unit)">
                                    <Icon name="plus" class="w-4 h-4" />
                                    <span>إضافة درس</span>
                                </button>
                            </div>
                            <p v-if="firstError(`unit:${unit.id}:lesson`)" class="error-msg">{{ firstError(`unit:${unit.id}:lesson`) }}</p>
                        </div>

                        <!-- ── Unit exam (Name ONLY in Academic Plan per client spec) ── -->
                        <div class="divider pt-4">
                            <div class="rounded-2xl border border-accent-500/30 bg-surface-900/50 px-4 py-3 flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <Icon name="certificate" class="w-5 h-5 text-accent-400 shrink-0" />
                                    <div>
                                        <span class="text-xs text-surface-400 block">اختبار الوحدة</span>
                                        <h3 class="text-sm font-black text-white">
                                            {{ unit.electronic_exam?.title || unit.paper_exam?.title || `اختبار ${unit.title}` }}
                                        </h3>
                                    </div>
                                </div>
                                <span class="text-xs text-accent-300 font-bold">
                                    يُضاف محتوى الاختبار والأسئلة من داخل «تفاصيل المجموعة»
                                </span>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <!-- ── Empty term ─────────────────────────────────────────── -->
            <div v-else-if="terms.length" class="card p-10 sm:p-14 text-center">
                <Icon name="courses" class="w-12 h-12 text-surface-300 dark:text-surface-700 mx-auto mb-4" />
                <h3 class="font-bold text-lg text-surface-800 dark:text-surface-100 mb-2">لا توجد وحدات في هذا الفصل بعد</h3>
                <p class="text-sm text-surface-400 max-w-md mx-auto">
                    اختر المادة والمرحلة والصف أعلاه، ثم اضغط على زر «+ إنشاء هيكل الفصل» لإضافة الوحدات والدروس.
                </p>
            </div>
        </div>
    </DashboardLayout>
</template>

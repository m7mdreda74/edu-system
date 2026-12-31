<script setup>
import { ref, computed, watch, nextTick, onMounted } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { Upload } from 'tus-js-client';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import Icon from '@/Components/Icon.vue';
import GradingPanel from '@/Components/Teacher/GradingPanel.vue';
import { formatTime12 } from '@/lib/money';
import { useConfirm } from '@/composables/useConfirm';
import { rememberTeacherGroup } from '@/composables/useTeacherGroupReturn';
import { uploadDirectToBlob, directUploadErrorMessage } from '@/lib/directBlobUpload';

const props = defineProps({
    group: { type: Object, required: true },
    studentsCount: { type: Number, default: 0 },
    groupPanels: {
        type: Object,
        default: () => ({ students: [], gradebook: [], liveSessions: [], announcements: [], assessments: [], worksheets: [], analytics: {} }),
    },
    allTeacherAppointments: { type: Array, default: () => [] },
    curriculum: {
        type: Object,
        default: () => ({
            terms: [],
            activeTermId: null,
            units: [],
            stats: { units: 0, lessons: 0, complete_lessons: 0, ready_exams: 0 },
            directUploads: {
                enabled: false,
                serverless: false,
                authorize_url: null,
                handle_url: '/api/blob-upload',
                max_bytes: 25 * 1024 * 1024,
                video_max_bytes: 512 * 1024 * 1024,
            },
            videoStreaming: {
                enabled: false,
                provider: null,
                max_bytes: 512 * 1024 * 1024,
                max_duration_seconds: 14400,
                authorize_url: null,
            },
        }),
    },
});

onMounted(() => {
    rememberTeacherGroup(props.group.id, props.group.name);
});

const { confirm } = useConfirm();

// ─── Active In-Group Section: 'overview' | 'content' ────────────────────────
const activeView = ref(['students','gradebook','live','analytics','announcements','assessments','content'].includes(new URLSearchParams(window.location.search).get('tab')) ? new URLSearchParams(window.location.search).get('tab') : 'overview');

// ─── In-Group Tabs: everything stays inside this group's details ──────────
const internalTabs = [
    { key: 'students', label: 'الطلاب' },
    { key: 'gradebook', label: 'سجل الدرجات' },
    { key: 'live', label: 'الحصص المباشرة' },
    { key: 'analytics', label: 'التحليلات' },
    { key: 'announcements', label: 'الإعلانات' },
    { key: 'assessments', label: 'التقييمات والاختبارات' },
];

function messageStudent(student) {
    router.post(route('chat.start'), {
        teaching_assignment_id: props.group.assignment_id,
        student_id: student.id,
    });
}

function formatPanelDate(value) {
    return value
        ? new Date(value).toLocaleString('ar-QA-u-nu-latn', { timeZone: 'Asia/Qatar', dateStyle: 'medium', timeStyle: 'short' })
        : '—';
}

// ═══════════════════════════════════════════════════════════════════════════
// INLINE GROUP SCHEDULE EDITOR (Color-Coded Weekly Timetable Grid)
// ═══════════════════════════════════════════════════════════════════════════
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

const HOURS = Array.from({ length: 16 }, (_, idx) => {
    const h = idx + 8;
    const start = `${String(h).padStart(2, '0')}:00`;
    const end = `${String(h + 1).padStart(2, '0')}:00`;
    const hour12 = h % 12 === 0 ? 12 : h % 12;
    const period = h < 12 ? 'ص' : 'م';
    return { hour: h, start, end, shortLabel: `${hour12} ${period}` };
});

function formatSlotDayTime(slot) {
    if (!slot) return '—';
    const dayName = DAY_NAMES[Number(slot.day_of_week)] ?? '';
    const start12 = slot.start_time ? formatTime12(String(slot.start_time).slice(0, 5)) : '';
    const end12 = slot.end_time ? formatTime12(String(slot.end_time).slice(0, 5)) : '';
    return end12 ? `${dayName} · ${start12} إلى ${end12}` : `${dayName} · ${start12}`;
}

const showScheduleEditor = ref(false);
const editSlots = ref([]);
const scheduleSaving = ref(false);
const scheduleError = ref('');
const currentGroupUid = computed(() => `group-${props.group.id}`);

function syncEditSlotsFromGroup() {
    editSlots.value = (props.group.schedules || [])
        .filter((s) => s.start_time && s.end_time)
        .map((s) => {
            const st = String(s.start_time).slice(0, 5);
            const en = String(s.end_time).slice(0, 5);
            return {
                key: `${s.day_of_week}-${st}`,
                day_of_week: Number(s.day_of_week),
                start_time: st,
                end_time: en,
            };
        });
}

function toggleScheduleEditor() {
    scheduleError.value = '';
    if (!showScheduleEditor.value) {
        syncEditSlotsFromGroup();
    }
    showScheduleEditor.value = !showScheduleEditor.value;
}

function getOccupiedByOther(dayOfWeek, hourStart, hourEnd) {
    for (const appt of props.allTeacherAppointments || []) {
        if (appt.uid === currentGroupUid.value) continue;
        for (const s of appt.schedules || []) {
            if (Number(s.day_of_week) !== Number(dayOfWeek)) continue;
            if (!s.start_time || !s.end_time) continue;
            if (s.start_time < hourEnd && s.end_time > hourStart) {
                return appt;
            }
        }
    }
    return null;
}

function isSlotSelected(dayValue, hourObj) {
    return editSlots.value.some(
        (s) => Number(s.day_of_week) === Number(dayValue) && s.start_time < hourObj.end && s.end_time > hourObj.start
    );
}

function toggleScheduleCell(dayValue, hourObj) {
    scheduleError.value = '';
    if (getOccupiedByOther(dayValue, hourObj.start, hourObj.end)) return;
    const key = `${dayValue}-${hourObj.start}`;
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

function cellMeta(occupied, isSelected) {
    if (isSelected) {
        return {
            classes: 'bg-primary-600 text-white ring-2 ring-inset ring-accent-400 font-black cursor-pointer',
            text: '✓ محدد',
            tooltip: 'موعد محدد لهذه المجموعة — اضغط للإلغاء',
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
        return { classes: 'bg-yellow-400 text-surface-950 font-black cursor-not-allowed', text: 'مجاني', tooltip: occupied.name };
    }
    if (occupied.type === 'private') {
        return { classes: 'bg-orange-500 text-white font-black cursor-not-allowed', text: 'برايفت', tooltip: occupied.name };
    }
    return { classes: 'bg-red-600 text-white font-black cursor-not-allowed', text: 'مجموعة', tooltip: `${occupied.name} (${occupied.subjectName})` };
}

function saveGroupSchedules() {
    scheduleError.value = '';
    if (!editSlots.value.length) {
        scheduleError.value = 'يرجى تحديد موعد واحد على الأقل من الجدول.';
        return;
    }
    scheduleSaving.value = true;
    router.post(
        route('teacher.teaching-schedule.groups.schedules.sync', props.group.id),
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
            onSuccess: () => {
                showScheduleEditor.value = false;
            },
            onError: (errors) => {
                scheduleError.value = Object.values(errors)[0] || 'تعذر حفظ المواعيد، تحقق من عدم وجود تعارض.';
            },
            onFinish: () => {
                scheduleSaving.value = false;
            },
        }
    );
}

// ═══════════════════════════════════════════════════════════════════════════
// IN-GROUP LESSON CONTENT UPLOADS (Video, Booklet, Periodic Homework, Quiz, Unit Exam)
// Moved from Academic Plan into Group Workspace per client Image 4!
// ═══════════════════════════════════════════════════════════════════════════
const VISIT = { preserveScroll: true, preserveState: true };
const busy = ref(null);
const rowErrors = ref({});
const expanded = ref({});
const editingVideo = ref({});
const unitDrafts = ref({});
const lessonDrafts = ref({});
const videoUploads = ref({});
const uploadRequests = ref({});
const publishAt = ref({});

function publishLesson(lesson, mode) {
    send('post', route('teacher.lessons.publish', lesson.id), { mode, publish_at: mode === 'schedule' ? publishAt.value[lesson.id] : null }, `lesson:${lesson.id}:publish`);
}

const terms = computed(() => props.curriculum?.terms || []);
const activeTermId = computed(() => props.curriculum?.activeTermId ?? null);
const units = computed(() => props.curriculum?.units || []);
const directUploads = computed(() => props.curriculum?.directUploads || { enabled: false, serverless: false, max_bytes: 25 * 1024 * 1024, video_max_bytes: 512 * 1024 * 1024 });
const videoStreaming = computed(() => props.curriculum?.videoStreaming || { enabled: false });

watch(units, (list) => {
    const nextUnits = {};
    const nextLessons = {};
    list.forEach((unit, idx) => {
        if (idx === 0 && Object.keys(expanded.value).length === 0) {
            expanded.value[unit.id] = true;
        }
        nextUnits[unit.id] = {
            paper_due_date: unit.paper_exam?.due_date ?? '',
            paper_max_score: unit.paper_exam?.max_score ?? '',
            paper_allow_late: unit.paper_exam?.allow_late_submission ?? true,
            paper_max_attempts: unit.paper_exam?.max_attempts ?? 1,
        };
        (unit.lessons || []).forEach((lesson) => {
            nextLessons[lesson.id] = {
                video_url: lesson.video_url ?? '',
                duration_seconds: lesson.duration_seconds ?? 0,
                due_date: lesson.homework?.due_date ?? '',
                max_score: lesson.homework?.max_score ?? '',
                allow_late_submission: lesson.homework?.allow_late_submission ?? true,
                max_attempts: lesson.homework?.max_attempts ?? 1,
            };
        });
    });
    unitDrafts.value = nextUnits;
    lessonDrafts.value = nextLessons;
}, { immediate: true });

function goToTerm(termId) {
    if (termId === activeTermId.value) return;
    router.get(route('teacher.groups.workspace', { groupId: props.group.id, term: termId }), {}, {
        ...VISIT,
        only: ['curriculum'],
    });
}

function send(method, url, data, key, options = {}) {
    const visit = {
        ...VISIT,
        forceFormData: options.forceFormData ?? false,
        onError: (errors) => { rowErrors.value[key] = errors; },
        onSuccess: () => { delete rowErrors.value[key]; options.onSuccess?.(); },
        onFinish: () => { busy.value = null; },
    };
    busy.value = key;
    method === 'delete' ? router.delete(url, visit) : router[method](url, data, visit);
}

function firstError(key) {
    const bag = rowErrors.value[key];
    return bag ? Object.values(bag)[0] : null;
}

function takeFile(event, key, maxBytes = directUploads.value.max_bytes, isVideo = false) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return null;
    if (maxBytes && file.size > maxBytes) {
        rowErrors.value[key] = {
            upload: isVideo ? 'حجم الفيديو يجب ألا يتجاوز 512 ميجابايت.' : 'حجم الملف يجب ألا يتجاوز 25 ميجابايت.',
        };
        return null;
    }
    return file;
}

function blockUnconfiguredServerlessUpload(key) {
    if (!directUploads.value.serverless || directUploads.value.enabled) return false;
    rowErrors.value[key] = { upload: 'اربط تخزين الملفات قبل الرفع على الإنتاج.' };
    return true;
}

function directUploadPath(kind, targetId, originalName) {
    const extension = (originalName.split('.').pop() || 'bin').toLowerCase().replace(/[^a-z0-9]/g, '');
    const nameWithoutExt = originalName.substring(0, originalName.lastIndexOf('.')) || originalName;
    let cleanName = nameWithoutExt.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-zA-Z0-9_-]+/g, '-').replace(/^-+|-+$/g, '').slice(-80);
    if (!cleanName) cleanName = `${kind}-${targetId}`;
    const nonce = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`;
    return `curriculum/${props.group.teacher_id || 't'}/${kind}/${targetId}/${nonce}-${cleanName}.${extension}`;
}

async function uploadDirect(kind, targetId, file, finalizeUrl, key, maxBytes = directUploads.value.max_bytes, onSuccess = null) {
    busy.value = key;
    delete rowErrors.value[key];
    try {
        const pathname = directUploadPath(kind, targetId, file.name);
        const blob = await uploadDirectToBlob({
            authorizeUrl: directUploads.value.authorize_url,
            handleUrl: directUploads.value.handle_url,
            authorizePayload: {
                kind,
                target_id: targetId,
                pathname,
                file_size: file.size,
            },
            file,
        });
        send('post', finalizeUrl, { blob_url: blob.url, blob_pathname: blob.pathname }, key, { onSuccess });
    } catch (error) {
        rowErrors.value[key] = {
            upload: directUploadErrorMessage(error),
        };
        busy.value = null;
    }
}

function openVideo(lesson) {
    editingVideo.value[lesson.id] = true;
    nextTick(() => document.getElementById(`ws-video-${lesson.id}`)?.focus());
}

function saveVideo(lesson) {
    const draft = lessonDrafts.value[lesson.id];
    send('put', route('teacher.lessons.update', lesson.id), {
        video_url: draft.video_url,
        duration_seconds: draft.duration_seconds === '' ? 0 : draft.duration_seconds,
    }, `lesson:${lesson.id}:video`, {
        onSuccess: () => { editingVideo.value[lesson.id] = false; },
    });
}

async function uploadVideo(lesson, event) {
    const file = takeFile(event, `lesson:${lesson.id}:video`, directUploads.value.video_max_bytes, true);
    if (!file) return;

    if (videoStreaming.value.enabled) {
        const key = `lesson:${lesson.id}:video`;
        busy.value = key;
        videoUploads.value[lesson.id] = { status: 'uploading', progress: 0 };
        try {
            const { data: auth } = await axios.post(videoStreaming.value.authorize_url, {
                lesson_id: lesson.id,
                file_size: file.size,
                file_name: file.name,
                mime_type: file.type || 'video/mp4',
                idempotency_key: globalThis.crypto?.randomUUID?.() ?? String(Date.now()),
            });
            if (auth.upload_url) {
                if (auth.protocol === 'tus') {
                    await new Promise((resolve, reject) => {
                        const up = new Upload(file, {
                            uploadUrl: auth.upload_url,
                            chunkSize: 50 * 1024 * 1024,
                            metadata: { filename: file.name, filetype: file.type || 'video/mp4' },
                            onProgress: (u, t) => { videoUploads.value[lesson.id] = { status: 'uploading', progress: Math.round((u / t) * 100) }; },
                            onError: reject,
                            onSuccess: resolve,
                        });
                        uploadRequests.value[lesson.id] = up;
                        up.start();
                    });
                } else {
                    const body = new FormData();
                    body.append('file', file, file.name);
                    await axios.post(auth.upload_url, body);
                }
            }
            router.reload({ ...VISIT, only: ['curriculum'] });
        } catch (err) {
            rowErrors.value[key] = { upload: err.response?.data?.message || 'تعذر رفع الفيديو.' };
        } finally {
            busy.value = null;
        }
        return;
    }

    if (directUploads.value.enabled) {
        await uploadDirect('video', lesson.id, file, route('teacher.lessons.video', lesson.id), `lesson:${lesson.id}:video`, directUploads.value.video_max_bytes, () => {
            editingVideo.value[lesson.id] = false;
        });
        return;
    }

    if (blockUnconfiguredServerlessUpload(`lesson:${lesson.id}:video`)) return;
    send('post', route('teacher.lessons.video', lesson.id), { video: file }, `lesson:${lesson.id}:video`, {
        forceFormData: true,
        onSuccess: () => { editingVideo.value[lesson.id] = false; },
    });
}

async function clearVideo(lesson) {
    const ok = await confirm({ title: 'إزالة الفيديو', message: 'سيتم إزالة رابط الفيديو من هذا الدرس.', confirmLabel: 'إزالة', variant: 'warning' });
    if (!ok) return;
    send('put', route('teacher.lessons.update', lesson.id), { video_url: '', duration_seconds: 0 }, `lesson:${lesson.id}:video`, {
        onSuccess: () => { editingVideo.value[lesson.id] = false; },
    });
}

async function uploadBooklet(lesson, event) {
    const file = takeFile(event, `lesson:${lesson.id}:booklet`);
    if (!file) return;
    if (directUploads.value.enabled) {
        await uploadDirect('booklet', lesson.id, file, route('teacher.lessons.booklet', lesson.id), `lesson:${lesson.id}:booklet`);
        return;
    }
    if (blockUnconfiguredServerlessUpload(`lesson:${lesson.id}:booklet`)) return;
    send('post', route('teacher.lessons.booklet', lesson.id), { booklet: file }, `lesson:${lesson.id}:booklet`, { forceFormData: true });
}

async function uploadHomework(lesson, event) {
    const file = takeFile(event, `lesson:${lesson.id}:homework`);
    if (!file) return;
    if (directUploads.value.enabled) {
        await uploadDirect('homework', lesson.id, file, route('teacher.lessons.homework', lesson.id), `lesson:${lesson.id}:homework`);
        return;
    }
    if (blockUnconfiguredServerlessUpload(`lesson:${lesson.id}:homework`)) return;
    send('post', route('teacher.lessons.homework', lesson.id), { file }, `lesson:${lesson.id}:homework`, { forceFormData: true });
}

function saveHomeworkField(lesson, payload) {
    send('post', route('teacher.lessons.homework', lesson.id), payload, `lesson:${lesson.id}:homework`);
}

function createLessonQuiz(unit, lesson) {
    send('post', route('teacher.quizzes.store', { unit: unit.id }), {
        title: `كويز: ${lesson.title}`,
        lesson_id: lesson.id,
        from_group: props.group.id,
        time_limit_minutes: 15,
        passing_score: 60,
        allow_late_submission: true,
        max_attempts: 3,
        is_active: false,
    }, `lesson:${lesson.id}:quiz`);
}

function createUnitQuiz(unit) {
    send('post', route('teacher.quizzes.store', { unit: unit.id }), {
        title: `اختبار ${unit.title}`,
        from_group: props.group.id,
        time_limit_minutes: 30,
        passing_score: 60,
        allow_late_submission: false,
        max_attempts: 1,
        is_active: false,
    }, `unit:${unit.id}:quiz`);
}

async function uploadPaperExam(unit, event) {
    const file = takeFile(event, `unit:${unit.id}:paper`);
    if (!file) return;
    if (directUploads.value.enabled) {
        await uploadDirect('exam', unit.id, file, route('teacher.units.paper-exam', unit.id), `unit:${unit.id}:paper`);
        return;
    }
    if (blockUnconfiguredServerlessUpload(`unit:${unit.id}:paper`)) return;
    send('post', route('teacher.units.paper-exam', unit.id), { file }, `unit:${unit.id}:paper`, { forceFormData: true });
}

function savePaperExamField(unit, payload) {
    send('post', route('teacher.units.paper-exam', unit.id), payload, `unit:${unit.id}:paper`);
}

async function removeSheet(sheet, title) {
    const ok = await confirm({ title, message: 'سيتم حذف هذا الملف نهائياً.', confirmLabel: 'حذف', variant: 'danger' });
    if (!ok) return;
    send('delete', route('teacher.worksheets.destroy', sheet.id), {}, `sheet:${sheet.id}`);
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
    const hours = Math.floor(minutes / 60);
    return hours > 0 ? `${hours}س ${minutes % 60}د` : `${minutes} دقيقة`;
}

const SLOT_HEAD = 'flex items-center gap-1.5 text-xs font-bold text-surface-300 mb-2';
const SLOT_BOX = 'rounded-xl border border-surface-200 dark:border-surface-700/70 bg-surface-50/70 dark:bg-surface-900/50 p-3 min-w-0';
const SLOT_EMPTY = 'w-full rounded-xl border-2 border-dashed border-surface-300 dark:border-surface-600 p-3 min-h-[76px] flex flex-col items-center justify-center gap-1 text-center cursor-pointer transition-colors hover:border-accent-500 hover:bg-accent-950/20';
</script>

<template>
    <Head :title="`تفاصيل المجموعة: ${group.name}`" />

    <DashboardLayout>
        <div class="space-y-6 pb-16">
            <!-- ── Header + Prominent Orange Back Button ── -->
            <header class="card p-6 space-y-5">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="space-y-2">
                        <div>
                            <Link :href="route('teacher.groups.index')" class="btn-back-orange">
                                <span>→</span>
                                <span>العودة إلى مجموعاتي</span>
                            </Link>
                        </div>
                        <div class="flex items-center gap-2 flex-wrap pt-1">
                            <span class="badge-primary text-xs font-black">تفاصيل المجموعة</span>
                            <span v-if="group.is_private" class="px-2.5 py-0.5 rounded-full text-xs font-black bg-orange-500 text-white">برايفت</span>
                            <span :class="group.is_active ? 'badge-green' : 'badge-gray'" class="text-xs">
                                {{ group.is_active ? 'نشطة' : 'متوقفة' }}
                            </span>
                        </div>
                        <h1 class="text-2xl sm:text-3xl font-black text-surface-900 dark:text-white">{{ group.name }}</h1>
                        <p class="text-sm text-surface-400">
                            {{ group.subject?.name }} · {{ group.grade?.name }} · {{ studentsCount }} / {{ group.capacity }} طالب
                        </p>
                    </div>
                </div>

                <!-- Navigation Tabs (NO بنك الأسئلة — All actions stay connected to this group!) -->
                <nav class="flex flex-wrap gap-2 border-t border-surface-100 pt-4 dark:border-surface-800">
                    <button
                        type="button"
                        class="btn-sm font-black"
                        :class="activeView === 'overview' ? 'btn-primary shadow-md' : 'btn-outline'"
                        @click="activeView = 'overview'"
                    >
                        نظرة عامة ومواعيد المجموعة
                    </button>
                    <button
                        type="button"
                        class="btn-sm font-black flex items-center gap-1.5"
                        :class="activeView === 'content' ? 'btn-primary shadow-md' : 'btn-outline'"
                        @click="activeView = 'content'"
                    >
                        <Icon name="video" class="w-4 h-4" />
                        <span>محتوى الدروس والاختبارات</span>
                    </button>
                    <button
                        v-for="tab in internalTabs"
                        :key="tab.key"
                        type="button"
                        class="btn-sm font-black"
                        :class="activeView === tab.key ? 'btn-primary shadow-md' : 'btn-outline'"
                        @click="activeView = tab.key"
                    >
                        {{ tab.label }}
                    </button>
                </nav>
            </header>

            <!-- ═════════════════════════════════════════════════════════════════ -->
            <!-- VIEW 1: نظرة عامة ومواعيد المجموعة (Overview + Inline Schedule Grid) -->
            <!-- ═════════════════════════════════════════════════════════════════ -->
            <template v-if="activeView === 'overview'">
                <section class="grid gap-4 lg:grid-cols-3">
                    <!-- Quick Actions (NO قائمة الطلاب in header, INCLUDES إعلانات المجموعة) -->
                    <article class="card p-5 space-y-4 lg:col-span-2">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-black text-lg text-surface-900 dark:text-white">إجراءات سريعة</h2>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <button
                                type="button"
                                class="rounded-2xl border border-surface-200 p-4 text-start hover:border-accent-500/60 dark:border-surface-700 bg-surface-900/40 transition-colors"
                                @click="activeView = 'content'"
                            >
                                <span class="flex items-center gap-2 font-black text-sm text-white">
                                    <Icon name="video" class="w-4 h-4 text-accent-400" />
                                    <span>محتوى الدروس والملفات</span>
                                </span>
                                <span class="mt-1.5 block text-xs text-surface-400">
                                    رفع فيديو الشرح، ملزمة الشرح، التقييم الدوري، الكويز، واختبار الوحدة من داخل المجموعة.
                                </span>
                            </button>

                            <button
                                type="button"
                                class="rounded-2xl border border-surface-200 p-4 text-start hover:border-accent-500/60 dark:border-surface-700 bg-surface-900/40 transition-colors"
                                @click="activeView = 'announcements'"
                            >
                                <span class="flex items-center gap-2 font-black text-sm text-white">
                                    <Icon name="chat" class="w-4 h-4 text-orange-400" />
                                    <span>إعلانات المجموعة</span>
                                </span>
                                <span class="mt-1.5 block text-xs text-surface-400">
                                    نشر التنبيهات والمواعيد الهامة وإرسال إشعارات مباشرة لطلاب المجموعة.
                                </span>
                            </button>

                            <button
                                type="button"
                                class="rounded-2xl border border-surface-200 p-4 text-start hover:border-accent-500/60 dark:border-surface-700 bg-surface-900/40 transition-colors"
                                @click="activeView = 'assessments'"
                            >
                                <span class="flex items-center gap-2 font-black text-sm text-white">
                                    <Icon name="assignment" class="w-4 h-4 text-primary-400" />
                                    <span>التقييمات والاختبارات</span>
                                </span>
                                <span class="mt-1.5 block text-xs text-surface-400">
                                    إنشاء وتصحيح التقييمات والاختبارات وتسليمات الطلاب داخل المجموعة.
                                </span>
                            </button>

                            <button
                                type="button"
                                class="rounded-2xl border border-surface-200 p-4 text-start hover:border-accent-500/60 dark:border-surface-700 bg-surface-900/40 transition-colors"
                                @click="activeView = 'live'"
                            >
                                <span class="flex items-center gap-2 font-black text-sm text-white">
                                    <Icon name="live" class="w-4 h-4 text-emerald-400" />
                                    <span>جدولة حصة مباشرة</span>
                                </span>
                                <span class="mt-1.5 block text-xs text-surface-400">
                                    إنشاء الحصة وبدء البث المباشر وربط التسجيل للطلاب.
                                </span>
                            </button>
                        </div>
                    </article>

                    <!-- Group Schedules Card (مواعيد المجموعة — Arabic Day Names + Inline Grid Button) -->
                    <article class="card p-5 space-y-4">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <h2 class="font-black text-lg text-surface-900 dark:text-white">مواعيد المجموعة</h2>
                            <button
                                type="button"
                                class="btn-primary btn-xs px-3 py-1.5 font-black flex items-center gap-1"
                                @click="toggleScheduleEditor"
                            >
                                <Icon name="edit" class="w-3.5 h-3.5" />
                                <span>{{ showScheduleEditor ? 'إغلاق الجدول' : 'تعديل مواعيد المجموعة' }}</span>
                            </button>
                        </div>

                        <div v-if="group.schedules?.length" class="space-y-2">
                            <div
                                v-for="(schedule, index) in group.schedules"
                                :key="index"
                                class="rounded-xl bg-surface-50 px-3.5 py-2.5 text-sm font-bold text-surface-900 dark:bg-surface-800 dark:text-white flex items-center gap-2"
                            >
                                <Icon name="clock" class="w-4 h-4 text-accent-400 shrink-0" />
                                <span>{{ formatSlotDayTime(schedule) }}</span>
                            </div>
                        </div>
                        <p v-else class="text-sm text-amber-300 font-bold">
                            لا توجد مواعيد أسبوعية مضافة بعد — اضغط «تعديل مواعيد المجموعة» لتحديدها من الجدول.
                        </p>
                    </article>
                </section>

                <!-- Inline Color-Coded Weekly Timetable Grid inside GroupWorkspace -->
                <section v-if="showScheduleEditor" class="card p-5 space-y-4 border-2 border-accent-500/40">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-black text-lg text-white">
                                جدول تعديل مواعيد: {{ group.name }}
                            </h3>
                            <p class="text-xs text-surface-400 mt-0.5">
                                المواعيد الحالية لهذه المجموعة مظللة بالأزرق — اضغط عليها لإلغائها أو اضغط على أي خانة خضراء (متاحة) لإضافة موعد جديد.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3 text-xs font-bold">
                            <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-emerald-600"></span> أخضر: متاح</span>
                            <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-yellow-400"></span> أصفر: مجاني</span>
                            <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-orange-500"></span> برتقالي: برايفت</span>
                            <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-red-600"></span> أحمر: مجموعة أخرى</span>
                            <span class="inline-flex items-center gap-1.5"><span class="w-3.5 h-3.5 rounded bg-primary-600 ring-2 ring-accent-400"></span> مواعيد هذه المجموعة</span>
                        </div>
                    </div>

                    <div class="overflow-x-auto pb-1">
                        <table class="w-full border-collapse text-center text-xs min-w-[960px] border border-surface-600 rounded-xl overflow-hidden">
                            <thead>
                                <tr class="bg-surface-800">
                                    <th class="sticky start-0 z-10 bg-surface-800 border border-surface-600 px-3 py-2.5 font-black text-white w-24">
                                        اليوم / الساعة
                                    </th>
                                    <th
                                        v-for="h in HOURS"
                                        :key="h.hour"
                                        class="border border-surface-600 px-1.5 py-2.5 font-black text-surface-100 whitespace-nowrap"
                                    >
                                        {{ h.shortLabel }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="day in DAYS_ORDER" :key="day.value">
                                    <td class="sticky start-0 z-10 bg-surface-800 border border-surface-600 px-3 py-2.5 font-black text-white whitespace-nowrap">
                                        {{ day.label }}
                                    </td>
                                    <td v-for="h in HOURS" :key="`${day.value}-${h.hour}`" class="p-0 border border-surface-600">
                                        <button
                                            type="button"
                                            class="w-full h-11 text-[11px] transition-all flex items-center justify-center px-1"
                                            :class="cellMeta(getOccupiedByOther(day.value, h.start, h.end), isSlotSelected(day.value, h)).classes"
                                            :title="cellMeta(getOccupiedByOther(day.value, h.start, h.end), isSlotSelected(day.value, h)).tooltip" aria-label="cellMeta(getOccupiedByOther(day.value, h.start, h.end), isSlotSelected(day.value, h)).tooltip"
                                            :disabled="Boolean(getOccupiedByOther(day.value, h.start, h.end))"
                                            @click="toggleScheduleCell(day.value, h)"
                                        >
                                            {{ cellMeta(getOccupiedByOther(day.value, h.start, h.end), isSlotSelected(day.value, h)).text }}
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="space-y-3 pt-2 border-t border-surface-800">
                        <div class="flex flex-wrap gap-2">
                            <span
                                v-for="s in editSlots"
                                :key="s.key"
                                class="inline-flex items-center gap-1.5 rounded-xl bg-primary-600 text-white px-3 py-1.5 text-xs font-bold"
                            >
                                <span>{{ formatSlotDayTime(s) }}</span>
                                <button type="button" class="text-white/80 hover:text-white font-black" @click="editSlots = editSlots.filter(x => x.key !== s.key)">×</button>
                            </span>
                        </div>

                        <div v-if="scheduleError" class="rounded-xl bg-red-500/15 border border-red-500/40 px-4 py-3 text-xs font-bold text-red-400">
                            ⚠️ {{ scheduleError }}
                        </div>

                        <div class="flex flex-wrap items-center gap-3">
                            <button
                                type="button"
                                class="px-6 py-2.5 rounded-xl bg-accent-500 hover:bg-accent-600 text-surface-950 font-black text-sm shadow-md disabled:opacity-50"
                                :disabled="scheduleSaving || !editSlots.length"
                                @click="saveGroupSchedules"
                            >
                                {{ scheduleSaving ? 'جارٍ الحفظ...' : 'حفظ مواعيد المجموعة' }}
                            </button>
                            <button type="button" class="btn-ghost btn-sm" @click="showScheduleEditor = false">إلغاء</button>
                        </div>
                    </div>
                </section>
            </template>

            <!-- ═════════════════════════════════════════════════════════════════ -->
            <!-- VIEW 2: محتوى الدروس والاختبارات (Full Uploads Inside the Group!)  -->
            <!-- ═════════════════════════════════════════════════════════════════ -->
            <section v-else-if="activeView === 'content'" class="space-y-5">
                <div class="card p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-black text-white flex items-center gap-2">
                                <Icon name="book" class="w-5 h-5 text-accent-400" />
                                <span>محتوى الدروس والاختبارات ({{ group.subject?.name }} — {{ group.grade?.name }})</span>
                            </h2>
                            <p class="text-xs text-surface-400 mt-1">
                                ارفع فيديو الشرح، ملزمة الشرح، التقييم الدوري، كويز الدرس، واختبار الوحدة مباشرة من داخل المجموعة دون الخروج منها.
                            </p>
                        </div>
                        <button type="button" class="btn-back-orange" @click="activeView = 'overview'">
                            <span>→</span>
                            <span>العودة لنظرة عامة للمجموعة</span>
                        </button>
                    </div>

                    <!-- Term Tabs -->
                    <div v-if="terms.length" class="flex gap-2 overflow-x-auto no-scrollbar pb-1">
                        <button
                            v-for="term in terms"
                            :key="term.id"
                            type="button"
                            class="shrink-0 rounded-xl border-2 px-4 py-2 text-start transition-all"
                            :class="term.id === activeTermId
                                ? 'border-accent-500 bg-accent-950/30 shadow-glow-accent'
                                : 'border-surface-700 hover:border-accent-400/60 bg-surface-900/40'"
                            @click="goToTerm(term.id)"
                        >
                            <span class="flex items-center gap-2">
                                <span class="text-sm font-bold text-white">{{ term.full_name }}</span>
                                <span v-if="term.is_current" class="badge-green text-[10px]">الحالي</span>
                            </span>
                            <span class="block text-xs mt-0.5 text-surface-300">
                                {{ term.units_count ? `${term.units_count} وحدة` : 'لا توجد وحدات' }}
                            </span>
                        </button>
                    </div>
                </div>

                <!-- Units Accordion with full Video / Booklet / Homework / Quiz / Unit Exam slots -->
                <div v-if="units.length" class="space-y-4">
                    <section v-for="unit in units" :key="unit.id" class="card overflow-hidden">
                        <button
                            type="button"
                            class="w-full p-4 flex items-center justify-between gap-3 text-start hover:bg-surface-800/40 transition-colors"
                            @click="expanded[unit.id] = !expanded[unit.id]"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <span class="w-10 h-10 rounded-xl bg-primary-950/70 text-primary-300 font-black flex items-center justify-center shrink-0">
                                    {{ unit.order }}
                                </span>
                                <div class="min-w-0">
                                    <h3 class="font-black text-base text-white truncate">{{ unit.title }}</h3>
                                    <p class="text-xs text-surface-400">{{ unit.lessons_count }} درس</p>
                                </div>
                            </div>
                            <Icon
                                name="arrowRight"
                                class="w-5 h-5 text-surface-300 shrink-0 transition-transform duration-200"
                                :class="expanded[unit.id] ? '-rotate-90' : 'rotate-90'"
                            />
                        </button>

                        <div v-if="expanded[unit.id]" class="border-t border-surface-800 p-4 space-y-5">
                            <!-- Lessons List -->
                            <div v-if="unit.lessons?.length" class="space-y-4">
                                <article
                                    v-for="lesson in unit.lessons"
                                    :key="lesson.id"
                                    class="rounded-2xl border border-surface-700/80 p-4 space-y-3 bg-surface-900/30"
                                >
                                    <div class="flex items-center gap-2">
                                        <span class="w-8 h-8 rounded-lg bg-surface-800 text-white text-xs font-black flex items-center justify-center shrink-0">
                                            {{ lesson.order }}
                                        </span>
                                        <h4 class="font-black text-base text-white">{{ lesson.title }}</h4>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2">
                                        <span v-if="lesson.is_visible_to_students" class="badge-green text-[11px]">منشور للطلاب</span>
                                        <span v-else-if="lesson.is_published && lesson.publish_at" class="badge-amber text-[11px]">مجدول: {{ new Date(lesson.publish_at).toLocaleString('ar-EG') }}</span>
                                        <span v-else class="badge-gray text-[11px]">غير منشور للطلاب</span>
                                        <button type="button" class="btn-primary btn-sm text-xs" :disabled="busy === `lesson:${lesson.id}:publish`" @click="publishLesson(lesson, 'now')">نشر الدرس للطلاب</button>
                                        <input v-model="publishAt[lesson.id]" type="datetime-local" class="input py-1 px-2 text-xs w-auto" aria-label="موعد نشر الدرس" />
                                        <button type="button" class="btn-outline btn-sm text-xs" :disabled="!publishAt[lesson.id] || busy === `lesson:${lesson.id}:publish`" @click="publishLesson(lesson, 'schedule')">جدولة النشر</button>
                                        <button v-if="lesson.is_published" type="button" class="btn-ghost btn-sm text-xs text-red-400" :disabled="busy === `lesson:${lesson.id}:publish`" @click="publishLesson(lesson, 'unpublish')">إخفاء عن الطلاب</button>
                                    </div>
                                    <p v-if="firstError(`lesson:${lesson.id}:publish`)" class="error-msg">{{ firstError(`lesson:${lesson.id}:publish`) }}</p>

                                    <!-- The 4 Upload Slots (فيديو الشرح / ملزمة الشرح / التقييم الدوري / كويز الدرس) -->
                                    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                                        <!-- 1. فيديو الشرح -->
                                        <div class="min-w-0">
                                            <div :class="SLOT_HEAD"><Icon name="video" class="w-4 h-4 text-primary-400" /><span>فيديو الشرح</span></div>

                                            <div v-if="editingVideo[lesson.id]" :class="SLOT_BOX">
                                                <input
                                                    :id="`ws-video-${lesson.id}`"
                                                    v-model="lessonDrafts[lesson.id].video_url"
                                                    type="url"
                                                    dir="ltr"
                                                    class="input py-1.5 text-xs"
                                                    placeholder="https://..."
                                                    @keyup.enter="saveVideo(lesson)"
                                                />
                                                <label class="btn-ghost btn-sm mt-2 cursor-pointer inline-flex w-full justify-center">
                                                    <input type="file" accept=".mp4,.webm,.mov,.m4v" class="hidden" @change="uploadVideo(lesson, $event)" />
                                                    <span>أو ارفع فيديو من الجهاز</span>
                                                </label>
                                                <input
                                                    v-model.number="lessonDrafts[lesson.id].duration_seconds"
                                                    type="number"
                                                    min="0"
                                                    class="input py-1.5 text-xs mt-2"
                                                    placeholder="المدة بالثواني"
                                                />
                                                <div class="flex gap-2 mt-2">
                                                    <button type="button" class="btn-primary btn-sm flex-1" :disabled="busy === `lesson:${lesson.id}:video`" @click="saveVideo(lesson)">حفظ</button>
                                                    <button type="button" class="btn-ghost btn-sm" @click="editingVideo[lesson.id] = false">إلغاء</button>
                                                </div>
                                            </div>

                                            <div v-else-if="lesson.has_video" :class="SLOT_BOX">
                                                <p v-if="lesson.has_uploaded_video" class="text-xs text-primary-300 truncate">فيديو مرفوع: {{ lesson.video_file_name }}</p>
                                                <a v-else :href="lesson.video_url" target="_blank" rel="noopener noreferrer" dir="ltr" class="block text-xs text-primary-300 hover:underline truncate">{{ lesson.video_url }}</a>
                                                <p class="text-xs text-surface-400 mt-1">{{ formatDuration(lesson.duration_seconds) }}</p>
                                                <div v-if="!lesson.is_live_recording" class="flex gap-1 mt-2">
                                                    <button type="button" class="btn-ghost btn-sm" @click="openVideo(lesson)">تعديل</button>
                                                    <button type="button" class="btn-ghost btn-sm text-red-400" @click="clearVideo(lesson)">إزالة</button>
                                                </div>
                                            </div>

                                            <div v-else :class="SLOT_EMPTY">
                                                <button type="button" class="flex flex-col items-center gap-1" @click="openVideo(lesson)">
                                                    <Icon name="plus" class="w-5 h-5 text-accent-400" />
                                                    <span class="text-xs font-bold text-white">أضف رابط الفيديو</span>
                                                </button>
                                                <label class="text-xs font-bold text-primary-300 cursor-pointer hover:underline">
                                                    <input type="file" accept=".mp4,.webm,.mov,.m4v" class="hidden" @change="uploadVideo(lesson, $event)" />
                                                    أو ارفع فيديو من الجهاز
                                                </label>
                                            </div>
                                            <p v-if="firstError(`lesson:${lesson.id}:video`)" class="error-msg">{{ firstError(`lesson:${lesson.id}:video`) }}</p>
                                        </div>

                                        <!-- 2. ملزمة الشرح -->
                                        <div class="min-w-0">
                                            <div :class="SLOT_HEAD"><Icon name="book" class="w-4 h-4 text-accent-400" /><span>ملزمة الشرح</span></div>

                                            <div v-if="lesson.has_booklet" :class="SLOT_BOX">
                                                <a :href="lesson.booklet_path" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 text-xs text-primary-300 hover:underline min-w-0">
                                                    <Icon name="download" class="w-3.5 h-3.5 shrink-0" />
                                                    <span class="truncate">{{ fileName(lesson.booklet_path) }}</span>
                                                </a>
                                                <label class="btn-ghost btn-sm mt-2 cursor-pointer inline-flex">
                                                    <input type="file" accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg" class="hidden" @change="uploadBooklet(lesson, $event)" />
                                                    <span>استبدال الملف</span>
                                                </label>
                                            </div>

                                            <label v-else :class="SLOT_EMPTY">
                                                <input type="file" accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg" class="hidden" @change="uploadBooklet(lesson, $event)" />
                                                <Icon name="plus" class="w-5 h-5 text-accent-400" />
                                                <span class="text-xs font-bold text-white">ارفع ملزمة الشرح</span>
                                            </label>
                                            <p v-if="firstError(`lesson:${lesson.id}:booklet`)" class="error-msg">{{ firstError(`lesson:${lesson.id}:booklet`) }}</p>
                                        </div>

                                        <!-- 3. التقييم الدوري -->
                                        <div class="min-w-0">
                                            <div :class="SLOT_HEAD"><Icon name="attachment" class="w-4 h-4 text-emerald-400" /><span>التقييم الدوري</span></div>

                                            <div v-if="lesson.homework" :class="SLOT_BOX">
                                                <a :href="lesson.homework.file_path" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 text-xs text-primary-300 hover:underline min-w-0">
                                                    <Icon name="download" class="w-3.5 h-3.5 shrink-0" />
                                                    <span class="truncate">{{ fileName(lesson.homework.file_path) }}</span>
                                                </a>
                                                <div class="grid grid-cols-2 gap-1.5 mt-2">
                                                    <input v-model="lessonDrafts[lesson.id].due_date" type="date" class="input py-1 text-xs" @change="saveHomeworkField(lesson, { due_date: lessonDrafts[lesson.id].due_date })" />
                                                    <input v-model="lessonDrafts[lesson.id].max_score" type="number" min="1" max="1000" class="input py-1 text-xs" placeholder="الدرجة" @change="saveHomeworkField(lesson, { max_score: lessonDrafts[lesson.id].max_score })" />
                                                </div>
                                                <div class="flex gap-1 mt-2">
                                                    <label class="btn-ghost btn-sm cursor-pointer inline-flex">
                                                        <input type="file" accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg" class="hidden" @change="uploadHomework(lesson, $event)" />
                                                        <span>استبدال</span>
                                                    </label>
                                                    <button type="button" class="btn-ghost btn-sm text-red-400" @click="removeSheet(lesson.homework, 'حذف تقييم هذا الدرس؟')">حذف</button>
                                                </div>
                                            </div>

                                            <label v-else :class="SLOT_EMPTY">
                                                <input type="file" accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg" class="hidden" @change="uploadHomework(lesson, $event)" />
                                                <Icon name="plus" class="w-5 h-5 text-accent-400" />
                                                <span class="text-xs font-bold text-white">ارفع التقييم الدوري</span>
                                            </label>
                                            <p v-if="firstError(`lesson:${lesson.id}:homework`)" class="error-msg">{{ firstError(`lesson:${lesson.id}:homework`) }}</p>
                                        </div>

                                        <!-- 4. كويز الدرس -->
                                        <div class="min-w-0">
                                            <div :class="SLOT_HEAD"><Icon name="calculator" class="w-4 h-4 text-orange-400" /><span>كويز الدرس</span></div>

                                            <div v-if="lesson.quiz" :class="SLOT_BOX">
                                                <h5 class="text-xs font-black text-white truncate">{{ lesson.quiz.title }}</h5>
                                                <p class="text-xs text-surface-400 mt-1">{{ lesson.quiz.questions_count }} سؤال · {{ lesson.quiz.is_ready ? 'جاهز' : 'مسودة' }}</p>
                                                <Link :href="route('teacher.quizzes.edit', { quiz: lesson.quiz.id, from_group: group.id })" class="btn-primary btn-sm w-full mt-2 text-xs py-1">
                                                    {{ lesson.quiz.questions_count ? 'تعديل الأسئلة' : 'إضافة أسئلة' }}
                                                </Link>
                                            </div>

                                            <button v-else type="button" :class="SLOT_EMPTY" @click="createLessonQuiz(unit, lesson)">
                                                <Icon name="plus" class="w-5 h-5 text-accent-400" />
                                                <span class="text-xs font-bold text-white">أنشئ كويز للدرس</span>
                                            </button>
                                        </div>
                                    </div>
                                </article>
                            </div>
                            <p v-else class="text-sm text-surface-400">
                                لا توجد دروس مضافة في هذه الوحدة بعد — أضف الدروس من «الخطة الأكاديمية».
                            </p>

                            <!-- Unit Exam (Electronic + Paper) inside Group Workspace -->
                            <div class="pt-4 border-t border-surface-800">
                                <h4 class="text-sm font-black text-white flex items-center gap-2 mb-3">
                                    <Icon name="certificate" class="w-4 h-4 text-accent-400" />
                                    <span>اختبار الوحدة: {{ unit.title }}</span>
                                </h4>
                                <div class="grid md:grid-cols-2 gap-3">
                                    <!-- Electronic Exam -->
                                    <div class="min-w-0">
                                        <div :class="SLOT_HEAD"><Icon name="calculator" class="w-4 h-4 text-primary-400" /><span>النموذج الإلكتروني</span></div>
                                        <div v-if="unit.electronic_exam" :class="SLOT_BOX">
                                            <h5 class="text-sm font-black text-white">{{ unit.electronic_exam.title }}</h5>
                                            <p class="text-xs text-surface-400 mt-1">
                                                {{ unit.electronic_exam.questions_count }} سؤال · {{ unit.electronic_exam.is_ready ? 'جاهز للطلاب' : 'غير مفعّل بعد' }}
                                            </p>
                                            <Link :href="route('teacher.quizzes.edit', { quiz: unit.electronic_exam.id, from_group: group.id })" class="btn-primary btn-sm w-full mt-3">
                                                {{ unit.electronic_exam.questions_count ? 'تعديل الأسئلة والإعدادات' : 'أضف الأسئلة' }}
                                            </Link>
                                        </div>
                                        <button v-else type="button" :class="SLOT_EMPTY" @click="createUnitQuiz(unit)">
                                            <Icon name="plus" class="w-5 h-5 text-accent-400" />
                                            <span class="text-xs font-bold text-white">أنشئ الاختبار الإلكتروني للوحدة</span>
                                        </button>
                                    </div>

                                    <!-- Paper Exam -->
                                    <div class="min-w-0">
                                        <div :class="SLOT_HEAD"><Icon name="file" class="w-4 h-4 text-accent-400" /><span>النموذج الورقي</span></div>
                                        <div v-if="unit.paper_exam" :class="SLOT_BOX">
                                            <a :href="unit.paper_exam.file_path" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 text-xs text-primary-300 hover:underline min-w-0">
                                                <Icon name="download" class="w-3.5 h-3.5 shrink-0" />
                                                <span class="truncate">{{ fileName(unit.paper_exam.file_path) }}</span>
                                            </a>
                                            <div class="grid grid-cols-2 gap-2 mt-2">
                                                <input v-model="unitDrafts[unit.id].paper_due_date" type="date" class="input py-1 text-xs" @change="savePaperExamField(unit, { due_date: unitDrafts[unit.id].paper_due_date })" />
                                                <input v-model="unitDrafts[unit.id].paper_max_score" type="number" min="1" max="1000" class="input py-1 text-xs" placeholder="الدرجة" @change="savePaperExamField(unit, { max_score: unitDrafts[unit.id].paper_max_score })" />
                                            </div>
                                            <div class="flex gap-1 mt-2">
                                                <label class="btn-ghost btn-sm cursor-pointer inline-flex">
                                                    <input type="file" accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg" class="hidden" @change="uploadPaperExam(unit, $event)" />
                                                    <span>استبدال</span>
                                                </label>
                                                <button type="button" class="btn-ghost btn-sm text-red-400" @click="removeSheet(unit.paper_exam, 'حذف النموذج الورقي لهذه الوحدة؟')">حذف</button>
                                            </div>
                                        </div>
                                        <label v-else :class="SLOT_EMPTY">
                                            <input type="file" accept=".pdf,.doc,.docx,.odt,.ppt,.pptx,.zip,.png,.jpg,.jpeg" class="hidden" @change="uploadPaperExam(unit, $event)" />
                                            <Icon name="plus" class="w-5 h-5 text-accent-400" />
                                            <span class="text-xs font-bold text-white">ارفع النموذج الورقي لاختبار الوحدة</span>
                                        </label>
                                        <p v-if="firstError(`unit:${unit.id}:paper`)" class="error-msg">{{ firstError(`unit:${unit.id}:paper`) }}</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>

                <div v-else class="card p-10 text-center space-y-3">
                    <Icon name="book" class="w-12 h-12 text-surface-400 mx-auto opacity-70" />
                    <h3 class="font-black text-lg text-white">لا توجد وحدات في فهرس المنهج لهذا الفصل بعد</h3>
                    <p class="text-sm text-surface-400">أنشئ شجرة الوحدات والدروس من «الخطة الأكاديمية»، وستظهر هنا تلقائياً لرفع الفيديوهات والملازم والاختبارات.</p>
                    <Link :href="route('teacher.curriculum', { assignment: group.assignment_id, selected: 1, from_group: group.id })" class="btn-primary btn-sm inline-flex">
                        فتح الخطة الأكاديمية (فهرس المنهج)
                    </Link>
                </div>
            </section>

            <!-- ═══ In-Group Panels: only this group's data, no general tabs ═══ -->
            <section v-if="activeView === 'students'" class="card p-5 space-y-4">
                <h2 class="font-black text-lg text-surface-900 dark:text-white">طلاب {{ group.name }}</h2>
                <div v-if="groupPanels.students.length" class="divide-y divide-surface-100 dark:divide-surface-800">
                    <div v-for="student in groupPanels.students" :key="student.id" class="flex items-center justify-between gap-3 py-3">
                        <span class="font-bold text-surface-900 dark:text-white min-w-0 truncate">{{ student.name }}</span>
                        <span class="text-xs text-surface-400 min-w-0 truncate" dir="ltr">{{ student.email }}</span>
                        <button type="button" class="btn-primary btn-sm shrink-0" @click="messageStudent(student)">مراسلة مباشرة</button>
                    </div>
                </div>
                <p v-else class="text-sm text-surface-400">لا يوجد طلاب في هذه المجموعة بعد.</p>
            </section>

            <section v-else-if="activeView === 'gradebook'" class="card p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-black text-lg text-surface-900 dark:text-white">دفتر درجات {{ group.name }}</h2>
                    <a :href="route('teacher.gradebook.export', { assignment: group.assignment_id })" class="btn-outline btn-sm font-bold">تصدير CSV / Excel</a>
                </div>
                <div v-if="groupPanels.gradebook.length" class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-surface-400 text-xs">
                            <th class="text-start p-2">الطالب</th><th class="text-start p-2">التقييم</th>
                            <th class="text-start p-2">النوع</th><th class="text-start p-2">الدرجة</th><th class="text-start p-2">الحالة</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="row in groupPanels.gradebook" :key="row.id" class="border-t border-surface-100 dark:border-surface-800">
                                <td class="p-2 font-bold text-surface-900 dark:text-white">{{ row.student?.name }}</td>
                                <td class="p-2">{{ row.title }}</td>
                                <td class="p-2">{{ row.kind_label }}</td>
                                <td class="p-2">{{ row.earned ?? '—' }} / {{ row.maximum ?? '—' }}</td>
                                <td class="p-2">{{ row.status === 'graded' ? 'تم التصحيح' : 'بانتظار التصحيح' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-else class="text-sm text-surface-400">لا توجد درجات لطلاب هذه المجموعة بعد.</p>
            </section>

            <section v-else-if="activeView === 'live'" class="card p-5 space-y-4">
                <h2 class="font-black text-lg text-surface-900 dark:text-white">الحصص المباشرة — {{ group.name }}</h2>
                <div v-if="groupPanels.liveSessions.length" class="divide-y divide-surface-100 dark:divide-surface-800">
                    <div v-for="session in groupPanels.liveSessions" :key="session.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div>
                            <div class="font-bold text-surface-900 dark:text-white">{{ session.title }}</div>
                            <div class="text-xs text-surface-400">{{ formatPanelDate(session.scheduled_at) }} بتوقيت قطر</div>
                        </div>
                        <a v-if="session.can_enter" :href="route('live-sessions.room', session.id)" target="_blank" rel="noopener noreferrer" class="btn-primary btn-sm font-black">دخول الحصة</a>
                        <button v-else type="button" disabled class="btn-sm bg-surface-100 dark:bg-surface-800 text-surface-400 cursor-not-allowed border border-surface-200 dark:border-surface-700">
                            {{ session.entry_state === 'before' ? 'يُفتح في موعد الحصة' : 'انتهت نافذة الدخول' }}
                        </button>
                    </div>
                </div>
                <p v-else class="text-sm text-surface-400">لا توجد حصص مباشرة لهذه المجموعة بعد.</p>
            </section>

            <section v-else-if="activeView === 'analytics'" class="card p-5 space-y-4">
                <h2 class="font-black text-lg text-surface-900 dark:text-white">تحليلات {{ group.name }}</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4"><div class="text-2xl font-black">{{ groupPanels.analytics.students ?? 0 }}</div><div class="text-xs text-surface-400">طالب</div></div>
                    <div class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4"><div class="text-2xl font-black">{{ groupPanels.analytics.live_sessions ?? 0 }}</div><div class="text-xs text-surface-400">حصة مباشرة</div></div>
                    <div class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4"><div class="text-2xl font-black">{{ groupPanels.analytics.graded ?? 0 }}</div><div class="text-xs text-surface-400">تقييم تم تصحيحه</div></div>
                    <div class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4"><div class="text-2xl font-black">{{ groupPanels.analytics.needs_grading ?? 0 }}</div><div class="text-xs text-surface-400">بانتظار التصحيح</div></div>
                </div>
            </section>

            <section v-else-if="activeView === 'announcements'" class="card p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-black text-lg text-surface-900 dark:text-white">إعلانات {{ group.name }}</h2>
                    <Link :href="route('teacher.announcements', { from_group: group.id, group_id: group.id })" class="btn-outline btn-sm font-bold">نشر إعلان جديد</Link>
                </div>
                <div v-if="groupPanels.announcements.length" class="space-y-3">
                    <article v-for="item in groupPanels.announcements" :key="item.id" class="rounded-2xl border border-surface-200 dark:border-surface-700 p-4">
                        <div class="font-black text-surface-900 dark:text-white">{{ item.title }}</div>
                        <p class="text-sm text-surface-500 mt-1">{{ item.body }}</p>
                        <div class="text-xs text-surface-400 mt-2">{{ formatPanelDate(item.published_at) }}</div>
                    </article>
                </div>
                <p v-else class="text-sm text-surface-400">لا توجد إعلانات لهذه المجموعة بعد.</p>
            </section>

            <!-- كل ما يخص التقييمات والاختبارات هنا: إنشاء + تسليمات + تصحيح + سجل نتائج -->
            <section v-else-if="activeView === 'assessments'" class="card p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-black text-lg text-surface-900 dark:text-white">التقييمات والاختبارات — {{ group.name }}</h2>
                    <div class="flex flex-wrap gap-2">
                        <Link :href="route('teacher.assessments.index', { group_id: group.id, from_group: group.id })" class="btn-primary btn-sm font-bold">إنشاء / إدارة التقييمات</Link>
                    </div>
                </div>
                <GradingPanel :group-id="group.id" />
            </section>

        </div>
    </DashboardLayout>
</template>

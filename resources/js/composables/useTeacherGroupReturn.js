import { computed, onMounted, ref } from 'vue';

const LAST_GROUP_ID_KEY = 'teacher_last_group_id';
const LAST_GROUP_NAME_KEY = 'teacher_last_group_name';

export function rememberTeacherGroup(groupId, groupName = '') {
    if (typeof window === 'undefined' || !groupId) return;
    try {
        window.sessionStorage.setItem(LAST_GROUP_ID_KEY, String(groupId));
        if (groupName) {
            window.sessionStorage.setItem(LAST_GROUP_NAME_KEY, String(groupName));
        }
    } catch {
        // Ignore storage restrictions
    }
}

export function useTeacherGroupReturn(options = {}) {
    const {
        explicitGroupId = null,
        fallbackToSession = false,
        defaultHref = () => route('teacher.dashboard'),
        defaultLabel = 'العودة إلى لوحة المعلم',
        tab = null,
        groupLabel = null,
    } = options;

    const queryGroupId = ref(null);
    const sessionGroupId = ref(null);
    const sessionGroupName = ref('');

    function syncFromBrowser() {
        if (typeof window === 'undefined') return;
        const params = new URLSearchParams(window.location.search);
        const fromQuery = params.get('from_group') || params.get('group_id') || params.get('group');
        queryGroupId.value = fromQuery && /^\d+$/.test(fromQuery) ? Number(fromQuery) : null;

        try {
            const storedId = window.sessionStorage.getItem(LAST_GROUP_ID_KEY);
            sessionGroupId.value = storedId && /^\d+$/.test(storedId) ? Number(storedId) : null;
            sessionGroupName.value = window.sessionStorage.getItem(LAST_GROUP_NAME_KEY) || '';
        } catch {
            sessionGroupId.value = null;
            sessionGroupName.value = '';
        }
    }

    // Run immediately (client-side) and onMounted
    syncFromBrowser();
    onMounted(syncFromBrowser);

    const targetGroupId = computed(() => {
        const explicit = typeof explicitGroupId === 'function' ? explicitGroupId() : explicitGroupId;
        if (explicit) return Number(explicit);
        if (queryGroupId.value) return queryGroupId.value;
        if (fallbackToSession && sessionGroupId.value) return sessionGroupId.value;
        return null;
    });

    const backHref = computed(() => {
        if (targetGroupId.value) {
            return route('teacher.groups.workspace', tab ? { groupId: targetGroupId.value, tab } : { groupId: targetGroupId.value });
        }
        return typeof defaultHref === 'function' ? defaultHref() : defaultHref;
    });

    const backLabel = computed(() => {
        if (targetGroupId.value) {
            return groupLabel || 'العودة لتفاصيل المجموعة';
        }
        return defaultLabel;
    });

    return {
        targetGroupId,
        sessionGroupName,
        backHref,
        backLabel,
    };
}

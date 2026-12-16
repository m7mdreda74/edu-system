import { watch } from 'vue';

/**
 * Clear a field's validation error as soon as the user edits that field,
 * instead of leaving the stale message up until the next submit.
 * Usage: useClearErrorsOnInput(form) right after useForm(...).
 */
export function useClearErrorsOnInput(form) {
    watch(
        () => ({ ...form.data() }),
        (next, prev) => {
            if (!prev) return;
            for (const key of Object.keys(next)) {
                if (next[key] !== prev[key] && form.errors?.[key]) {
                    form.clearErrors(key);
                }
            }
        },
    );
}

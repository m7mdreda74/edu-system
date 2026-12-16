<script setup>
import { computed } from 'vue';

const props = defineProps({
    message: {
        type: String,
    },
    // Field id this error belongs to; renders id="<for>-error" so the
    // input can point at it with aria-describedby (see TextInput).
    for: {
        type: String,
        default: undefined,
    },
    id: {
        type: String,
        default: undefined,
    },
});

const errorId = computed(() => props.id ?? (props.for ? `${props.for}-error` : undefined));
</script>

<template>
    <div v-show="message">
        <p :id="errorId" class="text-sm text-red-600 dark:text-red-400" role="alert">
            {{ message }}
        </p>
    </div>
</template>

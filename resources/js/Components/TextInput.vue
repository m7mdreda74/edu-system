<script setup>
import { computed, onMounted, ref, useAttrs } from 'vue';

const model = defineModel({
    type: String,
    required: true,
});

const props = defineProps({
    // Validation message for this field; wires aria-invalid +
    // aria-describedby="<id>-error" (matching InputError's id convention).
    error: {
        type: String,
        default: '',
    },
});

const attrs = useAttrs();
const input = ref(null);

const describedBy = computed(() => {
    if (attrs['aria-describedby']) return attrs['aria-describedby'];
    return props.error && attrs.id ? `${attrs.id}-error` : undefined;
});

onMounted(() => {
    if (input.value.hasAttribute('autofocus')) {
        input.value.focus();
    }
});

defineExpose({ focus: () => input.value.focus() });
</script>

<template>
    <input
        class="input"
        v-model="model"
        ref="input"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="describedBy"
    />
</template>

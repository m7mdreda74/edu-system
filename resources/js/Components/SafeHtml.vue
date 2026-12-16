<script setup>
import { computed } from 'vue';
import { sanitizeHtml } from '@/lib/sanitizeHtml';

/**
 * The only sanctioned way to render authored rich text (question text,
 * model answers, announcements…). Sanitizes through the allowlist in
 * lib/sanitizeHtml.js before it ever reaches v-html.
 *
 * Usage: <SafeHtml :html="question.question_text" class="prose …" />
 * Renders a <div> by default; pass tag="span" for inline contexts.
 */
const props = defineProps({
    html: { type: String, default: '' },
    tag: { type: String, default: 'div' },
});

const clean = computed(() => sanitizeHtml(props.html));
</script>

<template>
    <component :is="tag" v-html="clean" />
</template>

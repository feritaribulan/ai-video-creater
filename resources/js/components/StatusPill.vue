<script setup>
import { computed } from 'vue';
import { STAGES } from '../meta';

const props = defineProps({ status: String, progress: Number });
const tone = computed(() => ({
    done: 'bg-emerald-500/15 text-emerald-300',
    failed: 'bg-red-500/15 text-red-300',
}[props.status] || 'bg-sky-500/15 text-sky-300'));
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium" :class="tone">
        <span v-if="!['done', 'failed'].includes(status)" class="h-1.5 w-1.5 animate-pulse rounded-full bg-current" />
        {{ STAGES[status] || status }}<template v-if="!['done', 'failed'].includes(status)"> · %{{ progress }}</template>
    </span>
</template>

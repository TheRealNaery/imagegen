<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import type { GenerationStatus } from '@/types';

const props = defineProps<{
    status: GenerationStatus;
    label: string;
}>();

const tone = computed(() => {
    switch (props.status) {
        case 'succeeded':
            return 'border-success/40 text-success';
        case 'failed':
            return 'border-destructive/40 text-destructive dark:text-destructive-foreground';
        default:
            return 'border-primary/40 text-primary';
    }
});
</script>

<template>
    <Badge variant="outline" :class="tone">
        <span
            v-if="
                status === 'pending' ||
                status === 'queued' ||
                status === 'processing'
            "
            class="size-1.5 animate-pulse rounded-full bg-primary"
            aria-hidden="true"
        />
        <span
            v-else
            class="size-1.5 rounded-full"
            :class="
                status === 'succeeded'
                    ? 'bg-success'
                    : 'bg-destructive dark:bg-destructive-foreground'
            "
            aria-hidden="true"
        />
        {{ label }}
    </Badge>
</template>

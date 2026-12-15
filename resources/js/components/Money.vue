<script setup lang="ts">
import { computed } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { Money } from '@/types';

const props = defineProps<{
    amount: Money;
}>();

// "-0.112505000" reads as "-$0.112505000", like the display value.
const exact = computed(() =>
    props.amount.usd.startsWith('-')
        ? `-$${props.amount.usd.slice(1)}`
        : `$${props.amount.usd}`,
);
</script>

<template>
    <Tooltip>
        <TooltipTrigger as-child>
            <span
                class="cursor-help tabular-nums underline decoration-dotted decoration-1 underline-offset-4"
                tabindex="0"
                >{{ amount.display }}</span
            >
        </TooltipTrigger>
        <TooltipContent>
            <span class="tabular-nums">Exactly {{ exact }}</span>
        </TooltipContent>
    </Tooltip>
</template>

<script setup lang="ts">
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { Money } from '@/types';

defineProps<{
    amount: Money;
}>();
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
            <span class="tabular-nums">Exactly ${{ amount.usd }}</span>
        </TooltipContent>
    </Tooltip>
</template>

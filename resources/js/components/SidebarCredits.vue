<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Wallet } from '@lucide/vue';
import { computed } from 'vue';
import { index } from '@/routes/credits';

const page = usePage();
const credits = computed(() => page.props.credits);
</script>

<template>
    <Link
        v-if="credits"
        :href="index()"
        class="mx-2 grid gap-0.5 rounded-lg border bg-background p-3 text-sm transition-colors group-data-[collapsible=icon]:hidden hover:bg-accent"
    >
        <span class="flex items-center gap-2 text-xs text-muted-foreground">
            <Wallet class="size-3.5" /> Available
        </span>
        <span
            class="text-lg font-semibold text-primary tabular-nums"
            :title="`Exactly $${credits.available.usd}`"
        >
            {{ credits.available.display }}
        </span>
        <span
            v-if="credits.held.usd !== '0.000000000'"
            class="text-xs text-muted-foreground tabular-nums"
            >{{ credits.held.display }} held by images in progress</span
        >
    </Link>
</template>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import type { Paginated } from '@/types';

defineProps<{
    page: Paginated<unknown>;
}>();
</script>

<template>
    <nav
        v-if="page.meta.last_page > 1"
        class="flex items-center justify-between gap-4 text-sm text-muted-foreground"
        aria-label="Pagination"
    >
        <span class="tabular-nums">
            {{ page.meta.from }}–{{ page.meta.to }} of {{ page.meta.total }}
        </span>
        <div class="flex gap-2">
            <Button
                variant="outline"
                size="sm"
                :disabled="!page.links.prev"
                as-child
            >
                <Link
                    v-if="page.links.prev"
                    :href="page.links.prev"
                    preserve-scroll
                >
                    <ChevronLeft /> Newer
                </Link>
                <span v-else><ChevronLeft /> Newer</span>
            </Button>
            <Button
                variant="outline"
                size="sm"
                :disabled="!page.links.next"
                as-child
            >
                <Link
                    v-if="page.links.next"
                    :href="page.links.next"
                    preserve-scroll
                >
                    Older <ChevronRight />
                </Link>
                <span v-else>Older <ChevronRight /></span>
            </Button>
        </div>
    </nav>
</template>

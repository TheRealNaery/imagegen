<script setup lang="ts">
import { ImageOff, Link2 } from '@lucide/vue';
import { computed } from 'vue';
import Money from '@/components/Money.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { Card } from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { dateTime, timeAgo } from '@/lib/format';
import type { Generation } from '@/types';

const props = defineProps<{
    generation: Generation;
}>();

const usageRows = computed(() => {
    const usage = props.generation.usage;

    if (!usage) {
        return [];
    }

    return [
        ['Prompt text', usage.input_text_tokens],
        ['Reference images', usage.input_image_tokens],
        ['Image output', usage.output_tokens],
        ['Reasoning', usage.reasoning_tokens],
    ] as const;
});
</script>

<template>
    <Card class="gap-0 overflow-hidden py-0">
        <div
            class="relative flex aspect-square items-center justify-center bg-muted"
        >
            <a
                v-if="generation.image_url"
                :href="generation.image_url"
                target="_blank"
                rel="noopener noreferrer"
                class="size-full"
            >
                <img
                    :src="generation.image_url"
                    :alt="generation.prompt"
                    loading="lazy"
                    class="size-full object-contain"
                />
            </a>
            <div
                v-else-if="generation.in_flight"
                class="flex flex-col items-center gap-2 text-sm text-muted-foreground"
                role="status"
            >
                <Spinner class="size-6 text-primary" />
                <span>{{ generation.status_label }}…</span>
            </div>
            <div
                v-else-if="generation.image_expired"
                class="flex max-w-[16rem] flex-col items-center gap-2 px-4 text-center text-sm text-muted-foreground"
            >
                <ImageOff class="size-6" />
                <span
                    >Image link expired. Pixelforge keeps images for 24
                    hours.</span
                >
            </div>
            <div
                v-else
                class="flex flex-col items-center gap-2 text-sm text-muted-foreground"
            >
                <ImageOff class="size-6" />
                <span>No image</span>
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4">
            <div class="flex items-center justify-between gap-2">
                <StatusBadge
                    :status="generation.status"
                    :label="generation.status_label"
                />
                <time
                    class="text-xs text-muted-foreground"
                    :datetime="generation.created_at"
                    :title="dateTime(generation.created_at)"
                    >{{ timeAgo(generation.created_at) }}</time
                >
            </div>

            <p class="line-clamp-3 text-sm" :title="generation.prompt">
                {{ generation.prompt }}
            </p>

            <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
                {{ generation.size_label }} · {{ generation.quality_label }}
                <template v-if="generation.reference_images.length">
                    · <Link2 class="size-3" />
                    {{ generation.reference_images.length }}
                    {{
                        generation.reference_images.length === 1
                            ? 'reference'
                            : 'references'
                    }}
                </template>
            </p>

            <dl class="mt-auto grid gap-1 text-sm">
                <div
                    v-if="generation.in_flight"
                    class="flex justify-between gap-2"
                >
                    <dt class="text-muted-foreground">Holding</dt>
                    <dd>up to <Money :amount="generation.estimate.max" /></dd>
                </div>
                <div
                    v-else-if="generation.status === 'failed'"
                    class="flex justify-between gap-2"
                >
                    <dt class="text-muted-foreground">Charged</dt>
                    <dd>Nothing: failed images are free</dd>
                </div>
                <template v-else-if="generation.charge">
                    <div class="flex justify-between gap-2">
                        <dt class="text-muted-foreground">Charged</dt>
                        <dd class="font-medium">
                            <Money :amount="generation.charge" />
                        </dd>
                    </div>
                    <div
                        class="flex justify-between gap-2 text-xs text-muted-foreground"
                    >
                        <dt>Estimate</dt>
                        <dd>
                            <Money :amount="generation.estimate.min" /> –
                            <Money :amount="generation.estimate.max" />
                        </dd>
                    </div>
                </template>
            </dl>

            <p
                v-if="generation.error_message"
                class="text-sm text-destructive dark:text-destructive-foreground"
            >
                {{ generation.error_message }}
            </p>

            <details v-if="usageRows.length" class="text-xs">
                <summary
                    class="cursor-pointer text-muted-foreground hover:text-foreground"
                >
                    Tokens used
                </summary>
                <dl class="mt-2 grid gap-1">
                    <div
                        v-for="[label, count] in usageRows"
                        :key="label"
                        class="flex justify-between gap-2"
                    >
                        <dt class="text-muted-foreground">{{ label }}</dt>
                        <dd class="tabular-nums">
                            {{ count.toLocaleString() }}
                        </dd>
                    </div>
                </dl>
            </details>
        </div>
    </Card>
</template>

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { store } from '@/routes/credits';
import type { Option } from '@/types';

defineProps<{
    packs: Option<number>[];
}>();

const buying = ref<number | null>(null);

function buy(pack: number): void {
    router.post(
        store.url(),
        { pack },
        {
            preserveScroll: true,
            onStart: () => (buying.value = pack),
            onFinish: () => (buying.value = null),
        },
    );
}
</script>

<template>
    <div class="flex flex-wrap gap-2">
        <Button
            v-for="pack in packs"
            :key="pack.value"
            variant="spark"
            size="sm"
            :disabled="buying !== null"
            @click="buy(pack.value)"
        >
            {{ buying === pack.value ? 'Adding…' : `Add ${pack.label}` }}
        </Button>
    </div>
</template>

<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <!-- Imagegen's mark: a picture frame with a spark in its corner. -->
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 40 40"
        :class="className"
        v-bind="$attrs"
    >
        <path
            fill="currentColor"
            fill-rule="evenodd"
            clip-rule="evenodd"
            d="M6 8a4 4 0 0 1 4-4h13v4H10v22.17l7.59-7.59a2 2 0 0 1 2.82 0L25 27.17l2.59-2.59a2 2 0 0 1 2.82 0L32 26.17V19h4v13a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4V8Zm4.83 24H32v-.17l-3-3-2.59 2.59a2 2 0 0 1-2.82 0L19 26.83 13.83 32h-3Z"
        />
        <path
            fill="currentColor"
            d="M31 2.5c.4 2.9 1.6 4.1 4.5 4.5-2.9.4-4.1 1.6-4.5 4.5-.4-2.9-1.6-4.1-4.5-4.5 2.9-.4 4.1-1.6 4.5-4.5Z"
        />
        <circle fill="currentColor" cx="16" cy="15" r="3" />
    </svg>
</template>

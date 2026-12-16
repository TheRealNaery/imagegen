<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { ImageUp } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { store as uploadRoute } from '@/routes/references';
import type { ReferenceUpload } from '@/types';

/*
 * Uploads a reference image and hands back its signed link, which the form then uses like
 * a pasted URL. Beyond the brief's URL field; the server can switch it off.
 */
const props = defineProps<{
    disabled?: boolean;
    maxMegabytes: number;
}>();

const emit = defineEmits<{
    uploaded: [upload: ReferenceUpload, name: string];
}>();

// The formats the server re-saves. Never SVG, which can carry scripts.
const ACCEPTED = 'image/jpeg,image/png,image/webp';

const uploader = useHttp<{ image: File | null }, ReferenceUpload>({
    image: null,
});
const picker = ref<HTMLInputElement | null>(null);
const uploadingName = ref<string | null>(null);
const problem = ref<string | null>(null);

const percent = computed(() => uploader.progress?.percentage ?? 0);
const message = computed(
    () => uploader.errors.image ?? problem.value ?? undefined,
);

function choose(): void {
    picker.value?.click();
}

function failureMessage(status: number, body: unknown): string {
    if (status === 413) {
        return `Images must be ${props.maxMegabytes} MB or smaller.`;
    }

    if (status === 429) {
        return "That's a lot of uploads in a minute. Wait a moment, then try again.";
    }

    const message = (body as { message?: string } | null)?.message;

    return typeof message === 'string' && message !== ''
        ? message
        : 'The upload failed. Try again.';
}

function upload(file: File | undefined): void {
    if (!file || props.disabled || uploader.processing) {
        return;
    }

    uploader.clearErrors();
    problem.value = null;

    // The server checks too; this only saves sending a file it will refuse.
    if (file.size > props.maxMegabytes * 1024 * 1024) {
        problem.value = `Images must be ${props.maxMegabytes} MB or smaller.`;

        return;
    }

    uploadingName.value = file.name;
    uploader.image = file;
    uploader
        .post(uploadRoute.url(), {
            onSuccess: (upload) => emit('uploaded', upload, file.name),
            onHttpException: (response) => {
                problem.value = failureMessage(response.status, response.data);
            },
            onNetworkError: () => {
                problem.value =
                    'The upload failed. Check your connection and try again.';
            },
            onFinish: () => {
                uploadingName.value = null;
                uploader.image = null;

                if (picker.value) {
                    picker.value.value = '';
                }
            },
        })
        .catch(() => {
            // The callbacks above already told the user.
        });
}

function picked(event: Event): void {
    upload((event.target as HTMLInputElement).files?.[0]);
}

defineExpose({ upload });
</script>

<template>
    <div class="grid gap-2">
        <div class="flex flex-wrap gap-2">
            <slot />
            <input
                ref="picker"
                type="file"
                :accept="ACCEPTED"
                class="sr-only"
                tabindex="-1"
                aria-hidden="true"
                @change="picked"
            />
            <Button
                type="button"
                variant="outline"
                size="sm"
                class="w-fit"
                :disabled="disabled || uploader.processing"
                @click="choose"
            >
                <Spinner v-if="uploader.processing" />
                <ImageUp v-else />
                Upload an image
            </Button>
        </div>
        <p
            v-if="uploadingName"
            class="truncate text-sm text-muted-foreground"
            aria-live="polite"
        >
            Uploading {{ uploadingName }}… {{ percent }}%
        </p>
        <p class="text-xs text-muted-foreground">
            JPG, PNG or WebP up to {{ maxMegabytes }} MB, or drop one here.
            Uploads are kept for 24 hours.
        </p>
        <InputError :message="message" />
    </div>
</template>

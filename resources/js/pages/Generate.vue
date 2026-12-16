<script setup lang="ts">
import { Head, useForm, useHttp, usePage, usePoll } from '@inertiajs/vue3';
import { Plus, Sparkles, X } from '@lucide/vue';
import { useDebounceFn } from '@vueuse/core';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import AlertError from '@/components/AlertError.vue';
import CreditPacks from '@/components/CreditPacks.vue';
import GenerationCard from '@/components/GenerationCard.vue';
import InputError from '@/components/InputError.vue';
import Money from '@/components/Money.vue';
import ReferenceUploader from '@/components/ReferenceUploader.vue';
import SimplePagination from '@/components/SimplePagination.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { characterCount, tokenRange } from '@/lib/format';
import { dashboard } from '@/routes';
import { estimate as estimateRoute, store } from '@/routes/generations';
import type {
    Estimate,
    Generation,
    Option,
    Paginated,
    ReferenceUpload,
    TokenUsage,
} from '@/types';

const props = defineProps<{
    generations: Paginated<Generation>;
    options: {
        sizes: Option[];
        qualities: Option[];
        max_prompt_characters: number;
        max_reference_images: number;
        uploads_enabled: boolean;
        max_upload_megabytes: number;
    };
    packs: Option<number>[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Generate', href: dashboard() }],
    },
});

const page = usePage();
const credits = computed(() => page.props.credits);

type GenerationInput = {
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
};

const form = useForm<GenerationInput>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});

const characters = computed(() => characterCount(form.prompt));
const tooLong = computed(
    () => characters.value > props.options.max_prompt_characters,
);
const references = computed(() =>
    form.reference_images.map((url) => url.trim()).filter((url) => url !== ''),
);

const canAddReference = computed(
    () => form.reference_images.length < props.options.max_reference_images,
);

// Bound from script: vue-tsc mis-reads a static attribute value containing "//".
const REFERENCE_PLACEHOLDER = 'https://example.com/style.png';

/** Positions of the reference URL inputs: 0, 1, ... */
const referenceSlots = computed(() =>
    form.reference_images.map((_, index) => index),
);

function addReference(): void {
    if (canAddReference.value) {
        form.reference_images.push('');
        const added = form.reference_images.length - 1;
        void nextTick(() =>
            document.getElementById(`reference-${added}`)?.focus(),
        );
    }
}

function removeReference(index: number): void {
    form.reference_images.splice(index, 1);
}

// Uploaded images become signed links in the same list as pasted URLs, so pricing and
// submitting treat them alike. The file names are only for showing them.
const uploadedNames = ref<Record<string, string>>({});
const uploader = ref<InstanceType<typeof ReferenceUploader> | null>(null);
const canUpload = computed(
    () => props.options.uploads_enabled && canAddReference.value,
);

function referenceUploaded(upload: ReferenceUpload, name: string): void {
    uploadedNames.value[upload.url] = name;
    form.reference_images.push(upload.url);
}

// Counted, because dragging over a child fires dragleave on the parent.
const dragDepth = ref(0);

function dragEnter(event: DragEvent): void {
    if (canUpload.value && event.dataTransfer?.types.includes('Files')) {
        dragDepth.value++;
    }
}

function dragLeave(): void {
    dragDepth.value = Math.max(0, dragDepth.value - 1);
}

function dropped(event: DragEvent): void {
    dragDepth.value = 0;
    uploader.value?.upload(event.dataTransfer?.files[0]);
}

// The estimate comes from the server, so the price shown is worked out by the same code
// that will charge it. It updates as the user types, cancelling any request in flight.
const estimator = useHttp<GenerationInput, Estimate>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});
const estimate = ref<Estimate | null>(null);
const estimateProblem = ref<string | null>(null);

function refreshEstimate(): void {
    estimator.cancel();
    estimator.prompt = form.prompt;
    estimator.size = form.size;
    estimator.quality = form.quality;
    estimator.reference_images = references.value;

    estimator
        .post(estimateRoute.url(), {
            onSuccess: (data) => {
                estimate.value = data;
                estimateProblem.value = null;
            },
            onError: () => {
                estimateProblem.value =
                    'Fix the highlighted fields to see the price.';
            },
            onHttpException: (response) => {
                const body = response.data as { message?: string } | null;
                estimate.value = null;
                estimateProblem.value =
                    body?.message ??
                    'The price could not be worked out right now.';
            },
        })
        .catch(() => {
            // Cancelled or failed: the callbacks above already told the user.
        });
}

const refreshEstimateSoon = useDebounceFn(refreshEstimate, 300);

watch(
    () => [
        form.prompt,
        form.size,
        form.quality,
        references.value.join('\n'),
        credits.value?.available.usd,
    ],
    () => refreshEstimateSoon(),
);

function referenceError(index: number): string | undefined {
    const key = `reference_images.${index}`;

    return (
        (form.errors as Record<string, string | undefined>)[key] ??
        (estimator.errors as Record<string, string | undefined>)[key]
    );
}

// Problems that are about the whole request, not one field.
const submitErrors = computed(() =>
    [
        (form.errors as Record<string, string | undefined>).credits,
        (form.errors as Record<string, string | undefined>).pricing,
    ].filter((error): error is string => !!error),
);

const canSubmit = computed(
    () =>
        characters.value > 0 &&
        !tooLong.value &&
        estimate.value !== null &&
        estimate.value.affordable &&
        estimateProblem.value === null &&
        !form.processing,
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        reference_images: references.value,
    })).post(store.url(), { preserveScroll: true });
}

const tokenRows = computed(() => {
    if (!estimate.value) {
        return [];
    }

    const { min, max } = estimate.value.tokens;
    const rows: [string, keyof TokenUsage][] = [
        ['Prompt text', 'input_text_tokens'],
        ['Reference images', 'input_image_tokens'],
        ['Image output', 'output_tokens'],
        ['Reasoning', 'reasoning_tokens'],
    ];

    return rows.map(([label, key]) => ({
        label,
        tokens: tokenRange(min[key], max[key]),
        rate: estimate.value!.rates[key],
    }));
});

// Live status: while anything on this page is in flight, reload just the history and the
// balance every 2.5 seconds. Webhooks update the database; this only reads it.
const anyInFlight = computed(() =>
    props.generations.data.some((generation) => generation.in_flight),
);
const poll = usePoll(
    2500,
    { only: ['generations', 'credits'] },
    { autoStart: false },
);

watch(anyInFlight, (inFlight) => (inFlight ? poll.start() : poll.stop()));

onMounted(() => {
    refreshEstimate();

    if (anyInFlight.value) {
        poll.start();
    }
});
</script>

<template>
    <Head title="Generate" />

    <div class="flex flex-col gap-8 p-4 lg:p-6">
        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <Card>
                <CardHeader>
                    <CardTitle class="text-xl">Generate an image</CardTitle>
                    <CardDescription>
                        You pay Pixelforge's cost plus 25%. The most it could
                        cost is held while it runs; when it finishes you are
                        charged the actual amount. Failed images are free.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-6" @submit.prevent="submit">
                        <div class="grid gap-2">
                            <div class="flex items-baseline justify-between">
                                <Label for="prompt">Prompt</Label>
                                <span
                                    class="text-xs tabular-nums"
                                    :class="
                                        tooLong
                                            ? 'text-destructive dark:text-destructive-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    >{{ characters.toLocaleString() }} /
                                    {{
                                        options.max_prompt_characters.toLocaleString()
                                    }}</span
                                >
                            </div>
                            <Textarea
                                id="prompt"
                                v-model="form.prompt"
                                rows="4"
                                placeholder="A lighthouse on a cliff at dawn, oil painting"
                                :aria-invalid="!!form.errors.prompt || tooLong"
                                class="min-h-28"
                            />
                            <InputError :message="form.errors.prompt" />
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2 [&>*]:min-w-0">
                            <div class="grid content-start gap-2">
                                <Label for="size">Size</Label>
                                <Select v-model="form.size">
                                    <SelectTrigger id="size" class="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="size in options.sizes"
                                            :key="size.value"
                                            :value="size.value"
                                        >
                                            {{ size.label }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <p class="text-xs text-muted-foreground">
                                    {{ form.size.replace('x', ' × ') }} pixels
                                </p>
                                <InputError :message="form.errors.size" />
                            </div>
                            <div class="grid content-start gap-2">
                                <Label for="quality">Quality</Label>
                                <Select v-model="form.quality">
                                    <SelectTrigger id="quality" class="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="quality in options.qualities"
                                            :key="quality.value"
                                            :value="quality.value"
                                        >
                                            {{ quality.label }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError :message="form.errors.quality" />
                            </div>
                        </div>

                        <div
                            class="grid gap-2 rounded-lg transition-[outline-color]"
                            :class="
                                dragDepth > 0
                                    ? 'outline-2 outline-offset-4 outline-primary outline-dashed'
                                    : 'outline-transparent'
                            "
                            @dragenter="dragEnter"
                            @dragleave="dragLeave"
                            @dragover.prevent="() => {}"
                            @drop.prevent="dropped"
                        >
                            <div class="flex items-baseline justify-between">
                                <Label>Reference images</Label>
                                <span class="text-xs text-muted-foreground"
                                    >Optional, up to
                                    {{ options.max_reference_images }}
                                    {{
                                        options.uploads_enabled
                                            ? 'images'
                                            : 'image URLs'
                                    }}</span
                                >
                            </div>
                            <div
                                v-for="index in referenceSlots"
                                :key="index"
                                class="grid gap-1"
                            >
                                <div
                                    v-if="
                                        uploadedNames[
                                            form.reference_images[index]
                                        ]
                                    "
                                    class="flex items-center gap-3 rounded-md border py-1.5 pr-1 pl-1.5"
                                >
                                    <img
                                        :src="form.reference_images[index]"
                                        alt=""
                                        class="size-10 shrink-0 rounded bg-muted object-cover"
                                    />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm">
                                            {{
                                                uploadedNames[
                                                    form.reference_images[index]
                                                ]
                                            }}
                                        </p>
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            Uploaded · the link works for 24
                                            hours
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        :aria-label="`Remove reference image ${index + 1}`"
                                        @click="removeReference(index)"
                                    >
                                        <X />
                                    </Button>
                                </div>
                                <div v-else class="flex gap-2">
                                    <Input
                                        :id="`reference-${index}`"
                                        v-model="form.reference_images[index]"
                                        type="url"
                                        inputmode="url"
                                        :placeholder="REFERENCE_PLACEHOLDER"
                                        :aria-label="`Reference image ${index + 1}`"
                                        :aria-invalid="!!referenceError(index)"
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        :aria-label="`Remove reference image ${index + 1}`"
                                        @click="removeReference(index)"
                                    >
                                        <X />
                                    </Button>
                                </div>
                                <InputError :message="referenceError(index)" />
                            </div>
                            <InputError
                                :message="form.errors.reference_images"
                            />
                            <ReferenceUploader
                                v-if="options.uploads_enabled"
                                ref="uploader"
                                :disabled="!canAddReference"
                                :max-megabytes="options.max_upload_megabytes"
                                @uploaded="referenceUploaded"
                            >
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="w-fit"
                                    :disabled="!canAddReference"
                                    @click="addReference"
                                >
                                    <Plus /> Add an image URL
                                </Button>
                            </ReferenceUploader>
                            <Button
                                v-else-if="canAddReference"
                                type="button"
                                variant="outline"
                                size="sm"
                                class="w-fit"
                                @click="addReference"
                            >
                                <Plus /> Add a reference image
                            </Button>
                        </div>

                        <AlertError
                            v-if="submitErrors.length"
                            :errors="submitErrors"
                            title="Not sent"
                        />

                        <Button
                            type="submit"
                            variant="spark"
                            size="lg"
                            class="w-full sm:w-fit"
                            :disabled="!canSubmit"
                        >
                            <Spinner v-if="form.processing" />
                            <Sparkles v-else />
                            Generate<template v-if="estimate">
                                · up to {{ estimate.max.display }}</template
                            >
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <Card class="lg:sticky lg:top-4" aria-live="polite">
                <CardHeader>
                    <CardTitle>Price before you generate</CardTitle>
                    <CardDescription>
                        Text and reasoning tokens are only known afterwards, so
                        this is a range.
                    </CardDescription>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <p
                        v-if="estimateProblem"
                        class="text-sm text-muted-foreground"
                    >
                        {{ estimateProblem }}
                    </p>
                    <template v-else-if="estimate">
                        <div
                            class="flex items-baseline gap-2 text-2xl font-semibold"
                            :class="{ 'opacity-60': estimator.processing }"
                        >
                            <Money :amount="estimate.min" />
                            <span class="text-base text-muted-foreground"
                                >to</span
                            >
                            <Money :amount="estimate.max" />
                        </div>

                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="text-left text-xs text-muted-foreground"
                                >
                                    <th class="pb-1 font-normal">Tokens</th>
                                    <th class="pb-1 text-right font-normal">
                                        Count
                                    </th>
                                    <th class="pb-1 text-right font-normal">
                                        $ / 1M
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in tokenRows" :key="row.label">
                                    <td class="py-0.5">{{ row.label }}</td>
                                    <td class="py-0.5 text-right tabular-nums">
                                        {{ row.tokens }}
                                    </td>
                                    <td
                                        class="py-0.5 text-right text-muted-foreground tabular-nums"
                                    >
                                        {{ row.rate }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="text-xs text-muted-foreground">
                            Pixelforge's cost at these rates, plus 25%.
                        </p>

                        <div
                            v-if="!estimate.affordable"
                            class="grid gap-3 rounded-lg border border-spark-edge/40 bg-spark/10 p-3"
                        >
                            <p class="text-sm">
                                This could cost up to
                                <Money :amount="estimate.max" />, but you have
                                <Money :amount="estimate.available" />
                                available. Add test credits to continue.
                            </p>
                            <CreditPacks :packs="packs" />
                        </div>
                    </template>
                    <p
                        v-else
                        class="flex items-center gap-2 text-sm text-muted-foreground"
                    >
                        <Spinner /> Working out the price…
                    </p>

                    <dl v-if="credits" class="grid gap-1 border-t pt-4 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">Available</dt>
                            <dd class="font-medium">
                                <Money :amount="credits.available" />
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">
                                Held by images in progress
                            </dt>
                            <dd><Money :amount="credits.held" /></dd>
                        </div>
                    </dl>
                </CardContent>
            </Card>
        </div>

        <section class="grid gap-4" aria-labelledby="history-heading">
            <div class="flex items-baseline justify-between gap-4">
                <h2 id="history-heading" class="text-lg font-semibold">
                    Your images
                </h2>
                <span
                    v-if="anyInFlight"
                    class="flex items-center gap-2 text-xs text-muted-foreground"
                >
                    <span
                        class="size-1.5 animate-pulse rounded-full bg-primary"
                    />
                    Updating live
                </span>
            </div>

            <p
                v-if="generations.data.length === 0"
                class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground"
            >
                Nothing yet. Your images, their status and what each one cost
                will appear here.
            </p>
            <div
                v-else
                class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
            >
                <GenerationCard
                    v-for="generation in generations.data"
                    :key="generation.id"
                    :generation="generation"
                />
            </div>

            <SimplePagination :page="generations" />
        </section>
    </div>
</template>

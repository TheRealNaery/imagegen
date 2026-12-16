<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Button } from '@/components/ui/button';
import { dashboard, home, login } from '@/routes';

const props = defineProps<{
    status: number;
}>();

const messages: Record<number, { title: string; text: string }> = {
    403: {
        title: "You can't open this page",
        text: "It needs a permission your account doesn't have. Everything else is still yours to use.",
    },
    404: {
        title: 'Page not found',
        text: "This address doesn't match any page. Check the link, or start again from the app.",
    },
    429: {
        title: 'Too many requests',
        text: 'Wait a minute, then try again.',
    },
    500: {
        title: 'Something went wrong',
        text: "The error has been logged. Try again in a moment; if it keeps happening, it's on us.",
    },
    503: {
        title: 'Back in a moment',
        text: 'Imagegen is being updated. Try again in a minute.',
    },
};

const message = computed(() => messages[props.status] ?? messages[500]);
</script>

<template>
    <Head :title="message.title" />

    <div class="flex min-h-screen flex-col bg-background text-foreground">
        <header class="mx-auto flex w-full max-w-5xl items-center p-6">
            <Link :href="home()" class="flex items-center gap-2 font-semibold">
                <span
                    class="flex size-8 items-center justify-center rounded-md bg-primary text-primary-foreground"
                >
                    <AppLogoIcon class="size-5 fill-current" />
                </span>
                {{ $page.props.name }}
            </Link>
        </header>

        <main
            class="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center gap-6 p-6"
        >
            <p class="text-sm font-medium text-muted-foreground">
                Error {{ status }}
            </p>
            <div class="grid max-w-xl gap-3">
                <h1 class="text-4xl leading-tight font-semibold text-primary">
                    {{ message.title }}
                </h1>
                <p class="text-lg text-muted-foreground">{{ message.text }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <Button v-if="$page.props.auth?.user" as-child>
                    <Link :href="dashboard()">Go to Generate</Link>
                </Button>
                <template v-else>
                    <Button as-child>
                        <Link :href="home()">Home</Link>
                    </Button>
                    <Button variant="outline" as-child>
                        <Link :href="login()">Log in</Link>
                    </Button>
                </template>
            </div>
        </main>
    </div>
</template>

<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Radio, Receipt, ShieldCheck } from '@lucide/vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Button } from '@/components/ui/button';
import { dashboard, login, register } from '@/routes';

const points = [
    {
        icon: Receipt,
        title: 'Priced to the nanodollar',
        text: 'See the price range before you generate. You pay what Pixelforge charged plus 25%, worked out exactly, and failed images are free.',
    },
    {
        icon: Radio,
        title: 'Live status',
        text: 'Signed webhooks move each image from queued to done, with polling as a safety net when a webhook is late or lost.',
    },
    {
        icon: ShieldCheck,
        title: 'Charged once',
        text: 'Duplicate and out-of-order events, retries and timeouts can never charge you twice or lose an image.',
    },
];
</script>

<template>
    <Head title="Welcome" />

    <div class="flex min-h-screen flex-col bg-background text-foreground">
        <header
            class="mx-auto flex w-full max-w-5xl items-center justify-between p-6"
        >
            <span class="flex items-center gap-2 font-semibold">
                <span
                    class="flex size-8 items-center justify-center rounded-md bg-primary text-primary-foreground"
                >
                    <AppLogoIcon class="size-5 fill-current" />
                </span>
                {{ $page.props.name }}
            </span>
            <nav class="flex items-center gap-2">
                <Button v-if="$page.props.auth.user" as-child>
                    <Link :href="dashboard()">Open the app</Link>
                </Button>
                <template v-else>
                    <Button variant="ghost" as-child>
                        <Link :href="login()">Log in</Link>
                    </Button>
                    <Button variant="outline" as-child>
                        <Link :href="register()">Create an account</Link>
                    </Button>
                </template>
            </nav>
        </header>

        <main
            class="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center gap-12 p-6"
        >
            <div class="grid max-w-2xl gap-4">
                <h1
                    class="text-4xl font-semibold tracking-tight text-balance sm:text-5xl"
                >
                    Images from a prompt, priced exactly.
                </h1>
                <p class="text-lg text-muted-foreground">
                    Describe an image, see what it could cost, and watch it
                    arrive. Built on the Pixelforge API.
                </p>
                <div>
                    <Button variant="spark" size="lg" as-child>
                        <Link
                            :href="
                                $page.props.auth.user ? dashboard() : register()
                            "
                        >
                            Start generating
                        </Link>
                    </Button>
                </div>
            </div>

            <ul class="grid gap-6 sm:grid-cols-3">
                <li
                    v-for="point in points"
                    :key="point.title"
                    class="grid gap-2"
                >
                    <component :is="point.icon" class="size-5 text-primary" />
                    <h2 class="font-medium">{{ point.title }}</h2>
                    <p class="text-sm text-muted-foreground">
                        {{ point.text }}
                    </p>
                </li>
            </ul>
        </main>
    </div>
</template>

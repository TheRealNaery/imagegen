<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Link2Off,
    Lock,
    LogOut,
    MailX,
    RotateCw,
    SearchX,
    Timer,
    TriangleAlert,
    UserX,
    Wrench,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { dashboard, home, login, logout } from '@/routes';
import { notice as verificationNotice } from '@/routes/verification';

const props = defineProps<{
    status: number;
    // Set when a 403 is not about who may see the page: an expired signed link (an
    // uploaded image's, or an email confirmation's), or a confirmation link opened while
    // signed in as a different account.
    reason?:
        | 'expired_link'
        | 'expired_confirmation_link'
        | 'other_account_link'
        | null;
}>();

const page = usePage();
const signedIn = computed(() => Boolean(page.props.auth?.user));

type Copy = { icon: Component; title: string; text: string };

const copy = computed<Copy>(() => {
    if (props.reason === 'expired_link') {
        return {
            icon: Link2Off,
            title: 'This link has expired',
            text: signedIn.value
                ? 'Links to uploaded images work for 24 hours, and only when copied in full. Upload the image again on Generate to get a new link.'
                : 'Links to uploaded images work for 24 hours, and only when copied in full. Whoever uploaded it can upload it again for a new link.',
        };
    }

    if (props.reason === 'expired_confirmation_link') {
        return {
            icon: MailX,
            title: 'This confirmation link has expired',
            text: 'Links to confirm your email work for 60 minutes. Ask for a new one on the next page, then open the newest email.',
        };
    }

    if (props.reason === 'other_account_link') {
        return {
            icon: UserX,
            title: 'This link is for another account',
            text: 'It confirms the email of a different account from the one signed in here. Log out, then open the link again and sign in as that account.',
        };
    }

    switch (props.status) {
        case 403:
            return {
                icon: Lock,
                title: 'This page is for admins',
                text: "Your account can't open it. Generate and Credits work as usual.",
            };
        case 404:
            return {
                icon: SearchX,
                title: 'Page not found',
                text: signedIn.value
                    ? "There's nothing at this address. Check the link, or carry on from Generate."
                    : "There's nothing at this address. Check the link, or start from the home page.",
            };
        case 429:
            return {
                icon: Timer,
                title: 'Too many requests',
                text: "You've done that a lot in the last minute. Wait a moment, then try again.",
            };
        case 503:
            return {
                icon: Wrench,
                title: 'Imagegen is being updated',
                text: 'It should be back within a minute or two.',
            };
        default:
            return {
                icon: TriangleAlert,
                title: 'Something went wrong',
                text: "That's an error on our side, and it has been logged. Try again in a moment.",
            };
    }
});

// Every error offers a way on: retry what may pass next time, otherwise a known page.
type Action = {
    label: string;
    icon?: Component;
    href?: string;
    run?: () => void;
};

const retryable = computed(() => [429, 500, 503].includes(props.status));
const canGoBack = window.history.length > 1;

const actions = computed<Action[]>(() => {
    const retry: Action = {
        label: 'Try again',
        icon: RotateCw,
        run: () => window.location.reload(),
    };
    const back: Action = {
        label: 'Go back',
        icon: ArrowLeft,
        run: () => window.history.back(),
    };

    if (props.reason === 'expired_confirmation_link') {
        return [{ label: 'Get a new link', href: verificationNotice().url }];
    }

    if (props.reason === 'other_account_link') {
        return [
            {
                label: 'Log out',
                icon: LogOut,
                run: () => router.post(logout().url),
            },
            { label: 'Go to Generate', href: dashboard().url },
        ];
    }

    if (signedIn.value) {
        const generate: Action = {
            label: 'Go to Generate',
            href: dashboard().url,
        };

        if (retryable.value) {
            return [retry, generate];
        }

        return canGoBack ? [generate, back] : [generate];
    }

    const homePage: Action = { label: 'Home page', href: home().url };

    return retryable.value
        ? [retry, homePage]
        : [homePage, { label: 'Log in', href: login().url }];
});
</script>

<template>
    <Head :title="copy.title" />

    <AppLayout
        v-if="signedIn"
        :breadcrumbs="[{ title: copy.title, href: page.url }]"
    >
        <div class="flex flex-1 items-center justify-center px-6 py-16">
            <section
                class="flex w-full max-w-md flex-col items-center gap-6 text-center"
            >
                <span
                    class="flex size-12 items-center justify-center rounded-full bg-primary/10 text-primary"
                >
                    <component
                        :is="copy.icon"
                        class="size-6"
                        aria-hidden="true"
                    />
                </span>
                <div class="space-y-2">
                    <p class="text-sm text-muted-foreground">
                        Error {{ status }}
                    </p>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        {{ copy.title }}
                    </h1>
                    <p class="text-muted-foreground">{{ copy.text }}</p>
                </div>
                <div class="flex flex-wrap justify-center gap-3">
                    <template
                        v-for="(action, i) in actions"
                        :key="action.label"
                    >
                        <Button
                            v-if="action.href"
                            :variant="i === 0 ? 'default' : 'outline'"
                            as-child
                        >
                            <Link :href="action.href">{{ action.label }}</Link>
                        </Button>
                        <Button
                            v-else
                            :variant="i === 0 ? 'default' : 'outline'"
                            @click="action.run?.()"
                        >
                            <component
                                :is="action.icon"
                                v-if="action.icon"
                                aria-hidden="true"
                            />
                            {{ action.label }}
                        </Button>
                    </template>
                </div>
            </section>
        </div>
    </AppLayout>

    <AuthLayout v-else :title="copy.title" :description="copy.text">
        <div class="flex flex-col gap-3">
            <template v-for="(action, i) in actions" :key="action.label">
                <Button
                    v-if="action.href"
                    class="w-full"
                    :variant="i === 0 ? 'default' : 'outline'"
                    as-child
                >
                    <Link :href="action.href">{{ action.label }}</Link>
                </Button>
                <Button
                    v-else
                    class="w-full"
                    :variant="i === 0 ? 'default' : 'outline'"
                    @click="action.run?.()"
                >
                    <component
                        :is="action.icon"
                        v-if="action.icon"
                        aria-hidden="true"
                    />
                    {{ action.label }}
                </Button>
            </template>
            <p class="text-center text-sm text-muted-foreground">
                Error {{ status }}
            </p>
        </div>
    </AuthLayout>
</template>

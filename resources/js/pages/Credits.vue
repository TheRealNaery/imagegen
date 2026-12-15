<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import CreditPacks from '@/components/CreditPacks.vue';
import Money from '@/components/Money.vue';
import SimplePagination from '@/components/SimplePagination.vue';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { dateTime } from '@/lib/format';
import { index } from '@/routes/credits';
import type { CreditTransaction, Option, Paginated } from '@/types';

defineProps<{
    transactions: Paginated<CreditTransaction>;
    packs: Option<number>[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Credits', href: index() }],
    },
});

const page = usePage();
const credits = computed(() => page.props.credits);
</script>

<template>
    <Head title="Credits" />

    <div class="flex flex-col gap-6 p-4 lg:p-6">
        <div v-if="credits" class="grid gap-4 sm:grid-cols-3">
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription>Available to spend</CardDescription>
                    <CardTitle class="text-3xl text-primary">
                        <Money :amount="credits.available" />
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription
                        >Held by images in progress</CardDescription
                    >
                    <CardTitle class="text-3xl"
                        ><Money :amount="credits.held"
                    /></CardTitle>
                </CardHeader>
            </Card>
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription>Balance</CardDescription>
                    <CardTitle class="text-3xl"
                        ><Money :amount="credits.balance"
                    /></CardTitle>
                </CardHeader>
            </Card>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>Add test credits</CardTitle>
                <CardDescription>
                    This stands in for a checkout: no payment is taken. Each
                    image holds the most it could cost until it finishes, then
                    you pay only what it actually cost.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <CreditPacks :packs="packs" />
            </CardContent>
        </Card>

        <Card>
            <CardHeader>
                <CardTitle>Ledger</CardTitle>
                <CardDescription>
                    Every change to your balance, newest first. The balance is
                    always the sum of these lines.
                </CardDescription>
            </CardHeader>
            <CardContent class="grid gap-4">
                <p
                    v-if="transactions.data.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    No credits yet. Add a test pack above to start generating.
                </p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b text-left text-xs text-muted-foreground"
                            >
                                <th class="py-2 pr-4 font-normal">When</th>
                                <th class="py-2 pr-4 font-normal">What</th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Amount
                                </th>
                                <th class="py-2 text-right font-normal">
                                    Balance after
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="transaction in transactions.data"
                                :key="transaction.id"
                                class="border-b last:border-0"
                            >
                                <td
                                    class="py-2 pr-4 whitespace-nowrap text-muted-foreground"
                                >
                                    {{ dateTime(transaction.created_at) }}
                                </td>
                                <td class="py-2 pr-4">
                                    {{ transaction.description }}
                                </td>
                                <td
                                    class="py-2 pr-4 text-right whitespace-nowrap"
                                    :class="
                                        transaction.type === 'purchase'
                                            ? 'text-success'
                                            : ''
                                    "
                                >
                                    <template
                                        v-if="transaction.type === 'purchase'"
                                        >+</template
                                    ><Money :amount="transaction.amount" />
                                </td>
                                <td class="py-2 text-right whitespace-nowrap">
                                    <Money
                                        :amount="transaction.balance_after"
                                    />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <SimplePagination :page="transactions" />
            </CardContent>
        </Card>
    </div>
</template>

<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, Hourglass } from '@lucide/vue';
import { computed, ref } from 'vue';
import AlertError from '@/components/AlertError.vue';
import InputError from '@/components/InputError.vue';
import Money from '@/components/Money.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { report } from '@/routes/admin';
import type {
    ReportDay,
    ReportDayUserLine,
    ReportUserLine,
    SpendLine,
} from '@/types';

const props = defineProps<{
    range: { from: string; to: string; max_days: number };
    total: SpendLine;
    days: ReportDay[];
    users: ReportUserLine[];
    day_users: ReportDayUserLine[];
    in_flight: number;
    pixelforge: {
        available: boolean;
        error: string | null;
        all_match: boolean | null;
        mismatched_days: string[];
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Report', href: report() }],
    },
});

const page = usePage();
const errors = computed(() => page.props.errors);

const from = ref(props.range.from);
const to = ref(props.range.to);
const showQuietDays = ref(false);

function applyRange(): void {
    router.get(
        report.url(),
        { from: from.value, to: to.value },
        { preserveScroll: true },
    );
}

const activeDays = computed(() =>
    props.days.filter(
        (day) =>
            day.succeeded + day.failed > 0 ||
            (day.pixelforge !== null &&
                !(day.pixelforge.cost_matches && day.pixelforge.tokens_match)),
    ),
);

const shownDays = computed(() =>
    showQuietDays.value ? props.days : activeDays.value,
);

const quietDays = computed(() => props.days.length - activeDays.value.length);

function images(line: SpendLine): string {
    return line.failed > 0
        ? `${line.succeeded} + ${line.failed} failed`
        : `${line.succeeded}`;
}

function negative(amount: { usd: string }): boolean {
    return amount.usd.startsWith('-');
}

function longDate(date: string): string {
    return new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });
}
</script>

<template>
    <Head title="Report" />

    <div class="flex flex-col gap-6 p-4 lg:p-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="grid gap-1">
                <h1 class="text-xl font-semibold">Operator report</h1>
                <p class="max-w-2xl text-sm text-muted-foreground">
                    What users were charged, what Pixelforge charged us, and the
                    profit. Days are UTC and follow the day Pixelforge finished
                    each image, which is how GET /v1/usage bills it.
                </p>
            </div>
            <form
                class="flex flex-wrap items-end gap-3"
                @submit.prevent="applyRange"
            >
                <div class="grid gap-1">
                    <Label for="from" class="text-xs">From (UTC)</Label>
                    <Input id="from" v-model="from" type="date" class="w-40" />
                </div>
                <div class="grid gap-1">
                    <Label for="to" class="text-xs">To (UTC)</Label>
                    <Input id="to" v-model="to" type="date" class="w-40" />
                </div>
                <Button type="submit" variant="outline">Show</Button>
            </form>
        </div>
        <InputError :message="errors.from ?? errors.to" />

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription>Charged to users</CardDescription>
                    <CardTitle class="text-2xl">
                        <Money :amount="total.charged" />
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription>Paid to Pixelforge</CardDescription>
                    <CardTitle class="text-2xl">
                        <Money :amount="total.provider_cost" />
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription>Profit</CardDescription>
                    <CardTitle class="text-2xl text-primary">
                        <Money :amount="total.profit" />
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card class="gap-2">
                <CardHeader>
                    <CardDescription
                        >Against Pixelforge's records</CardDescription
                    >
                    <CardTitle class="flex items-center gap-2 text-lg">
                        <template v-if="pixelforge.all_match === true">
                            <CircleCheck class="size-5 text-success" />
                            Every day matches
                        </template>
                        <template v-else-if="pixelforge.all_match === false">
                            <CircleAlert
                                class="size-5 text-destructive dark:text-destructive-foreground"
                            />
                            {{ pixelforge.mismatched_days.length }}
                            {{
                                pixelforge.mismatched_days.length === 1
                                    ? 'day differs'
                                    : 'days differ'
                            }}
                        </template>
                        <template v-else>Not available</template>
                    </CardTitle>
                </CardHeader>
            </Card>
        </div>

        <AlertError
            v-if="pixelforge.error"
            :errors="[pixelforge.error]"
            title="Pixelforge usage is unavailable"
        />

        <Alert v-if="in_flight > 0">
            <Hourglass class="size-4" />
            <AlertTitle>
                {{ in_flight }}
                {{ in_flight === 1 ? 'image is' : 'images are' }} still in
                progress
            </AlertTitle>
            <AlertDescription>
                Pixelforge may bill these before we hear back, so today can
                differ for a minute or two. Webhooks, or the reconciler that
                polls every minute, close the gap.
            </AlertDescription>
        </Alert>

        <Card>
            <CardHeader>
                <CardTitle>By day</CardTitle>
                <CardDescription>
                    Our provider cost is worked out from each image's own token
                    usage and rates. The last column is Pixelforge's bill for
                    the same day; a day matches when the cost is identical to
                    the nanodollar and every token total agrees.
                </CardDescription>
            </CardHeader>
            <CardContent class="grid gap-3">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b text-left text-xs text-muted-foreground"
                            >
                                <th class="py-2 pr-4 font-normal">Day (UTC)</th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Images
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Charged
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Provider cost
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Profit
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Pixelforge billed
                                </th>
                                <th class="py-2 font-normal">Check</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="shownDays.length === 0">
                                <td
                                    colspan="7"
                                    class="py-6 text-center text-muted-foreground"
                                >
                                    No images finished in this range.
                                </td>
                            </tr>
                            <tr
                                v-for="day in shownDays"
                                :key="day.date"
                                class="border-b last:border-0"
                            >
                                <td class="py-2 pr-4 whitespace-nowrap">
                                    {{ longDate(day.date) }}
                                </td>
                                <td
                                    class="py-2 pr-4 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ images(day) }}
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="day.charged" />
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="day.provider_cost" />
                                </td>
                                <td
                                    class="py-2 pr-4 text-right"
                                    :class="
                                        negative(day.profit)
                                            ? 'text-destructive dark:text-destructive-foreground'
                                            : ''
                                    "
                                >
                                    <Money :amount="day.profit" />
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money
                                        v-if="day.pixelforge"
                                        :amount="day.pixelforge.cost"
                                    />
                                    <span v-else class="text-muted-foreground"
                                        >–</span
                                    >
                                </td>
                                <td class="py-2 whitespace-nowrap">
                                    <template v-if="day.pixelforge">
                                        <Badge
                                            v-if="
                                                day.pixelforge.cost_matches &&
                                                day.pixelforge.tokens_match
                                            "
                                            variant="outline"
                                            class="border-success/40 text-success"
                                        >
                                            Matches
                                        </Badge>
                                        <Badge
                                            v-else
                                            variant="outline"
                                            class="border-destructive/40 text-destructive dark:text-destructive-foreground"
                                        >
                                            {{
                                                day.pixelforge.cost_matches
                                                    ? 'Tokens differ'
                                                    : `Off by ${day.pixelforge.difference.display}`
                                            }}
                                        </Badge>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t font-medium">
                                <td class="py-2 pr-4">Total</td>
                                <td class="py-2 pr-4 text-right tabular-nums">
                                    {{ images(total) }}
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="total.charged" />
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="total.provider_cost" />
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="total.profit" />
                                </td>
                                <td colspan="2" />
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <label
                    v-if="quietDays > 0"
                    class="flex items-center gap-2 text-sm text-muted-foreground"
                >
                    <Checkbox v-model="showQuietDays" />
                    Show {{ quietDays }} quiet
                    {{ quietDays === 1 ? 'day' : 'days' }} (nothing billed on
                    either side)
                </label>
            </CardContent>
        </Card>

        <div class="grid gap-6 xl:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>By user</CardTitle>
                    <CardDescription>Biggest spenders first.</CardDescription>
                </CardHeader>
                <CardContent class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b text-left text-xs text-muted-foreground"
                            >
                                <th class="py-2 pr-4 font-normal">User</th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Images
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Charged
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Provider cost
                                </th>
                                <th class="py-2 text-right font-normal">
                                    Profit
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="users.length === 0">
                                <td
                                    colspan="5"
                                    class="py-6 text-center text-muted-foreground"
                                >
                                    No one generated anything in this range.
                                </td>
                            </tr>
                            <tr
                                v-for="line in users"
                                :key="line.user.id"
                                class="border-b last:border-0"
                            >
                                <td class="py-2 pr-4">
                                    <div class="font-medium">
                                        {{ line.user.name }}
                                    </div>
                                    <div class="text-xs text-muted-foreground">
                                        {{ line.user.email }}
                                    </div>
                                </td>
                                <td class="py-2 pr-4 text-right tabular-nums">
                                    {{ images(line) }}
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="line.charged" />
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="line.provider_cost" />
                                </td>
                                <td class="py-2 text-right">
                                    <Money :amount="line.profit" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>By day and user</CardTitle>
                    <CardDescription
                        >Each user's spend on each day, newest
                        first.</CardDescription
                    >
                </CardHeader>
                <CardContent class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b text-left text-xs text-muted-foreground"
                            >
                                <th class="py-2 pr-4 font-normal">Day (UTC)</th>
                                <th class="py-2 pr-4 font-normal">User</th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Images
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Charged
                                </th>
                                <th class="py-2 pr-4 text-right font-normal">
                                    Provider cost
                                </th>
                                <th class="py-2 text-right font-normal">
                                    Profit
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="day_users.length === 0">
                                <td
                                    colspan="6"
                                    class="py-6 text-center text-muted-foreground"
                                >
                                    Nothing yet.
                                </td>
                            </tr>
                            <tr
                                v-for="line in day_users"
                                :key="`${line.date}-${line.user.id}`"
                                class="border-b last:border-0"
                            >
                                <td class="py-2 pr-4 whitespace-nowrap">
                                    {{ line.date }}
                                </td>
                                <td class="py-2 pr-4">{{ line.user.name }}</td>
                                <td class="py-2 pr-4 text-right tabular-nums">
                                    {{ images(line) }}
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="line.charged" />
                                </td>
                                <td class="py-2 pr-4 text-right">
                                    <Money :amount="line.provider_cost" />
                                </td>
                                <td class="py-2 text-right">
                                    <Money :amount="line.profit" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </div>
</template>

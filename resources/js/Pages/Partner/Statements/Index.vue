<script setup>
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import PartnerLayout from '../../../Layouts/PartnerLayout.vue';

const props = defineProps({ period: Object, summary: Object, entries: Array, payouts: Array });
const filters = reactive({ ...props.period });
const money = (value) => new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
function applyFilters() { router.get('/partner/statements', filters, { preserveState: true, preserveScroll: true, replace: true }); }
</script>

<template>
    <Head title="Financial statements" />
    <PartnerLayout>
        <div class="space-y-7">
            <section><p class="eyebrow">Financial records</p><h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">Your statements</h1><p class="mt-3 max-w-3xl text-sm leading-6 text-slate-600">A read-only view of your commission ledger and manual payout records. Evidence is attached by FinACourt; it never changes the commission or payout status.</p></section>
            <form class="app-card flex flex-wrap items-end gap-4 p-5" @submit.prevent="applyFilters"><label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">From</span><input v-model="filters.from" type="date" class="mt-1.5 block rounded-xl border border-slate-300 px-3 py-2.5" /></label><label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Until</span><input v-model="filters.until" type="date" class="mt-1.5 block rounded-xl border border-slate-300 px-3 py-2.5" /></label><button class="rounded-xl bg-court-700 px-5 py-3 text-sm font-semibold text-white">Show statement</button></form>
            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3"><div v-for="item in [['Pending', summary.pending], ['Available to request', summary.available], ['Reserved for payout', summary.reserved], ['Paid ledger entries', summary.paid_entries], ['Reversed', summary.reversed], ['Paid payout batches', summary.paid_payouts]]" :key="item[0]" class="app-card p-5"><p class="text-sm text-slate-500">{{ item[0] }}</p><p class="mt-2 text-2xl font-semibold">{{ money(item[1]) }}</p></div></section>
            <section class="app-card overflow-hidden"><div class="border-b border-slate-100 p-5"><h2 class="text-lg font-semibold">Commission ledger</h2></div><div class="overflow-x-auto"><table class="w-full min-w-[720px] text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-400"><tr><th class="px-5 py-3">Date</th><th>Source</th><th>Reason</th><th>Amount</th><th>Status</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="entry in entries" :key="entry.id"><td class="px-5 py-4">{{ entry.created_at }}</td><td>{{ entry.source }}</td><td>{{ entry.reason }}</td><td>{{ money(entry.amount) }}</td><td class="capitalize">{{ entry.status }}</td></tr><tr v-if="!entries.length"><td colspan="5" class="px-5 py-8 text-center text-slate-500">No commission entries in this period.</td></tr></tbody></table></div></section>
            <section class="app-card overflow-hidden"><div class="border-b border-slate-100 p-5"><h2 class="text-lg font-semibold">Payout batches and private evidence</h2></div><div class="divide-y divide-slate-100"><article v-for="payout in payouts" :key="payout.id" class="p-5"><div class="flex flex-wrap items-start justify-between gap-4"><div><p class="font-semibold">{{ money(payout.amount) }} · <span class="capitalize">{{ payout.status }}</span></p><p class="mt-1 text-sm text-slate-500">{{ payout.period }}<span v-if="payout.paid_at"> · paid {{ payout.paid_at }}</span><span v-if="payout.reference"> · reference {{ payout.reference }}</span></p></div></div><div v-if="payout.evidence.length" class="mt-4 flex flex-wrap gap-2"><a v-for="evidence in payout.evidence" :key="evidence.id" :href="evidence.download_url" class="rounded-lg border border-court-200 px-3 py-2 text-xs font-semibold text-court-800">Download {{ evidence.name }}</a></div><p v-else class="mt-3 text-xs text-slate-500">No payout evidence attached.</p></article><p v-if="!payouts.length" class="p-8 text-center text-sm text-slate-500">No payout batches in this period.</p></div></section>
        </div>
    </PartnerLayout>
</template>

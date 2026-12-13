<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppSelect from '../../../Components/AppSelect.vue';
import PlatformLayout from '../../../Layouts/PlatformLayout.vue';

const props = defineProps({
    filters: Object, options: Object, metrics: Object, pipeline: Array,
    partner_performance: Array, needs_attention: Object, breakdowns: Object,
});

const form = reactive({ ...props.filters });
const number = (value) => new Intl.NumberFormat().format(value || 0);
const percentage = (value) => value === null ? '—' : `${value}%`;

function applyFilters() {
    router.get('/platform/sales/operations', form, { preserveState: true, preserveScroll: true, replace: true });
}

function clearFilters() {
    Object.assign(form, { from: '', until: '', partner_id: '', city: '', status: '', activity_type: '', outcome: '', objection: '' });
    applyFilters();
}
</script>

<template>
    <Head title="Sales operations" />
    <PlatformLayout>
        <div class="space-y-7">
            <section class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <p class="eyebrow">P1 sales operations</p>
                    <h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">Pipeline health and partner performance</h1>
                    <p class="mt-3 max-w-3xl text-sm leading-6 text-slate-600">Operational reporting reads the lead, activity, and follow-up records. It never changes attribution, commissions, payouts, or court-owner earnings.</p>
                </div>
                <Link href="/platform/sales" class="rounded-xl border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700">Partner administration</Link>
            </section>

            <form class="app-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-4" @submit.prevent="applyFilters">
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">From</span><input v-model="form.from" type="date" class="mt-1.5 w-full rounded-xl border border-slate-300 px-3 py-2.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Until</span><input v-model="form.until" type="date" class="mt-1.5 w-full rounded-xl border border-slate-300 px-3 py-2.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Partner</span><AppSelect v-model="form.partner_id" :options="[{ value: '', label: 'All partners' }, ...options.partners]" class="mt-1.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">City</span><AppSelect v-model="form.city" :options="[{ value: '', label: 'All cities' }, ...options.cities.map((city) => ({ value: city, label: city }))]" class="mt-1.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Lead stage</span><AppSelect v-model="form.status" :options="[{ value: '', label: 'All stages' }, ...options.stages]" class="mt-1.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Activity</span><AppSelect v-model="form.activity_type" :options="[{ value: '', label: 'All activities' }, ...options.activity_types]" class="mt-1.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Outcome</span><AppSelect v-model="form.outcome" :options="[{ value: '', label: 'All outcomes' }, ...options.outcomes]" class="mt-1.5" /></label>
                <label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Objection</span><AppSelect v-model="form.objection" :options="[{ value: '', label: 'All objections' }, ...options.objections]" class="mt-1.5" /></label>
                <div class="flex gap-3 xl:col-span-4"><button class="rounded-xl bg-court-700 px-5 py-3 text-sm font-semibold text-white">Apply filters</button><button type="button" class="rounded-xl border border-slate-300 px-5 py-3 text-sm font-semibold text-slate-700" @click="clearFilters">Clear</button></div>
            </form>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div v-for="item in [
                    ['Active partners', metrics.active_partners], ['Suspended partners', metrics.suspended_partners], ['Registered leads', metrics.registered_leads], ['Activities recorded', metrics.activities_recorded],
                    ['Pending follow-ups', metrics.pending_follow_ups], ['Overdue follow-ups', metrics.overdue_follow_ups], ['Activated venues', metrics.activated_venues], ['Lead conversion', percentage(metrics.conversion_rate)],
                ]" :key="item[0]" class="app-card p-5"><p class="text-sm text-slate-500">{{ item[0] }}</p><p class="mt-2 text-3xl font-semibold tracking-tight">{{ typeof item[1] === 'number' ? number(item[1]) : item[1] }}</p></div>
            </section>

            <section class="grid gap-5 xl:grid-cols-[1.1fr_0.9fr]">
                <div class="app-card p-6"><h2 class="text-lg font-semibold">Pipeline</h2><div class="mt-5 space-y-3"><div v-for="stage in pipeline" :key="stage.value" class="flex items-center justify-between rounded-xl bg-slate-50 px-4 py-3"><span class="font-medium">{{ stage.stage }}</span><span class="font-semibold">{{ number(stage.total) }}</span></div></div></div>
                <div class="app-card p-6"><h2 class="text-lg font-semibold">Contact intelligence</h2><div class="mt-5 grid gap-5 sm:grid-cols-2"><div><h3 class="text-sm font-semibold text-slate-700">Outcomes</h3><div class="mt-3 space-y-2 text-sm"><p v-for="item in breakdowns.outcomes" :key="item.label" class="flex justify-between"><span>{{ item.label }}</span><strong>{{ number(item.total) }}</strong></p><p v-if="!breakdowns.outcomes.length" class="text-slate-500">No matching outcomes.</p></div></div><div><h3 class="text-sm font-semibold text-slate-700">Objections</h3><div class="mt-3 space-y-2 text-sm"><p v-for="item in breakdowns.objections" :key="item.label" class="flex justify-between"><span>{{ item.label }}</span><strong>{{ number(item.total) }}</strong></p><p v-if="!breakdowns.objections.length" class="text-slate-500">No matching objections.</p></div></div></div></div>
            </section>

            <section class="app-card overflow-hidden"><div class="border-b border-slate-100 p-5"><h2 class="text-lg font-semibold">Partner performance</h2></div><div class="overflow-x-auto"><table class="w-full min-w-[720px] text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-400"><tr><th class="px-5 py-3">Partner</th><th>Status</th><th>Leads</th><th>Activities</th><th>Activated</th><th>Conversion</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="partner in partner_performance" :key="partner.id"><td class="px-5 py-4 font-medium">{{ partner.name }}</td><td>{{ partner.status }}</td><td>{{ number(partner.leads) }}</td><td>{{ number(partner.activities) }}</td><td>{{ number(partner.activated) }}</td><td>{{ percentage(partner.conversion_rate) }}</td></tr></tbody></table></div></section>

            <section class="grid gap-5 xl:grid-cols-2"><div class="app-card p-6"><h2 class="text-lg font-semibold">Needs attention: no activity</h2><div class="mt-4 space-y-3"><Link v-for="lead in needs_attention.no_activity" :key="lead.id" :href="`/platform/sales/leads/${lead.id}`" class="block rounded-xl bg-slate-50 px-4 py-3 text-sm"><strong>{{ lead.business_name }}</strong><span class="ml-2 text-slate-500">{{ lead.city || 'No city' }}</span></Link><p v-if="!needs_attention.no_activity.length" class="text-sm text-slate-500">No matching leads without activity.</p></div></div><div class="app-card p-6"><h2 class="text-lg font-semibold">Needs attention: overdue follow-ups</h2><div class="mt-4 space-y-3"><Link v-for="task in needs_attention.overdue_follow_ups" :key="`${task.lead_id}-${task.scheduled_at}`" :href="`/platform/sales/leads/${task.lead_id}`" class="block rounded-xl bg-amber-50 px-4 py-3 text-sm"><strong>{{ task.lead }}</strong><p class="mt-1 text-slate-600">{{ task.next_action }} · {{ task.scheduled_at }}</p></Link><p v-if="!needs_attention.overdue_follow_ups.length" class="text-sm text-slate-500">No overdue matching follow-ups.</p></div></div></section>
        </div>
    </PlatformLayout>
</template>

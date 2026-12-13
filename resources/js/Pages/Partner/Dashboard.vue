<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PartnerLayout from '../../Layouts/PartnerLayout.vue';

defineProps({ partner: Object, metrics: Object, leads: Array, payouts: Array, operations: Object });
</script>

<template>
    <Head title="Sales partner overview" />
    <PartnerLayout>
        <div class="space-y-7">
            <section class="grid gap-6 lg:grid-cols-[1.35fr_0.65fr]">
                <div>
                    <p class="eyebrow">Authorized acquisition partner</p>
                    <h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">Leads, activations, and auditable earnings</h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-600">Register legitimate venue leads, assist with setup, and follow platform-approved commission milestones. You never receive tenant customer or payment access.</p>
                </div>
                <div :class="['rounded-2xl border p-5', partner.status === 'active' ? 'border-court-200 bg-court-50' : 'border-amber-200 bg-amber-50']">
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Account status</p>
                    <p class="mt-2 text-xl font-semibold text-slate-950">{{ partner.status_label }}</p>
                    <p v-if="partner.suspension_reason" class="mt-2 text-sm text-amber-800">{{ partner.suspension_reason }}</p>
                </div>
            </section>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <article v-for="key in ['leads', 'awaiting_contact', 'recorded_activities', 'interested', 'demonstrations', 'follow_ups_due_today', 'overdue_follow_ups', 'onboarding', 'verified_attributed_activations', 'lead_to_activation_rate']" :key="key" class="app-card p-5"><p class="text-xs font-semibold uppercase tracking-wider text-slate-400">{{ key.replaceAll('_', ' ') }}</p><p class="mt-2 text-2xl font-semibold text-slate-950">{{ key === 'lead_to_activation_rate' ? (metrics[key] === null ? '—' : `${metrics[key]}%`) : metrics[key] }}</p></article>
            </section>

            <section class="app-card overflow-hidden"><div class="flex flex-col gap-2 border-b border-slate-100 p-5 sm:flex-row sm:items-center sm:justify-between"><div><p class="eyebrow">Operational view</p><h2 class="mt-1 text-xl font-semibold">Today, overdue, and upcoming</h2><p class="mt-1 text-sm text-slate-500">{{ operations.from }} to {{ operations.until }} · conversion uses leads registered in this selected cohort.</p></div><Link href="/partner/tasks" class="text-sm font-semibold text-court-700">Manage tasks →</Link></div><div class="grid divide-y divide-slate-100 lg:grid-cols-3 lg:divide-x lg:divide-y-0"><div v-for="[title, items] in [['Today', operations.today], ['Overdue', operations.overdue], ['Upcoming', operations.upcoming]]" :key="title" class="p-5"><h3 class="font-semibold text-slate-900">{{ title }} <span class="text-slate-400">({{ items.length }})</span></h3><div class="mt-3 space-y-3"><Link v-for="task in items" :key="task.id" :href="`/partner/leads/${task.lead_id}`" class="block rounded-lg bg-slate-50 p-3 hover:bg-court-50"><p class="text-sm font-semibold">{{ task.lead }}</p><p class="mt-1 text-xs text-slate-500">{{ task.next_action }} · {{ task.scheduled_at }}</p></Link><p v-if="!items.length" class="text-sm text-slate-500">Nothing here.</p></div></div></div></section>

            <section class="grid gap-6 lg:grid-cols-2"><div class="app-card p-6"><p class="eyebrow">Recent activity</p><h2 class="mt-1 text-xl font-semibold">What was recorded</h2><div class="mt-4 space-y-3"><Link v-for="entry in operations.recent_activities" :key="`${entry.lead_id}-${entry.occurred_at}-${entry.type}`" :href="`/partner/leads/${entry.lead_id}`" class="block border-l-2 border-court-200 pl-3"><p class="text-sm font-semibold">{{ entry.type }} · {{ entry.lead }}</p><p class="mt-1 text-xs text-slate-500">{{ entry.occurred_at }}</p></Link><p v-if="!operations.recent_activities.length" class="text-sm text-slate-500">No activities in this range.</p></div></div><div class="app-card p-6"><p class="eyebrow">Needs attention</p><h2 class="mt-1 text-xl font-semibold">New leads with no activity</h2><div class="mt-4 space-y-3"><Link v-for="lead in operations.needs_attention" :key="lead.id" :href="`/partner/leads/${lead.id}`" class="block rounded-lg bg-amber-50 p-3 text-sm font-semibold text-amber-950">{{ lead.business_name }} <span class="font-normal text-amber-800">· {{ lead.city }}</span></Link><p v-if="!operations.needs_attention.length" class="text-sm text-slate-500">All clear.</p></div></div></section>

            <section class="app-card overflow-hidden">
                <div class="grid gap-6 p-6 lg:grid-cols-[1fr_auto] lg:items-center">
                    <div><p class="text-xs font-semibold uppercase tracking-wider text-court-700">Your stable referral</p><h2 class="mt-2 text-xl font-semibold">{{ partner.referral_code }}</h2><p class="mt-2 break-all text-sm text-slate-500">{{ partner.referral_url }}</p><p class="mt-3 text-xs leading-5 text-slate-400">This server-issued route records trusted partner context. Copying a browser query parameter does not create commission evidence.</p></div>
                    <div class="flex items-center gap-3"><a :href="partner.qr_url" target="_blank" class="rounded-xl border border-slate-200 px-4 py-3 text-sm font-semibold text-slate-700">Open QR</a><a :href="partner.referral_url" target="_blank" class="rounded-xl bg-court-700 px-4 py-3 text-sm font-semibold text-white">Open referral page</a></div>
                </div>
            </section>

            <section class="grid gap-6 lg:grid-cols-2">
                <div class="app-card overflow-hidden"><div class="flex items-center justify-between border-b border-slate-100 p-5"><div><h2 class="font-semibold">Recent leads</h2><p class="mt-1 text-xs text-slate-500">Protection is time-limited and disputes are admin-reviewed.</p></div><Link v-if="partner.status === 'active'" href="/partner/leads/create" class="rounded-lg bg-court-700 px-3 py-2 text-xs font-semibold text-white">Register lead</Link></div><div class="divide-y divide-slate-100"><Link v-for="lead in leads" :key="lead.id" :href="`/partner/leads/${lead.id}`" class="flex items-center justify-between gap-4 p-5 hover:bg-slate-50"><div><p class="font-medium text-slate-900">{{ lead.business_name }}</p><p class="mt-1 text-xs text-slate-500">{{ lead.city }} · {{ lead.status }}</p></div><span :class="['rounded-full px-2.5 py-1 text-xs font-semibold', lead.conflict === 'disputed' ? 'bg-amber-100 text-amber-800' : 'bg-court-50 text-court-800']">{{ lead.conflict }}</span></Link><p v-if="!leads.length" class="p-8 text-center text-sm text-slate-500">No leads yet.</p></div></div>
                <div class="app-card overflow-hidden"><div class="border-b border-slate-100 p-5"><h2 class="font-semibold">Payout history</h2><p class="mt-1 text-xs text-slate-500">Payouts are approved and sent manually outside this application.</p></div><div class="divide-y divide-slate-100"><div v-for="payout in payouts" :key="payout.id" class="flex items-center justify-between gap-4 p-5"><div><p class="font-medium">₱{{ payout.amount }}</p><p class="mt-1 text-xs text-slate-500">{{ payout.period }}</p></div><div class="text-right"><p class="text-xs font-semibold uppercase text-slate-600">{{ payout.status }}</p><p v-if="payout.reference" class="mt-1 text-xs text-slate-400">{{ payout.reference }}</p></div></div><p v-if="!payouts.length" class="p-8 text-center text-sm text-slate-500">No payout records yet.</p></div></div>
            </section>
        </div>
    </PartnerLayout>
</template>

<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PartnerLayout from '../../../Layouts/PartnerLayout.vue';

const props = defineProps({ tasks: Array });
const groups = [
  ['Overdue', props.tasks.filter(task => task.is_overdue)],
  ['Today and upcoming', props.tasks.filter(task => task.status === 'pending' && !task.is_overdue)],
  ['Completed', props.tasks.filter(task => task.status === 'completed')],
  ['Cancelled', props.tasks.filter(task => task.status === 'cancelled')],
];
const complete = task => useForm({ notes: '' }).post(`/partner/follow-ups/${task.id}/complete`);
const reschedule = task => { const scheduled_at = window.prompt('New date and time (YYYY-MM-DDTHH:MM)', task.scheduled_at.replace(' ', 'T')); if (scheduled_at) useForm({ scheduled_at, notes: '' }).post(`/partner/follow-ups/${task.id}/reschedule`); };
const cancel = task => { const reason = window.prompt('Why is this follow-up cancelled?'); if (reason) useForm({ reason }).post(`/partner/follow-ups/${task.id}/cancel`); };
</script>
<template>
  <Head title="Follow-up tasks" />
  <PartnerLayout><div class="space-y-7"><section class="flex items-end justify-between gap-4"><div><p class="eyebrow">Sales operations</p><h1 class="mt-2 text-3xl font-semibold tracking-tight">Follow-up tasks</h1><p class="mt-2 text-sm text-slate-600">Overdue status is calculated from the current time, not stored.</p></div><Link href="/partner/leads" class="rounded-xl border border-slate-300 px-4 py-3 text-sm font-semibold">View leads</Link></section><section v-for="[title, tasks] in groups" :key="title" class="app-card overflow-hidden"><div class="border-b border-slate-100 p-5"><h2 class="font-semibold">{{ title }} <span class="text-slate-400">({{ tasks.length }})</span></h2></div><div class="divide-y divide-slate-100"><article v-for="task in tasks" :key="task.id" class="grid gap-3 p-5 sm:grid-cols-[1fr_auto]"><div><Link :href="`/partner/leads/${task.lead.id}`" class="font-semibold text-court-800">{{ task.lead.business_name }}</Link><p class="mt-1 font-medium text-slate-900">{{ task.next_action }}</p><p class="mt-1 text-xs text-slate-500">{{ task.scheduled_at }} · {{ task.priority }} priority</p></div><div v-if="task.status === 'pending'" class="flex flex-wrap gap-2"><button @click="complete(task)" class="rounded-lg bg-court-700 px-3 py-2 text-xs font-semibold text-white">Complete</button><button @click="reschedule(task)" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold">Reschedule</button><button @click="cancel(task)" class="rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700">Cancel</button></div></article><p v-if="!tasks.length" class="p-7 text-sm text-slate-500">Nothing in this group.</p></div></section></div></PartnerLayout>
</template>

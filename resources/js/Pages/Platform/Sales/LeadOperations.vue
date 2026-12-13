<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PlatformLayout from '../../../Layouts/PlatformLayout.vue';

defineProps({ lead: Object });
</script>

<template>
  <Head :title="`${lead.business_name} · sales activity`" />
  <PlatformLayout>
    <div class="mx-auto max-w-5xl space-y-6">
      <Link href="/platform/sales" class="text-sm font-semibold text-court-700">← Sales administration</Link>
      <section class="app-card p-6">
        <p class="eyebrow">Read-only P1A oversight</p>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight">{{ lead.business_name }}</h1>
        <p class="mt-2 text-sm text-slate-600">{{ lead.city }} · {{ lead.status_label }} · {{ lead.conflict_status }}</p>
        <p class="mt-3 text-sm text-slate-500">Protected lead partner: {{ lead.partner.name }} ({{ lead.partner.email }}). Partner-reported activity is not proof of activation or commission eligibility.</p>
      </section>
      <section class="grid gap-6 lg:grid-cols-[1.2fr_0.8fr]">
        <div class="app-card p-6">
          <p class="eyebrow">Chronological record</p>
          <h2 class="mt-1 text-xl font-semibold">Lead activities</h2>
          <div class="mt-5 space-y-4">
            <article v-for="activity in lead.activities" :key="activity.id" class="border-l-2 border-court-200 pl-4">
              <div class="flex flex-wrap items-center gap-2"><p class="font-semibold">{{ activity.type }}</p><span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">{{ activity.source === 'system_recorded' ? 'System recorded' : 'Partner reported' }}</span></div>
              <p class="mt-1 text-xs text-slate-500">{{ activity.occurred_at }} · {{ activity.actor }}</p>
              <p v-if="activity.outcome" class="mt-2 text-sm text-court-800">Outcome: {{ activity.outcome }}</p>
              <p v-if="activity.objection" class="mt-1 text-sm text-amber-800">Objection: {{ activity.objection }}</p>
              <p v-if="activity.notes" class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-600">{{ activity.notes }}</p>
              <p v-if="activity.next_action" class="mt-2 text-xs font-medium text-slate-700">Next action: {{ activity.next_action }}</p>
            </article>
            <p v-if="!lead.activities.length" class="py-8 text-center text-sm text-slate-500">No operational activity has been recorded.</p>
          </div>
        </div>
        <div class="app-card p-6">
          <p class="eyebrow">Follow-up audit trail</p>
          <h2 class="mt-1 text-xl font-semibold">Tasks</h2>
          <div class="mt-5 space-y-4">
            <article v-for="task in lead.follow_ups" :key="task.id" class="rounded-xl border border-slate-200 p-4">
              <p class="font-semibold">{{ task.next_action }}</p>
              <p class="mt-1 text-sm text-slate-600">{{ task.scheduled_at }} · {{ task.priority }} · {{ task.status }}</p>
              <ul v-if="task.events.length" class="mt-3 space-y-2 border-t border-slate-100 pt-3 text-xs text-slate-500"><li v-for="event in task.events" :key="`${task.id}-${event.created_at}-${event.event}`"><span class="font-semibold text-slate-700">{{ event.event }}</span> · {{ event.created_at }} · {{ event.actor }}<span v-if="event.notes"> · {{ event.notes }}</span></li></ul>
            </article>
            <p v-if="!lead.follow_ups.length" class="py-8 text-center text-sm text-slate-500">No follow-up tasks have been recorded.</p>
          </div>
        </div>
      </section>
    </div>
  </PlatformLayout>
</template>

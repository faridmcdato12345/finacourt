<script setup>
import { Head, Link } from '@inertiajs/vue3';
import OwnerLayout from '../../../Layouts/OwnerLayout.vue';
import OpenPlayForm from './Form.vue';
defineProps({ resources: Array, skills: Array, visibilities: Array, timezone: String, hold_minutes: Number, cutoff_hours: Number, default_date: String });
</script>
<template><Head title="Create Open Play"/><OwnerLayout><div class="mx-auto max-w-6xl"><Link href="/owner/open-plays" class="text-sm font-semibold text-court-700">← Open Play</Link><p class="eyebrow mt-6">Fill an open court with a group</p><h1 class="mt-2 text-4xl font-semibold tracking-tight">Create Open Play</h1><p class="mt-3 max-w-2xl text-slate-500">Schedule one session that players can join and pay for individually.</p><div v-if="!resources.length" class="app-card mt-8 p-7 text-amber-900">Add an active court before creating Open Play.</div><OpenPlayForm v-else :resources="resources" :skills="skills" :visibilities="visibilities" :timezone="timezone" :hold-minutes="hold_minutes" :cutoff-hours="cutoff_hours" :default-date="default_date"/></div></OwnerLayout></template>

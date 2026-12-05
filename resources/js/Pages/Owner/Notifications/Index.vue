<script setup>
import { Head, Link } from '@inertiajs/vue3';
import OwnerLayout from '../../../Layouts/OwnerLayout.vue';

defineProps({ notifications: Object, unreadCount: Number });
</script>

<template>
    <Head title="Notifications" />
    <OwnerLayout>
        <div class="mx-auto max-w-5xl">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"><div><p class="eyebrow">Workspace updates</p><h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">Notifications</h1><p class="mt-2 text-sm leading-6 text-slate-500">Booking, payment, refund, and court-operation updates assigned to your account.</p></div><div class="rounded-full bg-court-50 px-4 py-2 text-sm font-semibold text-court-800">{{ unreadCount ? `${unreadCount} unread` : 'All caught up' }}</div></div>
            <section class="app-card mt-7 overflow-hidden"><div v-if="notifications.data.length" class="divide-y divide-slate-100"><article v-for="notification in notifications.data" :key="notification.id" class="flex gap-3 px-5 py-5 sm:px-6" :class="notification.read_at ? '' : 'bg-court-50/50'"><span class="mt-2 size-2 shrink-0 rounded-full" :class="notification.read_at ? 'bg-slate-200' : 'bg-court-500'"></span><div class="min-w-0 flex-1"><p class="text-[10px] font-bold uppercase tracking-[0.14em] text-court-700">{{ notification.category }}</p><h2 class="mt-1 font-semibold text-slate-950">{{ notification.title }}</h2><p class="mt-1 text-sm leading-6 text-slate-600">{{ notification.message }}</p><time class="mt-2 block text-xs text-slate-400">{{ notification.created_human }}</time></div><a :href="notification.open_url" class="self-center rounded-xl bg-court-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-court-800">{{ notification.action_label }}</a></article></div><div v-else class="px-6 py-16 text-center"><h2 class="text-lg font-semibold text-slate-900">No workspace notifications yet</h2><p class="mx-auto mt-2 max-w-sm text-sm leading-6 text-slate-500">New bookings, payment updates, refunds, and operational alerts assigned to you will appear here.</p><Link href="/owner/bookings" class="mt-5 inline-flex rounded-xl bg-court-700 px-4 py-2.5 text-sm font-semibold text-white">View bookings</Link></div></section>
            <nav v-if="notifications.links?.length > 3" class="mt-6 flex flex-wrap gap-2" aria-label="Notification pages"><component :is="link.url ? Link : 'span'" v-for="(link, index) in notifications.links" :key="index" :href="link.url || undefined" class="rounded-lg border px-3 py-2 text-sm" :class="link.active ? 'border-court-600 bg-court-700 text-white' : 'border-slate-200 bg-white text-slate-700'" v-html="link.label" /></nav>
        </div>
    </OwnerLayout>
</template>

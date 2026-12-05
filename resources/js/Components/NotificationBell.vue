<script setup>
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';

const props = defineProps({
    initial: { type: Object, default: () => ({ unread_count: 0, notifications: [] }) },
    historyHref: { type: String, default: '/notifications' },
});

const open = ref(false);
const loading = ref(false);
const error = ref(false);
const center = ref(props.initial || { unread_count: 0, notifications: [] });
let polling;

const unreadCount = computed(() => Number(center.value?.unread_count || 0));
const notifications = computed(() => center.value?.notifications || []);

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

async function refresh() {
    loading.value = true;
    error.value = false;
    try {
        const response = await fetch('/notifications/summary', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error('Could not load notifications.');
        center.value = await response.json();
    } catch {
        error.value = true;
    } finally {
        loading.value = false;
    }
}

function toggle() {
    open.value = !open.value;
    if (open.value) refresh();
}

async function markAllRead() {
    try {
        const response = await fetch('/notifications/read-all', { method: 'PATCH', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error('Could not update notifications.');
        center.value = { ...center.value, unread_count: 0, notifications: notifications.value.map((notification) => ({ ...notification, read_at: notification.read_at || new Date().toISOString() })) };
    } catch {
        error.value = true;
    }
}

polling = window.setInterval(() => { if (!document.hidden) refresh(); }, 60_000);
onBeforeUnmount(() => window.clearInterval(polling));
</script>

<template>
    <div class="relative">
        <button type="button" class="relative grid size-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-700 shadow-sm transition hover:border-court-300 hover:bg-court-50 hover:text-court-800" :aria-expanded="open" aria-controls="notification-dropdown" aria-label="Open notifications" @click="toggle">
            <svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" /></svg>
            <span v-if="unreadCount" class="absolute -right-1 -top-1 grid min-w-5 place-items-center rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white">{{ Math.min(99, unreadCount) }}<template v-if="unreadCount > 99">+</template></span>
        </button>
        <section v-if="open" id="notification-dropdown" class="absolute right-0 top-[calc(100%+0.6rem)] z-50 w-[min(23rem,calc(100vw-2rem))] overflow-hidden rounded-2xl border border-slate-200 bg-white text-slate-950 shadow-xl shadow-slate-900/15">
            <header class="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3"><div><h2 class="text-sm font-semibold">Notifications</h2><p class="mt-0.5 text-xs text-slate-500">{{ unreadCount ? `${unreadCount} unread` : 'You are all caught up' }}</p></div><button v-if="unreadCount" type="button" class="text-xs font-semibold text-court-700 hover:text-court-900" @click="markAllRead">Mark all read</button></header>
            <div class="max-h-[min(28rem,calc(100dvh-10rem))] divide-y divide-slate-100 overflow-y-auto">
                <p v-if="loading && !notifications.length" class="px-5 py-8 text-center text-sm text-slate-500">Loading notifications…</p>
                <p v-else-if="error" class="px-5 py-8 text-center text-sm text-red-700">We could not load notifications. <button type="button" class="font-semibold underline" @click="refresh">Try again</button></p>
                <Link v-for="notification in notifications" v-else :key="notification.id" :href="notification.open_url" class="block px-4 py-3 transition hover:bg-court-50" :class="notification.read_at ? '' : 'bg-court-50/60'" @click="open = false"><div class="flex gap-3"><i class="mt-1 size-2 shrink-0 rounded-full" :class="notification.read_at ? 'bg-slate-200' : 'bg-court-500'"></i><div class="min-w-0"><p class="text-[10px] font-bold uppercase tracking-[0.12em] text-court-700">{{ notification.category }}</p><p class="mt-0.5 text-sm font-semibold">{{ notification.title }}</p><p class="mt-1 line-clamp-2 text-xs leading-5 text-slate-600">{{ notification.message }}</p><time class="mt-1 block text-[11px] text-slate-400">{{ notification.created_human }}</time></div></div></Link>
                <p v-if="!loading && !error && !notifications.length" class="px-5 py-10 text-center text-sm text-slate-500">No notifications yet.</p>
            </div>
            <Link :href="historyHref" class="block border-t border-slate-100 px-4 py-3 text-center text-sm font-semibold text-court-800 hover:bg-court-50" @click="open = false">View all notifications</Link>
        </section>
    </div>
</template>

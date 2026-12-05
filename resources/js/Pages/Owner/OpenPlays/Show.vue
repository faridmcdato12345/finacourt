<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import OwnerLayout from '../../../Layouts/OwnerLayout.vue';

const props = defineProps({ session: Object, participants: Array, can_mark_attendance: Boolean, can_complete: Boolean, can_operate: Boolean, can_manage_inventory: Boolean, live: Object });
const page = usePage();
const cancellation = useForm({ reason: '' });
const selectedPlayers = ref([]);
const selectedCourt = ref(props.session.courts?.[0]?.id || '');
const recommendation = ref(null);
const recommendationError = ref('');
const recommendationLoading = ref(false);
let requestNumber = 0;

const queued = computed(() => props.live?.queue || []);
const fairness = computed(() => props.live?.fairness || { eligible_count: 0, gap: 0 });
const differsFromSuggestion = computed(() => {
    if (!recommendation.value?.available) return false;
    return [...recommendation.value.participant_ids].sort().join(',') !== [...selectedPlayers.value].sort().join(',');
});

function post(path, data = {}) { router.post(path, data); }
function publishSession() { post('/owner/open-plays/' + props.session.id + '/publish'); }
function cancelSession() { cancellation.post('/owner/open-plays/' + props.session.id + '/cancel'); }
function attendance(id, status) { router.patch('/owner/open-plays/' + props.session.id + '/participants/' + id + '/attendance', { status }); }
function payment(id, status) { router.patch('/owner/open-plays/' + props.session.id + '/participants/' + id + '/payment', { status }); }
function approveRefund(refund) { post('/owner/refunds/' + refund.id + '/approve'); }
function rejectRefund(refund) { const note = window.prompt('Why should this seat refund be declined?'); if (note && note.trim().length >= 5) post('/owner/refunds/' + refund.id + '/reject', { note: note.trim() }); }
function complete() {
    if (fairness.value.requires_completion_confirmation && !window.confirm('Game counts range from ' + fairness.value.lowest_games + ' to ' + fairness.value.highest_games + '. End this session anyway?')) return;
    post('/owner/open-plays/' + props.session.id + '/complete', { confirm_fairness: fairness.value.requires_completion_confirmation });
}
function startLive() { post('/owner/open-plays/' + props.session.id + '/live/start'); }
function togglePlayer(id) { selectedPlayers.value = selectedPlayers.value.includes(id) ? selectedPlayers.value.filter((value) => value !== id) : [...selectedPlayers.value, id]; }
function startMatch() {
    if (differsFromSuggestion.value && !window.confirm('This group differs from FinACourt’s fair-rotation suggestion. Start it anyway?')) return;
    router.post('/owner/open-plays/' + props.session.id + '/live/matches', { resource_id: selectedCourt.value, participant_ids: selectedPlayers.value }, { onSuccess: () => { selectedPlayers.value = []; recommendation.value = null; } });
}
function finishMatch(id) { post('/owner/open-plays/' + props.session.id + '/live/matches/' + id + '/finish'); }
function queueState(id, status) { router.patch('/owner/open-plays/' + props.session.id + '/participants/' + id + '/queue', { status }); }
async function loadRecommendation() {
    if (!props.live?.started || props.live?.ended || !selectedCourt.value) return;
    const currentRequest = ++requestNumber;
    recommendationLoading.value = true;
    recommendationError.value = '';
    try {
        const response = await fetch('/owner/open-plays/' + props.session.id + '/live/recommendation?resource_id=' + encodeURIComponent(selectedCourt.value), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        const payload = await response.json();
        if (currentRequest !== requestNumber) return;
        if (!response.ok) throw new Error(payload?.message || 'The fair group could not be loaded.');
        recommendation.value = payload;
        selectedPlayers.value = payload.available ? payload.participant_ids : [];
    } catch (error) {
        if (currentRequest !== requestNumber) return;
        recommendation.value = null;
        selectedPlayers.value = [];
        recommendationError.value = error.message || 'The fair group could not be loaded.';
    } finally {
        if (currentRequest === requestNumber) recommendationLoading.value = false;
    }
}
watch([selectedCourt, () => props.live?.started, () => props.live?.queue_count, () => props.live?.matches?.length], loadRecommendation, { immediate: true });
</script>

<template>
    <Head :title="session.title" />
    <OwnerLayout>
        <div class="mx-auto max-w-7xl">
            <Link href="/owner/open-plays" class="text-sm font-semibold text-court-700">← Open Play</Link>
            <header class="mt-6 rounded-3xl bg-court-950 p-7 text-white sm:p-9">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <div class="flex flex-wrap gap-2"><span class="rounded-full bg-court-200 px-3 py-1 text-xs font-semibold text-court-950">{{ session.status_label }}</span><span class="rounded-full bg-white/10 px-3 py-1 text-xs">{{ session.courts.length }} court{{ session.courts.length === 1 ? '' : 's' }} · {{ session.players_per_court }} per court</span></div>
                        <h1 class="mt-4 text-4xl font-semibold tracking-tight">{{ session.title }}</h1>
                        <p class="mt-3 text-court-100">{{ session.venue }} · {{ session.court }} · {{ session.sport }}</p>
                        <p class="mt-1 text-court-200">{{ session.date_label }} · {{ session.time_label }} ({{ session.timezone }})</p>
                    </div>
                    <div class="rounded-2xl bg-white/10 p-5 text-right"><strong class="text-3xl">{{ session.confirmed_count }}/{{ session.capacity }}</strong><span class="block text-sm text-court-200">confirmed players</span><span class="mt-2 block text-lg">₱{{ session.revenue || '0.00' }} revenue</span></div>
                </div>
                <div class="mt-7 flex flex-wrap gap-3"><Link v-if="can_manage_inventory" :href="'/owner/open-plays/' + session.id + '/edit'" class="rounded-xl bg-white px-4 py-2.5 font-semibold text-court-900">Edit</Link><button v-if="can_manage_inventory && session.status === 'draft'" class="rounded-xl bg-court-500 px-4 py-2.5 font-semibold" @click="publishSession">Publish</button><button v-if="can_complete" class="rounded-xl border border-white/30 px-4 py-2.5 font-semibold" @click="complete">Mark completed</button></div>
            </header>

            <section v-if="can_operate" class="app-card mt-7 p-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div><p class="eyebrow">Live queue</p><h2 class="mt-1 text-2xl font-semibold">Court rotation</h2><p class="mt-1 text-sm text-slate-500">FinACourt suggests a fair group by completed games. Staff can always edit it before starting.</p></div>
                    <button v-if="!live.started && !live.ended" class="rounded-xl bg-court-700 px-4 py-2.5 font-semibold text-white" @click="startLive">Start live session</button><span v-else-if="live.ended" class="rounded-full bg-slate-100 px-3 py-1 text-sm font-semibold text-slate-700">Rotation ended</span><span v-else class="rounded-full bg-emerald-100 px-3 py-1 text-sm font-semibold text-emerald-800">Live · {{ live.queue_count }} waiting</span>
                </div>
                <p v-if="page.props.errors?.fairness" class="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">{{ page.props.errors.fairness }}</p>
                <div v-if="live.started && !live.ended" class="mt-5 grid gap-5 lg:grid-cols-2">
                    <section class="rounded-2xl border border-slate-200 p-4">
                        <div class="flex items-start justify-between gap-3"><div><h3 class="font-semibold">Waiting queue</h3><p v-if="fairness.eligible_count" class="mt-1 text-xs text-slate-500">Current range: {{ fairness.lowest_games }}–{{ fairness.highest_games }} completed games.</p></div><span v-if="fairness.gap > 1" class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-800">Fairness gap {{ fairness.gap }}</span></div>
                        <label v-for="player in queued" :key="player.participant_id" class="mt-3 flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-3"><span><input type="checkbox" :checked="selectedPlayers.includes(player.participant_id)" @change="togglePlayer(player.participant_id)"> <strong>{{ player.position }}. {{ player.name }}</strong><small class="ml-2 text-slate-500">{{ player.games_played }} games</small></span><button class="text-xs font-semibold text-amber-700" @click.prevent="queueState(player.participant_id, 'paused')">Pause</button></label>
                        <p v-if="!queued.length" class="mt-3 text-sm text-slate-500">No checked-in players are waiting.</p>
                    </section>
                    <section class="rounded-2xl border border-slate-200 p-4">
                        <div class="flex items-center justify-between gap-3"><h3 class="font-semibold">Start a court game</h3><button class="text-xs font-semibold text-court-700 disabled:opacity-40" :disabled="recommendationLoading" @click="loadRecommendation">{{ recommendationLoading ? 'Finding group…' : 'Refresh fair group' }}</button></div>
                        <select v-model="selectedCourt" class="mt-3 w-full rounded-xl border border-slate-300 px-3 py-2"><option v-for="court in session.courts" :key="court.id" :value="court.id">{{ court.name }}</option></select>
                        <div v-if="recommendation" class="mt-3 rounded-xl bg-court-50 p-3 text-sm"><template v-if="recommendation.available"><p class="font-semibold text-court-900">Fair group selected</p><p class="mt-1 text-slate-600">{{ recommendation.players.map((player) => player.name + ' (' + player.games_played + ')').join(' · ') }}</p><p class="mt-2 text-xs text-slate-500">Projected completed-game range after this game: {{ recommendation.projected.lowest_games }}–{{ recommendation.projected.highest_games }}. {{ recommendation.tie_breaker }}</p></template><p v-else class="font-medium text-slate-600">{{ recommendation.reason }}</p></div>
                        <p v-if="recommendationError" class="mt-3 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700">{{ recommendationError }}</p>
                        <p v-if="differsFromSuggestion" class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900">This manual group differs from the fair recommendation. You can still start it.</p>
                        <button :disabled="selectedPlayers.length !== Number(session.players_per_court)" class="mt-3 w-full rounded-xl bg-court-700 px-3 py-2.5 font-semibold text-white disabled:opacity-40" @click="startMatch">Start with {{ selectedPlayers.length }}/{{ session.players_per_court }} players</button>
                        <div class="mt-5 space-y-3"><div v-for="match in live.matches" :key="match.id" class="rounded-xl bg-court-50 p-3"><strong>{{ match.court }}</strong><p class="mt-1 text-sm">{{ match.players.map((player) => player.name).join(' · ') }}</p><button class="mt-2 text-sm font-semibold text-court-700" @click="finishMatch(match.id)">Finish game and re-queue</button></div></div>
                    </section>
                </div>
            </section>

            <div class="mt-7 grid gap-7 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <section class="app-card overflow-hidden"><div class="border-b border-slate-100 p-6"><p class="eyebrow">Roster</p><h2 class="mt-2 text-2xl font-semibold">Participants</h2></div><div v-if="participants.length" class="divide-y divide-slate-100"><div v-for="person in participants" :key="person.id" class="p-5 sm:flex sm:items-center sm:justify-between"><div><p class="font-semibold">{{ person.name }} <span v-if="person.is_guest" class="text-xs font-normal text-slate-400">Guest of {{ person.purchaser_name }}</span></p><p class="text-sm text-slate-500">{{ person.email || 'No account needed' }} · {{ person.status_label }} · {{ person.payment_label }}</p><p class="mt-1 text-xs text-slate-400">{{ person.joined_at || 'Not confirmed' }} · ₱{{ person.total_paid }}</p><div v-if="person.refund_request" class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">Seat refund: {{ person.refund_request.status_label }} · ₱{{ person.refund_request.amount }}<div v-if="person.refund_request.status === 'requested'" class="mt-2 flex gap-2"><button class="font-semibold text-court-700" @click="approveRefund(person.refund_request)">Approve refund</button><button class="font-semibold text-red-700" @click="rejectRefund(person.refund_request)">Decline</button></div></div></div><div v-if="can_operate" class="mt-3 flex flex-wrap gap-2 sm:mt-0"><template v-if="person.payment_status === 'pending' && person.status === 'confirmed'"><button class="rounded-lg bg-court-700 px-3 py-2 text-xs font-semibold text-white" @click="payment(person.id, 'paid')">Mark venue payment received</button><button class="rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700" @click="payment(person.id, 'failed')">Not paid</button></template><template v-if="can_mark_attendance && ['confirmed','checked_in','no_show'].includes(person.status)"><button class="rounded-lg border border-court-200 px-3 py-2 text-xs font-semibold text-court-800" @click="attendance(person.id, 'checked_in')">Checked in</button><button class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold" @click="attendance(person.id, 'no_show')">No show</button></template></div></div></div><p v-else class="p-10 text-center text-sm text-slate-500">No players have joined yet.</p></section>
                <aside class="space-y-5"><section class="app-card p-5"><h3 class="font-semibold">Player offer</h3><dl class="mt-4 space-y-3 text-sm"><div class="flex justify-between"><dt class="text-slate-500">Price</dt><dd>₱{{ session.price_per_player }}</dd></div><div class="flex justify-between"><dt class="text-slate-500">Spots left now</dt><dd>{{ session.spots_left }}</dd></div></dl></section><form v-if="can_manage_inventory && !['cancelled','completed'].includes(session.status)" class="app-card border-red-100 p-5" @submit.prevent="cancelSession"><h3 class="font-semibold text-red-800">Cancel session</h3><textarea v-model="cancellation.reason" required minlength="3" maxlength="500" placeholder="Reason for cancellation" class="mt-4 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm"/><button class="mt-3 w-full rounded-xl border border-red-200 px-3 py-2.5 text-sm font-semibold text-red-700">Cancel Open Play</button></form></aside>
            </div>
        </div>
    </OwnerLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AppSelect from '../../../Components/AppSelect.vue';
import FormError from '../../../Components/FormError.vue';

const props = defineProps({ resources: Array, skills: Array, visibilities: Array, timezone: String, holdMinutes: Number, cutoffHours: Number, defaultDate: String, session: { type: Object, default: null } });
const selected = props.session;
const selectedSessionResource = selected?.resource_ids?.length
    ? props.resources.find((resource) => selected.resource_ids.includes(resource.id))
    : props.resources.find((resource) => resource.id === selected?.resource_id);
const selectedVenueId = ref(selectedSessionResource?.venue_id || '');
const selectedSportId = ref(selectedSessionResource?.sport_id || '');
const form = useForm({
    resource_id: selected?.resource_id || '',
    resource_ids: selected?.resource_ids?.length ? selected.resource_ids : [selected?.resource_id].filter(Boolean),
    title: selected?.title || '', description: selected?.description || '', rules: selected?.rules || '',
    session_date: selected?.session_date || props.defaultDate || '', start_time: selected?.start_time || '18:00', end_time: selected?.end_time || '20:00',
    price_per_player: selected?.price_per_player || '', capacity: selected?.capacity || 16, players_per_court: selected?.players_per_court || 4,
    skill_level: selected?.skill_level || 'any', visibility: selected?.visibility || 'public', publish_now: false,
    loyalty_eligible: selected?.loyalty_eligible || false,
});

const venueOptions = computed(() => Array.from(new Map(props.resources.map((resource) => [resource.venue_id, {
    value: resource.venue_id,
    label: resource.venue,
}])).values()));
const sportOptions = computed(() => Array.from(new Map(props.resources
    .filter((resource) => resource.venue_id === selectedVenueId.value)
    .map((resource) => [resource.sport_id, {
        value: resource.sport_id,
        label: resource.sport,
    }])).values()));
const compatibleResources = computed(() => {
    if (!selectedVenueId.value || !selectedSportId.value) return [];

    return props.resources.filter((resource) => resource.venue_id === selectedVenueId.value && resource.sport_id === selectedSportId.value);
});
const minimumCapacity = computed(() => form.resource_ids.length * Number(form.players_per_court || 0));
function updateSelection() {
    form.resource_ids = form.resource_ids.filter((id) => compatibleResources.value.some((resource) => resource.id === id));
    form.resource_id = form.resource_ids[0] || '';
    if (Number(form.capacity) < minimumCapacity.value) form.capacity = minimumCapacity.value;
}
function chooseVenue(value) {
    selectedVenueId.value = value;
    if (!sportOptions.value.some((sport) => sport.value === selectedSportId.value)) selectedSportId.value = '';
    updateSelection();
}
function chooseSport(value) {
    selectedSportId.value = value;
    updateSelection();
}
function toggleResource(id) {
    if (form.resource_ids.includes(id)) {
        if (form.resource_ids.length > 1) form.resource_ids = form.resource_ids.filter((value) => value !== id);
    } else {
        const candidate = compatibleResources.value.find((resource) => resource.id === id);
        if (candidate) form.resource_ids.push(id);
    }
    form.resource_id = form.resource_ids[0] || '';
    if (Number(form.capacity) < minimumCapacity.value) form.capacity = minimumCapacity.value;
}

function submit(publish = false) {
    form.publish_now = publish;
    if (selected) form.put(`/owner/open-plays/${selected.id}`);
    else form.post('/owner/open-plays');
}
</script>

<template>
    <form class="mt-8 grid gap-6 lg:grid-cols-[minmax(0,1fr)_21rem]" @submit.prevent="submit(false)">
        <div class="space-y-6">
            <div v-if="form.errors.session || form.errors.open_play" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ form.errors.session || form.errors.open_play }}</div>
            <section class="app-card p-6 sm:p-7">
                <p class="eyebrow">Session basics</p><h3 class="mt-2 text-xl font-semibold">What are players joining?</h3>
                <div class="mt-6 grid gap-5 sm:grid-cols-2">
                    <div class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Venue and courts</span><p class="mt-1 text-xs text-slate-500">Start by choosing the venue and sport. Then select every court that will share this one Open Play session.</p><div class="mt-3 grid gap-4 sm:grid-cols-2"><label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Venue</span><AppSelect :model-value="selectedVenueId" :options="venueOptions" placeholder="Choose a venue" search-label="Choose a venue" class="mt-2" @update:model-value="chooseVenue" /></label><label><span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Sport</span><AppSelect :model-value="selectedSportId" :options="sportOptions" placeholder="Choose a sport" search-label="Choose a sport" :disabled="!selectedVenueId" class="mt-2" @update:model-value="chooseSport" /></label></div><div v-if="!selectedVenueId || !selectedSportId" class="mt-4 rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-3 text-sm text-slate-600">Choose a venue and sport to show its compatible courts.</div><div v-else class="mt-4 grid gap-2 sm:grid-cols-2"><label v-for="resource in compatibleResources" :key="resource.id" class="flex cursor-pointer items-start gap-3 rounded-xl border p-3" :class="form.resource_ids.includes(resource.id) ? 'border-court-500 bg-court-50' : 'border-slate-200'"><input type="checkbox" :checked="form.resource_ids.includes(resource.id)" @change="toggleResource(resource.id)"><span class="text-sm"><strong class="block text-slate-900">{{ resource.court }}</strong><span class="text-slate-500">{{ resource.venue }} · {{ resource.sport }}</span></span></label></div><FormError :message="form.errors.resource_ids || form.errors.resource_id" /></div>
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Title</span><input v-model="form.title" maxlength="160" placeholder="Saturday Pickleball Open Play" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.title" /></label>
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Description <span class="text-slate-400">optional</span></span><textarea v-model="form.description" rows="4" maxlength="3000" placeholder="Tell players what the session will feel like and what to bring." class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"/><FormError :message="form.errors.description" /></label>
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Rules <span class="text-slate-400">optional</span></span><textarea v-model="form.rules" rows="3" maxlength="3000" placeholder="Example: Bring your own paddle. Please arrive 15 minutes early." class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"/><FormError :message="form.errors.rules" /></label>
                </div>
            </section>
            <section class="app-card p-6 sm:p-7">
                <p class="eyebrow">Court schedule</p><h3 class="mt-2 text-xl font-semibold">Choose one shared session</h3><p class="mt-2 text-sm text-slate-500">Times use {{ timezone }}. Publishing blocks every selected court from other reservations.</p>
                <div class="mt-6 grid gap-5 sm:grid-cols-3">
                    <label><span class="text-sm font-medium text-slate-700">Date</span><input v-model="form.session_date" type="date" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.session_date" /></label>
                    <label><span class="text-sm font-medium text-slate-700">Starts</span><input v-model="form.start_time" type="time" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.start_time" /></label>
                    <label><span class="text-sm font-medium text-slate-700">Ends</span><input v-model="form.end_time" type="time" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.end_time" /></label>
                </div>
            </section>
            <section class="app-card p-6 sm:p-7">
                <p class="eyebrow">Player offer</p><h3 class="mt-2 text-xl font-semibold">Price, spots, and fit</h3>
                <div class="mt-6 grid gap-5 sm:grid-cols-2">
                    <label><span class="text-sm font-medium text-slate-700">Price per player (PHP)</span><input v-model="form.price_per_player" type="number" min="0.01" step="0.01" inputmode="decimal" placeholder="150.00" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.price_per_player" /></label>
                    <label><span class="text-sm font-medium text-slate-700">Players per court</span><AppSelect v-model="form.players_per_court" :options="[{ value: 2, label: '2 players' }, { value: 4, label: '4 players' }]" class="mt-2"/><FormError :message="form.errors.players_per_court" /></label>
                    <label><span class="text-sm font-medium text-slate-700">Total player capacity</span><input v-model="form.capacity" type="number" :min="minimumCapacity" max="500" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><span class="mt-1 block text-xs text-slate-500">Minimum {{ minimumCapacity }} so every selected court can start one game.</span><FormError :message="form.errors.capacity" /></label>
                    <label><span class="text-sm font-medium text-slate-700">Skill level</span><AppSelect v-model="form.skill_level" :options="skills" class="mt-2"/><FormError :message="form.errors.skill_level" /></label>
                    <label><span class="text-sm font-medium text-slate-700">Visibility</span><AppSelect v-model="form.visibility" :options="visibilities" class="mt-2"/><FormError :message="form.errors.visibility" /></label>
                </div>
                <label class="mt-6 flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4"><input v-model="form.loyalty_eligible" type="checkbox" class="mt-1"><span><span class="block text-sm font-semibold text-amber-950">Open Play loyalty stamp</span><span class="mt-1 block text-xs leading-5 text-amber-900">Optional and off by default. If this venue has Open Play loyalty active, verified online players earn one separate Open Play stamp after the session ends and the owner checks them in. It never uses court-booking loyalty stamps.</span></span></label>
            </section>
        </div>
        <aside class="space-y-5 lg:sticky lg:top-6 lg:self-start">
            <section class="rounded-2xl bg-court-950 p-6 text-white"><p class="text-xs font-semibold uppercase tracking-wider text-court-300">How joining works</p><ul class="mt-4 space-y-3 text-sm leading-6 text-court-50"><li>• Online payment is required.</li><li>• A spot is held for {{ holdMinutes }} minutes during checkout.</li><li>• Only a verified payment notification confirms a player.</li><li>• Cancellations before {{ cutoffHours }} hours are sent for refund review.</li></ul></section>
            <button type="submit" :disabled="form.processing" class="w-full rounded-xl bg-court-700 px-4 py-3 font-semibold text-white disabled:opacity-50">{{ form.processing ? 'Saving…' : (selected ? 'Save changes' : 'Save draft') }}</button>
            <button v-if="!selected" type="button" :disabled="form.processing" class="w-full rounded-xl border border-court-300 bg-white px-4 py-3 font-semibold text-court-800" @click="submit(true)">Create and publish</button>
        </aside>
    </form>
</template>

<script setup>
import { useForm } from '@inertiajs/vue3';
import AppSelect from '../../../Components/AppSelect.vue';
import FormError from '../../../Components/FormError.vue';

const props = defineProps({ resources: Array, skills: Array, visibilities: Array, timezone: String, holdMinutes: Number, cutoffHours: Number, defaultDate: String, session: { type: Object, default: null } });
const selected = props.session;
const form = useForm({
    resource_id: selected?.resource_id || props.resources[0]?.id || '',
    title: selected?.title || '', description: selected?.description || '', rules: selected?.rules || '',
    session_date: selected?.session_date || props.defaultDate || '', start_time: selected?.start_time || '18:00', end_time: selected?.end_time || '20:00',
    price_per_player: selected?.price_per_player || '', capacity: selected?.capacity || 16,
    skill_level: selected?.skill_level || 'any', visibility: selected?.visibility || 'public', publish_now: false,
    loyalty_eligible: selected?.loyalty_eligible || false,
});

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
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Venue and court</span><AppSelect v-model="form.resource_id" :options="resources.map((r) => ({ value: r.id, label: r.label }))" class="mt-2" aria-label="Open Play court"/><FormError :message="form.errors.resource_id" /></label>
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Title</span><input v-model="form.title" maxlength="160" placeholder="Saturday Pickleball Open Play" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.title" /></label>
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Description <span class="text-slate-400">optional</span></span><textarea v-model="form.description" rows="4" maxlength="3000" placeholder="Tell players what the session will feel like and what to bring." class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"/><FormError :message="form.errors.description" /></label>
                    <label class="sm:col-span-2"><span class="text-sm font-medium text-slate-700">Rules <span class="text-slate-400">optional</span></span><textarea v-model="form.rules" rows="3" maxlength="3000" placeholder="Example: Bring your own paddle. Please arrive 15 minutes early." class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"/><FormError :message="form.errors.rules" /></label>
                </div>
            </section>
            <section class="app-card p-6 sm:p-7">
                <p class="eyebrow">Court schedule</p><h3 class="mt-2 text-xl font-semibold">Choose one exact session</h3><p class="mt-2 text-sm text-slate-500">Times use {{ timezone }}. Publishing blocks this court from other reservations.</p>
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
                    <label><span class="text-sm font-medium text-slate-700">Player capacity</span><input v-model="form.capacity" type="number" min="2" max="500" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"><FormError :message="form.errors.capacity" /></label>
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

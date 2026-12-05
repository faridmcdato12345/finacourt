<?php

namespace App\Http\Controllers\Owner;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayStatus;
use App\Enums\OpenPlayVisibility;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveOpenPlayRequest;
use App\Models\CourtResource;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\OpenPlays\ManageOpenPlay;
use App\OpenPlays\MarkOpenPlayAttendance;
use App\OpenPlays\RunOpenPlaySession;
use App\Models\OpenPlayLiveMatch;
use App\Payments\TransitionOpenPlayManualPayment;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OpenPlayController extends Controller
{
    public function index(TenantContext $context): Response
    {
        Gate::authorize('viewAny', [OpenPlay::class, $context->organization()]);
        $paginator = $this->counts($context->organization()->openPlays())
            ->with(['venue:id,name', 'resource:id,name', 'resources:id,name', 'sport:id,name'])
            ->withSum(['participants as revenue' => fn (Builder $query) => $query
                ->where('payment_status', PaymentStatus::Paid)
                ->whereNotNull('joined_at')], 'amount')
            ->orderByDesc('starts_at')
            ->paginate(20);

        return Inertia::render('Owner/OpenPlays/Index', [
            'sessions' => $paginator->getCollection()->map(fn (OpenPlay $session) => $this->payload($session)),
            'pagination' => ['previous' => $paginator->previousPageUrl(), 'next' => $paginator->nextPageUrl()],
        ]);
    }

    public function create(TenantContext $context): Response
    {
        Gate::authorize('create', [OpenPlay::class, $context->organization()]);

        return Inertia::render('Owner/OpenPlays/Create', $this->options($context));
    }

    public function store(SaveOpenPlayRequest $request, TenantContext $context, ManageOpenPlay $manager): RedirectResponse
    {
        $session = $manager->create($context->organization(), $request->user(), $request->validated());

        return redirect()->route('owner.open-plays.show', $session)
            ->with('status', $session->status === OpenPlayStatus::Published
                ? 'Open Play published. Players can now hold a spot and pay online.'
                : 'Open Play saved as a draft. Publish it when the details are ready.');
    }

    public function show(OpenPlay $openPlay): Response
    {
        Gate::authorize('view', $openPlay);
        $openPlay->load([
            'venue:id,name,slug,city,province', 'resource:id,name', 'resources:id,name', 'sport:id,name',
            'participants' => fn ($query) => $query->with(['user:id,name,email', 'groupRoot.user:id,name,email', 'groupRoot.payments', 'payments', 'refundRequest'])->orderBy('created_at'),
        ]);
        $openPlay->loadCount(['participants as confirmed_count' => fn (Builder $query) => $query->whereIn('status', $this->confirmedStatuses())]);
        $openPlay->loadCount(['participants as active_hold_count' => fn (Builder $query) => $query
            ->where('status', OpenPlayParticipantStatus::PendingPayment)
            ->where('slot_hold_expires_at', '>', now('UTC'))]);

        return Inertia::render('Owner/OpenPlays/Show', [
            'session' => $this->payload($openPlay),
            'participants' => $openPlay->participants->map(fn (OpenPlayParticipant $participant) => [
                'id' => $participant->getKey(),
                'name' => $participant->displayName(),
                'email' => $participant->user?->email,
                'is_guest' => ! $participant->is_purchaser,
                'purchaser_name' => $participant->is_purchaser ? null : $participant->groupRoot?->user?->name,
                'seat_number' => $participant->seat_number,
                'group_size' => $participant->is_purchaser ? $participant->group_size : null,
                'status' => $participant->status->value,
                'status_label' => $participant->status->label(),
                'payment_status' => $participant->payment_status->value,
                'payment_label' => $participant->payment_status->label(),
                'amount' => $participant->amount,
                'total_paid' => $participant->total_paid,
                'joined_at' => $participant->joined_at?->setTimezone($openPlay->timezone)->format('M j, Y g:i A'),
                'refund_review' => ($participant->is_purchaser ? $participant->payments : $participant->groupRoot?->payments ?? collect())->contains(
                    fn ($payment) => $payment->requires_review,
                ),
                'refund_request' => $participant->refundRequest ? [
                    'id' => $participant->refundRequest->getKey(),
                    'status' => $participant->refundRequest->status->value,
                    'status_label' => $participant->refundRequest->status->label(),
                    'amount' => $participant->refundRequest->amount,
                    'reason' => $participant->refundRequest->reason,
                    'requires_review' => $participant->refundRequest->requires_review,
                ] : null,
            ]),
            'can_mark_attendance' => $openPlay->starts_at->isPast(),
            'can_complete' => $openPlay->ends_at->isPast() && ! in_array($openPlay->status, [OpenPlayStatus::Cancelled, OpenPlayStatus::Completed], true),
            'can_operate' => Gate::allows('operate', $openPlay),
            'can_manage_inventory' => Gate::allows('update', $openPlay),
            'live' => app(RunOpenPlaySession::class)->state($openPlay),
        ]);
    }

    public function edit(OpenPlay $openPlay, TenantContext $context): Response
    {
        Gate::authorize('update', $openPlay);
        $openPlay->load(['venue:id,name', 'resource:id,name', 'resources:id,name', 'sport:id,name']);

        return Inertia::render('Owner/OpenPlays/Edit', [
            ...$this->options($context),
            'session' => $this->payload($openPlay),
        ]);
    }

    public function update(SaveOpenPlayRequest $request, OpenPlay $openPlay, ManageOpenPlay $manager): RedirectResponse
    {
        Gate::authorize('update', $openPlay);
        $manager->update($openPlay, $request->validated());

        return redirect()->route('owner.open-plays.show', $openPlay)->with('status', 'Open Play updated. Paid player price snapshots were preserved.');
    }

    public function publish(OpenPlay $openPlay, ManageOpenPlay $manager): RedirectResponse
    {
        Gate::authorize('update', $openPlay);
        $manager->publish($openPlay);

        return back()->with('status', 'Open Play published. Its court time is now blocked from other reservations.');
    }

    public function cancel(Request $request, OpenPlay $openPlay, ManageOpenPlay $manager): RedirectResponse
    {
        Gate::authorize('update', $openPlay);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $manager->cancel($openPlay, $request->user(), $validated['reason']);

        return back()->with('status', 'Open Play cancelled. Paid participants were notified and their payments were flagged for external refund review.');
    }

    public function attendance(
        Request $request,
        OpenPlay $openPlay,
        OpenPlayParticipant $participant,
        MarkOpenPlayAttendance $attendance,
        RunOpenPlaySession $live,
    ): RedirectResponse {
        Gate::authorize('operate', $openPlay);
        abort_unless($participant->open_play_id === $openPlay->getKey(), 404);
        $validated = $request->validate(['status' => ['required', Rule::in([
            OpenPlayParticipantStatus::CheckedIn->value,
            OpenPlayParticipantStatus::NoShow->value,
        ])]]);
        $updated = $attendance->handle($openPlay, $participant, OpenPlayParticipantStatus::from($validated['status']));
        if ($updated->status === OpenPlayParticipantStatus::CheckedIn) {
            $live->queueParticipant($openPlay, $updated);
        }

        return back()->with('status', 'Attendance updated.');
    }

    public function payment(
        Request $request,
        OpenPlay $openPlay,
        OpenPlayParticipant $participant,
        TenantContext $context,
        TransitionOpenPlayManualPayment $payments,
    ): RedirectResponse {
        Gate::authorize('operate', $openPlay);
        abort_unless($participant->open_play_id === $openPlay->getKey(), 404);

        $validated = $request->validate([
            'status' => ['required', Rule::in([PaymentStatus::Paid->value, PaymentStatus::Failed->value])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $payments->handle(
            $participant->getKey(),
            $context->organization()->getKey(),
            $request->user(),
            PaymentStatus::from($validated['status']),
            $validated['note'] ?? null,
        );

        return back()->with('status', $validated['status'] === PaymentStatus::Paid->value
            ? 'Venue payment recorded.'
            : 'Venue payment marked unpaid and the spot was released.');
    }

    public function complete(Request $request, OpenPlay $openPlay, ManageOpenPlay $manager, RunOpenPlaySession $live): RedirectResponse
    {
        Gate::authorize('operate', $openPlay);

        $fairness = $live->completionFairness($openPlay);
        if ($fairness['requires_completion_confirmation'] && ! $request->boolean('confirm_fairness')) {
            return back()->withErrors([
                'fairness' => "Game counts currently range from {$fairness['lowest_games']} to {$fairness['highest_games']}. Confirm that you want to end the session with this gap.",
            ]);
        }

        $manager->complete($openPlay);

        return back()->with('status', 'Open Play marked completed. Participant and financial history remains available.');
    }

    public function startLive(OpenPlay $openPlay, RunOpenPlaySession $live): RedirectResponse
    {
        Gate::authorize('operate', $openPlay);
        $live->start($openPlay, request()->user());

        return back()->with('status', 'Live queue started. Checked-in players are ready to assign to courts.');
    }

    public function queue(
        Request $request,
        OpenPlay $openPlay,
        OpenPlayParticipant $participant,
        RunOpenPlaySession $live,
    ): RedirectResponse {
        Gate::authorize('operate', $openPlay);
        abort_unless($participant->open_play_id === $openPlay->getKey(), 404);
        $validated = $request->validate(['status' => ['required', Rule::in(['queued', 'paused'])]]);
        $live->setQueueState($openPlay, $participant, $request->user(), $validated['status']);

        return back()->with('status', $validated['status'] === 'paused' ? 'Player paused from the live queue.' : 'Player returned to the live queue.');
    }

    public function startMatch(Request $request, OpenPlay $openPlay, RunOpenPlaySession $live): RedirectResponse
    {
        Gate::authorize('operate', $openPlay);
        $validated = $request->validate([
            'resource_id' => ['required', 'integer'],
            'participant_ids' => ['required', 'array'],
            'participant_ids.*' => ['integer', 'distinct'],
        ]);
        $live->startMatch($openPlay, $request->user(), (int) $validated['resource_id'], $validated['participant_ids']);

        return back()->with('status', 'Court game started. Players will return to the queue when it is finished.');
    }

    public function recommendation(Request $request, OpenPlay $openPlay, RunOpenPlaySession $live): JsonResponse
    {
        Gate::authorize('operate', $openPlay);
        $validated = $request->validate(['resource_id' => ['required', 'integer']]);

        return response()->json($live->recommendation($openPlay, (int) $validated['resource_id']));
    }

    public function finishMatch(OpenPlay $openPlay, OpenPlayLiveMatch $match, RunOpenPlaySession $live): RedirectResponse
    {
        Gate::authorize('operate', $openPlay);
        $live->finishMatch($openPlay, $match, request()->user());

        return back()->with('status', 'Game finished. Players were returned to the back of the queue.');
    }

    private function options(TenantContext $context): array
    {
        return [
            'resources' => CourtResource::query()
                ->where('is_active', true)
                ->whereHas('venue', fn ($query) => $query->where('organization_id', $context->organization()->getKey()))
                ->with(['venue:id,name,organization_id,is_published', 'sport:id,name'])
                ->orderBy('venue_id')->orderBy('name')->get()
                ->map(fn (CourtResource $resource) => [
                    'id' => $resource->getKey(),
                    'label' => "{$resource->venue->name} — {$resource->name} ({$resource->sport->name})",
                    'venue_id' => $resource->venue_id,
                    'sport_id' => $resource->sport_id,
                    'venue' => $resource->venue->name,
                    'court' => $resource->name,
                    'sport' => $resource->sport->name,
                    'is_venue_published' => $resource->venue->is_published,
                ]),
            'skills' => collect(OpenPlaySkillLevel::cases())->map(fn ($value) => ['value' => $value->value, 'label' => $value->label()]),
            'visibilities' => collect(OpenPlayVisibility::cases())->map(fn ($value) => ['value' => $value->value, 'label' => $value->label()]),
            'timezone' => $context->organization()->timezone,
            'hold_minutes' => (int) config('open_play.slot_hold_minutes', 15),
            'cutoff_hours' => (int) config('open_play.cancellation_cutoff_hours', 12),
            'default_date' => now($context->organization()->timezone)->addDay()->toDateString(),
        ];
    }

    private function payload(OpenPlay $session): array
    {
        $courts = $session->relationLoaded('resources') && $session->resources->isNotEmpty()
            ? $session->resources
            : collect([$session->resource])->filter();
        $start = $session->starts_at->setTimezone($session->timezone);
        $end = $session->ends_at->setTimezone($session->timezone);
        $confirmed = (int) ($session->confirmed_count ?? $session->confirmedCount());
        $activeHolds = (int) ($session->active_hold_count ?? $session->participants()
            ->where('status', OpenPlayParticipantStatus::PendingPayment)
            ->where('slot_hold_expires_at', '>', now('UTC'))
            ->count());

        return [
            'id' => $session->getKey(), 'reference' => $session->reference, 'title' => $session->title,
            'description' => $session->description, 'rules' => $session->rules,
            'resource_id' => $session->resource_id,
            'resource_ids' => $courts->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'courts' => $courts->map(fn (CourtResource $resource) => ['id' => $resource->getKey(), 'name' => $resource->name])->values(),
            'venue' => $session->venue?->name,
            'court' => $courts->pluck('name')->join(', '),
            'sport' => $session->sport?->name,
            'session_date' => $start->toDateString(), 'start_time' => $start->format('H:i'), 'end_time' => $end->format('H:i'),
            'date_label' => $start->format('D, M j, Y'), 'time_label' => $start->format('g:i A').'–'.$end->format('g:i A'),
            'timezone' => $session->timezone, 'price_per_player' => $session->price_per_player,
            'capacity' => $session->capacity, 'players_per_court' => $session->players_per_court, 'confirmed_count' => $confirmed,
            'active_hold_count' => $activeHolds,
            'spots_left' => max(0, $session->capacity - $confirmed - $activeHolds),
            'skill_level' => $session->skill_level->value, 'skill_label' => $session->skill_level->label(),
            'visibility' => $session->visibility->value, 'visibility_label' => $session->visibility->label(),
            'status' => $session->status->value, 'status_label' => $session->status->label(),
            'loyalty_eligible' => $session->loyalty_eligible,
            'loyalty_stamps_required' => $session->loyalty_stamps_required,
            'revenue' => $session->revenue ?? $session->participants()
                ->where('payment_status', PaymentStatus::Paid)
                ->whereNotNull('joined_at')
                ->sum('amount'),
            'public_url' => route('marketplace.open-plays.show', $session->reference),
        ];
    }

    private function counts(Builder|Relation $query): Builder|Relation
    {
        return $query->withCount([
            'participants as confirmed_count' => fn (Builder $query) => $query->whereIn('status', $this->confirmedStatuses()),
            'participants as active_hold_count' => fn (Builder $query) => $query
                ->where('status', OpenPlayParticipantStatus::PendingPayment)
                ->where('slot_hold_expires_at', '>', now('UTC')),
        ]);
    }

    /** @return array<int, OpenPlayParticipantStatus> */
    private function confirmedStatuses(): array
    {
        return [OpenPlayParticipantStatus::Confirmed, OpenPlayParticipantStatus::CheckedIn, OpenPlayParticipantStatus::NoShow];
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminResponseRequest;
use App\Http\Requests\EmergencyDayRequest;
use App\Models\AllocationStatus;
use App\Models\EmailDelivery;
use App\Models\EmergencyAllocation;
use App\Models\EmergencyDay;
use App\Models\EmergencyResponse;
use App\Models\KitaYear;
use App\Models\PersonalAccessToken;
use App\Services\CareCommunicationService;
use App\Services\EmergencyAllocationService;
use App\Services\GroupAccessService;
use App\Services\ParentResponseService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EmergencyAllocationController extends Controller
{
    public function __construct(
        private GroupAccessService $access,
        private EmergencyAllocationService $allocations,
        private CareCommunicationService $communication,
    ) {}

    public function newDay(): View
    {
        return view('admin.day-form', [
            'groups' => $this->access->groups(),
            'years' => KitaYear::where('status', 'active')->orderByDesc('starts_on')->get(),
        ]);
    }

    public function storeDay(EmergencyDayRequest $request): RedirectResponse
    {
        $allocation = DB::transaction(function () use ($request): EmergencyAllocation {
            $data = $request->validated();
            KitaYear::whereKey($data['kita_year_id'])->lockForUpdate()->firstOrFail()->ensureActive();
            $existing = EmergencyDay::where('group_id', $data['group_id'])
                ->where('kita_year_id', $data['kita_year_id'])
                ->whereDate('date', $data['date'])->first();
            if ($existing) {
                return $existing->allocations()->latest('id')->firstOrFail();
            }
            $day = EmergencyDay::create(collect($data)->except('response_deadline')->all());

            return $this->allocations->start($day, (int) $data['capacity'], $data['response_deadline'] ?? null);
        });

        if (! $allocation->wasRecentlyCreated) {
            return redirect()->route('allocations.show', $allocation)->withErrors(['date' => 'Für diese Gruppe besteht bereits ein Verfahren an diesem Tag.']);
        }

        return redirect()->route('allocations.show', $allocation)->with('success', 'Verfahren eröffnet. Rückmeldungsanfragen können jetzt versendet werden.');
    }

    public function show(EmergencyAllocation $allocation): View
    {
        Gate::authorize('update', $allocation);

        $allocation = $this->allocations->closeIfExpired($allocation);
        $allocation->load('emergencyDay.kitaYear', 'emergencyDay.group', 'responses.child');
        $participants = $allocation->responses->filter(fn ($response) => $response->participates($allocation));
        $missingChildren = $allocation->emergencyDay->kitaYear->children()
            ->where('group_id', $allocation->emergencyDay->group_id)->where('active', true)
            ->whereNotIn('id', $participants->pluck('child_id'))->get();
        $deliveries = EmailDelivery::where('emergency_allocation_id', $allocation->id)->latest('id')->get();
        $tokens = PersonalAccessToken::whereHas('response', fn ($query) => $query->where('emergency_allocation_id', $allocation->id))
            ->with('parentContact', 'response.child')->latest('id')->get();
        $historical = $allocation->superseded();
        $writable = $allocation->emergencyDay->kitaYear->status === 'active';
        $canRestart = $writable && $allocation->state() === AllocationStatus::Confirmed
            && ! $allocation->emergencyDay->allocations()->where('id', '>', $allocation->id)->exists();

        return view('admin.allocation', compact('allocation', 'participants', 'missingChildren', 'deliveries', 'tokens', 'historical', 'writable', 'canRestart'));
    }

    public function updateResponse(AdminResponseRequest $request, EmergencyResponse $response, ParentResponseService $responses): RedirectResponse
    {
        $responses->saveAsAdministrator($response, $request->validated(), $request->user());

        $message = $response->allocation->refresh()->status === AllocationStatus::Closed->value ? 'Rückmeldung im Namen der Eltern gespeichert. Bitte den Vergabevorschlag neu berechnen.' : 'Rückmeldung im Namen der Eltern gespeichert.';

        return redirect()->route('allocations.show', $response->emergency_allocation_id)->with('success', $message);
    }

    public function correct(Request $request, EmergencyAllocation $allocation): RedirectResponse
    {
        Gate::authorize('update', $allocation);
        $data = $request->validate([
            'correction' => ['required', 'in:capacity,participants'],
            'capacity' => ['required_if:correction,capacity', 'integer', 'min:0', 'max:10000'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $capacity = $data['correction'] === 'capacity' ? (int) $data['capacity'] : null;
        $this->allocations->correct($allocation, $capacity, $data['reason']);

        return back()->with('success', $capacity === null
            ? 'Teilnehmer und ungeklärte Ansprüche aktualisiert. Bitte bei Bedarf die Phase öffnen und fehlende Antworten anfordern.'
            : 'Kapazität aktualisiert. Bitte den Vorschlag neu berechnen.');
    }

    public function updateDeadline(Request $request, EmergencyAllocation $allocation): RedirectResponse
    {
        Gate::authorize('update', $allocation);
        $data = $request->validate(['response_deadline' => ['present', 'nullable', 'date', 'after:now']], ['response_deadline.after' => 'Die Rückmeldefrist muss in der Zukunft liegen.']);
        $this->allocations->updateResponseDeadline($allocation, $data['response_deadline']);

        return back()->with('success', 'Rückmeldefrist gespeichert. Bestehende Rückmeldungen bleiben erhalten.');
    }

    public function reopenResponses(Request $request, EmergencyAllocation $allocation): RedirectResponse
    {
        Gate::authorize('update', $allocation);
        $data = $request->validate(['response_deadline' => ['present', 'nullable', 'date', 'after:now']], ['response_deadline.after' => 'Die Rückmeldefrist muss in der Zukunft liegen.']);
        $this->allocations->reopenResponses($allocation, $data['response_deadline'], $request->user());

        return back()->with('success', 'Rückmeldungsphase wieder eröffnet. Bisherige Antworten bleiben erhalten. Es wurden keine neuen E-Mails beauftragt.');
    }

    public function action(Request $request, EmergencyAllocation $allocation): RedirectResponse
    {
        Gate::authorize('update', $allocation);
        $data = $request->validate([
            'action' => ['required', 'in:close,propose,confirm,discard,request,remind'],
            'confirmation' => ['required_if:action,confirm', 'accepted_if:action,confirm'],
            'proposal_hash' => ['required_if:action,confirm,discard', 'nullable', 'string', 'size:64'],
        ]);
        match ($data['action']) {
            'close' => $this->allocations->close($allocation),
            'propose' => $this->allocations->propose($allocation),
            'confirm' => $this->allocations->confirm($allocation, $request->user(), $data['proposal_hash'] ?? null),
            'discard' => $this->allocations->discard($allocation, expectedProposalHash: $data['proposal_hash']),
            'request' => $this->communication->requestResponses($allocation),
            'remind' => $this->communication->requestResponses($allocation, true),
            default => abort(422),
        };

        return back()->with('success', match ($data['action']) {
            'close' => 'Rückmeldungsphase geschlossen.',
            'propose' => 'Vorschlag berechnet. Bitte prüfen Sie die Vergabe.',
            'confirm' => 'Vergabe verbindlich bestätigt.',
            'discard' => 'Vorschlag verworfen.',
            'request' => 'Anfragen für teilnehmende Familien vorgemerkt.',
            'remind' => 'Erinnerungen für fehlende Antworten vorgemerkt.',
        });
    }

    public function restart(Request $request, EmergencyAllocation $allocation): RedirectResponse
    {
        Gate::authorize('update', $allocation);
        $data = $request->validate([
            'capacity' => ['required', 'integer', 'min:0', 'max:10000'],
            'reason' => ['required', 'string', 'max:2000'],
            'response_deadline' => ['nullable', 'date', 'after:now'],
        ]);
        $new = $this->allocations->start($allocation->emergencyDay, (int) $data['capacity'], $data['response_deadline'] ?? null, $allocation, $data['reason']);

        return redirect()->route('allocations.show', $new)->with('success', 'Neues Verfahren erstellt. Die vorherige Vergabe bleibt erhalten.');
    }
}

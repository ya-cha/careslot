<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminResponseRequest;
use App\Http\Requests\EmergencyDayRequest;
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
        return view('admin.day-form', ['groups' => $this->access->groups(), 'years' => KitaYear::where('status', 'active')->orderByDesc('starts_on')->get()]);
    }

    public function storeDay(EmergencyDayRequest $request): RedirectResponse
    {
        $allocation = DB::transaction(function () use ($request): EmergencyAllocation {
            $data = $request->validated();
            $day = EmergencyDay::create(collect($data)->except('response_deadline')->all());

            return $this->allocations->start($day, (int) $data['capacity'], $data['response_deadline'] ?? null);
        });

        return redirect()->route('allocations.show', $allocation)->with('success', 'Verfahren eröffnet. Rückmeldungsanfragen können jetzt versendet werden.');
    }

    public function show(EmergencyAllocation $allocation): View
    {
        Gate::authorize('update', $allocation);

        $allocation = $this->allocations->closeIfExpired($allocation);

        return view('admin.allocation', ['allocation' => $allocation->load('emergencyDay.kitaYear', 'responses.child', 'results.child'), 'deliveries' => EmailDelivery::where('emergency_allocation_id', $allocation->id)->orderByDesc('id')->get(), 'tokens' => PersonalAccessToken::whereHas('response', fn ($query) => $query->where('emergency_allocation_id', $allocation->id))->with('parentContact', 'response.child')->orderByDesc('id')->get()]);
    }

    public function updateResponse(AdminResponseRequest $request, EmergencyResponse $response, ParentResponseService $responses): RedirectResponse
    {
        $responses->saveAsAdministrator($response, $request->validated(), $request->user());

        $message = $response->allocation->refresh()->status === 'closed' ? 'Rückmeldung im Namen der Eltern gespeichert. Bitte den Vergabevorschlag neu berechnen.' : 'Rückmeldung im Namen der Eltern gespeichert.';

        return redirect()->route('allocations.show', $response->emergency_allocation_id)->with('success', $message);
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
        $data = $request->validate(['action' => ['required', 'in:close,propose,confirm,discard,request,remind'], 'confirmation' => ['required_if:action,confirm', 'accepted_if:action,confirm'], 'proposal_hash' => ['required_if:action,confirm', 'nullable', 'string', 'size:64']]);
        match ($data['action']) {
            'close' => $this->allocations->close($allocation),
            'propose' => $this->allocations->propose($allocation),
            'confirm' => $this->allocations->confirm($allocation, $request->user(), $data['proposal_hash'] ?? null),
            'discard' => $this->allocations->discard($allocation),
            'request' => $this->communication->requestResponses($allocation),
            'remind' => $this->communication->requestResponses($allocation, true),
            default => abort(422),
        };

        return back()->with('success', 'Aktion erfolgreich gespeichert. Versandaufträge werden durch die Queue verarbeitet.');
    }

    public function restart(Request $request, EmergencyAllocation $allocation): RedirectResponse
    {
        Gate::authorize('update', $allocation);
        $data = $request->validate(['capacity' => ['required', 'integer', 'min:0', 'max:10000'], 'reason' => ['required', 'string', 'max:2000'], 'response_deadline' => ['nullable', 'date', 'after:now']]);
        $new = $this->allocations->start($allocation->emergencyDay, (int) $data['capacity'], $data['response_deadline'] ?? null, $allocation, $data['reason']);

        return redirect()->route('allocations.show', $new)->with('success', 'Neues Verfahren erstellt. Die vorherige Vergabe bleibt erhalten.');
    }
}

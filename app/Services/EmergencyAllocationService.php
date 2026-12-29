<?php

namespace App\Services;

use App\Models\AllocationStatus;
use App\Models\ClaimStatus;
use App\Models\DeliveryKind;
use App\Models\EmailDelivery;
use App\Models\EmergencyAllocation;
use App\Models\EmergencyDay;
use App\Models\KitaYear;
use App\Models\User;
use App\Models\WaitingListMovement;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmergencyAllocationService
{
    public function __construct(private RegularEntitlementService $entitlements, private AuditService $audit, private CareCommunicationService $communication, private WaitingListService $waitingList) {}

    public function start(EmergencyDay $day, int $capacity, ?string $deadline = null, ?EmergencyAllocation $previous = null, ?string $reason = null): EmergencyAllocation
    {
        return DB::transaction(function () use ($day, $capacity, $deadline, $previous, $reason): EmergencyAllocation {
            $year = KitaYear::whereKey($day->kita_year_id)->lockForUpdate()->firstOrFail();
            $year->ensureActive();
            $list = $this->waitingList->groupYear($year, $day->group_id);
            if (! $list->waiting_list_initialized_at) {
                $this->fail('Zuerst die alphabetische Grundliste des Kita-Jahres erstellen.');
            }
            if ($capacity < 0 || $day->date->lt($year->starts_on) || $day->date->gt($year->ends_on) || $day->date->isoWeekday() > 5) {
                $this->fail('Ungültige Kapazität oder Datum außerhalb der Betreuungstage des Kita-Jahres.');
            }
            if ($day->allocations()->where('status', '!=', AllocationStatus::Confirmed->value)->exists()) {
                $this->fail('Für diesen Tag läuft bereits ein Verfahren.');
            }
            $latest = $day->allocations()->latest('id')->first();
            if (($latest && (! $previous || $previous->id !== $latest->id)) || ($previous && ($previous->emergency_day_id !== $day->id || $previous->status !== AllocationStatus::Confirmed->value || ! $reason))) {
                $this->fail('Ein neues Verfahren muss auf den letzten bestätigten Vorgang verweisen und begründet werden.');
            }
            $allocation = $day->allocations()->create([
                'capacity' => $capacity,
                'previous_allocation_id' => $previous?->id,
                'reason' => $reason,
                'response_deadline' => $deadline,
                'status' => AllocationStatus::Responses->value,
            ]);
            $this->syncParticipants($allocation);
            $day->update(['capacity' => $capacity, 'status' => 'open']);
            $this->audit->record('allocation.started', $allocation, ['capacity' => $capacity, 'previous' => $previous?->id, 'reason' => $reason]);

            return $allocation;
        });
    }

    private function syncParticipants(EmergencyAllocation $allocation): bool
    {
        $day = $allocation->emergencyDay;
        $responses = $allocation->responses()->get()->keyBy('child_id');
        $children = $day->kitaYear->children()->where('group_id', $day->group_id)
            ->where('active', true)->with('assignments')->orderBy('id')->get();
        $changed = false;
        $errors = [];
        foreach ($children as $child) {
            $response = $responses->get($child->id);
            if ($response && $response->claim_snapshot['status'] !== ClaimStatus::Ambiguous->value) {
                continue;
            }
            $claim = $this->entitlements->evaluate($child, $day);
            if ($claim['status'] === ClaimStatus::Ambiguous->value) {
                $errors['claim.'.$child->id] = "Anspruch für {$child->first_name} {$child->last_name} am ".$day->date->format('d.m.Y').' prüfen.';

                continue;
            }
            $changed = true;
            if ($response) {
                $before = $response->claim_snapshot;
                $response->update(['claim_snapshot' => $claim]);
                $this->audit->record('response.claim_repaired', $response, ['before' => $before, 'after' => $claim]);
            } else {
                $created = $allocation->responses()->create(['child_id' => $child->id, 'claim_snapshot' => $claim]);
                if (! $allocation->wasRecentlyCreated) {
                    $this->audit->record('response.added', $created, ['child_id' => $child->id]);
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $changed;
    }

    public function correct(EmergencyAllocation $allocation, ?int $capacity, string $reason): void
    {
        DB::transaction(function () use ($allocation, $capacity, $reason): void {
            $allocation = $this->locked($allocation);
            if ($allocation->status === AllocationStatus::Confirmed->value) {
                $this->fail('Bestätigte Vergaben können nicht geändert werden.');
            }
            if ($capacity === null && ! $this->syncParticipants($allocation)) {
                $this->fail('Alle aktiven Kinder sind bereits mit geklärten Ansprüchen erfasst.');
            }
            if ($capacity === $allocation->capacity) {
                $this->fail('Die Kapazität ist unverändert.');
            }
            if ($allocation->status === AllocationStatus::Proposed->value) {
                $this->discard($allocation, $reason);
            }
            if ($capacity === null) {
                $this->audit->record('allocation.participants_updated', $allocation, ['reason' => $reason]);

                return;
            }
            $before = $allocation->capacity;
            $allocation->update(['capacity' => $capacity]);
            $allocation->emergencyDay->update(['capacity' => $capacity]);
            $this->audit->record('allocation.capacity_updated', $allocation, ['before' => $before, 'after' => $capacity, 'reason' => $reason]);
        });
    }

    public function updateResponseDeadline(EmergencyAllocation $allocation, ?string $deadline): void
    {
        DB::transaction(function () use ($allocation, $deadline): void {
            $allocation = $this->locked($allocation);
            if (! $allocation->acceptsResponses()) {
                throw ValidationException::withMessages(['response_deadline' => 'Die Rückmeldefrist kann nur während einer offenen Rückmeldungsphase geändert werden.']);
            }
            $newDeadline = $deadline !== null ? Date::parse($deadline) : null;
            if ($newDeadline !== null && $newDeadline->lte(now())) {
                throw ValidationException::withMessages(['response_deadline' => 'Die Rückmeldefrist muss in der Zukunft liegen.']);
            }
            $before = $allocation->response_deadline?->toIso8601String();
            $allocation->update(['response_deadline' => $newDeadline]);
            $this->updatePendingDeadlines($allocation);
            $this->audit->record('responses.deadline_updated', $allocation, [
                'before' => $before,
                'after' => $allocation->response_deadline?->toIso8601String(),
            ]);
        });
    }

    public function reopenResponses(EmergencyAllocation $allocation, ?string $deadline, User $administrator): void
    {
        abort_unless($administrator->managesGroup($allocation->emergencyDay->group_id), 404);

        DB::transaction(function () use ($allocation, $deadline): void {
            $allocation = $this->locked($allocation);
            $expired = $allocation->responsesExpired();
            if (! in_array($allocation->status, [AllocationStatus::Closed->value, AllocationStatus::Proposed->value], true) && ! $expired) {
                $this->fail($allocation->status === AllocationStatus::Confirmed->value
                    ? 'Die Vergabe ist bereits bestätigt. Änderungen erfordern ein neues Verfahren.'
                    : 'Die Rückmeldungsphase ist bereits offen.');
            }
            $newDeadline = $deadline !== null ? Date::parse($deadline) : null;
            if ($newDeadline !== null && $newDeadline->lte(now())) {
                throw ValidationException::withMessages(['response_deadline' => 'Die Rückmeldefrist muss in der Zukunft liegen.']);
            }
            $before = [
                'status' => $allocation->status,
                'response_deadline' => $allocation->response_deadline?->toIso8601String(),
                'responses_closed_at' => $allocation->responses_closed_at?->toIso8601String(),
            ];
            $proposalDiscarded = $allocation->status === AllocationStatus::Proposed->value;
            if ($proposalDiscarded) {
                $this->discard($allocation, reason: 'Rückmeldungsphase wieder eröffnet.');
            }
            $allocation->update([
                'status' => AllocationStatus::Responses->value,
                'response_deadline' => $newDeadline,
                'responses_closed_at' => null,
                'proposal' => null,
                'source_revision' => null,
                'calculated_at' => null,
            ]);
            $this->updatePendingDeadlines($allocation);
            $this->audit->record('responses.reopened', $allocation, [
                'before' => $before,
                'response_deadline' => $allocation->response_deadline?->toIso8601String(),
                'proposal_discarded' => $proposalDiscarded,
            ]);
        });
    }

    private function updatePendingDeadlines(EmergencyAllocation $allocation): void
    {
        foreach (EmailDelivery::where('emergency_allocation_id', $allocation->id)->pending()->whereIn('kind', [DeliveryKind::Request->value, DeliveryKind::Reminder->value])->get() as $delivery) {
            $payload = $delivery->payload;
            $payload['deadline'] = $allocation->response_deadline?->format('d.m.Y H:i');
            $delivery->update(['payload' => $payload]);
        }
    }

    public function closeIfExpired(EmergencyAllocation $allocation): EmergencyAllocation
    {
        if (! $allocation->responsesExpired() || $allocation->emergencyDay->kitaYear->status !== 'active') {
            return $allocation;
        }

        return $this->close($allocation, onlyIfExpired: true);
    }

    public function close(EmergencyAllocation $allocation, bool $onlyIfExpired = false): EmergencyAllocation
    {
        return DB::transaction(function () use ($allocation, $onlyIfExpired): EmergencyAllocation {
            $allocation = $this->locked($allocation);
            if ($allocation->status === AllocationStatus::Responses->value && (! $onlyIfExpired || $allocation->responsesExpired())) {
                $this->closeLocked($allocation);
            }

            return $allocation;
        });
    }

    private function closeLocked(EmergencyAllocation $allocation): void
    {
        $allocation->update(['status' => AllocationStatus::Closed->value, 'responses_closed_at' => now()]);
        $this->audit->record('responses.closed', $allocation, [
            'missing' => $allocation->responses()->participating()->whereNull('responded_at')->count(),
            'deadline' => $allocation->response_deadline?->toIso8601String(),
        ]);
    }

    /** @return array<string, mixed> */
    public function propose(EmergencyAllocation $allocation): array
    {
        return DB::transaction(function () use ($allocation): array {
            $allocation = $this->locked($allocation);
            if ($allocation->status === AllocationStatus::Proposed->value) {
                return $allocation->proposal;
            }
            if ($allocation->responsesExpired()) {
                $this->closeLocked($allocation);
            }
            if ($allocation->status !== AllocationStatus::Closed->value) {
                $this->fail('Die Rückmeldungsphase muss vor der Berechnung geschlossen werden.');
            }
            $year = $allocation->emergencyDay->kitaYear;
            $list = $this->waitingList->groupYear($year, $allocation->emergencyDay->group_id);
            $entries = $year->waitingListEntries()->where('group_id', $allocation->emergencyDay->group_id)->orderBy('position')->get();
            $positions = $entries->pluck('position', 'child_id');
            $responses = $allocation->responses()->with('child')->orderBy('child_id')->get()->keyBy('child_id');
            $rows = [];
            foreach ($responses as $response) {
                $claim = $response->claim_snapshot;
                $active = $response->participates($allocation);
                if ($active && $claim['status'] === ClaimStatus::Ambiguous->value) {
                    $this->fail('Anspruchsregeln für '.$response->child->first_name.' '.$response->child->last_name.' fehlen oder sind widersprüchlich.');
                }
                $eligible = $response->claimStatus()->regular();
                $regular = $active && $eligible;
                $awarded = $regular && $response->regular_needed !== false;
                $position = $positions->get($response->child_id);
                $rows[$response->child_id] = [
                    'child_id' => $response->child_id,
                    'name' => $response->child->first_name.' '.$response->child->last_name,
                    'phase' => $awarded ? 1 : null,
                    'awarded' => $awarded,
                    'offered' => $regular,
                    'takes_place' => $awarded,
                    'original_position' => $position,
                    'new_position' => $position,
                    'reason' => match (true) {
                        ! $active => 'Kind ist ausgeschieden oder hat die Gruppe gewechselt.',
                        ! $regular => 'Kein regulärer Platz.',
                        ! $awarded => 'Regulären Platz freigegeben; Wartelistenposition bleibt erhalten.',
                        ! $response->responded_at => 'Keine Rückmeldung: regulärer Standardanspruch bleibt bestehen.',
                        default => 'Regulärer Platz benötigt.',
                    },
                    'snapshot' => [
                        'claim' => $claim,
                        'regular' => $regular,
                        'response' => [
                            'regular_needed' => $response->regular_needed,
                            'waiting_needed' => $response->waiting_needed,
                            'responded_at' => $response->responded_at?->toIso8601String(),
                        ],
                    ],
                ];
            }
            $remaining = $allocation->capacity - count(array_filter($rows, fn ($row) => $row['awarded']));
            if ($remaining < 0) {
                $this->fail('Die benötigten regulären Ansprüche überschreiten die Kapazität. Keine automatische Kürzung möglich.');
            }
            $moved = [];
            foreach ($entries as $entry) {
                $id = $entry->child_id;
                if (! isset($rows[$id]) || ! $responses[$id]->participates($allocation) || $rows[$id]['snapshot']['regular']) {
                    continue;
                }
                $needs = $rows[$id]['snapshot']['response']['waiting_needed'];
                $rows[$id]['offered'] = $remaining > 0;
                $rows[$id]['reason'] = ! $needs ? 'Kein Nachrückbedarf gemeldet; Position bleibt erhalten.' : 'Kapazität durch vorrangige Kinder ausgeschöpft.';
                if ($remaining > 0 && $needs) {
                    $rows[$id] = array_replace($rows[$id], ['awarded' => true, 'takes_place' => true, 'phase' => 2, 'reason' => 'Nachrückplatz nach Wartelistenreihenfolge; Verschiebung erst bei Bestätigung.']);
                    $remaining--;
                    $moved[] = $id;
                }
            }
            $order = array_merge(array_diff($entries->pluck('child_id')->all(), $moved), $moved);
            foreach ($order as $index => $id) {
                if ($moved !== [] && isset($rows[$id])) {
                    $rows[$id]['new_position'] = $index + 1;
                }
            }
            $proposal = [
                'capacity' => $allocation->capacity,
                'remaining' => $remaining,
                'rows' => array_values($rows),
                'waiting_order' => $order,
                'moved' => $moved,
            ];
            $allocation->update([
                'status' => AllocationStatus::Proposed->value,
                'source_revision' => $list->revision,
                'calculated_at' => now(),
                'proposal' => $proposal,
            ]);
            $this->audit->record('allocation.proposed', $allocation, ['remaining' => $remaining, 'moved' => $moved]);

            return $proposal;
        });
    }

    public function confirm(EmergencyAllocation $allocation, User $administrator, ?string $expectedProposalHash = null): void
    {
        abort_unless($administrator->managesGroup($allocation->emergencyDay->group_id), 403);
        DB::transaction(function () use ($allocation, $administrator, $expectedProposalHash): void {
            $allocation = $this->locked($allocation);
            if ($allocation->status === AllocationStatus::Confirmed->value) {
                return;
            }
            if ($allocation->status !== AllocationStatus::Proposed->value) {
                $this->fail('Es liegt kein bestätigbarer Vorschlag vor.');
            }
            $this->ensureCurrentProposal($allocation, $expectedProposalHash, confirming: true);
            $year = $allocation->emergencyDay->kitaYear;
            $list = $this->waitingList->groupYear($year, $allocation->emergencyDay->group_id);
            if ($list->revision !== $allocation->source_revision) {
                $this->fail('Stammdaten oder Warteliste haben sich geändert. Vorschlag verwerfen und neu berechnen.');
            }
            $proposal = $allocation->proposal;
            if (count(array_filter($proposal['rows'], fn ($row) => $row['awarded'])) > $allocation->capacity) {
                $this->fail('Die Kapazität darf nicht überschritten werden.');
            }
            $entries = $year->waitingListEntries()->where('group_id', $allocation->emergencyDay->group_id)->orderBy('position')->lockForUpdate()->get();
            $before = $entries->pluck('position', 'child_id');
            if ($proposal['moved']) {
                $this->waitingList->applyOrder($list, $entries, $proposal['waiting_order']);
            }
            foreach ($proposal['rows'] as $row) {
                $result = $row;
                unset($result['name']);
                $allocation->results()->create($result);
            }
            $moved = array_flip($proposal['moved']);
            foreach ($entries as $entry) {
                if ($before[$entry->child_id] !== $entry->position) {
                    WaitingListMovement::create([
                        'emergency_allocation_id' => $allocation->id,
                        'child_id' => $entry->child_id,
                        'original_position' => $before[$entry->child_id],
                        'new_position' => $entry->position,
                        'reason' => isset($moved[$entry->child_id])
                            ? 'Nachrückplatz in Anspruch genommen.'
                            : 'Positionsänderung durch Nachrücken anderer Kinder.',
                    ]);
                }
            }
            $allocation->update(['status' => AllocationStatus::Confirmed->value, 'confirmed_at' => now(), 'confirmed_by' => $administrator->id]);
            $allocation->emergencyDay->update(['status' => 'completed']);
            $this->communication->queueResults($allocation);
            $this->audit->record('allocation.confirmed', $allocation, ['proposal' => $proposal]);
        }, 3);
    }

    private function ensureCurrentProposal(EmergencyAllocation $allocation, ?string $expectedProposalHash, bool $confirming = false): void
    {
        if ($expectedProposalHash !== null && ! hash_equals($allocation->proposalHash() ?? '', $expectedProposalHash)) {
            $this->fail($confirming
                ? 'Der Vorschlag hat sich geändert. Bitte den aktuellen Vorschlag erneut prüfen und bestätigen.'
                : 'Der Vorschlag hat sich geändert. Bitte den aktuellen Vorschlag erneut prüfen.');
        }
    }

    public function discard(EmergencyAllocation $allocation, ?string $reason = null, ?string $expectedProposalHash = null): void
    {
        $expectedProposalHash ??= $allocation->proposalHash();
        DB::transaction(function () use ($allocation, $reason, $expectedProposalHash): void {
            $allocation = $this->locked($allocation);
            if ($allocation->status !== AllocationStatus::Proposed->value) {
                $this->fail('Nur ein unverbindlicher Vorschlag kann verworfen werden.');
            }
            $this->ensureCurrentProposal($allocation, $expectedProposalHash);
            $this->audit->record('allocation.proposal_discarded', $allocation, ['proposal' => $allocation->proposal, 'reason' => $reason]);
            $allocation->update(['status' => AllocationStatus::Closed->value, 'proposal' => null, 'source_revision' => null, 'calculated_at' => null]);
        });
    }

    public function locked(EmergencyAllocation $allocation): EmergencyAllocation
    {
        KitaYear::whereKey($allocation->emergencyDay->kita_year_id)->lockForUpdate()->firstOrFail()->ensureActive();

        return EmergencyAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['allocation' => $message]);
    }
}

<?php

namespace App\Services;

use App\Models\AllocationStatus;
use App\Models\DeliveryKind;
use App\Models\EmailDelivery;
use App\Models\EmergencyAllocation;
use App\Models\EmergencyResponse;
use App\Models\KitaYear;
use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CareCommunicationService
{
    public function __construct(private AuditService $audit) {}

    public function requestResponses(EmergencyAllocation $allocation, bool $reminder = false): void
    {
        DB::transaction(function () use ($allocation, $reminder): void {
            KitaYear::whereKey($allocation->emergencyDay->kita_year_id)->lockForUpdate()->firstOrFail()->ensureActive();
            $allocation = EmergencyAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            if (! $allocation->acceptsResponses()) {
                throw ValidationException::withMessages(['mail' => 'Rückmeldungsphase bereits geschlossen.']);
            }
            foreach ($allocation->responses()->with('child.family.contacts')->get() as $response) {
                if (! $response->participates($allocation) || ($reminder && $response->responded_at)) {
                    continue;
                }
                foreach ($response->child->family->contacts as $contact) {
                    $this->prepare($allocation, $response, $contact->id, $contact->email, $reminder ? DeliveryKind::Reminder : DeliveryKind::Request);
                }
            }
            $this->audit->record($reminder ? 'mail.reminders_requested' : 'mail.responses_requested', $allocation);
        });
    }

    public function queueResults(EmergencyAllocation $allocation): void
    {
        $results = $allocation->results()->get()->keyBy('child_id');
        foreach ($allocation->responses()->with('child.family.contacts')->get() as $response) {
            if (! $response->participates($allocation)) {
                continue;
            }
            foreach ($response->child->family->contacts as $contact) {
                $this->prepare($allocation, $response, $contact->id, $contact->email, DeliveryKind::Result, $results->get($response->child_id)->awarded ?? false);
            }
        }
    }

    /** @return array<string,mixed> */
    public function currentPayload(EmailDelivery $delivery): array
    {
        $payload = $delivery->payload;
        $token = PersonalAccessToken::with('parentContact', 'response.child', 'response.allocation.emergencyDay')
            ->where('token_hash', hash('sha256', $payload['token']))->first();
        if (! $token || $token->revoked_at || $token->expires_at?->lte(now())) {
            throw ValidationException::withMessages(['mail' => 'Persönlicher Link widerrufen oder abgelaufen. Versand abgebrochen.']);
        }
        $response = $token->response;
        $allocation = $response->allocation;
        $contact = $token->parentContact;
        if (! $response->participates($allocation) || $contact->family_id !== $response->child->family_id
            || $contact->email !== $payload['email'] || $delivery->parent_contact_id !== $contact->id
            || $delivery->emergency_allocation_id !== $allocation->id) {
            throw ValidationException::withMessages(['mail' => 'Kind oder Kontakt nimmt nicht mehr teil.']);
        }
        if ($delivery->deliveryKind() === DeliveryKind::Result) {
            if ($allocation->status !== AllocationStatus::Confirmed->value || $allocation->superseded()) {
                throw ValidationException::withMessages(['mail' => 'Das Ergebnis ist nicht mehr aktuell.']);
            }
            $result = $allocation->results()->where('child_id', $response->child_id)->sole();
            $payload['awarded'] = $result->awarded;
            $payload['reason'] = $result->reason;
            $payload['replacement'] = $allocation->previous_allocation_id !== null;
        } elseif (! $allocation->acceptsResponses()) {
            throw ValidationException::withMessages(['mail' => 'Die Rückmeldungsphase ist geschlossen.']);
        } elseif ($delivery->deliveryKind() === DeliveryKind::Reminder && $response->responded_at) {
            throw ValidationException::withMessages(['mail' => 'Die Rückmeldung liegt bereits vor.']);
        }
        $payload['child_name'] = $response->child->first_name.' '.$response->child->last_name;
        $payload['deadline'] = $allocation->response_deadline?->format('d.m.Y H:i');
        $payload['care_time'] = $allocation->emergencyDay->careTimeLabel();
        $payload['care'] = $response->claim_snapshot;

        return $payload;
    }

    private function prepare(EmergencyAllocation $allocation, EmergencyResponse $response, int $contactId, string $email, DeliveryKind $kind, bool $awarded = false): void
    {
        $key = $kind === DeliveryKind::Result ? 'result:'.$allocation->id.':'.$response->id.':'.$contactId : bin2hex(random_bytes(16));
        if (EmailDelivery::where('deduplication_key', $key)->exists()) {
            return;
        }
        $plainToken = bin2hex(random_bytes(32));
        PersonalAccessToken::create([
            'emergency_response_id' => $response->id,
            'parent_contact_id' => $contactId,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => $allocation->emergencyDay->date->endOfDay()->addDays(30),
        ]);
        EmailDelivery::create([
            'emergency_allocation_id' => $allocation->id,
            'parent_contact_id' => $contactId,
            'deduplication_key' => $key,
            'kind' => $kind->value,
            'payload' => [
                'email' => $email,
                'token' => $plainToken,
                'child_name' => $response->child->first_name.' '.$response->child->last_name,
                'date' => $allocation->emergencyDay->date->format('d.m.Y'),
                'deadline' => $allocation->response_deadline?->format('d.m.Y H:i'),
                'awarded' => $awarded,
                'care' => $response->claim_snapshot,
                'care_time' => $allocation->emergencyDay->careTimeLabel(),
            ],
        ]);
    }
}

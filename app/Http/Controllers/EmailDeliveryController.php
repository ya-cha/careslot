<?php

namespace App\Http\Controllers;

use App\Models\EmailDelivery;
use App\Models\EmergencyAllocation;
use App\Models\PersonalAccessToken;
use App\Services\AuditService;
use App\Services\EmergencyAllocationService;
use App\Services\GroupAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EmailDeliveryController extends Controller
{
    public function __construct(
        private GroupAccessService $access,
        private AuditService $audit,
        private EmergencyAllocationService $allocations,
    ) {}

    public function revoke(PersonalAccessToken $token): RedirectResponse
    {
        $this->access->authorize($token->response->allocation->emergencyDay->group_id);
        DB::transaction(function () use ($token): void {
            $this->allocations->locked($token->response->allocation);
            $token->update(['revoked_at' => now()]);
            $this->audit->record('access.revoked', $token, ['parent_contact_id' => $token->parent_contact_id]);
        });

        return back()->with('success', 'Persönlicher Link widerrufen.');
    }

    public function copyLink(PersonalAccessToken $token): JsonResponse
    {
        Gate::authorize('update', $token->response->allocation);
        abort_if($token->revoked_at || ($token->expires_at && $token->expires_at->lte(now())), 422, 'Dieser Link ist widerrufen oder abgelaufen.');

        $deliveries = EmailDelivery::where('emergency_allocation_id', $token->response->emergency_allocation_id)
            ->where('parent_contact_id', $token->parent_contact_id)->latest('id')->cursor();
        foreach ($deliveries as $delivery) {
            $plainToken = $delivery->payload['token'] ?? null;
            if (is_string($plainToken) && hash_equals($token->token_hash, hash('sha256', $plainToken))) {
                return response()->json(['url' => route('parent.show', $plainToken)])
                    ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
            }
        }

        abort(404, 'Der ursprüngliche Link ist nicht mehr verfügbar. Bitte eine neue Rückmeldungsanfrage versenden.');
    }

    public function resend(EmailDelivery $delivery): RedirectResponse
    {
        $this->access->authorize(EmergencyAllocation::findOrFail($delivery->emergency_allocation_id)->emergencyDay->group_id);
        DB::transaction(function () use ($delivery): void {
            $allocation = $this->allocations->locked(EmergencyAllocation::findOrFail($delivery->emergency_allocation_id));
            $reason = $delivery->skipReason();
            if ($reason !== null) {
                throw ValidationException::withMessages(['mail' => $reason]);
            }
            $payload = $delivery->payload;
            if ($delivery->kind !== 'result') {
                $payload['deadline'] = $allocation->response_deadline?->format('d.m.Y H:i');
            }
            $copy = EmailDelivery::create(['emergency_allocation_id' => $delivery->emergency_allocation_id, 'parent_contact_id' => $delivery->parent_contact_id, 'deduplication_key' => 'resend:'.bin2hex(random_bytes(16)), 'kind' => $delivery->kind, 'payload' => $payload]);
            $this->audit->record('mail.resent', $copy, ['original_delivery_id' => $delivery->id]);
        });

        return back()->with('success', 'E-Mail erneut zum Versand vorgemerkt.');
    }
}

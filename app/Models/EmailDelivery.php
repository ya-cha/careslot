<?php

namespace App\Models;

use App\Jobs\SendCareEmail;
use Carbon\CarbonImmutable;
use Database\Factories\EmailDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * @property array<string, mixed> $payload
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $skipped_at
 */
#[Fillable(['emergency_allocation_id', 'parent_contact_id', 'deduplication_key', 'kind', 'payload', 'attempts', 'sent_at', 'last_error', 'skipped_at', 'skip_reason'])]
class EmailDelivery extends Model
{
    /** @use HasFactory<EmailDeliveryFactory> */
    use HasFactory;

    protected $hidden = ['payload'];

    protected static function booted(): void
    {
        static::created(function (EmailDelivery $delivery): void {
            if ($delivery->sent_at !== null || $delivery->skipped_at !== null) {
                return;
            }

            // Defer even the unique job lock until the outer transaction commits.
            $id = $delivery->id;
            $delivery->getConnection()->afterCommit(static function () use ($id): void {
                // A failed push must not abort the remaining callbacks. The hourly
                // outbox sweep will pick up any deliveries that missed the queue.
                try {
                    SendCareEmail::dispatch($id);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        });
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereNull('sent_at')->whereNull('skipped_at');
    }

    public function skipReason(): ?string
    {
        $access = PersonalAccessToken::where('token_hash', hash('sha256', $this->payload['token']))
            ->where('parent_contact_id', $this->parent_contact_id)
            ->first();
        if (! $access || $access->revoked_at || $access->expires_at?->lte(now())) {
            return 'Persönlicher Link ungültig, widerrufen oder abgelaufen.';
        }

        $response = $access->response;
        if ($response->emergency_allocation_id !== $this->emergency_allocation_id) {
            return 'Persönlicher Link gehört zu einem anderen Verfahren.';
        }
        if ($this->kind === 'result') {
            return null;
        }
        if (! $response->allocation->acceptsResponses()) {
            return 'Die Rückmeldungsphase ist geschlossen.';
        }
        if ($this->kind === 'reminder' && $response->responded_at !== null) {
            return 'Die Rückmeldung liegt bereits vor.';
        }

        return null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'sent_at' => 'immutable_datetime', 'skipped_at' => 'immutable_datetime'];
    }
}

<?php

namespace App\Jobs;

use App\Models\EmailDelivery;
use App\Notifications\CareMessage;
use App\Services\CareCommunicationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendCareEmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $tries = 4;

    public int $timeout = 45;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $deliveryId) {}

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    public function handle(): void
    {
        Cache::lock('care-email:'.$this->deliveryId, 60)->block(5, function (): void {
            $delivery = EmailDelivery::pending()->find($this->deliveryId);
            if (! $delivery) {
                return;
            }
            try {
                $payload = app(CareCommunicationService::class)->currentPayload($delivery);
            } catch (ValidationException $exception) {
                $delivery->update(['skipped_at' => now(), 'skip_reason' => $exception->getMessage(), 'last_error' => null]);

                return;
            }
            $delivery->update(['payload' => $payload]);
            $delivery->increment('attempts');
            try {
                Notification::route('mail', $payload['email'])->notify(new CareMessage($delivery->kind, $payload));
                $delivery->update(['sent_at' => now(), 'last_error' => null]);
            } catch (Throwable $exception) {
                $delivery->update(['last_error' => 'Versand fehlgeschlagen: '.class_basename($exception).'. SMTP-/Queue-Protokoll prüfen.']);
                throw $exception;
            }
        });
    }
}

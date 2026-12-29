<?php

use App\Jobs\SendCareEmail;
use App\Models\EmailDelivery;
use App\Models\ParentContact;
use App\Models\User;
use App\Notifications\CareMessage;
use App\Services\CareCommunicationService;
use App\Services\EmergencyAllocationService;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo('2026-10-26 14:02:00');
    Notification::fake();
    [, $children, $this->allocation] = careScenario(['always']);
    ParentContact::factory()->for($children[0]->family)->create();
    $this->allocation->update(['response_deadline' => now()->addMinutes(28)]);
    $this->actingAs(User::factory()->administrator()->create());
});

it('skips recovered mail at expiry, even without a sweep, and never retries skipped deliveries', function (bool $reminder, bool $sweep) {
    Exceptions::fake();
    $fail = true;
    Event::listen(JobQueueing::class, function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('Queue unavailable');
        }
    });
    app(CareCommunicationService::class)->requestResponses($this->allocation, $reminder);
    $this->assertDatabaseCount('jobs', 0);

    $fail = false;
    $this->travelTo($sweep ? '2026-10-26 15:00:00' : '2026-10-26 14:30:00');
    if ($sweep) {
        $this->artisan('careslot:close-responses')->assertSuccessful();
    }
    $this->artisan('careslot:send-pending')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 1);
    $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();

    $delivery = EmailDelivery::sole();
    expect($delivery->skipped_at->equalTo(now()))->toBeTrue();
    expect($delivery->skip_reason)->toContain('geschlossen');
    expect($delivery->attempts)->toBe(0);
    expect($delivery->sent_at)->toBeNull();
    $this->get(route('allocations.show', $this->allocation))->assertSee('Übersprungen am')->assertSee($delivery->skip_reason);
    $this->post(route('mail.resend', $delivery))->assertSessionHasErrors('mail');
    $this->assertDatabaseCount('email_deliveries', 1);

    $this->travel(2)->hours();
    $this->artisan('careslot:send-pending')->assertSuccessful();
    $this->artisan('careslot:send-pending --retry')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 0);
    Notification::assertNothingSent();
})->with(['request' => false, 'reminder' => true])->with(['deadline' => false, 'after sweep' => true]);

it('checks for answers on manual resend and again inside the worker', function () {
    app(CareCommunicationService::class)->requestResponses($this->allocation, true);
    $original = EmailDelivery::sole();
    $this->post(route('mail.resend', $original))->assertSessionHasNoErrors();
    $this->allocation->responses()->sole()->update(['responded_at' => now()]);
    $this->post(route('mail.resend', $original))->assertSessionHasErrors('mail');
    $this->assertDatabaseCount('email_deliveries', 2);
    foreach (EmailDelivery::all() as $delivery) {
        (new SendCareEmail($delivery->id))->handle();
        expect($delivery->fresh()->skip_reason)->toContain('bereits vor');
    }
    Notification::assertNothingSent();
});

it('keeps skipped mail terminal after reopening but allows a new explicit resend with the current deadline', function () {
    app(CareCommunicationService::class)->requestResponses($this->allocation);
    $delivery = EmailDelivery::sole();
    $service = app(EmergencyAllocationService::class);
    $service->close($this->allocation);
    $job = new SendCareEmail($delivery->id);
    $job->handle();
    $service->reopenResponses($this->allocation, '2026-10-26 17:00:00', auth()->user());
    $job->handle();
    Notification::assertNothingSent();
    $this->post(route('mail.resend', $delivery))->assertSessionHasNoErrors();
    $copy = EmailDelivery::pending()->sole();
    expect($copy->payload['deadline'])->toBe('26.10.2026 17:00');
    expect($delivery->fresh()->payload['deadline'])->toBe('26.10.2026 14:30');
    (new SendCareEmail($copy->id))->handle();
    Notification::assertSentOnDemandTimes(CareMessage::class, 1);
});

it('delivers confirmed results and their resends after expiry', function () {
    $this->travel(1)->hour();
    $service = app(EmergencyAllocationService::class);
    $service->propose($this->allocation);
    $service->confirm($this->allocation, auth()->user());
    $result = EmailDelivery::sole();
    expect($result->kind)->toBe('result');
    $this->post(route('mail.resend', $result))->assertSessionHasNoErrors();
    $this->artisan('queue:work database --stop-when-empty --sleep=0')->assertSuccessful();
    Notification::assertSentOnDemandTimes(CareMessage::class, 2);
    expect(EmailDelivery::whereNotNull('sent_at')->count())->toBe(2);
});

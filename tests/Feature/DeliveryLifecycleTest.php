<?php

use App\Jobs\SendCareEmail;
use App\Models\EmailDelivery;
use App\Models\ParentContact;
use App\Models\User;
use App\Notifications\CareMessage;
use App\Services\CareCommunicationService;
use App\Services\EmergencyAllocationService;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo('2026-10-25 08:00');
});

it('skips obsolete mail permanently and blocks manual retries', function (string $cause) {
    Notification::fake();
    [,$children,$allocation] = careScenario(['never']);
    ParentContact::factory()->for($children[0]->family)->create();
    app(CareCommunicationService::class)->requestResponses($allocation, $cause === 'answered');
    $delivery = EmailDelivery::sole();
    match ($cause) {
        'closed' => app(EmergencyAllocationService::class)->close($allocation),
        'inactive' => $children[0]->update(['active' => false]),
        'expired' => $allocation->update(['response_deadline' => now()]),
        'answered' => $allocation->responses()->sole()->update(['responded_at' => now()]),
        'revoked' => $allocation->responses()->sole()->tokens()->update(['revoked_at' => now()]),
    };
    $this->actingAs(User::factory()->administrator()->create())->post(route('mail.resend', $delivery))->assertSessionHasErrors('mail');
    (new SendCareEmail($delivery->id))->handle();
    expect($delivery->fresh()->skipped_at)->not->toBeNull();
    $this->assertDatabaseCount('email_deliveries', 1);
    Notification::assertNothingSent();
})->with(['closed', 'inactive', 'expired', 'answered', 'revoked']);

it('uses the current deadline when resending a sent request', function () {
    Notification::fake();
    [,$children,$allocation] = careScenario(['never']);
    ParentContact::factory()->for($children[0]->family)->create();
    app(CareCommunicationService::class)->requestResponses($allocation);
    $first = EmailDelivery::sole();
    (new SendCareEmail($first->id))->handle();
    app(EmergencyAllocationService::class)->updateResponseDeadline($allocation, '2026-10-25 16:00');
    $this->actingAs(User::factory()->administrator()->create())->post(route('mail.resend', $first))->assertSessionHasNoErrors();
    expect(EmailDelivery::latest('id')->first()->payload['deadline'])->toBe('25.10.2026 16:00');
    Notification::assertCount(1);
});

it('replaces an old decision only on confirmation and suppresses outdated results', function () {
    Notification::fake();
    [,$children,$first] = careScenario(['always', 'never']);
    foreach ($children as $child) {
        ParentContact::factory()->for($child->family)->create();
    }
    $children[1]->update(['active' => false]);
    $admin = User::factory()->administrator()->create();
    $service = app(EmergencyAllocationService::class);
    $service->close($first);
    $service->propose($first);
    $service->confirm($first, $admin);
    $delivery = EmailDelivery::sole();
    $url = route('parent.show', $delivery->payload['token']);
    $next = $service->start($first->emergencyDay, 1, previous: $first->fresh(), reason: 'Personal');
    $this->get($url)->assertSee('Ein Platz für Anna');
    $service->close($next);
    $service->propose($next);
    $service->confirm($next, $admin);
    $this->get($url)->assertSee('nicht mehr gültig')->assertDontSee('Ein Platz für Anna');
    $this->actingAs($admin)->get(route('allocations.show', $first))->assertDontSee('Neues Verfahren eröffnen');
    $payload = app(CareCommunicationService::class)->currentPayload(EmailDelivery::latest('id')->first());
    $mail = (new CareMessage('result', $payload))->toMail(new stdClass);
    expect($mail->introLines)->toContain('Dieses Ergebnis ersetzt die bisherige Vergabe für diesen Betreuungstag.');
    (new SendCareEmail($delivery->id))->handle();
    Notification::assertNothingSent();
});

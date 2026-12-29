<?php

use App\Jobs\SendCareEmail;
use App\Models\EmailDelivery;
use App\Models\ParentContact;
use App\Models\User;
use App\Services\CareCommunicationService;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

it('only queues deliveries after the outer transaction commits', function () {
    Queue::fake();
    [, $children, $allocation] = careScenario(['always']);
    ParentContact::factory()->for($children[0]->family)->create();
    $service = app(CareCommunicationService::class);

    DB::beginTransaction();
    $service->requestResponses($allocation);
    Queue::assertNothingPushed();
    DB::rollBack();
    $this->assertDatabaseCount('email_deliveries', 0);

    DB::transaction(function () use ($service, $allocation) {
        $service->requestResponses($allocation);
        Queue::assertNothingPushed();
    });

    $delivery = EmailDelivery::sole();
    Queue::assertPushed(SendCareEmail::class, 1);
    Queue::assertPushed(SendCareEmail::class, fn (SendCareEmail $job) => $job->deliveryId === $delivery->id);
});

it('recovers a failed queue push without blocking other recipients or duplicating queued jobs', function () {
    Exceptions::fake();
    [, $children, $allocation] = careScenario(['always']);
    ParentContact::factory()->count(2)->for($children[0]->family)->create();
    $attempts = 0;
    Event::listen(JobQueueing::class, function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new RuntimeException('Queue unavailable');
        }
    });

    app(CareCommunicationService::class)->requestResponses($allocation);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Queue unavailable');
    $this->assertDatabaseCount('email_deliveries', 2);
    $this->assertDatabaseCount('jobs', 1);
    $this->artisan('careslot:send-pending')->assertSuccessful();
    $this->artisan('careslot:send-pending')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 2);
});

it('queues reminders and manual resends immediately', function () {
    $this->travelTo('2026-10-26 08:00:00');
    [, $children, $allocation] = careScenario(['always']);
    ParentContact::factory()->for($children[0]->family)->create();

    app(CareCommunicationService::class)->requestResponses($allocation, true);
    $this->assertDatabaseCount('jobs', 1);
    $this->actingAs(User::factory()->administrator()->create())
        ->post(route('mail.resend', EmailDelivery::sole()))->assertRedirect();
    $this->assertDatabaseCount('jobs', 2);
});

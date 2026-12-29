<?php

use Illuminate\Console\Scheduling\Schedule;

it('includes the scheduler when starting the development processes', function () {
    $this->artisan('dev:list', ['--filter' => 'scheduler'])
        ->expectsOutputToContain('php artisan schedule:work')
        ->assertSuccessful();
});

it('runs both recovery sweeps together at the top of the hour', function () {
    $events = collect(app(Schedule::class)->events());

    foreach (['careslot:send-pending', 'careslot:close-responses'] as $command) {
        $event = $events->sole(fn ($event) => str_contains($event->command, $command));
        expect($event->expression)->toBe('0 * * * *');
        expect($event->withoutOverlapping)->toBeTrue();
    }
});

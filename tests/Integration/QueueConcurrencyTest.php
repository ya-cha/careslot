<?php

use App\Models\EmailDelivery;
use App\Models\ParentContact;
use App\Models\PersonalAccessToken;
use App\Services\CareCommunicationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Separate processes need committed rows, so do not use RefreshDatabase here.
pest()->extend(TestCase::class);

it('shares delivery and unique job locks with a concurrent outbox sweep on PostgreSQL', function () {
    expect(app()->environment('testing'))->toBeTrue();
    expect(config('database.default'))->toBe('pgsql');
    expect(DB::scalar('select current_database()'))->toBe('careslot_queue_test');
    expect(config('cache.default'))->toBe('database');
    expect(config('queue.default'))->toBe('database');
    expect(config('mail.default'))->toBe('array');
    expect(Schema::hasTable('migrations'))->toBeFalse('Use a fresh disposable database.');
    $this->artisan('migrate')->assertSuccessful();

    [, $children, $allocation] = careScenario(['always']);
    ParentContact::factory()->for($children[0]->family)->create(['email' => 'queue@example.test']);
    app(CareCommunicationService::class)->requestResponses($allocation);
    // The scenario factory uses a fixed care date. Workers use the real clock.
    PersonalAccessToken::query()->update(['expires_at' => now()->addDay()]);
    $delivery = EmailDelivery::sole();
    $this->assertDatabaseCount('jobs', 1);

    $env = ['APP_ENV' => 'testing', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'database'];
    $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--once', '--sleep=0'], base_path(), $env);
    $sweep = new Process([PHP_BINARY, 'artisan', 'careslot:send-pending'], base_path(), $env);

    // Block the real worker after reservation so the sweep sees an unsent delivery.
    $lock = Cache::lock('care-email:'.$delivery->id, 30);
    expect($lock->get())->toBeTrue();
    try {
        $worker->start();
        $until = microtime(true) + 10;
        while (! DB::table('jobs')->whereNotNull('reserved_at')->exists() && microtime(true) < $until && $worker->isRunning()) {
            usleep(20000);
        }
        expect(DB::table('jobs')->whereNotNull('reserved_at')->count())->toBe(1);
        $sweep->mustRun();
        expect($worker->isRunning())->toBeTrue();
        expect($delivery->fresh()->sent_at)->toBeNull();
        $this->assertDatabaseCount('jobs', 1);
    } finally {
        $lock->release();
    }

    expect($worker->wait())->toBe(0, $worker->getErrorOutput());
    $sweep->mustRun();
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
    $this->assertDatabaseCount('mail_logs', 1);
    expect($delivery->fresh()->attempts)->toBe(1);
    expect($delivery->fresh()->sent_at)->not->toBeNull();
});

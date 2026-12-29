<?php

use App\Models\AuditLog;
use App\Models\EmergencyAllocation;
use App\Models\EmergencyDay;
use App\Models\KitaYear;
use App\Models\ParentContact;
use App\Models\User;
use App\Services\EmergencyAllocationService;
use App\Services\ParentResponseService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('serializes competing writes on PostgreSQL', function (string $operation) {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and independent connections.');
    }

    // Workers need committed fixtures outside the RefreshDatabase transaction.
    $schema = 'race_'.bin2hex(random_bytes(8));
    $connection = DB::getDefaultConnection();
    config(['database.connections.race' => [...config("database.connections.$connection"), 'search_path' => $schema]]);
    DB::setDefaultConnection('race');
    DB::statement("CREATE SCHEMA $schema");
    try {
        Artisan::call('migrate', ['--no-interaction' => true]);
        [$year,$children,$allocation] = careScenario(['never', 'never']);
        ParentContact::factory()->for($children[0]->family)->create();
        $adminId = User::factory()->administrator()->create()->id;
        $firstId = $allocation->id;
        $yearId = $year->id;
        $service = app(EmergencyAllocationService::class);
        $rounds = [$allocation];
        if ($operation === 'competing') {
            $day = EmergencyDay::factory()->for($year)->for($children[0]->group, 'group')->create(['date' => '2026-11-02']);
            $rounds[] = $service->start($day, 1);
        }
        if ($operation === 'close') {
            $token = bin2hex(random_bytes(32));
            $allocation->responses()->first()->tokens()->create([
                'token_hash' => hash('sha256', $token),
                'parent_contact_id' => ParentContact::sole()->id,
                'expires_at' => now()->addDay(),
            ]);
        }
        foreach ($rounds as $round) {
            if ($operation === 'close') {
                continue;
            }
            $round->responses()->where('child_id', $children[0]->id)->update(['waiting_needed' => true]);
            $service->close($round);
            $service->propose($round);
        }
        $secondId = last($rounds)->id;
        $results = runContendingAllocations($schema, $yearId, $firstId, $secondId, $adminId, $operation, $token ?? null);
        expect($results[0])->toBe('committed');
        if ($operation === 'close') {
            expect($results[1])->toContain('geschlossen');
            expect($allocation->fresh()->status)->toBe('closed');
            expect($allocation->responses()->whereNotNull('responded_at')->count())->toBe(0);

            return;
        }
        if ($operation === 'replace') {
            expect($results[1])->toContain('geändert');
            expect($allocation->fresh()->proposal['capacity'])->toBe(2);

            return;
        }
        if ($operation === 'competing') {
            expect($results[1])->toContain('geändert');
            expect(last($rounds)->fresh()->status)->toBe('proposed');
        } else {
            expect($results[1])->toBe('committed');
        }
        expect($allocation->fresh()->status)->toBe('confirmed');
        expect($year->waitingListEntries()->orderBy('position')->pluck('child_id')->all())->toBe([$children[1]->id, $children[0]->id]);
        $this->assertDatabaseCount('allocation_results', 2);
        $this->assertDatabaseCount('waiting_list_movements', 2);
        $this->assertDatabaseCount('email_deliveries', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        expect(AuditLog::where('event', 'allocation.confirmed')->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($connection);
        DB::connection('race')->statement("DROP SCHEMA $schema CASCADE");
        DB::purge('race');
    }
})->with(['duplicate', 'competing', 'replace', 'close']);

/** @return array{string,string} */
function runContendingAllocations(string $schema, int $yearId, int $firstId, int $secondId, int $adminId, string $operation, ?string $token): array
{
    $signal = random_int(1, 2000000000);

    return Concurrency::driver('process')->run([
        static function () use ($schema, $yearId, $signal, $firstId, $adminId, $operation): string {
            DB::statement("SET search_path TO $schema");

            return DB::transaction(static function () use ($yearId, $signal, $firstId, $adminId, $operation): string {
                KitaYear::whereKey($yearId)->lockForUpdate()->firstOrFail();
                DB::select('select pg_advisory_xact_lock(?)', [$signal]);
                $deadline = microtime(true) + 8;
                while (! DB::scalar('select exists(select 1 from pg_locks where not granted and pg_backend_pid() = any(pg_blocking_pids(pid)))')) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Second PostgreSQL connection did not block on the year.');
                    }
                    usleep(10000);
                }
                $service = app(EmergencyAllocationService::class);
                $allocation = EmergencyAllocation::findOrFail($firstId);
                if ($operation === 'close') {
                    $service->close($allocation);
                } elseif ($operation === 'replace') {
                    $service->correct($allocation, 2, 'Mehr Personal');
                    $service->propose($allocation);
                } else {
                    $service->confirm($allocation, User::findOrFail($adminId));
                }

                return 'committed';
            });
        },
        static function () use ($schema, $signal, $secondId, $adminId, $operation, $token): string {
            DB::statement("SET search_path TO $schema");
            $deadline = microtime(true) + 8;
            while (! DB::scalar("select exists(select 1 from pg_locks where locktype='advisory' and objid=? and granted)", [$signal])) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('First PostgreSQL worker never acquired the lock.');
                }
                usleep(10000);
            }
            $allocation = EmergencyAllocation::findOrFail($secondId);
            $service = app(EmergencyAllocationService::class);
            try {
                if ($operation === 'close') {
                    app(ParentResponseService::class)->save($token, ['waiting_needed' => true]);
                } elseif ($operation === 'replace') {
                    $service->discard($allocation);
                } else {
                    $service->confirm($allocation, User::findOrFail($adminId), $allocation->proposalHash());
                }

                return 'committed';
            } catch (ValidationException $exception) {
                return $exception->getMessage();
            }
        },
    ], timeout: 25);
}

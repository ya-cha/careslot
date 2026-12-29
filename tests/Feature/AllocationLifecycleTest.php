<?php

use App\Models\CareGroup;
use App\Models\Child;
use App\Models\KitaYear;
use App\Models\RegularCareAssignment;
use App\Models\User;
use App\Services\EmergencyAllocationService;
use App\Services\WaitingListService;
use Illuminate\Database\UniqueConstraintViolationException;

it('redirects duplicate dates to their existing procedure', function () {
    [$year,$children,$allocation] = careScenario(['always']);
    $this->actingAs(User::factory()->administrator()->create())
        ->post(route('days.store'), ['date' => '2026-10-26', 'capacity' => 4, 'kita_year_id' => $year->id, 'group_id' => $children[0]->group_id])
        ->assertRedirect(route('allocations.show', $allocation))->assertSessionHasErrors('date');
    $this->assertDatabaseCount('emergency_days', 1);
});

it('lists every invalid claim before starting and rolls back the day', function () {
    [$year,$children] = careScenario(['always', 'never']);
    $this->actingAs(User::factory()->administrator()->create())
        ->from(route('days.create'))->post(route('days.store'), ['date' => '2026-10-27', 'capacity' => 4, 'kita_year_id' => $year->id, 'group_id' => $children[0]->group_id])
        ->assertSessionHasErrors(['claim.'.$children[0]->id, 'claim.'.$children[1]->id]);
    $this->withViewErrors(session('errors')->getBag('default')->messages())->view('admin.day-form', ['years' => collect([$year]), 'groups' => collect([$children[0]->group])])->assertSee(route('children.edit', $children[0]))->assertSee(route('children.edit', $children[1]));
    $this->assertDatabaseCount('emergency_days', 1);
});

it('repairs legacy claims and adjusts insufficient capacity before confirmation', function () {
    [,,$allocation] = careScenario(['always'], 0);
    $response = $allocation->responses()->sole();
    $response->update(['claim_snapshot' => ['status' => 'ambiguous']]);
    $admin = User::factory()->administrator()->create();
    $this->actingAs($admin);
    $service = app(EmergencyAllocationService::class);
    $service->close($allocation);
    $url = route('allocations.correct', $allocation);
    $this->put($url, ['correction' => 'participants', 'reason' => 'Regel ergänzt'])->assertSessionHasNoErrors();
    expect($response->fresh()->claim_snapshot['status'])->toBe('full');
    $this->put($url, ['correction' => 'capacity', 'capacity' => 1, 'reason' => 'Personal'])->assertSessionHasNoErrors();
    $service->propose($allocation);
    $this->put($url, ['correction' => 'capacity', 'capacity' => 2, 'reason' => 'Personal'])->assertSessionHasNoErrors();
    expect($allocation->fresh()->proposal)->toBeNull();
    $service->propose($allocation);
    $service->confirm($allocation, $admin);
    $this->put($url, ['correction' => 'capacity', 'capacity' => 1, 'reason' => 'Personal'])->assertSessionHasErrors('allocation');
    expect($allocation->fresh()->capacity)->toBe(2);
    $this->assertDatabaseHas('audit_logs', ['event' => 'response.claim_repaired']);
    $this->assertDatabaseHas('audit_logs', ['event' => 'allocation.capacity_updated']);
});

it('shows missing children and includes them only on an explicit update', function () {
    [$year,$children,$allocation] = careScenario(['never', 'never']);
    $children[1]->update(['active' => false]);
    $new = Child::factory()->for($year)->for($children[0]->group, 'group')->create();
    RegularCareAssignment::factory()->for($new)->create();
    app(WaitingListService::class)->append($new);
    $this->actingAs(User::factory()->administrator()->create());
    $this->get(route('children.edit', $new))->assertSee('Dieses Kind fehlt im Verfahren');
    $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingCount', 1);
    $this->get(route('allocations.show', $allocation))->assertSee('Noch nicht im Verfahren')->assertSee($new->first_name)->assertViewHas('participants', fn ($items) => $items->count() === 1);
    $this->put(route('allocations.correct', $allocation), ['correction' => 'participants', 'reason' => 'Zugang'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('emergency_responses', ['child_id' => $new->id]);
    $this->get(route('dashboard'))->assertViewHas('pendingCount', 2);
    $this->assertDatabaseHas('audit_logs', ['event' => 'response.added']);
});

it('records list movements even for later arrivals without a response row', function () {
    [$year,$children,$allocation] = careScenario(['never', 'never']);
    $new = Child::factory()->for($year)->for($children[0]->group, 'group')->create();
    app(WaitingListService::class)->append($new);
    $allocation->responses()->first()->update(['waiting_needed' => true]);
    $service = app(EmergencyAllocationService::class);
    $service->close($allocation);
    $service->propose($allocation);
    $service->confirm($allocation, User::factory()->administrator()->create());
    $this->assertDatabaseHas('waiting_list_movements', ['child_id' => $new->id, 'original_position' => 3, 'new_position' => 2]);
    $this->assertDatabaseCount('allocation_results', 2);
});

it('prevents premature archival and protects the year until restored', function () {
    [$year,$children,$allocation] = careScenario(['never']);
    $admin = User::factory()->administrator()->create();
    $this->actingAs($admin);
    $this->post(route('years.archive', $year))->assertSessionHasErrors('year');
    $service = app(EmergencyAllocationService::class);
    $service->close($allocation);
    $service->propose($allocation);
    $service->confirm($allocation, $admin);
    $this->post(route('years.archive', $year))->assertSessionHasNoErrors();
    $this->get(route('years.index'))->assertSee('Jahr wieder freigeben');
    $this->get(route('allocations.show', $allocation))->assertDontSee('Neues Verfahren eröffnen');
    $this->get(route('children.edit', $children[0]))->assertSee('schreibgeschützt')->assertDontSee('Änderungen speichern');
    $this->post(route('allocations.restart', $allocation), ['capacity' => 2, 'reason' => 'Personal'])->assertSessionHasErrors('kita_year_id');
    $this->post(route('years.restore', $year))->assertSessionHasNoErrors();
    expect($year->fresh()->status)->toBe('active');
    $this->assertDatabaseHas('audit_logs', ['event' => 'year.restored']);
});

it('shows the running year and distinguishes waiting demand from regular claims', function () {
    $this->travelTo('2026-10-25');
    [$year,,$allocation] = careScenario(['never']);
    KitaYear::factory()->create(['starts_on' => '2027-08-01', 'ends_on' => '2028-07-31']);
    $this->actingAs(User::factory()->administrator()->create());
    $this->get(route('dashboard'))->assertViewHas('currentYear', fn ($current) => $current->is($year));
    $this->get(route('allocations.show', $allocation))->assertSee('Nicht zutreffend');
    $this->post(route('allocations.action', $allocation), ['action' => 'close'])->assertSessionHas('success', 'Rückmeldungsphase geschlossen.');
});

it('rejects duplicate care days even outside the form', function () {
    [,, $allocation] = careScenario(['never']);
    $copy = $allocation->emergencyDay->replicate();
    expect(fn () => $copy->save())->toThrow(UniqueConstraintViolationException::class);
});

it('prevents administrators from correcting or restoring another group', function () {
    [$year,, $allocation] = careScenario(['never']);
    $admin = User::factory()->administrator()->for(CareGroup::factory(), 'group')->create();
    $this->actingAs($admin);
    $this->put(route('allocations.correct', $allocation), ['correction' => 'capacity', 'capacity' => 0, 'reason' => 'Personal'])->assertNotFound();
    expect($allocation->fresh()->capacity)->toBe(1);
    $year->update(['status' => 'archived']);
    $this->post(route('years.restore', $year))->assertForbidden();
    expect($year->fresh()->status)->toBe('archived');
});

it('no longer counts a child after changing groups', function () {
    [, $children,$allocation] = careScenario(['never']);
    $children[0]->update(['group_id' => CareGroup::factory()->create()->id]);
    $this->actingAs(User::factory()->administrator()->create());
    $this->get(route('dashboard'))->assertViewHas('pendingCount', 0);
    $this->get(route('allocations.show', $allocation))->assertSee('Entfällt')->assertViewHas('participants', fn ($items) => $items->isEmpty());
});

it('preserves the reviewed proposal when there are no new participants', function () {
    [,, $allocation] = careScenario(['never']);
    $service = app(EmergencyAllocationService::class);
    $service->close($allocation);
    $proposal = $service->propose($allocation);
    $this->actingAs(User::factory()->administrator()->create())
        ->put(route('allocations.correct', $allocation), ['correction' => 'participants', 'reason' => 'Prüfung'])->assertSessionHasErrors('allocation');
    expect($allocation->fresh()->proposal)->toBe($proposal);
});

it('only discards the proposal shown to the administrator', function () {
    [,, $allocation] = careScenario(['never']);
    $this->actingAs(User::factory()->administrator()->create());
    $service = app(EmergencyAllocationService::class);
    $service->close($allocation);
    $service->propose($allocation);
    $old = $allocation->refresh()->proposalHash();
    $page = $this->get(route('allocations.show', $allocation))->assertOk();
    $page->assertSeeInOrder(['value="discard"', 'name="proposal_hash" value="'.$old.'"'], false);
    $service->correct($allocation, 2, 'Personal');
    $service->propose($allocation);
    $url = route('allocations.action', $allocation);
    $this->post($url, ['action' => 'discard'])->assertSessionHasErrors('proposal_hash');
    $this->post($url, ['action' => 'discard', 'proposal_hash' => $old])->assertSessionHasErrors('allocation');
    expect($allocation->refresh()->proposal['capacity'])->toBe(2);
    $this->post($url, ['action' => 'discard', 'proposal_hash' => $allocation->proposalHash()])->assertSessionHasNoErrors();
    expect($allocation->fresh()->proposal)->toBeNull();
});

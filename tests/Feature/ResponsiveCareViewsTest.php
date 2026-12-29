<?php

use App\Models\ParentContact;
use App\Models\User;
use App\Services\CareCommunicationService;
use App\Services\EmergencyAllocationService;
use Dom\HTMLDocument;
use Dom\XPath;
use Livewire\Livewire;

it('keeps every collapsed allocation value labelled with its column heading', function () {
    $this->travelTo('2026-10-25');
    [,$children,$allocation] = careScenario(['never']);
    ParentContact::factory()->for($children[0]->family)->create();
    app(CareCommunicationService::class)->requestResponses($allocation);
    $service = app(EmergencyAllocationService::class);
    $service->close($allocation);
    $service->propose($allocation);

    $page = $this->actingAs(User::factory()->administrator()->create())
        ->get(route('allocations.show', $allocation))->assertOk()->assertDontSee('Keine Inanspruchnahme');
    $document = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    $xpath = new XPath($document);
    $xpath->registerNamespace('h', 'http://www.w3.org/1999/xhtml');
    $tables = $xpath->query('//h:div[@class="care-records"]/h:table');
    expect($tables->length)->toBe(4);
    foreach ($tables as $table) {
        $headers = $xpath->query('h:thead/h:tr/h:th', $table);
        $cells = $xpath->query('h:tbody/h:tr[1]/h:td', $table);
        expect($cells->length)->toBe($headers->length);
        foreach ($cells as $column => $cell) {
            expect($cell->getAttribute('data-label'))->toBe(trim($headers->item($column)->textContent));
        }
    }
});

it('keeps the position editor in the selected child row with both actions', function () {
    [,$children] = careScenario(['never', 'never']);
    $this->actingAs(User::factory()->administrator()->create());
    $component = Livewire::test('waiting-list')->call('editPosition', $children[1]->waitingListEntry->id);
    $document = HTMLDocument::createFromString($component->html(), LIBXML_NOERROR);
    $xpath = new XPath($document);
    $xpath->registerNamespace('h', 'http://www.w3.org/1999/xhtml');
    $row = '//h:table[contains(@class,"waiting-table")]//h:tr[contains(.,"Ben Beispiel")]';
    $form = $row.'/h:td[contains(@class,"waiting-actions")]/h:form';
    expect($xpath->evaluate('count('.$form.'/descendant::h:input[@type="number"])'))->toBe(1.0);
    expect($xpath->evaluate('count('.$form.'/descendant::h:button)'))->toBe(2.0);
});

it('identifies numeric values when the overview header is hidden', function () {
    [,, $allocation] = careScenario(['never']);
    $this->actingAs(User::factory()->administrator()->create());
    $this->get(route('dashboard'))->assertOk()
        ->assertSee('<span class="overview-label">Plätze</span>', false)
        ->assertSee('<span class="overview-label">Antworten</span>', false)
        ->assertSee(route('allocations.show', $allocation));
    $this->get(route('children.index'))->assertOk()->assertSee('<span class="overview-label">Warteliste</span>', false);
    $this->get(route('history'))->assertOk()->assertSee('<span class="overview-label">Ausgeführt durch</span>', false);
});

<?php

namespace App\Http\Controllers;

use App\Http\Requests\ParentResponseRequest;
use App\Models\AllocationStatus;
use App\Services\EmergencyAllocationService;
use App\Services\ParentResponseService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class ParentResponseController extends Controller
{
    public function __construct(private ParentResponseService $responses) {}

    public function show(string $token, EmergencyAllocationService $allocations): View
    {
        $access = $this->responses->access($token);

        $response = $access->response;
        $allocation = $allocations->closeIfExpired($response->allocation);
        $result = $allocation->results()->where('child_id', $response->child_id)->first();
        $historical = $allocation->status === AllocationStatus::Confirmed->value && $allocation->superseded();

        return view('parent.response', compact('response', 'allocation', 'token', 'historical', 'result'));
    }

    public function update(ParentResponseRequest $request, string $token): RedirectResponse
    {
        $this->responses->save($token, $request->validated());

        return redirect()->route('parent.show', $token)->with('success', 'Ihre Rückmeldung wurde gespeichert. Bis zum Ende der Rückmeldungsphase können Sie sie ändern.');
    }
}

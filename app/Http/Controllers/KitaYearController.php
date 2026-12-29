<?php

namespace App\Http\Controllers;

use App\Http\Requests\KitaYearRequest;
use App\Models\AllocationStatus;
use App\Models\CareGroup;
use App\Models\GroupYear;
use App\Models\KitaYear;
use App\Services\AuditService;
use App\Services\GroupAccessService;
use App\Services\WaitingListService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KitaYearController extends Controller
{
    public function __construct(
        private GroupAccessService $access,
        private WaitingListService $waitingList,
        private AuditService $audit,
    ) {}

    public function years(): View
    {
        return view('admin.years', [
            'years' => KitaYear::withCount(['children' => fn ($query) => $query->when($this->access->user()->group_id, fn ($query, $groupId) => $query->where('group_id', $groupId))])->orderByDesc('starts_on')->get(),
            'groups' => $this->access->groups(),
            'lists' => $this->access->scope(GroupYear::query())->get(),
        ]);
    }

    public function storeYear(KitaYearRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $year = KitaYear::create($request->validated());
            $this->audit->record('year.created', $year, $year->toArray());
        });

        return back()->with('success', 'Kita-Jahr angelegt. Kinder erfassen und anschließend die Grundliste erstellen.');
    }

    public function archiveYear(KitaYear $year): RedirectResponse
    {
        abort_unless($this->access->user()->isSystemAdministrator(), 403);
        DB::transaction(function () use ($year): void {
            $year = KitaYear::whereKey($year->id)->lockForUpdate()->firstOrFail();
            if ($year->emergencyDays()->whereHas('allocations', fn ($query) => $query->where('status', '!=', AllocationStatus::Confirmed->value))->exists()) {
                throw ValidationException::withMessages(['year' => 'Bitte zuerst alle Vergaben des Kita-Jahres abschließen.']);
            }
            $year->update(['status' => 'archived']);
            $this->audit->record('year.archived', $year);
        });

        return back()->with('success', 'Kita-Jahr archiviert.');
    }

    public function restoreYear(KitaYear $year): RedirectResponse
    {
        abort_unless($this->access->user()->isSystemAdministrator(), 403);
        DB::transaction(function () use ($year): void {
            $year = KitaYear::whereKey($year->id)->lockForUpdate()->firstOrFail();
            if ($year->status === 'archived') {
                $year->update(['status' => 'active']);
                $this->audit->record('year.restored', $year);
            }
        });

        return back()->with('success', 'Kita-Jahr wieder freigegeben.');
    }

    public function initialize(Request $request, KitaYear $year): RedirectResponse
    {
        $data = $request->validate(['group_id' => ['required', 'integer', 'exists:care_groups,id']]);
        $this->access->authorize((int) $data['group_id']);
        $this->waitingList->initialize($year, CareGroup::whereKey((int) $data['group_id'])->firstOrFail());

        return back()->with('success', 'Alphabetische Grundliste erstellt. Neue Kinder werden künftig angehängt.');
    }
}

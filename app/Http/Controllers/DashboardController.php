<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Child;
use App\Models\EmergencyAllocation;
use App\Models\EmergencyResponse;
use App\Models\KitaYear;
use App\Services\GroupAccessService;
use Illuminate\Contracts\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private GroupAccessService $access,
    ) {}

    public function dashboard(): View
    {
        $currentYear = KitaYear::where('status', 'active')->whereDate('starts_on', '<=', today())
            ->whereDate('ends_on', '>=', today())->latest('starts_on')->first();
        $allocations = EmergencyAllocation::whereHas('emergencyDay', fn ($query) => $this->access->scope($query))
            ->with('emergencyDay.kitaYear', 'emergencyDay.group')
            ->withCount([
                'responses' => fn ($query) => $query->participating(),
                'responses as answered_count' => fn ($query) => $query->participating()->whereNotNull('responded_at'),
            ])->latest('id')->paginate(15);
        $childrenCount = $this->access->scope(Child::query())->where('active', true)->count();
        $pendingCount = EmergencyResponse::participating()
            ->whereHas('allocation.emergencyDay', fn ($query) => $this->access->scope($query))
            ->whereNull('responded_at')
            ->whereHas('allocation', fn ($query) => $query->acceptingResponses())
            ->count();

        return view('admin.dashboard', compact('currentYear', 'allocations', 'childrenCount', 'pendingCount'));
    }

    public function history(): View
    {
        return view('admin.history', ['logs' => $this->access->scope(AuditLog::query())->orderByDesc('id')->paginate(30)]);
    }
}

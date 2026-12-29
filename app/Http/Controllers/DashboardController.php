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
        return view('admin.dashboard', [
            'years' => KitaYear::withCount(['children' => fn ($query) => $query->when($this->access->user()->group_id, fn ($query, $groupId) => $query->where('group_id', $groupId))->where('active', true)])->orderByDesc('starts_on')->get(),
            'allocations' => EmergencyAllocation::whereHas('emergencyDay', fn ($query) => $this->access->scope($query))->with('emergencyDay.kitaYear', 'emergencyDay.group')->withCount(['responses', 'responses as answered_count' => fn ($query) => $query->whereNotNull('responded_at')])->orderByDesc('id')->paginate(15),
            'childrenCount' => $this->access->scope(Child::query())->where('active', true)->count(),
            'pendingCount' => EmergencyResponse::whereHas('allocation.emergencyDay', fn ($query) => $this->access->scope($query))
                ->whereNull('responded_at')
                ->whereHas('allocation', fn ($query) => $query->acceptingResponses())
                ->count(),
        ]);
    }

    public function history(): View
    {
        return view('admin.history', ['logs' => $this->access->scope(AuditLog::query())->orderByDesc('id')->paginate(30)]);
    }
}

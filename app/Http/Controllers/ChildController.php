<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChildRequest;
use App\Models\AllocationStatus;
use App\Models\Child;
use App\Models\EmergencyAllocation;
use App\Models\Family;
use App\Models\KitaYear;
use App\Models\ParentContact;
use App\Services\ChildService;
use App\Services\GroupAccessService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChildController extends Controller
{
    public function __construct(
        private GroupAccessService $access,
        private ChildService $children,
    ) {}

    public function children(Request $request): View
    {
        $search = mb_substr((string) $request->query('search', ''), 0, 100);

        $children = $this->access->scope(Child::query())
            ->with('kitaYear', 'group', 'family.contacts', 'waitingListEntry')
            ->when($search !== '', fn ($query) => $query->where(fn ($names) => $names
                ->where('first_name', 'like', '%'.$search.'%')
                ->orWhere('last_name', 'like', '%'.$search.'%')))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->paginate(25)->withQueryString();

        return view('admin.children', compact('children', 'search'));
    }

    public function childForm(?Child $child = null): View
    {
        if ($child) {
            $this->access->authorize($child->group_id);
        }
        $child?->load('assignments', 'family.contacts', 'kitaYear');
        $pendingAllocations = $child && $child->active
            ? EmergencyAllocation::whereHas('emergencyDay', fn ($query) => $query
                ->where('group_id', $child->group_id)->where('kita_year_id', $child->kita_year_id))
                ->where('status', '!=', AllocationStatus::Confirmed->value)
                ->whereDoesntHave('responses', fn ($query) => $query->where('child_id', $child->id))
                ->with('emergencyDay')->get()
            : collect();

        $years = KitaYear::where('status', 'active')
            ->when($child, fn ($query) => $query->orWhere('id', $child?->kita_year_id))
            ->orderByDesc('starts_on')->get();
        $groups = $this->access->groups();
        $families = $this->access->scope(Family::query())->with('contacts', 'group')->orderBy('name')->get();

        return view('admin.child-form', compact('child', 'pendingAllocations', 'years', 'groups', 'families'));
    }

    public function storeChild(ChildRequest $request): RedirectResponse
    {
        $child = $this->children->save($request->validated());

        return redirect()->route('children.edit', $child)->with('success', 'Kind und Ansprüche angelegt.');
    }

    public function updateChild(ChildRequest $request, Child $child): RedirectResponse
    {
        $this->children->save($request->validated(), $child);

        return back()->with('success', 'Stammdaten gespeichert. Bereits gestartete Verfahren behalten ihre Anspruchssnapshots.');
    }

    public function updateContact(Request $request, ParentContact $contact): RedirectResponse
    {
        $this->access->authorize($contact->family->group_id);
        /** @var array{name: string, email: string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('parent_contacts')->where('family_id', $contact->family_id)->ignore($contact->id)],
        ]);
        DB::transaction(function () use ($contact, $data): void {
            $children = $contact->family->children();
            if ($children->exists() && ! $children->whereHas('kitaYear', fn ($query) => $query->where('status', 'active'))->exists()) {
                throw ValidationException::withMessages(['email' => 'Die Familie gehört nur zu archivierten Kita-Jahren.']);
            }
            $this->children->saveContact($contact, $data);
        });

        return back()->with('success', 'Elternkontakt aktualisiert.');
    }
}

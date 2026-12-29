<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChildRequest;
use App\Models\Child;
use App\Models\Family;
use App\Models\KitaYear;
use App\Models\ParentContact;
use App\Models\PersonalAccessToken;
use App\Services\AuditService;
use App\Services\GroupAccessService;
use App\Services\WaitingListService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ChildController extends Controller
{
    public function __construct(
        private GroupAccessService $access,
        private WaitingListService $waitingList,
        private AuditService $audit,
    ) {}

    public function children(Request $request): View
    {
        $search = mb_substr((string) $request->query('search', ''), 0, 100);

        return view('admin.children', ['children' => $this->access->scope(Child::query())->with('kitaYear', 'group', 'family.contacts', 'waitingListEntry')->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('first_name', 'like', '%'.$search.'%')->orWhere('last_name', 'like', '%'.$search.'%')))->orderBy('last_name')->orderBy('first_name')->orderBy('id')->paginate(25)->withQueryString(), 'search' => $search]);
    }

    public function childForm(?Child $child = null): View
    {
        if ($child) {
            $this->access->authorize($child->group_id);
        }
        $child?->load('assignments', 'family.contacts');

        return view('admin.child-form', ['child' => $child, 'years' => KitaYear::orderByDesc('starts_on')->get(), 'groups' => $this->access->groups(), 'families' => $this->access->scope(Family::query())->with('contacts', 'group')->orderBy('name')->get()]);
    }

    public function storeChild(ChildRequest $request): RedirectResponse
    {
        $child = $this->persistChild($request);

        return redirect()->route('children.edit', $child)->with('success', 'Kind und Ansprüche angelegt.');
    }

    public function updateChild(ChildRequest $request, Child $child): RedirectResponse
    {
        $this->persistChild($request, $child);

        return back()->with('success', 'Stammdaten gespeichert. Bereits gestartete Verfahren behalten ihre Anspruchssnapshots.');
    }

    private function persistChild(ChildRequest $request, ?Child $child = null): Child
    {
        return DB::transaction(function () use ($request, $child): Child {
            $data = $request->validated();
            $year = KitaYear::whereKey($data['kita_year_id'])->lockForUpdate()->firstOrFail();
            $this->access->authorize((int) $data['group_id']);
            if ($child) {
                $this->access->authorize($child->group_id);
            }
            $list = $this->waitingList->groupYear($year, (int) $data['group_id']);
            $before = $child?->load('assignments', 'family.contacts')->toArray();
            $family = ! empty($data['family_id']) ? Family::whereKey((int) $data['family_id'])->where('group_id', $data['group_id'])->firstOrFail() : Family::create(['name' => $data['family_name'], 'group_id' => $data['group_id']]);
            if (isset($data['contacts'])) {
                foreach ($data['contacts'] as $contact) {
                    $attributes = ['name' => $contact['name'], 'email' => $contact['email']];
                    if (! empty($contact['id'])) {
                        $this->saveContact($family->contacts()->whereKey($contact['id'])->firstOrFail(), $attributes);
                    } else {
                        $family->contacts()->create($attributes);
                    }
                }
            }
            $attributes = ['group_id' => $data['group_id'], 'kita_year_id' => $year->id, 'family_id' => $family->id, 'first_name' => $data['first_name'], 'last_name' => $data['last_name'], 'active' => $data['active']];
            if ($child) {
                if ($child->group_id !== (int) $data['group_id']) {
                    $before = ['id' => $child->id, 'group_id' => $child->group_id];
                    $this->waitingList->groupYear($year, $child->group_id)->increment('revision');
                    $child->waitingListEntry()->delete();
                    $this->audit->record('child.group_changed', $child, ['from' => $child->group_id, 'to' => (int) $data['group_id']]);
                }
                if ($child->family_id !== $family->id || $child->group_id !== (int) $data['group_id']) {
                    PersonalAccessToken::whereHas('response', fn ($query) => $query->where('child_id', $child->id))->whereNull('revoked_at')->update(['revoked_at' => now()]);
                }
                $child->update($attributes);
            } else {
                $child = Child::create($attributes);
            }
            $child->assignments()->delete();
            foreach ($data['rules'] as $rule) {
                $child->assignments()->create(['weekday' => $rule['weekday'], 'pattern' => $rule['pattern'], 'valid_from' => $rule['valid_from'], 'valid_until' => $rule['valid_until'] ?? null]);
            }
            $list->increment('revision');
            $this->waitingList->append($child);
            $this->audit->record('child.saved', $child, ['before' => $before, 'after' => $child->fresh()->load('assignments', 'family.contacts')->toArray()]);

            return $child;
        });
    }

    public function updateContact(Request $request, ParentContact $contact): RedirectResponse
    {
        $this->access->authorize($contact->family->group_id);
        /** @var array{name: string, email: string} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email', 'max:255', Rule::unique('parent_contacts')->where('family_id', $contact->family_id)->ignore($contact->id)]]);
        DB::transaction(function () use ($contact, $data): void {
            $this->saveContact($contact, $data);
        });

        return back()->with('success', 'Elternkontakt aktualisiert.');
    }

    /** @param array{name: string, email: string} $data */
    private function saveContact(ParentContact $contact, array $data): void
    {
        $before = $contact->only('name', 'email');
        $contact->fill($data);
        if (! $contact->isDirty()) {
            return;
        }
        $contact->save();
        if ($before['email'] !== $data['email']) {
            PersonalAccessToken::where('parent_contact_id', $contact->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
        $this->audit->record('contact.updated', $contact, ['before' => $before, 'after' => $data]);
    }
}

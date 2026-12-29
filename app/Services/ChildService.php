<?php

namespace App\Services;

use App\Models\Child;
use App\Models\Family;
use App\Models\KitaYear;
use App\Models\ParentContact;
use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\DB;

class ChildService
{
    public function __construct(
        private GroupAccessService $access,
        private WaitingListService $waitingList,
        private AuditService $audit,
    ) {}

    /** @param array<string,mixed> $data */
    public function save(array $data, ?Child $child = null): Child
    {
        return DB::transaction(function () use ($data, $child): Child {
            $year = KitaYear::whereKey($data['kita_year_id'])->lockForUpdate()->firstOrFail();
            $year->ensureActive();
            $this->access->authorize((int) $data['group_id']);
            if ($child) {
                $child = Child::whereKey($child->id)->lockForUpdate()->firstOrFail();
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
            $attributes = [
                'group_id' => $data['group_id'],
                'kita_year_id' => $year->id,
                'family_id' => $family->id,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'active' => $data['active'],
            ];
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
                $child->assignments()->create([
                    'weekday' => $rule['weekday'],
                    'pattern' => $rule['pattern'],
                    'valid_from' => $rule['valid_from'],
                    'valid_until' => $rule['valid_until'] ?? null,
                ]);
            }
            $list->increment('revision');
            $this->waitingList->append($child);
            $this->audit->record('child.saved', $child, [
                'before' => $before,
                'after' => $child->fresh()->load('assignments', 'family.contacts')->toArray(),
            ]);

            return $child;
        });
    }

    /** @param array{name: string, email: string} $data */
    public function saveContact(ParentContact $contact, array $data): void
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

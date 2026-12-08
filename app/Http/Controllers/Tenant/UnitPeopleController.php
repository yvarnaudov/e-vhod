<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Portal\PersonLinker;
use App\Enums\AnimalSpecies;
use App\Enums\MembershipStatus;
use App\Enums\OccupancyKind;
use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitAbsence;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Owners (ownerships) and residents (occupancies) of a unit. */
class UnitPeopleController extends Controller
{
    /** An existing person, a new one typed inline, or a member of the organization who has no person record yet. */
    private function personRules(): array
    {
        return [
            'person_id' => ['nullable', 'required_without_all:new_person.name,user_id', TenantRule::exists('persons', true)],
            'user_id' => ['nullable', 'uuid', Rule::exists('tenant_memberships', 'user_id')->where('tenant_id', app(CurrentTenant::class)->id())->where('status', MembershipStatus::Active->value)],
            'new_person' => ['nullable', 'array'],
            'new_person.name' => ['nullable', 'required_without_all:person_id,user_id', 'string', 'max:255'],
            'new_person.phone' => ['nullable', 'string', 'max:50'],
            'new_person.email' => ['nullable', 'email:rfc', 'max:255'],
        ];
    }

    private function resolvePerson(array $data, PersonLinker $linker): string
    {
        if (! empty($data['person_id'])) {
            return $data['person_id'];
        }

        Gate::authorize('persons.manage');

        if (! empty($data['user_id'])) {
            return $linker->personForUser(User::findOrFail($data['user_id']))->getKey();
        }

        return Person::create($data['new_person'])->getKey();
    }

    public function storeOwnership(Request $request, Unit $unit, PersonLinker $linker): RedirectResponse
    {
        Gate::authorize('units.manage');

        $data = $request->validate([
            ...$this->personRules(),
            'share_numerator' => ['required', 'integer', 'min:1', 'max:1000000'],
            'share_denominator' => ['required', 'integer', 'min:1', 'max:1000000', 'gte:share_numerator'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'document_ref' => ['nullable', 'string', 'max:255'],
            'is_primary_contact' => ['boolean'],
        ]);

        DB::transaction(function () use ($linker, $unit, $data) {
            $personId = $this->resolvePerson($data, $linker);

            if ($data['is_primary_contact'] ?? false) {
                $unit->ownerships()->update(['is_primary_contact' => false]);
            }

            $unit->ownerships()->create([
                ...collect($data)->only(['share_numerator', 'share_denominator', 'valid_from', 'valid_to', 'document_ref', 'is_primary_contact'])->all(),
                'person_id' => $personId,
            ]);
        });

        return back()->with('success', __('units.owner_added'));
    }

    public function destroyOwnership(Ownership $ownership): RedirectResponse
    {
        Gate::authorize('units.manage');

        $ownership->delete();

        return back()->with('success', __('units.owner_removed'));
    }

    public function storeOccupancy(Request $request, Unit $unit, PersonLinker $linker): RedirectResponse
    {
        Gate::authorize('units.manage');

        $data = $request->validate([
            ...$this->personRules(),
            'kind' => ['required', Rule::enum(OccupancyKind::class)],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'fee_exempt_until' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($linker, $unit, $data) {
            $unit->occupancies()->create([
                ...collect($data)->only(['kind', 'valid_from', 'valid_to', 'fee_exempt_until'])->all(),
                'person_id' => $this->resolvePerson($data, $linker),
            ]);
        });

        return back()->with('success', __('units.resident_added'));
    }

    public function destroyOccupancy(Occupancy $occupancy): RedirectResponse
    {
        Gate::authorize('units.manage');

        $occupancy->delete();

        return back()->with('success', __('units.resident_removed'));
    }

    /** An animal kept in the unit (ЗУЕС чл. 7, ал. 6); a dog needs the number of its vet passport. */
    public function storeAnimal(Request $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('units.manage');

        $data = $request->validate([
            'species' => ['required', Rule::enum(AnimalSpecies::class)],
            'name' => ['nullable', 'string', 'max:255'],
            'vet_passport_number' => ['nullable', 'string', 'max:50', 'required_if:species,dog'],
            'taken_out' => ['boolean'],
            'registered_on' => ['nullable', 'date'],
        ]);

        $unit->animals()->create($data + ['taken_out' => true]);

        return back()->with('success', __('units.animal_added'));
    }

    public function destroyAnimal(Animal $animal): RedirectResponse
    {
        Gate::authorize('units.manage');

        $animal->delete();

        return back()->with('success', __('units.animal_removed'));
    }

    /** A time in which the household does not use the unit (чл. 7, ал. 2, т. 5). */
    public function storeAbsence(Request $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('units.manage');

        $data = $request->validate([
            'from_on' => ['required', 'date'],
            'to_on' => ['nullable', 'date', 'after_or_equal:from_on'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $unit->absences()->create($data);

        return back()->with('success', __('units.absence_added'));
    }

    public function destroyAbsence(UnitAbsence $absence): RedirectResponse
    {
        Gate::authorize('units.manage');

        $absence->delete();

        return back()->with('success', __('units.absence_removed'));
    }

    /** Records that the declaration of чл. 7, ал. 3 was handed in (or, with an empty date, that it was not). */
    public function declaration(Request $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('units.manage');

        $data = $request->validate(['filed_on' => ['nullable', 'date', 'before_or_equal:today']]);
        $unit->update(['declaration_filed_on' => $data['filed_on'] ?? null]);

        return back()->with('success', __('units.declaration_saved'));
    }
}

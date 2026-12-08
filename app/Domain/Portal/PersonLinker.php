<?php

namespace App\Domain\Portal;

use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\PersonScope;

/**
 * Ties a person (owner/resident record of the organization) to the login account that belongs to them.
 * The link is by e-mail address, inside the current tenant only, and never overwrites an existing link.
 * Run in a tenant context.
 */
class PersonLinker
{
    /** After a user joins the organization: link every person record that carries their e-mail. Returns how many were linked. */
    public function linkUser(User $user): int
    {
        return Person::whereNull('user_id')->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])
            ->update(['user_id' => $user->getKey()]);
    }

    /**
     * The person record of a member of the organization: the one already linked to the account, else an unlinked one with the same
     * e-mail address, else a new one made from the account's name and e-mail — so a member can be made an owner or a resident
     * without first typing them in again. Persons are looked up without the building scope, so a member limited to some buildings
     * never gets a second record for someone who already has one in a building they cannot see.
     */
    public function personForUser(User $user): Person
    {
        $persons = Person::withoutGlobalScope(PersonScope::class);

        $person = (clone $persons)->where('user_id', $user->getKey())->first()
            ?? (clone $persons)->whereNull('user_id')->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])->first();

        if ($person === null) {
            $person = new Person(['name' => $user->name, 'email' => $user->email]);
        }

        if ($person->user_id === null) {
            $person->forceFill(['user_id' => $user->getKey()])->save();
        }

        return $person;
    }

    /** After a person is saved: link them to a member of the organization with the same e-mail, if any. */
    public function linkPerson(Person $person): bool
    {
        if ($person->user_id !== null || blank($person->email)) {
            return false;
        }

        $userId = User::whereRaw('lower(email) = ?', [mb_strtolower($person->email)])
            ->whereIn('id', TenantMembership::select('user_id'))->value('id');

        if ($userId === null) {
            return false;
        }

        $person->forceFill(['user_id' => $userId])->save();

        return true;
    }
}

<?php

namespace App\Services;

use App\Enums\SystemRole;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Works out who of the organization's persons can be invited to the portal in one go, and with which role.
 * Run in a tenant context. Nothing is written here.
 */
class BulkPortalInvitation
{
    /**
     * @param  list<string>|null  $personIds  only these persons (null = everybody in the organization)
     * @return array{invite: list<array{email: string, role: string}>, skipped: array<string, int>}
     */
    public function plan(?array $personIds = null): array
    {
        $persons = Person::query()
            ->whereNull('anonymised_at')
            ->when($personIds !== null, fn ($q) => $q->whereIn('id', $personIds))
            ->withExists(['ownerships as owns' => fn ($q) => $q->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()))])
            ->get(['id', 'email', 'user_id']);

        $pending = Invitation::whereNull('accepted_at')->where('expires_at', '>', now())->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip();
        $members = User::whereIn('id', TenantMembership::select('user_id'))->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip();

        $skipped = ['no_email' => 0, 'has_access' => 0, 'invited' => 0];
        /** @var Collection<string, string> $invite email => role key */
        $invite = collect();

        foreach ($persons as $person) {
            $email = filled($person->email) ? mb_strtolower(trim($person->email)) : null;

            if ($email === null) {
                $skipped['no_email']++;
            } elseif ($person->user_id !== null || $members->has($email)) {
                $skipped['has_access']++;
            } elseif ($pending->has($email)) {
                $skipped['invited']++;
            } else {
                // Two persons may share an address (a couple): one invitation, and the owner role wins.
                $role = $person->owns || $invite->get($email) === SystemRole::Owner->value ? SystemRole::Owner->value : SystemRole::Resident->value;
                $invite->put($email, $role);
            }
        }

        return [
            'invite' => $invite->map(fn ($role, $email) => ['email' => $email, 'role' => $role])->values()->all(),
            'skipped' => $skipped,
        ];
    }
}

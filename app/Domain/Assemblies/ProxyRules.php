<?php

namespace App\Domain\Assemblies;

use App\Enums\ProxyCertification;
use App\Enums\ProxyForm;
use App\Enums\ProxyKind;
use App\Models\Unit;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who may represent an owner at the general assembly, and how (ЗУЕС чл. 14).
 *
 *  - ал. 1: an adult member of the household entered in the book, or another owner; orally (at this or an earlier meeting, written in the
 *    protocol), in writing, or as an electronic document sent to the board's e-mail;
 *  - ал. 2: owners that are the municipality, the state or legal persons are represented by their organs (the mayor, the minister, …);
 *  - ал. 3: anyone else only by a written authorization with a notarized signature, or by a lawyer with a written authorization;
 *  - ал. 4: one person represents at most three owners and/or users;
 *  - ал. 5: the proxy's participation is written in the protocol and a copy of the authorization is attached to it.
 *
 * Who the proxy is, is known by the name typed: two entries with the same name (case and spacing aside) are the same person.
 */
final class ProxyRules
{
    public const MAX_REPRESENTED = 3;

    /**
     * @param  list<array<string, mixed>>  $entries  the attendance rows as sent (index = the row of the form)
     * @param  Collection<string, Unit>  $units  the units of the entries, with `ownerships` loaded
     */
    public static function check(array $entries, $units): void
    {
        $errors = [];
        $represented = []; // proxy key => [owner id|unit id => true]

        foreach (array_values($entries) as $i => $e) {
            $name = trim((string) ($e['proxy_name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $kind = ProxyKind::tryFrom((string) ($e['proxy_kind'] ?? ''));
            $form = ProxyForm::tryFrom((string) ($e['proxy_form'] ?? ''));
            $certification = ProxyCertification::tryFrom((string) ($e['proxy_certification'] ?? ''));

            if ($kind === null) {
                $errors["entries.$i.proxy_kind"] = __('assemblies.errors.proxy_kind');
            }
            if ($form === null) {
                $errors["entries.$i.proxy_form"] = __('assemblies.errors.proxy_form');
            }

            if ($kind === ProxyKind::ThirdParty) {
                if ($form !== null && $form !== ProxyForm::Written) {
                    $errors["entries.$i.proxy_form"] = __('assemblies.errors.third_party_written'); // ал. 3
                } elseif ($certification === null) {
                    $errors["entries.$i.proxy_certification"] = __('assemblies.errors.third_party_certified');
                }
            }

            if ($form !== null && $form !== ProxyForm::Oral && blank($e['proxy_document'] ?? null)) {
                $errors["entries.$i.proxy_document"] = __('assemblies.errors.proxy_document'); // ал. 5: a copy goes with the protocol
            }

            // Whom this proxy represents: the distinct owners of the units (a unit with no owner entered counts as one).
            $unit = $units[$e['unit_id']] ?? null;
            $owners = $unit?->ownerships->filter->isActive()->pluck('person_id')->all() ?: [];
            $key = mb_strtolower(preg_replace('/\s+/u', ' ', $name));
            foreach ($owners ?: ['unit:'.($e['unit_id'] ?? $i)] as $owner) {
                $represented[$key][$owner] = $i;
            }
        }

        foreach ($represented as $owners) {
            if (count($owners) > self::MAX_REPRESENTED) {
                foreach (array_unique($owners) as $row) {
                    $errors["entries.$row.proxy_name"] = __('assemblies.errors.proxy_limit', ['max' => self::MAX_REPRESENTED]);
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}

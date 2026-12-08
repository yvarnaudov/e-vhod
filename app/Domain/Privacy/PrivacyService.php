<?php

namespace App\Domain\Privacy;

use App\Enums\SystemRole;
use App\Models\AssemblyAttendance;
use App\Models\AuditLog;
use App\Models\BuildingOfficer;
use App\Models\Invitation;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\PrivacyRequest;
use App\Models\Signal;
use App\Models\TenantMembership;
use BackedEnum;
use Illuminate\Support\Facades\DB;

/**
 * GDPR tools for a person record: a machine-readable export (Art. 15/20) and anonymisation (Art. 17).
 *
 * Anonymisation keeps the row — ownership history, payments and assembly records must stay consistent for legal and
 * accounting reasons — but removes everything that identifies the person. It is refused while the person is still
 * an owner, a resident or an officer of a building. Run in a tenant context.
 */
class PrivacyService
{
    public const ANONYMOUS_NAME = 'Анонимизирано лице';

    /** Reasons why the person cannot be anonymised right now (empty = allowed). @return list<string> */
    public function blockers(Person $person): array
    {
        $active = fn ($q) => $q->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()));
        $reasons = [];

        if ($person->anonymised_at !== null) {
            return [__('privacy.already_anonymised')];
        }
        if (Ownership::where('person_id', $person->id)->where($active)->exists()) {
            $reasons[] = __('privacy.blocker_ownership');
        }
        if (Occupancy::where('person_id', $person->id)->where($active)->exists()) {
            $reasons[] = __('privacy.blocker_occupancy');
        }
        if (BuildingOfficer::where('person_id', $person->id)->where($active)->exists()) {
            $reasons[] = __('privacy.blocker_officer');
        }

        return $reasons;
    }

    /** Everything the organization holds about the person. @return array<string, mixed> */
    public function export(Person $person): array
    {
        $date = fn ($d) => $d?->toDateString();
        $enum = fn ($v) => $v instanceof BackedEnum ? $v->value : $v;

        $user = $person->user_id ? $person->user()->first(['id', 'name', 'email']) : null;

        $data = [
            'exported_at' => now()->toIso8601String(),
            'person' => [
                'id' => $person->id, 'name' => $person->name, 'phone' => $person->phone, 'email' => $person->email, 'address' => $person->address, 'notes' => $person->notes,
                'consent_given_at' => $person->gdpr_consent_at?->toIso8601String(), 'created_at' => $person->created_at->toIso8601String(),
                'portal_account' => $user ? ['name' => $user->name, 'email' => $user->email] : null,
            ],
            'ownerships' => Ownership::where('person_id', $person->id)->with(['unit.type:id,name', 'unit.entrance:id,name', 'unit.building:id,name'])->get()
                ->map(fn (Ownership $o) => [
                    'building' => $o->unit->building->name, 'unit' => $o->unit->label(), 'share' => $o->share_numerator.'/'.$o->share_denominator,
                    'valid_from' => $date($o->valid_from), 'valid_to' => $date($o->valid_to), 'document_ref' => $o->document_ref,
                ])->all(),
            'occupancies' => Occupancy::where('person_id', $person->id)->with(['unit.type:id,name', 'unit.entrance:id,name', 'unit.building:id,name'])->get()
                ->map(fn (Occupancy $o) => [
                    'building' => $o->unit->building->name, 'unit' => $o->unit->label(), 'kind' => $enum($o->kind),
                    'valid_from' => $date($o->valid_from), 'valid_to' => $date($o->valid_to),
                ])->all(),
            'officer_positions' => BuildingOfficer::where('person_id', $person->id)->with('building:id,name')->get()
                ->map(fn (BuildingOfficer $o) => ['building' => $o->building->name, 'position' => $enum($o->position), 'valid_from' => $date($o->valid_from), 'valid_to' => $date($o->valid_to)])->all(),
            'payments_made' => Payment::where('payer_person_id', $person->id)->with(['unit.type:id,name', 'unit.entrance:id,name'])->orderBy('received_on')->get()
                ->map(fn (Payment $p) => [
                    'receipt_number' => $p->receipt_number, 'received_on' => $date($p->received_on), 'amount' => $p->amount_minor / 100, 'currency' => $p->currency,
                    'unit' => $p->unit->label(), 'voided' => $p->isVoid(),
                ])->all(),
            'signals_reported' => Signal::where('reporter_person_id', $person->id)->orderBy('created_at')->get()
                ->map(fn (Signal $s) => ['title' => $s->title, 'status' => $s->status->value, 'created_at' => $s->created_at->toIso8601String()])->all(),
            'assembly_attendance' => AssemblyAttendance::where('attendee_person_id', $person->id)->with('assembly:id,scheduled_at,building_id')->get()
                ->map(fn (AssemblyAttendance $a) => ['assembly_date' => $a->assembly?->scheduled_at?->toIso8601String(), 'proxy_name' => $a->proxy_name])->all(),
            'journal_entries' => AuditLog::where('auditable_type', 'person')->where('auditable_id', $person->id)->orderBy('created_at')->get()
                ->map(fn (AuditLog $l) => ['at' => $l->created_at->toIso8601String(), 'action' => $l->action, 'by' => $l->user_name])->all(),
        ];

        AuditLog::note('person_exported', 'person', $person->id, $person->name);

        return $data;
    }

    /** @throws \DomainException when the person still has an active role in a building */
    public function anonymise(Person $person): void
    {
        $blockers = $this->blockers($person);
        if ($blockers !== []) {
            throw new \DomainException(implode(' ', $blockers));
        }

        DB::transaction(function () use ($person) {
            $email = $person->email;
            $userId = $person->user_id;

            // The portal login ends with the person; staff accounts are none of the person record's business.
            if ($userId) {
                TenantMembership::where('user_id', $userId)
                    ->whereHas('role', fn ($q) => $q->whereIn('key', [SystemRole::Owner->value, SystemRole::Resident->value]))->get()->each->delete();
            }
            if ($email) {
                Invitation::whereNull('accepted_at')->where('email', mb_strtolower($email))->delete();
            }

            // Saved quietly: the generic journal would otherwise record the old name in the entry it writes.
            $person->forceFill([
                'name' => self::ANONYMOUS_NAME, 'phone' => null, 'email' => null, 'address' => null, 'notes' => null, 'user_id' => null,
                'gdpr_consent_at' => null, 'anonymised_at' => now(),
            ])->saveQuietly();

            // The one place journal rows are changed: scrubbing personal data out of earlier entries about this person.
            DB::table('audit_logs')->where('tenant_id', $person->tenant_id)->where('auditable_type', 'person')->where('auditable_id', $person->id)
                ->update(['label' => self::ANONYMOUS_NAME, 'old_values' => null, 'new_values' => null]);

            // What the person wrote in a request may identify them; the request itself is answered and kept.
            PrivacyRequest::where('person_id', $person->id)->update(['message' => null]);
            foreach (PrivacyRequest::where('person_id', $person->id)->where('status', PrivacyRequest::OPEN)->get() as $request) {
                $request->update(['status' => PrivacyRequest::DONE, 'response' => __('privacy.request_done_by_anonymising'), 'handled_at' => now()]);
            }

            AuditLog::note('person_anonymised', 'person', $person->id, self::ANONYMOUS_NAME);
        });
    }
}

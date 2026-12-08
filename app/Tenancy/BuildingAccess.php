<?php

namespace App\Tenancy;

use App\Models\AbsenteeDeclaration;
use App\Models\Animal;
use App\Models\Announcement;
use App\Models\Assembly;
use App\Models\BankAccount;
use App\Models\BankImportBatch;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\Contract;
use App\Models\DebtStatement;
use App\Models\Document;
use App\Models\Entrance;
use App\Models\EpayInvoice;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\EpaySettlement;
use App\Models\Expense;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\FundTransfer;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\PassportMeasure;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Person;
use App\Models\Signal;
use App\Models\SignalComment;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyParticipation;
use App\Models\SurveyQuestion;
use App\Models\TechnicalPassport;
use App\Models\Unit;
use App\Models\UnitAbsence;
use App\Models\Vote;

/**
 * Which buildings the logged-in member may work in: every one (null) or a fixed set. Second layer next to the tenant:
 * building-owned models carry a global scope that reads this, so lists, route binding (404) and relations are
 * narrowed everywhere without each controller remembering to. Commands, jobs and `CurrentTenant::run()` are unrestricted.
 */
class BuildingAccess
{
    /** Models that have a building_id of their own (Building itself uses `id`). Value: nullable = also visible when building_id is null (organization-wide). */
    public const DIRECT = [
        Building::class => false, Entrance::class => false, Unit::class => false, FeeSchedule::class => false, Charge::class => false,
        Campaign::class => false, TechnicalPassport::class => false, PassportMeasure::class => false, Payment::class => false, Fund::class => false, FundTransaction::class => false, FundTransfer::class => false,
        BankAccount::class => false, Expense::class => false, Assembly::class => false, BuildingOfficer::class => false, Signal::class => false,
        Contract::class => false, Announcement::class => true, Document::class => true, Survey::class => false,
        EpayMerchant::class => false, EpayInvoice::class => false, EpayNotification::class => false, EpaySettlement::class => false,
    ];

    /** Models reached through a parent: model => [foreign key, parent model]. Persons are handled by PersonScope. */
    public const THROUGH = [
        Ownership::class => ['unit_id', Unit::class], Occupancy::class => ['unit_id', Unit::class], PaymentAllocation::class => ['payment_id', Payment::class],
        BankTransaction::class => ['bank_account_id', BankAccount::class], BankImportBatch::class => ['bank_account_id', BankAccount::class],
        SignalComment::class => ['signal_id', Signal::class], SurveyQuestion::class => ['survey_id', Survey::class],
        SurveyParticipation::class => ['survey_id', Survey::class], SurveyAnswer::class => ['survey_id', Survey::class], Vote::class => ['unit_id', Unit::class],
        Animal::class => ['unit_id', Unit::class], UnitAbsence::class => ['unit_id', Unit::class], AbsenteeDeclaration::class => ['unit_id', Unit::class], DebtStatement::class => ['unit_id', Unit::class],
    ];

    /** @var list<string>|null null = unrestricted */
    private ?array $ids = null;

    private int $lifted = 0;

    /** The building the member works in right now (a view filter, not a permission). Null only while an organization has no building yet. */
    private ?string $focus = null;

    /** The same building, kept when a request suspends the filter (the building pages) so the switcher still shows it. */
    private ?string $chosen = null;

    /** @param list<string>|null $ids */
    public function restrictTo(?array $ids): void
    {
        $this->ids = $ids === null ? null : array_values(array_unique($ids));
    }

    /** Is the member limited to some buildings by their role? Authorization asks this one; the active building never changes it. */
    public function isRestricted(): bool
    {
        return $this->lifted === 0 && $this->ids !== null;
    }

    public function focusOn(?string $buildingId): void
    {
        $this->focus = $this->chosen = $buildingId;
    }

    /** The building the member chose, even on a request that does not filter by it. */
    public function chosen(): ?string
    {
        return $this->chosen;
    }

    /** For this request only: the building pages work on the building in the URL, whichever one is active. */
    public function suspendFocus(): void
    {
        $this->focus = null;
    }

    public function focus(): ?string
    {
        return $this->lifted === 0 ? $this->focus : null;
    }

    /** Do the queries have to be narrowed: by the member's limits, by the active building, or both? The scopes ask this one. */
    public function narrows(): bool
    {
        return $this->lifted === 0 && ($this->ids !== null || $this->focus !== null);
    }

    /** The buildings the scopes let through: the active one, else the member's own set; null = no narrowing. @return list<string>|null */
    public function scopeIds(): ?array
    {
        if (! $this->narrows()) {
            return null;
        }

        return $this->focus !== null ? [$this->focus] : $this->ids;
    }

    /** Runs a callback without the active building (the member's limits still apply), e.g. to list what they could switch to. */
    public function unfocused(callable $callback): mixed
    {
        $previous = $this->focus;
        $this->focus = null;

        try {
            return $callback();
        } finally {
            $this->focus = $previous;
        }
    }

    /** Where the chosen building is kept: one key per organization, in the session. */
    public static function sessionKey(string $tenantId): string
    {
        return 'active_building.'.$tenantId;
    }

    /** @return list<string>|null */
    public function ids(): ?array
    {
        return $this->isRestricted() ? $this->ids : null;
    }

    public function allows(?string $buildingId): bool
    {
        return ! $this->isRestricted() || ($buildingId !== null && in_array($buildingId, $this->ids, true));
    }

    /** Organization-wide records (no building) may be read but not changed by a member limited to some buildings. */
    public function abortIfOrganizationWide(?string $buildingId): void
    {
        abort_if($this->isRestricted() && $buildingId === null, 403, __('members.scope_forbidden'));
    }

    /** Runs a callback as the system (no building restriction), e.g. to count something organization-wide. */
    public function lifted(callable $callback): mixed
    {
        $this->lifted++;

        try {
            return $callback();
        } finally {
            $this->lifted--;
        }
    }

    /** The scoped model behind a table name, for validation rules. @return class-string|null */
    public static function modelForTable(string $table): ?string
    {
        static $map = null;

        $map ??= collect([...array_keys(self::DIRECT), ...array_keys(self::THROUGH), Person::class])
            ->mapWithKeys(fn (string $class) => [(new $class)->getTable() => $class])->all();

        return $map[$table] ?? null;
    }
}

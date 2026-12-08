<?php

namespace App\Enums;

/** Default roles created for every new tenant. */
enum SystemRole: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Cashier = 'cashier';
    case Board = 'board';
    case Owner = 'owner';
    case Resident = 'resident';

    public function label(): string
    {
        return __('roles.'.$this->value.'.name');
    }

    public function description(): string
    {
        return __('roles.'.$this->value.'.description');
    }

    /** Portal roles are scoped to the user's own units and need the portal feature. */
    public function isPortal(): bool
    {
        return in_array($this, [self::Owner, self::Resident], true);
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Admin => Permission::cases(),
            self::Manager => [
                Permission::BuildingsView, Permission::BuildingsManage, Permission::UnitsView, Permission::UnitsManage,
                Permission::PersonsView, Permission::PersonsManage, Permission::FeesManage, Permission::ChargesView,
                Permission::ChargesGenerate, Permission::PaymentsView, Permission::PaymentsRecord, Permission::ExpensesView,
                Permission::ExpensesManage, Permission::FundsView, Permission::ReportsView, Permission::AssembliesView,
                Permission::AssembliesManage, Permission::VotesRecord, Permission::AnnouncementsView, Permission::AnnouncementsManage, Permission::SurveysView, Permission::SurveysManage, Permission::SignalsView,
                Permission::SignalsManage, Permission::DocumentsView, Permission::DocumentsManage, Permission::SuppliersManage,
            ],
            self::Cashier => [
                Permission::BuildingsView, Permission::UnitsView, Permission::PersonsView, Permission::ChargesView,
                Permission::PaymentsView, Permission::PaymentsRecord, Permission::ExpensesView, Permission::ExpensesManage,
                Permission::FundsView, Permission::ReportsView, Permission::AnnouncementsView, Permission::SurveysView,
            ],
            self::Board => [
                Permission::BuildingsView, Permission::UnitsView, Permission::ChargesView, Permission::PaymentsView,
                Permission::ExpensesView, Permission::ExpensesApprove, Permission::FundsView, Permission::ReportsView,
                Permission::AssembliesView, Permission::AnnouncementsView, Permission::SurveysView, Permission::SignalsView, Permission::DocumentsView, Permission::AuditView,
            ],
            self::Owner, self::Resident => [],
        };
    }
}

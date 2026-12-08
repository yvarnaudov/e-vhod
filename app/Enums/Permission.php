<?php

namespace App\Enums;

enum Permission: string
{
    case TenantSettingsManage = 'tenant.settings.manage';
    case MembersManage = 'members.manage';
    case RolesManage = 'roles.manage';
    case BuildingsView = 'buildings.view';
    case BuildingsManage = 'buildings.manage';
    case UnitsView = 'units.view';
    case UnitsManage = 'units.manage';
    case PersonsView = 'persons.view';
    case PersonsManage = 'persons.manage';
    case FeesManage = 'fees.manage';
    case ChargesView = 'charges.view';
    case ChargesGenerate = 'charges.generate';
    case PaymentsView = 'payments.view';
    case PaymentsRecord = 'payments.record';
    case PaymentsVoid = 'payments.void';
    case ExpensesView = 'expenses.view';
    case ExpensesManage = 'expenses.manage';
    case ExpensesApprove = 'expenses.approve';
    case FundsView = 'funds.view';
    case ReportsView = 'reports.view';
    case AssembliesView = 'assemblies.view';
    case AssembliesManage = 'assemblies.manage';
    case VotesRecord = 'votes.record';
    case AnnouncementsView = 'announcements.view';
    case AnnouncementsManage = 'announcements.manage';
    case SurveysView = 'surveys.view';
    case SurveysManage = 'surveys.manage';
    case SignalsView = 'signals.view';
    case SignalsManage = 'signals.manage';
    case DocumentsView = 'documents.view';
    case DocumentsManage = 'documents.manage';
    case SuppliersManage = 'suppliers.manage';
    case AuditView = 'audit.view';
    case PrivacyManage = 'privacy.manage';

    public function label(): string
    {
        return __('permissions.'.$this->value);
    }

    /** @return list<self> */
    public static function staffAll(): array
    {
        return self::cases();
    }
}

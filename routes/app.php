<?php

use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\TenantAdminController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PasskeyOfferController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\Tenant\ActiveBuildingController;
use App\Http\Controllers\Tenant\AnnouncementController;
use App\Http\Controllers\Tenant\AssemblyController;
use App\Http\Controllers\Tenant\AssemblyDocumentController;
use App\Http\Controllers\Tenant\AssemblyMeetingController;
use App\Http\Controllers\Tenant\AuditLogController;
use App\Http\Controllers\Tenant\BankAccountController;
use App\Http\Controllers\Tenant\BankImportController;
use App\Http\Controllers\Tenant\BankTransactionController;
use App\Http\Controllers\Tenant\BuildingController;
use App\Http\Controllers\Tenant\BuildingRegistryController;
use App\Http\Controllers\Tenant\CampaignController;
use App\Http\Controllers\Tenant\ChargeController;
use App\Http\Controllers\Tenant\ContractController;
use App\Http\Controllers\Tenant\DashboardController;
use App\Http\Controllers\Tenant\DebtDocumentController;
use App\Http\Controllers\Tenant\DocumentController;
use App\Http\Controllers\Tenant\EpayController;
use App\Http\Controllers\Tenant\ExpenseCategoryController;
use App\Http\Controllers\Tenant\ExpenseController;
use App\Http\Controllers\Tenant\FeeScheduleController;
use App\Http\Controllers\Tenant\FundController;
use App\Http\Controllers\Tenant\MemberController;
use App\Http\Controllers\Tenant\NotificationController;
use App\Http\Controllers\Tenant\OrganizationController;
use App\Http\Controllers\Tenant\OrganizationSettingsController;
use App\Http\Controllers\Tenant\PassportController;
use App\Http\Controllers\Tenant\PaymentController;
use App\Http\Controllers\Tenant\PersonController;
use App\Http\Controllers\Tenant\PortalAssemblyController;
use App\Http\Controllers\Tenant\PortalController;
use App\Http\Controllers\Tenant\PortalEpayController;
use App\Http\Controllers\Tenant\PortalPrivacyController;
use App\Http\Controllers\Tenant\PortalSignalController;
use App\Http\Controllers\Tenant\PortalSurveyController;
use App\Http\Controllers\Tenant\PrivacyRequestController;
use App\Http\Controllers\Tenant\ReportController;
use App\Http\Controllers\Tenant\RoleController;
use App\Http\Controllers\Tenant\SearchController;
use App\Http\Controllers\Tenant\SignalController;
use App\Http\Controllers\Tenant\SupplierController;
use App\Http\Controllers\Tenant\SurveyController;
use App\Http\Controllers\Tenant\UnitController;
use App\Http\Controllers\Tenant\UnitDeclarationController;
use App\Http\Controllers\Tenant\UnitImportController;
use App\Http\Controllers\Tenant\UnitPeopleController;
use App\Http\Controllers\TenantSwitcherController;
use App\Http\Controllers\TwoFactorController;
use Illuminate\Support\Facades\Route;

// Everything in this file lives behind /app (see routes/web.php). The entry point sends members to their (last) tenant.
Route::get('/', HomeController::class)->name('home');

// Invitation links are public: the invitee may not have an account yet.
Route::inertia('/privacy', 'Privacy')->name('privacy');
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->name('invitations.accept');

Route::middleware('auth')->group(function () {
    Route::middleware('last-tenant')->group(function () {
        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

        Route::post('/profile/two-factor', [TwoFactorController::class, 'store'])->name('two-factor.enable');
        Route::post('/profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:6,1')->name('two-factor.confirm');
        Route::post('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('two-factor.recovery-codes');
        Route::delete('/profile/two-factor', [TwoFactorController::class, 'destroy'])->name('two-factor.disable');

        Route::post('/profile/passkeys/options', [PasskeyController::class, 'options'])->middleware('throttle:10,1')->name('passkeys.options');
        Route::post('/profile/passkeys', [PasskeyController::class, 'store'])->middleware('throttle:10,1')->name('passkeys.store');
        // Asked once per sign-in with the password (the offer is used up by asking), so its limit only stops abuse: someone signing in
        // often (several tabs, a shared office address, the browser tests) must not meet it.
        Route::post('/profile/passkeys/offer/options', [PasskeyOfferController::class, 'options'])->middleware('throttle:60,1')->name('passkeys.offer.options');
        Route::post('/profile/passkeys/offer', [PasskeyOfferController::class, 'store'])->middleware('throttle:10,1')->name('passkeys.offer.store');
        Route::put('/profile/passkeys/{passkey}', [PasskeyController::class, 'update'])->name('passkeys.update');
        Route::delete('/profile/passkeys/{passkey}', [PasskeyController::class, 'destroy'])->name('passkeys.destroy');
    });

    // The devices that receive push (user level, not organization level).
    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
    Route::post('/push-subscriptions/test', [PushSubscriptionController::class, 'test'])->name('push.test');

    Route::get('/tenants', [TenantSwitcherController::class, 'index'])->name('tenants.index');
    Route::post('/impersonation/stop', [TenantAdminController::class, 'stopImpersonation'])->name('impersonation.stop');
});

// Platform (super-admin) area.
Route::middleware(['auth', 'verified', 'platform'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('settings', [PlatformSettingsController::class, 'edit'])->name('settings.edit');
    Route::put('settings', [PlatformSettingsController::class, 'update'])->name('settings.update');
    Route::get('tenants', [TenantAdminController::class, 'index'])->name('tenants.index');
    Route::get('tenants/{tenant:id}', [TenantAdminController::class, 'show'])->name('tenants.show');
    Route::put('tenants/{tenant:id}/status', [TenantAdminController::class, 'updateStatus'])->name('tenants.status');
    Route::put('tenants/{tenant:id}/plan', [TenantAdminController::class, 'updatePlan'])->name('tenants.plan');
    Route::post('tenants/{tenant:id}/overrides', [TenantAdminController::class, 'setOverride'])->name('tenants.overrides.set');
    Route::delete('tenants/{tenant:id}/overrides/{override}', [TenantAdminController::class, 'deleteOverride'])->name('tenants.overrides.delete');
    Route::post('tenants/{tenant:id}/impersonate/{user}', [TenantAdminController::class, 'impersonate'])->name('tenants.impersonate');
});

// Everything inside a tenant lives under /t/{tenant}. `tenant` middleware = membership check + tenant context;
// `two-factor` = the organization's rule on a second factor (sends a member without one to set it up).
Route::middleware(['auth', 'verified', 'tenant', 'two-factor'])
    ->prefix('t/{tenant}')
    ->name('tenant.')
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::post('active-building', ActiveBuildingController::class)->name('active-building');

        // The pages that manage the buildings name their building themselves, so the active building does not narrow them.
        Route::middleware('any-building')->group(function () {
            Route::middleware('all-buildings')->group(function () {
                Route::post('buildings', [BuildingController::class, 'store'])->name('buildings.store');
                Route::delete('buildings/{building}', [BuildingController::class, 'destroy'])->name('buildings.destroy');
            });
            Route::get('buildings/{building}/details', [BuildingController::class, 'details'])->name('buildings.details');
            Route::put('buildings/{building}', [BuildingController::class, 'update'])->name('buildings.update');
            Route::get('buildings/{building}/registry-sheet', [BuildingRegistryController::class, 'sheet'])->name('buildings.registry.sheet');
            Route::get('buildings/{building}/registry-package', [BuildingRegistryController::class, 'package'])->name('buildings.registry.package');
        });

        Route::get('units/import', [UnitImportController::class, 'create'])->name('units.import');
        Route::get('units/import/template', [UnitImportController::class, 'template'])->name('units.import.template');
        Route::post('units/import/preview', [UnitImportController::class, 'preview'])->name('units.import.preview');
        Route::post('units/import', [UnitImportController::class, 'commit'])->name('units.import.commit');
        Route::resource('units', UnitController::class);
        Route::post('units/{unit}/ownerships', [UnitPeopleController::class, 'storeOwnership'])->name('ownerships.store');
        Route::delete('ownerships/{ownership}', [UnitPeopleController::class, 'destroyOwnership'])->name('ownerships.destroy');
        Route::post('units/{unit}/occupancies', [UnitPeopleController::class, 'storeOccupancy'])->name('occupancies.store');
        Route::delete('occupancies/{occupancy}', [UnitPeopleController::class, 'destroyOccupancy'])->name('occupancies.destroy');
        Route::post('units/{unit}/animals', [UnitPeopleController::class, 'storeAnimal'])->name('animals.store');
        Route::delete('animals/{animal}', [UnitPeopleController::class, 'destroyAnimal'])->name('animals.destroy');
        Route::post('units/{unit}/absences', [UnitPeopleController::class, 'storeAbsence'])->name('absences.store');
        Route::delete('absences/{absence}', [UnitPeopleController::class, 'destroyAbsence'])->name('absences.destroy');
        Route::put('units/{unit}/declaration', [UnitPeopleController::class, 'declaration'])->name('units.declaration');
        Route::get('units/{unit}/declaration', [UnitDeclarationController::class, 'show'])->name('units.declaration.show');
        Route::get('passport', [PassportController::class, 'index'])->name('passport.index');
        Route::get('passport/{building}', [PassportController::class, 'show'])->name('passport.show');
        Route::put('passport/{building}', [PassportController::class, 'update'])->name('passport.update');
        Route::post('passport/{building}/measures', [PassportController::class, 'storeMeasure'])->name('passport.measures.store');
        Route::put('passport-measures/{measure}', [PassportController::class, 'updateMeasure'])->name('passport.measures.update');
        Route::delete('passport-measures/{measure}', [PassportController::class, 'destroyMeasure'])->name('passport.measures.destroy');
        Route::post('units/{unit}/debt-statements', [DebtDocumentController::class, 'issue'])->name('units.debt-statements.issue');
        Route::get('debt-statements/{statement}', [DebtDocumentController::class, 'download'])->name('debt-statements.download');
        Route::get('units/{unit}/execution-application', [DebtDocumentController::class, 'application'])->name('units.execution-application');

        Route::post('persons/invite-portal', [PersonController::class, 'invitePortalBulk'])->name('persons.invite-portal-bulk');
        Route::resource('persons', PersonController::class)->except('show');
        Route::get('persons/{person}/export', [PersonController::class, 'export'])->name('persons.export');
        Route::post('persons/{person}/anonymise', [PersonController::class, 'anonymise'])->name('persons.anonymise');
        Route::post('persons/{person}/invite-portal', [PersonController::class, 'invitePortal'])->name('persons.invite-portal');

        // Owner / resident portal (paid feature). Everything is limited to the user's own units inside the controllers.
        Route::middleware('feature:feature.portal')->prefix('portal')->name('portal.')->group(function () {
            Route::get('/', [PortalController::class, 'home'])->name('home');
            Route::get('units/{unit}', [PortalController::class, 'unit'])->name('unit');
            Route::post('units/{unit}/epay', [PortalEpayController::class, 'start'])->name('epay.start');
            Route::get('epay/{epayInvoice}', [PortalEpayController::class, 'go'])->name('epay.go');
            Route::get('epay/{epayInvoice}/back/{result}', [PortalEpayController::class, 'back'])->whereIn('result', ['ok', 'cancel'])->name('epay.back');
            Route::get('payments/{payment}/receipt', [PortalController::class, 'receipt'])->name('receipt');
            Route::get('announcements', [PortalController::class, 'announcementIndex'])->name('announcements.index');
            Route::get('announcements/{announcement}', [PortalController::class, 'announcementShow'])->name('announcements.show');
            Route::get('surveys', [PortalSurveyController::class, 'index'])->name('surveys.index');
            Route::get('surveys/{survey}', [PortalSurveyController::class, 'show'])->name('surveys.show');
            Route::post('surveys/{survey}', [PortalSurveyController::class, 'submit'])->name('surveys.submit');
            Route::get('privacy', [PortalPrivacyController::class, 'show'])->name('privacy');
            Route::get('privacy/export', [PortalPrivacyController::class, 'export'])->name('privacy.export');
            Route::post('privacy/erasure', [PortalPrivacyController::class, 'requestErasure'])->name('privacy.erasure');
            Route::get('documents', [PortalController::class, 'documentIndex'])->name('documents.index');
            Route::get('documents/{document}/download', [PortalController::class, 'documentDownload'])->name('documents.download');
            Route::get('signals', [PortalSignalController::class, 'index'])->name('signals.index');
            Route::get('signals/create', [PortalSignalController::class, 'create'])->name('signals.create');
            Route::post('signals', [PortalSignalController::class, 'store'])->name('signals.store');
            Route::get('signals/{signal}', [PortalSignalController::class, 'show'])->name('signals.show');
            Route::post('signals/{signal}/comments', [PortalSignalController::class, 'comment'])->name('signals.comment');
            Route::middleware('feature:feature.assemblies')->group(function () {
                Route::get('assemblies/{assembly}', [PortalAssemblyController::class, 'show'])->name('assemblies.show');
                Route::post('assemblies/{assembly}/attend', [PortalAssemblyController::class, 'attend'])->name('assemblies.attend');
                Route::put('assemblies/{assembly}/items/{item}/vote', [PortalAssemblyController::class, 'vote'])->name('assemblies.vote');
            });
        });

        Route::get('privacy-requests', [PrivacyRequestController::class, 'index'])->name('privacy-requests.index');
        Route::put('privacy-requests/{privacyRequest}', [PrivacyRequestController::class, 'update'])->name('privacy-requests.update');
        Route::get('organization', [OrganizationController::class, 'show'])->name('organization');
        Route::get('search', SearchController::class)->name('search');
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::get('notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');
        Route::put('notifications/preferences', [NotificationController::class, 'updatePreferences'])->name('notifications.preferences.update');
        Route::get('notifications/{notification}', [NotificationController::class, 'open'])->name('notifications.open');

        Route::post('fee-schedules/preview', [FeeScheduleController::class, 'preview'])->name('fee-schedules.preview');
        Route::post('fee-schedules/{fee_schedule}/generate', [FeeScheduleController::class, 'generate'])->name('fee-schedules.generate');
        Route::resource('fee-schedules', FeeScheduleController::class);

        Route::middleware('feature:feature.campaigns')->group(function () {
            Route::post('campaigns/{campaign}/launch', [CampaignController::class, 'launch'])->name('campaigns.launch');
            Route::post('campaigns/{campaign}/close', [CampaignController::class, 'close'])->name('campaigns.close');
            Route::post('campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])->name('campaigns.cancel');
            Route::resource('campaigns', CampaignController::class);
        });

        Route::get('charges', [ChargeController::class, 'index'])->name('charges.index');
        Route::get('charges/create', [ChargeController::class, 'create'])->name('charges.create');
        Route::post('charges', [ChargeController::class, 'store'])->name('charges.store');
        Route::post('charges/generate', [ChargeController::class, 'generate'])->name('charges.generate');
        Route::get('payments/allocation-preview', [PaymentController::class, 'allocationPreview'])->name('payments.allocation-preview');
        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/create', [PaymentController::class, 'create'])->name('payments.create');
        Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
        Route::get('payments/{payment}/receipt', [PaymentController::class, 'receipt'])->name('payments.receipt');
        Route::post('payments/{payment}/void', [PaymentController::class, 'void'])->name('payments.void');
        Route::post('charges/{charge}/void', [ChargeController::class, 'void'])->name('charges.void');

        Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve');
        Route::post('expenses/{expense}/pay', [ExpenseController::class, 'pay'])->name('expenses.pay');
        Route::post('expenses/{expense}/void', [ExpenseController::class, 'void'])->name('expenses.void');
        Route::resource('expenses', ExpenseController::class)->except('destroy');

        Route::put('suppliers', [SupplierController::class, 'save'])->name('suppliers.save');
        Route::resource('contracts', ContractController::class);
        Route::put('expense-categories', [ExpenseCategoryController::class, 'save'])->name('expense-categories.save');

        Route::get('funds/{fund}', [FundController::class, 'show'])->name('funds.show');
        Route::put('funds/{fund}/opening', [FundController::class, 'updateOpening'])->name('funds.opening');
        Route::post('funds/{fund}/transfer', [FundController::class, 'transfer'])->name('funds.transfer');

        Route::middleware('feature:feature.assemblies')->group(function () {
            Route::resource('assemblies', AssemblyController::class);
            Route::post('assemblies/{assembly}/invite', [AssemblyController::class, 'invite'])->name('assemblies.invite');
            Route::post('assemblies/{assembly}/send-invitations', [AssemblyController::class, 'sendInvitations'])->name('assemblies.send-invitations');
            Route::post('assemblies/{assembly}/start', [AssemblyController::class, 'start'])->name('assemblies.start');
            Route::post('assemblies/{assembly}/close', [AssemblyController::class, 'close'])->name('assemblies.close');
            Route::put('assemblies/{assembly}/protocol-notice', [AssemblyController::class, 'protocolNotice'])->name('assemblies.protocol-notice');
            Route::post('assemblies/{assembly}/cancel', [AssemblyController::class, 'cancel'])->name('assemblies.cancel');
            Route::post('assemblies/{assembly}/repeat', [AssemblyController::class, 'repeat'])->name('assemblies.repeat');
            Route::put('assemblies/{assembly}/agenda', [AssemblyMeetingController::class, 'agenda'])->name('assemblies.agenda');
            Route::post('assemblies/{assembly}/non-attendance', [AssemblyMeetingController::class, 'allowNonAttendance'])->name('assemblies.non-attendance');
            Route::post('assemblies/{assembly}/end-meeting', [AssemblyMeetingController::class, 'endMeeting'])->name('assemblies.end-meeting');
            Route::post('assemblies/{assembly}/declarations', [AssemblyMeetingController::class, 'declaration'])->name('assemblies.declarations.store');
            Route::delete('declarations/{declaration}', [AssemblyMeetingController::class, 'destroyDeclaration'])->name('assemblies.declarations.destroy');
            Route::put('assemblies/{assembly}/attendance', [AssemblyMeetingController::class, 'attendance'])->name('assemblies.attendance');
            Route::put('assemblies/{assembly}/online-participants', [AssemblyMeetingController::class, 'onlineParticipants'])->name('assemblies.online-participants');
            Route::put('assemblies/{assembly}/items/{item}/votes', [AssemblyMeetingController::class, 'votes'])->name('assemblies.votes');
            Route::get('assemblies/{assembly}/documents/{kind}', [AssemblyDocumentController::class, 'show'])->name('assemblies.documents');
        });

        Route::post('signals/{signal}/status', [SignalController::class, 'status'])->name('signals.status');
        Route::post('signals/{signal}/assign', [SignalController::class, 'assign'])->name('signals.assign');
        Route::post('signals/{signal}/comments', [SignalController::class, 'comment'])->name('signals.comment');
        Route::resource('signals', SignalController::class);

        Route::post('announcements/{announcement}/send', [AnnouncementController::class, 'send'])->name('announcements.send');
        Route::get('announcements/{announcement}/notice', [AnnouncementController::class, 'notice'])->name('announcements.notice');
        Route::resource('announcements', AnnouncementController::class);
        Route::post('surveys/{survey}/publish', [SurveyController::class, 'publish'])->name('surveys.publish');
        Route::post('surveys/{survey}/close', [SurveyController::class, 'close'])->name('surveys.close');
        Route::post('surveys/{survey}/remind', [SurveyController::class, 'remind'])->name('surveys.remind');
        Route::resource('surveys', SurveyController::class);

        Route::get('documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
        Route::resource('documents', DocumentController::class)->except('show');

        Route::get('audit-log', AuditLogController::class)->middleware(['all-buildings', 'feature:feature.audit_log'])->name('audit.index');

        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/{type}', [ReportController::class, 'show'])->name('reports.show');

        Route::get('epay', [EpayController::class, 'index'])->name('epay.index');
        Route::put('epay', [EpayController::class, 'update'])->name('epay.update');
        Route::post('epay/self-test', [EpayController::class, 'selfTest'])->name('epay.self_test');
        Route::post('epay/notifications/{epayNotification}/assign', [EpayController::class, 'assign'])->name('epay.assign');
        Route::post('epay/settlements', [EpayController::class, 'settle'])->name('epay.settle');
        Route::post('epay/settlements/{epaySettlement}/undo', [EpayController::class, 'undo'])->name('epay.undo');

        Route::get('bank/import', [BankImportController::class, 'create'])->name('bank.import');
        Route::get('bank/import/template', [BankImportController::class, 'template'])->name('bank.import.template');
        Route::post('bank/import', [BankImportController::class, 'store'])->name('bank.import.store');
        Route::resource('bank-accounts', BankAccountController::class)->except('show')->parameters(['bank-accounts' => 'bankAccount']);
        Route::get('bank-accounts/{bankAccount}/transactions', [BankTransactionController::class, 'index'])->name('bank-transactions.index');
        Route::post('bank-transactions/{bankTransaction}/match', [BankTransactionController::class, 'match'])->name('bank-transactions.match');
        Route::post('bank-transactions/{bankTransaction}/link-expense', [BankTransactionController::class, 'linkExpense'])->name('bank-transactions.link-expense');
        Route::post('bank-transactions/{bankTransaction}/create-expense', [BankTransactionController::class, 'createExpense'])->name('bank-transactions.create-expense');
        Route::post('bank-transactions/{bankTransaction}/ignore', [BankTransactionController::class, 'ignore'])->name('bank-transactions.ignore');
        Route::post('bank-transactions/{bankTransaction}/restore', [BankTransactionController::class, 'restore'])->name('bank-transactions.restore');

        // Organization-wide: not for members limited to some buildings.
        Route::middleware('all-buildings')->group(function () {
            Route::get('settings', [OrganizationSettingsController::class, 'edit'])->name('settings.edit');
            Route::put('settings', [OrganizationSettingsController::class, 'update'])->name('settings.update');

            Route::get('members', [MemberController::class, 'index'])->name('members.index');
            Route::post('members/invite', [MemberController::class, 'invite'])->name('members.invite');
            Route::put('members/{membership}', [MemberController::class, 'update'])->name('members.update');
            Route::post('members/{membership}/person', [MemberController::class, 'createPerson'])->name('members.person');
            Route::delete('members/{membership}', [MemberController::class, 'destroy'])->name('members.destroy');
            Route::post('invitations/{invitation}/resend', [MemberController::class, 'resend'])->name('invitations.resend');
            Route::delete('invitations/{invitation}', [MemberController::class, 'revoke'])->name('invitations.revoke');

            Route::resource('roles', RoleController::class)->except('show');
        });
    });

require __DIR__.'/auth.php';

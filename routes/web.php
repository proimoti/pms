<?php

use App\Http\Controllers\Charges\ChargeWorksheetController;
use App\Http\Controllers\Charges\CorrectionController;
use App\Http\Controllers\Charges\IssueController;
use App\Http\Controllers\Charges\StatementController;
use App\Http\Controllers\Charges\UpcomingChargeController;
use App\Http\Controllers\Contracts\LeaseContractController;
use App\Http\Controllers\Contracts\OwnerContractController;
use App\Http\Controllers\Registry\BeneficiaryController;
use App\Http\Controllers\Registry\BrokerController;
use App\Http\Controllers\Registry\OwnerController;
use App\Http\Controllers\Registry\PropertyController;
use App\Http\Controllers\Registry\ProviderController;
use App\Http\Controllers\Registry\FundController;
use App\Http\Controllers\Registry\UtilityAccountController;
use App\Http\Controllers\Utilities\UtilityImportController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Utilities\UnallocatedController;
use App\Http\Controllers\Utilities\UtilityDecideController;
use App\Http\Controllers\Utilities\UtilityIssueController;
use App\Http\Controllers\Registry\TenantController;
use App\Http\Middleware\EnsureRegistryAccess;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// Началната страница (05.12.2026): невлязъл → входът, влязъл → „Начало“.
Route::get('/', fn () => redirect(auth()->check() ? '/dashboard' : '/login'));

// Входът, изходът, забравената парола и вторият фактор са от Fortify
// (config/fortify.php, app/Providers/FortifyServiceProvider.php).

// Код по имейл след паролата, при вход в портала от ново устройство (27.11.2026).
Route::middleware('throttle:10,1')->group(function () {
    Route::get('login/code', [\App\Http\Controllers\Portal\LoginCodeController::class, 'show'])->name('login.code');
    Route::post('login/code', [\App\Http\Controllers\Portal\LoginCodeController::class, 'verify'])->name('login.code.verify');
});
Route::post('login/code/resend', [\App\Http\Controllers\Portal\LoginCodeController::class, 'resend'])->middleware('throttle:3,1')->name('login.code.resend');

// Порталът (27.11.2026): само за профилите с роля „клиент“.
Route::middleware(['auth', \App\Http\Middleware\EnsurePortalClient::class])->group(function () {
    Route::get('portal', [\App\Http\Controllers\Portal\PortalController::class, 'home'])->name('portal');
    Route::get('portal/logo', [\App\Http\Controllers\Portal\PortalController::class, 'logo'])->name('portal.logo');
    Route::get('portal/tenants/{tenant}', [\App\Http\Controllers\Portal\TenantPortalController::class, 'show'])->whereNumber('tenant')->name('portal.tenant');
    Route::get('portal/owners/{owner}', [\App\Http\Controllers\Portal\OwnerPortalController::class, 'show'])->whereNumber('owner')->name('portal.owner');
    Route::get('portal/statements/{statement}/pdf', [\App\Http\Controllers\Portal\TenantPortalController::class, 'pdf'])->whereNumber('statement')->name('portal.statement.pdf');
});

// „Задай парола“ по покана (27.11.2026): без вход, с ограничение на опитите.
Route::middleware('throttle:10,1')->group(function () {
    Route::get('invitation/{token}', [\App\Http\Controllers\Auth\InvitationController::class, 'show'])->name('invitation.show');
    Route::post('invitation/{token}', [\App\Http\Controllers\Auth\InvitationController::class, 'accept'])->name('invitation.accept');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', \App\Http\Controllers\HomeController::class)->name('dashboard');

    Route::get('/two-factor/setup', fn () => view('auth.two-factor-setup'))->name('two-factor.setup');

    // Регистър (PROJECT.md, т. 2): само за служители; промени само с „четене и запис“.
    // Изтриване няма, само архивиране.
    Route::middleware(EnsureRegistryAccess::class)->group(function () {
        // „Фирма“ (24.11.2026): само администраторът на фирмата (проверката е в контролера и в моделите).
        Route::get('company', [\App\Http\Controllers\CompanyController::class, 'show'])->name('company.show');
        Route::get('company/edit', [\App\Http\Controllers\CompanyController::class, 'edit'])->name('company.edit');
        Route::get('company/export', [\App\Http\Controllers\CompanyController::class, 'exportSettings'])->name('company.export');
        Route::put('company/export', [\App\Http\Controllers\CompanyController::class, 'updateExportSettings'])->name('company.export.update');
        Route::get('company/opening', [\App\Http\Controllers\CompanyOpeningController::class, 'show'])->name('company.opening');
        Route::post('company/opening/preview', [\App\Http\Controllers\CompanyOpeningController::class, 'preview'])->name('company.opening.preview');
        Route::post('company/opening/confirm', [\App\Http\Controllers\CompanyOpeningController::class, 'confirm'])->name('company.opening.confirm');
        Route::post('company/opening/reverse', [\App\Http\Controllers\CompanyOpeningController::class, 'reverse'])->name('company.opening.reverse');
        // Внос от Access (28–29.11.2026): администратор на фирмата с право „ЕГН и IBAN“ (проверката е в контролера).
        Route::get('company/access', [\App\Http\Controllers\CompanyAccessImportController::class, 'show'])->name('company.access');
        Route::post('company/access/preview', [\App\Http\Controllers\CompanyAccessImportController::class, 'preview'])->name('company.access.preview');
        Route::post('company/access/confirm', [\App\Http\Controllers\CompanyAccessImportController::class, 'confirm'])->name('company.access.confirm');
        Route::post('company/access/delete', [\App\Http\Controllers\CompanyAccessImportController::class, 'delete'])->name('company.access.delete');
        Route::get('company/logo',[\App\Http\Controllers\CompanyController::class, 'logo'])->name('company.logo');
        Route::post('company/logo', [\App\Http\Controllers\CompanyController::class, 'uploadLogo'])->name('company.logo.upload');
        Route::post('company/logo/remove', [\App\Http\Controllers\CompanyController::class, 'removeLogo'])->name('company.logo.remove');
        Route::put('company', [\App\Http\Controllers\CompanyController::class, 'update'])->name('company.update');

        // Служители (27.11.2026): само за администратора на фирмата (проверката е в контролера).
        Route::get('staff', [\App\Http\Controllers\StaffController::class, 'index'])->name('staff.index');
        Route::get('staff/create', [\App\Http\Controllers\StaffController::class, 'create'])->name('staff.create');
        Route::post('staff', [\App\Http\Controllers\StaffController::class, 'store'])->name('staff.store');
        Route::get('staff/{staff}', [\App\Http\Controllers\StaffController::class, 'show'])->whereNumber('staff')->name('staff.show');
        Route::put('staff/{staff}', [\App\Http\Controllers\StaffController::class, 'update'])->whereNumber('staff')->name('staff.update');
        Route::put('staff/{staff}/properties', [\App\Http\Controllers\StaffController::class, 'properties'])->whereNumber('staff')->name('staff.properties');
        Route::post('staff/{staff}/stop', [\App\Http\Controllers\StaffController::class, 'stop'])->whereNumber('staff')->name('staff.stop');
        Route::post('staff/{staff}/restore', [\App\Http\Controllers\StaffController::class, 'restore'])->whereNumber('staff')->name('staff.restore');
        Route::post('staff/{staff}/invite', [\App\Http\Controllers\StaffController::class, 'invite'])->whereNumber('staff')->name('staff.invite');
        Route::post('staff/{staff}/reset-two-factor', [\App\Http\Controllers\StaffController::class, 'resetTwoFactor'])->whereNumber('staff')->name('staff.reset-two-factor');
        Route::get('company/bank-accounts/create', [\App\Http\Controllers\CompanyController::class, 'createAccount'])->name('company.accounts.create');
        Route::post('company/bank-accounts', [\App\Http\Controllers\CompanyController::class, 'storeAccount'])->name('company.accounts.store');
        Route::get('company/bank-accounts/{account}/edit', [\App\Http\Controllers\CompanyController::class, 'editAccount'])->name('company.accounts.edit');
        Route::put('company/bank-accounts/{account}', [\App\Http\Controllers\CompanyController::class, 'updateAccount'])->name('company.accounts.update');
        Route::post('company/bank-accounts/{account}/for-statements', [\App\Http\Controllers\CompanyController::class, 'forStatements'])->name('company.accounts.for-statements');
        Route::post('company/bank-accounts/{account}/archive', [\App\Http\Controllers\CompanyController::class, 'archiveAccount'])->name('company.accounts.archive');
        Route::post('company/bank-accounts/{account}/restore', [\App\Http\Controllers\CompanyController::class, 'restoreAccount'])->name('company.accounts.restore');

        $sections = [
            'properties' => PropertyController::class,
            'owners' => OwnerController::class,
            'beneficiaries' => BeneficiaryController::class,
            'tenants' => TenantController::class,
            'brokers' => BrokerController::class,
            'providers' => ProviderController::class,
        ];

        foreach ($sections as $section => $controller) {
            $parameter = Str::singular($section);
            $write = EnsureRegistryAccess::class.':write';

            Route::get($section, [$controller, 'index'])->name("{$section}.index");
            Route::get("{$section}/create", [$controller, 'create'])->middleware($write)->name("{$section}.create");
            Route::post($section, [$controller, 'store'])->middleware($write)->name("{$section}.store");
            Route::get("{$section}/{{$parameter}}", [$controller, 'show'])->name("{$section}.show");
            Route::get("{$section}/{{$parameter}}/edit", [$controller, 'edit'])->middleware($write)->name("{$section}.edit");
            Route::put("{$section}/{{$parameter}}", [$controller, 'update'])->middleware($write)->name("{$section}.update");
            Route::post("{$section}/{{$parameter}}/archive", [$controller, 'archive'])->middleware($write)->name("{$section}.archive");
            Route::post("{$section}/{{$parameter}}/restore", [$controller, 'restore'])->middleware($write)->name("{$section}.restore");
        }

        // Портал от картата на наемателя и собственика (27.11.2026): само с „четене и запис“.
        $write = EnsureRegistryAccess::class.':write';
        Route::post('tenants/{tenant}/portal/{action}', [\App\Http\Controllers\Portal\PortalCardController::class, 'tenant'])
            ->whereIn('action', ['invite', 'stop', 'restore'])->middleware($write)->name('tenants.portal');
        Route::post('owners/{owner}/portal/{action}', [\App\Http\Controllers\Portal\PortalCardController::class, 'owner'])
            ->whereIn('action', ['invite', 'stop', 'restore'])->middleware($write)->name('owners.portal');

        // Абонати на битовите услуги (PROJECT.md, т. 3.4, 21.11.2026).
        Route::get('utility-accounts', [UtilityAccountController::class, 'index'])->name('utility-accounts.index');
        Route::get('utility-accounts/create', [UtilityAccountController::class, 'create'])->middleware($write)->name('utility-accounts.create');
        Route::post('utility-accounts', [UtilityAccountController::class, 'store'])->middleware($write)->name('utility-accounts.store');
        Route::get('utility-accounts/{account}', [UtilityAccountController::class, 'show'])->name('utility-accounts.show');
        Route::get('utility-accounts/{account}/movements', [UtilityAccountController::class, 'movements'])->name('utility-accounts.movements');
        Route::get('utility-accounts/{account}/edit', [UtilityAccountController::class, 'edit'])->middleware($write)->name('utility-accounts.edit');
        Route::put('utility-accounts/{account}', [UtilityAccountController::class, 'update'])->middleware($write)->name('utility-accounts.update');
        Route::post('utility-accounts/{account}/archive', [UtilityAccountController::class, 'archive'])->middleware($write)->name('utility-accounts.archive');
        Route::post('utility-accounts/{account}/restore', [UtilityAccountController::class, 'restore'])->middleware($write)->name('utility-accounts.restore');

        // Общи фондове (PROJECT.md, „Общ фонд“, 22–23.11.2026).
        Route::get('funds', [FundController::class, 'index'])->name('funds.index');
        Route::get('funds/create', [FundController::class, 'create'])->middleware($write)->name('funds.create');
        Route::post('funds', [FundController::class, 'store'])->middleware($write)->name('funds.store');
        Route::get('funds/{fund}', [FundController::class, 'show'])->name('funds.show');
        Route::get('funds/{fund}/edit', [FundController::class, 'edit'])->middleware($write)->name('funds.edit');
        Route::put('funds/{fund}', [FundController::class, 'update'])->middleware($write)->name('funds.update');
        Route::post('funds/{fund}/archive', [FundController::class, 'archive'])->middleware($write)->name('funds.archive');
        Route::post('funds/{fund}/restore', [FundController::class, 'restore'])->middleware($write)->name('funds.restore');

        // Договори за управление (PROJECT.md, т. 2 „Договори“, „Поправки“).
        Route::get('owner-contracts', [OwnerContractController::class, 'index'])->name('owner-contracts.index');
        Route::get('owner-contracts/create', [OwnerContractController::class, 'create'])->middleware($write)->name('owner-contracts.create');
        Route::post('owner-contracts', [OwnerContractController::class, 'store'])->middleware($write)->name('owner-contracts.store');
        Route::get('owner-contracts/{contract}', [OwnerContractController::class, 'show'])->name('owner-contracts.show');
        Route::get('owner-contracts/{contract}/edit', [OwnerContractController::class, 'edit'])->middleware($write)->name('owner-contracts.edit');
        Route::put('owner-contracts/{contract}', [OwnerContractController::class, 'update'])->middleware($write)->name('owner-contracts.update');
        Route::post('owner-contracts/{contract}/archive', [OwnerContractController::class, 'archive'])->middleware($write)->name('owner-contracts.archive');
        Route::post('owner-contracts/{contract}/restore', [OwnerContractController::class, 'restore'])->middleware($write)->name('owner-contracts.restore');
        Route::get('owner-contracts/{contract}/annexes/create', [OwnerContractController::class, 'createAnnex'])->middleware($write)->name('owner-contracts.annexes.create');
        Route::post('owner-contracts/{contract}/annexes', [OwnerContractController::class, 'storeAnnex'])->middleware($write)->name('owner-contracts.annexes.store');
        Route::get('owner-contracts/{contract}/correct', [OwnerContractController::class, 'editCorrection'])->middleware($write)->name('owner-contracts.correct');
        Route::put('owner-contracts/{contract}/correct', [OwnerContractController::class, 'updateCorrection'])->middleware($write)->name('owner-contracts.correct.update');

        // Договори за наем (PROJECT.md, т. 2 „Договори“, „Договор за наем“, „Поправки“).
        Route::get('lease-contracts', [LeaseContractController::class, 'index'])->name('lease-contracts.index');
        Route::get('lease-contracts/create', [LeaseContractController::class, 'create'])->middleware($write)->name('lease-contracts.create');
        Route::post('lease-contracts', [LeaseContractController::class, 'store'])->middleware($write)->name('lease-contracts.store');
        Route::get('lease-contracts/{contract}', [LeaseContractController::class, 'show'])->name('lease-contracts.show');
        Route::get('lease-contracts/{contract}/edit', [LeaseContractController::class, 'edit'])->middleware($write)->name('lease-contracts.edit');
        Route::put('lease-contracts/{contract}', [LeaseContractController::class, 'update'])->middleware($write)->name('lease-contracts.update');
        Route::post('lease-contracts/{contract}/archive', [LeaseContractController::class, 'archive'])->middleware($write)->name('lease-contracts.archive');
        Route::post('lease-contracts/{contract}/restore', [LeaseContractController::class, 'restore'])->middleware($write)->name('lease-contracts.restore');
        Route::get('lease-contracts/{contract}/annexes/create', [LeaseContractController::class, 'createAnnex'])->middleware($write)->name('lease-contracts.annexes.create');
        Route::post('lease-contracts/{contract}/annexes', [LeaseContractController::class, 'storeAnnex'])->middleware($write)->name('lease-contracts.annexes.store');
        Route::get('lease-contracts/{contract}/correct', [LeaseContractController::class, 'editCorrection'])->middleware($write)->name('lease-contracts.correct');
        Route::put('lease-contracts/{contract}/correct', [LeaseContractController::class, 'updateCorrection'])->middleware($write)->name('lease-contracts.correct.update');

        // Начисления: работната таблица на месеца и предстоящите (PROJECT.md, „Работна таблица на месеца“).
        // Генериране и промени: „четене и запис“ и „всички имоти“.
        $manage = EnsureRegistryAccess::class.':manage';
        Route::get('charges', [ChargeWorksheetController::class, 'index'])->name('charges.index');
        Route::post('charges/generate', [ChargeWorksheetController::class, 'generate'])->middleware($manage)->name('charges.generate');
        // Издаване и корекции (PROJECT.md, „Издаване и заключване“).
        Route::get('charges/issue', [IssueController::class, 'preview'])->middleware($manage)->name('charges.issue.preview');
        Route::post('charges/issue', [IssueController::class, 'issue'])->middleware($manage)->name('charges.issue');
        Route::get('lease-contracts/{contract}/issue', [IssueController::class, 'previewNow'])->middleware($manage)->name('lease-contracts.issue.preview');
        Route::post('lease-contracts/{contract}/issue', [IssueController::class, 'issueNow'])->middleware($manage)->name('lease-contracts.issue');
        Route::post('charges/corrections', [CorrectionController::class, 'correct'])->middleware($manage)->name('charges.corrections.correct');
        Route::get('charges/corrections/create', [CorrectionController::class, 'create'])->middleware($manage)->name('charges.corrections.create');
        Route::post('charges/corrections/manual', [CorrectionController::class, 'store'])->middleware($manage)->name('charges.corrections.store');
        Route::get('statements', [StatementController::class, 'index'])->name('statements.index');
        Route::get('statements/{statement}', [StatementController::class, 'show'])->name('statements.show');
        Route::get('statements/{statement}/pdf', [StatementController::class, 'pdf'])->name('statements.pdf');
        // Плащания от наематели (26.11.2026): само управляващият начисленията.
        Route::get('lease-contracts/{contract}/payments/create', [\App\Http\Controllers\Payments\PaymentController::class, 'create'])->middleware($manage)->name('payments.create');
        Route::post('lease-contracts/{contract}/payments', [\App\Http\Controllers\Payments\PaymentController::class, 'store'])->middleware($manage)->name('payments.store');
        Route::get('payments', [\App\Http\Controllers\Payments\PaymentController::class, 'index'])->name('payments.index');
        // Изплащания към собственици (26.11.2026): само управляващият начисленията.
        Route::get('owner-contracts/{contract}/payouts/create', [\App\Http\Controllers\Payments\PayoutController::class, 'create'])->middleware($manage)->name('payouts.create');
        Route::post('owner-contracts/{contract}/payouts', [\App\Http\Controllers\Payments\PayoutController::class, 'store'])->middleware($manage)->name('payouts.store');
        Route::post('payouts/{payout}/reverse', [\App\Http\Controllers\Payments\PayoutController::class, 'reverse'])->middleware($manage)->name('payouts.reverse');
        Route::get('payments/batch', [\App\Http\Controllers\Payments\PaymentController::class, 'batchForm'])->middleware($manage)->name('payments.batch');
        Route::post('payments/batch', [\App\Http\Controllers\Payments\PaymentController::class, 'batchStore'])->middleware($manage)->name('payments.batch.store');
        Route::post('payments/{payment}/reverse', [\App\Http\Controllers\Payments\PaymentController::class, 'reverse'])->middleware($manage)->name('payments.reverse');
        // Приключване на депозит (26.11.2026).
        Route::get('lease-contracts/{contract}/deposit-closings/create', [\App\Http\Controllers\Payments\DepositClosingController::class, 'create'])->middleware($manage)->name('deposits.create');
        Route::post('lease-contracts/{contract}/deposit-closings', [\App\Http\Controllers\Payments\DepositClosingController::class, 'store'])->middleware($manage)->name('deposits.store');
        Route::post('deposit-closings/{closing}/reverse', [\App\Http\Controllers\Payments\DepositClosingController::class, 'reverse'])->middleware($manage)->name('deposits.reverse');
        // Ръчна операция (05.12.2026): само администраторът на фирмата (проверка в контролера).
        Route::get('manual-operations', [\App\Http\Controllers\Payments\ManualOperationController::class, 'index'])->name('manual.index');
        Route::get('manual-operations/create', [\App\Http\Controllers\Payments\ManualOperationController::class, 'create'])->name('manual.create');
        Route::post('manual-operations', [\App\Http\Controllers\Payments\ManualOperationController::class, 'store'])->name('manual.store');
        Route::get('manual-operations/{operation}', [\App\Http\Controllers\Payments\ManualOperationController::class, 'show'])->name('manual.show');
        Route::post('manual-operations/{operation}/reverse', [\App\Http\Controllers\Payments\ManualOperationController::class, 'reverse'])->name('manual.reverse');
        // Експорт към Микроинвест (26.11.2026): само управляващият начисленията.
        Route::get('export', [\App\Http\Controllers\Charges\ExportController::class, 'index'])->middleware($manage)->name('export.index');
        Route::post('export/batches', [\App\Http\Controllers\Charges\ExportController::class, 'store'])->middleware($manage)->name('export.store');
        Route::get('export/batches/{batch}', [\App\Http\Controllers\Charges\ExportController::class, 'show'])->middleware($manage)->name('export.show');
        Route::get('export/batches/{batch}/download', [\App\Http\Controllers\Charges\ExportController::class, 'download'])->middleware($manage)->name('export.download');
        // Сравняване с файла от Access (29.11.2026): само показва, нищо не записва.
        Route::get('export/compare', [\App\Http\Controllers\Charges\ExportController::class, 'compareForm'])->middleware($manage)->name('export.compare');
        Route::post('export/compare', [\App\Http\Controllers\Charges\ExportController::class, 'compare'])->middleware($manage)->name('export.compare.run');
        // Изпращане (24.11.2026): само управляващият начисленията.
        Route::post('statements/send-month', [StatementController::class, 'sendMonth'])->middleware($manage)->name('statements.send-month');
        Route::post('statements/{statement}/send', [StatementController::class, 'send'])->middleware($manage)->name('statements.send');

        Route::get('charges/create', [ChargeWorksheetController::class, 'create'])->middleware($manage)->name('charges.create');
        Route::post('charges', [ChargeWorksheetController::class, 'store'])->middleware($manage)->name('charges.store');
        Route::get('charges/{charge}/edit', [ChargeWorksheetController::class, 'edit'])->middleware($manage)->name('charges.edit');
        Route::put('charges/{charge}', [ChargeWorksheetController::class, 'update'])->middleware($manage)->name('charges.update');
        Route::post('charges/{charge}/remove', [ChargeWorksheetController::class, 'remove'])->middleware($manage)->name('charges.remove');
        Route::post('charges/{charge}/restore', [ChargeWorksheetController::class, 'restore'])->middleware($manage)->name('charges.restore');

        // Внос на платените битови сметки (PROJECT.md, т. 5.3): само „четене и запис“ и „всички имоти“.
        Route::middleware($manage)->group(function () {
            Route::get('utility-imports', [UtilityImportController::class, 'index'])->name('utility-imports.index');
            Route::post('utility-imports/preview', [UtilityImportController::class, 'preview'])->name('utility-imports.preview');
            Route::post('utility-imports', [UtilityImportController::class, 'store'])->name('utility-imports.store');
            Route::post('utility-imports/cancel', [UtilityImportController::class, 'cancel'])->name('utility-imports.cancel');
            Route::get('utility-imports/{batch}', [UtilityImportController::class, 'show'])->name('utility-imports.show');
            Route::post('utility-issues/retry', [UtilityIssueController::class, 'retry'])->name('utility-issues.retry');
            Route::post('utility-issues/{issue}/ignore', [UtilityIssueController::class, 'ignore'])->name('utility-issues.ignore');
            Route::post('utility-issues/{issue}/unignore', [UtilityIssueController::class, 'unignore'])->name('utility-issues.unignore');
            Route::post('utility-issues/{issue}/provider', [UtilityIssueController::class, 'linkProvider'])->name('utility-issues.provider');
        });

        // Справки (PROJECT.md, „Досиета и първи справки“, 23.11.2026): всеки служител, със своите имоти.
        Route::get('reports/expiring', [ReportController::class, 'expiring'])->name('reports.expiring');
        Route::get('reports/vacant', [ReportController::class, 'vacant'])->name('reports.vacant');
        Route::get('reports/expired', [ReportController::class, 'expired'])->name('reports.expired');
        Route::get('reports/payouts', [ReportController::class, 'payouts'])->name('reports.payouts');
        Route::get('reports/settlements', [ReportController::class, 'settlements'])->name('reports.settlements');

        // Неразпределени битови сметки (PROJECT.md, част 5, 23.11.2026): вижда всеки служител, решава „управлява начисленията“.
        // „За решение“ (11.12.2026): вносът, „Чакат разбивка“, „Искат решение“ и „Чакат месеца“ на една страница с табове.
        // Табът „Внос“ е само за „четене и запис“ + „всички имоти“; старите адреси водят към таба.
        Route::get('utility-decide', [UtilityDecideController::class, 'index'])->name('utility-decide.index');
        Route::get('utility-issues', [UtilityDecideController::class, 'oldIssues'])->name('utility-issues.index');
        Route::get('utility-unallocated', [UtilityDecideController::class, 'oldUnallocated'])->name('utility-unallocated.index');
        Route::post('utility-bills/{bill}/resplit', [UtilityAccountController::class, 'resplit'])->middleware($manage)->name('utility-bills.resplit');
        Route::get('utility-bills/{bill}/split', [\App\Http\Controllers\Utilities\AmountSplitController::class, 'show'])->middleware($manage)->name('utility-bills.split');
        Route::post('utility-bills/{bill}/split', [\App\Http\Controllers\Utilities\AmountSplitController::class, 'store'])->middleware($manage)->name('utility-bills.split.store');
        Route::post('utility-bills/{bill}/split/excel', [\App\Http\Controllers\Utilities\AmountSplitController::class, 'excel'])->middleware($manage)->name('utility-bills.split.excel');
        Route::get('utility-bills/{bill}/cancel', [\App\Http\Controllers\Utilities\PaidBillCancellationController::class, 'show'])->name('utility-bills.cancel');
        Route::post('utility-bills/{bill}/cancel', [\App\Http\Controllers\Utilities\PaidBillCancellationController::class, 'store'])->name('utility-bills.cancel.store');
        Route::post('utility-bills/{bill}/cancel-split', [\App\Http\Controllers\Utilities\AmountSplitController::class, 'cancel'])->middleware($manage)->name('utility-bills.cancel-split');
        Route::post('utility-unallocated/manager',[UnallocatedController::class, 'toManager'])->middleware($manage)->name('utility-unallocated.manager');
        Route::post('utility-unallocated/next-tenant', [UnallocatedController::class, 'toNextTenant'])->middleware($manage)->name('utility-unallocated.next-tenant');
        Route::post('utility-decisions/{decision}/cancel', [UnallocatedController::class, 'cancel'])->middleware($manage)->name('utility-decisions.cancel');

        Route::get('upcoming-charges', [UpcomingChargeController::class, 'index'])->name('upcoming-charges.index');
        Route::get('upcoming-charges/create', [UpcomingChargeController::class, 'create'])->middleware($manage)->name('upcoming-charges.create');
        Route::post('upcoming-charges', [UpcomingChargeController::class, 'store'])->middleware($manage)->name('upcoming-charges.store');
        Route::get('upcoming-charges/{upcoming}/edit', [UpcomingChargeController::class, 'edit'])->middleware($manage)->name('upcoming-charges.edit');
        Route::put('upcoming-charges/{upcoming}', [UpcomingChargeController::class, 'update'])->middleware($manage)->name('upcoming-charges.update');
        Route::post('upcoming-charges/{upcoming}/cancel', [UpcomingChargeController::class, 'cancel'])->middleware($manage)->name('upcoming-charges.cancel');
    });
});

<?php

use App\Http\Controllers\Api\{
    AccountingExecutiveController,
    ActivityLogController,
    AuthController,
    BankReconciliationController,
    ChartOfAccountsController,
    CompanyAdministrationController,
    CompanySettingsController,
    ExpenseController,
    FinancialYearController,
    FixedAssetController,
    FiscalPeriodController,
    GeneralLedgerController,
    HrAttendanceController,
    HrDisciplineController,
    HrEmployeeController,
    HrFinalSettlementController,
    HrFuelController,
    HrLeaveController,
    HrRecruitmentController,
    HrReportController,
    HrRosterController,
    HrSettingsController,
    OperationsController,
    PartyController,
    PayrollController,
    PayrollSalaryController,
    PayrollSessionController,
    PdfController,
    ProcurementController,
    ProcurementReportController,
    ProcurementStoreController,
    ProcurementWorkflowController,
    ProductCategoryController,
    ProductController,
    ProjectController,
    SalesReportController,
    SalesWorkflowController,
    TransactionController,
    UnitOfMeasurementController,
    UserAdministrationController
};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('company-profile', [CompanySettingsController::class, 'publicProfile']);

// Signed private HR document & leave attachment downloads (no public disk exposure)
Route::get('hr/documents/{documentId}/file', [HrEmployeeController::class, 'downloadDocument'])->name('hr.documents.download');
Route::get('hr/leaves/{leaveRequestId}/attachment', [HrLeaveController::class, 'downloadAttachment'])->name('hr.leaves.attachment');

Route::middleware(['auth:sanctum','company','financial-year'])->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('user', function (Request $request) {
        $user = $request->user()->load('roles:id,name');
        $companies=$user->companies()->where('companies.is_active',true)->orderBy('companies.name')->get(['companies.id','companies.name','companies.code']);
        $permissions=$user->getAllPermissions()->pluck('name')->when(!$user->is_group_admin,fn($items)=>$items->reject(fn($name)=>in_array($name,['companies.manage','reports.consolidated'])))->values();
        return response()->json([
            'success' => true,
            'message' => 'User retrieved.',
            'data' => ['user' => $user, 'permissions' => $permissions,'companies'=>$companies,'current_company'=>$request->attributes->get('company'),'current_financial_year'=>$request->attributes->get('financial_year'),'company_profile'=>\App\Models\Setting::company()],
        ]);
    });

    Route::get('companies', [CompanyAdministrationController::class, 'index']);
    Route::post('companies', [CompanyAdministrationController::class, 'store'])->middleware('permission:companies.manage');
    Route::put('companies/{company}', [CompanyAdministrationController::class, 'update'])->middleware('permission:companies.manage');

    Route::get('financial-years', [FinancialYearController::class, 'index']);
    Route::get('financial-years/{financialYear}/preview', [FinancialYearController::class, 'preview'])->middleware('permission:financial_years.manage');
    Route::put('financial-years/{financialYear}/openings', [FinancialYearController::class, 'updateOpenings'])->middleware('permission:financial_years.manage');
    Route::post('financial-years/{financialYear}/close', [FinancialYearController::class, 'close'])->middleware('permission:financial_years.manage');

    Route::get('dashboard', [OperationsController::class, 'dashboard'])->middleware('permission:dashboard.view');

    Route::middleware('permission:products.view')->group(function () {
        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/{product}', [ProductController::class, 'show']);
        Route::get('products/{product}/stock-movements', [ProductController::class, 'movements']);
    });
    Route::middleware('permission:products.manage')->group(function () {
        Route::post('products', [ProductController::class, 'store']);
        Route::match(['put', 'patch'], 'products/{product}', [ProductController::class, 'update']);
        Route::delete('products/{product}', [ProductController::class, 'destroy']);
    });

    Route::middleware('permission:suppliers.view')->group(function () {
        Route::get('suppliers', [PartyController::class, 'suppliers']);
        Route::get('suppliers/{supplier}', [PartyController::class, 'supplier']);
        Route::get('suppliers/{supplier}/ledger', [PartyController::class, 'supplierLedger']);
    });
    Route::middleware('permission:suppliers.manage')->group(function () {
        Route::post('suppliers', [PartyController::class, 'storeSupplier']);
        Route::put('suppliers/{supplier}', [PartyController::class, 'updateSupplier']);
    });

    Route::middleware('permission:customers.view')->group(function () {
        Route::get('customers', [PartyController::class, 'customers']);
        Route::get('customers/{customer}', [PartyController::class, 'customer']);
        Route::get('customers/{customer}/ledger', [PartyController::class, 'customerLedger']);
    });
    Route::middleware('permission:customers.manage')->group(function () {
        Route::post('customers', [PartyController::class, 'storeCustomer']);
        Route::put('customers/{customer}', [PartyController::class, 'updateCustomer']);
    });

    Route::middleware('permission:purchases.view')->group(function () {
        Route::get('purchases', [TransactionController::class, 'purchases']);
        Route::get('purchases/{purchase}', [TransactionController::class, 'purchase']);
        Route::get('purchases/{purchase}/pdf', [PdfController::class, 'purchase']);
    });
    Route::post('purchases', [TransactionController::class, 'createPurchase'])->middleware('permission:purchases.create');
    Route::post('purchases/{purchase}/cancel', [TransactionController::class, 'cancelPurchase'])->middleware('permission:purchases.cancel');

    Route::middleware('permission:sales.view')->group(function () {
        Route::get('sales', [TransactionController::class, 'sales']);
        Route::get('sales/{sale}', [TransactionController::class, 'sale']);
        Route::get('sales/{sale}/pdf', [PdfController::class, 'sale']);

        Route::prefix('sales-workflow')->group(function () {
            Route::get('dashboard', [SalesWorkflowController::class, 'dashboard']);
            Route::get('lookups', [SalesWorkflowController::class, 'lookups']);
            Route::get('quotations', [SalesWorkflowController::class, 'indexQuotations']);
            Route::get('quotations/{salesQuotation}/pdf', [SalesWorkflowController::class, 'quotationPdf']);
            Route::get('orders', [SalesWorkflowController::class, 'indexOrders']);
            Route::get('orders/{salesOrder}/pdf', [SalesWorkflowController::class, 'orderPdf']);
            Route::get('orders/{salesOrder}/delivery-challan/pdf', [SalesWorkflowController::class, 'deliveryChallanPdf']);
            Route::get('returns', [SalesWorkflowController::class, 'indexReturns']);
            Route::get('returns/sources', [SalesWorkflowController::class, 'returnableSales']);
            Route::get('returns/{salesReturn}/pdf', [SalesWorkflowController::class, 'returnPdf']);
            Route::get('reports/meta', [SalesReportController::class, 'meta']);
            Route::get('reports/{reportKey}', [SalesReportController::class, 'show']);
            Route::get('reports/{reportKey}/csv', [SalesReportController::class, 'exportCsv']);
        });
    });
    Route::middleware('permission:sales.create')->prefix('sales-workflow')->group(function () {
        Route::post('quotations', [SalesWorkflowController::class, 'storeQuotation']);
        Route::post('quotations/{salesQuotation}/transition', [SalesWorkflowController::class, 'transitionQuotation']);
        Route::post('quotations/{salesQuotation}/convert-order', [SalesWorkflowController::class, 'convertToOrder']);
        Route::post('quotations/{salesQuotation}/convert-invoice', [SalesWorkflowController::class, 'convertToInvoice']);
        Route::post('orders', [SalesWorkflowController::class, 'storeOrder']);
        Route::post('orders/{salesOrder}/confirm', [SalesWorkflowController::class, 'confirmOrder']);
        Route::post('orders/{salesOrder}/cancel', [SalesWorkflowController::class, 'cancelOrder']);
        Route::post('orders/{salesOrder}/invoice', [SalesWorkflowController::class, 'invoiceOrder']);
        Route::post('returns', [SalesWorkflowController::class, 'storeReturn']);
        Route::post('returns/{salesReturn}/reverse', [SalesWorkflowController::class, 'reverseReturn']);
    });
    Route::post('sales', [TransactionController::class, 'createSale'])->middleware('permission:sales.create');
    Route::post('sales/{sale}/cancel', [TransactionController::class, 'cancelSale'])->middleware('permission:sales.cancel');

    Route::get('stock-movements', [OperationsController::class, 'movements'])->middleware('permission:stock.view');
    Route::post('stock-adjustments', [OperationsController::class, 'adjust'])->middleware('permission:stock.adjust');

    Route::middleware('permission:payments.view')->group(function () {
        Route::get('payment-vouchers', [OperationsController::class, 'paymentVouchers']);
        Route::get('payment-vouchers/{payment}', [OperationsController::class, 'paymentVoucher']);
        Route::get('payment-vouchers/{payment}/pdf', [PdfController::class, 'paymentVoucher']);
        Route::get('receipt-vouchers', [OperationsController::class, 'receiptVouchers']);
        Route::get('receipt-vouchers/{payment}', [OperationsController::class, 'receiptVoucher']);
        Route::get('receipt-vouchers/{payment}/pdf', [PdfController::class, 'receiptVoucher']);
        Route::get('payments', [OperationsController::class, 'payments']);
        Route::get('payments/outstanding', [OperationsController::class, 'outstanding'])->middleware('permission:payments.create');
        Route::get('payments/context', [OperationsController::class, 'paymentContext'])->middleware('permission:payments.create');
        Route::get('payments/{payment}', [OperationsController::class, 'payment']);
        Route::get('payments/{payment}/pdf', [PdfController::class, 'voucher']);
    });
    Route::post('payment-vouchers', [OperationsController::class, 'createPaymentVoucher'])->middleware('permission:payments.create');
    Route::post('receipt-vouchers', [OperationsController::class, 'createReceiptVoucher'])->middleware('permission:payments.create');
    Route::post('payments', [OperationsController::class, 'pay'])->middleware('permission:payments.create');

    Route::middleware('permission:expenses.view')->group(function () {
        Route::get('expenses', [ExpenseController::class, 'index']);
        Route::get('expenses/categories', [ExpenseController::class, 'categories']);
        Route::get('expenses/{expense}', [ExpenseController::class, 'show']);
        Route::get('expenses/{expense}/pdf', [PdfController::class, 'expense']);
    });
    Route::post('expenses', [ExpenseController::class, 'store'])->middleware('permission:expenses.create');
    Route::post('expenses/{expense}/cancel', [ExpenseController::class, 'cancel'])->middleware('permission:expenses.cancel');
    Route::middleware('permission:expenses.manage')->prefix('expense-categories')->group(function () {
        Route::post('/', [ExpenseController::class, 'storeCategory']);
        Route::put('{category}', [ExpenseController::class, 'updateCategory']);
        Route::delete('{category}', [ExpenseController::class, 'destroyCategory']);
    });

    Route::get('reports/{type}', [OperationsController::class, 'report'])
        ->whereIn('type', ['stock', 'stock-ledger', 'low-stock', 'purchases', 'sales', 'expenses', 'profit', 'financial'])
        ->middleware('permission:reports.view');
    Route::get('reports-consolidated/{type}', [OperationsController::class, 'consolidatedReport'])
        ->whereIn('type', ['stock', 'stock-ledger', 'low-stock', 'purchases', 'sales', 'expenses', 'profit', 'financial'])
        ->middleware('permission:reports.consolidated');

    Route::middleware('permission:users.manage')->prefix('users')->group(function () {
        Route::get('/', [UserAdministrationController::class, 'index']);
        Route::get('roles', [UserAdministrationController::class, 'roles']);
        Route::post('/', [UserAdministrationController::class, 'store']);
        Route::put('{user}', [UserAdministrationController::class, 'update']);
    });
    Route::middleware('permission:users.manage')->group(function () {
        Route::get('activity-logs', [ActivityLogController::class, 'index']);
        Route::get('activity-logs/csv', [ActivityLogController::class, 'exportCsv']);
    });

    Route::get('company-settings', [CompanySettingsController::class, 'show'])->middleware('permission:settings.manage');
    Route::put('company-settings', [CompanySettingsController::class, 'update'])->middleware('permission:settings.manage');
    Route::post('company-settings/logo', [CompanySettingsController::class, 'uploadLogo'])->middleware('permission:settings.manage');
    Route::delete('company-settings/logo', [CompanySettingsController::class, 'removeLogo'])->middleware('permission:settings.manage');

    Route::get('product-categories', [ProductCategoryController::class, 'index'])->middleware('permission:settings.manage|products.manage');
    Route::middleware('permission:settings.manage')->prefix('product-categories')->group(function () {
        Route::post('/', [ProductCategoryController::class, 'storeCategory']);
        Route::put('{category}', [ProductCategoryController::class, 'updateCategory']);
        Route::delete('{category}', [ProductCategoryController::class, 'destroyCategory']);
        Route::post('subcategories', [ProductCategoryController::class, 'storeSubcategory']);
        Route::put('subcategories/{subcategory}', [ProductCategoryController::class, 'updateSubcategory']);
        Route::delete('subcategories/{subcategory}', [ProductCategoryController::class, 'destroySubcategory']);
    });
    Route::get('units-of-measurement', [UnitOfMeasurementController::class, 'index'])->middleware('permission:settings.manage|products.manage');
    Route::middleware('permission:settings.manage')->prefix('units-of-measurement')->group(function () {
        Route::post('/', [UnitOfMeasurementController::class, 'store']);
        Route::put('{unit}', [UnitOfMeasurementController::class, 'update']);
        Route::delete('{unit}', [UnitOfMeasurementController::class, 'destroy']);
    });

    // ERP v2.0: Chart of Accounts, Fiscal Periods & General Ledger
    Route::get('chart-of-accounts', [ChartOfAccountsController::class, 'index'])->middleware('permission:gl.view');
    Route::get('posting-rules', [ChartOfAccountsController::class, 'postingRules'])->middleware('permission:gl.view');
    Route::middleware('permission:gl.manage_coa')->group(function () {
        Route::post('chart-of-accounts', [ChartOfAccountsController::class, 'store']);
        Route::put('chart-of-accounts/{account}', [ChartOfAccountsController::class, 'update']);
    });

    Route::get('fiscal-periods', [FiscalPeriodController::class, 'index'])->middleware('permission:gl.view|fiscal_periods.manage');
    Route::middleware('permission:fiscal_periods.manage')->prefix('fiscal-periods')->group(function () {
        Route::post('{period}/soft-close', [FiscalPeriodController::class, 'softClose']);
        Route::post('{period}/reopen', [FiscalPeriodController::class, 'reopen']);
        Route::post('{period}/lock', [FiscalPeriodController::class, 'lock']);
    });

    Route::prefix('gl')->group(function () {
        Route::middleware('permission:gl.view')->group(function () {
            Route::get('transactions', [GeneralLedgerController::class, 'transactions']);
            Route::get('transactions/{transaction}', [GeneralLedgerController::class, 'show']);
            Route::get('transactions/{transaction}/pdf', [AccountingExecutiveController::class, 'journalVoucherPdf']);
            Route::get('dashboard', [AccountingExecutiveController::class, 'dashboard']);
            Route::get('trial-balance', [GeneralLedgerController::class, 'trialBalance']);
            Route::get('account-ledger/{account}', [GeneralLedgerController::class, 'accountLedger']);
            Route::get('income-statement', [GeneralLedgerController::class, 'incomeStatement']);
            Route::get('balance-sheet', [GeneralLedgerController::class, 'balanceSheet']);
            Route::get('cash-flow', [AccountingExecutiveController::class, 'cashFlow']);
            Route::get('statements/{type}/pdf', [AccountingExecutiveController::class, 'statementPdf']);
            Route::get('statements/{type}/csv', [AccountingExecutiveController::class, 'statementCsv']);
            Route::get('subledgers/{controlKey}', [AccountingExecutiveController::class, 'subledgerSummary']);
            Route::get('subledgers/{controlKey}/{partyId}', [AccountingExecutiveController::class, 'subledgerPartyEntries']);
            Route::get('reconciliation', [GeneralLedgerController::class, 'reconciliation']);
            Route::get('bank-reconciliations/accounts', [BankReconciliationController::class, 'accounts']);
            Route::get('bank-reconciliations/workspace', [BankReconciliationController::class, 'workspace']);
            Route::get('bank-reconciliations/{bankReconciliation}/pdf', [BankReconciliationController::class, 'pdf']);
            Route::get('fixed-assets/overview', [FixedAssetController::class, 'overview']);
            Route::get('fixed-assets/register/pdf', [FixedAssetController::class, 'registerPdf']);
            Route::get('fixed-assets/depreciation/preview', [FixedAssetController::class, 'previewDepreciation']);
            Route::get('fixed-assets/{fixedAsset}', [FixedAssetController::class, 'show']);
            Route::get('projects/overview', [ProjectController::class, 'overview']);
            Route::get('projects/{project}/pdf', [ProjectController::class, 'profitabilityPdf']);
        });
        Route::post('fixed-assets', [FixedAssetController::class, 'store'])->middleware('permission:gl.manual_journal');
        Route::post('fixed-assets/depreciation/run', [FixedAssetController::class, 'runDepreciation'])->middleware('permission:gl.manual_journal');
        Route::post('fixed-assets/depreciation/{run}/reverse', [FixedAssetController::class, 'reverseDepreciation'])->middleware('permission:gl.reverse');
        Route::post('fixed-assets/{fixedAsset}/dispose', [FixedAssetController::class, 'dispose'])->middleware('permission:gl.manual_journal');
        Route::post('projects', [ProjectController::class, 'store'])->middleware('permission:gl.manual_journal');
        Route::put('projects/{project}', [ProjectController::class, 'update'])->middleware('permission:gl.manual_journal');
        Route::post('projects/{project}/milestones', [ProjectController::class, 'storeMilestone'])->middleware('permission:gl.manual_journal');
        Route::post('projects/milestones/{milestone}/status', [ProjectController::class, 'updateMilestoneStatus'])->middleware('permission:gl.manual_journal');
        Route::post('projects/milestones/{milestone}/bill', [ProjectController::class, 'billMilestone'])->middleware('permission:gl.manual_journal');
        Route::post('projects/{project}/entries', [ProjectController::class, 'storeEntry'])->middleware('permission:gl.manual_journal');
        Route::post('projects/entries/{entry}/reverse', [ProjectController::class, 'reverseEntry'])->middleware('permission:gl.reverse');
        Route::post('bank-reconciliations/draft', [BankReconciliationController::class, 'saveDraft'])->middleware('permission:gl.manual_journal');
        Route::post('bank-reconciliations/{bankReconciliation}/finalize', [BankReconciliationController::class, 'finalize'])->middleware('permission:gl.manual_journal');
        Route::post('journals', [GeneralLedgerController::class, 'postManualJournal'])->middleware('permission:gl.manual_journal');
        Route::post('transactions/{transaction}/reverse', [GeneralLedgerController::class, 'reverse'])->middleware('permission:gl.reverse');
    });

    // Procurement: Dashboard, Requisitions, Comparative Quotations & 3-Way Match
    Route::middleware('permission:procurement.manage')->group(function () {
        Route::prefix('procurement')->group(function () {
            Route::get('dashboard', [ProcurementWorkflowController::class, 'dashboard']);
            Route::get('lookups', [ProcurementWorkflowController::class, 'lookups']);
            Route::get('requisitions', [ProcurementWorkflowController::class, 'requisitions']);
            Route::post('requisitions', [ProcurementWorkflowController::class, 'storeRequisition']);
            Route::put('requisitions/{requisition}', [ProcurementWorkflowController::class, 'updateRequisition']);
            Route::post('requisitions/{requisition}/transition', [ProcurementWorkflowController::class, 'transitionRequisition']);
            Route::post('requisitions/merge', [ProcurementWorkflowController::class, 'mergeRequisitions']);
            Route::get('requisitions/{requisition}/pdf', [ProcurementWorkflowController::class, 'requisitionPdf']);
            Route::get('requisitions/{requisition}/comparative', [ProcurementWorkflowController::class, 'comparative']);
            Route::get('requisitions/{requisition}/comparative/pdf', [ProcurementWorkflowController::class, 'comparativePdf']);
            Route::get('quotations', [ProcurementWorkflowController::class, 'quotations']);
            Route::post('quotations', [ProcurementWorkflowController::class, 'storeQuotation']);
            Route::post('quotations/{quotation}/award', [ProcurementWorkflowController::class, 'awardQuotation']);

            // Purchase Returns / Vendor Debit Notes
            Route::get('returns', [ProcurementStoreController::class, 'indexReturns']);
            Route::get('returns/sources', [ProcurementStoreController::class, 'returnableSources']);
            Route::post('returns', [ProcurementStoreController::class, 'storeReturn']);
            Route::post('returns/{purchaseReturn}/reverse', [ProcurementStoreController::class, 'reverseReturn']);
            Route::get('returns/{purchaseReturn}/pdf', [ProcurementStoreController::class, 'returnPdf']);

            // Store Material Issuances & Issuance Returns
            Route::get('issuances', [ProcurementStoreController::class, 'indexIssuances']);
            Route::post('issuances', [ProcurementStoreController::class, 'storeIssuance']);
            Route::post('issuances/{materialIssuance}/return', [ProcurementStoreController::class, 'recordIssuanceReturn']);
            Route::post('issuances/{materialIssuance}/reverse', [ProcurementStoreController::class, 'reverseIssuance']);
            Route::get('issuances/{materialIssuance}/pdf', [ProcurementStoreController::class, 'issuancePdf']);
            Route::get('issuance-returns', [ProcurementStoreController::class, 'indexIssuanceReturns']);
            Route::get('issuance-returns/{materialIssuanceReturn}/pdf', [ProcurementStoreController::class, 'issuanceReturnPdf']);

            // Procurement & Inventory Executive Reports Hub
            Route::get('reports/meta', [ProcurementReportController::class, 'meta']);
            Route::get('reports/{reportKey}', [ProcurementReportController::class, 'show']);
            Route::get('reports/{reportKey}/csv', [ProcurementReportController::class, 'exportCsv']);
        });

        Route::get('purchase-orders', [ProcurementController::class, 'purchaseOrders']);
        Route::post('purchase-orders', [ProcurementController::class, 'createPurchaseOrder']);
        Route::post('purchase-orders/{purchaseOrder}/approve', [ProcurementController::class, 'approvePurchaseOrder']);
        Route::get('purchase-orders/{purchaseOrder}/pdf', [ProcurementController::class, 'purchaseOrderPdf']);
        Route::get('receiving-orders', [ProcurementController::class, 'receivingOrders']);
        Route::post('receiving-orders', [ProcurementController::class, 'postReceivingOrder']);
        Route::post('receiving-orders/{receivingOrder}/reverse', [ProcurementController::class, 'reverseReceivingOrder']);
        Route::get('receiving-orders/{receivingOrder}/pdf', [ProcurementController::class, 'receivingOrderPdf']);
        Route::get('vendor-invoices', [ProcurementController::class, 'vendorInvoices']);
        Route::post('vendor-invoices', [ProcurementController::class, 'verifyVendorInvoice']);
        Route::post('vendor-invoices/{vendorInvoice}/pay', [ProcurementController::class, 'payVendorInvoice']);
        Route::post('vendor-invoices/{vendorInvoice}/reverse', [ProcurementController::class, 'reverseVendorInvoice']);
        Route::get('vendor-invoices/{vendorInvoice}/pdf', [ProcurementController::class, 'vendorInvoicePdf']);
    });

    // HR & Employee Lifecycle
    Route::prefix('hr')->group(function () {
        Route::middleware('permission:hr.ess')->group(function () {
            Route::get('me', [HrEmployeeController::class, 'essProfile']);
            Route::get('me/attendance', [HrAttendanceController::class, 'essAttendance']);
            Route::post('me/time-adjustments', [HrAttendanceController::class, 'essStoreTimeAdjustment']);
            Route::get('me/leaves', [HrLeaveController::class, 'essLeaves']);
            Route::post('me/leaves', [HrLeaveController::class, 'essApplyLeave']);
            Route::get('me/discipline', [HrDisciplineController::class, 'essDiscipline']);
            Route::post('me/warnings/{warning}/acknowledge', [HrDisciplineController::class, 'essAcknowledgeWarning']);
            Route::get('me/warnings/{warning}/letter/pdf', [HrDisciplineController::class, 'essWarningPdf']);
            Route::post('me/evaluations/{evaluation}/acknowledge', [HrDisciplineController::class, 'essAcknowledgeEvaluation']);
            Route::get('me/evaluations/{evaluation}/report/pdf', [HrDisciplineController::class, 'essEvaluationPdf']);
            Route::get('me/final-settlements', [HrFinalSettlementController::class, 'essSettlement']);
            Route::get('me/final-settlements/{settlement}/statement/pdf', [HrFinalSettlementController::class, 'essStatementPdf']);
            Route::get('me/final-settlements/{settlement}/experience-letter/pdf', [HrFinalSettlementController::class, 'essExperiencePdf']);
            Route::get('me/fuel', [HrFuelController::class, 'essFuel']);
            Route::post('me/fuel/bills', [HrFuelController::class, 'essStoreBill']);
            Route::get('me/fuel/bills/{bill}/pdf', [HrFuelController::class, 'essBillPdf']);
            Route::get('me/payslips/{item}/pdf', [PayrollController::class, 'essPayslipPdf']);
        });

        Route::get('settings/overview', [HrSettingsController::class, 'overview'])
            ->middleware('permission:hr.view|hr.settings|hr.attendance|hr.leaves|payroll.manage');

        Route::middleware('permission:hr.view')->group(function () {
            Route::get('dashboard', [HrEmployeeController::class, 'dashboard']);
            Route::get('org-chart', [HrEmployeeController::class, 'orgChart']);
            Route::get('employees', [HrEmployeeController::class, 'index']);
            Route::get('employees/{employee}', [HrEmployeeController::class, 'show']);
            Route::get('employees/{employee}/certificate/pdf', [HrEmployeeController::class, 'certificatePdf']);
        });

        Route::middleware('permission:hr.attendance')->group(function () {
            // Rosters & Enrollment
            Route::get('rosters', [HrRosterController::class, 'index']);
            Route::post('rosters', [HrRosterController::class, 'store']);
            Route::put('rosters/{roster}', [HrRosterController::class, 'update']);
            Route::delete('rosters/{roster}', [HrRosterController::class, 'destroy']);
            Route::get('rosters/enrollments', [HrRosterController::class, 'enrollmentWorkspace']);
            Route::post('rosters/enrollments/bulk', [HrRosterController::class, 'bulkEnroll']);
            Route::delete('rosters/enrollments/{enrollment}', [HrRosterController::class, 'unenroll']);

            // Grace Periods
            Route::get('grace-periods', [HrRosterController::class, 'gracePeriods']);
            Route::put('grace-periods/{gracePeriod}', [HrRosterController::class, 'updateGracePeriod']);
            Route::post('grace-periods/bulk', [HrRosterController::class, 'bulkUpdateGracePeriods']);

            // Attendance Register, BioTime Sync & CSV Import
            Route::get('attendance', [HrAttendanceController::class, 'index']);
            Route::post('attendance/mark', [HrAttendanceController::class, 'mark']);
            Route::post('attendance/generate', [HrAttendanceController::class, 'generateSheet']);
            Route::post('attendance/import-csv', [HrAttendanceController::class, 'importCsv']);
            Route::post('attendance/sync-biotime', [HrAttendanceController::class, 'syncBioTime']);

            // Time Adjustments & Overtime
            Route::get('time-adjustments', [HrAttendanceController::class, 'timeAdjustments']);
            Route::post('time-adjustments', [HrAttendanceController::class, 'storeTimeAdjustment']);
            Route::post('time-adjustments/{adjustment}/decide', [HrAttendanceController::class, 'decideTimeAdjustment']);
            Route::get('overtime', [HrAttendanceController::class, 'overtime']);
            Route::post('overtime/{record}/decide', [HrAttendanceController::class, 'decideOvertime']);
        });

        Route::middleware('permission:hr.leaves')->group(function () {
            Route::get('leaves', [HrLeaveController::class, 'index']);
            Route::post('leaves', [HrLeaveController::class, 'store']);
            Route::post('leaves/{leaveRequest}/cancel', [HrLeaveController::class, 'cancel']);
            Route::get('leave-balances', [HrLeaveController::class, 'balances']);
            Route::get('employees/{employee}/leave-balances', [HrLeaveController::class, 'employeeBalances']);
        });
        Route::middleware('permission:hr.leaves.approve')->group(function () {
            Route::post('leaves/{leaveRequest}/decide', [HrLeaveController::class, 'decide']);
            Route::post('leave-balances/allocate', [HrLeaveController::class, 'allocateBalances']);
            Route::post('leave-balances/assign', [HrLeaveController::class, 'assignBalance']);
        });

        // Disciplinary Warnings & Performance Evaluations
        Route::middleware('permission:hr.view|hr.discipline')->group(function () {
            Route::get('warnings', [HrDisciplineController::class, 'warnings']);
            Route::get('warnings/escalation-preview/{employee}', [HrDisciplineController::class, 'escalationPreview']);
            Route::get('warnings/{warning}/letter/pdf', [HrDisciplineController::class, 'warningLetterPdf']);
            Route::get('evaluation-templates', [HrDisciplineController::class, 'templates']);
            Route::get('evaluations', [HrDisciplineController::class, 'evaluations']);
            Route::get('evaluations/{evaluation}/report/pdf', [HrDisciplineController::class, 'evaluationReportPdf']);
        });
        Route::middleware('permission:hr.discipline')->group(function () {
            Route::post('warnings', [HrDisciplineController::class, 'storeWarning']);
            Route::post('warnings/{warning}/acknowledge', [HrDisciplineController::class, 'acknowledgeWarning']);
            Route::post('warnings/{warning}/revoke', [HrDisciplineController::class, 'revokeWarning']);
            Route::post('evaluation-templates', [HrDisciplineController::class, 'storeTemplate']);
            Route::put('evaluation-templates/{template}', [HrDisciplineController::class, 'updateTemplate']);
            Route::delete('evaluation-templates/{template}', [HrDisciplineController::class, 'destroyTemplate']);
            Route::post('evaluations', [HrDisciplineController::class, 'storeEvaluation']);
            Route::put('evaluations/{evaluation}', [HrDisciplineController::class, 'updateEvaluation']);
        });

        // Resignation, Exit Clearance & Final Settlement
        Route::middleware('permission:hr.view|hr.manage|payroll.manage')->group(function () {
            Route::get('final-settlements', [HrFinalSettlementController::class, 'index']);
            Route::post('final-settlements/preview', [HrFinalSettlementController::class, 'preview']);
            Route::get('final-settlements/{settlement}/statement/pdf', [HrFinalSettlementController::class, 'statementPdf']);
            Route::get('final-settlements/{settlement}/experience-letter/pdf', [HrFinalSettlementController::class, 'experienceLetterPdf']);
        });
        Route::middleware('permission:hr.manage|payroll.manage')->group(function () {
            Route::post('final-settlements', [HrFinalSettlementController::class, 'store']);
            Route::put('final-settlements/{settlement}', [HrFinalSettlementController::class, 'update']);
            Route::post('final-settlements/clearances/{clearance}', [HrFinalSettlementController::class, 'updateClearance']);
            Route::post('final-settlements/{settlement}/clear-all', [HrFinalSettlementController::class, 'clearAll']);
            Route::post('final-settlements/{settlement}/cancel', [HrFinalSettlementController::class, 'cancel']);
        });
        Route::middleware('permission:payroll.manage')->group(function () {
            Route::post('final-settlements/{settlement}/approve', [HrFinalSettlementController::class, 'approve']);
            Route::post('final-settlements/{settlement}/disburse', [HrFinalSettlementController::class, 'disburse']);
        });

        // HR & Payroll Executive Reports Hub
        Route::middleware('permission:hr.reports|hr.view|payroll.manage')->prefix('reports')->group(function () {
            Route::get('meta', [HrReportController::class, 'meta']);
            Route::get('{reportKey}/csv', [HrReportController::class, 'exportCsv']);
            Route::get('{reportKey}', [HrReportController::class, 'show']);
        });
        Route::middleware('permission:reports.consolidated')->get('reports-consolidated/workforce-payroll', [HrReportController::class, 'consolidated']);

        // Fuel Management (Rates, Employee Quotas, Fuel Bills & Payroll/GL Settlement)
        Route::middleware('permission:hr.view|hr.manage|payroll.manage')->prefix('fuel')->group(function () {
            Route::get('overview', [HrFuelController::class, 'overview']);
            Route::get('employees/{employee}/quota', [HrFuelController::class, 'employeeQuota']);
            Route::get('bills/{bill}/pdf', [HrFuelController::class, 'billVoucherPdf']);
        });

        // Recruitment & Applicant Tracking System (ATS)
        Route::middleware('permission:hr.view|hr.manage')->prefix('recruitment')->group(function () {
            Route::get('overview', [HrRecruitmentController::class, 'overview']);
            Route::get('candidates/{candidate}/offer/pdf', [HrRecruitmentController::class, 'offerLetterPdf']);
        });
        Route::middleware('permission:hr.manage')->prefix('recruitment')->group(function () {
            Route::post('jobs', [HrRecruitmentController::class, 'storeJob']);
            Route::put('jobs/{job}', [HrRecruitmentController::class, 'updateJob']);
            Route::post('candidates', [HrRecruitmentController::class, 'storeCandidate']);
            Route::post('candidates/{candidate}/stage', [HrRecruitmentController::class, 'updateCandidateStage']);
            Route::post('candidates/{candidate}/interviews', [HrRecruitmentController::class, 'upsertInterview']);
            Route::post('candidates/{candidate}/offer', [HrRecruitmentController::class, 'issueOffer']);
            Route::post('candidates/{candidate}/hire', [HrRecruitmentController::class, 'hireCandidate']);
        });
        Route::middleware('permission:hr.manage|payroll.manage')->prefix('fuel')->group(function () {
            Route::post('rates', [HrFuelController::class, 'updateRates']);
            Route::post('allowances', [HrFuelController::class, 'storeAllowance']);
            Route::post('allowances/{allowance}/status', [HrFuelController::class, 'updateAllowanceStatus']);
            Route::post('bills', [HrFuelController::class, 'storeBill']);
            Route::post('bills/{bill}/approve', [HrFuelController::class, 'approveBill']);
            Route::post('bills/{bill}/reject', [HrFuelController::class, 'rejectBill']);
        });
        Route::middleware('permission:payroll.manage')->prefix('fuel')->group(function () {
            Route::post('sync-payroll', [HrFuelController::class, 'syncPayroll']);
            Route::post('bills/{bill}/settle', [HrFuelController::class, 'settleBill']);
        });

        Route::middleware('permission:hr.manage')->group(function () {
            Route::post('employees', [HrEmployeeController::class, 'store']);
            Route::put('employees/{employee}', [HrEmployeeController::class, 'update']);
            Route::post('employees/{employee}/status', [HrEmployeeController::class, 'changeStatus']);
            Route::post('employees/{employee}/photo', [HrEmployeeController::class, 'uploadPhoto']);
            Route::post('employees/{employee}/qualifications', [HrEmployeeController::class, 'storeQualification']);
            Route::delete('employees/{employee}/qualifications/{qualification}', [HrEmployeeController::class, 'destroyQualification']);
            Route::post('employees/{employee}/experiences', [HrEmployeeController::class, 'storeExperience']);
            Route::delete('employees/{employee}/experiences/{experience}', [HrEmployeeController::class, 'destroyExperience']);
            Route::post('employees/{employee}/documents', [HrEmployeeController::class, 'uploadDocument']);
            Route::delete('employees/{employee}/documents/{document}', [HrEmployeeController::class, 'destroyDocument']);
        });

        Route::middleware('permission:hr.settings')->prefix('settings')->group(function () {
            Route::put('configuration', [HrSettingsController::class, 'updateConfiguration']);

            Route::post('departments', [HrSettingsController::class, 'storeDepartment']);
            Route::put('departments/{department}', [HrSettingsController::class, 'updateDepartment']);
            Route::delete('departments/{department}', [HrSettingsController::class, 'destroyDepartment']);

            Route::post('designations', [HrSettingsController::class, 'storeDesignation']);
            Route::put('designations/{designation}', [HrSettingsController::class, 'updateDesignation']);
            Route::delete('designations/{designation}', [HrSettingsController::class, 'destroyDesignation']);

            Route::post('locations', [HrSettingsController::class, 'storeLocation']);
            Route::put('locations/{location}', [HrSettingsController::class, 'updateLocation']);
            Route::delete('locations/{location}', [HrSettingsController::class, 'destroyLocation']);

            Route::post('shifts', [HrSettingsController::class, 'storeShift']);
            Route::put('shifts/{shift}', [HrSettingsController::class, 'updateShift']);
            Route::delete('shifts/{shift}', [HrSettingsController::class, 'destroyShift']);

            Route::post('holidays', [HrSettingsController::class, 'storeHoliday']);
            Route::delete('holidays/{holiday}', [HrSettingsController::class, 'destroyHoliday']);

            Route::post('leave-types', [HrSettingsController::class, 'storeLeaveType']);
            Route::put('leave-types/{leaveType}', [HrSettingsController::class, 'updateLeaveType']);
            Route::delete('leave-types/{leaveType}', [HrSettingsController::class, 'destroyLeaveType']);

            Route::post('warning-reasons', [HrSettingsController::class, 'storeWarningReason']);
            Route::delete('warning-reasons/{warningReason}', [HrSettingsController::class, 'destroyWarningReason']);

            Route::post('tax-slabs', [HrSettingsController::class, 'storeTaxSlab']);
            Route::delete('tax-slabs/{taxSlab}', [HrSettingsController::class, 'destroyTaxSlab']);

            Route::post('biometric-devices', [HrSettingsController::class, 'storeBiometricDevice']);
            Route::put('biometric-devices/{device}', [HrSettingsController::class, 'updateBiometricDevice']);
            Route::delete('biometric-devices/{device}', [HrSettingsController::class, 'destroyBiometricDevice']);
        });
    });

    // Payroll & Employee Loans
    Route::middleware('permission:payroll.manage')->group(function () {
        // Payroll Processing Sessions
        Route::get('payroll/sessions', [PayrollSessionController::class, 'index']);
        Route::post('payroll/sessions', [PayrollSessionController::class, 'store']);
        Route::post('payroll/sessions/{session}/activate', [PayrollSessionController::class, 'activate']);
        Route::post('payroll/sessions/{session}/lock', [PayrollSessionController::class, 'lock']);
        Route::post('payroll/sessions/{session}/unlock', [PayrollSessionController::class, 'unlock']);
        Route::post('payroll/sessions/{session}/close', [PayrollSessionController::class, 'close']);

        Route::get('payroll/dashboard', [PayrollController::class, 'dashboard']);
        Route::get('payroll/pipeline', [PayrollController::class, 'pipeline']);
        Route::post('payroll/runs/generate', [PayrollController::class, 'generateRun']);
        Route::get('payroll/runs/{payrollRun}', [PayrollController::class, 'showRun']);
        Route::post('payroll/runs/{payrollRun}/proceed-hr', [PayrollController::class, 'proceedToHr']);
        Route::post('payroll/runs/{payrollRun}/revert-stage', [PayrollController::class, 'revertStage']);
        Route::post('payroll/runs/{payrollRun}/sync-adjustments', [PayrollController::class, 'syncAdjustments']);
        Route::post('payroll/runs/{payrollRun}/hr-approve', [PayrollController::class, 'hrApproveRun']);
        Route::post('payroll/runs/{payrollRun}/finance-approve', [PayrollController::class, 'financeApproveRun']);
        Route::post('payroll/runs/{payrollRun}/distribute', [PayrollController::class, 'distributeRun']);
        Route::delete('payroll/runs/{payrollRun}', [PayrollController::class, 'destroyRun']);
        Route::get('payroll/runs/{payrollRun}/bank-advice', [PayrollController::class, 'bankAdviceCsv']);
        Route::put('payroll/items/{item}', [PayrollController::class, 'updateItem']);
        Route::post('payroll/items/{item}/hold', [PayrollController::class, 'toggleHold']);
        Route::post('payroll/items/{item}/release', [PayrollController::class, 'releaseHeld']);
        Route::get('payroll/items/{item}/payslip/pdf', [PayrollController::class, 'payslipPdf']);
        Route::get('payroll/adjustments', [PayrollController::class, 'adjustments']);
        Route::post('payroll/adjustments', [PayrollController::class, 'storeAdjustment']);
        Route::delete('payroll/adjustments/{adjustment}', [PayrollController::class, 'destroyAdjustment']);

        // Employee Salaries & Increments
        Route::get('payroll/salaries', [PayrollSalaryController::class, 'index']);
        Route::post('payroll/salaries/bulk-increment', [PayrollSalaryController::class, 'bulkIncrement']);
        Route::get('payroll/salaries/{employee}', [PayrollSalaryController::class, 'show']);
        Route::post('payroll/salaries/{employee}/revise', [PayrollSalaryController::class, 'revise']);
        Route::get('payroll/salary-revisions', [PayrollSalaryController::class, 'revisions']);
        Route::post('payroll/salary-revisions/{revision}/approve', [PayrollSalaryController::class, 'approve']);
        Route::post('payroll/salary-revisions/{revision}/reject', [PayrollSalaryController::class, 'reject']);
        Route::get('payroll/salary-revisions/{revision}/letter/pdf', [PayrollSalaryController::class, 'letterPdf']);

        Route::get('employees', [PayrollController::class, 'employees']);
        Route::post('employees', [PayrollController::class, 'storeEmployee']);
        Route::get('employee-loans', [PayrollController::class, 'loans']);
        Route::post('employee-loans', [PayrollController::class, 'disburseLoan']);
        Route::get('employee-loans/{loan}/repayments', [PayrollController::class, 'loanRepayments']);
        Route::post('employee-loans/{loan}/repay', [PayrollController::class, 'recordLoanRepayment']);
        Route::post('employee-loan-repayments/{repayment}/reverse', [PayrollController::class, 'reverseLoanRepayment']);
        Route::post('employee-loans/{loan}/reverse', [PayrollController::class, 'reverseLoan']);
        Route::get('payroll-runs', [PayrollController::class, 'runs']);
        Route::post('payroll-runs', [PayrollController::class, 'postRun']);
        Route::post('payroll-runs/{payrollRun}/pay', [PayrollController::class, 'payRun']);
        Route::post('payroll-runs/{payrollRun}/reverse', [PayrollController::class, 'reverseRun']);
    });
});

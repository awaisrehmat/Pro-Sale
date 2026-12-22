# Enterprise ERP — Master System Design & Architecture Catalogue

> **Last Updated:** December 22, 2026  
> **Status:** **Production-Ready (GO FOR LAUNCH)** · **89/89 Automated PHPUnit Tests Passing (1,473 Assertions)** · Live MySQL 8.4 Verified (`HEALTHY`, 6 DB Immutability Triggers, SHA-256 Chain Valid)

This document is the living architectural blueprint of the **Enterprise ERP** platform. It is maintained alongside every feature delivery so stakeholders and engineers can see everything designed, implemented, tested, and planned in one place.

---

## 1. Module Status Matrix (What We Have Built vs. Next Roadmap)

| Domain | Module | Status | Frontend Route(s) | Key Capabilities |
|---|---|---|---|---|
| **Core Platform** | Multi-Company Tenancy, RBAC & Global Audit Trail | **Done** | `/companies`, `/users`, `/company-settings`, `/activity-logs` | Group & company isolation, Spatie permissions, company switcher, uploaded company logo, dynamic tab titles, **automatic immutable Audit Trail** (`AuditActivityMiddleware` + `AuthController` hooks capturing every create/update/delete/approval/export/login/failed attempt with secret redaction & payload inspector) |
| **Core Platform** | Enterprise UI, Light/Dark Mode & Branding | **Done** | `/login`, Global Shell | Flagship ERP sign-in showcase, custom SVG + multi-size ICO favicon, white/dark collapsible multi-level sidebar, standardized ≥12px typography |
| **Core Platform** | Dashboards Suite | **Done** | `/hr`, `/payroll/dashboard`, `/` | Executive HR Dashboard (Compliance Gauge + Attendance Pulse + 12-Mo Movement), Payroll Command Center, Business Operations Dashboard |
| **Accounting** | Immutable Double-Entry General Ledger, Fixed Assets & Projects | **Done** | `/chart-of-accounts`, `/general-ledger`, `/accounting/statements`, `/accounting/subledgers`, `/accounting/bank-reconciliation`, `/accounting/fixed-assets`, `/accounting/projects`, `/fiscal-periods`, `/fiscal-years` | Hierarchical COA (`1000`–`6000`), zero-sum BCMath/minor-unit enforcement, 6 DB immutability triggers, idempotency keys, mirror reversals, period locking (`OPEN` / `SOFT_CLOSED` / `LOCKED`), Statutory Statements (Trial Balance, P&L, Balance Sheet, Cash Flow), 5-Control Sub-Ledgers & SHA-256 Audit, Bank Reconciliation, **Fixed Asset Register (SLM/WDV Depreciation & Disposal)**, and **Project Management & Cost Center Profitability (Milestones, GL Billing & P&L PDF)** |
| **HRMS** | Recruitment & Applicant Tracking (ATS) | **Done** | `/hr/recruitment` | Job Openings w/ vacancy tracking & auto-`FILLED` closure, Candidate Pipeline w/ 3-Round Structured Interview Scorecards (R1 HR / R2 Tech / R3 Exec), Branded FPDF Job Offer Letters, One-Click Hire → Employee 360° Onboarding (auto-creates Employee, Initial Salary Revision & Status Log) |
| **HRMS** | HR Foundation, Org Chart & 360° Profiles | **Done** | `/hr/employees`, `/hr/employees/:id`, `/hr/org-chart`, `/hr/settings`, `/my-hr` | Departments w/ HODs, Designations, Locations, Shifts, Holidays, Leave Types, Tax Slabs, Biometric Devices; 360° Employee Dossier (photo, qualifications, experience, documents w/ expiry watchlists, PDF Employment Certificate); interactive Org Tree; Employee Self-Service portal |
| **HRMS** | Attendance, Scheduling, Rosters & BioTime | **Done** | `/hr/attendance`, `/hr/rosters` | Weekly Mon–Sun shift rosters, 3-tab bulk enrollment, monthly grace-minute bank, 8-status daily register (`P/L/LE/A/H/WO/E/HD`), ZKTeco BioTime JWT sync, CSV punch import, Approved-Leave Guard, 2-stage Time Adjustments & Overtime Approvals |
| **HRMS** | Leave Management | **Done** | `/hr/leaves`, `/hr/leaves?tab=balances` | Working-day calculation (excludes holidays & weekly offs, supports 0.5 half-day), Gender Guard (Maternity/Paternity), Date-Overlap Guard, HOD → HR approval chain, automatic Attendance `LE` synchronization, Annual Quota Allocation & Carry-Forward Cap |
| **Payroll** | Payroll Processing Sessions & HR Policies | **Done** | `/payroll/sessions`, `/hr/settings?tab=policies` + Global Payroll Session Bar | **Strictly One Active Working Session at a time** per company (`PS-YYYY-MM`), custom attendance cut-off window (`start_date → end_date`), Session Closing modal with **4 Attendance Deduction Methods** (`ALL`, `NO`, `ONLY`, `EXCEPT` + searchable employee selector) and optional auto-generation of Stage 1 Payroll, automatic next-month rollover, plus Organization-Wide **HR Policies & Rules** (`hr_configurations`: Gratuity start days, Max loan multiplier, Max installments, Minutes/Late-days per deduction, Default Annual/Sick/Casual leaves) |
| **Payroll** | Employee Salaries & Increments | **Done** | `/payroll/salaries`, `/payroll/salaries?tab=revisions` | Employee Salary Directory (Base + Stipend + Per-Day/Hour rates), 3-mode Salary Revision & Increment Calculator (`%`, `Fixed PKR`, `New Base`), Pending Approval/Reject workflow, Bulk Increment Cost Simulator & Atomic Execution, FPDF Official Increment Letter, 360° Profile Salary History |
| **Payroll** | Enterprise 5-Stage Payroll, Loans & Salary Advances | **Done** | `/payroll`, `/payroll/dashboard`, `/payroll?tab=loans` | Strictly exclusive 5-stage employee-level pipeline (`GENERATED → HR_PENDING → HR_APPROVED → FINANCE_APPROVED [GL] → DISTRIBUTED [GL]` + `HELD` grouped by session), Stage 1 inline Deduction/OT editor, Stage 3 Finance Sync (Loans/Fines/Allowances), Stage 4 All/Bank/Cash split distribution, progressive FBR tax slabs, Pay Components, Employee Loans & Salary Advances (`SALARY` / `MANUAL` / `BOTH`), Manual Cash/Bank Repayments, FPDF Monthly Payslips, Bank Advice CSV |
| **Procurement** | 3-Way Match Procurement & Purchases | **Done** | `/procurement`, `/purchases`, `/purchases/new`, `/suppliers` | PO (non-posting memo) → GRN (`DR Inventory / CR GRNI`) → Vendor Invoice (`DR GRNI / CR AP + Purchase Price Variance`) → Vendor Payment (`DR AP / CR Bank/Cash`), direct purchases & supplier ledgers |
| **Sales & Stock** | Sales, Inventory, Vouchers & Expenses | **Done** | `/sales`, `/sales/new`, `/customers`, `/products`, `/stock-movements`, `/payment-vouchers`, `/receipt-vouchers`, `/expenses`, `/reports` | Weighted-average costing, negative-stock row-locking, customer/supplier ledgers, receipt/payment/expense FPDF vouchers, 8 operational + consolidated reports |
| **HRMS (Next)** | Warnings & Performance Evaluations | **Planned** | `/hr/warnings`, `/hr/evaluations` | Escalating disciplinary warnings (`First → Second → Terminated`) + FPDF Warning Letter; Dynamic KPI Evaluation Form Builder & Appraisal Cycles |
| **HRMS (Next)** | Final Settlement & Exit Clearance | **Planned** | `/hr/final-settlements` | Resignation/Termination, Multi-Department Clearance Checklist (IT/Finance/Admin/HOD), Gratuity + Leave Encashment + Loan Recovery + Split GL Payout + Experience Certificate PDF |
| **HRMS (Next)** | HR & Payroll Reports Hub | **Planned** | `/hr/reports` | 12+ filterable/printable/CSV executive reports (Directory, Turnover, Attendance Payroll Sheet, Leave Ledger, Company Salary Sheet, Bank/Cash Advice) |

---

## 2. High-Level System Architecture

```mermaid
flowchart TB
    UI["Vue 3 SPA (Vite + Tailwind 4 + Light/Dark Theme)"]
    API["Laravel 13 REST API (Sanctum + Spatie RBAC + Company & Fiscal Year Middleware)"]

    subgraph Domains["Domain Services Layer"]
        HR["HRMS Domain<br/>AttendanceEngineService · LeaveEngineService · HrCertificatePdfService"]
        PAY["Payroll Domain<br/>PayrollService · TaxCalculatorService · EmployeeLoanService · PayslipPdfService"]
        PROC["Procurement & Ops Domain<br/>PurchaseOrderService · ReceivingOrderService · VendorInvoiceService · SaleService · ExpenseService · StockService"]
        GL["Accounting Core (Centralized Posting Engine)<br/>AccountingPostingService · PostingRuleEngine · FiscalPeriodService · FinancialStatementService · LedgerReconciliationService"]
    end

    DB[("MySQL 8.4 (Production)<br/>SQLite :memory: (Isolated PHPUnit)<br/>+ 6 Ledger Immutability Triggers")]

    UI -->|HTTPS JSON / Blob PDF / CSV| API
    API --> HR
    API --> PAY
    API --> PROC
    HR -->|Approved Leave → LE Attendance| PAY
    PAY -->|Domain Events: PayrollPosted / PayrollPaid / LoanDisbursed| GL
    PROC -->|Domain Events: GoodsReceiptPosted / VendorInvoiceVerified / Sale / Expense / Payment| GL
    HR --> DB
    PAY --> DB
    PROC --> DB
    GL -->|Atomic DB::transaction + lockForUpdate + Zero-Sum Guard| DB
```

---

## 3. Immutable Double-Entry General Ledger Core

### Core Invariants & Protections
1. **Single Write Gateway (`LedgerWriteGuard`):** Direct inserts into `transactions` or `ledger_entries` outside `AccountingPostingService` throw `DirectLedgerWriteForbiddenException`.
2. **Zero-Sum Precision:** All amounts are stored in integer minor units (`*_minor`, e.g., paisas/cents). `AccountingPostingService` asserts `SUM(debits) === SUM(credits)` before commit; otherwise throws `UnbalancedJournalException`.
3. **Database + ORM Immutability:** Both Eloquent Observers (`TransactionObserver`, `LedgerEntryObserver`) and **6 Database Triggers** (`trg_transactions_no_update`, `trg_transactions_no_delete`, `trg_ledger_entries_no_update`, `trg_ledger_entries_no_delete`, plus balance/reversal guards) block `UPDATE`/`DELETE` on posted ledger rows. Corrections only happen via `reverseTransaction($id, $reason)`.
4. **Idempotency Keys:** Every posting carries a unique `idempotency_key` (`{source_type}:{source_id}:{event_version}`) preventing duplicate ledger rows on retries.
5. **Control Accounts & Sub-Ledgers:** Manual journals cannot post directly to control accounts (`AP_CONTROL`, `AR_CONTROL`, `INVENTORY_ASSET`, `GRNI_CLEARING`). Sub-ledger lines carry `(subledger_type, subledger_id)` for 1:1 reconciliation without bloating the COA.
6. **Fiscal Period Controls:** `fiscal_periods` (`OPEN` → `SOFT_CLOSED` → `LOCKED`) reject any posting into a `LOCKED` period (`LockedFiscalPeriodException`).

### Automated Operational-to-GL Posting Matrix

| Operational Event | Debit Account(s) | Credit Account(s) | Sub-Ledger |
|---|---|---|---|
| **Purchase Order Approved** | *(Non-posting commitment memo — no GL impact)* | — | — |
| **Goods Receipt Posted (`ReceivingOrder`)** | `INVENTORY_ASSET` (`1xxx`) | `GRNI_CLEARING` (`2xxx`) | — |
| **Vendor Invoice Verified (`VendorInvoice`)** | `GRNI_CLEARING` (`2xxx`) + `PURCHASE_PRICE_VARIANCE` (`5xxx` if adverse) | `AP_CONTROL` (`2xxx`) (+ `PPV` if favorable) | `VENDOR` |
| **Vendor Payment / Supplier Voucher** | `AP_CONTROL` (`2xxx`) | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | `VENDOR` |
| **Sales Invoice Posted** | `AR_CONTROL` (`1xxx`) + `COGS` (`5xxx`) | `SALES_REVENUE` (`4xxx`) + `TAX_PAYABLE` (`2xxx`) + `INVENTORY_ASSET` (`1xxx`) | `CUSTOMER` |
| **Customer Receipt Voucher** | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | `AR_CONTROL` (`1xxx`) | `CUSTOMER` |
| **Operating Expense Recorded** | `OPERATING_EXPENSE` (`6xxx`) | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | — |
| **Employee Loan / Salary Advance Disbursed** | `EMPLOYEE_LOANS_RECEIVABLE` (`1xxx`) | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | `EMPLOYEE` |
| **Manual Loan / Advance Repayment (Cash/Bank)** | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | `EMPLOYEE_LOANS_RECEIVABLE` (`1xxx`) | `EMPLOYEE` |
| **Payroll Finance-Approved (Stage 3)** | `SALARIES_EXPENSE` (`6xxx`) | `NET_SALARY_PAYABLE` (`2xxx`) + `EMPLOYEE_LOANS_RECEIVABLE` (`1xxx`) + `TAX_PAYABLE` (`2xxx` for Tax/EOBI/PF) | `EMPLOYEE` |
| **Payroll Distributed / Held Salary Released (Stage 4/5)** | `NET_SALARY_PAYABLE` (`2xxx`) | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | `EMPLOYEE` |
| **Final Settlement Finance-Approved** | `SALARIES_EXPENSE` (`6xxx`) | `NET_SALARY_PAYABLE` (`2xxx`) + `EMPLOYEE_LOANS_RECEIVABLE` (`1xxx`) + `TAX_PAYABLE` (`2xxx`) | `EMPLOYEE` |
| **Final Settlement Split Payout Disbursed** | `NET_SALARY_PAYABLE` (`2xxx`) | `BANK_MAIN` (`1xxx`) + `CASH_MAIN` (`1xxx`) | `EMPLOYEE` |
| **Fuel Bill Direct Bank/Cash Reimbursement** | `OPERATING_EXPENSE` (`6xxx`) | `BANK_MAIN` / `CASH_MAIN` (`1xxx`) | — |

---

## 4. HRMS & Payroll Domain Architecture

### 4.1 HR Foundation & 360° Employee Lifecycle
- **Master Configurations (`/hr/settings`):** Departments (with assigned HOD), Designations (linked to Department for cascading dropdowns), Office Locations, Shifts & Break/Grace Rules, Public Holidays, Leave Types (paid/unpaid, gender restriction, annual quota, carry-forward cap), Warning Reasons, Progressive FBR Tax Slabs, and ZKTeco BioTime Devices.
- **360° Employee Profile (`/hr/employees/:id`):** Sticky 2-column layout with photo avatar upload, Tenure & Profile Completeness tiles, Key-Value employment metadata, and tabbed workspace:
  - *Overview & Contact*, *Compensation & Bank*, *Qualifications*, *Work Experience*, *Document Vault* (with CNIC/Passport/Contract/License expiry tracking), *Attendance & Roster*, *Leave Balances & History*, *Status Timeline*, and server-generated **Employment Certificate PDF** (`HrCertificatePdfService`).
- **Executive HR Dashboard (`/hr`):** 6 clickable status KPIs, Today's Attendance Pulse + Department breakdown, **Compliance Center** (SVG Radial Score 0–100% + CNIC/Contract/License expiry & probation watchlists), 12-Month Hiring vs. Exit movement chart, Employment Status Donut, Department Directory, and Recent Hires.
- **Organization Chart (`/hr/org-chart`):** Interactive recursive reporting tree (`OrgChartNode.vue`) filterable by Department.
- **Employee Self-Service (`/my-hr`):** Employees view their own dossier, attendance logs, submit time-adjustment & leave requests, and download monthly **Payslip PDFs**.

### 4.2 Attendance, Scheduling, Shift Rosters & BioTime Engine
- **Weekly Rosters (`/hr/rosters`):** Define Mon–Sun shift start/end times and weekly off days; bulk-enroll employees via 3-tab Enrollment Studio (*Individual*, *By Department*, *By Designation*) with effective date ranges.
- **Attendance Engine (`AttendanceEngineService`):**
  1. Resolves effective schedule per employee per date (`Roster Enrollment → Default Shift → Attendance Exempt`).
  2. **Approved-Leave Guard:** Protects approved `LE` days from being overwritten as Absent during sheet generation or punch sync.
  3. **Monthly Grace Bank (`hr_grace_periods`):** Tracks cumulative monthly late minutes; automatically deducts grace before marking Late/Half-Day.
  4. **Ingestion Sources:** Manual Mark, Bulk Sheet Generation, CSV Punch Import (with sample template), and **ZKTeco BioTime API** sync (JWT authentication with automatic 401 token refresh).
  5. **2-Stage Workflows:** Time Adjustment requests (Manager → HR approval automatically recalculates `hr_attendance_records`) and Overtime approval queue.

### 4.3 Leave Management Engine (`LeaveEngineService`)
- **Guards & Calculations:**
  - **Working-Day Calculator:** Excludes public holidays and employee's roster weekly-off days; supports half-day (`0.5` day).
  - **Gender Guard:** Enforces `MALE` / `FEMALE` restrictions (e.g., Maternity Leave `ML` = Female only, Paternity Leave `PL` = Male only).
  - **Overlap Guard:** Rejects overlapping pending/approved leave date ranges.
  - **Quota & Carry-Forward Engine:** Annual bulk allocation respects `max_carry_forward` per leave type.
- **Approval Workflow:** `PENDING → HOD_APPROVED → APPROVED` (or `REJECTED` / `CANCELLED`). Final HR approval automatically updates `hr_leave_balances` and writes `LE` records into `hr_attendance_records`.

### 4.4 Enterprise 5-Stage Payroll Pipeline (`PayrollService` + `TaxCalculatorService`)

```mermaid
flowchart LR
    S1["1. Salary Generation<br/>(GENERATED)<br/>Edit Ded/OT & Hold/Ready"]
    S2["2. HR Approval<br/>(HR_PENDING)<br/>Verify & Proceed to Finance"]
    S3["3. Finance Approval<br/>(HR_APPROVED)<br/>Sync Loans/Fines/Allowances & Post GL"]
    S4["4. Salary Distribution<br/>(FINANCE_APPROVED / DISTRIBUTED)<br/>All / Bank / Cash GL Payout + Bank CSV"]
    S5["5. Pending Salaries<br/>(HELD grouped by Session)<br/>Individual Release & GL Payout"]

    S1 -->|"proceed-hr"| S2 -->|"hr-approve"| S3 -->|"finance-approve"| S4 -->|"HELD items"| S5
```

- **Strict Stage Exclusivity:** Each of the 5 pipeline tabs shows exclusively its own phase's employee rows. Clicking **Proceed** transitions the batch out of the current tab and into the next tab (`GENERATED → HR_PENDING → HR_APPROVED → FINANCE_APPROVED → DISTRIBUTED`), with reversible back-steps (`revert-stage`) prior to Finance GL posting.
- **Channel-Split Distribution:** Stage 4 supports disbursing **Bank Distribution** and **Cash Distribution** independently (or all pending together) with distinct idempotency keys (`pay:bank:v1`, `pay:cash:v1`) so zero double-posting ever occurs.

- **Pay Components (`hr_payroll_adjustments`):** Recurring or one-off `ALLOWANCE`, `FUEL`, `WELFARE`, `BONUS`, `ARREAR`, `FINE`, `EOBI`, `PF`, `OTHER_DEDUCTION` (linked by company, employee, and payroll month).
- **Progressive Tax Calculator (`TaxCalculatorService`):** Computes annualized taxable income against active `hr_tax_slabs` and deducts monthly withholding tax automatically.
- **Outputs:** Server-generated **Monthly Payslip PDF** (`PayslipPdfService`, FPDF) and **Bank Transfer Advice CSV** download per payroll run.

### 4.5 Disciplinary Warnings & Weighted KPI Performance Evaluations (`DisciplineAndEvaluationService`)
- **Progressive Disciplinary Engine (`/hr/warnings`):**
  - Auto-escalation calculation (`0 active → FIRST`, `1 active → SECOND`, `2+ active → FINAL_TERMINATION`) with optional manual stage override.
  - Optional **Disciplinary Fine** automatically creates an approved `FINE` deduction in `hr_payroll_adjustments` bound to the active `PayrollSession`; revoking a warning automatically cancels any unapplied payroll fine and excludes the revoked record from future escalation counts.
  - Optional **Immediate Employment Termination** on `FINAL_TERMINATION` transitions the employee to `TERMINATED` and appends an audit entry to `hr_employee_status_logs`.
  - Official FPDF **Disciplinary Warning Letter** (`HrDisciplinePdfService::warningLetterPdf`).
- **Weighted KPI Performance Appraisals (`/hr/evaluations`, `/hr/evaluations?tab=templates`):**
  - Reusable KPI Evaluation Templates (`hr_evaluation_templates`) enforcing `SUM(criteria.weight) === 100%`.
  - Interactive rating matrix computing weighted `overall_score_percent` and automatic performance grades (`OUTSTANDING ≥90%`, `EXCEEDS_EXPECTATIONS ≥80%`, `MEETS_EXPECTATIONS ≥70%`, `NEEDS_IMPROVEMENT ≥55%`, `UNSATISFACTORY <55%`) + HR action recommendations (`CONFIRM_PROBATION`, `SALARY_INCREMENT`, `PROMOTION`, `PIP_TRAINING`).
  - Official FPDF **Performance Appraisal Scorecard** (`HrDisciplinePdfService::appraisalReportPdf`), integrated into the 360° Employee Profile and Employee Self-Service (`/my-hr`) with employee acknowledgement workflows.

### 4.6 Resignation, Exit Clearance & Final Settlement (`FinalSettlementService`)
- **4-Department Exit Clearance Gates (`hr_exit_clearances`):** Every initiated separation (`RESIGNATION`, `TERMINATION`, `CONTRACT_END`, `RETIREMENT`) auto-seeds 4 mandatory clearance gates (`HOD`, `IT`, `ADMIN`, `FINANCE`) with optional unreturned-asset deduction sync. Finance Approval is hard-blocked (`422`) until all 4 gates are `CLEARED` or `WAIVED`.
- **Automated Entitlements & FIFO Loan Recovery:**
  - Computes service tenure (`joining_date → last_working_date`) and enforces `hr_configurations.gratuity_start_days` (default `365` days) for pro-rata basic-salary gratuity, unpaid salary days, encashable leave balance (`encashable = true`), and notice period shortfall (with optional waiver).
  - Under row-level locks (`lockForUpdate()`), Finance Approval recovers active `employee_loans` / `SALARY_ADVANCE` balances in FIFO order, writes `SETTLEMENT` rows to `employee_loan_repayments`, posts the balanced Accrual GL Journal (`DR SALARIES_EXPENSE / CR TAX_PAYABLE + CR EMPLOYEE_LOANS_RECEIVABLE + CR NET_SALARY_PAYABLE`), consumes encashed leave balances, and transitions the employee to `RESIGNED` / `TERMINATED` (`hr_employee_status_logs`).
- **Split Bank + Cash GL Payout & Official PDFs:**
  - Supports 100% Bank, 100% Cash, or custom Split Bank + Cash disbursement (`DR NET_SALARY_PAYABLE / CR BANK_MAIN + CR CASH_MAIN`), closing the exited employee's `NET_SALARY_PAYABLE` sub-ledger to exact zero while preserving 100% `LedgerReconciliationService` health.
  - Server-generated FPDF **Final Settlement & Clearance Statement** and **Experience & Relieving Certificate** (`HrFinalSettlementPdfService`).

### 4.7 HR & Payroll Executive Reports Hub (`HrReportService`)
- **14 Filterable Reports (`/hr/reports`)** organized across 4 executive categories with cascading `Department → Designation → Employee` filters, print layouts, and server-side **formula-safe CSV export** (UTF-8 BOM + neutralizing leading `=`, `+`, `-`, `@` formula injection):
  - *Workforce:* Employee Master Directory, New Hires & Onboarding, Attrition & Turnover (with Attrition Rate %), Departments & HODs Directory.
  - *Attendance & Governance:* Daily Attendance Sheet, Monthly Attendance Payroll Sheet, Absenteeism & Late Exception Sheet, Discipline & Appraisal Scorecard.
  - *Leaves:* Annual Leave Balances Matrix, Leave Applications Ledger.
  - *Payroll & Loans:* Company Monthly Salary Sheet, Bank Transfer Advice Sheet, Cash Salary Distribution Sheet (with Receiver Signature column), Loans & Salary Advances Ledger.
- **Multi-Company Consolidated HR & Payroll Rollup:** Group Admins (`reports.consolidated`) can view cross-company active/exited headcount, monthly base payroll cost, loan exposure, and period payroll totals across all companies in the group.

### 4.8 Fuel Management & Vehicle Allowances (`FuelManagementService`)
- **Live Market Rate Management (`/hr/fuel?tab=rates`):** Versioned Petrol, Diesel, and HOBC per-liter rate history (`hr_fuel_rates`) with live rate chips across the Fuel workspace.
- **Employee Quotas & Bulk Assignment (`/hr/fuel`):** Assign monthly liter quotas (`PETROL`, `DIESEL`, `HOBC`), vehicle registration/model, fuel card #, and settlement mode (`PAYROLL_ALLOWANCE`, `BILL_REIMBURSEMENT`, `HYBRID`) individually or in bulk, with live session usage meters and idempotent **Sync to Active Payroll Session** (`FUEL` earning lines in `hr_payroll_adjustments`).
- **Multi-Slip Fuel Bills & Claims (`/hr/fuel?tab=bills`):** Multi-line pump receipt entry with automatic rate/liter math, live monthly quota check (`exceeds_quota` flag), FPDF **Fuel Claim & Reimbursement Voucher** (`HrFuelPdfService`), ESS self-service claim submission (`/my-hr`), and 3 settlement channels: **Payroll Session Sync**, **Direct Bank GL**, or **Direct Cash GL** (`DR OPERATING_EXPENSE / CR BANK_MAIN or CASH_MAIN`).

---

## 5. Frontend UX & Design System Standards

- **Zero Tech-Stack / Version Leakage:** No `Laravel`, `Vue`, `MySQL`, `Stock Manager`, `v1`, or `v2` strings appear anywhere in UI, browser titles, or favicon.
- **Custom Branding & Favicon:** Vector [favicon.svg](file:///var/www/projects/Pro-Sale/public/favicon.svg) + multi-size binary [favicon.ico](file:///var/www/projects/Pro-Sale/public/favicon.ico), flagship split-hero [Login.vue](file:///var/www/projects/Pro-Sale/resources/js/pages/Login.vue) with 6 module preview cards and Light/Dark toggle.
- **Sectioned Multi-Level Sidebar ([SidebarNavItem.vue](file:///var/www/projects/Pro-Sale/resources/js/components/common/SidebarNavItem.vue)):** Dashboards at top (`HR Dashboard`, `Payroll Dashboard`, `Business Dashboard`), followed by `HUMAN RESOURCE` (HRMS, Payroll, HR Configurations), `PROCUREMENT`, `SALES`, `ACCOUNTS`, and `ADMINISTRATION`, with collapse-to-rail toggle (`⊙`).
- **Light & Dark Mode Parity ([theme.js](file:///var/www/projects/Pro-Sale/resources/js/services/theme.js), [theme-dark.css](file:///var/www/projects/Pro-Sale/resources/css/theme-dark.css)):** Full deep-navy dark theme (`html.dark-layout`) with pre-paint boot script in [app.blade.php](file:///var/www/projects/Pro-Sale/resources/views/app.blade.php) preventing white flash.
- **Standardized Typography Scale ([app.css](file:///var/www/projects/Pro-Sale/resources/css/app.css), [hr.css](file:///var/www/projects/Pro-Sale/resources/css/hr.css)):** `14px` base body, `13.5px` tables/inputs/buttons, `12px` headers/badges/captions (zero sub-`11px` text), with `270px` sidebar, `min-width: 0` grid safeguards, and responsive KPI breakpoints (`≤1460px`, `≤1380px`).
- **Cascading Dropdowns Everywhere:** `Department → Designation → Employee` and `Department → Reporting Manager` automatically filter children and reset stale selections.
- **Consistent Terminology:** **Fiscal Year** is used consistently across all routes (`/fiscal-years`), headers, chips, and reports.

---

## 6. Database Schema & Migrations Inventory (35 Migrations)

| Migration | Tables / Scope |
|---|---|
| `0001_01_01_*`, `2026_07_25_162737`, `2026_07_29_*` | `users` (with `is_active`), `cache`, `jobs`, `personal_access_tokens`, Spatie `roles` / `permissions` |
| `2026_07_25_170000` .. `2026_08_09_160000` | `products`, `product_categories`, `product_subcategories`, `units_of_measurement`, `suppliers`, `customers`, `purchases`, `purchase_items`, `sales`, `sale_items`, `payments`, `stock_movements`, `settings`, `document_number_sequences` |
| `2026_08_10_000000` | `company_groups`, `companies`, `company_user`, tenant `company_id` columns & composite uniques |
| `2026_08_27_000000` .. `020000` | `expense_categories`, `expenses`, `financial_years`, `financial_year_openings` |
| `2026_12_09_000100` .. `000400` | `chart_of_accounts`, `fiscal_periods`, `posting_rules`, `posting_rule_lines`, `transactions`, `ledger_entries`, 6 immutability triggers, `purchase_orders`, `purchase_order_items`, `receiving_orders`, `receiving_order_items`, `vendor_invoices`, `vendor_invoice_items`, `employees`, `employee_loans`, `payroll_runs`, `payroll_items`, GL links on operational tables |
| `2026_12_10_000100` | `hr_departments`, `hr_designations`, `hr_locations`, `hr_shifts`, `hr_holidays`, `hr_leave_types`, `hr_warning_reasons`, `hr_tax_slabs`, `hr_biometric_devices`, `employee_qualifications`, `employee_experiences`, `employee_documents`, `employee_status_logs`, extended `employees` profile fields |
| `2026_12_15_000200` | `hr_rosters`, `hr_roster_enrollments`, `hr_grace_periods`, `hr_attendance_punches`, `hr_attendance_records`, `hr_time_adjustments`, `employees.is_attendance_exempt` |
| `2026_12_16_000300` | `hr_payroll_adjustments`, 5-stage `payroll_runs` (`stage`, `hr_approved_*`, `finance_approved_*`, `distributed_*`, `payment_method`) & `payroll_items` (`is_held`, `hold_reason`, `released_*`, `allowance_minor`, `bonus_minor`, `eobi_minor`, `pf_minor`, `fine_minor`, `tax_minor`, `attendance_summary`) |
| `2026_12_16_000400` | `hr_leave_balances`, `hr_leave_requests` |
| `2026_12_16_000500` | `hr_salary_revisions`, `employees.last_salary_revised_at`, `employees.last_increment_minor` |
| `2026_12_16_000600` | `employee_loan_repayments`, `employee_loans.{loan_type, repayment_mode, target_period_year, target_period_month, total_repaid_minor}` |
| `2026_12_16_000700` | `payroll_sessions` + `payroll_session_id` links on `payroll_runs`, `hr_payroll_adjustments`, `employee_loans`, `employee_loan_repayments`, `hr_salary_revisions` |
| `2026_12_16_000800` | `hr_configurations` + `payroll_sessions.{deduction_method, deduction_employee_ids, attendance_closed_at}` |
| `2026_12_21_000900` | `hr_employee_warnings`, `hr_evaluation_templates`, `hr_performance_evaluations`, `hr_warning_reasons.description` |
| `2026_12_21_001000` | `hr_final_settlements`, `hr_exit_clearances` |
| `2026_12_21_001100` | `hr_fuel_rates`, `hr_fuel_allowances`, `hr_fuel_bills` |
| `2026_12_21_001200` | `purchase_requisitions`, `purchase_requisition_items`, `vendor_quotations`, `vendor_quotation_items`, `purchase_orders.{purchase_requisition_id, vendor_quotation_id}` |
| `2026_12_21_001300` | `purchase_returns`, `purchase_return_items`, `material_issuances`, `material_issuance_items`, `material_issuance_returns`, `material_issuance_return_items`, `receiving_order_items.returned_qty`, `vendor_invoices.returned_minor`, `vendor_invoice_items.returned_qty` |
| `2026_12_21_001400` | `sales_quotations`, `sales_quotation_items`, `sales_orders`, `sales_order_items`, `sales.{sales_order_id, sales_quotation_id}` |
| `2026_12_21_001500` | `sales_returns`, `sales_return_items`, `sales.returned_amount`, `sale_items.returned_qty` |
| `2026_12_21_001600` | `bank_reconciliations`, `bank_reconciliation_items`, `system_activity_logs` |

---

## 7. REST API Endpoint Summary

All authenticated endpoints live under `/api` behind `['auth:sanctum', 'company', 'financial-year']` and fine-grained Spatie `permission:*` middleware (see [routes/api.php](file:///var/www/projects/Pro-Sale/routes/api.php)):

- **Public:** `POST /login` (throttled), `GET /company-profile`
- **Session & Tenancy:** `POST /logout`, `GET /user`, `GET|POST|PUT /companies`, `GET|PUT /company-settings`, `POST|DELETE /company-settings/logo`, `GET|POST|PUT /users`, `GET /users/roles`, `GET /activity-logs`, `GET /activity-logs/csv`
- **Accounting & GL:** `GET|POST|PUT /chart-of-accounts`, `GET /posting-rules`, `GET /fiscal-periods`, `POST /fiscal-periods/{id}/{soft-close|reopen|lock}`, `GET /financial-years` (+ `preview`, `openings`, `close`), `GET /gl/{dashboard|transactions|transactions/{id}/pdf|trial-balance|account-ledger/{id}|income-statement|balance-sheet|cash-flow|statements/{type}/pdf|statements/{type}/csv|subledgers/{controlKey}|subledgers/{controlKey}/{partyId}|bank-reconciliations/accounts|bank-reconciliations/workspace|bank-reconciliations/{id}/pdf|reconciliation}`, `POST /gl/{journals|bank-reconciliations/draft|bank-reconciliations/{id}/finalize|transactions/{id}/reverse}`
- **HRMS Foundation & ESS:** `GET /hr/dashboard`, `GET /hr/org-chart`, `GET /hr/settings/overview`, `PUT /hr/settings/configuration`, CRUD under `/hr/settings/{departments|designations|locations|shifts|holidays|leave-types|warning-reasons|tax-slabs|biometric-devices}`, `GET|POST|PUT /hr/employees`, `POST /hr/employees/{id}/{status|photo|qualifications|experiences|documents}`, `GET /hr/employees/{id}/certificate/pdf`, `GET /hr/me`, `GET /hr/me/{attendance|leaves|payslips/{item}/pdf}`, `POST /hr/me/{time-adjustments|leaves}`
- **Attendance & Rosters:** CRUD `/hr/rosters`, `/hr/rosters/enrollments{/bulk}`, `/hr/grace-periods{/bulk}`, `GET /hr/attendance`, `POST /hr/attendance/{mark|generate|import-csv|sync-biotime}`, `GET|POST /hr/time-adjustments`, `POST /hr/time-adjustments/{id}/decide`, `GET /hr/overtime`, `POST /hr/overtime/{id}/decide`
- **Leave Management:** `GET|POST /hr/leaves`, `POST /hr/leaves/{id}/{cancel|decide}`, `GET /hr/leave-balances`, `GET /hr/employees/{id}/leave-balances`, `POST /hr/leave-balances/{allocate|assign}`
- **Disciplinary Warnings & Performance Evaluations:** `GET|POST /hr/warnings`, `GET /hr/warnings/escalation-preview/{employee}`, `POST /hr/warnings/{id}/{acknowledge|revoke}`, `GET /hr/warnings/{id}/letter/pdf`, `GET|POST /hr/evaluation-templates`, `PUT|DELETE /hr/evaluation-templates/{id}`, `GET|POST /hr/evaluations`, `PUT /hr/evaluations/{id}`, `GET /hr/evaluations/{id}/report/pdf`, plus ESS `GET /hr/me/discipline`, `POST /hr/me/warnings/{id}/acknowledge`, `GET /hr/me/warnings/{id}/letter/pdf`, `POST /hr/me/evaluations/{id}/acknowledge`, `GET /hr/me/evaluations/{id}/report/pdf`
- **Resignation, Exit Clearance & Final Settlement:** `GET|POST /hr/final-settlements`, `POST /hr/final-settlements/preview`, `PUT /hr/final-settlements/{id}`, `POST /hr/final-settlements/clearances/{clearance}`, `POST /hr/final-settlements/{id}/{clear-all|approve|disburse|cancel}`, `GET /hr/final-settlements/{id}/{statement/pdf|experience-letter/pdf}`, plus ESS `GET /hr/me/final-settlements`, `GET /hr/me/final-settlements/{id}/{statement/pdf|experience-letter/pdf}`
- **HR & Payroll Reports Hub:** `GET /hr/reports/meta`, `GET /hr/reports/{reportKey}`, `GET /hr/reports/{reportKey}/csv`, `GET /hr/reports-consolidated/workforce-payroll`
- **Fuel Management:** `GET /hr/fuel/overview`, `POST /hr/fuel/rates`, `POST /hr/fuel/allowances`, `POST /hr/fuel/allowances/{id}/status`, `POST /hr/fuel/sync-payroll`, `GET /hr/fuel/employees/{employee}/quota`, `POST /hr/fuel/bills`, `POST /hr/fuel/bills/{id}/{approve|reject|settle}`, `GET /hr/fuel/bills/{id}/pdf`, plus ESS `GET /hr/me/fuel`, `POST /hr/me/fuel/bills`, `GET /hr/me/fuel/bills/{id}/pdf`
- **Payroll Sessions, Salaries, Runs, Loans & Advances:** `GET|POST /payroll/sessions`, `POST /payroll/sessions/{id}/{activate|lock|unlock|close}`, `GET /payroll/dashboard`, `GET /payroll/pipeline`, `POST /payroll/runs/generate`, `GET|DELETE /payroll/runs/{id}`, `POST /payroll/runs/{id}/{hr-approve|finance-approve|distribute}`, `GET /payroll/runs/{id}/bank-advice`, `POST /payroll/items/{id}/{hold|release}`, `GET /payroll/items/{id}/payslip/pdf`, `GET|POST|DELETE /payroll/adjustments`, `GET /payroll/salaries`, `GET /payroll/salaries/{employee}`, `POST /payroll/salaries/{employee}/revise`, `POST /payroll/salaries/bulk-increment`, `GET /payroll/salary-revisions`, `POST /payroll/salary-revisions/{id}/{approve|reject}`, `GET /payroll/salary-revisions/{id}/letter/pdf`, `GET|POST /employee-loans`, `GET /employee-loans/{id}/repayments`, `POST /employee-loans/{id}/repay`, `POST /employee-loan-repayments/{id}/reverse`, `POST /employee-loans/{id}/reverse`
- **Procurement, Sales, Inventory, Vouchers & Reports:** `/procurement/{dashboard|lookups|requisitions|quotations|returns|issuances|issuance-returns|reports/meta|reports/{reportKey}|reports/{reportKey}/csv}`, `/sales-workflow/{dashboard|lookups|quotations|orders|returns|reports/meta|reports/{reportKey}|reports/{reportKey}/csv}` (+ quote/order/challan/credit-note PDFs, conversions & reversals), `/purchase-orders` (+ `/{id}/pdf`), `/receiving-orders` (+ `/{id}/pdf`), `/vendor-invoices` (+ `/{id}/pdf`, `/{id}/pay`), `/products`, `/product-categories`, `/units-of-measurement`, `/suppliers`, `/customers`, `/purchases`, `/sales`, `/stock-movements`, `/stock-adjustments`, `/payment-vouchers`, `/receipt-vouchers`, `/expenses`, `/reports/{type}`, `/reports-consolidated/{type}`

---

## 8. Automated Test Suite & Safety Guardrails

| Test Suite | Coverage |
|---|---|
| [AccountingEngineTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/AccountingEngineTest.php) | Zero-sum invariant, direct-write blocking, immutability triggers, idempotency, mirror reversals, fiscal period locking, control account guards |
| [ErpV2SchemaAndSeedersTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/ErpV2SchemaAndSeedersTest.php) | Hierarchical COA, posting rules seeder idempotency, schema integrity |
| [LegacyLedgerMigrationTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/LegacyLedgerMigrationTest.php) | `erp:migrate-v2-ledger` & `erp:reconcile-ledger` Artisan commands |
| [ThreeWayProcurementTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/ThreeWayProcurementTest.php) | PO → GRN → Vendor Invoice (with Price Variance) → Vendor Payment + Reversals |
| [SalesAndGlApiTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/SalesAndGlApiTest.php) | Sales Revenue + COGS + Tax GL, Trial Balance, Income Statement, Balance Sheet |
| [PayrollLoansGlTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/PayrollLoansGlTest.php) | Employee loan & salary advance disbursement, `SALARY`/`MANUAL`/`BOTH` repayment modes, manual cash/bank repayments & reversals, payroll auto-deduction, 1:1 GL reconciliation |
| [PayrollSessionsTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/PayrollSessionsTest.php) | Payroll processing sessions lifecycle (`OPEN`/`LOCKED`/`CLOSED`), custom cut-off windows, session-scoped runs/adjustments/advances, lock guards & auto-rollover to next month |
| [EnterprisePayrollPipelineTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/EnterprisePayrollPipelineTest.php) | Full 5-stage payroll pipeline, FBR tax, pay components, hold/release GL, FPDF payslip, bank advice CSV |
| [PayrollSalariesAndIncrementsTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/PayrollSalariesAndIncrementsTest.php) | Employee Salary Directory, `%`/`Fixed`/`New Base` revisions, Pending Approve/Reject, Bulk Increment dry-run & commit, FPDF Increment Letter |
| [HrFoundationTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrFoundationTest.php) | Master HR CRUD, Employee 360° profile, Compliance Center, Org Chart, ESS, Certificate PDF |
| [HrAttendanceAndRosterTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrAttendanceAndRosterTest.php) | Roster scheduling, grace bank, CSV import, BioTime mock sync, 2-stage Time Adjustments & Overtime |
| [HrLeaveManagementTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrLeaveManagementTest.php) | Gender/overlap guards, holiday/weekly-off exclusion, HOD → HR approval, Attendance `LE` sync, carry-forward cap |
| [HrDisciplineAndEvaluationTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrDisciplineAndEvaluationTest.php) | Progressive warning escalation (`FIRST → SECOND → FINAL_TERMINATION`), payroll fine sync & revocation cancel, termination status log, 100%-weight KPI templates, weighted appraisal scoring & grades, FPDF warning/appraisal PDFs, ESS acknowledgement & isolation |
| [HrFinalSettlementTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrFinalSettlementTest.php) | Policy tenure gratuity (`gratuity_start_days`), 4-gate exit clearance guard & asset penalty sync, FIFO loan recovery + `SETTLEMENT` repayment ledger, leave encashment consumption, split Bank+Cash GL payout, 100% `LedgerReconciliationService` health, FPDF Statement & Experience Certificate, ESS isolation |
| [HrReportsHubTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrReportsHubTest.php) | All 14 HR & Payroll report generators, formula-safe CSV injection neutralization, and multi-company Consolidated Group HR & Payroll Rollup |
| [HrFuelManagementTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/HrFuelManagementTest.php) | Petrol/Diesel/HOBC rate updates, bulk/single monthly quotas, idempotent Payroll Session sync, multi-slip fuel bills & over-quota flags, direct Bank GL reimbursement & reconciliation, FPDF voucher, ESS claim & isolation |
| [ProcurementRequisitionAndQuotationTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/ProcurementRequisitionAndQuotationTest.php) | Requisition approval (`DRAFT → SUBMITTED → HOD_APPROVED → APPROVED`), multi-PR consolidation merge, competing supplier quotes with L1 lowest-bid matrix, one-click Award → PO conversion, Procurement Dashboard, plus official FPDFs for Requisition, Comparative Statement, Purchase Order, GRN Receiving Slip, and Vendor Invoice Verification (with PPV) |
| [ProcurementReturnsAndIssuancesTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/ProcurementReturnsAndIssuancesTest.php) | GRN Purchase Returns (`DR GRNI / CR Inventory` with `grniDelta === 0`), Vendor Invoice Debit Notes (`DR AP / CR Inventory ± PPV`) & mirror reversals, Store Material Issuances (`DR Operating Exp / CR Inventory`), Issuance Returns back to store, reversal guards, official FPDF Debit Note / Gate Pass / Return Slip PDFs, and 100% `LedgerReconciliationService` health |
| [ProcurementReportsHubTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/ProcurementReportsHubTest.php) | All 12 Procurement & Inventory executive reports across Sourcing, Purchasing, Payables, and Inventory, numeric invariants (Pending Deliveries, PPV), UTF-8 BOM formula-safe CSV injection neutralization, and unknown report key validation |
| [SalesQuotationsAndOrdersTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/SalesQuotationsAndOrdersTest.php) | Customer Sales Quotation lifecycle (`DRAFT → SENT → ACCEPTED → CONVERTED`), Conversion to Sales Order & direct Sales Invoice, partial & full Sales Order invoicing via `SaleService` + GL, official FPDF Quotation / Sales Order / Delivery Challan PDFs, Sales Dashboard KPIs, and 100% `LedgerReconciliationService` health |
| [SalesReturnsCreditNotesTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/SalesReturnsCreditNotesTest.php) | Sales Returns & Customer Credit Notes (`AR_CREDIT`, `CASH_REFUND`, `BANK_REFUND`), pro-rata header discount & tax reversal, restock vs damaged non-restock COGS handling, paid-amount refund guard, mirror reversals, official FPDF Customer Credit Note PDF, and 100% `LedgerReconciliationService` health |
| [SalesReportsHubTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/SalesReportsHubTest.php) | All 10 Sales & Receivables executive reports across Revenue, Receivables, and Pipeline, Pending Order dispatch invariants, UTF-8 BOM formula-safe CSV injection neutralization, and unknown report key validation |
| [AccountingExecutiveSuiteTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/AccountingExecutiveSuiteTest.php) | Finance Executive Dashboard, Direct Cash Flow Statement reconciliation, official FPDF & CSV exports for Trial Balance / P&L / Balance Sheet / Cash Flow + Journal Voucher PDF, and 1:1 Sub-Ledger reconciliation & party drill-down across Customer AR, Vendor AP, GRNI, Employee Loans, and Net Salary Payable |
| [BankReconciliationAndActivityLogsTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/BankReconciliationAndActivityLogsTest.php) | Bank & Cash reconciliation draft matching, zero-difference finalization guard, prior-cleared rollover, official FPDF Bank Reconciliation Statement, unified Enterprise Activity & Audit Logs feed + CSV export, and 100% immutable GL health |
| [InventoryFlowTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/InventoryFlowTest.php) | Purchases, sales, weighted-average cost, negative-stock prevention, cancellations |
| [ProductionReadinessTest.php](file:///var/www/projects/Pro-Sale/tests/Feature/ProductionReadinessTest.php) | Multi-company isolation, fiscal year close/carry-forward, RBAC, public profile safety |

### Critical Engineering Guardrails
- **Isolated Test Database:** [TestCase.php](file:///var/www/projects/Pro-Sale/tests/TestCase.php) aborts immediately if `bootstrap/cache/config.php` exists or if `DB_CONNECTION` is not `sqlite` `:memory:`, protecting the live MySQL `prosale` database from accidental wipes.
- **MySQL 8.4 Reserved Keywords:** All raw SQL aggregate aliases use safe `*_count` snake_case names (never reserved words like `terminated`).
- **Zero Secrets in `.env`:** Demo/admin credentials are supplied only as one-shot CLI env vars during seeding, never committed or written to `.env`.

# Project Task List

> **Last Updated:** December 21, 2026 — See [`SYSTEM_DESIGN.md`](./SYSTEM_DESIGN.md) for the complete architecture catalogue and [`HR_MODULE_PLAN.md`](./HR_MODULE_PLAN.md) for the HRMS/Payroll tracker.

## Phase 1: Project Setup & Platform Foundation

- [x] Create Laravel 13 backend with PHP 8.3 & MySQL 8.4 + isolated SQLite `:memory:` test harness
- [x] Install Vue 3, Vue Router, Pinia, Axios, Vite 6, and Tailwind CSS 4
- [x] Configure Laravel Sanctum token authentication & Spatie Roles/Permissions RBAC
- [x] Add main-group and multi-company tenancy (`company_groups`, `companies`, tenant scoping, company switcher, consolidated reporting)
- [x] Add hard test-isolation guardrail in `tests/TestCase.php` & `phpunit.xml` preventing accidental live DB wipes

## Phase 2: Core Operations (Inventory, Sales, Purchases, Vouchers, Expenses & Fiscal Years)

- [x] Products, Product Categories, Subcategories & Units of Measurement
- [x] Suppliers & Customers with party ledgers and opening balances
- [x] Purchases & Sales with row-locked inventory updates, weighted-average costing, negative-stock prevention, and safe cancellations
- [x] Stock Movements & Stock Adjustments audit trail
- [x] Receipt Vouchers, Payment Vouchers & Expense Management with FPDF printable documents
- [x] Company-scoped Fiscal Years (`July–June` / custom), closing preview, opening snapshots, immutable closure, and balance carry-forward
- [x] Operational & Consolidated Reports (8 report types with CSV export and print styling)

## Phase 3: Immutable Double-Entry General Ledger & 3-Way Procurement

- [x] Hierarchical Chart of Accounts (`1000` Assets → `6000` Expenses) with control accounts & system tags
- [x] Centralized `AccountingPostingService` with atomic `DB::transaction`, `lockForUpdate()`, integer minor-unit zero-sum invariant, idempotency keys, and mirror reversals
- [x] 6 Database Immutability Triggers + Eloquent Observers blocking `UPDATE`/`DELETE` on posted ledger rows
- [x] Fiscal Period Locking (`OPEN` / `SOFT_CLOSED` / `LOCKED`)
- [x] Event-driven `PostingRuleEngine` & `OperationalAccountingSubscriber` wiring Purchases, Sales, Payments, Expenses, 3-Way Procurement, Loans, and Payroll to GL
- [x] 3-Way Procurement (`PurchaseOrder` → `ReceivingOrder` [GRNI] → `VendorInvoice` [AP + Price Variance] → `Vendor Payment`)
- [x] Financial Statements & Reconciliation (`Trial Balance`, `Income Statement`, `Balance Sheet`, `LedgerReconciliationService`, `erp:migrate-v2-ledger`, `erp:reconcile-ledger`)

## Phase 4: Enterprise HRMS & Payroll Suite

- [x] **HR Foundation & 360° Profiles:** Master HR Settings (9 tabs), Employee Directory w/ Advanced Filters, 360° Employee Dossier, Document Expiry Compliance Center + SVG Gauge, Org Chart Tree, Employee Self-Service (`/my-hr`), FPDF Employment Certificate
- [x] **Attendance, Scheduling & Rosters:** Weekly Mon–Sun Shift Rosters, 3-Tab Bulk Enrollment, Monthly Grace Bank, 8-Status Register, ZKTeco BioTime JWT Sync, CSV Punch Import, Approved-Leave Guard, 2-Stage Time Adjustments & Overtime Approvals
- [x] **Leave Management:** Gender & Overlap Guards, Holiday/Weekly-Off Working-Day Engine, Half-Day Support, HOD → HR Approval Chain, Automatic Attendance `LE` Sync, Annual Quota Allocation & Carry-Forward Cap
- [x] **Payroll Processing Sessions & HR Policies:** Strictly one active session at a time (`OPEN`/`LOCKED`/`CLOSED`), custom attendance cut-off windows, **Session Close Attendance Deduction Method modal** (`ALL`/`NO`/`ONLY`/`EXCEPT` + employee selector & optional Stage 1 auto-generation), auto next-month rollover, Organization HR Policies (`hr_configurations`), and `payroll_session_id` linking across all payroll & HR payment records
- [x] **Employee Salaries & Salary Increments:** Compensation Directory (Base + Stipend + Per-Day/Hour rates), 3-mode live Increment Calculator (`%`, `Fixed PKR`, `New Base`), Pending Approval/Rejection workflow, Bulk Increment Studio with cost-impact dry-run simulator, FPDF Official Salary Increment Letter, and Employee 360° Profile history sync
- [x] **Enterprise 5-Stage Payroll, Loans & Salary Advances:** `Generate → HR Approve → Finance Approve [GL] → Distribute [GL] → Held/Pending Release [GL]`, Progressive FBR Tax Slabs, Pay Components (`hr_payroll_adjustments`), Employee Loans & Salary Advances (`SALARY`/`MANUAL`/`BOTH` repayment modes + Manual Cash/Bank Repayments & Reversals with GL), FPDF Monthly Payslips, Bank Advice CSV, Payroll Executive Dashboard
- [x] **Disciplinary Warnings & Performance Evaluations:** Progressive auto-escalating warnings (`First → Second → Final / Termination`), payroll fine sync & revocation cancel, FPDF Warning Letter PDF, 100%-weighted KPI Template Builder, live weighted Appraisal Scorecards & FPDF Report, 360° Profile & ESS (`/my-hr`) acknowledgement workflows
- [x] **Resignation, Exit Clearance & Final Settlement:** 4-department clearance checklist (`HOD`, `IT`, `ADMIN`, `FINANCE`) with asset-deduction sync, policy-driven Tenure Gratuity + Leave Encashment + FIFO Loan Recovery + Split Bank/Cash GL Payout, FPDF Final Settlement Statement & Experience Certificate, 360° Profile & ESS (`/my-hr`) integration
- [x] **HR & Payroll Reports Hub:** 14 filterable executive reports (Workforce, Attendance, Leaves, Payroll, Bank Advice, Cash Distribution & Loans) with print view, server-side formula-safe CSV export, and multi-company Consolidated Group Rollup
- [x] **Fuel Management & Vehicle Allowances:** Live Petrol/Diesel/HOBC market rates, single & bulk employee monthly liter quotas, active Payroll Session sync, multi-slip pump bills with over-quota check, Payroll/Bank/Cash GL settlement, FPDF Fuel Voucher, and ESS self-service claims
- [x] **Recruitment & Applicant Tracking System (ATS):** Job Openings with vacancy fill progress & auto-`FILLED` closure, Candidate Pipeline with 1st/2nd/3rd Round Interview Scheduling & Scorecards, Branded FPDF Job Offer Letters, and One-Click Hire → Employee 360° Onboarding (`/hr/recruitment`)

## Phase 4B: Enterprise Procurement & Store Management Suite (See [`PROCUREMENT_MODULE_PLAN.md`](./PROCUREMENT_MODULE_PLAN.md))

- [x] **Chunk P1 — Procurement Dashboard, Demand/Purchase Requisitions & L1 Comparative Quotations:** Executive Procurement Dashboard (6 KPIs, 5-stage pipeline, low-stock reorder watchlist), `GOODS`/`ASSETS`/`SERVICES` Requisitions with HOD → Procurement approvals & multi-PR merge, Competing Vendor Quotations with L1 Comparative Matrix, One-Click Award → PO conversion, FPDF Requisition & Comparative Statement PDFs
- [x] **Chunk P2 — Upgraded 3-Way Match Workspace (`PO → GRN → Vendor Invoice → Payment`) & Official FPDFs:** Modernized `/procurement` workspace with 4 KPI cards, supplier/status/search filters, direct PR-to-PO import, live line-by-line PPV variance preview, 3-Way Document Inspector, and official FPDF Purchase Order, GRN Receiving Slip, and Vendor Invoice Verification PDFs
- [x] **Chunk P3 — Purchase Returns (Vendor Debit Notes) & Store Material Issuances / Returns:** GRN & Vendor Invoice Returns with atomic stock/AP/GRNI/PPV GL adjustments & mirror reversals (`/procurement/returns`), Departmental/Employee Store Material Issuances & Unused Material Returns (`/procurement/issuances`), and official FPDF Debit Note, Gate Pass, and Material Return Slip PDFs
- [x] **Chunk P4 — Procurement & Inventory Executive Reports Hub (12 Reports):** 12 filterable executive reports across Sourcing, Purchasing, Payables, and Inventory (`/procurement/reports`) with summary KPIs, print layout, and server-side formula-safe CSV export

## Phase 4C: Enterprise Sales, Receivables & CRM Suite (See [`SALES_MODULE_PLAN.md`](./SALES_MODULE_PLAN.md))

- [x] **Chunk S1 — Sales Executive Dashboard, Customer Sales Quotations & Sales Orders:** Sales Executive Dashboard (`/sales/dashboard`, 6 KPIs, 5-stage O2C pipeline, Top Customers & Products), Customer Sales Quotations (`/sales/quotations`), Sales Orders with partial/full Sales Invoice conversion (`/sales/orders`), and official FPDF Quotation, Sales Order Confirmation, and Delivery Challan PDFs
- [x] **Chunk S2 — Sales Returns & Customer Credit Notes:** Return sold items against posted Sales Invoices (`/sales/returns`) with restock/damaged toggle, pro-rata tax & discount reversal, AR Credit Note / Cash / Bank GL settlement, mirror reversals, and official FPDF Customer Credit Note PDF
- [x] **Chunk S3 — Sales & Receivables Executive Reports Hub (10 Reports):** 10 filterable executive reports across Revenue, Receivables, and Pipeline (`/sales/reports`) with summary KPIs, print layout, and server-side formula-safe CSV export

## Phase 4D: Enterprise Accounts, Financial Statements & Governance Suite (See [`ACCOUNTING_MODULE_PLAN.md`](./ACCOUNTING_MODULE_PLAN.md))

- [x] **Chunk A1 — Finance Executive Dashboard, Statutory Financial Statements & Sub-Ledger Control Center:** Finance Executive Dashboard (`/accounting/dashboard`), Statutory Statements Suite (`/accounting/statements`: Trial Balance, P&L, Balance Sheet, Direct Cash Flow + official FPDFs & CSVs + Journal Voucher PDF), and 5-Control Sub-Ledger & SHA-256 Audit Center (`/accounting/subledgers`)
- [x] **Chunk A2 — Bank Reconciliation & Admin Activity Audit Logs:** Bank & Cash statement matching without mutating immutable GL entries, zero-difference finalization & FPDF Reconciliation Statement (`/accounting/bank-reconciliation`), plus unified cross-module Activity & Audit Logs with CSV export (`/admin/activity-logs`)
- [x] **Chunk A3 — Fixed Asset Register, Monthly Depreciation Engine & Disposal (IAS 16 / GL):** Capitalized Fixed Asset Book (`1500-01-001` / `1500-02-001`), automated Straight-Line (SLM) & Reducing-Balance (WDV) monthly GL batch depreciation & reversals, IFRS Gain/Loss asset disposal derecognition, and FPDF Fixed Asset Register (`/accounting/fixed-assets`)
- [x] **Chunk A4 — Project Management & Cost Center Profitability (GL):** Client & internal Capex projects, cost budgets, weighted milestones with progress auto-calculation, milestone GL revenue billing (`AR` / `Bank` / `Cash`), cost allocation & mirror reversals (`Material`, `Labor`, `Subcontractor`, `Overhead`, `Equipment`), live margin analytics, and FPDF Project P&L Statement (`/accounting/projects`)

## Phase 5: Commercial UI/UX, Branding & Polish

- [x] Sectioned collapsible white/dark multi-level sidebar (Dashboards on top, HRMS → Procurement → Sales → Accounts → Administration)
- [x] Full Light Mode & Dark Mode parity (`theme.js`, `theme-dark.css`, pre-paint boot script)
- [x] Cascading dropdowns (`Department → Designation → Employee`, `Department → Reporting Manager`) across HR & Payroll
- [x] Flagship Enterprise ERP Sign-In & Overview page (`/login`) with zero tech-stack or framework leakage
- [x] Custom vector `public/favicon.svg` + multi-size binary `public/favicon.ico` & dynamic browser tab titles
- [x] Standardized enterprise typography scale (`14px` base, `13.5px` controls/tables, `12px` minimum floor — zero sub-`11px` text) with anti-scatter responsive safeguards

## Phase 6: Documentation, Pre-Launch Hardening & Verification

- [x] Master Architecture & Design Catalogue ([`SYSTEM_DESIGN.md`](./SYSTEM_DESIGN.md))
- [x] Updated [`README.md`](../README.md), [`HR_MODULE_PLAN.md`](./HR_MODULE_PLAN.md), and [`TASKS.md`](./TASKS.md)
- [x] **Pre-Launch Full-System Remediation (Fixes 1–4):** Eliminated all 11 P0 launch blockers & 30 P1 defects (3 crash fixes, 4 tenant-isolation/RBAC fixes, private signed HR document storage, BioTime SSRF protection, `config/cors.php`, `ProductionInitSeeder`, atomic `Numbers::nextSequential()`, Year-End Closing GL journal into `RETAINED_EARNINGS`, landed direct-purchase moving-average cost, unified `AP_CONTROL`/`AR_CONTROL` Party Ledgers & Opening Balance GL postings, `SalesOrder` cancel revert, `PayrollService` Stage-3 loan-clamping sync & partial-disbursement reversal guard, `LWP` unpaid leave payroll deductions, `Procurement.vue` server-side pagination, 8 `Event`-as-`page` fixes, RBAC button guards, Dark Mode parity, and `localDateString()` PKT date alignment)
- [x] Full PHPUnit Verification: **89/89 tests passing (1,473 assertions)** across 29 Feature test suites + Production Vite build (`168 modules`) + Live MySQL 8.4 `HEALTHY` verification

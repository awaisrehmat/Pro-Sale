# Enterprise ERP

A multi-company, role-based **Enterprise Resource Planning** platform unifying **HRMS**, **Attendance & Shift Rosters**, **Leave Management**, **5-Stage Enterprise Payroll**, **3-Way Procurement**, **Sales & Inventory**, and an **Immutable Double-Entry General Ledger**.

---

## Documentation Hub

Keep track of everything designed, built, and planned across these side-by-side documents:

| Document | Purpose |
|---|---|
| [`SYSTEM_DESIGN.md`](./SYSTEM_DESIGN.md) | **Master Architecture & Design Catalogue** — live module matrix, Mermaid architecture & payroll flowcharts, GL posting rules, database schema inventory, REST API summary, UI standards, and test coverage |
| [`HR_MODULE_PLAN.md`](./HR_MODULE_PLAN.md) | **HRMS & Payroll Delivery Tracker** — detailed chunk-by-chunk completion status (`[x]` done vs. `[ ]` upcoming) |
| [`ERP_V2_ARCHITECTURE_PLAN.md`](./ERP_V2_ARCHITECTURE_PLAN.md) | **Double-Entry Accounting Blueprint** — COA hierarchy, posting engine invariants, triggers, reversals, and 3-way procurement design |
| [`TASKS.md`](./TASKS.md) | **Master Engineering Checklist** — phase-by-phase build log across all modules |
| [`MULTI_TENANCY.md`](./MULTI_TENANCY.md) | **Multi-Company Tenancy Guide** — company scoping, switching, and consolidated reporting |
| [`APPLICATION_FLOWS.md`](./APPLICATION_FLOWS.md) | **Core Operational Workflows** — sales, purchases, vouchers, stock ledger, and cancellations |
| [`USER_MANUAL.md`](./USER_MANUAL.md) | **End-User Operations Guide** |
| [`DEVELOPMENT_GUIDE.md`](./DEVELOPMENT_GUIDE.md) | **Local Developer Setup & Conventions** |
| [`PRODUCTION_READINESS_REPORT.md`](./PRODUCTION_READINESS_REPORT.md) | **Production Audit & Hardening Report** |

---

## Core Capabilities

- **HRMS & Workforce Lifecycle:** Departments (with HODs), Designations, Locations, Shifts, Holidays, Leave Types, Tax Slabs, Biometric Devices, 360° Employee Profiles (Qualifications, Experience, Document Expiry Vault, PDF Employment Certificates), Interactive Org Chart, Compliance Center Gauge, and Employee Self-Service (`/my-hr`).
- **Attendance, Scheduling & Rosters:** Mon–Sun Shift Rosters, 3-Tab Bulk Enrollment Studio, Monthly Grace-Minute Bank, 8-Status Daily Register (`P/L/LE/A/H/WO/E/HD`), ZKTeco BioTime JWT Sync, CSV Punch Import, Approved-Leave Guard, 2-Stage Time Adjustments, and Overtime Approvals.
- **Leave Management:** Working-day calculation (excluding holidays & weekly offs, supporting 0.5 half-day), Gender & Date-Overlap Guards, `HOD → HR` approval workflow, automatic Attendance `LE` synchronization, and Annual Quota / Carry-Forward Matrix.
- **Enterprise 5-Stage Payroll & Employee Loans:** `Generate → HR Approve → Finance Approve (GL) → Distribute Batch (GL) → Held/Pending Release (GL)`, progressive FBR tax slabs, recurring/one-off Pay Components (Allowances, Fuel, Welfare, Bonus, Arrears, Fines, EOBI, PF), Loan Disbursement & Installment Recovery, FPDF Monthly Payslips, and Bank Transfer Advice CSV.
- **Immutable Double-Entry Accounting Core:** Hierarchical Chart of Accounts (`1000`–`6000`), integer minor-unit zero-sum enforcement, 6 DB immutability triggers, idempotency keys, mirror reversals, Fiscal Period locking (`OPEN` / `SOFT_CLOSED` / `LOCKED`), Fiscal Year close & carry-forward, Trial Balance, Income Statement, Balance Sheet, and Ledger Reconciliation.
- **3-Way Procurement, Sales & Inventory:** PO → GRN → Vendor Invoice (with automatic Purchase Price Variance) → Vendor Payment, weighted-average costing, row-locked negative-stock prevention, customer/supplier ledgers, FPDF vouchers & invoices, expenses, and 8 operational + consolidated reports.
- **Modern Enterprise UX:** Flagship ERP entry portal, custom SVG/ICO favicon, collapsible multi-level white/dark sidebar, full Light & Dark Mode parity, standardized readable typography (`≥12px`), and cascading dropdowns across HR & Payroll.

---

## Quick Start

Requirements: **PHP 8.3+**, **Composer**, **Node 20+**, **npm**, and **MySQL 8.4+**.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan storage:link
php artisan migrate
```

Seed with demo data and your chosen administrator credentials via one-shot environment variables (never store admin credentials in `.env`):

```bash
DEFAULT_USER_EMAIL="admin@yourcompany.com" \
DEFAULT_USER_PASSWORD="YourStrongPassword" \
SEED_DEMO_DATA=true \
php artisan db:seed --force
```

Build frontend assets & run the isolated test suite (SQLite `:memory:`):

```bash
npm install
npm run build
php artisan test
```

> **Note:** Do not run `php artisan config:cache` locally before running `php artisan test`. `tests/TestCase.php` enforces a hard safety guard against cached configs or non-SQLite test connections to protect your live MySQL database.

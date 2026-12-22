# Enterprise ERP

A multi-company, role-based **Enterprise Resource Planning** platform unifying **HRMS**, **Attendance & Shift Rosters**, **Leave Management**, **5-Stage Enterprise Payroll**, **3-Way Procurement**, **Sales & Inventory**, and an **Immutable Double-Entry General Ledger**.

---

## Documentation Hub

Keep track of everything designed, built, and planned across these side-by-side documents:

| Document | Purpose |
|---|---|
| [`docs/DATABASE_ERD.md`](./docs/DATABASE_ERD.md) | **System Schema-Level ERD** — introspected from live MySQL 8.4 (118 tables, 415 foreign keys, 7 domain Mermaid ER diagrams & full GL linkage matrix) |
| [`docs/SYSTEM_DESIGN.md`](./docs/SYSTEM_DESIGN.md) | **Master Architecture & Design Catalogue** — live module matrix, Mermaid architecture & payroll flowcharts, GL posting rules, database schema inventory, REST API summary, UI standards, and test coverage |
| [`docs/HR_MODULE_PLAN.md`](./docs/HR_MODULE_PLAN.md) | **HRMS, Recruitment, Payroll & Fuel Delivery Tracker** — Recruitment ATS, 360° HRMS, Payroll Pipeline & Fuel Management |
| [`docs/PROCUREMENT_MODULE_PLAN.md`](./docs/PROCUREMENT_MODULE_PLAN.md) | **Procurement & Store Management Plan** — Requisitions, L1 Quotations, 3-Way Match, Returns, Store Issuances, 12 Reports |
| [`docs/SALES_MODULE_PLAN.md`](./docs/SALES_MODULE_PLAN.md) | **Sales, Receivables & CRM Plan** — Dashboard, Quotations, Orders & Challans, Returns / Credit Notes, 10 Reports |
| [`docs/ACCOUNTING_MODULE_PLAN.md`](./docs/ACCOUNTING_MODULE_PLAN.md) | **Accounts, Financial Statements & Governance Plan** — Finance Dashboard, Statutory PDFs/CSVs, Cash Flow, 5 Sub-Ledgers, Bank Reconciliation, Fixed Assets, Projects & Activity Audit Logs |
| [`docs/ERP_V2_ARCHITECTURE_PLAN.md`](./docs/ERP_V2_ARCHITECTURE_PLAN.md) | **Double-Entry Accounting Blueprint** — COA hierarchy, posting engine invariants, triggers, reversals, and 3-way procurement design |
| [`docs/TASKS.md`](./docs/TASKS.md) | **Master Engineering Checklist** — phase-by-phase build log & pre-launch verification across all modules |
| [`docs/MULTI_TENANCY.md`](./docs/MULTI_TENANCY.md) | **Multi-Company Tenancy Guide** — company scoping, switching, and consolidated reporting |
| [`docs/APPLICATION_FLOWS.md`](./docs/APPLICATION_FLOWS.md) | **Core Operational Workflows** — sales, purchases, vouchers, stock ledger, and cancellations |
| [`docs/USER_MANUAL.md`](./docs/USER_MANUAL.md) | **End-User Operations Guide** |
| [`docs/DEVELOPMENT_GUIDE.md`](./docs/DEVELOPMENT_GUIDE.md) | **Local Developer Setup & Conventions** |
| [`docs/PRODUCTION_READINESS_REPORT.md`](./docs/PRODUCTION_READINESS_REPORT.md) | **Production Audit & Hardening Report** |

---

## Core Capabilities

- **HRMS, Payroll & Fuel Management:** 360° Employee Profiles, Attendance/Rosters/BioTime, Leave Management, Progressive Disciplinary Warnings & Weighted KPI Appraisals, Strictly-One-Active Payroll Sessions, Employee Salaries & Bulk Increments, 5-Stage Payroll Pipeline, Loans & Salary Advances, 4-Gate Exit Clearance & Final Settlement, Fuel Management, Employee Self-Service (`/my-hr`), and 14 HR Reports + Consolidated Group Rollup.
- **Procurement & Store Management:** Executive Procurement Dashboard, Demand/Purchase Requisitions (HOD → Procurement + Multi-PR Merge), Competing Vendor Quotations with L1 Lowest-Bid Matrix & One-Click Award → PO, 3-Way Match (`PO → GRN → Vendor Invoice [PPV] → Payment`) + Official FPDFs, Purchase Returns (Vendor Debit Notes), Store Material Issuances & Returns + Gate Passes, and 12 Procurement Reports.
- **Sales, Receivables & CRM:** Executive Sales Dashboard, Customer Quotations, Sales Orders & Non-Priced Delivery Challans, Partial/Full Invoice Conversion, Sales Returns & Customer Credit Notes (AR Credit / Cash / Bank Refund with Restock vs Damaged control), Customer Ledgers, and 10 Sales Reports.
- **Immutable Double-Entry Accounting & Governance:** Hierarchical COA (`1000`–`6000`), integer minor-unit zero-sum invariant, 6 DB immutability triggers, SHA-256 tamper-evident hash chain, Fiscal Years & Period Locking, Finance Executive Dashboard, Statutory Financial Statements (`Trial Balance`, `Income Statement`, `Balance Sheet`, `Direct Cash Flow` + official FPDFs & CSVs + Journal Voucher PDFs), 5 Controlled Sub-Ledgers (`AR`, `AP`, `GRNI`, `Employee Loans`, `Net Salary`), Bank & Cash Reconciliation, and Unified Admin Activity & Audit Logs.
- **Modern Enterprise UX:** Flagship ERP entry portal, custom SVG/ICO favicon, collapsible multi-level white/dark sidebar (6 Executive Dashboards on top), full Light & Dark Mode parity, standardized readable typography (`≥12px`), and cascading dropdowns across modules.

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

# Optional: populate end-to-end demo records across Procurement, Sales & Bank Reconciliation
php artisan db:seed --class=EnterpriseDemoSeeder --force
php artisan erp:reconcile-ledger
```

Build frontend assets & run the isolated test suite (SQLite `:memory:`):

```bash
npm install
npm run build
php artisan test
```

> **Note:** Do not run `php artisan config:cache` locally before running `php artisan test`. `tests/TestCase.php` enforces a hard safety guard against cached configs or non-SQLite test connections to protect your live MySQL database.

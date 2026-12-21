# Enterprise Accounts, Financial Statements & Governance Suite — Plan

> **Last Updated:** December 21, 2026  
> **Foundation:** Built strictly on top of our immutable double-entry General Ledger (`transactions`, `ledger_entries`, `chart_of_accounts`, `fiscal_periods`, 6 DB immutability triggers, SHA-256 tamper-evident hash chain, and `LedgerReconciliationService`).

---

## 2 Testable Delivery Chunks

### [x] Chunk A1 — Finance Executive Dashboard, Statutory Financial Statements & Sub-Ledger Control Center (`DONE`)
- **Finance Executive Dashboard (`/accounting/dashboard`):**
  - 6 clickable KPIs (Cash & Bank Liquidity, Total Assets, Net Profit YTD, Open AR Receivables, Open AP & GRNI Payables, SHA-256 GL Integrity Health), Balance Sheet Equation Check, Direct Cash Flow Summary, Sub-Ledger Control Exposure, and Recent GL Vouchers.
- **Statutory Financial Statements Suite (`/accounting/statements`):**
  - Interactive **Trial Balance**, **Income Statement (P&L)**, **Balance Sheet**, and **Direct Cash Flow Statement** (Operating / Investing / Financing reconciling Opening Cash + Net Change === Closing Cash).
  - Official **FPDF Statutory PDFs** for all 4 financial statements + **Official Journal Voucher PDF** for any posted GL transaction, plus print view and formula-safe CSV export.
- **Sub-Ledger & Reconciliation Control Center (`/accounting/subledgers`):**
  - 1:1 Control Account vs Party Sub-Ledger explorer across **Customer AR (`AR_CONTROL`)**, **Vendor AP (`AP_CONTROL`)**, **GRNI Clearing (`GRNI_CLEARING`)**, **Employee Loans (`EMPLOYEE_LOANS_RECEIVABLE`)**, and **Net Salary Payable (`NET_SALARY_PAYABLE`)** with party-level running ledger drill-down and live SHA-256 Hash Chain / Zero-Sum Audit panel.

### [x] Chunk A2 — Bank Reconciliation & Admin Activity Audit Logs (`DONE`)
- **Migration:** `2026_12_21_001600_create_bank_reconciliations_and_activity_logs_tables.php` (`bank_reconciliations`, `bank_reconciliation_items` with unique `ledger_entry_id` protection preserving GL immutability, and `system_activity_logs`).
- **Bank & Cash Reconciliation (`/accounting/bank-reconciliation`):** Match GL Bank/Cash entries against external bank statements without mutating `ledger_entries`, live Book-to-Bank bridge variance, strict zero-difference (`difference_minor === 0`) finalization guard, reconciliation history, and official FPDF **Bank & Cash Reconciliation Statement PDF**.
- **Enterprise Activity & Audit Logs (`/admin/activity-logs`):** Unified chronological audit feed aggregating explicit `system_activity_logs` + immutable GL journals/reversals, Procurement, Sales, and HRMS/Payroll activity with module/user/date/search filters and formula-safe CSV export.
- **Tests:** `tests/Feature/BankReconciliationAndActivityLogsTest.php` (1/1 passing, 27 assertions).

---

> **Enterprise Accounts, Financial Statements & Governance Suite Status:** **2 of 2 Chunks DONE (100% Complete)**.

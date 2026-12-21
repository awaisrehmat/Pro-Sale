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

### [ ] Chunk A2 — Bank Reconciliation & Admin Activity Audit Logs (`NEXT`)
- **Bank & Cash Reconciliation (`/accounting/bank-reconciliation`):** Match GL Bank/Cash ledger entries against external bank statements, track cleared vs uncleared deposits/cheques, compute Book-to-Bank bridge variance, and finalize monthly reconciliation snapshots.
- **Enterprise Activity & Audit Logs (`/admin/activity-logs`):** Unified searchable audit trail across GL postings, reversals, fiscal period locks, HR/Payroll approvals, Procurement & Sales documents, and user administration.

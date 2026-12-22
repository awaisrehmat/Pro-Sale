# ERP v2.0 — Infra-Level Architecture & Implementation Blueprint

**System:** Pro-Sale Multi-Company ERP (Laravel 13 / PHP 8.3+ / MySQL 8.4 InnoDB / Vue 3)  
**Status:** Architectural Decisions Locked — Ready for Phase 1–5 Execution

---

## 1. Locked Architectural Decision Records (ADRs)

| ADR | Decision | Rationale |
| :--- | :--- | :--- |
| **ADR-001: Unified Operational Scope** | **Full Unified Upgrade** — Wire all existing Pro-Sale modules (`purchases`, `sales`, `expenses`, `payments`, `stock_adjustments`, `financial_years`) into `AccountingPostingService`, AND add 3-Way Procurement (`purchase_orders` → `receiving_orders` → `vendor_invoices`) + HR/Payroll Loans (`employees`, `employee_loans`, `payroll_runs`). | Guarantees 100% of financial and inventory state changes hit one double-entry GL with zero shadow books. |
| **ADR-002: Migration CLI Mode** | **Dual-Mode `erp:migrate-v2-ledger`** — Supports `--source=prosale-v1` (backfills Pro-Sale v1 operational tables) AND `--source=legacy-db` (reads an optional `legacy_mysql` connection containing `PurchaseOrder`, `ReceivingOrder`, `Documents`, `transactions`, `Ledger_Entries`). | Works cleanly both for in-place Pro-Sale upgrades and external legacy ERP cutovers. |
| **ADR-003: Physical Table Naming** | **Lowercase `snake_case`** (`chart_of_accounts`, `fiscal_periods`, `posting_rules`, `posting_rule_lines`, `transactions`, `ledger_entries`). | Prevents Linux MySQL `lower_case_table_names=0` casing failures while preserving `legacy_transaction_id`, `legacy_entry_id`, and `legacy_account_code` columns for traceability. |
| **ADR-004: Monetary Representation** | **Canonical `BIGINT UNSIGNED` minor units** (`debit_minor`, `credit_minor`, `total_debit_minor`, `total_credit_minor`; 100 minor units = 1.00 major unit) paired with an immutable `Money` Value Object (`int` + `BCMath`). | Eliminates IEEE-754 float drift across PHP, MySQL, and SQLite; exact integer `SUM()` at 10M+ rows; supports up to ~92 quadrillion major units. |

---

## 2. Infrastructure & Database Engineering Design

### 2.1 MySQL 8.4 Engine, Isolation & Deadlock-Prevention Protocol

1. **InnoDB Configuration Requirements (Production MySQL):**
   - `sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'`
   - `transaction_isolation = 'READ-COMMITTED'` (avoids InnoDB next-key gap locks on `document_number_sequences`, `fiscal_periods`, and `ledger_entries` while preserving explicit `SELECT ... FOR UPDATE` row locks).
   - `binlog_format = 'ROW'` (required for PITR and deterministic trigger replication).
2. **Strict Lock Acquisition Order DAG (Deadlock Prevention):**
   Every write transaction acquires locks in this exact order:
   1. `fiscal_periods` row (`lockForUpdate()`)
   2. Operational parent document(s) in ascending ID order (`purchase_orders` → `receiving_orders` → `vendor_invoices`; `products` sorted by `ksort`)
   3. Party row if balance-checked (`suppliers` / `customers` / `employees`)
   4. `document_number_sequences` row (`Numbers::next('JV', $postingDate)`)
   5. `company_ledger_chains` row (`company_id PK` — O(1) hash-chain cursor lock avoiding tail-index contention)
3. **Pure Append-Only Immutability (Zero `UPDATE`s on Ledger Tables):**
   - `transactions` has no mutable `status` column; reversal state is defined by the existence of a child row with `reversal_of_transaction_id = original.id` (`UNIQUE(reversal_of_transaction_id)` prevents concurrent double-reversals).
   - MySQL (`SIGNAL SQLSTATE '45000'`) and SQLite (`RAISE(ABORT, ...)`) `BEFORE UPDATE` & `BEFORE DELETE` triggers unconditionally block every mutation on `transactions` and `ledger_entries`.
   - `BEFORE INSERT` trigger on `transactions` enforces `fiscal_periods.status <> 'LOCKED'` and `total_debit_minor = total_credit_minor AND total_debit_minor > 0`.
4. **Idempotency with Payload-Conflict Detection:**
   - `UNIQUE(company_id, idempotency_key)` + `payload_hash` (SHA-256 of normalized lines/date/event).
   - Same key + same hash → returns existing `Transaction` idempotently.
   - Same key + different hash → throws `IdempotencyConflictException` (HTTP 409).

---

## 3. Complete Schema Definitions

### 3.1 `chart_of_accounts`
- `id`, `company_id`, `parent_id` (`FK -> chart_of_accounts.id NULL`, `restrictOnDelete`)
- `account_code` (`VARCHAR(32)`, `UNIQUE(company_id, account_code)`)
- `name` (`VARCHAR(150)`), `description` (`VARCHAR(255) NULL`)
- `account_class` (`ASSET`, `LIABILITY`, `EQUITY`, `REVENUE`, `COGS`, `EXPENSE`)
- `normal_balance` (`DEBIT`, `CREDIT`), `level` (`1`–`4`), `path` (`VARCHAR(255)` indexed materialized path)
- `is_postable` (`BOOLEAN`), `is_control_account` (`BOOLEAN`), `required_subledger_type` (`VENDOR` | `CUSTOMER` | `EMPLOYEE` | `BANK` | `NULL`)
- `system_tag` (`VARCHAR(60) NULL`, `UNIQUE(company_id, system_tag)`), `legacy_account_code` (`VARCHAR(64) NULL`), `is_active` (`BOOLEAN`), `timestamps`

### 3.2 `fiscal_periods`
- `id`, `company_id`, `financial_year_id` (`FK -> financial_years.id`)
- `year` (`SMALLINT`), `month` (`TINYINT`), `start_date` (`DATE`), `end_date` (`DATE`)
- `status` (`OPEN` | `SOFT_CLOSED` | `LOCKED`), `soft_closed_by`, `soft_closed_at`, `locked_by`, `locked_at`, `timestamps`
- `UNIQUE(company_id, year, month)`, `INDEX(company_id, start_date, end_date, status)`

### 3.3 `posting_rules` & `posting_rule_lines`
- `posting_rules`: `id`, `company_id`, `rule_code` (`UNIQUE(company_id, rule_code)`), `event_type`, `name`, `description`, `version`, `is_active`, `timestamps`
- `posting_rule_lines`: `id`, `company_id`, `posting_rule_id`, `line_order`, `entry_type` (`D` | `C`), `account_system_tag`, `account_id`, `amount_key`, `subledger_type`, `subledger_key`, `is_optional`, `memo_template`, `timestamps`

### 3.4 `company_ledger_chains`, `transactions`, & `ledger_entries`
- `company_ledger_chains`: `company_id` (`PK`), `last_transaction_id`, `last_entry_hash`, `sequence_no`, `updated_at`
- `transactions`: `id`, `company_id`, `financial_year_id`, `fiscal_period_id`, `journal_number` (`UNIQUE(company_id, journal_number)`), `posting_date`, `event_type`, `posting_channel`, `idempotency_key` (`UNIQUE(company_id, idempotency_key)`), `payload_hash`, `source_document_type`, `source_document_id`, `reversal_of_transaction_id` (`UNIQUE`), `currency_code`, `total_debit_minor`, `total_credit_minor`, `description`, `reversal_reason`, `created_by`, `approved_by`, `audit_snapshot` (`JSON`), `prev_hash`, `entry_hash`, `legacy_transaction_id`, `posted_at`, `created_at`
- `ledger_entries`: `id`, `company_id`, `transaction_id`, `fiscal_period_id`, `line_no`, `posting_date`, `account_id`, `entry_type` (`D` | `C`), `debit_minor`, `credit_minor`, `subledger_type`, `subledger_id`, `memo`, `legacy_entry_id`, `created_at`

### 3.5 Operational Tables (3-Way Procurement & HR/Payroll Loans)
- `purchase_orders` & `purchase_order_items` (commitment-only, non-posting)
- `receiving_orders` & `receiving_order_items` (`DR INVENTORY_ASSET` / `CR GRNI_CLEARING (VENDOR)`)
- `vendor_invoices` & `vendor_invoice_items` (`DR GRNI_CLEARING (VENDOR)` + `DR/CR PURCHASE_PRICE_VARIANCE` / `CR AP_CONTROL (VENDOR)`)
- `employees`, `employee_loans`, `payroll_runs`, `payroll_items` (`DR EMPLOYEE_LOANS_RECEIVABLE` / `CR BANK|CASH`; `DR SALARIES_EXPENSE` / `CR EMPLOYEE_LOANS_RECEIVABLE` + `CR NET_SALARY_PAYABLE`)

---

## 4. Operational Event → GL Posting Matrix

| Event | Debit (`D`) | Credit (`C`) | Sub-Ledger |
| :--- | :--- | :--- | :--- |
| **PO Approved** | *(Non-posting commitment)* | *(Non-posting commitment)* | — |
| **Goods Receipt Posted** | `INVENTORY_ASSET` (`qty * po_cost`) | `GRNI_CLEARING` (`qty * po_cost`) | `VENDOR:supplier_id` on GRNI |
| **Vendor Invoice Verified** | `GRNI_CLEARING` (`grni_matched`) + `PPV` (if invoice > GRN) | `AP_CONTROL` (`invoice_total`) + `PPV` (if invoice < GRN) | `VENDOR:supplier_id` on GRNI & AP |
| **Vendor Payment** | `AP_CONTROL` (`amount`) | `CASH_MAIN` / `BANK_MAIN` / `CARD_CLEARING` | `VENDOR:supplier_id` on AP |
| **Sales Invoice Posted** | `AR_CONTROL` (`grand_total`) + `SALES_DISCOUNT` + `COGS_EXPENSE` | `SALES_REVENUE` (`subtotal`) + `TAX_PAYABLE` + `INVENTORY_ASSET` | `CUSTOMER:customer_id` on AR |
| **Customer Receipt** | `CASH_MAIN` / `BANK_MAIN` / `CARD_CLEARING` | `AR_CONTROL` (`amount`) | `CUSTOMER:customer_id` on AR |
| **Operating Expense** | Mapped `6xxx` Expense Account | `CASH_MAIN` / `BANK_MAIN` / `CARD_CLEARING` | — |
| **Stock Adjustment (+ / -)** | `+`: `INVENTORY_ASSET` / `-`: `INVENTORY_ADJUSTMENT` | `+`: `INVENTORY_ADJUSTMENT` / `-`: `INVENTORY_ASSET` | — |
| **Employee Loan Disbursed** | `EMPLOYEE_LOANS_RECEIVABLE` (`principal`) | `CASH_MAIN` / `BANK_MAIN` | `EMPLOYEE:employee_id` |
| **Payroll w/ Loan Deduction** | `SALARIES_EXPENSE` (`gross`) | `EMPLOYEE_LOANS_RECEIVABLE` (`deduction`) + `NET_SALARY_PAYABLE` (`net`) | `EMPLOYEE:employee_id` |
| **Any Reversal / Void** | Mirrored lines via `reverseTransaction()` | Mirrored lines via `reverseTransaction()` | Same sub-ledger keys |

---

## 5. Execution Milestones

1. **Milestone 1:** Migrations + MySQL/SQLite immutability & fiscal-lock triggers + `ChartOfAccountsSeeder` & `PostingRulesSeeder`.
2. **Milestone 2:** `app/Domain/Accounting` core (`Money`, `JournalEntryBuilder`, `AccountingPostingService`, `PostingRuleEngine`, `LedgerWriteGuard`, Observers, Exceptions, `FiscalPeriodService`).
3. **Milestone 3:** 3-Way Procurement & HR/Payroll services/models + synchronous event listeners + wiring existing Pro-Sale v1 services (`PurchaseService`, `SaleService`, `PaymentService`, `ExpenseService`, `StockService`).
4. **Milestone 4:** `FinancialStatementService` (Trial Balance, GL, P&L, Balance Sheet, 1:1 Sub-Ledger & GRNI Reconciliation), API Controllers & Routes, RBAC permissions, and dual-mode Artisan CLIs (`erp:migrate-v2-ledger`, `erp:reconcile-ledger`).
5. **Milestone 5:** Full PHPUnit test suite (`AccountingEngineTest`, `ThreeWayProcurementTest`, `SalesAndPayrollGlTest`, `LegacyLedgerMigrationTest`, plus all 29 existing tests) verified on SQLite and live MySQL 8.4.

# Enterprise ERP — Complete System Schema-Level ERD

> **Generated From:** Live MySQL 8.4 (`prosale`) `information_schema`  
> **Schema Footprint:** **118 Tables** (107 Domain Tables + 11 Laravel/Sanctum/Spatie System Tables) · **415 Foreign Key Constraints** · **6 Immutability Database Triggers**

---

## 1. Master Cross-Domain Backbone ERD

Shows how every operational domain links to multi-company tenancy (`companies`), fiscal timelines (`financial_years` / `fiscal_periods`), and the central immutable double-entry General Ledger (`transactions` → `ledger_entries`).

```mermaid
erDiagram
    groups ||--o{ companies : "owns"
    companies ||--o{ financial_years : "operates_in"
    financial_years ||--o{ fiscal_periods : "divides_into_12"
    companies ||--o{ chart_of_accounts : "defines"
    companies ||--|| company_ledger_chains : "sha256_head"

    fiscal_periods ||--o{ transactions : "gates_posting"
    transactions ||--o{ ledger_entries : "zero_sum_lines"
    chart_of_accounts ||--o{ ledger_entries : "posts_to"
    transactions ||--o| transactions : "reversal_of"

    %% Operational Modules Posting Into Immutable GL (transactions)
    purchases }o--o| transactions : "gl_transaction_id"
    receiving_orders }o--o| transactions : "gl_transaction_id"
    vendor_invoices }o--o| transactions : "gl_transaction_id"
    purchase_returns }o--o| transactions : "gl_and_reversal_tx"
    material_issuances }o--o| transactions : "gl_and_reversal_tx"
    material_issuance_returns }o--o| transactions : "gl_and_reversal_tx"
    stock_adjustments }o--o| transactions : "gl_transaction_id"

    sales }o--o| transactions : "gl_transaction_id"
    sales_returns }o--o| transactions : "gl_and_reversal_tx"
    payments }o--o| transactions : "gl_transaction_id"
    expenses }o--o| transactions : "gl_transaction_id"

    fixed_assets }o--o| transactions : "acquisition_and_disposal_tx"
    fixed_asset_depreciation_runs }o--o| transactions : "gl_transaction_id"
    projects ||--o{ project_entries : "allocates"
    project_entries }o--o| transactions : "gl_transaction_id"
    project_milestones }o--o| transactions : "billing_gl_tx"

    payroll_runs }o--o| transactions : "accrual_and_payout_tx"
    payroll_items }o--o| transactions : "held_release_tx"
    employee_loans }o--o| transactions : "disbursement_tx"
    employee_loan_repayments }o--o| transactions : "repayment_tx"
    hr_final_settlements }o--o| transactions : "accrual_and_payout_tx"
    hr_fuel_bills }o--o| transactions : "reimbursement_tx"
```

---

## 2. Platform, Multi-Tenancy, Fiscal Years & RBAC

```mermaid
erDiagram
    groups {
        bigint id PK
        string code UK
        string name
        boolean is_active
    }
    companies {
        bigint id PK
        bigint group_id FK
        string code UK
        string name
        boolean is_active
    }
    users {
        bigint id PK
        bigint group_id FK
        string name
        string email UK
        boolean is_group_admin
        boolean is_active
    }
    company_user {
        bigint company_id FK
        bigint user_id FK
    }
    roles {
        bigint id PK
        string name
        string guard_name
    }
    permissions {
        bigint id PK
        string name
        string guard_name
    }
    role_has_permissions {
        bigint permission_id FK
        bigint role_id FK
    }
    financial_years {
        bigint id PK
        bigint company_id FK
        string name
        date start_date
        date end_date
        string status
        bigint closed_by FK
    }
    fiscal_periods {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        int year
        int month
        string status
        bigint soft_closed_by FK
        bigint locked_by FK
    }
    financial_year_party_balances {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        string party_type
        bigint party_id
        decimal opening_balance
    }
    financial_year_stock_balances {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        bigint product_id FK
        decimal opening_quantity
        decimal opening_unit_cost
    }
    financial_year_account_balances {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        string account_key
        decimal opening_balance
    }
    settings {
        bigint id PK
        bigint company_id FK
        string key
        text value
    }
    document_number_sequences {
        bigint id PK
        bigint company_id FK
        string document_code
        string period
        int last_number
    }
    system_activity_logs {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        string module
        string action
        string subject_type
        bigint subject_id
        json metadata
    }

    groups ||--o{ companies : "has"
    groups ||--o{ users : "belongs_to"
    companies ||--o{ company_user : "grants_access"
    users ||--o{ company_user : "assigned_to"
    roles ||--o{ role_has_permissions : "grants"
    permissions ||--o{ role_has_permissions : "in"
    companies ||--o{ financial_years : "has"
    financial_years ||--o{ fiscal_periods : "contains"
    financial_years ||--o{ financial_year_party_balances : "snapshots"
    financial_years ||--o{ financial_year_stock_balances : "snapshots"
    financial_years ||--o{ financial_year_account_balances : "snapshots"
    companies ||--o{ settings : "configures"
    companies ||--o{ document_number_sequences : "locks_sequences"
    companies ||--o{ system_activity_logs : "audits"
    users ||--o{ system_activity_logs : "performed_by"
```

---

## 3. Immutable General Ledger, Bank Recon, Fixed Assets, Projects & Expenses

```mermaid
erDiagram
    chart_of_accounts {
        bigint id PK
        bigint company_id FK
        bigint parent_id FK
        string account_code UK
        string name
        string account_class
        string normal_balance
        boolean is_postable
        boolean is_control_account
        string system_tag
        string required_subledger_type
    }
    posting_rules {
        bigint id PK
        bigint company_id FK
        string rule_code UK
        string event_type
        boolean is_active
    }
    posting_rule_lines {
        bigint id PK
        bigint posting_rule_id FK
        bigint account_id FK
        string entry_type
        string amount_key
        string subledger_type
    }
    transactions {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        bigint fiscal_period_id FK
        string journal_number UK
        string event_type
        date posting_date
        string idempotency_key UK
        bigint total_debit_minor
        bigint total_credit_minor
        bigint reversal_of_transaction_id FK
        string entry_hash
        string prev_hash
    }
    ledger_entries {
        bigint id PK
        bigint company_id FK
        bigint transaction_id FK
        bigint account_id FK
        bigint fiscal_period_id FK
        string entry_type
        bigint debit_minor
        bigint credit_minor
        string subledger_type
        bigint subledger_id
    }
    company_ledger_chains {
        bigint company_id PK
        bigint last_transaction_id
        string last_hash
        bigint transaction_count
    }
    bank_reconciliations {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        bigint account_id FK
        string reconciliation_number UK
        date statement_date
        bigint statement_closing_minor
        bigint difference_minor
        string status
    }
    bank_reconciliation_items {
        bigint id PK
        bigint bank_reconciliation_id FK
        bigint ledger_entry_id FK
        bigint cleared_by FK
    }
    fixed_assets {
        bigint id PK
        bigint company_id FK
        string asset_code UK
        bigint department_id FK
        bigint location_id FK
        bigint custodian_employee_id FK
        bigint supplier_id FK
        bigint acquisition_cost_minor
        bigint accumulated_depreciation_minor
        bigint net_book_value_minor
        bigint acquisition_gl_transaction_id FK
        bigint disposal_gl_transaction_id FK
        string status
    }
    fixed_asset_depreciation_runs {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        string run_number UK
        int period_year
        int period_month
        bigint total_depreciation_minor
        bigint gl_transaction_id FK
        string status
    }
    fixed_asset_depreciation_lines {
        bigint id PK
        bigint depreciation_run_id FK
        bigint fixed_asset_id FK
        bigint depreciation_minor
        bigint closing_nbv_minor
    }
    projects {
        bigint id PK
        bigint company_id FK
        string project_code UK
        bigint customer_id FK
        bigint department_id FK
        bigint location_id FK
        bigint manager_employee_id FK
        bigint contract_value_minor
        bigint budget_cost_minor
        bigint actual_revenue_minor
        bigint actual_cost_minor
        string status
    }
    project_milestones {
        bigint id PK
        bigint project_id FK
        string title
        int weight_percent
        bigint billing_amount_minor
        bigint gl_transaction_id FK
        string status
    }
    project_entries {
        bigint id PK
        bigint project_id FK
        bigint financial_year_id FK
        string entry_type
        bigint amount_minor
        bigint supplier_id FK
        bigint employee_id FK
        bigint gl_transaction_id FK
        string status
    }
    expense_categories {
        bigint id PK
        bigint company_id FK
        bigint account_id FK
        string name
    }
    expenses {
        bigint id PK
        bigint company_id FK
        bigint financial_year_id FK
        bigint expense_category_id FK
        decimal amount
        bigint gl_transaction_id FK
        string status
    }

    chart_of_accounts ||--o{ chart_of_accounts : "parent_hierarchy"
    posting_rules ||--o{ posting_rule_lines : "defines"
    chart_of_accounts ||--o{ posting_rule_lines : "targets"
    transactions ||--o{ ledger_entries : "contains"
    chart_of_accounts ||--o{ ledger_entries : "records"
    transactions ||--o| transactions : "reverses"
    chart_of_accounts ||--o{ bank_reconciliations : "reconciles"
    bank_reconciliations ||--o{ bank_reconciliation_items : "clears"
    ledger_entries ||--o| bank_reconciliation_items : "matched_once"
    fixed_assets ||--o{ fixed_asset_depreciation_lines : "depreciates"
    fixed_asset_depreciation_runs ||--o{ fixed_asset_depreciation_lines : "batches"
    fixed_asset_depreciation_runs }o--o| transactions : "gl_tx"
    fixed_assets }o--o| transactions : "acq_and_disp_tx"
    projects ||--o{ project_milestones : "tracks"
    projects ||--o{ project_entries : "records"
    project_entries }o--o| transactions : "gl_tx"
    project_milestones }o--o| transactions : "billed_gl_tx"
    chart_of_accounts ||--o{ expense_categories : "maps_to"
    expense_categories ||--o{ expenses : "categorizes"
    expenses }o--o| transactions : "gl_tx"
```

---

## 4. Procurement, 3-Way Match & Store Inventory

```mermaid
erDiagram
    suppliers {
        bigint id PK
        bigint company_id FK
        string name
        decimal opening_balance
    }
    product_categories {
        bigint id PK
        bigint company_id FK
        string name
    }
    product_subcategories {
        bigint id PK
        bigint product_category_id FK
        string name
    }
    units_of_measurement {
        bigint id PK
        bigint company_id FK
        string symbol
    }
    products {
        bigint id PK
        bigint company_id FK
        bigint product_category_id FK
        bigint product_subcategory_id FK
        bigint unit_of_measurement_id FK
        string sku UK
        decimal current_stock
        decimal average_cost
    }
    purchase_requisitions {
        bigint id PK
        bigint financial_year_id FK
        string requisition_number UK
        bigint department_id FK
        bigint requested_by_employee_id FK
        bigint merged_into_requisition_id FK
        string status
    }
    purchase_requisition_items {
        bigint id PK
        bigint purchase_requisition_id FK
        bigint product_id FK
        decimal requested_qty
    }
    vendor_quotations {
        bigint id PK
        bigint purchase_requisition_id FK
        bigint supplier_id FK
        bigint awarded_purchase_order_id FK
        string quotation_number UK
        string status
    }
    vendor_quotation_items {
        bigint id PK
        bigint vendor_quotation_id FK
        bigint purchase_requisition_item_id FK
        bigint product_id FK
        bigint unit_price_minor
    }
    purchase_orders {
        bigint id PK
        bigint financial_year_id FK
        bigint supplier_id FK
        bigint purchase_requisition_id FK
        bigint vendor_quotation_id FK
        string po_number UK
        string status
    }
    purchase_order_items {
        bigint id PK
        bigint purchase_order_id FK
        bigint product_id FK
        decimal ordered_qty
        decimal received_qty
    }
    receiving_orders {
        bigint id PK
        bigint financial_year_id FK
        bigint purchase_order_id FK
        bigint supplier_id FK
        string grn_number UK
        bigint gl_transaction_id FK
        string status
    }
    receiving_order_items {
        bigint id PK
        bigint receiving_order_id FK
        bigint purchase_order_item_id FK
        bigint product_id FK
        decimal received_qty
        decimal invoiced_qty
        decimal returned_qty
    }
    vendor_invoices {
        bigint id PK
        bigint financial_year_id FK
        bigint receiving_order_id FK
        bigint supplier_id FK
        string document_number UK
        bigint variance_minor
        bigint grand_total_minor
        bigint paid_minor
        bigint due_minor
        bigint gl_transaction_id FK
    }
    vendor_invoice_items {
        bigint id PK
        bigint vendor_invoice_id FK
        bigint receiving_order_item_id FK
        bigint product_id FK
        decimal invoiced_qty
    }
    purchase_returns {
        bigint id PK
        bigint supplier_id FK
        bigint receiving_order_id FK
        bigint vendor_invoice_id FK
        string return_number UK
        bigint gl_transaction_id FK
        bigint reversal_transaction_id FK
    }
    purchase_return_items {
        bigint id PK
        bigint purchase_return_id FK
        bigint receiving_order_item_id FK
        bigint vendor_invoice_item_id FK
        bigint product_id FK
        decimal returned_qty
    }
    purchases {
        bigint id PK
        bigint financial_year_id FK
        bigint supplier_id FK
        string purchase_number UK
        decimal grand_total
        decimal paid_amount
        decimal due_amount
        bigint gl_transaction_id FK
    }
    purchase_items {
        bigint id PK
        bigint purchase_id FK
        bigint product_id FK
        decimal quantity
        decimal unit_price
    }
    material_issuances {
        bigint id PK
        bigint financial_year_id FK
        bigint purchase_requisition_id FK
        bigint department_id FK
        bigint employee_id FK
        string issuance_number UK
        bigint gl_transaction_id FK
    }
    material_issuance_items {
        bigint id PK
        bigint material_issuance_id FK
        bigint product_id FK
        decimal issued_qty
    }
    material_issuance_returns {
        bigint id PK
        bigint material_issuance_id FK
        string return_number UK
        bigint gl_transaction_id FK
    }
    material_issuance_return_items {
        bigint id PK
        bigint material_issuance_return_id FK
        bigint product_id FK
        decimal returned_qty
    }
    stock_movements {
        bigint id PK
        bigint financial_year_id FK
        bigint product_id FK
        string movement_type
        string reference_type
        bigint reference_id
        decimal quantity_in
        decimal quantity_out
    }
    stock_adjustments {
        bigint id PK
        bigint financial_year_id FK
        bigint product_id FK
        string adjustment_type
        decimal quantity
        bigint gl_transaction_id FK
    }

    product_categories ||--o{ product_subcategories : "has"
    product_categories ||--o{ products : "classifies"
    product_subcategories ||--o{ products : "sub_classifies"
    units_of_measurement ||--o{ products : "measures"

    purchase_requisitions ||--o{ purchase_requisition_items : "lines"
    purchase_requisitions ||--o{ purchase_requisitions : "merges_into"
    purchase_requisitions ||--o{ vendor_quotations : "solicits"
    suppliers ||--o{ vendor_quotations : "submits"
    vendor_quotations ||--o{ vendor_quotation_items : "quotes"
    purchase_requisition_items ||--o{ vendor_quotation_items : "priced_by"

    purchase_requisitions ||--o{ purchase_orders : "sources"
    vendor_quotations ||--o| purchase_orders : "awards"
    suppliers ||--o{ purchase_orders : "receives_po"
    purchase_orders ||--o{ purchase_order_items : "lines"

    purchase_orders ||--o{ receiving_orders : "fulfilled_by_grn"
    receiving_orders ||--o{ receiving_order_items : "lines"
    purchase_order_items ||--o{ receiving_order_items : "receives"

    receiving_orders ||--o{ vendor_invoices : "3way_matched_by"
    vendor_invoices ||--o{ vendor_invoice_items : "lines"
    receiving_order_items ||--o{ vendor_invoice_items : "billed_by"

    receiving_orders ||--o{ purchase_returns : "grn_return"
    vendor_invoices ||--o{ purchase_returns : "invoice_return"
    purchase_returns ||--o{ purchase_return_items : "lines"

    suppliers ||--o{ purchases : "direct_purchase"
    purchases ||--o{ purchase_items : "lines"

    purchase_requisitions ||--o{ material_issuances : "store_issue"
    material_issuances ||--o{ material_issuance_items : "lines"
    material_issuances ||--o{ material_issuance_returns : "unused_returns"
    material_issuance_returns ||--o{ material_issuance_return_items : "lines"

    products ||--o{ stock_movements : "ledger"
    products ||--o{ stock_adjustments : "adjusts"
```

---

## 5. Sales, Receivables, CRM & Vouchers

```mermaid
erDiagram
    customers {
        bigint id PK
        bigint company_id FK
        string name
        boolean is_walk_in
        decimal opening_balance
    }
    sales_quotations {
        bigint id PK
        bigint financial_year_id FK
        bigint customer_id FK
        bigint salesperson_employee_id FK
        string quotation_number UK
        bigint grand_total_minor
        string status
    }
    sales_quotation_items {
        bigint id PK
        bigint sales_quotation_id FK
        bigint product_id FK
        decimal quantity
        bigint unit_price_minor
    }
    sales_orders {
        bigint id PK
        bigint financial_year_id FK
        bigint customer_id FK
        bigint sales_quotation_id FK
        bigint salesperson_employee_id FK
        string order_number UK
        bigint grand_total_minor
        string status
    }
    sales_order_items {
        bigint id PK
        bigint sales_order_id FK
        bigint product_id FK
        decimal ordered_qty
        decimal invoiced_qty
    }
    sales {
        bigint id PK
        bigint financial_year_id FK
        bigint customer_id FK
        bigint sales_order_id FK
        bigint sales_quotation_id FK
        string sale_number UK
        decimal grand_total
        decimal paid_amount
        decimal returned_amount
        decimal due_amount
        bigint gl_transaction_id FK
        string status
    }
    sale_items {
        bigint id PK
        bigint sale_id FK
        bigint product_id FK
        decimal quantity
        decimal returned_qty
        decimal unit_cost
    }
    sales_returns {
        bigint id PK
        bigint financial_year_id FK
        bigint sale_id FK
        bigint customer_id FK
        string return_number UK
        string refund_mode
        bigint total_credit_minor
        bigint gl_transaction_id FK
        bigint reversal_transaction_id FK
        string status
    }
    sales_return_items {
        bigint id PK
        bigint sales_return_id FK
        bigint sale_item_id FK
        bigint product_id FK
        decimal returned_qty
        boolean restock
    }
    payments {
        bigint id PK
        bigint financial_year_id FK
        string payment_number UK
        string payment_type
        bigint supplier_id FK
        bigint customer_id FK
        bigint purchase_id FK
        bigint sale_id FK
        bigint expense_id FK
        decimal amount
        boolean is_reversed
        bigint gl_transaction_id FK
    }

    customers ||--o{ sales_quotations : "receives"
    sales_quotations ||--o{ sales_quotation_items : "lines"
    sales_quotations ||--o| sales_orders : "converts_to"
    customers ||--o{ sales_orders : "places"
    sales_orders ||--o{ sales_order_items : "lines"
    sales_orders ||--o{ sales : "invoiced_as"
    sales_quotations ||--o| sales : "direct_invoice"
    customers ||--o{ sales : "billed"
    sales ||--o{ sale_items : "lines"
    sales ||--o{ sales_returns : "credited_by"
    sales_returns ||--o{ sales_return_items : "lines"
    sale_items ||--o{ sales_return_items : "returns"
    customers ||--o{ payments : "receipt_voucher"
    sales ||--o{ payments : "settles"
```

---

## 6. HRMS, Recruitment ATS, Attendance, Leaves, Discipline & Exit

```mermaid
erDiagram
    hr_departments {
        bigint id PK
        bigint parent_id FK
        bigint hod_employee_id FK
        string code
        string name
    }
    hr_designations {
        bigint id PK
        bigint department_id FK
        string title
    }
    hr_locations {
        bigint id PK
        string code
        string name
    }
    hr_shifts {
        bigint id PK
        string name
        time start_time
        time end_time
    }
    employees {
        bigint id PK
        bigint user_id FK
        bigint department_id FK
        bigint designation_id FK
        bigint location_id FK
        bigint shift_id FK
        bigint reporting_manager_id FK
        string employee_code UK
        string status
        bigint base_salary_minor
    }
    hr_employee_documents {
        bigint id PK
        bigint employee_id FK
        string document_type
        date expiry_date
    }
    hr_employee_qualifications {
        bigint id PK
        bigint employee_id FK
        string degree
    }
    hr_employee_experiences {
        bigint id PK
        bigint employee_id FK
        string organization
    }
    hr_employee_status_logs {
        bigint id PK
        bigint employee_id FK
        string from_status
        string to_status
    }
    hr_job_openings {
        bigint id PK
        bigint department_id FK
        bigint designation_id FK
        bigint location_id FK
        bigint hiring_manager_id FK
        string job_code UK
        string status
    }
    hr_candidates {
        bigint id PK
        bigint job_opening_id FK
        bigint hired_employee_id FK
        string candidate_code UK
        string stage
    }
    hr_interviews {
        bigint id PK
        bigint job_opening_id FK
        bigint candidate_id FK
        bigint interviewer_employee_id FK
        int round_no
        string result
    }
    hr_rosters {
        bigint id PK
        bigint default_shift_id FK
        string name
    }
    hr_roster_enrollments {
        bigint id PK
        bigint roster_id FK
        bigint employee_id FK
        date effective_from
    }
    hr_biometric_devices {
        bigint id PK
        bigint location_id FK
        string protocol
        string base_url
    }
    hr_attendance_punches {
        bigint id PK
        bigint employee_id FK
        bigint device_id FK
        datetime punch_time
    }
    hr_attendance_records {
        bigint id PK
        bigint employee_id FK
        bigint shift_id FK
        bigint roster_id FK
        date attendance_date
        string status
        int overtime_approved_minutes
    }
    hr_grace_periods {
        bigint id PK
        bigint employee_id FK
        int year
        int month
        int remaining_minutes
    }
    hr_time_adjustments {
        bigint id PK
        bigint employee_id FK
        date attendance_date
        string status
    }
    hr_leave_types {
        bigint id PK
        string code
        boolean is_paid
        decimal annual_quota_days
    }
    hr_leave_balances {
        bigint id PK
        bigint employee_id FK
        bigint leave_type_id FK
        int year
        decimal remaining_days
    }
    hr_leave_requests {
        bigint id PK
        bigint employee_id FK
        bigint leave_type_id FK
        string request_number UK
        date from_date
        date to_date
        string status
    }
    hr_warning_reasons {
        bigint id PK
        string title
    }
    hr_employee_warnings {
        bigint id PK
        bigint employee_id FK
        bigint warning_reason_id FK
        bigint payroll_adjustment_id FK
        string warning_level
    }
    hr_evaluation_templates {
        bigint id PK
        bigint department_id FK
        string title
    }
    hr_performance_evaluations {
        bigint id PK
        bigint employee_id FK
        bigint reviewer_employee_id FK
        bigint template_id FK
        decimal final_score
    }
    hr_final_settlements {
        bigint id PK
        bigint employee_id FK
        bigint payroll_session_id FK
        string settlement_number UK
        bigint net_payable_minor
        bigint gl_transaction_id FK
        bigint payment_gl_transaction_id FK
        string status
    }
    hr_exit_clearances {
        bigint id PK
        bigint final_settlement_id FK
        string department_gate
        string status
    }

    hr_departments ||--o{ hr_departments : "parent"
    hr_departments ||--o{ hr_designations : "contains"
    hr_departments ||--o{ employees : "employs"
    hr_designations ||--o{ employees : "titles"
    hr_locations ||--o{ employees : "stations"
    hr_shifts ||--o{ employees : "default_shift"
    employees ||--o{ employees : "reports_to"

    employees ||--o{ hr_employee_documents : "vault"
    employees ||--o{ hr_employee_qualifications : "education"
    employees ||--o{ hr_employee_experiences : "history"
    employees ||--o{ hr_employee_status_logs : "lifecycle"

    hr_departments ||--o{ hr_job_openings : "opens"
    hr_job_openings ||--o{ hr_candidates : "applicants"
    hr_candidates ||--o{ hr_interviews : "rounds"
    hr_candidates }o--o| employees : "onboards_as"

    hr_shifts ||--o{ hr_rosters : "schedules"
    hr_rosters ||--o{ hr_roster_enrollments : "assigns"
    employees ||--o{ hr_roster_enrollments : "enrolled_in"
    hr_locations ||--o{ hr_biometric_devices : "hosts"
    hr_biometric_devices ||--o{ hr_attendance_punches : "captures"
    employees ||--o{ hr_attendance_punches : "punches"
    employees ||--o{ hr_attendance_records : "daily_log"
    employees ||--o{ hr_grace_periods : "grace_bank"
    employees ||--o{ hr_time_adjustments : "requests"

    hr_leave_types ||--o{ hr_leave_balances : "quotas"
    employees ||--o{ hr_leave_balances : "holds"
    hr_leave_types ||--o{ hr_leave_requests : "typed"
    employees ||--o{ hr_leave_requests : "applies"

    hr_warning_reasons ||--o{ hr_employee_warnings : "reason"
    employees ||--o{ hr_employee_warnings : "issued"
    hr_evaluation_templates ||--o{ hr_performance_evaluations : "uses"
    employees ||--o{ hr_performance_evaluations : "appraised"

    employees ||--o{ hr_final_settlements : "exits"
    hr_final_settlements ||--o{ hr_exit_clearances : "4_gate_clearance"
```

---

## 7. 5-Stage Payroll, Salary Revisions, Employee Loans & Fuel Management

```mermaid
erDiagram
    payroll_sessions {
        bigint id PK
        bigint financial_year_id FK
        string session_code UK
        int period_year
        int period_month
        date start_date
        date end_date
        string deduction_method
        string status
    }
    payroll_runs {
        bigint id PK
        bigint financial_year_id FK
        bigint payroll_session_id FK
        string run_number UK
        string stage
        string status
        bigint total_gross_minor
        bigint total_net_payable_minor
        bigint gl_transaction_id FK
        bigint payment_gl_transaction_id FK
    }
    payroll_items {
        bigint id PK
        bigint payroll_run_id FK
        bigint employee_id FK
        bigint employee_loan_id FK
        bigint gross_salary_minor
        bigint loan_deduction_minor
        bigint tax_deduction_minor
        bigint net_salary_minor
        string payout_status
        bigint release_gl_transaction_id FK
    }
    hr_payroll_adjustments {
        bigint id PK
        bigint payroll_session_id FK
        bigint employee_id FK
        bigint applied_payroll_run_id FK
        string direction
        string category
        bigint amount_minor
        string status
    }
    hr_salary_revisions {
        bigint id PK
        bigint payroll_session_id FK
        bigint employee_id FK
        string revision_number UK
        bigint previous_base_minor
        bigint new_base_minor
        string status
    }
    employee_loans {
        bigint id PK
        bigint financial_year_id FK
        bigint payroll_session_id FK
        bigint employee_id FK
        string loan_number UK
        string loan_type
        string repayment_mode
        bigint principal_minor
        bigint remaining_minor
        bigint gl_transaction_id FK
        string status
    }
    employee_loan_repayments {
        bigint id PK
        bigint employee_loan_id FK
        bigint payroll_session_id FK
        bigint payroll_run_id FK
        bigint payroll_item_id FK
        string source
        bigint amount_minor
        bigint gl_transaction_id FK
    }
    hr_fuel_rates {
        bigint id PK
        string fuel_type
        bigint rate_per_liter_minor
        date effective_date
    }
    hr_fuel_allowances {
        bigint id PK
        bigint employee_id FK
        string fuel_type
        decimal monthly_liters
        string status
    }
    hr_fuel_bills {
        bigint id PK
        bigint employee_id FK
        bigint fuel_allowance_id FK
        bigint payroll_session_id FK
        bigint payroll_adjustment_id FK
        string bill_number UK
        bigint total_amount_minor
        bigint gl_transaction_id FK
        string status
    }
    hr_tax_slabs {
        bigint id PK
        string fiscal_year_label
        bigint min_annual_minor
        bigint max_annual_minor
        decimal rate_percent
    }

    payroll_sessions ||--o{ payroll_runs : "groups"
    payroll_runs ||--o{ payroll_items : "employee_lines"
    payroll_sessions ||--o{ hr_payroll_adjustments : "scoped_components"
    payroll_runs ||--o{ hr_payroll_adjustments : "applied_in"
    payroll_sessions ||--o{ hr_salary_revisions : "recorded_in"
    payroll_sessions ||--o{ employee_loans : "disbursed_in"
    employee_loans ||--o{ employee_loan_repayments : "recovered_by"
    payroll_runs ||--o{ employee_loan_repayments : "payroll_deduction"
    payroll_items ||--o| employee_loan_repayments : "item_link"
    employee_loans ||--o{ payroll_items : "deducted_on"
    hr_fuel_allowances ||--o{ hr_fuel_bills : "claimed_against"
    payroll_sessions ||--o{ hr_fuel_bills : "settled_in"
    hr_payroll_adjustments ||--o| hr_fuel_bills : "payroll_sync"
```

---

## 8. Complete GL Integration Linkage Matrix (Every Operational Table → `transactions`)

| Domain | Operational Table | Foreign Key Column(s) → `transactions.id` | Automated GL Event(s) |
|---|---|---|---|
| **Procurement** | `purchases` | `gl_transaction_id` | `DIRECT_PURCHASE_POSTED` (DR Inventory / CR AP Control) |
| **Procurement** | `receiving_orders` | `gl_transaction_id` | `GOODS_RECEIPT_POSTED` (DR Inventory / CR GRNI Clearing) |
| **Procurement** | `vendor_invoices` | `gl_transaction_id` | `VENDOR_INVOICE_VERIFIED` (DR GRNI ± PPV / CR AP Control) |
| **Procurement** | `purchase_returns` | `gl_transaction_id`, `reversal_transaction_id` | `PROC_PURCHASE_RETURN_GRN` / `INVOICE` + Mirror Reversal |
| **Inventory** | `material_issuances` | `gl_transaction_id`, `reversal_transaction_id` | `STORE_MATERIAL_ISSUANCE` (DR Operating Exp / CR Inventory) |
| **Inventory** | `material_issuance_returns` | `gl_transaction_id`, `reversal_transaction_id` | `STORE_MATERIAL_ISSUANCE_RETURN` (DR Inventory / CR OpEx) |
| **Inventory** | `stock_adjustments` | `gl_transaction_id` | `OPENING_STOCK_POSTED` / `STOCK_ADJUST_IN` / `STOCK_ADJUST_OUT` |
| **Sales** | `sales` | `gl_transaction_id` | `SALE_INVOICE_POSTED` (DR AR + COGS / CR Revenue + Tax + Inv) |
| **Sales** | `sales_returns` | `gl_transaction_id`, `reversal_transaction_id` | `SALES_RETURN_CREDIT_NOTE` (DR Revenue + Tax + Inv / CR AR/Cash + COGS) |
| **Treasury** | `payments` | `gl_transaction_id` | `VENDOR_PAYMENT_POSTED` / `CUSTOMER_RECEIPT_POSTED` |
| **Expenses** | `expenses` | `gl_transaction_id` | `EXPENSE_POSTED` (DR Expense Account / CR Cash/Bank) |
| **Fixed Assets** | `fixed_assets` | `acquisition_gl_transaction_id`, `disposal_gl_transaction_id` | `FIXED_ASSET_CAPITALIZED` / `FIXED_ASSET_DISPOSED` (IFRS Gain/Loss) |
| **Fixed Assets** | `fixed_asset_depreciation_runs` | `gl_transaction_id` | `FIXED_ASSET_DEPRECIATION` (DR Dep. Expense / CR Accum. Dep.) |
| **Projects** | `project_entries` | `gl_transaction_id` | `PROJECT_COST_POSTED` / `PROJECT_REVENUE_POSTED` |
| **Projects** | `project_milestones` | `gl_transaction_id` | Milestone Billing (`DR AR/Bank/Cash / CR Sales Revenue`) |
| **Payroll** | `payroll_runs` | `gl_transaction_id`, `payment_gl_transaction_id` | `PAYROLL_POSTED` (Accrual) / `PAYROLL_PAID` (Bank/Cash Split) |
| **Payroll** | `payroll_items` | `release_gl_transaction_id` | Held Salary Release (`DR Net Salary Payable / CR Bank/Cash`) |
| **Payroll** | `employee_loans` | `gl_transaction_id` | `EMPLOYEE_LOAN_DISBURSED` (DR Loans Rec. / CR Bank/Cash) |
| **Payroll** | `employee_loan_repayments` | `gl_transaction_id` | `EMPLOYEE_LOAN_MANUAL_REPAYMENT` / Payroll Deduction Link |
| **HRMS Exit** | `hr_final_settlements` | `gl_transaction_id`, `payment_gl_transaction_id` | `FINAL_SETTLEMENT_ACCRUAL` / `FINAL_SETTLEMENT_PAID` |
| **HRMS Fuel** | `hr_fuel_bills` | `gl_transaction_id` | Direct Bank/Cash Fuel Reimbursement (or Payroll Adjustment Sync) |
| **Period Close** | `financial_years` | `source_document_type='financial_year'` | `YEAR_END_CLOSING` (Closes P&L into `RETAINED_EARNINGS`) |

---

## 9. Database-Level Immutability & Integrity Guardrails

- **6 Active MySQL Triggers** enforcing ledger immutability at the database engine layer:
  - `transactions_validate_insert` (`BEFORE INSERT`), `transactions_prevent_update` (`BEFORE UPDATE`), `transactions_prevent_delete` (`BEFORE DELETE`)
  - `ledger_entries_validate_insert` (`BEFORE INSERT`), `ledger_entries_prevent_update` (`BEFORE UPDATE`), `ledger_entries_prevent_delete` (`BEFORE DELETE`)
- **Tenant Isolation:** 83/87 domain Eloquent models enforce `BelongsToCompany` (`company_id` FK + fail-closed `CompanyScope`).
- **Bank Reconciliation Immutability:** `bank_reconciliation_items.ledger_entry_id` has a unique constraint matching external statements without ever mutating `ledger_entries`.

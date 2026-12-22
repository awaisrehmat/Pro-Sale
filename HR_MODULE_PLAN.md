# Enterprise HR & Payroll Module — Architecture & Live Delivery Tracker

> **Last Updated:** December 21, 2026  
> **Completed Chunks:** 6 of 6 — **ALL HRMS & PAYROLL CHUNKS COMPLETE** (Foundation + Attendance/Rosters + Leave Management + Warnings & Evaluations + Enterprise Payroll + Exit Clearance & Final Settlement + HR & Payroll Reports Hub)

Complete commercial-grade Human Resources & Payroll Suite integrated with the immutable double-entry General Ledger, automated progressive FBR tax slabs, attendance-to-payroll engine, 5-stage payroll approval pipeline, FPDF official documents, Employee Self-Service, Light/Dark mode, and cascading dropdowns throughout.

---

## Delivery Status Overview

### [x] Chunk 1 — HR Foundation, Org Structure, Compliance & 360° Employee Profiles (`DONE`)
- **Migration:** `2026_12_10_000100_create_hr_foundation_and_employee_profile_tables.php`
- **Master Configurations (`/hr/settings`):** Departments (with HOD), Designations (linked to Dept), Locations, Shifts & Grace Rules, Holidays, Leave Types, Warning Reasons, Progressive Tax Slabs, ZKTeco BioTime Devices.
- **Employee 360° Profile (`/hr/employees`, `/hr/employees/:id`):** 6 clickable status KPIs, collapsible Advanced Filters (`Dept → Designation` & `Dept → Manager` cascading), Profile Health bars, CSV export, sticky 2-column 360° dossier (photo upload, tenure/health tiles, qualifications, work experience, document expiry vault, attendance & leave tabs, status timeline, FPDF Employment Certificate).
- **Executive HR Dashboard (`/hr`) & Org Chart (`/hr/org-chart`):** Attendance Pulse, Compliance Center SVG Radial Gauge (0–100%) + CNIC/Contract/License expiry watchlists, 12-month Workforce Movement, Employment Status Donut, recursive Org Tree.
- **Employee Self-Service (`/my-hr`):** Personal profile, attendance logs, leave applications, time adjustments, and PDF payslip downloads.
- **Tests:** `tests/Feature/HrFoundationTest.php` (5/5 passing).

---

### [x] Chunk 2 — Attendance, Scheduling, Shift Rosters, BioTime & Overtime (`DONE`)
- **Migration:** `2026_12_15_000200_create_hr_attendance_and_roster_tables.php`
- **Engine (`AttendanceEngineService`):** Schedule resolution (`Roster → Default Shift → Exempt`), Approved-Leave Conflict Guard, monthly grace-minute bank (`hr_grace_periods`), CSV punch import with sample download, ZKTeco BioTime JWT sync with automatic 401 token refresh, 2-stage Manager → HR Time Adjustments (recalculates attendance record), and Overtime Approvals.
- **UI (`/hr/attendance`, `/hr/rosters`):** 4 query-synced tabs, 8 clickable status tiles (`P/L/LE/A/H/WO/E/HD`) + stacked bar, 3-level `Dept → Designation → Employee` cascading filters, Mon–Sun Roster matrix + 3-tab Bulk Enrollment Studio.
- **Tests:** `tests/Feature/HrAttendanceAndRosterTest.php` (4/4 passing).

---

### [x] Chunk 3A — Leave Management (`DONE`)
- **Migration:** `2026_12_16_000400_create_hr_leave_management_tables.php`
- **Engine (`LeaveEngineService`):** Working-day calculation excluding public holidays & roster weekly offs + `0.5` half-day support, Gender Guard (`ML` Female / `PL` Male), Date-Overlap Guard, Carry-Forward cap enforcement, `Pending → HOD → HR` approval workflow that automatically writes `LE` entries into `hr_attendance_records`.
- **UI (`/hr/leaves`, `/hr/leaves?tab=balances`):** 5 KPI cards, cascading filters, Apply Leave modal with live remaining-balance preview, Leave Balances Matrix, Annual Bulk Quota Allocation & Single-Employee Override modals, plus ESS Leave submission (`/my-hr`) and Profile Leave tab.
- **Tests:** `tests/Feature/HrLeaveManagementTest.php` (2/2 passing).

---

### [x] Chunk 4 — Employee Salaries, Increments, 5-Stage Payroll Pipeline, Components, Loans & Automated GL (`DONE`)
- **Migrations:** `2026_12_16_000300_upgrade_payroll_to_enterprise_pipeline.php`, `2026_12_16_000500_create_hr_salary_revisions_table.php`, `2026_12_16_000600_upgrade_employee_loans_for_advances_and_repayments.php`, `2026_12_16_000700_create_payroll_sessions_and_link_records.php`, `2026_12_16_000800_add_session_deduction_method_and_hr_configurations.php`
- **Payroll Processing Sessions & HR Policies (`PayrollSessionService`, `HrConfiguration`, `/payroll/sessions`, `/hr/settings?tab=policies`):**
  - **Strictly one active working session at a time** per company (`PS-YYYY-MM`) — backend & UI block opening or activating a second session until the active session is closed.
  - **Attendance Deduction Method on Session Close (`CloseSessionModal`):** `ALL` (All Employees), `NO` (No Deduction), `ONLY` (Only Selected Employees), `EXCEPT` (Except Selected Exempt Employees) — persisted on the session and enforced automatically in `PayrollService::generateMonthlyRun()`, with optional one-click **"Move Attendance to Payroll (Generate Stage 1 Run & Lock)"**.
  - **Organization HR Policies (`hr_configurations`):** Gratuity start days, Max loan salary multiplier, Max loan installments, Minutes/Late-days per deduction, Default Annual/Sick/Casual leaves, and Default Session Deduction Method.
- **Employee Loans, Salary Advances & Flexible Repayments (`EmployeeLoanService`, `/payroll?tab=loans`):**
  - Supports both **Employee Loans** (`ELN...`) and **Salary Advances** (`ADV...` with target recovery salary month).
  - 3 Repayment Modes: **Salary Deduction** (`SALARY`), **Manual Cash/Bank Only** (`MANUAL` — skipped by payroll), and **Both** (`BOTH` — payroll deduction + voluntary manual payoff anytime).
  - Manual Cash/Bank Repayments post balanced GL entries (`DR Cash/Bank / CR Employee Loans Receivable`), support full/partial payoff and mirror reversals, and combine with payroll deductions in one unified `employee_loan_repayments` ledger.
- **Employee Salaries & Increments (`SalaryRevisionService`, `SalaryIncrementPdfService`, `/payroll/salaries`):**
  - Employee Compensation Directory with cascading `Dept → Desig → Emp` filters, live Per-Day (30-day) & Per-Hour (8-hr) rates, Base + Stipend totals, and Payout Mode (`BANK`/`CASH`).
  - 3-Mode Single Revision Calculator (`Percentage +%`, `Fixed PKR`, `New Base Salary`) with live annual cost impact, optional Bank/Statutory updates, Immediate Apply or `PENDING → Approve/Reject` workflow.
  - Bulk Increment Studio with `dry_run` monthly/annual cost simulation & atomic department/designation/location batch execution (`BULK-YYYY-NNN`).
  - Official FPDF **Salary Revision & Increment Letter** + full Revision History synced into Employee 360° Profile Compensation tab.
- **5-Stage Payroll Engines (`PayrollService`, `TaxCalculatorService`, `EmployeeLoanService`, `PayslipPdfService`):**
  - Strictly mutually-exclusive 5-stage pipeline aligned with commercial enterprise workflows:
    1. **Salary Generation (`GENERATED`):** Shows exclusively generated employee rows with attendance (`T. Days`, `P`, `A`, `Late`, `Ded. Days`, `OT`), inline **Edit Ded/OT** modal (`PUT /api/payroll/items/{id}`), Hold/Ready toggle, and **Proceed for HR Approval →** (`POST /api/payroll/runs/{id}/proceed-hr`) which clears Step 1 and moves staff into Step 2.
    2. **HR Approval (`HR_PENDING`):** Shows exclusively HR-review employees with Hold/Ready controls, **← Back to Generation** (`revert-stage`), and **Proceed to Finance Approval →** (`hr-approve`) which clears Step 2 and moves staff into Step 3.
    3. **Finance Approval (`HR_APPROVED`):** Shows exclusively Finance-review employees with full breakdown (Basic, Att. Ded/OT, Loans/Tax/EOBI/PF/Fines, Allowances/Fuel/Bonus), **Sync Inst., Fines & Allowances** (`sync-adjustments`), and **Proceed for Distribution (Post GL) →** (`finance-approve`) which clears Step 3, deducts loans, posts immutable GL accrual, and moves staff into Step 4.
    4. **Salary Distribution (`FINANCE_APPROVED` / `DISTRIBUTED`):** Features **All / Generate Slips**, **Bank Distribution** (with IBAN & Bank Advice CSV + Bank-only GL disbursement), and **Cash Distribution** (Cash-only GL disbursement) sub-tabs without double-posting GL.
    5. **Pending / Held Salaries (`HELD`):** Grouped by Payroll Session with Remaining Held totals and individual **Release & Pay (GL)** payouts.
  - Pay Components (`hr_payroll_adjustments`): Allowances, Fuel, Welfare, Bonus, Arrears, Fines, EOBI, PF, Other Deductions.
  - Progressive FBR tax slabs, statutory withholdings credited to `TAX_PAYABLE`, employee loan recovery credited to `EMPLOYEE_LOANS_RECEIVABLE`, held items safely skipped on batch payout and individually releasable with GL posting.
  - Server-generated FPDF Monthly Payslip & Bank Transfer Advice CSV.
- **UI (`/payroll/dashboard`, `/payroll/salaries`, `/payroll`):** Executive Payroll Dashboard, Employee Salaries & Increments Studio, interactive 5-stage `PayrollFlowSteps` pipeline with live employee counts, Pay Components tab, Employee Loans tab, cascading dropdowns.
- **Tests:** `tests/Feature/EnterprisePayrollPipelineTest.php` (3/3), `tests/Feature/PayrollSalariesAndIncrementsTest.php` (2/2), `tests/Feature/PayrollLoansGlTest.php` (100% GL reconciled).

---

### [x] Chunk 3B — Disciplinary Warnings & Performance Evaluations (`DONE`)
- **Migration:** `2026_12_21_000900_create_hr_warnings_and_performance_evaluations_tables.php`
- **Disciplinary Warnings (`DisciplineAndEvaluationService`, `HrDisciplinePdfService`, `/hr/warnings`):**
  - Auto-escalating warning sequence (`First Warning → Second Warning → Final / Termination Notice`) with live `escalation-preview` banner and optional manual override.
  - Optional disciplinary fine auto-synced to `hr_payroll_adjustments` (`FINE` / `DEDUCTION`) in the active `PayrollSession`; revoking a warning cancels any unapplied payroll fine.
  - Optional immediate employment termination on `FINAL_TERMINATION` (`TERMINATED` status + `hr_employee_status_logs` audit trail).
  - Official FPDF **Warning Letter PDF**, 360° Employee Profile integration, and ESS (`/my-hr`) acknowledgement workflow.
- **Performance Appraisals (`/hr/evaluations`, `/hr/evaluations?tab=templates`):**
  - Dynamic 100%-weighted KPI Evaluation Template Builder (`TPL-GEN`, `TPL-MGR`, custom department templates).
  - Interactive rating matrix with live weighted `%` score & automatic grade (`OUTSTANDING`, `EXCEEDS_EXPECTATIONS`, `MEETS_EXPECTATIONS`, `NEEDS_IMPROVEMENT`, `UNSATISFACTORY`), HR action recommendations, FPDF **Performance Appraisal Scorecard PDF**, 360° Profile tab, and ESS acknowledgement.
- **Tests:** `tests/Feature/HrDisciplineAndEvaluationTest.php` (2/2 passing).

---

### [x] Chunk 5 — Resignation, Exit Clearance & Final Settlement (`DONE`)
- **Migration:** `2026_12_21_001000_create_hr_final_settlements_and_clearances_tables.php`
- **Exit & Clearance Engine (`FinalSettlementService`, `/hr/final-settlements`):**
  - Resignation / Termination / Contract End / Retirement initiation with notice-period & shortfall calculator (plus optional shortfall waiver).
  - Auto-seeded **4-Department Exit Clearance Checklist** (`HOD`, `IT`, `ADMIN`, `FINANCE`) with unreturned-asset deduction sync; blocks Finance Approval (`422`) until all 4 gates are `CLEARED` or `WAIVED`.
- **Settlement Calculator, Loan Recovery & Split Bank/Cash GL Payout:**
  - Tenure-based Gratuity honoring `hr_configurations.gratuity_start_days` + Unpaid Salary Days + Encashable Leave Balance − Active Loan/Advance FIFO Recovery (`EmployeeLoanRepayment` `SETTLEMENT` rows) − Notice Shortfall − Withholding Tax − Asset Deductions.
  - Posts balanced Accrual GL (`DR SALARIES_EXPENSE / CR TAX_PAYABLE + CR EMPLOYEE_LOANS_RECEIVABLE + CR NET_SALARY_PAYABLE`), transitions employee to `RESIGNED`/`TERMINATED` (`hr_employee_status_logs`), and posts Split Bank + Cash Disbursement GL (`DR NET_SALARY_PAYABLE / CR BANK_MAIN + CR CASH_MAIN`) maintaining 100% `LedgerReconciliationService` health.
  - Official FPDF **Final Settlement & Clearance Statement** and **Experience & Relieving Certificate** (`HrFinalSettlementPdfService`), integrated into 360° Profile and ESS (`/my-hr`).
- **Tests:** `tests/Feature/HrFinalSettlementTest.php` (1/1 passing, 45 assertions).

---

### [x] Chunk 6 — HR & Payroll Reports Hub (`DONE`)
- **Reporting Engine (`HrReportService`, `HrReportController`, `/hr/reports`):**
  - **14 Filterable Executive Reports** across 4 categories (*Workforce*: Employee Directory, New Hires, Attrition & Turnover, Departments & HODs; *Attendance & Governance*: Daily Attendance, Monthly Attendance Payroll Sheet, Absenteeism & Late Exceptions, Discipline & Appraisal Scorecard; *Leaves*: Annual Leave Balances Matrix, Leave Applications Ledger; *Payroll & Disbursement*: Company Salary Sheet, Bank Transfer Advice, Cash Salary Distribution Sheet, Loans & Salary Advances Ledger).
  - Context-aware cascading filters (`Department → Designation → Employee`), live KPI summary strip, print-ready layout (`window.print()`), and server-side **formula-safe CSV export** (UTF-8 BOM + neutralizing Excel formula injection on `=`, `+`, `-`, `@`).
  - **Consolidated Group HR & Payroll Rollup** (`GET /api/hr/reports-consolidated/workforce-payroll`) for Group Admins aggregating active/exited staff, monthly base payroll, loan exposure, and period payroll across all companies in the group.
- **Tests:** `tests/Feature/HrReportsHubTest.php` (1/1 passing, 115 assertions).

---

### [x] Bonus Module — Fuel Management & Vehicle Allowances (`DONE`)
- **Migration:** `2026_12_21_001100_create_hr_fuel_management_tables.php` (`hr_fuel_rates`, `hr_fuel_allowances`, `hr_fuel_bills`)
- **Fuel Workspace (`/hr/fuel`, `/hr/fuel?tab=bills`, `/hr/fuel?tab=rates`):**
  - Live Petrol / Diesel / HOBC market rate strip & rate revision audit history (`FuelManagementService`).
  - Single & Bulk Employee Fuel Entitlements (Liters/month, vehicle registration & model, fuel card #, settlement mode, session usage meter, and idempotent **Sync to Active Payroll Session**).
  - Multi-slip Fuel Bill entry with live quota check (`EXCEEDS QUOTA` badge), FPDF **Fuel Claim & Reimbursement Voucher** (`HrFuelPdfService`), ESS Self-Service `My Fuel` portal, and settlement via **Payroll Session**, **Direct Bank GL**, or **Direct Cash GL**.
- **Tests:** `tests/Feature/HrFuelManagementTest.php` (1/1 passing).

---

### [x] Bonus Module — Recruitment & Applicant Tracking System (`DONE`)
- **Migration:** `2026_12_22_001700_create_hr_recruitment_tables.php` (`hr_job_openings`, `hr_candidates`, `hr_interviews`)
- **ATS Workspace (`/hr/recruitment`, `/hr/recruitment?tab=candidates`, `/hr/recruitment?tab=interviews`):**
  - **Job Openings & Requisitions:** Department/Designation/Location/Hiring Manager links, vacancy fill progress bars (`filled_count / vacancies`), salary bands, closing dates, and auto-`FILLED` status when all vacancies are hired.
  - **Candidates & 3-Round Interview Pipeline (`RecruitmentService`):** Star ratings (1–5), cascading filters including 1st/2nd/3rd interview status filters, structured Round 1 (HR) / Round 2 (Technical/HOD) / Round 3 (Executive) scorecards (Technical, Communication, Culture `/10`), and automatic stage & rating synchronization.
  - **Branded Offer Letter PDF & One-Click Hire Onboarding (`HrRecruitmentPdfService`):** Issue formal Job Offers, print official FPDF **Offer of Employment**, and click **Hire & Onboard** to atomically create the live `Employee`, `HrEmployeeStatusLog`, and `INITIAL` `HrSalaryRevision` inside a DB transaction.
- **Tests:** `tests/Feature/HrRecruitmentTest.php` (1/1 passing, 25 assertions).

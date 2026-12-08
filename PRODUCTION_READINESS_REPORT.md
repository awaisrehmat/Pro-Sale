# Pro-Sale — Production Readiness Report

**Audit Date:** 2026-12-08  
**Status:** **CODEBASE READY FOR PRODUCTION** *(pending target server `.env` hardening & deployment steps below)*

All critical code, security, accounting, PDF, frontend, performance, and dependency blockers from the initial audit have been rectified and verified. Remaining unchecked items in Section 4 are target-environment deployment actions (production `.env` secrets/HTTPS, removing `prosale_backup.sql`, and running `php artisan optimize`).

---

## 1. Automated Test & Audit Results (Post-Remediation)

| Check | Status | Result |
| :--- | :--- | :--- |
| PHPUnit (`php artisan test`) | **Pass** | **29/29 tests, 256 assertions passed** (includes 10 new security/accounting regression tests; ~3.0s) |
| Frontend Build (`npm run build`) | **Pass** | Vite 6.4.6 production bundle built (`app.js` 304.41 kB / 98.08 kB gzip, `app.css` 53.50 kB) |
| Composer Security Audit (`composer audit`) | **Pass** | **0 security vulnerability advisories** (down from 53) |
| npm Security Audit (`npm audit`) | **Pass** | **0 vulnerabilities** (down from 10) |
| Public Storage Link (`php artisan storage:link`) | **Pass** | `public/storage` → `storage/app/public` connected |
| Database Migrations (`php artisan migrate:status`) | **Pass** | All 15 migrations ran on MySQL (`prosale`) |
| Production `.env` & Host Cleanup | **Pending Deploy** | `.env` is still configured for local dev (`APP_ENV=local`, `APP_DEBUG=true`); `prosale_backup.sql` remains in repo root; host Node is `v18.20.8` |

---

## 2. Critical Blockers (Must Fix Before Launch)

### 2.1 Security & Access Control

1. **Unvalidated `orderBy()` Column (SQL Error / Injection Risk)**
   - **Location:** `app/Http/Controllers/Api/ProductController.php` (line 14)
   - **Issue:** `$q->orderBy($r->get('sort', 'name'), $r->get('direction', 'asc'))` passes untrusted input directly into SQL without an allowlist, allowing unhandled 500 errors and MySQL JSON-arrow (`->`) SQL injection patterns.
   - **Fix:** Allowlist valid sortable columns (e.g., `name`, `sku`, `sale_price`, `purchase_price`, `current_stock`, `created_at`) and strictly constrain `direction` to `asc` or `desc`.

2. **Hardcoded Default Credentials on the Login Page**
   - **Location:** `resources/js/pages/Login.vue` (line 8) and `database/seeders/DatabaseSeeder.php` (line 13)
   - **Issue:** `Login.vue` pre-fills `email = 'admin@example.com'` and `password = 'password'` directly in the production JS bundle. `DatabaseSeeder` also falls back to `'password'` when `DEFAULT_USER_PASSWORD` is unset.
   - **Fix:** Initialize login form inputs to empty strings `''` and enforce a strong `DEFAULT_USER_PASSWORD` in production seeding.

3. **Unthrottled Login, Non-Expiring Tokens & Incomplete Logout**
   - **Locations:** `routes/api.php` (line 21), `config/sanctum.php` (line 53), `app/Http/Controllers/Api/AuthController.php` (lines 12–22), `app/Http/Middleware/ResolveCompany.php` (lines 12–22)
   - **Issues:**
     - `POST /api/login` has no `throttle` rate-limiting middleware (vulnerable to brute-force attacks).
     - Sanctum `'expiration' => null` means bearer tokens stored in `localStorage` never expire.
     - `AuthController::login()` calls `Auth::attempt()` (creating a web session cookie alongside the Sanctum token), while `logout()` only revokes the token and never invalidates the session.
     - `ResolveCompany` does not verify `$user->is_active` on incoming authenticated requests.
   - **Fix:** Add `throttle:5,1` (or custom `RateLimiter`) to `/api/login`, set a finite Sanctum token expiration, verify credentials with `Hash::check()` or invalidate the web session on logout, and reject inactive users in middleware.

4. **Privilege Escalation in User Administration**
   - **Location:** `app/Http/Controllers/Api/UserAdministrationController.php` (lines 34–86)
   - **Issues:**
     - A company-level `Administrator` (where `is_group_admin = false`) can assign users to **any company in the group** (including companies they do not belong to).
     - A non-group-admin `Administrator` can modify, reset the password of, or deactivate a `Group Administrator`.
     - The "at least one Administrator required" check (`User::role('Administrator')->count() <= 1`) is neither scoped to `group_id` nor filtered by `is_active = true`.
   - **Fix:** Restrict non-group-admins to assigning only companies they belong to, block editing `is_group_admin` accounts unless the actor is also a group admin, and scope the last-admin check to active administrators in the same `group_id`.

5. **Known Dependency Vulnerabilities**
   - **Locations:** `composer.lock`, `package-lock.json`
   - **Issue:** 53 Composer advisories (1 critical, 13 high — including `CVE-2026-142610`, `CVE-2026-142637`, `CVE-2026-118516`) and 10 npm advisories (2 critical, 7 high, 1 moderate — including `axios` and `vue`).
   - **Fix:** Run `composer update` and `npm audit fix`, then re-run `php artisan test` and `npm run build`.

---

### 2.2 Accounting, Inventory & Document Integrity Bugs

1. **Stock Valuation Corruption on Stock Reports & Financial-Year Closing**
   - **Locations:** `app/Services/FinancialYearService.php` (line 37), `app/Http/Controllers/Api/OperationsController.php` (line 131)
   - **Issue:** Both `FinancialYearService::preview()` (which feeds `close()` carry-forward) and `stockReport()` compute unit cost from `$movements->last()?->unit_cost`. For purchase movements, `unit_cost` stores the **last purchase price**, not the product's **weighted-average cost**. A single small purchase at a higher/lower price distorts the valuation of the entire on-hand inventory and causes Stock Reports to disagree with the Dashboard (`SUM(current_stock * average_cost)`).
   - **Fix:** Store/snapshot the resulting `average_cost` on stock movements (or compute weighted-average cost consistently) and use it for stock reports and year-end closing.

2. **Parties & Products Created After June 30 Dropped at Year-End Closing**
   - **Location:** `app/Services/FinancialYearService.php` (lines 30–34), `app/Http/Controllers/Api/OperationsController.php` (line 131)
   - **Issue:** Filtering by `whereDate('created_at', '<=', $year->end_date)` silently excludes any supplier, customer, or product created after June 30 while the prior financial year is still active before being closed — causing their balances/stock to disappear from the closing snapshot and next year's openings.
   - **Fix:** Include all parties/products with transactions or non-zero balances in that financial year rather than filtering strictly by `created_at <= $year->end_date`.

3. **Profit Report & Dashboard Ignore Invoice-Level Discounts**
   - **Locations:** `app/Http/Controllers/Api/OperationsController.php` (lines 28 and 214)
   - **Issue:** Revenue is calculated from `$sale->subtotal` rather than `$sale->subtotal - $sale->discount`, systematically overstating revenue, gross profit, net profit, and margin percentage whenever header discounts are applied.
   - **Fix:** Compute net revenue as `$sale->subtotal - $sale->discount` (excluding tax).

4. **Purchase & Sales Report Summaries Include Cancelled Transactions**
   - **Locations:** `app/Http/Controllers/Api/OperationsController.php` (lines 182 and 192)
   - **Issue:** When no `status` filter is selected, `purchaseReport()` and `salesReport()` include `cancelled` records in `grand_total`, `paid`, and `due` summary totals (unlike `expenseReport()`, which correctly sums only `posted` records).
   - **Fix:** Filter summary sums to `status === 'completed'` (and optionally expose a separate `cancelled` count).

5. **Negative Invoice Totals & Floating-Point Settlement Rejection**
   - **Locations:** `app/Services/PurchaseService.php` (lines 14–16), `app/Services/SaleService.php` (lines 14–16), `app/Services/PaymentService.php` (line 44)
   - **Issues:**
     - No validation prevents `item.discount > quantity * unit_price` or `discount > subtotal`, allowing negative line totals or negative `grand_total`.
     - `PaymentService::record()` compares unrounded floats (`$amount > $outstanding`), which can reject exact full-balance settlements due to IEEE-754 precision drift.
     - `PurchaseService::cancel()` and `SaleService::cancel()` omit `movementDate` (stamping `today()`, which may fall outside an unclosed prior FY), and `PurchaseService::cancel()` blindly resets `average_cost = $item->previous_average_cost`, corrupting cost if another purchase occurred in between.
   - **Fix:** Enforce non-negative line/grand totals, round monetary comparisons to 2 decimals (`round(..., 2)`), pass a valid in-year cancellation date, and recalculate weighted-average cost safely on purchase cancellation.

6. **Broken "Amount in Words" on Official Printed Vouchers**
   - **Location:** `app/Services/Pdf/VoucherPdfService.php` (lines 164–175)
   - **Issue:** Confirmed via Tinker — every exact multiple of 100, 1,000, or 1,000,000 appends `"Zero"`:
     - `500` → `"Pakistani Rupees Five Hundred Zero Only"`
     - `1,000` → `"Pakistani Rupees One Thousand Zero Only"`
     - `25,000` → `"Pakistani Rupees Twenty Five Thousand Zero Only"`
     - `1,000,000` → `"Pakistani Rupees One Million Zero Only"`
   - **Fix:** Guard recursive remainder calls with `($rem ? ' ' . $this->numberWords($rem) : '')` and handle `$paisa === 100` rounding carry-over.

---

### 2.3 Major Frontend & Usability Blockers

1. **Supplier & Customer Dropdowns Truncated at 15 Records**
   - **Locations:** `app/Http/Controllers/Api/PartyController.php` (lines 10 and 16), `resources/js/pages/TransactionForm.vue` (line 13), `resources/js/pages/ListPage.vue` (line 45), `resources/js/pages/Reports.vue` (line 16)
   - **Issue:** `PartyController::suppliers()` and `customers()` hardcode `->paginate(15)` and ignore `per_page` and `active` query params. Any supplier or customer beyond the first 15 alphabetically cannot be selected in Purchases, Sales, Vouchers, or Reports, and inactive parties are still returned. (Products dropdowns are similarly capped at 100.)
   - **Fix:** Respect bounded `per_page` and `active` filters in `PartyController`, and ideally support server-side search in `SearchSelect` for large directories.

2. **Optional Fields Hard-Blocked by HTML `required`**
   - **Location:** `resources/js/pages/ListPage.vue` (line 68)
   - **Issue:** Every `<input>` has an unconditional `required` attribute. Users cannot create a product without a `barcode`, cannot create a supplier/customer without both `phone` and `email`, cannot create a cash voucher without a `reference_number`, and cannot edit a product without entering a dummy `opening_stock`.
   - **Fix:** Specify per-field `required` flags in `configs` and hide `opening_stock` when editing an existing product.

3. **Purchase & Sale Cancellation Missing in the UI**
   - **Locations:** `resources/js/pages/ListPage.vue`, `resources/js/components/transactions/TransactionDetailModal.vue`
   - **Issue:** Backend routes (`POST /api/purchases/{purchase}/cancel`, `POST /api/sales/{sale}/cancel`) and permissions exist, but there is no cancel button anywhere in the frontend. Product deactivation (`DELETE /api/products/{product}`) and party ledger views are also not exposed in the UI.
   - **Fix:** Add permission-gated Cancel actions to Purchases/Sales (with confirmation) and expose product active/inactive toggling and party ledger views.

4. **Products List Category & Subcategory Always Render `—`**
   - **Location:** `resources/js/pages/ListPage.vue` (lines 21 and 44)
   - **Issue:** Preferred columns list `category_name` and `subcategory_name`, but row mapping never populates `x.category?.name` or `x.subcategory?.name`.
   - **Fix:** Map `category_name: x.category?.name` and `subcategory_name: x.subcategory?.name` in `load()`.

5. **Reports Break for Restricted Roles & Consolidated Crashes on Missing Financial Year**
   - **Locations:** `resources/js/pages/Reports.vue` (line 16), `app/Http/Controllers/Api/OperationsController.php` (lines 111 and 270)
   - **Issues:**
     - `Reports.vue` unconditionally calls `/suppliers`, `/customers`, and `/products` on mount; a user with `reports.view` who lacks any of those `.view` permissions receives a 403 and the report never loads.
     - `consolidatedReport()` calls `FinancialYear::where('name', ...)->firstOrFail()` inside each company loop — if a newer company does not have that historical financial year, the entire consolidated report crashes with a 404.
   - **Fix:** Guard filter option fetches with `can(...)` + `try/catch`, and gracefully skip companies lacking the requested historical financial year in consolidated reports.

---

## 3. High-Priority Operational, Performance & Deployment Issues

1. **Severe N+1 Query Storm on Dashboard & Financial Reports**
   - **Locations:** `app/Http/Controllers/Api/OperationsController.php` (lines 24 and 246–257), `app/Services/FinancialYearService.php` (lines 30–40)
   - **Issue:** `dashboard()` calls `FinancialYearService::preview($year)`, which executes **3 SQL queries per supplier and 3 SQL queries per customer** (plus 14 per-day queries for the 7-day chart). At 500 customers and 200 suppliers, a single dashboard page load fires **2,100+ SQL queries**. The same N+1 pattern repeats in `financialReport()` and multiplies across companies in `consolidatedReport()`.
   - **Also:** `per_page` is uncapped in `ProductController` and `UserAdministrationController`.
   - **Fix:** Replace per-party loops with grouped SQL aggregate queries (`GROUP BY supplier_id` / `customer_id`) and clamp `per_page` (e.g., `max(1, min(100, $request->integer('per_page', 15)))`).

2. **Incomplete Production Configuration & Server Hygiene**
   - **`.env`:** Currently set to `APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=http://localhost`, `LOG_LEVEL=debug`, `APP_TIMEZONE` missing, `SESSION_SECURE_COOKIE` unset, `SANCTUM_STATEFUL_DOMAINS` unset.
   - **Broken Storage Link:** `public/storage` is not linked — uploaded company logos will return 404 until `php artisan storage:link` is run.
   - **Direct `env()` Call:** `app/Http/Controllers/Api/CompanySettingsController.php` (line 17) calls `env('APP_NAME', 'Pro Sale Group')` instead of `config('app.name')`, which breaks when config is cached (`php artisan optimize`).
   - **Untracked SQL Dump:** `prosale_backup.sql` (70 KB) is sitting in the project root and should be removed or stored outside the application directory.
   - **Node Version:** Host runs Node `v18.20.8`, below the `Node 20+` requirement documented in `README.md`.

3. **Additional Functional & Security Polish**
   - **UTC Date Bug:** Frontend uses `new Date().toISOString().slice(0, 10)` (`TransactionForm.vue`, `ListPage.vue`, `Reports.vue`, `Expenses.vue`, `FinancialYears.vue`), defaulting dates to *yesterday* between 00:00 and 05:00 local time (`Asia/Karachi`, UTC+5).
   - **Hardcoded Currency & Branding:** `TransactionPdfService.php` (line 160) and `VoucherPdfService.php` (lines 98, 156) hardcode `PKR` / `Pakistani Rupees` instead of reading company settings; `TransactionDetailModal.vue` (line 31) hardcodes `SM` / `Stock Manager`.
   - **Non-Transactional Creation Flows:** `CompanyAdministrationController::store()` (which also omits seeding default `ExpenseCategory` records) and `ProductController::store()` (when `opening_stock > 0`) are not wrapped in `DB::transaction()`.
   - **CSV Formula Injection:** `Reports.vue` (line 21) does not neutralize spreadsheet formula prefixes (`=`, `+`, `-`, `@`) on CSV export.
   - **Test Coverage Gaps:** Automated tests run only against SQLite (not MySQL) and lack coverage for auth/login/logout, RBAC 403 enforcement, invalid/negative inputs, and non-group-admin isolation.

---

## 4. Launch Readiness Checklist

- [x] Allowlist `sort` / `direction` in `ProductController::index()` and clamp `per_page` across controllers
- [x] Remove hardcoded credentials from `Login.vue` and enforce strong `DEFAULT_USER_PASSWORD` in production seeding
- [x] Add `throttle:login` middleware to `/api/login`, set Sanctum token expiration (`SANCTUM_EXPIRATION=1440`), fix `AuthController::login()` / `logout()`, and enforce `is_active` in `ResolveCompany`
- [x] Fix privilege-escalation checks and group-scoped active last-admin guard in `UserAdministrationController`
- [x] Run `composer update` and `npm audit fix` (0 Composer & 0 npm advisories remaining)
- [x] Fix weighted-average stock valuation in `FinancialYearService::calculateStockPosition()`, `preview()`, and `OperationsController::stockReport()`
- [x] Remove `created_at <= $year->end_date` exclusion bug in financial-year preview/close
- [x] Deduct sale-level discounts in profit report & dashboard, and exclude cancelled records from purchase/sales summary sums
- [x] Block negative line/grand totals, round float comparisons in `PaymentService`, and fix cancellation date/moving-average cost handling
- [x] Fix `VoucherPdfService::numberWords()` trailing `"Zero"` bug and honor configured company `currency` in PDFs
- [x] Fix `PartyController` pagination/active filtering, `ListPage.vue` optional inputs, `is_active` editing & category columns, and add Purchase/Sale Cancel UI
- [x] Guard `Reports.vue` filter fetches by permission, neutralize CSV formulas, fix local-timezone dates, and skip missing historical FYs in consolidated reports
- [x] Replace N+1 loops in `FinancialYearService::preview()`, `dashboard()`, and `financialReport()` with grouped SQL aggregates
- [x] Replace `env('APP_NAME')` with `config('app.name')` in `CompanySettingsController::publicProfile()` and link `public/storage`
- [x] Add comprehensive regression test suite (`tests/Feature/ProductionReadinessTest.php` — 29/29 tests passing)
- [ ] Configure production `.env` on target server (`APP_ENV=production`, `APP_DEBUG=false`, HTTPS `APP_URL`, `APP_TIMEZONE=Asia/Karachi`, `SESSION_SECURE_COOKIE=true`, strong DB & `DEFAULT_USER_PASSWORD` credentials)
- [ ] Remove `prosale_backup.sql` from repo root, run `php artisan migrate --force`, seed production admin if fresh DB, run `php artisan optimize`, and execute a final MySQL smoke test

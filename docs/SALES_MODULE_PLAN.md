# Enterprise Sales, Receivables & CRM Module — Architecture & Delivery Plan

> **Last Updated:** December 21, 2026  
> **Objective:** Elevate Sales from basic invoicing into a complete, auditable **Order-to-Cash (O2C)** commercial suite integrated atomically with Inventory (weighted-average COGS) and our immutable double-entry General Ledger (`AR Control`, `Sales Revenue`, `Sales Discounts`, `Tax Payable`, `COGS`, `Inventory Asset`).

---

## End-to-End Order-to-Cash Architecture

```mermaid
flowchart LR
    QT["1. Sales Quotation<br/>(Proposal / Estimate)<br/>Validity & Pricing · Zero GL"]
    SO["2. Sales Order<br/>Customer Commitment<br/>Delivery Challan · Zero GL"]
    SI["3. Sales Invoice (O2C)<br/>DR AR Control / CR Revenue + Tax<br/>DR COGS / CR Inventory Asset"]
    RV["4. Customer Receipt<br/>DR Cash/Bank<br/>CR AR Control"]
    SR["Sales Return / Credit Note<br/>DR Revenue + Tax / CR AR<br/>DR Inventory / CR COGS"]

    QT --> SO --> SI --> RV
    QT -. Direct Convert .-> SI
    SI --> SR
```

---

## 3 Testable Delivery Chunks

### [x] Chunk S1 — Sales Executive Dashboard, Sales Quotations & Sales Orders (`DONE`)
- **Migration:** `2026_12_21_001400_create_sales_quotations_and_orders_tables.php`
- **Sales Executive Dashboard (`/sales/dashboard`):**
  - 6 clickable KPI cards (Total Sales Revenue, Gross Profit & Margin %, Open AR Receivables, Active Quotations Value, Open Sales Orders Value, Today / Month Collections), 5-Stage Order-to-Cash Pipeline Funnel, Top Customers by Revenue, Top Selling Products by Margin, and Recent Invoices & Orders.
- **Customer Sales Quotations (`/sales/quotations`):**
  - Create/edit multi-line customer quotes with validity window, per-line & header discounts, tax, salesperson assignment, `DRAFT → SENT → ACCEPTED → CONVERTED / REJECTED / EXPIRED` lifecycle.
  - **One-Click Convert Quotation → Sales Order** OR **Direct Convert → Sales Invoice** (routes atomically through `SaleService` + GL!).
  - Official **FPDF Sales Quotation PDF**.
- **Sales Orders & Delivery Challans (`/sales/orders`):**
  - Multi-line customer commitment orders (`DRAFT → CONFIRMED → PARTIALLY_INVOICED → INVOICED / CANCELLED`) with live stock availability indicators and partial or full **Convert to Sales Invoice** (routes through `SaleService` so stock, COGS, Revenue, Tax, and AR GL post atomically).
  - Official **FPDF Sales Order Confirmation PDF** and **Delivery Challan / Dispatch Note PDF**.

### [x] Chunk S2 — Sales Returns & Customer Credit Notes (`DONE`)
- **Migration:** `2026_12_21_001500_create_sales_returns_tables.php` (`sales_returns`, `sales_return_items`, plus `sales.returned_amount` & `sale_items.returned_qty`).
- **Sales Returns (`/sales/returns`):** Return sold items against posted `Sale` invoices with optional restock toggle (restocks saleable items at exact original invoice `unit_cost`, skips restock for damaged items), balanced double-entry GL Credit Note (`DR SALES_REVENUE + DR TAX_PAYABLE / CR SALES_DISCOUNT + CR AR_CONTROL|CASH_MAIN|BANK_MAIN` + `DR INVENTORY_ASSET / CR COGS_EXPENSE`), `sales.due_amount` & `payment_status` updates, paid-amount guard for direct Cash/Bank refunds, immutable mirror reversals, and official FPDF **Customer Credit Note PDF**.
- **Tests:** `tests/Feature/SalesReturnsCreditNotesTest.php` (1/1 passing, 30 assertions).

### [x] Chunk S3 — Sales & Receivables Executive Reports Hub (`DONE`)
- **10 Executive Reports (`/sales/reports`) across 3 Categories (`SalesReportService`, `SalesReportController`, `SalesReports.vue`):**
  - *Revenue:* Sales Register & Gross Margin, Product Profitability & COGS Analysis, Salesperson Performance Scorecard, Sales Tax / GST Collected Summary.
  - *Receivables:* Customer AR Aging (`Current / 1-30 / 31-60 / 60+ Days`), Customer Revenue & Collection Scorecard, Customer Receipt Collections Register, Sales Returns & Customer Credit Notes Ledger.
  - *Pipeline:* Sales Quotation Conversion Funnel, Open Sales Orders & Pending Dispatch.
- **Exports & Print:** Dynamic per-report filters, executive summary KPIs, `@media print` layout, and server-side **formula-safe CSV export** (UTF-8 BOM + injection neutralization).
- **Tests:** `tests/Feature/SalesReportsHubTest.php` (1/1 passing, 54 assertions).

---

> **Enterprise Sales, Receivables & CRM Suite Status:** **3 of 3 Chunks DONE (100% Complete)**.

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

### [ ] Chunk S2 — Sales Returns & Customer Credit Notes (`NEXT`)
- **Sales Returns (`/sales/returns`):** Return sold items against posted `Sale` invoices with atomic stock restock at original invoice `unit_cost`, balanced GL Credit Note (`DR SALES_REVENUE + DR TAX_PAYABLE / CR AR_CONTROL (CUSTOMER)` and `DR INVENTORY_ASSET / CR COGS_EXPENSE`), `sales.due_amount` adjustment, mirror reversals, and official FPDF **Customer Credit Note PDF**.

### [ ] Chunk S3 — Sales & Receivables Executive Reports Hub (`PLANNED`)
- **10 Executive Reports (`/sales/reports`):** Sales Register & Gross Margin, Customer AR Aging (`Current / 1–30 / 31–60 / 60+`), Product Profitability & COGS, Customer Spend & Collection Scorecard, Quotation Conversion Funnel, Open Sales Orders & Pending Dispatch, Sales Returns / Credit Notes Ledger, Salesperson Performance, Daily Collection Register, and Tax Collected Summary — with print layout and formula-safe CSV export.

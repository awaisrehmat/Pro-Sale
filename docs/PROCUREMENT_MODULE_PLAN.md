# Enterprise Procurement & Inventory Module — Architecture & Delivery Plan

> **Last Updated:** December 21, 2026  
> **Inspired by:** `sag-erp` Procurement & Store Management, elevated with immutable double-entry GL integration (`GRNI Clearing`, `AP Control`, `Purchase Price Variance`), side-by-side L1 comparative bidding, multi-company tenancy, Light/Dark mode parity, cascading filters, and official FPDF documents.

---

## End-to-End Procure-to-Pay Architecture

```mermaid
flowchart LR
    PR["1. Demand / Purchase Requisition<br/>(Goods · Assets · Services)<br/>HOD → Procurement Approval / Merge"]
    QTN["2. Vendor Quotations<br/>& Comparative Matrix<br/>Auto L1 Lowest-Bid Highlight"]
    PO["3. Purchase Order<br/>Commitment Memo<br/>(Zero GL Impact)"]
    GRN["4. Goods Receipt (GRN)<br/>DR Inventory Asset<br/>CR GRNI Clearing"]
    INV["5. Vendor Invoice (3-Way)<br/>DR GRNI + PPV<br/>CR AP Control → Payment"]
    RET["Purchase Return / Debit Note<br/>DR AP or GRNI / CR Inventory"]
    ISS["Store Material Issuance<br/>& Issuance Return<br/>DR Operating Exp / CR Inventory"]

    PR --> QTN --> PO --> GRN --> INV
    GRN --> RET
    PR --> ISS
```

---

## 4 Testable Delivery Chunks

### [x] Chunk P1 — Procurement Executive Dashboard, Demand/Purchase Requisitions & Comparative Vendor Quotations (`DONE`)
- **Migration:** `2026_12_21_001200_create_procurement_requisitions_and_quotations_tables.php`
- **Executive Procurement Dashboard (`/procurement/dashboard`):**
  - 6 clickable KPIs (Open Requisitions, Active Vendor Quotes, Approved Open POs, Open GRNI Clearing Balance, Unpaid Vendor AP Invoices, Low-Stock Reorder Alerts), 5-Stage Procure-to-Pay Pipeline Funnel, Top Suppliers by Spend, Recent Requisitions, and Low-Stock Reorder Watchlist.
- **Demand & Purchase Requisitions (`/procurement/requisitions`):**
  - Supports `GOODS`, `ASSETS`, and `SERVICES` requisitions with cascading `Department → Requester Employee`, Priority (`NORMAL` / `URGENT` / `CRITICAL`), multi-line product/service items with estimated unit costs.
  - Full `DRAFT → SUBMITTED → HOD_APPROVED → APPROVED → CONVERTED` / `REJECTED` workflow, **Merge Multiple Approved Requisitions** into a consolidated requisition, and printable **FPDF Purchase Requisition Slip**.
- **Competing Vendor Quotations & Comparative Statement (`/procurement/quotations`):**
  - Attach multiple supplier quotes per approved requisition (item rates, delivery lead days, payment terms, tax & discount).
  - Automatic **Side-by-Side Comparative Matrix** highlighting the **Lowest Bid (L1)** per item and grand total, **One-Click Award & Convert Winning Quote → Purchase Order**, and printable **FPDF Comparative Quotation Statement**.
- **Tests:** `tests/Feature/ProcurementRequisitionAndQuotationTest.php` (1/1 passing, 41 assertions).

### [x] Chunk P2 — Upgraded 3-Way Match Workspace (`PO → GRN → Vendor Invoice → Payment`) & Official FPDF Documents (`DONE`)
- **Backend & FPDFs (`ProcurementController`, `PurchaseOrderService`, `ProcurementPdfService`):**
  - Direct **Approved Requisition → Purchase Order** conversion (links `purchase_requisition_id` and transitions PR to `CONVERTED`).
  - Supplier, Status, and Search filtering + eager-loaded PR / Quotation / GL Journal references across PO, GRN, and Vendor Invoice listings.
  - Three official FPDF documents: **Official Purchase Order PDF** (`/api/purchase-orders/{id}/pdf`), **Goods Receiving Note / GRN Slip PDF** (`/api/receiving-orders/{id}/pdf`), and **3-Way Match Vendor Invoice Verification PDF** (`/api/vendor-invoices/{id}/pdf`).
- **Modernized 3-Way Workspace (`Procurement.vue`):**
  - Enterprise KPI cards, query-synced tabs (`?tab=po|grn|invoices`), Supplier/Status/Search filters, live line-by-line PPV variance preview, **3-Way Document Inspector modal**, and one-click PDF buttons on every row.
- **Tests:** `tests/Feature/ProcurementRequisitionAndQuotationTest.php` + `tests/Feature/ThreeWayProcurementTest.php` passing.

### [x] Chunk P3 — Purchase Returns (Vendor Debit Notes) & Store Material Issuances / Returns (`DONE`)
- **Migration:** `2026_12_21_001300_create_procurement_returns_and_issuances_tables.php` (`purchase_returns`, `purchase_return_items`, `material_issuances`, `material_issuance_items`, `material_issuance_returns`, `material_issuance_return_items`, plus `receiving_order_items.returned_qty`, `vendor_invoices.returned_minor`, `vendor_invoice_items.returned_qty`).
- **Purchase Returns / Vendor Debit Notes (`/procurement/returns`):**
  - Return damaged/rejected stock against uninvoiced GRNs (`DR GRNI_CLEARING [VENDOR] / CR INVENTORY_ASSET`) or posted Vendor Invoices (`DR AP_CONTROL [VENDOR] / CR INVENTORY_ASSET ± PPV adjustment`), atomically updating stock, GRN/Invoice remaining balances, and preserving 100% `LedgerReconciliationService` health (`grniDelta === 0`).
  - Immutable reversal workflow restoring stock, counters, and mirror GL reversal + FPDF **Vendor Debit Note PDF**.
- **Store Material Issuances & Returns (`/procurement/issuances`):**
  - Issue inventory from store to Departments / Employees (with optional Approved Requisition pre-fill and cascading `Department → Employee`), updating `StockMovement` and posting `DR OPERATING_EXPENSE_DEFAULT / CR INVENTORY_ASSET`.
  - Unused material **Issuance Returns** back to store (`DR INVENTORY_ASSET / CR OPERATING_EXPENSE_DEFAULT`), issuance reversal guards, and official FPDF **Material Issuance Gate Pass** & **Material Return Slip** PDFs.
- **Tests:** `tests/Feature/ProcurementReturnsAndIssuancesTest.php` (2/2 passing, 51 assertions).

### [x] Chunk P4 — Procurement & Inventory Reports Hub (`DONE`)
- **12 Executive Reports (`/procurement/reports`) across 4 Categories (`ProcurementReportService`, `ProcurementReportController`, `ProcurementReports.vue`):**
  - *Sourcing:* Demand & Purchase Requisition Tracking, Vendor Quotations & L1 Bid Log, Supplier Spend & Procurement Scorecard.
  - *Purchasing:* Purchase Order Register, Pending PO Deliveries & Backorders, Goods Receipts (GRN) & Open GRNI Aging (`0-30 / 31-60 / 60+` buckets).
  - *Payables:* Vendor Invoices & Unpaid AP Aging, Purchase Price Variance (PPV) Analysis, Purchase Returns & Vendor Debit Notes Ledger.
  - *Inventory:* Store Material Issuances & Consumption, Store Material Issuance Returns, Inventory Valuation & Low-Stock Reorder Sheet.
- **Exports & Print:** Dynamic per-report filters, executive summary KPI strip, `@media print` clean print layout, and server-side **formula-safe CSV export** (UTF-8 BOM + spreadsheet injection neutralization).
- **Tests:** `tests/Feature/ProcurementReportsHubTest.php` (1/1 passing, 71 assertions).

---

> **Procurement & Store Management Suite Status:** **4 of 4 Chunks DONE (100% Complete)**.

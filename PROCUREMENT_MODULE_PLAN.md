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

### [ ] Chunk P3 — Purchase Returns (Vendor Debit Notes) & Store Material Issuances / Returns (`NEXT`)
- **Purchase Returns (`/procurement/returns`):** Return damaged/excess stock against posted GRNs or Vendor Invoices with atomic inventory reversal, balanced Vendor Debit Note GL posting (`DR AP_CONTROL` or `DR GRNI_CLEARING` / `CR INVENTORY_ASSET`), 100% `LedgerReconciliationService` health, and FPDF Debit Note PDF.
- **Material Issuances & Returns (`/procurement/issuances`):** Departmental/employee store issuance (`DR OPERATING_EXPENSE / CR INVENTORY_ASSET` + `StockMovement`), Issuance Returns back to store, and FPDF Gate Pass / Return Slip.

### [ ] Chunk P4 — Procurement & Inventory Reports Hub (`PLANNED`)
- **12+ Executive Reports (`/procurement/reports`):** Demand Tracking, Comparative Quotations Log, Purchase Order Register & Pending Deliveries, GRN & Open GRNI Aging, Purchase Returns Ledger, Vendor Balances & Unpaid AP Aging, Material Issuances & Returns, Inventory Valuation & Low-Stock Reorder Sheet — with print layout and formula-safe CSV export.

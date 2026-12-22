<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService};
use App\Domain\Accounting\ValueObjects\Money;
use App\Http\Controllers\Controller;
use App\Models\{Customer, FinancialYearPartyBalance, FixedAsset, ProjectEntry, SalesReturn, Supplier, VendorInvoice};
use App\Services\FinancialYearService;
use App\Tenancy\FinancialYearContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PartyController extends Controller
{
    public function suppliers(Request $r)
    {
        $perPage = max(1, min(500, $r->integer('per_page', 15)));

        return $this->ok(
            Supplier::query()
                ->when($r->search, fn ($q, $s) => $q->where(fn ($x) => $x->where('name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%")))
                ->when($r->has('active'), fn ($q) => $q->where('is_active', $r->boolean('active')))
                ->orderBy('name')
                ->paginate($perPage)
        );
    }

    public function storeSupplier(Request $r)
    {
        $data = $r->validate($this->supplierRules());
        $supplier = DB::transaction(function () use ($data, $r) {
            $year = app(FinancialYearService::class)->lockActive();
            $party = Supplier::create($data);
            $opening = round((float) $party->opening_balance, 2);
            $this->syncOpening('supplier', $party->id, $opening);
            if ($opening > 0) {
                $this->postOpeningBalanceDelta('supplier', $party->id, $party->name, $opening, $year->start_date->toDateString(), $r->user()->id);
            }

            return $party;
        });

        return $this->ok($supplier, 'Supplier created successfully.', 201);
    }

    public function supplier(Supplier $supplier)
    {
        $year = app(FinancialYearContext::class)->requireId();

        return $this->ok($supplier->load([
            'purchases' => fn ($q) => $q->where('financial_year_id', $year),
            'payments' => fn ($q) => $q->where('financial_year_id', $year),
        ]));
    }

    public function updateSupplier(Request $r, Supplier $supplier)
    {
        $data = $r->validate($this->supplierRules());
        DB::transaction(function () use ($supplier, $data, $r) {
            $year = app(FinancialYearService::class)->lockActive();
            $oldOpening = app(FinancialYearService::class)->partyOpening($year, 'supplier', $supplier->id, (float) $supplier->opening_balance);
            $supplier->update($data);
            $newOpening = round((float) $supplier->opening_balance, 2);
            $this->syncOpening('supplier', $supplier->id, $newOpening);
            $delta = round($newOpening - $oldOpening, 2);
            if (abs($delta) >= 0.01) {
                $this->postOpeningBalanceDelta('supplier', $supplier->id, $supplier->name, $delta, $year->start_date->toDateString(), $r->user()->id);
            }
        });

        return $this->ok($supplier, 'Supplier updated successfully.');
    }

    public function supplierLedger(Supplier $supplier)
    {
        $year = app(FinancialYearContext::class)->financialYear();
        $opening = app(FinancialYearService::class)->partyOpening($year, 'supplier', $supplier->id, (float) $supplier->opening_balance);
        $directPurchases = (float) $supplier->purchases()->where('financial_year_id', $year->id)->where('status', 'completed')->sum('grand_total');
        $viDue = round(((int) VendorInvoice::where('financial_year_id', $year->id)->where('supplier_id', $supplier->id)->where('status', 'POSTED')->sum('due_minor')) / 100, 2);
        $projectAp = round(((int) ProjectEntry::where('financial_year_id', $year->id)->where('supplier_id', $supplier->id)->where('status', 'POSTED')->where('payment_method', 'ap_credit')->sum('amount_minor')) / 100, 2);
        $faAp = round(((int) FixedAsset::where('supplier_id', $supplier->id)->where('funding_source', 'vendor_credit')->whereDate('acquisition_date', '>=', $year->start_date)->whereDate('acquisition_date', '<=', $year->end_date)->sum('acquisition_cost_minor')) / 100, 2);
        $paid = (float) $supplier->payments()->where('financial_year_id', $year->id)->where('payment_type', 'supplier_payment')->where('is_reversed', false)->sum('amount');
        $totalBilled = round($directPurchases + $viDue + $projectAp + $faAp, 2);

        return $this->ok([
            'party' => $supplier,
            'financial_year' => $year,
            'opening_balance' => $opening,
            'purchases' => $totalBilled,
            'payments' => $paid,
            'outstanding' => round($opening + $totalBilled - $paid, 2),
            'transactions' => [
                'purchases' => $supplier->purchases()->where('financial_year_id', $year->id)->latest()->get(),
                'vendor_invoices' => VendorInvoice::where('financial_year_id', $year->id)->where('supplier_id', $supplier->id)->latest()->get(),
                'payments' => $supplier->payments()->where('financial_year_id', $year->id)->latest()->get(),
            ],
        ]);
    }

    public function customers(Request $r)
    {
        $perPage = max(1, min(500, $r->integer('per_page', 15)));

        return $this->ok(
            Customer::query()
                ->when($r->search, fn ($q, $s) => $q->where(fn ($x) => $x->where('name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%")))
                ->when($r->has('active'), fn ($q) => $q->where('is_active', $r->boolean('active')))
                ->orderBy('name')
                ->paginate($perPage)
        );
    }

    public function storeCustomer(Request $r)
    {
        $data = $r->validate($this->customerRules());
        $customer = DB::transaction(function () use ($data, $r) {
            $year = app(FinancialYearService::class)->lockActive();
            $party = Customer::create($data);
            $opening = round((float) $party->opening_balance, 2);
            $this->syncOpening('customer', $party->id, $opening);
            if ($opening > 0) {
                $this->postOpeningBalanceDelta('customer', $party->id, $party->name, $opening, $year->start_date->toDateString(), $r->user()->id);
            }

            return $party;
        });

        return $this->ok($customer, 'Customer created successfully.', 201);
    }

    public function customer(Customer $customer)
    {
        $year = app(FinancialYearContext::class)->requireId();

        return $this->ok($customer->load([
            'sales' => fn ($q) => $q->where('financial_year_id', $year),
            'payments' => fn ($q) => $q->where('financial_year_id', $year),
        ]));
    }

    public function updateCustomer(Request $r, Customer $customer)
    {
        $data = $r->validate($this->customerRules());
        DB::transaction(function () use ($customer, $data, $r) {
            $year = app(FinancialYearService::class)->lockActive();
            $oldOpening = app(FinancialYearService::class)->partyOpening($year, 'customer', $customer->id, (float) $customer->opening_balance);
            $customer->update($data);
            $newOpening = round((float) $customer->opening_balance, 2);
            $this->syncOpening('customer', $customer->id, $newOpening);
            $delta = round($newOpening - $oldOpening, 2);
            if (abs($delta) >= 0.01) {
                $this->postOpeningBalanceDelta('customer', $customer->id, $customer->name, $delta, $year->start_date->toDateString(), $r->user()->id);
            }
        });

        return $this->ok($customer, 'Customer updated successfully.');
    }

    public function customerLedger(Customer $customer)
    {
        $year = app(FinancialYearContext::class)->financialYear();
        $opening = app(FinancialYearService::class)->partyOpening($year, 'customer', $customer->id, (float) $customer->opening_balance);
        $directSales = (float) $customer->sales()->where('financial_year_id', $year->id)->where('status', 'completed')->sum('grand_total');
        $arCredits = round(((int) SalesReturn::where('financial_year_id', $year->id)->where('customer_id', $customer->id)->where('status', 'POSTED')->where('refund_mode', 'AR_CREDIT')->sum('total_credit_minor')) / 100, 2);
        $projectAr = round(((int) ProjectEntry::where('financial_year_id', $year->id)->where('status', 'POSTED')->where('entry_type', 'REVENUE')->where('payment_method', 'ar_invoice')->whereHas('project', fn ($q) => $q->where('customer_id', $customer->id))->sum('amount_minor')) / 100, 2);
        $paid = (float) $customer->payments()->where('financial_year_id', $year->id)->where('payment_type', 'customer_payment')->where('is_reversed', false)->sum('amount');
        $netSales = round($directSales + $projectAr - $arCredits, 2);

        return $this->ok([
            'party' => $customer,
            'financial_year' => $year,
            'opening_balance' => $opening,
            'sales' => $netSales,
            'payments' => $paid,
            'outstanding' => round($opening + $netSales - $paid, 2),
            'transactions' => [
                'sales' => $customer->sales()->where('financial_year_id', $year->id)->latest()->get(),
                'sales_returns' => SalesReturn::where('financial_year_id', $year->id)->where('customer_id', $customer->id)->where('status', 'POSTED')->latest()->get(),
                'payments' => $customer->payments()->where('financial_year_id', $year->id)->latest()->get(),
            ],
        ]);
    }

    private function postOpeningBalanceDelta(string $type, int $partyId, string $partyName, float $deltaDecimal, string $postingDate, int $userId): void
    {
        app(ChartOfAccountsService::class)->ensureSeededForActiveCompany();
        $minor = Money::fromDecimal(abs($deltaDecimal))->minor;
        if ($minor <= 0) {
            return;
        }
        $isPositive = $deltaDecimal > 0;
        $seq = now()->format('YmdHisu');

        $builder = JournalEntryBuilder::forEvent(
            eventType: $type === 'supplier' ? 'SUPPLIER_OPENING_BALANCE' : 'CUSTOMER_OPENING_BALANCE',
            postingDate: $postingDate,
            idempotencyKey: "party_opening:{$type}:{$partyId}:{$seq}",
            createdBy: $userId,
        )
            ->channel(PostingChannel::SYSTEM)
            ->source($type, $partyId)
            ->description(ucfirst($type)." opening balance adjustment for {$partyName}");

        if ($type === 'supplier') {
            if ($isPositive) {
                $builder->debit(SystemAccountTag::OPENING_EQUITY, $minor, null, null, "Opening payable offset — {$partyName}");
                $builder->credit(SystemAccountTag::AP_CONTROL, $minor, SubledgerType::VENDOR, $partyId, "Opening AP balance — {$partyName}");
            } else {
                $builder->debit(SystemAccountTag::AP_CONTROL, $minor, SubledgerType::VENDOR, $partyId, "Opening AP reduction — {$partyName}");
                $builder->credit(SystemAccountTag::OPENING_EQUITY, $minor, null, null, "Opening payable offset — {$partyName}");
            }
        } else {
            if ($isPositive) {
                $builder->debit(SystemAccountTag::AR_CONTROL, $minor, SubledgerType::CUSTOMER, $partyId, "Opening AR balance — {$partyName}");
                $builder->credit(SystemAccountTag::OPENING_EQUITY, $minor, null, null, "Opening receivable offset — {$partyName}");
            } else {
                $builder->debit(SystemAccountTag::OPENING_EQUITY, $minor, null, null, "Opening receivable offset — {$partyName}");
                $builder->credit(SystemAccountTag::AR_CONTROL, $minor, SubledgerType::CUSTOMER, $partyId, "Opening AR reduction — {$partyName}");
            }
        }

        app(AccountingPostingService::class)->post($builder);
    }

    private function supplierRules(): array
    {
        return ['name' => 'required|string|max:255', 'contact_person' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:50', 'email' => 'nullable|email', 'address' => 'nullable|string', 'opening_balance' => 'nullable|numeric|min:0', 'notes' => 'nullable|string', 'is_active' => 'boolean'];
    }

    private function customerRules(): array
    {
        return ['name' => 'required|string|max:255', 'phone' => 'nullable|string|max:50', 'email' => 'nullable|email', 'address' => 'nullable|string', 'opening_balance' => 'nullable|numeric|min:0', 'notes' => 'nullable|string', 'is_active' => 'boolean'];
    }

    private function syncOpening(string $type, int $partyId, float $balance): void
    {
        FinancialYearPartyBalance::updateOrCreate(
            ['financial_year_id' => app(FinancialYearContext::class)->requireId(), 'party_type' => $type, 'party_id' => $partyId],
            ['opening_balance' => $balance]
        );
    }

    private function ok($data, $message = 'Records retrieved successfully.', $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}

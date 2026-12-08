<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\{Company,Customer,Expense,FinancialYear,FinancialYearAccountBalance,FinancialYearStockBalance,Payment,Product,Purchase,Sale,StockMovement,Supplier};
use App\Tenancy\CompanyContext;
use App\Services\{PaymentService,StockService};
use App\Support\Numbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Support\TenantRule;
use App\Support\FinancialYearRule;
use App\Tenancy\FinancialYearContext;
use App\Services\FinancialYearService;
class OperationsController extends Controller {
    public function dashboard()
    {
        $year = app(FinancialYearContext::class)->financialYear();
        $yearId = $year->id;
        $month = now()->startOfMonth();
        $sales = Sale::where('financial_year_id', $yearId)->where('status', 'completed')->whereDate('sale_date', '>=', $month)->get();
        $cogs = \App\Models\SaleItem::whereIn('sale_id', $sales->pluck('id'))->selectRaw('SUM(quantity * unit_cost) total')->value('total') ?? 0;

        $weekStart = now()->subDays(6)->toDateString();
        $salesByDay = Sale::currentFinancialYear()->where('status', 'completed')->whereDate('sale_date', '>=', $weekStart)->get(['sale_date', 'grand_total'])
            ->groupBy(fn ($row) => $row->sale_date->format('Y-m-d'))
            ->map(fn ($items) => (float) $items->sum('grand_total'));
        $purchasesByDay = Purchase::currentFinancialYear()->where('status', 'completed')->whereDate('purchase_date', '>=', $weekStart)->get(['purchase_date', 'grand_total'])
            ->groupBy(fn ($row) => $row->purchase_date->format('Y-m-d'))
            ->map(fn ($items) => (float) $items->sum('grand_total'));

        $activity = collect(range(6, 0))->map(function ($days) use ($salesByDay, $purchasesByDay) {
            $date = now()->subDays($days);
            $key = $date->format('Y-m-d');

            return [
                'date' => $date->format('M d'),
                'sales' => (float) ($salesByDay->get($key) ?? 0),
                'purchases' => (float) ($purchasesByDay->get($key) ?? 0),
            ];
        });

        $position = app(FinancialYearService::class)->preview($year)['summary'];
        $netMonthRevenue = (float) $sales->sum(fn ($s) => (float) $s->subtotal - (float) $s->discount);

        return $this->ok([
            'total_products' => Product::count(),
            'total_stock' => (float) Product::sum('current_stock'),
            'stock_value' => round((float) Product::selectRaw('SUM(current_stock*average_cost) value')->value('value'), 2),
            'financial_year' => $year,
            'purchases_today' => (float) Purchase::where('financial_year_id', $yearId)->where('status', 'completed')->whereDate('purchase_date', today())->sum('grand_total'),
            'sales_today' => (float) Sale::where('financial_year_id', $yearId)->where('status', 'completed')->whereDate('sale_date', today())->sum('grand_total'),
            'purchase_month' => (float) Purchase::where('financial_year_id', $yearId)->where('status', 'completed')->whereDate('purchase_date', '>=', $month)->sum('grand_total'),
            'sales_month' => (float) $sales->sum('grand_total'),
            'gross_profit_month' => round($netMonthRevenue - (float) $cogs, 2),
            'expenses_today' => (float) Expense::where('financial_year_id', $yearId)->where('status', 'posted')->whereDate('expense_date', today())->sum('amount'),
            'expenses_month' => (float) Expense::where('financial_year_id', $yearId)->where('status', 'posted')->whereDate('expense_date', '>=', $month)->sum('amount'),
            'low_stock' => Product::whereColumn('current_stock', '<=', 'minimum_stock_level')->limit(10)->get(),
            'supplier_due' => $position['supplier_payables'],
            'customer_due' => $position['customer_receivables'],
            'activity' => $activity,
            'recent_purchases' => Purchase::currentFinancialYear()->with('supplier')->latest()->limit(5)->get(),
            'recent_sales' => Sale::currentFinancialYear()->with('customer')->latest()->limit(5)->get(),
        ]);
    }
    public function movements(Request $r){return $this->ok(StockMovement::currentFinancialYear()->with('product')->when($r->search,fn($q,$s)=>$q->where(fn($x)=>$x->where('reference_number','like',"%$s%")->orWhere('movement_type','like',"%$s%")->orWhereHas('product',fn($p)=>$p->where('name','like',"%$s%")->orWhere('sku','like',"%$s%"))))->latest('movement_date')->paginate(20));}
    public function adjust(Request $r,StockService $s){$d=$r->validate(['product_id'=>['required',TenantRule::exists('products')],'adjustment_date'=>['required','date',FinancialYearRule::date()],'adjustment_type'=>'required|in:increase,decrease','quantity'=>'required|numeric|gt:0','reason'=>'required|string|max:255']);
        return $this->ok($s->adjust($d,$r->user()->id),'Stock adjusted successfully.',201);}
    public function payments(Request $r){return $this->voucherIndex($r,$r->payment_type);}
    public function paymentVouchers(Request $r){return $this->voucherIndex($r,['supplier_payment','expense_payment']);}
    public function receiptVouchers(Request $r){return $this->voucherIndex($r,'customer_payment');}
    public function payment(Payment $payment){return $this->ok($payment->load('supplier','customer','purchase','sale','expense.category'));}
    public function paymentVoucher(Payment $payment){abort_unless($payment->payment_type!=='customer_payment',404);return $this->payment($payment);}
    public function receiptVoucher(Payment $payment){abort_unless($payment->payment_type==='customer_payment',404);return $this->payment($payment);}
    public function pay(Request $r,PaymentService $service){$d=$r->validate(['payment_date'=>['required','date',FinancialYearRule::date()],'payment_type'=>'required|in:supplier_payment,customer_payment','supplier_id'=>['nullable','required_if:payment_type,supplier_payment',TenantRule::exists('suppliers')],'customer_id'=>['nullable','required_if:payment_type,customer_payment',TenantRule::exists('customers')],'purchase_id'=>['nullable',TenantRule::exists('purchases')],'sale_id'=>['nullable',TenantRule::exists('sales')],'amount'=>'required|numeric|gt:0','payment_method'=>'required|in:cash,bank_transfer,card,other','reference_number'=>'nullable|string','notes'=>'nullable|string']);
        return $this->ok($service->record($d,$r->user()->id),$d['payment_type']==='customer_payment'?'Receipt voucher created successfully.':'Payment voucher created successfully.',201);}
    public function createPaymentVoucher(Request $r,PaymentService $service){$r->merge(['payment_type'=>'supplier_payment']);return $this->pay($r,$service);}
    public function createReceiptVoucher(Request $r,PaymentService $service){$r->merge(['payment_type'=>'customer_payment']);return $this->pay($r,$service);}
    public function outstanding(Request $r){$d=$r->validate(['payment_type'=>'required|in:supplier_payment,customer_payment','party_id'=>'required|integer']);
        $rows=$d['payment_type']==='supplier_payment'
            ?Purchase::currentFinancialYear()->where('supplier_id',$d['party_id'])->where('status','completed')->where('due_amount','>',0)->latest('purchase_date')->get()->map(fn($p)=>['id'=>$p->id,'number'=>$p->purchase_number,'date'=>$p->purchase_date->format('Y-m-d'),'total'=>(float)$p->grand_total,'paid'=>(float)$p->paid_amount,'due'=>(float)$p->due_amount])
            :Sale::currentFinancialYear()->where('customer_id',$d['party_id'])->where('status','completed')->where('due_amount','>',0)->latest('sale_date')->get()->map(fn($s)=>['id'=>$s->id,'number'=>$s->sale_number,'date'=>$s->sale_date->format('Y-m-d'),'total'=>(float)$s->grand_total,'paid'=>(float)$s->paid_amount,'due'=>(float)$s->due_amount]);
        return $this->ok($rows);}
    public function paymentContext(Request $r){
        $d=$r->validate(['payment_type'=>'required|in:supplier_payment,customer_payment','party_id'=>'required|integer']);
        $supplier=$d['payment_type']==='supplier_payment';$year=app(FinancialYearContext::class)->financialYear();
        $party=$supplier?Supplier::findOrFail($d['party_id']):Customer::findOrFail($d['party_id']);
        $documents=$supplier
            ?Purchase::where('financial_year_id',$year->id)->where('supplier_id',$party->id)->where('status','completed')->orderBy('purchase_date')->orderBy('id')->get()
            :Sale::where('financial_year_id',$year->id)->where('customer_id',$party->id)->where('status','completed')->orderBy('sale_date')->orderBy('id')->get();
        $payments=$party->payments()->where('financial_year_id',$year->id)->where('payment_type',$supplier?'supplier_payment':'customer_payment')
            ->where('is_reversed',false)->orderBy('payment_date')->orderBy('id')->get();
        $opening=app(FinancialYearService::class)->partyOpening($year,$supplier?'supplier':'customer',$party->id,(float)$party->opening_balance);
        $billed=(float)$documents->sum('grand_total');
        $settled=(float)$payments->sum('amount');
        $events=collect();
        foreach($documents as $document){
            $events->push(['date'=>($supplier?$document->purchase_date:$document->sale_date)->format('Y-m-d'),'sort'=>0,'id'=>$document->id,
                'type'=>$supplier?'Purchase':'Sale','number'=>$supplier?$document->purchase_number:$document->sale_number,
                'description'=>$supplier?'Supplier invoice added':'Customer invoice raised','increase'=>(float)$document->grand_total,'decrease'=>0,'status'=>ucfirst($document->payment_status)]);
        }
        foreach($payments as $payment){
            $events->push(['date'=>$payment->payment_date->format('Y-m-d'),'sort'=>1,'id'=>$payment->id,
                'type'=>$supplier?'Payment':'Receipt','number'=>$payment->payment_number,
                'description'=>ucwords(str_replace('_',' ',$payment->payment_method)).($payment->reference_number?' · '.$payment->reference_number:''),
                'increase'=>0,'decrease'=>(float)$payment->amount,'status'=>'Posted']);
        }
        $running=$opening;
        $history=$events->sortBy(fn($event)=>sprintf('%s-%d-%010d',$event['date'],$event['sort'],$event['id']))->values()->map(function($event)use(&$running){
            $running=round($running+$event['increase']-$event['decrease'],2);
            return [...$event,'running_balance'=>$running];
        })->reverse()->take(30)->values();
        $outstanding=$documents->where('due_amount','>',0)->sortByDesc(fn($document)=>$supplier?$document->purchase_date:$document->sale_date)->values()->map(fn($document)=>[
            'id'=>$document->id,'number'=>$supplier?$document->purchase_number:$document->sale_number,
            'date'=>($supplier?$document->purchase_date:$document->sale_date)->format('Y-m-d'),'total'=>(float)$document->grand_total,
            'paid'=>(float)$document->paid_amount,'due'=>(float)$document->due_amount]);
        return $this->ok(['party'=>['name'=>$party->name,'phone'=>$party->phone,'email'=>$party->email],
            'summary'=>['financial_year'=>$year->name,'direction'=>$supplier?'transfer_out':'transfer_in','direction_label'=>$supplier?'Transfer out':'Transfer in',
                'opening_balance'=>$opening,'billed_total'=>$billed,'settled_total'=>$settled,'outstanding_balance'=>max(0,round($opening+$billed-$settled,2)),
                'open_documents'=>$outstanding->count()],'outstanding'=>$outstanding,'history'=>$history]);
    }

    private function voucherIndex(Request $r,string|array|null $paymentType=null){
        $query=Payment::currentFinancialYear()->with('supplier','customer','expense.category')
            ->when($paymentType,fn($q,$type)=>is_array($type)?$q->whereIn('payment_type',$type):$q->where('payment_type',$type))
            ->when($r->search,function($q,$search){$q->where(function($filter)use($search){$filter->where('payment_number','like',"%$search%")
                    ->orWhere('reference_number','like',"%$search%")
                    ->orWhere('payee_name','like',"%$search%")
                ->orWhereHas('supplier',fn($party)=>$party->where('name','like',"%$search%"))
                ->orWhereHas('customer',fn($party)=>$party->where('name','like',"%$search%"));});})
            ->when($r->date_from,fn($q,$v)=>$q->whereDate('payment_date','>=',$v))
            ->when($r->date_to,fn($q,$v)=>$q->whereDate('payment_date','<=',$v))
            ->latest('payment_date')->latest('id');
        return $this->ok($query->paginate(20));
    }
    public function report(string $type,Request $r){
        return $this->ok($this->reportPayload($type,$r));
    }
    public function consolidatedReport(string $type, Request $r)
    {
        abort_unless($r->user()->is_group_admin && $r->user()->can('reports.consolidated'), 403);
        $context = app(CompanyContext::class);
        $yearContext = app(FinancialYearContext::class);
        $original = $context->company();
        $originalYear = $yearContext->financialYear();
        $payloads = collect();
        try {
            foreach (Company::where('group_id', $r->user()->group_id)->where('is_active', true)->orderBy('name')->get() as $company) {
                $context->set($company);
                app(FinancialYearService::class)->ensureCurrent($company);
                if ($r->financial_year_name && ! FinancialYear::where('name', $r->financial_year_name)->exists()) {
                    continue;
                }
                $payload = $this->reportPayload($type, $r);
                $payload['rows'] = collect($payload['rows'] ?? [])->map(fn ($row) => ['company' => $company->name, ...$row])->all();
                foreach (($payload['details'] ?? []) as $key => $detail) {
                    $payload['details'][$key] = collect($detail)->map(fn ($row) => ['company' => $company->name, ...$row])->all();
                }
                $payloads->push($payload);
            }
        } finally {
            if ($original) {
                $context->set($original);
            } else {
                $context->clear();
            }
            if ($originalYear) {
                $yearContext->set($originalYear);
            } else {
                $yearContext->clear();
            }
        }
        $summary = [];
        foreach ($payloads as $payload) {
            foreach (($payload['summary'] ?? []) as $key => $value) {
                if (is_numeric($value) && ! str_contains($key, 'percent')) {
                    $summary[$key] = round(($summary[$key] ?? 0) + (float) $value, 2);
                }
            }
        }
        if (isset($summary['revenue'], $summary['gross_profit'])) {
            $summary['margin_percent'] = $summary['revenue'] > 0 ? round($summary['gross_profit'] / $summary['revenue'] * 100, 1) : 0;
        }

        return $this->ok([
            'rows' => $payloads->flatMap(fn ($p) => $p['rows'] ?? [])->values(),
            'summary' => $summary,
            'details' => [
                'receivables' => $payloads->flatMap(fn ($p) => $p['details']['receivables'] ?? [])->values(),
                'payables' => $payloads->flatMap(fn ($p) => $p['details']['payables'] ?? [])->values(),
            ],
            'period' => ['financial_year' => $r->financial_year_name, 'from' => $r->date_from, 'to' => $r->date_to, 'position_as_of' => $r->date_to],
            'consolidated' => true,
        ]);
    }
    private function reportPayload(string $type,Request $r):array{return match($type){
            'stock'=>$this->stockReport($r,false),
            'stock-ledger'=>$this->stockLedgerReport($r),
            'low-stock'=>$this->stockReport($r,true),
            'purchases'=>$this->purchaseReport($r),
            'sales'=>$this->salesReport($r),
            'expenses'=>$this->expenseReport($r),
            'profit'=>$this->profitReport($r),
            'financial'=>$this->financialReport($r),
            default=>throw ValidationException::withMessages(['report'=>'Unknown report.'])};
    }

    private function stockReport(Request $r, bool $lowOnly): array
    {
        $year = $this->reportYear($r);
        $products = $r->search
            ? Product::query()->where(fn ($x) => $x->where('name', 'like', "%{$r->search}%")->orWhere('sku', 'like', "%{$r->search}%"))->orderBy('name')->get()
            : null;
        $rows = app(FinancialYearService::class)->calculateStockPosition($year, $products)->map(function ($row) {
            $quantity = $row['closing_quantity'];
            $status = $quantity <= 0 ? 'Out of stock' : ($quantity <= $row['minimum_stock'] ? 'Low stock' : 'In stock');

            return [
                'product' => $row['product'],
                'sku' => $row['sku'],
                'unit' => $row['unit'],
                'opening_stock' => $row['opening_quantity'],
                'current_stock' => $quantity,
                'average_cost' => $row['unit_cost'],
                'sale_price' => $row['sale_price'],
                'stock_value' => $row['closing_value'],
                'minimum_stock' => $row['minimum_stock'],
                'stock_status' => $status,
            ];
        });
        if ($lowOnly) {
            $rows = $rows->whereIn('stock_status', ['Low stock', 'Out of stock']);
        }
        if ($r->status === 'in_stock') {
            $rows = $rows->where('stock_status', 'In stock');
        }
        if ($r->status === 'low') {
            $rows = $rows->where('stock_status', 'Low stock');
        }
        if ($r->status === 'out') {
            $rows = $rows->where('stock_status', 'Out of stock');
        }
        $rows = $rows->values();

        return [
            'rows' => $rows,
            'summary' => [
                'products' => $rows->count(),
                'quantity' => round((float) $rows->sum('current_stock'), 3),
                'stock_value' => round((float) $rows->sum('stock_value'), 2),
                'low_stock' => $rows->whereIn('stock_status', ['Low stock', 'Out of stock'])->count(),
            ],
        ];
    }

    private function stockLedgerReport(Request $r): array
    {
        $year=$this->reportYear($r);
        $query = StockMovement::with('product:id,name,sku,unit')->where('financial_year_id',$year->id)
            ->when($r->product_id, fn($q,$id)=>$q->where('product_id',$id))
            ->when($r->date_from, fn($q,$date)=>$q->whereDate('movement_date','>=',$date))
            ->when($r->date_to, fn($q,$date)=>$q->whereDate('movement_date','<=',$date))
            ->orderBy('movement_date')->orderBy('id');
        $movements = $query->get();
        $snapshots=FinancialYearStockBalance::where('financial_year_id',$year->id)->when($r->product_id,fn($q,$id)=>$q->where('product_id',$id))->pluck('opening_quantity','product_id');
        $priorMovements = StockMovement::query()->where('financial_year_id',$year->id)
            ->when($r->product_id, fn($q,$id)=>$q->where('product_id',$id))
            ->when($r->date_from, fn($q,$date)=>$q->whereDate('movement_date','<',$date), fn($q)=>$q->whereRaw('1 = 0'))
            ->selectRaw('product_id, COALESCE(SUM(quantity_in - quantity_out),0) balance')->groupBy('product_id')->pluck('balance','product_id');
        $openingByProduct=$snapshots->map(fn($value)=>(float)$value);foreach($priorMovements as $productId=>$balance)$openingByProduct[$productId]=(float)($openingByProduct[$productId]??0)+(float)$balance;
        $running = $openingByProduct->map(fn($balance)=>(float)$balance)->all();
        $chronologyIssues = 0;
        $rows = $movements->map(function($movement)use(&$running,&$chronologyIssues){
            $before=(float)($running[$movement->product_id]??0);
            $after=round($before+(float)$movement->quantity_in-(float)$movement->quantity_out,3);
            $running[$movement->product_id]=$after;
            if($after<0)$chronologyIssues++;
            return ['date'=>$movement->movement_date->format('Y-m-d'),'product'=>$movement->product?->name,'sku'=>$movement->product?->sku,
                'unit'=>$movement->product?->unit,'movement'=>ucwords(str_replace('_',' ',$movement->movement_type)),
                'source_document'=>$movement->reference_number ?: 'Manual entry','quantity_in'=>(float)$movement->quantity_in,
                'quantity_out'=>(float)$movement->quantity_out,'stock_before'=>$before,'stock_after'=>$after,
                'balance_status'=>$after<0?'Backdated shortage':'Balanced','unit_cost'=>(float)$movement->unit_cost,'notes'=>$movement->notes];
        });
        $in=(float)$movements->sum('quantity_in');$out=(float)$movements->sum('quantity_out');
        $opening=(float)$openingByProduct->sum();
        return ['rows'=>$rows,'summary'=>['movements'=>$rows->count(),'opening_stock'=>$opening,'total_in'=>$in,
            'total_out'=>$out,'net_change'=>$in-$out,'closing_stock'=>$opening+$in-$out,'chronology_issues'=>$chronologyIssues]];
    }

    private function purchaseReport(Request $r): array
    {
        $year = $this->reportYear($r);
        $rows = Purchase::with('supplier')->where('financial_year_id', $year->id)
            ->when($r->date_from, fn ($q, $v) => $q->whereDate('purchase_date', '>=', $v))
            ->when($r->date_to, fn ($q, $v) => $q->whereDate('purchase_date', '<=', $v))
            ->when($r->supplier_id, fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($r->payment_status, fn ($q, $v) => $q->where('payment_status', $v))
            ->when($r->status, fn ($q, $v) => $q->where('status', $v))
            ->when($r->product_id, fn ($q, $v) => $q->whereHas('items', fn ($x) => $x->where('product_id', $v)))
            ->latest('purchase_date')->get()
            ->map(fn ($p) => [
                'purchase_number' => $p->purchase_number,
                'date' => $p->purchase_date->format('Y-m-d'),
                'supplier' => $p->supplier->name,
                'grand_total' => (float) $p->grand_total,
                'paid' => (float) $p->paid_amount,
                'due' => (float) $p->due_amount,
                'payment_status' => ucfirst($p->payment_status),
                'status' => ucfirst($p->status),
            ]);
        $active = $r->status === 'cancelled' ? $rows : $rows->where('status', 'Completed');

        return [
            'rows' => $rows,
            'summary' => [
                'transactions' => $active->count(),
                'grand_total' => round((float) $active->sum('grand_total'), 2),
                'paid' => round((float) $active->sum('paid'), 2),
                'due' => round((float) $active->sum('due'), 2),
                'cancelled' => $rows->where('status', 'Cancelled')->count(),
            ],
        ];
    }

    private function salesReport(Request $r): array
    {
        $year = $this->reportYear($r);
        $rows = Sale::with('customer')->where('financial_year_id', $year->id)
            ->when($r->date_from, fn ($q, $v) => $q->whereDate('sale_date', '>=', $v))
            ->when($r->date_to, fn ($q, $v) => $q->whereDate('sale_date', '<=', $v))
            ->when($r->customer_id, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($r->payment_status, fn ($q, $v) => $q->where('payment_status', $v))
            ->when($r->status, fn ($q, $v) => $q->where('status', $v))
            ->when($r->product_id, fn ($q, $v) => $q->whereHas('items', fn ($x) => $x->where('product_id', $v)))
            ->latest('sale_date')->get()
            ->map(fn ($s) => [
                'sale_number' => $s->sale_number,
                'date' => $s->sale_date->format('Y-m-d'),
                'customer' => $s->customer->name,
                'grand_total' => (float) $s->grand_total,
                'paid' => (float) $s->paid_amount,
                'due' => (float) $s->due_amount,
                'payment_status' => ucfirst($s->payment_status),
                'status' => ucfirst($s->status),
            ]);
        $active = $r->status === 'cancelled' ? $rows : $rows->where('status', 'Completed');

        return [
            'rows' => $rows,
            'summary' => [
                'transactions' => $active->count(),
                'grand_total' => round((float) $active->sum('grand_total'), 2),
                'paid' => round((float) $active->sum('paid'), 2),
                'due' => round((float) $active->sum('due'), 2),
                'cancelled' => $rows->where('status', 'Cancelled')->count(),
            ],
        ];
    }

    private function expenseReport(Request $r): array
    {
        $year=$this->reportYear($r);$expenses=Expense::with('category','payment')->where('financial_year_id',$year->id)->when($r->date_from,fn($q,$v)=>$q->whereDate('expense_date','>=',$v))
            ->when($r->date_to,fn($q,$v)=>$q->whereDate('expense_date','<=',$v))
            ->when($r->expense_category_id,fn($q,$v)=>$q->where('expense_category_id',$v))
            ->when($r->payment_method,fn($q,$v)=>$q->where('payment_method',$v))
            ->when($r->status,fn($q,$v)=>$q->where('status',$v))->latest('expense_date')->get();
        $rows=$expenses->map(fn($expense)=>['expense_number'=>$expense->expense_number,'date'=>$expense->expense_date->format('Y-m-d'),
            'category'=>$expense->category->name,'paid_to'=>$expense->payee_name,'payment_method'=>ucwords(str_replace('_',' ',$expense->payment_method)),
            'reference'=>$expense->reference_number?:'—','payment_voucher'=>$expense->payment?->payment_number?:'—','amount'=>(float)$expense->amount,'status'=>ucfirst($expense->status)]);
        $posted=$expenses->where('status','posted');
        return ['rows'=>$rows,'summary'=>['expenses'=>$posted->count(),'total_amount'=>(float)$posted->sum('amount'),
            'cash_total'=>(float)$posted->where('payment_method','cash')->sum('amount'),'bank_total'=>(float)$posted->where('payment_method','bank_transfer')->sum('amount'),
            'card_total'=>(float)$posted->where('payment_method','card')->sum('amount'),'cancelled'=>$expenses->where('status','cancelled')->count()]];
    }

    private function profitReport(Request $r): array
    {
        $year = $this->reportYear($r);
        $rows = Sale::with('items')->where('financial_year_id', $year->id)->where('status', 'completed')
            ->when($r->date_from, fn ($q, $v) => $q->whereDate('sale_date', '>=', $v))
            ->when($r->date_to, fn ($q, $v) => $q->whereDate('sale_date', '<=', $v))
            ->when($r->customer_id, fn ($q, $v) => $q->where('customer_id', $v))
            ->latest('sale_date')->get()
            ->map(function ($s) {
                $cogs = $s->items->sum(fn ($i) => $i->quantity * $i->unit_cost);
                $revenue = round((float) $s->subtotal - (float) $s->discount, 2);

                return [
                    'sale_number' => $s->sale_number,
                    'date' => $s->sale_date->format('Y-m-d'),
                    'revenue' => $revenue,
                    'cogs' => round($cogs, 2),
                    'gross_profit' => round($revenue - $cogs, 2),
                    'margin_percent' => $revenue > 0 ? round((($revenue - $cogs) / $revenue) * 100, 1) : 0,
                ];
            });
        $revenue = round((float) $rows->sum('revenue'), 2);
        $profit = round((float) $rows->sum('gross_profit'), 2);
        $expenses = round((float) Expense::where('financial_year_id', $year->id)->where('status', 'posted')
            ->when($r->date_from, fn ($q, $v) => $q->whereDate('expense_date', '>=', $v))
            ->when($r->date_to, fn ($q, $v) => $q->whereDate('expense_date', '<=', $v))
            ->sum('amount'), 2);

        return [
            'rows' => $rows,
            'summary' => [
                'sales' => $rows->count(),
                'revenue' => $revenue,
                'cogs' => round((float) $rows->sum('cogs'), 2),
                'gross_profit' => $profit,
                'operating_expenses' => $expenses,
                'net_profit' => round($profit - $expenses, 2),
                'margin_percent' => $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0,
            ],
        ];
    }

    private function financialReport(Request $r): array
    {
        $year = $this->reportYear($r);
        $from = $r->date_from ?: $year->start_date->toDateString();
        $to = $r->date_to ?: ($year->status === 'active' ? min(now()->toDateString(), $year->end_date->toDateString()) : $year->end_date->toDateString());

        $payments = Payment::query()->where('financial_year_id', $year->id)->where('is_reversed', false)
            ->whereBetween('payment_date', [$from, $to])
            ->when($r->payment_method, fn ($q, $method) => $q->where('payment_method', $method))
            ->get();

        $accountOpenings = FinancialYearAccountBalance::where('financial_year_id', $year->id)
            ->pluck('opening_balance', 'account_key');

        $priorByMethod = Payment::where('financial_year_id', $year->id)
            ->where('is_reversed', false)
            ->whereDate('payment_date', '<', $from)
            ->selectRaw("payment_method, SUM(CASE WHEN payment_type = 'customer_payment' THEN amount ELSE -amount END) as net")
            ->groupBy('payment_method')
            ->pluck('net', 'payment_method');

        $methods = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'card' => 'Card', 'other' => 'Other'];
        $rows = collect($methods)->map(function ($label, $method) use ($payments, $accountOpenings, $priorByMethod) {
            $methodPayments = $payments->where('payment_method', $method);
            $received = round((float) $methodPayments->where('payment_type', 'customer_payment')->sum('amount'), 2);
            $paid = round((float) $methodPayments->where('payment_type', '!=', 'customer_payment')->sum('amount'), 2);
            $opening = round((float) ($accountOpenings->get($method) ?? 0) + (float) ($priorByMethod->get($method) ?? 0), 2);

            return [
                'payment_method' => $label,
                'opening_balance' => $opening,
                'received' => $received,
                'paid' => $paid,
                'net_movement' => round($received - $paid, 2),
                'closing_balance' => round($opening + $received - $paid, 2),
                'receipt_vouchers' => $methodPayments->where('payment_type', 'customer_payment')->count(),
                'payment_vouchers' => $methodPayments->where('payment_type', '!=', 'customer_payment')->count(),
            ];
        })->values();

        $partyOpenings = \App\Models\FinancialYearPartyBalance::where('financial_year_id', $year->id)->get()
            ->groupBy('party_type')
            ->map(fn ($items) => $items->pluck('opening_balance', 'party_id'));
        $customerOpenings = $partyOpenings->get('customer', collect());
        $supplierOpenings = $partyOpenings->get('supplier', collect());

        $salesByCustomer = Sale::where('financial_year_id', $year->id)->where('status', 'completed')
            ->whereDate('sale_date', '<=', $to)
            ->selectRaw('customer_id, SUM(grand_total) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');
        $receivedByCustomer = Payment::where('financial_year_id', $year->id)->where('payment_type', 'customer_payment')
            ->where('is_reversed', false)->whereDate('payment_date', '<=', $to)
            ->selectRaw('customer_id, SUM(amount) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');

        $purchasesBySupplier = Purchase::where('financial_year_id', $year->id)->where('status', 'completed')
            ->whereDate('purchase_date', '<=', $to)
            ->selectRaw('supplier_id, SUM(grand_total) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');
        $paidBySupplier = Payment::where('financial_year_id', $year->id)->where('payment_type', 'supplier_payment')
            ->where('is_reversed', false)->whereDate('payment_date', '<=', $to)
            ->selectRaw('supplier_id, SUM(amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $receivables = Customer::query()->get()->map(function ($customer) use ($year, $customerOpenings, $salesByCustomer, $receivedByCustomer) {
            $opening = $customerOpenings->has($customer->id)
                ? (float) $customerOpenings->get($customer->id)
                : ($year->status === 'active' ? (float) $customer->opening_balance : 0.0);
            $sales = (float) ($salesByCustomer->get($customer->id) ?? 0);
            $received = (float) ($receivedByCustomer->get($customer->id) ?? 0);

            return [
                'party' => $customer->name,
                'opening_balance' => round($opening, 2),
                'transactions' => round($sales, 2),
                'settled' => round($received, 2),
                'outstanding' => max(0, round($opening + $sales - $received, 2)),
            ];
        })->filter(fn ($row) => $row['outstanding'] > 0)->sortByDesc('outstanding')->values();

        $payables = Supplier::query()->get()->map(function ($supplier) use ($year, $supplierOpenings, $purchasesBySupplier, $paidBySupplier) {
            $opening = $supplierOpenings->has($supplier->id)
                ? (float) $supplierOpenings->get($supplier->id)
                : ($year->status === 'active' ? (float) $supplier->opening_balance : 0.0);
            $purchases = (float) ($purchasesBySupplier->get($supplier->id) ?? 0);
            $paid = (float) ($paidBySupplier->get($supplier->id) ?? 0);

            return [
                'party' => $supplier->name,
                'opening_balance' => round($opening, 2),
                'transactions' => round($purchases, 2),
                'settled' => round($paid, 2),
                'outstanding' => max(0, round($opening + $purchases - $paid, 2)),
            ];
        })->filter(fn ($row) => $row['outstanding'] > 0)->sortByDesc('outstanding')->values();

        $received = round((float) $rows->sum('received'), 2);
        $paid = round((float) $rows->sum('paid'), 2);
        $operatingExpenses = round((float) $payments->where('payment_type', 'expense_payment')->sum('amount'), 2);
        $supplierPayments = round((float) $payments->where('payment_type', 'supplier_payment')->sum('amount'), 2);
        $cash = $rows->firstWhere('payment_method', 'Cash');
        $bank = $rows->firstWhere('payment_method', 'Bank transfer');

        return [
            'rows' => $rows,
            'summary' => [
                'opening_cash_bank_balance' => round((float) $rows->sum('opening_balance'), 2),
                'total_received' => $received,
                'total_paid' => $paid,
                'supplier_payments' => $supplierPayments,
                'operating_expenses' => $operatingExpenses,
                'net_cash_flow' => round($received - $paid, 2),
                'closing_cash_bank_balance' => round((float) $rows->sum('closing_balance'), 2),
                'cash_net_movement' => $cash['net_movement'] ?? 0,
                'bank_net_movement' => $bank['net_movement'] ?? 0,
                'customer_receivables' => round((float) $receivables->sum('outstanding'), 2),
                'supplier_payables' => round((float) $payables->sum('outstanding'), 2),
                'net_working_balance' => round((float) $receivables->sum('outstanding') - (float) $payables->sum('outstanding'), 2),
            ],
            'details' => [
                'receivables' => $receivables->take(10)->values(),
                'payables' => $payables->take(10)->values(),
            ],
            'period' => ['financial_year' => $year->name, 'financial_year_id' => $year->id, 'from' => $from, 'to' => $to, 'position_as_of' => $to],
        ];
    }
    private function reportYear(Request $r):FinancialYear{return $r->financial_year_name?FinancialYear::where('name',$r->financial_year_name)->firstOrFail():($r->financial_year_id?FinancialYear::findOrFail((int)$r->financial_year_id):app(FinancialYearContext::class)->financialYear());}
    private function ok($data,$message='Data retrieved successfully.',$status=200){return response()->json(['success'=>true,'message'=>$message,'data'=>$data],$status);}
}

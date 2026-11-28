<?php

namespace App\Http\Controllers;

use App\Models\{
    AccountingEntry,
    Category,
    Order,
    OrderItem,
    Product,
    PurchaseOrder,
    StockMovement,
    Vendor,
    VendorPayment
};
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AccountingController extends Controller
{
    public function summary(Request $request)
    {
        $report = $this->buildReport($request);

        $from = $request->get('from');
        $to = $request->get('to');

        $orders = $this->orderQuery($from, $to, $request->get('channel'), $request->get('payment_method'))->get();
        $totalIncome = $orders->sum('total_amount');
        $posIncome = $orders->where('channel', 'pos')->sum('total_amount');
        $ecomIncome = $orders->where('channel', 'ecommerce')->sum('total_amount');

        $vendorPaid = VendorPayment::when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->sum('amount');

        $expenses = AccountingEntry::where('category', 'expense')
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->sum('amount');

        $vendorPayable = max(0, PurchaseOrder::sum('total_amount') - PurchaseOrder::sum('paid_amount'));

        return response()->json([
            'kpis' => [
                'pos_income' => round((float) $posIncome, 2),
                'ecommerce_income' => round((float) $ecomIncome, 2),
                'total_income' => round((float) $totalIncome, 2),
                'vendor_paid' => round((float) $vendorPaid, 2),
                'operating_expenses' => round((float) $expenses, 2),
                'vendor_payable' => round((float) $vendorPayable, 2),
                'net_profit' => round((float) ($totalIncome - $vendorPaid - $expenses), 2),
            ],
            'report' => $report,
            'entries' => AccountingEntry::latest('entry_date')->take(30)->get(),
            'filters' => [
                'categories' => Category::select('id', 'name')->orderBy('name')->get(),
                'vendors' => Vendor::select('id', 'name')->orderBy('name')->get(),
            ],
        ]);
    }

    public function storeEntry(Request $request)
    {
        $data = $request->validate([
            'entry_date' => 'required|date',
            'category' => 'required|in:expense,asset,liability,equity',
            'account_name' => 'required|string|max:100',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|max:30',
            'description' => 'nullable|string|max:255',
        ]);
        $data['user_id'] = $request->user()->id;

        return response()->json(AccountingEntry::create($data), 201);
    }

    public function destroyEntry(AccountingEntry $accountingEntry)
    {
        $accountingEntry->delete();
        return response()->json(['message' => 'Entry deleted']);
    }

    public function exportExcel(Request $request)
    {
        $report = $this->buildReport($request);
        $filename = str_replace([' ', '/'], '-', strtolower($report['title'])) . '-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $report['headings']);
            foreach ($report['rows'] as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPdf(Request $request)
    {
        $report = $this->buildReport($request);
        $filename = str_replace([' ', '/'], '-', strtolower($report['title'])) . '-' . now()->format('Y-m-d') . '.pdf';

        $pdf = Pdf::loadView('reports.report_pdf', [
            'title' => $report['title'],
            'headings' => $report['headings'],
            'rows' => $report['rows'],
            'from' => $request->get('from'),
            'to' => $request->get('to'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    private function orderQuery($from, $to, $channel = null, $paymentMethod = null)
    {
        return Order::whereNotIn('status', ['rejected', 'cancelled'])
            ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($channel, fn ($q) => $q->where('channel', $channel))
            ->when($paymentMethod, fn ($q) => $q->where('payment_method', $paymentMethod));
    }

    private function buildReport(Request $request): array
    {
        $type = $request->get('report_type', 'pnl');
        $from = $request->get('from');
        $to = $request->get('to');
        $channel = $request->get('channel');
        $paymentMethod = $request->get('payment_method');
        $categoryId = $request->get('category_id');
        $vendorId = $request->get('vendor_id');
        $valuationMethod = $request->get('valuation_method', 'avg'); // fifo | lifo | avg
        $forecastMonths = max(1, (int) $request->get('forecast_months', 3));

        $orders = $this->orderQuery($from, $to, $channel, $paymentMethod)->with(['items.product', 'user'])->get();
        $entries = AccountingEntry::when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->get();

        switch ($type) {
            // ================= CORE FINANCIAL STATEMENTS =================
            case 'pnl':
                $grossSales = $orders->sum(fn ($o) => $o->items->sum('subtotal'));
                $discounts = $orders->sum('discount_amount');
                $refunds = $orders->sum('refund_amount');
                $netSales = $grossSales - $discounts - $refunds;

                $cogs = 0;
                foreach ($orders as $o) {
                    if (in_array($o->status, ['refunded', 'chargeback'])) continue;
                    foreach ($o->items as $i) {
                        $cogs += ($i->product->cost_price ?? 0) * $i->quantity;
                    }
                }
                $grossProfit = $netSales - $cogs;
                $gatewayFees = $orders->sum('gateway_fee');
                $fulfillment = $orders->sum('fulfillment_cost');
                $manualExpenses = $entries->where('category', 'expense')->sum('amount');
                $totalOpEx = $gatewayFees + $fulfillment + $manualExpenses;
                $netProfit = $grossProfit - $totalOpEx;

                $rows = [
                    ['Revenue', 'Gross Sales', number_format($grossSales, 2)],
                    ['Revenue', 'Less: Discounts & Coupons', '-' . number_format($discounts, 2)],
                    ['Revenue', 'Less: Returns & Refunds', '-' . number_format($refunds, 2)],
                    ['Revenue', 'Net Sales Revenue', number_format($netSales, 2)],
                    ['COGS', 'Cost of Goods Sold', '-' . number_format($cogs, 2)],
                    ['Summary', 'Gross Profit', number_format($grossProfit, 2)],
                    ['Expenses', 'Payment Gateway Fees', '-' . number_format($gatewayFees, 2)],
                    ['Expenses', 'Shipping & Fulfillment Cost', '-' . number_format($fulfillment, 2)],
                ];
                foreach ($entries->where('category', 'expense')->groupBy('account_name') as $acc => $grp) {
                    $rows[] = ['Expenses', $acc, '-' . number_format($grp->sum('amount'), 2)];
                }
                $rows[] = ['Summary', 'Total Operating Expenses', '-' . number_format($totalOpEx, 2)];
                $rows[] = ['Summary', 'NET PROFIT / (LOSS)', number_format($netProfit, 2)];

                return [
                    'title' => 'Profit and Loss (Income Statement)',
                    'headings' => ['Section', 'Account / Line Item', 'Amount'],
                    'rows' => $rows,
                ];

            case 'balance_sheet':
                $cashIn = Order::where('payment_status', 'paid')->whereNotIn('status', ['rejected', 'cancelled'])->sum('total_amount');
                $cashOut = VendorPayment::sum('amount') + AccountingEntry::where('category', 'expense')->sum('amount');
                $cashBalance = $cashIn - $cashOut;
                $ar = Order::where('payment_status', 'unpaid')->whereNotIn('status', ['rejected', 'cancelled', 'refunded'])->sum('total_amount');
                $inventoryVal = Product::get()->sum(fn ($p) => $p->stock_qty * $p->cost_price);
                $fixedAssets = AccountingEntry::where('category', 'asset')->sum('amount');
                $totalAssets = $cashBalance + $ar + $inventoryVal + $fixedAssets;

                $ap = max(0, PurchaseOrder::sum('total_amount') - PurchaseOrder::sum('paid_amount'));
                $taxPayable = Order::whereNotIn('status', ['rejected', 'cancelled', 'refunded'])->sum('tax_amount');
                $otherLiab = AccountingEntry::where('category', 'liability')->sum('amount');
                $totalLiab = $ap + $taxPayable + $otherLiab;

                $ownerEquity = AccountingEntry::where('category', 'equity')->sum('amount');
                $retainedEarnings = $totalAssets - $totalLiab - $ownerEquity;

                return [
                    'title' => 'Balance Sheet',
                    'headings' => ['Classification', 'Account', 'Amount'],
                    'rows' => [
                        ['Asset', 'Cash & Bank Balance', number_format($cashBalance, 2)],
                        ['Asset', 'Accounts Receivable (AR)', number_format($ar, 2)],
                        ['Asset', 'Inventory on Hand (at Cost)', number_format($inventoryVal, 2)],
                        ['Asset', 'Other / Fixed Assets', number_format($fixedAssets, 2)],
                        ['Total Assets', 'TOTAL ASSETS', number_format($totalAssets, 2)],
                        ['Liability', 'Accounts Payable (AP - Vendors)', number_format($ap, 2)],
                        ['Liability', 'Sales Tax / VAT Payable', number_format($taxPayable, 2)],
                        ['Liability', 'Other Liabilities', number_format($otherLiab, 2)],
                        ['Total Liabilities', 'TOTAL LIABILITIES', number_format($totalLiab, 2)],
                        ['Equity', 'Owner Capital / Equity', number_format($ownerEquity, 2)],
                        ['Equity', 'Retained Earnings (Net)', number_format($retainedEarnings, 2)],
                        ['Total L+E', 'TOTAL LIABILITIES & EQUITY', number_format($totalAssets, 2)],
                    ],
                ];

            case 'cash_flow':
                $cashFromCustomers = $orders->where('payment_status', 'paid')->sum('total_amount');
                $cashToVendors = VendorPayment::when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                    ->sum('amount');
                $cashOpEx = $entries->where('category', 'expense')->sum('amount') + $orders->sum('gateway_fee') + $orders->sum('fulfillment_cost');
                $netOperating = $cashFromCustomers - $cashToVendors - $cashOpEx;
                $investing = -$entries->where('category', 'asset')->sum('amount');
                $financing = $entries->where('category', 'equity')->sum('amount') + $entries->where('category', 'liability')->sum('amount');

                return [
                    'title' => 'Cash Flow Statement',
                    'headings' => ['Activity', 'Line Item', 'Cash In / (Out)'],
                    'rows' => [
                        ['Operating', 'Cash Received from Customers', number_format($cashFromCustomers, 2)],
                        ['Operating', 'Cash Paid to Vendors', '-' . number_format($cashToVendors, 2)],
                        ['Operating', 'Operating Expenses & Fees', '-' . number_format($cashOpEx, 2)],
                        ['Operating', 'Net Operating Cash Flow', number_format($netOperating, 2)],
                        ['Investing', 'Asset Purchases', number_format($investing, 2)],
                        ['Financing', 'Equity & Loans', number_format($financing, 2)],
                        ['Summary', 'NET CHANGE IN CASH', number_format($netOperating + $investing + $financing, 2)],
                    ],
                ];

            case 'cash_flow_forecast':
                $avgMonthlyIn = Order::where('created_at', '>=', now()->subDays(90))->whereNotIn('status', ['rejected', 'cancelled'])->sum('total_amount') / 3;
                $avgMonthlyOut = (VendorPayment::where('created_at', '>=', now()->subDays(90))->sum('amount') + AccountingEntry::where('category', 'expense')->where('entry_date', '>=', now()->subDays(90))->sum('amount')) / 3;
                $runningCash = Order::where('payment_status', 'paid')->sum('total_amount') - VendorPayment::sum('amount') - AccountingEntry::where('category', 'expense')->sum('amount');

                $rows = [];
                for ($m = 1; $m <= $forecastMonths; $m++) {
                    $net = $avgMonthlyIn - $avgMonthlyOut;
                    $runningCash += $net;
                    $rows[] = [
                        now()->addMonths($m)->format('M Y'),
                        number_format($avgMonthlyIn, 2),
                        number_format($avgMonthlyOut, 2),
                        number_format($net, 2),
                        number_format($runningCash, 2),
                    ];
                }
                return [
                    'title' => "Cash Flow Forecast ({$forecastMonths} Months)",
                    'headings' => ['Month', 'Projected Inflow', 'Projected Outflow', 'Net Cash Flow', 'Projected Ending Cash'],
                    'rows' => $rows,
                ];

            case 'trial_balance':
                $cashIn = $orders->where('payment_status', 'paid')->sum('total_amount');
                $cashOut = VendorPayment::sum('amount') + $entries->where('category', 'expense')->sum('amount');
                $ar = $orders->where('payment_status', 'unpaid')->sum('total_amount');
                $inv = Product::get()->sum(fn ($p) => $p->stock_qty * $p->cost_price);
                $sales = $orders->sum('total_amount');
                $ap = max(0, PurchaseOrder::sum('total_amount') - PurchaseOrder::sum('paid_amount'));
                $exp = $entries->where('category', 'expense')->sum('amount') + $orders->sum('gateway_fee');
                $eq = $entries->where('category', 'equity')->sum('amount');

                return [
                    'title' => 'Trial Balance',
                    'headings' => ['Account', 'Debit', 'Credit'],
                    'rows' => [
                        ['Cash & Bank', number_format(max(0, $cashIn - $cashOut), 2), '0.00'],
                        ['Accounts Receivable', number_format($ar, 2), '0.00'],
                        ['Inventory', number_format($inv, 2), '0.00'],
                        ['Operating Expenses & Fees', number_format($exp, 2), '0.00'],
                        ['Accounts Payable', '0.00', number_format($ap, 2)],
                        ['Sales Revenue', '0.00', number_format($sales, 2)],
                        ['Owner Equity', '0.00', number_format($eq, 2)],
                    ],
                ];

            case 'general_ledger':
                $rows = [];
                foreach ($orders as $o) {
                    $rows[] = [$o->created_at->format('Y-m-d H:i'), 'Sales Revenue', $o->order_number, '0.00', number_format($o->total_amount, 2), "Customer: " . ($o->customer_name ?: $o->user?->name)];
                }
                foreach (VendorPayment::with('vendor')->get() as $vp) {
                    $rows[] = [$vp->created_at->format('Y-m-d H:i'), 'Vendor Payment', $vp->reference_number ?: 'VP-' . $vp->id, number_format($vp->amount, 2), '0.00', ($vp->vendor->name ?? '') . ' - ' . $vp->note];
                }
                foreach ($entries as $e) {
                    $isDebit = in_array($e->category, ['expense', 'asset']);
                    $rows[] = [$e->entry_date, $e->account_name . " ({$e->category})", 'JE-' . $e->id, $isDebit ? number_format($e->amount, 2) : '0.00', !$isDebit ? number_format($e->amount, 2) : '0.00', $e->description ?? '-'];
                }
                return [
                    'title' => 'General Ledger',
                    'headings' => ['Date', 'Account', 'Ref', 'Debit', 'Credit', 'Description'],
                    'rows' => $rows,
                ];

            // ================= STOCK & INVENTORY ACCOUNTING =================
            case 'inventory_valuation':
                $prods = Product::with(['category:id,name', 'batches'])->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))->get();
                $rows = $prods->map(function ($p) use ($valuationMethod) {
                    $unitCost = (float) $p->cost_price;
                    if ($p->batches->count() > 0) {
                        if ($valuationMethod === 'fifo') $unitCost = (float) $p->batches->first()->cost_price;
                        elseif ($valuationMethod === 'lifo') $unitCost = (float) $p->batches->last()->cost_price;
                        else {
                            $totQty = $p->batches->sum('stock_qty');
                            if ($totQty > 0) $unitCost = $p->batches->sum(fn ($b) => $b->stock_qty * $b->cost_price) / $totQty;
                        }
                    }
                    $val = round($p->stock_qty * $unitCost, 2);
                    return [$p->sku, $p->name, $p->category->name ?? '-', strtoupper($valuationMethod), (float) $p->stock_qty . ' ' . $p->unit, number_format($unitCost, 2), number_format($val, 2)];
                })->toArray();

                return [
                    'title' => 'Inventory Valuation (' . strtoupper($valuationMethod) . ')',
                    'headings' => ['SKU', 'Product', 'Category', 'Method', 'Stock Qty', 'Unit Cost', 'Total Value'],
                    'rows' => $rows,
                ];

            case 'cogs':
            case 'sku_profitability':
                $items = OrderItem::with(['product.category:id,name'])
                    ->whereHas('order', fn ($q) => $q->whereNotIn('status', ['rejected', 'cancelled', 'refunded'])
                        ->when($from, fn ($x) => $x->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                        ->when($to, fn ($x) => $x->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                        ->when($channel, fn ($x) => $x->where('channel', $channel)))
                    ->whereHas('product', fn ($q) => $q->when($categoryId, fn ($x) => $x->where('category_id', $categoryId))->when($vendorId, fn ($x) => $x->where('vendor_id', $vendorId)))
                    ->get()->groupBy('product_id');

                $rows = [];
                foreach ($items as $grp) {
                    $p = $grp->first()->product;
                    if (!$p) continue;
                    $qty = $grp->sum('quantity');
                    $rev = $grp->sum('subtotal');
                    $cogs = round($qty * $p->cost_price, 2);
                    $profit = round($rev - $cogs, 2);
                    $margin = $rev > 0 ? round(($profit / $rev) * 100, 1) . '%' : '0%';
                    $rows[] = [$p->sku, $p->name, $p->category->name ?? '-', (float) $qty . ' ' . $p->unit, number_format($rev, 2), number_format($cogs, 2), number_format($profit, 2), $margin];
                }
                return [
                    'title' => $type === 'cogs' ? 'Cost of Goods Sold (COGS) Report' : 'SKU / Product Profitability Report',
                    'headings' => ['SKU', 'Product', 'Category', 'Qty Sold', 'Revenue', 'COGS', 'Gross Profit', 'Margin %'],
                    'rows' => $rows,
                ];

            case 'stock_movement':
                $rows = StockMovement::with(['product:id,sku,name,unit', 'user:id,name'])
                    ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                    ->latest()->get()->map(fn ($m) => [$m->created_at->format('Y-m-d H:i'), $m->product->sku ?? '-', $m->product->name ?? '-', strtoupper($m->type), (float) $m->quantity . ' ' . ($m->product->unit ?? ''), $m->user->name ?? '-', $m->reference ?? '-'])->toArray();
                return ['title' => 'Stock Movement & Audit Trail', 'headings' => ['Date', 'SKU', 'Product', 'Type', 'Qty', 'User', 'Reference'], 'rows' => $rows];

            case 'inventory_shrinkage':
                $rows = StockMovement::with(['product:id,sku,name,cost_price,unit', 'user:id,name'])
                    ->where(fn ($q) => $q->where('type', 'adjustment')->orWhere('reference', 'like', '%Adjustment%')->orWhere('reference', 'like', '%Shrinkage%')->orWhere('reference', 'like', '%Write-Off%'))
                    ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                    ->latest()->get()->map(fn ($m) => [$m->created_at->format('Y-m-d'), $m->product->sku ?? '-', $m->product->name ?? '-', (float) $m->quantity . ' ' . ($m->product->unit ?? ''), number_format($m->quantity * ($m->product->cost_price ?? 0), 2), $m->reference ?? '-', $m->user->name ?? '-'])->toArray();
                return ['title' => 'Inventory Shrinkage & Write-Off Report', 'headings' => ['Date', 'SKU', 'Product', 'Qty Variance', 'Cost Impact', 'Reason', 'User'], 'rows' => $rows];

            case 'inventory_ageing':
                $rows = Product::with(['category:id,name', 'movements' => fn ($q) => $q->where('type', 'in')->latest()])
                    ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))->get()->map(function ($p) {
                        $lastIn = $p->movements->first()?->created_at ?? $p->created_at;
                        $days = (int) now()->diffInDays($lastIn, true);
                        $bucket = $days <= 30 ? '0-30 Days' : ($days <= 60 ? '31-60 Days' : ($days <= 90 ? '61-90 Days' : '90+ Days'));
                        return [$p->sku, $p->name, $p->category->name ?? '-', (float) $p->stock_qty . ' ' . $p->unit, $lastIn->format('Y-m-d'), $days . ' days', $bucket];
                    })->toArray();
                return ['title' => 'Inventory Ageing Report', 'headings' => ['SKU', 'Product', 'Category', 'Stock', 'Last In', 'Age', 'Bucket'], 'rows' => $rows];

            case 'inventory_turnover':
                $prods = Product::with(['category:id,name'])->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))->get();
                $rows = $prods->map(function ($p) use ($from, $to) {
                    $sold = OrderItem::where('product_id', $p->id)->whereHas('order', fn ($q) => $q->whereNotIn('status', ['rejected', 'cancelled'])
                        ->when($from, fn ($x) => $x->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                        ->when($to, fn ($x) => $x->where('created_at', '<=', Carbon::parse($to)->endOfDay())))->sum('quantity');
                    $avgInv = max(1, ($p->stock_qty + $sold) / 2);
                    $ratio = round($sold / $avgInv, 2);
                    return [$p->sku, $p->name, $p->category->name ?? '-', (float) $sold, (float) $p->stock_qty, $ratio . 'x'];
                })->toArray();
                return ['title' => 'Inventory Turnover Report', 'headings' => ['SKU', 'Product', 'Category', 'Units Sold', 'Current Stock', 'Turnover Ratio'], 'rows' => $rows];

            // ================= ECOMMERCE SALES & RECONCILIATION =================
            case 'gross_to_net_sales':
                $rows = [];
                foreach (['pos', 'ecommerce'] as $ch) {
                    $chOrders = $orders->where('channel', $ch);
                    $gross = $chOrders->sum(fn ($o) => $o->items->sum('subtotal'));
                    $disc = $chOrders->sum('discount_amount');
                    $ref = $chOrders->sum('refund_amount');
                    $tax = $chOrders->sum('tax_amount');
                    $ship = $chOrders->sum('shipping_fee');
                    $net = $gross - $disc - $ref;
                    $rows[] = [strtoupper($ch), $chOrders->count(), number_format($gross, 2), number_format($disc, 2), number_format($ref, 2), number_format($tax, 2), number_format($ship, 2), number_format($net, 2)];
                }
                return ['title' => 'Gross-to-Net Sales Summary', 'headings' => ['Channel', 'Orders', 'Gross Sales', 'Discounts', 'Refunds', 'Tax/VAT', 'Shipping', 'Net Sales'], 'rows' => $rows];

            case 'returns_refunds':
                $rows = Order::with('user:id,name')->where(fn ($q) => $q->whereIn('status', ['refunded', 'chargeback', 'rejected', 'cancelled'])->orWhere('refund_amount', '>', 0))
                    ->latest()->get()->map(fn ($o) => [$o->created_at->format('Y-m-d'), $o->order_number, $o->customer_name ?: ($o->user->name ?? '-'), strtoupper($o->channel), strtoupper($o->status), number_format($o->total_amount, 2), number_format($o->refund_amount, 2)])->toArray();
                return ['title' => 'Returns, Refunds & Chargebacks Report', 'headings' => ['Date', 'Order #', 'Customer', 'Channel', 'Status', 'Order Total', 'Refunded'], 'rows' => $rows];

            case 'discount_usage':
                $rows = $orders->whereNotNull('discount_code')->groupBy('discount_code')->map(fn ($grp, $code) => [$code, $grp->count(), number_format($grp->sum('discount_amount'), 2), number_format($grp->sum('total_amount'), 2)])->values()->toArray();
                return ['title' => 'Discount & Coupon Usage Report', 'headings' => ['Coupon Code', 'Times Used', 'Total Discount Given', 'Total Order Value'], 'rows' => $rows];

            case 'shipping_fulfillment':
                $rows = $orders->where('delivery_type', 'delivery')->map(fn ($o) => [$o->created_at->format('Y-m-d'), $o->order_number, $o->customer_name ?: ($o->user->name ?? '-'), number_format($o->shipping_fee, 2), number_format($o->fulfillment_cost, 2), number_format($o->shipping_fee - $o->fulfillment_cost, 2)])->values()->toArray();
                return ['title' => 'Shipping & Fulfillment Cost Report', 'headings' => ['Date', 'Order #', 'Customer', 'Shipping Charged', 'Fulfillment Cost', 'Net Shipping Margin'], 'rows' => $rows];

            case 'gateway_reconciliation':
                $rows = $orders->groupBy('payment_method')->map(function ($grp, $method) {
                    $gross = $grp->sum('total_amount');
                    $fee = $grp->sum('gateway_fee');
                    return [strtoupper(str_replace('_', ' ', $method)), $grp->count(), number_format($gross, 2), number_format($fee, 2), number_format($gross - $fee, 2), $grp->where('payout_status', 'pending')->count() . ' pending'];
                })->values()->toArray();
                return ['title' => 'Payment Gateway & Payout Reconciliation', 'headings' => ['Method', 'Txns', 'Gross Amount', 'Gateway Fee', 'Net Payout', 'Pending Settlements'], 'rows' => $rows];

            case 'sales_tax':
                $rows = $orders->map(fn ($o) => [$o->created_at->format('Y-m-d'), $o->order_number, strtoupper($o->channel), number_format($o->total_amount - $o->tax_amount, 2), number_format($o->tax_amount, 2), number_format($o->total_amount, 2)])->toArray();
                return ['title' => 'Sales Tax / VAT Collection & Payable', 'headings' => ['Date', 'Order #', 'Channel', 'Taxable Amount', 'Tax / VAT Collected', 'Total'], 'rows' => $rows];

            case 'ar_ageing':
                $rows = Order::with('user:id,name')->where('payment_status', 'unpaid')->whereNotIn('status', ['rejected', 'cancelled', 'refunded'])->get()->map(function ($o) {
                    $days = (int) now()->diffInDays($o->created_at, true);
                    $bucket = $days <= 30 ? '0-30 Days' : ($days <= 60 ? '31-60 Days' : ($days <= 90 ? '61-90 Days' : '90+ Days'));
                    return [$o->order_number, $o->customer_name ?: ($o->user->name ?? '-'), $o->created_at->format('Y-m-d'), $days . ' days', $bucket, number_format($o->total_amount, 2)];
                })->toArray();
                return ['title' => 'Accounts Receivable (AR) Ageing Report', 'headings' => ['Order #', 'Customer', 'Order Date', 'Age', 'Bucket', 'Amount Due'], 'rows' => $rows];

            case 'ap_ageing':
                $rows = PurchaseOrder::with('vendor:id,name')->whereColumn('paid_amount', '<', 'total_amount')->get()->map(function ($po) {
                    $days = (int) now()->diffInDays($po->created_at, true);
                    $bucket = $days <= 30 ? '0-30 Days' : ($days <= 60 ? '31-60 Days' : ($days <= 90 ? '61-90 Days' : '90+ Days'));
                    $due = max(0, $po->total_amount - $po->paid_amount);
                    return [$po->po_number, $po->vendor->name ?? '-', $po->created_at->format('Y-m-d'), $days . ' days', $bucket, number_format($due, 2)];
                })->toArray();
                return ['title' => 'Accounts Payable (AP) Ageing Report', 'headings' => ['PO #', 'Vendor', 'PO Date', 'Age', 'Bucket', 'Amount Due'], 'rows' => $rows];

            default:
                return ['title' => 'Report', 'headings' => [], 'rows' => []];
        }
    }
}
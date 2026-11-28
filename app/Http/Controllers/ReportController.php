<?php

namespace App\Http\Controllers;

use App\Models\{Category, Order, OrderItem, Product, StockMovement, User, Vendor};
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function dashboard(Request $request)
    {
        $report = $this->buildReport($request);

        $from = $request->get('from');
        $to = $request->get('to');

        $movements = StockMovement::when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->get();

        $salesTotal = Order::where('status', '!=', 'rejected')
            ->where('status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->sum('total_amount');

        $lowStockCount = Product::whereColumn('stock_qty', '<=', 'low_stock_alert')->count();

        return response()->json([
            'sales_total' => round((float) $salesTotal, 2),
            'stock_in' => round((float) $movements->where('type', 'in')->sum('quantity'), 2),
            'stock_out' => round((float) $movements->where('type', 'out')->sum('quantity'), 2),
            'low_stock_count' => $lowStockCount,
            'report' => $report,
            'filters' => [
                'categories' => Category::select('id', 'name')->orderBy('name')->get(),
                'vendors' => Vendor::select('id', 'name')->orderBy('name')->get(),
                'grades' => User::whereNotNull('grade_class')->where('grade_class', '!=', '')->distinct()->pluck('grade_class'),
            ],
        ]);
    }

    public function exportExcel(Request $request)
    {
        $report = $this->buildReport($request);
        $filename = str_replace(' ', '-', strtolower($report['title'])) . '-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Excel opens Bangla/Indonesian/symbols cleanly
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $report['headings']);
            foreach ($report['rows'] as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportPdf(Request $request)
    {
        $report = $this->buildReport($request);
        $filename = str_replace(' ', '-', strtolower($report['title'])) . '-' . now()->format('Y-m-d') . '.pdf';

        $pdf = Pdf::loadView('reports.report_pdf', [
            'title' => $report['title'],
            'headings' => $report['headings'],
            'rows' => $report['rows'],
            'from' => $request->get('from'),
            'to' => $request->get('to'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    private function buildReport(Request $request): array
    {
        $type = $request->get('report_type', 'stock_on_hand');
        $from = $request->get('from');
        $to = $request->get('to');
        $categoryId = $request->get('category_id');
        $vendorId = $request->get('vendor_id');
        $search = trim((string) $request->get('search', ''));
        $grade = trim((string) $request->get('grade_class', ''));

        $productQuery = Product::with(['category:id,name', 'vendor:id,name'])
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")));

        switch ($type) {
            case 'stock_movement':
                $rows = StockMovement::with(['product.category:id,name', 'product.vendor:id,name', 'user:id,name'])
                    ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                    ->whereHas('product', function ($q) use ($categoryId, $vendorId, $search) {
                        $q->when($categoryId, fn ($x) => $x->where('category_id', $categoryId))
                          ->when($vendorId, fn ($x) => $x->where('vendor_id', $vendorId))
                          ->when($search !== '', fn ($x) => $x->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"));
                    })
                    ->latest()
                    ->get()
                    ->map(fn ($m) => [
                        $m->created_at->format('Y-m-d H:i'),
                        $m->product->sku ?? '-',
                        $m->product->name ?? '-',
                        strtoupper($m->type),
                        (float) $m->quantity . ' ' . ($m->product->unit ?? ''),
                        $m->user->name ?? '-',
                        $m->reference ?? '-',
                    ])->toArray();

                return [
                    'title' => 'Stock Movement Ledger',
                    'headings' => ['Date', 'SKU', 'Product', 'Type', 'Quantity', 'User', 'Reference'],
                    'rows' => $rows,
                ];

            case 'low_stock':
                $rows = (clone $productQuery)
                    ->whereColumn('stock_qty', '<=', 'low_stock_alert')
                    ->orderBy('stock_qty')
                    ->get()
                    ->map(fn ($p) => [
                        $p->sku,
                        $p->name,
                        $p->category->name ?? '-',
                        $p->vendor->name ?? '-',
                        (float) $p->stock_qty . ' ' . $p->unit,
                        (float) $p->low_stock_alert,
                        max(0, round(($p->low_stock_alert * 2) - $p->stock_qty, 2)) . ' ' . $p->unit,
                    ])->toArray();

                return [
                    'title' => 'Low Stock & Reorder Report',
                    'headings' => ['SKU', 'Product', 'Category', 'Vendor', 'Current Stock', 'Alert Level', 'Suggested Reorder'],
                    'rows' => $rows,
                ];

            case 'stock_valuation':
                $rows = (clone $productQuery)->orderBy('name')->get()->map(function ($p) {
                    $costVal = round($p->stock_qty * $p->cost_price, 2);
                    $sellVal = round($p->stock_qty * $p->sell_price, 2);
                    return [
                        $p->sku,
                        $p->name,
                        $p->category->name ?? '-',
                        (float) $p->stock_qty . ' ' . $p->unit,
                        number_format((float) $p->cost_price, 2),
                        number_format((float) $p->sell_price, 2),
                        number_format($costVal, 2),
                        number_format($sellVal, 2),
                        number_format($sellVal - $costVal, 2),
                    ];
                })->toArray();

                return [
                    'title' => 'Stock Valuation Report',
                    'headings' => ['SKU', 'Product', 'Category', 'Qty', 'Unit Cost', 'Unit Sell', 'Total Cost Value', 'Total Retail Value', 'Potential Profit'],
                    'rows' => $rows,
                ];

            case 'stock_ageing':
                $rows = (clone $productQuery)->with(['movements' => fn ($q) => $q->where('type', 'in')->latest()])
                    ->get()
                    ->map(function ($p) {
                        $lastIn = $p->movements->first()?->created_at ?? $p->created_at;
                        $days = (int) now()->diffInDays($lastIn, true);
                        $bucket = $days <= 30 ? '0-30 Days' : ($days <= 60 ? '31-60 Days' : ($days <= 90 ? '61-90 Days' : '90+ Days'));
                        return [
                            $p->sku,
                            $p->name,
                            $p->category->name ?? '-',
                            (float) $p->stock_qty . ' ' . $p->unit,
                            $lastIn->format('Y-m-d'),
                            $days . ' days',
                            $bucket,
                        ];
                    })->toArray();

                return [
                    'title' => 'Stock Ageing Report',
                    'headings' => ['SKU', 'Product', 'Category', 'Current Stock', 'Last Stock-In', 'Age (Days)', 'Age Bucket'],
                    'rows' => $rows,
                ];

            case 'stock_discrepancy':
                $rows = StockMovement::with(['product:id,sku,name,unit', 'user:id,name'])
                    ->where(function ($q) {
                        $q->where('type', 'adjustment')
                          ->orWhere('reference', 'like', '%Adjustment%')
                          ->orWhere('reference', 'like', '%Edit%')
                          ->orWhere('reference', 'like', '%Deleted%')
                          ->orWhere('reference', 'like', '%Cancelled%')
                          ->orWhere('reference', 'like', '%Rejected%');
                    })
                    ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                    ->latest()
                    ->get()
                    ->map(fn ($m) => [
                        $m->created_at->format('Y-m-d H:i'),
                        $m->product->sku ?? '-',
                        $m->product->name ?? '-',
                        strtoupper($m->type),
                        (float) $m->quantity . ' ' . ($m->product->unit ?? ''),
                        $m->user->name ?? '-',
                        $m->reference ?? '-',
                    ])->toArray();

                return [
                    'title' => 'Stock Discrepancy & Variance Report',
                    'headings' => ['Date', 'SKU', 'Product', 'Type', 'Variance Qty', 'By User', 'Reason / Reference'],
                    'rows' => $rows,
                ];

            case 'turnover_profitability':
                $soldItems = OrderItem::with(['product.category:id,name'])
                    ->whereHas('order', function ($q) use ($from, $to) {
                        $q->whereNotIn('status', ['rejected', 'cancelled'])
                          ->when($from, fn ($x) => $x->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                          ->when($to, fn ($x) => $x->where('created_at', '<=', Carbon::parse($to)->endOfDay()));
                    })
                    ->whereHas('product', function ($q) use ($categoryId, $vendorId, $search) {
                        $q->when($categoryId, fn ($x) => $x->where('category_id', $categoryId))
                          ->when($vendorId, fn ($x) => $x->where('vendor_id', $vendorId))
                          ->when($search !== '', fn ($x) => $x->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"));
                    })
                    ->get()
                    ->groupBy('product_id');

                $rows = [];
                foreach ($soldItems as $items) {
                    $p = $items->first()->product;
                    if (!$p) continue;
                    $qtySold = $items->sum('quantity');
                    $revenue = $items->sum('subtotal');
                    $cogs = round($qtySold * $p->cost_price, 2);
                    $profit = round($revenue - $cogs, 2);
                    $margin = $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0;

                    $rows[] = [
                        $p->sku,
                        $p->name,
                        $p->category->name ?? '-',
                        (float) $qtySold . ' ' . $p->unit,
                        number_format((float) $revenue, 2),
                        number_format($cogs, 2),
                        number_format($profit, 2),
                        $margin . '%',
                    ];
                }

                return [
                    'title' => 'Turnover & Profitability Report',
                    'headings' => ['SKU', 'Product', 'Category', 'Qty Sold', 'Revenue', 'COGS', 'Gross Profit', 'Margin %'],
                    'rows' => $rows,
                ];

            case 'grade_sales':
                $orders = Order::with(['user:id,name,grade_class,student_id', 'items'])
                    ->whereNotIn('status', ['rejected', 'cancelled'])
                    ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
                    ->whereHas('user', function ($q) use ($grade, $search) {
                        $q->when($grade !== '', fn ($x) => $x->where('grade_class', $grade))
                          ->when($search !== '', fn ($x) => $x->where('name', 'like', "%{$search}%")->orWhere('student_id', 'like', "%{$search}%"));
                    })
                    ->get();

                $grouped = $orders->groupBy(fn ($o) => $o->user->grade_class ?: 'Unassigned');
                $rows = [];
                foreach ($grouped as $gName => $gOrders) {
                    $qty = $gOrders->sum(fn ($o) => $o->items->sum('quantity'));
                    $rev = $gOrders->sum('total_amount');
                    $rows[] = [
                        $gName,
                        $gOrders->pluck('user_id')->unique()->count(),
                        $gOrders->count(),
                        round((float) $qty, 2),
                        number_format((float) $rev, 2),
                    ];
                }

                return [
                    'title' => 'Grade / Class-Wise Sales Report',
                    'headings' => ['Grade / Class', 'Unique Students', 'Total Orders', 'Total Qty Sold', 'Total Sales'],
                    'rows' => $rows,
                ];

            case 'stock_on_hand':
            default:
                $rows = (clone $productQuery)->orderBy('name')->get()->map(fn ($p) => [
                    $p->sku,
                    $p->name,
                    $p->category->name ?? '-',
                    $p->vendor->name ?? '-',
                    (float) $p->stock_qty . ' ' . $p->unit,
                    number_format((float) $p->cost_price, 2),
                    number_format((float) $p->sell_price, 2),
                ])->toArray();

                return [
                    'title' => 'Stock on Hand / Summary',
                    'headings' => ['SKU', 'Product', 'Category', 'Vendor', 'Stock Qty', 'Cost Price', 'Sell Price'],
                    'rows' => $rows,
                ];
        }
    }
}
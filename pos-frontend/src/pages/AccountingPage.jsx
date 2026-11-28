import { useEffect, useState } from "react";
import { Download, FileSpreadsheet, Filter, Plus, Trash2 } from "lucide-react";
import api from "../api/axios";
import { useStore } from "../context/StoreContext";

const REPORT_GROUPS = [
    {
        group: "Core Financial Statements",
        items: [
            { id: "pnl", label: "Profit & Loss" },
            { id: "balance_sheet", label: "Balance Sheet" },
            { id: "cash_flow", label: "Cash Flow Statement" },
            { id: "cash_flow_forecast", label: "Cash Flow Forecast" },
            { id: "trial_balance", label: "Trial Balance" },
            { id: "general_ledger", label: "General Ledger" },
        ],
    },
    {
        group: "Stock & Inventory Accounting",
        items: [
            { id: "inventory_valuation", label: "Inventory Valuation" },
            { id: "cogs", label: "COGS Report" },
            { id: "sku_profitability", label: "SKU Profitability" },
            { id: "stock_movement", label: "Stock Movement Trail" },
            { id: "inventory_shrinkage", label: "Shrinkage & Write-Off" },
            { id: "inventory_ageing", label: "Inventory Ageing" },
            { id: "inventory_turnover", label: "Inventory Turnover" },
        ],
    },
    {
        group: "Ecommerce Sales & Reconciliation",
        items: [
            { id: "gross_to_net_sales", label: "Gross-to-Net Sales" },
            { id: "returns_refunds", label: "Returns & Refunds" },
            { id: "discount_usage", label: "Discount & Coupons" },
            { id: "shipping_fulfillment", label: "Shipping & Fulfillment" },
            { id: "gateway_reconciliation", label: "Gateway Reconciliation" },
            { id: "sales_tax", label: "Sales Tax / VAT" },
            { id: "ar_ageing", label: "AR Ageing" },
            { id: "ap_ageing", label: "AP Ageing" },
        ],
    },
];

export default function AccountingPage() {
    const { currency, notify } = useStore();
    const sym = currency.currency_symbol;

    const [reportType, setReportType] = useState("pnl");
    const [from, setFrom] = useState("");
    const [to, setTo] = useState("");
    const [channel, setChannel] = useState("");
    const [paymentMethod, setPaymentMethod] = useState("");
    const [categoryId, setCategoryId] = useState("");
    const [vendorId, setVendorId] = useState("");
    const [valuationMethod, setValuationMethod] = useState("avg");
    const [forecastMonths, setForecastMonths] = useState(3);

    const [data, setData] = useState(null);
    const [entryForm, setEntryForm] = useState({
        entry_date: new Date().toISOString().slice(0, 10),
        category: "expense",
        account_name: "",
        amount: "",
        payment_method: "cash",
        description: "",
    });

    const buildParams = () =>
        new URLSearchParams({
            report_type: reportType,
            valuation_method: valuationMethod,
            forecast_months: String(forecastMonths),
            ...(from && { from }),
            ...(to && { to }),
            ...(channel && { channel }),
            ...(paymentMethod && { payment_method: paymentMethod }),
            ...(categoryId && { category_id: categoryId }),
            ...(vendorId && { vendor_id: vendorId }),
        }).toString();

    const load = () => {
        api.get(`/accounting/summary?${buildParams()}`).then((res) =>
            setData(res.data),
        );
    };

    useEffect(() => {
        load();
    }, [
        reportType,
        from,
        to,
        channel,
        paymentMethod,
        categoryId,
        vendorId,
        valuationMethod,
        forecastMonths,
    ]);

    const downloadFile = async (format) => {
        try {
            const endpoint =
                format === "pdf" ? "/accounting/pdf" : "/accounting/excel";
            const ext = format === "pdf" ? "pdf" : "csv";
            const res = await api.get(`${endpoint}?${buildParams()}`, {
                responseType: "blob",
            });
            const url = URL.createObjectURL(new Blob([res.data]));
            const a = document.createElement("a");
            a.href = url;
            a.download = `${reportType}-${new Date().toISOString().slice(0, 10)}.${ext}`;
            a.click();
            URL.revokeObjectURL(url);
        } catch {
            notify("Download failed", "error");
        }
    };

    const addEntry = async (e) => {
        e.preventDefault();
        try {
            await api.post("/accounting/entries", entryForm);
            setEntryForm({
                ...entryForm,
                account_name: "",
                amount: "",
                description: "",
            });
            notify("Accounting entry recorded!", "success");
            load();
        } catch (err) {
            notify(
                err.response?.data?.message || "Failed to add entry",
                "error",
            );
        }
    };

    return (
        <div className="space-y-6">
            {/* Header & Downloads */}
            <div className="flex flex-wrap justify-between items-center gap-3">
                <h1 className="text-xl font-bold text-slate-900">
                    Accounting & Financial Reports
                </h1>
                <div className="flex gap-2">
                    <button
                        onClick={() => downloadFile("pdf")}
                        className="px-3.5 py-2 bg-red-600 hover:bg-red-700 text-white rounded-xl text-xs font-semibold flex items-center gap-1.5"
                    >
                        <Download className="w-4 h-4" /> Download PDF
                    </button>
                    <button
                        onClick={() => downloadFile("excel")}
                        className="px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-semibold flex items-center gap-1.5"
                    >
                        <FileSpreadsheet className="w-4 h-4" /> Download Excel
                    </button>
                </div>
            </div>

            {/* KPIs */}
            {data?.kpis && (
                <div className="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-3">
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            POS Income
                        </div>
                        <div className="text-base font-bold text-indigo-600">
                            {sym}
                            {data.kpis.pos_income}
                        </div>
                    </div>
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            E-Com Income
                        </div>
                        <div className="text-base font-bold text-blue-600">
                            {sym}
                            {data.kpis.ecommerce_income}
                        </div>
                    </div>
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            Total Income
                        </div>
                        <div className="text-base font-bold text-emerald-600">
                            {sym}
                            {data.kpis.total_income}
                        </div>
                    </div>
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            Vendor Paid
                        </div>
                        <div className="text-base font-bold text-red-600">
                            {sym}
                            {data.kpis.vendor_paid}
                        </div>
                    </div>
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            Operating Exp
                        </div>
                        <div className="text-base font-bold text-orange-600">
                            {sym}
                            {data.kpis.operating_expenses}
                        </div>
                    </div>
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            Vendor Payable
                        </div>
                        <div className="text-base font-bold text-amber-600">
                            {sym}
                            {data.kpis.vendor_payable}
                        </div>
                    </div>
                    <div className="bg-white p-3.5 rounded-2xl border">
                        <div className="text-[11px] text-slate-500">
                            Net Profit
                        </div>
                        <div
                            className={`text-base font-bold ${data.kpis.net_profit >= 0 ? "text-emerald-600" : "text-red-600"}`}
                        >
                            {sym}
                            {data.kpis.net_profit}
                        </div>
                    </div>
                </div>
            )}

            {/* Categorized 21-Report Selector */}
            <div className="bg-white p-4 rounded-2xl border space-y-3">
                {REPORT_GROUPS.map((grp) => (
                    <div key={grp.group} className="space-y-1.5">
                        <div className="text-[11px] font-bold uppercase text-slate-400">
                            {grp.group}
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                            {grp.items.map((item) => (
                                <button
                                    key={item.id}
                                    onClick={() => setReportType(item.id)}
                                    className={`px-3 py-1.5 rounded-xl text-xs font-semibold transition ${
                                        reportType === item.id
                                            ? "bg-indigo-600 text-white"
                                            : "bg-slate-100 text-slate-600 hover:bg-slate-200"
                                    }`}
                                >
                                    {item.label}
                                </button>
                            ))}
                        </div>
                    </div>
                ))}
            </div>

            {/* Filters */}
            <div className="bg-white p-4 rounded-2xl border space-y-2">
                <div className="text-xs font-bold text-slate-500 uppercase flex items-center gap-1.5">
                    <Filter className="w-3.5 h-3.5" /> Accounting Filters
                </div>
                <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-2 text-xs">
                    <input
                        type="date"
                        value={from}
                        onChange={(e) => setFrom(e.target.value)}
                        className="p-2 border rounded-xl bg-slate-50"
                    />
                    <input
                        type="date"
                        value={to}
                        onChange={(e) => setTo(e.target.value)}
                        className="p-2 border rounded-xl bg-slate-50"
                    />
                    <select
                        value={channel}
                        onChange={(e) => setChannel(e.target.value)}
                        className="p-2 border rounded-xl bg-slate-50"
                    >
                        <option value="">All Channels</option>
                        <option value="pos">POS</option>
                        <option value="ecommerce">E-Commerce</option>
                    </select>
                    <select
                        value={paymentMethod}
                        onChange={(e) => setPaymentMethod(e.target.value)}
                        className="p-2 border rounded-xl bg-slate-50"
                    >
                        <option value="">All Methods</option>
                        <option value="cash">Cash / COD</option>
                        <option value="card">Card</option>
                        <option value="mobile_wallet">Mobile Wallet</option>
                    </select>
                    <select
                        value={categoryId}
                        onChange={(e) => setCategoryId(e.target.value)}
                        className="p-2 border rounded-xl bg-slate-50"
                    >
                        <option value="">All Categories</option>
                        {data?.filters?.categories?.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                    <select
                        value={vendorId}
                        onChange={(e) => setVendorId(e.target.value)}
                        className="p-2 border rounded-xl bg-slate-50"
                    >
                        <option value="">All Vendors</option>
                        {data?.filters?.vendors?.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.name}
                            </option>
                        ))}
                    </select>
                    <select
                        value={valuationMethod}
                        onChange={(e) => setValuationMethod(e.target.value)}
                        className="p-2 border rounded-xl bg-indigo-50/50"
                    >
                        <option value="avg">Valuation: Weighted Avg</option>
                        <option value="fifo">Valuation: FIFO</option>
                        <option value="lifo">Valuation: LIFO</option>
                    </select>
                    <select
                        value={forecastMonths}
                        onChange={(e) =>
                            setForecastMonths(Number(e.target.value))
                        }
                        className="p-2 border rounded-xl bg-indigo-50/50"
                    >
                        <option value={3}>Forecast: 3 Months</option>
                        <option value={6}>Forecast: 6 Months</option>
                        <option value={12}>Forecast: 12 Months</option>
                    </select>
                </div>
            </div>

            {/* Report Table */}
            {data?.report && (
                <div className="bg-white rounded-2xl border shadow-sm overflow-x-auto">
                    <div className="p-4 border-b flex justify-between items-center">
                        <h2 className="font-bold text-base text-slate-900">
                            {data.report.title}
                        </h2>
                        <span className="text-xs text-slate-400">
                            {data.report.rows.length} rows
                        </span>
                    </div>
                    <table className="w-full text-sm text-left">
                        <thead className="bg-slate-50 border-b text-xs uppercase text-slate-600">
                            <tr>
                                {data.report.headings.map((h, i) => (
                                    <th
                                        key={i}
                                        className="p-3 whitespace-nowrap"
                                    >
                                        {h}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {data.report.rows.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={data.report.headings.length}
                                        className="p-8 text-center text-slate-400"
                                    >
                                        No records found.
                                    </td>
                                </tr>
                            ) : (
                                data.report.rows.map((row, idx) => (
                                    <tr key={idx} className="hover:bg-slate-50">
                                        {row.map((cell, cIdx) => (
                                            <td
                                                key={cIdx}
                                                className="p-3 whitespace-nowrap text-xs sm:text-sm"
                                            >
                                                {cell}
                                            </td>
                                        ))}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            )}

            {/* Record Operating Expense / Asset / Equity / Liability */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <form
                    onSubmit={addEntry}
                    className="bg-white p-5 rounded-2xl border space-y-3"
                >
                    <h3 className="font-bold text-base flex items-center gap-2">
                        <Plus className="w-4 h-4 text-indigo-600" /> Record
                        Expense / Asset / Equity / Liability
                    </h3>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <input
                            type="date"
                            required
                            value={entryForm.entry_date}
                            onChange={(e) =>
                                setEntryForm({
                                    ...entryForm,
                                    entry_date: e.target.value,
                                })
                            }
                            className="p-2.5 border rounded-xl text-xs"
                        />
                        <select
                            value={entryForm.category}
                            onChange={(e) =>
                                setEntryForm({
                                    ...entryForm,
                                    category: e.target.value,
                                })
                            }
                            className="p-2.5 border rounded-xl text-xs"
                        >
                            <option value="expense">Operating Expense</option>
                            <option value="asset">Asset / Equipment</option>
                            <option value="liability">Loan / Liability</option>
                            <option value="equity">
                                Owner Capital / Equity
                            </option>
                        </select>
                        <input
                            required
                            placeholder="Account (e.g. Rent, Salary)"
                            value={entryForm.account_name}
                            onChange={(e) =>
                                setEntryForm({
                                    ...entryForm,
                                    account_name: e.target.value,
                                })
                            }
                            className="p-2.5 border rounded-xl text-xs"
                        />
                        <input
                            required
                            type="number"
                            step="0.01"
                            placeholder="Amount"
                            value={entryForm.amount}
                            onChange={(e) =>
                                setEntryForm({
                                    ...entryForm,
                                    amount: e.target.value,
                                })
                            }
                            className="p-2.5 border rounded-xl text-xs"
                        />
                        <input
                            placeholder="Description (optional)"
                            value={entryForm.description}
                            onChange={(e) =>
                                setEntryForm({
                                    ...entryForm,
                                    description: e.target.value,
                                })
                            }
                            className="p-2.5 border rounded-xl text-xs sm:col-span-2"
                        />
                    </div>
                    <button
                        type="submit"
                        className="w-full py-2.5 bg-indigo-600 text-white rounded-xl text-xs font-semibold"
                    >
                        Add Journal Entry
                    </button>
                </form>

                <div className="bg-white p-5 rounded-2xl border space-y-3">
                    <h3 className="font-bold text-base">
                        Recent Journal Entries
                    </h3>
                    <div className="divide-y max-h-56 overflow-y-auto text-xs">
                        {data?.entries?.map((e) => (
                            <div
                                key={e.id}
                                className="py-2 flex justify-between items-center"
                            >
                                <div>
                                    <span className="font-semibold">
                                        {e.account_name}
                                    </span>{" "}
                                    <span className="uppercase text-[10px] px-1.5 py-0.5 bg-slate-100 rounded">
                                        {e.category}
                                    </span>
                                    <div className="text-slate-400">
                                        {e.entry_date}{" "}
                                        {e.description && `• ${e.description}`}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="font-bold">
                                        {sym}
                                        {e.amount}
                                    </span>
                                    <button
                                        onClick={() =>
                                            api
                                                .delete(
                                                    `/accounting/entries/${e.id}`,
                                                )
                                                .then(load)
                                        }
                                        className="p-1 text-red-500 hover:bg-red-50 rounded"
                                    >
                                        <Trash2 className="w-3.5 h-3.5" />
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}

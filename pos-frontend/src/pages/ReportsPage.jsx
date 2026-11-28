import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { Download, FileSpreadsheet, Filter } from "lucide-react";
import api from "../api/axios";
import { useStore } from "../context/StoreContext";

export default function ReportsPage() {
    const { t } = useTranslation();
    const { currency, fetchSettings, notify } = useStore();
    const sym = currency.currency_symbol;

    const [reportType, setReportType] = useState("stock_on_hand");
    const [from, setFrom] = useState("");
    const [to, setTo] = useState("");
    const [categoryId, setCategoryId] = useState("");
    const [vendorId, setVendorId] = useState("");
    const [gradeClass, setGradeClass] = useState("");
    const [search, setSearch] = useState("");

    const [data, setData] = useState(null);

    useEffect(() => {
        fetchSettings();
    }, [fetchSettings]);

    const buildParams = () =>
        new URLSearchParams({
            report_type: reportType,
            ...(from && { from }),
            ...(to && { to }),
            ...(categoryId && { category_id: categoryId }),
            ...(vendorId && { vendor_id: vendorId }),
            ...(gradeClass && { grade_class: gradeClass }),
            ...(search && { search }),
        }).toString();

    useEffect(() => {
        api.get(`/reports/dashboard?${buildParams()}`).then((res) =>
            setData(res.data),
        );
    }, [reportType, from, to, categoryId, vendorId, gradeClass, search]);

    const downloadFile = async (format) => {
        try {
            const endpoint =
                format === "pdf" ? "/reports/pdf" : "/reports/excel";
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
        } catch (err) {
            notify("Failed to download report", "error");
        }
    };

    const showGradeReport =
        currency.enable_grade_class || currency.enable_student_id;

    const reportTabs = [
        { id: "stock_on_hand", label: "Stock on Hand" },
        { id: "stock_movement", label: "Movement / Ledger" },
        { id: "low_stock", label: "Low Stock & Reorder" },
        { id: "stock_valuation", label: "Stock Valuation" },
        { id: "stock_ageing", label: "Stock Ageing" },
        { id: "stock_discrepancy", label: "Discrepancy / Variance" },
        { id: "turnover_profitability", label: "Turnover & Profit" },
        ...(showGradeReport
            ? [{ id: "grade_sales", label: "Grade-Wise Sales" }]
            : []),
    ];

    return (
        <div className="space-y-5">
            {/* Header & Downloads */}
            <div className="flex flex-wrap justify-between items-center gap-3">
                <h1 className="text-xl font-bold text-slate-900">
                    Stock & Sales Reports
                </h1>
                <div className="flex gap-2">
                    <button
                        onClick={() => downloadFile("pdf")}
                        className="px-3.5 py-2 bg-red-600 hover:bg-red-700 text-white rounded-xl text-xs font-semibold flex items-center gap-1.5"
                    >
                        <Download className="w-4 h-4" /> {t("download_pdf")}
                    </button>
                    <button
                        onClick={() => downloadFile("excel")}
                        className="px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-semibold flex items-center gap-1.5"
                    >
                        <FileSpreadsheet className="w-4 h-4" />{" "}
                        {t("download_excel")}
                    </button>
                </div>
            </div>

            {/* KPI Summary Cards */}
            {data && (
                <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                    <div className="bg-white p-4 rounded-2xl border">
                        <div className="text-xs text-slate-500">
                            {t("sales")}
                        </div>
                        <div className="text-xl font-bold text-slate-900">
                            {sym}
                            {data.sales_total}
                        </div>
                    </div>
                    <div className="bg-white p-4 rounded-2xl border">
                        <div className="text-xs text-slate-500">
                            {t("stock_in")}
                        </div>
                        <div className="text-xl font-bold text-emerald-600">
                            +{data.stock_in}
                        </div>
                    </div>
                    <div className="bg-white p-4 rounded-2xl border">
                        <div className="text-xs text-slate-500">
                            {t("stock_out")}
                        </div>
                        <div className="text-xl font-bold text-red-600">
                            -{data.stock_out}
                        </div>
                    </div>
                    <button
                        onClick={() => setReportType("low_stock")}
                        className="bg-white p-4 rounded-2xl border text-left hover:border-amber-500 transition"
                    >
                        <div className="text-xs text-slate-500">
                            {t("low_stock")} (Click to view)
                        </div>
                        <div className="text-xl font-bold text-amber-600">
                            {data.low_stock_count}
                        </div>
                    </button>
                </div>
            )}

            {/* Report Type Selector Pills */}
            <div className="flex flex-wrap gap-2">
                {reportTabs.map((tab) => (
                    <button
                        key={tab.id}
                        onClick={() => setReportType(tab.id)}
                        className={`px-3.5 py-2 rounded-xl text-xs font-semibold transition ${
                            reportType === tab.id
                                ? "bg-indigo-600 text-white shadow-sm"
                                : "bg-white border text-slate-600 hover:bg-slate-50"
                        }`}
                    >
                        {tab.label}
                    </button>
                ))}
            </div>

            {/* Filters Bar */}
            <div className="bg-white p-4 rounded-2xl border space-y-3">
                <div className="text-xs font-bold text-slate-500 uppercase flex items-center gap-1.5">
                    <Filter className="w-3.5 h-3.5" /> Report Filters
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2.5 text-xs">
                    <input
                        placeholder="Search Product, SKU, or Student..."
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        className="p-2.5 border rounded-xl bg-slate-50"
                    />
                    <input
                        type="date"
                        title="From Date"
                        value={from}
                        onChange={(e) => setFrom(e.target.value)}
                        className="p-2.5 border rounded-xl bg-slate-50"
                    />
                    <input
                        type="date"
                        title="To Date"
                        value={to}
                        onChange={(e) => setTo(e.target.value)}
                        className="p-2.5 border rounded-xl bg-slate-50"
                    />

                    <select
                        value={categoryId}
                        onChange={(e) => setCategoryId(e.target.value)}
                        className="p-2.5 border rounded-xl bg-slate-50"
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
                        className="p-2.5 border rounded-xl bg-slate-50"
                    >
                        <option value="">All Vendors</option>
                        {data?.filters?.vendors?.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.name}
                            </option>
                        ))}
                    </select>

                    {showGradeReport ? (
                        <select
                            value={gradeClass}
                            onChange={(e) => setGradeClass(e.target.value)}
                            className="p-2.5 border rounded-xl bg-indigo-50/40"
                        >
                            <option value="">All Grades / Classes</option>
                            {data?.filters?.grades?.map((g) => (
                                <option key={g} value={g}>
                                    {g}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <button
                            onClick={() => {
                                setFrom("");
                                setTo("");
                                setCategoryId("");
                                setVendorId("");
                                setGradeClass("");
                                setSearch("");
                            }}
                            className="p-2.5 border rounded-xl font-semibold text-slate-600 hover:bg-slate-100"
                        >
                            Reset Filters
                        </button>
                    )}
                </div>
            </div>

            {/* Report Data Table */}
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
                                        No records found for the selected
                                        filters.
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
        </div>
    );
}

import { useEffect, useRef, useState } from "react";
import { useLocation } from "react-router-dom";
import { useTranslation } from "react-i18next";
import {
    Banknote,
    ChevronRight,
    CreditCard,
    Edit2,
    Filter,
    FolderTree,
    Minus,
    Plus,
    Printer,
    Search,
    Share2,
    ShoppingBag,
    Smartphone,
    Store,
    Tag,
    Trash2,
    Truck,
    X,
} from "lucide-react";
import api from "../api/axios";
import { useStore } from "../context/StoreContext";

const DEFAULT_IMG = "https://placehold.co/300x300/e2e8f0/64748b?text=No+Photo";
const PAGE_SIZE = 12;

export default function ShopPage({ user, onUserUpdate }) {
    const { t } = useTranslation();
    const location = useLocation();
    const {
        products,
        categories,
        currency,
        fetchProducts,
        fetchCategories,
        fetchSettings,
        notify,
    } = useStore();
    const sym = currency.currency_symbol;

    const [search, setSearch] = useState("");
    const [selectedCategory, setSelectedCategory] = useState("all");
    const [minPrice, setMinPrice] = useState("");
    const [maxPrice, setMaxPrice] = useState("");
    const [inStockOnly, setInStockOnly] = useState(false);
    const [sortBy, setSortBy] = useState("default");
    const [showFilters, setShowFilters] = useState(false);
    const [mobileCatsOpen, setMobileCatsOpen] = useState(false);

    const [detailProduct, setDetailProduct] = useState(null);
    const [activeImg, setActiveImg] = useState("");
    const [visibleCount, setVisibleCount] = useState(PAGE_SIZE);
    const loaderRef = useRef(null);

    const [cartOpen, setCartOpen] = useState(false);
    const [cart, setCart] = useState([]);
    const [editingOrder, setEditingOrder] = useState(null);

    const [codeInput, setCodeInput] = useState("");
    const [appliedDiscount, setAppliedDiscount] = useState(null);
    const [paymentMethod, setPaymentMethod] = useState("cash");
    const [deliveryType, setDeliveryType] = useState(
        currency.enable_pickup !== false ? "pickup" : "delivery",
    );
    const [deliveryOption, setDeliveryOption] = useState("");
    const [shippingFee, setShippingFee] = useState(0);
    const [address, setAddress] = useState(user?.saved_address || "");
    const [saveAddress, setSaveAddress] = useState(true);

    const [gatewayOpen, setGatewayOpen] = useState(false);
    const [gatewayInput, setGatewayInput] = useState("");
    const [invoiceOrder, setInvoiceOrder] = useState(null);

    useEffect(() => {
        fetchProducts();
        fetchCategories();
        fetchSettings();
    }, [fetchProducts, fetchCategories, fetchSettings]);

    useEffect(() => {
        if (user?.saved_address && !address) setAddress(user.saved_address);
    }, [user?.saved_address]);

    useEffect(() => {
        if (
            currency.enable_pickup === false &&
            currency.enable_delivery !== false
        )
            setDeliveryType("delivery");
        if (currency.delivery_options?.length > 0 && !deliveryOption) {
            setDeliveryOption(currency.delivery_options[0].name);
            setShippingFee(Number(currency.delivery_options[0].fee || 0));
        }
        if (currency.enable_cash === false) {
            if (currency.enable_card !== false) setPaymentMethod("card");
            else if (currency.enable_mobile_wallet !== false)
                setPaymentMethod("mobile_wallet");
        }
    }, [currency]);

    useEffect(() => {
        setVisibleCount(PAGE_SIZE);
    }, [search, selectedCategory, minPrice, maxPrice, inStockOnly, sortBy]);

    const openDetail = (p) => {
        setDetailProduct(p);
        setActiveImg(p.image_url || p.images?.[0]?.image_url || DEFAULT_IMG);
    };
    const maxAllowed = (p) =>
        p.max_purchase_qty
            ? Math.min(Number(p.stock_qty), Number(p.max_purchase_qty))
            : Number(p.stock_qty);
    const getUnitPrice = (p, qty) =>
        p.bulk_min_qty && p.bulk_price && qty >= Number(p.bulk_min_qty)
            ? Number(p.bulk_price)
            : Number(p.sell_price);

    const startEditingOrder = (order) => {
        setEditingOrder(order);
        setCart(
            order.items.map((i) => {
                const live = products.find((p) => p.id === i.product_id);
                return {
                    product: {
                        ...(live || {}),
                        id: i.product_id,
                        name: i.product?.name || "Product",
                        unit: live?.unit || "pcs",
                        sell_price: live?.sell_price || i.unit_price,
                        stock_qty:
                            Number(live?.stock_qty || 0) + Number(i.quantity),
                    },
                    qty: Number(i.quantity),
                };
            }),
        );
        setDeliveryType(order.delivery_type || "pickup");
        setAddress(order.shipping_address || user?.saved_address || "");
        setInvoiceOrder(null);
        setCartOpen(true);
    };

    useEffect(() => {
        if (location.state?.editOrder && products.length > 0) {
            startEditingOrder(location.state.editOrder);
            window.history.replaceState({}, document.title);
        }
    }, [location.state, products.length]);

    const mainCategories = categories.filter((c) => !c.parent_id);
    const getSubCategories = (parentId) =>
        categories.filter((c) => String(c.parent_id) === String(parentId));

    const filteredProducts = products
        .filter((p) => {
            if (p.hide_in_shop) return false;
            const q = search.toLowerCase();
            const matchSearch =
                p.name.toLowerCase().includes(q) ||
                p.sku.toLowerCase().includes(q);
            const matchCat =
                selectedCategory === "all" ||
                String(p.category_id) === String(selectedCategory) ||
                categories.some(
                    (c) =>
                        String(c.parent_id) === String(selectedCategory) &&
                        String(c.id) === String(p.category_id),
                );
            const price = Number(p.sell_price);
            return (
                matchSearch &&
                matchCat &&
                (minPrice === "" || price >= Number(minPrice)) &&
                (maxPrice === "" || price <= Number(maxPrice)) &&
                (!inStockOnly || Number(p.stock_qty) > 0)
            );
        })
        .sort((a, b) =>
            sortBy === "price_asc"
                ? Number(a.sell_price) - Number(b.sell_price)
                : sortBy === "price_desc"
                  ? Number(b.sell_price) - Number(a.sell_price)
                  : sortBy === "name_asc"
                    ? a.name.localeCompare(b.name)
                    : 0,
        );

    const visibleProducts = filteredProducts.slice(0, visibleCount);
    const hasMore = visibleCount < filteredProducts.length;

    useEffect(() => {
        if (!hasMore || !loaderRef.current) return;
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries[0].isIntersecting)
                    setVisibleCount((prev) => prev + PAGE_SIZE);
            },
            { threshold: 0.1 },
        );
        observer.observe(loaderRef.current);
        return () => observer.disconnect();
    }, [hasMore, visibleCount]);

    const showGroupedByCategory =
        selectedCategory === "all" &&
        !search &&
        sortBy === "default" &&
        minPrice === "" &&
        maxPrice === "";
    const groupedSections = mainCategories
        .map((cat) => ({
            category: cat,
            items: visibleProducts.filter(
                (p) =>
                    String(p.category_id) === String(cat.id) ||
                    getSubCategories(cat.id).some(
                        (sub) => String(sub.id) === String(p.category_id),
                    ),
            ),
        }))
        .filter((g) => g.items.length > 0);
    const uncategorized = visibleProducts.filter((p) => !p.category_id);

    const addToCart = (product) => {
        setCart((prev) => {
            const limit = maxAllowed(product);
            const existing = prev.find((i) => i.product.id === product.id);
            if (existing) {
                if (existing.qty >= limit) return prev;
                return prev.map((i) =>
                    i.product.id === product.id
                        ? { ...i, qty: Math.min(i.qty + 1, limit) }
                        : i,
                );
            }
            return [...prev, { product, qty: Math.min(1, limit) }];
        });
    };

    const updateQty = (productId, newQty) => {
        if (newQty <= 0)
            return setCart((prev) =>
                prev.filter((i) => i.product.id !== productId),
            );
        setCart((prev) =>
            prev.map((i) =>
                i.product.id === productId
                    ? { ...i, qty: Math.min(newQty, maxAllowed(i.product)) }
                    : i,
            ),
        );
    };

    const applyDiscount = async () => {
        try {
            const res = await api.post("/discount-codes/validate", {
                code: codeInput,
            });
            setAppliedDiscount(res.data);
        } catch (err) {
            setAppliedDiscount(null);
            notify(
                err.response?.data?.message || "Invalid discount code",
                "error",
            );
        }
    };

    const subtotal = cart.reduce(
        (sum, i) => sum + getUnitPrice(i.product, i.qty) * i.qty,
        0,
    );
    let discountAmt = appliedDiscount
        ? appliedDiscount.type === "percentage"
            ? subtotal * (appliedDiscount.value / 100)
            : Math.min(appliedDiscount.value, subtotal)
        : 0;
    if (appliedDiscount?.max_discount_amount)
        discountAmt = Math.min(
            discountAmt,
            Number(appliedDiscount.max_discount_amount),
        );
    const taxable = Math.max(0, subtotal - discountAmt);
    const taxAmt = taxable * (Number(currency.tax_rate || 0) / 100);
    const activeShipping =
        deliveryType === "delivery" ? Number(shippingFee || 0) : 0;
    const total = taxable + taxAmt + activeShipping;

    const submitOrder = async (payStatus = "unpaid", payRef = null) => {
        try {
            let res;
            if (editingOrder) {
                res = await api.put(`/orders/${editingOrder.id}`, {
                    delivery_type: deliveryType,
                    shipping_address:
                        deliveryType === "delivery" ? address : null,
                    items: cart.map((i) => ({
                        product_id: i.product.id,
                        quantity: i.qty,
                    })),
                });
            } else {
                res = await api.post("/checkout", {
                    channel: "ecommerce",
                    payment_method: paymentMethod,
                    payment_status: payStatus,
                    payment_reference: payRef,
                    delivery_type: deliveryType,
                    delivery_option:
                        deliveryType === "delivery" ? deliveryOption : null,
                    shipping_fee: activeShipping,
                    shipping_address:
                        deliveryType === "delivery" ? address : null,
                    save_address:
                        deliveryType === "delivery" ? saveAddress : false,
                    discount_code: appliedDiscount?.code || null,
                    items: cart.map((i) => ({
                        product_id: i.product.id,
                        quantity: i.qty,
                    })),
                });
            }
            if (saveAddress && address && onUserUpdate) {
                const updated = { ...user, saved_address: address };
                localStorage.setItem("user", JSON.stringify(updated));
                onUserUpdate(updated);
            }
            setGatewayOpen(false);
            setGatewayInput("");
            setEditingOrder(null);
            setCartOpen(false);
            setInvoiceOrder(res.data);
            setCart([]);
            setAppliedDiscount(null);
            setCodeInput("");
            fetchProducts(true);
        } catch (err) {
            notify(err.response?.data?.message || "Checkout failed", "error");
        }
    };

    const handleCheckout = () => {
        if (deliveryType === "delivery" && !address.trim())
            return notify("Please enter your delivery address", "error");
        if (!editingOrder && paymentMethod !== "cash")
            return setGatewayOpen(true);
        submitOrder("unpaid", null);
    };

    const enabledPayments = [
        ...(currency.enable_cash !== false
            ? [
                  {
                      id: "cash",
                      label: "COD",
                      details: currency.cash_details,
                      icon: Banknote,
                  },
              ]
            : []),
        ...(currency.enable_card !== false
            ? [
                  {
                      id: "card",
                      label: "Card",
                      details: currency.card_details,
                      icon: CreditCard,
                  },
              ]
            : []),
        ...(currency.enable_mobile_wallet !== false
            ? [
                  {
                      id: "mobile_wallet",
                      label: "Wallet",
                      details: currency.mobile_wallet_details,
                      icon: Smartphone,
                  },
              ]
            : []),
    ];
    const activePaymentDetails = enabledPayments.find(
        (p) => p.id === paymentMethod,
    )?.details;

    const renderCategoryTree = (onSelectClose) => (
        <div className="space-y-1">
            <button
                onClick={() => {
                    setSelectedCategory("all");
                    onSelectClose?.();
                }}
                className={`w-full text-left px-3 py-2 rounded-xl text-sm font-semibold transition ${selectedCategory === "all" ? "bg-indigo-600 text-white" : "text-slate-700 hover:bg-slate-100"}`}
            >
                All Categories
            </button>
            {mainCategories.map((cat) => {
                const subs = getSubCategories(cat.id);
                return (
                    <div key={cat.id} className="space-y-0.5">
                        <button
                            onClick={() => {
                                setSelectedCategory(String(cat.id));
                                onSelectClose?.();
                            }}
                            className={`w-full text-left px-3 py-2 rounded-xl text-sm font-medium flex items-center justify-between transition ${String(selectedCategory) === String(cat.id) ? "bg-indigo-600 text-white" : "text-slate-700 hover:bg-slate-100"}`}
                        >
                            <span className="truncate">{cat.name}</span>
                            {subs.length > 0 && (
                                <ChevronRight className="w-3.5 h-3.5 opacity-60 shrink-0" />
                            )}
                        </button>
                        {subs.length > 0 && (
                            <div className="pl-4 border-l border-slate-200 ml-3 space-y-0.5">
                                {subs.map((sub) => (
                                    <button
                                        key={sub.id}
                                        onClick={() => {
                                            setSelectedCategory(String(sub.id));
                                            onSelectClose?.();
                                        }}
                                        className={`w-full text-left px-2.5 py-1.5 rounded-lg text-xs font-medium transition ${String(selectedCategory) === String(sub.id) ? "bg-indigo-50 text-indigo-700 font-semibold" : "text-slate-500 hover:bg-slate-100"}`}
                                    >
                                        {sub.name}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                );
            })}
        </div>
    );

    const renderProductCard = (p) => (
        <div
            key={p.id}
            className="bg-white rounded-2xl border border-slate-200 p-3 flex flex-col justify-between hover:shadow-md transition space-y-2.5"
        >
            <div>
                <div
                    onClick={() => openDetail(p)}
                    className="w-full aspect-square bg-slate-50 rounded-xl overflow-hidden flex items-center justify-center p-2 border border-slate-100 mb-2 cursor-pointer"
                >
                    <img
                        src={p.image_url || DEFAULT_IMG}
                        alt={p.name}
                        loading="lazy"
                        onError={(e) => {
                            e.currentTarget.src = DEFAULT_IMG;
                        }}
                        className="w-full h-full object-contain"
                    />
                </div>
                <div className="text-[11px] text-indigo-600 font-semibold truncate">
                    {p.category?.name || "General"}
                </div>
                <h3
                    onClick={() => openDetail(p)}
                    className="font-semibold text-sm text-slate-900 line-clamp-2 cursor-pointer hover:text-indigo-600"
                >
                    {p.name}
                </h3>
                {p.bulk_min_qty && p.bulk_price && (
                    <div className="text-[10px] text-emerald-600 font-semibold mt-0.5">
                        Buy {p.bulk_min_qty}+ {p.unit} @ {sym}
                        {p.bulk_price}
                    </div>
                )}
                {p.max_purchase_qty && (
                    <div className="text-[10px] text-amber-600">
                        Max {p.max_purchase_qty} {p.unit}/order
                    </div>
                )}
            </div>
            <div className="space-y-2 pt-1">
                <div className="flex justify-between items-center">
                    <span className="font-bold text-base text-slate-900">
                        {sym}
                        {p.sell_price}
                    </span>
                    <span
                        className={`text-[11px] px-2 py-0.5 rounded-full font-medium ${Number(p.stock_qty) > 0 ? "bg-emerald-50 text-emerald-700" : "bg-red-50 text-red-600"}`}
                    >
                        {Number(p.stock_qty) > 0
                            ? `${p.stock_qty} ${p.unit}`
                            : "Out of Stock"}
                    </span>
                </div>
                <button
                    onClick={() => addToCart(p)}
                    disabled={Number(p.stock_qty) <= 0}
                    className="w-full py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-semibold transition disabled:opacity-40"
                >
                    {t("add_to_cart")}
                </button>
            </div>
        </div>
    );

    return (
        <div className="space-y-4">
            <div className="bg-white p-3.5 sm:p-4 rounded-2xl border border-slate-200 shadow-sm space-y-3">
                <div className="flex flex-wrap gap-2 items-center">
                    <button
                        onClick={() => setMobileCatsOpen(true)}
                        className="md:hidden px-3 py-2.5 border rounded-xl text-xs font-semibold flex items-center gap-1.5 bg-slate-50"
                    >
                        <FolderTree className="w-4 h-4 text-indigo-600" />{" "}
                        Categories
                    </button>
                    <div className="relative flex-1 min-w-[180px]">
                        <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-3" />
                        <input
                            type="text"
                            placeholder={t("search_products")}
                            value={search}
                            onChange={(e) => {
                                setSearch(e.target.value);
                                if (e.target.value.trim())
                                    setSelectedCategory("all");
                            }}
                            className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border rounded-xl text-sm"
                        />
                    </div>
                    <button
                        onClick={() => setShowFilters(!showFilters)}
                        className="px-3.5 py-2.5 border rounded-xl text-xs font-semibold flex items-center gap-1.5 bg-slate-50"
                    >
                        <Filter className="w-4 h-4" /> Filters
                    </button>
                    <button
                        onClick={() => setCartOpen(true)}
                        className="px-4 py-2.5 bg-indigo-600 text-white rounded-xl text-xs font-semibold flex items-center gap-2 shadow-sm"
                    >
                        <ShoppingBag className="w-4 h-4" /> Cart ({cart.length})
                        • {sym}
                        {total.toFixed(2)}
                    </button>
                </div>
                {showFilters && (
                    <div className="pt-3 border-t grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                        <input
                            type="number"
                            step="0.01"
                            placeholder={`Min Price (${sym})`}
                            value={minPrice}
                            onChange={(e) => setMinPrice(e.target.value)}
                            className="p-2 border rounded-xl"
                        />
                        <input
                            type="number"
                            step="0.01"
                            placeholder={`Max Price (${sym})`}
                            value={maxPrice}
                            onChange={(e) => setMaxPrice(e.target.value)}
                            className="p-2 border rounded-xl"
                        />
                        <select
                            value={sortBy}
                            onChange={(e) => setSortBy(e.target.value)}
                            className="p-2 border rounded-xl"
                        >
                            <option value="default">Sort: Featured</option>
                            <option value="price_asc">
                                Price: Low to High
                            </option>
                            <option value="price_desc">
                                Price: High to Low
                            </option>
                            <option value="name_asc">Name: A to Z</option>
                        </select>
                        <label className="flex items-center gap-2 p-2 border rounded-xl cursor-pointer">
                            <input
                                type="checkbox"
                                checked={inStockOnly}
                                onChange={(e) =>
                                    setInStockOnly(e.target.checked)
                                }
                            />{" "}
                            In Stock Only
                        </label>
                    </div>
                )}
            </div>

            <div className="flex flex-col md:flex-row gap-5 items-start">
                <aside className="hidden md:block w-60 shrink-0 bg-white p-4 rounded-2xl border shadow-sm sticky top-20 max-h-[80vh] overflow-y-auto">
                    <h2 className="font-bold text-xs uppercase tracking-wider text-slate-400 mb-3 px-2">
                        Categories
                    </h2>
                    {renderCategoryTree()}
                </aside>
                <div className="flex-1 w-full space-y-6">
                    {filteredProducts.length === 0 ? (
                        <div className="bg-white p-12 rounded-2xl border text-center text-sm text-slate-500">
                            No products match your filter.
                        </div>
                    ) : showGroupedByCategory ? (
                        <div className="space-y-8">
                            {groupedSections.map(({ category, items }) => (
                                <section
                                    key={category.id}
                                    className="space-y-3"
                                >
                                    <div className="flex justify-between items-center">
                                        <h2 className="font-bold text-lg text-slate-900">
                                            {category.name}
                                        </h2>
                                        <button
                                            onClick={() =>
                                                setSelectedCategory(
                                                    String(category.id),
                                                )
                                            }
                                            className="text-xs font-semibold text-indigo-600 hover:underline"
                                        >
                                            View all
                                        </button>
                                    </div>
                                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                                        {items.map(renderProductCard)}
                                    </div>
                                </section>
                            ))}
                            {uncategorized.length > 0 && (
                                <section className="space-y-3">
                                    <h2 className="font-bold text-lg text-slate-900">
                                        Other Products
                                    </h2>
                                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                                        {uncategorized.map(renderProductCard)}
                                    </div>
                                </section>
                            )}
                        </div>
                    ) : (
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                            {visibleProducts.map(renderProductCard)}
                        </div>
                    )}
                    {hasMore && (
                        <div ref={loaderRef} className="py-6 text-center">
                            <button
                                onClick={() =>
                                    setVisibleCount((prev) => prev + PAGE_SIZE)
                                }
                                className="px-5 py-2 bg-white border rounded-xl text-xs font-semibold text-slate-600"
                            >
                                Loading more...
                            </button>
                        </div>
                    )}
                </div>
            </div>

            {mobileCatsOpen && (
                <div className="fixed inset-0 z-50 bg-black/50 flex md:hidden">
                    <div className="bg-white w-72 h-full p-5 overflow-y-auto space-y-4">
                        <div className="flex justify-between items-center border-b pb-3">
                            <h2 className="font-bold text-base">Categories</h2>
                            <button
                                onClick={() => setMobileCatsOpen(false)}
                                className="p-1.5 rounded-lg"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>
                        {renderCategoryTree(() => setMobileCatsOpen(false))}
                    </div>
                    <div
                        className="flex-1"
                        onClick={() => setMobileCatsOpen(false)}
                    />
                </div>
            )}

            {detailProduct &&
                (() => {
                    const gallery = [
                        ...(detailProduct.image_url
                            ? [detailProduct.image_url]
                            : []),
                        ...(detailProduct.images || []).map(
                            (img) => img.image_url,
                        ),
                    ];
                    const allPhotos =
                        gallery.length > 0 ? gallery : [DEFAULT_IMG];
                    return (
                        <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
                            <div className="bg-white rounded-3xl max-w-lg w-full p-6 space-y-4 shadow-2xl relative max-h-[90vh] overflow-y-auto">
                                <button
                                    onClick={() => setDetailProduct(null)}
                                    className="absolute right-4 top-4 p-1.5 rounded-lg text-slate-400"
                                >
                                    <X className="w-5 h-5" />
                                </button>
                                <div className="w-full aspect-square max-h-72 bg-slate-50 rounded-2xl border flex items-center justify-center p-3 overflow-hidden">
                                    <img
                                        src={activeImg || allPhotos[0]}
                                        alt={detailProduct.name}
                                        onError={(e) => {
                                            e.currentTarget.src = DEFAULT_IMG;
                                        }}
                                        className="w-full h-full object-contain"
                                    />
                                </div>
                                {allPhotos.length > 1 && (
                                    <div className="flex gap-2 overflow-x-auto pb-1">
                                        {allPhotos.map((src, idx) => (
                                            <button
                                                key={idx}
                                                type="button"
                                                onClick={() =>
                                                    setActiveImg(src)
                                                }
                                                className={`w-16 h-16 shrink-0 rounded-xl border p-1 bg-slate-50 ${activeImg === src ? "border-indigo-600 ring-2 ring-indigo-200" : "border-slate-200"}`}
                                            >
                                                <img
                                                    src={src}
                                                    alt=""
                                                    className="w-full h-full object-contain"
                                                />
                                            </button>
                                        ))}
                                    </div>
                                )}
                                <div className="space-y-2">
                                    <div className="text-xs font-semibold text-indigo-600">
                                        {detailProduct.category?.name ||
                                            "General"}{" "}
                                        • SKU: {detailProduct.sku}
                                    </div>
                                    <h2 className="text-xl font-bold text-slate-900">
                                        {detailProduct.name}
                                    </h2>
                                    <div className="flex items-center gap-3">
                                        <span className="text-2xl font-bold text-indigo-600">
                                            {sym}
                                            {detailProduct.sell_price}
                                        </span>
                                        <span className="text-xs px-2.5 py-1 rounded-full bg-slate-100 font-medium">
                                            {detailProduct.stock_qty}{" "}
                                            {detailProduct.unit} available
                                        </span>
                                    </div>
                                    {detailProduct.bulk_min_qty &&
                                        detailProduct.bulk_price && (
                                            <div className="text-xs text-emerald-700 bg-emerald-50 px-3 py-1.5 rounded-xl font-semibold">
                                                Special Bulk Price: Buy{" "}
                                                {detailProduct.bulk_min_qty}+{" "}
                                                {detailProduct.unit} for {sym}
                                                {detailProduct.bulk_price} each
                                            </div>
                                        )}
                                    {detailProduct.description && (
                                        <div className="pt-2 border-t text-sm text-slate-600 whitespace-pre-line">
                                            {detailProduct.description}
                                        </div>
                                    )}
                                </div>
                                <button
                                    onClick={() => {
                                        addToCart(detailProduct);
                                        setDetailProduct(null);
                                        setCartOpen(true);
                                    }}
                                    disabled={
                                        Number(detailProduct.stock_qty) <= 0
                                    }
                                    className="w-full py-3 bg-indigo-600 text-white rounded-xl font-semibold disabled:opacity-40"
                                >
                                    {t("add_to_cart")}
                                </button>
                            </div>
                        </div>
                    );
                })()}

            {cartOpen && (
                <div className="fixed inset-0 z-50 bg-black/50 flex justify-end">
                    <div className="bg-white w-full max-w-md h-full p-5 flex flex-col justify-between overflow-y-auto">
                        <div className="space-y-4">
                            <div className="flex justify-between items-center border-b pb-3">
                                <h2 className="font-bold text-lg">
                                    {editingOrder
                                        ? `Editing ${editingOrder.order_number}`
                                        : "Shopping Cart"}
                                </h2>
                                <button
                                    onClick={() => setCartOpen(false)}
                                    className="p-1.5 rounded-lg"
                                >
                                    <X className="w-5 h-5" />
                                </button>
                            </div>
                            {cart.length === 0 ? (
                                <div className="text-center text-sm text-slate-400 py-12">
                                    {t("cart_empty")}
                                </div>
                            ) : (
                                <div className="space-y-3">
                                    {cart.map((item) => {
                                        const unitPrice = getUnitPrice(
                                            item.product,
                                            item.qty,
                                        );
                                        return (
                                            <div
                                                key={item.product.id}
                                                className="flex items-center justify-between gap-2 text-sm border-b pb-3"
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <div className="font-medium truncate">
                                                        {item.product.name}
                                                    </div>
                                                    <div className="text-xs text-slate-500">
                                                        {sym}
                                                        {unitPrice} × {item.qty}{" "}
                                                        {item.product.unit} ={" "}
                                                        <span className="font-semibold text-indigo-600">
                                                            {sym}
                                                            {(
                                                                unitPrice *
                                                                item.qty
                                                            ).toFixed(2)}
                                                        </span>
                                                    </div>
                                                </div>
                                                <div className="flex items-center gap-1">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            updateQty(
                                                                item.product.id,
                                                                item.qty - 1,
                                                            )
                                                        }
                                                        className="p-1 rounded-lg bg-slate-100"
                                                    >
                                                        <Minus className="w-3.5 h-3.5" />
                                                    </button>
                                                    <input
                                                        type="number"
                                                        step="0.01"
                                                        min="0.01"
                                                        max={maxAllowed(
                                                            item.product,
                                                        )}
                                                        value={item.qty}
                                                        onChange={(e) => {
                                                            const val =
                                                                parseFloat(
                                                                    e.target
                                                                        .value,
                                                                );
                                                            if (!isNaN(val))
                                                                updateQty(
                                                                    item.product
                                                                        .id,
                                                                    Math.max(
                                                                        0.01,
                                                                        val,
                                                                    ),
                                                                );
                                                        }}
                                                        className="w-14 text-center font-semibold text-xs p-1 border rounded-lg"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            updateQty(
                                                                item.product.id,
                                                                item.qty + 1,
                                                            )
                                                        }
                                                        disabled={
                                                            item.qty >=
                                                            maxAllowed(
                                                                item.product,
                                                            )
                                                        }
                                                        className="p-1 rounded-lg bg-slate-100 disabled:opacity-40"
                                                    >
                                                        <Plus className="w-3.5 h-3.5" />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            updateQty(
                                                                item.product.id,
                                                                0,
                                                            )
                                                        }
                                                        className="p-1 rounded-lg text-red-500"
                                                    >
                                                        <Trash2 className="w-4 h-4" />
                                                    </button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>

                        {cart.length > 0 && (
                            <div className="space-y-3 pt-4 border-t mt-4">
                                {!editingOrder && (
                                    <>
                                        <div className="flex gap-2">
                                            <div className="relative flex-1">
                                                <Tag className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-3" />
                                                <input
                                                    placeholder={t(
                                                        "discount_code",
                                                    )}
                                                    value={codeInput}
                                                    onChange={(e) =>
                                                        setCodeInput(
                                                            e.target.value.toUpperCase(),
                                                        )
                                                    }
                                                    className="w-full pl-8 pr-2 py-2 border rounded-xl text-xs uppercase"
                                                />
                                            </div>
                                            <button
                                                type="button"
                                                onClick={applyDiscount}
                                                className="px-3 py-2 bg-slate-800 text-white rounded-xl text-xs font-semibold"
                                            >
                                                {t("apply")}
                                            </button>
                                        </div>
                                        {appliedDiscount && (
                                            <div className="text-xs text-emerald-600 font-medium">
                                                {t("applied")}{" "}
                                                {appliedDiscount.code}: -{sym}
                                                {discountAmt.toFixed(2)}
                                            </div>
                                        )}
                                        <div className="grid grid-cols-3 gap-2">
                                            {enabledPayments.map(
                                                ({ id, label, icon: Icon }) => (
                                                    <button
                                                        key={id}
                                                        type="button"
                                                        onClick={() =>
                                                            setPaymentMethod(id)
                                                        }
                                                        className={`flex items-center justify-center gap-1 p-2 rounded-xl border text-xs font-semibold ${paymentMethod === id ? "bg-indigo-50 border-indigo-600 text-indigo-600" : "bg-white text-slate-600"}`}
                                                    >
                                                        <Icon className="w-3.5 h-3.5" />{" "}
                                                        {label}
                                                    </button>
                                                ),
                                            )}
                                        </div>
                                        {activePaymentDetails && (
                                            <div className="text-xs bg-slate-50 p-2 rounded-xl border text-slate-600">
                                                {activePaymentDetails}
                                            </div>
                                        )}
                                    </>
                                )}

                                <div className="grid grid-cols-2 gap-2">
                                    {currency.enable_pickup !== false && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setDeliveryType("pickup")
                                            }
                                            className={`flex items-center justify-center gap-1.5 p-2.5 rounded-xl border text-xs font-semibold ${deliveryType === "pickup" ? "bg-indigo-50 border-indigo-600 text-indigo-600" : "bg-white text-slate-600"}`}
                                        >
                                            <Store className="w-4 h-4" />{" "}
                                            {t("pick_up")}
                                        </button>
                                    )}
                                    {currency.enable_delivery !== false && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setDeliveryType("delivery")
                                            }
                                            className={`flex items-center justify-center gap-1.5 p-2.5 rounded-xl border text-xs font-semibold ${deliveryType === "delivery" ? "bg-indigo-50 border-indigo-600 text-indigo-600" : "bg-white text-slate-600"}`}
                                        >
                                            <Truck className="w-4 h-4" />{" "}
                                            {t("home_delivery")}
                                        </button>
                                    )}
                                </div>

                                {deliveryType === "delivery" &&
                                    currency.enable_delivery !== false && (
                                        <div className="space-y-2">
                                            {currency.delivery_options?.length >
                                                0 && (
                                                <select
                                                    value={deliveryOption}
                                                    onChange={(e) => {
                                                        const opt =
                                                            currency.delivery_options.find(
                                                                (o) =>
                                                                    o.name ===
                                                                    e.target
                                                                        .value,
                                                            );
                                                        setDeliveryOption(
                                                            e.target.value,
                                                        );
                                                        setShippingFee(
                                                            Number(
                                                                opt?.fee || 0,
                                                            ),
                                                        );
                                                    }}
                                                    className="w-full p-2.5 border rounded-xl text-xs bg-slate-50"
                                                >
                                                    {currency.delivery_options.map(
                                                        (opt, idx) => (
                                                            <option
                                                                key={idx}
                                                                value={opt.name}
                                                            >
                                                                {opt.name} (+
                                                                {sym}
                                                                {opt.fee})
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            )}
                                            <textarea
                                                placeholder={t("enter_address")}
                                                value={address}
                                                onChange={(e) =>
                                                    setAddress(e.target.value)
                                                }
                                                className="w-full p-2.5 border rounded-xl text-sm"
                                                rows={2}
                                            />
                                            <label className="flex items-center gap-2 text-xs text-slate-600">
                                                <input
                                                    type="checkbox"
                                                    checked={saveAddress}
                                                    onChange={(e) =>
                                                        setSaveAddress(
                                                            e.target.checked,
                                                        )
                                                    }
                                                />{" "}
                                                {t("save_address")}
                                            </label>
                                        </div>
                                    )}

                                {taxAmt > 0 && (
                                    <div className="flex justify-between text-xs text-slate-500">
                                        <span>
                                            Tax / VAT ({currency.tax_rate}%)
                                        </span>
                                        <span>
                                            {sym}
                                            {taxAmt.toFixed(2)}
                                        </span>
                                    </div>
                                )}
                                {activeShipping > 0 && (
                                    <div className="flex justify-between text-xs text-slate-500">
                                        <span>Delivery ({deliveryOption})</span>
                                        <span>
                                            {sym}
                                            {activeShipping.toFixed(2)}
                                        </span>
                                    </div>
                                )}
                                <div className="flex justify-between font-bold text-lg">
                                    <span>{t("total")}</span>
                                    <span>
                                        {sym}
                                        {total.toFixed(2)}
                                    </span>
                                </div>
                                <button
                                    onClick={handleCheckout}
                                    className="w-full py-3 bg-indigo-600 text-white rounded-xl font-semibold"
                                >
                                    {editingOrder
                                        ? "Update Order"
                                        : t("checkout")}
                                </button>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {gatewayOpen && (
                <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            submitOrder("paid", `GW-${Date.now()}`);
                        }}
                        className="bg-white rounded-3xl max-w-sm w-full p-6 space-y-4"
                    >
                        <h3 className="font-bold text-lg text-center">
                            {paymentMethod === "card"
                                ? "Card Payment Gateway"
                                : "Mobile Wallet Payment"}
                        </h3>
                        {activePaymentDetails && (
                            <div className="text-xs bg-indigo-50 p-2.5 rounded-xl text-indigo-700 text-center">
                                {activePaymentDetails}
                            </div>
                        )}
                        <p className="text-center text-2xl font-bold text-indigo-600">
                            {sym}
                            {total.toFixed(2)}
                        </p>
                        <input
                            required
                            placeholder={
                                paymentMethod === "card"
                                    ? "Card Number"
                                    : "Wallet Number / TrxID"
                            }
                            value={gatewayInput}
                            onChange={(e) => setGatewayInput(e.target.value)}
                            className="w-full p-3 border rounded-xl text-sm"
                        />
                        <div className="grid grid-cols-2 gap-2">
                            <button
                                type="button"
                                onClick={() => setGatewayOpen(false)}
                                className="py-2.5 border rounded-xl text-sm font-semibold"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                className="py-2.5 bg-emerald-600 text-white rounded-xl text-sm font-semibold"
                            >
                                Pay Now
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {invoiceOrder && (
                <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
                    <div className="bg-white rounded-3xl max-w-md w-full p-6 space-y-4">
                        <div className="text-center border-b pb-3">
                            <h3 className="font-bold text-lg">INVOICE</h3>
                            <p className="text-xs text-slate-500">
                                {invoiceOrder.order_number} •{" "}
                                {new Date(
                                    invoiceOrder.created_at,
                                ).toLocaleString()}
                            </p>
                        </div>
                        <div className="space-y-1 text-sm">
                            {invoiceOrder.items.map((i) => (
                                <div
                                    key={i.id}
                                    className="flex justify-between"
                                >
                                    <span>
                                        {i.product?.name} × {i.quantity}
                                    </span>
                                    <span>
                                        {sym}
                                        {i.subtotal}
                                    </span>
                                </div>
                            ))}
                        </div>
                        <div className="border-t pt-2 flex justify-between font-bold text-base">
                            <span>{t("total")}</span>
                            <span>
                                {sym}
                                {invoiceOrder.total_amount}
                            </span>
                        </div>
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2">
                            <button
                                onClick={() => window.print()}
                                className="py-2 bg-indigo-600 text-white rounded-xl text-xs font-semibold flex items-center justify-center gap-1"
                            >
                                <Printer className="w-3.5 h-3.5" /> Print
                            </button>
                            <button
                                onClick={() => {
                                    const text = `Invoice ${invoiceOrder.order_number} Total: ${sym}${invoiceOrder.total_amount}`;
                                    if (navigator.share)
                                        navigator.share({ text });
                                    else
                                        window.open(
                                            `https://wa.me/?text=${encodeURIComponent(text)}`,
                                            "_blank",
                                        );
                                }}
                                className="py-2 bg-emerald-600 text-white rounded-xl text-xs font-semibold flex items-center justify-center gap-1"
                            >
                                <Share2 className="w-3.5 h-3.5" /> Share
                            </button>
                            {invoiceOrder.status === "pending" && (
                                <button
                                    onClick={() =>
                                        startEditingOrder(invoiceOrder)
                                    }
                                    className="py-2 bg-amber-500 text-white rounded-xl text-xs font-semibold flex items-center justify-center gap-1"
                                >
                                    <Edit2 className="w-3.5 h-3.5" /> Edit
                                </button>
                            )}
                            <button
                                onClick={() => setInvoiceOrder(null)}
                                className="py-2 border rounded-xl text-xs font-semibold"
                            >
                                Close
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

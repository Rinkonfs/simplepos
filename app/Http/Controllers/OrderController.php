<?php

namespace App\Http\Controllers;

use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $query = Order::with(['items.product:id,name,sku,unit,image_url', 'user:id,name,email,phone'])->latest();

        if ($request->user()->role === 'customer') {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json($query->get());
    }

    public function checkout(Request $request)
    {
        $request->validate([
            'channel' => 'required|in:pos,ecommerce',
            'payment_method' => 'nullable|in:cash,card,mobile_wallet',
            'payment_status' => 'nullable|in:unpaid,paid',
            'payment_reference' => 'nullable|string',
            'delivery_type' => 'nullable|in:pickup,delivery',
            'shipping_address' => 'nullable|string',
            'save_address' => 'nullable|boolean',
            'discount_code' => 'nullable|string',
            'adjustment_amount' => 'nullable|numeric',
            'shipping_fee' => 'nullable|numeric|min:0',
            'fulfillment_cost' => 'nullable|numeric|min:0',
            'customer_id' => 'nullable|exists:users,id',
            'customer_name' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'delivery_option' => 'nullable|string|max:100'
        ]);

        $isStaff = in_array($request->user()->role, ['super_admin', 'seller', 'shop']);
        $adjustment = $isStaff ? (float) ($request->adjustment_amount ?? 0) : 0;
        $orderUserId = ($isStaff && $request->customer_id) ? $request->customer_id : $request->user()->id;

        if ($request->save_address && $request->shipping_address) {
            $request->user()->update(['saved_address' => $request->shipping_address]);
        }

        return DB::transaction(function () use ($request, $adjustment, $orderUserId, $isStaff) {
            $subtotalSum = 0;
            $categoryTotals = [];

            $order = Order::create([
                'order_number' => strtoupper($request->channel) . '-' . Str::upper(Str::random(6)),
                'user_id' => $orderUserId,
                'customer_name' => $isStaff ? $request->customer_name : null,
                'channel' => $request->channel,
                'payment_method' => $request->payment_method ?? 'cash',
                'payment_status' => $request->channel === 'pos' ? 'paid' : ($request->payment_status ?? 'unpaid'),
                'payment_reference' => $request->payment_reference,
                'delivery_type' => $request->delivery_type ?? 'pickup',
                'total_amount' => 0,
                'status' => $request->channel === 'pos' ? 'completed' : 'pending',
                'shipping_address' => $request->delivery_type === 'delivery' ? $request->shipping_address : null,
                'delivery_option' => $request->delivery_type === 'delivery' ? $request->delivery_option : null
            ]);

            foreach ($request->items as $item) {
                $product = Product::lockForUpdate()->findOrFail($item['product_id']);
                $qty = (float) $item['quantity'];

                if ($product->max_purchase_qty && $qty > (float) $product->max_purchase_qty) {
                    abort(422, "Max purchase limit for {$product->name} is {$product->max_purchase_qty} {$product->unit}");
                }
                if ($product->stock_qty < $qty) {
                    abort(422, "Insufficient stock for {$product->name}");
                }

                $basePrice = ($product->bulk_min_qty && $product->bulk_price && $qty >= (float) $product->bulk_min_qty)
                    ? (float) $product->bulk_price
                    : (float) $product->sell_price;

                $unitPrice = ($isStaff && isset($item['unit_price']))
                    ? (float) $item['unit_price']
                    : $basePrice;

                $subtotal = round($unitPrice * $qty, 2);
                $subtotalSum += $subtotal;

                if ($product->category_id) {
                    $categoryTotals[$product->category_id] = ($categoryTotals[$product->category_id] ?? 0) + $subtotal;
                }

                $order->items()->create([
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ]);

                $product->decrement('stock_qty', $qty);

                StockMovement::create([
                    'product_id' => $product->id,
                    'user_id' => $request->user()->id,
                    'type' => 'out',
                    'quantity' => $qty,
                    'reference' => "Order #{$order->order_number}",
                ]);
            }

            $discountAmount = 0;
            $appliedCode = null;
            if ($request->discount_code) {
                $dc = DiscountCode::where('code', strtoupper(trim($request->discount_code)))
                    ->where('is_active', true)
                    ->first();

                if ($dc) {
                    $validExpiry = !$dc->expires_at || now()->lte($dc->expires_at);
                    $validUses = !$dc->max_uses || $dc->used_count < $dc->max_uses;
                    $validCust = !$dc->customer_id || (int) $dc->customer_id === (int) $orderUserId;

                    if ($validExpiry && $validUses && $validCust) {
                        $eligibleTotal = $dc->category_id
                            ? ($categoryTotals[$dc->category_id] ?? 0)
                            : $subtotalSum;

                        if ($eligibleTotal > 0) {
                            $appliedCode = $dc->code;
                            $discountAmount = $dc->type === 'percentage'
                                ? round($eligibleTotal * ($dc->value / 100), 2)
                                : min($dc->value, $eligibleTotal);

                            if ($dc->max_discount_amount) {
                                $discountAmount = min($discountAmount, (float) $dc->max_discount_amount);
                            }

                            $dc->increment('used_count');
                        }
                    }
                }
            }

            $taxRate = (float) (Setting::where('key', 'tax_rate')->value('value') ?? 0);
            $taxableBase = max(0, $subtotalSum - $discountAmount + $adjustment);
            $taxAmount = round($taxableBase * ($taxRate / 100), 2);
            $shippingFee = (float) ($request->shipping_fee ?? 0);
            $fulfillmentCost = (float) ($request->fulfillment_cost ?? 0);
            $finalTotal = round($taxableBase + $taxAmount + $shippingFee, 2);
            $gatewayFee = in_array($order->payment_method, ['card', 'mobile_wallet']) ? round($finalTotal * 0.02, 2) : 0;

            $order->update([
                'discount_code' => $appliedCode,
                'discount_amount' => $discountAmount,
                'adjustment_amount' => $adjustment,
                'tax_amount' => $taxAmount,
                'shipping_fee' => $shippingFee,
                'fulfillment_cost' => $fulfillmentCost,
                'gateway_fee' => $gatewayFee,
                'payout_status' => $order->payment_method === 'cash' ? 'settled' : 'pending',
                'total_amount' => $finalTotal,
            ]);

            return response()->json($order->load(['items.product', 'user']), 201);
        });
    }

    public function updateOrder(Request $request, Order $order)
    {
        $isCustomer = $request->user()->role === 'customer';

        if ($isCustomer) {
            if ((int) $order->user_id !== (int) $request->user()->id) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            if ($order->status !== 'pending') {
                return response()->json(['message' => 'Order can only be edited while pending'], 422);
            }
        }

        $request->validate([
            'delivery_type' => 'required|in:pickup,delivery',
            'shipping_address' => 'nullable|string',
            'status' => $isCustomer ? 'nullable' : 'required|in:pending,accepted,ready_for_delivery,shipped,completed,rejected',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
        ]);

        return DB::transaction(function () use ($request, $order, $isCustomer) {
            foreach ($order->items as $oldItem) {
                if ($oldItem->product) {
                    $oldItem->product->increment('stock_qty', $oldItem->quantity);
                    StockMovement::create([
                        'product_id' => $oldItem->product_id,
                        'user_id' => $request->user()->id,
                        'type' => 'in',
                        'quantity' => $oldItem->quantity,
                        'reference' => "Order Edit Restore #{$order->order_number}",
                    ]);
                }
            }
            $order->items()->delete();

            $subtotalSum = 0;
            foreach ($request->items as $item) {
                $product = Product::lockForUpdate()->findOrFail($item['product_id']);
                $qty = (float) $item['quantity'];

                if ($product->max_purchase_qty && $qty > (float) $product->max_purchase_qty) {
                    abort(422, "Max purchase limit for {$product->name} is {$product->max_purchase_qty} {$product->unit}");
                }
                if ($product->stock_qty < $qty) {
                    abort(422, "Insufficient stock for {$product->name}");
                }

                $unitPrice = ($product->bulk_min_qty && $product->bulk_price && $qty >= (float) $product->bulk_min_qty)
                    ? (float) $product->bulk_price
                    : (float) $product->sell_price;

                $subtotal = round($unitPrice * $qty, 2);
                $subtotalSum += $subtotal;

                $order->items()->create([
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ]);

                $product->decrement('stock_qty', $qty);
                StockMovement::create([
                    'product_id' => $product->id,
                    'user_id' => $request->user()->id,
                    'type' => 'out',
                    'quantity' => $qty,
                    'reference' => "Order Edit #{$order->order_number}",
                ]);
            }

            $finalTotal = max(0, $subtotalSum - $order->discount_amount + $order->adjustment_amount + $order->tax_amount + $order->shipping_fee);
            $order->update([
                'delivery_type' => $request->delivery_type,
                'shipping_address' => $request->delivery_type === 'delivery' ? $request->shipping_address : null,
                'status' => $isCustomer ? $order->status : $request->status,
                'total_amount' => $finalTotal,
            ]);

            return response()->json($order->load(['items.product', 'user']));
        });
    }

    public function updateStatus(Request $request, Order $order)
    {
        $request->validate([
            'status' => 'required|in:accepted,rejected,ready_for_delivery,shipped,completed',
        ]);

        if ($order->status !== 'pending' && $request->status === 'rejected') {
            return response()->json(['message' => 'Only pending orders can be rejected'], 422);
        }
        $order->update(['status' => $request->status]);

if ($request->status === 'ready_for_delivery' && $order->user?->phone) {
    $s = Setting::pluck('value', 'key');
    if (($s['sms_enabled'] ?? '0') === '1' && !empty($s['sms_api_url'])) {
        try {
            Http::timeout(5)->get($s['sms_api_url'], [
                'api_key' => $s['sms_api_key'] ?? '',
                'senderid' => $s['sms_sender_id'] ?? '',
                'number' => $order->user->phone,
                'message' => "Hello {$order->user->name}, your order #{$order->order_number} is Ready for Delivery!",
            ]);
        } catch (\Throwable $e) {
            // Log silently so order status update still succeeds
        }
    }
}

return response()->json($order->load(['items.product', 'user']));

        return DB::transaction(function () use ($request, $order) {
            if ($request->status === 'rejected' && $order->status === 'pending') {
                foreach ($order->items as $item) {
                    if ($item->product) {
                        $item->product->increment('stock_qty', $item->quantity);
                        StockMovement::create([
                            'product_id' => $item->product_id,
                            'user_id' => $request->user()->id,
                            'type' => 'in',
                            'quantity' => $item->quantity,
                            'reference' => "Rejected Order #{$order->order_number}",
                        ]);
                    }
                }
            }

            $order->update(['status' => $request->status]);
            return response()->json($order->load(['items.product', 'user']));
        });
    }

    public function refund(Request $request, Order $order)
    {
        $data = $request->validate([
            'refund_amount' => 'required|numeric|min:0.01',
            'status' => 'required|in:refunded,chargeback',
        ]);

        return DB::transaction(function () use ($request, $order, $data) {
            if (!in_array($order->status, ['refunded', 'chargeback'])) {
                foreach ($order->items as $item) {
                    if ($item->product) {
                        $item->product->increment('stock_qty', $item->quantity);
                        StockMovement::create([
                            'product_id' => $item->product_id,
                            'user_id' => $request->user()->id,
                            'type' => 'in',
                            'quantity' => $item->quantity,
                            'reference' => ucfirst($data['status']) . " #{$order->order_number}",
                        ]);
                    }
                }
            }

            $order->update([
                'refund_amount' => $data['refund_amount'],
                'status' => $data['status'],
            ]);

            return response()->json($order->load(['items.product', 'user']));
        });
    }

    public function cancel(Request $request, Order $order)
    {
        if ($request->user()->role === 'customer' && (int) $order->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if (in_array($order->status, ['shipped', 'completed'])) {
            return response()->json(['message' => 'Shipped or delivered orders cannot be cancelled'], 422);
        }
        if (!in_array($order->status, ['pending', 'accepted', 'ready_for_delivery'])) {
            return response()->json(['message' => 'Order cannot be cancelled'], 422);
        }

        return DB::transaction(function () use ($request, $order) {
            foreach ($order->items as $item) {
                if ($item->product) {
                    $item->product->increment('stock_qty', $item->quantity);
                    StockMovement::create([
                        'product_id' => $item->product_id,
                        'user_id' => $request->user()->id,
                        'type' => 'in',
                        'quantity' => $item->quantity,
                        'reference' => "Cancelled Order #{$order->order_number}",
                    ]);
                }
            }

            $order->update(['status' => 'cancelled']);
            return response()->json($order->load(['items.product', 'user']));
        });
    }

    public function destroy(Request $request, Order $order)
    {
        if ($request->user()->role === 'customer') {
            if ((int) $order->user_id !== (int) $request->user()->id) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            if ($order->status !== 'pending') {
                return response()->json(['message' => 'You can only delete an order before it is accepted'], 422);
            }
        }

        return DB::transaction(function () use ($request, $order) {
            if (in_array($order->status, ['pending', 'accepted', 'ready_for_delivery', 'shipped'])) {
                foreach ($order->items as $item) {
                    if ($item->product) {
                        $item->product->increment('stock_qty', $item->quantity);
                        StockMovement::create([
                            'product_id' => $item->product_id,
                            'user_id' => $request->user()->id,
                            'type' => 'in',
                            'quantity' => $item->quantity,
                            'reference' => "Deleted Order #{$order->order_number}",
                        ]);
                    }
                }
            }

            $order->items()->delete();
            $order->delete();
            return response()->json(['message' => 'Order deleted']);
        });
    }
    public function bulkUpdateStatus(Request $request)
    {
        $request->validate([
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'exists:orders,id',
            'status' => 'required|in:accepted,rejected,ready_for_delivery,shipped,completed',
        ]);

        $allowedFrom = match ($request->status) {
            'accepted', 'rejected' => ['pending'],
            'ready_for_delivery' => ['accepted'],
            'shipped' => ['ready_for_delivery'],
            'completed' => ['accepted', 'shipped'],
        };

        $updated = 0;
        $skipped = 0;

        DB::transaction(function () use ($request, $allowedFrom, &$updated, &$skipped) {
            $orders = Order::with('items.product')->whereIn('id', $request->order_ids)->get();

            foreach ($orders as $order) {
                // Skip if already at target status or not in an eligible previous status
                if ($order->status === $request->status || !in_array($order->status, $allowedFrom)) {
                    $skipped++;
                    continue;
                }

                // Only delivery orders can be marked ready_for_delivery; pickup orders complete from accepted
                if ($request->status === 'ready_for_delivery' && $order->delivery_type !== 'delivery') {
                    $skipped++;
                    continue;
                }
                if ($request->status === 'completed' && $order->status === 'accepted' && $order->delivery_type === 'delivery') {
                    $skipped++;
                    continue;
                }

                if ($request->status === 'rejected' && $order->status === 'pending') {
                    foreach ($order->items as $item) {
                        if ($item->product) {
                            $item->product->increment('stock_qty', $item->quantity);
                            StockMovement::create([
                                'product_id' => $item->product_id,
                                'user_id' => $request->user()->id,
                                'type' => 'in',
                                'quantity' => $item->quantity,
                                'reference' => "Bulk Rejected #{$order->order_number}",
                            ]);
                        }
                    }
                }

                $order->update(['status' => $request->status]);
                $updated++;
            }
        });

        return response()->json([
            'message' => "Updated {$updated} order(s). Skipped {$skipped} already updated or ineligible.",
        ]);
    }
}
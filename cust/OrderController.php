<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderController extends Controller
{
    /**
     * Tampilkan daftar pesanan customer.
     */
    public function index(Request $request)
    {
        $query = Order::where('user_id', Auth::id())
            ->with(['items.variant.product.primaryImage', 'items.variant.product.images', 'payment'])
            ->latest();

        if ($request->filled('status') && $request->input('status') !== 'all') {
            if ($request->input('status') === 'ongoing') {
                $query->whereIn('status', ['pending', 'payment_review', 'confirmed', 'processing', 'ready']);
            } else {
                $query->where('status', $request->input('status'));
            }
        }

        $orders = $query->paginate(8)->withQueryString();

        // Pesanan yang sudah bisa dibayar (termasuk yang ongkirnya baru ditetapkan admin)
        $payableCount = Order::where('user_id', Auth::id())->awaitingCustomerPayment()->count();

        // Retur yang sudah disetujui dan menunggu pelanggan datang ke toko / mengirim barang
        $returnActionOrders = \App\Models\OrderReturn::with('order')
            ->where('user_id', Auth::id())
            ->awaitingCustomerAction()
            ->get()
            ->pluck('order')
            ->unique('id');

        return view('customer.orders.index', compact('orders', 'payableCount', 'returnActionOrders'));
    }

    /**
     * Tampilkan rincian detail satu pesanan.
     */
    public function show(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', Auth::id())
            ->with(['items.variant.product', 'items.returns', 'payment', 'complaints', 'returns.item'])
            ->firstOrFail();

        return view('customer.orders.show', compact('order'));
    }

    /**
     * Nota pesanan yang dapat dicetak / disimpan sebagai PDF oleh pelanggan.
     */
    public function invoice(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', Auth::id())
            ->with(['items', 'payment.verifier', 'user'])
            ->firstOrFail();

        $backUrl = route('customer.orders.show', $order->order_number);

        return view('invoices.order', compact('order', 'backUrl'));
    }

    /**
     * Batalkan pesanan oleh customer (Hanya jika status masih pending).
     */
    public function cancel(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if (!$order->canBeCancelledByCustomer()) {
            return back()->with('error', 'Pesanan ini tidak dapat dibatalkan karena sudah dalam proses atau telah diverifikasi admin.');
        }

        $validated = $request->validate([
            'cancel_reason' => ['nullable', 'string', 'max:255'],
        ]);

        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $validated) {
            // Stok yang dipotong saat checkout dikembalikan
            \App\Support\OrderStock::restore($order, "Pengembalian stok akibat pembatalan pesanan #{$order->order_number} oleh Pelanggan");

            $order->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancel_reason' => $validated['cancel_reason'] ?? 'Dibatalkan oleh Pelanggan',
            ]);
        });

        return redirect()->route('customer.orders.show', $order->order_number)
            ->with('success', 'Pesanan berhasil dibatalkan.');
    }

    /**
     * Beli lagi (Reorder): Masukkan kembali item dari pesanan lama ke dalam keranjang.
     */
    public function reorder(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', Auth::id())
            ->with(['items.variant.product'])
            ->firstOrFail();

        $cart = \App\Models\Cart::firstOrCreate(['user_id' => Auth::id()]);

        $addedCount = 0;
        $outOfStockCount = 0;

        foreach ($order->items as $item) {
            $variant = $item->variant;

            // Pastikan varian dan produk masih aktif dan tersedia
            if (!$variant || !$variant->is_active || !$variant->product || !$variant->product->is_active) {
                $outOfStockCount++;
                continue;
            }

            if ($variant->stock <= 0) {
                $outOfStockCount++;
                continue;
            }

            $cartItem = \App\Models\CartItem::where('cart_id', $cart->id)
                ->where('product_variant_id', $variant->id)
                ->first();

            $desiredQty = $item->quantity;

            if ($cartItem) {
                $newQty = min($cartItem->quantity + $desiredQty, $variant->stock);
                $cartItem->update(['quantity' => $newQty]);
            } else {
                $newQty = min($desiredQty, $variant->stock);
                \App\Models\CartItem::create([
                    'cart_id' => $cart->id,
                    'product_variant_id' => $variant->id,
                    'quantity' => $newQty,
                ]);
            }

            $addedCount++;
        }

        if ($addedCount > 0) {
            $msg = "Item dari pesanan #{$order->order_number} berhasil dimasukkan ke keranjang belanja Anda.";
            if ($outOfStockCount > 0) {
                $msg .= " (Catatan: {$outOfStockCount} varian barang tidak dapat ditambahkan karena stok habis).";
            }
            return redirect()->route('customer.cart.index')->with('success', $msg);
        }

        return back()->with('error', 'Maaf, seluruh produk dari pesanan ini sedang habis stok atau tidak aktif saat ini.');
    }
}

<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutController extends Controller
{
    /**
     * Tampilkan halaman checkout pemesanan.
     */
    public function index()
    {
        $user = Auth::user();
        $cart = Cart::where('user_id', $user->id)
            ->with(['items.variant.product'])
            ->first();

        if (!$cart || $cart->items->isEmpty()) {
            return redirect()->route('customer.cart.index')
                ->with('error', 'Keranjang belanja Anda masih kosong. Silakan pilih produk terlebih dahulu.');
        }

        // Cek apakah ada item yang melebihi stok saat ini
        foreach ($cart->items as $item) {
            if ($item->quantity > $item->variant->stock) {
                return redirect()->route('customer.cart.index')
                    ->with('error', "Stok untuk produk {$item->variant->product->name} (Ukuran: {$item->variant->name}) tidak mencukupi (Tersedia: {$item->variant->stock}). Harap sesuaikan kuantitas di keranjang.");
            }
        }

        return view('customer.checkout.index', compact('cart', 'user'));
    }

    /**
     * Proses pembuatan pesanan baru.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'shipping_name' => ['required', 'string', 'max:255'],
            'shipping_phone' => ['required', 'string', 'max:20', new \App\Rules\WhatsAppNumber()],
            'shipping_method' => ['required', 'in:pickup,delivery'],
            'shipping_address' => ['required_if:shipping_method,delivery', 'nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'shipping_address.required_if' => 'Alamat pengiriman wajib diisi jika memilih metode Delivery.',
            'shipping_phone.required' => 'Nomor WhatsApp wajib diisi.',
        ]);

        $user = Auth::user();

        return DB::transaction(function () use ($validated, $user) {
            $cart = Cart::where('user_id', $user->id)
                ->with(['items.variant.product'])
                ->lockForUpdate()
                ->first();

            if (!$cart || $cart->items->isEmpty()) {
                return redirect()->route('customer.cart.index')
                    ->with('error', 'Keranjang belanja Anda kosong.');
            }

            // Validasi ulang ketersediaan stok di dalam database transaction
            foreach ($cart->items as $item) {
                if ($item->quantity > $item->variant->stock) {
                    return redirect()->route('customer.cart.index')
                        ->with('error', "Stok untuk {$item->variant->product->name} ({$item->variant->name}) telah berubah dan tidak mencukupi.");
                }
            }

            // Hitung subtotal & total
            $subtotal = $cart->total_price;
            // Ongkir pesanan "Kirim ke Alamat" ditetapkan manual oleh admin setelah pesanan dibuat.
            // Batas bayar 24 jam baru dimulai saat ongkir ditetapkan.
            $isDelivery = $validated['shipping_method'] === 'delivery';
            $shippingCost = 0;
            $totalAmount = $subtotal + $shippingCost;

            // Generate nomor pesanan unik misal ORD-20260822-AB123
            $orderNumber = 'ORD-' . date('Ymd') . '-' . strtoupper(Str::random(5));

            // Buat pesanan baru
            $order = Order::create([
                'user_id' => $user->id,
                'order_number' => $orderNumber,
                'status' => 'pending',
                'subtotal' => $subtotal,
                'shipping_cost' => $shippingCost,
                'shipping_cost_set_at' => $isDelivery ? null : now(),
                'total_amount' => $totalAmount,
                'shipping_method' => $validated['shipping_method'],
                'shipping_name' => $validated['shipping_name'],
                'shipping_phone' => \App\Support\WhatsApp::toLocal($validated['shipping_phone']),
                'shipping_address' => $validated['shipping_method'] === 'delivery' ? $validated['shipping_address'] : 'Ambil di Kampus UKDW (Pickup)',
                'notes' => $validated['notes'] ?? null,
                'payment_expires_at' => $isDelivery ? null : now()->addHours(24),
            ]);

            // Buat snapshot item pesanan
            foreach ($cart->items as $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name' => $item->variant->product->name,
                    'variant_name' => $item->variant->name,
                    'product_price' => $item->variant->product->price,
                    'cost_price' => $item->variant->product->cost_price, // snapshot harga modal saat transaksi
                    'quantity' => $item->quantity,
                    'subtotal' => $item->subtotal,
                ]);
            }

            // Potong stok saat checkout (stok dipegang untuk pesanan ini sampai dibayar / dibatalkan)
            \App\Support\OrderStock::deduct($order, "Pemotongan stok saat checkout pesanan #{$order->order_number}");

            // Kosongkan keranjang belanja
            $cart->items()->delete();

            if ($isDelivery) {
                return redirect()->route('customer.orders.show', $order->order_number)
                    ->with('success', 'Pesanan Anda berhasil dibuat! Admin akan menentukan ongkos kirim terlebih dahulu. Setelah ongkir ditetapkan, Anda dapat melakukan pembayaran.');
            }

            return redirect()->route('customer.orders.payment', $order->order_number)
                ->with('success', 'Pesanan Anda berhasil dibuat! Silakan lakukan transfer dan upload bukti pembayaran.');
        });
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\StockHistory;
use App\Support\OrderStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    /**
     * Tampilkan daftar seluruh transaksi pesanan.
     */
    public function index(Request $request)
    {
        $query = Order::with(['user', 'items', 'payment'])->latest();

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('shipping_name', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        $orders = $query->paginate(10)->withQueryString();

        return view('admin.orders.index', compact('orders'));
    }

    /**
     * Tampilkan rincian lengkap pesanan dan bukti pembayaran.
     */
    public function show($id)
    {
        $order = Order::with(['user', 'items.variant', 'payment.verifier', 'complaints', 'returns.item', 'returns.processor', 'kasbonApprover'])->findOrFail($id);

        return view('admin.orders.show', compact('order'));
    }

    /**
     * Nota pesanan (versi admin) - template yang sama dengan pelanggan.
     */
    public function invoice($id)
    {
        $order = Order::with(['items', 'payment.verifier', 'user'])->findOrFail($id);

        $backUrl = route('admin.orders.show', $order->id);

        return view('invoices.order', compact('order', 'backUrl'));
    }

    /**
     * Tetapkan / ubah ongkos kirim untuk pesanan "Kirim ke Alamat".
     * Total tagihan diperbarui dan batas pembayaran 24 jam dimulai dari saat ini.
     */
    public function setShippingCost(Request $request, $id)
    {
        $validated = $request->validate([
            'shipping_cost' => ['required', 'integer', 'min:0', 'max:10000000'],
        ], [
            'shipping_cost.required' => 'Ongkos kirim wajib diisi (isi 0 jika gratis).',
            'shipping_cost.integer' => 'Ongkos kirim harus berupa angka tanpa titik/koma.',
            'shipping_cost.min' => 'Ongkos kirim tidak boleh negatif.',
        ]);

        $order = Order::findOrFail($id);

        if (! $order->canSetShippingCost()) {
            return back()->with('error', 'Ongkos kirim hanya dapat diatur untuk pesanan Kirim ke Alamat yang belum dibayar.');
        }

        $cost = (int) $validated['shipping_cost'];

        $order->update([
            'shipping_cost' => $cost,
            'total_amount' => (float) $order->subtotal + $cost,
            'shipping_cost_set_at' => now(),
            'payment_expires_at' => now()->addHours(24),
        ]);

        return redirect()->route('admin.orders.show', $order->id)
            ->with('success', 'Ongkos kirim pesanan #' . $order->order_number . ' ditetapkan Rp ' . number_format($cost, 0, ',', '.')
                . '. Total tagihan menjadi Rp ' . number_format((float) $order->total_amount, 0, ',', '.') . ' dan pelanggan dapat melakukan pembayaran.');
    }

    /**
     * Perbarui status pesanan (processing, ready, completed, cancelled).
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:pending,payment_review,confirmed,processing,ready,completed,cancelled,kasbon,kasbon_request'],
            'cancel_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $order = Order::with(['items.variant', 'payment'])->findOrFail($id);
        $oldStatus = $order->status;
        $newStatus = $validated['status'];

        if ($newStatus === $oldStatus) {
            return back()->with('error', 'Status pesanan tidak berubah.');
        }

        if (! $order->canTransitionTo($newStatus)) {
            $message = match (true) {
                $oldStatus === 'completed' => 'Pesanan yang sudah Selesai tidak dapat diubah atau dibatalkan. Gunakan fitur Retur bila ada barang yang perlu ditukar.',
                $oldStatus === 'cancelled' => 'Pesanan yang sudah Dibatalkan tidak dapat diubah lagi.',
                $oldStatus === 'kasbon_request' => 'Pengajuan kasbon diputuskan melalui tombol Setujui / Tolak Kasbon.',
                $oldStatus === 'kasbon' && $newStatus === 'completed' => 'Kasbon diselesaikan melalui form "Catat Pelunasan Kasbon" agar tanggal dan cara pelunasan tercatat.',
                in_array($oldStatus, ['pending', 'payment_review'], true) && in_array($newStatus, ['confirmed', 'processing', 'ready', 'completed'], true)
                    => 'Pesanan belum dibayar. Konfirmasi pesanan hanya dapat dilakukan melalui verifikasi bukti pembayaran (atau catat sebagai Kasbon Fakultas).',
                default => "Status tidak dapat diubah dari \"{$order->status_label}\" menjadi \"" . Order::labelFor($newStatus) . '".',
            };

            return back()->with('error', $message);
        }

        try {
        DB::transaction(function () use ($order, $oldStatus, $newStatus, $validated) {
            // Kasus 1: Dibatalkan. Stok dikembalikan bila sudah terpotong
            // (pesanan online sejak checkout, atau pesanan yang sudah dibayar / kasbon / selesai).
            if ($newStatus === 'cancelled') {
                OrderStock::restore($order, "Pengembalian stok akibat pembatalan pesanan #{$order->order_number} oleh Admin");

                $order->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'cancel_reason' => $validated['cancel_reason'] ?? 'Dibatalkan oleh Admin',
                ]);
            }
            // Kasus 2: Status diubah menjadi Kasbon (Fakultas) dari pesanan yang belum dibayar
            elseif ($newStatus === 'kasbon') {
                \App\Support\Kasbon::approve($order);
            }
            // Kasus 3: Perubahan status lainnya (misal confirmed, processing, ready, completed)
            else {
                // Pengaman: bila stok pesanan belum terpotong, potong sekarang (tidak akan terpotong dua kali)
                if (in_array($newStatus, ['confirmed', 'processing', 'ready', 'completed'], true)) {
                    OrderStock::deduct($order, "Pemotongan stok pesanan #{$order->order_number} saat update status");
                }

                $order->update([
                    'status' => $newStatus,
                ]);
            }
        });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->route('admin.orders.show', $order->id)
            ->with('success', "Status pesanan #{$order->order_number} berhasil diperbarui menjadi: {$order->fresh()->status_label}.");
    }
}

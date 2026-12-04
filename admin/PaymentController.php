<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Support\OrderStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    /**
     * Verifikasi & Terima Pembayaran (Validasi Bukti Transfer).
     * Stok sudah dipotong saat customer checkout, jadi di sini stok TIDAK dipotong lagi.
     * (Pesanan lama yang dibuat sebelum alur ini dan belum terpotong akan dipotong sekali di sini.)
     */
    public function verify(Request $request, $id)
    {
        $payment = Payment::with('order.items.variant')->findOrFail($id);
        $order = $payment->order;

        if ($payment->status === 'verified') {
            return back()->with('info', 'Pembayaran ini sudah diverifikasi sebelumnya.');
        }

        try {
            DB::transaction(function () use ($payment, $order) {
                // Hanya berlaku untuk pesanan lama yang stoknya belum terpotong saat checkout
                OrderStock::deduct($order, "Pengurangan stok untuk pesanan #{$order->order_number}");

                $payment->update([
                    'status' => 'verified',
                    'verified_at' => now(),
                    'verified_by' => Auth::id(),
                    'admin_note' => 'Pembayaran valid dan telah dikonfirmasi.',
                ]);

                $order->update([
                    'status' => 'confirmed',
                ]);
            });
        } catch (ValidationException $e) {
            return back()->with('error', 'Gagal verifikasi: ' . collect($e->errors())->flatten()->first());
        }

        return redirect()->route('admin.orders.show', $order->id)
            ->with('success', "Pembayaran untuk pesanan #{$order->order_number} berhasil divalidasi. Stok sudah terpotong sejak customer checkout.");
    }

    /**
     * Tolak Pembayaran (Bukti transfer tidak valid/salah nominal).
     */
    public function reject(Request $request, $id)
    {
        $validated = $request->validate([
            'admin_note' => ['required', 'string', 'max:500'],
        ], [
            'admin_note.required' => 'Wajib memberikan alasan penolakan pembayaran.',
        ]);

        $payment = Payment::with('order')->findOrFail($id);
        $order = $payment->order;

        $payment->update([
            'status' => 'rejected',
            'verified_at' => now(),
            'verified_by' => Auth::id(),
            'admin_note' => $validated['admin_note'],
        ]);

        // Status pesanan dikembalikan ke pending agar customer bisa upload ulang.
        // Stok tetap dipegang; bila tidak dibayar sampai batas waktu, pesanan batal otomatis & stok kembali.
        $order->update([
            'status' => 'pending',
        ]);

        return redirect()->route('admin.orders.show', $order->id)
            ->with('success', "Bukti pembayaran pesanan #{$order->order_number} telah ditolak dengan catatan penolakan.");
    }
}

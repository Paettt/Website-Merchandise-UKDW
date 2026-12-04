<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PaymentController extends Controller
{
    /**
     * Tampilkan form upload bukti transfer untuk pesanan tertentu.
     */
    public function create(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', Auth::id())
            ->with(['items', 'payment'])
            ->firstOrFail();

        if ($order->status !== 'pending') {
            return redirect()->route('customer.orders.show', $order->order_number)
                ->with('info', "Pesanan ini berstatus {$order->status_label} dan tidak memerlukan upload bukti pembayaran.");
        }

        if ($order->awaitingShippingCost()) {
            return redirect()->route('customer.orders.show', $order->order_number)
                ->with('info', 'Ongkos kirim pesanan ini sedang ditentukan oleh admin. Pembayaran dapat dilakukan setelah ongkir ditetapkan.');
        }

        // Data rekening bank tujuan UKDW (Data dummy demo skripsi)
        $bankAccounts = [
            [
                'bank' => 'Bank Mandiri',
                'number' => '137-00-1234567-8',
                'holder' => 'UKDW Merchandise Store',
            ],
            [
                'bank' => 'Bank BCA',
                'number' => '037-8899-771',
                'holder' => 'UKDW Official Merchandise',
            ],
            [
                'bank' => 'Bank BNI',
                'number' => '023-4567-890',
                'holder' => 'Universitas Kristen Duta Wacana',
            ],
        ];

        return view('customer.payments.create', compact('order', 'bankAccounts'));
    }

    /**
     * Simpan file bukti transfer pembayaran.
     */
    public function store(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if ($order->status !== 'pending') {
            return redirect()->route('customer.orders.show', $order->order_number)
                ->with('error', 'Status pesanan tidak memungkinkan untuk upload bukti pembayaran.');
        }

        if ($order->awaitingShippingCost()) {
            return redirect()->route('customer.orders.show', $order->order_number)
                ->with('error', 'Ongkos kirim belum ditetapkan admin. Pembayaran belum dapat dilakukan.');
        }

        // Validasi: Pembayaran Cash hanya diizinkan untuk metode pengiriman Ambil di Kampus (Pickup)
        if ($request->input('payment_method') === 'cash' && $order->shipping_method !== 'pickup') {
            return back()->withErrors([
                'payment_method' => 'Metode pembayaran Cash / Tunai hanya tersedia untuk metode pengiriman Ambil di Kampus (Pickup). Untuk pengiriman ke alamat (Delivery), silakan gunakan QRIS atau Transfer Bank.',
            ])->withInput();
        }

        $validated = $request->validate([
            'payment_method' => ['required', 'in:transfer_bank,qris,cash'],
            'bank_name' => ['required_if:payment_method,transfer_bank', 'nullable', 'string', 'max:100'],
            'account_name' => ['required', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'min:1'],
            'proof_image' => [
                $request->input('payment_method') === 'cash' ? 'nullable' : 'required',
                'image', 'mimes:jpeg,png,jpg,webp', 'max:2048',
            ],
        ], [
            'payment_method.required' => 'Metode pembayaran wajib dipilih.',
            'bank_name.required_if' => 'Nama bank pengirim wajib diisi untuk pembayaran Transfer Bank.',
            'account_name.required' => 'Nama pembayar/pemilik rekening wajib diisi.',
            'proof_image.required' => 'File bukti transfer/pembayaran wajib diupload.',
            'proof_image.max' => 'Ukuran file gambar maksimal 2MB.',
            'proof_image.image' => 'File bukti transfer harus berupa gambar (JPG, PNG, WEBP).',
        ]);

        // Simpan file bukti pembayaran jika ada
        $path = null;
        if ($request->hasFile('proof_image')) {
            $path = $request->file('proof_image')->store('payments', 'public');
        }

        // Tentukan nama bank / metode pencatatan
        $bankName = match($validated['payment_method']) {
            'cash' => 'Cash / Tunai',
            'qris' => 'QRIS UKDW',
            default => $validated['bank_name'] ?? 'Transfer Bank',
        };

        // Simpan atau update record pembayaran
        Payment::updateOrCreate(
            ['order_id' => $order->id],
            [
                'payment_method' => $validated['payment_method'],
                'bank_name' => $bankName,
                'account_name' => $validated['account_name'],
                'account_number' => $validated['account_number'] ?? null,
                'amount' => $validated['amount'],
                'proof_image' => $path,
                'status' => 'pending',
            ]
        );

        // Ubah status pesanan menjadi payment_review (menunggu verifikasi admin)
        $order->update([
            'status' => 'payment_review',
        ]);

        return redirect()->route('customer.orders.show', $order->order_number)
            ->with('success', 'Informasi pembayaran berhasil dikirim! Pesanan Anda sedang menunggu verifikasi dari Admin.');
    }
}

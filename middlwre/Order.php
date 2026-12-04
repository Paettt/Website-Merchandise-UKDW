<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'order_number',
        'status',
        'stock_deducted',
        'subtotal',
        'shipping_cost',
        'shipping_cost_set_at',
        'total_amount',
        'shipping_method',
        'shipping_name',
        'shipping_phone',
        'shipping_address',
        'notes',
        'payment_expires_at',
        'cancelled_at',
        'cancel_reason',
        'kasbon_unit',
        'kasbon_approved_by',
        'kasbon_approved_at',
        'kasbon_paid_at',
        'kasbon_paid_method',
        'kasbon_paid_note',
    ];

    protected function casts(): array
    {
        return [
            'stock_deducted' => 'boolean',
            'subtotal' => 'decimal:2',
            'shipping_cost' => 'decimal:2',
            'shipping_cost_set_at' => 'datetime',
            'total_amount' => 'decimal:2',
            'payment_expires_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'kasbon_approved_at' => 'datetime',
            'kasbon_paid_at' => 'datetime',
        ];
    }

    /**
     * Relasi ke User (N : 1)
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Admin / pengelola yang menyetujui kasbon fakultas.
     */
    public function kasbonApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'kasbon_approved_by');
    }

    /**
     * Relasi ke OrderItem (1 : N)
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Relasi ke Payment (1 : 1)
     */
    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    /**
     * Relasi ke Complaint (1 : N)
     */
    public function complaints(): HasMany
    {
        return $this->hasMany(Complaint::class);
    }

    /**
     * Relasi ke pengajuan retur barang (1 : N)
     */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class);
    }

    /**
     * Aturan perpindahan status yang boleh dilakukan admin lewat form "Perbarui Status".
     *
     * - Pending / Menunggu Verifikasi tidak bisa langsung dikonfirmasi dari sini:
     *   konfirmasi hanya lewat verifikasi bukti pembayaran, agar tidak ada pesanan
     *   yang "lolos" tanpa bukti bayar. Pengecualiannya Kasbon Fakultas.
     * - Status hanya maju (tidak bisa mundur).
     * - Selesai dan Dibatalkan adalah status akhir: tidak bisa diubah / dibatalkan lagi.
     * - Pengajuan kasbon dari kasir hanya diputuskan lewat tombol Setujui / Tolak,
     *   dan kasbon hanya diselesaikan lewat "Catat Pelunasan" (agar tanggal & cara pelunasan tercatat).
     */
    public const STATUS_TRANSITIONS = [
        'pending' => ['kasbon', 'cancelled'],
        'payment_review' => ['kasbon', 'cancelled'],
        'confirmed' => ['processing', 'ready', 'completed', 'cancelled'],
        'processing' => ['ready', 'completed', 'cancelled'],
        'ready' => ['completed', 'cancelled'],
        'kasbon_request' => [],
        'kasbon' => ['cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /** Cara pelunasan kasbon fakultas. */
    public const KASBON_PAID_METHODS = [
        'transfer_bank' => 'Transfer Bank',
        'cash' => 'Tunai',
        'qris' => 'QRIS',
        'debit' => 'Kartu Debit',
    ];

    public const EXPIRED_CANCEL_REASON = 'Batas waktu pembayaran 24 jam telah berakhir (Dibatalkan otomatis oleh sistem)';

    /**
     * Batalkan semua pesanan "Menunggu Pembayaran" yang melewati batas bayar.
     * Pesanan pending belum memotong stok, jadi tidak ada stok yang perlu dikembalikan.
     * Dipanggil oleh middleware pada setiap request (tidak bergantung pada scheduler/cron)
     * dan oleh perintah `php artisan orders:cancel-expired`.
     *
     * @return int jumlah pesanan yang dibatalkan
     */
    public static function cancelExpired(): int
    {
        $expired = static::query()
            ->where('status', 'pending')
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<=', now())
            ->get();

        foreach ($expired as $order) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($order) {
                // Stok yang dipotong saat checkout dikembalikan karena pesanan tidak dibayar
                \App\Support\OrderStock::restore($order, "Pengembalian stok: pesanan #{$order->order_number} melewati batas waktu pembayaran");

                $order->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'cancel_reason' => self::EXPIRED_CANCEL_REASON,
                ]);
            });
        }

        return $expired->count();
    }

    /**
     * Apakah stok pesanan ini sedang terpotong (dipegang).
     * Pesanan online: dipotong saat checkout. Pesanan lama yang sudah dibayar/kasbon/selesai juga dianggap terpotong.
     */
    public function hasStockDeducted(): bool
    {
        return (bool) $this->stock_deducted
            || in_array($this->status, ['confirmed', 'processing', 'ready', 'completed', 'kasbon'], true);
    }

    /** Status tujuan yang diperbolehkan dari status saat ini. */
    public function allowedNextStatuses(): array
    {
        return self::STATUS_TRANSITIONS[$this->status] ?? [];
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, $this->allowedNextStatuses(), true);
    }

    /** Label status untuk kode status apa pun (dipakai di pilihan form). */
    public static function labelFor(string $status): string
    {
        $order = new static;
        $order->status = $status;

        return $order->status_label;
    }

    /**
     * Helper untuk label status pesanan dalam bahasa Indonesia.
     */
    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'pending' => 'Menunggu Pembayaran',
            'payment_review' => 'Menunggu Verifikasi',
            'confirmed' => 'Dikonfirmasi',
            'processing' => 'Sedang Diproses',
            'ready' => 'Siap Diambil/Dikirim',
            'completed' => 'Selesai',
            'kasbon_request' => 'Menunggu Persetujuan Kasbon',
            'kasbon' => 'Kasbon (Fakultas)',
            'cancelled' => 'Dibatalkan',
            default => ucfirst($this->status),
        };
    }

    /**
     * Helper warna badge status Bootstrap.
     */
    public function getStatusBadgeAttribute(): string
    {
        return match ($this->status) {
            'pending' => 'st-waiting',
            'payment_review' => 'st-review',
            'confirmed' => 'st-confirmed',
            'processing' => 'st-processing',
            'ready' => 'st-ready',
            'completed' => 'st-success',
            'kasbon_request' => 'st-review',
            'kasbon' => 'st-kasbon',
            'cancelled' => 'st-danger',
            default => 'st-neutral',
        };
    }

    /**
     * Cek apakah pesanan bisa dibatalkan oleh customer (hanya jika status masih pending).
     */
    public function canBeCancelledByCustomer(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Status pembayaran untuk cap pada nota: [label, kelas warna dari palet status].
     * Kasbon fakultas ditandai BELUM LUNAS (sesuai wawancara pengelola).
     */
    public function invoiceStamp(): array
    {
        return match (true) {
            $this->status === 'cancelled' => ['DIBATALKAN', 'st-danger'],
            $this->status === 'kasbon_request' => ['MENUNGGU PERSETUJUAN KASBON', 'st-review'],
            $this->status === 'kasbon' => ['BELUM LUNAS (KASBON)', 'st-kasbon'],
            in_array($this->status, ['confirmed', 'processing', 'ready', 'completed'], true) => ['LUNAS', 'st-success'],
            $this->status === 'payment_review' => ['MENUNGGU VERIFIKASI', 'st-review'],
            $this->awaitingShippingCost() => ['MENUNGGU ONGKIR', 'st-waiting'],
            default => ['BELUM DIBAYAR', 'st-waiting'],
        };
    }

    /**
     * Nota dianggap "lunas/final" bila pembayaran sudah diverifikasi atau dicatat kasbon.
     */
    public function isInvoiceFinal(): bool
    {
        return in_array($this->status, ['confirmed', 'processing', 'ready', 'completed', 'kasbon'], true);
    }

    /**
     * Pesanan ini (pernah) merupakan kasbon fakultas: sedang diajukan, belum lunas, atau sudah dilunasi.
     */
    public function isKasbon(): bool
    {
        return in_array($this->status, ['kasbon_request', 'kasbon'], true)
            || $this->kasbon_approved_at !== null
            || $this->kasbon_paid_at !== null;
    }

    public function getKasbonPaidMethodLabelAttribute(): ?string
    {
        return $this->kasbon_paid_method ? (self::KASBON_PAID_METHODS[$this->kasbon_paid_method] ?? ucfirst($this->kasbon_paid_method)) : null;
    }

    /**
     * Pesanan yang sudah bisa (dan perlu) dibayar pelanggan:
     * status pending dan ongkir sudah final (Ambil di Kampus, atau ongkir sudah ditetapkan admin).
     */
    public function scopeAwaitingCustomerPayment($query)
    {
        return $query->where('status', 'pending')
            ->where(function ($q) {
                $q->where('shipping_method', '!=', 'delivery')
                  ->orWhereNotNull('shipping_cost_set_at');
            });
    }

    /**
     * Pesanan "Kirim ke Alamat" yang ongkos kirimnya belum ditetapkan admin.
     * Selama status ini, pelanggan belum dapat melakukan pembayaran.
     */
    public function awaitingShippingCost(): bool
    {
        return $this->status === 'pending'
            && $this->shipping_method === 'delivery'
            && $this->shipping_cost_set_at === null;
    }

    /**
     * Admin masih boleh menetapkan/mengubah ongkir selama pelanggan belum mengirim bukti bayar.
     */
    public function canSetShippingCost(): bool
    {
        return $this->status === 'pending' && $this->shipping_method === 'delivery';
    }

    /**
     * Cek apakah pelanggan masih dapat mengajukan retur untuk pesanan ini.
     * Retur hanya untuk pesanan yang sudah selesai (barang sudah diterima)
     * dan masih memiliki item dengan sisa jumlah yang dapat diretur.
     */
    public function canRequestReturn(): bool
    {
        return $this->status === 'completed'
            && $this->items->contains(fn ($item) => $item->returnable_quantity > 0);
    }

    /**
     * Ringkasan nama produk dalam pesanan (contoh: "Kaos UKDW, New Blair Bag").
     */
    public function getProductsSummaryAttribute(): string
    {
        return $this->items->pluck('product_name')->filter()->unique()->implode(', ');
    }
}

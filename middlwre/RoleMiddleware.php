<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     * Memastikan user memiliki role yang sesuai.
     *
     * Penggunaan: middleware('role:admin'), middleware('role:customer'), atau middleware('role:cashier,admin')
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        // Normalisasi role jika ada pemisah koma dalam argumen (cth: 'cashier,admin')
        $allowedRoles = [];
        foreach ($roles as $role) {
            foreach (explode(',', $role) as $r) {
                $trimmed = trim($r);
                if ($trimmed !== '') {
                    $allowedRoles[] = $trimmed;
                }
            }
        }

        $userRole = auth()->user()->role;

        // Admin selalu diizinkan mengakses menu kasir toko untuk kemudahan demo/supervisi
        if (in_array('cashier', $allowedRoles) && $userRole === 'admin') {
            return $next($request);
        }

        if (!in_array($userRole, $allowedRoles)) {
            // Jika admin mencoba mengakses halaman aksi customer (cart, checkout, order), alihkan dengan pesan informatif
            if (in_array('customer', $allowedRoles) && $userRole === 'admin') {
                return redirect()->route('customer.home')->with('info', 'Akun Administrator hanya memiliki hak pratinjau etalase toko. Transaksi pembelian hanya dapat dilakukan oleh akun pelanggan.');
            }

            abort(403, 'Anda tidak memiliki akses ke halaman ini.');
        }

        return $next($request);
    }
}

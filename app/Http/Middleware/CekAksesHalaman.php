<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\AksesHalaman;
use App\Support\SinkronAksesOtomatis;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menjaga URL halaman: user hanya boleh membuka route yang centang "Lihat"-nya
 * dimiliki salah satu role-nya (aturan di App\Support\AksesHalaman).
 *
 * Didaftarkan juga sebagai persistent middleware Livewire (AppServiceProvider),
 * jadi aksi /livewire/update dari halaman itu ikut dicek — bukan hanya saat
 * halaman pertama kali dibuka.
 *
 * Tanpa hak = selalu 403, dan dicatat ke storage/logs/akses-halaman-*.log supaya centang yang
 * kurang mudah dicari. Hak diatur hanya dari Role Control, tidak ada saklar di .env.
 */
class CekAksesHalaman
{
    public function handle(Request $request, Closure $next): Response
    {
        // Sesudah deploy yang mengubah AppMenu/AksiRole, permission baru dibuat otomatis
        // (sekali, request pertama) — tak perlu menjalankan akses:sinkron manual.
        SinkronAksesOtomatis::pastikan();

        $user = Auth::user();
        if (!$user) {
            return $next($request);
        }

        $route = $request->route()?->getName();
        if (AksesHalaman::boleh($user, $route)) {
            return $next($request);
        }

        $this->catat($user, $route, $request);

        abort(403, 'Anda tidak memiliki akses ke halaman ini.');
    }

    /** Satu catatan per user + route per hari — aksi Livewire berulang tidak membanjiri log. */
    private function catat(User $user, ?string $route, Request $request): void
    {
        $kunci = 'akses-halaman:' . $user->id . ':' . ($route ?? '-') . ':' . now()->format('Ymd');
        if (!Cache::add($kunci, 1, now()->endOfDay())) {
            return;
        }

        Log::channel('akses')->warning('Akses di luar hak', [
            'user_id' => $user->id,
            'user' => $user->myuser_name ?? $user->name ?? null,
            'roles' => $user->getRoleNames()->implode(', '),
            'route' => $route,
            'dikenal' => $route ? AksesHalaman::dikenal($route) : false,
            'url' => $request->fullUrl(),
        ]);
    }
}

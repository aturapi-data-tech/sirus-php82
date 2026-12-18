<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * Horizon = worker + dasbor antrean Redis (pengiriman SATUSEHAT di belakang layar).
 * Dasbor /horizon untuk IT/admin; petugas memakai halaman Monitoring SATUSEHAT.
 */
class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * Siapa boleh membuka /horizon: HANYA user login ber-role Admin, di env MANA PUN.
     *
     * Bawaan Horizon membuka dasbor untuk SIAPA SAJA bila APP_ENV=local — dan APP_ENV
     * produksi SIRUS masih `local` (catatan rilis RBAC 11-26). Karena itu pengecualian
     * env local dibuang di sini.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn ($request) => Gate::check('viewHorizon', [$request->user()]));
    }

    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => $user !== null && $user->hasRole('Admin'));
    }
}

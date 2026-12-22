<?php

namespace App\Support\Pacs;

use Carbon\Carbon;
use Livewire\Attributes\Url;

/**
 * Filter Bulanan / Harian untuk halaman PACS (tampilan: <x-filter-periode>).
 * Halaman pemakai mengisi MODE_AWAL ('bulanan' | 'harian').
 */
trait FilterPeriode
{
    #[Url(as: 'mode')]
    public string $filterMode = '';

    #[Url(as: 'bln')]
    public string $filterBulan = ''; // mm/yyyy

    #[Url(as: 'tgl')]
    public string $filterTanggal = ''; // dd/mm/yyyy

    public function mountFilterPeriode(): void
    {
        $this->filterMode = in_array($this->filterMode, ['bulanan', 'harian', 'semua'], true) ? $this->filterMode : static::MODE_AWAL;
        $this->filterBulan = $this->filterBulan ?: now()->format('m/Y');
        $this->filterTanggal = $this->filterTanggal ?: now()->format('d/m/Y');
    }

    public function resetPeriode(): void
    {
        $this->reset('filterMode', 'filterBulan', 'filterTanggal');
        $this->mountFilterPeriode();
    }

    /** @return array{Carbon, Carbon}|null  [awal, batas akhir (tidak termasuk)]; null = belum lengkap diketik */
    protected function periode(): ?array
    {
        // '!' = bagian yang tidak diketik mulai dari awal. Tanpa itu "02/2026" yang dibuka tanggal 31 menjadi Maret.
        [$nilai, $format] = $this->filterMode === 'harian' ? [$this->filterTanggal, 'd/m/Y'] : [$this->filterBulan, 'm/Y'];
        if (! Carbon::canBeCreatedFromFormat(trim($nilai), $format)) {
            return null;
        }
        $awal = Carbon::createFromFormat("!{$format}", trim($nilai));

        return [$awal, $this->filterMode === 'harian' ? $awal->copy()->addDay() : $awal->copy()->addMonth()];
    }
}

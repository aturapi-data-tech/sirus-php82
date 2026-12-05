<?php

/**
 * Pelunasan Klaim BPJS & Kronis (bundel per bulan) — LIST.
 *
 * Alur: pilih BULAN → tab → semua transaksi belum lunas pada bulan & tab itu
 * tampil → matikan saklar nota yang pending/dispute → "Lunaskan Klaim Bulan" →
 * seluruh nota lain (semua halaman) ditutup sekaligus ke akun konfigurasi GRR
 * (5.1K6, BUKAN akun kas — pola Forms; uang cair dicatat di Penerimaan Kas TU).
 * Salah proses dibatalkan utuh lewat "Riwayat Pelunasan Bulanan".
 * Proses & pembaliknya: ⚡pelunasan-klaim-bulanan.blade.php.
 *
 * Empat tab, dua sumbu pemisah:
 *   RJ / UGD / RI  → klaim_status = 'BPJS', dipisah per jalur karena klaim BPJS
 *                    diajukan & dibayar terpisah antar jalur.
 *   KRONIS         → klaim_status = 'KRONIS' (obat kronis BPJS), semua jalur —
 *                    tagihannya berdiri sendiri, jadi diberi tab sendiri.
 *
 * Ganti tab mengosongkan pilihan supaya satu proses pembayaran tidak pernah
 * mencampur jalur maupun jenis klaim.
 *
 * Pembayaran pasien umum ada di komponen terpisah:
 *   ⚡pembayaran-piutang-pasien.blade.php
 *
 * Baris & rumus sisa memakai PiutangPasienTrait — sama persis dengan laporan
 * monitoring piutang. LIST tidak menulis DB; tombol hanya kirim event.
 */

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use App\Http\Traits\Manajemen\Rs\Tu\PiutangPasienTrait;

new class extends Component {
    use WithPagination, PiutangPasienTrait;

    public string $tab = 'RJ';           // RJ | UGD | RI (klaim BPJS) | KRONIS
    public string $filterBulan = '';     // mm/yyyy
    public int $itemsPerPage = 25;

    /** Nota yang TIDAK ikut dilunasi (pending/dispute): "JALUR|NO" => sisa. Default kosong = semua ikut. */
    public array $dikecualikan = [];

    /** 'belum' = nota belum lunas (bisa dilunasi) | 'lunas' = lunas lewat piutang tahun ini (riwayat / hapus). */
    public string $tampil = 'belum';

    public function gantiTampil(string $tampil): void
    {
        $this->tampil = $tampil === 'lunas' ? 'lunas' : 'belum';
        $this->kosongkanPilihan();
        $this->resetPage();
    }

    /** Buka jendela Riwayat satu nota (cetak ulang / hapus salah bayar) di komponen pembayaran. */
    public function bukaRiwayat(string $jalur, string $noTransaksi): void
    {
        $this->dispatch('piutang.openRiwayat', jalur: $jalur, no: $noTransaksi);
    }

    public function mount(): void
    {
        $this->filterBulan = Carbon::now()->format('m/Y');
    }

    public function updatedFilterBulan(): void { $this->kosongkanPilihan(); $this->resetPage(); }
    public function updatedItemsPerPage(): void { $this->resetPage(); }

    /** Ganti tab — pilihan dikosongkan supaya jalur/jenis klaim tak tercampur. */
    public function gantiTab(string $tab): void
    {
        $this->tab = in_array($tab, ['RJ', 'UGD', 'RI', 'KRONIS'], true) ? $tab : 'RJ';
        $this->kosongkanPilihan();
        $this->resetPage();
    }

    /** Tab KRONIS lintas jalur; tab lain dibatasi jalurnya. */
    protected function jalurAktif(): string
    {
        return $this->tab === 'KRONIS' ? '' : $this->tab;
    }

    /** Kategori klaim yang ditagihkan pada tab aktif. */
    protected function klaimAktif(): string
    {
        return $this->tab === 'KRONIS' ? 'KRONIS' : 'BPJS';
    }

    /** Label tab untuk judul & pesan. */
    protected function labelTab(): string
    {
        return [
            'RJ' => 'BPJS Rawat Jalan',
            'UGD' => 'BPJS UGD',
            'RI' => 'BPJS Rawat Inap',
            'KRONIS' => 'Obat Kronis',
        ][$this->tab] ?? $this->tab;
    }

    public function resetFilters(): void
    {
        $this->filterBulan = Carbon::now()->format('m/Y');
        $this->tampil = 'belum';
        $this->kosongkanPilihan();
        $this->resetPage();
    }

    /* ── Pengecualian nota (klaim pending / dispute) ── */
    public function toggle(string $jalur, string $noTransaksi, int $sisa): void
    {
        $kunci = $jalur . '|' . $noTransaksi;

        if (array_key_exists($kunci, $this->dikecualikan)) {
            unset($this->dikecualikan[$kunci]);
            return;
        }

        $this->dikecualikan[$kunci] = $sisa;
    }

    public function kosongkanPilihan(): void
    {
        $this->dikecualikan = [];
    }

    #[Computed]
    public function totalDikecualikan(): int
    {
        return (int) array_sum($this->dikecualikan);
    }

    /* ── Kirim ke komponen pelunasan bulanan ── */
    public function lunaskanBulan(): void
    {
        if (!$this->awalBulan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi Bulan Klaim dulu (mm/yyyy).');
            return;
        }

        $this->dispatch('klaim.openLunasBulan', tab: $this->tab, bulan: $this->filterBulan, dikecualikan: array_keys($this->dikecualikan));
    }

    public function bukaRiwayatPelunasan(): void
    {
        $this->dispatch('klaim.openRiwayatBatch', tab: $this->tab);
    }

    #[On('piutang.paid')]
    public function refreshAfterPaid(): void
    {
        $this->piutangForgetSummary($this->awalBulan(), $this->akhirBulan(), $this->jalurAktif(), $this->klaimAktif(), '');
        $this->kosongkanPilihan();
        unset($this->summary, $this->rows, $this->rowsLunas, $this->jumlahLunas, $this->totalDikecualikan);
        $this->resetPage();
    }

    /* ── Rentang bulan filter ── */
    protected function awalBulan(): ?Carbon
    {
        try {
            return Carbon::createFromFormat('!m/Y', $this->filterBulan)->startOfMonth();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function akhirBulan(): ?Carbon
    {
        return $this->awalBulan()?->copy()->endOfMonth();
    }

    /** Baris pada halaman yang sedang tampil. */
    protected function barisAktif()
    {
        return collect($this->rows->items());
    }

    /* ── Data: piutang pada bulan & tab terpilih ── */
    #[Computed]
    public function rows()
    {
        $page = Paginator::resolveCurrentPage();
        $perPage = $this->itemsPerPage;

        $barisHalaman = $this->piutangPageItems(
            $this->awalBulan(), $this->akhirBulan(),
            $this->jalurAktif(), $this->klaimAktif(), '',
            $perPage, $page,
        );

        $this->isiDokterRiLeveling($barisHalaman);

        return new LengthAwarePaginator(
            $barisHalaman, $this->summary['jumlah'], $perPage, $page, ['path' => request()->url()],
        );
    }

    /* ── Data: nota LUNAS lewat piutang tahun ini pada bulan & tab terpilih ── */
    #[Computed]
    public function jumlahLunas(): int
    {
        return $this->lunasPiutangJumlah($this->awalBulan(), $this->akhirBulan(), $this->jalurAktif(), $this->klaimAktif());
    }

    #[Computed]
    public function rowsLunas()
    {
        $page = Paginator::resolveCurrentPage();
        $perPage = $this->itemsPerPage;

        $barisHalaman = $this->lunasPiutangPageItems(
            $this->awalBulan(), $this->akhirBulan(),
            $this->jalurAktif(), $this->klaimAktif(),
            $perPage, $page,
        );

        $this->isiDokterRiLeveling($barisHalaman);

        return new LengthAwarePaginator(
            $barisHalaman, $this->jumlahLunas, $perPage, $page, ['path' => request()->url()],
        );
    }

    #[Computed]
    public function summary(): array
    {
        return $this->piutangSummary(
            $this->awalBulan(), $this->akhirBulan(),
            $this->jalurAktif(), $this->klaimAktif(), '',
        );
    }

};
?>

<div>
    <x-page-title
        title="Pelunasan Klaim BPJS & Kronis"
        subtitle="Lunasi tagihan belum lunas per bulan — tab BPJS RJ / UGD / RI dan Obat Kronis" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TAB JALUR --}}
            <div class="pt-2">
                <x-tabs>
                    <x-tab :active="$tab === 'RJ'" wire:click="gantiTab('RJ')">BPJS Rawat Jalan</x-tab>
                    <x-tab :active="$tab === 'UGD'" wire:click="gantiTab('UGD')">BPJS UGD</x-tab>
                    <x-tab :active="$tab === 'RI'" wire:click="gantiTab('RI')">BPJS Rawat Inap</x-tab>
                    <x-tab :active="$tab === 'KRONIS'" wire:click="gantiTab('KRONIS')">Obat Kronis</x-tab>
                </x-tabs>
            </div>

            {{-- CARA PAKAI — panel biru standar, default tertutup --}}
            <details class="p-3 mt-2 text-sm border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-800/40">
                <summary class="font-semibold text-blue-800 cursor-pointer dark:text-blue-300">
                    Cara Pakai — Pelunasan Klaim Bulanan
                </summary>
                <div class="mt-2 text-blue-900/80 dark:text-blue-200/80">
                    <ul class="ml-4 space-y-1.5 list-disc">
                        <li>Pilih <strong>tab</strong> dan <strong>Bulan Klaim</strong>. Semua nota belum lunas bulan itu tampil; saklar menyala = ikut dilunasi.</li>
                        <li>Matikan saklar nota yang <strong>pending / dispute</strong> (belum dibayar BPJS bulan itu) — nota tersebut tetap menjadi piutang.</li>
                        <li><strong>Lunaskan Klaim Bulan</strong> menutup SEMUA nota yang menyala (semua halaman, bukan hanya halaman ini) sekaligus ke akun konfigurasi —
                            bukan akun kas, sama dengan SIRUS lama: tab RJ → <strong>GRL (4.1I1)</strong>, RI / UGD / Kronis → <strong>GRR (5.1K6)</strong>. Isi No. FPK / Berita Acara di keterangan.</li>
                        <li>Ketik <strong>Uang Cair dari BPJS</strong> dan akun kas penerimanya di jendela yang sama — otomatis tercatat di Penerimaan Kas TU
                            ("PENCAIRAN BPJS … BULAN mm/yyyy"). Selisih tagihan RS dan uang cair menjadi untung/rugi layanan BPJS (tampil sebelum diproses).</li>
                        <li>Salah proses: <strong>Riwayat Pelunasan Bulanan</strong> → batalkan satu proses utuh (tahun berjalan, butuh hak hapus pembayaran piutang).
                            Satu nota yang salah cukup dihapus lewat tombol <strong>Riwayat</strong> di nota tersebut (tab Lunas lewat Piutang).</li>
                        <li>Batal Transaksi di kasir menolak selama masih ada pembayaran piutang — batalkan pelunasannya dulu dari sini.</li>
                    </ul>
                </div>
            </details>

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 py-3 mt-2 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">

                    <div>
                        <x-input-label value="Status Nota" />
                        <x-tabs variant="pill" class="mt-1">
                            <x-tab :active="$tampil === 'belum'" wire:click="gantiTampil('belum')">Belum Lunas</x-tab>
                            <x-tab :active="$tampil === 'lunas'" wire:click="gantiTampil('lunas')"
                                title="Nota yang lunas lewat menu piutang tahun ini — buka riwayat untuk cetak ulang / hapus salah bayar">
                                Lunas lewat Piutang · {{ now()->year }}
                            </x-tab>
                        </x-tabs>
                    </div>

                    <div class="w-40">
                        <x-input-label value="Bulan Klaim" />
                        <x-text-input wire:model.live.debounce.500ms="filterBulan" placeholder="mm/yyyy"
                            class="block w-full mt-1" />
                    </div>

                    @php
                        $keteranganTab = $tab === 'KRONIS'
                            ? 'Menampilkan tagihan <strong>Obat Kronis</strong> (semua jalur)'
                            : 'Menampilkan piutang <strong>BPJS</strong> jalur <strong>' . ['RJ' => 'Rawat Jalan', 'UGD' => 'UGD', 'RI' => 'Rawat Inap'][$tab] . '</strong>';
                    @endphp
                    <div class="text-sm text-muted dark:text-gray-400">
                        {!! $keteranganTab !!} pada bulan {{ $filterBulan }}.
                    </div>

                    <div class="flex items-center gap-2 ml-auto">
                        <x-toolbar-refresh-reset :label="null" />

                        <div class="w-20">
                            <x-select-input wire:model.live="itemsPerPage" class="text-sm" title="Per halaman">
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                    </div>
                </div>
            </div>

            {{-- BAR PILIHAN (tab Belum Lunas) / ringkasan (tab Lunas) --}}
            @if ($tampil === 'lunas')
            <div class="flex flex-wrap items-center gap-3 px-4 py-3 mt-4 text-sm border rounded-2xl bg-canvas border-hairline text-muted dark:border-gray-700 dark:bg-gray-900 dark:text-gray-400">
                {{ number_format($this->jumlahLunas, 0, ',', '.') }} nota {{ $tab }} {{ $filterBulan }} lunas lewat menu piutang pada {{ now()->year }}.
                Klik <strong class="text-ink dark:text-gray-200">Riwayat</strong> untuk cetak ulang kwitansi atau menghapus pembayaran yang salah.
            </div>
            @else
            <div class="flex flex-wrap items-center gap-3 px-4 py-3 mt-4 border rounded-2xl bg-canvas border-hairline dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center gap-2 px-4 py-2 border rounded-xl whitespace-nowrap bg-brand-green/5 border-brand-green/25 dark:bg-brand-lime/10 dark:border-brand-lime/25">
                    <span class="text-[11px] font-semibold tracking-wide uppercase text-muted dark:text-gray-400">
                        Dilunasi {{ number_format(max(0, $this->summary['jumlah'] - count($dikecualikan)), 0, ',', '.') }} Nota
                    </span>
                    <span class="text-2xl font-bold leading-none text-brand-green dark:text-brand-lime">
                        Rp {{ number_format(max(0, $this->summary['sisa'] - $this->totalDikecualikan), 0, ',', '.') }}
                    </span>
                </div>

                <div class="text-sm text-muted dark:text-gray-400">
                    Piutang {{ $tab }} {{ $filterBulan }}: Rp {{ number_format($this->summary['sisa'], 0, ',', '.') }}
                    · {{ number_format($this->summary['jumlah'], 0, ',', '.') }} transaksi
                    @if (count($dikecualikan) > 0)
                        · <span class="text-amber-700 dark:text-amber-300">dikecualikan {{ count($dikecualikan) }} nota (Rp {{ number_format($this->totalDikecualikan, 0, ',', '.') }})</span>
                    @endif
                </div>

                <div class="flex items-center gap-2 ml-auto">
                    <x-secondary-button type="button" wire:click="bukaRiwayatPelunasan"
                        title="Daftar proses pelunasan bulanan tahun ini — batalkan bila salah proses">
                        <x-ikon nama="riwayat" /> Riwayat Pelunasan Bulanan
                    </x-secondary-button>
                    @if (count($dikecualikan) > 0)
                        <x-secondary-button type="button" wire:click="kosongkanPilihan"><x-ikon nama="kembalikan" /> Ikutkan semua</x-secondary-button>
                    @endif
                    @can('piutang.bayar')
                        <x-primary-button type="button" wire:click="lunaskanBulan"
                            wire:loading.attr="disabled" wire:target="lunaskanBulan">
                            <x-ikon nama="proses" />
                            Lunaskan Klaim Bulan {{ $filterBulan }}
                        </x-primary-button>
                    @endcan
                </div>
            </div>
            @endif

            {{-- TABEL --}}
            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-full text-sm -mt-2 border-separate border-spacing-y-2">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-4 py-3 w-24">{{ $tampil === 'lunas' ? 'Status' : 'Ikut' }}</th>
                                <th class="px-5 py-3">Pasien</th>
                                <th class="px-4 py-3">Kunjungan</th>
                                <th class="px-4 py-3">Rincian Tagihan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($tampil === 'lunas')
                            @forelse ($this->rowsLunas as $row)
                                @php
                                    $kunci = $row->jalur . '|' . $row->no_transaksi;
                                    $jalurLabel = ['RJ' => 'Rawat Jalan', 'UGD' => 'UGD', 'RI' => 'Rawat Inap'][$row->jalur] ?? $row->jalur;
                                    $jalurVariant = ['RJ' => 'info', 'UGD' => 'danger', 'RI' => 'purple'][$row->jalur] ?? 'gray';
                                @endphp
                                <tr wire:key="piutang-lunas-{{ $kunci }}"
                                    class="transition shadow-sm rounded-2xl ring-1 ring-hairline bg-canvas dark:bg-gray-900 dark:ring-gray-700">

                                    <td class="px-4 py-4 align-top rounded-l-2xl">
                                        <x-badge variant="success">LUNAS</x-badge>
                                    </td>

                                    <td class="px-5 py-4 align-top">
                                        <x-list.identitas-pasien
                                            :regNo="$row->reg_no"
                                            :nama="$row->reg_name"
                                            :sex="$row->sex"
                                            :tglLahir="$row->birth_date"
                                            :alamat="$row->address" />
                                    </td>

                                    <td class="px-4 py-4 space-y-0.5 align-top">
                                        <x-badge :variant="$jalurVariant" class="whitespace-nowrap">{{ $jalurLabel }}</x-badge>

                                        @if (filled($row->unit))
                                            <div class="font-semibold leading-tight text-brand dark:text-emerald-400">{{ $row->unit }}</div>
                                        @endif

                                        <div class="text-sm leading-tight text-muted dark:text-gray-400">{{ $row->dokter }}</div>

                                        <div class="mt-0.5">
                                            <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        </div>

                                        @if (filled($row->tgl_masuk))
                                            <div class="text-xs leading-tight text-muted dark:text-gray-500">Masuk: {{ $row->tgl_masuk }}</div>
                                            <div class="text-xs leading-tight text-muted dark:text-gray-500">Keluar: {{ $row->tgl }}</div>
                                        @else
                                            <div class="text-xs leading-tight text-muted dark:text-gray-500">{{ $row->tgl }}</div>
                                        @endif

                                        <div class="font-mono text-xs leading-tight text-muted-soft">No. {{ $row->no_transaksi }}</div>
                                    </td>

                                    <td class="px-4 py-4 align-top whitespace-nowrap rounded-r-2xl">
                                        <div class="space-y-1 text-sm min-w-[12rem]">
                                            <div class="flex justify-between gap-4">
                                                <span class="text-muted dark:text-gray-400">Dibayar lewat piutang</span>
                                                <span class="font-medium text-body dark:text-gray-300">{{ number_format($row->dibayar_piutang, 0, ',', '.') }}</span>
                                            </div>
                                            <div class="flex justify-between gap-4">
                                                <span class="text-muted dark:text-gray-400">Jumlah pembayaran</span>
                                                <span class="text-body dark:text-gray-300">{{ $row->kali_bayar }}×</span>
                                            </div>
                                            <div class="flex justify-between gap-4 pt-1.5 mt-1.5 border-t border-hairline dark:border-gray-700">
                                                <span class="font-semibold text-success">Lunas</span>
                                                <span class="font-semibold text-success">{{ $row->tgl_lunas ?: '-' }}</span>
                                            </div>
                                            <div class="flex justify-end pt-1">
                                                <x-outline-button type="button" class="!px-3 !py-1 text-xs"
                                                    wire:click="bukaRiwayat('{{ $row->jalur }}', '{{ $row->no_transaksi }}')"
                                                    title="Lihat pembayaran nota ini — cetak ulang / hapus salah bayar">
                                                    <x-ikon nama="riwayat" /> Riwayat
                                                </x-outline-button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                                        Tidak ada nota pada tab ini bulan {{ $filterBulan }} yang lunas lewat menu piutang pada {{ now()->year }}.
                                    </td>
                                </tr>
                            @endforelse
                            @else
                            @forelse ($this->rows as $row)
                                @php
                                    $kunci = $row->jalur . '|' . $row->no_transaksi;
                                    $dicentang = !array_key_exists($kunci, $dikecualikan);
                                    $jalurLabel = ['RJ' => 'Rawat Jalan', 'UGD' => 'UGD', 'RI' => 'Rawat Inap'][$row->jalur] ?? $row->jalur;
                                    $jalurVariant = ['RJ' => 'info', 'UGD' => 'danger', 'RI' => 'purple'][$row->jalur] ?? 'gray';
                                @endphp
                                <tr wire:key="piutang-bayar-{{ $kunci }}"
                                    class="transition rounded-2xl shadow-sm ring-1 bg-canvas hover:shadow-md dark:bg-gray-900
                                        {{ $dicentang ? 'ring-brand-green/60 bg-brand-green/5 dark:ring-brand-lime/50' : 'ring-hairline hover:bg-surface-soft dark:ring-gray-700 dark:hover:bg-gray-800' }}">

                                    <td class="px-4 py-4 align-top rounded-l-2xl">
                                        <x-toggle :current="$dicentang ? '1' : '0'" trueValue="1" falseValue="0"
                                            :wireClick="'toggle(\'' . $row->jalur . '\', \'' . $row->no_transaksi . '\', ' . (int) $row->sisa . ')'"
                                            title="Nyala = ikut dilunasi · Mati = dikecualikan (klaim pending / dispute)" />
                                    </td>

                                    <td class="px-5 py-4 align-top">
                                        <x-list.identitas-pasien
                                            :regNo="$row->reg_no"
                                            :nama="$row->reg_name"
                                            :sex="$row->sex"
                                            :tglLahir="$row->birth_date"
                                            :alamat="$row->address" />
                                    </td>

                                    <td class="px-4 py-4 space-y-0.5 align-top">
                                        <x-badge :variant="$jalurVariant" class="whitespace-nowrap">{{ $jalurLabel }}</x-badge>

                                        @if (filled($row->unit))
                                            <div class="font-semibold leading-tight text-brand dark:text-emerald-400">{{ $row->unit }}</div>
                                        @endif

                                        <div class="text-sm leading-tight text-muted dark:text-gray-400">{{ $row->dokter }}</div>

                                        <div class="mt-0.5">
                                            <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        </div>

                                        @if (filled($row->tgl_masuk))
                                            <div class="text-xs leading-tight text-muted dark:text-gray-500">Masuk: {{ $row->tgl_masuk }}</div>
                                            <div class="text-xs leading-tight text-muted dark:text-gray-500">Keluar: {{ $row->tgl }}</div>
                                        @else
                                            <div class="text-xs leading-tight text-muted dark:text-gray-500">{{ $row->tgl }}</div>
                                        @endif

                                        <div class="font-mono text-xs leading-tight text-muted-soft">No. {{ $row->no_transaksi }}</div>
                                    </td>

                                    <td class="px-4 py-4 align-top whitespace-nowrap rounded-r-2xl">
                                        <div class="space-y-1 text-sm min-w-[12rem]">
                                            <div class="flex justify-between gap-4">
                                                <span class="text-muted dark:text-gray-400">Total</span>
                                                <span class="font-medium text-body dark:text-gray-300">{{ number_format($row->total, 0, ',', '.') }}</span>
                                            </div>
                                            <div class="flex justify-between gap-4">
                                                <span class="text-muted dark:text-gray-400">Diskon</span>
                                                <span class="text-muted dark:text-gray-400">{{ number_format($row->diskon, 0, ',', '.') }}</span>
                                            </div>
                                            <div class="flex justify-between gap-4">
                                                <span class="text-muted dark:text-gray-400">Dibayar</span>
                                                <span class="text-body dark:text-gray-300">{{ number_format($row->bayar, 0, ',', '.') }}</span>
                                            </div>
                                            <div class="flex justify-between gap-4 pt-1.5 mt-1.5 border-t border-hairline dark:border-gray-700">
                                                <span class="font-semibold text-rose-700 dark:text-rose-300">Sisa Piutang</span>
                                                <span class="font-bold text-rose-700 dark:text-rose-300">Rp {{ number_format($row->sisa, 0, ',', '.') }}</span>
                                            </div>
                                            {{-- Riwayat hanya bila nota ini sudah pernah dicicil --}}
                                            @if ((int) $row->bayar > 0)
                                                <div class="flex justify-end pt-1">
                                                    <x-outline-button type="button" class="!px-3 !py-1 text-xs"
                                                        wire:click="bukaRiwayat('{{ $row->jalur }}', '{{ $row->no_transaksi }}')"
                                                        title="Lihat pembayaran nota ini — cetak ulang / hapus salah bayar">
                                                        <x-ikon nama="riwayat" /> Riwayat
                                                    </x-outline-button>
                                                </div>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                                        <div class="flex flex-col items-center gap-2">
                                            <svg class="w-10 h-10 text-hairline" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            <span>Tidak ada piutang pada tab ini untuk bulan {{ $filterBulan }}.</span>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                            @endif
                        </tbody>
                    </table>
                </div>

                <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $tampil === 'lunas' ? $this->rowsLunas->links() : $this->rows->links() }}
                </div>
            </div>

            {{-- Jendela Riwayat per nota (cetak ulang / hapus salah bayar) --}}
            <livewire:pages::transaksi.keuangan.pembayaran-piutang.pembayaran-piutang-actions
                wire:key="pembayaran-piutang-actions" />

            {{-- Pelunasan klaim bulanan + pembaliknya --}}
            <livewire:pages::transaksi.keuangan.pembayaran-piutang.pelunasan-klaim-bulanan
                wire:key="pelunasan-klaim-bulanan" />

        </div>
    </div>
</div>

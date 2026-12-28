<?php

use App\Support\Pacs\BerkasAlat;
use Carbon\Carbon;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * PDF alat FTP yang nomor A...-nya tidak ada / tidak sah di nama berkas. Petugas mengisi nomor, memastikan nama
 * pasiennya, baru PDF disimpan ke Orthanc. Dibuka dari PACS - Daftar Studi. Aturannya di App\Support\Pacs\BerkasAlat.
 */
new class extends Component {
    /** Nomor yang diketik per berkas_id. */
    public array $nomorIsian = [];

    /** Pasien pemilik nomor per berkas_id, hasil Cek Nomor. */
    #[Locked]
    public array $pasienNomorList = [];

    #[On('pacs.berkas-belum-cocok.open')]
    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function open(): void
    {
        $this->reset('nomorIsian', 'pasienNomorList');
        $this->resetValidation();
        $this->dispatch('open-modal', name: 'pacs-berkas-belum-cocok');
    }

    /** Nomor diubah sesudah dicek → harus dicek lagi. */
    public function updatedNomorIsian(mixed $nilai, string $berkasId): void
    {
        unset($this->pasienNomorList[$berkasId]);
        $this->resetValidation("nomorIsian.{$berkasId}");
    }

    #[Computed]
    public function rows()
    {
        return BerkasAlat::siap() ? app(BerkasAlat::class)->belumCocokList() : collect();
    }

    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function cekNomor(int $berkasId, BerkasAlat $berkasAlat): void
    {
        unset($this->pasienNomorList[$berkasId]);
        $this->resetValidation("nomorIsian.{$berkasId}");
        try {
            $this->pasienNomorList[$berkasId] = $berkasAlat->periksaNomor($berkasId, (string) ($this->nomorIsian[$berkasId] ?? ''));
        } catch (\DomainException $e) {
            $this->addError("nomorIsian.{$berkasId}", $e->getMessage());
        }
    }

    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function cocokkan(int $berkasId, BerkasAlat $berkasAlat): void
    {
        $pasienNomor = $this->pasienNomorList[$berkasId] ?? null;
        if (!$pasienNomor) {
            $this->addError("nomorIsian.{$berkasId}", 'Tekan Cek Nomor dulu.');
            return;
        }
        try {
            $berkasAlat->cocokkan($berkasId, $pasienNomor['nomor'], (string) auth()->user()?->myuser_name);
        } catch (\DomainException $e) {
            $this->addError("nomorIsian.{$berkasId}", $e->getMessage());
            return;
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'PDF belum tersimpan: server FTP atau Orthanc tidak bisa dihubungi. Coba lagi.');
            return;
        }
        unset($this->pasienNomorList[$berkasId], $this->nomorIsian[$berkasId], $this->rows);
        $this->dispatch('pacs.berkas-belum-cocok.berubah');
        $this->dispatch('toast', type: 'success', message: "PDF disimpan ke PACS untuk {$pasienNomor['regName']} ({$pasienNomor['nomor']}).");
    }

    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function abaikan(int $berkasId, BerkasAlat $berkasAlat): void
    {
        $berkasAlat->abaikan($berkasId, (string) auth()->user()?->myuser_name);
        unset($this->rows);
        $this->dispatch('pacs.berkas-belum-cocok.berubah');
        $this->dispatch('toast', type: 'success', message: 'Berkas dikeluarkan dari daftar. PDF aslinya tetap di arsip.');
    }

    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function unduhPdf(int $berkasId, BerkasAlat $berkasAlat): mixed
    {
        try {
            $isiPdf = $berkasAlat->isiPdf($berkasId);
        } catch (\DomainException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return null;
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'PDF tidak bisa diambil dari server FTP.');
            return null;
        }

        return response()->streamDownload(fn() => print $isiPdf, "berkas-alat-{$berkasId}.pdf", ['Content-Type' => 'application/pdf']);
    }
};
?>

<div>
    <x-modal name="pacs-berkas-belum-cocok" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full">
            <x-modul-dokumen.header judul="Berkas Belum Cocok"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.6a1 1 0 01.7.3l5.4 5.4a1 1 0 01.3.7V19a2 2 0 01-2 2z"
                namaModal="pacs-berkas-belum-cocok">
                PDF dari alat yang nomor A...-nya tidak terbaca di nama berkas. Lihat PDF-nya, isi nomor dari EMR, lalu pastikan pasiennya.
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20">
                <div class="overflow-x-auto bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <table class="ds-table">
                        <thead>
                            <tr class="text-left">
                                <th>Alat &amp; Waktu</th>
                                <th>Nama Berkas</th>
                                <th>Nomor dari EMR</th>
                                <th class="ds-c">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                @php
                                    $pasienNomor = $pasienNomorList[$row->berkas_id] ?? null;
                                @endphp
                                <tr wire:key="berkas-row-{{ $row->berkas_id }}">
                                    <td class="px-6 py-4 align-top">
                                        <div class="font-semibold">{{ $row->alat_name ?? 'Alat sudah dihapus' }}</div>
                                        <div class="text-sm text-muted">{{ Carbon::parse($row->rekam_date)->format('d/m/Y H:i') }}</div>
                                    </td>
                                    <td class="px-6 py-4 align-top">
                                        <div class="font-mono text-sm break-all">{{ $row->nama_berkas }}</div>
                                        <div class="mt-1 text-xs text-muted">{{ $row->keterangan }}</div>
                                    </td>
                                    <td class="px-6 py-4 align-top">
                                        <div class="flex items-center gap-2">
                                            <div class="w-36">
                                                <x-text-input wire:model.live.debounce.300ms="nomorIsian.{{ $row->berkas_id }}" maxlength="20" placeholder="A1001"
                                                    :error="$errors->has('nomorIsian.' . $row->berkas_id)" x-on:keydown.enter.prevent="$wire.cekNomor({{ $row->berkas_id }})" />
                                            </div>
                                            <x-outline-button type="button" wire:click="cekNomor({{ $row->berkas_id }})" wire:loading.attr="disabled"
                                                wire:target="cekNomor({{ $row->berkas_id }})">
                                                <x-ikon nama="cari" /> Cek Nomor
                                            </x-outline-button>
                                        </div>
                                        <x-input-error :messages="$errors->get('nomorIsian.' . $row->berkas_id)" class="mt-1" />
                                        @if ($pasienNomor)
                                            <div class="mt-2 text-sm">
                                                <div class="font-semibold">{{ $pasienNomor['regName'] }} ({{ $pasienNomor['regNo'] }})</div>
                                                <div class="text-muted">{{ $pasienNomor['pemeriksaan'] }}, {{ $pasienNomor['jalur'] }}</div>
                                            </div>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 align-top">
                                        <div class="flex items-center justify-center gap-2">
                                            <x-outline-button type="button" wire:click="unduhPdf({{ $row->berkas_id }})" wire:loading.attr="disabled"
                                                wire:target="unduhPdf({{ $row->berkas_id }})">
                                                <x-ikon nama="lihat" /> PDF
                                            </x-outline-button>
                                            <x-primary-button type="button" wire:click="cocokkan({{ $row->berkas_id }})" :disabled="!$pasienNomor"
                                                wire:loading.attr="disabled" wire:target="cocokkan({{ $row->berkas_id }})">
                                                <x-ikon nama="simpan" /> Simpan ke Pasien Ini
                                            </x-primary-button>
                                            <x-confirm-button variant="secondary" :action="'abaikan(' . $row->berkas_id . ')'"
                                                title="Abaikan berkas?" message="Berkas keluar dari daftar ini dan tidak masuk ke PACS. PDF aslinya tetap di arsip server FTP."
                                                confirmText="Ya, abaikan" cancelText="Batal">
                                                Abaikan
                                            </x-confirm-button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <x-baris-kosong :kolom="4" pesan="Tidak ada berkas yang menunggu">Semua PDF dari alat sudah masuk ke pasiennya.</x-baris-kosong>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </x-modal>
</div>

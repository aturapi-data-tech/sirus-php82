<?php
// resources/views/pages/transaksi/satu-sehat/cek-satu-sehat.blade.php
// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Tombol "Cek di SATUSEHAT" + modal: isi yang BENAR-BENAR tersimpan di SATUSEHAT untuk kunjungan ini
// │ (satu Encounter), disusun mirip Riwayat Lengkap SSRME. BACA SAJA — App\Services\SatuSehat\Cek\
// │ RiwayatKunjunganSatuSehat (GET). Data diambil saat tombol ditekan / Muat ulang, bukan saat modal Kirim dibuka.
// │ Pakai   : <livewire:pages::transaksi.satu-sehat.cek-satu-sehat jalur="UGD" :noKunjungan="$rjNo" />
// │           (di sebelah tombol Kirim Semua pada modal Kirim Satu Sehat RJ/UGD/RI)
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Cek\RiwayatKunjunganSatuSehat;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public string $jalur = 'RJ';

    #[Locked]
    public ?string $noKunjungan = null;

    /** Hasil RiwayatKunjunganSatuSehat::baca(); kosong = belum diambil. */
    public array $riwayatSatuSehat = [];

    public string $pesanGalat = '';

    public function namaModal(): string
    {
        return 'cek-satusehat-' . strtolower($this->jalur);
    }

    public function bukaCek(): void
    {
        $this->muatRiwayat();
        $this->dispatch('open-modal', name: $this->namaModal());
    }

    public function muatRiwayat(): void
    {
        $this->riwayatSatuSehat = [];
        $this->pesanGalat = '';
        if (!in_array($this->jalur, ['RJ', 'UGD', 'RI'], true) || blank($this->noKunjungan)) {
            $this->pesanGalat = 'Kunjungan tidak dikenal.';

            return;
        }
        try {
            $dataKunjungan = DaftarLangkahKirim::sumberData($this->jalur)->baca((string) $this->noKunjungan);
            $encounterId = (string) ($dataKunjungan['satusehat']['encounterId'] ?? '');
            if ($encounterId === '') {
                $this->pesanGalat = 'Encounter kunjungan ini belum terkirim — belum ada yang bisa dicek di SATUSEHAT.';

                return;
            }
            $this->riwayatSatuSehat = app(RiwayatKunjunganSatuSehat::class)->baca($encounterId)
                + ['namaPasienEmr' => (string) ($dataKunjungan['regName'] ?? ''), 'noRm' => (string) ($dataKunjungan['regNo'] ?? '')];
        } catch (\Throwable $exception) {
            $this->pesanGalat = 'Gagal membaca dari SATUSEHAT: ' . mb_substr($exception->getMessage(), 0, 300);
        }
    }
};
?>

<div>
    <x-secondary-button type="button" wire:click="bukaCek" wire:loading.attr="disabled" wire:target="bukaCek">
        <span class="inline-flex items-center gap-1.5">
            <svg wire:loading.remove wire:target="bukaCek" class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M10.5 18a7.5 7.5 0 110-15 7.5 7.5 0 010 15z" />
            </svg>
            <x-loading wire:loading wire:target="bukaCek" class="text-teal-600 dark:text-teal-400" />
            Cek di SATUSEHAT
        </span>
    </x-secondary-button>

    <x-modal :name="$this->namaModal()" size="full" height="full">
        <div class="flex flex-col min-h-full">
            {{-- HEADER --}}
            <div class="flex items-center justify-between gap-3 px-6 py-3 border-b border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-900">
                <div>
                    <div class="text-lg font-semibold text-ink dark:text-gray-100">Data di SATUSEHAT — kunjungan ini</div>
                    <div class="text-xs text-muted dark:text-gray-400">
                        Isi yang tersimpan di SATUSEHAT (baca saja). Untuk memastikan Kirim / Kirim Update sudah sampai.
                        @if (filled($riwayatSatuSehat['diambilPada'] ?? ''))
                            · diambil {{ $riwayatSatuSehat['diambilPada'] }}
                        @endif
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <x-secondary-button type="button" wire:click="muatRiwayat" wire:loading.attr="disabled" wire:target="muatRiwayat">
                        <span class="inline-flex items-center gap-1.5">
                            <x-loading wire:loading wire:target="muatRiwayat" class="text-teal-600 dark:text-teal-400" />
                            Muat ulang
                        </span>
                    </x-secondary-button>
                    <button type="button" x-on:click="$dispatch('close-modal', { name: '{{ $this->namaModal() }}' })"
                        class="p-2 rounded-lg text-muted hover:bg-surface-soft dark:text-gray-400 dark:hover:bg-gray-800" aria-label="Tutup">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
            </div>

            <div class="flex-1 px-6 py-6 overflow-y-auto">
                <div wire:loading.flex wire:target="muatRiwayat" class="items-center gap-2 mb-4 text-sm text-muted dark:text-gray-400">
                    <x-loading class="text-teal-600 dark:text-teal-400" /> Membaca dari SATUSEHAT…
                </div>

                @if ($pesanGalat !== '')
                    <div class="p-4 text-sm text-red-700 border border-red-200 rounded-xl bg-red-50 dark:bg-red-900/20 dark:border-red-800 dark:text-red-300">{{ $pesanGalat }}</div>
                @elseif ($riwayatSatuSehat !== [])
                    @php $encounterSatuSehat = $riwayatSatuSehat['encounter']; @endphp
                    <div class="grid gap-6 max-w-7xl mx-auto lg:grid-cols-4">
                        {{-- KIRI: periode = kunjungan ini saja --}}
                        <div class="space-y-3 lg:col-span-1">
                            <div class="text-sm font-semibold text-ink dark:text-gray-100">Periode pemeriksaan</div>
                            <div class="flex items-center gap-2 text-sm font-medium text-ink dark:text-gray-100">
                                <span class="w-3 h-3 rounded-full bg-teal-500"></span> {{ $encounterSatuSehat['tanggal'] }}
                            </div>
                            <div class="p-3 border rounded-xl border-teal-200 bg-teal-50 dark:bg-teal-900/20 dark:border-teal-800">
                                <span class="inline-block px-2 py-0.5 text-[11px] font-semibold rounded-md bg-teal-100 text-teal-700 dark:bg-teal-900/40 dark:text-teal-300">{{ $jalur === 'UGD' ? 'IGD' : $jalur }}</span>
                                <div class="mt-2 text-sm text-ink dark:text-gray-100">{{ config('satusehat.organization_name') }}</div>
                                <div class="mt-1 text-xs text-muted dark:text-gray-400">Encounter: <span class="font-mono">{{ $encounterSatuSehat['status'] }}</span></div>
                            </div>
                            <div class="p-3 text-xs border rounded-xl border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700 text-body dark:text-gray-300 space-y-1">
                                <div><span class="text-muted dark:text-gray-400">Mulai:</span> {{ $encounterSatuSehat['mulai'] }}</div>
                                <div><span class="text-muted dark:text-gray-400">Selesai:</span> {{ $encounterSatuSehat['selesai'] }}</div>
                                @if ($encounterSatuSehat['caraKeluar'] !== '')
                                    <div><span class="text-muted dark:text-gray-400">Cara keluar:</span> {{ $encounterSatuSehat['caraKeluar'] }}</div>
                                @endif
                                @foreach ($encounterSatuSehat['pesertaList'] as $pesertaEncounter)
                                    <div><span class="text-muted dark:text-gray-400">Dokter:</span> {{ $pesertaEncounter }}</div>
                                @endforeach
                                @foreach ($encounterSatuSehat['lokasiList'] as $lokasiEncounter)
                                    <div><span class="text-muted dark:text-gray-400">Lokasi:</span> {{ $lokasiEncounter }}</div>
                                @endforeach
                                <div><span class="text-muted dark:text-gray-400">Diagnosa terkait:</span> {{ $encounterSatuSehat['jumlahDiagnosa'] }}</div>
                                <div><span class="text-muted dark:text-gray-400">Status:</span> {{ implode(' → ', $encounterSatuSehat['riwayatStatusList']) ?: '-' }}</div>
                                <div class="pt-1 font-mono text-[11px] text-muted dark:text-gray-500">diperbarui {{ $encounterSatuSehat['diperbarui'] }}{{ $encounterSatuSehat['versi'] !== '' ? ' · v' . $encounterSatuSehat['versi'] : '' }}</div>
                            </div>
                        </div>

                        {{-- KANAN: identitas + kartu per bagian --}}
                        <div class="space-y-4 lg:col-span-3">
                            <div class="text-xl font-semibold text-ink dark:text-gray-100">Riwayat Lengkap</div>
                            <div class="text-sm text-body dark:text-gray-300">Berdasarkan pemeriksaan pasien pada <span class="font-semibold">{{ $encounterSatuSehat['tanggal'] }}</span></div>

                            <div class="flex items-center gap-4 p-4 border rounded-xl border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700">
                                <div class="flex items-center justify-center w-12 h-12 text-white rounded-full bg-teal-500 shrink-0">
                                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-3-3v6M7 3h10a2 2 0 012 2v14a2 2 0 01-2 2H7a2 2 0 01-2-2V5a2 2 0 012-2z" /></svg>
                                </div>
                                <div>
                                    <div class="text-lg font-semibold uppercase text-ink dark:text-gray-100">{{ $encounterSatuSehat['pasien'] ?: $riwayatSatuSehat['namaPasienEmr'] }}</div>
                                    <div class="text-xs text-muted dark:text-gray-400">IHS {{ $encounterSatuSehat['ihsPasien'] ?: '-' }} · RM {{ $riwayatSatuSehat['noRm'] ?: '-' }} · {{ $riwayatSatuSehat['jumlahResource'] }} resource tercatat</div>
                                </div>
                            </div>

                            @if ($riwayatSatuSehat['galatList'] !== [])
                                <div class="p-3 text-xs border rounded-xl border-amber-200 bg-amber-50 text-warning-deep dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-200">
                                    Sebagian pencarian tidak dijawab SATUSEHAT (bagian lain tetap tampil):
                                    @foreach ($riwayatSatuSehat['galatList'] as $galatPencarian)
                                        <div class="font-mono">{{ $galatPencarian }}</div>
                                    @endforeach
                                </div>
                            @endif

                            @if ($riwayatSatuSehat['bagianList'] === [])
                                <div class="p-4 text-sm border rounded-xl border-hairline bg-canvas text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400">Belum ada resource klinis yang tercatat untuk Encounter ini.</div>
                            @endif

                            <div class="grid items-start gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                @foreach ($riwayatSatuSehat['bagianList'] as $bagianSatuSehat)
                                    <div class="p-4 border shadow-sm rounded-xl border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700">
                                        <div class="flex items-center gap-3 mb-3">
                                            <div class="flex items-center justify-center w-10 h-10 text-white rounded-full bg-teal-500 shrink-0">
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" /></svg>
                                            </div>
                                            <div class="font-semibold text-ink dark:text-gray-100">{{ $bagianSatuSehat['judul'] }}</div>
                                            <span class="ml-auto text-xs text-muted dark:text-gray-400">{{ count($bagianSatuSehat['entriList']) }}</span>
                                        </div>
                                        <div class="divide-y divide-hairline dark:divide-gray-800">
                                            @foreach ($bagianSatuSehat['entriList'] as $entriSatuSehat)
                                                <div class="flex gap-3 py-2">
                                                    <div class="w-14 text-center shrink-0">
                                                        <div class="text-[11px] text-muted dark:text-gray-500">{{ $entriSatuSehat['tanggal'] }}</div>
                                                        <div class="text-xs font-semibold text-ink dark:text-gray-200">{{ $entriSatuSehat['jam'] }}</div>
                                                    </div>
                                                    <div class="min-w-0 flex-1 text-sm">
                                                        <div @class(['text-ink dark:text-gray-100', 'line-through text-muted dark:text-gray-500' => $entriSatuSehat['dibatalkan']])>{{ $entriSatuSehat['judul'] }}</div>
                                                        @if ($entriSatuSehat['nilai'] !== '')
                                                            <div @class(['font-semibold text-body dark:text-gray-300 break-words', 'line-through' => $entriSatuSehat['dibatalkan']])>{{ $entriSatuSehat['nilai'] }}</div>
                                                        @endif
                                                        <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-muted dark:text-gray-500">
                                                            <span @class(['px-1.5 rounded', 'bg-red-50 text-red-600 dark:bg-red-900/30 dark:text-red-300' => $entriSatuSehat['dibatalkan'], 'bg-surface-soft dark:bg-gray-800' => !$entriSatuSehat['dibatalkan']])>{{ $entriSatuSehat['status'] ?: '-' }}</span>
                                                            <span class="font-mono">diperbarui {{ $entriSatuSehat['diperbarui'] }}{{ $entriSatuSehat['versi'] !== '' ? ' · v' . $entriSatuSehat['versi'] : '' }}</span>
                                                        </div>
                                                        <div class="font-mono text-[10px] text-muted-soft dark:text-gray-600 truncate" title="{{ $entriSatuSehat['jenisResource'] }}/{{ $entriSatuSehat['id'] }}">{{ $entriSatuSehat['jenisResource'] }}/{{ $entriSatuSehat['id'] }}</div>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </x-modal>
</div>

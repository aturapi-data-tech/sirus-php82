<?php
// resources/views/pages/transaksi/satu-sehat/cek-satu-sehat.blade.php
// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Tombol "Cek di SATUSEHAT" + modal: isi yang BENAR-BENAR tersimpan di SATUSEHAT untuk kunjungan ini
// │ (satu Encounter): bingkai modal = pola Modul Dokumen (docs/modul-dokumen-ri-pattern.md §2a), isi kartu
// │ mirip Riwayat Lengkap SSRME. BACA SAJA — App\Services\SatuSehat\Cek\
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

    /** true sesudah tombol ditekan: isi modal (termasuk display pasien) baru di-mount saat itu. */
    public bool $sudahDibuka = false;

    public function namaModal(): string
    {
        return 'cek-satusehat-' . strtolower($this->jalur);
    }

    public function bukaCek(): void
    {
        $this->sudahDibuka = true;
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
        @if ($sudahDibuka)
        {{-- Bingkai = pola Modul Dokumen (§2a): header · menu kiri 18rem + kanan (display pasien, isi) · footer sticky.
             tryClose() dipakai tombol Tutup x-modul-dokumen.footer (modal ini tanpa isian, langsung tutup).
             detailTeknis: jam, status, waktu diperbarui & id resource — untuk memastikan update sudah sampai. --}}
        <div class="flex flex-col min-h-full"
            x-data="{ detailTeknis: false, tryClose() { $dispatch('close-modal', { name: @js($this->namaModal()) }) } }">

            <x-modul-dokumen.header judul="Cek di SATUSEHAT"
                ikon="M21 21l-4.35-4.35M10.5 18a7.5 7.5 0 110-15 7.5 7.5 0 010 15z"
                :jalur="$jalur" :namaModal="$this->namaModal()">
                Isi yang tersimpan di SATUSEHAT untuk kunjungan ini — baca saja.
                <x-slot:badge>
                    @if (($riwayatSatuSehat['jumlahResource'] ?? 0) > 0)
                        <x-badge class="shrink-0 whitespace-nowrap" variant="info">{{ $riwayatSatuSehat['jumlahResource'] }} data</x-badge>
                    @endif
                    @if (($riwayatSatuSehat['galatList'] ?? []) !== [])
                        <x-badge class="shrink-0 whitespace-nowrap" variant="warning">{{ count($riwayatSatuSehat['galatList']) }} pencarian ditolak</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="grid items-start flex-1 grid-cols-1 gap-4 px-4 py-3 bg-surface-soft lg:grid-cols-[18rem_minmax(0,1fr)] dark:bg-gray-950/20">
                {{-- KIRI: periode pemeriksaan = kunjungan ini saja (SSRME: daftar tanggal kunjungan) --}}
                <div class="flex flex-col border rounded-2xl border-hairline bg-surface-elevated lg:sticky lg:top-3 dark:bg-gray-800/60 dark:border-gray-700">
                    <div class="px-4 py-3 text-sm font-semibold border-b border-hairline text-ink dark:text-gray-100 dark:border-gray-700">Periode pemeriksaan</div>
                    @if ($riwayatSatuSehat !== [])
                        @php $encounterSatuSehat = $riwayatSatuSehat['encounter']; @endphp
                        <div class="p-3 space-y-3">
                            <div class="flex items-center gap-2 text-sm font-semibold text-ink dark:text-gray-100">
                                <span class="w-2.5 h-2.5 rounded-full bg-brand-green dark:bg-brand-lime"></span> {{ $encounterSatuSehat['tanggal'] }}
                            </div>
                            <div class="p-3 border rounded-xl border-brand-lime/40 bg-brand-lime/10 dark:bg-brand-lime/5">
                                <x-badge variant="brand">{{ ['RJ' => 'Rawat Jalan', 'UGD' => 'IGD', 'RI' => 'Rawat Inap'][$jalur] ?? $jalur }}</x-badge>
                                <div class="mt-2 text-sm text-ink dark:text-gray-100">{{ config('satusehat.organization_name') }}</div>
                            </div>
                            <dl class="space-y-2 text-sm text-body dark:text-gray-300">
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Status</dt><dd class="font-semibold">{{ $encounterSatuSehat['status'] }}</dd></div>
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Mulai</dt><dd>{{ $encounterSatuSehat['mulai'] }}</dd></div>
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Selesai</dt><dd>{{ $encounterSatuSehat['selesai'] }}</dd></div>
                                @foreach ($encounterSatuSehat['pesertaList'] as $pesertaEncounter)
                                    <div><dt class="text-muted dark:text-gray-400">Dokter</dt><dd>{{ $pesertaEncounter }}</dd></div>
                                @endforeach
                                @foreach ($encounterSatuSehat['lokasiList'] as $lokasiEncounter)
                                    <div><dt class="text-muted dark:text-gray-400">Lokasi</dt><dd>{{ $lokasiEncounter }}</dd></div>
                                @endforeach
                                @if ($encounterSatuSehat['caraKeluar'] !== '')
                                    <div><dt class="text-muted dark:text-gray-400">Cara keluar</dt><dd>{{ $encounterSatuSehat['caraKeluar'] }}</dd></div>
                                @endif
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Diagnosa terkait</dt><dd>{{ $encounterSatuSehat['jumlahDiagnosa'] }}</dd></div>
                            </dl>
                            <div x-show="detailTeknis" x-cloak class="pt-2 space-y-1 text-xs border-t border-hairline dark:border-gray-700 text-muted dark:text-gray-400">
                                <div>{{ implode(' → ', $encounterSatuSehat['riwayatStatusList']) ?: '-' }}</div>
                                <div class="font-mono">diperbarui {{ $encounterSatuSehat['diperbarui'] }}</div>
                                <div class="font-mono break-all">Encounter/{{ $encounterSatuSehat['id'] }}</div>
                            </div>
                        </div>
                    @else
                        <div class="p-3 text-sm text-muted dark:text-gray-400">-</div>
                    @endif
                </div>

                {{-- KANAN: display pasien (pola EMR) · alat · Riwayat Lengkap --}}
                <div class="min-w-0 space-y-3">
                    <div>
                        @if ($jalur === 'RI')
                            <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$noKunjungan"
                                wire:key="cek-satusehat-display-pasien-ri-{{ $noKunjungan }}" />
                        @elseif ($jalur === 'UGD')
                            <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$noKunjungan"
                                wire:key="cek-satusehat-display-pasien-ugd-{{ $noKunjungan }}" />
                        @else
                            <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$noKunjungan"
                                wire:key="cek-satusehat-display-pasien-rj-{{ $noKunjungan }}" />
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="text-sm text-body dark:text-gray-300">
                            @if ($riwayatSatuSehat !== [])
                                Berdasarkan pemeriksaan pasien pada <span class="font-semibold text-ink dark:text-gray-100">{{ $riwayatSatuSehat['encounter']['tanggal'] }}</span>
                                <span class="text-muted dark:text-gray-400">· diambil {{ $riwayatSatuSehat['diambilPada'] }}</span>
                            @endif
                        </div>
                        <div class="flex items-center gap-2">
                            <x-secondary-button type="button" x-on:click="detailTeknis = !detailTeknis">
                                <span x-text="detailTeknis ? 'Sembunyikan detail teknis' : 'Detail teknis'">Detail teknis</span>
                            </x-secondary-button>
                            <x-secondary-button type="button" wire:click="muatRiwayat" wire:loading.attr="disabled" wire:target="muatRiwayat">
                                <span class="inline-flex items-center gap-1.5">
                                    <x-loading wire:loading wire:target="muatRiwayat" class="text-teal-600 dark:text-teal-400" />
                                    Muat ulang
                                </span>
                            </x-secondary-button>
                        </div>
                    </div>

                    <div wire:loading.flex wire:target="muatRiwayat" class="items-center gap-2 text-sm text-muted dark:text-gray-400">
                        <x-loading class="text-teal-600 dark:text-teal-400" /> Membaca dari SATUSEHAT…
                    </div>

                    @if ($pesanGalat !== '')
                        <div class="p-4 text-sm text-red-700 border border-red-200 rounded-xl bg-red-50 dark:bg-red-900/20 dark:border-red-800 dark:text-red-300">{{ $pesanGalat }}</div>
                    @elseif ($riwayatSatuSehat !== [])
                        {{-- Identitas SATUSEHAT + badge alergi (SSRME) --}}
                        <div class="flex flex-wrap items-center gap-4 px-5 py-3 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="flex-1 min-w-0">
                                <div class="text-sm font-semibold uppercase text-ink dark:text-gray-100">{{ $riwayatSatuSehat['encounter']['pasien'] ?: $riwayatSatuSehat['namaPasienEmr'] }}</div>
                                <div class="text-xs text-muted dark:text-gray-400">IHS {{ $riwayatSatuSehat['encounter']['ihsPasien'] ?: '-' }} · RM {{ $riwayatSatuSehat['noRm'] ?: '-' }} · {{ $riwayatSatuSehat['jumlahResource'] }} data tercatat</div>
                            </div>
                            <div class="pl-4 border-l border-hairline dark:border-gray-700">
                                <div class="text-sm font-semibold text-red-600 dark:text-red-400">Alergi</div>
                                <div class="flex flex-wrap gap-1.5 mt-1">
                                    @forelse ($riwayatSatuSehat['alergiList'] as $alergiSatuSehat)
                                        <span @class(['px-2.5 py-0.5 text-xs border rounded-full', 'border-red-300 text-red-600 dark:border-red-700 dark:text-red-300' => !$alergiSatuSehat['dibatalkan'], 'border-hairline text-muted line-through dark:border-gray-700' => $alergiSatuSehat['dibatalkan']])
                                            title="{{ $alergiSatuSehat['referensi'] }} · diperbarui {{ $alergiSatuSehat['diperbarui'] }}">{{ $alergiSatuSehat['label'] }}</span>
                                    @empty
                                        <span class="text-xs text-muted dark:text-gray-400">belum tercatat</span>
                                    @endforelse
                                </div>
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
                            <div class="p-4 text-sm border rounded-2xl border-hairline bg-canvas text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400">Belum ada data klinis yang tercatat untuk Encounter ini.</div>
                        @endif

                        <div class="grid items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
                            @foreach ($riwayatSatuSehat['bagianList'] as $kunciBagian => $bagianSatuSehat)
                                <x-modul-dokumen.kartu :judul="$bagianSatuSehat['judul']" :tampilTombol="false"
                                    :jumlah="collect($bagianSatuSehat['kelompokList'])->sum(fn($kelompokWaktu) => count($kelompokWaktu['entriList']))" satuan="data"
                                    wire:key="cek-satusehat-kartu-{{ $kunciBagian }}">
                                    <div class="space-y-4" @if ($kunciBagian === 'obat') x-data="{ tabObat: 'MedicationRequest' }" @endif>
                                        @if ($kunciBagian === 'obat')
                                            <x-tabs variant="pill">
                                                <x-tab active-expr="tabObat === 'MedicationRequest'" x-on:click="tabObat = 'MedicationRequest'">Peresepan Obat</x-tab>
                                                <x-tab active-expr="tabObat === 'MedicationDispense'" x-on:click="tabObat = 'MedicationDispense'">Penebusan Obat</x-tab>
                                            </x-tabs>
                                        @endif

                                        @foreach ($bagianSatuSehat['kelompokList'] as $kelompokWaktu)
                                            <div class="flex gap-4">
                                                {{-- Kotak tanggal SSRME --}}
                                                <div class="self-start w-14 py-1.5 text-center rounded-lg shrink-0 bg-surface-soft dark:bg-gray-800">
                                                    <div class="text-xs text-muted dark:text-gray-400">{{ $kelompokWaktu['bulan'] }}</div>
                                                    <div class="text-lg font-semibold leading-tight text-ink dark:text-gray-100">{{ $kelompokWaktu['tanggal'] }}</div>
                                                    <div class="text-xs text-muted dark:text-gray-400">{{ $kelompokWaktu['tahun'] }}</div>
                                                    @if ($kelompokWaktu['jam'] !== '')
                                                        <div class="mt-1 text-xs font-semibold text-brand-green dark:text-brand-lime">{{ $kelompokWaktu['jam'] }}</div>
                                                    @endif
                                                </div>
                                                <div class="flex-1 min-w-0 divide-y divide-hairline dark:divide-gray-800">
                                                    @foreach ($kelompokWaktu['entriList'] as $entriSatuSehat)
                                                        <div class="py-1.5 text-sm"
                                                            @if ($kunciBagian === 'obat') x-show="tabObat === '{{ $entriSatuSehat['jenisResource'] }}'" @endif>
                                                            @if ($kunciBagian === 'tandaVital')
                                                                {{-- label kiri · nilai kanan --}}
                                                                <div @class(['flex justify-between gap-3', 'line-through text-muted dark:text-gray-500' => $entriSatuSehat['dibatalkan']])>
                                                                    <span class="text-body dark:text-gray-300 whitespace-nowrap">{{ $entriSatuSehat['label'] }}</span>
                                                                    <span class="font-semibold text-right text-ink dark:text-gray-100 whitespace-nowrap">{{ $entriSatuSehat['nilai'] }}</span>
                                                                </div>
                                                            @else
                                                                <div @class(['text-ink dark:text-gray-100', 'line-through text-muted dark:text-gray-500' => $entriSatuSehat['dibatalkan']])>
                                                                    <span class="font-medium">{{ $entriSatuSehat['label'] }}</span>@if ($entriSatuSehat['nilai'] !== ''): <span class="font-semibold">{{ $entriSatuSehat['nilai'] }}</span>@endif
                                                                </div>
                                                                @if ($entriSatuSehat['keterangan'] !== '')
                                                                    <div class="pl-2 mt-0.5 text-xs border-l-2 border-hairline text-muted dark:border-gray-700 dark:text-gray-400">{{ $entriSatuSehat['keterangan'] }}</div>
                                                                @endif
                                                            @endif
                                                            @if ($entriSatuSehat['dibatalkan'])
                                                                <x-badge class="mt-0.5" variant="danger">dibatalkan ({{ $entriSatuSehat['status'] }})</x-badge>
                                                            @endif
                                                            <div x-show="detailTeknis" x-cloak class="mt-0.5 font-mono text-[11px] text-muted dark:text-gray-500 break-all">
                                                                {{ $entriSatuSehat['jam'] }} · {{ $entriSatuSehat['status'] ?: '-' }} · diperbarui {{ $entriSatuSehat['diperbarui'] }} · {{ $entriSatuSehat['referensi'] }}
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </x-modul-dokumen.kartu>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>

            <x-modul-dokumen.footer simpan="">
                Dibaca langsung dari SATUSEHAT. Belum berubah? Tekan <strong>Kirim</strong> di modal Kirim Satu Sehat, lalu <strong>Muat ulang</strong>.
            </x-modul-dokumen.footer>
        </div>
        @endif
    </x-modal>
</div>

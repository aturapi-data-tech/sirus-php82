<?php
// resources/views/pages/components/rekam-medis/ugd/cetak-rekam-medis/cetak-rekam-medis-open.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Support\Options\NyeriOptions;

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait;

    public ?int $rjNo = null;
    public array $dataDaftarUGD = [];
    public bool $isLoading = false;

    // Navigasi antar-kunjungan (Prev/Next) — diisi rekam-medis-display saat open.
    public int $navPos = 0;
    public int $navTotal = 0;

    /* ═══════════════════════════════════════
     | OPEN → load ke property, buka modal preview
    ═══════════════════════════════════════ */
    #[On('cetak-rekam-medis-ugd.open')]
    public function open(int $rjNo, int $navPos = 0, int $navTotal = 0): void
    {
        $this->rjNo = $rjNo;
        $this->navPos = $navPos;
        $this->navTotal = $navTotal;
        $this->isLoading = true;
        $this->dataDaftarUGD = [];

        $dataUGD = $this->findDataUGD($rjNo);
        if (empty($dataUGD)) {
            $this->isLoading = false;
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $pasienData = $this->findDataMasterPasien($dataUGD['regNo'] ?? '');
        if (empty($pasienData)) {
            $this->isLoading = false;
            $this->dispatch('toast', type: 'error', message: 'Data pasien tidak ditemukan.');
            return;
        }

        $pasien = $pasienData['pasien'];

        if (!empty($pasien['tglLahir'])) {
            $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])
                ->diff(Carbon::now(config('app.timezone')))
                ->format('%y Thn, %m Bln %d Hr');
        }

        $dokter = DB::table('rsmst_doctors')
            ->where('dr_id', $dataUGD['drId'] ?? '')
            ->select('dr_name')
            ->first();

        $this->dataDaftarUGD = array_merge($pasien, [
            'dataDaftarTxn' => $dataUGD,
            'namaDokter' => $dokter->dr_name ?? null,
            'strDokter' => $dokter->dr_str ?? null,
            'tglCetak' => $dataUGD['rjDate'] ?? Carbon::now()->format('d/m/Y'),
        ]);

        $this->isLoading = false;

        $this->dispatch('open-modal', name: 'preview-rekam-medis-ugd');
    }

    /* ═══════════════════════════════════════
     | CETAK → generate PDF dari data yang sudah ada
    ═══════════════════════════════════════ */
    public function cetakPdf(): mixed
    {
        if (empty($this->dataDaftarUGD)) {
            $this->dispatch('toast', type: 'error', message: 'Tidak ada data untuk dicetak.');
            return null;
        }

        $data = $this->dataDaftarUGD;
        $regNo = $data['regNo'] ?? $this->rjNo;

        $pdf = Pdf::loadView('pages.components.rekam-medis.ugd.cetak-rekam-medis.cetak-rekam-medis-print', ['data' => $data])->setPaper('A4');

        return response()->streamDownload(fn() => print $pdf->output(), 'rekam-medis-ugd-' . $regNo . '.pdf');
    }

    /* ═══════════════════════════════════════
     | CLOSE
    ═══════════════════════════════════════ */
    public function closeModal(): void
    {
        $this->dataDaftarUGD = [];
        $this->rjNo = null;
        $this->dispatch('close-modal', name: 'preview-rekam-medis-ugd');
    }

    /** Pindah ke kunjungan sebelum/berikutnya (dihandle rekam-medis-display). */
    public function navPrev(): void
    {
        $this->dispatch('rm-display-nav', dir: 'prev');
    }

    public function navNext(): void
    {
        $this->dispatch('rm-display-nav', dir: 'next');
    }

    /* Ringkasan entri nyeri (metode/skor/interpretasi) — dipakai daftar Skala Nyeri. */
    /** Urutkan entri berdasar kolom waktu 'd/m/Y H:i:s' — sama dengan viewer RI. */
    public function urutkanKronologis(array $daftarEntri, string $kolomWaktu, bool $terbaruDiAtas = true): array
    {
        $terurut = collect($daftarEntri)->sortBy(function ($entri) use ($kolomWaktu) {
            try {
                return Carbon::createFromFormat('d/m/Y H:i:s', trim((string) data_get($entri, $kolomWaktu)))->getTimestamp();
            } catch (\Throwable) {
                return 0;
            }
        });

        return ($terbaruDiAtas ? $terurut->reverse() : $terurut)->values()->all();
    }

    public function ringkasNyeri(array $entri): array
    {
        return NyeriOptions::ringkasEntri($entri);
    }
};
?>

<div>
    <x-modal name="preview-rekam-medis-ugd" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali
             (anak memuat datanya dari prop), tutup = dihapus tanpa mount ulang. --}}
        @if ($rjNo)

        @php
            $dataRekamMedis = $this->dataDaftarUGD;
            $dataDaftarTxn = $dataRekamMedis['dataDaftarTxn'] ?? [];

            // entriTerakhir(): record lama menyimpan penilaian.nyeri sebagai SATU entri (assoc).
            $nyeriTerakhir = NyeriOptions::entriTerakhir($dataDaftarTxn['penilaian']['nyeri'] ?? null);
            $resikoJatuhTerakhir = !empty($dataDaftarTxn['penilaian']['resikoJatuh']) ? end($dataDaftarTxn['penilaian']['resikoJatuh']) : null;
            $dekubitusTerakhir = !empty($dataDaftarTxn['penilaian']['dekubitus']) ? end($dataDaftarTxn['penilaian']['dekubitus']) : null;
            $giziTerakhir = !empty($dataDaftarTxn['penilaian']['gizi']) ? end($dataDaftarTxn['penilaian']['gizi']) : null;
        @endphp

        <div class="flex flex-col min-h-full" wire:key="preview-rekam-medis-ugd-{{ $rjNo }}"
            x-data="{ tab: 'resume' }">

            {{-- ── HEADER ── --}}
            <x-modul-dokumen.header judul="Cetak Rekam Medis"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="UGD">
            </x-modul-dokumen.header>

            <div class="px-6 pt-3">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="preview-rm-ugd-display-pasien-{{ $rjNo }}" />
            </div>

            {{-- ── TAB NAV ── --}}
            <div class="px-6 border-b bg-canvas border-hairline shrink-0 dark:bg-gray-900 dark:border-gray-700">
                <nav class="flex gap-1 -mb-px">
                    <x-tab variant="underline" active-expr="tab === 'resume'" x-on:click="tab = 'resume'">Assesment Awal UGD</x-tab>
                    <x-tab variant="underline" active-expr="tab === 'dokumen'" x-on:click="tab = 'dokumen'">Modul Dokumen</x-tab>
                    <x-tab variant="underline" active-expr="tab === 'penunjang'" x-on:click="tab = 'penunjang'">Hasil Penunjang</x-tab>
                </nav>
            </div>

            {{-- ── BODY (scroll) ── --}}
            <div class="flex-1 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">

                {{-- ════ TAB: RESUME ════ --}}
                <div x-show="tab === 'resume'" class="px-6 py-5">

                {{-- TRIASE --}}
                @php
                    $kajian = $dataDaftarTxn['anamnesa']['pengkajianPerawatan'] ?? [];
                    $tingkatKegawatan = $kajian['tingkatKegawatan'] ?? '-';
                    $tkLabel = match ($tingkatKegawatan) {
                        'P1' => 'P1 — Kritis',
                        'P2' => 'P2 — Urgent',
                        'P3' => 'P3 — Minor',
                        'P0' => 'P0 — Death',
                        default => '-',
                    };
                    $tingkatKegawatanBg = match ($tingkatKegawatan) {
                        'P1' => 'bg-red-100 border-red-500 dark:bg-red-900/30 dark:border-red-500',
                        'P2' => 'bg-yellow-100 border-yellow-500 dark:bg-yellow-900/30 dark:border-yellow-500',
                        'P3' => 'bg-green-100 border-green-500 dark:bg-green-900/30 dark:border-green-500',
                        'P0' => 'bg-gray-200 border-gray-700 dark:bg-gray-800 dark:border-gray-500',
                        default => 'bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700',
                    };
                    $tkBadge = match ($tingkatKegawatan) {
                        'P1' => 'bg-red-600 text-white',
                        'P2' => 'bg-yellow-400 text-ink',
                        'P3' => 'bg-green-600 text-white',
                        'P0' => 'bg-gray-800 text-white',
                        default => 'bg-gray-300 text-body',
                    };
                @endphp
                <div class="mb-4 p-3 border-l-4 rounded-lg shadow-sm {{ $tingkatKegawatanBg }}">
                    <div class="flex items-start gap-3">
                        <span
                            class="inline-flex items-center px-3 py-1 text-sm font-bold rounded-full shrink-0 {{ $tkBadge }}">
                            {{ $tkLabel }}
                        </span>
                        <div class="flex-1 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 text-sm">
                            <p><span class="text-muted">Cara Masuk IGD : </span><span
                                    class="font-medium text-ink dark:text-gray-200">{{ $kajian['caraMasukIgd'] ?? '-' }}</span>
                            </p>
                            <p><span class="text-muted">Jam Datang : </span><span
                                    class="font-medium text-ink dark:text-gray-200">{{ $kajian['jamDatang'] ?? '-' }}</span>
                            </p>
                            <p class="sm:col-span-2"><span class="text-muted">Perawat Penerima : </span><span
                                    class="font-medium text-ink dark:text-gray-200">
                                    {{ !empty($kajian['perawatPenerima']) ? strtoupper($kajian['perawatPenerima']) : '-' }}
                                    @if (!empty($kajian['perawatPenerimaCode']))
                                        <span class="text-xs text-muted">({{ $kajian['perawatPenerimaCode'] }})</span>
                                    @endif
                                </span></p>
                        </div>
                    </div>
                </div>

                {{-- SCREENING UGD --}}
                @php
                    $screening = $dataDaftarTxn['screening'] ?? [];
                    $scrNyeriDada = $screening['nyeriDada'] ?? '';
                    if ($scrNyeriDada === 'Ada' && !empty($screening['nyeriDadaTingkat'])) {
                        $scrNyeriDada .= ' — ' . $screening['nyeriDadaTingkat'];
                    }
                    $scrTriase = $screening['triaseSaran'] ?? '';
                    $scrTriaseLabel = match ($scrTriase) {
                        'P0' => 'P0 — Meninggal',
                        'P1' => 'P1 — Kritis',
                        'P2' => 'P2 — Urgent',
                        'P3' => 'P3 — Minor',
                        default => '-',
                    };
                    // Gerbang blok P0 — sama persis dgn aturan di form Screening UGD.
                    $scrHentiJantungNafas = ($screening['pernafasan'] ?? '') === 'Henti Nafas' && ($screening['nadi'] ?? '') === 'Tidak Teraba';
                @endphp
                <x-border-form title="Screening UGD" class="mb-4">
                    <div class="grid grid-cols-2 gap-x-6">
                        <div class="space-y-2.5">
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Keluhan Utama :</span><span
                                    class="text-body dark:text-gray-300">{{ $screening['keluhanUtama'] ?? '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Pernafasan :</span><span
                                    class="text-body dark:text-gray-300">{{ ($screening['pernafasan'] ?? '') ?: '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Kesadaran :</span><span
                                    class="text-body dark:text-gray-300">{{ ($screening['kesadaran'] ?? '') ?: '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Nadi :</span><span
                                    class="text-body dark:text-gray-300">{{ ($screening['nadi'] ?? '') ?: '-' }}</span>
                            </p>
                        </div>
                        <div class="space-y-2.5">
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Nyeri Dada :</span><span
                                    class="text-body dark:text-gray-300">{{ $scrNyeriDada ?: '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Prioritas Pelayanan :</span><span
                                    class="text-body dark:text-gray-300">{{ ($screening['prioritasPelayanan'] ?? '') ?: '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Saran Triase :</span><span
                                    class="text-body dark:text-gray-300">{{ $scrTriaseLabel }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Petugas :</span><span
                                    class="text-body dark:text-gray-300">{{ ($screening['petugasPelayanan'] ?? '') ?: '-' }}{{ !empty($screening['tanggalPelayanan']) ? ' — ' . $screening['tanggalPelayanan'] : '' }}</span>
                            </p>
                        </div>
                    </div>

                    {{-- Pernyataan meninggal — hanya tampil bila ada tanda henti jantung-nafas --}}
                    @if ($scrHentiJantungNafas)
                        <div class="p-3 mt-4 border rounded-lg border-gray-300 bg-gray-50 dark:border-gray-600 dark:bg-gray-800/40">
                            <div class="mb-2 text-base font-bold text-ink dark:text-gray-100">Penilaian Henti Jantung-Nafas (P0)</div>
                            <div class="grid grid-cols-2 gap-x-6">
                                <div class="space-y-2.5">
                                    <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Tanda Kematian Pasti :</span><span
                                            class="text-body dark:text-gray-300">{{ ($screening['tandaKematianPasti'] ?? '') ?: '-' }}{{ !empty($screening['tandaKematianKeterangan']) ? ' — ' . $screening['tandaKematianKeterangan'] : '' }}</span>
                                    </p>
                                    <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Tindakan Resusitasi :</span><span
                                            class="text-body dark:text-gray-300">{{ ($screening['tindakanResusitasi'] ?? '') ?: '-' }}</span>
                                    </p>
                                </div>
                                <div class="space-y-2.5">
                                    <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Dinyatakan Meninggal :</span><span
                                            class="text-body dark:text-gray-300">{{ ($screening['dinyatakanMeninggal'] ?? '') ?: '-' }}{{ !empty($screening['waktuMeninggal']) ? ' — ' . $screening['waktuMeninggal'] : '' }}</span>
                                    </p>
                                    <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Dokter yang Menyatakan :</span><span
                                            class="text-body dark:text-gray-300">{{ ($screening['dokterPenyataMeninggal'] ?? '') ?: '-' }}</span>
                                    </p>
                                </div>
                            </div>
                        </div>
                    @endif
                </x-border-form>

                {{-- PERAWAT --}}
                <x-border-form title="Perawat" class="mb-4">
                    @php
                        $statusPsikologis = $dataDaftarTxn['anamnesa']['statusPsikologis'] ?? [];
                        $statPsiko = collect([
                            $statusPsikologis['tidakAdaKelainan'] ?? false ? 'Tidak Ada Kelainan' : null,
                            $statusPsikologis['marah'] ?? false ? 'Marah' : null,
                            $statusPsikologis['ccemas'] ?? false ? 'Cemas' : null,
                            $statusPsikologis['takut'] ?? false ? 'Takut' : null,
                            $statusPsikologis['sedih'] ?? false ? 'Sedih' : null,
                            $statusPsikologis['cenderungBunuhDiri'] ?? false ? 'Resiko Bunuh Diri' : null,
                        ])
                            ->filter()
                            ->implode(' / ');
                        $statusMental = $dataDaftarTxn['anamnesa']['statusMental'] ?? [];
                    @endphp
                    <div class="space-y-2.5">
                        <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Status Psikologis :</span><span
                                class="text-body dark:text-gray-300">{{ $statPsiko . (!empty($statusPsikologis['sebutstatusPsikologis']) ? ' — ' . $statusPsikologis['sebutstatusPsikologis'] : '') ?: '-' }}</span>
                        </p>
                        <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Status Mental :</span><span
                                class="text-body dark:text-gray-300">{{ ($statusMental['statusMental'] ?? '-') . (!empty($statusMental['keteranganStatusMental']) ? ' — ' . $statusMental['keteranganStatusMental'] : '') }}</span>
                        </p>
                    </div>
                </x-border-form>

                {{-- ANAMNESA + TANDA VITAL + NUTRISI --}}
                <div class="grid grid-cols-3 gap-4 mb-4">
                    <x-border-form title="Anamnesa" class="col-span-2">
                        <div class="space-y-2.5">
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Keluhan Utama :</span><span
                                    class="text-body dark:text-gray-300">{{ $dataDaftarTxn['anamnesa']['keluhanUtama']['keluhanUtama'] ?? '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Screening Batuk :</span><span
                                    class="text-body dark:text-gray-300">{{ $dataDaftarTxn['anamnesa']['screeningBatuk'] ?? '-' }}</span>
                            </p>
                            {{-- PENILAIAN — tampilkan SEMUA record asesmen (array) + waktu --}}
                            @php $statusMedikVal = $dataDaftarTxn['anamnesa']['pengkajianPerawatan']['statusMedik']['statusMedik'] ?? ''; @endphp
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Status Medik :</span><span
                                    class="text-body dark:text-gray-300">{{ $statusMedikVal !== '' ? $statusMedikVal : '-' }}</span>
                            </p>
                            @php $nyeriList = collect(NyeriOptions::daftarEntri($dataDaftarTxn['penilaian']['nyeri'] ?? null))->filter(fn($entri) => filled(data_get($entri, 'nyeri.nyeriMetode.nyeriMetode'))); @endphp
                                                            <div class="flex gap-3 pb-1.5 border-b border-hairline-soft dark:border-gray-800">
                                    <span class="w-56 shrink-0 text-right text-muted">Skala Nyeri :</span>
                                    <div class="space-y-1 text-body dark:text-gray-300">
                                        @forelse ($nyeriList as $entriNyeri)
                                            @php $ringkasNyeri = $this->ringkasNyeri($entriNyeri); @endphp
                                            <div><span class="text-sm font-medium text-muted-soft">{{ $entriNyeri['tglPenilaian'] ?? '-' }}</span> — Metode: {{ $ringkasNyeri['metode'] }} / Skor: {{ $ringkasNyeri['skor'] }} / {{ $ringkasNyeri['label'] }}@if ($ringkasNyeri['catatan']) ({{ $ringkasNyeri['catatan'] }})@endif / Pencetus: {{ $entriNyeri['nyeri']['pencetus'] ?? '-' }} / Durasi: {{ $entriNyeri['nyeri']['durasi'] ?? '-' }} / Lokasi: {{ $entriNyeri['nyeri']['lokasi'] ?? '-' }} / Sensasi: {{ $entriNyeri['nyeri']['sensasi'] ?? '-' }}</div>
                                        @empty
                                            <span class="italic text-muted-soft">Belum dinilai</span>
                                        @endforelse
                                    </div>
                                </div>
                            @php $resikoJatuhList = collect($dataDaftarTxn['penilaian']['resikoJatuh'] ?? [])->filter(fn($entri) => filled(data_get($entri, 'resikoJatuh.resikoJatuhMetode.resikoJatuhMetode'))); @endphp
                                                            <div class="flex gap-3 pb-1.5 border-b border-hairline-soft dark:border-gray-800">
                                    <span class="w-56 shrink-0 text-right text-muted">Resiko Jatuh :</span>
                                    <div class="space-y-1 text-body dark:text-gray-300">
                                        @forelse ($resikoJatuhList as $entriResikoJatuh)
                                            <div><span class="text-sm font-medium text-muted-soft">{{ $entriResikoJatuh['tglPenilaian'] ?? '-' }}</span> — Metode: {{ $entriResikoJatuh['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetode'] ?? '-' }} / Skor: {{ $entriResikoJatuh['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetodeScore'] ?? '-' }} / {{ $entriResikoJatuh['resikoJatuh']['kategoriResiko'] ?? '-' }}</div>
                                        @empty
                                            <span class="italic text-muted-soft">Belum dinilai</span>
                                        @endforelse
                                    </div>
                                </div>
                            @php $resikoBunuhDiriList = collect($dataDaftarTxn['penilaian']['resikoBunuhDiri'] ?? [])->filter(fn($entri) => filled(data_get($entri, 'tglPenilaian'))); @endphp
                            @if ($resikoBunuhDiriList->isNotEmpty())
                                <div class="flex gap-3 pb-1.5 border-b border-hairline-soft dark:border-gray-800">
                                    <span class="w-56 shrink-0 text-right text-muted">Risiko Bunuh Diri (C-SSRS) :</span>
                                    <div class="space-y-1 text-body dark:text-gray-300">
                                        @foreach ($resikoBunuhDiriList as $entriBunuhDiri)
                                            <div><span class="text-sm font-medium text-muted-soft">{{ $entriBunuhDiri['tglPenilaian'] ?? '-' }}</span> — Skor keparahan: {{ $entriBunuhDiri['skorKeparahan'] ?? '-' }} / {{ $entriBunuhDiri['kategoriResiko'] ?? '-' }}{{ !empty($entriBunuhDiri['tindakLanjut']) ? ' / Tindak lanjut: ' . implode(', ', $entriBunuhDiri['tindakLanjut']) : '' }}</div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                            @php $dekubitusList = collect($dataDaftarTxn['penilaian']['dekubitus'] ?? [])->filter(fn($entri) => filled(data_get($entri, 'dekubitus.dekubitus'))); @endphp
                                                            <div class="flex gap-3 pb-1.5 border-b border-hairline-soft dark:border-gray-800">
                                    <span class="w-56 shrink-0 text-right text-muted">Dekubitus :</span>
                                    <div class="space-y-1 text-body dark:text-gray-300">
                                        @forelse ($dekubitusList as $entriDekubitus)
                                            <div><span class="text-sm font-medium text-muted-soft">{{ $entriDekubitus['tglPenilaian'] ?? '-' }}</span> — {{ $entriDekubitus['dekubitus']['dekubitus'] ?? '-' }} / Skor Braden: {{ $entriDekubitus['dekubitus']['bradenScore'] ?? '-' }} / {{ $entriDekubitus['dekubitus']['kategoriResiko'] ?? '-' }}{{ !empty($entriDekubitus['dekubitus']['rekomendasi']) ? ' / ' . $entriDekubitus['dekubitus']['rekomendasi'] : '' }}</div>
                                        @empty
                                            <span class="italic text-muted-soft">Belum dinilai</span>
                                        @endforelse
                                    </div>
                                </div>
                            @php $giziList = collect($dataDaftarTxn['penilaian']['gizi'] ?? [])->filter(fn($entri) => filled(data_get($entri, 'gizi.imt')) || filled(data_get($entri, 'gizi.beratBadan'))); @endphp
                                                            <div class="flex gap-3 pb-1.5 border-b border-hairline-soft dark:border-gray-800">
                                    <span class="w-56 shrink-0 text-right text-muted">Gizi :</span>
                                    <div class="space-y-1 text-body dark:text-gray-300">
                                        @forelse ($giziList as $entriGizi)
                                            <div><span class="text-sm font-medium text-muted-soft">{{ $entriGizi['tglPenilaian'] ?? '-' }}</span> — BB: {{ $entriGizi['gizi']['beratBadan'] ?? '-' }} kg / TB: {{ $entriGizi['gizi']['tinggiBadan'] ?? '-' }} cm / IMT: {{ $entriGizi['gizi']['imt'] ?? '-' }} / Skor: {{ $entriGizi['gizi']['skorSkrining'] ?? '-' }} / {{ $entriGizi['gizi']['kategoriGizi'] ?? '-' }}{{ !empty($entriGizi['gizi']['catatan']) ? ' / ' . $entriGizi['gizi']['catatan'] : '' }}</div>
                                        @empty
                                            <span class="italic text-muted-soft">Belum dinilai</span>
                                        @endforelse
                                    </div>
                                </div>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Riwayat Penyakit Sekarang :</span><span
                                    class="text-body dark:text-gray-300">{{ $dataDaftarTxn['anamnesa']['riwayatPenyakitSekarangUmum']['riwayatPenyakitSekarangUmum'] ?? '-' }}</span>
                            </p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Riwayat Penyakit Dahulu :</span><span
                                    class="text-body dark:text-gray-300">{{ $dataDaftarTxn['anamnesa']['riwayatPenyakitDahulu']['riwayatPenyakitDahulu'] ?? '-' }}</span>
                            </p>
                            @if (filled($dataDaftarTxn['anamnesa']['riwayatPenyakitKeluarga']['riwayatPenyakitKeluarga'] ?? null))
                                <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Riwayat Penyakit Keluarga :</span><span
                                        class="text-body dark:text-gray-300 whitespace-pre-line">{{ $dataDaftarTxn['anamnesa']['riwayatPenyakitKeluarga']['riwayatPenyakitKeluarga'] }}</span>
                                </p>
                            @endif
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Alergi :</span><span
                                    class="text-body dark:text-gray-300">{{ \App\Support\Terminologi\C10AllergyIntoleranceSnomed::untukCetak($dataDaftarTxn['anamnesa']['alergi'] ?? []) }}</span>
                            </p>
                            <div>
                                <p class="mb-1.5 text-base text-muted">Rekonsiliasi Obat :
                                    <span class="text-body dark:text-gray-300">{{ \App\Support\RekonsiliasiObat::teksStatus($dataDaftarTxn['anamnesa'][\App\Support\RekonsiliasiObat::STATUS_KEY] ?? null) }}</span>
                                </p>
                                <table class="w-full text-sm border-collapse">
                                    <thead>
                                        <tr class="bg-surface-soft dark:bg-gray-800">
                                            <th
                                                class="px-2.5 py-1.5 text-left text-sm font-medium text-muted border border-hairline dark:border-gray-700">
                                                Nama Obat</th>
                                            <th
                                                class="px-2.5 py-1.5 text-left text-sm font-medium text-muted border border-hairline dark:border-gray-700">
                                                Dosis</th>
                                            <th
                                                class="px-2.5 py-1.5 text-left text-sm font-medium text-muted border border-hairline dark:border-gray-700">
                                                Rute</th>
                                            {{-- Digabung satu kolom (label atas-bawah), seperti pada cetak --}}
                                            <th
                                                class="px-2.5 py-1.5 text-left text-sm font-medium text-muted border border-hairline dark:border-gray-700">
                                                Keterangan</th>
                                            <th
                                                class="px-2.5 py-1.5 text-left text-sm font-medium text-muted border border-hairline dark:border-gray-700">
                                                Petugas</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($dataDaftarTxn['anamnesa']['rekonsiliasiObat'] ?? [] as $obat)
                                            <tr>
                                                <td
                                                    class="px-2.5 py-1.5 text-body dark:text-gray-300 border border-hairline dark:border-gray-700">
                                                    {{ $obat['namaObat'] ?? '-' }}</td>
                                                <td
                                                    class="px-2.5 py-1.5 text-body dark:text-gray-300 border border-hairline dark:border-gray-700">
                                                    {{ $obat['dosis'] ?? '-' }}</td>
                                                <td
                                                    class="px-2.5 py-1.5 text-body dark:text-gray-300 border border-hairline dark:border-gray-700">
                                                    {{ $obat['rute'] ?? '-' }}</td>
                                                <td style="white-space:nowrap"
                                                    class="px-2.5 py-1.5 text-body dark:text-gray-300 border border-hairline dark:border-gray-700">
                                                    Dibawa saat ranap :
                                                    {{ filled($obat['dibawaRanap'] ?? null) ? $obat['dibawaRanap'] : '-' }}<br>
                                                    Digunakan saat ranap :
                                                    {{ filled($obat['digunakanRanap'] ?? null) ? $obat['digunakanRanap'] : '-' }}<br>
                                                    Lanjut saat pulang :
                                                    {{ filled($obat['lanjutPulang'] ?? null) ? $obat['lanjutPulang'] : '-' }}
                                                </td>
                                                {{-- Pencatat entri; baris lama (sebelum field ini ada) tampil '-'. --}}
                                                <td
                                                    class="px-2.5 py-1.5 text-body dark:text-gray-300 border border-hairline dark:border-gray-700">
                                                    {{ filled($obat['petugasRekonsiliasi'] ?? null) ? $obat['petugasRekonsiliasi'] : '-' }}
                                                    @if (filled($obat['tglRekonsiliasi'] ?? null))
                                                        <br><span class="text-muted-soft">{{ $obat['tglRekonsiliasi'] }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="5"
                                                    class="px-2.5 py-1.5 text-center text-muted-soft border border-hairline dark:border-gray-700">
                                                    {{ \App\Support\RekonsiliasiObat::teksDaftarKosong($dataDaftarTxn['anamnesa'][\App\Support\RekonsiliasiObat::STATUS_KEY] ?? null) }}</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </x-border-form>

                    <div class="space-y-4">
                        <x-border-form title="Tanda Vital">
                            @php $tandaVital = $dataDaftarTxn['pemeriksaan']['tandaVital'] ?? []; @endphp
                            <div class="space-y-2.5">
                                @php $tekananDarahTerisi = filled($tandaVital['sistolik'] ?? null) || filled($tandaVital['distolik'] ?? null); @endphp
                                @foreach ([['Tekanan Darah', $tekananDarahTerisi ? (filled($tandaVital['sistolik'] ?? null) ? $tandaVital['sistolik'] : '-') . ' / ' . (filled($tandaVital['distolik'] ?? null) ? $tandaVital['distolik'] : '-') : 'Tidak diperiksa', $tekananDarahTerisi ? 'mmHg' : ''], ['Nadi', filled($tandaVital['frekuensiNadi'] ?? null) ? $tandaVital['frekuensiNadi'] : 'Tidak diperiksa', filled($tandaVital['frekuensiNadi'] ?? null) ? 'x/mnt' : ''], ['Suhu', $tandaVital['suhu'] ?? '-', '°C'], ['Pernafasan', $tandaVital['frekuensiNafas'] ?? '-', 'x/mnt'], ['SPO2', $tandaVital['spo2'] ?? '-', '%'], ['GDA', filled($tandaVital['gda'] ?? null) ? $tandaVital['gda'] : 'Tidak diperiksa', filled($tandaVital['gda'] ?? null) ? 'mg/dL' : ''], ['GCS', 'E' . ($tandaVital['e'] ?? '-') . ' V' . ($tandaVital['v'] ?? '-') . ' M' . ($tandaVital['m'] ?? '-') . ' (' . ($tandaVital['gcs'] ?? '-') . ')', '']] as [$label, $nilai, $unit])
                                    <p
                                        class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0">
                                        <span
                                            class="w-56 shrink-0 text-right text-muted">{{ $label }} :</span>
                                        <span
                                            class="text-base font-semibold text-ink dark:text-gray-200">{{ $nilai }}
                                            <span class="font-normal text-muted-soft">{{ $unit }}</span></span>
                                    </p>
                                @endforeach
                            </div>
                        </x-border-form>

                        <x-border-form title="Nutrisi">
                            @php $nutrisi = $dataDaftarTxn['pemeriksaan']['nutrisi'] ?? []; @endphp
                            <div class="space-y-2.5">
                                @foreach ([['Berat Badan', $nutrisi['bb'] ?? '-', 'Kg'], ['Tinggi Badan', $nutrisi['tb'] ?? '-', 'cm'], ['Index Masa Tubuh', $nutrisi['imt'] ?? '-', 'Kg/M²'], ['Lingkar Kepala', $nutrisi['lk'] ?? '-', 'cm'], ['Lingkar Lengan Atas', $nutrisi['lila'] ?? '-', 'cm']] as [$label, $nilai, $unit])
                                    <p
                                        class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0">
                                        <span
                                            class="w-56 shrink-0 text-right text-muted">{{ $label }} :</span>
                                        <span
                                            class="text-base font-semibold text-ink dark:text-gray-200">{{ $nilai }}
                                            <span class="font-normal text-muted-soft">{{ $unit }}</span></span>
                                    </p>
                                @endforeach
                            </div>
                        </x-border-form>
                    </div>
                </div>

                {{-- PENGKAJIAN PRIMER (ABCD) — UGD --}}
                @php $tandaVitalPrimer = $dataDaftarTxn['pemeriksaan']['tandaVital'] ?? []; @endphp
                <div class="mb-4">
                    <x-border-form title="Pengkajian Primer (ABCD)">
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                            @foreach ([['A — Jalan Nafas', $tandaVitalPrimer['jalanNafas']['jalanNafas'] ?? '-'], ['B — Pernafasan', $tandaVitalPrimer['pernafasan']['pernafasan'] ?? '-'], ['Gerak Dada', $tandaVitalPrimer['gerakDada']['gerakDada'] ?? '-'], ['C — Sirkulasi', $tandaVitalPrimer['sirkulasi']['sirkulasi'] ?? '-'], ['D — Disability', $tandaVitalPrimer['disability']['disability'] ?? '-']] as [$label, $nilai])
                                <div class="px-3 py-2 rounded-lg bg-surface-soft/60 dark:bg-gray-800/40">
                                    <div class="text-sm font-semibold text-muted">{{ $label }}</div>
                                    <div class="text-base text-ink dark:text-gray-200">{{ $nilai }}</div>
                                </div>
                            @endforeach
                        </div>
                    </x-border-form>
                </div>

                {{-- KEADAAN UMUM + FUNGSIONAL + PEMERIKSAAN FISIK + ANATOMI — 1 baris --}}
                <div class="grid grid-cols-1 gap-4 mb-4 sm:grid-cols-2 lg:grid-cols-4">
                    <x-border-form title="Keadaan Umum">
                        <p class="text-base text-ink dark:text-gray-200">
                            {{ $dataDaftarTxn['pemeriksaan']['tandaVital']['keadaanUmum'] ?? 'BAIK' }} &nbsp;/&nbsp; <span
                                class="font-medium">{{ $dataDaftarTxn['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? '-' }}</span>
                        </p>
                    </x-border-form>
                    <x-border-form title="Fungsional">
                        @php $fungsional = $dataDaftarTxn['pemeriksaan']['fungsional'] ?? []; @endphp
                        <div class="space-y-2.5">
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Alat Bantu :</span><span
                                    class="text-body dark:text-gray-300">{{ $fungsional['alatBantu'] ?? '-' }}</span></p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Prothesa :</span><span
                                    class="text-body dark:text-gray-300">{{ $fungsional['prothesa'] ?? '-' }}</span></p>
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Cacat Tubuh :</span><span
                                    class="text-body dark:text-gray-300">{{ $fungsional['cacatTubuh'] ?? '-' }}</span></p>
                            @php
                                $suspekAK = $dataDaftarTxn['pemeriksaan']['suspekAkibatKerja']['suspekAkibatKerja'] ?? '-';
                                $ketAK = trim($dataDaftarTxn['pemeriksaan']['suspekAkibatKerja']['keteranganSuspekAkibatKerja'] ?? '');
                            @endphp
                            <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Suspek Kecelakaan Kerja :</span><span
                                    class="text-body dark:text-gray-300">{{ $suspekAK }}@if ($suspekAK === 'Ya' && $ketAK !== '') &nbsp;({{ $ketAK }})@endif</span>
                            </p>
                        </div>
                    </x-border-form>
                    <x-border-form title="Pemeriksaan Fisik & Uji Fungsi">
                        <p class="text-base text-body whitespace-pre-line dark:text-gray-300">
                            {{ $dataDaftarTxn['pemeriksaan']['fisik'] ?? '-' }}
                            {{ $dataDaftarTxn['pemeriksaan']['FisikujiFungsi']['FisikujiFungsi'] ?? '' }}</p>
                    </x-border-form>
                    <x-border-form title="Anatomi">
                        @if (!empty($dataDaftarTxn['pemeriksaan']['anatomi']))
                            @foreach (\App\Support\AnatomiPemeriksaan::rapikanKunci($dataDaftarTxn['pemeriksaan']['anatomi']) as $key => $pAnatomi)
                                @if (!empty($pAnatomi['kelainan']) && $pAnatomi['kelainan'] !== 'Tidak Diperiksa')
                                    <p class="text-base text-body dark:text-gray-300"><span
                                            class="font-semibold">{{ strtoupper($key) }}</span>:
                                        {{ $pAnatomi['kelainan'] }} — {{ $pAnatomi['desc'] ?? '-' }}</p>
                                @endif
                            @endforeach
                        @else
                            <p class="text-base text-muted">-</p>
                        @endif
                    </x-border-form>
                </div>

                {{-- PENUNJANG + DIAGNOSIS + PROSEDUR --}}
                @php
                    // Prioritas freetext dari dokter; fallback ke keterangan ICD-10 (kode disembunyikan).
                    $diagnosisDisplay = trim((string) ($dataDaftarTxn['diagnosisFreeText'] ?? ''));
                    if ($diagnosisDisplay === '') {
                        $diagnosisDescriptions = collect($dataDaftarTxn['diagnosis'] ?? [])
                            ->pluck('diagDesc')
                            ->map(fn($desc) => trim((string) $desc))
                            ->filter()
                            ->values()
                            ->all();
                        $diagnosisDisplay = $diagnosisDescriptions ? implode("\n", $diagnosisDescriptions) : '-';
                    }

                    // Prioritas freetext dari dokter; fallback ke keterangan ICD-9-CM (kode disembunyikan).
                    $prosedurDisplay = trim((string) ($dataDaftarTxn['procedureFreeText'] ?? ''));
                    if ($prosedurDisplay === '') {
                        $procedureDescriptions = collect($dataDaftarTxn['procedure'] ?? [])
                            ->pluck('procedureDesc')
                            ->map(fn($desc) => trim((string) $desc))
                            ->filter()
                            ->values()
                            ->all();
                        $prosedurDisplay = $procedureDescriptions ? implode("\n", $procedureDescriptions) : '-';
                    }
                @endphp
                <x-border-form class="mb-4">
                    <div class="space-y-2.5">
                        <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Penunjang :</span><span
                                class="text-body dark:text-gray-300">{{ $dataDaftarTxn['pemeriksaan']['penunjang'] ?? '-' }}</span>
                        </p>
                        <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Diagnosis :</span><span
                                class="font-semibold text-ink dark:text-gray-100">{!! nl2br(e($diagnosisDisplay)) !!}</span>
                        </p>
                        <p class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0"><span class="w-56 shrink-0 text-right text-muted">Prosedur :</span><span
                                class="text-body dark:text-gray-300">{!! nl2br(e($prosedurDisplay)) !!}</span>
                        </p>
                    </div>
                </x-border-form>

                {{-- ═══════ ASUHAN KEPERAWATAN (SDKI/SLKI/SIKI) ═══════
                     Node JSON sama dengan RI ('asuhanKeperawatan'), tapi entri UGD
                     tidak punya SOAP — implementasinya hanya tindakan SIKI + skor SLKI. --}}
                @php $daftarAskep = (array) ($dataDaftarTxn['asuhanKeperawatan'] ?? []); @endphp
                <div class="mb-4">
                    <x-border-form title="Asuhan Keperawatan ({{ count($daftarAskep) }} diagnosis)">
                        <div class="overflow-x-auto border rounded-xl border-hairline dark:border-gray-700">
                            <table class="ds-table">
                                <thead>
                                    <tr>
                                        <th>Waktu</th>
                                        <th>Diagnosis Keperawatan (SDKI)</th>
                                        <th>Implementasi</th>
                                        <th>Perawat</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($daftarAskep as $askep)
                                        <tr>
                                            <td class="ds-td-strong">{{ $askep['tglAsuhanKeperawatan'] ?? '-' }}</td>
                                            <td>
                                                <span class="font-medium">{{ $askep['diagKepId'] ?? '-' }}</span>
                                                &mdash; {{ $askep['diagKepDesc'] ?? '-' }}
                                            </td>
                                            <td class="ds-td-meta">{{ count($askep['implementasi'] ?? []) }}x</td>
                                            <td class="ds-td-meta">{{ $askep['petugasAsuhanKeperawatan'] ?? '-' }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="4" class="ds-c italic text-muted-soft">Belum ada asuhan keperawatan.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </x-border-form>
                </div>

                {{-- TINDAK LANJUT + TERAPI --}}
                <div class="grid grid-cols-2 gap-4 mb-4">
                    <x-border-form title="Tindak Lanjut">
                        <p class="text-base text-ink dark:text-gray-200">
                            {{ $dataDaftarTxn['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '-' }}@if (!empty($dataDaftarTxn['perencanaan']['tindakLanjut']['keteranganTindakLanjut']))
                                / {{ $dataDaftarTxn['perencanaan']['tindakLanjut']['keteranganTindakLanjut'] }}
                            @endif
                        </p>
                        @if (!empty($dataDaftarTxn['perencanaan']['kondisiPulang']['kondisiPulang']))
                            <p class="mt-1 text-base text-ink dark:text-gray-200">
                                <span class="text-muted">Kondisi Saat Keluar :</span> {{ $dataDaftarTxn['perencanaan']['kondisiPulang']['kondisiPulang'] }}
                            </p>
                        @endif
                    </x-border-form>
                    <x-border-form title="Terapi">
                        <p class="text-base text-ink whitespace-pre-line dark:text-gray-200">
                            {{ $dataDaftarTxn['perencanaan']['terapi']['terapi'] ?? '-' }}</p>
                    </x-border-form>
                </div>

                {{-- RUJUKAN ANTAR RS (jika ada) --}}
                @php $rujukanAntarRS = $dataDaftarTxn['rujukanAntarRS'] ?? []; @endphp
                @if (array_filter($rujukanAntarRS))
                    <x-border-form title="Rujukan Antar RS" class="mb-4">
                        <div class="grid grid-cols-1 text-sm gap-y-1 gap-x-4 sm:grid-cols-2">
                            @foreach ([['Faskes Dirujuk', $rujukanAntarRS['ppkDirujukNama'] ?? '-'], ['Tgl Rujukan', $rujukanAntarRS['tglRujukan'] ?? '-'], ['Diagnosa Rujukan', $rujukanAntarRS['diagRujukanNama'] ?? '-'], ['Poli Tujuan', $rujukanAntarRS['poliRujukanNama'] ?? '-'], ['Tipe Rujukan', ['0' => 'Penuh', '1' => 'Partial', '2' => 'Balik (PRB)'][$rujukanAntarRS['tipeRujukan'] ?? ''] ?? '-'], ['No. Rujukan BPJS', $rujukanAntarRS['noRujukan'] ?? '-']] as [$label, $nilai])
                                <p><span class="text-muted dark:text-gray-400">{{ $label }} : </span><span class="font-medium text-ink dark:text-gray-200">{{ $nilai }}</span></p>
                            @endforeach
                        </div>
                        @if (!empty($rujukanAntarRS['catatan']))
                            <p class="mt-1 text-sm"><span class="text-muted dark:text-gray-400">Catatan : </span><span class="text-ink dark:text-gray-200">{{ $rujukanAntarRS['catatan'] }}</span></p>
                        @endif
                    </x-border-form>
                @endif

                {{-- OBSERVASI LANJUTAN (jika ada) — susunan = tabel form Observasi Lanjutan: sel Tanda Vital dua baris + EWS --}}
                @php $obsList = $this->urutkanKronologis((array) ($dataDaftarTxn['observasi']['observasiLanjutan']['tandaVital'] ?? []), 'waktuPemeriksaan'); @endphp
                <x-border-form title="Observasi Lanjutan" class="mb-4">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm whitespace-nowrap">
                            <thead>
                                <tr class="text-left border-b text-muted-soft border-hairline">
                                    <th class="py-1 pr-2 font-semibold">Waktu / Pemeriksa</th>
                                    <th class="px-2 font-semibold">Tanda Vital</th>
                                    <th class="px-2 font-semibold">EWS / Pantau Ulang</th>
                                    <th class="px-2 font-semibold">Cairan / Tetesan</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($obsList as $entriObservasi)
                                    @php
                                        $cairan = trim((string) ($entriObservasi['cairan'] ?? ''));
                                        $tetesan = trim((string) ($entriObservasi['tetesan'] ?? ''));
                                        $cairanTetesan = collect([$cairan ? $cairan . ' ml' : null, $tetesan ? $tetesan . ' gtt/mnt' : null])->filter()->implode(' · ');
                                        // Skor EWS tersimpan di entri (dihitung saat entri dibuat) — entri lama tanpa `ews` tampil "-".
                                        $ewsEntri = is_array($entriObservasi['ews'] ?? null) && !empty($entriObservasi['ews']['tersedia']) ? $entriObservasi['ews'] : null;
                                        $ewsRinci = $ewsEntri ? collect($ewsEntri['per'] ?? [])->map(fn($p) => $p['desc'] . ': ' . ($p['skor'] ?? '-'))->implode(' · ') : '';
                                        // Badge kecil skor per parameter — susunan sama dengan tabel di form Observasi Lanjutan.
                                        $ewsSkorSel = function (string $kode) use ($ewsEntri): string {
                                            if (!$ewsEntri || !array_key_exists($kode, $ewsEntri['per'] ?? [])) {
                                                return '';
                                            }
                                            $skor = $ewsEntri['per'][$kode]['skor'];
                                            return '<span class="ml-1 inline-block px-1 rounded text-xs font-semibold ' . \App\Support\Ews\EwsSkor::skorKelas($skor) . '" title="skor EWS ' . e($ewsEntri['per'][$kode]['desc']) . '">' . ($skor ?? '?') . '</span>';
                                        };
                                    @endphp
                                    <tr class="border-b border-hairline-soft last:border-0 text-ink dark:text-gray-200">
                                        <td class="py-1 pr-2 align-top">
                                            <div>{{ $entriObservasi['waktuPemeriksaan'] ?? '-' }}</div>
                                            <div class="text-xs text-muted-soft">{{ $entriObservasi['pemeriksa'] ?? '-' }}</div>
                                        </td>
                                        <td class="px-2 py-1 align-top">
                                            <div class="flex flex-wrap items-center gap-x-3">
                                                <span>Tekanan darah
                                                    @if (filled($entriObservasi['sistolik'] ?? null) || filled($entriObservasi['distolik'] ?? null))
                                                        <b>{{ (filled($entriObservasi['sistolik'] ?? null) ? $entriObservasi['sistolik'] : '-') . '/' . (filled($entriObservasi['distolik'] ?? null) ? $entriObservasi['distolik'] : '-') }}</b> <span class="text-xs text-muted-soft">mmHg</span>
                                                    @else
                                                        <b>Tidak diperiksa</b>
                                                    @endif
                                                    {!! $ewsSkorSel('sistolik') !!}{!! $ewsSkorSel('distolik') !!}</span>
                                                <span>Nadi
                                                    @if (filled($entriObservasi['frekuensiNadi'] ?? null))
                                                        <b>{{ $entriObservasi['frekuensiNadi'] }}</b> <span class="text-xs text-muted-soft">x/mnt</span>
                                                    @else
                                                        <b>Tidak diperiksa</b>
                                                    @endif
                                                    {!! $ewsSkorSel('frekuensiNadi') !!}</span>
                                                <span>Nafas <b>{{ $entriObservasi['frekuensiNafas'] ?? '-' }}</b> <span class="text-xs text-muted-soft">x/mnt</span>{!! $ewsSkorSel('frekuensiNafas') !!}</span>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-x-3">
                                                <span>Suhu <b>{{ $entriObservasi['suhu'] ?? '-' }}</b> <span class="text-xs text-muted-soft">°C</span>{!! $ewsSkorSel('suhu') !!}</span>
                                                <span>SpO₂ <b>{{ $entriObservasi['spo2'] ?? '-' }}</b> <span class="text-xs text-muted-soft">%</span>@if (filled($entriObservasi['spo2Skala2'] ?? null)) <span class="text-xs text-muted-soft" title="SpO₂ skala 2">(S2 {{ $entriObservasi['spo2Skala2'] }})</span>@endif{!! $ewsSkorSel('spo2') !!}{!! $ewsSkorSel('spo2Skala2') !!}
                                                    · @if (($entriObservasi['oksigen'] ?? '') === 'O2') O₂ {{ $entriObservasi['alatOksigen'] ?? '' }} @elseif (($entriObservasi['oksigen'] ?? '') === 'ROOM_AIR') Room air @else - @endif{!! $ewsSkorSel('oksigen') !!}</span>
                                                @if (filled($entriObservasi['gda'] ?? null))
                                                    <span>GDA <b>{{ $entriObservasi['gda'] }}</b> <span class="text-xs text-muted-soft">mg/dL</span></span>
                                                @else
                                                    <span>GDA <b>Tidak diperiksa</b></span>
                                                @endif
                                                <span>GCS <b>{{ filled($entriObservasi['gcs'] ?? null) ? $entriObservasi['gcs'] : '-' }}</b> · {{ filled($entriObservasi['kesadaran'] ?? null) ? $entriObservasi['kesadaran'] : '-' }}{!! $ewsSkorSel('kesadaran') !!}</span>
                                            </div>
                                        </td>
                                        <td class="px-2 py-1 align-top">
                                            @if ($ewsEntri)
                                                <span class="inline-flex items-center justify-center min-w-8 h-7 px-2 rounded font-bold {{ \App\Support\Ews\EwsSkor::warnaKelas($ewsEntri['warna'] ?? null) }}" title="{{ $ewsRinci }}">{{ $ewsEntri['total'] }}</span>
                                                <span class="text-xs text-muted-soft">{{ $ewsEntri['kategori'] ?? '-' }}{{ ($ewsEntri['varian'] ?? 'DEWASA') !== 'DEWASA' ? ' · ' . $ewsEntri['varian'] : '' }}</span>
                                                @if (!empty($ewsEntri['pantauUlang']))
                                                    <div class="text-xs text-muted-soft">ulang <span class="font-mono">{{ $ewsEntri['pantauUlang'] }}</span> ({{ $ewsEntri['frekuensi'] ?? '' }})</div>
                                                @endif
                                                @if (empty($ewsEntri['lengkap']))
                                                    <div class="text-xs text-warning-deep" title="{{ implode(', ', $ewsEntri['kurang'] ?? []) }}">belum lengkap</div>
                                                @endif
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="px-2 py-1 align-top">{{ $cairanTetesan ?: '-' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="py-3 text-base text-center text-muted-soft">Belum ada observasi lanjutan.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-border-form>

                {{-- PEMBERIAN OBAT & CAIRAN (jika ada) --}}
                @php $ocList = $this->urutkanKronologis((array) ($dataDaftarTxn['observasi']['obatDanCairan']['pemberianObatDanCairan'] ?? []), 'waktuPemberian'); @endphp
                <x-border-form title="Pemberian Obat, Cairan & Darah" class="mb-4">
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="text-left border-b text-muted-soft border-hairline">
                                        <th class="py-1 pr-2 font-semibold whitespace-nowrap">Waktu</th>
                                        <th class="px-2 font-semibold">Obat / Cairan / Darah</th>
                                        <th class="px-2 font-semibold">Jumlah</th>
                                        <th class="px-2 font-semibold">Dosis</th>
                                        <th class="px-2 font-semibold">Rute</th>
                                        <th class="px-2 font-semibold">Cairan Masuk</th>
                                        <th class="px-2 font-semibold">Keterangan</th>
                                        <th class="px-2 font-semibold">Pemberi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($ocList as $entriObatDanCairan)
                                        <tr class="border-b border-hairline-soft last:border-0 text-ink dark:text-gray-200">
                                            <td class="py-1 pr-2 whitespace-nowrap">{{ $entriObatDanCairan['waktuPemberian'] ?? '-' }}</td>
                                            <td class="px-2">
                                                {{ $entriObatDanCairan['namaObatAtauJenisCairan'] ?? '-' }}
                                                @if (($entriObatDanCairan['jenisPemberian'] ?? '') === 'DARAH')
                                                    <div class="text-xs font-normal text-muted dark:text-gray-400">
                                                        Gol. {{ $entriObatDanCairan['golonganDarah'] ?? '-' }}{{ $entriObatDanCairan['rhesus'] ?? '' }} · Kantong {{ $entriObatDanCairan['nomorKantong'] ?? '-' }}
                                                    </div>
                                                @endif
                                            </td>
                                            <td class="px-2">{{ $entriObatDanCairan['jumlah'] ?? '-' }}</td>
                                            <td class="px-2">{{ $entriObatDanCairan['dosis'] ?? '-' }}</td>
                                            <td class="px-2">{{ $entriObatDanCairan['rute'] ?? '-' }}</td>
                                            <td class="px-2 whitespace-nowrap">{{ \App\Support\Options\CairanMasukOptions::ringkasan($entriObatDanCairan) }}</td>
                                            <td class="px-2">{{ $entriObatDanCairan['keterangan'] ?? '-' }}</td>
                                            <td class="px-2">{{ $entriObatDanCairan['pemeriksa'] ?? '-' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="8" class="py-3 text-base text-center text-muted-soft">Belum ada pemberian obat, cairan & darah.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </x-border-form>

                {{-- CPPT — gaya & label disamakan dengan tab CPPT EMR UGD --}}
                @php
                    $daftarCppt = $this->urutkanKronologis((array) ($dataDaftarTxn['cppt'] ?? []), 'tglCPPT');
                    $gayaCppt = [
                        'subjective' => ['lbl' => 'S', 'name' => 'Subjective', 'wrap' => 'border-l-4 border-blue-500 bg-blue-50/40 dark:bg-blue-900/10', 'text' => 'text-blue-700 dark:text-blue-400'],
                        'objective' => ['lbl' => 'O', 'name' => 'Objective', 'wrap' => 'border-l-4 border-emerald-500 bg-emerald-50/40 dark:bg-emerald-900/10', 'text' => 'text-success dark:text-success'],
                        'assessment' => ['lbl' => 'A', 'name' => 'Assessment', 'wrap' => 'border-l-4 border-amber-500 bg-amber-50/40 dark:bg-amber-900/10', 'text' => 'text-amber-700 dark:text-amber-400'],
                        'plan' => ['lbl' => 'P', 'name' => 'Plan', 'wrap' => 'border-l-4 border-rose-500 bg-rose-50/40 dark:bg-rose-900/10', 'text' => 'text-error dark:text-rose-400'],
                    ];
                @endphp
                <x-border-form title="CPPT — Catatan Perkembangan Pasien Terintegrasi ({{ count($daftarCppt) }} catatan)" class="mb-4">
                    @if (empty($daftarCppt))
                        <p class="text-base italic text-muted-soft">Belum ada catatan CPPT.</p>
                    @else
                        <div class="space-y-3">
                            @foreach ($daftarCppt as $catatanCppt)
                                <div class="p-3 border rounded-xl border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
                                    <div class="flex flex-wrap items-center justify-between gap-2 pb-2 mb-2 border-b border-hairline-soft dark:border-gray-700/60">
                                        <span class="font-semibold text-ink dark:text-gray-100">{{ $catatanCppt['tglCPPT'] ?? '-' }}</span>
                                        <span class="text-muted">
                                            {{ $catatanCppt['petugasCPPT'] ?? '-' }}
                                            @if (filled($catatanCppt['profession'] ?? null))
                                                <span class="px-2 py-0.5 ml-1 rounded-full bg-surface-soft dark:bg-gray-800">{{ $catatanCppt['profession'] }}</span>
                                            @endif
                                            @if (filled(data_get($catatanCppt, 'reviewDpjp.drName')))
                                                <span class="px-2 py-0.5 ml-1 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">Review {{ data_get($catatanCppt, 'reviewDpjp.drName') }}</span>
                                            @endif
                                        </span>
                                    </div>
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        @foreach ($gayaCppt as $kunciCppt => $gaya)
                                            <div class="{{ $gaya['wrap'] }} pl-3 py-1 rounded-r-md">
                                                <span class="font-bold {{ $gaya['text'] }}">{{ $gaya['lbl'] }}</span>
                                                <span class="text-muted"> — {{ $gaya['name'] }}</span>
                                                <p class="mt-0.5 whitespace-pre-wrap leading-relaxed text-body dark:text-gray-300">{{ trim((string) data_get($catatanCppt, 'soap.' . $kunciCppt)) ?: '-' }}</p>
                                            </div>
                                        @endforeach
                                        @if (filled($catatanCppt['instruction'] ?? null))
                                            <div>
                                                <span class="font-semibold text-body dark:text-gray-300">Instruksi:</span>
                                                <p class="mt-0.5 whitespace-pre-wrap text-body dark:text-gray-300">{{ $catatanCppt['instruction'] }}</p>
                                            </div>
                                        @endif
                                        @if (filled($catatanCppt['review'] ?? null))
                                            <div>
                                                <span class="font-semibold text-body dark:text-gray-300">Review:</span>
                                                <p class="mt-0.5 whitespace-pre-wrap text-body dark:text-gray-300">{{ $catatanCppt['review'] }}</p>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-border-form>

                {{-- SBAR — gaya & label disamakan dengan viewer RI (asesmen-ri-tab) --}}
                @php
                    $daftarSbar = $this->urutkanKronologis((array) ($dataDaftarTxn['sbar'] ?? []), 'tglSBAR');
                    $gayaSbar = [
                        'situation' => ['lbl' => 'S', 'name' => 'Subjective', 'wrap' => 'border-l-4 border-blue-500 bg-blue-50/40 dark:bg-blue-900/10', 'text' => 'text-blue-700 dark:text-blue-400'],
                        'background' => ['lbl' => 'O', 'name' => 'Objective', 'wrap' => 'border-l-4 border-emerald-500 bg-emerald-50/40 dark:bg-emerald-900/10', 'text' => 'text-success dark:text-success'],
                        'assessment' => ['lbl' => 'A', 'name' => 'Assessment', 'wrap' => 'border-l-4 border-amber-500 bg-amber-50/40 dark:bg-amber-900/10', 'text' => 'text-amber-700 dark:text-amber-400'],
                        'recommendation' => ['lbl' => 'P', 'name' => 'Plan', 'wrap' => 'border-l-4 border-rose-500 bg-rose-50/40 dark:bg-rose-900/10', 'text' => 'text-error dark:text-rose-400'],
                    ];
                @endphp
                <x-border-form title="SBAR — Komunikasi Efektif ({{ count($daftarSbar) }} catatan)" class="mb-4">
                    @if (empty($daftarSbar))
                        <p class="text-base italic text-muted-soft">Belum ada catatan SBAR.</p>
                    @else
                        <div class="space-y-3">
                            @foreach ($daftarSbar as $catatanSbar)
                                <div class="p-3 border rounded-xl border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
                                    <div class="flex flex-wrap items-center justify-between gap-2 pb-2 mb-2 border-b border-hairline-soft dark:border-gray-700/60">
                                        <span class="font-semibold text-ink dark:text-gray-100">{{ $catatanSbar['tglSBAR'] ?? '-' }}</span>
                                        <span class="text-muted">
                                            {{ $catatanSbar['petugasSBAR'] ?? '-' }}
                                            @if (filled($catatanSbar['profession'] ?? null))
                                                <span class="px-2 py-0.5 ml-1 rounded-full bg-surface-soft dark:bg-gray-800">{{ $catatanSbar['profession'] }}</span>
                                            @endif
                                        </span>
                                    </div>
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        @foreach ($gayaSbar as $kunciSbar => $gaya)
                                            <div class="{{ $gaya['wrap'] }} pl-3 py-1 rounded-r-md">
                                                <span class="font-bold {{ $gaya['text'] }}">{{ $gaya['lbl'] }}</span>
                                                <span class="text-muted"> — {{ $gaya['name'] }}</span>
                                                <p class="mt-0.5 whitespace-pre-wrap leading-relaxed text-body dark:text-gray-300">{{ trim((string) data_get($catatanSbar, 'sbar.' . $kunciSbar)) ?: '-' }}</p>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-border-form>

                {{-- TTD --}}
                <x-border-form>
                    <div class="flex items-end justify-between">
                        <div class="text-center min-w-[160px]">
                            <p class="mb-2 text-base text-muted">Perawat / Terapis</p>
                            <div class="flex items-center justify-center h-20">
                                @isset($dataDaftarTxn['anamnesa']['pengkajianPerawatan']['perawatPenerimaCode'])
                                    @if ($dataDaftarTxn['anamnesa']['pengkajianPerawatan']['perawatPenerimaCode'])
                                        @php $ttdPerawat = App\Models\User::where('myuser_code', $dataDaftarTxn['anamnesa']['pengkajianPerawatan']['perawatPenerimaCode'])->value('myuser_ttd_image'); @endphp
                                        @if (!empty($ttdPerawat))
                                            <img class="object-contain h-16 mx-auto"
                                                src="{{ \App\Support\TtdUser::url($ttdPerawat) }}" alt="TTD Perawat">
                                        @endif
                                    @endif
                                @endisset
                            </div>
                            <div class="pt-1 border-t border-hairline dark:border-gray-700">
                                <p class="text-base font-semibold text-ink dark:text-gray-200">
                                    {{ isset($dataDaftarTxn['anamnesa']['pengkajianPerawatan']['perawatPenerima']) ? strtoupper($dataDaftarTxn['anamnesa']['pengkajianPerawatan']['perawatPenerima']) : '.................................' }}
                                </p>
                            </div>
                        </div>
                        <div class="text-center min-w-[160px]">
                            <p class="mb-2 text-base text-muted">Tulungagung, {{ $dataRekamMedis['tglCetak'] ?? '-' }}</p>
                            <div class="flex items-center justify-center h-20">
                                @isset($dataDaftarTxn['perencanaan']['pengkajianMedis']['drPemeriksa'])
                                    @if ($dataDaftarTxn['perencanaan']['pengkajianMedis']['drPemeriksa'])
                                        @php $ttdDokter = App\Models\User::where('myuser_code', $dataDaftarTxn['drId'] ?? '')->value('myuser_ttd_image'); @endphp
                                        @if (!empty($ttdDokter))
                                            <img class="object-contain h-16 mx-auto"
                                                src="{{ \App\Support\TtdUser::url($ttdDokter) }}" alt="TTD Dokter">
                                        @endif
                                    @endif
                                @endisset
                            </div>
                            <div class="pt-1 border-t border-hairline dark:border-gray-700">
                                <p class="text-base font-semibold text-ink dark:text-gray-200">
                                    {{ $dataRekamMedis['namaDokter'] ?? 'dr. .................' }}</p>
                                @if (!empty($dataRekamMedis['strDokter']))
                                    <p class="text-base text-muted">STR: {{ $dataRekamMedis['strDokter'] }}</p>
                                @endif
                            </div>
                        </div>
                    </div>
                </x-border-form>

                </div>{{-- /tab resume --}}

                {{-- ════ TAB: MODUL DOKUMEN (view-only — data + cetak) ════ --}}
                @php
                    // Chip tanggal (hijau brand) — kosong → tidak tampil
                    $dateChip = fn($tanggal) => filled($tanggal)
                        ? '<span class="inline-flex items-center px-2 py-0.5 text-xs font-semibold rounded-full bg-brand-green/10 text-brand-green dark:bg-brand-green/20 dark:text-brand-lime">' . e($tanggal) . '</span>'
                        : '';
                    // Pill empty-state netral + ikon tanya
                    $emptyPill = fn($teks) => '<div class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm rounded-lg text-muted-soft bg-surface-soft dark:bg-gray-800/60"><svg class="w-4 h-4 opacity-60" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9 5.25h.008v.008H12v-.008z" /></svg>' . e($teks) . '</div>';
                @endphp
                <div x-show="tab === 'dokumen'" x-cloak class="px-6 py-5 space-y-5">

                    {{-- ── General Consent — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.general-consent-view-ugd :rjNo="$rjNo"
                        :consent="$dataDaftarTxn['generalConsentPasienUGD'] ?? []" wire:key="rm-view-gc-ugd-{{ $rjNo }}" />

                    {{-- ── Inform Consent — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.inform-consent-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['informConsentPasienUGD'] ?? []" wire:key="rm-view-ic-ugd-{{ $rjNo }}" />

                    {{-- ── Form Transfer UGD → RI — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.form-trf-ugd-ri-view-ugd :rjNo="$rjNo"
                        :trf="$dataDaftarTxn['trfUgd'] ?? []" wire:key="rm-view-trf-ugd-{{ $rjNo }}" />

                    {{-- ── Form Penjaminan & Orientasi Kamar — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.form-penjaminan-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['formPenjaminanOrientasiKamar'] ?? []" wire:key="rm-view-penjaminan-ugd-{{ $rjNo }}" />

                    {{-- ── Surat Keterangan Kematian — viewer; hanya bila suratnya ada, supaya tak
                         muncul kartu "belum ada" di rekam medis tiap pasien yang pulang sehat ── --}}
                    @if (!empty($dataDaftarTxn['suratKematianUGD']))
                        <livewire:pages::components.rekam-medis.ugd.dokumen-view.surat-kematian-view-ugd :rjNo="$rjNo"
                            :surat="$dataDaftarTxn['suratKematianUGD'] ?? []" wire:key="rm-view-sk-ugd-{{ $rjNo }}" />
                    @endif

                    {{-- ── Pelaporan Efek Samping Obat (RM 37) — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pelaporan-eso-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pelaporanEsoUGD'] ?? []" wire:key="rm-view-pelaporan-eso-ugd-{{ $rjNo }}" />

                    {{-- ── Laporan Reaksi Transfusi Darah — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.reaksi-transfusi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['reaksiTransfusiUGD'] ?? []" wire:key="rm-view-reaksi-transfusi-ugd-{{ $rjNo }}" />

                    {{-- ── Pengkajian Akhir Hayat — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.akhir-hayat-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pengkajianAkhirHayatUGD'] ?? []" wire:key="rm-view-akhir-hayat-ugd-{{ $rjNo }}" />

                    {{-- ── Penolakan Pengobatan / Obat Tertentu — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.penolakan-obat-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['penolakanObatUGD'] ?? []" wire:key="rm-view-penolakan-obat-ugd-{{ $rjNo }}" />

                    {{-- ── Pulang Atas Permintaan Sendiri (APS) — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pulang-aps-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pulangApsUGD'] ?? []" wire:key="rm-view-pulang-aps-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.penolakan-resusitasi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['penolakanResusitasiUGD'] ?? []" wire:key="rm-view-penolakan-resusitasi-ugd-{{ $rjNo }}" />

                    {{-- ── Surat Permintaan Rawat Inap — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.permintaan-rawat-inap-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['permintaanRawatInapUGD'] ?? []" wire:key="rm-view-permintaan-rawat-inap-ugd-{{ $rjNo }}" />

                    {{-- ── Edukasi Terintegrasi — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.edukasi-terintegrasi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['edukasiPasienTerintegrasiUGD'] ?? []" wire:key="rm-view-edukasi-terintegrasi-ugd-{{ $rjNo }}" />

                    {{-- ── Permintaan Second Opinion — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.second-opinion-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['secondOpinionUGD'] ?? []" wire:key="rm-view-second-opinion-ugd-{{ $rjNo }}" />

                    {{-- ── Pengkajian Pre Operasi (Site Marking) — viewer (Lihat + Cetak dalam modal) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pengkajian-pre-op-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pengkajianPreOpUGD'] ?? []" wire:key="rm-view-pengkajian-pre-op-ugd-{{ $rjNo }}" />

                    {{-- ── Dokumen bedah lain (urutan alur pelayanan bedah) ── --}}
                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pra-anestesi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['praAnestesiUGD'] ?? []" wire:key="rm-view-pra-anestesi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pra-induksi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['praInduksiUGD'] ?? []" wire:key="rm-view-pra-induksi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.surgical-safety-checklist-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['surgicalSafetyChecklistUGD'] ?? []" wire:key="rm-view-surgical-safety-checklist-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.laporan-operasi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['laporanOperasiUGD'] ?? []" wire:key="rm-view-laporan-operasi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.laporan-anestesi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['laporanAnestesiUGD'] ?? []" wire:key="rm-view-laporan-anestesi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pasca-anestesi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pascaAnestesiUGD'] ?? []" wire:key="rm-view-pasca-anestesi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.instruksi-pasca-bedah-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['instruksiPascaBedahUGD'] ?? []" wire:key="rm-view-instruksi-pasca-bedah-ugd-{{ $rjNo }}" />

                    {{-- ════ VK / Kebidanan — viewer per dokumen (Lihat + Cetak dalam modal) ════ --}}
                    <div class="pt-2 mt-2 text-xs font-semibold tracking-wide uppercase text-muted-soft border-t border-hairline dark:border-gray-700">
                        VK / Kebidanan (Obstetri, Ginekologi &amp; Neonatal)
                    </div>

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pengkajian-awal-obstetri-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pengkajianAwalObstetriUGD'] ?? []" wire:key="rm-view-pengkajian-awal-obstetri-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.riwayat-obstetri-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['riwayatObstetriUGD'] ?? []" wire:key="rm-view-riwayat-obstetri-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.observasi-persalinan-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['observasiPersalinanUGD'] ?? []" wire:key="rm-view-observasi-persalinan-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.laporan-persalinan-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['laporanPersalinanUGD'] ?? []" wire:key="rm-view-laporan-persalinan-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.kriteria-robson-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['kriteriaRobsonUGD'] ?? []" wire:key="rm-view-kriteria-robson-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.indikator-sc-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['indikatorScUGD'] ?? []" wire:key="rm-view-indikator-sc-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.observasi-nifas-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['observasiNifasUGD'] ?? []" wire:key="rm-view-observasi-nifas-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pengkajian-awal-ginekologi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pengkajianAwalGinekologiUGD'] ?? []" wire:key="rm-view-pengkajian-awal-ginekologi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pengkajian-awal-bayi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pengkajianAwalBayiUGD'] ?? []" wire:key="rm-view-pengkajian-awal-bayi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.pengkajian-neonatal-perawat-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['pengkajianNeonatalPerawatUGD'] ?? []" wire:key="rm-view-pengkajian-neonatal-perawat-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.identifikasi-bayi-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['identifikasiBayiUGD'] ?? []" wire:key="rm-view-identifikasi-bayi-ugd-{{ $rjNo }}" />

                    <livewire:pages::components.rekam-medis.ugd.dokumen-view.catatan-terapi-neonatal-view-ugd :rjNo="$rjNo"
                        :entries="$dataDaftarTxn['catatanTerapiNeonatalUGD'] ?? []" wire:key="rm-view-catatan-terapi-neonatal-ugd-{{ $rjNo }}" />
                </div>

                {{-- ════ TAB: HASIL PENUNJANG (lab / radiologi / upload — view-only) ════ --}}
                @php $regNoPenunjang = (string) ($dataDaftarTxn['regNo'] ?? ''); @endphp
                <div x-show="tab === 'penunjang'" x-cloak class="px-6 py-5" x-data="{ sub: 'laboratorium' }">
                    <div class="flex flex-wrap gap-1 mb-4 border-b border-hairline dark:border-gray-700">
                        <x-tab variant="underline" active-expr="sub === 'laboratorium'" x-on:click="sub = 'laboratorium'">Laboratorium</x-tab>
                        <x-tab variant="underline" active-expr="sub === 'radiologi'" x-on:click="sub = 'radiologi'">Radiologi</x-tab>
                        <x-tab variant="underline" active-expr="sub === 'upload'" x-on:click="sub = 'upload'">Upload Penunjang</x-tab>
                        <x-tab variant="underline" active-expr="sub === 'berkas-luar'" x-on:click="sub = 'berkas-luar'">Berkas Scan Luar</x-tab>
                    </div>

                    <div x-show="sub === 'laboratorium'" x-cloak class="space-y-4">
                        <livewire:pages::components.rekam-medis.penunjang.laboratorium-display.laboratorium-display
                            :regNo="$regNoPenunjang" wire:key="rm-ugd-penunjang-lab-{{ $regNoPenunjang }}" />
                        <livewire:pages::components.rekam-medis.penunjang.lab-luar-display.lab-luar-display
                            :regNo="$regNoPenunjang" wire:key="rm-ugd-penunjang-lab-luar-{{ $regNoPenunjang }}" />
                    </div>

                    <div x-show="sub === 'radiologi'" x-cloak>
                        <livewire:pages::components.rekam-medis.penunjang.radiologi-display.radiologi-display
                            :regNo="$regNoPenunjang" wire:key="rm-ugd-penunjang-rad-{{ $regNoPenunjang }}" />
                    </div>

                    <div x-show="sub === 'upload'" x-cloak>
                        <livewire:pages::components.rekam-medis.penunjang.upload-penunjang-display.upload-penunjang-display
                            :regNo="$regNoPenunjang" wire:key="rm-ugd-penunjang-upload-{{ $regNoPenunjang }}" />
                    </div>

                    {{-- Berkas Scan Luar (diupload di Modul Dokumen) — riwayat lintas kunjungan RJ/UGD/RI --}}
                    <div x-show="sub === 'berkas-luar'" x-cloak>
                        <livewire:pages::components.rekam-medis.berkas-luar-display.berkas-luar-display
                            :regNo="$regNoPenunjang" wire:key="rm-ugd-penunjang-berkas-luar-{{ $regNoPenunjang }}" />
                    </div>
                </div>

            </div>

            {{-- ── FOOTER ── --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <x-rm.record-nav :pos="$navPos" :total="$navTotal" />
                    <div class="flex gap-2">
                        <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                        <x-cetak-button wire:click="cetakPdf" label="Cetak PDF" />
                    </div>
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>

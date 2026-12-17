<?php
// resources/views/pages/components/modul-dokumen/ugd/monitoring-harian-ugd/monitoring-harian-ugd.blade.php
//
// "Monitoring Harian" UGD: lembar A3 yang sama dengan Rawat Inap (MonitoringHarianTrait + blade cetak
// di folder ri/monitoring-harian-ri), sumbernya Observasi Lanjutan, Pemberian Obat & Cairan, dan
// Penilaian Nyeri UGD. Baris yang belum punya tempat isi di UGD ditandai oranye di layar.

use Livewire\Component;
use Livewire\Attributes\Locked;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Dokumen\MonitoringHarianTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait, MonitoringHarianTrait;

    #[Locked]
    public ?string $rjNo = null;

    private function kodeUnit(): string
    {
        return 'UGD';
    }

    private function judulUnit(): string
    {
        return 'UNIT GAWAT DARURAT';
    }

    private function nomorKunjungan(): ?string
    {
        return $this->rjNo;
    }

    private function dataKunjungan(): array
    {
        return $this->findDataUGD($this->rjNo);
    }

    private function waktuMasuk(array $dataDaftarUGD): ?Carbon
    {
        return $this->parseWaktu($dataDaftarUGD['rjDate'] ?? null);
    }

    /**
     * UGD tidak punya satu kolom jam pulang → dipakai yang PALING AKHIR dari: selesai pelayanan,
     * task 7, Selesai Pemeriksaan dokter, dan jam masuk Rawat Inap (pasien yang dipindah).
     */
    private function waktuKeluar(array $dataDaftarUGD): ?Carbon
    {
        $statusKunjungan = $dataDaftarUGD['rjStatus'] ?? 'A';
        if ($statusKunjungan === 'A') {
            return null;
        }

        $formatWaktu = "'dd/mm/yyyy hh24:mi:ss'";
        $waktuList = [
            $dataDaftarUGD['rjDate'] ?? null,
            DB::table('rstxn_ugdhdrs')->where('rj_no', $this->rjNo)
                ->selectRaw("to_char(waktu_selesai_pelayanan, {$formatWaktu}) as waktu_selesai")->value('waktu_selesai'),
            data_get($dataDaftarUGD, 'taskIdPelayanan.taskId7'),
            data_get($dataDaftarUGD, 'perencanaan.pengkajianMedis.selesaiPemeriksaan'),
        ];
        if ($statusKunjungan === 'I') {
            $waktuList[] = DB::table('rstxn_ribiayaselamadugds as t')
                ->join('rstxn_rihdrs as h', 'h.rihdr_no', '=', 't.ugd_no_rsri')
                ->where('t.rj_no', $this->rjNo)
                ->selectRaw("to_char(max(h.entry_date), {$formatWaktu}) as masuk_ri")->value('masuk_ri');
        }

        return collect($waktuList)->map(fn($waktu) => $this->parseWaktu($waktu))->filter()->sort()->last();
    }

    private function susunPerawatan(array $dataDaftarUGD, Carbon $selesai): array
    {
        $tglMasuk = (string) ($dataDaftarUGD['rjDate'] ?? '');

        return [
            'labelRuang' => 'Ruang / Triase',
            'ruang' => 'Unit Gawat Darurat',
            'kelas' => (string) data_get($dataDaftarUGD, 'anamnesa.pengkajianPerawatan.tingkatKegawatan', ''),
            'tglMasukRuang' => $tglMasuk,
            'tglMasuk' => $tglMasuk,
            'tglOperasi' => '',
            'beratBadan' => trim((string) data_get($dataDaftarUGD, 'pemeriksaan.nutrisi.bb', '')),
            'diagnosa' => trim((string) ($dataDaftarUGD['diagnosisFreeText'] ?? '')),
            'dpjp' => (string) ($dataDaftarUGD['drDesc'] ?? ''),
            'konsultanList' => [],
        ];
    }

    private function punyaPengeluaranCairan(): bool
    {
        return false;
    }
};
?>

{{-- input/change dihentikan di sini: memilih tanggal bukan isian, jangan sampai menandai EMR UGD "belum disimpan" --}}
<div x-on:input.stop x-on:change.stop>
    <x-tab variant="underline" wire:click="lihat" wire:loading.attr="disabled" wire:target="lihat"
        class="inline-flex items-center gap-2" title="Lihat dan cetak Monitoring Harian (A3)">
        <span class="inline-flex items-center justify-center w-6 h-6">
            <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            </svg>
        </span>
        Monitoring Harian
    </x-tab>

    @php
        $namaModal = $this->namaModalMonitoring();
        $tanggalTerbaru = array_key_first($pilihanTanggal);
        $tanggalTerlama = array_key_last($pilihanTanggal);
    @endphp
    <x-modal :name="$namaModal" size="full" height="full">
        <div class="flex flex-col h-full">
            <x-modul-dokumen.header judul="Monitoring Harian UGD" jalur="UGD"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                :namaModal="$namaModal">
                Satu lembar = pukul 07:00 sampai 06:59 besoknya. Tanda oranye tidak ikut tercetak.
            </x-modul-dokumen.header>

            <div class="relative flex-1 min-h-0 p-3 bg-gray-100 dark:bg-gray-950/40">
                @if ($pilihanTanggal)
                    <iframe wire:key="lembar-monitoring-{{ $tanggal }}" srcdoc="{{ $this->pratinjau }}" title="Monitoring Harian {{ $pilihanTanggal[$tanggal] ?? '' }}"
                        class="w-full h-full bg-white border border-hairline rounded-lg shadow-sm dark:border-gray-700"></iframe>
                @endif
                <div wire:loading.flex wire:target="tanggal, geserHari" class="absolute inset-0 items-center justify-center bg-white/60 dark:bg-gray-900/60">
                    <x-loading size="md" />
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-3 border-t border-hairline dark:border-gray-700">
                <div class="flex items-center gap-2">
                    <x-secondary-button type="button" wire:click="geserHari(-1)" wire:loading.attr="disabled" :disabled="$tanggal === $tanggalTerlama" class="gap-1">
                        <x-ikon nama="sebelumnya" /> Hari sebelumnya
                    </x-secondary-button>
                    <div class="w-40">
                        <x-select-input wire:model.live="tanggal" aria-label="Tanggal observasi">
                            @foreach ($pilihanTanggal as $nilaiTanggal => $labelTanggal)
                                <option value="{{ $nilaiTanggal }}">{{ $labelTanggal }}</option>
                            @endforeach
                        </x-select-input>
                    </div>
                    <x-secondary-button type="button" wire:click="geserHari(1)" wire:loading.attr="disabled" :disabled="$tanggal === $tanggalTerbaru" class="gap-1">
                        Hari berikutnya <x-ikon nama="berikutnya" />
                    </x-secondary-button>
                </div>
                <div class="flex items-center gap-2">
                    <x-secondary-button type="button" x-on:click="$dispatch('close-modal', { name: '{{ $namaModal }}' })"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    <x-cetak-button wire:click="cetak" label="Cetak PDF" title="Cetak PDF, kertas A3 mendatar" />
                </div>
            </div>
        </div>
    </x-modal>
</div>

<?php
// resources/views/pages/components/modul-dokumen/ri/monitoring-harian-ri/monitoring-harian-ri.blade.php
//
// "Monitoring Harian" Rawat Inap (berkas pendukung klaim): tombol → modal lihat → Cetak.
// Isi modal = blade cetak yang sama (A3 mendatar, 2 halaman, satu lembar per hari observasi).
// Hari observasi = 07:00 s/d 06:59 besoknya (kolom jam 7 … 24, 1 … 6), mengikuti formulir kertas
// "Monitoring Harian Intensive". Hanya MEMBACA data Observasi. Baris khusus intensif (CVP, EKG,
// posisi, pupil, motorik, ventilator) hanya tampil bila hari itu punya entri Jenis Observasi INTENSIF.
// Isi lembar disusun MonitoringHarianTrait, dipakai bersama Monitoring Harian UGD.

use Livewire\Component;
use Livewire\Attributes\Locked;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Dokumen\MonitoringHarianTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Support\DpjpUtamaRI;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, MonitoringHarianTrait;

    #[Locked]
    public ?string $riHdrNo = null;

    private function kodeUnit(): string
    {
        return 'RI';
    }

    private function judulUnit(): string
    {
        return 'RAWAT INAP';
    }

    private function nomorKunjungan(): ?string
    {
        return $this->riHdrNo;
    }

    private function dataKunjungan(): array
    {
        return $this->findDataRI($this->riHdrNo);
    }

    private function waktuMasuk(array $dataDaftarRi): ?Carbon
    {
        return $this->parseWaktu($dataDaftarRi['entryDate'] ?? null);
    }

    private function waktuKeluar(array $dataDaftarRi): ?Carbon
    {
        return $this->parseWaktu($dataDaftarRi['exitDate'] ?? null);
    }

    /** Ruang/kelas pada hari itu, operasi terakhir, diagnosa, dan dokter. */
    private function susunPerawatan(array $dataDaftarRi, Carbon $selesai): array
    {
        $kamar = DB::table('rsmst_trfrooms as t')
            ->leftJoin('rsmst_rooms as r', 't.room_id', '=', 'r.room_id')
            ->leftJoin('rsmst_class as c', 'r.class_id', '=', 'c.class_id')
            ->where('t.rihdr_no', $this->riHdrNo)
            ->where('t.start_date', '<', $selesai)
            ->orderByDesc('t.start_date')
            ->orderByDesc('t.trfr_no')
            ->select('r.room_name', 'c.class_desc', DB::raw("to_char(t.start_date, 'dd/mm/yyyy hh24:mi') as tgl_masuk_ruang"))
            ->first();

        $tglOperasi = DB::table('rstxn_rioks')
            ->where('rihdr_no', $this->riHdrNo)
            ->where('ok_date', '<', $selesai)
            ->selectRaw("to_char(max(ok_date), 'dd/mm/yyyy') as tgl_operasi")
            ->value('tgl_operasi');

        $dpjp = DpjpUtamaRI::nama($dataDaftarRi) ?: (string) ($dataDaftarRi['drDesc'] ?? '');
        $konsultanList = collect(data_get($dataDaftarRi, 'pengkajianAwalPasienRawatInap.levelingDokter', []))
            ->filter(fn($dokter) => is_array($dokter) && strcasecmp((string) ($dokter['levelDokter'] ?? ''), 'Utama') !== 0)
            ->pluck('drName')
            ->filter()
            ->reject(fn($namaDokter) => $namaDokter === $dpjp)
            ->unique()
            ->values()
            ->all();

        return [
            'labelRuang' => 'Ruang / Kelas',
            'ruang' => $kamar->room_name ?? ($dataDaftarRi['roomDesc'] ?? ''),
            'kelas' => $kamar->class_desc ?? '',
            'tglMasukRuang' => $kamar->tgl_masuk_ruang ?? '',
            'tglMasuk' => (string) ($dataDaftarRi['entryDate'] ?? ''),
            'tglOperasi' => (string) $tglOperasi,
            'beratBadan' => trim((string) data_get($dataDaftarRi, 'pengkajianAwalPasienRawatInap.bagian4PemeriksaanFisik.tandaVital.bb', '')),
            'diagnosa' => trim((string) data_get($dataDaftarRi, 'pengkajianDokter.diagnosaAssesment.diagnosaAwal', ''))
                ?: trim((string) data_get($dataDaftarRi, 'pengkajianAwalPasienRawatInap.bagian1DataUmum.diagnosaMasuk', '')),
            'dpjp' => $dpjp,
            'konsultanList' => $konsultanList,
        ];
    }
};
?>

{{-- input/change dihentikan di sini: memilih tanggal bukan isian, jangan sampai menandai tab Observasi "belum disimpan" --}}
<div x-on:input.stop x-on:change.stop>
    <x-tab variant="underline" wire:click="lihat" wire:loading.attr="disabled" wire:target="lihat"
        class="inline-flex items-center gap-2" title="Lihat dan cetak Monitoring Harian (A3)">
        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
        </svg>
        Monitoring Harian
    </x-tab>

    @php
        $namaModal = $this->namaModalMonitoring();
        $tanggalTerbaru = array_key_first($pilihanTanggal);
        $tanggalTerlama = array_key_last($pilihanTanggal);
    @endphp
    <x-modal :name="$namaModal" size="full" height="full">
        <div class="flex flex-col h-full">
            <x-modul-dokumen.header judul="Monitoring Harian Rawat Inap"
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

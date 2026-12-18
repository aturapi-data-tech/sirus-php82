<?php
// resources/views/pages/transaksi/rj/satu-sehat/kirim-encounter.blade.php
// SATUSEHAT · Peta 2. Encounter → Encounter (AMB; arrived → in-progress → finished)
//   Sumber  : rjDate, taskIdPelayanan.taskId4/5/7, passStatus·kunjunganId·postInap, perencanaan.tindakLanjut; IHS dari rsmst_pasiens/doctors/polis
//   Kirim   : App\Services\SatuSehat\Rj\KirimEncounterRj → kirim() POST/PUT Encounter · selesai() PUT finished · disimpan di satusehat.encounterId/encounterInProgress/encounterFinished/kebaruan
//   Urutan  : kirim = PERTAMA; selesai (encounter-selesai) = sesudah kondisi-pulang & condition, sebelum resume-medis

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Rj\KirimEncounterRj;
use App\Support\Terminologi\B01EncounterNovelty;

new class extends Component {
    // Kartu hanya TAMPILAN + tombol. Logika kirim ada di KirimEncounterRj (dipakai juga worker
    // antrean), supaya tombol manual dan pengiriman otomatis mengikuti aturan yang sama.

    public ?string $rjNo = null;
    public ?string $encounterId = null;
    public bool $encounterInProgress = false;
    public bool $encounterFinished = false;

    /**
     * Kartu mana yang dirender: 'kirim' (langkah 1, paling atas) atau 'selesai'
     * (Selesaikan Encounter, dipasang paling bawah setelah semua resource dikirim).
     * Satu komponen dua kartu — induk merender komponen ini dua kali dengan $bagian berbeda.
     */
    public string $bagian = 'kirim';

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    private function layanan(): KirimEncounterRj
    {
        return app(KirimEncounterRj::class);
    }

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Cara keluar yang akan ikut saat Finish (dari Tindak Lanjut di Perencanaan).
     * null = belum diisi → kartu memperingatkan SEBELUM tombol ditekan.
     */
    #[Computed]
    public function caraKeluar(): ?string
    {
        if (empty($this->rjNo) || $this->bagian !== 'selesai') {
            return null;
        }
        $layanan = $this->layanan();

        return $layanan->caraKeluar((string) $this->rjNo, $layanan->dataKunjungan((string) $this->rjNo))['text'] ?? null;
    }

    /**
     * Identitas kunjungan yang AKAN dikirim. Tanggal ditampilkan apa adanya dari basis data —
     * kalau kosong, di situlah Kirim akan berhenti, dan pratinjau memperlihatkan sebabnya.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }

        $layanan = $this->layanan();
        $data = $layanan->dataKunjungan((string) $this->rjNo);
        $tanggal = trim((string) ($data['rjDate'] ?? ''));
        $jamMasukRuang = $layanan->jamMasukRuang($data);

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($data['regName'] ?? '-'),
             'ket' => 'No. RM ' . ($data['regNo'] ?? '-')],
            ['label' => 'Dokter', 'nilai' => (string) ($data['drDesc'] ?? '-')],
            ['label' => 'Waktu mulai (period.start)',
             'nilai' => $tanggal ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggal ? 'status arrived (jam pendaftaran); dibekukan di SATUSEHAT begitu Encounter terbentuk' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Masuk ruang periksa (in-progress)',
             'nilai' => $jamMasukRuang ?: '(belum ada TaskId4)',
             'ket' => $jamMasukRuang ? 'TaskId4: mulai dilayani poli' : 'dikirim menyusul begitu pasien dipanggil poli'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'AMB (rawat jalan)'],
            ...B01EncounterNovelty::ringkas(B01EncounterNovelty::rawatJalan($data)),
        ];
    }

    public function mount(?string $rjNo = null, string $bagian = 'kirim'): void
    {
        $this->rjNo = $rjNo;
        $this->bagian = $bagian;
        $this->reloadState();
    }

    #[On('rj-satu-sehat.refresh')]
    public function onRefresh(string $rjNo): void
    {
        if ((string) $this->rjNo !== $rjNo) {
            return;
        }
        $this->reloadState();
    }

    private function reloadState(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $satuSehat = $this->layanan()->dataKunjungan((string) $this->rjNo)['satusehat'] ?? [];
        $this->encounterId = $satuSehat['encounterId'] ?? null;
        $this->encounterInProgress = !empty($satuSehat['encounterInProgress']);
        $this->encounterFinished = !empty($satuSehat['encounterFinished']);
    }

    public function kirimForCurrent(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $this->kirim($this->rjNo);
        $this->reloadState();
    }

    public function finishForCurrent(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $this->finish($this->rjNo);
        $this->reloadState();
    }

    /**
     * Pembungkus untuk rantai "Kirim Semua": apa pun hasilnya, langkah ini WAJIB memberi kabar
     * supaya orkestrator bisa melanjutkan. Tanpa ini rantai menggantung pada langkah pertama yang gagal.
     */
    #[On('ss-encounter-rj.kirim')]
    public function kirim(string $rjNo): void
    {
        $this->tampilkan($this->layanan()->kirim($rjNo), $rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'encounter');
    }

    /** Pembungkus rantai — lihat catatan di kirim(). */
    #[On('ss-encounter-rj.finish')]
    public function finish(string $rjNo): void
    {
        $this->tampilkan($this->layanan()->selesai($rjNo), $rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'encounter-selesai');
    }

    private function tampilkan(HasilKirim $hasil, string $rjNo): void
    {
        $this->dispatch('toast', type: $hasil->tipe, message: $hasil->pesan);
        if ($hasil->berhasil) {
            $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
        }
    }
};
?>

<div class="space-y-3">
    @if ($bagian !== 'selesai')
    {{-- Step 1: Encounter --}}
    <div class="p-4 bg-canvas border border-hairline shadow-sm rounded-xl dark:bg-gray-900 dark:border-gray-700">
        <div class="flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div
                    class="flex items-center justify-center w-8 h-8 rounded-full {{ !empty($encounterId) ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500' }}">
                    <span class="text-sm font-bold">1</span>
                </div>
                <div>
                    <div class="font-semibold text-ink dark:text-gray-100">Encounter</div>
                    <div class="text-xs text-muted dark:text-gray-400">Kunjungan pasien ke RS.</div>
                    @if (!empty($encounterId))
                        <div class="mt-1 font-mono text-xs text-success dark:text-success">
                            ID: {{ $encounterId }}
                        </div>
                        @if (!$encounterInProgress)
                            <div class="text-xs text-warning-deep dark:text-amber-200">Status datang terkirim — masuk ruang periksa menunggu TaskId4.</div>
                        @endif
                    @endif
                </div>
            </div>
            <x-primary-button type="button" wire:click="kirimForCurrent" wire:loading.attr="disabled"
                class="!bg-teal-600 hover:!bg-teal-700 {{ !empty($encounterId) && $encounterInProgress ? '!bg-emerald-600' : '' }}">
                <span wire:loading.remove wire:target="kirimForCurrent,kirim">
                    <span class="inline-flex items-center gap-1.5">
                        <x-satu-sehat.ikon-tombol :selesai="!empty($encounterId) && $encounterInProgress" jenis="kirim" />
                        {{ empty($encounterId) ? 'Kirim' : ($encounterInProgress ? 'Terkirim' : 'Kirim Masuk Ruang') }}
                    </span>
                </span>
                <span wire:loading wire:target="kirimForCurrent,kirim"><x-loading />...</span>
            </x-primary-button>
        </div>

        <x-satu-sehat.pratinjau :terbuka="$pratinjauTerbuka"
            :baris="$pratinjauTerbuka ? $this->pratinjau : []"
            kosong="Data kunjungan belum lengkap — lihat pesan saat menekan Kirim." />
    </div>
    @endif

    {{-- Selesaikan Encounter — kartu penutup, dirender oleh instance $bagian='selesai'
         yang dipasang paling bawah di modal (baru muncul setelah encounter ada). --}}
    @if ($bagian === 'selesai' && !empty($encounterId))
        <div class="flex items-center justify-between p-4 bg-canvas border-2 border-teal-300 shadow-sm rounded-xl dark:bg-gray-900 dark:border-teal-700">
            <div class="flex items-center gap-3">
                <div
                    class="flex items-center justify-center w-8 h-8 rounded-full {{ $encounterFinished ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-teal-100 text-teal-600 dark:bg-teal-900/30 dark:text-teal-400' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                    </svg>
                </div>
                <div>
                    <div class="font-semibold text-ink dark:text-gray-100">Selesaikan Encounter</div>
                    <div class="text-xs text-muted dark:text-gray-400">Update status encounter menjadi finished.</div>
                    @if ($this->caraKeluar)
                        <div class="text-xs text-body dark:text-gray-300">Cara keluar: {{ $this->caraKeluar }}</div>
                    @else
                        <div class="text-xs text-warning-deep dark:text-amber-200">Cara keluar kosong — isi Tindak Lanjut di Perencanaan EMR dulu.</div>
                    @endif
                </div>
            </div>
            <x-primary-button type="button" wire:click="finishForCurrent" wire:loading.attr="disabled"
                class="{{ $encounterFinished ? '!bg-emerald-600' : '!bg-teal-600 hover:!bg-teal-700' }}">
                <span wire:loading.remove wire:target="finishForCurrent,finish">
                    <span class="inline-flex items-center gap-1.5">
                        <x-satu-sehat.ikon-tombol :selesai="$encounterFinished" jenis="finish" />
                        {{ $encounterFinished ? 'Selesai' : 'Finish' }}
                    </span>
                </span>
                <span wire:loading wire:target="finishForCurrent,finish"><x-loading />...</span>
            </x-primary-button>
        </div>
    @endif
</div>

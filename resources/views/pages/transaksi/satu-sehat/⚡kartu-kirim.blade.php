<?php
// resources/views/pages/transaksi/satu-sehat/kartu-kirim.blade.php
// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Kartu kirim UMUM — satu komponen untuk semua langkah yang sudah memakai model langkah
// │ (App\Services\SatuSehat\Kirim). Judul, keadaan, pratinjau, dan kirim diambil dari kelas langkahnya;
// │ kartu ini tidak tahu apa pun tentang resource FHIR.
// │ Pakai   : <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="RJ" langkah="condition" :noKunjungan="$rjNo" />
// │           :hanyaPratinjau="true" = layar Coding SATUSEHAT: pratinjau terbuka, tanpa tombol, tak bisa kirim.
// │ Event   : terima `satusehat.kirim-langkah` (rantai Kirim Semua) & `{jalur}-satu-sehat.refresh`;
// │           kirim `{jalur}-satu-sehat.langkah-selesai` (WAJIB, apa pun hasilnya) & `.refresh` bila berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\MesinKirim;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public string $jalur = 'RJ';

    #[Locked]
    public string $langkah = '';

    #[Locked]
    public ?string $noKunjungan = null;

    /** Nomor bulat di kiri judul (urutan di modal); kosong = ikon centang (kartu penutup). */
    #[Locked]
    public string $nomorUrut = '';

    /** Mode pratinjau saja (layar Coding SATUSEHAT): tombol disembunyikan, kirim ditolak. */
    #[Locked]
    public bool $hanyaPratinjau = false;

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function mount(): void
    {
        $this->pratinjauTerbuka = $this->hanyaPratinjau;
    }

    protected function getListeners(): array
    {
        $awalanEvent = strtolower($this->jalur);

        return [
            'satusehat.kirim-langkah' => 'kirimDariRantai',
            "{$awalanEvent}-satu-sehat.refresh" => '$refresh',
        ];
    }

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    public function kirim(): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $berhasil = false;
        if (!empty($this->noKunjungan)) {
            // Tombol petugas (termasuk rantai Kirim Semua) = kirim manual: pembatalan isian EMR yang dihapus boleh jalan.
            $hasilKirim = app(MesinKirim::class)->jalankan($this->jalur, $this->langkah, (string) $this->noKunjungan, kirimManual: true);
            $berhasil = $hasilKirim->berhasil;
            $this->dispatch('toast', type: $hasilKirim->tipe, message: $hasilKirim->pesan);
            if ($hasilKirim->berhasil) {
                // Nama parameter ikut pendengar jalurnya: kartu RI lama menerima `riHdrNo`, RJ/UGD `rjNo`.
                $this->dispatch(strtolower($this->jalur) . '-satu-sehat.refresh', ...[$this->jalur === 'RI' ? 'riHdrNo' : 'rjNo' => (string) $this->noKunjungan]);
            }
        }
        // Rantai "Kirim Semua" menunggu kabar ini — tanpa itu rantai menggantung pada langkah yang gagal.
        // `berhasil` dipakai rantai untuk berhenti bila Encounter gagal (langkah lain pasti ikut gagal).
        $this->dispatch(strtolower($this->jalur) . '-satu-sehat.langkah-selesai', langkah: $this->langkah, berhasil: $berhasil);
    }

    public function kirimDariRantai(string $jalur, string $langkah, string $noKunjungan): void
    {
        if ($jalur === $this->jalur && $langkah === $this->langkah && $noKunjungan === (string) $this->noKunjungan) {
            $this->kirim();
        }
    }

    public function with(): array
    {
        [$langkahKirim, $keadaan, $pratinjau] = empty($this->noKunjungan)
            ? [null, null, []]
            : app(MesinKirim::class)->bacaKartu($this->jalur, $this->langkah, (string) $this->noKunjungan, $this->pratinjauTerbuka);

        return ['langkahKirim' => $langkahKirim, 'keadaan' => $keadaan, 'pratinjau' => $pratinjau];
    }
};
?>

<div>
    @if ($keadaan?->tampil || ($hanyaPratinjau && $langkahKirim))
        <div class="{{ $hanyaPratinjau
            ? 'p-3 border border-brand-green/30 rounded-xl bg-brand-green/5 dark:bg-brand-green/10 dark:border-brand-green/50'
            : 'p-4 bg-canvas border border-hairline shadow-sm rounded-xl dark:bg-gray-900 dark:border-gray-700' }}">
            <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    @unless ($hanyaPratinjau)
                    <div class="flex items-center justify-center w-8 h-8 rounded-full shrink-0 {{ $keadaan->perluUpdate ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' : ($keadaan->terkirim ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500') }}">
                        @if ($nomorUrut !== '')
                            <span class="text-sm font-bold">{{ $nomorUrut }}</span>
                        @else
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                            </svg>
                        @endif
                    </div>
                    @endunless
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">{{ $langkahKirim->judul() }}</span>
                            @if (!$hanyaPratinjau && $keadaan->perluUpdate)
                                <x-badge variant="warning">{{ $keadaan->teksBadge }}</x-badge>
                            @endif
                        </div>
                        <div class="text-xs text-muted dark:text-gray-400">{{ $langkahKirim->keterangan() }}</div>
                        @foreach ($keadaan->catatanList as $catatan)
                            <div @class([
                                'mt-1 text-xs',
                                'font-mono text-success dark:text-success' => $catatan['nada'] === 'sukses',
                                'text-warning-deep dark:text-amber-200' => $catatan['nada'] === 'peringatan',
                                'text-body dark:text-gray-300' => $catatan['nada'] === 'biasa',
                            ])>{{ $catatan['teks'] }}</div>
                        @endforeach
                    </div>
                </div>
                @unless ($hanyaPratinjau)
                <x-primary-button type="button" wire:click="kirim" wire:loading.attr="disabled" :disabled="!$keadaan->bisaDikirim"
                    class="shrink-0 {{ $keadaan->perluUpdate ? '!bg-amber-500 hover:!bg-amber-600' : ($keadaan->terkirim ? '!bg-emerald-600' : '!bg-teal-600 hover:!bg-teal-700') }}">
                    <span wire:loading.remove wire:target="kirim,kirimDariRantai">
                        <span class="inline-flex items-center gap-1.5">
                            <x-satu-sehat.ikon-tombol :selesai="$keadaan->terkirim && !$keadaan->perluUpdate" :jenis="$nomorUrut !== '' ? 'kirim' : 'finish'" />
                            {{ $keadaan->labelTombol }}
                        </span>
                    </span>
                    <span wire:loading wire:target="kirim,kirimDariRantai"><x-loading />...</span>
                </x-primary-button>
                @endunless
            </div>

            <x-satu-sehat.pratinjau :terbuka="$pratinjauTerbuka" :ringkas="$hanyaPratinjau" :baris="$pratinjau"
                :kosong="$langkahKirim->teksPratinjauKosong()" />
        </div>
    @endif
</div>

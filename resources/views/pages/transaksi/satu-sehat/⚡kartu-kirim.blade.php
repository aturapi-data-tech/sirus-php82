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
    @if ($hanyaPratinjau && $langkahKirim)
        {{-- Layar Coding SATUSEHAT: pratinjau saja, tanpa tombol. --}}
        <div class="p-3 border border-brand-green/30 rounded-xl bg-brand-green/5 dark:bg-brand-green/10 dark:border-brand-green/50">
            <span class="text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime">{{ $langkahKirim->judul() }}</span>
            <div class="text-xs text-muted dark:text-gray-400">{{ $langkahKirim->keterangan() }}</div>
            <x-satu-sehat.pratinjau :terbuka="true" :ringkas="true" :baris="$pratinjau" :kosong="$langkahKirim->teksPratinjauKosong()" />
        </div>
    @elseif ($keadaan?->tampil)
        @php
            // Narasi status untuk petugas: terkirim / berubah (update) / belum / belum bisa.
            [$teksStatus, $varianStatus, $labelStatus] = match (true) {
                $keadaan->perluUpdate => ['Sudah terkirim, data EMR berubah — tombol Kirim mengirimnya sebagai update.', 'warning', $keadaan->teksBadge],
                $keadaan->terkirim => ['Sudah terkirim ke SATUSEHAT.', 'success', 'Terkirim'],
                !$keadaan->bisaDikirim => [$keadaan->catatanList === [] ? 'Belum bisa dikirim — Encounter belum terkirim atau data EMR belum lengkap.' : 'Belum bisa dikirim — lihat catatan.', 'gray', 'Belum bisa'],
                default => ['Belum dikirim.', 'info', 'Belum dikirim'],
            };
        @endphp
        {{-- Gaya kartu Rekam Medis (resume): judul hijau kapital, baris "Label : isi". --}}
        <div class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div class="min-w-0">
                    <div class="ds-form-title">
                        @if ($nomorUrut !== '')
                            <span class="tabular-nums">{{ $nomorUrut }}</span> &middot;
                        @endif
                        {{ $langkahKirim->judul() }}
                    </div>
                    <div class="mt-1"><x-badge :variant="$varianStatus">{{ $labelStatus }}</x-badge></div>
                </div>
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
            </div>

            <div class="space-y-2.5">
                <x-satu-sehat.baris-baca label="Isi" :isi="$langkahKirim->keterangan()" lebarLabel="w-28" />
                <x-satu-sehat.baris-baca label="Status" :isi="$teksStatus" lebarLabel="w-28" />
                @foreach ($keadaan->catatanList as $catatan)
                    <div class="flex gap-3 text-base leading-relaxed pb-1.5 border-b border-hairline-soft dark:border-gray-800 last:border-0">
                        <span class="text-right w-28 shrink-0 text-muted">{{ $loop->first ? 'Catatan :' : '' }}</span>
                        <span @class([
                            'min-w-0 break-words',
                            'font-mono text-sm text-success dark:text-success' => $catatan['nada'] === 'sukses',
                            'text-warning-deep dark:text-amber-200' => $catatan['nada'] === 'peringatan',
                            'text-body dark:text-gray-300' => $catatan['nada'] === 'biasa',
                        ])>{{ $catatan['teks'] }}</span>
                    </div>
                @endforeach

                {{-- Data yang dikirim: dihitung hanya saat dibuka (belasan kartu per modal). --}}
                @if ($pratinjauTerbuka)
                    <div class="pt-2 text-sm font-semibold uppercase tracking-wide text-muted">Data yang dikirim ke SATUSEHAT</div>
                    @forelse ($pratinjau as $satu)
                        <x-satu-sehat.baris-baca :label="$satu['label'] ?? '-'" :isi="$satu['nilai'] ?? '-'" :kode="$satu['ket'] ?? null" lebarLabel="w-28" />
                    @empty
                        <p class="text-sm text-muted dark:text-gray-400">{{ $langkahKirim->teksPratinjauKosong() }}</p>
                    @endforelse
                @endif
            </div>

            <button type="button" wire:click="togglePratinjau" wire:loading.attr="disabled" wire:target="togglePratinjau"
                class="inline-flex items-center gap-1 mt-3 text-sm font-medium text-brand-green hover:underline dark:text-brand-lime">
                {{ $pratinjauTerbuka ? 'Sembunyikan data' : 'Lihat data yang dikirim' }}
                <svg class="w-4 h-4 transition-transform {{ $pratinjauTerbuka ? 'rotate-180' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                </svg>
            </button>
        </div>
    @endif
</div>

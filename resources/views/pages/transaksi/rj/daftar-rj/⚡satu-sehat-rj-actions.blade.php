<?php
// Komponen Modal Satu Sehat RJ.
// Dipisah dari daftar-rj-actions supaya orchestrator tetap ramping.
// Trigger dari parent: dispatch event 'daftar-rj.satu-sehat.open' dengan rjNo.

use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;

new class extends Component {
    use EmrRJTrait;

    public ?string $rjNo = null;
    /** Identitas pasien untuk judul panel — bukan dokumennya. */
    public string $regName = '';
    public string $regNoPasien = '';

    /**
     * URUTAN KANONIK "Kirim Semua". Bukan sekadar urutan tampilan — ada
     * ketergantungan keras di dalamnya:
     *   - encounter WAJIB pertama; semua resource lain menunjuk padanya;
     *   - medication-dispense butuh medication-request sudah terkirim (ia
     *     menautkan penyerahan ke resep lewat id yang tersimpan);
     * Mengubah urutan di sini berarti mengubah perilaku kirim, bukan tata letak.
     *
     * Finish Encounter (encounter-selesai) & Resume Medis SENGAJA TIDAK ikut (keputusan user 2026-12-19):
     * pasien tanpa obat selesai di task 5, dengan obat di task 7 — petugas menutupnya lewat tombol kartu
     * penutup masing-masing (Finish dulu, baru Resume) setelah layanan benar-benar selesai.
     */
    private const URUTAN_KIRIM = [
        'encounter', 'condition', 'observation', 'head-to-toe', 'procedure', 'medication-request',
        'chief-complaint', 'keluhan-penyerta', 'riwayat-penyakit', 'riwayat-keluarga', 'riwayat-pengobatan', 'riwayat-perjalanan', 'allergy', 'medication-dispense', 'lab', 'radiologi',
        'clinical-impression', 'penilaian', 'nyeri-kesadaran', 'status-psikologis', 'telaah-resep', 'prognosis', 'rencana-tindak-lanjut', 'kondisi-pulang',
    ];

    /** Sisa langkah yang belum dijalankan; kosong = tidak ada rantai berjalan. */
    public array $antrianKirim = [];

    /** Langkah yang sedang ditunggu kabarnya. Dikosongkan begitu kabarnya datang. */
    public string $langkahAktif = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regName = (string) ($data['regName'] ?? '');
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
    }

    public function kirimSemua(): void
    {
        if (empty($this->rjNo)) {
            return;
        }

        // Sekali jalan saja. Tanpa penjaga ini, klik kedua MERESTART antrean dari
        // awal sementara langkah pertama masih di udara — dua rantai berjalan
        // bergantian dan langkah yang sama berangkat dua kali ke SATUSEHAT.
        if (!empty($this->antrianKirim) || $this->langkahAktif !== '') {
            $this->dispatch('toast', type: 'info', message: 'Kirim Semua sedang berjalan. Tunggu selesai, atau tekan Hentikan.');
            return;
        }

        $this->antrianKirim = self::URUTAN_KIRIM;
        $this->langkahAktif = '';
        $this->jalankanLangkahBerikutnya();
    }

    public function batalkanKirimSemua(): void
    {
        $this->antrianKirim = [];
        $this->langkahAktif = '';
        $this->dispatch('toast', type: 'info', message: 'Kirim Semua dihentikan. Langkah yang sudah berjalan tidak dibatalkan.');
    }

    /**
     * Satu langkah dijalankan per putaran, TIDAK ditembakkan serentak. Kalau 14
     * event dilepas sekaligus, Livewire menjalankannya paralel dan Condition bisa
     * berangkat sebelum Encounter-nya ada.
     */
    private function jalankanLangkahBerikutnya(): void
    {
        $langkah = array_shift($this->antrianKirim);
        if ($langkah === null) {
            $this->langkahAktif = '';
            $this->dispatch('toast', type: 'success', message: 'Kirim Semua selesai. Periksa status tiap langkah di bawah.');
            return;
        }

        $this->langkahAktif = $langkah;

        // Langkah yang sudah memakai model langkah (kartu umum) → satu event bersama.
        if (DaftarLangkahKirim::ada('RJ', $langkah)) {
            $this->dispatch('satusehat.kirim-langkah', jalur: 'RJ', langkah: $langkah, noKunjungan: (string) $this->rjNo);
            return;
        }

        $this->dispatch('ss-' . $langkah . '-rj.kirim', rjNo: $this->rjNo);
    }

    /**
     * Kabar selesai dari sebuah langkah. Dicocokkan dengan langkah yang SEDANG
     * ditunggu, lalu penandanya dikosongkan — kartu Encounter dirender dua kali
     * (bagian kirim & selesai) sehingga satu event bisa dijawab dua instance, dan
     * tanpa pencocokan ini antrean akan melompati satu langkah.
     */
    #[On('rj-satu-sehat.langkah-selesai')]
    public function langkahSelesai(string $langkah): void
    {
        if ($this->langkahAktif === '' || $langkah !== $this->langkahAktif) {
            return;
        }

        $this->langkahAktif = '';
        $this->jalankanLangkahBerikutnya();
    }

    public function mount(?string $initialRjNo = null): void
    {
        if (!empty($initialRjNo)) {
            $this->rjNo = $initialRjNo;
            $this->loadData();
        }
    }

    #[On('daftar-rj.satu-sehat.open')]
    public function handleOpenSatuSehat(string $rjNo): void
    {
        // Antrean SELALU direset saat modal dibuka. Rantai yang tersangkut pada
        // pasien sebelumnya tidak boleh ikut terbawa: langkah berikutnya akan
        // dikirim atas nama pasien yang SEDANG dibuka, bukan pemilik aslinya.
        $this->antrianKirim = [];
        $this->langkahAktif = '';

        $this->rjNo = $rjNo;

        if (!$this->loadData()) {
            return;
        }

        $this->dispatch('open-modal', name: 'rj-satu-sehat');
    }

    /**
     * Tutup lewat server supaya penanda kunjungan dikosongkan: isi modal dibungkus
     * guard if($rjNo) di template, jadi seluruh langkah SATUSEHAT ikut dihapus saat tutup, bukan
     * tinggal tersembunyi. Antrean kirim ikut dikosongkan (sama seperti saat buka).
     * Escape / klik backdrop tetap menutup di sisi Alpine saja.
     */
    public function closeModal(): void
    {
        $this->antrianKirim = [];
        $this->langkahAktif = '';
        $this->rjNo = null;
        $this->regName = '';
        $this->regNoPasien = '';
        $this->dispatch('close-modal', name: 'rj-satu-sehat');
    }

    #[On('rj-satu-sehat.refresh')]
    public function onRefresh(string $rjNo): void
    {
        if ((string) $this->rjNo !== $rjNo) {
            return;
        }
        $this->loadData();
    }

    private function loadData(): bool
    {
        if (empty($this->rjNo)) {
            return false;
        }
        $data = $this->findDataRJ($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        return true;
    }
};
?>

<div>
    <x-modal name="rj-satu-sehat" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali
             (anak memuat datanya dari prop), tutup = dihapus tanpa mount ulang. --}}
        @if ($rjNo)
        <div class="flex flex-col min-h-0">
            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Kirim Satu Sehat" ikon="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" jalur="RJ">
                <span class="font-semibold">{{ $regName ?: '-' }}</span>
                &mdash; RM: {{ $regNoPasien ?: '-' }}
                &mdash; RJ: {{ $rjNo ?? '-' }}
            </x-modul-dokumen.header>
            {{-- KIRIM SEMUA — menjalankan seluruh langkah URUTAN_KIRIM berurutan, satu per putaran.
                 Sengaja TIDAK memakai orkestrator lama KirimRawatJalanTrait (583 baris,
                 tak dipakai siapa pun): ia salinan logika terpisah yang tidak ikut
                 menerima perbaikan pemulihan duplikat, penyimpanan hasil parsial,
                 maupun guard tanggal kunjungan kosong. --}}
            <div class="flex flex-wrap items-center justify-end gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                @if (!empty($antrianKirim) || $langkahAktif !== '')
                    {{-- Spinner dirender apa adanya, TIDAK lewat wire:loading: tiap langkah
                         dijalankan oleh komponen ANAK, jadi wadah ini sendiri tidak sedang
                         memuat dan wire:loading di sini takkan pernah menyala. Selama antrean
                         belum habis, prosesnya memang sedang berjalan — itu yang ditandai. --}}
                    <span class="inline-flex items-center gap-1.5 text-xs text-muted dark:text-gray-400">
                        <x-loading class="text-teal-600 dark:text-teal-400" />
                        Mengirim <span class="font-semibold">{{ $langkahAktif ?: '…' }}</span>
                        · sisa {{ count($antrianKirim) }} langkah
                    </span>
                    <x-danger-button type="button" wire:click="batalkanKirimSemua">
                        <span class="inline-flex items-center gap-1.5">
                            <x-satu-sehat.ikon-tombol jenis="hentikan" />
                            Hentikan
                        </span>
                    </x-danger-button>
                @else
                    <x-confirm-button variant="primary" action="kirimSemua()"
                        title="Kirim semua langkah ke SATUSEHAT?"
                        message="Semua langkah dijalankan berurutan mulai dari Encounter. Langkah yang datanya belum lengkap akan ditolak dan dilewati — rantai tetap lanjut. Finish Encounter & Resume Medis TIDAK ikut — tekan tombolnya sendiri di bawah setelah layanan selesai. Kiriman yang sudah berangkat TIDAK bisa dibatalkan."
                        confirmText="Ya, Kirim Semua"
                        wire:key="kirim-semua-{{ $rjNo ?? 'none' }}">
                        <span class="inline-flex items-center gap-1.5">
                            <x-satu-sehat.ikon-tombol />
                            Kirim Semua
                        </span>
                    </x-confirm-button>
                @endif
            </div>

            {{-- BODY — 5 SFC self-contained --}}
            <div class="relative flex-1 px-6 py-6 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">

                {{-- PENGHALANG selama Kirim Semua berjalan. Tiap langkah menunggu jawaban
                     SATUSEHAT, jadi jendela untuk salah klik lebar: tanpa ini petugas bisa
                     menekan Kirim di kartu lain di tengah rantai dan mengirim satu langkah
                     dua kali. Dipasang di wadah, bukan menonaktifkan 41 tombol satu per
                     satu — dan sekalian jadi penanda visual bahwa proses sedang jalan.
                     Header di atasnya tetap bisa diklik, jadi tombol Hentikan tetap hidup. --}}
                @if (!empty($antrianKirim) || $langkahAktif !== '')
                    <div class="absolute inset-0 z-20 cursor-not-allowed bg-surface-soft/60 dark:bg-gray-950/40"
                        title="Kirim Semua sedang berjalan — tekan Hentikan di atas untuk membatalkan sisanya.">
                    </div>
                @endif

                {{-- Grid, bukan tumpukan: modal ini full-width dan 13-15 kartu berderet ke
                     bawah menyisakan dua pertiga layar kosong. items-start supaya kartu
                     yang pratinjaunya dibuka memanjang sendiri, tidak ikut menarik tinggi
                     tetangga sebarisnya. --}}
                <div class="grid items-start max-w-7xl gap-3 mx-auto grid-cols-1 md:grid-cols-2 xl:grid-cols-3">
                    <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="RJ" langkah="encounter" nomorUrut="1" :noKunjungan="$rjNo"
                        wire:key="ss-encounter-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="RJ" langkah="condition" nomorUrut="2" :noKunjungan="$rjNo"
                        wire:key="ss-condition-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-observation :rjNo="$rjNo"
                        wire:key="ss-observation-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-head-to-toe :rjNo="$rjNo"
                        wire:key="ss-head-to-toe-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-procedure :rjNo="$rjNo"
                        wire:key="ss-procedure-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-medication-request :rjNo="$rjNo"
                        wire:key="ss-medication-request-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-chief-complaint :rjNo="$rjNo"
                        wire:key="ss-chief-complaint-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-keluhan-penyerta :rjNo="$rjNo"
                        wire:key="ss-keluhan-penyerta-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-riwayat-penyakit :rjNo="$rjNo"
                        wire:key="ss-riwayat-penyakit-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-riwayat-keluarga :rjNo="$rjNo"
                        wire:key="ss-riwayat-keluarga-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-riwayat-pengobatan :rjNo="$rjNo"
                        wire:key="ss-riwayat-pengobatan-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-riwayat-perjalanan :rjNo="$rjNo"
                        wire:key="ss-riwayat-perjalanan-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-allergy :rjNo="$rjNo"
                        wire:key="ss-allergy-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-medication-dispense :rjNo="$rjNo"
                        wire:key="ss-medication-dispense-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-lab :rjNo="$rjNo"
                        wire:key="ss-lab-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-radiologi :rjNo="$rjNo"
                        wire:key="ss-radiologi-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-clinical-impression :rjNo="$rjNo"
                        wire:key="ss-clinical-impression-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-penilaian :rjNo="$rjNo"
                        wire:key="ss-penilaian-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-nyeri-kesadaran :rjNo="$rjNo"
                        wire:key="ss-nyeri-kesadaran-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-status-psikologis :rjNo="$rjNo"
                        wire:key="ss-status-psikologis-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-telaah-resep :rjNo="$rjNo"
                        wire:key="ss-telaah-resep-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-prognosis :rjNo="$rjNo"
                        wire:key="ss-prognosis-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-rencana-tindak-lanjut :rjNo="$rjNo"
                        wire:key="ss-rencana-tindak-lanjut-rj-{{ $rjNo ?? 'none' }}" />
                    <livewire:pages::transaksi.rj.satu-sehat.kirim-kondisi-pulang :rjNo="$rjNo"
                        wire:key="ss-kondisi-pulang-rj-{{ $rjNo ?? 'none' }}" />

                    {{-- Dua kartu penutup melebar SATU BARIS PENUH: keduanya langkah akhir
                         yang berurutan (finish dulu, baru resume), jadi menyelipkannya di
                         tengah baris grid akan mengaburkan urutannya. --}}
                    <div class="md:col-span-2 xl:col-span-3 space-y-3">
                        {{-- Penutup: status encounter jadi finished. Sengaja paling bawah —
                             dikerjakan setelah semua resource di atasnya terkirim. MANUAL saja:
                             tidak ikut Kirim Semua maupun antrean otomatis. --}}
                        <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="RJ" langkah="encounter-selesai" :noKunjungan="$rjNo"
                            wire:key="ss-encounter-selesai-rj-{{ $rjNo ?? 'none' }}" />

                        {{-- Resume medis dikirim SESUDAH encounter finished (playbook Bab 28),
                             jadi kartunya di bawah kartu penutup di atas. --}}
                        <livewire:pages::transaksi.rj.satu-sehat.kirim-resume-medis :rjNo="$rjNo"
                            wire:key="ss-resume-medis-rj-{{ $rjNo ?? 'none' }}" />
                    </div>
                </div>
            </div>
        </div>
        @endif
    </x-modal>
</div>

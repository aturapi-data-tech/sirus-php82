<?php
// Komponen Modal Satu Sehat RI (Rawat Inap).
// Port dari satu-sehat-rj-actions. Trigger: event 'daftar-ri.satu-sehat.open' dengan riHdrNo.
// Body: kartu umum model langkah (pages::transaksi.satu-sehat.kartu-kirim jalur RI, DaftarLangkahKirim::RI).

use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ri\EmrRITrait;

new class extends Component {
    use EmrRITrait;

    public ?string $riHdrNo = null;
    /** Identitas pasien untuk judul panel — bukan dokumennya. */
    public string $regName = '';
    public string $regNoPasien = '';
    public string $roomDesc = '';

    /**
     * URUTAN KANONIK "Kirim Semua". Bukan sekadar urutan tampilan — ada
     * ketergantungan keras di dalamnya:
     *   - encounter WAJIB pertama; semua resource lain menunjuk padanya;
     *   - medication-dispense butuh medication-request sudah terkirim.
     * Kartu penutup (KARTU_PENUTUP) SENGAJA TIDAK ikut — seragam RJ/UGD/RI (keputusan user 2026-12-23): Finish
     * Encounter (butuh diagnosa, RuleNumber 10457) → Selesaikan Episode (hanya episode LAMA; RI biasa tak lagi
     * mengirim EpisodeOfCare) → Resume Medis, ditekan petugas sesudah pasien pulang.
     * chief-complaint & allergy kini aktif (kodenya diisi di layar Coding SATUSEHAT RI, node
     * kodingSatuSehat) — dulu dimatikan menunggu LOV SNOMED di Pengkajian Dokter.
     */
    public const URUTAN_KIRIM = [
        'encounter', 'condition', 'procedure', 'observation', 'head-to-toe', 'medication-request',
        'chief-complaint', 'keluhan-penyerta', 'riwayat-penyakit', 'riwayat-keluarga',
        'riwayat-pengobatan', 'riwayat-perjalanan', 'allergy', 'medication-dispense',
        'observasi-lanjutan', 'lab', 'radiologi', 'pemeriksaan-alat', 'cppt', 'penilaian', 'status-psikologis', 'diet',
        'edukasi', 'perencanaan-pulang', 'prognosis', 'rencana-tindak-lanjut', 'kondisi-pulang',
        'persalinan', 'bayi-baru-lahir', 'smpk',
    ];

    /** Baris penutup di bawah grid, berurutan. Kartu tanpa nomor = ikon Finish (seperti RJ/UGD). */
    public const KARTU_PENUTUP = ['encounter-selesai', 'episode-selesai', 'resume-medis'];


    /** Sisa langkah yang belum dijalankan; kosong = tidak ada rantai berjalan. */
    public array $antrianKirim = [];

    /** Langkah yang sedang ditunggu kabarnya. Dikosongkan begitu kabarnya datang. */
    public string $langkahAktif = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regName = (string) ($data['regName'] ?? '');
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        $this->roomDesc = (string) ($data['roomDesc'] ?? '');
    }

    public function kirimSemua(): void
    {
        if (empty($this->riHdrNo)) {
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
     * Satu langkah dijalankan per putaran, TIDAK ditembakkan serentak. Kalau 15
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

        // Semua langkah RI = kartu umum (DaftarLangkahKirim::RI) — dipanggil lewat event bersama.
        $this->dispatch('satusehat.kirim-langkah', jalur: 'RI', langkah: $langkah, noKunjungan: (string) $this->riHdrNo);
    }

    /**
     * Kabar selesai dari sebuah langkah, dicocokkan dengan yang SEDANG ditunggu
     * lalu penandanya dikosongkan. Pencocokan ini juga menangkal laporan susulan
     * dari tombol Kirim satuan yang ditekan petugas di tengah rantai berjalan.
     */
    #[On('ri-satu-sehat.langkah-selesai')]
    public function langkahSelesai(string $langkah, bool $berhasil = true): void
    {
        if ($this->langkahAktif === '' || $langkah !== $this->langkahAktif) {
            return;
        }

        $this->langkahAktif = '';

        // Encounter gagal → semua langkah lain pasti gagal "Kirim Encounter terlebih dahulu" (pola RJ/UGD).
        // Kartu RI lama tidak mengirim `berhasil` → dianggap berhasil, perilaku lama tetap.
        if ($langkah === 'encounter' && !$berhasil) {
            $this->antrianKirim = [];
            $this->dispatch('toast', type: 'error', message: 'Kirim Semua dihentikan: Encounter gagal, langkah lain tidak dijalankan. Betulkan penyebabnya lalu Kirim Semua lagi.');

            return;
        }

        $this->jalankanLangkahBerikutnya();
    }

    public function mount(?string $initialRiHdrNo = null): void
    {
        if (!empty($initialRiHdrNo)) {
            $this->riHdrNo = $initialRiHdrNo;
            $this->loadData();
        }
    }

    #[On('daftar-ri.satu-sehat.open')]
    public function handleOpenSatuSehat(string $riHdrNo): void
    {
        // Antrean SELALU direset saat modal dibuka. Rantai yang tersangkut pada
        // pasien sebelumnya tidak boleh ikut terbawa: langkah berikutnya akan
        // dikirim atas nama pasien yang SEDANG dibuka, bukan pemilik aslinya.
        $this->antrianKirim = [];
        $this->langkahAktif = '';

        $this->riHdrNo = $riHdrNo;

        if (!$this->loadData()) {
            return;
        }

        $this->dispatch('open-modal', name: 'ri-satu-sehat');
    }

    /**
     * Tutup lewat server supaya penanda kunjungan dikosongkan: isi modal dibungkus
     * guard if($riHdrNo) di template, jadi seluruh langkah SATUSEHAT ikut dihapus saat tutup, bukan
     * tinggal tersembunyi. Antrean kirim ikut dikosongkan (sama seperti saat buka).
     * Escape / klik backdrop tetap menutup di sisi Alpine saja.
     */
    public function closeModal(): void
    {
        $this->antrianKirim = [];
        $this->langkahAktif = '';
        $this->riHdrNo = null;
        $this->regName = '';
        $this->regNoPasien = '';
        $this->roomDesc = '';
        $this->dispatch('close-modal', name: 'ri-satu-sehat');
    }

    #[On('ri-satu-sehat.refresh')]
    public function onRefresh(string $riHdrNo): void
    {
        if ((string) $this->riHdrNo !== $riHdrNo) {
            return;
        }
        $this->loadData();
    }

    private function loadData(): bool
    {
        if (empty($this->riHdrNo)) {
            return false;
        }
        $data = $this->findDataRI($this->riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Inap tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        return true;
    }
};
?>

<div>
    <x-modal name="ri-satu-sehat" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali
             (anak memuat datanya dari prop), tutup = dihapus tanpa mount ulang. --}}
        @if ($riHdrNo)
        <div class="flex flex-col min-h-full">
            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Kirim Satu Sehat" ikon="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" jalur="RI">
                <span class="font-semibold">{{ $regName ?: '-' }}</span>
                &mdash; RM: {{ $regNoPasien ?: '-' }}
                &mdash; RI: {{ $riHdrNo ?? '-' }}
                @if (filled($roomDesc))
                    &mdash; Kamar: {{ $roomDesc }}
                @endif
            </x-modul-dokumen.header>
            {{-- KIRIM SEMUA — menjalankan seluruh langkah URUTAN_KIRIM berurutan, satu per putaran.
                 Sengaja TIDAK memakai orkestrator lama KirimRawatJalanTrait (583 baris,
                 tak dipakai siapa pun): ia salinan logika terpisah yang tidak ikut
                 menerima perbaikan pemulihan duplikat, penyimpanan hasil parsial,
                 maupun guard tanggal masuk kosong. --}}
            <div class="flex flex-wrap items-center justify-end gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                {{-- Cek di SATUSEHAT: baca isi yang tersimpan di SATUSEHAT untuk kunjungan ini (GET saja). --}}
                <livewire:pages::transaksi.satu-sehat.cek-satu-sehat jalur="RI" :noKunjungan="$riHdrNo"
                    wire:key="cek-satusehat-ri-{{ $riHdrNo ?? 'none' }}" />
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
                        wire:key="kirim-semua-ri-{{ $riHdrNo ?? 'none' }}">
                        <span class="inline-flex items-center gap-1.5">
                            <x-satu-sehat.ikon-tombol />
                            Kirim Semua
                        </span>
                    </x-confirm-button>
                @endif
            </div>

            {{-- BODY — kartu umum per langkah (grid bernomor) + baris penutup --}}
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
                    {{-- Kartu umum per langkah, urutan & nomor = Kirim Semua. --}}
                    @foreach ($this::URUTAN_KIRIM as $indeksLangkah => $langkahKirim)
                        <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="RI" :langkah="$langkahKirim" :nomorUrut="(string) ($indeksLangkah + 1)" :noKunjungan="$riHdrNo"
                            wire:key="ss-{{ $langkahKirim }}-ri-{{ $riHdrNo ?? 'none' }}" />
                    @endforeach

                    {{-- Kartu penutup melebar SATU BARIS PENUH (seragam RJ/UGD): Finish Encounter → Selesaikan
                         Episode (hanya tampil bila episode lama ada) → Resume Medis. MANUAL saja: tidak ikut Kirim
                         Semua maupun antrean otomatis. Resume bernomor terakhir, seperti RJ/UGD. --}}
                    <div class="md:col-span-2 xl:col-span-3 space-y-3">
                        @foreach ($this::KARTU_PENUTUP as $langkahPenutup)
                            <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="RI" :langkah="$langkahPenutup"
                                :nomorUrut="$langkahPenutup === 'resume-medis' ? (string) (count($this::URUTAN_KIRIM) + 1) : ''" :noKunjungan="$riHdrNo"
                                wire:key="ss-{{ $langkahPenutup }}-ri-{{ $riHdrNo ?? 'none' }}" />
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
        @endif
    </x-modal>
</div>

<?php
// Komponen Modal Satu Sehat UGD — pola sama satu-sehat-rj-actions.
// Trigger dari parent: dispatch event 'daftar-ugd.satu-sehat.open' dengan rjNo (= rj_no ugdhdrs).
// CATATAN UGD (beda dari RJ): Encounter class EMER, tanpa poli (lokasi via env/DB), ada kartu Kedatangan & Triase.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;

new class extends Component {
    use EmrUGDTrait;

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
     * Finish Encounter (encounter-selesai) & Resume Medis SENGAJA TIDAK ikut — seragam RJ/UGD/RI (keputusan user
     * 2026-12-23, mengikuti RJ 2026-12-19): petugas menutupnya lewat kartu penutup di bawah grid setelah layanan
     * benar-benar selesai (Finish dulu — butuh diagnosa, RuleNumber 10457 — baru Resume).
     */
    private const URUTAN_KIRIM = [
        'encounter', 'kedatangan', 'condition', 'observation', 'head-to-toe', 'persalinan', 'bayi-baru-lahir', 'procedure', 'medication-request',
        'chief-complaint', 'riwayat-penyakit', 'riwayat-keluarga', 'riwayat-pengobatan',
        'riwayat-perjalanan', 'allergy', 'medication-dispense', 'pemberian-obat', 'lab', 'radiologi', 'pemeriksaan-alat', 'laporan-operasi',
        'clinical-impression', 'penilaian', 'nyeri-kesadaran', 'status-psikologis', 'telaah-resep',
        'rencana-rawat', 'asuhan-keperawatan', 'edukasi', 'rencana-tindak-lanjut', 'permintaan-rawat-inap', 'perencanaan-pulang', 'kondisi-pulang', 'smpk',
    ];

    /**
     * Kartu di grid modal (urutan tampil) → nomor bulat di kartu. Semua langkah memakai model langkah
     * (DaftarLangkahKirim::UGD) lewat kartu umum pages::transaksi.satu-sehat.kartu-kirim; kartu Volt lama
     * ugd/satu-sehat/⚡kirim-* dihapus 2026-12-20. Kartu penutup (Finish, Resume) di bawah grid.
     */
    public const KARTU_GRID = [
        'encounter' => '1', 'kedatangan' => '2', 'condition' => '3', 'observation' => '4', 'head-to-toe' => '4b', 'persalinan' => '4c', 'bayi-baru-lahir' => '4d',
        'procedure' => '5', 'medication-request' => '6', 'chief-complaint' => '7', 'riwayat-penyakit' => '8',
        'riwayat-keluarga' => '9', 'riwayat-pengobatan' => '10', 'riwayat-perjalanan' => '11', 'allergy' => '12',
        'medication-dispense' => '13', 'pemberian-obat' => '14', 'lab' => '15', 'radiologi' => '16', 'pemeriksaan-alat' => '16a', 'laporan-operasi' => '16b',
        'clinical-impression' => '17', 'penilaian' => '18', 'nyeri-kesadaran' => '19', 'status-psikologis' => '20',
        'telaah-resep' => '21', 'rencana-rawat' => '21b', 'asuhan-keperawatan' => '21c', 'edukasi' => '21d', 'rencana-tindak-lanjut' => '22', 'permintaan-rawat-inap' => '22b', 'perencanaan-pulang' => '23', 'kondisi-pulang' => '24', 'smpk' => '24b',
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

        // Semua kartu = kartu umum → satu event bersama; hanya kartu langkah ini yang mengirim.
        $this->dispatch('satusehat.kirim-langkah', jalur: 'UGD', langkah: $langkah, noKunjungan: (string) $this->rjNo);
    }

    /**
     * Kabar selesai dari sebuah langkah, dicocokkan dengan yang SEDANG ditunggu
     * lalu penandanya dikosongkan. Di UGD kartu Encounter memang hanya dirender
     * sekali (tombol Kirim & Finish menyatu), tapi pencocokan ini tetap dipasang:
     * ia juga menangkal laporan susulan dari tombol Kirim satuan yang ditekan
     * petugas di tengah rantai berjalan.
     */
    #[On('ugd-satu-sehat.langkah-selesai')]
    public function langkahSelesai(string $langkah, bool $berhasil = true): void
    {
        if ($this->langkahAktif === '' || $langkah !== $this->langkahAktif) {
            return;
        }

        $this->langkahAktif = '';

        // Encounter gagal → semua langkah lain pasti gagal "Kirim Encounter terlebih dahulu" (pola RJ).
        // Kartu lama tidak mengirim `berhasil` → dianggap berhasil, perilaku lama tetap.
        if ($langkah === 'encounter' && !$berhasil) {
            $this->antrianKirim = [];
            $this->dispatch('toast', type: 'error', message: 'Kirim Semua dihentikan: Encounter gagal, langkah lain tidak dijalankan. Betulkan penyebabnya lalu Kirim Semua lagi.');

            return;
        }

        $this->jalankanLangkahBerikutnya();
    }

    public function mount(?string $initialRjNo = null): void
    {
        if (!empty($initialRjNo)) {
            $this->rjNo = $initialRjNo;
            $this->loadData();
        }
    }

    #[On('daftar-ugd.satu-sehat.open')]
    #[Authorize('pintu.daftar-ugd.satu-sehat.open')]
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

        $this->dispatch('open-modal', name: 'ugd-satu-sehat');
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
        $this->dispatch('close-modal', name: 'ugd-satu-sehat');
    }

    #[On('ugd-satu-sehat.refresh')]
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
        $data = $this->findDataUGD($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        return true;
    }
};
?>

<div>
    <x-modal name="ugd-satu-sehat" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali
             (anak memuat datanya dari prop), tutup = dihapus tanpa mount ulang. --}}
        @if ($rjNo)
        <div class="flex flex-col min-h-full">
            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Kirim Satu Sehat" ikon="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" jalur="UGD">
                <span class="font-semibold">{{ $regName ?: '-' }}</span>
                &mdash; RM: {{ $regNoPasien ?: '-' }}
                &mdash; UGD: {{ $rjNo ?? '-' }}
            </x-modul-dokumen.header>
            {{-- KIRIM SEMUA — menjalankan seluruh langkah URUTAN_KIRIM berurutan, satu per putaran.
                 Sengaja TIDAK memakai orkestrator lama KirimRawatJalanTrait (583 baris,
                 tak dipakai siapa pun): ia salinan logika terpisah yang tidak ikut
                 menerima perbaikan pemulihan duplikat, penyimpanan hasil parsial,
                 maupun guard tanggal masuk kosong. --}}
            <div class="flex flex-wrap items-center justify-end gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                {{-- Cek di SATUSEHAT: baca isi yang tersimpan di SATUSEHAT untuk kunjungan ini (GET saja). --}}
                <livewire:pages::transaksi.satu-sehat.cek-satu-sehat jalur="UGD" :noKunjungan="$rjNo"
                    wire:key="cek-satusehat-ugd-{{ $rjNo ?? 'none' }}" />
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
                        wire:key="kirim-semua-ugd-{{ $rjNo ?? 'none' }}">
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
                    @foreach ($this::KARTU_GRID as $langkah => $nomorUrut)
                        <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="UGD" :langkah="$langkah" :nomorUrut="$nomorUrut" :noKunjungan="$rjNo"
                            wire:key="ss-{{ $langkah }}-ugd-{{ $rjNo ?? 'none' }}" />
                    @endforeach

                    {{-- Dua kartu penutup melebar SATU BARIS PENUH (seragam RJ/UGD/RI): Finish dulu, baru Resume
                         (playbook IGD: resume sesudah encounter finished). MANUAL saja: tidak ikut Kirim Semua
                         maupun antrean otomatis. --}}
                    <div class="md:col-span-2 xl:col-span-3 space-y-3">
                        <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="UGD" langkah="encounter-selesai" :noKunjungan="$rjNo"
                            wire:key="ss-encounter-selesai-ugd-{{ $rjNo ?? 'none' }}" />
                        <livewire:pages::transaksi.satu-sehat.kartu-kirim jalur="UGD" langkah="resume-medis" nomorUrut="25" :noKunjungan="$rjNo"
                            wire:key="ss-resume-medis-ugd-{{ $rjNo ?? 'none' }}" />
                    </div>
                </div>
            </div>
        </div>
        @endif
    </x-modal>
</div>

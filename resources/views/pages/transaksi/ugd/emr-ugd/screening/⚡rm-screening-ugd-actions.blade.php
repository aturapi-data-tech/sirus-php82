<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Services\SatuSehat\AntreanSatuSehat;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    // true hanya selama modal screening terbuka — guard @if isi modal (rendering() selalu
    // mengisi dataDaftar*[screening], jadi array itu tidak bisa dipakai sebagai penanda).
    public bool $screeningTerbuka = false;
    public bool $isEmrLocked = false;   // kunci EMR-level (kunjungan selesai) — tak bisa dibuka dari sini
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: hanya cabang `screening` — sekaligus model form
     * (jalur validasi & wire:model kini `screening.*`).
     *
     * Komponen ini memang SUDAH menahan irisan saja (dulu dibungkus
     * ['screening' => ...] di dalam properti dokumen); pembungkusnya kini dilepas.
     */
    public array $screening = [];

    // Radio properties — sync terpisah seperti klaimId
    public string $pernafasan = '';
    public string $kesadaran = '';
    public string $nadi = '';
    public string $nyeriDada = '';
    public string $nyeriDadaTingkat = '';
    public string $prioritasPelayanan = '';

    // Radio properties penilaian P0 — hanya relevan saat tanda henti jantung-nafas
    public string $tandaKematianPasti = '';
    public string $tindakanResusitasi = '';
    public string $dinyatakanMeninggal = '';

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->screening = is_array($data['screening'] ?? null) ? $data['screening'] : [];
    }
    protected array $renderAreas = ['modal-screening-ugd'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['modal-screening-ugd']);
    }

    public function rendering(): void
    {
        $this->screening = array_replace_recursive($this->getDefaultScreening(), $this->screening);
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-screening-ugd')]
    #[Authorize('pintu.open-rm-screening-ugd')]
    public function openScreening(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        // Tahan HANYA slice screening — record UGD penuh tidak dipakai blade & di-baca ulang
        // saat save(); menahannya bikin tiap roundtrip .live re-serialize payload besar (lag).
        $screeningData = $data['screening'] ?? null;
        $this->screening = is_array($screeningData) ? $screeningData : $this->getDefaultScreening();

        // Kunci berlapis: (a) EMR-level (kunjungan selesai) → tak bisa dibuka dari sini;
        // (b) sudah TTD petugas → terkunci, TAPI bisa "Buka Kunci" (Admin/Manager).
        $this->isEmrLocked = $this->checkEmrUGDStatus($rjNo);
        $this->isFormLocked = $this->isEmrLocked || filled($this->screening['petugasPelayanan'] ?? '');

        // Sync radio properties dari data
        $sc = $this->screening;
        $this->pernafasan = $sc['pernafasan'] ?? '';
        $this->kesadaran = $sc['kesadaran'] ?? '';
        $this->nadi = $sc['nadi'] ?? '';
        $this->nyeriDada = $sc['nyeriDada'] ?? '';
        $this->nyeriDadaTingkat = $sc['nyeriDadaTingkat'] ?? '';
        $this->prioritasPelayanan = $sc['prioritasPelayanan'] ?? '';
        $this->tandaKematianPasti = $sc['tandaKematianPasti'] ?? '';
        $this->tindakanResusitasi = $sc['tindakanResusitasi'] ?? '';
        $this->dinyatakanMeninggal = $sc['dinyatakanMeninggal'] ?? '';

        $this->screeningTerbuka = true;
        $this->incrementVersion('modal-screening-ugd');
        $this->dispatch('open-modal', name: 'rm-screening-ugd-actions');
    }

    /* ===============================
     | CLOSE
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'rm-screening-ugd-actions');
    }

    /* ===============================
     | TRIASE
     =============================== */

    /**
     * Tanda henti jantung-nafas: pasien tak bernafas DAN nadi tak teraba.
     * Ini gerbang penilaian P0 — selama false, seluruh blok P0 tak relevan.
     */
    public function isHentiJantungNafas(): bool
    {
        return $this->pernafasan === 'Henti Nafas' && $this->nadi === 'Tidak Teraba';
    }

    /**
     * Rencana sinkronisasi hasil P0 ke konsumen di luar screening.
     *
     * Prinsipnya: screening hanya boleh MENCABUT apa yang dipasangnya sendiri. Perawat
     * bisa menetapkan P0 manual di Anamnesa tanpa lewat screening — kalau screening
     * main timpa, triase perawat itu hilang diam-diam. Karena itu pencabutan hanya
     * terjadi bila screening tersimpan sebelumnya memang ber-P0 ($triaseTersimpan).
     *
     * @param  string      $triaseTersimpan Nilai screening.triaseSaran yang ada di DB (sebelum save ini)
     * @param  string|null $triaseSaran     Hasil hitungTriase() sekarang
     * @param  string      $triaseAnamnesa  Nilai anamnesa...tingkatKegawatan yang ada di DB
     * @return array{setTriaseAnamnesa: ?string, setDeathStatus: ?bool} null = jangan sentuh
     */
    public function rencanaSinkronisasiP0(string $triaseTersimpan, ?string $triaseSaran, string $triaseAnamnesa): array
    {
        $isP0 = $triaseSaran === 'P0';
        $p0Pasangan = $triaseTersimpan === 'P0';

        if ($isP0) {
            return ['setTriaseAnamnesa' => 'P0', 'setDeathStatus' => true];
        }

        if ($p0Pasangan) {
            return [
                // Kosongkan hanya bila yang terpasang memang P0 kami; kalau perawat sudah
                // menggantinya ke P1/P2/P3, biarkan pilihan perawat itu berdiri.
                'setTriaseAnamnesa' => $triaseAnamnesa === 'P0' ? '' : null,
                'setDeathStatus' => false,
            ];
        }

        return ['setTriaseAnamnesa' => null, 'setDeathStatus' => null];
    }

    /**
     * Saran triase. P0 TIDAK PERNAH disimpulkan otomatis dari tanda vital —
     * menyatakan pasien meninggal adalah keputusan dokter, bukan hasil match().
     * Henti jantung-nafas menyarankan P1 (resusitasi); P0 hanya muncul setelah
     * dokter mencentang "Dinyatakan Meninggal".
     */
    public function hitungTriase(): ?string
    {
        if ($this->isHentiJantungNafas() && $this->dinyatakanMeninggal === 'Ya') {
            return 'P0';
        }

        return match (true) {
            $this->isHentiJantungNafas(),
            $this->kesadaran === 'Tidak Ada Respons',
            $this->kesadaran === 'Bicara Tidak Jelas',
            $this->pernafasan === 'Tampak Sesak',
            $this->nyeriDada === 'Ada' && $this->nyeriDadaTingkat === 'Berat'
                => 'P1',

            $this->kesadaran === 'Gelisah',
            $this->nyeriDada === 'Ada' && $this->nyeriDadaTingkat === 'Sedang'
                => 'P2',

            $this->kesadaran === 'Tampak Mengantuk',
            $this->nyeriDada === 'Ada' && $this->nyeriDadaTingkat === 'Ringan'
                => 'P3',

            $this->kesadaran === 'Sadar Penuh' && $this->pernafasan === 'Nafas Normal' && $this->nyeriDada === 'Tidak Ada'
                => 'P3',

            default => null,
        };
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        $rules = [
            'screening.keluhanUtama' => 'required',
            'screening.pernafasan' => 'required',
            'screening.kesadaran' => 'required',
            'screening.nadi' => 'required',
            'screening.nyeriDada' => 'required',
            'screening.prioritasPelayanan' => 'required',
        ];

        // Gerbang P0 bergantung dua field sekaligus — required_if tak cukup, jadi dibranch di sini.
        if ($this->isHentiJantungNafas()) {
            $rules['screening.tandaKematianPasti'] = 'required';
            $rules['screening.tindakanResusitasi'] = 'required';
            $rules['screening.dinyatakanMeninggal'] = 'required';

            if ($this->tandaKematianPasti === 'Ada') {
                $rules['screening.tandaKematianKeterangan'] = 'required';
            }

            if ($this->dinyatakanMeninggal === 'Ya') {
                $rules['screening.waktuMeninggal'] = 'required';
                $rules['screening.dokterPenyataMeninggal'] = 'required';
            }
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'screening.keluhanUtama.required' => ':attribute wajib diisi.',
            'screening.pernafasan.required' => ':attribute wajib diisi.',
            'screening.kesadaran.required' => ':attribute wajib diisi.',
            'screening.nadi.required' => ':attribute wajib diisi.',
            'screening.nyeriDada.required' => ':attribute wajib diisi.',
            'screening.prioritasPelayanan.required' => ':attribute wajib diisi.',
            'screening.tandaKematianPasti.required' => ':attribute wajib diisi.',
            'screening.tindakanResusitasi.required' => ':attribute wajib diisi.',
            'screening.dinyatakanMeninggal.required' => ':attribute wajib diisi.',
            'screening.tandaKematianKeterangan.required' => ':attribute wajib diisi.',
            'screening.waktuMeninggal.required' => ':attribute wajib diisi.',
            'screening.dokterPenyataMeninggal.required' => ':attribute wajib diisi.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'screening.keluhanUtama' => 'Keluhan Utama',
            'screening.pernafasan' => 'Pernafasan',
            'screening.kesadaran' => 'Kesadaran',
            'screening.nadi' => 'Nadi',
            'screening.nyeriDada' => 'Nyeri Dada',
            'screening.prioritasPelayanan' => 'Prioritas Pelayanan',
            'screening.tandaKematianPasti' => 'Tanda Kematian Pasti',
            'screening.tandaKematianKeterangan' => 'Keterangan Tanda Kematian',
            'screening.tindakanResusitasi' => 'Tindakan Resusitasi',
            'screening.dinyatakanMeninggal' => 'Dinyatakan Meninggal',
            'screening.waktuMeninggal' => 'Waktu Meninggal',
            'screening.dokterPenyataMeninggal' => 'Dokter yang Menyatakan',
        ];
    }

    /* ===============================
     | SAVE
     =============================== */
    public function saveDraft(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        $this->persistScreening('Simpan draft');
    }

    /* ===============================
     | PERSIST (bersama Draft & TTD) — termasuk sinkronisasi P0 ke Anamnesa & log.
     | Mengembalikan true bila tersimpan (gagal = toast sudah dikirim).
     =============================== */
    private function persistScreening(string $verb): bool
    {
        try {
            DB::transaction(function () use ($verb) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo);

                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // Tangkap status sebelum overwrite (untuk verb log Buat/Update)
                $isBaru = empty($data['screening']);

                // Nilai tersimpan SEBELUM di-patch — dipakai membedakan "P0 ini pasangan kami"
                // dari triase P0 yang diketik perawat sendiri di Anamnesa (lihat sinkronisasi).
                $triaseTersimpan = $data['screening']['triaseSaran'] ?? '';

                // 3. Patch hanya key screening
                $data['screening'] = $this->screening ?? [];

                // Saran triase ikut disimpan — sebelumnya dihitung di blade lalu hilang saat
                // modal ditutup, sehingga cetakan & laporan tak pernah tahu hasil screening.
                $triaseSaran = $this->hitungTriase();
                $data['screening']['triaseSaran'] = $triaseSaran ?? '';

                // 3b. Sinkronisasi P0 ke dua konsumen di luar screening: triase persisted
                //     (dibaca daftar/pelayanan/cetak/RL 3.3) dan penanda Mati IGD di header.
                $isP0 = $triaseSaran === 'P0';
                $sinkron = $this->rencanaSinkronisasiP0($triaseTersimpan, $triaseSaran, $data['anamnesa']['pengkajianPerawatan']['tingkatKegawatan'] ?? '');

                if ($sinkron['setTriaseAnamnesa'] !== null) {
                    $data['anamnesa']['pengkajianPerawatan']['tingkatKegawatan'] = $sinkron['setTriaseAnamnesa'];
                }

                $this->updateJsonUGD($this->rjNo, $data);

                // BELUM TERSAMBUNG: kolom rstxn_ugdhdrs.death_on_igd_status (dibaca RL 3.3 utk
                // Mati IGD & DOA) masih tak punya penulis 'Y' mana pun, jadi laporan itu tetap
                // nol. $sinkron['setDeathStatus'] sudah menyediakan keputusannya — tinggal
                // dipasang penulisnya bila konsep ini disetujui.
                // Simpan hanya slice screening (lihat catatan di openScreening).
                $this->muatDariDokumen($data);

                // 4. Audit log — penetapan MAUPUN pencabutan P0 dicatat eksplisit.
                $logText = ($isBaru ? 'Buat' : 'Update') . ' Screening UGD (' . $verb . ') — prioritas ' . ($data['screening']['prioritasPelayanan'] ?? '-') . ' — saran triase ' . ($triaseSaran ?? '-');

                if ($isP0) {
                    $logText .= ' (MENINGGAL — dinyatakan oleh ' . ($data['screening']['dokterPenyataMeninggal'] ?: '-') . ' pukul ' . ($data['screening']['waktuMeninggal'] ?: '-') . '; triase Anamnesa di-set P0)';
                } elseif ($sinkron['setDeathStatus'] === false) {
                    $logText .= ' (P0 DICABUT)';
                }

                $this->appendAdminLogUGD((int) $this->rjNo, $logText, 'MR');
            });

            // 5. Notify + increment — di luar transaksi
            $this->incrementVersion('modal-screening-ugd');
            $this->dispatch('toast', type: 'success', message: $verb === 'TTD Petugas'
                ? 'Screening ditandatangani & disimpan.'
                : 'Draft screening disimpan.');

            return true;
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }

        return false;
    }

    /* ===============================
     | ACTIONS
     =============================== */
    public function setPetugasPelayanan(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (
            !auth()
                ->user()
                ->hasAnyRole(['Perawat', 'Dokter', 'Admin'])
        ) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menandatangani screening.');
            return;
        }

        // Screening wajib lengkap (rules) sebelum boleh TTD-E — field kosong memerah + toast.
        // validate() melempar bila gagal → stempel & simpan di bawah tak jalan.
        $this->validateWithToast();

        $this->screening['petugasPelayanan'] = auth()->user()->myuser_name;
        $this->screening['petugasPelayananCode'] = auth()->user()->myuser_code;
        $this->screening['tanggalPelayanan'] = now()->format('d/m/Y H:i:s');

        $tersimpan = $this->persistScreening('TTD Petugas');

        // TTD = mengunci (pola baku modul-dokumen). Buka Kunci hanya lewat bukaKunci().
        $this->isFormLocked = true;

        // SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): pasien sudah ditriase → Encounter (pengaman, bila
        // belum ada) + Kedatangan & Triase. TTD ulang sesudah Buka Kunci aman: worker hanya mengirim yang berubah.
        if ($tersimpan && !AntreanSatuSehat::jadwalkanPemicuUgd((string) $this->rjNo, 'ttd-screening')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    /* ===============================
     | BUKA KUNCI — cabut TTD petugas → screening editable lagi.
     | Role dari SATU sumber: Gate 'ugd.dokumen.bukaKunci' (AksiRole::DOKUMEN_BUKA_KUNCI),
     | sama seperti 43 modul dokumen lain — mekanisme kuncinya identik (terkunci
     | begitu petugas TTD) dan yang menandatangani screening juga Perawat.
     | Tak bisa bila EMR-level terkunci.
     |   Catatan: hanya mencabut TTD; hasil triase/P0 yang tersimpan TIDAK diubah.
     =============================== */
    private function bolehBukaKunci(): bool
    {
        return (bool) auth()->user()?->can('ugd.dokumen.bukaKunci');
    }

    public function bukaKunci(): void
    {
        if (!$this->bolehBukaKunci()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk membuka kunci.');
            return;
        }
        if ($this->isEmrLocked) {
            $this->dispatch('toast', type: 'error', message: 'Kunjungan sudah selesai — screening read-only.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockUGDRow($this->rjNo);

                $data = $this->findDataUGD($this->rjNo);
                if (empty($data) || empty($data['screening'])) {
                    throw new \RuntimeException('Data screening tidak ditemukan.');
                }

                // Cabut TTD petugas SAJA; isian screening & triase dipertahankan.
                $data['screening']['petugasPelayanan'] = '';
                $data['screening']['petugasPelayananCode'] = '';
                $data['screening']['tanggalPelayanan'] = '';

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                $this->appendAdminLogUGD(
                    (int) $this->rjNo,
                    'Buka kunci Screening UGD (oleh ' . (auth()->user()->myuser_name ?? '-') . ')',
                    'MR',
                );
            });

            $this->isFormLocked = false;   // isEmrLocked sudah dipastikan false di atas
            $this->incrementVersion('modal-screening-ugd');
            $this->dispatch('toast', type: 'success', message: 'Kunci screening dibuka, silakan koreksi lalu TTD ulang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    public function setWaktuMeninggal(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->screening['waktuMeninggal'] = now()->format('d/m/Y H:i:s');
    }

    /* ===============================
     | UPDATED HOOKS
     =============================== */
    public function updated(string $name, mixed $value): void
    {
        match ($name) {
            'pernafasan' => ($this->screening['pernafasan'] = $value),
            'kesadaran' => ($this->screening['kesadaran'] = $value),
            'nadi' => ($this->screening['nadi'] = $value),
            'nyeriDada' => ($this->screening['nyeriDada'] = $value),
            'nyeriDadaTingkat' => ($this->screening['nyeriDadaTingkat'] = $value),
            'prioritasPelayanan' => ($this->screening['prioritasPelayanan'] = $value),
            'tandaKematianPasti' => ($this->screening['tandaKematianPasti'] = $value),
            'tindakanResusitasi' => ($this->screening['tindakanResusitasi'] = $value),
            'dinyatakanMeninggal' => ($this->screening['dinyatakanMeninggal'] = $value),
            default => null,
        };

        // Gerbang P0 tertutup (mis. nadi dikoreksi jadi Teraba) → buang jawaban P0 yang sudah
        // tak berlaku, supaya tak ada record "dinyatakan meninggal" nyangkut di pasien hidup.
        if (in_array($name, ['pernafasan', 'nadi'], true) && !$this->isHentiJantungNafas()) {
            $this->resetPenilaianP0();
        }

        // Nyeri dada dikembalikan ke "Tidak Ada" → tingkat nyeri ikut gugur.
        if ($name === 'nyeriDada' && $value !== 'Ada') {
            $this->nyeriDadaTingkat = '';
            $this->screening['nyeriDadaTingkat'] = '';
        }
    }

    /* ===============================
     | DEFAULT STRUCTURE
     =============================== */
    private function getDefaultScreening(): array
    {
        return [
            'keluhanUtama' => '',
            'pernafasan' => '',
            'pernafasanOptions' => [['pernafasan' => 'Nafas Normal'], ['pernafasan' => 'Tampak Sesak'], ['pernafasan' => 'Henti Nafas']],
            'kesadaran' => '',
            'kesadaranOptions' => [['kesadaran' => 'Sadar Penuh'], ['kesadaran' => 'Tampak Mengantuk'], ['kesadaran' => 'Gelisah'], ['kesadaran' => 'Bicara Tidak Jelas'], ['kesadaran' => 'Tidak Ada Respons']],
            'nadi' => '',
            'nadiOptions' => [['nadi' => 'Teraba'], ['nadi' => 'Tidak Teraba']],
            'nyeriDada' => '',
            'nyeriDadaOptions' => [['nyeriDada' => 'Tidak Ada'], ['nyeriDada' => 'Ada']],
            'nyeriDadaTingkat' => '',
            'nyeriDadaTingkatOptions' => [['nyeriDadaTingkat' => 'Ringan'], ['nyeriDadaTingkat' => 'Sedang'], ['nyeriDadaTingkat' => 'Berat']],
            'prioritasPelayanan' => '',
            'prioritasPelayananOptions' => [['prioritasPelayanan' => 'Preventif'], ['prioritasPelayanan' => 'Paliatif'], ['prioritasPelayanan' => 'Kuratif'], ['prioritasPelayanan' => 'Rehabilitatif']],

            // Penilaian P0 — terisi hanya bila ada tanda henti jantung-nafas
            'tandaKematianPasti' => '',
            'tandaKematianPastiOptions' => [['tandaKematianPasti' => 'Tidak Ada'], ['tandaKematianPasti' => 'Ada']],
            'tandaKematianKeterangan' => '',
            'tindakanResusitasi' => '',
            'tindakanResusitasiOptions' => [['tindakanResusitasi' => 'Dilakukan'], ['tindakanResusitasi' => 'Dihentikan'], ['tindakanResusitasi' => 'Tidak Dilakukan']],
            'dinyatakanMeninggal' => '',
            'dinyatakanMeninggalOptions' => [['dinyatakanMeninggal' => 'Tidak'], ['dinyatakanMeninggal' => 'Ya']],
            'waktuMeninggal' => '',
            'dokterPenyataMeninggal' => '',

            'triaseSaran' => '',
            'tanggalPelayanan' => '',
            'petugasPelayanan' => '',
            'petugasPelayananCode' => '',
        ];
    }

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->screeningTerbuka = false;
        $this->isFormLocked = false;
        $this->isEmrLocked = false;
        $this->screening = [];
        $this->pernafasan = '';
        $this->kesadaran = '';
        $this->nadi = '';
        $this->nyeriDada = '';
        $this->nyeriDadaTingkat = '';
        $this->prioritasPelayanan = '';
        $this->tandaKematianPasti = '';
        $this->tindakanResusitasi = '';
        $this->dinyatakanMeninggal = '';
    }

    /** Kosongkan seluruh jawaban blok P0, di properti scalar maupun di array yang akan disimpan. */
    protected function resetPenilaianP0(): void
    {
        $this->tandaKematianPasti = '';
        $this->tindakanResusitasi = '';
        $this->dinyatakanMeninggal = '';

        foreach (['tandaKematianPasti', 'tandaKematianKeterangan', 'tindakanResusitasi', 'dinyatakanMeninggal', 'waktuMeninggal', 'dokterPenyataMeninggal'] as $key) {
            $this->screening[$key] = '';
        }
    }
};
?>

<div>
    <x-modal name="rm-screening-ugd-actions" size="full" height="full" focusable>
        {{-- Isi modal hanya ada saat screening benar-benar dibuka (flag $screeningTerbuka, BUKAN $rjNo:
             rjNo sudah terisi lewat prop begitu EMR induk dibuka). Tertutup = nol anak
             (display-pasien tidak ikut di-mount), tutup = dihapus tanpa mount ulang. --}}
        @if ($screeningTerbuka)
        <div class="flex flex-col min-h-[calc(100vh-8rem)]"
            wire:key="{{ $this->renderKey('modal-screening-ugd', [$rjNo ?? 'new']) }}">

            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Screening UGD"
                ikon="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"
                jalur="UGD"
                :readOnly="$isFormLocked">
                Triase awal pasien Unit Gawat Darurat
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">

                @if (!empty($screening))

                    {{-- Display Pasien --}}
                    <div class="mb-4">
                        {{-- Key WAJIB ikut versi render pembungkus di atas — lihat catatan sama di
                             screening RJ: kalau tidak, versi naik → subtree dibuang morph sementara
                             server cuma kirim stub tanpa wire:snapshot → "Snapshot missing". --}}
                        <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                            wire:key="{{ $this->renderKey('modal-screening-ugd', ['display-pasien', $rjNo ?? 'new']) }}" />
                    </div>

                    <x-border-form :title="__('Screening Awal')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                        <div class="mt-4">
                            <div class="grid grid-cols-2 gap-6">

                                {{-- KOLOM KIRI --}}
                                <div class="space-y-4">

                                    {{-- Keluhan Utama --}}
                                    <div>
                                        <x-input-label value="Keluhan Utama" :required="true" />
                                        <x-textarea wire:model.live="screening.keluhanUtama"
                                            placeholder="Keluhan utama pasien..." :disabled="$isFormLocked" rows="3"
                                            class="w-full mt-1" />
                                        <x-input-error :messages="$errors->get('screening.keluhanUtama')" class="mt-1" />
                                    </div>

                                    {{-- Nyeri Dada --}}
                                    <div>
                                        <x-input-label value="Nyeri Dada" :required="true" />
                                        <div class="flex flex-wrap gap-2 mt-1">
                                            @foreach ($screening['nyeriDadaOptions'] ?? [] as $opt)
                                                <x-radio-button :label="$opt['nyeriDada']" :value="$opt['nyeriDada']" name="nyeriDada"
                                                    wire:model.live="nyeriDada" :disabled="$isFormLocked" />
                                            @endforeach
                                        </div>
                                        @if ($nyeriDada === 'Ada')
                                            <div class="flex flex-wrap gap-2 mt-2">
                                                @foreach ($screening['nyeriDadaTingkatOptions'] ?? [] as $opt)
                                                    <x-radio-button :label="$opt['nyeriDadaTingkat']" :value="$opt['nyeriDadaTingkat']"
                                                        name="nyeriDadaTingkat" wire:model.live="nyeriDadaTingkat"
                                                        :disabled="$isFormLocked" />
                                                @endforeach
                                            </div>
                                        @endif
                                        <x-input-error :messages="$errors->get('screening.nyeriDada')" class="mt-1" />
                                    </div>

                                    {{-- Prioritas Pelayanan --}}
                                    <div>
                                        <x-input-label value="Prioritas Pelayanan" :required="true" />
                                        <div class="flex flex-wrap gap-2 mt-1">
                                            @foreach ($screening['prioritasPelayananOptions'] ?? [] as $opt)
                                                <x-radio-button :label="$opt['prioritasPelayanan']" :value="$opt['prioritasPelayanan']"
                                                    name="prioritasPelayanan" wire:model.live="prioritasPelayanan"
                                                    :disabled="$isFormLocked" />
                                            @endforeach
                                        </div>
                                        <x-input-error :messages="$errors->get('screening.prioritasPelayanan')" class="mt-1" />
                                    </div>

                                </div>

                                {{-- KOLOM KANAN --}}
                                <div class="space-y-4">

                                    {{-- Pernafasan --}}
                                    <div>
                                        <x-input-label value="Pernafasan" :required="true" />
                                        <div class="flex flex-wrap gap-2 mt-1">
                                            @foreach ($screening['pernafasanOptions'] ?? [] as $opt)
                                                <x-radio-button :label="$opt['pernafasan']" :value="$opt['pernafasan']" name="pernafasan"
                                                    wire:model.live="pernafasan" :disabled="$isFormLocked" />
                                            @endforeach
                                        </div>
                                        <x-input-error :messages="$errors->get('screening.pernafasan')" class="mt-1" />
                                    </div>

                                    {{-- Kesadaran --}}
                                    <div>
                                        <x-input-label value="Kesadaran" :required="true" />
                                        <div class="flex flex-wrap gap-2 mt-1">
                                            @foreach ($screening['kesadaranOptions'] ?? [] as $opt)
                                                <x-radio-button :label="$opt['kesadaran']" :value="$opt['kesadaran']" name="kesadaran"
                                                    wire:model.live="kesadaran" :disabled="$isFormLocked" />
                                            @endforeach
                                        </div>
                                        <x-input-error :messages="$errors->get('screening.kesadaran')" class="mt-1" />
                                    </div>

                                    {{-- Nadi --}}
                                    <div>
                                        <x-input-label value="Nadi" :required="true" />
                                        <div class="flex flex-wrap gap-2 mt-1">
                                            @foreach ($screening['nadiOptions'] ?? [] as $opt)
                                                <x-radio-button :label="$opt['nadi']" :value="$opt['nadi']" name="nadi"
                                                    wire:model.live="nadi" :disabled="$isFormLocked" />
                                            @endforeach
                                        </div>
                                        <x-input-error :messages="$errors->get('screening.nadi')" class="mt-1" />
                                    </div>

                                </div>
                            </div>
                        </div>
                    </x-border-form>

                    {{-- PENILAIAN P0 — hanya saat pernafasan "Henti Nafas" DAN nadi "Tidak Teraba" --}}
                    @if ($this->isHentiJantungNafas())
                        <div class="mt-4">
                            <x-border-form :title="__('Penilaian Henti Jantung-Nafas (P0)')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                                <div class="mt-4">

                                    <div
                                        class="px-3 py-2 mb-4 text-base border rounded-lg bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-200">
                                        Terdapat tanda henti jantung-nafas. Selama pasien belum dinyatakan meninggal oleh
                                        dokter, triase tetap <strong>P1 (resusitasi)</strong>. P0 hanya berlaku setelah
                                        pernyataan meninggal diisi di bawah.
                                    </div>

                                    <div class="grid grid-cols-2 gap-6">

                                        {{-- KOLOM KIRI --}}
                                        <div class="space-y-4">

                                            {{-- Tanda Kematian Pasti --}}
                                            <div>
                                                <x-input-label value="Tanda Kematian Pasti" :required="true" />
                                                <div class="flex flex-wrap gap-2 mt-1">
                                                    @foreach ($screening['tandaKematianPastiOptions'] ?? [] as $opt)
                                                        <x-radio-button :label="$opt['tandaKematianPasti']" :value="$opt['tandaKematianPasti']"
                                                            name="tandaKematianPasti" wire:model.live="tandaKematianPasti"
                                                            :disabled="$isFormLocked" />
                                                    @endforeach
                                                </div>
                                                <x-input-error :messages="$errors->get('screening.tandaKematianPasti')" class="mt-1" />
                                            </div>

                                            @if ($tandaKematianPasti === 'Ada')
                                                <div>
                                                    <x-input-label value="Keterangan Tanda Kematian" :required="true" />
                                                    <x-textarea wire:model.live="screening.tandaKematianKeterangan"
                                                        placeholder="mis. lebam mayat, kaku mayat, pupil midriasis total non-reaktif, cedera fatal tidak survivable..."
                                                        :disabled="$isFormLocked" rows="3" class="w-full mt-1" />
                                                    <x-input-error :messages="$errors->get('screening.tandaKematianKeterangan')" class="mt-1" />
                                                </div>
                                            @endif

                                            {{-- Tindakan Resusitasi --}}
                                            <div>
                                                <x-input-label value="Tindakan Resusitasi" :required="true" />
                                                <div class="flex flex-wrap gap-2 mt-1">
                                                    @foreach ($screening['tindakanResusitasiOptions'] ?? [] as $opt)
                                                        <x-radio-button :label="$opt['tindakanResusitasi']" :value="$opt['tindakanResusitasi']"
                                                            name="tindakanResusitasi" wire:model.live="tindakanResusitasi"
                                                            :disabled="$isFormLocked" />
                                                    @endforeach
                                                </div>
                                                <x-input-error :messages="$errors->get('screening.tindakanResusitasi')" class="mt-1" />
                                            </div>

                                        </div>

                                        {{-- KOLOM KANAN --}}
                                        <div class="space-y-4">

                                            {{-- Dinyatakan Meninggal --}}
                                            <div>
                                                <x-input-label value="Dinyatakan Meninggal" :required="true" />
                                                <div class="flex flex-wrap gap-2 mt-1">
                                                    @foreach ($screening['dinyatakanMeninggalOptions'] ?? [] as $opt)
                                                        <x-radio-button :label="$opt['dinyatakanMeninggal']" :value="$opt['dinyatakanMeninggal']"
                                                            name="dinyatakanMeninggal" wire:model.live="dinyatakanMeninggal"
                                                            :disabled="$isFormLocked" />
                                                    @endforeach
                                                </div>
                                                <x-input-error :messages="$errors->get('screening.dinyatakanMeninggal')" class="mt-1" />
                                            </div>

                                            @if ($dinyatakanMeninggal === 'Ya')
                                                {{-- Waktu Meninggal --}}
                                                <div>
                                                    <x-input-label value="Waktu Meninggal" :required="true" />
                                                    <div class="flex items-center gap-2 mt-1">
                                                        <x-text-input wire:model.live="screening.waktuMeninggal"
                                                            placeholder="dd/mm/yyyy hh:mm:ss" :disabled="$isFormLocked" class="w-full" />
                                                        <x-now-button wire:click="setWaktuMeninggal" :disabled="$isFormLocked" />
                                                    </div>
                                                    <x-input-error :messages="$errors->get('screening.waktuMeninggal')" class="mt-1" />
                                                </div>

                                                {{-- Dokter yang Menyatakan --}}
                                                <div>
                                                    <x-input-label value="Dokter yang Menyatakan" :required="true" />
                                                    <div class="mt-1">
                                                        <x-ppa-combobox wireModel="screening.dokterPenyataMeninggal"
                                                            :disabled="$isFormLocked"
                                                            placeholder="Nama dokter — pilih dari daftar atau ketik" />
                                                    </div>
                                                    <x-input-error :messages="$errors->get('screening.dokterPenyataMeninggal')" class="mt-1" />
                                                </div>
                                            @endif

                                        </div>
                                    </div>
                                </div>
                            </x-border-form>
                        </div>
                    @endif


                    {{-- INDIKATOR TRIAGE — di bawah sendiri: hasil dari seluruh penilaian di atas --}}
                    <div class="mt-4">
                        <x-border-form :title="__('Indikator Triage')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                            <div class="mt-4">
                                @php
                                    $triageScore = $this->hitungTriase();
                                @endphp
                                <div class="grid grid-cols-4 gap-2 mt-2">
                                            @foreach ([
        'P1' => ['bg' => 'bg-red-500', 'ring' => 'ring-red-400', 'label' => 'Kritis'],
        'P2' => ['bg' => 'bg-yellow-400', 'ring' => 'ring-yellow-300', 'label' => 'Urgent'],
        'P3' => ['bg' => 'bg-green-500', 'ring' => 'ring-green-400', 'label' => 'Minor'],
        'P0' => ['bg' => 'bg-gray-700', 'ring' => 'ring-gray-500', 'label' => 'Meninggal'],
    ] as $p => $info)
                                                <div
                                                    class="flex flex-col items-center justify-center p-2 rounded-lg text-white text-sm font-bold transition-all
                                                    {{ $info['bg'] }}
                                                    {{ $triageScore === $p ? 'opacity-100 ring-2 ring-offset-2 ' . $info['ring'] . ' scale-105 shadow-md' : 'opacity-30' }}">
                                                    <span class="text-base">{{ $p }}</span>
                                                    <span
                                                        class="font-normal text-[10px] opacity-90">{{ $info['label'] }}</span>
                                                </div>
                                            @endforeach
                                        </div>

                                        @if ($triageScore)
                                            <div
                                                class="mt-3 px-3 py-2 rounded-lg text-base font-medium border
                                                {{ match ($triageScore) {
                                                    'P0' => 'bg-gray-100 border-gray-300 text-gray-800 dark:bg-gray-800/40 dark:border-gray-600 dark:text-gray-200',
                                                    'P1' => 'bg-red-50 border-red-200 text-red-700 dark:bg-red-900/20 dark:border-red-800 dark:text-red-300',
                                                    'P2'
                                                        => 'bg-yellow-50 border-yellow-200 text-yellow-700 dark:bg-yellow-900/20 dark:border-yellow-800 dark:text-yellow-300',
                                                    'P3'
                                                        => 'bg-green-50 border-green-200 text-green-700 dark:bg-green-900/20 dark:border-green-800 dark:text-green-300',
                                                    default => 'bg-surface-soft border-hairline text-body',
                                                } }}">
                                                Saran Triase: <strong>{{ $triageScore }}</strong>
                                                &mdash;
                                                {{ match ($triageScore) {
                                                    'P0' => 'Pasien dinyatakan meninggal, tidak dilakukan/dihentikan resusitasi',
                                                    'P1' => 'Penanganan segera, kondisi mengancam jiwa',
                                                    'P2' => 'Penanganan cepat, kondisi gawat tidak darurat',
                                                    'P3' => 'Penanganan dapat ditunda, kondisi minor',
                                                    default => '',
                                                } }}
                                            </div>
                                        @endif
                            </div>
                        </x-border-form>
                    </div>
                    {{-- TTD Petugas — paling akhir: ditandatangani setelah seluruh penilaian
                         (termasuk blok P0 di atas) terisi, bukan di tengah alur field. --}}
                    <div class="mt-4">
                        <x-border-form :title="__('Tanda Tangan Petugas')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                            <div class="mt-4">
                                <x-signature.ttd-petugas :framed="false" :allowClear="false"
                                    :ttd="$screening['petugasPelayanan'] ?? ''"
                                    :date="$screening['tanggalPelayanan'] ?? ''"
                                    :code="$screening['petugasPelayananCode'] ?? ''"
                                    :locked="$isFormLocked"
                                    :canSign="auth()->user()?->hasAnyRole(['Perawat', 'Dokter', 'Admin'])"
                                    sign="setPetugasPelayanan" signLabel="TTD-E Petugas" />
                            </div>
                        </x-border-form>
                    </div>
                @else
                    <div class="flex flex-col items-center justify-center py-24 text-gray-300 dark:text-gray-600">
                        <p class="text-base font-medium">Data UGD belum dimuat</p>
                    </div>
                @endif

            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <x-secondary-button wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>

                    {{-- Screening ditandatangani PALING AWAL, jadi dicabut PALING AKHIR:
                         selagi EMR masih terkunci TTD dokter, tombolnya diganti keterangan —
                         bukan disembunyikan diam-diam — supaya petugas tahu urutannya. --}}
                    @if ($isFormLocked && $isEmrLocked)
                        @can('ugd.dokumen.bukaKunci')
                            <p class="text-xs text-muted dark:text-gray-400">
                                Buka kunci <strong>TTD-E Dokter Pemeriksa</strong> lebih dulu sebelum
                                screening bisa dibuka.
                            </p>
                        @endcan
                    @endif

                    {{-- Terkunci oleh TTD (bukan EMR-level) → Admin/Manager boleh Buka Kunci --}}
                    @if ($isFormLocked && !$isEmrLocked)
                        @can('ugd.dokumen.bukaKunci')
                            <x-confirm-button variant="warning-soft" action="bukaKunci()" title="Buka Kunci Screening"
                                message="TTD petugas akan dicabut & screening kembali bisa diedit. Hasil triase/P0 yang tersimpan tidak diubah. Lanjutkan?"
                                confirmText="Ya, Buka Kunci" class="gap-1.5">
                                <x-ikon nama="buka-kunci" class="inline mr-1 -ml-1" />
                                Buka Kunci
                            </x-confirm-button>
                        @endcan
                    @endif

                    @if (!$isFormLocked)
                        <x-primary-button wire:click.prevent="saveDraft()" wire:loading.attr="disabled"
                            wire:target="saveDraft">
                            <span wire:loading.remove wire:target="saveDraft">
                                <x-ikon nama="simpan" class="inline mr-1 -ml-1" />
                                Simpan Draft
                            </span>
                            <span wire:loading wire:target="saveDraft"><x-loading /> Menyimpan...</span>
                        </x-primary-button>
                    @endif
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>

<?php
// resources/views/pages/transaksi/ugd/emr-ugd/penilaian/rm-penilaian-ugd-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Support\Options\NyeriOptions;
use Livewire\Attributes\Computed;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Illuminate\Validation\ValidationException;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /**
     * IRISAN dokumen: hanya cabang `penilaian` (nyeri / resikoJatuh / resikoBunuhDiri /
     * dekubitus / gizi / statusPediatrik / diagnosis).
     *
     * Dokumen `datadaftarugd_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. savePenilaian()
     * memang sudah hanya mem-patch key `penilaian`, jadi sisa dokumen murni beban mati.
     */
    public array $penilaian = [];

    /** Dipakai penanda "sudah ter-muat" untuk reloadAfterUgdSaved() + hitung umur pasien. */
    public ?string $regNoPasien = null;
    public string $activePenilaianTab = 'Nyeri'; // persist sub-tab agar tidak balik ke Nyeri setelah simpan

    /** Angka di tab Diagnosa Keperawatan; isinya dikelola komponen asuhan-keperawatan. */
    public int $jumlahAskep = 0;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-penilaian-ugd'];

    // ── Nyeri ──
    public array $formEntryNyeri = [];
    // Umur pasien (tahun) utk menyarankan skala yang sesuai — hanya saran, tidak memaksa.
    public ?int $umurPasienTahun = null;
    public array $skalaDisarankan = [];

    /* Definisi skala (sasaran populasi, rentang, item, interpretasi) — App\Support\Options\NyeriOptions. */
    #[Computed]
    public function daftarSkala(): array
    {
        return NyeriOptions::SKALA;
    }

    /* Definisi skala yang sedang dipakai; null bila metode belum dipilih. */
    #[Computed]
    public function skalaTerpilih(): ?array
    {
        return NyeriOptions::skala($this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
    }

    /* Interpretasi skor berjalan: label, tingkat, warna badge, tata laksana. */
    #[Computed]
    public function interpretasiBerjalan(): array
    {
        return NyeriOptions::interpretasi($this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '', $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] ?? null);
    }

    /*
     | Interpretasi satu entri riwayat — dihitung ulang dari metode + skor tersimpan,
     | bukan dari nyeriKet (entri lama sempat menyimpan label yang tidak ikut skor).
     | Catatan bebas tulisan petugas di nyeriKet tetap dikembalikan lewat key 'catatan'.
     */
    public function interpretasiEntri(array $entri): array
    {
        return NyeriOptions::tafsirEntri($entri);
    }

    /*
     | Umur pasien dalam tahun, dihitung on-the-fly dari birth_date (kolom umur di
     | master hanya snapshot saat pendaftaran). Null bila tgl lahir kosong.
     */
    private function hitungUmurPasien(?string $regNo): ?int
    {
        if (empty($regNo)) {
            return null;
        }

        $birthDate = DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('birth_date');
        if (empty($birthDate)) {
            return null;
        }

        try {
            return (int) Carbon::parse($birthDate)->diffInYears(Carbon::now(config('app.timezone')));
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Resiko Jatuh ──
    public array $formEntryResikoJatuh = [];
    public array $skalaMorseOptions = [
        'riwayatJatuh' => [['riwayatJatuh' => 'Ya', 'score' => 25], ['riwayatJatuh' => 'Tidak', 'score' => 0]],
        'diagnosisSekunder' => [['diagnosisSekunder' => 'Ya', 'score' => 15], ['diagnosisSekunder' => 'Tidak', 'score' => 0]],
        'alatBantu' => [['alatBantu' => 'Tidak Ada / Bed Rest', 'score' => 0], ['alatBantu' => 'Tongkat / Alat Penopang / Walker', 'score' => 15], ['alatBantu' => 'Furnitur', 'score' => 30]],
        'terapiIV' => [['terapiIV' => 'Ya', 'score' => 20], ['terapiIV' => 'Tidak', 'score' => 0]],
        'gayaBerjalan' => [['gayaBerjalan' => 'Normal / Tirah Baring / Tidak Bergerak', 'score' => 0], ['gayaBerjalan' => 'Lemah', 'score' => 10], ['gayaBerjalan' => 'Terganggu', 'score' => 20]],
        'statusMental' => [['statusMental' => 'Baik', 'score' => 0], ['statusMental' => 'Lupa / Pelupa', 'score' => 15]],
    ];
    public array $humptyDumptyOptions = [
        'umur' => [['umur' => '< 3 tahun', 'score' => 4], ['umur' => '3-7 tahun', 'score' => 3], ['umur' => '7-13 tahun', 'score' => 2], ['umur' => '13-18 tahun', 'score' => 1]],
        'jenisKelamin' => [['jenisKelamin' => 'Laki-laki', 'score' => 2], ['jenisKelamin' => 'Perempuan', 'score' => 1]],
        'diagnosis' => [['diagnosis' => 'Diagnosis neurologis atau perkembangan', 'score' => 4], ['diagnosis' => 'Diagnosis ortopedi', 'score' => 3], ['diagnosis' => 'Diagnosis lainnya', 'score' => 2], ['diagnosis' => 'Tidak ada diagnosis khusus', 'score' => 1]],
        'gangguanKognitif' => [['gangguanKognitif' => 'Gangguan kognitif berat', 'score' => 3], ['gangguanKognitif' => 'Gangguan kognitif sedang', 'score' => 2], ['gangguanKognitif' => 'Gangguan kognitif ringan', 'score' => 1], ['gangguanKognitif' => 'Tidak ada gangguan kognitif', 'score' => 0]],
        'faktorLingkungan' => [['faktorLingkungan' => 'Lingkungan berisiko tinggi', 'score' => 3], ['faktorLingkungan' => 'Lingkungan berisiko sedang', 'score' => 2], ['faktorLingkungan' => 'Lingkungan berisiko rendah', 'score' => 1], ['faktorLingkungan' => 'Lingkungan aman', 'score' => 0]],
        'responObat' => [['responObat' => 'Efek samping obat yang meningkatkan risiko jatuh', 'score' => 3], ['responObat' => 'Efek samping obat ringan', 'score' => 2], ['responObat' => 'Tidak ada efek samping obat', 'score' => 1]],
    ];

    // ── Dekubitus ──
    public array $formEntryDekubitus = [];
    public array $bradenScaleOptions = [
        'sensoryPerception' => [['score' => 4, 'description' => 'Tidak ada gangguan sensorik'], ['score' => 3, 'description' => 'Gangguan sensorik ringan'], ['score' => 2, 'description' => 'Gangguan sensorik sedang'], ['score' => 1, 'description' => 'Gangguan sensorik berat']],
        'moisture' => [['score' => 4, 'description' => 'Kulit kering'], ['score' => 3, 'description' => 'Kulit lembab'], ['score' => 2, 'description' => 'Kulit basah'], ['score' => 1, 'description' => 'Kulit sangat basah']],
        'activity' => [['score' => 4, 'description' => 'Berjalan secara teratur'], ['score' => 3, 'description' => 'Berjalan dengan bantuan'], ['score' => 2, 'description' => 'Duduk di kursi'], ['score' => 1, 'description' => 'Terbaring di tempat tidur']],
        'mobility' => [['score' => 4, 'description' => 'Mobilitas penuh'], ['score' => 3, 'description' => 'Mobilitas sedikit terbatas'], ['score' => 2, 'description' => 'Mobilitas sangat terbatas'], ['score' => 1, 'description' => 'Tidak bisa bergerak']],
        'nutrition' => [['score' => 4, 'description' => 'Asupan nutrisi baik'], ['score' => 3, 'description' => 'Asupan nutrisi cukup'], ['score' => 2, 'description' => 'Asupan nutrisi kurang'], ['score' => 1, 'description' => 'Asupan nutrisi sangat kurang']],
        'frictionShear' => [['score' => 3, 'description' => 'Tidak ada masalah gesekan'], ['score' => 2, 'description' => 'Potensi masalah gesekan'], ['score' => 1, 'description' => 'Masalah gesekan signifikan']],
    ];

    // ── Gizi ──
    public array $formEntryGizi = [];
    public array $skriningGiziAwalOptions = [
        'perubahanBeratBadan' => [['perubahan' => 'Tidak ada perubahan', 'score' => 0], ['perubahan' => 'Turun 5-10%', 'score' => 1], ['perubahan' => 'Turun >10%', 'score' => 2]],
        'asupanMakanan' => [['asupan' => 'Cukup', 'score' => 0], ['asupan' => 'Kurang', 'score' => 1], ['asupan' => 'Sangat kurang', 'score' => 2]],
        'penyakit' => [['penyakit' => 'Tidak ada', 'score' => 0], ['penyakit' => 'Ringan', 'score' => 1], ['penyakit' => 'Berat', 'score' => 2]],
    ];

    /* ===============================
     | MOUNT
     =============================== */
    /**
     * rjNo datang lewat PROP dari induk EMR UGD (seksi lahir di dalam @if($rjNo)),
     * bukan lagi lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk pemanggil dari luar modal.
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-penilaian-ugd']);
        $this->formEntryNyeri = $this->defaultFormEntryNyeriState();
        $this->formEntryResikoJatuh = $this->defaultFormEntryResikoJatuhState();
        $this->formEntryResikoBunuhDiri = $this->defaultFormEntryResikoBunuhDiriState();
        $this->formEntryDekubitus = $this->defaultFormEntryDekubitusState();
        $this->formEntryGizi = $this->defaultFormEntryGiziState();

        if (filled($rjNo)) {
            $this->openPenilaian($rjNo);
        }
    }

    public function rendering(): void
    {
        $this->penilaian = array_replace_recursive($this->getDefaultPenilaian(), $this->penilaian);
    }

    /*
     | ── FORMULIR DI MODAL ──
     | Riwayat beserta aksinya (hapus, salin, dst.) ada di kartu tab EMR; modal penuh HANYA formulir.
     | Tombol kartu langsung membuka formulir kosong; Simpan = modal ditutup, entri baru tampil di kartu.
     */
    /** Isi modal baru dirender sesudah dibuka, supaya membuka EMR tetap ringan. */
    public bool $modalTerbuka = false;

    public function namaModal(): string
    {
        return 'penilaian-ugd-' . ($this->rjNo ?? 'init');
    }

    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        if ($this->activePenilaianTab === 'Diagnosa Keperawatan') {
            // Formulirnya milik komponen anak (modal & siklus simpan sendiri).
            $this->dispatch('isi-asuhan-keperawatan-ugd');
            return;
        }
        // Dibaca ulang dari DB: petugas lain bisa saja sudah menambah entri / EMR baru saja terkunci.
        $this->openPenilaian($this->rjNo);
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }
        $this->kosongkanFormulir();
        $this->bukaFormulir();
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, edit, atau salinan). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: $this->namaModal());
    }

    /** Dipanggil sesudah simpan, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->kosongkanFormulir();
        $this->dispatch('close-modal', name: $this->namaModal());
    }

    private function kosongkanFormulir(): void
    {
        $this->formEntryNyeri = $this->defaultFormEntryNyeriState();
        $this->formEntryResikoJatuh = $this->defaultFormEntryResikoJatuhState();
        $this->formEntryResikoBunuhDiri = $this->defaultFormEntryResikoBunuhDiriState();
        $this->formEntryDekubitus = $this->defaultFormEntryDekubitusState();
        $this->formEntryGizi = $this->defaultFormEntryGiziState();
        $this->resetValidation();
        $this->incrementVersion('modal-penilaian-ugd');
        $this->dispatch('penilaian-ugd-bersih');
    }

    /** Tombol Simpan di kaki modal: menyimpan jenis penilaian yang tabnya sedang dibuka. */
    #[On('save-rm-penilaian-ugd')]
    public function simpanPenilaianAktif(): void
    {
        match ($this->activePenilaianTab) {
            'Nyeri' => $this->addAssessmentNyeri(),
            'Risiko Jatuh' => $this->addAssessmentResikoJatuh(),
            'Risiko Bunuh Diri' => $this->addAssessmentResikoBunuhDiri(),
            'Dekubitus' => $this->addAssessmentDekubitus(),
            'Gizi' => $this->addAssessmentGizi(),
            default => null,
        };
    }

    public function with(): array
    {
        $jumlahPerJenis = ['Diagnosa Keperawatan' => $this->jumlahAskep];
        foreach (['Nyeri' => 'nyeri', 'Risiko Jatuh' => 'resikoJatuh', 'Risiko Bunuh Diri' => 'resikoBunuhDiri', 'Dekubitus' => 'dekubitus', 'Gizi' => 'gizi'] as $jenis => $kunci) {
            $jumlahPerJenis[$jenis] = count(array_filter($this->penilaian[$kunci] ?? [], fn($entri) => filled(data_get($entri, 'tglPenilaian'))));
        }

        return [
            'daftarJenisPenilaian' => ['Nyeri', 'Risiko Jatuh', 'Risiko Bunuh Diri', 'Dekubitus', 'Gizi', 'Diagnosa Keperawatan'],
            'jumlahPerJenis' => $jumlahPerJenis,
        ];
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-penilaian-ugd')]
    public function openPenilaian(int $rjNo): void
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

        $this->muatDariDokumen($data);

        $this->umurPasienTahun = $this->hitungUmurPasien($this->regNoPasien);
        $this->skalaDisarankan = NyeriOptions::saranUntukUmur($this->umurPasienTahun);

        $this->incrementVersion('modal-penilaian-ugd');

        if ($this->checkEmrUGDStatus($rjNo)) {
            $this->isFormLocked = true;
        }
    }

    /* ===============================
     | RELOAD SETELAH SIMPAN EMR GLOBAL
     | Simpan SOAP (anamnesa/pemeriksaan/diagnosa/perencanaan) mem-morph parent EMR.
     | Komponen "pasif" yg tak menerima event save (penilaian/observasi/obat-cairan)
     | ikut ter-wipe saat morph → regNoPasien kosong. Muat ulang HANYA bila memang ter-wipe
     | (regNoPasien hilang), supaya input berjalan tak ke-reset.
     =============================== */
    #[On('refresh-after-ugd.saved')]
    public function reloadAfterUgdSaved(?string $tab = null): void
    {
        // Diagnosa Keperawatan baru disimpan / dihapus di komponen anak → angka di tabnya disegarkan.
        if ($tab === 'asuhan' && !empty($this->rjNo)) {
            $this->jumlahAskep = count($this->findDataUGD((int) $this->rjNo)['asuhanKeperawatan'] ?? []);
        }

        if (empty($this->rjNo) || !empty($this->regNoPasien)) {
            return;
        }

        $this->openPenilaian((int) $this->rjNo);
    }

    /* ===============================
     | SAVE PENILAIAN — private helper
     | Dipanggil dari add/remove methods.
     | lockUGDRow() sudah ditangani di sini — caller tidak perlu lock sendiri.
     =============================== */
    private function savePenilaian(?string $logKeterangan = null): bool
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return false;
        }

        try {
            DB::transaction(function () use ($logKeterangan) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // 3. Patch hanya key penilaian
                $data['penilaian'] = $this->penilaian;

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // 4. Audit log
                if ($logKeterangan !== null) {
                    $this->appendAdminLogUGD((int) $this->rjNo, $logKeterangan, 'MR');
                }
            });

            // 5. Notify + increment — di luar transaksi
            $this->incrementVersion('modal-penilaian-ugd');
            $this->dispatch('refresh-after-ugd.saved');
            $this->dispatch('toast', type: 'success', message: 'Penilaian berhasil disimpan.');

            return true;
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }

        return false;
    }

    /* ===============================
     | NYERI
     =============================== */
    public function setTglPenilaianNyeri(): void
    {
        $this->formEntryNyeri['tglPenilaian'] = Carbon::now()->format('d/m/Y H:i:s');
    }

    /* Skala tipe 'pilih' (VAS, Wong-Baker): satu nilai dipilih langsung. */
    public function updateSkorSkala(int $skor): void
    {
        foreach ($this->formEntryNyeri['nyeri']['nyeriMetode']['dataNyeri'] as &$opsi) {
            $opsi['active'] = (int) $opsi['score'] === $skor;
        }
        unset($opsi);

        $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] = $skor;
        $this->sinkronKetNyeri();
    }

    /* Skala tipe 'item' (FLACC, NIPS, BPS, CPOT, PAINAD): skor = jumlah item terpilih. */
    public function updateSkorItem(string $kategori, int $skor): void
    {
        if (!isset($this->formEntryNyeri['nyeri']['nyeriMetode']['dataNyeri'][$kategori]['opsi'])) {
            return;
        }

        foreach ($this->formEntryNyeri['nyeri']['nyeriMetode']['dataNyeri'][$kategori]['opsi'] as &$opsi) {
            $opsi['active'] = (int) $opsi['score'] === $skor;
        }
        unset($opsi);

        $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] = NyeriOptions::totalSkorItem($this->formEntryNyeri['nyeri']['nyeriMetode']['dataNyeri']);
        $this->sinkronKetNyeri();
    }

    /* Satu-satunya tempat keterangan nyeri dihitung — selalu turunan dari metode + skor. */
    private function sinkronKetNyeri(): void
    {
        $this->formEntryNyeri['nyeri']['nyeriKet'] = NyeriOptions::interpretasi($this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '', $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] ?? null)['label'];
    }

    public function addAssessmentNyeri(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->formEntryNyeri['petugasPenilai'] = auth()->user()->myuser_name;
        $this->formEntryNyeri['petugasPenilaiCode'] = auth()->user()->myuser_code;

        // Auto-isi tanggal kalau Tidak & tgl kosong (UI tgl hanya tampil saat Ya).
        if (($this->formEntryNyeri['nyeri']['nyeri'] ?? '') !== 'Ya' && empty($this->formEntryNyeri['tglPenilaian'])) {
            $this->setTglPenilaianNyeri();
        }

        // Skor divalidasi terhadap rentang skala yang dipilih — BPS 3–12, NIPS 0–7,
        // CPOT 0–8, sisanya 0–10. Tanpa ini skor di luar akal ikut tersimpan.
        $metode = $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '';
        $rentang = NyeriOptions::rentang($metode);

        try {
            $this->validate(
                [
                    'formEntryNyeri.tglPenilaian' => 'required|date_format:d/m/Y H:i:s',
                    'formEntryNyeri.petugasPenilai' => 'required|string|max:100',
                    'formEntryNyeri.petugasPenilaiCode' => 'required|string|max:50',
                    'formEntryNyeri.nyeri.nyeri' => 'required|in:Ya,Tidak',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetode' => 'required_if:formEntryNyeri.nyeri.nyeri,Ya|nullable|in:' . implode(',', array_keys(NyeriOptions::SKALA)),
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore' => 'required_if:formEntryNyeri.nyeri.nyeri,Ya|nullable|numeric|min:' . $rentang['min'] . '|max:' . $rentang['max'],
                ],
                [
                    'formEntryNyeri.tglPenilaian.required' => ':attribute wajib diisi.',
                    'formEntryNyeri.tglPenilaian.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mi:ss.',
                    'formEntryNyeri.nyeri.nyeri.required' => ':attribute wajib diisi.',
                    'formEntryNyeri.nyeri.nyeri.in' => 'Status nyeri hanya boleh "Ya" atau "Tidak".',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetode.required_if' => ':attribute wajib diisi jika ada nyeri.',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetode.in' => ':attribute tidak valid.',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore.required_if' => 'Skor nyeri wajib diisi jika ada nyeri.',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore.max' => ':attribute maksimal :max.',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore.numeric' => ':attribute harus berupa angka.',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore.min' => ':attribute minimal :min.',
                    'formEntryNyeri.petugasPenilai.required' => ':attribute wajib diisi.',
                    'formEntryNyeri.petugasPenilai.max' => ':attribute maksimal :max karakter.',
                    'formEntryNyeri.petugasPenilaiCode.required' => ':attribute wajib diisi.',
                    'formEntryNyeri.petugasPenilaiCode.max' => ':attribute maksimal :max karakter.',
                ],
                [
                    'formEntryNyeri.petugasPenilai' => 'Petugas penilai',
                    'formEntryNyeri.petugasPenilaiCode' => 'Kode petugas penilai',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetode' => 'Metode nyeri',
                    'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore' => 'Skor nyeri',
                    'formEntryNyeri.tglPenilaian' => 'Tanggal penilaian',
                    'formEntryNyeri.nyeri.nyeri' => 'Status nyeri',
                ],
            );
        } catch (ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first() ?? 'Periksa kembali data nyeri yang diisi.');
            return;
        }

        // Skala tipe 'item' (FLACC/NIPS/BPS/CPOT/PAINAD) wajib dinilai lengkap —
        // total dari sebagian aspek bukan skor yang sah.
        if (($this->formEntryNyeri['nyeri']['nyeri'] ?? '') === 'Ya' && (NyeriOptions::skala($metode)['tipe'] ?? '') === 'item') {
            $belum = NyeriOptions::itemBelumDinilai($this->formEntryNyeri['nyeri']['nyeriMetode']['dataNyeri'] ?? []);
            if (!empty($belum)) {
                $this->dispatch('toast', type: 'warning', message: 'Aspek ' . $metode . ' belum dinilai: ' . implode(', ', $belum) . '.');
                return;
            }
        }

        // Keterangan nyeri selalu diturunkan ulang sesaat sebelum simpan.
        $this->sinkronKetNyeri();

        $this->penilaian['nyeri'][] = $this->formEntryNyeri;
        $berhasil = $this->savePenilaian('Tambah Penilaian Nyeri UGD — penilaian ' . ($this->formEntryNyeri['tglPenilaian'] ?? '-'));
        if (!$berhasil) {
            array_pop($this->penilaian['nyeri']); // isian tetap di formulir, entri gagal tidak ikut tampil
            return;
        }

        $this->closeModal();
    }

    public function removeAssessmentNyeri(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (isset($this->penilaian['nyeri'][$index])) {
            $tgl = $this->penilaian['nyeri'][$index]['tglPenilaian'] ?? '-';
            array_splice($this->penilaian['nyeri'], $index, 1);
            $this->savePenilaian('Hapus Penilaian Nyeri UGD — penilaian ' . $tgl);
        }
    }

    /* ===============================
     | RESIKO JATUH
     =============================== */
    public function setTglPenilaianResikoJatuh(): void
    {
        $this->formEntryResikoJatuh['tglPenilaian'] = Carbon::now()->format('d/m/Y H:i:s');
    }

    public function hitungSkorMorse(): void
    {
        $selected = $this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['dataResikoJatuh'] ?? [];
        $skor = 0;
        foreach ($this->skalaMorseOptions as $key => $options) {
            if (!isset($selected[$key])) {
                continue;
            }
            foreach ($options as $opt) {
                if (($opt[$key] ?? null) === $selected[$key]) {
                    $skor += (int) $opt['score'];
                    break;
                }
            }
        }
        $this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetodeScore'] = $skor;
        $this->formEntryResikoJatuh['resikoJatuh']['kategoriResiko'] = match (true) {
            $skor >= 45 => 'Tinggi',
            $skor >= 25 => 'Sedang',
            default => 'Rendah',
        };
    }

    public function hitungSkorHumptyDumpty(): void
    {
        $selected = $this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['dataResikoJatuh'] ?? [];
        $skor = 0;
        foreach ($this->humptyDumptyOptions as $key => $options) {
            if (!isset($selected[$key])) {
                continue;
            }
            foreach ($options as $opt) {
                if (($opt[$key] ?? null) === $selected[$key]) {
                    $skor += (int) $opt['score'];
                    break;
                }
            }
        }
        $this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetodeScore'] = $skor;
        $this->formEntryResikoJatuh['resikoJatuh']['kategoriResiko'] = match (true) {
            $skor >= 16 => 'Tinggi',
            $skor >= 12 => 'Sedang',
            default => 'Rendah',
        };
    }

    public function addAssessmentResikoJatuh(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->formEntryResikoJatuh['petugasPenilai'] = auth()->user()->myuser_name;
        $this->formEntryResikoJatuh['petugasPenilaiCode'] = auth()->user()->myuser_code;

        // Auto-isi tanggal kalau Tidak & tgl kosong (UI tgl hanya tampil saat Ya).
        if (($this->formEntryResikoJatuh['resikoJatuh']['resikoJatuh'] ?? '') !== 'Ya' && empty($this->formEntryResikoJatuh['tglPenilaian'])) {
            $this->setTglPenilaianResikoJatuh();
        }

        try {
            $this->validate(
                [
                    'formEntryResikoJatuh.tglPenilaian' => 'required|date_format:d/m/Y H:i:s',
                    'formEntryResikoJatuh.petugasPenilai' => 'required|string|max:100',
                    'formEntryResikoJatuh.petugasPenilaiCode' => 'required|string|max:50',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuh' => 'required|in:Ya,Tidak',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetode' => 'required_if:formEntryResikoJatuh.resikoJatuh.resikoJatuh,Ya|string|max:50',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetodeScore' => 'required_if:formEntryResikoJatuh.resikoJatuh.resikoJatuh,Ya|numeric|min:0',
                    'formEntryResikoJatuh.resikoJatuh.kategoriResiko' => 'nullable|string|max:100',
                    'formEntryResikoJatuh.resikoJatuh.rekomendasi' => 'nullable|string|max:500',
                ],
                [
                    'formEntryResikoJatuh.tglPenilaian.required' => ':attribute wajib diisi.',
                    'formEntryResikoJatuh.tglPenilaian.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mi:ss.',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuh.required' => ':attribute wajib diisi.',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuh.in' => 'Risiko jatuh hanya boleh "Ya" atau "Tidak".',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetode.required_if' => ':attribute wajib diisi jika ada risiko jatuh.',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetode.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetodeScore.required_if' => 'Skor wajib diisi jika ada risiko jatuh.',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetodeScore.numeric' => ':attribute harus berupa angka.',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetodeScore.min' => ':attribute minimal :min.',
                    'formEntryResikoJatuh.petugasPenilai.required' => ':attribute wajib diisi.',
                    'formEntryResikoJatuh.petugasPenilai.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoJatuh.petugasPenilaiCode.required' => ':attribute wajib diisi.',
                    'formEntryResikoJatuh.petugasPenilaiCode.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoJatuh.resikoJatuh.kategoriResiko.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoJatuh.resikoJatuh.rekomendasi.max' => ':attribute maksimal :max karakter.',
                ],
                [
                    'formEntryResikoJatuh.petugasPenilai' => 'Petugas penilai',
                    'formEntryResikoJatuh.petugasPenilaiCode' => 'Kode petugas penilai',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetode' => 'Metode penilaian',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetodeScore' => 'Skor risiko jatuh',
                    'formEntryResikoJatuh.resikoJatuh.kategoriResiko' => 'Kategori risiko',
                    'formEntryResikoJatuh.resikoJatuh.rekomendasi' => 'Rekomendasi',
                    'formEntryResikoJatuh.tglPenilaian' => 'Tanggal penilaian',
                    'formEntryResikoJatuh.resikoJatuh.resikoJatuh' => 'Status risiko jatuh',
                ],
            );
        } catch (ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first() ?? 'Periksa kembali data risiko jatuh yang diisi.');
            return;
        }

        $this->penilaian['resikoJatuh'][] = $this->formEntryResikoJatuh;
        $berhasil = $this->savePenilaian('Tambah Penilaian Resiko Jatuh UGD — penilaian ' . ($this->formEntryResikoJatuh['tglPenilaian'] ?? '-'));
        if (!$berhasil) {
            array_pop($this->penilaian['resikoJatuh']); // isian tetap di formulir, entri gagal tidak ikut tampil
            return;
        }

        $this->closeModal();
    }

    public function removeAssessmentResikoJatuh(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (isset($this->penilaian['resikoJatuh'][$index])) {
            $tgl = $this->penilaian['resikoJatuh'][$index]['tglPenilaian'] ?? '-';
            array_splice($this->penilaian['resikoJatuh'], $index, 1);
            $this->savePenilaian('Hapus Penilaian Resiko Jatuh UGD — penilaian ' . $tgl);
        }
    }

    /* ===============================
     | RISIKO BUNUH DIRI — C-SSRS (Columbia Suicide Severity Rating Scale)
     =============================== */

    public array $formEntryResikoBunuhDiri = [];

    // Pertanyaan A (ide bunuh diri, 1 bulan terakhir) — URUTAN = bobot skor keparahan 1-5.
    public array $ideBunuhDiriPertanyaan = [
        'inginMati' => 'Berharap tidak bangun lagi atau sudah meninggal (wish to be dead)',
        'ideAktifTanpaCara' => 'Berpikir untuk mengakhiri hidup, meskipun tanpa memikirkan caranya',
        'ideAktifDenganCara' => 'Memikirkan cara tertentu untuk bunuh diri, namun tanpa niat melakukannya',
        'ideAktifDenganNiat' => 'Berniat bunuh diri, meskipun belum ada rencana yang jelas',
        'ideAktifNiatRencana' => 'Memiliki rencana yang jelas untuk bunuh diri dan berniat melakukannya',
    ];

    // Pertanyaan B (perilaku bunuh diri — pernah, sepanjang hidup).
    public array $perilakuBunuhDiriPertanyaan = [
        'pernahMencoba' => 'Pernah mencoba bunuh diri',
        'hampirMencoba' => 'Hampir mencoba, dihentikan orang lain',
        'memulaiLaluBerhenti' => 'Memulai tetapi menghentikan diri sendiri',
        'persiapanSerius' => 'Melakukan persiapan serius (mengumpulkan obat, menulis pesan perpisahan)',
    ];

    public array $tindakLanjutBunuhDiriOptions = ['Edukasi & monitoring', 'Safety plan', 'Observasi ketat', 'Konsul DPJP'];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->penilaian = $data['penilaian'] ?? $this->getDefaultPenilaian();
        $this->regNoPasien = $data['regNo'] ?? null;
        $this->jumlahAskep = count($data['asuhanKeperawatan'] ?? []);
    }

    private function defaultFormEntryResikoBunuhDiriState(): array
    {
        return [
            'tglPenilaian' => '',
            'petugasPenilai' => '',
            'petugasPenilaiCode' => '',
            'resikoBunuhDiri' => 'Tidak',
            'ideBunuhDiri' => [
                'inginMati' => 'Tidak',
                'ideAktifTanpaCara' => 'Tidak',
                'ideAktifDenganCara' => 'Tidak',
                'ideAktifDenganNiat' => 'Tidak',
                'ideAktifNiatRencana' => 'Tidak',
            ],
            'perilakuBunuhDiri' => [
                'pernahMencoba' => 'Tidak',
                'hampirMencoba' => 'Tidak',
                'memulaiLaluBerhenti' => 'Tidak',
                'persiapanSerius' => 'Tidak',
                'kapanTerakhir' => '',
            ],
            'skorKeparahan' => 0,
            'kategoriResiko' => 'Tidak Ada',
            'tindakLanjut' => [],
            'catatanKlinis' => '',
            'safetyPlan' => $this->emptySafetyPlan(),
        ];
    }

    private function emptySafetyPlan(): array
    {
        // Struktur mengikuti "Contoh Safety Planning" (Stanley-Brown) — 6 bagian.
        return [
            'tandaBahaya' => [],
            'tandaBahayaLainnya' => '',
            'strategiMandiri' => [],
            'strategiPalingMembantu' => '',
            'aktivitasPengalih' => [],
            'aktivitasPengalihLainnya' => '',
            'orangNama' => '',
            'orangTelp' => '',
            'profesionalDokter' => '',
            'profesionalPsikiater' => '',
            'profesionalRs' => '',
            'profesionalIgd' => '',
            'amankanLingkungan' => [],
            'komitmen' => false,
        ];
    }

    public function setTglPenilaianResikoBunuhDiri(): void
    {
        $this->formEntryResikoBunuhDiri['tglPenilaian'] = Carbon::now()->format('d/m/Y H:i:s');
    }

    /**
     * Skor keparahan = nomor pertanyaan ide TERTINGGI yang dijawab "Ya" (1-5, 0 = tidak ada).
     * Stratifikasi C-SSRS: Tinggi = skor 5 ATAU riwayat percobaan;
     * Sedang = skor 3-4 atau ada perilaku lain (persiapan dsb.);
     * Rendah = skor 1-2 tanpa perilaku; selain itu "Tidak Ada".
     */
    public function hitungSkorResikoBunuhDiri(): void
    {
        // Gate "Tidak" → tidak ada risiko yang dinilai
        if (($this->formEntryResikoBunuhDiri['resikoBunuhDiri'] ?? 'Tidak') !== 'Ya') {
            $this->formEntryResikoBunuhDiri['skorKeparahan'] = 0;
            $this->formEntryResikoBunuhDiri['kategoriResiko'] = 'Tidak Ada';
            return;
        }

        $ide = $this->formEntryResikoBunuhDiri['ideBunuhDiri'] ?? [];
        $skor = 0;
        $nomor = 0;
        foreach ($this->ideBunuhDiriPertanyaan as $key => $pertanyaan) {
            $nomor++;
            if (($ide[$key] ?? '') === 'Ya') {
                $skor = $nomor;
            }
        }

        $perilaku = $this->formEntryResikoBunuhDiri['perilakuBunuhDiri'] ?? [];
        $pernahMencoba = ($perilaku['pernahMencoba'] ?? '') === 'Ya';
        $adaPerilakuLain = collect(['hampirMencoba', 'memulaiLaluBerhenti', 'persiapanSerius'])
            ->contains(fn($key) => ($perilaku[$key] ?? '') === 'Ya');

        $this->formEntryResikoBunuhDiri['skorKeparahan'] = $skor;
        $this->formEntryResikoBunuhDiri['kategoriResiko'] = match (true) {
            $skor === 5 || $pernahMencoba => 'Tinggi',
            $skor >= 3 || $adaPerilakuLain => 'Sedang',
            $skor >= 1 => 'Rendah',
            default => 'Tidak Ada',
        };
    }

    public function toggleTindakLanjutBunuhDiri(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        // Pakai indeks (bukan string) karena label "Edukasi & monitoring" ber-'&'
        // double-escape lewat wire:click → argumen string tak pernah cocok.
        $opsi = $this->tindakLanjutBunuhDiriOptions[$index] ?? null;
        if ($opsi === null) {
            return;
        }

        $terpilih = $this->formEntryResikoBunuhDiri['tindakLanjut'] ?? [];
        if (in_array($opsi, $terpilih, true)) {
            $terpilih = array_values(array_diff($terpilih, [$opsi]));
        } else {
            $terpilih[] = $opsi;
        }
        $this->formEntryResikoBunuhDiri['tindakLanjut'] = $terpilih;
    }

    public function toggleSafetyPlan(string $field, int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        // Kirim nama field + INDEKS (bukan nilai string) mengikuti pola
        // toggleTindakLanjutBunuhDiri; opsi dari App\Support\Options\SafetyPlanOptions
        // supaya urutan blade & server selalu sinkron.
        $options = \App\Support\Options\SafetyPlanOptions::for($field);
        if ($options === null) {
            return;
        }
        $opsi = $options[$index] ?? null;
        if ($opsi === null) {
            return;
        }

        $terpilih = $this->formEntryResikoBunuhDiri['safetyPlan'][$field] ?? [];
        if (in_array($opsi, $terpilih, true)) {
            $terpilih = array_values(array_diff($terpilih, [$opsi]));
        } else {
            $terpilih[] = $opsi;
        }
        $this->formEntryResikoBunuhDiri['safetyPlan'][$field] = $terpilih;
    }

    public function addAssessmentResikoBunuhDiri(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menambah penilaian.');
            return;
        }

        // Gate "Tidak" → entri bersih; jawaban detail yang sempat terisi tidak ikut tersimpan
        if (($this->formEntryResikoBunuhDiri['resikoBunuhDiri'] ?? 'Tidak') !== 'Ya') {
            $this->formEntryResikoBunuhDiri['ideBunuhDiri'] = ['inginMati' => 'Tidak', 'ideAktifTanpaCara' => 'Tidak', 'ideAktifDenganCara' => 'Tidak', 'ideAktifDenganNiat' => 'Tidak', 'ideAktifNiatRencana' => 'Tidak'];
            $this->formEntryResikoBunuhDiri['perilakuBunuhDiri'] = ['pernahMencoba' => 'Tidak', 'hampirMencoba' => 'Tidak', 'memulaiLaluBerhenti' => 'Tidak', 'persiapanSerius' => 'Tidak', 'kapanTerakhir' => ''];
            $this->formEntryResikoBunuhDiri['tindakLanjut'] = [];
            $this->formEntryResikoBunuhDiri['safetyPlan'] = $this->emptySafetyPlan();
        }

        $this->hitungSkorResikoBunuhDiri();
        $this->formEntryResikoBunuhDiri['petugasPenilai'] = auth()->user()->myuser_name;
        $this->formEntryResikoBunuhDiri['petugasPenilaiCode'] = auth()->user()->myuser_code;

        if (empty($this->formEntryResikoBunuhDiri['tglPenilaian'])) {
            $this->setTglPenilaianResikoBunuhDiri();
        }

        try {
            $this->validate(
                [
                    'formEntryResikoBunuhDiri.resikoBunuhDiri' => 'required|in:Ya,Tidak',
                    'formEntryResikoBunuhDiri.tglPenilaian' => 'required|date_format:d/m/Y H:i:s',
                    'formEntryResikoBunuhDiri.petugasPenilai' => 'required|string|max:100',
                    'formEntryResikoBunuhDiri.ideBunuhDiri.*' => 'required|in:Ya,Tidak',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.pernahMencoba' => 'required|in:Ya,Tidak',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.hampirMencoba' => 'required|in:Ya,Tidak',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.memulaiLaluBerhenti' => 'required|in:Ya,Tidak',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.persiapanSerius' => 'required|in:Ya,Tidak',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.kapanTerakhir' => 'nullable|string|max:100',
                    'formEntryResikoBunuhDiri.tindakLanjut' => 'array',
                    'formEntryResikoBunuhDiri.catatanKlinis' => 'nullable|string|max:1000',
                    'formEntryResikoBunuhDiri.safetyPlan.tandaBahaya' => 'array',
                    'formEntryResikoBunuhDiri.safetyPlan.strategiMandiri' => 'array',
                    'formEntryResikoBunuhDiri.safetyPlan.aktivitasPengalih' => 'array',
                    'formEntryResikoBunuhDiri.safetyPlan.amankanLingkungan' => 'array',
                    'formEntryResikoBunuhDiri.safetyPlan.komitmen' => 'boolean',
                    'formEntryResikoBunuhDiri.safetyPlan.tandaBahayaLainnya' => 'nullable|string|max:500',
                    'formEntryResikoBunuhDiri.safetyPlan.strategiPalingMembantu' => 'nullable|string|max:500',
                    'formEntryResikoBunuhDiri.safetyPlan.aktivitasPengalihLainnya' => 'nullable|string|max:500',
                    'formEntryResikoBunuhDiri.safetyPlan.orangNama' => 'nullable|string|max:150',
                    'formEntryResikoBunuhDiri.safetyPlan.orangTelp' => 'nullable|string|max:50',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalDokter' => 'nullable|string|max:150',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalPsikiater' => 'nullable|string|max:150',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalRs' => 'nullable|string|max:150',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalIgd' => 'nullable|string|max:50',
                ],
                [
                    'formEntryResikoBunuhDiri.tglPenilaian.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.tglPenilaian.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mi:ss.',
                    'formEntryResikoBunuhDiri.ideBunuhDiri.*.in' => 'Jawaban ide bunuh diri hanya boleh "Ya" atau "Tidak".',
                    'formEntryResikoBunuhDiri.ideBunuhDiri.*.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.resikoBunuhDiri.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.resikoBunuhDiri.in' => ':attribute tidak valid.',
                    'formEntryResikoBunuhDiri.petugasPenilai.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.petugasPenilai.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.pernahMencoba.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.pernahMencoba.in' => ':attribute tidak valid.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.hampirMencoba.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.hampirMencoba.in' => ':attribute tidak valid.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.memulaiLaluBerhenti.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.memulaiLaluBerhenti.in' => ':attribute tidak valid.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.persiapanSerius.required' => ':attribute wajib diisi.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.persiapanSerius.in' => ':attribute tidak valid.',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.kapanTerakhir.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.catatanKlinis.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.tandaBahayaLainnya.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.strategiPalingMembantu.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.aktivitasPengalihLainnya.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.orangNama.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.orangTelp.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalDokter.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalPsikiater.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalRs.max' => ':attribute maksimal :max karakter.',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalIgd.max' => ':attribute maksimal :max karakter.',
                ],
                [
                    'formEntryResikoBunuhDiri.resikoBunuhDiri' => 'Risiko bunuh diri',
                    'formEntryResikoBunuhDiri.petugasPenilai' => 'Petugas penilai',
                    'formEntryResikoBunuhDiri.ideBunuhDiri.*' => 'Ide bunuh diri',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.pernahMencoba' => 'Pernah mencoba',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.hampirMencoba' => 'Hampir mencoba',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.memulaiLaluBerhenti' => 'Memulai lalu berhenti',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.persiapanSerius' => 'Persiapan serius',
                    'formEntryResikoBunuhDiri.perilakuBunuhDiri.kapanTerakhir' => 'Kapan terakhir',
                    'formEntryResikoBunuhDiri.catatanKlinis' => 'Catatan klinis',
                    'formEntryResikoBunuhDiri.safetyPlan.tandaBahayaLainnya' => 'Tanda bahaya lainnya',
                    'formEntryResikoBunuhDiri.safetyPlan.strategiPalingMembantu' => 'Strategi paling membantu',
                    'formEntryResikoBunuhDiri.safetyPlan.aktivitasPengalihLainnya' => 'Aktivitas pengalih lainnya',
                    'formEntryResikoBunuhDiri.safetyPlan.orangNama' => 'Nama orang yang dihubungi',
                    'formEntryResikoBunuhDiri.safetyPlan.orangTelp' => 'Telepon orang yang dihubungi',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalDokter' => 'Dokter yang dihubungi',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalPsikiater' => 'Psikiater yang dihubungi',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalRs' => 'Rumah sakit yang dihubungi',
                    'formEntryResikoBunuhDiri.safetyPlan.profesionalIgd' => 'IGD yang dihubungi',
                    'formEntryResikoBunuhDiri.tglPenilaian' => 'Tanggal penilaian',
                ],
            );
        } catch (ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first() ?? 'Periksa kembali data skrining yang diisi.');
            return;
        }

        $this->penilaian['resikoBunuhDiri'][] = $this->formEntryResikoBunuhDiri;
        $berhasil = $this->savePenilaian('Tambah Skrining UGD Risiko Bunuh Diri (C-SSRS) — kategori ' . ($this->formEntryResikoBunuhDiri['kategoriResiko'] ?? '-') . ', entri ' . ($this->formEntryResikoBunuhDiri['tglPenilaian'] ?? '-'));
        if (!$berhasil) {
            array_pop($this->penilaian['resikoBunuhDiri']); // isian tetap di formulir, entri gagal tidak ikut tampil
            return;
        }

        $this->closeModal();
    }

    public function removeAssessmentResikoBunuhDiri(int $index): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menghapus penilaian.');
            return;
        }

        if (isset($this->penilaian['resikoBunuhDiri'][$index])) {
            $tglEntri = $this->penilaian['resikoBunuhDiri'][$index]['tglPenilaian'] ?? '-';
            array_splice($this->penilaian['resikoBunuhDiri'], $index, 1);
            $this->savePenilaian('Hapus Skrining UGD Risiko Bunuh Diri (C-SSRS) — entri ' . $tglEntri);
        }
    }

    /* ===============================
     | DEKUBITUS
     =============================== */
    public function setTglPenilaianDekubitus(): void
    {
        $this->formEntryDekubitus['tglPenilaian'] = Carbon::now()->format('d/m/Y H:i:s');
    }

    public function hitungSkorBraden(): void
    {
        $selected = $this->formEntryDekubitus['dekubitus']['dataBraden'] ?? [];
        $skor = 0;
        foreach ($this->bradenScaleOptions as $key => $options) {
            if (!isset($selected[$key])) {
                continue;
            }
            foreach ($options as $opt) {
                if ((int) $opt['score'] === (int) $selected[$key]) {
                    $skor += (int) $opt['score'];
                    break;
                }
            }
        }
        $this->formEntryDekubitus['dekubitus']['bradenScore'] = $skor;
        $this->formEntryDekubitus['dekubitus']['kategoriResiko'] = match (true) {
            $skor <= 12 => 'Sangat Tinggi',
            $skor <= 14 => 'Tinggi',
            $skor <= 18 => 'Sedang',
            default => 'Rendah',
        };
    }

    public function addAssessmentDekubitus(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->formEntryDekubitus['petugasPenilai'] = auth()->user()->myuser_name;
        $this->formEntryDekubitus['petugasPenilaiCode'] = auth()->user()->myuser_code;

        // Auto-isi tanggal kalau Tidak & tgl kosong (UI tgl hanya tampil saat Ya).
        if (($this->formEntryDekubitus['dekubitus']['dekubitus'] ?? '') !== 'Ya' && empty($this->formEntryDekubitus['tglPenilaian'])) {
            $this->setTglPenilaianDekubitus();
        }

        try {
            $this->validate(
                [
                    'formEntryDekubitus.tglPenilaian' => 'required|date_format:d/m/Y H:i:s',
                    'formEntryDekubitus.petugasPenilai' => 'required|string|max:100',
                    'formEntryDekubitus.petugasPenilaiCode' => 'required|string|max:50',
                    'formEntryDekubitus.dekubitus.dekubitus' => 'required|in:Ya,Tidak',
                ],
                [
                    'formEntryDekubitus.tglPenilaian.required' => ':attribute wajib diisi.',
                    'formEntryDekubitus.tglPenilaian.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mi:ss.',
                    'formEntryDekubitus.dekubitus.dekubitus.required' => ':attribute wajib diisi.',
                    'formEntryDekubitus.dekubitus.dekubitus.in' => 'Status dekubitus hanya boleh "Ya" atau "Tidak".',
                    'formEntryDekubitus.petugasPenilai.required' => ':attribute wajib diisi.',
                    'formEntryDekubitus.petugasPenilai.max' => ':attribute maksimal :max karakter.',
                    'formEntryDekubitus.petugasPenilaiCode.required' => ':attribute wajib diisi.',
                    'formEntryDekubitus.petugasPenilaiCode.max' => ':attribute maksimal :max karakter.',
                ],
                [
                    'formEntryDekubitus.petugasPenilai' => 'Petugas penilai',
                    'formEntryDekubitus.petugasPenilaiCode' => 'Kode petugas penilai',
                    'formEntryDekubitus.tglPenilaian' => 'Tanggal penilaian',
                    'formEntryDekubitus.dekubitus.dekubitus' => 'Status dekubitus',
                ],
            );
        } catch (ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first() ?? 'Periksa kembali data yang diisi.');
            return;
        }

        $this->penilaian['dekubitus'][] = $this->formEntryDekubitus;
        $berhasil = $this->savePenilaian('Tambah Penilaian Dekubitus UGD — penilaian ' . ($this->formEntryDekubitus['tglPenilaian'] ?? '-'));
        if (!$berhasil) {
            array_pop($this->penilaian['dekubitus']); // isian tetap di formulir, entri gagal tidak ikut tampil
            return;
        }

        $this->closeModal();
    }

    public function removeAssessmentDekubitus(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (isset($this->penilaian['dekubitus'][$index])) {
            $tgl = $this->penilaian['dekubitus'][$index]['tglPenilaian'] ?? '-';
            array_splice($this->penilaian['dekubitus'], $index, 1);
            $this->savePenilaian('Hapus Penilaian Dekubitus UGD — penilaian ' . $tgl);
        }
    }

    /* ===============================
     | GIZI
     =============================== */
    public function setTglPenilaianGizi(): void
    {
        $this->formEntryGizi['tglPenilaian'] = Carbon::now()->format('d/m/Y H:i:s');
    }

    public function hitungSkorSkriningGizi(): void
    {
        $selected = $this->formEntryGizi['gizi']['skriningGizi'] ?? [];
        $skor = 0;
        foreach ($this->skriningGiziAwalOptions as $key => $options) {
            if (!isset($selected[$key])) {
                continue;
            }
            foreach ($options as $opt) {
                foreach ($opt as $k => $v) {
                    if ($k !== 'score' && $v === $selected[$key]) {
                        $skor += (int) $opt['score'];
                        break;
                    }
                }
            }
        }
        $this->formEntryGizi['gizi']['skorSkrining'] = $skor;
        $this->formEntryGizi['gizi']['kategoriGizi'] = $skor >= 2 ? 'Berisiko Malnutrisi' : 'Normal';
    }

    public function addAssessmentGizi(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->formEntryGizi['petugasPenilai'] = auth()->user()->myuser_name;
        $this->formEntryGizi['petugasPenilaiCode'] = auth()->user()->myuser_code;

        // Auto-isi tanggal kalau kosong (Gizi: tgl selalu wajib, stempel saat Simpan = realtime).
        if (empty($this->formEntryGizi['tglPenilaian'])) {
            $this->setTglPenilaianGizi();
        }

        try {
            $this->validate(
                [
                    'formEntryGizi.tglPenilaian' => 'required|date_format:d/m/Y H:i:s',
                    'formEntryGizi.petugasPenilai' => 'required|string|max:100',
                    'formEntryGizi.petugasPenilaiCode' => 'required|string|max:50',
                    'formEntryGizi.gizi.beratBadan' => 'required|numeric|min:1|max:500',
                    'formEntryGizi.gizi.tinggiBadan' => 'required|numeric|min:1|max:300',
                ],
                [
                    'formEntryGizi.tglPenilaian.required' => ':attribute wajib diisi.',
                    'formEntryGizi.tglPenilaian.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mi:ss.',
                    'formEntryGizi.gizi.beratBadan.required' => ':attribute wajib diisi.',
                    'formEntryGizi.gizi.tinggiBadan.required' => ':attribute wajib diisi.',
                    'formEntryGizi.gizi.beratBadan.max' => ':attribute maksimal :max.',
                    'formEntryGizi.gizi.beratBadan.numeric' => ':attribute harus berupa angka.',
                    'formEntryGizi.gizi.beratBadan.min' => ':attribute minimal :min.',
                    'formEntryGizi.gizi.tinggiBadan.max' => ':attribute maksimal :max.',
                    'formEntryGizi.gizi.tinggiBadan.numeric' => ':attribute harus berupa angka.',
                    'formEntryGizi.gizi.tinggiBadan.min' => ':attribute minimal :min.',
                    'formEntryGizi.petugasPenilai.required' => ':attribute wajib diisi.',
                    'formEntryGizi.petugasPenilai.max' => ':attribute maksimal :max karakter.',
                    'formEntryGizi.petugasPenilaiCode.required' => ':attribute wajib diisi.',
                    'formEntryGizi.petugasPenilaiCode.max' => ':attribute maksimal :max karakter.',
                ],
                [
                    'formEntryGizi.petugasPenilai' => 'Petugas penilai',
                    'formEntryGizi.petugasPenilaiCode' => 'Kode petugas penilai',
                    'formEntryGizi.gizi.beratBadan' => 'Berat badan',
                    'formEntryGizi.gizi.tinggiBadan' => 'Tinggi badan',
                    'formEntryGizi.tglPenilaian' => 'Tanggal penilaian',
                ],
            );
        } catch (ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first() ?? 'Periksa kembali data gizi yang diisi.');
            return;
        }

        $this->penilaian['gizi'][] = $this->formEntryGizi;
        $berhasil = $this->savePenilaian('Tambah Penilaian Gizi UGD — penilaian ' . ($this->formEntryGizi['tglPenilaian'] ?? '-'));
        if (!$berhasil) {
            array_pop($this->penilaian['gizi']); // isian tetap di formulir, entri gagal tidak ikut tampil
            return;
        }

        $this->closeModal();
    }

    public function removeAssessmentGizi(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (isset($this->penilaian['gizi'][$index])) {
            $tgl = $this->penilaian['gizi'][$index]['tglPenilaian'] ?? '-';
            array_splice($this->penilaian['gizi'], $index, 1);
            $this->savePenilaian('Hapus Penilaian Gizi UGD — penilaian ' . $tgl);
        }
    }

    /* ===============================
     | UPDATED HOOKS
     =============================== */
    public function updated(string $property): void
    {
        if (in_array($property, ['formEntryGizi.gizi.beratBadan', 'formEntryGizi.gizi.tinggiBadan'])) {
            $this->hitungImt();
        }

        if (str_starts_with($property, 'formEntryGizi.gizi.skriningGizi')) {
            $this->hitungSkorSkriningGizi();
        }

        if (str_starts_with($property, 'formEntryDekubitus.dekubitus.dataBraden')) {
            $this->hitungSkorBraden();
        }

        if ($property === 'formEntryResikoBunuhDiri.resikoBunuhDiri' || str_starts_with($property, 'formEntryResikoBunuhDiri.ideBunuhDiri') || str_starts_with($property, 'formEntryResikoBunuhDiri.perilakuBunuhDiri')) {
            $this->hitungSkorResikoBunuhDiri();
        }

        if (str_starts_with($property, 'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.dataResikoJatuh')) {
            match ($this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetode'] ?? '') {
                'Skala Morse' => $this->hitungSkorMorse(),
                'Humpty Dumpty' => $this->hitungSkorHumptyDumpty(),
                default => null,
            };
        }

        // ===== SKOR NYERI DIKETIK MANUAL (NRS): clamp ke rentang skala + hitung ulang keterangan =====
        if ($property === 'formEntryNyeri.nyeri.nyeriMetode.nyeriMetodeScore') {
            $rentangSkala = NyeriOptions::rentang($this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
            $skorDiketik = (int) ($this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] ?? 0);
            $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] = max($rentangSkala['min'], min($rentangSkala['max'], $skorDiketik));
            $this->sinkronKetNyeri();
        }

        // ===== RESET DATA SAAT GANTI METODE NYERI =====
        if ($property === 'formEntryNyeri.nyeri.nyeriMetode.nyeriMetode') {
            $this->formEntryNyeri['nyeri']['nyeriMetode']['dataNyeri'] = NyeriOptions::kerangkaData($this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
            $this->formEntryNyeri['nyeri']['nyeriMetode']['nyeriMetodeScore'] = 0;
            $this->formEntryNyeri['nyeri']['nyeriKet'] = '';
        }

        if ($property === 'formEntryResikoJatuh.resikoJatuh.resikoJatuhMetode.resikoJatuhMetode') {
            $this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['dataResikoJatuh'] = [];
            $this->formEntryResikoJatuh['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetodeScore'] = 0;
            $this->formEntryResikoJatuh['resikoJatuh']['kategoriResiko'] = '';
        }
    }

    /* ===============================
     | DEFAULT STRUCTURES
     =============================== */
    private function getDefaultPenilaian(): array
    {
        return [
            'nyeri' => [],
            'resikoJatuh' => [],
            'resikoBunuhDiri' => [],
            'dekubitus' => [],
            'gizi' => [],
            'statusPediatrik' => [],
            'diagnosis' => [],
        ];
    }

    private function defaultFormEntryNyeriState(): array
    {
        return [
            'tglPenilaian' => '',
            'petugasPenilai' => '',
            'petugasPenilaiCode' => '',
            'nyeri' => [
                'nyeri' => 'Tidak',
                'nyeriMetode' => ['nyeriMetode' => '', 'nyeriMetodeScore' => 0, 'dataNyeri' => []],
                'nyeriKet' => '',
                'pencetus' => '',
                'durasi' => '',
                'lokasi' => '',
                'waktuNyeri' => '',
                'sensasi' => '',
                'tingkatKesadaran' => '',
                'tingkatAktivitas' => '',
                'ketIntervensiFarmakologi' => '',
                'ketIntervensiNonFarmakologi' => '',
                'catatanTambahan' => '',
            ],
        ];
    }

    private function defaultFormEntryResikoJatuhState(): array
    {
        return [
            'tglPenilaian' => '',
            'petugasPenilai' => '',
            'petugasPenilaiCode' => '',
            'resikoJatuh' => [
                'resikoJatuh' => 'Tidak',
                'resikoJatuhMetode' => ['resikoJatuhMetode' => '', 'resikoJatuhMetodeScore' => 0, 'dataResikoJatuh' => []],
                'kategoriResiko' => '',
                'rekomendasi' => '',
            ],
        ];
    }

    private function defaultFormEntryDekubitusState(): array
    {
        return [
            'tglPenilaian' => '',
            'petugasPenilai' => '',
            'petugasPenilaiCode' => '',
            'dekubitus' => [
                'dekubitus' => 'Tidak',
                'bradenScore' => 0,
                'kategoriResiko' => '',
                'dataBraden' => [],
                'rekomendasi' => '',
            ],
        ];
    }

    private function defaultFormEntryGiziState(): array
    {
        return [
            'tglPenilaian' => '',
            'petugasPenilai' => '',
            'petugasPenilaiCode' => '',
            'gizi' => [
                'skriningGizi' => [],
                'skorSkrining' => 0,
                'kategoriGizi' => '',
                'beratBadan' => '',
                'tinggiBadan' => '',
                'imt' => '',
                'kebutuhanGizi' => '',
                'catatan' => '',
            ],
        ];
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function hitungImt(): void
    {
        $bb = (float) ($this->formEntryGizi['gizi']['beratBadan'] ?? 0);
        $tb = (float) ($this->formEntryGizi['gizi']['tinggiBadan'] ?? 0);

        if ($bb > 0 && $tb > 0) {
            $tbM = $tb / 100;
            $this->formEntryGizi['gizi']['imt'] = round($bb / ($tbM * $tbM), 2);
        }
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->formEntryNyeri = $this->defaultFormEntryNyeriState();
        $this->formEntryResikoJatuh = $this->defaultFormEntryResikoJatuhState();
        $this->formEntryResikoBunuhDiri = $this->defaultFormEntryResikoBunuhDiriState();
        $this->formEntryDekubitus = $this->defaultFormEntryDekubitusState();
        $this->formEntryGizi = $this->defaultFormEntryGiziState();
    }
};
?>

{{-- Kartu di tab = riwayat tiap jenis + aksinya; tombolnya membuka modal penuh yang HANYA berisi formulir.
     Isian di modal ditahan di sini supaya tidak menandai tab EMR "belum disimpan": simpannya di modal. --}}
<div x-on:input.stop x-on:change.stop>
    <x-modul-dokumen.kartu judul="Penilaian" :jumlah="array_sum($jumlahPerJenis)" satuan="penilaian"
        :tombol="'Isi ' . $activePenilaianTab" :nonaktif="blank($regNoPasien) || $isFormLocked">
        @if ($isFormLocked)
            <x-slot:badge><x-badge variant="danger" class="shrink-0 whitespace-nowrap">Read Only</x-badge></x-slot:badge>
        @endif
        <x-slot:deskripsi>Nyeri, risiko jatuh, risiko bunuh diri, dekubitus, gizi, dan diagnosa keperawatan.</x-slot:deskripsi>

        <x-tabs variant="underline" class="flex-wrap gap-2">
            @foreach ($daftarJenisPenilaian as $jenis)
                <x-tab :active="$activePenilaianTab === $jenis" wire:key="penilaian-tab-{{ $jenis }}"
                    wire:click="$set('activePenilaianTab', '{{ $jenis }}')">
                    {{ $jenis }}@if ($jumlahPerJenis[$jenis] > 0) ({{ $jumlahPerJenis[$jenis] }})@endif
                </x-tab>
            @endforeach
        </x-tabs>

        <div wire:key="penilaian-riwayat-{{ $activePenilaianTab }}" class="overflow-y-auto max-h-[32rem]">
            @if ($activePenilaianTab === 'Nyeri')
                @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.nyeri-tab', ['bagian' => 'riwayat'])
            @elseif ($activePenilaianTab === 'Risiko Jatuh')
                @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.resiko-jatuh-tab', ['bagian' => 'riwayat'])
            @elseif ($activePenilaianTab === 'Risiko Bunuh Diri')
                @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.risiko-bunuh-diri-tab', ['bagian' => 'riwayat'])
            @elseif ($activePenilaianTab === 'Dekubitus')
                @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.dekubitus-tab', ['bagian' => 'riwayat'])
            @elseif ($activePenilaianTab === 'Gizi')
                @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.gizi-tab', ['bagian' => 'riwayat'])
            @endif
        </div>

        {{-- Diagnosa Keperawatan — komponen sendiri (riwayat, implementasi, dan modal formulirnya), selalu ter-mount
             dan cuma disembunyikan supaya implementasi yang sedang diisi tidak hilang saat ganti tab. --}}
        <div @class(['hidden' => $activePenilaianTab !== 'Diagnosa Keperawatan'])>
            <livewire:pages::transaksi.ugd.emr-ugd.asuhan-keperawatan.rm-asuhan-keperawatan-ugd-actions
                :rjNo="$rjNo" wire:key="rm-asuhan-keperawatan-ugd-{{ $rjNo }}" />
        </div>
    </x-modul-dokumen.kartu>

    <x-modal :name="$this->namaModal()" size="full" height="full">
        @if ($modalTerbuka)
            <x-tabbed-dirty-modal-content :name="$this->namaModal()" :wireKey="$this->namaModal() . '-isi'" wrapperClass="flex flex-col min-h-full"
                :tabs="[['key' => 'formulir', 'label' => 'Penilaian', 'saveEvent' => 'save-rm-penilaian-ugd']]">

                {{-- Server memberi tahu formulir sudah tersimpan / dikosongkan → penanda "belum disimpan" dicabut --}}
                <div class="hidden" x-on:penilaian-ugd-bersih.window="markClean('formulir')"></div>

                <x-modul-dokumen.header :judul="'Penilaian ' . $activePenilaianTab"
                    ikon="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"
                    jalur="UGD" :jumlah="$jumlahPerJenis[$activePenilaianTab] ?? 0" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                    Isi satu penilaian, lalu Simpan.
                </x-modul-dokumen.header>

                <div class="px-4 pt-2">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo" wire:key="penilaian-display-pasien-{{ $rjNo }}" />
                </div>

                <div class="flex-1 p-4" wire:key="{{ $this->renderKey('modal-penilaian-ugd', [$rjNo ?? 'new', $activePenilaianTab]) }}"
                    x-effect="if (show) setTimeout(() => [...$el.querySelectorAll('input:not([type=checkbox]):not([disabled]), select, textarea')].find(isian => isian.offsetParent)?.focus(), 150)"
                    x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
                    @if ($activePenilaianTab === 'Nyeri')
                        @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.nyeri-tab', ['bagian' => 'formulir'])
                    @elseif ($activePenilaianTab === 'Risiko Jatuh')
                        @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.resiko-jatuh-tab', ['bagian' => 'formulir'])
                    @elseif ($activePenilaianTab === 'Risiko Bunuh Diri')
                        @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.risiko-bunuh-diri-tab', ['bagian' => 'formulir'])
                    @elseif ($activePenilaianTab === 'Dekubitus')
                        @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.dekubitus-tab', ['bagian' => 'formulir'])
                    @elseif ($activePenilaianTab === 'Gizi')
                        @include('pages.transaksi.ugd.emr-ugd.penilaian.tabs.gizi-tab', ['bagian' => 'formulir'])
                    @endif
                </div>

                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <p class="mr-auto text-sm text-muted dark:text-gray-400">Simpan menyimpan penilaian ini dan menutup.</p>
                        <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        <x-primary-button type="button" wire:click="simpanPenilaianAktif" wire:target="simpanPenilaianAktif"
                            wire:loading.attr="disabled" class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="simpan" ukuran="w-5 h-5" /> Simpan</x-primary-button>
                    </div>
                </div>
            </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

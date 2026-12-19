<?php

use Livewire\Component;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use Livewire\Attributes\On;
use App\Support\Terminologi\C10AllergyIntoleranceSnomed;

new class extends Component {
    use EmrRJTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: cabang `anamnesa` (sekaligus model form — jalur validasi & wire:model
     * kini `anamnesa.*`) plus dua nilai turunan dari cabang lain.
     *
     * Dokumen `datadaftarpolirj_json` utuh tidak disimpan di properti publik — ikut snapshot
     * Livewire tiap request. save() memang sudah hanya mem-patch key `anamnesa` di atas
     * dokumen yang baru dibaca dari DB.
     */
    public array $anamnesa = [];

    public string $regNoPasien = '';

    /** Sudah ada dokter pemeriksa di cabang `perencanaan` (dipakai guard alur dokter). */
    public bool $adaDrPemeriksa = false;

    /** Penanda kunjungan sudah dimuat lewat open(). */
    public bool $dokumenTermuat = false;

    /** Node teks yang terisi otomatis dari master pasien saat form dibuka — untuk tanda di form. */
    public array $dariKunjunganSebelumnya = [];

    // renderVersions
    public array $renderVersions = [];
    protected array $renderAreas = ['modal-anamnesa-rj'];
    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan + dua penanda yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->anamnesa = $data['anamnesa'] ?? [];
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        $this->adaDrPemeriksa = filled($data['perencanaan']['pengkajianMedis']['drPemeriksa'] ?? '');
        $this->dokumenTermuat = true;
    }


    /* ===============================
     | OPEN REKAM MEDIS PERAWAT - ANAMNESA
     =============================== */
    #[On('open-rm-anamnesa-rj')]
    public function openAnamnesa($rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;

        $this->resetForm();
        $this->resetValidation();
        // Ambil data kunjungan RJ
        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);

        // Initialize anamnesa data if not exists
        if (!$this->anamnesa) {
            $this->anamnesa = $this->getDefaultAnamnesa();
        }

        // ✅ Ambil data pasien dari master pasien (untuk alergi & riwayat penyakit)
        $pasienData = $this->findDataMasterPasien($this->regNoPasien);

        // ✅ Isi alergi jika ada di data pasien
        if (isset($pasienData['pasien']['alergi'])) {
            // Masukkan ke struktur anamnesa
            $this->anamnesa['alergi']['alergi'] = $pasienData['pasien']['alergi'];
        }

        // ✅ Isi kode SNOMED alergi dari master pasien — supaya kunjungan berikutnya tak
        // perlu pilih LOV ulang. Kode HANYA ikut kalau teks alerginya juga ikut dari master;
        // kalau tidak, kode bisa "menempel" ke teks alergi lain (mis. dokter mengetik alergi
        // baru) dan salah kode. Dulu snomedCode tak pernah disinkron → terisi 0 dari 397 record.
        if (isset($pasienData['pasien']['alergi']) && !empty($pasienData['pasien']['alergiSnomedCode'])) {
            $this->anamnesa['alergi']['snomedCode'] = $pasienData['pasien']['alergiSnomedCode'];
            $this->anamnesa['alergi']['snomedDisplayEn'] = $pasienData['pasien']['alergiSnomedDisplayEn'] ?? '';
            $this->anamnesa['alergi']['snomedDisplayId'] = $pasienData['pasien']['alergiSnomedDisplayId'] ?? '';
        }

        // ✅ Isi riwayat penyakit dahulu jika ada
        if (isset($pasienData['pasien']['riwayatPenyakitDahulu'])) {
            $this->anamnesa['riwayatPenyakitDahulu']['riwayatPenyakitDahulu'] = $pasienData['pasien']['riwayatPenyakitDahulu'];
        }

        // ✅ Riwayat penyakit keluarga dari master pasien — HANYA bila kunjungan ini belum mengisinya
        // (riwayat yang ditulis untuk kunjungan ini tak boleh tertimpa). Ditandai di form supaya petugas
        // memeriksa, bukan diterima diam-diam. Riwayat pengobatan SENGAJA tidak: obat berbeda antar
        // poli/kunjungan (kemarin poli dalam, hari ini poli paru) — diisi manual (keputusan user 2026-10-28).
        [$this->anamnesa, $this->dariKunjunganSebelumnya] = $this->isiTeksRiwayatDariMaster($this->anamnesa, $pasienData['pasien'] ?? []);

        // ✅ Seragamkan node alergi + turunkan radio "Ada alergi?" (default Tidak -> SNOMED
        // 716186003). Record lama tak punya key adaAlergi -> diturunkan dari teksnya, jadi
        // tak perlu migrasi data. Lihat App\Support\Terminologi\C10AllergyIntoleranceSnomed.
        $this->anamnesa['alergi'] = C10AllergyIntoleranceSnomed::normalisasi(
            $this->anamnesa['alergi'] ?? [],
        );

        // 🔥 INCREMENT: Refresh seluruh modal anamnesa
        $this->incrementVersion('modal-anamnesa-rj');

        // Cek status lock
        if ($this->checkEmrRJStatus($rjNo)) {
            $this->isFormLocked = true;
        }
    }

    /**
     * Radio "Ada alergi?" diubah -> seragamkan node lewat sumber tunggal.
     * 'Tidak' membuang teks & kode zat lalu memasang 716186003; 'Ya' mengosongkan
     * supaya petugas mengisi zat sebenarnya.
     */
    /** Hook Livewire untuk wire:model "anamnesa.alergi.adaAlergi" — NAMA method wajib mengikuti jalur properti itu. */
    public function updatedAnamnesaAlergiAdaAlergi(): void
    {
        $this->anamnesa['alergi'] = C10AllergyIntoleranceSnomed::normalisasi(
            $this->anamnesa['alergi'] ?? [],
        );
    }

    /* ===============================
     | GET DEFAULT ANAMNESA STRUCTURE
     =============================== */
    private function getDefaultAnamnesa(): array
    {
        return [
            'pengkajianPerawatanTab' => 'Pengkajian',
            'pengkajianPerawatan' => [
                'perawatPenerima' => '',
                'jamDatang' => '',
            ],

            'keluhanUtamaTab' => 'Keluhan Utama',
            'keluhanUtama' => [
                'keluhanUtama' => '',
                'snomedCode' => '',
                'snomedDisplayEn' => '',
                'snomedDisplayId' => '',
            ],

            // Keluhan penyerta (Playbook RJ bab 3b) — teks bebas (tampil di cetak & Rekam
            // Medis). Daftar kode SNOMED-nya diisi di layar Coding SATUSEHAT (coding-fhir-rj).
            'keluhanPenyerta' => [
                'keluhanPenyerta' => '',
                'snomedList' => [],
            ],

            'anamnesaDiperolehTab' => 'Anamnesa Diperoleh',
            'anamnesaDiperoleh' => [
                'autoanamnesa' => [],
                'allonanamnesa' => [],
                'anamnesaDiperolehDari' => '',
            ],

            'riwayatPenyakitSekarangUmumTab' => 'Riwayat Penyakit Sekarang (Umum)',
            'riwayatPenyakitSekarangUmum' => [
                'riwayatPenyakitSekarangUmum' => '',
            ],

            'riwayatPenyakitDahuluTab' => 'Riwayat Penyakit (Dahulu)',
            'riwayatPenyakitDahulu' => [
                'riwayatPenyakitDahulu' => '',
            ],

            // Teks klinis untuk Playbook RJ bab 3e (FamilyMemberHistory) & 3f (MedicationStatement).
            // Kodenya diisi di layar Coding SATUSEHAT (snomedList / obatList di node yang sama).
            // Nama key sengaja baru — 'penyakitKeluarga'/'rekonsiliasiObat' sisa template lama.
            'riwayatPenyakitKeluarga' => [
                'riwayatPenyakitKeluarga' => '',
            ],
            'riwayatPengobatan' => [
                'riwayatPengobatan' => '',
            ],

            'alergiTab' => 'Alergi',
            'alergi' => [
                'adaAlergi' => '', // diturunkan normalisasi() dari teks — JANGAN preset 'Tidak'
                'alergi' => '',
                'snomedCode' => '',
                'snomedDisplayEn' => '',
                'snomedDisplayId' => '',
            ],

            // 'rekonsiliasiObatTab' => 'Rekonsiliasi Obat',
            // 'rekonsiliasiObat' => [],

            // 'lainLainTab' => 'lain-Lain',
            // 'lainLain' => [
            //     'merokok' => [],
            //     'terpaparRokok' => [],
            // ],

            // 'faktorResikoTab' => 'Faktor Resiko',
            // 'faktorResiko' => [
            //     'hipertensi' => [],
            //     'diabetesMelitus' => [],
            //     'penyakitJantung' => [],
            //     'asma' => [],
            //     'stroke' => [],
            //     'liver' => [],
            //     'tuberculosisParu' => [],
            //     'rokok' => [],
            //     'minumAlkohol' => [],
            //     'ginjal' => [],
            //     'lainLain' => '',
            // ],

            // 'penyakitKeluargaTab' => 'Riwayat Penyakit Keluarga',
            // 'penyakitKeluarga' => [
            //     'hipertensi' => [],
            //     'diabetesMelitus' => [],
            //     'penyakitJantung' => [],
            //     'asma' => [],
            //     'lainLain' => '',
            // ],

            // 'statusFungsionalTab' => 'Status Fungsional',
            // 'statusFungsional' => [
            //     'tongkat' => [],
            //     'kursiRoda' => [],
            //     'brankard' => [],
            //     'walker' => [],
            //     'lainLain' => '',
            // ],

            // 'cacatTubuhTab' => 'Cacat Tubuh',
            // 'cacatTubuh' => [
            //     'cacatTubuh' => [],
            //     'sebutCacatTubuh' => '',
            // ],

            'statusPsikologisTab' => 'Status Psikologis',
            'statusPsikologis' => [
                'tidakAdaKelainan' => [],
                'marah' => [],
                'ccemas' => [],
                'takut' => [],
                'sedih' => [],
                'cenderungBunuhDiri' => [],
                'sebutstatusPsikologis' => '',
            ],

            'statusMentalTab' => 'Status Mental',
            'statusMental' => [
                'statusMental' => '',
                'statusMentalOption' => [['statusMental' => 'Sadar dan Orientasi Baik'], ['statusMental' => 'Ada Masalah Perilaku'], ['statusMental' => 'Perilaku Kekerasan yang dialami sebelumnya']],
                'keteranganStatusMental' => '',
            ],

            // 'hubunganDgnKeluargaTab' => 'Sosial',
            // 'hubunganDgnKeluarga' => [
            //     'hubunganDgnKeluarga' => '',
            //     'hubunganDgnKeluargaOption' => [['hubunganDgnKeluarga' => 'Baik'], ['hubunganDgnKeluarga' => 'Tidak Baik']],
            // ],

            // 'tempatTinggalTab' => 'Tempat Tinggal',
            // 'tempatTinggal' => [
            //     'tempatTinggal' => '',
            //     'tempatTinggalOption' => [['tempatTinggal' => 'Rumah'], ['tempatTinggal' => 'Panti'], ['tempatTinggal' => 'Lain-lain']],
            //     'keteranganTempatTinggal' => '',
            // ],

            // 'spiritualTab' => 'Spiritual',
            // 'spiritual' => [
            //     'spiritual' => 'Islam',
            //     'ibadahTeratur' => '',
            //     'ibadahTeraturOptions' => [['ibadahTeratur' => 'Ya'], ['ibadahTeratur' => 'Tidak']],
            //     'nilaiKepercayaan' => '',
            //     'nilaiKepercayaanOptions' => [['nilaiKepercayaan' => 'Ya'], ['nilaiKepercayaan' => 'Tidak']],
            //     'keteranganSpiritual' => '',
            // ],

            // 'ekonomiTab' => 'Ekonomi',
            // 'ekonomi' => [
            //     'pengambilKeputusan' => 'Ayah',
            //     'pekerjaan' => 'Swasta',
            //     'penghasilanBln' => '',
            //     'penghasilanBlnOptions' => [['penghasilanBln' => '< 5Jt'], ['penghasilanBln' => '5Jt - 10Jt'], ['penghasilanBln' => '>10Jt']],
            //     'keteranganEkonomi' => '',
            // ],

            // 'edukasiTab' => 'Edukasi',
            // 'edukasi' => [
            //     'pasienKeluargaMenerimaInformasi' => '',
            //     'pasienKeluargaMenerimaInformasiOptions' => [['pasienKeluargaMenerimaInformasi' => 'Ya'], ['pasienKeluargaMenerimaInformasi' => 'Tidak']],
            //     'hambatanEdukasi' => '',
            //     'keteranganHambatanEdukasi' => '',
            //     'hambatanEdukasiOptions' => [['hambatanEdukasi' => 'Ya'], ['hambatanEdukasi' => 'Tidak']],
            //     'penerjemah' => '',
            //     'keteranganPenerjemah' => '',
            //     'penerjemahOptions' => [['penerjemah' => 'Ya'], ['penerjemah' => 'Tidak']],
            //     'diagPenyakit' => [],
            //     'obat' => [],
            //     'dietNutrisi' => [],
            //     'rehabMedik' => [],
            //     'managemenNyeri' => [],
            //     'penggunaanAlatMedis' => [],
            //     'hakKewajibanPasien' => [],
            //     'edukasiFollowUp' => '',
            //     'segeraKembaliRjjika' => '',
            //     'informedConsent' => '',
            //     'keteranganEdukasi' => '',
            // ],

            // 'screeningGiziTab' => 'Screening Gizi',
            // 'screeningGizi' => [
            //     'perubahanBB3Bln' => '',
            //     'perubahanBB3BlnScore' => '0',
            //     'perubahanBB3BlnOptions' => [['perubahanBB3Bln' => 'Ya (1)'], ['perubahanBB3Bln' => 'Tidak (0)']],
            //     'jmlPerubahabBB' => '',
            //     'jmlPerubahabBBScore' => '0',
            //     'jmlPerubahabBBOptions' => [['jmlPerubahabBB' => '0,5Kg-1Kg (1)'], ['jmlPerubahabBB' => '>5Kg-10Kg (2)'], ['jmlPerubahabBB' => '>10Kg-15Kg (3)'], ['jmlPerubahabBB' => '>15Kg-20Kg (4)']],
            //     'intakeMakanan' => '',
            //     'intakeMakananScore' => '0',
            //     'intakeMakananOptions' => [['intakeMakanan' => 'Ya (1)'], ['intakeMakanan' => 'Tidak (0)']],
            //     'keteranganScreeningGizi' => '',
            //     'scoreTotalScreeningGizi' => '0',
            //     'tglScreeningGizi' => '',
            // ],

            'batukTab' => 'Screening Batuk',
            'batuk' => [
                'riwayatDemam' => [],
                'keteranganRiwayatDemam' => '',
                'berkeringatMlmHari' => [],
                'keteranganBerkeringatMlmHari' => '',
                'bepergianDaerahWabah' => [],
                'keteranganBepergianDaerahWabah' => '',
                'riwayatPakaiObatJangkaPanjangan' => [],
                'keteranganRiwayatPakaiObatJangkaPanjangan' => '',
                'BBTurunTanpaSebab' => [],
                'keteranganBBTurunTanpaSebab' => '',
                'pembesaranGetahBening' => [],
                'keteranganPembesaranGetahBening' => '',
            ],
        ];
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'rm-anamnesa-actions');
    }

    protected function rules(): array
    {
        $rules['anamnesa.pengkajianPerawatan.jamDatang'] = 'date_format:d/m/Y H:i:s';
        return $rules;
    }

    protected function messages(): array
    {
        return [
            'anamnesa.pengkajianPerawatan.jamDatang.date_format' => ':attribute harus dalam format dd/mm/yyyy hh:mm:ss',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'anamnesa.pengkajianPerawatan.jamDatang' => 'Waktu Datang',
        ];
    }

    /* ===============================
 | SAVE ANAMNESA
 =============================== */
    #[On('save-rm-anamnesa-rj')]
    public function save(bool $silent = false): void
    {
        // 1. Read-only guard — selalu dengan toast
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menyimpan data.');
            return;
        }

        // 2. Guard: properti lokal belum ter-load
        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        // 3. Validasi Livewire rules
        $this->validateWithToast();

        try {
            DB::transaction(function () {
                // 4. Lock row di DB (SELECT FOR UPDATE) — cegah race condition
                $this->lockRJRow($this->rjNo);

                // 5. Ambil data terkini dari DB (setelah lock)
                $data = $this->findDataRJ($this->rjNo) ?? [];

                // 6. Guard: data DB kosong — jangan overwrite JSON dengan array kosong
                if (empty($data)) {
                    $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan, simpan dibatalkan.');
                    return;
                }

                // Tangkap status baru/lama sebelum overwrite (key anamnesa belum ada saat pertama disimpan)
                $isBaru = empty($data['anamnesa']);

                // 7. Set hanya key 'anamnesa' — key lain tidak tersentuh. Key KODE SATUSEHAT
                //    diambil dari DB (milik layar Coding), bukan dari isi form yang mungkin basi.
                $data['anamnesa'] = $this->pertahankanKodeCoding($data['anamnesa'] ?? [], $this->anamnesa);

                // 8. Persist + sync properti lokal
                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // 9. Side effect: sync alergi & riwayat penyakit ke master pasien
                $this->updateRiwayatMedisPasien();

                // 10. Audit log
                $this->appendAdminLogRJ((int) $this->rjNo, ($isBaru ? 'Buat' : 'Update') . ' Anamnesa — jam datang ' . ($this->anamnesa['pengkajianPerawatan']['jamDatang'] ?? '-'), 'MR');
            });

            $this->afterSave('Anamnesa berhasil disimpan.', $silent);
        } catch (\RuntimeException $e) {
            // lockRJRow() throws RuntimeException jika row tidak ditemukan
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    private function updateRiwayatMedisPasien(): void
    {
        $regNo = $this->regNoPasien;

        // Ambil data pasien
        $pasienData = $this->findDataMasterPasien($regNo);

        $updated = false;

        // ✅ Update Alergi (text) + kode SNOMED-nya
        if (!empty(($alergi = $this->anamnesa['alergi']['alergi'] ?? ''))) {
            $pasienData['pasien']['alergi'] = $alergi;
            // Kode SNOMED ikut teksnya — SELALU ditimpa (termasuk jadi kosong) supaya kode
            // lama tak tertinggal menempel pada teks alergi yang sudah diganti.
            $pasienData['pasien']['alergiSnomedCode'] = $this->anamnesa['alergi']['snomedCode'] ?? '';
            $pasienData['pasien']['alergiSnomedDisplayEn'] = $this->anamnesa['alergi']['snomedDisplayEn'] ?? '';
            $pasienData['pasien']['alergiSnomedDisplayId'] = $this->anamnesa['alergi']['snomedDisplayId'] ?? '';
            $updated = true;
        }

        // ✅ Update Riwayat Penyakit Dahulu (text)
        if (!empty(($riwayat = $this->anamnesa['riwayatPenyakitDahulu']['riwayatPenyakitDahulu'] ?? ''))) {
            $pasienData['pasien']['riwayatPenyakitDahulu'] = $riwayat;
            $updated = true;
        }

        // ✅ Riwayat penyakit keluarga (teks) — dipakai ulang kunjungan berikutnya. Daftar kodenya disinkron
        // layar Coding SATUSEHAT, hanya bila teksnya sama. Riwayat pengobatan TIDAK (diisi manual per kunjungan).
        foreach (['riwayatPenyakitKeluarga'] as $node) {
            if (!empty(($teks = trim((string) ($this->anamnesa[$node][$node] ?? ''))))) {
                $pasienData['pasien'][$node] = $teks;
                $updated = true;
            }
        }

        // ✅ Update jika ada perubahan
        if ($updated) {
            $pasienData['pasien']['regNo'] = $regNo;
            $this->updateJsonMasterPasien($regNo, $pasienData);
        }
    }
    /* ===============================
     | SET PERAWAT PENERIMA
     =============================== */
    public function setPerawatPenerima(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (auth()->user()->hasAnyRole(['Perawat', 'Dokter', 'Admin'])) {
            $this->anamnesa['pengkajianPerawatan']['perawatPenerima'] = auth()->user()->myuser_name;
            $this->anamnesa['pengkajianPerawatan']['perawatPenerimaCode'] = auth()->user()->myuser_code;

            // ✅ Auto-isi jam datang saat TTD perawat (hanya jika belum diisi)
            if (empty($this->anamnesa['pengkajianPerawatan']['jamDatang'])) {
                $this->anamnesa['pengkajianPerawatan']['jamDatang'] = now()->format('d/m/Y H:i:s');
            }

            // 🔥 INCREMENT: Refresh untuk menampilkan perawat yang sudah di-set
            $this->incrementVersion('modal-anamnesa-rj');
        } else {
            $this->dispatch('toast', type: 'error', message: 'Hanya role Perawat / Dokter / Admin yang dapat melakukan TTD-E.');
        }
    }


    /* ===============================
     | BUKA KUNCI TTD PERAWAT PENERIMA
     =============================== */
    /**
     * Cabut stempel Perawat Penerima supaya bisa di-TTD ulang.
     *
     * x-signature.ttd-petugas hanya merender tombol TTD selama namanya masih kosong,
     * jadi salah TTD tak punya jalan pulang. Padanan Buka Kunci Screening & modul
     * dokumen, memakai Gate yang sama.
     *
     * Berbeda dari setPerawatPenerima() yang hanya mengubah state di memori dan
     * menunggu tombol Simpan: pencabutan ditulis LANGSUNG ke DB. Kalau hanya di
     * memori, petugas bisa menutup modal tanpa menyimpan dan stempelnya hidup lagi,
     * sementara audit log sudah terlanjur mencatat pencabutan yang tak pernah terjadi.
     */
    public function bukaKunciTtdPerawatPenerima(): void
    {
        // Guard SERVER — guard blade saja bisa ditembus, wire:click memanggil method publik.
        if (! auth()->user()?->can('rj.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak membuka kunci TTD Perawat.');

            return;
        }

        if (blank($this->rjNo)) {
            return;
        }

        if (blank($this->anamnesa['pengkajianPerawatan']['perawatPenerima'] ?? '')) {
            $this->dispatch('toast', type: 'error', message: 'Belum ada TTD Perawat yang perlu dibuka.');

            return;
        }

        // URUTAN PENCABUTAN: dari yang PALING AKHIR menandatangani.
        //
        // Alurnya Screening -> Perawat Penerima -> Dokter, dan TTD dokter itu yang
        // mengesahkan SELURUH rekaman kunjungan (sekaligus menandai erm_status 'L').
        // Kalau stempel perawat boleh dicabut selagi TTD dokter masih berdiri, isinya
        // berubah di bawah tanda tangan yang sudah mengesahkannya — dokter tercatat
        // menyetujui rekaman yang bukan lagi yang dia setujui.
        if ($this->adaDrPemeriksa) {
            $this->dispatch('toast', type: 'error', message: 'Buka kunci TTD-E Dokter Pemeriksa lebih dulu — TTD dokter mengesahkan seluruh rekaman kunjungan ini.');

            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan, buka kunci dibatalkan.');
                }

                $perawatSebelumnya = $data['anamnesa']['pengkajianPerawatan']['perawatPenerima'] ?? '-';

                // Cabut stempel petugas SAJA; isian pengkajian & jam datang dipertahankan —
                // jam datang itu waktu pasien tiba, bukan cap tanda tangan.
                $data['anamnesa']['pengkajianPerawatan']['perawatPenerima'] = '';
                $data['anamnesa']['pengkajianPerawatan']['perawatPenerimaCode'] = '';

                $this->updateJsonRJ((int) $this->rjNo, $data);
                $this->muatDariDokumen($data);

                $this->appendAdminLogRJ((int) $this->rjNo, 'Buka Kunci TTD Perawat Penerima — stempel ' . $perawatSebelumnya . ' dicabut oleh ' . (auth()->user()->myuser_name ?? '-'), 'MR');
            });

            $this->afterSave('Kunci TTD Perawat dibuka — bisa TTD ulang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    private function afterSave(string $message, bool $silent = false): void
    {
        // 🔥 INCREMENT: Refresh seluruh modal anamnesa
        $this->incrementVersion('modal-anamnesa-rj');

        $this->dispatch('refresh-after-rj.saved');

        // Silent saat dipanggil oleh save-all (mis. Simpan SKDP) → cegah toast bertumpuk.
        if (! $silent) {
            $this->dispatch('toast', type: 'success', message: $message);
        }
    }

    /* ===============================
     | KODE SATUSEHAT — milik layar Coding SATUSEHAT (coding-fhir-rj), BUKAN form ini.
     | Form EMR hanya berisi teks klinis. Saat simpan, key kode diambil dari DB supaya
     | kode yang diisi coder sesudah form ini dibuka tidak tertimpa versi lama.
     =============================== */
    /** Teks riwayat keluarga dari master bila kunjungan ini masih kosong. Murni. @return array{0: array, 1: array} */
    private function isiTeksRiwayatDariMaster(array $anamnesa, array $pasien): array
    {
        $terisi = [];
        foreach (['riwayatPenyakitKeluarga'] as $node) {
            $teksMaster = trim((string) ($pasien[$node] ?? ''));
            if ($teksMaster !== '' && trim((string) ($anamnesa[$node][$node] ?? '')) === '') {
                $anamnesa[$node][$node] = $teksMaster;
                $terisi[] = $node;
            }
        }

        return [$anamnesa, $terisi];
    }

    private function pertahankanKodeCoding(array $anamnesaDb, array $anamnesaForm): array
    {
        foreach (['snomedCode', 'snomedDisplayEn', 'snomedDisplayId'] as $kunci) {
            if (array_key_exists($kunci, $anamnesaDb['keluhanUtama'] ?? [])) {
                $anamnesaForm['keluhanUtama'][$kunci] = $anamnesaDb['keluhanUtama'][$kunci];
            }
        }

        $anamnesaForm['keluhanPenyerta']['snomedList'] = array_values((array) ($anamnesaDb['keluhanPenyerta']['snomedList'] ?? []));
        foreach (['riwayatPenyakitSekarangUmum', 'riwayatPenyakitDahulu', 'riwayatPenyakitKeluarga'] as $node) {
            $anamnesaForm[$node]['snomedList'] = array_values((array) ($anamnesaDb[$node]['snomedList'] ?? []));
        }
        $anamnesaForm['riwayatPengobatan']['obatList'] = array_values((array) ($anamnesaDb['riwayatPengobatan']['obatList'] ?? []));

        // Alergi: "Tidak ada alergi" (716186003) ditentukan EMR — kode form dipakai apa adanya.
        // "Ya": kode zat milik Coding, TAPI menempel pada teksnya — teks diganti perawat =
        // kode lama tak berlaku lagi (kecuali teks baru itu prefill dari master pasien, yang
        // kodenya ikut terbawa saat form dibuka).
        $alergiForm = $anamnesaForm['alergi'] ?? [];
        if (($alergiForm['adaAlergi'] ?? '') === 'Ya') {
            $alergiDb = C10AllergyIntoleranceSnomed::normalisasi($anamnesaDb['alergi'] ?? []);
            $teksForm = trim((string) ($alergiForm['alergi'] ?? ''));
            $teksSama = ($alergiDb['adaAlergi'] ?? '') === 'Ya' && trim((string) ($alergiDb['alergi'] ?? '')) === $teksForm;
            $teksMaster = trim((string) ($this->findDataMasterPasien($this->regNoPasien)['pasien']['alergi'] ?? ''));

            $sumberKode = match (true) {
                $teksSama && filled($alergiDb['snomedCode'] ?? '') => $alergiDb,
                $teksSama, $teksForm !== '' && $teksForm === $teksMaster => $alergiForm,
                default => [],
            };
            foreach (['snomedCode', 'snomedDisplayEn', 'snomedDisplayId'] as $kunci) {
                $alergiForm[$kunci] = (string) ($sumberKode[$kunci] ?? '');
            }
            // Daftar alergen (Coding SATUSEHAT) — aturan sama: berlaku selama teksnya sama.
            $alergiForm['alergenList'] = $teksSama ? array_values((array) ($alergiDb['alergenList'] ?? [])) : [];
            $anamnesaForm['alergi'] = $alergiForm;
        }

        return $anamnesaForm;
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
    }

    /**
     * rjNo datang lewat PROP dari emr-rj (seksi lahir di dalam @if($rjNo)), bukan lagi lewat
     * event open-rm-anamnesa-rj: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk pemanggil dari luar modal.
     */
    public function mount(?int $rjNo = null)
    {
        $this->registerAreas(['modal-anamnesa-rj']);

        if (filled($rjNo)) {
            $this->openAnamnesa($rjNo);
        }
    }

    public function rendering(): void
    {
        $default = $this->getDefaultAnamnesa();
        $this->anamnesa = array_replace_recursive($default, $this->anamnesa);
    }
};

?>
<div>
    {{-- CONTAINER UTAMA - SATU-SATUNYA WIRE:KEY --}}
    <div class="flex flex-col w-full" wire:key="{{ $this->renderKey('modal-anamnesa-rj', [$rjNo ?? 'new']) }}">
        {{-- BODY --}}
        <div class="w-full mx-auto">
            <div
                class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                {{-- jika anamnesa ada --}}
                @if (!empty($anamnesa))
                    <div class="w-full">
                        <div id="TransaksiRawatJalan" x-data="{ activeTab: '{{ $anamnesa['pengkajianPerawatanTab'] ?? 'Pengkajian' }}' }" class="w-full">

                            {{-- TAB NAVIGATION --}}
                            <x-scrollable-tabs class="w-full px-2 mb-2 border-b border-hairline dark:border-gray-700">
                                <div class="flex flex-nowrap w-full gap-2 -mb-px">

                                    {{-- PENGKAJIAN PERAWATAN TAB --}}
                                    <x-tab variant="underline"
                                        active-expr="activeTab === '{{ $anamnesa['pengkajianPerawatanTab'] ?? 'Pengkajian' }}'"
                                        x-on:click="activeTab = '{{ $anamnesa['pengkajianPerawatanTab'] ?? 'Pengkajian' }}'">
                                        {{ $anamnesa['pengkajianPerawatanTab'] ?? 'Pengkajian' }}
                                    </x-tab>

                                    {{-- STATUS PSIKOLOGIS TAB --}}
                                    <x-tab variant="underline"
                                        active-expr="activeTab === '{{ $anamnesa['statusPsikologisTab'] ?? 'Status Psikologis' }}'"
                                        x-on:click="activeTab = '{{ $anamnesa['statusPsikologisTab'] ?? 'Status Psikologis' }}'">
                                        {{ $anamnesa['statusPsikologisTab'] ?? 'Status Psikologis' }}
                                    </x-tab>

                                    {{-- BATUK TAB — hidden untuk role Dokter --}}
                                    @unlessrole('Dokter')
                                        <x-tab variant="underline"
                                            active-expr="activeTab === '{{ $anamnesa['batukTab'] ?? 'Screening Batuk' }}'"
                                            x-on:click="activeTab = '{{ $anamnesa['batukTab'] ?? 'Screening Batuk' }}'">
                                            {{ $anamnesa['batukTab'] ?? 'Screening Batuk' }}
                                        </x-tab>
                                    @endunlessrole
                                </div>
                            </x-scrollable-tabs>

                            {{-- TAB CONTENTS --}}
                            <div class="w-full p-4">
                                {{-- PENGKAJIAN PERAWATAN TAB --}}
                                @if (isset($anamnesa['pengkajianPerawatanTab']))
                                    <div class="w-full"
                                        x-show.transition.in.opacity.duration.600="activeTab === '{{ $anamnesa['pengkajianPerawatanTab'] ?? 'Pengkajian' }}'">
                                        @include('pages.transaksi.rj.emr-rj.anamnesa.tabs.pengkajian-perawatan-tab')
                                    </div>
                                @endif

                                {{-- STATUS PSIKOLOGIS TAB --}}
                                @if (isset($anamnesa['statusPsikologisTab']))
                                    <div class="w-full"
                                        x-show.transition.in.opacity.duration.600="activeTab === '{{ $anamnesa['statusPsikologisTab'] ?? 'Status Psikologis' }}'">
                                        @include('pages.transaksi.rj.emr-rj.anamnesa.tabs.status-psikologis-tab')
                                    </div>
                                @endif

                                {{-- BATUK TAB — hidden untuk role Dokter --}}
                                @unlessrole('Dokter')
                                    @if (isset($anamnesa['batukTab']))
                                        <div class="w-full"
                                            x-show.transition.in.opacity.duration.600="activeTab === '{{ $anamnesa['batukTab'] ?? 'Screening Batuk' }}'">
                                            @include('pages.transaksi.rj.emr-rj.anamnesa.tabs.batuk-tab')
                                        </div>
                                    @endif
                                @endunlessrole
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

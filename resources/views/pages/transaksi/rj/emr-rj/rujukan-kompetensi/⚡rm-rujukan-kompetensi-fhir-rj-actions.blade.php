<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\SATUSEHAT\SatuSehatRujukanTrait;
use App\Support\Options\RujukanKompetensiOptions;
use App\Support\RujukanKelompokLayanan;
use App\Support\RujukanKompetensiStatus;

new class extends Component {
    private const SPECIALITY_MANUAL = '__manual__';

    use EmrRJTrait, SatuSehatRujukanTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    // Referensi kunjungan — TIDAK di-bind ke form
    /**
     * IRISAN dokumen: daftar diagnosa + nilai SATUSEHAT/identitas yang dipakai menyusun
     * kiriman FHIR. Dokumen utuh tidak disimpan di properti publik.
     */
    public array $diagnosis = [];
    public array $conditionIds = [];
    public string $encounterId = '';
    public string $regNoPasien = '';
    public string $regName = '';
    public string $drIdPasien = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan + skalar yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->diagnosis = $data['diagnosis'] ?? [];
        $this->conditionIds = $this->conditionIdsDariDokumen($data);
        $this->encounterId = (string) ($data['satusehat']['encounterId'] ?? '');
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        $this->regName = (string) ($data['regName'] ?? '');
        $this->drIdPasien = (string) ($data['drId'] ?? '');
        $this->catatStatusRujukan(
            RujukanKompetensiStatus::rujukanIgdRanapSudahAda($data['rujukanKompetensiFhir'] ?? []),
            RujukanKompetensiStatus::rujukanPoliSudahAda($data['rujukanKompetensi'] ?? []),
        );
    }

    private function conditionIdsDariDokumen(array $data): array
    {
        return array_values(array_filter((array) ($data['satusehat']['conditionIds'] ?? [])));
    }

    /**
     * Condition bisa dikirim dari menu Satu Sehat saat panel ini sedang terbuka. Gagal dibaca =
     * nilai yang ada tetap dipakai; dokumen yang tak terbaca utuh kembali tanpa node satusehat.
     */
    private function segarkanConditionIds(): void
    {
        try {
            $data = $this->findDataRJ($this->rjNo);
            if (isset($data['satusehat'])) {
                $this->conditionIds = $this->conditionIdsDariDokumen($data);
            }
        } catch (\Throwable) {
            // Rujukan tidak boleh tertahan hanya karena baca ulang diagnosa gagal.
        }
    }

    /* ═══════════════════════════════════════
     | SATU JALUR PER KUNJUNGAN — selama rujukan poli RS lain (BPJS) sudah ada di
     | SATUSEHAT, kartu ini disembunyikan & pengiriman ditolak; lihat
     | App\Support\RujukanKompetensiStatus.
    ═══════════════════════════════════════ */
    public bool $rujukanIniSudahAda = false;
    public bool $rujukanLainSudahAda = false;
    public bool $statusRujukanSudahDibaca = false;

    private function catatStatusRujukan(bool $iniAktif, bool $lainAktif): void
    {
        // Status jalur ini berubah (tugas terkirim / dibatalkan) → panel jalur lain di
        // halaman yang sama ikut menyesuaikan tanpa reload.
        if ($this->statusRujukanSudahDibaca && $iniAktif !== $this->rujukanIniSudahAda) {
            $this->dispatch('rujukan-kompetensi.status-berubah', no: (string) $this->rjNo);
        }
        $this->rujukanIniSudahAda = $iniAktif;
        $this->rujukanLainSudahAda = $lainAktif;
        $this->statusRujukanSudahDibaca = true;
    }

    #[On('rujukan-kompetensi.status-berubah')]
    public function onStatusRujukanBerubah(string $no = ''): void
    {
        if ($no === '' || $no !== (string) $this->rjNo) {
            return;
        }
        $data = $this->findDataRJ($this->rjNo);
        if (!empty($data)) {
            $this->muatDariDokumen($data);
        }
    }

    /** Guard server sebelum mengirim — dibaca ulang dari DB, bukan dari state layar. */
    private function tolakBilaAdaRujukanLain(): bool
    {
        $data = $this->findDataRJ($this->rjNo) ?? [];
        if (!RujukanKompetensiStatus::rujukanPoliSudahAda($data['rujukanKompetensi'] ?? [])) {
            return false;
        }
        $this->rujukanLainSudahAda = true;
        $this->dispatch('toast', type: 'error', message: 'Rujukan poli RS lain lewat BPJS sudah terbit di SATUSEHAT untuk kunjungan ini — batalkan dulu di panel itu sebelum merujuk ke IGD/Rawat Inap.');
        return true;
    }

    // State rujukan — dipersist ke node rujukanKompetensi di JSON UGD
    public array $formRujukan = [];

    public string $infoKandidat = '';
    public string $infoKelompokLayanan = '';

    /* ═══════════════════════════════════════
     | MOUNT & DEFAULT
    ═══════════════════════════════════════ */
    public function mount(): void
    {
        $this->formRujukan = $this->defaultFormRujukan();
        if (empty($this->rjNo)) {
            return;
        }

        $data = $this->findDataRJ($this->rjNo);
        if (empty($data)) {
            return;
        }
        $this->muatDariDokumen($data);

        $tersimpan = $data['rujukanKompetensiFhir'] ?? [];
        if (!empty($tersimpan) && is_array($tersimpan)) {
            $this->formRujukan = array_replace($this->defaultFormRujukan(), $tersimpan);
        } else {
            $diagnosisPertama = collect($data['diagnosis'] ?? [])->first();
            $this->formRujukan['kodeDiagnosa'] = $diagnosisPertama['icdX'] ?? ($diagnosisPertama['diagId'] ?? '');
            $this->formRujukan['diagnosaDesc'] = $diagnosisPertama['diagDesc'] ?? '';
        }

        if ($this->checkEmrRJStatus($this->rjNo)) {
            $this->isFormLocked = true;
        }
    }

    /* ═══════════════════════════════════════
     | OPEN / CLOSE MODAL (pola modul-dokumen: kartu ringkas → tombol → x-modal)
     | Nama modal SENGAJA berakhiran -fhir-rj-: panel vclaim RJ berada di tab yang
     | sama dan memakai 'rujukan-kompetensi-rj-', jadi tak boleh bertabrakan.
    ═══════════════════════════════════════ */
    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }

        // Baca ulang saat dibuka: Encounter & IHS pasien/dokter bisa terisi setelah
        // panel pertama kali dirender, jadi prasyarat dinilai dari data terkini.
        $data = $this->findDataRJ($this->rjNo);
        if (empty($data)) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan RJ tidak ditemukan.');
            return;
        }
        $this->muatDariDokumen($data);

        $tersimpan = $data['rujukanKompetensiFhir'] ?? [];
        if (!empty($tersimpan) && is_array($tersimpan)) {
            $this->formRujukan = array_replace($this->defaultFormRujukan(), $tersimpan);
        }

        $this->isFormLocked = $this->checkEmrRJStatus($this->rjNo);

        // Kelompok Layanan wajib: saran dari BPJS dimuat sekali saat belum ada pilihan
        // (diagnosa awal diisi saat mount tanpa melewati setDiagnosaRujukan).
        if (!$this->isFormLocked && empty($this->formRujukan['hasil']['noRujukanSatuSehat']) && blank($this->formRujukan['kelompokLayananKode'] ?? '') && empty($this->formRujukan['kelompokLayananSaran'])) {
            $this->muatSaranKelompokLayanan();
        }

        // Rujukan yang terbit sebelum alamat tujuan ikut disimpan: lengkapi dari
        // Organization SATUSEHAT (di-cache) supaya ringkasan & surat tidak berlubang.
        if (!empty($this->formRujukan['hasil']['noRujukanSatuSehat']) && blank($this->formRujukan['hasil']['tujuanAlamat'] ?? '')) {
            $this->formRujukan['hasil']['tujuanAlamat'] = $this->rujukanAlamatOrganisasi((string) ($this->formRujukan['hasil']['tujuanOrgId'] ?? ''));
        }

        // Jawaban faskes tujuan datang dari sistem RS LAIN — tidak ada pemberitahuan
        // yang mendorong ke kita, jadi status tersimpan bisa basi. Disegarkan sekali
        // saat modal dibuka, HANYA bila memang ada tugas yang masih menggantung:
        // yang sudah accepted/rejected itu final, dan memanggil ulang cuma buang kuota.
        $this->segarkanStatusApprovalBilaMenggantung();

        $this->dispatch('open-modal', name: 'rujukan-kompetensi-fhir-rj-' . $this->rjNo);
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'rujukan-kompetensi-fhir-rj-' . $this->rjNo);
    }

    private function defaultFormRujukan(): array
    {
        return [
            // Tujuan layanan di RS lain: 'igd' | 'ranap' — menentukan use case FHIR
            'jalur' => 'igd',
            'kodeDiagnosa' => '',
            'diagnosaDesc' => '',
            // 5 pertanyaan GAWAT DARURAT Q100 (IGD tidak ada validasi ICD-9/10)
            'kriteriaIgd' => [
                '000001' => false,
                '000002' => false,
                '000003' => false,
                '000004' => false,
                '000005' => false,
            ],
            // Kriteria ranap: tepat satu — 'terapi' | 'tindakan' | 'upaya'
            'kriteriaPilih' => '',
            'kriteriaIcd9' => '',
            'kriteriaIcd9Desc' => '',
            // Hasil Pra Permintaan (ambilKriteria): kriteria DARI SATUSEHAT, sah untuk
            // pasangan jalur|diagnosa di kriteriaDimuatUntuk saja.
            'taskPraPermintaanId' => '',
            'kriteriaDimuatUntuk' => '',
            'kriteriaServer' => [],
            'pertanyaanIgdServer' => [],
            'kodePropinsi' => '35',
            'namaPropinsi' => 'JAWA TIMUR',
            'kodeKabupaten' => '3504',
            'namaKabupaten' => 'KABUPATEN TULUNGAGUNG',
            'deskripsi' => '',
            // clinical-speciality — IGD default L03 Pelayanan Gawat Darurat
            'specialityCode' => 'L03',
            'specialityDisplay' => 'Pelayanan Gawat Darurat',
            // Kelompok Layanan & Jenis Tenaga Kesehatan Pelaksana — variabel
            // playbook v6.0, lihat App\Support\Options\RujukanKompetensiOptions. Kelompok
            // Layanan WAJIB sejak 30/11/26 (saran dari BPJS per diagnosa); performerType opsional.
            'kelompokLayananKode' => '',
            'kelompokLayananSaran' => [],
            'performerTypeKode' => '',
            // Rencana kunjungan di faskes tujuan → ServiceRequest.occurrenceDateTime
            'tglRencanaKunjungan' => now(config('app.timezone'))->format('d/m/Y'),
            'taskKandidatId' => '',
            'kandidatList' => [],
            'kandidatIdx' => null,
            'carePlanId' => '',
            'taskApprovalId' => '',
            // '' = belum dijawab | accepted | rejected
            'statusApproval' => '',
            // Task persetujuan yang ternyata tidak ada di SATUSEHAT (lihat tugasTidakDitemukan())
            'taskIdTidakDitemukan' => '',
            // faskes yang DIKIRIMI tugas rujukan — pembanding saat menerbitkan ServiceRequest
            'approvalOrgId' => '',
            'approvalOrgNama' => '',
            // identifier yang kita kirim — pegangan menelusuri kalau id server tak terbaca
            'identifierTask' => '',
            'identifierCarePlan' => '',
            // Hash isi CarePlan kunjungan ini. Satu kunjungan = SATU CarePlan: saat Task
            // ditolak/dibatalkan lalu dikirim ke faskes lain, carePlanId dipakai lagi
            // selama hash isinya sama (lihat rujukanKirimTugas()).
            'hashIsiCarePlan' => '',
            // orgId faskes yang MENOLAK tugas rujukan kunjungan ini — tak ditawarkan lagi
            'orgIdMenolakList' => [],
            'hasil' => [],
        ];
    }

    /**
     * Tanggal Rujukan untuk DITAMPILKAN, format dd/mm/yyyy.
     *
     * Jalur FHIR tak punya field tglRujukan tersendiri — rujukan terbit pada saat
     * dikirim, jadi tanggalnya diambil dari 'dikirimPada' yang sudah tersimpan
     * (tak ada kunci baru di JSON). Sebelum terkirim: tanggal hari ini, yaitu
     * tanggal yang AKAN menempel di rujukannya.
     */
    public function tanggalRujukanTampil(): string
    {
        $dikirim = trim((string) ($this->formRujukan['hasil']['dikirimPada'] ?? ''));

        if ($dikirim === '') {
            return now(config('app.timezone'))->format('d/m/Y');
        }

        // 'dikirimPada' berbentuk 'd/m/Y H:i:s' — cukup ambil bagian tanggalnya.
        return explode(' ', $dikirim, 2)[0];
    }


    /**
     * Wilayah jejaring rujukan dipilih lewat LOV kabupaten (pola master pasien):
     * satu kali pilih mengisi kabupaten SEKALIGUS propinsinya, jadi pasangan kode
     * tidak mungkin lagi tidak sinkron gara-gara diketik terpisah. Kode di
     * rsmst_kabupatens memang sudah tanpa titik ('3504'/'35'), persis bentuk yang
     * diminta Q101 — tidak perlu dibersihkan lagi.
     */
    #[On('lov.selected.rujukanWilayahRJFhir')]
    public function onLovWilayahSelected(string $target, array $payload): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $kodeKabupaten = trim((string) ($payload['kab_id'] ?? ''));
        $kodePropinsi = trim((string) ($payload['prop_id'] ?? ''));
        if ($kodeKabupaten === '' || $kodePropinsi === '') {
            $this->dispatch('toast', type: 'error', message: 'Data wilayah tidak lengkap.');
            return;
        }

        $this->formRujukan['kodeKabupaten'] = $kodeKabupaten;
        $this->formRujukan['namaKabupaten'] = trim((string) ($payload['kab_name'] ?? ''));
        $this->formRujukan['kodePropinsi'] = $kodePropinsi;
        $this->formRujukan['namaPropinsi'] = trim((string) ($payload['prop_name'] ?? ''));

        // Wilayah ganti = kandidat lama dihitung dari wilayah lama. Membiarkannya
        // tampil justru menyesatkan (pola sama seperti ganti diagnosa/kriteria).
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKandidat = '';
    }

    /**
     * Kode ICD-9-CM kriteria "Tindakan Medis" ikut menentukan kandidat RS, jadi dipilih
     * lewat LOV master (pola panel BPJS), bukan diketik bebas.
     */
    #[On('lov.selected.rujukanTindakanRJFhir')]
    public function onLovTindakanSelected(string $target, array $payload): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $kodeTindakan = trim((string) ($payload['proc_id'] ?? ''));
        if ($kodeTindakan === '') {
            $this->dispatch('toast', type: 'error', message: 'Data tindakan tidak valid.');
            return;
        }

        $this->gantiTindakanRujukan($kodeTindakan, trim((string) ($payload['proc_desc'] ?? '')));
    }

    #[On('lov.cleared.rujukanTindakanRJFhir')]
    public function onLovTindakanCleared(string $target = ''): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->gantiTindakanRujukan('', '');
    }

    /** Tindakan ganti = pencarian kandidat lama memakai tindakan lama (pola sama seperti ganti diagnosa). */
    private function gantiTindakanRujukan(string $kodeTindakan, string $namaTindakan): void
    {
        $this->formRujukan['kriteriaIcd9'] = $kodeTindakan;
        $this->formRujukan['kriteriaIcd9Desc'] = $namaTindakan;
        $this->formRujukan['taskKandidatId'] = '';
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKandidat = '';
    }

    /**
     * Pintasan kode layanan. Mengisi kode DAN namanya sekaligus supaya keduanya
     * tidak pernah berpasangan salah; '' = petugas mau mengetik manual.
     */
    /** Penanda petugas sengaja mengetik kode di luar daftar. */
    public bool $specialityManual = false;

    public function pilihSpeciality(string $kode): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if ($kode === self::SPECIALITY_MANUAL) {
            $this->specialityManual = true;
            return;
        }

        $this->specialityManual = false;

        if ($kode === '') {
            $this->formRujukan['specialityCode'] = '';
            $this->formRujukan['specialityDisplay'] = '';
            return;
        }

        // Kode DAN namanya diisi sepasang supaya tidak pernah berpasangan salah.
        $this->formRujukan['specialityCode'] = $kode;
        $this->formRujukan['specialityDisplay'] = $this->specialityOptions()[$kode] ?? '';
    }

    /**
     * Kotak ketik manual muncul kalau petugas memilihnya, ATAU kalau kode
     * tersimpan memang di luar daftar — katalog SATUSEHAT bisa bertambah tanpa
     * pemberitahuan, jadi record lama tidak boleh jadi tak terbaca hanya karena
     * kodenya tak dikenal.
     */
    public function specialityManualAktif(): bool
    {
        $kode = trim((string) ($this->formRujukan['specialityCode'] ?? ''));

        return $this->specialityManual || ($kode !== '' && !isset($this->specialityOptions()[$kode]));
    }

    public function specialityOptions(): array
    {
        return RujukanKompetensiOptions::CLINICAL_SPECIALITY;
    }

    /** Katalog yang sama, dikelompokkan per kode induk untuk <optgroup> dropdown. */
    public function specialityOptionsBerkelompok(): array
    {
        return RujukanKompetensiOptions::clinicalSpecialityBerkelompok();
    }

    /**
     * Keadaan tiap langkah alur rujukan — DIHITUNG dari data, bukan disimpan.
     * Menyimpan "langkah aktif" sebagai state tersendiri membuat stepper bisa
     * berbohong saat data berubah dari jalur lain (mis. kandidat ter-reset).
     *
     * Dipakai x-stepper supaya hubungan Tugas Rujukan -> Persetujuan -> Rujukan
     * terbaca: dua tombol kirim itu langkah BERBEDA, bukan pilihan.
     */
    public function langkahRujukan(): array
    {
        $sudahKirim = !empty($this->formRujukan['hasil']['noRujukanSatuSehat']);
        // Task persetujuan, bukan CarePlan: CarePlan tetap ada saat Task ditolak/dibatalkan.
        $adaTugas = !empty($this->formRujukan['taskApprovalId']) && !$this->tugasTidakDitemukan();
        $adaKandidat = ($this->formRujukan['kandidatIdx'] ?? null) !== null;
        $statusApproval = (string) ($this->formRujukan['statusApproval'] ?? '');
        $keRanap = ($this->formRujukan['jalur'] ?? 'igd') === 'ranap';

        $kriteriaTerisi = $keRanap
            ? ($this->formRujukan['kriteriaPilih'] !== ''
                && ($this->formRujukan['kriteriaPilih'] !== 'tindakan' || trim((string) $this->formRujukan['kriteriaIcd9']) !== ''))
            : collect($this->formRujukan['kriteriaIgd'] ?? [])->contains(true);
        $dasarTerisi = trim((string) $this->formRujukan['kodeDiagnosa']) !== '' && $kriteriaTerisi;

        $keadaanLangkah = fn(bool $selesai, bool $aktif) => $selesai ? 'done' : ($aktif ? 'current' : 'todo');

        return [
            [
                'n' => 1,
                'title' => 'Diagnosa & Kriteria',
                'hint' => $dasarTerisi ? null : 'wajib diisi',
                'state' => $keadaanLangkah($dasarTerisi, true),
            ],
            [
                'n' => 2,
                'title' => 'Pilih Kandidat',
                'hint' => $adaKandidat ? ($this->formRujukan['kandidatList'][$this->formRujukan['kandidatIdx']]['nama'] ?? null) : null,
                'state' => $keadaanLangkah($adaKandidat, $dasarTerisi),
            ],
            [
                'n' => 3,
                'title' => 'Kirim Tugas Rujukan',
                'hint' => $adaTugas ? 'terkirim' : 'minta kesediaan faskes',
                'state' => $keadaanLangkah($adaTugas, $adaKandidat),
            ],
            [
                'n' => 4,
                'title' => 'Persetujuan Faskes',
                'hint' => match ($statusApproval) {
                    'accepted' => 'diterima',
                    'rejected' => 'ditolak — pilih faskes lain',
                    default => $adaTugas ? 'belum dijawab' : null,
                },
                'state' => $statusApproval === 'rejected'
                    ? 'error'
                    : $keadaanLangkah($statusApproval === 'accepted', $adaTugas),
            ],
            [
                'n' => 5,
                'title' => 'Kirim Rujukan',
                'hint' => $sudahKirim ? 'No. ' . $this->formRujukan['hasil']['noRujukanSatuSehat'] : 'terbit nomor rujukan',
                // Aktif hanya setelah faskes menerima — SATUSEHAT menolak
                // ServiceRequest sebelum Task persetujuan diterima (lihat kirimRujukan).
                'state' => $keadaanLangkah($sudahKirim, $statusApproval === 'accepted'),
            ],
        ];
    }

    /**
     * Opsi terminologi dibaca lewat method komponen, BUKAN RujukanKompetensiOptions:: langsung
     * di template — blok <?php SFC dan template Volt dikompilasi terpisah, jadi
     * `use` di atas tidak menjangkau zona template (skill naming-conventions §2).
     */
    public function kelompokLayananOptions(): array
    {
        return RujukanKompetensiOptions::KELOMPOK_LAYANAN;
    }

    public function performerTypeOptions(): array
    {
        return RujukanKompetensiOptions::PERFORMER_TYPE;
    }

    /* ═══════════════════════════════════════
     | PRASYARAT
    ═══════════════════════════════════════ */
    public function prasyaratKurang(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }
        $kurang = [];
        if (empty(config('satusehat.client_id'))) {
            $kurang[] = 'Credential SATUSEHAT Rujukan (SATUSEHAT_CLIENT_ID) belum diset';
        }
        if (empty(config('satusehat.organization_id'))) {
            $kurang[] = 'SATUSEHAT_ORGANIZATION_ID belum diset';
        }
        if (empty($this->encounterUuid())) {
            $kurang[] = 'Encounter SATUSEHAT RJ belum terkirim (menu Satu Sehat → Encounter)';
        }
        if (empty($this->patientUuid())) {
            $kurang[] = 'IHS Pasien (patient_uuid) kosong di Master Pasien';
        }
        if (empty($this->dokterUuid())) {
            $kurang[] = 'IHS Dokter (dr_uuid) kosong di Master Dokter';
        }
        return $kurang;
    }

    public function encounterUuid(): string
    {
        return $this->encounterId;
    }

    private function patientUuid(): string
    {
        $regNo = $this->regNoPasien;
        return $regNo === '' ? '' : (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    private function dokterUuid(): string
    {
        $drId = $this->drIdPasien;
        return $drId === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_uuid') ?? '');
    }

    private function dokterNama(): string
    {
        $drId = $this->drIdPasien;
        return $drId === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_name') ?? '');
    }

    /* ═══════════════════════════════════════
     | DIAGNOSA
    ═══════════════════════════════════════ */
    public function pilihDiagnosa(int $index): void
    {
        $diagnosa = $this->diagnosis[$index] ?? null;
        if (!$diagnosa) {
            return;
        }
        $this->setDiagnosaRujukan($diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? ''), $diagnosa['diagDesc'] ?? '');
    }

    #[On('lov.selected.rujukanKompetensiDiagnosaRJFhir')]
    public function onLovDiagnosaSelected(string $target, array $payload): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $icdx = $payload['icdx'] ?? ($payload['diag_id'] ?? '');
        if ($icdx === '') {
            $this->dispatch('toast', type: 'error', message: 'Data diagnosa tidak valid.');
            return;
        }
        $this->setDiagnosaRujukan($icdx, $payload['diag_desc'] ?? ($payload['description'] ?? ''));
    }

    private function setDiagnosaRujukan(string $kodeDiagnosa, string $diagnosaDesc): void
    {
        $this->formRujukan['kodeDiagnosa'] = $kodeDiagnosa;
        $this->formRujukan['diagnosaDesc'] = $diagnosaDesc;
        $this->formRujukan['taskKandidatId'] = '';
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKandidat = '';
        $this->kosongkanKriteria();
        $this->muatSaranKelompokLayanan();
    }

    /**
     * Kelompok Layanan WAJIB sejak info checkpoint 30/11/26. Saran diambil dari API
     * Referensi BPJS per diagnosa — ID BPJS diterjemahkan ke kode TK lewat
     * RujukanKompetensiOptions::KODE_SATUSEHAT_DARI_ID_BPJS (penomorannya beda).
     * Satu saran → langsung dipilih; lebih → ditandai di daftar; gagal/kosong →
     * petugas memilih manual dari 24 kelompok Lampiran 4. Pilihan lama yang tak
     * termasuk saran diagnosa baru dilepas, bukan dibiarkan menempel.
     */
    private function muatSaranKelompokLayanan(): void
    {
        $this->formRujukan['kelompokLayananSaran'] = [];
        $this->infoKelompokLayanan = '';

        // Rujukan Gawat Darurat tidak memakai Kelompok Layanan (keputusan user 30/11/26):
        // disembunyikan dan tidak dikirim. Wajib hanya untuk Rawat Jalan & Rawat Inap.
        if (($this->formRujukan['jalur'] ?? '') === 'igd') {
            $this->formRujukan['kelompokLayananKode'] = '';
            return;
        }

        $kodeDiagnosa = trim($this->formRujukan['kodeDiagnosa'] ?? '');
        if (!preg_match('/^[A-Z][0-9]{2}(\.[0-9]{1,2})?$/', $kodeDiagnosa)) {
            $this->formRujukan['kelompokLayananKode'] = '';
            return;
        }

        $saran = RujukanKelompokLayanan::saranKodeSatuSehat($kodeDiagnosa);
        $this->formRujukan['kelompokLayananSaran'] = $saran['kodeList'];
        $this->infoKelompokLayanan = $saran['pesan'];

        if (count($saran['kodeList']) === 1) {
            $this->formRujukan['kelompokLayananKode'] = $saran['kodeList'][0];
        } elseif (!in_array($this->formRujukan['kelompokLayananKode'] ?? '', $saran['kodeList'], true)) {
            $this->formRujukan['kelompokLayananKode'] = '';
        }
    }

    public function muatUlangSaranKelompokLayanan(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $kodeSebelumnya = $this->formRujukan['kelompokLayananKode'] ?? '';
        $this->muatSaranKelompokLayanan();
        if (($this->formRujukan['kelompokLayananKode'] ?? '') !== $kodeSebelumnya) {
            $this->updatedFormRujukanKelompokLayananKode();
        }
    }

    // Kelompok ganti = kandidat lama dihitung dari kelompok lama (pola sama seperti ganti wilayah).
    public function updatedFormRujukanKelompokLayananKode(): void
    {
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKandidat = '';
    }

    // Ganti tujuan IGD↔Ranap → kriteria & kandidat lama tidak berlaku
    public function updatedFormRujukanJalur(): void
    {
        $this->kosongkanKriteria();
        $this->formRujukan['taskKandidatId'] = '';
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKandidat = '';
        if ($this->formRujukan['jalur'] === 'igd') {
            $this->formRujukan['specialityCode'] = 'L03';
            $this->formRujukan['specialityDisplay'] = 'Pelayanan Gawat Darurat';
        } else {
            $this->formRujukan['specialityCode'] = '';
            $this->formRujukan['specialityDisplay'] = '';
        }
        // Kelompok Layanan hanya untuk rujukan Rawat Inap — ganti jalur = muat/kosongkan.
        $this->muatSaranKelompokLayanan();
    }


    /** Kriteria server hanya sah untuk pasangan jalur + diagnosa saat dimuat. */
    private function penandaKriteria(): string
    {
        return ($this->formRujukan['jalur'] ?? '') . '|' . ($this->formRujukan['kodeDiagnosa'] ?? '');
    }

    public function kriteriaSiap(): bool
    {
        $keRanap = ($this->formRujukan['jalur'] ?? '') === 'ranap';

        return filled($this->formRujukan['taskPraPermintaanId'] ?? '')
            && ($this->formRujukan['kriteriaDimuatUntuk'] ?? '') === $this->penandaKriteria()
            && !empty($keRanap ? $this->formRujukan['kriteriaServer'] ?? [] : $this->formRujukan['pertanyaanIgdServer'] ?? []);
    }

    /** Diagnosa/jalur berubah → kriteria (linkId per ICD-10) harus diambil ulang. */
    private function kosongkanKriteria(): void
    {
        $this->formRujukan['taskPraPermintaanId'] = '';
        $this->formRujukan['kriteriaDimuatUntuk'] = '';
        $this->formRujukan['kriteriaServer'] = [];
        $this->formRujukan['pertanyaanIgdServer'] = [];
        $this->formRujukan['kriteriaPilih'] = '';
        $this->formRujukan['kriteriaIcd9'] = '';
        $this->formRujukan['kriteriaIcd9Desc'] = '';
        $this->formRujukan['kriteriaIgd'] = [];
    }

    /* ═══════════════════════════════════════
     | LANGKAH 1a — AMBIL KRITERIA (Task Pra Permintaan)
     | Alur Playbook: diagnosa → Pra Permintaan → SATUSEHAT membalas
     | Questionnaire "Kriteria Rujukan" → petugas memilih dari situ.
     | linkId & teks DINAMIS per ICD-10 — tidak ada daftar tetap di layar.
    ═══════════════════════════════════════ */
    public function ambilKriteria(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $kurang = $this->prasyaratKurang();
        if (!empty($kurang)) {
            $this->dispatch('toast', type: 'error', message: 'Data belum siap: ' . implode('; ', $kurang) . '.');
            return;
        }
        $kodeDiagnosa = trim((string) ($this->formRujukan['kodeDiagnosa'] ?? ''));
        if (!preg_match('/^[A-Z][0-9]{2}(\.[0-9]{1,2})?$/', $kodeDiagnosa)) {
            $this->dispatch('toast', type: 'error', message: 'Pilih diagnosa ICD-10 dulu (contoh N40 atau I61.9).');
            return;
        }
        $keRanap = ($this->formRujukan['jalur'] ?? '') === 'ranap';

        $this->kosongkanKriteria();
        // Identifier WAJIB unik SETIAP POST — termasuk retry
        $praPermintaan = $this->rujukanTaskPraPermintaan([
            'jalur' => $keRanap ? 'ranap' : 'igd',
            'identifier' => (string) Str::uuid(),
            'encounterId' => $this->encounterUuid(),
            'diagnosaKode' => $kodeDiagnosa,
            'diagnosaDesc' => $this->formRujukan['diagnosaDesc'],
        ]);
        if ($praPermintaan['code'] < 200 || $praPermintaan['code'] >= 300) {
            $this->dispatch('toast', type: 'error', message: 'Pra permintaan gagal [' . $praPermintaan['code'] . '] ' . $this->ringkasError($praPermintaan['body']));
            return;
        }
        $praDitolak = $this->rujukanOperationOutcomeGagal($praPermintaan['body']);
        if ($praDitolak !== '') {
            $this->dispatch('toast', type: 'error', message: 'Pra permintaan DITOLAK SATUSEHAT — ' . $praDitolak);
            return;
        }

        if ($keRanap) {
            $kriteriaServer = $this->rujukanKriteriaRanapDariPraPermintaan($praPermintaan['body']);
            if (empty($kriteriaServer)) {
                $this->dispatch('toast', type: 'error', message: 'SATUSEHAT tidak mengirim kriteria ranap untuk diagnosa ' . $kodeDiagnosa . ' — coba kode diagnosa yang lebih rinci.');
                return;
            }
            $this->formRujukan['kriteriaServer'] = $kriteriaServer;
        } else {
            $pertanyaanIgd = $this->rujukanPertanyaanIgdDariPraPermintaan($praPermintaan['body']);
            if (empty($pertanyaanIgd)) {
                $this->dispatch('toast', type: 'error', message: 'SATUSEHAT tidak mengirim pertanyaan gawat darurat untuk diagnosa ' . $kodeDiagnosa . '.');
                return;
            }
            $this->formRujukan['pertanyaanIgdServer'] = $pertanyaanIgd;
            $this->formRujukan['kriteriaIgd'] = array_fill_keys(array_map('strval', array_keys($pertanyaanIgd)), false);
        }

        $this->formRujukan['taskPraPermintaanId'] = (string) ($praPermintaan['body']['id'] ?? '-');
        $this->formRujukan['kriteriaDimuatUntuk'] = $this->penandaKriteria();
        $this->formRujukan['taskKandidatId'] = '';
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKandidat = '';
        $this->simpanDraft();
        $this->dispatch('toast', type: 'success', message: 'Kriteria rujukan diterima dari SATUSEHAT untuk ' . $kodeDiagnosa . '.');
    }

    /* ═══════════════════════════════════════
     | LANGKAH 1b — CARI KANDIDAT (kriteria dari Langkah 1a, tanpa Pra Permintaan ulang)
    ═══════════════════════════════════════ */
    public function cariKandidat(): void
    {
        $this->infoKandidat = '';
        $kurang = $this->prasyaratKurang();
        if (!empty($kurang)) {
            $this->dispatch('toast', type: 'error', message: 'Data belum siap: ' . implode('; ', $kurang) . '.');
            return;
        }
        if (trim($this->formRujukan['kodeDiagnosa'] ?? '') === '') {
            $this->dispatch('toast', type: 'error', message: 'Pilih diagnosa dulu.');
            return;
        }
        $keRanap = $this->formRujukan['jalur'] === 'ranap';
        if (!$this->kriteriaSiap()) {
            $this->dispatch('toast', type: 'error', message: 'Tekan "Ambil Kriteria dari SATUSEHAT" dulu — kriteria berbeda untuk tiap diagnosa.');
            return;
        }
        if ($keRanap) {
            if (!preg_match('/^[A-Z][0-9]{2}(\.[0-9]{1,2})?$/', $this->formRujukan['kodeDiagnosa'] ?? '')) {
                $this->dispatch('toast', type: 'error', message: 'Tujuan ranap: kode diagnosa harus format ICD-10 (contoh N40 atau I61.9).');
                return;
            }
            if (!in_array($this->formRujukan['kriteriaPilih'], ['terapi', 'tindakan', 'upaya'], true)) {
                $this->dispatch('toast', type: 'error', message: 'Tujuan ranap: pilih TEPAT SATU kriteria rujukan dulu.');
                return;
            }
            if ($this->formRujukan['kriteriaPilih'] === 'tindakan' && trim($this->formRujukan['kriteriaIcd9']) === '') {
                $this->dispatch('toast', type: 'error', message: 'Kriteria Tindakan Medis butuh kode ICD-9-CM.');
                return;
            }
        } elseif (!collect($this->formRujukan['kriteriaIgd'])->contains(true)) {
            $this->dispatch('toast', type: 'error', message: 'Centang minimal satu kriteria gawat darurat.');
            return;
        }

        // Kriteria dari Pra Permintaan (ambilKriteria) — sah hanya untuk jalur + diagnosa ini.
        $kriteriaServer = $keRanap ? $this->formRujukan['kriteriaServer'] : [];
        if ($keRanap && !isset($kriteriaServer[$this->formRujukan['kriteriaPilih']])) {
            $this->dispatch('toast', type: 'error', message: 'Kriteria terpilih tidak ada di daftar SATUSEHAT untuk diagnosa ini — Ambil Kriteria ulang.');
            return;
        }

        if ($keRanap && !array_key_exists($this->formRujukan['kelompokLayananKode'] ?? '', RujukanKompetensiOptions::KELOMPOK_LAYANAN)) {
            $this->dispatch('toast', type: 'error', message: 'Kelompok Layanan wajib dipilih untuk rujukan Rawat Inap.');
            return;
        }

        $kandidat = $this->rujukanTaskPencarianKandidat([
            // Gawat Darurat tanpa Kelompok Layanan — kosong = tidak dikirim (lihat trait).
            'kelompokLayananKode' => $keRanap ? $this->formRujukan['kelompokLayananKode'] : '',
            'jalur' => $keRanap ? 'ranap' : 'igd',
            'identifier' => (string) Str::uuid(),
            'encounterId' => $this->encounterUuid(),
            'patientUuid' => $this->patientUuid(),
            'diagnosaKode' => $this->formRujukan['kodeDiagnosa'],
            'diagnosaDesc' => $this->formRujukan['diagnosaDesc'],
            'wilayah' => [
                'kodePropinsi' => $this->formRujukan['kodePropinsi'],
                'namaPropinsi' => $this->formRujukan['namaPropinsi'],
                'kodeKabupaten' => $this->formRujukan['kodeKabupaten'],
                'namaKabupaten' => $this->formRujukan['namaKabupaten'],
            ],
            'kriteriaServer' => $kriteriaServer,
            'pertanyaanIgdServer' => $keRanap ? [] : $this->formRujukan['pertanyaanIgdServer'],
            'kriteria' => $keRanap
                ? [
                    'terapi' => $this->formRujukan['kriteriaPilih'] === 'terapi',
                    'tindakanIcd9' => $this->formRujukan['kriteriaPilih'] === 'tindakan' ? trim($this->formRujukan['kriteriaIcd9']) : '',
                    'upayaDiagnosis' => $this->formRujukan['kriteriaPilih'] === 'upaya',
                ]
                : $this->formRujukan['kriteriaIgd'],
        ]);
        if ($kandidat['code'] < 200 || $kandidat['code'] >= 300) {
            $this->dispatch('toast', type: 'error', message: 'Pencarian kandidat gagal [' . $kandidat['code'] . '] ' . $this->ringkasError($kandidat['body']));
            return;
        }
        // 201 berisi OperationOutcome = DITOLAK, bukan "kandidat belum keluar"
        $kandidatDitolak = $this->rujukanOperationOutcomeGagal($kandidat['body']);
        if ($kandidatDitolak !== '') {
            $this->dispatch('toast', type: 'error', message: 'Pencarian kandidat DITOLAK SATUSEHAT — ' . $kandidatDitolak);
            return;
        }

        $this->formRujukan['taskKandidatId'] = (string) ($kandidat['body']['id'] ?? '');
        $this->formRujukan['kandidatList'] = $this->rujukanParseKandidat($kandidat['body']);
        $this->formRujukan['kandidatIdx'] = null;
        $this->simpanDraft();

        $this->infoKandidat = empty($this->formRujukan['kandidatList']) ? 'Permintaan kandidat terkirim (Task ' . $this->formRujukan['taskKandidatId'] . ') — kandidat belum keluar, klik "Cek Hasil Kandidat" beberapa saat lagi.' : '✓ ' . count($this->formRujukan['kandidatList']) . ' kandidat ditemukan — pilih salah satu.';
    }

    public function cekKandidat(): void
    {
        if (empty($this->formRujukan['taskKandidatId'])) {
            $this->dispatch('toast', type: 'error', message: 'Belum ada Task pencarian kandidat — jalankan Cari Kandidat dulu.');
            return;
        }
        $respon = $this->rujukanGetTask($this->formRujukan['taskKandidatId']);
        if ($respon['code'] < 200 || $respon['code'] >= 300) {
            $this->dispatch('toast', type: 'error', message: 'Cek kandidat gagal [' . $respon['code'] . '] ' . $this->ringkasError($respon['body']));
            return;
        }
        $task = $this->rujukanTaskDariResponse($respon['body']);
        $this->formRujukan['kandidatList'] = $this->rujukanParseKandidat($task);
        $this->simpanDraft();

        $status = (string) ($task['status'] ?? '-');
        $this->infoKandidat = empty($this->formRujukan['kandidatList']) ? "Status Task: {$status} — kandidat belum tersedia, coba cek lagi. (Tanpa kandidat sama sekali = memang tidak ada faskes yang cocok.)" : '✓ ' . count($this->formRujukan['kandidatList']) . " kandidat (status Task: {$status}) — pilih salah satu.";
    }

    // Kirim INDEKS, bukan string (aman dari double-escape argumen)
    public function pilihKandidat(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $kandidat = $this->formRujukan['kandidatList'][$index] ?? null;
        if (!$kandidat) {
            return;
        }

        // Menekan baris yang SUDAH terpilih = membatalkan pilihan. Tanpa ini
        // togglenya cuma bisa menyala dan tak pernah padam — kontrol yang
        // bentuknya menjanjikan dua arah tapi jalannya satu arah.
        if ($this->formRujukan['kandidatIdx'] === $index) {
            $this->formRujukan['kandidatIdx'] = null;
            $this->infoKandidat = '';
            return;
        }

        $this->formRujukan['kandidatIdx'] = $index;
        // Baris "Tujuan: …" dicabut (keputusan user 2026-12-20) — sakelar kandidat terpilih sudah menunjukkannya.
        $this->infoKandidat = '';
    }

    /* ═══════════════════════════════════════
     | LANGKAH 2 — KIRIM TUGAS RUJUKAN (Bundle Task+CarePlan)
    ═══════════════════════════════════════ */
    #[Authorize('rj.emr.kirimRujukanKompetensi')]
    public function kirimTugasRujukan(): void
    {
        if ($this->tolakBilaAdaRujukanLain()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        // PENJAGA 1 — state lokal. Tiap tekan melahirkan Task+CarePlan BARU di
        // faskes tujuan; tak ada yang menyatukannya di sana. Kotak masuk RS tujuan
        // pernah terisi 10 permintaan kembar untuk satu pasien (4 di antaranya
        // dalam menit yang sama) karena tombol ini ditekan berulang saat balasan
        // lambat. Diperiksa SEBELUM kandidat: kalau tugasnya sudah ada, yang perlu
        // dilakukan petugas bukan memilih kandidat.
        if (!empty($this->formRujukan['taskApprovalId'])) {
            $this->dispatch('toast', type: 'error', message: 'Tugas rujukan untuk kunjungan ini sudah ada. Pakai "Kirim Ulang Tugas" kalau mau menggantinya — tugas lama dibatalkan dulu supaya tak menumpuk di faskes tujuan.');
            return;
        }
        if (!empty($this->formRujukan['identifierTask'])) {
            $this->dispatch('toast', type: 'error', message: 'Tugas rujukan sudah terkirim tapi id-nya belum terbaca. Tekan "Pulihkan ID Tugas Rujukan" — JANGAN kirim ulang, tugasnya sudah ada di sana.');
            return;
        }

        $kandidat = $this->formRujukan['kandidatList'][$this->formRujukan['kandidatIdx'] ?? -1] ?? null;
        if (!$kandidat) {
            $this->dispatch('toast', type: 'error', message: 'Pilih kandidat faskes tujuan dulu.');
            return;
        }
        if (in_array((string) $kandidat['orgId'], (array) ($this->formRujukan['orgIdMenolakList'] ?? []), true)) {
            $this->dispatch('toast', type: 'error', message: $kandidat['nama'] . ' sudah MENOLAK tugas rujukan kunjungan ini — pilih kandidat lain.');
            return;
        }

        // PENJAGA 2 — tanya server. State lokal bisa kosong padahal tugasnya sudah
        // ada di sana: draft gagal tersimpan, atau dikirim dari perangkat/petugas
        // lain. Kalau ketemu yang masih hidup, ADOPSI id-nya — jangan buat yang
        // kedua. Ini sekaligus menutup sebab duplikat yang paling sering: id yang
        // gagal terbaca dari balasan bundle kini ditemukan sendiri, tanpa menunggu
        // petugas menekan "Pulihkan ID".
        $tugasLama = $this->rujukanPulihkanTugasTerakhir($this->encounterUuid());
        if (!empty($tugasLama['ditemukan']) && !empty($tugasLama['aktif'])) {
            $this->formRujukan['taskApprovalId'] = $tugasLama['taskId'];
            $this->formRujukan['carePlanId'] = $tugasLama['carePlanId'];
            if ($tugasLama['ownerOrgId'] !== '') {
                $this->formRujukan['approvalOrgId'] = $tugasLama['ownerOrgId'];
            }
            $this->simpanDraft('Adopsi tugas rujukan yang sudah ada (Task ' . $tugasLama['taskId'] . ')');
            $this->dispatch('toast', type: 'warning', message: 'Kunjungan ini SUDAH punya tugas rujukan di SATUSEHAT (Task ' . $tugasLama['taskId'] . ') — id-nya diambil, tidak dibuat yang baru. Tekan Cek Status untuk melihat jawabannya.');
            return;
        }

        $keRanap = $this->formRujukan['jalur'] === 'ranap';
        if ($keRanap && trim($this->formRujukan['specialityCode']) === '') {
            $this->dispatch('toast', type: 'error', message: 'Tujuan ranap: isi kode layanan clinical-speciality dulu (mis. LY133).');
            return;
        }
        $labelJalur = $keRanap ? 'rawat inap' : 'gawat darurat';

        // CarePlan wajib menunjuk Task pencarian kandidat (supportingInfo) — tanpa itu
        // entri Task ditolak walau Bundle berbalas 200.
        if (trim((string) ($this->formRujukan['taskKandidatId'] ?? '')) === '') {
            $this->dispatch('toast', type: 'error', message: 'Task pencarian kandidat tidak tercatat — jalankan Cari Kandidat ulang, lalu pilih kandidatnya.');
            return;
        }

        $identifierTask = (string) Str::uuid();
        $identifierCarePlan = (string) Str::uuid();

        $konteksTugas = [
            'identifierTask' => $identifierTask,
            'identifierCarePlan' => $identifierCarePlan,
            'taskKandidatId' => trim((string) $this->formRujukan['taskKandidatId']),
            'encounterId' => $this->encounterUuid(),
            'patientUuid' => $this->patientUuid(),
            'patientName' => $this->regName,
            'practitionerUuid' => $this->dokterUuid(),
            'practitionerName' => $this->dokterNama(),
            'orgTujuanId' => $kandidat['orgId'],
            'orgTujuanNama' => $kandidat['nama'],
            'jalur' => $keRanap ? 'ranap' : 'igd',
            'deskripsi' => trim($this->formRujukan['deskripsi']) !== '' ? trim($this->formRujukan['deskripsi']) : 'Rujukan ' . $labelJalur . ' — ' . $this->formRujukan['kodeDiagnosa'] . ' ' . $this->formRujukan['diagnosaDesc'],
            'specialityCode' => trim($this->formRujukan['specialityCode']) !== '' ? trim($this->formRujukan['specialityCode']) : 'L03',
            'specialityDisplay' => trim($this->formRujukan['specialityDisplay']) !== '' ? trim($this->formRujukan['specialityDisplay']) : 'Pelayanan Gawat Darurat',
        ];
        $kirim = $this->rujukanKirimTugas($konteksTugas, (string) ($this->formRujukan['carePlanId'] ?? ''), (string) ($this->formRujukan['hashIsiCarePlan'] ?? ''));
        $respon = $kirim['respon'];
        if ($respon['code'] < 200 || $respon['code'] >= 300) {
            $this->dispatch('toast', type: 'error', message: 'Kirim tugas rujukan gagal [' . $respon['code'] . '] ' . $this->ringkasError($respon['body']));
            return;
        }
        // HTTP 200 belum tentu diterima: entri yang ditolak tetap membawa resourceID
        // yang tak pernah tersimpan. Jangan simpan id apa pun — kirim ulang aman.
        $entriGagal = $this->rujukanEntriBundleGagal($respon['body']);
        if ($entriGagal !== '') {
            $this->dispatch('toast', type: 'error', message: 'Kirim tugas rujukan DITOLAK SATUSEHAT — ' . mb_substr($entriGagal, 0, 300));
            return;
        }

        // CarePlan yang sama dipakai: Bundle tanpa entri CarePlan, id-nya tetap.
        $carePlanId = $kirim['carePlanIdTetap'] ?: $this->rujukanIdDariBundleResponse($respon['body'], 'CarePlan');
        $taskId = $this->rujukanIdDariBundleResponse($respon['body'], 'Task');

        $this->formRujukan['carePlanId'] = $carePlanId;
        $this->formRujukan['taskApprovalId'] = $taskId;
        $this->formRujukan['statusApproval'] = '';
        $this->formRujukan['approvalOrgId'] = (string) $kandidat['orgId'];
        $this->formRujukan['approvalOrgNama'] = (string) $kandidat['nama'];
        // Identifier yang KITA kirim disimpan sebagai jejak: kalau id server gagal
        // terbaca, inilah satu-satunya pegangan untuk menelusuri resource-nya.
        $this->formRujukan['identifierTask'] = $identifierTask;
        if ($kirim['carePlanIdTetap'] === '') {
            $this->formRujukan['identifierCarePlan'] = $identifierCarePlan;
        }
        $this->formRujukan['hashIsiCarePlan'] = $kirim['hashIsi'];
        if ($kirim['catatan'] !== '') {
            $this->dispatch('toast', type: 'warning', message: $kirim['catatan']);
        }
        $this->simpanDraft('Kirim tugas rujukan ' . $labelJalur . ' → ' . $kandidat['nama']);

        // Bundle diterima TAPI id-nya tak terbaca: tugas rujukan SUDAH ada di
        // faskes tujuan, jadi jangan bilang sukses (petugas akan lanjut lalu
        // mentok) dan jangan pula suruh kirim ulang (menumpuk duplikat di sana).
        if ($carePlanId === '' || $taskId === '') {
            $this->dispatch('toast', type: 'error', message: 'Tugas rujukan TERKIRIM ke ' . $kandidat['nama'] . ', tapi id CarePlan/Task tidak terbaca dari balasan SATUSEHAT. JANGAN kirim ulang — tekan "Pulihkan ID Tugas Rujukan" untuk mengambilnya kembali.');
            return;
        }

        // Balasan sukses belum tentu tersimpan (01/01/27: id dari balasan kirim ulang
        // tidak ada saat dibatalkan). Baca ulang sebelum bilang terkirim.
        if ($this->rujukanBacaTask($taskId)['tidakAda']) {
            $this->catatTugasTidakDitemukan();
            $this->dispatch('toast', type: 'error', message: 'SATUSEHAT membalas sukses, tapi tugas rujukan ke ' . $kandidat['nama'] . ' belum ditemukan di sana. Tekan Cek Status; bila tetap tidak ada, tekan Kirim Ulang Tugas.');
            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Tugas rujukan terkirim ke ' . $kandidat['nama'] . ' — tunggu RS tujuan MENERIMA (tekan Cek Status), baru Kirim Rujukan.');
    }

    /* ═══════════════════════════════════════
     | LANGKAH 3 — KIRIM RUJUKAN (ServiceRequest)
    ═══════════════════════════════════════ */
    /* ═══════════════════════════════════════
     | STATUS PERSETUJUAN FASKES TUJUAN
     |
     | Tugas rujukan (langkah 1) hanya MENANYAKAN kesediaan; jawabannya tercatat di
     | Task.output faskes tujuan. Nilainya dibaca ULANG dari server, bukan dari state
     | lokal — jawaban datang dari sistem RS lain, jadi state kita selalu bisa basi.
    ═══════════════════════════════════════ */
    private function ambilStatusApproval(): array
    {
        $taskId = trim((string) ($this->formRujukan['taskApprovalId'] ?? ''));
        if ($taskId === '') {
            return ['status' => '', 'terverifikasi' => false, 'tidakAda' => false];
        }

        // Gangguan jaringan JANGAN menghapus keputusan yang sudah diketahui —
        // pakai catatan terakhir, tapi tandai belum terverifikasi.
        $statusTercatat = ['status' => (string) ($this->formRujukan['statusApproval'] ?? ''), 'terverifikasi' => false, 'tidakAda' => false];

        try {
            $taskTerbaca = $this->rujukanBacaTask($taskId);
            if ($taskTerbaca['tidakAda']) {
                return ['status' => '', 'terverifikasi' => false, 'tidakAda' => true];
            }
            if (!$taskTerbaca['task']) {
                return $statusTercatat;
            }

            return ['status' => $this->rujukanKeputusanDariTask($taskTerbaca['task']), 'terverifikasi' => true, 'tidakAda' => false];
        } catch (\Throwable) {
            return $statusTercatat;
        }
    }

    /**
     * Tugas yang tercatat di sini ternyata tidak ada di SATUSEHAT. Yang disimpan
     * id-nya, jadi penanda ini gugur sendiri begitu Task-nya berganti.
     */
    public function tugasTidakDitemukan(): bool
    {
        $taskId = (string) ($this->formRujukan['taskApprovalId'] ?? '');

        return $taskId !== '' && ($this->formRujukan['taskIdTidakDitemukan'] ?? '') === $taskId;
    }

    private function catatTugasTidakDitemukan(): void
    {
        $this->formRujukan['taskIdTidakDitemukan'] = (string) $this->formRujukan['taskApprovalId'];
        $this->formRujukan['statusApproval'] = '';
        $this->simpanDraft('Tugas rujukan tidak ditemukan di SATUSEHAT (Task ' . $this->formRujukan['taskApprovalId'] . ')');
    }

    /**
     * Segarkan jawaban faskes tujuan bila tugas rujukan masih menggantung.
     * Sengaja diam: dipanggil saat membuka modal, jadi kegagalan koneksi tidak
     * boleh menyembur jadi toast — status lama tetap dipakai apa adanya.
     */
    private function segarkanStatusApprovalBilaMenggantung(): void
    {
        if (trim((string) ($this->formRujukan['taskApprovalId'] ?? '')) === '') {
            return;
        }
        if (in_array($this->formRujukan['statusApproval'] ?? '', ['accepted', 'rejected'], true)) {
            return;
        }

        $statusTerbaca = $this->ambilStatusApproval();
        if ($statusTerbaca['tidakAda']) {
            if (!$this->tugasTidakDitemukan()) {
                $this->catatTugasTidakDitemukan();
            }
            return;
        }
        if (!$statusTerbaca['terverifikasi'] || ($statusTerbaca['status'] === '' && !$this->tugasTidakDitemukan())) {
            return;
        }

        $this->formRujukan['taskIdTidakDitemukan'] = '';
        $this->formRujukan['statusApproval'] = $statusTerbaca['status'];
        $this->simpanDraft('Jawaban faskes tujuan: ' . ($statusTerbaca['status'] ?: 'belum dijawab'));
    }

    public function cekStatusApproval(): void
    {
        if (trim((string) ($this->formRujukan['taskApprovalId'] ?? '')) === '') {
            $this->dispatch('toast', type: 'error', message: 'Kirim Tugas Rujukan dulu — belum ada tugas yang bisa dicek.');
            return;
        }

        $this->segarkanConditionIds();

        $statusTerbaca = $this->ambilStatusApproval();
        if ($statusTerbaca['tidakAda']) {
            $this->catatTugasTidakDitemukan();
            $this->dispatch('toast', type: 'error', message: 'Tugas rujukan ini tidak ditemukan di SATUSEHAT, jadi RS tujuan belum menerimanya. Tekan Kirim Ulang Tugas.');
            return;
        }
        if (!$statusTerbaca['terverifikasi']) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membaca status dari SATUSEHAT (gangguan/kuota). Coba lagi nanti.');
            return;
        }

        $this->formRujukan['taskIdTidakDitemukan'] = '';
        $this->formRujukan['statusApproval'] = $statusTerbaca['status'];
        $this->simpanDraft('Cek status persetujuan rujukan: ' . ($statusTerbaca['status'] ?: 'belum dijawab'));

        $this->dispatch('toast', type: $statusTerbaca['status'] === 'rejected' ? 'error' : 'success', message: match ($statusTerbaca['status']) {
            'accepted' => 'Faskes tujuan MENERIMA rujukan — silakan lanjut Kirim Rujukan.',
            'rejected' => 'Faskes tujuan MENOLAK rujukan. Pilih kandidat lain, jangan diteruskan.',
            default => 'Faskes tujuan belum menjawab.',
        });
    }

    /**
     * Ambil kembali id Task/CarePlan tugas rujukan yang sudah telanjur terkirim.
     * Alternatif dari mengirim ulang, yang akan menumpuk duplikat di faskes tujuan.
     */
    public function pulihkanTugasRujukan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if (!empty($this->formRujukan['carePlanId']) && !empty($this->formRujukan['taskApprovalId'])) {
            $this->dispatch('toast', type: 'success', message: 'Id tugas rujukan sudah lengkap, tidak perlu dipulihkan.');
            return;
        }

        $tugasDitemukan = $this->rujukanPulihkanTugasTerakhir($this->encounterUuid());
        if (!$tugasDitemukan['ditemukan']) {
            $this->dispatch('toast', type: 'error', message: 'Tugas rujukan tidak ditemukan di SATUSEHAT (bisa jadi gangguan koneksi). Coba lagi nanti — jangan kirim ulang dulu.');
            return;
        }
        if ($tugasDitemukan['carePlanId'] === '' || $tugasDitemukan['taskId'] === '') {
            $this->dispatch('toast', type: 'error', message: 'Task ditemukan tapi CarePlan-nya tidak terbaca — laporkan Task ' . $tugasDitemukan['taskId'] . ' ke tim SATUSEHAT.');
            return;
        }

        $this->formRujukan['taskApprovalId'] = $tugasDitemukan['taskId'];
        $this->formRujukan['carePlanId'] = $tugasDitemukan['carePlanId'];
        if ($tugasDitemukan['ownerOrgId'] !== '') {
            $this->formRujukan['approvalOrgId'] = $tugasDitemukan['ownerOrgId'];
        }
        $this->simpanDraft('Pulihkan id tugas rujukan (Task ' . $tugasDitemukan['taskId'] . ')');
        $this->dispatch('toast', type: 'success', message: 'Id tugas rujukan dipulihkan — silakan lanjut Kirim Rujukan.');
    }

    private function lepasTugasDitolak(): void
    {
        $taskLama = (string) $this->formRujukan['taskApprovalId'];
        $orgIdMenolakList = (array) ($this->formRujukan['orgIdMenolakList'] ?? []);
        if (($this->formRujukan['approvalOrgId'] ?? '') !== '' && !in_array($this->formRujukan['approvalOrgId'], $orgIdMenolakList, true)) {
            $orgIdMenolakList[] = (string) $this->formRujukan['approvalOrgId'];
        }
        $this->formRujukan['orgIdMenolakList'] = $orgIdMenolakList;
        // Hanya Task yang dilepas — CarePlan kunjungan ini tetap, dipakai Task berikutnya.
        $this->formRujukan['taskApprovalId'] = '';
        $this->formRujukan['identifierTask'] = '';
        $this->formRujukan['statusApproval'] = '';
        $this->formRujukan['approvalOrgId'] = '';
        $this->formRujukan['approvalOrgNama'] = '';
        $this->simpanDraft('Lepas tugas rujukan yang ditolak (Task ' . $taskLama . ')');
    }

    /**
     * Kirim ULANG tugas rujukan: batalkan yang sekarang dulu, baru kirim baru.
     *
     * Menggantikan penekanan berulang tombol Kirim Tugas Rujukan, yang dulu
     * menumpuk tugas kembar di kotak masuk faskes tujuan. Kalau pembatalan gagal,
     * pengiriman TIDAK dilanjutkan — lebih baik petugas mencoba lagi daripada
     * meninggalkan dua tugas hidup untuk satu kunjungan.
     */
    #[Authorize('rj.emr.kirimRujukanKompetensi')]
    public function kirimUlangTugasRujukan(): void
    {
        // Membatalkan tugas lama dulu → butuh hak batalkan juga.
        abort_unless((bool) auth()->user()?->can('rj.emr.batalkanRujukanKompetensi'), 403);
        if ($this->tolakBilaAdaRujukanLain()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if (empty($this->formRujukan['taskApprovalId'])) {
            $this->kirimTugasRujukan();
            return;
        }

        // Tugas yang DITOLAK sudah final di SATUSEHAT (completed + output rejected):
        // tidak dibatalkan, cukup dilepas, lalu kirim ke faskes lain.
        $persetujuan = $this->ambilStatusApproval();
        if ($persetujuan['status'] === 'rejected') {
            $this->lepasTugasDitolak();
            $this->kirimTugasRujukan();
            return;
        }

        $this->batalkanTugas();

        // batalkanTugas() mengosongkan taskApprovalId hanya bila server menerima
        // pembatalannya; masih terisi = gagal, dan toast-nya sudah keluar dari sana.
        if (!empty($this->formRujukan['taskApprovalId'])) {
            return;
        }

        $this->kirimTugasRujukan();
    }

    #[Authorize('rj.emr.kirimRujukanKompetensi')]
    public function kirimRujukan(): void
    {
        if ($this->tolakBilaAdaRujukanLain()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        // Dua sebab yang dulu digabung jadi satu pesan "Kirim Tugas Rujukan dulu",
        // padahal obatnya beda: kandidat belum dipilih vs tugas rujukan belum dikirim.
        // Petugas jadi bolak-balik ditolak dua tombol yang saling menunjuk.
        $kandidat = $this->formRujukan['kandidatList'][$this->formRujukan['kandidatIdx'] ?? -1] ?? null;
        if (!$kandidat) {
            $this->dispatch('toast', type: 'error', message: 'Pilih kandidat faskes tujuan dulu (cari kandidat di Langkah 2).');
            return;
        }
        // CarePlan bisa tetap ada setelah Task ditolak/dibatalkan — yang menentukan
        // boleh-tidaknya menerbitkan rujukan adalah Task persetujuan yang hidup.
        if (empty($this->formRujukan['carePlanId']) || empty($this->formRujukan['taskApprovalId'])) {
            $this->dispatch('toast', type: 'error', message: 'Kirim Tugas Rujukan dulu (butuh Task persetujuan + CarePlan sebagai basedOn).');
            return;
        }
        if (trim((string) ($this->formRujukan['taskKandidatId'] ?? '')) === '') {
            $this->dispatch('toast', type: 'error', message: 'Task pencarian kandidat tidak tercatat (wajib di supportingInfo) — jalankan Cari Kandidat ulang lalu Kirim Ulang Tugas.');
            return;
        }

        // Tugas rujukan terkirim ke SATU faskes (Task.owner). Menerbitkan
        // ServiceRequest dengan performer faskes LAIN membuat rujukan menggantung:
        // yang diminta persetujuan A, yang dirujuk B. Bisa terjadi kalau kandidat
        // dicari ulang (mis. setelah ganti wilayah) lalu dipilih faskes berbeda.
        $orgTugas = trim((string) ($this->formRujukan['approvalOrgId'] ?? ''));
        if ($orgTugas !== '' && $orgTugas !== trim((string) $kandidat['orgId'])) {
            $this->dispatch('toast', type: 'error', message: 'Tugas rujukan tadi dikirim ke ' . ($this->formRujukan['approvalOrgNama'] ?: $orgTugas) . ', tapi kandidat yang dipilih sekarang ' . $kandidat['nama'] . '. Kirim Tugas Rujukan ulang ke faskes yang dipilih.');
            return;
        }

        // Penjagaan persetujuan: menolak = final, tidak boleh diterbitkan rujukannya.
        // Belum dijawab JUGA diblokir sejak 22/09/26: SATUSEHAT sendiri menolak
        // ServiceRequest (422 "belum ada Task referral-approval-request yang
        // diterima faskes tersebut"). Hanya status yang tak terverifikasi (gangguan
        // koneksi) yang dibiarkan lewat — biar server yang memutuskan.
        $persetujuan = $this->ambilStatusApproval();
        if ($persetujuan['tidakAda']) {
            $this->catatTugasTidakDitemukan();
            $this->dispatch('toast', type: 'error', message: 'Rujukan belum dikirim: tugas rujukannya tidak ditemukan di SATUSEHAT. Tekan Kirim Ulang Tugas, tunggu RS tujuan menerima, baru Kirim Rujukan.');
            return;
        }
        $this->formRujukan['statusApproval'] = $persetujuan['status'];
        if ($persetujuan['status'] === 'rejected') {
            $this->dispatch('toast', type: 'error', message: 'Faskes tujuan MENOLAK tugas rujukan ini — rujukan tidak boleh diterbitkan. Pilih kandidat lain lalu kirim tugas rujukan ulang.');
            return;
        }
        if ($persetujuan['status'] !== 'accepted' && $persetujuan['terverifikasi']) {
            $this->dispatch('toast', type: 'error', message: 'Faskes tujuan BELUM menyetujui tugas rujukan — SATUSEHAT baru menerbitkan rujukan setelah RS tujuan menerima. Tekan Cek Status berkala.');
            return;
        }
        if ($persetujuan['status'] !== 'accepted') {
            $this->dispatch('toast', type: 'warning', message: 'Perhatian: status persetujuan tidak terverifikasi (gangguan koneksi) — dicoba kirim, SATUSEHAT yang memutuskan.');
        }

        $this->segarkanConditionIds();
        // Disalin: simpanDraft() di bawah memuat ulang dokumen.
        $conditionIdsDikirim = $this->conditionIds;

        $keRanap = $this->formRujukan['jalur'] === 'ranap';
        $respon = $this->rujukanServiceRequest([
            'occurrenceDateTime' => $this->rujukanTanggalRencanaIso($this->formRujukan['tglRencanaKunjungan']) ?: null,
            'performerTypeKode' => $this->formRujukan['performerTypeKode'],
            'conditionIds' => $conditionIdsDikirim,

            'identifier' => (string) Str::uuid(),
            'carePlanId' => $this->formRujukan['carePlanId'],
            'jalur' => $keRanap ? 'ranap' : 'igd',
            'deskripsi' => trim($this->formRujukan['deskripsi']) !== '' ? trim($this->formRujukan['deskripsi']) : 'Rujukan ' . ($keRanap ? 'rawat inap' : 'gawat darurat') . ' — ' . $this->formRujukan['kodeDiagnosa'],
            'patientUuid' => $this->patientUuid(),
            'encounterId' => $this->encounterUuid(),
            'orgTujuanId' => $kandidat['orgId'],
            'orgTujuanNama' => $kandidat['nama'],
            'taskApprovalId' => $this->formRujukan['taskApprovalId'],
            'taskKandidatId' => trim((string) ($this->formRujukan['taskKandidatId'] ?? '')),
        ]);
        if ($respon['code'] < 200 || $respon['code'] >= 300) {
            $this->dispatch('toast', type: 'error', message: 'Kirim rujukan gagal [' . $respon['code'] . '] ' . $this->ringkasError($respon['body']));
            return;
        }
        // Balasan 201 bisa berupa Bundle yang entrinya DITOLAK — itu penolakan
        // validasi, bukan "nomor tak terbit"; tampilkan alasan aslinya.
        $entriGagal = $this->rujukanEntriBundleGagal($respon['body']);
        if ($entriGagal !== '') {
            $this->dispatch('toast', type: 'error', message: 'Kirim rujukan DITOLAK SATUSEHAT — ' . mb_substr($entriGagal, 0, 300));
            return;
        }

        $nomor = $this->rujukanNomorDariServiceRequest($respon['body']);
        if ($nomor === '') {
            $this->dispatch('toast', type: 'error', message: 'ServiceRequest terbentuk tapi nomor Rujukan SATUSEHAT tidak terbit — gangguan pusat yang dikenal; coba kirim ulang nanti. Data TIDAK disimpan sebagai sukses.');
            return;
        }

        $this->formRujukan['hasil'] = [
            'serviceRequestId' => (string) ($respon['body']['id'] ?? ''),
            'noRujukanSatuSehat' => $nomor,
            'tujuanNama' => $kandidat['nama'],
            'tujuanOrgId' => $kandidat['orgId'],
            'tujuanAlamat' => $this->rujukanAlamatOrganisasi($kandidat['orgId']),
            'dikirimOleh' => auth()->user()->name ?? 'Sirus',
            'dikirimPada' => now(config('app.timezone'))->format('d/m/Y H:i:s'),
        ];
        $this->simpanDraft('Kirim Rujukan Kompetensi ' . ($keRanap ? 'ranap' : 'IGD') . ' → ' . $kandidat['nama'] . ' (No SS ' . $nomor . ')');
        $this->dispatch('toast', type: 'success', message: 'Rujukan ' . ($keRanap ? 'ranap' : 'IGD') . ' terkirim. No SATUSEHAT ' . $nomor);
        if ($conditionIdsDikirim === []) {
            $this->dispatch('toast', type: 'warning', message: 'Rujukan terkirim tanpa diagnosa, karena Condition belum dikirim ke SATUSEHAT.');
        }
    }

    /* ═══════════════════════════════════════
     | BATAL TUGAS RUJUKAN
    ═══════════════════════════════════════ */
    #[Authorize('rj.emr.batalkanRujukanKompetensi')]
    public function batalkanTugas(): void
    {
        if (empty($this->formRujukan['taskApprovalId']) || $this->isFormLocked) {
            return;
        }
        $respon = $this->rujukanTaskCancel($this->formRujukan['taskApprovalId']);
        // Task tak pernah tersimpan di SATUSEHAT (404, atau 400 RuleNumber 20007). Tak ada
        // yang perlu dibatalkan; id-nya dibersihkan supaya Kirim Ulang tidak macet.
        $taskTakAda = $this->rujukanTaskTidakAda($respon, (string) $this->formRujukan['taskApprovalId']);
        if (!$taskTakAda && ($respon['code'] < 200 || $respon['code'] >= 300)) {
            $this->dispatch('toast', type: 'error', message: 'Batal gagal [' . $respon['code'] . '] ' . $this->ringkasError($respon['body']));
            return;
        }
        // HTTP 200 berisi OperationOutcome = FHIR sudah membatalkan, tapi penerusan ke
        // SISRUTE ditolak (terbukti 23/09/26: 'sisrute_operation=send_task sisrute_status=409').
        // Task di kotak masuk RS tujuan bisa masih 'requested' — petugas wajib diberi tahu.
        $sisruteMenolak = $taskTakAda ? '' : $this->rujukanOperationOutcomeGagal($respon['body']);
        $taskLama = $this->formRujukan['taskApprovalId'];
        $this->formRujukan['taskApprovalId'] = '';
        // CarePlan TETAP (satu kunjungan = satu CarePlan) — kecuali sudah melahirkan
        // ServiceRequest: satu CarePlan hanya untuk satu ServiceRequest, jadi yang
        // sudah terpakai tidak boleh ditunjuk Task berikutnya. Begitu juga bila Task-nya
        // tak pernah tersimpan: CarePlan-nya diragukan, kirim ulang memakai yang baru.
        if ($taskTakAda || !empty($this->formRujukan['hasil']['serviceRequestId'])) {
            $this->formRujukan['carePlanId'] = '';
            $this->formRujukan['identifierCarePlan'] = '';
            $this->formRujukan['hashIsiCarePlan'] = '';
        }
        // Identifier Task ikut dibersihkan: ia jejak untuk memulihkan id tugas yang
        // MASIH hidup. Tugas ini baru saja dibatalkan, jadi membiarkannya membuat
        // kotak peringatan "Pulihkan ID" muncul untuk tugas yang sudah mati — dan
        // penjaga di kirimTugasRujukan() ikut menghalangi pengiriman berikutnya.
        $this->formRujukan['identifierTask'] = '';
        $this->formRujukan['statusApproval'] = '';
        $this->formRujukan['approvalOrgId'] = '';
        $this->formRujukan['approvalOrgNama'] = '';
        $this->formRujukan['hasil'] = [];
        $this->simpanDraft('Batalkan tugas rujukan IGD (Task ' . $taskLama . ')');
        if ($sisruteMenolak !== '') {
            $this->dispatch('toast', type: 'warning', message: 'Tugas dibatalkan di SATUSEHAT, tapi belum sampai ke SISRUTE (' . $sisruteMenolak . '). Di kotak masuk RS tujuan tugas ini bisa masih tampil menunggu — kabari RS tujuan bahwa tugas sudah dibatalkan.');
            return;
        }
        $this->dispatch('toast', type: 'success', message: $taskTakAda ? 'Task lama tidak pernah tersimpan di SATUSEHAT — id-nya dibersihkan.' : 'Tugas rujukan dibatalkan.');
    }

    /* ═══════════════════════════════════════
     | PERSIST & ERROR
    ═══════════════════════════════════════ */
    private function simpanDraft(?string $catatanAudit = null): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        try {
            DB::transaction(function () use ($catatanAudit) {
                $this->lockRJRow($this->rjNo);
                $data = $this->findDataRJ($this->rjNo) ?? [];
                if (empty($data)) {
                    return;
                }
                $data['rujukanKompetensiFhir'] = $this->formRujukan;
                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);
                if ($catatanAudit) {
                    $this->appendAdminLogRJ((int) $this->rjNo, $catatanAudit, 'MR');
                }
            });
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan state rujukan: ' . $e->getMessage());
        }
    }

    private function ringkasError($body): string
    {
        $teks = is_array($body) ? implode(' | ', collect($body['issue'] ?? [])->map(fn($issue) => $issue['diagnostics'] ?? ($issue['details']['text'] ?? ''))->filter()->take(2)->all()) ?: json_encode($body) : (string) $body;
        $teks = mb_substr($teks, 0, 300);
        $teksKecil = strtolower($teks);
        $hint = match (true) {
            str_contains($teksKecil, 'duplicate') => ' — identifier pernah dipakai; sistem sudah generate baru, coba klik ulang.',
            str_contains($teksKecil, 'tidak ditemukan') && str_contains($teksKecil, 'org') => ' — org belum terdaftar untuk uji rujukan; minta credential khusus ke tim SATUSEHAT.',
            str_contains($teksKecil, 'rate limit') || str_contains($teksKecil, 'quota') => ' — kuota API staging habis; hemat panggilan / lapor admin.',
            str_contains($teksKecil, 'gagal') && str_contains($teksKecil, 'koneksi') => ' — jaringan/gangguan pusat; data isian tersimpan, coba lagi nanti.',
            default => '',
        };
        return $teks . $hint;
    }
    /**
     * Cetak Surat Pengantar Rujukan + Resume Klinis Pasien Rujukan.
     *
     * Format ditetapkan Kemkes 27/08/2026 (calon Kepmenkes) dan berlaku untuk SEMUA
     * rujukan. Isinya dirakit komponen headless bersama supaya keenam panel memakai
     * satu cetakan yang sama.
     */
    public function cetakSuratRujukan(): void
    {
        $this->dispatch('cetak-surat-rujukan.open',
            jalur: 'rj',
            noKunjungan: (string) $this->rjNo,
            node: 'rujukanKompetensiFhir');
    }
};
?>

<div>
    {{-- ══ KARTU RINGKAS (inline di tab Tindak Lanjut) ══ --}}
    @php $sudahTerkirim = !empty($formRujukan['hasil']['noRujukanSatuSehat']); @endphp

    @if ($rujukanLainSudahAda && !$rujukanIniSudahAda)
        {{-- Satu jalur per kunjungan: rujukan poli RS lain (BPJS) sudah ada di SATUSEHAT → kartu FHIR
             disembunyikan tanpa keterangan (keputusan user 2026-12-20). --}}
    @else

    {{-- Bingkai x-border-form (judul hijau kapital) — sama dengan bingkai lain di Tindak Lanjut
         (mis. Kondisi Saat Keluar). Kolomnya sempit, jadi isi bertumpuk, bukan kartu lebar. --}}
    <x-border-form :title="__('Rujukan IGD/Ranap RS Lain (SATUSEHAT)')" padding="p-3">
        <div class="space-y-2">
            <p class="text-sm text-body dark:text-gray-300">Rujukan ke IGD / rawat inap RS lain, langsung ke SATUSEHAT.</p>
            @if ($sudahTerkirim)
        <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-body dark:text-gray-300">
            <span>No. Rujukan SATUSEHAT: <strong class="text-ink dark:text-gray-200">{{ $formRujukan['hasil']['noRujukanSatuSehat'] }}</strong></span>
            <span>ServiceRequest: <strong class="text-ink dark:text-gray-200">{{ $formRujukan['hasil']['serviceRequestId'] ?? '-' }}</strong></span>
        </div>
            @endif
            <div class="flex flex-wrap items-center justify-between gap-2">
                @if ($sudahTerkirim)
                    <x-badge variant="success">Terkirim</x-badge>
                @else
                    <x-badge variant="warning">Belum dikirim</x-badge>
                @endif
                <x-primary-button type="button" wire:click="openModal" wire:loading.attr="disabled"
                    wire:target="openModal" :disabled="!$rjNo" class="gap-2">
                    <span wire:loading.remove wire:target="openModal" class="flex items-center gap-1.5">
                        <x-ikon nama="dokumen" /> {{ $sudahTerkirim ? 'Lihat Rujukan' : 'Buat Rujukan' }}
                    </span>
                    <span wire:loading wire:target="openModal" class="flex items-center gap-1.5">
                        <x-loading class="w-4 h-4" /> Memuat...
                    </span>
                </x-primary-button>
            </div>
        </div>
    </x-border-form>
    @endif

    {{-- ══ MODAL FORMULIR ══ --}}
    <x-modal name="rujukan-kompetensi-fhir-rj-{{ $rjNo }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full">

            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Rujukan Berbasis Kompetensi" ikon="M8.25 15L12 18.75 15.75 15m-7.5-6L12 5.25 15.75 9" jalur="RJ">
                Rawat Jalan → IGD/Ranap RS lain · langsung ke SATUSEHAT (FHIR), tanpa rujukan BPJS
                <x-slot:badge>
                    @if ($sudahTerkirim)
                        <x-badge variant="success">Terkirim</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN --}}
            <div class="px-6 pt-3">
                <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                    wire:key="rujukan-kompetensi-fhir-rj-display-pasien-{{ $rjNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

    @php $prasyaratKurang = $this->prasyaratKurang(); @endphp

    @if (!empty($formRujukan['hasil']['noRujukanSatuSehat']))
        {{-- Tema bingkai standar (x-border-form): canvas + border hairline + judul hijau brand --}}
        <x-border-form class="text-sm">
            <div class="space-y-3">
            {{-- Judul + aksi sebaris: Cetak (Surat Pengantar + Resume Klinis, wajib untuk SEMUA rujukan;
                 komponen cetaknya headless di halaman EMR) langsung terlihat tanpa scroll. --}}
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="flex items-center gap-2 ds-form-title"><x-badge variant="success">Terkirim</x-badge>Rujukan IGD sudah terkirim</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-cetak-button wire:click="cetakSuratRujukan" label="Cetak Surat Rujukan" />
                </div>
            </div>
            <x-rujukan-kompetensi.ringkasan-terkirim :form="$formRujukan" jalur="fhir" :tanggalRujukan="$this->tanggalRujukanTampil()" :encounterId="$this->encounterUuid()" />
            </div>
        </x-border-form>
    @else

    {{-- Panduan & penanda langkah dicabut (keputusan user 2026-12-20) — hanya prasyarat yang kurang. --}}
        @if (!empty($prasyaratKurang) && empty($formRujukan['hasil']['noRujukanSatuSehat']))
            <div x-data="{ buka: false }"
                class="mb-3 overflow-hidden text-sm border border-red-200 rounded-lg bg-red-50 dark:bg-red-950 dark:border-red-900">
                <button type="button" x-on:click="buka = !buka"
                    class="flex items-center justify-between w-full gap-2 px-3 py-2 font-semibold text-left text-red-800 dark:text-red-200">
                    <span>Belum bisa <em>mengirim</em> rujukan — {{ count($prasyaratKurang) }} hal perlu dilengkapi</span>
                    <svg class="w-4 h-4 transition-transform shrink-0" x-bind:class="buka && 'rotate-180'"
                        fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                    </svg>
                </button>
                <ul x-show="buka" x-cloak class="px-3 pb-3 ml-4 list-disc text-red-800 dark:text-red-200">
                    @foreach ($prasyaratKurang as $itemKurang)
                        <li>{{ $itemKurang }}</li>
                    @endforeach
                </ul>
            </div>
        @endif


            {{-- Dua kelompok langkah disandingkan: layar modal cukup lebar, dan
         petugas perlu melihat kandidat terpilih (kiri) sambil mengisi
         tugas rujukan (kanan). Menumpuk ke bawah di layar sempit. --}}
    {{-- Tiga kolom seperti panel BPJS: diagnosa & kriteria | kandidat faskes (tengah) | tugas rujukan & kirim.
         Menumpuk di layar < 1280px. --}}
    <div class="grid items-start grid-cols-1 gap-4 xl:grid-cols-3">
    {{-- LANGKAH 1 — DIAGNOSA & KRITERIA --}}
            <div class="p-3 space-y-3 bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
                <p class="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200"><x-step-number :n="1" /><span>Diagnosa &amp; Kriteria</span></p>

                {{-- Tujuan layanan di RS lain — menentukan use case FHIR --}}
                <div class="space-y-1">
                    <p class="text-sm text-body dark:text-gray-300">Kebutuhan pasien di RS tujuan:</p>
                    <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
                        <x-radio-button label="IGD (gawat darurat)" value="igd" name="jalurRujukanRjFhir-{{ $rjNo }}"
                            wire:model.live="formRujukan.jalur" :disabled="$isFormLocked" />
                        <x-radio-button label="Rawat Inap" value="ranap" name="jalurRujukanRjFhir-{{ $rjNo }}"
                            wire:model.live="formRujukan.jalur" :disabled="$isFormLocked" />
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    @forelse ($diagnosis as $indexDiagnosa => $diagnosa)
                        @php $kodeIni = $diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? ''); @endphp
                        <button type="button" wire:click="pilihDiagnosa({{ $indexDiagnosa }})" @disabled($isFormLocked)
                            class="px-2 py-1 text-xs rounded-lg border {{ $formRujukan['kodeDiagnosa'] === $kodeIni ? 'bg-rose-600 text-white border-transparent' : 'bg-canvas text-gray-700 border-hairline dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600' }}">
                            {{ $kodeIni }} {{ \Illuminate\Support\Str::limit($diagnosa['diagDesc'] ?? '', 28) }}
                        </button>
                    @empty
                        <p class="text-sm text-body dark:text-gray-300">Belum ada diagnosa EMR.</p>
                    @endforelse
                </div>

                <div class="max-w-md">
                    <livewire:lov.diagnosa.lov-diagnosa label="Cari Diagnosa Rujukan (ICD-10)" :blockHeader="false"
                        target="rujukanKompetensiDiagnosaRJFhir"
                        :initialDiagnosaId="$formRujukan['kodeDiagnosa'] ?: null" :disabled="$isFormLocked"
                        wire:key="lov-diagnosa-rujukan-kompetensi-rj-fhir-{{ $rjNo }}" />
                    <p class="mt-1 text-sm text-body dark:text-gray-300">Dipakai mencari kandidat RS. @if (filled($formRujukan['kodeDiagnosa'] ?? ''))<span class="font-mono font-semibold text-ink dark:text-gray-200">Kode terkirim: {{ $formRujukan['kodeDiagnosa'] }}</span>@endif</p>
                </div>

                {{-- Kelompok Layanan — WAJIB sejak info checkpoint 30/11/26. Menyaring kandidat
                     ke faskes yang melayani kelompok ini. Saran dari API Referensi BPJS per
                     diagnosa; pilihan tetap 24 kelompok Lampiran 4. Urutan sama dengan panel BPJS:
                     tepat di bawah Diagnosa. Rujukan Gawat Darurat tidak memakainya (keputusan user 30/11/26) → disembunyikan. --}}
                @if (($formRujukan['jalur'] ?? '') !== 'igd')
                <div>
                    <x-input-label value="Kelompok Layanan" :required="true" class="mb-1" />
                    <x-select-input wire:model.live="formRujukan.kelompokLayananKode" :disabled="$isFormLocked" class="w-full">
                        <option value="">— pilih kelompok layanan —</option>
                        @foreach ($this->kelompokLayananOptions() as $kodeKelompok => $namaKelompok)
                            <option value="{{ $kodeKelompok }}">{{ $namaKelompok }}{{ in_array($kodeKelompok, $formRujukan['kelompokLayananSaran'] ?? [], true) ? ' — sesuai diagnosa' : '' }}</option>
                        @endforeach
                    </x-select-input>
                    @if (!empty($formRujukan['kelompokLayananSaran']))
                        <p class="mt-1 text-sm text-body dark:text-gray-300">"Sesuai diagnosa" = pemetaan BPJS untuk {{ $formRujukan['kodeDiagnosa'] }}.</p>
                    @endif
                    @if ($infoKelompokLayanan !== '')
                        <p class="mt-1 text-sm text-amber-700 dark:text-amber-400">{{ $infoKelompokLayanan }}</p>
                    @endif
                    @if (!$isFormLocked && filled($formRujukan['kodeDiagnosa'] ?? ''))
                        <x-secondary-button type="button" wire:click="muatUlangSaranKelompokLayanan" wire:loading.attr="disabled"
                            wire:target="muatUlangSaranKelompokLayanan" class="mt-1">
                            <x-ikon nama="muat-ulang" /> Muat Ulang Saran dari BPJS
                        </x-secondary-button>
                    @endif
                </div>
                @endif

                {{-- Kriteria DARI SATUSEHAT (Pra Permintaan): linkId & teks per diagnosa.
                     Tidak ada daftar tetap — sebelum diambil, pilihan kriteria belum tampil. --}}
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-secondary-button type="button" wire:click="ambilKriteria" wire:loading.attr="disabled"
                            wire:target="ambilKriteria" :disabled="$isFormLocked">
                            <span wire:loading.remove wire:target="ambilKriteria" class="inline-flex items-center gap-2"><x-ikon nama="muat-ulang" />{{ $this->kriteriaSiap() ? 'Muat Ulang Kriteria' : 'Ambil Kriteria dari SATUSEHAT' }}</span>
                            <span wire:loading wire:target="ambilKriteria" class="inline-flex items-center gap-1"><x-loading /> Meminta kriteria...</span>
                        </x-secondary-button>
                        @if (!$this->kriteriaSiap())
                            <span class="px-2 py-0.5 text-xs text-amber-800 bg-amber-100 rounded-full dark:bg-amber-900 dark:text-amber-200">⚠ Belum dimuat</span>
                        @endif
                    </div>

                    @if (!$this->kriteriaSiap())
                        {{-- Belum dimuat: badge di samping tombol sudah memberi tahu, sama dengan panel BPJS. --}}
                    @elseif (($formRujukan['jalur'] ?? '') === 'igd')
                        <p class="text-sm text-body dark:text-gray-300">Kriteria gawat darurat (centang yang sesuai, minimal satu):</p>
                        @foreach ($formRujukan['pertanyaanIgdServer'] ?? [] as $linkId => $teks)
                            <x-toggle wire:model.live="formRujukan.kriteriaIgd.{{ $linkId }}" :trueValue="true"
                                :falseValue="false" :disabled="$isFormLocked" onColor="bg-rose-600" label="{{ $teks }}" />
                        @endforeach
                    @else
                        {{-- Lebar mengikuti teks (bukan 3 kolom sama lebar) supaya Terapi / Tindakan Medis / Upaya Diagnosis
                             sebaris, sama dengan panel BPJS. Isian ICD-9-CM muncul sendiri di bawah saat Tindakan Medis dipilih. --}}
                        <div class="flex flex-wrap gap-2">
                            @foreach ($formRujukan['kriteriaServer'] ?? [] as $kunciKriteria => $kriteriaServer)
                                <x-radio-button :label="$kriteriaServer['text']"
                                    :value="$kunciKriteria" name="kriteriaRanapRjFhir-{{ $rjNo }}"
                                    wire:model.live="formRujukan.kriteriaPilih" :disabled="$isFormLocked" />
                            @endforeach
                        </div>
                        @if (($formRujukan['kriteriaPilih'] ?? '') === 'tindakan')
                            <div class="max-w-md">
                                <livewire:lov.procedure.lov-procedure label="Cari Tindakan Rujukan (ICD-9-CM)"
                                    target="rujukanTindakanRJFhir" :initialProcedureId="$formRujukan['kriteriaIcd9'] ?: null"
                                    :disabled="$isFormLocked"
                                    wire:key="lov-tindakan-rujukan-rjfhir-{{ $rjNo }}" />
                                <p class="mt-1 text-sm text-body dark:text-gray-300">
                                    Terpilih: <strong>{{ $formRujukan['kriteriaIcd9'] ?: '-' }}</strong>
                                    {{ $formRujukan['kriteriaIcd9Desc'] ?? '' }}
                                </p>
                                <p class="mt-1 text-sm text-body dark:text-gray-300">Harus sesuai diagnosa — menentukan kandidat RS.</p>
                            </div>
                        @endif
                    @endif
                </div>

            </div>

            {{-- LANGKAH 2 — KANDIDAT FASKES (kolom tengah) --}}
            <div class="p-3 space-y-3 bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
                <p class="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200"><x-step-number :n="2" /><span>Kandidat Faskes Tujuan</span></p>

                {{-- Wilayah dipilih sekali lewat LOV kabupaten — propinsinya ikut
                     terisi, jadi pasangan kode tak bisa lagi tidak sinkron. --}}
                <div>
                    <livewire:lov.kabupaten.lov-kabupaten label="Jejaring Wilayah Rujukan (Kab/Kota)"
                        target="rujukanWilayahRJFhir" :initialKabId="$formRujukan['kodeKabupaten'] ?: null"
                        :readonly="$isFormLocked"
                        wire:key="lov-wilayah-rujukan-rjfhir-{{ $rjNo }}" />
                    <p class="mt-1 text-sm text-body dark:text-gray-300">
                        Terpilih:
                        <strong>{{ $formRujukan['namaKabupaten'] ?: '-' }}</strong>
                        ({{ $formRujukan['kodeKabupaten'] ?: '-' }})
                        &middot; Prov. <strong>{{ $formRujukan['namaPropinsi'] ?: '-' }}</strong>
                        ({{ $formRujukan['kodePropinsi'] ?: '-' }})
                    </p>
                </div>

                {{-- SATU tombol: pencarian kandidat SATUSEHAT berjalan asinkron — sesudah Task dikirim tapi kandidat
                     belum keluar, tombol yang sama berubah jadi "Cek Hasil Kandidat" (GET Task). Begitu ada hasil,
                     kembali jadi "Cari Kandidat Faskes" (Task baru) untuk pencarian ulang. --}}
                @php $menungguHasilKandidat = filled($formRujukan['taskKandidatId'] ?? '') && empty($formRujukan['kandidatList']); @endphp
                <div class="flex flex-col items-start gap-2">
                    <x-secondary-button type="button" wire:click="{{ $menungguHasilKandidat ? 'cekKandidat' : 'cariKandidat' }}"
                        wire:loading.attr="disabled" wire:target="cariKandidat,cekKandidat" :disabled="$isFormLocked && !$menungguHasilKandidat">
                        <span wire:loading.remove wire:target="cariKandidat,cekKandidat" class="inline-flex items-center gap-2"><x-ikon nama="muat-ulang" />{{ $menungguHasilKandidat ? 'Cek Hasil Kandidat' : 'Cari Kandidat Faskes' }}</span>
                        <span wire:loading wire:target="cariKandidat,cekKandidat" class="inline-flex items-center gap-1"><x-loading /> Mencari...</span>
                    </x-secondary-button>
                </div>
                @if ($infoKandidat !== '')
                    <p class="text-sm {{ str_starts_with($infoKandidat, '✓') ? 'text-green-700 dark:text-green-300' : 'text-body' }}">{{ $infoKandidat }}</p>
                @endif

                <x-rujukan-kompetensi.kandidat-tabel :rows="$formRujukan['kandidatList']"
                    :selectedIndex="$formRujukan['kandidatIdx']" :disabled="$isFormLocked" />
            </div>

            {{-- LANGKAH 2 & 3 — TUGAS RUJUKAN + SERVICEREQUEST --}}
            <div class="p-3 space-y-3 bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
                <p class="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200"><x-step-number :n="3" /><span class="whitespace-nowrap">Tugas Rujukan</span><span class="text-body dark:text-gray-300">→</span><x-step-number :n="4" /><span class="whitespace-nowrap">Persetujuan</span><span class="text-body dark:text-gray-300">→</span><x-step-number :n="5" /><span class="whitespace-nowrap">Kirim Rujukan</span></p>
                <x-rujukan-kompetensi.identitas-kiriman :encounterId="$this->encounterUuid()" />

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {{-- Satu layanan = satu pilihan. Kotak kode & nama hanya muncul
                         saat petugas memang memilih "ketik manual", supaya tiga field
                         tidak berebut menjelaskan nilai yang sama. --}}
                    <div class="sm:col-span-2">
                        <x-input-label value="Kode Layanan (clinical-speciality)" class="mb-1" />
                        <x-select-input wire:change="pilihSpeciality($event.target.value)" :disabled="$isFormLocked" class="w-full">
                            <option value="">— belum dipilih —</option>
                            @foreach ($this->specialityOptionsBerkelompok() as $labelKelompok => $layananKelompok)
                                <optgroup label="{{ $labelKelompok }}">
                                    @foreach ($layananKelompok as $kodeLayanan => $namaLayanan)
                                        <option value="{{ $kodeLayanan }}"
                                            @selected(!$this->specialityManualAktif() && ($formRujukan['specialityCode'] ?? '') === $kodeLayanan)>
                                            {{ $kodeLayanan }} — {{ $namaLayanan }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                            <option value="__manual__" @selected($this->specialityManualAktif())>Lainnya — ketik manual</option>
                        </x-select-input>
                        <p class="mt-1 text-sm text-body dark:text-gray-300">
                            @if (filled($formRujukan['specialityCode'] ?? ''))
                                <span class="font-mono font-semibold text-ink dark:text-gray-200">Kode terkirim: {{ $formRujukan['specialityCode'] }}</span>
                                {{ filled($formRujukan['specialityDisplay'] ?? '') ? '— ' . $formRujukan['specialityDisplay'] : '' }}
                            @else
                                Katalog resmi SATUSEHAT: 307 kode (kelompok L01–L43 + layanan LY…), per 22/09/26.
                                Kode di luar daftar tetap bisa diketik manual.
                            @endif
                        </p>
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label value="Jenis Tenaga Kesehatan Pelaksana (opsional)" class="mb-1" />
                        <x-select-input wire:model.live="formRujukan.performerTypeKode" :disabled="$isFormLocked" class="w-full">
                            <option value="">— tidak dikirim —</option>
                            @foreach ($this->performerTypeOptions() as $kodePelaksana => $namaPelaksana)
                                <option value="{{ $kodePelaksana }}">{{ $namaPelaksana }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    @if ($this->specialityManualAktif())
                        <div>
                            <x-input-label value="Kode Layanan (ketik manual)" class="mb-1" />
                            <x-text-input wire:model.blur="formRujukan.specialityCode" placeholder="{{ ($formRujukan['jalur'] ?? 'igd') === 'igd' ? 'L03 (default IGD)' : 'mis. LY133' }}"
                                :disabled="$isFormLocked" class="w-full" />
                        </div>
                        <div>
                            <x-input-label value="Nama Layanan" class="mb-1" />
                            <x-text-input wire:model.blur="formRujukan.specialityDisplay" placeholder="{{ ($formRujukan['jalur'] ?? 'igd') === 'igd' ? 'Pelayanan Gawat Darurat' : 'mis. Syaraf - Stroke dan Cerebro Vaskuler' }}"
                                :disabled="$isFormLocked" class="w-full" />
                        </div>
                    @endif
                    {{-- Tanggal Rujukan tak bisa diketik — ia terisi saat Kirim Rujukan
                         ditekan. Ditampilkan tetap sebagai label supaya petugas tahu
                         tanggal apa yang menempel di dokumen rujukannya. --}}
                    <div>
                        <x-input-label value="Tanggal Rujukan" class="mb-1" />
                        <x-text-input :value="$this->tanggalRujukanTampil()" disabled readonly class="w-full" />
                        <p class="mt-1 text-sm text-body dark:text-gray-300">
                            {{ empty($formRujukan['hasil']['dikirimPada'])
                                ? 'Terisi saat Kirim Rujukan.'
                                : 'Tanggal terbit rujukan.' }}
                        </p>
                    </div>
                    <div>
                        <x-input-label value="Tgl Rencana Kunjungan" class="mb-1" />
                        <x-text-input wire:model.blur="formRujukan.tglRencanaKunjungan" placeholder="dd/mm/yyyy"
                            :disabled="$isFormLocked" class="w-full" />
                        <p class="mt-1 text-sm text-body dark:text-gray-300">Boleh hari ini.</p>
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label value="Deskripsi Rencana Rujukan" class="mb-1" />
                        <x-text-input wire:model.blur="formRujukan.deskripsi" placeholder="Alasan & kebutuhan penanganan di RS tujuan"
                            :disabled="$isFormLocked" class="w-full" />
                    </div>
                </div>

                @if ($this->tugasTidakDitemukan())
                    <p class="text-sm text-red-700 dark:text-red-300">
                        Tugas rujukan tidak ditemukan di SATUSEHAT (Task {{ $formRujukan['taskApprovalId'] }}), jadi RS tujuan belum
                        menerimanya. Tekan <strong>Kirim Ulang Tugas</strong>.
                    </p>
                @elseif (!empty($formRujukan['taskApprovalId']))
                    <p class="text-sm text-green-700 dark:text-green-300">✓ Tugas rujukan terkirim (Task {{ $formRujukan['taskApprovalId'] }}, CarePlan {{ $formRujukan['carePlanId'] }})</p>

                    @php $statusApproval = $formRujukan['statusApproval'] ?? ''; @endphp
                    <div class="flex flex-wrap items-center gap-2 mt-1">
                        <span class="text-sm text-body dark:text-gray-400">Jawaban faskes tujuan:</span>
                        @if ($statusApproval === 'accepted')
                            <x-badge variant="success">Diterima</x-badge>
                        @elseif ($statusApproval === 'rejected')
                            <x-badge variant="danger">Ditolak</x-badge>
                        @else
                            <x-badge variant="warning">Belum dijawab</x-badge>
                        @endif
                    </div>
                    @if ($statusApproval === 'rejected')
                        <p class="mt-1 text-sm text-rose-700 dark:text-rose-300">
                            Rujukan tidak bisa diterbitkan ke faskes ini. Pilih kandidat lain lalu kirim tugas rujukan ulang.
                        </p>
                    @elseif ($statusApproval !== 'accepted')
                        <p class="mt-1 text-sm text-body dark:text-gray-300">
                            Rujukan baru bisa diterbitkan setelah RS tujuan menjawab <strong>Diterima</strong> —
                            SATUSEHAT menolak sebelum itu. Tekan Cek Status berkala.
                        </p>
                    @endif
                @endif

                @if (!$isFormLocked)
                    <div class="flex flex-col items-start gap-2">
                        {{-- Muncul hanya kalau tugas rujukan sudah terkirim tapi id-nya
                             belum terpegang — mengirim ulang akan menumpuk duplikat. --}}
                        @if (!empty($formRujukan['identifierTask']) && empty($formRujukan['taskApprovalId']))
                            <div class="w-full p-3 border rounded-lg border-amber-500 bg-warning-tint dark:bg-amber-900/20 dark:border-amber-700">
                                <p class="text-sm font-semibold text-warning-deep dark:text-amber-200">Tugas rujukan sudah terkirim, tapi id-nya belum terbaca</p>
                                <p class="mt-1 text-sm text-body dark:text-gray-300">
                                    Jangan kirim ulang — tugasnya sudah ada di faskes tujuan. Ambil id-nya dari SATUSEHAT:
                                </p>
                                <x-secondary-button type="button" class="mt-2" wire:click="pulihkanTugasRujukan"
                                    wire:loading.attr="disabled" wire:target="pulihkanTugasRujukan">
                                    <span wire:loading.remove wire:target="pulihkanTugasRujukan" class="inline-flex items-center gap-2"><x-ikon nama="muat-ulang" />Pulihkan ID Tugas Rujukan</span>
                                    <span wire:loading wire:target="pulihkanTugasRujukan" class="inline-flex items-center gap-1"><x-loading /> Mencari...</span>
                                </x-secondary-button>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
    </div>
    @endif
                </div>
            </div>

            {{-- FOOTER --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    @if (!empty($formRujukan['taskApprovalId']) && empty($formRujukan['hasil']['noRujukanSatuSehat']) && !$isFormLocked && auth()->user()?->can('rj.emr.kirimRujukanKompetensi'))
                        {{-- Hanya pemberitahuan: Kirim Rujukan tetap bisa ditekan walau diagnosa kosong. --}}
                        @if (empty($conditionIds))
                            <div class="px-3 py-2 text-sm border rounded-lg border-amber-500 bg-warning-tint dark:bg-amber-900/20 dark:border-amber-700">
                                <p class="font-semibold text-warning-deep dark:text-amber-200">Diagnosa belum dikirim ke SATUSEHAT</p>
                                <p class="text-body dark:text-gray-300">Kirim Condition dulu, baru rujukan.</p>
                            </div>
                        @else
                            <x-badge variant="success">{{ count($conditionIds) }} diagnosa akan ikut terkirim</x-badge>
                        @endif
                    @else
                    {{-- Keterangan singkat DI DEKAT tombolnya: dua tombol ini paling
                         sering tertukar — yang satu menanyakan kesediaan, yang satu
                         menerbitkan rujukan resmi. --}}
                    <div class="min-w-0 text-sm text-body dark:text-gray-400">
                        <p>Perubahan tersimpan otomatis ke kunjungan ini — aman ditutup lalu dilanjutkan nanti.</p>
                        {{-- Syaratnya SAMA dengan tombolnya: begitu rujukan terbit,
                             tombolnya hilang, jadi penjelasannya ikut hilang — kalau
                             tidak, layar menjelaskan tombol yang sudah tak ada. --}}
                        @if (empty($formRujukan['hasil']['noRujukanSatuSehat']) && !$isFormLocked)
                        <p class="mt-1"><span class="font-semibold text-ink dark:text-gray-200">Kirim Tugas Rujukan</span> = tanya kesediaan RS tujuan ·
                            <span class="font-semibold text-ink dark:text-gray-200">Kirim Rujukan</span> = terbitkan nomor rujukan setelah RS tujuan menerima.</p>
                        @endif
                    </div>
                    @endif

                    {{-- Dua tombol kirim ditaruh di footer yang selalu menempel: dulu
                         terkubur di kolom kanan dan harus digulir. --}}
                    <div class="flex flex-wrap items-center justify-end gap-2 ml-auto">
                        @if (empty($formRujukan['hasil']['noRujukanSatuSehat']) && !$isFormLocked && auth()->user()?->can('rj.emr.kirimRujukanKompetensi'))
                            @if (empty($formRujukan['taskApprovalId']))
                                <x-secondary-button type="button" wire:click="kirimTugasRujukan"
                                    wire:loading.attr="disabled" wire:target="kirimTugasRujukan"
                                    title="Langkah 3 — menanyakan kesediaan faskes tujuan">
                                    <span wire:loading.remove wire:target="kirimTugasRujukan" class="inline-flex items-center gap-2">
                                    <x-ikon nama="kirim" />
                                        Kirim Tugas Rujukan
                                    </span>
                                    <span wire:loading wire:target="kirimTugasRujukan" class="inline-flex items-center gap-1"><x-loading /> Mengirim tugas...</span>
                                </x-secondary-button>
                            @else
                                {{-- Tugasnya sudah ada. Tombol yang SAMA tak boleh dipakai lagi:
                                     tiap tekan melahirkan tugas kembar di kotak masuk faskes
                                     tujuan. Jadi ia berganti nama & pekerjaan — membatalkan
                                     yang lama dulu, baru mengirim yang baru. --}}
                                <x-confirm-button variant="outline" action="kirimUlangTugasRujukan()"
                                    title="Kirim Ulang Tugas Rujukan"
                                    message="Tugas yang sekarang DIBATALKAN dulu supaya tidak menumpuk di faskes tujuan, lalu tugas baru dikirim ke kandidat terpilih. Lanjutkan?"
                                    confirmText="Ya, Kirim Ulang">
                                    <x-ikon nama="kirim" /> Kirim Ulang Tugas
                                </x-confirm-button>
                            @endif
                        @endif

                        {{-- Dua tombol yang bekerja pada TUGAS yang barusan dikirim, jadi
                             tempatnya menempel pada tombolnya — bukan terkubur di panel
                             tengah yang harus digulir. Syaratnya tetap seperti semula:
                             keduanya hanya ada setelah tugas rujukan punya id. --}}
                        @if (!empty($formRujukan['taskApprovalId']))
                            <x-secondary-button type="button" wire:click="cekStatusApproval"
                                wire:loading.attr="disabled" wire:target="cekStatusApproval"
                                title="Tanyakan ulang jawaban faskes tujuan — SATUSEHAT tidak memberi tahu sendiri">
                                <span wire:loading.remove wire:target="cekStatusApproval" class="inline-flex items-center gap-2">
                                    <x-ikon nama="muat-ulang" />
                                    Cek Status
                                </span>
                                <span wire:loading wire:target="cekStatusApproval" class="inline-flex items-center gap-1"><x-loading /> Mengecek...</span>
                            </x-secondary-button>

                            @if (!$isFormLocked && auth()->user()?->can('rj.emr.batalkanRujukanKompetensi'))
                                {{-- Merah tipis, bukan tombol merah penuh: ia bersebelahan
                                     dengan tombol kirim, jadi bobotnya sengaja diturunkan
                                     supaya tak mudah terklik. Konfirmasi lewat modal (bukan dialog browser). --}}
                                <x-confirm-button variant="danger-soft" action="batalkanTugas()"
                                    title="Batalkan Tugas Rujukan"
                                    message="Tugas rujukan yang sudah dikirim ditarik kembali dari faskes tujuan. Lanjutkan?"
                                    confirmText="Ya, Batalkan">
                                    <x-ikon nama="batalkan" /> Batalkan Tugas
                                </x-confirm-button>
                            @endif
                        @endif

                        @if (empty($formRujukan['hasil']['noRujukanSatuSehat']) && !$isFormLocked && auth()->user()?->can('rj.emr.kirimRujukanKompetensi'))
                            <svg class="w-4 h-4 text-body shrink-0 dark:text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>

                            {{-- Disamakan dengan Kirim Rujukan jalur BPJS (biru) atas keputusan user 2026-12-20 — kedua jalur sama-sama menerbitkan rujukan resmi. --}}
                            <x-info-button type="button" wire:click="kirimRujukan"
                                wire:loading.attr="disabled" wire:target="kirimRujukan"
                                title="Langkah 5 — menerbitkan rujukan resmi & nomor rujukan nasional">
                                <span wire:loading.remove wire:target="kirimRujukan" class="inline-flex items-center gap-2">
                                <x-ikon nama="kirim" />
                                    Kirim Rujukan
                                </span>
                                <span wire:loading wire:target="kirimRujukan" class="inline-flex items-center gap-1"><x-loading /> Mengirim rujukan...</span>
                            </x-info-button>
                        @endif

                        <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    </div>
                </div>
            </div>

        </div>
    </x-modal>
</div>

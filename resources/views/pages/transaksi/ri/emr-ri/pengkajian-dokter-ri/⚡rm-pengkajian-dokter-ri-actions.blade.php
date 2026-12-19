<?php
// resources/views/pages/transaksi/ri/emr-ri/pengkajian-dokter/rm-pengkajian-dokter-ri-actions.blade.php

use Livewire\Component;
use App\Support\AnatomiPemeriksaan;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Txn\Ri\RekonsiliasiObatRITrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Livewire\Attributes\On;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Support\Terminologi\C10AllergyIntoleranceSnomed;
use App\Support\RekonsiliasiObat;
use App\Support\Options\PengkajianDokterRiOptions;

new class extends Component {
    use EmrRITrait, EmrUGDTrait, RekonsiliasiObatRITrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public bool $isReadOnlyByRole = false; // true jika user bukan Dokter/Admin — perawat boleh lihat tapi tidak edit/simpan
    public ?string $riHdrNo = null;
    /** IRISAN dokumen: cabang `pengkajianDokter` (model form) + nomor RM pasien. */
    public array $pengkajianDokter = [];
    public string $regNoPasien = '';

    /** Penanda kunjungan sudah dimuat lewat open(). */
    public bool $dokumenTermuat = false;

    // Entri form Rekonsiliasi Obat — bentuk $formEntry* seperti penilaian
    // (formEntryNyeri, formEntryResikoJatuh, dst). Namanya sengaja BUKAN
    // $rekonsiliasiObat: key JSON bernama sama justru menyimpan DAFTAR-nya.
    // Isi disamakan dgn Rekonsiliasi Obat UGD (anamnesa.rekonsiliasiObat).
    public array $formEntryRekonsiliasi = [
        'namaObat' => '',
        'dosis' => '',
        'rute' => '',
        'dibawaRanap' => 'Tidak',
        'digunakanRanap' => 'Tidak',
        'lanjutPulang' => 'Tidak',
    ];

    /**
     * Daftar rekonsiliasi obat SAAT FORM DIBUKA — titik cabang untuk merge tiga arah.
     * WAJIB public: properti protected tidak di-dehydrate Livewire, jadi akan reset
     * tiap request dan basisnya hilang sebelum Simpan ditekan.
     */
    public array $rekonsiliasiObatSaatDibuka = [];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->pengkajianDokter = $data['pengkajianDokter'] ?? [];
        if (isset($this->pengkajianDokter['anatomi'])) {
            $this->pengkajianDokter['anatomi'] = AnatomiPemeriksaan::rapikanKunci((array) $this->pengkajianDokter['anatomi']);
        }
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        // data_get + default: helper ini juga dipanggil open(), saat node pengkajianDokter belum tentu ada.
        $this->rekonsiliasiObatSaatDibuka = (array) data_get($data, 'pengkajianDokter.anamnesa.rekonsiliasiObat', []);
    }
    protected array $renderAreas = ['modal-pengkajian-dokter-ri'];

    /**
     * riHdrNo datang lewat PROP dari induk (anak lahir di dalam @if($riHdrNo)), bukan lagi
     * lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk reloadEvent tab & pemanggil lain.
     */
    public function mount(?string $riHdrNo = null): void
    {
        $this->registerAreas(['modal-pengkajian-dokter-ri']);

        if (filled($riHdrNo)) {
            $this->open($riHdrNo);
        }
    }

    /**
     * Copy fields dokter dari kunjungan UGD ke Pengkajian Dokter RI ini.
     * Triggered dari rekam-medis-display saat user klik "Copy Asesmen Dokter" di row UGD.
     *
     * Mapping (UGD → RI):
     * - anamnesa.keluhanUtama.keluhanUtama → pengkajianDokter.anamnesa.keluhanUtama
     * - anamnesa.riwayatPenyakitSekarangUmum.riwayatPenyakitSekarangUmum → ...riwayatPenyakit.sekarang
     * - anamnesa.riwayatPenyakitDahulu.riwayatPenyakitDahulu → ...riwayatPenyakit.dahulu
     * - anamnesa.alergi.alergi → ...jenisAlergi
     * - pemeriksaan.fisik → pengkajianDokter.fisik
     *
     * Mode: FILL-ONLY — hanya isi field yang masih KOSONG di RI.
     */
    #[On('request-copy-assessment-from-ugd-dokter')]
    public function copyFromUGDDokter(int $rjNoUGD): void
    {
        if (!$this->riHdrNo) {
            $this->dispatch('toast', type: 'error', message: 'Buka Pengkajian Dokter terlebih dahulu sebelum copy.');
            return;
        }

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return;
        }

        $ugd = $this->findDataUGD($rjNoUGD);
        if (empty($ugd)) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        // Pastikan target struct sudah init
        $this->pengkajianDokter ??= [];
        $this->pengkajianDokter['anamnesa'] ??= [];
        $this->pengkajianDokter['anamnesa']['riwayatPenyakit'] ??= ['sekarang' => '', 'dahulu' => '', 'keluarga' => ''];

        $pengkajianDokter = &$this->pengkajianDokter;

        $copied = 0;
        $skipped = 0;

        $fill = function (string &$target, string $sourceVal) use (&$copied, &$skipped): void {
            $sourceVal = trim($sourceVal);
            if ($sourceVal === '') {
                return;
            }
            if (trim($target) !== '') {
                $skipped++;
                return;
            }
            $target = $sourceVal;
            $copied++;
        };

        // 1) Keluhan Utama
        $pengkajianDokter['anamnesa']['keluhanUtama'] ??= '';
        $fill($pengkajianDokter['anamnesa']['keluhanUtama'], (string) data_get($ugd, 'anamnesa.keluhanUtama.keluhanUtama', ''));

        // 2) Riwayat Penyakit Sekarang
        $pengkajianDokter['anamnesa']['riwayatPenyakit']['sekarang'] ??= '';
        $fill($pengkajianDokter['anamnesa']['riwayatPenyakit']['sekarang'], (string) data_get($ugd, 'anamnesa.riwayatPenyakitSekarangUmum.riwayatPenyakitSekarangUmum', ''));

        // 3) Riwayat Penyakit Dahulu
        $pengkajianDokter['anamnesa']['riwayatPenyakit']['dahulu'] ??= '';
        $fill($pengkajianDokter['anamnesa']['riwayatPenyakit']['dahulu'], (string) data_get($ugd, 'anamnesa.riwayatPenyakitDahulu.riwayatPenyakitDahulu', ''));

        // 4) Jenis Alergi — teks + KODE SNOMED + jawaban Ya/Tidak.
        // Kode wajib ikut: sejak UGD punya default "Tidak ada alergi" (716186003), menyalin
        // teksnya saja membuat kode hilang di RI. Kode hanya ikut kalau teksnya juga ikut
        // (fill-only), supaya kode tak menempel ke alergi lain yang sudah ada di RI.
        $pengkajianDokter['anamnesa']['jenisAlergi'] ??= '';
        $alergiKosong = trim($pengkajianDokter['anamnesa']['jenisAlergi']) === '';
        $fill($pengkajianDokter['anamnesa']['jenisAlergi'], (string) data_get($ugd, 'anamnesa.alergi.alergi', ''));
        if ($alergiKosong && trim((string) $pengkajianDokter['anamnesa']['jenisAlergi']) !== '') {
            $pengkajianDokter['anamnesa']['jenisAlergiSnomedCode'] = (string) data_get($ugd, 'anamnesa.alergi.snomedCode', '');
            $pengkajianDokter['anamnesa']['jenisAlergiSnomedDisplayEn'] = (string) data_get($ugd, 'anamnesa.alergi.snomedDisplayEn', '');
            $pengkajianDokter['anamnesa']['jenisAlergiSnomedDisplayId'] = (string) data_get($ugd, 'anamnesa.alergi.snomedDisplayId', '');
            $pengkajianDokter['anamnesa']['adaAlergi'] = (string) data_get($ugd, 'anamnesa.alergi.adaAlergi', '');
        }

        // 5) Pemeriksaan Fisik
        $pengkajianDokter['fisik'] ??= '';
        $fill($pengkajianDokter['fisik'], (string) data_get($ugd, 'pemeriksaan.fisik', ''));

        // 6) Rekonsiliasi Obat — daftar, jadi bukan fill-only per field: obat yang
        // belum ada DITAMBAHKAN, yang namanya sudah ada di RI dilewati (tak menimpa).
        $pengkajianDokter['anamnesa']['rekonsiliasiObat'] ??= [];
        // Pencatat aslinya petugas UGD — dibawa apa adanya oleh normalkanDaftar(),
        // tidak distempel ulang user RI, supaya jejaknya tetap benar.
        $obatUgd = RekonsiliasiObat::normalkanDaftar(data_get($ugd, 'anamnesa.rekonsiliasiObat', []));

        $sebelum = count($pengkajianDokter['anamnesa']['rekonsiliasiObat']);
        $pengkajianDokter['anamnesa']['rekonsiliasiObat'] = $this->gabungRekonsiliasiObat($pengkajianDokter['anamnesa']['rekonsiliasiObat'], $obatUgd);
        $obatDitambah = count($pengkajianDokter['anamnesa']['rekonsiliasiObat']) - $sebelum;
        $copied += $obatDitambah;
        $skipped += count($obatUgd) - $obatDitambah;

        unset($pengkajianDokter);

        $this->incrementVersion('modal-pengkajian-dokter-ri');

        $pesan = "Asesmen Dokter UGD: {$copied} field disalin";
        if ($skipped > 0) {
            $pesan .= ", {$skipped} field di-skip (sudah ada nilai)";
        }
        $pesan .= '. Klik Simpan untuk persist.';
        $this->dispatch('toast', type: 'success', message: $pesan);
    }

    #[On('open-rm-pengkajian-dokter-ri')]
    public function open(string $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }

        $this->riHdrNo = $riHdrNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        // Dicek SEBELUM struktur default dipasang: kalau key rekonsiliasiObat belum
        // pernah ada, berarti Pengkajian Dokter ini belum pernah disimpan → boleh
        // ditarik dari UGD. Setelah pernah tersimpan, daftar RI jadi milik dokter RI;
        // baris yang sengaja dihapus tidak boleh muncul lagi tiap buka form.
        $belumPernahIsiRekonsiliasi = !array_key_exists('rekonsiliasiObat', (array) data_get($data, 'pengkajianDokter.anamnesa', []));

        $this->muatDariDokumen($data);
        $this->dokumenTermuat = true;

        // JANGAN `??=`. Modal Rekonsiliasi Obat (titik-3 Daftar RI) bisa menulis
        // duluan lewat data_set(), yang membuat node pengkajianDokter ADA tapi
        // PARSIAL — cuma anamnesa.rekonsiliasiObat. Dengan `??=`, kerangka default
        // di bawah tidak pernah terpasang: keluhanUtama, bagian anatomi, dan
        // tandaTanganDokter hilang semua. array_replace_recursive memasang yang
        // kurang saja; nilai yang sudah ada TIDAK ditimpa.
        $strukturDefaultPengkajianDokter = [
            'anamnesa' => [
                'keluhanUtama' => '',
                'keluhanUtamaSnomedCode' => '',
                'keluhanUtamaSnomedDisplayEn' => '',
                'keluhanUtamaSnomedDisplayId' => '',
                'keluhanTambahan' => '',
                'riwayatPenyakit' => ['sekarang' => '', 'dahulu' => '', 'keluarga' => ''],
                'adaAlergi' => '', // diturunkan normalisasiRi() dari teks — JANGAN preset 'Tidak'
                'jenisAlergi' => '',
                'jenisAlergiSnomedCode' => '',
                'jenisAlergiSnomedDisplayEn' => '',
                'jenisAlergiSnomedDisplayId' => '',
                'rekonsiliasiObat' => [],
            ],
            'fisik' => '',
            'anatomi' => collect(['kepala', 'mata', 'telinga', 'hidung', 'rambut', 'bibir', 'gigiGeligi', 'lidah', 'langitLangit', 'leher', 'tenggorokan', 'tonsil', 'dada', 'payudara', 'punggung', 'perut', 'genital', 'anus', 'lenganAtas', 'lenganBawah', 'jariTangan', 'kukuTangan', 'persendianTangan', 'tungkaiAtas', 'tungkaiBawah', 'jariKaki', 'kukuKaki', 'persendianKaki', 'faring'])
                ->mapWithKeys(fn($bagianAnatomi) => [$bagianAnatomi => ['kelainan' => 'Tidak Diperiksa', 'desc' => '']])
                ->toArray(),
            'statusLokalis' => ['deskripsiGambar' => ''],
            'hasilPemeriksaanPenunjang' => ['laboratorium' => '', 'radiologi' => '', 'penunjangLain' => ''],
            'diagnosaAssesment' => ['diagnosaAwal' => ''],
            'rencana' => ['penegakanDiagnosa' => '', 'terapi' => '', 'terapiPulang' => '', 'diet' => '', 'edukasi' => '', 'monitoring' => ''],
            'ringkasanPasienPulang' => ['kondisiPulang' => '', 'instruksiPulang' => '', 'kontrolKe' => ''],
            'tandaTanganDokter' => ['dokterPengkaji' => '', 'dokterPengkajiCode' => '', 'jamDokterPengkaji' => ''],
        ];

        $this->pengkajianDokter = array_replace_recursive($strukturDefaultPengkajianDokter, (array) ($this->pengkajianDokter ?? []));

        // Prefill rekonsiliasi obat dari kunjungan UGD asal transfer (pola fill-only,
        // sama semangatnya dgn prefill alergi di bawah). Tersimpan permanen ke JSON RI
        // begitu dokter menyimpan form — jadi cetakan RI tetap utuh walau data UGD berubah.
        $this->pengkajianDokter['anamnesa']['rekonsiliasiObat'] ??= [];
        if ($belumPernahIsiRekonsiliasi && empty($this->pengkajianDokter['anamnesa']['rekonsiliasiObat'])) {
            $this->pengkajianDokter['anamnesa']['rekonsiliasiObat'] = $this->rekonsiliasiObatDariUgd($riHdrNo);
        }

        // Prefill alergi dari MASTER PASIEN (pola sama RJ/UGD) — dokter tak perlu isi ulang
        // tiap kunjungan. Fill-only: yang sudah terisi di RI TIDAK ditimpa. Kode SNOMED hanya
        // ikut kalau teksnya juga ikut, supaya kode tak menempel ke alergi lain.
        $pasienData = $this->findDataMasterPasien($this->regNoPasien);
        $anamnesaPengkajianDokter = &$this->pengkajianDokter['anamnesa'];
        if (trim((string) ($anamnesaPengkajianDokter['jenisAlergi'] ?? '')) === '' && !empty($pasienData['pasien']['alergi'])) {
            $anamnesaPengkajianDokter['jenisAlergi'] = $pasienData['pasien']['alergi'];
            if (!empty($pasienData['pasien']['alergiSnomedCode'])) {
                $anamnesaPengkajianDokter['jenisAlergiSnomedCode'] = $pasienData['pasien']['alergiSnomedCode'];
                $anamnesaPengkajianDokter['jenisAlergiSnomedDisplayEn'] = $pasienData['pasien']['alergiSnomedDisplayEn'] ?? '';
                $anamnesaPengkajianDokter['jenisAlergiSnomedDisplayId'] = $pasienData['pasien']['alergiSnomedDisplayId'] ?? '';
            }
        }
        unset($anamnesaPengkajianDokter);

        // Seragamkan alergi + turunkan radio "Ada alergi?" (default Tidak -> SNOMED
        // 716186003), pola sama RJ/UGD. RI menyimpannya dgn key BEDA (jenisAlergi*, datar)
        // sehingga dipakai normalisasiRi(); logikanya tetap satu sumber. Record lama tak
        // punya adaAlergi -> diturunkan dari teksnya, jadi tak perlu migrasi data.
        $this->pengkajianDokter['anamnesa'] = C10AllergyIntoleranceSnomed::normalisasiRi($this->pengkajianDokter['anamnesa'] ?? []);

        // Basis merge tiga arah — direkam SETELAH prefill, sebelum dokter menyentuh apa pun.
        $this->rekonsiliasiObatSaatDibuka = (array) data_get($this->pengkajianDokter, 'anamnesa.rekonsiliasiObat', []);

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo); // ← trait

        // Lock untuk role bukan Dokter/Admin: Perawat boleh lihat tapi tidak edit/simpan
        $this->isReadOnlyByRole = !auth()
            ->user()
            ->hasAnyRole(['Dokter', 'Admin']);

        $this->incrementVersion('modal-pengkajian-dokter-ri');
    }

    /** Radio "Ada alergi?" diubah -> seragamkan lewat sumber tunggal. */
    /** Hook Livewire untuk wire:model "pengkajianDokter.anamnesa.adaAlergi" — NAMA method wajib mengikuti jalur properti itu. */
    public function updatedPengkajianDokterAnamnesaAdaAlergi(): void
    {
        $this->pengkajianDokter['anamnesa'] = C10AllergyIntoleranceSnomed::normalisasiRi($this->pengkajianDokter['anamnesa'] ?? []);
    }

    protected function rules(): array
    {
        return ['pengkajianDokter.anamnesa.keluhanUtama' => 'required|string|max:1000'];
    }

    protected function messages(): array
    {
        return [
            'pengkajianDokter.anamnesa.keluhanUtama.required' => ':attribute wajib diisi.',
            'pengkajianDokter.anamnesa.keluhanUtama.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['pengkajianDokter.anamnesa.keluhanUtama' => 'Keluhan utama'];
    }

    #[On('save-rm-pengkajian-dokter-ri')]
    public function store(?string $logKeterangan = null): bool
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return false;
        }

        // Guard role: Perawat tidak boleh simpan Pengkajian Dokter
        if ($this->isReadOnlyByRole) {
            $this->dispatch('toast', type: 'warning', message: 'Hanya Dokter/Admin yang dapat menyimpan Pengkajian Dokter.');
            return false;
        }

        $this->validateWithToast();

        try {
            DB::transaction(function () use ($logKeterangan) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $isBaru = empty($fresh['pengkajianDokter']);

                // Daftar obat versi DB DIAMBIL DULU sebelum node ditimpa: modal Farmasi
                // (titik-3 Daftar RI) bisa menambah baris selagi form ini terbuka, dan
                // form ini menimpa SELURUH node pengkajianDokter dgn salinan di layar.
                $daftarRekonsiliasiObatDb = (array) data_get($fresh, 'pengkajianDokter.anamnesa.rekonsiliasiObat', []);
                $statusRekonsiliasiDb = data_get($fresh, 'pengkajianDokter.anamnesa.' . RekonsiliasiObat::STATUS_KEY);

                $fresh['pengkajianDokter'] = $this->pengkajianDokter ?? [];
                $fresh['pengkajianDokter']['anamnesa']['rekonsiliasiObat'] = RekonsiliasiObat::gabungTigaArah($this->rekonsiliasiObatSaatDibuka, (array) data_get($this->pengkajianDokter, 'anamnesa.rekonsiliasiObat', []), $daftarRekonsiliasiObatDb);
                // Ceklis apoteker tidak pernah diubah dari form ini — nilai DB yang dipakai.
                RekonsiliasiObat::pertahankanStatus($fresh['pengkajianDokter']['anamnesa'], $statusRekonsiliasiDb);

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);

                // Basis digeser ke hasil tersimpan — Simpan berikutnya tidak boleh
                // memakai titik cabang yang sudah usang.
                $this->muatDariDokumen($fresh);

                // Side effect: sync alergi + kode SNOMED ke master pasien (pola sama RJ/UGD)
                // supaya kunjungan berikutnya — di modul mana pun — sudah terisi.
                $this->syncAlergiKeMasterPasien();

                $this->appendAdminLogRI((int) $this->riHdrNo, $logKeterangan ?? ($isBaru ? 'Buat' : 'Update') . ' Pengkajian Dokter RI', 'MR');
            });
            $this->afterSave('Pengkajian Dokter berhasil disimpan.');

            return true;
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Sync alergi + kode SNOMED ke master pasien. Kode SELALU ditimpa bersama teksnya
     * (termasuk jadi kosong) supaya kode lama tak menempel pada alergi yang sudah diganti —
     * mis. teks jadi "allopurinol" tapi kode tertinggal 716186003 ("No known allergy"),
     * yang berarti melapor pasien TIDAK alergi padahal alergi.
     */
    private function syncAlergiKeMasterPasien(): void
    {
        $regNo = $this->regNoPasien ?: null;
        if (!$regNo) {
            return;
        }

        $anamnesa = $this->pengkajianDokter['anamnesa'] ?? [];
        $alergi = trim((string) ($anamnesa['jenisAlergi'] ?? ''));
        if ($alergi === '') {
            return;
        }

        $pasienData = $this->findDataMasterPasien($regNo);
        $pasienData['pasien']['alergi'] = $alergi;
        $pasienData['pasien']['alergiSnomedCode'] = $anamnesa['jenisAlergiSnomedCode'] ?? '';
        $pasienData['pasien']['alergiSnomedDisplayEn'] = $anamnesa['jenisAlergiSnomedDisplayEn'] ?? '';
        $pasienData['pasien']['alergiSnomedDisplayId'] = $anamnesa['jenisAlergiSnomedDisplayId'] ?? '';
        $pasienData['pasien']['regNo'] = $regNo;
        $this->updateJsonMasterPasien($regNo, $pasienData);
    }

    public function setDokterPengkaji(): void
    {
        if (
            !auth()
                ->user()
                ->hasAnyRole(['Dokter', 'Admin'])
        ) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Dokter / Admin yang dapat melakukan TTD.');
            return;
        }
        $this->pengkajianDokter['tandaTanganDokter']['dokterPengkaji'] = auth()->user()->myuser_name;
        $this->pengkajianDokter['tandaTanganDokter']['dokterPengkajiCode'] = auth()->user()->myuser_code;
        $this->pengkajianDokter['tandaTanganDokter']['jamDokterPengkaji'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $tersimpan = $this->store();

        // SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): Pengkajian Dokter SAH → pemeriksaan fisik, riwayat perjalanan,
        // diet, diagnosa yang sudah ada, alergi bila tak butuh Coding (Encounter & Episode RI pengaman bila belum ada).
        if ($tersimpan && !AntreanSatuSehat::jadwalkanPemicuRi((string) $this->riHdrNo, 'ttd-pengkajian-dokter')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    /* ===============================
     | BUKA KUNCI TTD (Gate ri.dokumen.bukaKunci) — cabut TTD dokter pengkaji.
     | Hanya 3 key TTD yang dikosongkan di DB; isi pengkajian di layar yang belum
     | disimpan tidak ikut ditimpa.
     =============================== */
    public function bukaKunciTtd(): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci TTD.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $penandaTangan = (string) data_get($fresh, 'pengkajianDokter.tandaTanganDokter.dokterPengkaji', '');
                if ($penandaTangan === '') {
                    throw new \RuntimeException('Pengkajian Dokter belum ditandatangani.');
                }

                foreach (['dokterPengkaji', 'dokterPengkajiCode', 'jamDokterPengkaji'] as $key) {
                    $fresh['pengkajianDokter']['tandaTanganDokter'][$key] = '';
                }
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);

                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci TTD Pengkajian Dokter RI oleh ' . $pembukaKunci . ' - TTD ' . $penandaTangan . ' dicabut', 'MR');
            });

            foreach (['dokterPengkaji', 'dokterPengkajiCode', 'jamDokterPengkaji'] as $key) {
                $this->pengkajianDokter['tandaTanganDokter'][$key] = '';
            }
            $this->incrementVersion('modal-pengkajian-dokter-ri');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD dokter pengkaji dicabut.');
        } catch (\RuntimeException $exception) {
            $this->dispatch('toast', type: 'error', message: $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $exception->getMessage());
        }
    }

    public function addRekonsiliasiObat(): void
    {
        // validate() didahulukan supaya field yang kosong tetap ditandai merah
        // (guard/early-return sebelum validate bikin border error tak muncul).
        $this->validateWithToast(
            [
                'formEntryRekonsiliasi.namaObat' => ['required', 'string', 'max:200'],
                'formEntryRekonsiliasi.dosis' => ['required', 'string', 'max:100'],
                'formEntryRekonsiliasi.rute' => ['required', 'string'],
            ],
            [
                'formEntryRekonsiliasi.namaObat.required' => ':attribute wajib diisi.',
                'formEntryRekonsiliasi.namaObat.max' => ':attribute maksimal :max karakter.',
                'formEntryRekonsiliasi.dosis.required' => ':attribute wajib diisi.',
                'formEntryRekonsiliasi.dosis.max' => ':attribute maksimal :max karakter.',
                'formEntryRekonsiliasi.rute.required' => ':attribute wajib diisi.',
            ],
            [
                'formEntryRekonsiliasi.namaObat' => 'Nama Obat',
                'formEntryRekonsiliasi.dosis' => 'Dosis',
                'formEntryRekonsiliasi.rute' => 'Rute',
            ],
        );

        if (RekonsiliasiObat::sudahAda($this->pengkajianDokter['anamnesa']['rekonsiliasiObat'] ?? [], $this->formEntryRekonsiliasi['namaObat'])) {
            $this->dispatch('toast', type: 'error', message: 'Obat sudah ada dalam daftar.');
            return;
        }

        $this->pengkajianDokter['anamnesa']['rekonsiliasiObat'][] = RekonsiliasiObat::barisBaru($this->formEntryRekonsiliasi['namaObat'], $this->formEntryRekonsiliasi['dosis'], $this->formEntryRekonsiliasi['rute'], $this->formEntryRekonsiliasi['dibawaRanap'] ?? 'Tidak', $this->formEntryRekonsiliasi['digunakanRanap'] ?? 'Tidak', $this->formEntryRekonsiliasi['lanjutPulang'] ?? 'Tidak');

        $namaObat = $this->formEntryRekonsiliasi['namaObat'];
        $this->reset(['formEntryRekonsiliasi']);
        $this->store('Tambah riwayat pemakaian obat — ' . $namaObat);
    }

    public function removeRekonsiliasiObat(int $index): void
    {
        $daftarRekonsiliasiObat = $this->pengkajianDokter['anamnesa']['rekonsiliasiObat'] ?? [];

        if (!isset($daftarRekonsiliasiObat[$index])) {
            return;
        }

        $namaObat = $daftarRekonsiliasiObat[$index]['namaObat'] ?? '-';
        unset($daftarRekonsiliasiObat[$index]);
        $this->pengkajianDokter['anamnesa']['rekonsiliasiObat'] = array_values($daftarRekonsiliasiObat);

        $this->store('Hapus riwayat pemakaian obat — ' . $namaObat);
    }

    private function afterSave(string $pesan): void
    {
        $this->incrementVersion('modal-pengkajian-dokter-ri');
        $this->dispatch('refresh-after-ri.saved', tab: 'pengkajian-dokter');
        $this->dispatch('toast', type: 'success', message: $pesan);
    }

    /* ── Buka E-Resep dari Pengkajian Dokter ── */
    public function openEresep(): void
    {
        if (empty($this->riHdrNo)) {
            $this->dispatch('toast', type: 'error', message: 'Nomor RI tidak ditemukan.');
            return;
        }
        $this->dispatch('emr-ri.eresep.open', riHdrNo: (int) $this->riHdrNo);
    }

    /* ===============================
     | LOV SNOMED — Keluhan Utama (RI)
     =============================== */
    #[On('lov.selected.keluhanUtamaSnomedRi')]
    public function onKeluhanUtamaSnomedRiSelected(string $target, array $payload): void
    {
        $this->pengkajianDokter['anamnesa']['keluhanUtamaSnomedCode'] = $payload['snomed_code'] ?? '';
        $this->pengkajianDokter['anamnesa']['keluhanUtamaSnomedDisplayEn'] = $payload['display_en'] ?? '';
        $this->pengkajianDokter['anamnesa']['keluhanUtamaSnomedDisplayId'] = $payload['display_id'] ?? '';
    }

    #[On('lov.cleared.keluhanUtamaSnomedRi')]
    public function onKeluhanUtamaSnomedRiCleared(string $target): void
    {
        $this->pengkajianDokter['anamnesa']['keluhanUtamaSnomedCode'] = '';
        $this->pengkajianDokter['anamnesa']['keluhanUtamaSnomedDisplayEn'] = '';
        $this->pengkajianDokter['anamnesa']['keluhanUtamaSnomedDisplayId'] = '';
    }

    /* ===============================
     | LOV SNOMED — Alergi (RI)
     =============================== */
    #[On('lov.selected.alergiSnomedRi')]
    public function onAlergiSnomedRiSelected(string $target, array $payload): void
    {
        $this->pengkajianDokter['anamnesa']['jenisAlergiSnomedCode'] = $payload['snomed_code'] ?? '';
        $this->pengkajianDokter['anamnesa']['jenisAlergiSnomedDisplayEn'] = $payload['display_en'] ?? '';
        $this->pengkajianDokter['anamnesa']['jenisAlergiSnomedDisplayId'] = $payload['display_id'] ?? '';
    }

    #[On('lov.cleared.alergiSnomedRi')]
    public function onAlergiSnomedRiCleared(string $target): void
    {
        $this->pengkajianDokter['anamnesa']['jenisAlergiSnomedCode'] = '';
        $this->pengkajianDokter['anamnesa']['jenisAlergiSnomedDisplayEn'] = '';
        $this->pengkajianDokter['anamnesa']['jenisAlergiSnomedDisplayId'] = '';
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->reset(['formEntryRekonsiliasi']);
    }

    /* ===============================
     | TERIMA DARI LABORATORIUM DISPLAY → Hasil Pemeriksaan Penunjang Laboratorium
     =============================== */
    #[On('laborat-kirim-penunjang')]
    public function terimaPenunjangLaborat(string $text): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menyimpan data.');
            return;
        }

        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        try {
            DB::transaction(function () use ($text) {
                $this->lockRIRow($this->riHdrNo);

                $data = $this->findDataRI($this->riHdrNo) ?: [];

                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                // Append ke pengkajianDokter.hasilPemeriksaanPenunjang.laboratorium
                $existing = $data['pengkajianDokter']['hasilPemeriksaanPenunjang']['laboratorium'] ?? '';

                // Idempotency: skip kalau $text sudah ada di tail (handle double-fire)
                if (str_ends_with(rtrim($existing), trim($text))) {
                    $this->muatDariDokumen($data);
                    $this->dokumenTermuat = true;
                    return;
                }

                $data['pengkajianDokter']['hasilPemeriksaanPenunjang']['laboratorium'] = trim(($existing ? $existing . "\n" : '') . $text);

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);
                $this->dokumenTermuat = true;

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Terima hasil laboratorium ke Pengkajian Dokter RI', 'MR');
            });

            $this->dispatch('toast', type: 'success', message: 'Data laboratorium berhasil dikirim ke Hasil Pemeriksaan Penunjang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengirim: ' . $e->getMessage());
        }
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-pengkajian-dokter-ri', [$riHdrNo ?? 'new']) }}"
    x-data="{
        sectionDirty: false,
        openedAt: 0,
        tab: 'pengkajian-dokter',
        markDirty() {
            if (!this.sectionDirty && Date.now() - this.openedAt > 300) {
                this.sectionDirty = true;
                this.$dispatch('section-dirty', { tab: this.tab });
            }
        },
    }" x-init="openedAt = Date.now();
    window.addEventListener('refresh-after-ri.saved', (e) => {
        // hanya bereaksi pada save tab sendiri — kalau tidak, save tab lain ikut
        // menghapus penanda dirty tab ini padahal isinya belum tersimpan
        const savedTab = e.detail?.tab;
        if (savedTab && savedTab !== 'pengkajian-dokter') return;
        sectionDirty = false;
        openedAt = Date.now();
        $dispatch('section-clean', { tab: tab });
    });" x-on:input="markDirty()" x-on:change="markDirty()">

    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 rounded-lg
                    bg-amber-50 border border-amber-200 text-amber-800
                    dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-300 text-sm">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
            Pasien sudah pulang — form dalam mode <strong>read-only</strong>.
        </div>
    @elseif ($isReadOnlyByRole)
        <div
            class="flex items-center gap-2 px-4 py-2.5 rounded-lg
                    bg-blue-50 border border-blue-200 text-blue-800
                    dark:bg-blue-900/20 dark:border-blue-700 dark:text-blue-300 text-sm">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            Mode lihat (view-only) — hanya <strong>Dokter / Admin</strong> yang dapat mengedit & menyimpan Pengkajian
            Dokter.
        </div>
    @endif

    {{-- ══════════════════════════════════════
    | BAGIAN 1 — ANAMNESA
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 1 — Anamnesa" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="true">
        <div class="mt-3 space-y-3">

            <div>
                <x-input-label value="Keluhan Utama *" />
                <x-textarea wire:model.live="pengkajianDokter.anamnesa.keluhanUtama" class="w-full mt-1"
                    rows="3" :disabled="$isFormLocked || $isReadOnlyByRole" placeholder="Keluhan utama pasien..." />
                <x-input-error :messages="$errors->get('pengkajianDokter.anamnesa.keluhanUtama')" class="mt-1" />
            </div>

            {{-- SNOMED CT — Keluhan Utama (untuk Satu Sehat) --}}
            {{-- DINONAKTIFKAN SEMENTARA: aktifkan RI SNOMED dengan mengubah `false` → `true`.
                 Sinkron dgn sender di satu-sehat-ri-actions (kirim-chief-complaint/allergy). --}}
            @if (false)
                <div>
                    <livewire:lov.snomed.lov-snomed target="keluhanUtamaSnomedRi"
                        label="Kode SNOMED Keluhan Utama (Satu Sehat)"
                        placeholder="Ketik keluhan dalam Bahasa Indonesia / Inggris..." valueSet="condition-code"
                        :initialSnomedCode="$pengkajianDokter['anamnesa']['keluhanUtamaSnomedCode'] ?? null" :disabled="$isFormLocked || $isReadOnlyByRole"
                        wire:key="lov-snomed-keluhan-ri-{{ $riHdrNo ?? 'new' }}-{{ $renderVersions['modal-pengkajian-dokter-ri'] ?? 0 }}" />
                </div>
            @endif

            <div>
                <x-input-label value="Keluhan Tambahan" />
                <x-textarea wire:model.live="pengkajianDokter.anamnesa.keluhanTambahan" class="w-full mt-1"
                    rows="2" :disabled="$isFormLocked || $isReadOnlyByRole" placeholder="Keluhan tambahan..." />
            </div>

            <div class="grid grid-cols-3 gap-3">
                <div>
                    <x-input-label value="Riwayat Penyakit Sekarang" />
                    <x-textarea wire:model.live="pengkajianDokter.anamnesa.riwayatPenyakit.sekarang"
                        class="w-full mt-1" rows="4" :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
                <div>
                    <x-input-label value="Riwayat Penyakit Dahulu" />
                    <x-textarea wire:model.live="pengkajianDokter.anamnesa.riwayatPenyakit.dahulu"
                        class="w-full mt-1" rows="4" :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
                <div>
                    <x-input-label value="Riwayat Penyakit Keluarga" />
                    <x-textarea wire:model.live="pengkajianDokter.anamnesa.riwayatPenyakit.keluarga"
                        class="w-full mt-1" rows="4" :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
            </div>

            {{-- Ada alergi? — pola sama RJ/UGD. Default "Tidak" -> SNOMED 716186003 diisi di
                 server (bukan lewat LOV zat: 716186003 konsep *situation*, bukan zat, jadi
                 ditolak substance-code). Lihat App\Support\Terminologi\C10AllergyIntoleranceSnomed. --}}
            <div>
                <x-input-label value="Ada Alergi?" />
                <div class="flex gap-4 mt-2">
                    @foreach (['Ya', 'Tidak'] as $opsi)
                        <x-radio-button :label="$opsi" :value="$opsi" name="adaAlergiRi"
                            wire:model.live="pengkajianDokter.anamnesa.adaAlergi" :disabled="$isFormLocked || $isReadOnlyByRole" />
                    @endforeach
                </div>
            </div>

            @php $adaAlergiRi = ($pengkajianDokter['anamnesa']['adaAlergi'] ?? 'Tidak') === 'Ya'; @endphp

            @if ($adaAlergiRi)
                <div>
                    {{-- Label/komponen/placeholder DISAMAKAN dgn RJ/UGD (dulu: label "Jenis
                         Alergi", x-text-input 1 baris, placeholder beda). Key JSON tetap
                         `jenisAlergi` — itu data, mengubahnya merusak record lama. --}}
                    <x-input-label value="Alergi" :required="false" />
                    <x-textarea wire:model.live="pengkajianDokter.anamnesa.jenisAlergi"
                        placeholder="Jenis Alergi — Makanan / Obat / Udara" :disabled="$isFormLocked || $isReadOnlyByRole" :rows="3"
                        class="w-full mt-1" />

                    {{-- SNOMED CT — ZAT penyebab alergi (Satu Sehat). DINONAKTIFKAN SEMENTARA
                         (false → true utk aktifkan, bareng LOV keluhan utama di atas). --}}
                    @if (false)
                        <div class="mt-3">
                            <livewire:lov.snomed.lov-snomed target="alergiSnomedRi"
                                label="Kode SNOMED Zat Penyebab Alergi (Satu Sehat)"
                                placeholder="Ketik nama zat / obat penyebab..." valueSet="substance-code"
                                :initialSnomedCode="$pengkajianDokter['anamnesa']['jenisAlergiSnomedCode'] ??
                                    null" :disabled="$isFormLocked || $isReadOnlyByRole"
                                wire:key="lov-snomed-alergi-ri-{{ $riHdrNo ?? 'new' }}-{{ $renderVersions['modal-pengkajian-dokter-ri'] ?? 0 }}" />
                        </div>
                    @endif
                </div>
            @else
                <div class="text-xs text-muted dark:text-gray-400">
                    Terekam sebagai <span class="font-semibold text-ink dark:text-gray-100">Tidak ada alergi</span>
                    <span class="font-mono text-[10px] text-muted-soft">716186003</span> untuk Satu Sehat.
                </div>
            @endif

        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 1B — REKONSILIASI OBAT (key JSON: rekonsiliasiObat)
    ══════════════════════════════════════ --}}
    <x-border-form title="Rekonsiliasi Obat" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="false">
        <div class="mt-3 space-y-3">

            <div x-data="{ open: false }"
                class="overflow-hidden border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                <button type="button" @click="open = !open"
                    class="flex items-center justify-between w-full px-4 py-3 text-base font-semibold text-blue-900 transition-colors hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-900/30">
                    <span class="flex items-center gap-2">
                        <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        Cara Pengisian Rekonsiliasi Obat
                    </span>
                    <svg class="w-4 h-4 transition-transform" :class="open ? 'rotate-180' : ''" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                    </svg>
                </button>

                <div x-show="open" x-collapse class="px-4 pb-4 space-y-3 text-base text-blue-900 dark:text-blue-200">
                    <p>
                        Daftar obat yang sedang / terakhir dipakai pasien <strong>sebelum masuk rawat inap</strong>
                        (rekonsiliasi obat).
                    </p>

                    <ol class="space-y-2 ml-6 list-decimal">
                        <li>
                            Isi <strong>Nama Obat</strong>, <strong>Dosis</strong>, dan <strong>Rute</strong>
                            (ketiganya wajib).
                        </li>
                        <li>
                            Tentukan <strong>Dibawa Saat Ranap</strong> (obat ikut dibawa ke ruangan),
                            <strong>Digunakan Saat Ranap</strong> (obat tetap dipakai selama dirawat), dan
                            <strong>Lanjut Saat Pulang</strong> (obat diteruskan di rumah).
                        </li>
                        <li>
                            Klik <strong>Tambah</strong> &mdash; data langsung tersimpan dan muncul di tabel.
                        </li>
                    </ol>

                    <p>
                        Isian di tabel bersifat <strong>data saja</strong>. Bila ada yang keliru, hapus
                        barisnya lalu tambahkan ulang dengan keterangan yang benar.
                    </p>
                </div>
            </div>

            {{-- Ceklis Apoteker — ditampilkan saja; diubah lewat modal Rekonsiliasi Obat (titik-3 Daftar RI). --}}
            @php
                $statusRekonsiliasi = data_get($pengkajianDokter, 'anamnesa.' . RekonsiliasiObat::STATUS_KEY);
                $sudahDirekonsiliasi = RekonsiliasiObat::sudahDirekonsiliasi($statusRekonsiliasi);
            @endphp
            <div class="flex flex-wrap items-center gap-2">
                <x-badge :variant="$sudahDirekonsiliasi ? 'success' : 'warning'">{{ RekonsiliasiObat::teksStatus($statusRekonsiliasi) }}</x-badge>
                <span class="text-xs text-muted dark:text-gray-400">Ceklis diubah Apoteker lewat menu titik-3 Daftar RI.</span>
            </div>

            @if (!$isFormLocked && !$isReadOnlyByRole)
                {{-- Nama Obat · Dosis · Rute sebaris — pola sama dgn Rekonsiliasi Obat UGD --}}
                <div class="grid grid-cols-12 gap-2">
                    <div class="col-span-5">
                        <x-input-label value="Nama Obat" :required="true" class="truncate whitespace-nowrap" />
                        <x-rekonsiliasi-obat-combobox wire-model="formEntryRekonsiliasi.namaObat"
                            input-id="rekon-pdri-nama"
                        enter-action="document.getElementById('rekon-pdri-dosis')?.focus()" :error="$errors->has('formEntryRekonsiliasi.namaObat')"
                            :disabled="$isFormLocked || $isReadOnlyByRole" class="w-full px-2 mt-1" />
                        <x-input-error :messages="$errors->get('formEntryRekonsiliasi.namaObat')" class="mt-1" />
                    </div>

                    <div class="col-span-3">
                        <x-input-label value="Dosis" :required="true" class="truncate whitespace-nowrap" />
                        <x-text-input wire:model="formEntryRekonsiliasi.dosis"
                            id="rekon-pdri-dosis" x-on:keydown.enter.prevent="document.getElementById('rekon-pdri-rute')?.focus()" placeholder="1x1 tab" :error="$errors->has('formEntryRekonsiliasi.dosis')"
                            class="w-full px-2 mt-1" />
                        <x-input-error :messages="$errors->get('formEntryRekonsiliasi.dosis')" class="mt-1" />
                    </div>

                    <div class="col-span-4">
                        <x-input-label value="Rute" :required="true" class="truncate whitespace-nowrap" />
                        <x-select-input wire:model="formEntryRekonsiliasi.rute" id="rekon-pdri-rute"
                        x-on:keydown.enter.prevent="$wire.addRekonsiliasiObat().then(() => document.getElementById('rekon-pdri-nama')?.focus())" :error="$errors->has('formEntryRekonsiliasi.rute')"
                            class="w-full px-2 mt-1">
                            <option value="">—</option>
                            @foreach (\App\Support\RekonsiliasiObat::RUTE as $rute)
                                <option value="{{ $rute }}">{{ $rute }}</option>
                            @endforeach
                        </x-select-input>
                        <x-input-error :messages="$errors->get('formEntryRekonsiliasi.rute')" class="mt-1" />
                    </div>
                </div>

                {{-- Keputusan rekonsiliasi: label kiri, toggle kanan --}}
                <div class="pt-1 space-y-2 border-t border-hairline dark:border-gray-700">
                    <div class="flex items-center justify-between gap-3">
                        <x-input-label value="Dibawa Saat Ranap" :required="false" />
                        <x-toggle wire:model.live="formEntryRekonsiliasi.dibawaRanap" trueValue="Ya" falseValue="Tidak"
                            :label="($formEntryRekonsiliasi['dibawaRanap'] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak'" />
                    </div>

                    <div class="flex items-center justify-between gap-3">
                        <x-input-label value="Digunakan Saat Ranap" :required="false" />
                        <x-toggle wire:model.live="formEntryRekonsiliasi.digunakanRanap" trueValue="Ya" falseValue="Tidak"
                            :label="($formEntryRekonsiliasi['digunakanRanap'] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak'" />
                    </div>

                    <div class="flex items-center justify-between gap-3">
                        <x-input-label value="Lanjut Saat Pulang" :required="false" />
                        <x-toggle wire:model.live="formEntryRekonsiliasi.lanjutPulang" trueValue="Ya" falseValue="Tidak"
                            :label="($formEntryRekonsiliasi['lanjutPulang'] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak'" />
                    </div>
                </div>

                <x-primary-button type="button" wire:click="addRekonsiliasiObat" wire:loading.attr="disabled"
                    wire:target="addRekonsiliasiObat" class="justify-center gap-1.5 w-full">
                    <span wire:loading.remove wire:target="addRekonsiliasiObat" class="flex items-center gap-1.5">
                        <x-ikon nama="tambah" />
                        Tambah
                    </span>
                    <span wire:loading wire:target="addRekonsiliasiObat" class="flex items-center gap-1.5">
                        <x-loading class="w-4 h-4" /> Menyimpan...
                    </span>
                </x-primary-button>
            @endif

            {{-- Daftar obat — susunan kolom sama dgn Rekonsiliasi Obat UGD --}}
            <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                <table class="ds-table">
                    <thead>
                        <tr>
                            <th class="ds-c w-10">No</th>
                            <th>Obat (Dosis &middot; Rute)</th>
                            <th>Keterangan</th>
                            <th class="w-44">Petugas</th>
                            <th class="ds-c w-14">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($pengkajianDokter['anamnesa']['rekonsiliasiObat'] ?? [] as $index => $obat)
                            <tr wire:key="rekon-obat-ri-{{ $riHdrNo ?? 'new' }}-{{ $index }}">
                                @php
                                    $dosisRute = collect([$obat['dosis'] ?? null, $obat['rute'] ?? null])
                                        ->filter(fn($isi) => filled($isi))
                                        ->implode(' · ');
                                @endphp
                                <td class="ds-c ds-td-meta">{{ $index + 1 }}</td>
                                <td>
                                    <div class="ds-td-strong">{{ $obat['namaObat'] ?? '-' }}</div>
                                    @if ($dosisRute)
                                        <div class="text-muted dark:text-gray-400">{{ $dosisRute }}</div>
                                    @endif
                                </td>

                                {{-- Keputusan rekonsiliasi — tampil sebagai data saja (diisi lewat form Tambah). --}}
                                <td>
                                    <div class="space-y-1.5">
                                        @foreach ([['dibawaRanap', 'Dibawa saat ranap'], ['digunakanRanap', 'Digunakan saat ranap'], ['lanjutPulang', 'Lanjut saat pulang']] as [$kolom, $judul])
                                            @php $nilai = ($obat[$kolom] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak'; @endphp
                                            <div class="flex items-center justify-between gap-2">
                                                <span
                                                    class="text-muted dark:text-gray-400">{{ $judul }}</span>
                                                <span
                                                    class="font-medium {{ $nilai === 'Ya' ? 'text-success-deep dark:text-success' : 'text-muted-soft' }}">
                                                    {{ $nilai }}
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                </td>

                                {{-- Pencatat entri; untuk baris hasil prefill = petugas UGD.
                                     Baris lama (sebelum field ini ada) tampil '-'. --}}
                                <td>
                                    @if (filled($obat['petugasRekonsiliasi'] ?? null))
                                        <div class="ds-td-strong">{{ $obat['petugasRekonsiliasi'] }}</div>
                                        @if (filled($obat['tglRekonsiliasi'] ?? null))
                                            <div class="text-muted dark:text-gray-400">
                                                {{ $obat['tglRekonsiliasi'] }}</div>
                                        @endif
                                    @else
                                        <span class="text-muted-soft">-</span>
                                    @endif
                                </td>

                                <td class="ds-c">
                                    @if (!$isFormLocked && !$isReadOnlyByRole)
                                        <x-hapus-button :action="'removeRekonsiliasiObat(' . $index . ')'" title="Hapus Obat" :message="'Yakin hapus ' .
                                                ($obat['namaObat'] ?? 'obat ini') .
                                                ' dari daftar?'" />
                                    @else
                                        <span class="text-muted-soft">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <x-baris-kosong :kolom="5" :rapat="true">
                                {{ RekonsiliasiObat::teksDaftarKosong($statusRekonsiliasi) }}
                            </x-baris-kosong>
                        @endforelse
                    </tbody>
                </table>
            </div>

        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 2.1 — PEMERIKSAAN FISIK
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 2.1 — Pemeriksaan Fisik" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="false">
        <div class="mt-3">
            <x-textarea wire:model.live="pengkajianDokter.fisik" class="w-full" rows="5"
                :disabled="$isFormLocked || $isReadOnlyByRole" placeholder="Deskripsi pemeriksaan fisik status generalis..." />
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 2.2 — PEMERIKSAAN ANATOMI
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 2.2 — Pemeriksaan Anatomi" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">
        @php
            $anatomiList = PengkajianDokterRiOptions::ANATOMI;
        @endphp

        <div class="mt-4" x-data="{ activeTabAnatomi: '{{ array_key_first($anatomiList) }}' }">
            <div class="flex gap-4">

                {{-- SIDEBAR TABS --}}
                <div
                    class="w-44 shrink-0 overflow-y-auto max-h-80 rounded-lg border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-900">
                    @foreach ($anatomiList as $key => $label)
                        <button type="button" @click="activeTabAnatomi = '{{ $key }}'"
                            class="w-full text-left px-3 py-2.5 text-sm font-medium border-b border-hairline-soft dark:border-gray-700 transition-colors last:border-0"
                            :class="activeTabAnatomi === '{{ $key }}'
                                ?
                                'bg-brand text-white' :
                                'text-muted hover:bg-surface-soft hover:text-ink dark:text-gray-400 dark:hover:bg-gray-800'">
                            {{ strtoupper($label) }}
                        </button>
                    @endforeach
                </div>

                {{-- PANEL KONTEN --}}
                <div class="flex-1 min-w-0">
                    @foreach ($anatomiList as $key => $label)
                        @php
                            $kelainan =
                                $pengkajianDokter['anatomi'][$key]['kelainan'] ?? 'Tidak Diperiksa';
                        @endphp

                        {{-- ✅ x-data per panel agar kelainan Alpine reactive --}}
                        <div x-show="activeTabAnatomi === '{{ $key }}'" x-data="{ kelainan: '{{ $kelainan }}' }"
                            x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0"
                            x-transition:enter-end="opacity-100" class="space-y-3">

                            {{-- Kelainan --}}
                            <div>
                                <x-input-label :value="__(strtoupper($label) . ' — Kelainan')" />
                                <x-select-input x-on:change="kelainan = $event.target.value"
                                    wire:model.live="pengkajianDokter.anatomi.{{ $key }}.kelainan"
                                    :disabled="$isFormLocked || $isReadOnlyByRole" class="w-full mt-1">
                                    @foreach (PengkajianDokterRiOptions::KELAINAN as $nilaiKelainan => $labelKelainan)
                                        <option value="{{ $nilaiKelainan }}">{{ $labelKelainan }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('pengkajianDokter.anatomi.' . $key . '.kelainan')" class="mt-1" />
                            </div>

                            {{-- Deskripsi — ✅ reactive via Alpine state --}}
                            <div x-show="kelainan === 'Ada'" x-cloak>
                                <x-input-label value="Deskripsi Kelainan" />
                                <x-textarea
                                    wire:model.live="pengkajianDokter.anatomi.{{ $key }}.desc"
                                    placeholder="Deskripsi kelainan {{ $label }}..." :disabled="$isFormLocked || $isReadOnlyByRole"
                                    rows="4" class="w-full mt-1" />
                                <x-input-error :messages="$errors->get('pengkajianDokter.anatomi.' . $key . '.desc')" class="mt-1" />
                            </div>

                        </div>
                    @endforeach
                </div>

            </div>
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 3 — STATUS LOKALIS
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 3 — Status Lokalis" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="false">
        <div class="mt-3">
            <x-textarea wire:model.live="pengkajianDokter.statusLokalis.deskripsiGambar" class="w-full"
                rows="4" :disabled="$isFormLocked || $isReadOnlyByRole" placeholder="Deskripsi status lokalis..." />
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 4 — HASIL PEMERIKSAAN PENUNJANG
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 4 — Hasil Pemeriksaan Penunjang" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">
        <div class="mt-3 grid grid-cols-3 gap-3">
            <div>
                <x-input-label value="Laboratorium" />
                <x-textarea wire:model.live="pengkajianDokter.hasilPemeriksaanPenunjang.laboratorium"
                    class="w-full mt-1" rows="5" :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
            <div>
                <x-input-label value="Radiologi" />
                <x-textarea wire:model.live="pengkajianDokter.hasilPemeriksaanPenunjang.radiologi"
                    class="w-full mt-1" rows="5" :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
            <div>
                <x-input-label value="Penunjang Lain" />
                <x-textarea wire:model.live="pengkajianDokter.hasilPemeriksaanPenunjang.penunjangLain"
                    class="w-full mt-1" rows="5" :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 5 — DIAGNOSA & RENCANA
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 5 — Diagnosis & Rencana Terapi" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">
        <div class="mt-3 space-y-3">
            <div>
                <x-input-label value="Diagnosis Awal / Assessment" />
                <x-textarea wire:model.live="pengkajianDokter.diagnosaAssesment.diagnosaAwal"
                    class="w-full mt-1" rows="2" :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
            <div class="grid grid-cols-2 gap-3">
                @foreach (collect(PengkajianDokterRiOptions::RENCANA)->map(fn($label, $key) => ['key' => $key, 'label' => $label]) as $field)
                    <div>
                        <x-input-label value="{{ $field['label'] }}" />
                        <x-textarea wire:model.live="pengkajianDokter.rencana.{{ $field['key'] }}"
                            class="w-full mt-1" rows="2" :disabled="$isFormLocked || $isReadOnlyByRole" />
                    </div>
                @endforeach
            </div>
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 7 — RINGKASAN PASIEN PULANG
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 7 — Ringkasan Pasien Pulang" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">
        {{-- Kondisi Pulang + Instruksi Pulang + Kontrol Ke — satu baris --}}
        <div class="mt-3 grid grid-cols-1 md:grid-cols-3 gap-3 items-start">
            <div>
                <x-input-label value="Kondisi Saat Pulang" />
                <x-textarea wire:model.live="pengkajianDokter.ringkasanPasienPulang.kondisiPulang"
                    class="w-full mt-1" rows="3" :disabled="$isFormLocked || $isReadOnlyByRole"
                    placeholder="Deskripsi kondisi pasien saat pulang..." />
            </div>
            <div>
                <x-input-label value="Instruksi / Saran Pulang" />
                <x-textarea wire:model.live="pengkajianDokter.ringkasanPasienPulang.instruksiPulang"
                    class="w-full mt-1" rows="3" :disabled="$isFormLocked || $isReadOnlyByRole"
                    placeholder="Instruksi diet, aktivitas, obat pulang..." />
            </div>
            <div>
                <x-input-label value="Kontrol Ke" />
                <x-text-input wire:model.live="pengkajianDokter.ringkasanPasienPulang.kontrolKe"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole" placeholder="Poli / dokter tujuan kontrol..." />
            </div>
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════
    | BAGIAN 6 — TANDA TANGAN DOKTER
    ══════════════════════════════════════ --}}
    <x-border-form title="Bagian 6 — Tanda Tangan Dokter Pengkaji" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">
        <div class="mt-3">
            <x-signature.ttd-petugas :framed="false" :allowClear="false" :ttd="$pengkajianDokter['tandaTanganDokter']['dokterPengkaji'] ?? ''" :date="$pengkajianDokter['tandaTanganDokter']['jamDokterPengkaji'] ?? ''"
                :code="$pengkajianDokter['tandaTanganDokter']['dokterPengkajiCode'] ?? ''" :locked="$isFormLocked || $isReadOnlyByRole" :canSign="auth()
                    ->user()
                    ?->hasAnyRole(['Dokter', 'Admin'])" sign="setDokterPengkaji"
                nameLabel="Dokter Pengkaji" dateLabel="Jam TTD" signLabel="TTD Saya" />

            @if (!$isFormLocked && filled($pengkajianDokter['tandaTanganDokter']['dokterPengkaji'] ?? ''))
                @can('ri.dokumen.bukaKunci')
                    <div class="pt-2">
                        <x-confirm-button variant="warning-soft" action="bukaKunciTtd()" title="Buka Kunci TTD"
                            message="TTD dokter pengkaji akan dicabut dan harus ditandatangani ulang. Lanjutkan?"
                            confirmText="Ya, Buka Kunci" class="gap-1.5 whitespace-nowrap">
                            <x-ikon nama="buka-kunci" />
                            Buka Kunci TTD
                        </x-confirm-button>
                    </div>
                @endcan
            @endif
        </div>
    </x-border-form>


</div>

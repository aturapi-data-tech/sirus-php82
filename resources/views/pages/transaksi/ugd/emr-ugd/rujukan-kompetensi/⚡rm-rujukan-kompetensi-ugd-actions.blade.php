<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\BPJS\SisruteTrait;
use App\Support\RujukanKelompokLayanan;
use App\Support\RujukanKompetensiStatus;
use App\Support\RujukanKompetensiTampil;
use App\Http\Traits\SATUSEHAT\EncounterTrait;

new class extends Component {
    // EncounterTrait dipakai HANYA untuk membaca Encounter saat memastikan
    // kecocokan pasien sebelum kirim. Diperiksa: nol nama method & properti yang
    // bertabrakan dengan EmrUGDTrait.
    use EmrUGDTrait, EncounterTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    // Referensi kunjungan — TIDAK di-bind ke form
    /**
     * IRISAN dokumen: cabang `rujukanKompetensi` (isian tersimpan) + nilai rekam medis
     * yang dipakai menyiapkan kiriman SISRUTE/SATUSEHAT.
     */
    public array $rujukanKompetensi = [];
    public array $diagnosis = [];
    public string $regNoPasien = '';
    public string $drIdPasien = '';
    public string $kdPoliBpjs = '';
    public string $encounterId = '';
    public string $noKartuSep = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan + skalar yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->rujukanKompetensi = $data['rujukanKompetensi'] ?? [];
        $this->diagnosis = $data['diagnosis'] ?? [];
        $this->regNoPasien = (string) ($data['regNo'] ?? ($data['reg_no'] ?? ''));
        $this->drIdPasien = (string) ($data['drId'] ?? ($data['dr_id'] ?? ''));
        $this->kdPoliBpjs = (string) ($data['kdpolibpjs'] ?? '');
        $this->encounterId = (string) ($data['satusehat']['encounterId'] ?? '');
        $this->noKartuSep = preg_replace('/\D/', '', (string) ($data['sep']['reqSep']['request']['t_sep']['noKartu'] ?? ''));
        $this->catatStatusRujukan(
            RujukanKompetensiStatus::rujukanPoliSudahAda($data['rujukanKompetensi'] ?? []),
            RujukanKompetensiStatus::rujukanIgdRanapSudahAda($data['rujukanKompetensiFhir'] ?? []),
        );
    }

    /* ═══════════════════════════════════════
     | SATU JALUR PER KUNJUNGAN — selama rujukan IGD/Ranap (FHIR) sudah ada di
     | SATUSEHAT, kartu ini disembunyikan & pengiriman ditolak; lihat
     | App\Support\RujukanKompetensiStatus.
    ═══════════════════════════════════════ */
    public bool $rujukanIniSudahAda = false;
    public bool $rujukanLainSudahAda = false;
    public bool $statusRujukanSudahDibaca = false;

    private function catatStatusRujukan(bool $iniAktif, bool $lainAktif): void
    {
        // Status jalur ini berubah (terkirim / dibatalkan) → panel jalur lain di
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
        $data = $this->findDataUGD($this->rjNo);
        if (!empty($data)) {
            $this->muatDariDokumen($data);
        }
    }

    /** Guard server sebelum mengirim — dibaca ulang dari DB, bukan dari state layar. */
    private function tolakBilaAdaRujukanLain(): bool
    {
        $data = $this->findDataUGD($this->rjNo) ?? [];
        if (!RujukanKompetensiStatus::rujukanIgdRanapSudahAda($data['rujukanKompetensiFhir'] ?? [])) {
            return false;
        }
        $this->rujukanLainSudahAda = true;
        $this->dispatch('toast', type: 'error', message: 'Rujukan IGD/Rawat Inap lewat SATUSEHAT sudah dibuat untuk kunjungan ini — batalkan dulu di panel itu sebelum merujuk lewat BPJS.');
        return true;
    }

    // State rujukan kompetensi — dipersist ke node rujukanKompetensi di JSON RJ
    // supaya retry setelah gangguan BPJS/SATUSEHAT tidak perlu isi ulang.
    public array $formRujukan = [];

    // Pesan status per langkah (bukan toast — menetap di panel)
    public string $infoKriteria = '';
    // Alasan Kelompok Layanan kosong (gagal BPJS / memang tak ada) — tetap terbaca setelah toast hilang.
    public string $infoKelompokLayanan = '';
    public string $infoKandidat = '';
    public string $infoKirim = '';

    /* ═══════════════════════════════════════
     | MOUNT & DEFAULT
    ═══════════════════════════════════════ */
    public function mount(): void
    {
        $this->formRujukan = $this->defaultFormRujukan();
        if (empty($this->rjNo)) {
            return;
        }

        $data = $this->findDataUGD($this->rjNo);
        if (empty($data)) {
            return;
        }
        $this->muatDariDokumen($data);

        // Restore state tersimpan; merge di atas default supaya key baru tetap ada
        $tersimpan = $data['rujukanKompetensi'] ?? [];
        if (!empty($tersimpan) && is_array($tersimpan)) {
            $this->formRujukan = array_replace($this->defaultFormRujukan(), $tersimpan);
        } else {
            $this->prefillDariKunjungan();
        }

        if ($this->checkEmrUGDStatus($this->rjNo)) {
            $this->isFormLocked = true;
        }
    }

    /* ═══════════════════════════════════════
     | OPEN / CLOSE MODAL (pola modul-dokumen: kartu ringkas → tombol → x-modal)
    ═══════════════════════════════════════ */
    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }

        // Baca ulang saat dibuka: SEP/Encounter/diagnosa bisa terbit setelah panel
        // pertama kali dirender, jadi prasyarat harus dinilai dari data terkini.
        $data = $this->findDataUGD($this->rjNo);
        if (empty($data)) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan RJ tidak ditemukan.');
            return;
        }
        $this->muatDariDokumen($data);

        $tersimpan = $data['rujukanKompetensi'] ?? [];
        if (!empty($tersimpan) && is_array($tersimpan)) {
            $this->formRujukan = array_replace($this->defaultFormRujukan(), $tersimpan);
        }

        $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo);

        $this->dispatch('open-modal', name: 'rujukan-kompetensi-ugd-' . $this->rjNo);
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'rujukan-kompetensi-ugd-' . $this->rjNo);
    }

    private function defaultFormRujukan(): array
    {
        return [
            'kodeDiagnosa' => '',
            'diagnosaDesc' => '',
            'kodeSpesialis' => '',
            'kodeSarana' => '',
            'tglRencanaKunjungan' => Carbon::now(config('app.timezone'))->format('d/m/Y'),
            'poliRujukan' => '',
            'catatan' => '',
            // Kriteria — linkId DINAMIS per ICD-10, selalu dari server, jangan hardcode
            'kriteriaList' => [],
            'kriteriaSumber' => '',
            'kriteriaPilih' => '',
            'kriteriaIcd9' => '',
            'kriteriaIcd9Desc' => '',
            // Update BPJS 16/11/26 — masih OPSIONAL sampai cutoff bersama SATUSEHAT:
            // IdKelompokLayanan → GetFaskesRujukan; idKriteriaRujukan & idFaskesRujukan → Insert.
            // Kosong = tidak dikirim (bukan dikirim kosong).
            'kelompokLayananList' => [],
            'idKelompokLayanan' => '',
            'idKriteriaRujukan' => '',
            'idFaskesRujukan' => '',
            // Jejaring wilayah — dipilih lewat LOV kabupaten (rsmst_kabupatens, kode BPS
            // sama dengan administrative-area SATUSEHAT); bawaan wilayah kita sendiri
            'kodePropinsi' => '35',
            'namaPropinsi' => 'JAWA TIMUR',
            'kodeKabupaten' => '3504',
            'namaKabupaten' => 'TULUNGAGUNG',
            // Kandidat faskes
            'kandidatList' => [],
            'kandidatIdx' => null,
            // Hasil kirim — nomor WAJIB tersimpan di DB (syarat UAT)
            'hasil' => [],
        ];
    }

    private function prefillDariKunjungan(): void
    {
        $diagnosisPertama = collect($this->diagnosis)->first();
        $this->formRujukan['kodeDiagnosa'] = $diagnosisPertama['icdX'] ?? ($diagnosisPertama['diagId'] ?? '');
        $this->formRujukan['diagnosaDesc'] = $diagnosisPertama['diagDesc'] ?? '';
        $this->formRujukan['kodeSpesialis'] = $this->kdPoliBpjs;
    }

    /* ═══════════════════════════════════════
     | PRASYARAT — kotak merah "Data belum siap"
    ═══════════════════════════════════════ */
    public function prasyaratKurang(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }
        $kurang = [];
        if (empty(config('satusehat.organization_id'))) {
            $kurang[] = 'SATUSEHAT_ORGANIZATION_ID belum diset di server';
        }
        if (empty($this->nomorSep())) {
            $kurang[] = 'SEP kunjungan ini belum terbit';
        }
        if (empty($this->encounterUuid())) {
            $kurang[] = 'Encounter SATUSEHAT belum terkirim (menu Satu Sehat → Encounter)';
        }
        if (empty($this->patientUuid())) {
            $kurang[] = 'IHS Pasien (patient_uuid) kosong di Master Pasien';
        }
        if (empty($this->dokterUuid())) {
            $kurang[] = 'IHS Dokter (dr_uuid) kosong di Master Dokter';
        }
        // Yang dikirim ke BPJS adalah formRujukan.kodeDiagnosa — boleh diisi lewat LOV
        // "Cari Diagnosa Rujukan" tanpa menunggu diagnosa EMR. Diagnosa EMR hanya
        // dipakai sebagai pra-isi + chip pintasan, jadi JANGAN dijadikan syarat.
        if (empty($this->formRujukan['kodeDiagnosa'] ?? '')) {
            $kurang[] = 'Diagnosa rujukan belum dipilih (Langkah 1 — Cari Diagnosa Rujukan)';
        }
        return $kurang;
    }

    /**
     * Pastikan nomor kartu BPJS, IHS pasien, dan Encounter menunjuk PASIEN YANG SAMA
     * (skenario UAT TC03).
     *
     * Ketiganya memang diturunkan dari satu kunjungan, jadi seharusnya mustahil beda.
     * Yang dijaga di sini keadaan yang tetap mungkin: node JSON kunjungan tersalin dari
     * kunjungan lain, atau encounterId basi setelah data dibetulkan manual. Kalau lolos,
     * rujukan terbit ATAS NAMA PASIEN LAIN di BPJS dan SATUSEHAT sekaligus — kesalahan
     * yang mahal dibatalkan, jadi ongkos satu GET sebelum kirim itu murah.
     *
     * Sengaja TIDAK dipanggil dari prasyaratKurang(): method itu dievaluasi tiap render,
     * dan memanggil API di sana berarti satu HTTP call untuk setiap kali panel digambar.
     *
     * @return array<int, string> daftar ketidakcocokan; kosong = aman
     */
    private function pasienTidakCocok(): array
    {
        $masalah = [];

        // 1. Kartu BPJS — perbandingan lokal, tanpa panggilan keluar.
        $kartuPasien = preg_replace('/\D/', '', (string) (DB::table('rsmst_pasiens')
            ->where('reg_no', $this->regNoPasien)
            ->value('nokartu_bpjs') ?? ''));
        $kartuSep = $this->noKartuSep;
        if ($kartuPasien !== '' && $kartuSep !== '' && $kartuPasien !== $kartuSep) {
            $masalah[] = "No. kartu BPJS di SEP ({$kartuSep}) berbeda dari master pasien ({$kartuPasien})";
        }

        // 2. Encounter benar-benar milik IHS pasien ini — satu-satunya pemeriksaan
        //    yang harus menyeberang ke SATUSEHAT.
        $patientUuid = $this->patientUuid();
        $encounterUuid = $this->encounterUuid();
        if ($patientUuid === '' || $encounterUuid === '') {
            return $masalah; // sudah ditangkap prasyaratKurang()
        }

        try {
            $this->initializeSatuSehat();
            $encounter = $this->getEncounter($encounterUuid);
        } catch (\Throwable $e) {
            // Gagal memeriksa BUKAN berarti tidak cocok. Menolak kirim karena SATUSEHAT
            // sedang gangguan akan memblokir pelayanan tanpa alasan yang sah.
            return $masalah;
        }

        $subjek = str_replace('Patient/', '', (string) ($encounter['subject']['reference'] ?? ''));
        if ($subjek !== '' && $subjek !== $patientUuid) {
            $masalah[] = "Encounter {$encounterUuid} milik pasien {$subjek}, bukan {$patientUuid}";
        }

        return $masalah;
    }

    public function nomorSep(): string
    {
        // View UGD, bukan rsview_rjkasir — salah view = SEP selalu terbaca kosong
        // dan panel mentok di prasyarat walau SEP-nya sebenarnya sudah terbit.
        return (string) (DB::table('rsview_ugdkasir')->where('rj_no', $this->rjNo)->value('vno_sep') ?? '');
    }

    public function encounterUuid(): string
    {
        return $this->encounterId;
    }

    private function patientUuid(): string
    {
        $regNo = $this->regNoPasien;
        if ($regNo === '') {
            return '';
        }
        return (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    private function dokterUuid(): string
    {
        $drId = $this->drIdPasien;
        if ($drId === '') {
            return '';
        }
        return (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_uuid') ?? '');
    }

    /* ═══════════════════════════════════════
     | PILIH DIAGNOSA (dari daftar diagnosa EMR)
    ═══════════════════════════════════════ */
    public function pilihDiagnosa(int $index): void
    {
        $diagnosa = $this->diagnosis[$index] ?? null;
        if (!$diagnosa) {
            return;
        }
        $this->setDiagnosaRujukan($diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? ''), $diagnosa['diagDesc'] ?? '');
    }

    // LOV diagnosa (:blockHeader=false) — kode induk 3-karakter IKUT boleh dipilih:
    // 2026-09-11 N40 terbukti diterima SISRUTE, jadi blokir header dilepas sementara
    #[On('lov.selected.rujukanRajalDiagnosaUGD')]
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

    /**
     * LOV poli. Yang dikirim ke BPJS adalah kd_poli_bpjs, bukan poli_id kita.
     * Payload null = user menekan "Ubah" untuk mengosongkan; kolomnya ikut
     * dikosongkan supaya tak ada kode basi yang ikut terkirim.
     */
    /**
     * Kriteria "Tindakan Medis" menuntut kode ICD-9-CM, dan kode itu ikut menentukan
     * kandidat RS — salah ketik satu digit menghasilkan daftar kandidat yang keliru
     * tanpa pesan error. Karena itu dipilih lewat LOV master, bukan diketik bebas
     * (skenario UAT TC02 juga mensyaratkan "terdapat pencarian procedure ICD-9").
     */
    #[On('lov.selected.rujukanRajalIcd9UGD')]
    public function onLovIcd9Selected(string $target, array $payload): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $kode = trim((string) ($payload['proc_id'] ?? ''));
        if ($kode === '') {
            $this->dispatch('toast', type: 'error', message: 'Data tindakan tidak valid.');
            return;
        }
        $this->formRujukan['kriteriaIcd9'] = $kode;
        $this->formRujukan['kriteriaIcd9Desc'] = trim((string) ($payload['proc_desc'] ?? ''));
        // Kandidat lama dihitung dari kriteria yang lama — biarkan tampil akan
        // menyesatkan, jadi dikosongkan supaya petugas mencari ulang.
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->simpanDraft();
    }

    #[On('lov.cleared.rujukanRajalIcd9UGD')]
    public function onLovIcd9Cleared(string $target = ''): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->formRujukan['kriteriaIcd9'] = '';
        $this->formRujukan['kriteriaIcd9Desc'] = '';
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->simpanDraft();
    }

    #[On('lov.selected.rujukanRajalSpesialisUGD')]
    public function onLovSpesialisSelected(?array $payload = null, string $target = ''): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->formRujukan['kodeSpesialis'] = $this->kodeBpjsDariPayloadPoli($payload);
    }

    #[On('lov.selected.rujukanRajalPoliUGD')]
    public function onLovPoliRujukanSelected(?array $payload = null, string $target = ''): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->formRujukan['poliRujukan'] = $this->kodeBpjsDariPayloadPoli($payload);
    }

    /**
     * Tolak poli yang belum dipetakan ke BPJS — kalau dibiarkan lolos, kolomnya
     * terisi string kosong dan rujukan ditolak jauh di belakang tanpa petunjuk.
     */
    private function kodeBpjsDariPayloadPoli(?array $payload): string
    {
        if ($payload === null) {
            return '';
        }

        $kodeBpjs = strtoupper(trim((string) ($payload['kd_poli_bpjs'] ?? '')));
        if ($kodeBpjs === '') {
            $this->dispatch('toast', type: 'error',
                message: 'Poli "' . ($payload['poli_desc'] ?? '-') . '" belum punya Kode BPJS di Master Poli, jadi belum bisa dipakai untuk rujukan.');
            return '';
        }

        return $kodeBpjs;
    }

    /**
     * Kebalikannya: form menyimpan kode BPJS, sedangkan lov-poli minta poli_id.
     * Mengembalikan null bila kodenya tak ada di master (mis. data lama) —
     * LOV tampil kosong, tapi kodenya tetap ditampilkan di bawah kolom.
     */
    private function poliIdDariKodeBpjs(string $kodeBpjs): ?string
    {
        $kodeBpjs = strtoupper(trim($kodeBpjs));
        if ($kodeBpjs === '') {
            return null;
        }

        $poliId = DB::table('rsmst_polis')
            ->whereRaw('UPPER(TRIM(kd_poli_bpjs)) = ?', [$kodeBpjs])
            ->value('poli_id');

        return $poliId === null ? null : (string) $poliId;
    }

    // Dibaca dari blade sebagai $this->poliIdSpesialis / $this->poliIdPoliRujukan.
    // Sengaja BUKAN #[Computed]: nilainya harus ikut berubah begitu handler LOV
    // menulis ulang formRujukan di request yang sama.
    public function getPoliIdSpesialisProperty(): ?string
    {
        return $this->poliIdDariKodeBpjs((string) ($this->formRujukan['kodeSpesialis'] ?? ''));
    }

    public function getPoliIdPoliRujukanProperty(): ?string
    {
        return $this->poliIdDariKodeBpjs((string) ($this->formRujukan['poliRujukan'] ?? ''));
    }

    private function setDiagnosaRujukan(string $kodeDiagnosa, string $diagnosaDesc): void
    {
        $this->formRujukan['kodeDiagnosa'] = $kodeDiagnosa;
        $this->formRujukan['diagnosaDesc'] = $diagnosaDesc;
        // Diagnosa berubah → kriteria & kandidat lama tidak berlaku (linkId dinamis per ICD-10)
        $this->formRujukan['kelompokLayananList'] = [];
        $this->formRujukan['idKelompokLayanan'] = '';
        $this->formRujukan['idKriteriaRujukan'] = '';
        $this->formRujukan['idFaskesRujukan'] = '';
        $this->formRujukan['kriteriaList'] = [];
        $this->formRujukan['kriteriaSumber'] = '';
        $this->formRujukan['kriteriaPilih'] = '';
        $this->formRujukan['kriteriaIcd9'] = '';
        $this->formRujukan['kriteriaIcd9Desc'] = '';
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->infoKriteria = '';
        $this->infoKandidat = '';
        // Urutan form BPJS (16/11/26): Kelompok Layanan langsung menyusul Diagnosa.
        if (preg_match('/^[A-Z][0-9]{2}(\.[0-9]{1,2})?$/', $kodeDiagnosa)) {
            $this->muatKelompokLayanan($kodeDiagnosa);
        }
    }

    /* ═══════════════════════════════════════
     | LANGKAH 1 — AMBIL KRITERIA
    ═══════════════════════════════════════ */
    public function ambilKriteria(): void
    {
        $this->infoKriteria = '';
        $kode = trim($this->formRujukan['kodeDiagnosa'] ?? '');

        if (!preg_match('/^[A-Z][0-9]{2}(\.[0-9]{1,2})?$/', $kode)) {
            $this->dispatch('toast', type: 'error', message: "Kode diagnosa \"{$kode}\" bukan format ICD-10 (contoh N40 atau A02.0) — pilih lewat LOV.");
            return;
        }

        $respon = SisruteTrait::sisrute_get_kriteria_rujukan($kode, null, $this->encounterUuid())->getOriginalContent();
        $code = $respon['metadata']['code'] ?? 0;
        $message = $respon['metadata']['message'] ?? '';
        $data = $respon['response'] ?? [];

        if ($code != 200) {
            $this->dispatch('toast', type: 'error', message: "[{$code}] {$message}" . $this->hintKatalog($message));
            return;
        }

        // linkId dinamis per ICD-10 — beberapa bentuk response pernah terpantau
        $kriteria = $data['kriteriaRujukan'] ?? ($data['kriteria'] ?? ($data['response']['kriteriaRujukan'] ?? []));
        if (isset($kriteria['item']) && is_array($kriteria['item'])) {
            $kriteria = $kriteria['item'];
        }
        if (empty($kriteria) || !is_array($kriteria)) {
            $this->dispatch('toast', type: 'error', message: 'Response tidak memuat kriteria rujukan — kemungkinan gangguan pusat, coba lagi nanti.');
            return;
        }

        $this->formRujukan['kriteriaList'] = collect($kriteria)
            ->map(
                fn($item) => [
                    'linkId' => (string) ($item['linkId'] ?? ''),
                    'text' => (string) ($item['text'] ?? ''),
                    'type' => (string) ($item['type'] ?? 'boolean'),
                ],
            )
            ->filter(fn($item) => $item['linkId'] !== '')
            ->values()
            ->all();
        $this->formRujukan['kriteriaSumber'] = 'server';
        $this->formRujukan['kriteriaPilih'] = '';
        $this->formRujukan['kriteriaIcd9'] = '';
        $this->formRujukan['kriteriaIcd9Desc'] = '';
        // idKriteriaRujukan (wajib di Insert setelah cutoff) — letak pastinya belum didokumentasikan
        // BPJS, jadi dicari di puncak response; tidak ada = tidak dikirim.
        $this->formRujukan['idKriteriaRujukan'] = (string) ($data['idKriteriaRujukan'] ?? ($data['response']['idKriteriaRujukan'] ?? ''));
        $this->formRujukan['idFaskesRujukan'] = '';
        // Kelompok biasanya sudah dimuat saat diagnosa dipilih — jangan timpa pilihan petugas.
        if (empty($this->formRujukan['kelompokLayananList'])) {
            $this->muatKelompokLayanan($kode);
        }

        $this->simpanDraft();
        $this->infoKriteria = '✓ Kriteria dimuat dari server (' . count($this->formRujukan['kriteriaList']) . ' item). Pilih TEPAT SATU.';
    }

    /**
     * Pilihan Kelompok Layanan untuk diagnosa ini — WAJIB sejak info checkpoint 30/11/26.
     * Pemetaan per diagnosa dulu; satu pilihan → langsung dipakai, lebih → petugas memilih.
     * Diagnosa tak terpetakan/gagal → daftar lengkap 24 kelompok (dipilih manual). Keduanya
     * gagal → daftar kosong, Cari Faskes terkunci sampai Muat Ulang berhasil.
     */
    private function muatKelompokLayanan(string $kodeDiagnosa): void
    {
        $this->formRujukan['idKelompokLayanan'] = '';

        $hasil = RujukanKelompokLayanan::dariBpjs($kodeDiagnosa);
        $this->formRujukan['kelompokLayananList'] = $hasil['kelompokList'];
        $this->infoKelompokLayanan = $hasil['pesan'];

        if ($hasil['sumber'] === '') {
            $this->dispatch('toast', type: 'error', message: "Kelompok Layanan {$kodeDiagnosa} tidak dimuat: {$hasil['pesan']}");
            return;
        }

        if ($hasil['sumber'] === 'diagnosa' && count($hasil['kelompokList']) === 1) {
            $this->formRujukan['idKelompokLayanan'] = $hasil['kelompokList'][0]['id'];
        }
    }

    public function muatUlangKelompokLayanan(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $kodeDiagnosa = trim($this->formRujukan['kodeDiagnosa'] ?? '');
        if (!preg_match('/^[A-Z][0-9]{2}(\.[0-9]{1,2})?$/', $kodeDiagnosa)) {
            $this->dispatch('toast', type: 'error', message: 'Pilih diagnosa ICD-10 dulu lewat LOV.');
            return;
        }
        $this->muatKelompokLayanan($kodeDiagnosa);
        $this->updatedFormRujukanIdKelompokLayanan();
    }

    // Kelompok layanan ganti = kandidat lama dihitung dari kelompok lama.
    public function updatedFormRujukanIdKelompokLayanan(): void
    {
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->formRujukan['idFaskesRujukan'] = '';
        $this->infoKandidat = '';
    }

    /**
     * Wilayah dipilih sekali lewat LOV kabupaten — propinsinya ikut terisi, jadi
     * pasangan kode tak bisa tidak sinkron. rsmst_kabupatens memakai kode BPS tanpa
     * titik ('3504'/'35'), persis bentuk codeJejaringWilayah yang diminta gateway.
     */
    #[On('lov.selected.rujukanRajalWilayahUGD')]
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

        // Wilayah ganti = kandidat lama dihitung dari wilayah lama; membiarkannya
        // tampil justru menyesatkan (pola sama seperti ganti diagnosa/kriteria).
        $this->formRujukan['kandidatList'] = [];
        $this->formRujukan['kandidatIdx'] = null;
        $this->formRujukan['idFaskesRujukan'] = '';
        $this->infoKandidat = '';
    }

    /* ═══════════════════════════════════════
     | LANGKAH 2 — CARI FASKES (kandidat)
    ═══════════════════════════════════════ */
    private function bangunItemKriteria(): ?array
    {
        $terpilih = collect($this->formRujukan['kriteriaList'])->firstWhere('linkId', $this->formRujukan['kriteriaPilih']);
        if (!$terpilih) {
            return null;
        }

        // Validasi BPJS (Jul 2026): TEPAT SATU kriteria terisi; teks harus persis
        $jawaban = strtolower($terpilih['type']) === 'text' || str_contains(strtolower($terpilih['text']), 'tindakan') ? ['valueString' => trim($this->formRujukan['kriteriaIcd9'])] : ['valueBoolean' => true];

        return [
            'item' => [
                [
                    'linkId' => $terpilih['linkId'],
                    'text' => $terpilih['text'],
                    'answer' => [$jawaban],
                ],
            ],
        ];
    }

    /**
     * Tanggal Rujukan untuk DITAMPILKAN, format dd/mm/yyyy.
     *
     * Nilainya tak pernah diketik petugas: sebelum terkirim ia tanggal hari ini
     * — yaitu nilai yang AKAN dikirim sebagai `tglRujukan`; sesudah terkirim ia
     * dibaca dari hasil supaya rujukan lama tetap menampilkan tanggal aslinya,
     * bukan tanggal hari ini saat berkasnya dibuka lagi.
     *
     * Tersimpan sebagai 'Y-m-d' (bentuk yang diminta BPJS), ditampilkan
     * 'd/m/Y' mengikuti seluruh tanggal lain di layar ini.
     */
    public function tanggalRujukanTampil(): string
    {
        $tersimpan = trim((string) ($this->formRujukan['hasil']['tglRujukan'] ?? ''));

        if ($tersimpan === '') {
            return Carbon::now(config('app.timezone'))->format('d/m/Y');
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $tersimpan)->format('d/m/Y');
        } catch (\Throwable) {
            // Bentuk tak terduga dicetak apa adanya — lebih baik terbaca janggal
            // daripada hilang diam-diam dari dokumen rujukan.
            return $tersimpan;
        }
    }

    private function tglRencanaCarbon(): ?Carbon
    {
        try {
            return Carbon::createFromFormat('d/m/Y', $this->formRujukan['tglRencanaKunjungan'] ?? '');
        } catch (\Throwable) {
            return null;
        }
    }

    public function cariFaskes(): void
    {
        $this->infoKandidat = '';

        if (empty($this->formRujukan['kriteriaSumber'])) {
            $this->dispatch('toast', type: 'error', message: 'Ambil kriteria dari server dulu (Langkah 1).');
            return;
        }
        $itemKriteria = $this->bangunItemKriteria();
        if (!$itemKriteria) {
            $this->dispatch('toast', type: 'error', message: 'Pilih TEPAT SATU kriteria rujukan dulu.');
            return;
        }
        $terpilih = collect($this->formRujukan['kriteriaList'])->firstWhere('linkId', $this->formRujukan['kriteriaPilih']);
        if (isset($itemKriteria['item'][0]['answer'][0]['valueString']) && $itemKriteria['item'][0]['answer'][0]['valueString'] === '') {
            $this->dispatch('toast', type: 'error', message: "Kriteria \"{$terpilih['text']}\" butuh kode tindakan ICD-9-CM (menentukan kandidat RS).");
            return;
        }
        $tglRencana = $this->tglRencanaCarbon();
        if (!$tglRencana) {
            $this->dispatch('toast', type: 'error', message: 'Tanggal rencana kunjungan tidak valid (format dd/mm/yyyy).');
            return;
        }

        $idKelompokLayanan = (string) ($this->formRujukan['idKelompokLayanan'] ?? '');
        if (!ctype_digit($idKelompokLayanan) || !collect($this->formRujukan['kelompokLayananList'] ?? [])->contains('id', $idKelompokLayanan)) {
            $this->dispatch('toast', type: 'error', message: 'Kelompok Layanan wajib dipilih (di bawah Diagnosa) — bila daftarnya kosong, tekan Muat Ulang Kelompok Layanan.');
            return;
        }

        $payload = [
            'kodeFaskesSatuSehat' => (string) config('satusehat.organization_id'),
            'kodeSpesialis' => (string) ($this->formRujukan['kodeSpesialis'] ?? ''),
            'kodeSarana' => (string) ($this->formRujukan['kodeSarana'] ?? ''),
            'kodeDiagnosa' => (string) $this->formRujukan['kodeDiagnosa'],
            // Dua format tanggal berbeda memang aturan BPJS — jangan "dirapikan"
            'tglRencanaKunjungan' => $tglRencana->format('Y-m-d'),
            'estimasiRujuk' => $tglRencana->format('d-m-Y'),
            'kriteriaRujukan' => $itemKriteria,
            'codeJejaringWilayah' => [
                'kodePropinsi' => (string) $this->formRujukan['kodePropinsi'],
                'namaPropinsi' => (string) $this->formRujukan['namaPropinsi'],
                'kodeKabupaten' => (string) $this->formRujukan['kodeKabupaten'],
                'namaKabupaten' => (string) $this->formRujukan['namaKabupaten'],
            ],
            'encounter' => ['reference' => 'Encounter/' . $this->encounterUuid()],
        ];
        // IdKelompokLayanan (integer) — WAJIB sejak info checkpoint 30/11/26 (dijaga di atas).
        $payload['IdKelompokLayanan'] = (int) $this->formRujukan['idKelompokLayanan'];

        $respon = SisruteTrait::sisrute_get_faskes_rujukan($payload)->getOriginalContent();
        $code = $respon['metadata']['code'] ?? 0;
        $message = $respon['metadata']['message'] ?? '';
        $data = $respon['response'] ?? [];

        if ($code != 200) {
            $this->dispatch('toast', type: 'error', message: "[{$code}] {$message}" . $this->hintKatalog($message));
            return;
        }

        // Bentuk list kandidat dari gateway BPJS bervariasi — ambil array pertama yang cocok
        $mentah = collect([$data['faskes'] ?? null, $data['list'] ?? null, $data['faskesRujukan'] ?? null, is_array($data) && array_is_list($data) ? $data : null])->first(fn($kandidat) => is_array($kandidat) && $kandidat !== []);

        $this->formRujukan['kandidatList'] = collect($mentah ?? [])
            ->map(
                fn($faskes) => [
                    'kdppk' => (string) ($faskes['kdppk'] ?? ($faskes['bpjs-code'] ?? '')),
                    // Response memberi "Organization/100027716" — awalan WAJIB dibuang.
                    // Nilai ini dikirim sebagai kdppkSatuSehatTujuanRujukan, sedangkan
                    // kodeFaskesSatuSehat milik kita dikirim polos; kalau formatnya beda
                    // BPJS menolak dengan "PPK tidak ditemukan di pemetaan".
                    'kodeFaskesSatuSehat' => str_replace('Organization/', '', (string) ($faskes['kodeFaskesSatuSehat'] ?? ($faskes['kemkes-code'] ?? ''))),
                    // nmppk = NAMA faskes. Jangan pakai nmkc — itu nama kota/kabupaten,
                    // sehingga seluruh baris tampil sama ("TULUNGAGUNG").
                    'nama' => (string) ($faskes['nmppk'] ?? ($faskes['nama'] ?? ($faskes['display'] ?? ''))),
                    'kota' => (string) ($faskes['nmkc'] ?? ''),
                    'alamat' => (string) ($faskes['alamatPpk'] ?? ''),
                    'telp' => (string) ($faskes['telpPpk'] ?? ''),
                    'kelas' => (string) ($faskes['kelas'] ?? ($faskes['strata'] ?? '')),
                    'strata' => (string) ($faskes['strataSatuSehat'] ?? ''),
                    'distance' => (string) ($faskes['distance'] ?? ''),
                    'persentase' => (string) ($faskes['persentase'] ?? ''),
                    'kapasitas' => (string) ($faskes['kapasitas'] ?? ''),
                    'jmlRujuk' => (string) ($faskes['jmlRujuk'] ?? ''),
                    // Jadwal praktik poli tujuan pada tanggal rencana, mis. "Selasa: 09:00-10:50; 16:00-18:00".
                    // null dari BPJS = poli tak praktik hari itu (kapasitas/jmlRujuk ikut null) — RS-nya
                    // tetap muncul sebagai kandidat, jadi kosong WAJIB ditandai, bukan disembunyikan.
                    'jadwal' => trim((string) ($faskes['jadwal'] ?? '')),
                    // Tanggal yang DIPAKAI saat mencari — jadwal & kapasitas berlaku untuk
                    // tanggal ini, bukan tanggal rencana di form bila diubah sesudahnya.
                    'tglJadwal' => $tglRencana->format('d/m/Y'),
                ],
            )
            ->values()
            ->all();
        $this->formRujukan['kandidatIdx'] = null;
        // idFaskesRujukan = id hasil pencarian ini (puncak response, mis. "23a6e692-…"),
        // wajib ikut di Insert setelah cutoff 16/11/26.
        $this->formRujukan['idFaskesRujukan'] = (string) ($data['idFaskesRujukan'] ?? '');
        $this->simpanDraft();

        // Tanpa kandidat = memang tidak ada faskes yang cocok — bukan error
        $this->infoKandidat = empty($this->formRujukan['kandidatList']) ? 'Tidak ada kandidat faskes untuk kombinasi diagnosa/kriteria/wilayah ini. Diagnosa yang dinilai mampu ditangani sendiri memang tidak diberi kandidat.' : '✓ ' . count($this->formRujukan['kandidatList']) . ' kandidat ditemukan — pilih salah satu.';
    }

    // Kirim INDEKS, bukan string (argumen ber-& lewat wireClick rusak oleh double-escape)
    /**
     * Keadaan tiap langkah alur rujukan Rawat Jalan (SISRUTE). Dihitung dari data,
     * bukan disimpan — state tersendiri akan berbohong saat kandidat/kriteria
     * ter-reset karena diagnosa atau wilayah diganti.
     *
     * Hanya TIGA langkah: jalur BPJS tidak punya tahap persetujuan faskes tujuan
     * (accept/reject cuma berlaku untuk IGD & Ranap).
     */
    public function langkahRujukan(): array
    {
        $sudahKirim = !empty($this->formRujukan['hasil']['noRujukanSatuSehat']);
        $adaKandidat = ($this->formRujukan['kandidatIdx'] ?? null) !== null;
        $kriteriaTerisi = trim((string) $this->formRujukan['kriteriaPilih']) !== ''
            && ($this->formRujukan['kriteriaPilih'] !== 'tindakan' || trim((string) $this->formRujukan['kriteriaIcd9']) !== '');
        $dasarTerisi = trim((string) $this->formRujukan['kodeDiagnosa']) !== '' && $kriteriaTerisi;

        $keadaanLangkah = fn(bool $selesai, bool $aktif) => $selesai ? 'done' : ($aktif ? 'current' : 'todo');

        return [
            [
                'n' => 1,
                'title' => 'Diagnosa & Kriteria',
                'hint' => $dasarTerisi ? null : 'ambil kriteria lalu pilih satu',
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
                'title' => 'Kirim Rujukan',
                'hint' => $sudahKirim ? 'No. ' . $this->formRujukan['hasil']['noRujukanSatuSehat'] : 'terbit nomor BPJS & SATUSEHAT',
                'state' => $keadaanLangkah($sudahKirim, $adaKandidat),
            ],
        ];
    }

    public function pilihKandidat(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $kandidat = $this->formRujukan['kandidatList'][$index] ?? null;
        if (!$kandidat) {
            return;
        }
        // Kandidat tanpa kode BPJS (string "null"/kosong) tidak sah untuk rujukan BPJS
        if ($kandidat['kdppk'] === '' || strtolower($kandidat['kdppk']) === 'null') {
            $this->dispatch('toast', type: 'error', message: "\"{$kandidat['nama']}\" tidak punya kode PPK BPJS — tidak bisa jadi tujuan rujukan BPJS.");
            return;
        }

        // Menekan baris yang SUDAH terpilih = membatalkan pilihan, supaya
        // togglenya tidak cuma bisa menyala.
        if ($this->formRujukan['kandidatIdx'] === $index) {
            $this->formRujukan['kandidatIdx'] = null;
            $this->infoKandidat = '';
            return;
        }

        $this->formRujukan['kandidatIdx'] = $index;
        $this->infoKandidat = RujukanKompetensiTampil::infoTujuan($kandidat);
    }

    /* ═══════════════════════════════════════
     | LANGKAH 3 — KIRIM RUJUKAN
    ═══════════════════════════════════════ */
    #[Authorize('ugd.emr.kirimRujukanKompetensi')]
    public function kirimRujukan(): void
    {
        if ($this->tolakBilaAdaRujukanLain()) {
            return;
        }
        $this->infoKirim = '';

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat mengirim rujukan.');
            return;
        }
        $kurang = $this->prasyaratKurang();
        if (!empty($kurang)) {
            $this->dispatch('toast', type: 'error', message: 'Data belum siap: ' . implode('; ', $kurang) . '.');
            return;
        }
        $kandidat = $this->formRujukan['kandidatList'][$this->formRujukan['kandidatIdx'] ?? -1] ?? null;
        if (!$kandidat) {
            $this->dispatch('toast', type: 'error', message: 'Pilih kandidat faskes tujuan dulu (Langkah 2). Tujuan WAJIB dari daftar kandidat.');
            return;
        }
        $tidakCocok = $this->pasienTidakCocok();
        if (!empty($tidakCocok)) {
            $this->dispatch('toast', type: 'error', message: 'Data pasien tidak konsisten: ' . implode('; ', $tidakCocok) . '. Rujukan TIDAK dikirim.');
            return;
        }
        $itemKriteria = $this->bangunItemKriteria();
        $tglRencana = $this->tglRencanaCarbon();
        if (!$itemKriteria || !$tglRencana) {
            $this->dispatch('toast', type: 'error', message: 'Kriteria/tanggal rencana belum lengkap.');
            return;
        }

        $poliRujukan = trim($this->formRujukan['poliRujukan']) !== '' ? trim($this->formRujukan['poliRujukan']) : (string) ($this->formRujukan['kodeSpesialis'] ?? '');

        $payloadRujukan = [
            'noSep' => $this->nomorSep(),
            'tglRujukan' => Carbon::now(config('app.timezone'))->format('Y-m-d'),
            'tglRencanaKunjungan' => $tglRencana->format('Y-m-d'),
            // ppkDirujuk (BPJS) & kdppkSatuSehatTujuanRujukan WAJIB RS yang sama — dari kandidat
            'ppkDirujuk' => $kandidat['kdppk'],
            'jnsPelayanan' => '2',
            'catatan' => (string) ($this->formRujukan['catatan'] ?? ''),
            'diagRujukan' => (string) $this->formRujukan['kodeDiagnosa'],
            'tipeRujukan' => '0',
            'poliRujukan' => $poliRujukan,
            'user' => auth()->user()->name ?? 'Sirus',
            'satuSehatRujukan' => [
                'kodeFaskesSatuSehat' => (string) config('satusehat.organization_id'),
                'idPasienSatuSehat' => $this->patientUuid(),
                'kdppkSatuSehatTujuanRujukan' => $kandidat['kodeFaskesSatuSehat'],
                'kdDokterSatuSehat' => $this->dokterUuid(),
                // Di Insert: UUID polos tanpa prefix "Encounter/" (sample lapangan 09/07/26)
                'encounter' => ['reference' => $this->encounterUuid()],
                'patientInstruction' => 'Rujukan ke ' . $kandidat['nama'],
                'kriteriaRujukan' => $itemKriteria,
                'keteranganRujukan' => (string) ($this->formRujukan['catatan'] ?? ''),
                'codeJejaringWilayah' => [
                    'kodePropinsi' => (string) $this->formRujukan['kodePropinsi'],
                    'namaPropinsi' => (string) $this->formRujukan['namaPropinsi'],
                    'kodeKabupaten' => (string) $this->formRujukan['kodeKabupaten'],
                    'namaKabupaten' => (string) $this->formRujukan['namaKabupaten'],
                ],
            ],
        ];
        // Update 16/11/26: dua id ini wajib setelah cutoff; sebelum itu dikirim bila tersedia.
        foreach (['idKriteriaRujukan', 'idFaskesRujukan'] as $kunciId) {
            if (trim((string) ($this->formRujukan[$kunciId] ?? '')) !== '') {
                $payloadRujukan['satuSehatRujukan'][$kunciId] = (string) $this->formRujukan[$kunciId];
            }
        }

        $respon = SisruteTrait::sisrute_insert_rujukan($payloadRujukan)->getOriginalContent();
        $code = $respon['metadata']['code'] ?? 0;
        $message = $respon['metadata']['message'] ?? '';
        $data = $respon['response'] ?? [];

        if ($code != 200) {
            $this->dispatch('toast', type: 'error', message: "[{$code}] {$message}" . $this->hintKatalog($message));
            return;
        }

        $rujukan = $data['rujukan'] ?? $data;
        $hasil = [
            'noRujukan' => (string) ($rujukan['noRujukan'] ?? ''),
            'noRujukanSatuSehat' => (string) ($rujukan['noRujukanSatuSehat'] ?? ''),
            'serviceRequestId' => (string) ($rujukan['serviceRequestId'] ?? ''),
            'tglRujukan' => $payloadRujukan['tglRujukan'],
            'tujuanNama' => $kandidat['nama'],
            'tujuanPpk' => $kandidat['kdppk'],
            'tujuanSatuSehat' => $kandidat['kodeFaskesSatuSehat'],
            'tujuanAlamat' => $kandidat['alamat'],
            'idKelompokLayanan' => (string) ($this->formRujukan['idKelompokLayanan'] ?? ''),
            'idKriteriaRujukan' => (string) ($payloadRujukan['satuSehatRujukan']['idKriteriaRujukan'] ?? ''),
            'idFaskesRujukan' => (string) ($payloadRujukan['satuSehatRujukan']['idFaskesRujukan'] ?? ''),
            'dikirimOleh' => $payloadRujukan['user'],
            'dikirimPada' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
        ];

        // Sukses SEJATI = nomor SATUSEHAT terbit. Tanpa itu = gagal walau resource terbentuk
        if ($hasil['noRujukanSatuSehat'] === '') {
            $this->dispatch('toast', type: 'error', message: 'BPJS merespons 200 tapi nomor Rujukan SATUSEHAT tidak terbit — gangguan pusat yang dikenal (kambuhan). Data TIDAK disimpan; coba kirim ulang nanti.');
            return;
        }

        $this->formRujukan['hasil'] = $hasil;
        $this->simpanDraft('Kirim Rujukan Kompetensi → ' . $kandidat['nama'] . ' (No ' . $hasil['noRujukan'] . ' / SS ' . $hasil['noRujukanSatuSehat'] . ')');
        $this->infoKirim = '';
        $this->dispatch('toast', type: 'success', message: 'Rujukan terkirim. No BPJS ' . $hasil['noRujukan'] . ', No SATUSEHAT ' . $hasil['noRujukanSatuSehat']);
    }

    /* ═══════════════════════════════════════
     | HAPUS RUJUKAN (method DELETE di gateway)
    ═══════════════════════════════════════ */
    #[Authorize('ugd.emr.batalkanRujukanKompetensi')]
    public function hapusRujukan(): void
    {
        $noRujukan = $this->formRujukan['hasil']['noRujukan'] ?? '';
        if ($noRujukan === '' || $this->isFormLocked) {
            return;
        }

        // Blok satuSehatRujukan ikut dikirim — tanpa itu BPJS tak punya bahan untuk
        // membatalkan sisi SATUSEHAT-nya, dan ServiceRequest tertinggal hidup di sana
        // (gateway menolak: "satuSehatRujukan tidak boleh kosong", 11/09/26).
        // Semua nilainya dipungut dari hasil kirim yang tersimpan, bukan dirakit ulang
        // dari form: form bisa sudah berubah sejak rujukan dikirim.
        $hasil = $this->formRujukan['hasil'] ?? [];
        $satuSehatRujukan = array_filter([
            'kodeFaskesSatuSehat' => (string) config('satusehat.organization_id'),
            'idPasienSatuSehat' => $this->patientUuid(),
            'kdppkSatuSehatTujuanRujukan' => (string) ($hasil['tujuanSatuSehat'] ?? ''),
            'kdDokterSatuSehat' => $this->dokterUuid(),
            // UUID POLOS tanpa prefix "Encounter/" — sama seperti Insert
            'encounter' => ['reference' => $this->encounterUuid()],
            'patientInstruction' => 'Rujukan ke ' . (string) ($hasil['tujuanNama'] ?? ''),
            'keteranganRujukan' => (string) ($this->formRujukan['catatan'] ?? ''),
        ], fn($nilai) => $nilai !== '' && $nilai !== null && $nilai !== ['reference' => '']);

        $respon = SisruteTrait::sisrute_delete_rujukan($noRujukan, auth()->user()->name ?? 'Sirus', $satuSehatRujukan)->getOriginalContent();
        $code = $respon['metadata']['code'] ?? 0;
        $message = $respon['metadata']['message'] ?? '';

        if ($code != 200) {
            $this->dispatch('toast', type: 'error', message: "Hapus gagal [{$code}] {$message}" . $this->hintKatalog($message));
            return;
        }

        $hasilLama = $this->formRujukan['hasil'];
        $this->formRujukan['hasil'] = [];
        $this->simpanDraft('Hapus Rujukan Kompetensi No ' . ($hasilLama['noRujukan'] ?? '-'));
        $this->dispatch('toast', type: 'success', message: 'Rujukan dibatalkan/dihapus.');
    }

    /* ═══════════════════════════════════════
     | PERSIST STATE — retry tanpa isi ulang
    ═══════════════════════════════════════ */
    private function simpanDraft(?string $catatanAudit = null): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        try {
            DB::transaction(function () use ($catatanAudit) {
                $this->lockUGDRow($this->rjNo);
                $data = $this->findDataUGD($this->rjNo) ?? [];
                if (empty($data)) {
                    return;
                }
                $data['rujukanKompetensi'] = $this->formRujukan;
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
                if ($catatanAudit) {
                    $this->appendAdminLogUGD((int) $this->rjNo, $catatanAudit, 'MR');
                }
            });
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan state rujukan: ' . $e->getMessage());
        }
    }

    /* ═══════════════════════════════════════
     | KATALOG ERROR → hint (docs/rujukan-kompetensi.md §4)
    ═══════════════════════════════════════ */
    private function hintKatalog(string $pesan): string
    {
        $pesanKecil = strtolower($pesan);
        $hint = match (true) {
            str_contains($pesanKecil, 'not registered for this service') => 'Cons-ID belum didaftarkan untuk service SISRUTE — ajukan aktivasi ke BPJS (bukan bug aplikasi).',
            str_contains($pesanKecil, 'consumer id is expired') => 'Masa berlaku Cons-ID habis — ajukan reaktivasi/extend ke BPJS (form pengajuan cons-id, keterangan "reaktivasi"); bukan bug aplikasi.',
            str_contains($pesanKecil, 'index was out of range') => 'Mapping faskes BPJS↔SATUSEHAT belum ada, atau kode faskes SATUSEHAT salah — lapor minta mapping.',
            str_contains($pesanKecil, 'tidak mengandung kriteria'), str_contains($pesanKecil, 'tidak mengandung faskes') => 'Cek ICD-10 sudah 4-karakter; kalau banyak faskes kena serentak = gangguan pusat, coba lagi nanti.',
            str_contains($pesanKecil, 'linkid') => 'Kriteria kedaluwarsa — klik Muat Ulang Kriteria lalu pilih ulang.',
            str_contains($pesanKecil, 'salah satu dari') => 'Hanya boleh TEPAT SATU kriteria terisi.',
            str_contains($pesanKecil, 'pemetaan') || str_contains($pesanKecil, 'tidak sesuai dengan ppk') => 'Pasangan kode BPJS↔SATUSEHAT tujuan tidak konsisten / RS belum termapping — pilih ulang dari kandidat.',
            str_contains($pesanKecil, 'gagal mendapatkan nomor rujukan') => 'Gangguan penerbitan nomor di pusat (dikenal kambuhan) — coba kirim ulang nanti, bukti otomatis terekam.',
            str_contains($pesanKecil, 'decimal') => 'Bug sisi pusat (dikenal sejak 11/08/2026) — tunggu perbaikan BPJS/SATUSEHAT.',
            str_contains($pesanKecil, 'nosep tidak ditemukan') => 'SEP belum sinkron di server BPJS — cek SEP lalu coba lagi.',
            str_contains($pesanKecil, 'coba lagi nanti'), str_contains($pesanKecil, 'tidak dapat dihubungi'), str_contains($pesanKecil, 'koneksi') => 'Gangguan jaringan BPJS/SATUSEHAT — data isian tersimpan, cukup klik ulang nanti.',
            default => '',
        };
        return $hint !== '' ? " — {$hint}" : '';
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
            jalur: 'ugd',
            noKunjungan: (string) $this->rjNo,
            node: 'rujukanKompetensi');
    }
};
?>

<div>
    {{-- ══ KARTU RINGKAS (inline di tab Tindak Lanjut) ══ --}}
    @php $sudahTerkirim = !empty($formRujukan['hasil']['noRujukanSatuSehat']); @endphp

    @if ($rujukanLainSudahAda && !$rujukanIniSudahAda)
        {{-- Satu jalur per kunjungan: rujukan IGD/Ranap (FHIR) sudah ada di SATUSEHAT. --}}
        <p class="px-4 py-3 text-sm border text-muted border-hairline rounded-xl bg-canvas dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400">
            Rujukan ke <b>poli RS lain lewat BPJS</b> tidak ditampilkan: rujukan IGD/Rawat Inap lewat SATUSEHAT sudah dibuat
            untuk kunjungan ini. Batalkan dulu di panel itu bila ingin merujuk lewat BPJS.
        </p>
    @else

    <div class="p-5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
        <div class="flex flex-col gap-3">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2 min-w-0">
                    <svg class="w-5 h-5 text-indigo-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 15L12 18.75 15.75 15m-7.5-6L12 5.25 15.75 9" />
                    </svg>
                    <h3 class="text-base font-semibold text-ink dark:text-gray-200">
                        Rujukan Berbasis Kompetensi — Poli RS Lain (BPJS SISRUTE)
                    </h3>
                    @if ($sudahTerkirim)
                        <x-badge variant="success">Terkirim</x-badge>
                    @else
                        <x-badge variant="warning">Belum dikirim</x-badge>
                    @endif
                </div>

                <div class="flex shrink-0">
                    <x-primary-button type="button" wire:click="openModal" wire:loading.attr="disabled"
                        wire:target="openModal" :disabled="!$rjNo" class="gap-2">
                        <span wire:loading.remove wire:target="openModal" class="flex items-center gap-1.5">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                            </svg>
                            {{ $sudahTerkirim ? 'Lihat Rujukan' : 'Buat Rujukan' }}
                        </span>
                        <span wire:loading wire:target="openModal" class="flex items-center gap-1.5">
                            <x-loading class="w-4 h-4" /> Memuat...
                        </span>
                    </x-primary-button>
                </div>
            </div>

            <p class="text-base text-muted dark:text-gray-400">
                Rujukan pasien UGD ke poli RS lain lewat BPJS (vclaim-sisrute-rest), yang meneruskannya
                ke SATUSEHAT. Alurnya tiga langkah: ambil kriteria sesuai diagnosa, cari kandidat faskes, lalu kirim.
            </p>

            @if ($sudahTerkirim)
                <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-muted dark:text-gray-400">
                    <span>No. Rujukan BPJS: <strong class="text-ink dark:text-gray-200">{{ $formRujukan['hasil']['noRujukan'] ?? '-' }}</strong></span>
                    <span>No. SATUSEHAT: <strong class="text-ink dark:text-gray-200">{{ $formRujukan['hasil']['noRujukanSatuSehat'] }}</strong></span>
                </div>
            @endif
        </div>
    </div>
    @endif

    {{-- ══ MODAL FORMULIR ══ --}}
    <x-modal name="rujukan-kompetensi-ugd-{{ $rjNo }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-[calc(100vh-8rem)]">

            {{-- HEADER --}}
            <div class="px-6 py-5 border-b border-hairline dark:border-gray-700">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex items-center gap-3">
                        <div class="flex items-center justify-center w-8 h-8 rounded-lg bg-indigo-500/10">
                            <svg class="w-5 h-5 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 15L12 18.75 15.75 15m-7.5-6L12 5.25 15.75 9" />
                            </svg>
                        </div>
                        <div>
                            <h2 class="text-lg font-semibold text-ink dark:text-gray-100">Rujukan Berbasis Kompetensi</h2>
                            <p class="mt-0.5 text-xs text-muted dark:text-gray-400">
                                UGD → poli RS lain · lewat BPJS (SISRUTE) yang meneruskan ke SATUSEHAT
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        @if ($sudahTerkirim)
                            <x-badge variant="success">Terkirim</x-badge>
                        @endif
                        {{-- Tombol tutup di pojok kanan header, pola x-icon-button
                             yang dipakai modal modul-dokumen. --}}
                        <x-icon-button color="gray" type="button" wire:click="closeModal" title="Tutup">
                            <span class="sr-only">Tutup</span>
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd"
                                    d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z"
                                    clip-rule="evenodd" />
                            </svg>
                        </x-icon-button>
                    </div>
                </div>
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">
                    {{-- Siapa pasiennya — rujukan terbit atas nama orang, dan
                         modal ini penuh isian teknis yang tak menyebut nama sama sekali. --}}
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                        wire:key="rujukan-kompetensi-ugd-display-pasien-{{ $rjNo ?? 'init' }}" />

    {{-- PRASYARAT --}}
    @php $prasyaratKurang = $this->prasyaratKurang(); @endphp

    {{-- HASIL (sudah terkirim) --}}
    @if (!empty($formRujukan['hasil']['noRujukanSatuSehat']))
        {{-- Tema bingkai standar (x-border-form): canvas + border hairline + judul hijau brand --}}
        <x-border-form class="text-sm">
            <div class="space-y-3">
            {{-- Judul + aksi sebaris: Cetak (Surat Pengantar + Resume Klinis, wajib untuk SEMUA rujukan;
                 komponen cetaknya headless di halaman EMR) langsung terlihat tanpa scroll. --}}
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="flex items-center gap-2 ds-form-title"><x-badge variant="success">Terkirim</x-badge>Rujukan sudah terkirim</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-cetak-button wire:click="cetakSuratRujukan" label="Cetak Surat Rujukan" />
                    @if (!$isFormLocked && auth()->user()?->can('ugd.emr.batalkanRujukanKompetensi'))
                        <x-hapus-button action="hapusRujukan()" title="Batalkan Rujukan" label="Batalkan Rujukan"
                            message="Rujukan ini dibatalkan/dihapus di BPJS & SATUSEHAT. Lanjutkan?" confirmText="Ya, Batalkan" />
                    @endif
                </div>
            </div>
            <x-rujukan-kompetensi.ringkasan-terkirim :form="$formRujukan" jalur="sisrute" :tanggalRujukan="$this->tanggalRujukanTampil()" :noSep="$this->nomorSep()" :encounterId="$this->encounterUuid()" />
            @if ($infoKirim !== '')
                <p class="pt-1 text-red-700 dark:text-red-300">{{ $infoKirim }}</p>
            @endif
            </div>
        </x-border-form>
    @else

    {{-- Panduan pemakaian — komponen bersama; varian SISRUTE (tanpa persetujuan). --}}
    <div class="mb-3">
        <x-rujukan-kompetensi.panduan-kirim jalur="sisrute" :jalurGanda="false" />
    </div>

    {{-- Prasyarat & penanda langkah disandingkan: keduanya keterangan keadaan,
         bukan isian — ditumpuk ke bawah cuma mendorong formulir menjauh. --}}
    <div class="grid items-start grid-cols-1 gap-3 mb-3 lg:grid-cols-2">
        @if (!empty($prasyaratKurang) && empty($formRujukan['hasil']['noRujukanSatuSehat']))
            <div x-data="{ buka: false }"
                class="overflow-hidden text-sm border border-red-200 rounded-lg bg-red-50 dark:bg-red-950 dark:border-red-900">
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
                    <li class="list-none -ml-4 pt-1 text-xs">Langkah 1 (Ambil Kriteria) &amp; 2 (Cari Kandidat) tetap bisa dijalankan sambil melengkapi ini.</li>
                </ul>
            </div>
        @endif
        {{-- Penanda langkah — buka-tutup, default tertutup: yang dibutuhkan sehari-hari
             cuma "sedang di langkah apa", dan itu sudah tertulis di kepalanya. --}}
        <div x-data="{ buka: false }"
            class="overflow-hidden bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
            <button type="button" x-on:click="buka = !buka"
                class="flex items-center justify-between w-full gap-2 px-3 py-2 text-sm font-semibold text-left text-gray-700 dark:text-gray-200">
                <span>Langkah: <span class="font-normal text-muted dark:text-gray-400">{{ collect($this->langkahRujukan())->firstWhere('state', 'current')['title'] ?? (collect($this->langkahRujukan())->contains(fn($l) => $l['state'] === 'error') ? 'ada yang ditolak' : 'selesai') }}</span></span>
                <svg class="w-4 h-4 transition-transform shrink-0" x-bind:class="buka && 'rotate-180'"
                    fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                </svg>
            </button>
            <div x-show="buka" x-cloak class="px-3 pb-3 overflow-x-auto">
                <x-stepper :steps="$this->langkahRujukan()" />
            </div>
    </div>
    </div>

        {{-- Tiga langkah sejajar kiri→kanan; menumpuk kembali di layar < 1280px --}}
        <div class="grid items-start grid-cols-1 gap-4 xl:grid-cols-3">

        {{-- LANGKAH 1 — DIAGNOSA & KRITERIA --}}
        <div class="p-3 space-y-3 bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
            <p class="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200"><x-step-number :n="1" /><span class="ml-0.5">Diagnosa &amp; Kriteria Rujukan</span></p>

            {{-- Pilih diagnosa dari EMR --}}
            <div class="flex flex-wrap gap-2">
                @forelse ($diagnosis as $indexDiagnosa => $diagnosa)
                    @php $kodeIni = $diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? ''); @endphp
                    <button type="button" wire:click="pilihDiagnosa({{ $indexDiagnosa }})" @disabled($isFormLocked)
                        class="px-2 py-1 text-xs rounded-lg border {{ $formRujukan['kodeDiagnosa'] === $kodeIni ? 'bg-indigo-600 text-white border-transparent' : 'bg-canvas text-gray-700 border-hairline dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600' }}">
                        {{ $kodeIni }} {{ \Illuminate\Support\Str::limit($diagnosa['diagDesc'] ?? '', 28) }}
                    </button>
                @empty
                    <p class="text-sm text-muted-soft">Belum ada diagnosa EMR.</p>
                @endforelse
            </div>

            {{-- LOV diagnosa — pencarian bebas; kode induk 3-karakter ikut boleh (N40 diterima SISRUTE 2026-09-11) --}}
            <div class="max-w-md">
                <livewire:lov.diagnosa.lov-diagnosa label="Cari Diagnosa Rujukan (ICD-10)" :blockHeader="false"
                    target="rujukanRajalDiagnosaUGD"
                        :initialDiagnosaId="$formRujukan['kodeDiagnosa'] ?: null" :disabled="$isFormLocked"
                    wire:key="lov-diagnosa-rujukan-kompetensi-{{ $rjNo }}" />
                    <p class="mt-1 text-xs text-muted-soft">Pilih kode paling spesifik; kode induk 3-karakter (mis. N40) juga diterima. @if (filled($formRujukan['kodeDiagnosa'] ?? ''))<span class="font-mono font-semibold text-ink dark:text-gray-200">Kode terkirim: {{ $formRujukan['kodeDiagnosa'] }}</span>@endif</p>
                </div>

                {{-- Kelompok Layanan — WAJIB (info checkpoint SATUSEHAT Rujukan 30/11/26); urutan form BPJS: tepat di bawah Diagnosa --}}
                <div>
                    <x-input-label value="Kelompok Layanan" :required="true" class="mb-1" />
                    @if (!empty($formRujukan['kelompokLayananList']))
                        <x-select-input wire:model.live="formRujukan.idKelompokLayanan" :disabled="$isFormLocked" class="w-full">
                            <option value="">— pilih kelompok layanan —</option>
                            @foreach ($formRujukan['kelompokLayananList'] as $kelompok)
                                <option value="{{ $kelompok['id'] }}">{{ $kelompok['nama'] ?: 'Kelompok ' . $kelompok['id'] }} ({{ $kelompok['id'] }})</option>
                            @endforeach
                        </x-select-input>
                        <p class="mt-1 text-xs text-muted-soft">Dikirim sebagai IdKelompokLayanan saat mencari faskes — membuka RS strata di atasnya bila kapasitas penuh.</p>
                        @if ($infoKelompokLayanan !== '')
                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-400">{{ $infoKelompokLayanan }}</p>
                        @endif
                    @else
                        @if ($infoKelompokLayanan !== '')
                            <p class="text-xs text-red-700 dark:text-red-400">{{ $infoKelompokLayanan }}</p>
                        @else
                            <p class="text-xs text-muted-soft">Dimuat dari BPJS setelah diagnosa dipilih.</p>
                        @endif
                        @if (!$isFormLocked && filled($formRujukan['kodeDiagnosa'] ?? ''))
                            <x-secondary-button type="button" wire:click="muatUlangKelompokLayanan" wire:loading.attr="disabled"
                                wire:target="muatUlangKelompokLayanan" class="mt-1">
                                <x-ikon nama="muat-ulang" /> Muat Ulang Kelompok Layanan
                            </x-secondary-button>
                        @endif
                    @endif
                </div>

                <div class="grid grid-cols-1 gap-3">
                <div>
                    <x-input-label value="Tgl Rencana Kunjungan" class="mb-1" />
                    <x-text-input wire:model.blur="formRujukan.tglRencanaKunjungan" placeholder="dd/mm/yyyy"
                        :disabled="$isFormLocked" class="w-full" />
                    <p class="mt-1 text-xs text-muted-soft">Boleh hari ini.</p>
                </div>
                {{-- Tanggal Rujukan tak bisa diketik — ia terisi saat Kirim Rujukan
                     ditekan. Ditampilkan tetap sebagai label supaya petugas tahu
                     tanggal apa yang menempel di dokumen rujukannya. --}}
                <div>
                    <x-input-label value="Tanggal Rujukan" class="mb-1" />
                    <x-text-input :value="$this->tanggalRujukanTampil()" disabled readonly class="w-full" />
                    <p class="mt-1 text-xs text-muted-soft">
                        {{ empty($formRujukan['hasil']['tglRujukan'])
                            ? 'Terisi otomatis saat Kirim Rujukan ditekan.'
                            : 'Tanggal terbitnya rujukan ini.' }}
                    </p>
                </div>
            </div>

            <div class="flex flex-col items-start gap-2">
                <x-secondary-button type="button" wire:click="ambilKriteria" wire:loading.attr="disabled"
                    wire:target="ambilKriteria" :disabled="$isFormLocked">
                    <span wire:loading.remove wire:target="ambilKriteria">
                        {{ $formRujukan['kriteriaSumber'] === 'server' ? '🔄 Muat Ulang Kriteria' : '⬇ Ambil Kriteria dari Server' }}
                    </span>
                    <span wire:loading wire:target="ambilKriteria" class="inline-flex items-center gap-1"><x-loading /> Memuat kriteria...</span>
                </x-secondary-button>
                @if ($formRujukan['kriteriaSumber'] === 'server')
                    <span class="px-2 py-0.5 text-xs text-green-800 bg-green-100 rounded-full dark:bg-green-900 dark:text-green-200">✓ Dari Server</span>
                @else
                    <span class="px-2 py-0.5 text-xs text-amber-800 bg-amber-100 rounded-full dark:bg-amber-900 dark:text-amber-200">⚠ Belum dimuat</span>
                @endif
            </div>
            @if ($infoKriteria !== '')
                <p class="text-sm {{ str_starts_with($infoKriteria, '✓') ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}">{{ $infoKriteria }}</p>
            @endif

            {{-- Radio kriteria — TEPAT SATU --}}
            @if (!empty($formRujukan['kriteriaList']))
                <div class="space-y-2">
                    <x-input-label value="Kriteria Rujukan" class="mb-1" />
                    <p class="text-xs text-muted-soft">Pilih <b>tepat satu</b> kriteria:</p>
                    {{-- satu kolom: kartu radio ini kini tinggal 1/3 lebar layar --}}
                    <div class="grid grid-cols-1 gap-2">
                        @foreach ($formRujukan['kriteriaList'] as $kriteria)
                            <x-radio-button :label="$kriteria['text'] . ' — linkId ' . $kriteria['linkId']"
                                :value="$kriteria['linkId']" name="kriteriaPilih-{{ $rjNo }}"
                                wire:model.live="formRujukan.kriteriaPilih" :disabled="$isFormLocked" />
                        @endforeach
                    </div>
                    @php
                        $kriteriaTerpilih = collect($formRujukan['kriteriaList'])->firstWhere('linkId', $formRujukan['kriteriaPilih']);
                        $butuhIcd9 = $kriteriaTerpilih && (strtolower($kriteriaTerpilih['type']) === 'text' || str_contains(strtolower($kriteriaTerpilih['text']), 'tindakan'));
                    @endphp
                    @if ($butuhIcd9)
                        <div class="max-w-md space-y-2">
                            <livewire:lov.procedure.lov-procedure label="Cari Tindakan Rujukan (ICD-9-CM)"
                                target="rujukanRajalIcd9UGD" :disabled="$isFormLocked"
                                wire:key="lov-procedure-rujukan-kompetensi-{{ $rjNo }}" />
                            <div>
                                <x-input-label value="Kode Tindakan ICD-9-CM" class="mb-1" />
                                <x-text-input wire:model.live="formRujukan.kriteriaIcd9" :disabled="true" class="w-full" />
                                @if (filled($formRujukan['kriteriaIcd9Desc'] ?? ''))
                                    <p class="mt-1 text-xs text-body dark:text-gray-300">{{ $formRujukan['kriteriaIcd9Desc'] }}</p>
                                @endif
                                <p class="mt-1 text-xs text-muted-soft">Harus valid &amp; sesuai diagnosa — menentukan kandidat RS.</p>
                            </div>
                        </div>
                    @endif
                </div>

                <div>
                    <livewire:lov.poli.lov-poli label="Kode Spesialis (poli BPJS)"
                        target="rujukanRajalSpesialisUGD"
                        :initialPoliId="$this->poliIdSpesialis" :disabled="$isFormLocked"
                        wire:key="lov-poli-spesialis-rajal-ugd-{{ $rjNo }}" />
                    <p class="mt-1 text-xs text-muted-soft">
                        Dipakai untuk <b>mencari RS</b> yang punya spesialis ini. Terisi otomatis dari poli kunjungan;
                        ganti bila spesialis yang dicari berbeda.
                        @if (filled($formRujukan['kodeSpesialis']))
                            <span class="font-mono font-semibold text-ink dark:text-gray-200">Kode terkirim: {{ $formRujukan['kodeSpesialis'] }}</span>
                        @endif
                    </p>
                </div>
                {{-- Wilayah dipilih sekali lewat LOV kabupaten — propinsinya ikut
                     terisi, jadi pasangan kode tak bisa lagi tidak sinkron. --}}
                <div>
                    <livewire:lov.kabupaten.lov-kabupaten label="Jejaring Wilayah Rujukan (Kab/Kota)"
                        target="rujukanRajalWilayahUGD" :initialKabId="$formRujukan['kodeKabupaten'] ?: null"
                        :readonly="$isFormLocked"
                        wire:key="lov-wilayah-rujukan-rajal-ugd-{{ $rjNo }}" />
                    <p class="mt-1 text-xs text-muted-soft">
                        Terpilih:
                        <strong>{{ $formRujukan['namaKabupaten'] ?: '-' }}</strong>
                        ({{ $formRujukan['kodeKabupaten'] ?: '-' }})
                        &middot; Prov. <strong>{{ $formRujukan['namaPropinsi'] ?: '-' }}</strong>
                        ({{ $formRujukan['kodePropinsi'] ?: '-' }})
                    </p>
                </div>
            @endif
        </div>

        {{-- LANGKAH 2 — KANDIDAT FASKES --}}
        <div class="p-3 space-y-3 bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
            <div class="flex flex-col items-start gap-2">
                <p class="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200"><x-step-number :n="2" /><span class="ml-0.5">Kandidat Faskes Tujuan</span></p>
                <x-secondary-button type="button" wire:click="cariFaskes" wire:loading.attr="disabled"
                    wire:target="cariFaskes" :disabled="$isFormLocked">
                    <span wire:loading.remove wire:target="cariFaskes">🔍 Cari Faskes</span>
                    <span wire:loading wire:target="cariFaskes" class="inline-flex items-center gap-1"><x-loading /> Mencari...</span>
                </x-secondary-button>
            </div>
            @if ($infoKandidat !== '')
                <p class="text-sm {{ str_starts_with($infoKandidat, '✓') || str_starts_with($infoKandidat, 'Tujuan:') ? 'text-green-700 dark:text-green-300' : 'text-muted-soft' }}">{{ $infoKandidat }}</p>
            @endif

            <x-rujukan-kompetensi.kandidat-tabel :rows="$formRujukan['kandidatList']"
                :selectedIndex="$formRujukan['kandidatIdx']" :disabled="$isFormLocked" :requireBpjs="true" />
        </div>

        {{-- LANGKAH 3 — KIRIM --}}
        <div class="p-3 space-y-3 bg-canvas border border-hairline rounded-lg dark:bg-gray-800 dark:border-gray-700">
            <p class="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200"><x-step-number :n="3" /><span class="ml-0.5">Kirim Rujukan</span></p>
            <x-rujukan-kompetensi.identitas-kiriman :noSep="$this->nomorSep()" :encounterId="$this->encounterUuid()" />
            <div class="grid grid-cols-1 gap-3">
                <div>
                    <livewire:lov.poli.lov-poli label="Poli Rujukan (opsional)"
                        placeholder="kosongkan = sama dengan Kode Spesialis"
                        target="rujukanRajalPoliUGD"
                        :initialPoliId="$this->poliIdPoliRujukan" :disabled="$isFormLocked"
                        wire:key="lov-poli-poli-rujukan-kompetensi-ugd-{{ $rjNo }}" />
                    <p class="mt-1 text-xs text-muted-soft">
                        Poli tujuan yang <b>tercatat di rujukan</b>. Umumnya sama dengan Kode Spesialis di Langkah 1 —
                        biarkan kosong, nanti otomatis ikut. Isi hanya bila pasien dituju ke poli lain di RS itu (mis. subspesialis).
                        @if (filled($formRujukan['poliRujukan']))
                            <span class="font-mono font-semibold text-ink dark:text-gray-200">Kode terkirim: {{ $formRujukan['poliRujukan'] }}</span>
                        @elseif (filled($formRujukan['kodeSpesialis']))
                            <span class="font-mono font-semibold text-ink dark:text-gray-200">Kode terkirim: {{ $formRujukan['kodeSpesialis'] }}</span> (ikut Kode Spesialis)
                        @endif
                    </p>
                </div>
                <div>
                    <x-input-label value="Catatan Rujukan" class="mb-1" />
                    <x-text-input wire:model.blur="formRujukan.catatan" placeholder="Catatan untuk faskes tujuan"
                        :disabled="$isFormLocked" class="w-full" />
                </div>
            </div>
            @if ($infoKirim !== '')
                <p class="text-sm text-red-700 dark:text-red-300">{{ $infoKirim }}</p>
            @endif
        </div>

        </div>{{-- /grid tiga langkah --}}
    @endif
                </div>
            </div>

            {{-- FOOTER --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-muted dark:text-gray-400">
                        Perubahan tersimpan otomatis ke kunjungan ini — aman ditutup lalu dilanjutkan nanti.
                    </p>

                    {{-- Tombol kirim dipindah ke footer yang selalu menempel, seperti
                         panel UGD/Ranap. Angkanya mengikuti penanda langkah di atas. --}}
                    <div class="flex flex-wrap items-center justify-end gap-2 ml-auto">
                        @if (empty($formRujukan['hasil']['noRujukanSatuSehat']) && !$isFormLocked && auth()->user()?->can('ugd.emr.kirimRujukanKompetensi'))
                            <x-primary-button type="button" wire:click="kirimRujukan"
                                wire:loading.attr="disabled" wire:target="kirimRujukan"
                                title="Langkah 3 — kirim ke BPJS, diteruskan ke SATUSEHAT">
                                <span wire:loading.remove wire:target="kirimRujukan" class="inline-flex items-center gap-2">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                </svg>
                                    Kirim Rujukan
                                </span>
                                <span wire:loading wire:target="kirimRujukan" class="inline-flex items-center gap-1"><x-loading /> Mengirim rujukan...</span>
                            </x-primary-button>
                        @endif

                        <x-secondary-button type="button" wire:click="closeModal">Tutup</x-secondary-button>
                    </div>
                </div>
            </div>

        </div>
    </x-modal>
</div>

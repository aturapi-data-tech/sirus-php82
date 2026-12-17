<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/inform-consent/rm-inform-consent-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\TtdPasien;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    public bool $disabled = false;
    /** Nama pasien untuk isian awal penanda tangan (dulu dibaca dari dokumen penuh). */
    public ?string $regNo = null;
    public ?string $regName = null;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-inform-consent-ugd'];

    public array $newConsent = [
        'jenisConsent' => 'umum',
        'tindakan' => '',
        'diagnosa' => '',
        'dasarDiagnosis' => '',
        'indikasi' => '',
        'tataCara' => '',
        'komplikasi' => '',
        'tujuan' => '',
        'resiko' => '',
        'prognosis' => '',
        'alternatif' => '',
        'jenisAnestesi' => '',
        'analgesiaPasca' => '',
        'dokter' => '',
        'wali' => '',
        'waliHubungan' => '',
        'saksi' => '',
        'agreement' => '1',
        'dokterCode' => '',
        'dokterDate' => '',
        'petugasPemeriksa' => '',
        'petugasPemeriksaCode' => '',
        'petugasPemeriksaDate' => '',
    ];

    // Satu form melayani semua jenis persetujuan (PAB) — hindari form berlipat
    public array $jenisConsentOptions = [
        ['value' => 'umum', 'label' => 'Tindakan Medis / Prosedur (umum)'],
        ['value' => 'operasi', 'label' => 'Operasi / Prosedur Invasif'],
        ['value' => 'anestesi', 'label' => 'Anestesi & Sedasi'],
        ['value' => 'transfusi', 'label' => 'Transfusi Darah & Produk Darah'],
    ];

    public array $jenisAnestesiOptions = ['Umum', 'Regional', 'Sedasi'];

    public string $signature = '';
    public string $signatureSaksi = '';

    public array $agreementOptions = [['value' => '1', 'label' => 'Setuju'], ['value' => '0', 'label' => 'Tidak Setuju']];

    public array $waliHubunganOptions = [
        ['value' => 'pasien', 'label' => 'Pasien Sendiri'],
        ['value' => 'suami', 'label' => 'Suami'],
        ['value' => 'istri', 'label' => 'Istri'],
        ['value' => 'ayah', 'label' => 'Ayah'],
        ['value' => 'ibu', 'label' => 'Ibu'],
        ['value' => 'anak', 'label' => 'Anak'],
        ['value' => 'saudara', 'label' => 'Saudara'],
        ['value' => 'wali_hukum', 'label' => 'Wali Hukum'],
        ['value' => 'lainnya', 'label' => 'Lainnya'],
    ];

    public array $consentList = [];

    // Kunci entri yang sedang diedit (signatureDate = kunci stabil, di-set saat entri pertama dibuat).
    // null = sedang membuat entri baru.
    public ?string $editingKey = null;

    // Layar aktif di modal: 'daftar' (grid entri) atau 'form' (tambah/edit/lihat).
    // Formulir sengaja tidak nongkrong bersama daftarnya: dulu ia ikut tampil terus lalu
    // dikosongkan diam-diam sesudah tersimpan, dan petugas yang mengira itu masih formulir
    // yang tadi diisi mengetik ulang — tersimpan sebagai draft baru.
    public string $layar = 'daftar';

    // true = entri terkunci sedang ditampilkan di form dalam mode read-only (lihat saja, tak bisa edit).
    public bool $viewOnly = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->consentList = is_array($data['informConsentPasienUGD'] ?? null) ? $data['informConsentPasienUGD'] : [];
        $this->regName = $data['regName'] ?? null;
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?int $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-inform-consent-ugd']);

        if ($this->rjNo) {
            $data = $this->findDataUGD($this->rjNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $disabled;
            }
        }
    }

    /* ===============================
     | OPEN MODAL
     =============================== */
    public function openModal(): void
    {
        if (!$this->rjNo || $this->disabled) {
            return;
        }

        $this->resetNewConsent();
        $this->signature = '';
        $this->signatureSaksi = '';
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();

        $data = $this->findDataUGD($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        // Default nama Pasien/Wali = nama pasien & hubungan = Pasien Sendiri (pola penundaan)
        $this->newConsent['wali'] = $this->regName ?? '';
        $this->newConsent['waliHubungan'] = 'pasien';
        $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $this->disabled;
        $this->incrementVersion('modal-inform-consent-ugd');

        $this->layar = 'daftar';

        $this->dispatch('open-modal', name: "rm-inform-consent-ugd-{$this->rjNo}");
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: "rm-inform-consent-ugd-{$this->rjNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        $isAnestesi = ($this->newConsent['jenisConsent'] ?? 'umum') === 'anestesi';

        return [
            'newConsent.jenisConsent' => 'required|in:umum,operasi,anestesi,transfusi',
            'newConsent.petugasPemeriksa' => 'required|string|max:150',
            'newConsent.petugasPemeriksaCode' => 'nullable|string',
            'newConsent.tindakan' => 'required|string|max:500',
            'newConsent.diagnosa' => 'required|string|max:500',
            'newConsent.dasarDiagnosis' => 'required|string|max:500',
            'newConsent.indikasi' => 'required|string|max:500',
            'newConsent.tataCara' => 'required|string|max:1000',
            'newConsent.komplikasi' => 'required|string|max:500',
            'newConsent.tujuan' => 'required|string',
            'newConsent.resiko' => 'required|string',
            'newConsent.prognosis' => 'required|string|max:500',
            'newConsent.alternatif' => 'required|string',
            'newConsent.jenisAnestesi' => ($isAnestesi ? 'required' : 'nullable') . '|in:Umum,Regional,Sedasi',
            'newConsent.analgesiaPasca' => $isAnestesi ? 'required|string|max:500' : 'nullable|string|max:500',
            'newConsent.dokter' => 'nullable|string',
            'newConsent.wali' => 'required|string|max:200',
            'newConsent.waliHubungan' => 'required|string|max:50',
            'newConsent.saksi' => 'required|string|max:200',
            'newConsent.agreement' => 'required|in:0,1',
            'signature' => 'required|string',
            'signatureSaksi' => 'required|string',
        ];
    }

    protected function messages(): array
    {
        return [
            'newConsent.jenisConsent.required' => ':attribute wajib diisi.',
            'newConsent.jenisConsent.in' => ':attribute tidak valid.',
            'newConsent.petugasPemeriksa.required' => ':attribute wajib diisi.',
            'newConsent.petugasPemeriksa.max' => ':attribute maksimal :max karakter.',
            'newConsent.tindakan.required' => ':attribute wajib diisi.',
            'newConsent.tindakan.max' => ':attribute maksimal :max karakter.',
            'newConsent.diagnosa.required' => ':attribute wajib diisi.',
            'newConsent.diagnosa.max' => ':attribute maksimal :max karakter.',
            'newConsent.dasarDiagnosis.required' => ':attribute wajib diisi.',
            'newConsent.dasarDiagnosis.max' => ':attribute maksimal :max karakter.',
            'newConsent.indikasi.required' => ':attribute wajib diisi.',
            'newConsent.indikasi.max' => ':attribute maksimal :max karakter.',
            'newConsent.tataCara.required' => ':attribute wajib diisi.',
            'newConsent.tataCara.max' => ':attribute maksimal :max karakter.',
            'newConsent.komplikasi.required' => ':attribute wajib diisi.',
            'newConsent.komplikasi.max' => ':attribute maksimal :max karakter.',
            'newConsent.tujuan.required' => ':attribute wajib diisi.',
            'newConsent.resiko.required' => ':attribute wajib diisi.',
            'newConsent.prognosis.required' => ':attribute wajib diisi.',
            'newConsent.prognosis.max' => ':attribute maksimal :max karakter.',
            'newConsent.alternatif.required' => ':attribute wajib diisi.',
            'newConsent.jenisAnestesi.required' => ':attribute wajib diisi.',
            'newConsent.jenisAnestesi.in' => ':attribute tidak valid.',
            'newConsent.analgesiaPasca.required' => ':attribute wajib diisi.',
            'newConsent.analgesiaPasca.max' => ':attribute maksimal :max karakter.',
            'newConsent.wali.required' => ':attribute wajib diisi.',
            'newConsent.wali.max' => ':attribute maksimal :max karakter.',
            'newConsent.waliHubungan.required' => ':attribute wajib diisi.',
            'newConsent.waliHubungan.max' => ':attribute maksimal :max karakter.',
            'newConsent.saksi.required' => ':attribute wajib diisi.',
            'newConsent.saksi.max' => ':attribute maksimal :max karakter.',
            'newConsent.agreement.required' => ':attribute wajib diisi.',
            'newConsent.agreement.in' => ':attribute tidak valid.',
            'signature.required' => ':attribute wajib diisi.',
            'signatureSaksi.required' => ':attribute wajib diisi.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'newConsent.jenisConsent' => 'Jenis persetujuan',
            'newConsent.petugasPemeriksa' => 'PPA / Profesional Pemberi Asuhan',
            'newConsent.petugasPemeriksaCode' => 'PPA / Profesional Pemberi Asuhan',
            'newConsent.tindakan' => 'Nama tindakan',
            'newConsent.diagnosa' => 'Diagnosa',
            'newConsent.dasarDiagnosis' => 'Dasar diagnosis',
            'newConsent.indikasi' => 'Indikasi kedokteran',
            'newConsent.tataCara' => 'Tata cara',
            'newConsent.komplikasi' => 'Komplikasi',
            'newConsent.tujuan' => 'Tujuan tindakan',
            'newConsent.resiko' => 'Risiko tindakan',
            'newConsent.prognosis' => 'Prognosis',
            'newConsent.alternatif' => 'Alternatif tindakan',
            'newConsent.jenisAnestesi' => 'Jenis anestesi',
            'newConsent.analgesiaPasca' => 'Analgesia pasca tindakan',
            'newConsent.dokter' => 'Pemberi Informasi',
            'newConsent.wali' => 'Nama pasien/wali',
            'newConsent.waliHubungan' => 'Hubungan wali',
            'newConsent.saksi' => 'Nama saksi',
            'newConsent.agreement' => 'Persetujuan',
            'signature' => 'Tanda tangan pasien/wali',
            'signatureSaksi' => 'Tanda tangan saksi',
        ];
    }

    /* ===============================
     | SET / CLEAR SIGNATURES
     =============================== */
    public function setSignature(string $dataUrl): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->signature = TtdPasien::simpan($dataUrl, $this->regNo);   // gambar ke RSTXN_TTDS; di sini cukup referensi "TTD:<no>"
        $this->incrementVersion('modal-inform-consent-ugd');
    }

    public function clearSignature(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->signature = '';
        $this->incrementVersion('modal-inform-consent-ugd');
    }

    public function setSignatureSaksi(string $dataUrl): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->signatureSaksi = TtdPasien::simpan($dataUrl, $this->regNo);   // gambar ke RSTXN_TTDS; di sini cukup referensi "TTD:<no>"
        $this->incrementVersion('modal-inform-consent-ugd');
    }

    public function clearSignatureSaksi(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->signatureSaksi = '';
        $this->incrementVersion('modal-inform-consent-ugd');
    }

    /* ===============================
     | TTD PETUGAS (Pemberi Informasi) = FINALIZE
     | Petugas TTD di akhir → validasi lengkap + kunci entri.
     =============================== */
    public function setDokterPenjelas(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        // Semua kolom wajib (termasuk TTD pasien/wali) divalidasi di sini agar field kosong
        // di-highlight MERAH — jangan short-circuit sebelum validate().
        // validateWithToast() = standar RI: toast menyebut error pertama, bukan pesan generik.
        $this->validateWithToast();

        // Stempel TTD petugas (pemberi informasi) = user login.
        $this->newConsent['dokter'] = auth()->user()->myuser_name ?? '';
        $this->newConsent['dokterCode'] = auth()->user()->myuser_code ?? '';
        $this->newConsent['dokterDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, true, 'Kunci (TTD Petugas)');
            $this->resetNewConsent();
            $this->newConsent['wali'] = $this->regName ?? '';
            $this->newConsent['waliHubungan'] = 'pasien';
            $this->signature = '';
            $this->signatureSaksi = '';
            $this->editingKey = null;
            $this->incrementVersion('modal-inform-consent-ugd');
            $this->dispatch('toast', type: 'success', message: 'Inform Consent ditandatangani petugas dan terkunci.');
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD DOKTER MENYUSUL (staged) — dokter membubuhkan TTD pada entri tersimpan
     =============================== */
    public function signDokter(string $signatureDate): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        try {
            DB::transaction(function () use ($signatureDate) {
                $this->lockUGDRow($this->rjNo);
                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $list = $fresh['informConsentPasienUGD'] ?? [];
                $index = collect($list)->search(fn($it) => ($it['signatureDate'] ?? '') === $signatureDate);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }
                if (!empty($list[$index]['dokter'])) {
                    throw new \RuntimeException('TTD dokter sudah ada.');
                }
                $list[$index]['dokter'] = auth()->user()->myuser_name ?? '';
                $list[$index]['dokterCode'] = auth()->user()->myuser_code ?? '';
                $list[$index]['dokterDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
                $fresh['informConsentPasienUGD'] = $list;
                $this->updateJsonUGD($this->rjNo, $fresh);
                $this->consentList = $list;
                $this->appendAdminLogUGD((int) $this->rjNo, 'TTD Dokter (menyusul) Inform Consent — entri ' . $signatureDate, 'MR');
            });
            $this->incrementVersion('modal-inform-consent-ugd');
            $this->dispatch('toast', type: 'success', message: 'TTD dokter berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menambahkan TTD: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BUKA KUNCI (unlock) — hanya Admin / Manager keatas.
     | Cabut kunci entri: finalized=false + hapus TTD petugas (dokter penjelas).
     | TTD pasien & saksi DIPERTAHANKAN. Entri kembali draft utk dikoreksi lalu dikunci ulang.
     =============================== */
    private function bolehBukaKunci(): bool
    {
        return (bool) auth()->user()?->can('ugd.dokumen.bukaKunci');
    }

    public function bukaKunci(string $signatureDate): void
    {
        if (!$this->bolehBukaKunci()) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Admin / Manager yang dapat membuka kunci.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang — form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($signatureDate) {
                $this->lockUGDRow($this->rjNo);
                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $list = $fresh['informConsentPasienUGD'] ?? [];
                $index = collect($list)->search(fn($it) => ($it['signatureDate'] ?? '') === $signatureDate);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }
                $list[$index]['finalized'] = false;
                $list[$index]['dokter'] = '';
                $list[$index]['dokterCode'] = '';
                $list[$index]['dokterDate'] = '';
                $fresh['informConsentPasienUGD'] = array_values($list);
                $this->updateJsonUGD($this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Buka kunci Inform Consent — entri ' . $signatureDate . ' (oleh ' . (auth()->user()->myuser_name ?? auth()->user()->name ?? '-') . ')', 'MR');
            });
            $this->incrementVersion('modal-inform-consent-ugd');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — entri kembali draft & TTD petugas dicabut. Silakan koreksi lalu kunci ulang.');
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    /* ===============================
     | PPA (Profesional Pemberi Asuhan) — combobox: pilih dari daftar atau ketik bebas.
     | Ganti LOV dokter agar perawat/bidan/apoteker/gizi & nama lain bisa diisi.
     =============================== */
    // Best-effort resolve kode PPA (myuser_code) dari nama pilihan/ketik. Kosong jika tak cocok
    // — aman: cetak fallback ke nama (kode diresolve ulang di buildConsentEntry).
    private function resolvePpaCode(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        $code = DB::table('users')->whereRaw('UPPER(TRIM(myuser_name)) = ?', [strtoupper($name)])->value('myuser_code');

        return !empty($code) ? (string) $code : '';
    }

    // Shortcut isi nama PPA = user login (combobox tetap bisa diedit/diganti setelahnya)
    public function setPpaSaya(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $user = auth()->user();
        $this->newConsent['petugasPemeriksa'] = $user->myuser_name ?? $user->name ?? '';
        $this->newConsent['petugasPemeriksaCode'] = $user->myuser_code ?? '';
        $this->newConsent['petugasPemeriksaDate'] = '';
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    // Entri dianggap FINAL/terkunci bila flag finalized true; entri lama (tanpa flag) yang sudah
    // ada TTD pasien dianggap final (kompatibilitas data lama).
    public function entryIsFinal(array $e): bool
    {
        return array_key_exists('finalized', $e) ? (bool) $e['finalized'] : !empty($e['signature']);
    }

    // Susun array entri dari state form. $key = signatureDate (kunci stabil); $finalized = status kunci.
    private function buildConsentEntry(string $key, bool $finalized): array
    {
        $now = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $ppaName = trim($this->newConsent['petugasPemeriksa'] ?? '');

        return [
            'jenisConsent' => $this->newConsent['jenisConsent'] ?? 'umum',
            'tindakan' => $this->newConsent['tindakan'] ?? '',
            'diagnosa' => $this->newConsent['diagnosa'] ?? '',
            'dasarDiagnosis' => $this->newConsent['dasarDiagnosis'] ?? '',
            'indikasi' => $this->newConsent['indikasi'] ?? '',
            'tataCara' => $this->newConsent['tataCara'] ?? '',
            'komplikasi' => $this->newConsent['komplikasi'] ?? '',
            'tujuan' => $this->newConsent['tujuan'] ?? '',
            'resiko' => $this->newConsent['resiko'] ?? '',
            'prognosis' => $this->newConsent['prognosis'] ?? '',
            'alternatif' => $this->newConsent['alternatif'] ?? '',
            'jenisAnestesi' => $this->newConsent['jenisAnestesi'] ?? '',
            'analgesiaPasca' => $this->newConsent['analgesiaPasca'] ?? '',
            'dokter' => $this->newConsent['dokter'] ?? '',
            'dokterCode' => $this->newConsent['dokterCode'] ?? '',
            'dokterDate' => $this->newConsent['dokterDate'] ?? '',
            'signature' => $this->signature,
            'signatureDate' => $key,
            'wali' => $this->newConsent['wali'] ?? '',
            'waliHubungan' => $this->newConsent['waliHubungan'] ?? '',
            'signatureSaksi' => $this->signatureSaksi,
            'signatureSaksiDate' => $this->signatureSaksi ? $now : '',
            'saksi' => $this->newConsent['saksi'] ?? '',
            'agreement' => $this->newConsent['agreement'] ?? '1',
            'petugasPemeriksa' => $ppaName,
            'petugasPemeriksaCode' => $ppaName !== '' ? $this->resolvePpaCode($ppaName) : '',
            'petugasPemeriksaDate' => $ppaName !== '' ? $now : '',
            'finalized' => $finalized,
        ];
    }

    // Simpan entri (add/update by $key) dengan status $finalized. Dipakai draft & kunci.
    private function persistEntry(string $key, bool $finalized, string $logVerb): void
    {
        $entry = $this->buildConsentEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb) {
            $this->lockUGDRow($this->rjNo);

            $data = $this->findDataUGD($this->rjNo);
            if (empty($data)) {
                throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($data['informConsentPasienUGD']) || !is_array($data['informConsentPasienUGD'])) {
                $data['informConsentPasienUGD'] = [];
            }

            $list = $data['informConsentPasienUGD'];
            $idx = collect($list)->search(fn($it) => ($it['signatureDate'] ?? '') === $key);
            if ($idx === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$idx] = $entry;
            }
            $data['informConsentPasienUGD'] = array_values($list);

            $this->updateJsonUGD($this->rjNo, $data);
            $this->muatDariDokumen($data);

            $this->appendAdminLogUGD((int) $this->rjNo, $logVerb . ' Inform Consent UGD — tindakan "' . ($entry['tindakan'] ?: '-') . '" (' . $key . ')', 'MR');
        });
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa validasi lengkap)
     =============================== */
    public function saveDraft(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if (trim($this->newConsent['tindakan'] ?? '') === '') {
            $this->dispatch('toast', type: 'error', message: 'Nama tindakan wajib diisi untuk menyimpan draft.');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->editingKey = $key; // lanjut edit entri yang sama, tidak buat duplikat
            $this->incrementVersion('modal-inform-consent-ugd');
            $this->dispatch('toast', type: 'success', message: 'Draft Inform Consent tersimpan.');
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    /* ===============================
     | EDIT / BATAL EDIT entri draft
     =============================== */
    // Muat 1 entri ke form atas (dipakai edit draft & lihat entri terkunci).
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        $this->newConsent = [
            'jenisConsent' => $entry['jenisConsent'] ?? 'umum',
            'tindakan' => $entry['tindakan'] ?? '',
            'diagnosa' => $entry['diagnosa'] ?? '',
            'dasarDiagnosis' => $entry['dasarDiagnosis'] ?? '',
            'indikasi' => $entry['indikasi'] ?? '',
            'tataCara' => $entry['tataCara'] ?? '',
            'komplikasi' => $entry['komplikasi'] ?? '',
            'tujuan' => $entry['tujuan'] ?? '',
            'resiko' => $entry['resiko'] ?? '',
            'prognosis' => $entry['prognosis'] ?? '',
            'alternatif' => $entry['alternatif'] ?? '',
            'jenisAnestesi' => $entry['jenisAnestesi'] ?? '',
            'analgesiaPasca' => $entry['analgesiaPasca'] ?? '',
            'dokter' => $entry['dokter'] ?? '',
            'wali' => $entry['wali'] ?? '',
            'waliHubungan' => $entry['waliHubungan'] ?? '',
            'saksi' => $entry['saksi'] ?? '',
            'agreement' => $entry['agreement'] ?? '1',
            'dokterCode' => $entry['dokterCode'] ?? '',
            'dokterDate' => $entry['dokterDate'] ?? '',
            'petugasPemeriksa' => $entry['petugasPemeriksa'] ?? '',
            'petugasPemeriksaCode' => $entry['petugasPemeriksaCode'] ?? '',
            'petugasPemeriksaDate' => $entry['petugasPemeriksaDate'] ?? '',
        ];
        $this->signature = $entry['signature'] ?? '';
        $this->signatureSaksi = $entry['signatureSaksi'] ?? '';
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-inform-consent-ugd');
    }

    public function editEntry(string $key): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->consentList)->firstWhere('signatureDate', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }
        if ($this->entryIsFinal($entry)) {
            $this->dispatch('toast', type: 'warning', message: 'Entri sudah terkunci, tidak dapat diedit.');
            return;
        }

        $this->viewOnly = false;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Draft dimuat untuk dilanjutkan.');
    }

    // Lihat entri terkunci: muat ke form atas dalam mode read-only.
    public function viewEntry(string $key): void
    {
        $entry = collect($this->consentList)->firstWhere('signatureDate', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }

        $this->viewOnly = true;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri terkunci (hanya lihat).');
    }

    public function cancelEdit(): void
    {
        $this->resetNewConsent();
        $this->newConsent['wali'] = $this->regName ?? '';
        $this->newConsent['waliHubungan'] = 'pasien';
        $this->signature = '';
        $this->signatureSaksi = '';
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-inform-consent-ugd');
    }

    /** Layar formulir sedang tampil? Saat terkunci, formulir tak pernah dirender. */
    public function diForm(): bool
    {
        return !$this->isFormLocked && ($this->viewOnly || $this->editingKey !== null || $this->layar === 'form');
    }

    /** Buka formulir kosong untuk entri baru. */
    public function tambahEntri(): void
    {
        if ($this->isFormLocked || $this->disabled) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah entri.');
            return;
        }
        $this->cancelEdit();     // kosongkan formulir (sekaligus balik ke daftar)…
        $this->layar = 'form';   // …lalu naikkan formulirnya
    }

    /** Tutup formulir, kembali ke daftar entri. Formulir selalu ditinggalkan kosong. */
    public function kembaliKeDaftar(): void
    {
        $this->cancelEdit();
    }

    /* ===============================
     | CETAK
     =============================== */
    public function cetak(string $signatureDate): void
    {
        if (!$this->rjNo) {
            $this->dispatch('toast', type: 'error', message: 'Nomor UGD tidak ditemukan.');
            return;
        }

        $consent = collect($this->consentList)->firstWhere('signatureDate', $signatureDate);
        if (!$consent) {
            $this->dispatch('toast', type: 'error', message: 'Data consent tidak ditemukan.');
            return;
        }

        $this->dispatch('cetak-inform-consent-ugd.open', rjNo: $this->rjNo, signatureDate: $signatureDate);
    }

    /* ===============================
     | HAPUS
     =============================== */
    public function hapus(string $signatureDate): void
    {
        if (!auth()->user()?->can('ugd.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($signatureDate) {
                $this->lockUGDRow($this->rjNo);

                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                if (!isset($data['informConsentPasienUGD'])) {
                    throw new \RuntimeException('Data consent tidak ditemukan.');
                }

                $removed = collect($data['informConsentPasienUGD'])->firstWhere('signatureDate', $signatureDate);

                $data['informConsentPasienUGD'] = collect($data['informConsentPasienUGD'])->reject(fn($item) => ($item['signatureDate'] ?? '') === $signatureDate)->values()->toArray();

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Inform Consent UGD — tindakan "' . ($removed['tindakan'] ?? '-') . '" TTD ' . $signatureDate, 'MR');
            });

            $this->incrementVersion('modal-inform-consent-ugd');
            $this->dispatch('toast', type: 'success', message: 'Inform Consent berhasil dihapus.');
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    private function resetNewConsent(): void
    {
        $this->newConsent = [
            'jenisConsent' => 'umum',
            'tindakan' => '',
            'diagnosa' => '',
            'dasarDiagnosis' => '',
            'indikasi' => '',
            'tataCara' => '',
            'komplikasi' => '',
            'tujuan' => '',
            'resiko' => '',
            'prognosis' => '',
            'alternatif' => '',
            'jenisAnestesi' => '',
            'analgesiaPasca' => '',
            'dokter' => '',
            'wali' => '',
            'waliHubungan' => '',
            'saksi' => '',
            'agreement' => '1',
            'dokterCode' => '',
            'dokterDate' => '',
            'petugasPemeriksa' => '',
            'petugasPemeriksaCode' => '',
            'petugasPemeriksaDate' => '',
        ];
        $this->layar = 'daftar';   // mengosongkan formulir = kembali ke daftar
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->consentList = [];
        $this->resetNewConsent();
        $this->signature = '';
        $this->signatureSaksi = '';
        $this->editingKey = null;
        $this->viewOnly = false;
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php $informConsentCount = count($consentList ?? []); @endphp

    <x-modul-dokumen.kartu judul="Inform Consent"
        :jumlah="$informConsentCount"
        satuan="tindakan"
        tombol="Buka Inform Consent"
        :nonaktif="$disabled || !$rjNo">
        <x-slot:deskripsi>Persetujuan tindakan medis per-tindakan: tujuan, risiko, alternatif, serta tanda tangan pasien/wali, dokter penjelas, dan saksi.</x-slot:deskripsi>
        <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
            <table class="min-w-full text-sm">
                <thead class="bg-surface-card dark:bg-gray-800">
                    <tr class="text-xs font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                        <th class="px-3 py-2 border-b">Tindakan</th>
                        <th class="px-3 py-2 border-b">Tanggal</th>
                        <th class="px-3 py-2 border-b">Pemberi Informasi</th>
                        <th class="px-3 py-2 border-b text-center">Persetujuan</th>
                        <th class="px-3 py-2 border-b text-center">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (collect($consentList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->values()->all() as $entry)
                        <tr class="border-b border-hairline dark:border-gray-700">
                            <td class="px-3 py-2 font-medium text-ink dark:text-gray-200">
                                {{ \Illuminate\Support\Str::limit($entry['tindakan'] ?? '-', 50) }}
                            </td>
                            <td class="px-3 py-2 text-muted dark:text-gray-400">{{ $entry['signatureDate'] ?? '-' }}</td>
                            <td class="px-3 py-2 text-muted dark:text-gray-400">
                                <x-modul-dokumen.status-ttd :nama="$entry['dokter'] ?? ''" gaya="polos" />
                            </td>
                            <td class="px-3 py-2 text-center">
                                @if (($entry['agreement'] ?? '1') === '1')
                                    <x-badge variant="success">Menyetujui</x-badge>
                                @else
                                    <x-badge variant="danger">Menolak</x-badge>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-center">
                                <x-modul-dokumen.status-entri :final="$this->entryIsFinal($entry)" />
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-3 py-6 text-center text-muted-soft">Belum ada data tersimpan</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-inform-consent-ugd-{{ $rjNo ?? 'init' }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full"
            wire:key="{{ $this->renderKey('modal-inform-consent-ugd', [$rjNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Inform Consent"
                ikon="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"
                jalur="UGD" :jumlah="$informConsentCount" :readOnly="$isFormLocked">
                Persetujuan tindakan medis UGD — tampilan ini dapat diputar ke arah pasien
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="ic-ugd-display-pasien-{{ $rjNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    {{-- Display Pasien --}}

                    <div
                        class="{{ $this->diForm() ? 'p-4 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700' : '' }} space-y-4">

                        @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                        @if ($isFormLocked)
                            <x-modul-dokumen.banner jenis="terkunci" class="mb-4" />
                        @endif

                        @if ($viewOnly)
                            <x-modul-dokumen.banner jenis="lihat" class="mb-2" />
                        @elseif ($editingKey && !$isFormLocked)
                            <x-modul-dokumen.banner jenis="lanjut" class="mb-2" />
                        @endif

                        {{-- ══ INFORMASI TINDAKAN ══ --}}
                        @if ($this->diForm())
                        <section class="space-y-4">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-200">
                                Informasi Tindakan
                            </h3>

                            <div class="md:max-w-md">
                                <x-input-label value="Jenis Persetujuan *" class="mb-1" />
                                <x-select-input wire:model.live="newConsent.jenisConsent" :error="$errors->has('newConsent.jenisConsent')"
                                    :disabled="$formReadOnly" class="w-full">
                                    @foreach ($jenisConsentOptions as $opt)
                                        <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('newConsent.jenisConsent')" class="mt-1" />
                            </div>

                            <div>
                                <x-input-label value="PPA — Profesional Pemberi Asuhan *" class="mb-1" />
                                @if (!$formReadOnly)
                                    <div class="flex items-start gap-2">
                                        <div class="flex-1">
                                            <x-ppa-combobox wireModel="newConsent.petugasPemeriksa"
                                                :disabled="$formReadOnly" />
                                        </div>
                                        <x-outline-button type="button" wire:click.prevent="setPpaSaya" class="shrink-0"
                                            title="Isi dengan nama saya (user login)">
                                            <x-ikon nama="ttd" />
                                            Saya
                                        </x-outline-button>
                                    </div>
                                    <p class="mt-1 text-xs text-muted">
                                        Pilih dokter / perawat / bidan / apoteker / gizi dari daftar, atau ketik nama PPA
                                        yang memberi informasi bila berbeda dari user login.
                                    </p>
                                @else
                                    <div
                                        class="p-3 border border-hairline bg-surface-soft rounded-xl dark:bg-gray-800 dark:border-gray-700">
                                        <div class="font-semibold text-ink dark:text-gray-200">
                                            {{ $newConsent['petugasPemeriksa'] ?: '—' }}
                                        </div>
                                        @if (!empty($newConsent['petugasPemeriksaDate']))
                                            <div class="mt-1 text-sm text-muted">
                                                {{ $newConsent['petugasPemeriksaDate'] }}
                                            </div>
                                        @endif
                                    </div>
                                @endif
                                <x-input-error :messages="$errors->get('newConsent.petugasPemeriksa')" class="mt-1" />
                            </div>

                            @php
                                $jenisConsent = $newConsent['jenisConsent'] ?? 'umum';
                                $tindakanLabel = match ($jenisConsent) {
                                    'operasi' => 'Nama Operasi / Prosedur Invasif *',
                                    'anestesi' => 'Tindakan Anestesi *',
                                    'transfusi' => 'Tindakan Transfusi / Jenis Produk Darah *',
                                    default => 'Nama Tindakan / Prosedur *',
                                };
                                $tindakanPlaceholder = match ($jenisConsent) {
                                    'operasi' => 'Contoh: Laparotomi, Sectio Caesaria, Appendektomi...',
                                    'anestesi' => 'Contoh: Anestesi Umum, Spinal, Blok regional...',
                                    'transfusi' => 'Contoh: Transfusi PRC 2 kolf, WB, Trombosit...',
                                    default => 'Contoh: Hecting, Resusitasi, Pemberian O2...',
                                };
                            @endphp

                            {{-- 1) Diagnosis & Dasar Diagnosis --}}
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <x-input-label value="Diagnosis (WD & DD) *" class="mb-1" />
                                    <x-text-input wire:model.live="newConsent.diagnosa" :error="$errors->has('newConsent.diagnosa')"
                                        placeholder="Diagnosa kerja / penyakit..." :disabled="$formReadOnly"
                                        class="w-full" />
                                    <x-input-error :messages="$errors->get('newConsent.diagnosa')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Dasar Diagnosis *" class="mb-1" />
                                    <x-text-input wire:model.live="newConsent.dasarDiagnosis" :error="$errors->has('newConsent.dasarDiagnosis')"
                                        placeholder="Anamnesis / pemeriksaan / penunjang..." :disabled="$formReadOnly"
                                        class="w-full" />
                                    <x-input-error :messages="$errors->get('newConsent.dasarDiagnosis')" class="mt-1" />
                                </div>
                            </div>

                            {{-- 2) Tindakan (+ jenis anestesi khusus consent anestesi) --}}
                            <div>
                                <x-input-label :value="$tindakanLabel" class="mb-1" />
                                <x-text-input wire:model.live="newConsent.tindakan" :error="$errors->has('newConsent.tindakan')"
                                    :placeholder="$tindakanPlaceholder" :disabled="$formReadOnly" class="w-full" />
                                <x-input-error :messages="$errors->get('newConsent.tindakan')" class="mt-1" />
                            </div>

                            @if ($jenisConsent === 'anestesi')
                                <div>
                                    <x-input-label value="Jenis Anestesi *" class="mb-1" />
                                    <div class="flex flex-wrap gap-3">
                                        {{-- name = kunci error, bukan 'jenisAnestesi': x-radio-button
                                             menghitung border merahnya dari $errors->has($name). --}}
                                        @foreach ($jenisAnestesiOptions as $opt)
                                            <x-radio-button :label="$opt" :value="$opt" name="newConsent.jenisAnestesi"
                                                wire:model.live="newConsent.jenisAnestesi"
                                                :checked="($newConsent['jenisAnestesi'] ?? '') === $opt"
                                                :disabled="$formReadOnly" />
                                        @endforeach
                                    </div>
                                    <x-input-error :messages="$errors->get('newConsent.jenisAnestesi')" class="mt-1" />
                                </div>
                            @endif

                            {{-- 3) Indikasi & Prognosis --}}
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <x-input-label value="Indikasi Kedokteran *" class="mb-1" />
                                    <x-text-input wire:model.live="newConsent.indikasi" :error="$errors->has('newConsent.indikasi')"
                                        placeholder="Alasan medis dilakukannya tindakan..." :disabled="$formReadOnly"
                                        class="w-full" />
                                    <x-input-error :messages="$errors->get('newConsent.indikasi')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Prognosis *" class="mb-1" />
                                    <x-text-input wire:model.live="newConsent.prognosis" :error="$errors->has('newConsent.prognosis')"
                                        placeholder="Perkiraan hasil (dubia ad bonam/malam)..." :disabled="$formReadOnly"
                                        class="w-full" />
                                    <x-input-error :messages="$errors->get('newConsent.prognosis')" class="mt-1" />
                                </div>
                            </div>

                            {{-- 4) Tata Cara --}}
                            <div>
                                <x-input-label value="Tata Cara *" class="mb-1" />
                                <x-textarea wire:model.live="newConsent.tataCara" :error="$errors->has('newConsent.tataCara')" rows="2"
                                    placeholder="Uraian tata cara / prosedur tindakan..." :disabled="$formReadOnly"
                                    class="w-full" />
                                <x-input-error :messages="$errors->get('newConsent.tataCara')" class="mt-1" />
                            </div>

                            {{-- 5) Tujuan · Risiko · Komplikasi --}}
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <div>
                                    <x-input-label value="Tujuan Tindakan / Terapi *" class="mb-1" />
                                    <x-textarea wire:model.live="newConsent.tujuan" :error="$errors->has('newConsent.tujuan')" rows="3"
                                        placeholder="Uraian singkat mengenai tujuan tindakan..."
                                        :disabled="$formReadOnly" />
                                    <x-input-error :messages="$errors->get('newConsent.tujuan')" class="mt-1" />
                                </div>

                                <div>
                                    <x-input-label value="Risiko Tindakan / Terapi *" class="mb-1" />
                                    <x-textarea wire:model.live="newConsent.resiko" :error="$errors->has('newConsent.resiko')" rows="3"
                                        placeholder="Kemungkinan risiko / efek samping..." :disabled="$formReadOnly" />
                                    <x-input-error :messages="$errors->get('newConsent.resiko')" class="mt-1" />
                                </div>

                                <div>
                                    <x-input-label value="Komplikasi *" class="mb-1" />
                                    <x-textarea wire:model.live="newConsent.komplikasi" :error="$errors->has('newConsent.komplikasi')" rows="3"
                                        placeholder="Kemungkinan komplikasi..." :disabled="$formReadOnly" />
                                    <x-input-error :messages="$errors->get('newConsent.komplikasi')" class="mt-1" />
                                </div>
                            </div>

                            {{-- 6) Alternatif (+ analgesia pasca khusus anestesi) --}}
                            <div class="grid grid-cols-1 gap-4 {{ $jenisConsent === 'anestesi' ? 'md:grid-cols-2' : '' }}">
                                <div>
                                    <x-input-label value="Alternatif Tindakan & Risiko *" class="mb-1" />
                                    <x-textarea wire:model.live="newConsent.alternatif" :error="$errors->has('newConsent.alternatif')" rows="3"
                                        placeholder="Alternatif lain yang dapat dilakukan..."
                                        :disabled="$formReadOnly" />
                                    <x-input-error :messages="$errors->get('newConsent.alternatif')" class="mt-1" />
                                </div>

                                @if ($jenisConsent === 'anestesi')
                                    <div>
                                        <x-input-label value="Analgesia Pasca Tindakan Sedasi / Anestesi *" class="mb-1" />
                                        <x-textarea wire:model.live="newConsent.analgesiaPasca" :error="$errors->has('newConsent.analgesiaPasca')" rows="3"
                                            placeholder="Rencana penanganan nyeri pasca anestesi..."
                                            :disabled="$formReadOnly" />
                                        <x-input-error :messages="$errors->get('newConsent.analgesiaPasca')" class="mt-1" />
                                    </div>
                                @endif
                            </div>

                            <div class="md:max-w-xs">
                                <x-input-label value="Persetujuan *" class="mb-1" />
                                <x-select-input wire:model.live="newConsent.agreement" :error="$errors->has('newConsent.agreement')" :disabled="$formReadOnly"
                                    class="w-full">
                                    @foreach ($agreementOptions as $opt)
                                        <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('newConsent.agreement')" class="mt-1" />
                            </div>

                            @if (($newConsent['agreement'] ?? '1') === '1')
                                <div
                                    class="flex items-start gap-3 px-4 py-3 text-base border rounded-xl bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-900/20 dark:border-emerald-700 dark:text-emerald-200">
                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <div>
                                        <p class="font-semibold">Pasien MENYETUJUI tindakan</p>
                                        <p class="mt-0.5">
                                            Setelah ditandatangani, dokumen dicetak sebagai
                                            <strong>Persetujuan Tindakan Medis (Inform Consent)</strong> dan tindakan
                                            dapat dilakukan.
                                        </p>
                                    </div>
                                </div>
                            @else
                                <div
                                    class="flex items-start gap-3 px-4 py-3 text-base border rounded-xl bg-rose-50 border-rose-200 text-rose-800 dark:bg-rose-900/20 dark:border-rose-700 dark:text-rose-200">
                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                    </svg>
                                    <div>
                                        <p class="font-semibold">Pasien MENOLAK tindakan</p>
                                        <p class="mt-0.5">
                                            Dokumen akan tercatat sebagai
                                            <strong>Penolakan Tindakan Medis</strong>. Pasien/wali memahami risiko medis
                                            atas penolakan tersebut dan bersedia menandatangani sebagai bukti penolakan.
                                            Tindakan tidak akan dilakukan.
                                        </p>
                                    </div>
                                </div>
                            @endif
                        </section>

                        {{-- ══ TANDA TANGAN ══ --}}
                        <section class="pt-6 space-y-4 border-t border-hairline dark:border-gray-700">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-200">
                                Tanda Tangan
                            </h3>

                            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
                                {{-- Pasien / Wali --}}
                                <div class="flex flex-col">
                                    <div
                                        class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                        Pasien / Wali
                                    </div>
                                    <x-input-error :messages="$errors->get('signature')" class="mb-2" />
                                    @if (!empty($signature))
                                        <x-signature.signature-result :signature="$signature" :date="''"
                                            :disabled="$formReadOnly" wireMethod="clearSignature" />
                                    @elseif (!$formReadOnly)
                                        <x-signature.signature-pad wireMethod="setSignature" />
                                    @else
                                        <p class="py-8 text-base italic text-center text-muted-soft">Belum
                                            ditandatangani.</p>
                                    @endif

                                    <div class="mt-3">
                                        <x-input-label value="Nama Pasien / Wali *" class="mb-1" />
                                        <x-text-input wire:model.live="newConsent.wali" :error="$errors->has('newConsent.wali')"
                                            placeholder="Nama lengkap pasien atau wali..." :disabled="$formReadOnly"
                                            class="w-full" />
                                        <x-input-error :messages="$errors->get('newConsent.wali')" class="mt-1" />
                                    </div>

                                    <div class="mt-2">
                                        <x-input-label value="Hubungan dengan Pasien *" class="mb-1" />
                                        <x-select-input wire:model.live="newConsent.waliHubungan" :error="$errors->has('newConsent.waliHubungan')"
                                            :disabled="$formReadOnly" class="w-full">
                                            <option value="">— Pilih hubungan —</option>
                                            @foreach ($waliHubunganOptions as $opt)
                                                <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('newConsent.waliHubungan')"
                                            class="mt-1" />
                                    </div>
                                </div>

                                {{-- Saksi --}}
                                <div class="flex flex-col">
                                    <div
                                        class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                        Saksi
                                    </div>
                                    <x-input-error :messages="$errors->get('signatureSaksi')" class="mb-2" />
                                    @if (!empty($signatureSaksi))
                                        <x-signature.signature-result :signature="$signatureSaksi" :date="''"
                                            :disabled="$formReadOnly" wireMethod="clearSignatureSaksi" />
                                    @elseif (!$formReadOnly)
                                        <x-signature.signature-pad wireMethod="setSignatureSaksi" />
                                    @else
                                        <p class="py-8 text-base italic text-center text-muted-soft">Belum
                                            ditandatangani.</p>
                                    @endif

                                    <div class="mt-3">
                                        <x-input-label value="Nama Saksi" class="mb-1" />
                                        <x-text-input wire:model.live="newConsent.saksi" :error="$errors->has('newConsent.saksi')" placeholder="Nama saksi..."
                                            :disabled="$formReadOnly" class="w-full" />
                                        <x-input-error :messages="$errors->get('newConsent.saksi')" class="mt-1" />
                                    </div>
                                </div>

                                {{-- Dokter Penjelas --}}
                                <div class="flex flex-col">
                                    <div
                                        class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                        Pemberi Informasi
                                    </div>
                                    @if (empty($newConsent['dokter']))
                                        @if (!$formReadOnly)
                                            <div
                                                class="flex flex-col items-center justify-center flex-1 gap-2 p-6 border-2 border-gray-300 border-dashed rounded-xl dark:border-gray-700">
                                                <x-primary-button wire:click.prevent="setDokterPenjelas"
                                                    wire:loading.attr="disabled" wire:target="setDokterPenjelas"
                                                    class="gap-2">
                                                    <span wire:loading.remove wire:target="setDokterPenjelas"
                                                        class="flex items-center gap-1.5">
                                                        <x-ikon nama="ttd" />
                                                        TTD Petugas &amp; Kunci
                                                    </span>
                                                    <span wire:loading wire:target="setDokterPenjelas">
                                                        <x-loading class="w-4 h-4" /> Mengunci...
                                                    </span>
                                                </x-primary-button>
                                                <p class="text-xs text-center text-muted">Menandatangani = validasi &amp; mengunci consent ini.</p>
                                            </div>
                                        @else
                                            <p class="py-8 text-base italic text-center text-muted-soft">Belum
                                                ditandatangani.</p>
                                        @endif
                                    @else
                                        {{-- Stempel petugas: gambar TTD + field nama readonly + kode/waktu — seragam dgn kolom pasien/saksi --}}
                                        <x-signature.ttd-petugas :framed="false" :ttd="$newConsent['dokter']" :code="$newConsent['dokterCode'] ?? ''"
                                            :date="$newConsent['dokterDate'] ?? ''" :locked="true" nameLabel="Nama Pemberi Informasi" />
                                    @endif
                                </div>
                            </div>
                        </section>

                        {{-- DAFTAR CONSENT TERSIMPAN --}}
                        @endif
                        @unless ($this->diForm())
                            <x-modul-dokumen.tabel-daftar :kolom="['', 'Tindakan', 'Tanggal Dibuat', 'Pemberi Informasi', 'Persetujuan' => 'text-center', 'Status' => 'text-center', 'Aksi' => 'text-center']">
                                    @forelse (collect($consentList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->values()->all() as $consent)
                                        @php
                                            // Entri UGD yang tersimpan SEBELUM field PAB ditambahkan tidak punya
                                            // dasarDiagnosis/indikasi/tataCara/prognosis/jenisAnestesi/analgesiaPasca.
                                            // Normalisasi dulu supaya detail expand tak memicu "Undefined array key".
                                            $consent = array_replace([
                                                'jenisConsent' => 'umum', 'tindakan' => '', 'diagnosa' => '',
                                                'dasarDiagnosis' => '', 'indikasi' => '', 'tataCara' => '',
                                                'komplikasi' => '', 'tujuan' => '', 'resiko' => '', 'prognosis' => '',
                                                'alternatif' => '', 'jenisAnestesi' => '', 'analgesiaPasca' => '',
                                                'dokter' => '', 'dokterCode' => '', 'dokterDate' => '',
                                                'wali' => '', 'waliHubungan' => '', 'saksi' => '', 'agreement' => '1',
                                                'signature' => '', 'signatureDate' => '',
                                                'signatureSaksi' => '', 'signatureSaksiDate' => '',
                                                'petugasPemeriksa' => '', 'petugasPemeriksaCode' => '', 'petugasPemeriksaDate' => '',
                                            ], $consent);
                                            $isFinal = $this->entryIsFinal($consent);
                                            $rowKey = $consent['signatureDate'] ?? '';
                                            $waliHub = collect($waliHubunganOptions)->firstWhere('value', $consent['waliHubungan'] ?? '')['label'] ?? ($consent['waliHubungan'] ?? '');
                                            $jenisConsentBaris = $consent['jenisConsent'] ?? 'umum';
                                            $labelJenisConsent = ['umum' => 'Tindakan', 'operasi' => 'Operasi', 'anestesi' => 'Anestesi', 'transfusi' => 'Transfusi'][$jenisConsentBaris] ?? 'Tindakan';
                                        @endphp
                                        {{-- Semua baris mulai TERTUTUP: daftar dipakai untuk MEMILIH entri, bukan
                                             membacanya. Baris teratas yang terbuka sendiri bikin grid langsung panjang. --}}
                                        <tbody x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                                            <tr @click="open = !open"
                                                class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800 {{ $editingKey && $editingKey === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                                <td class="px-2 py-3 text-center align-middle">
                                                    <svg class="w-4 h-4 mx-auto text-muted transition-transform" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                    </svg>
                                                </td>
                                                <td class="px-4 py-3 align-middle font-semibold text-ink dark:text-gray-100">
                                                    <x-badge variant="info" class="mr-1">{{ $labelJenisConsent }}</x-badge>
                                                    {{ Str::limit($consent['tindakan'] ?: '(tanpa nama tindakan)', 50) }}
                                                </td>
                                                <td class="px-4 py-3 align-middle text-sm tabular-nums text-muted dark:text-gray-400">
                                                    {{ $rowKey ?: '-' }}
                                                </td>
                                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                                    <x-modul-dokumen.status-ttd :nama="$consent['dokter'] ?? ''" />
                                                </td>
                                                <td class="px-4 py-3 align-middle text-center">
                                                    @if (($consent['agreement'] ?? '1') === '1')
                                                        <x-badge variant="success">Menyetujui</x-badge>
                                                    @else
                                                        <x-badge variant="danger">Menolak</x-badge>
                                                    @endif
                                                </td>
                                                <td class="px-4 py-3 align-middle text-center">
                                                    <x-modul-dokumen.status-entri :final="$isFinal" />
                                                </td>
                                                <td class="px-4 py-3 align-middle text-center whitespace-nowrap" @click.stop>
                                                    <x-modul-dokumen.aksi-entri jalur="ugd" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                                        :cetakHanyaFinal="true"
                                                        judulLihat="Lihat detail (read-only) di form atas"
                                                        judulBukaKunci="Buka Kunci Inform Consent"
                                                        konfirmasiHapus="Yakin hapus Inform Consent ini?">
                                                        @if ($isFinal && empty($consent['dokter']) && !$isFormLocked)
                                                        <x-primary-button type="button" wire:click="signDokter('{{ $rowKey }}')" wire:loading.attr="disabled" wire:target="signDokter('{{ $rowKey }}')" class="gap-1.5" title="Tanda tangan petugas menyusul">
                                                        <x-ikon nama="ttd" ukuran="w-5 h-5" />
                                                        TTD Petugas
                                                        </x-primary-button>
                                                        @endif
                                                    </x-modul-dokumen.aksi-entri>
                                                </td>
                                            </tr>

                                            {{-- DETAIL (expand) --}}
                                            <tr x-show="open" x-cloak>
                                                <td colspan="7" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                                    <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">PPA — Profesional Pemberi Asuhan</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['petugasPemeriksa'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Nama Tindakan / Prosedur</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['tindakan'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Diagnosa</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['diagnosa'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Dasar Diagnosis</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['dasarDiagnosis'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Indikasi Kedokteran</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['indikasi'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Prognosis</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['prognosis'] ?: '-' }}</dd>
                                                        </div>
                                                        @if (($consent['jenisConsent'] ?? 'umum') === 'anestesi')
                                                            <div>
                                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jenis Anestesi</dt>
                                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['jenisAnestesi'] ?: '-' }}</dd>
                                                            </div>
                                                            <div>
                                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Analgesia Pasca Tindakan</dt>
                                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $consent['analgesiaPasca'] ?: '-' }}</dd>
                                                            </div>
                                                        @endif
                                                        <div class="md:col-span-2">
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tata Cara</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $consent['tataCara'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Komplikasi</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['komplikasi'] ?: '-' }}</dd>
                                                        </div>
                                                        <div class="md:col-span-2">
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tujuan Tindakan / Terapi</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $consent['tujuan'] ?: '-' }}</dd>
                                                        </div>
                                                        <div class="md:col-span-2">
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Risiko Tindakan / Terapi</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $consent['resiko'] ?: '-' }}</dd>
                                                        </div>
                                                        <div class="md:col-span-2">
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Alternatif Tindakan / Terapi</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $consent['alternatif'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Nama Pasien / Wali</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['wali'] ?: '-' }}@if ($waliHub) <span class="text-muted">({{ $waliHub }})</span>@endif</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Saksi</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $consent['saksi'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">TTD Pasien/Wali</dt>
                                                            <dd class="mt-0.5">
                                                                <x-modul-dokumen.status-ttd :sudah="!empty($consent['signature'])" :waktu="$consent['signatureDate'] ?? '-'" gaya="biasa" />
                                                            </dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Pemberi Informasi (Petugas)</dt>
                                                            <dd class="mt-0.5">
                                                                <x-modul-dokumen.status-ttd :nama="$consent['dokter'] ?? ''" :waktu="$consent['dokterDate'] ?? '-'" gaya="biasa" />
                                                            </dd>
                                                        </div>
                                                    </dl>
                                                </td>
                                            </tr>
                                        </tbody>
                                    @empty
                                        <x-modul-dokumen.baris-kosong :kolom="7" />
                                    @endforelse
                            </x-modul-dokumen.tabel-daftar>
                        @endunless

                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :formulir="$this->diForm()" :terkunci="$isFormLocked"
                :lihat="$viewOnly"
                :bisaSimpan="$rjNo && !$isFormLocked"
                :mengedit="$editingKey">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong> di kolom Pemberi Informasi.
            </x-modul-dokumen.footer>

        </div>
    </x-modal>

    {{-- Cetak component --}}
    <livewire:pages::components.modul-dokumen.ugd.inform-consent.cetak-inform-consent
        wire:key="cetak-inform-consent-ugd-{{ $rjNo ?? 'init' }}" />
</div>
